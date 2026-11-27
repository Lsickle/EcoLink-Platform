<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\CodedUnprocessable;
use App\Http\Controllers\Controller;
use App\Http\Resources\MailHistoryDetailResource;
use App\Http\Resources\MailHistoryRowResource;
use App\Models\MailNotification;
use App\Models\Organization;
use App\Services\MailHistory\MailHistoryQuery;
use App\Services\MailHistory\MailResender;
use App\Services\MailHistory\MailTypes;
use App\Services\SecurityEventLogger;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spec 024 (contracts §1–§5; CU-058.1–.8; FR-007–FR-013): historial de
 * correos con evidencia de envío, solo para el staff ADMINISTRADOR de EcoLink
 * (`MailHistoryPolicy`). Todo otro actor y todo correo inexistente responden
 * el mismo 404, ANTES de validar filtros o aplicar limitadores: quien no tiene
 * acceso nunca ve un 422 ni un 429 que delate la ruta (patrón de la spec 023).
 */
class MailHistoryController extends Controller
{
    public const PER_PAGE = 25;

    public const RESEND_PER_MINUTE = 10;

    public const EXPORT_PER_MINUTE = 5;

    public const EXPORT_MAX_ROWS = 50000;

    /** Contracts §3: el HTML guardado solo se ve en un iframe `sandbox`. */
    public const HTML_CSP = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'; sandbox";

    /** @var array<string, string> */
    private const CATEGORY_LABELS = [
        MailNotification::CATEGORY_BUSINESS => 'Aviso de negocio',
        MailNotification::CATEGORY_ACCOUNT => 'Cuenta y seguridad',
    ];

    /** Contracts §1 (FR-007). */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeOrNotFound($request, 'viewAny', MailNotification::class);

        $filters = MailHistoryQuery::filters($request->validate(MailHistoryQuery::rules()));
        $page = MailHistoryQuery::build($filters)->with(MailHistoryRowResource::RELATIONS)->paginate(self::PER_PAGE);

        $organizations = Organization::query()
            ->whereIn('id', MailNotification::query()->whereNotNull('organization_id')->distinct()->select('organization_id'))
            ->orderBy('legal_name')
            ->get(['id', 'legal_name'])
            ->map(fn (Organization $organization) => ['id' => $organization->id, 'name' => $organization->legal_name])
            ->all();

        return response()->json([
            'data' => MailHistoryRowResource::collection($page->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'mail_types' => MailTypes::catalog(),
                'organizations' => $organizations,
                'permissions' => [
                    'resend' => Gate::forUser($request->user())->allows('resend', new MailNotification),
                    'export' => Gate::forUser($request->user())->allows('export', MailNotification::class),
                ],
            ],
        ]);
    }

    /** Contracts §2 (FR-008). */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $mail = $this->findOrNotFound($request, $uuid, 'view');
        $mail->load([...MailHistoryRowResource::RELATIONS, ...MailHistoryDetailResource::DETAIL_RELATIONS]);
        $this->logView($request, $mail, 'detail');

        return response()->json(['data' => (new MailHistoryDetailResource($mail))->resolve($request)]);
    }

    /**
     * Contracts §3: el HTML tal como salió, solo de avisos de negocio, con una
     * CSP que no deja cargar nada salvo imágenes y estilos en línea. La web lo
     * pide con `fetch` y lo pinta en un `<iframe sandbox srcDoc>`.
     */
    public function html(Request $request, string $uuid): Response
    {
        $mail = $this->findOrNotFound($request, $uuid, 'view');

        abort_if($mail->html_body === null, 404, MailNotification::NOT_FOUND_MESSAGE);
        $this->logView($request, $mail, 'html');

        return response($mail->html_body, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::HTML_CSP,
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** Contracts §4 (FR-009–FR-011): 10 por minuto por usuario, después de autorizar. */
    public function resend(Request $request, string $uuid): JsonResponse
    {
        $mail = $this->findOrNotFound($request, $uuid, 'resend');
        $this->throttle('mail-history-resend:'.$request->user()->id, self::RESEND_PER_MINUTE, 'Demasiados reenvíos. Espere un momento e intente de nuevo.');

        $resend = MailResender::resend($mail, $request->user(), SecurityEventLogger::contextFromRequest($request));

        return response()->json(['data' => ['uuid' => $resend->uuid]], 202);
    }

    /**
     * Contracts §5 (FR-012): CSV UTF-8 con BOM de las filas de la lista con los
     * mismos filtros, sin el cuerpo, con las fórmulas neutralizadas y en
     * streaming; máximo 50 000 filas. 5 por minuto por usuario, auditado.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->authorizeOrNotFound($request, 'export', MailNotification::class);

        $filters = MailHistoryQuery::filters($request->validate(MailHistoryQuery::rules()));
        $this->throttle('mail-history-export:'.$request->user()->id, self::EXPORT_PER_MINUTE, 'Demasiadas exportaciones. Espere un momento e intente de nuevo.');

        // Code review 3: tope de id tomado al empezar; lo que se inserte durante
        // el streaming no entra (y el conteo auditado coincide con el archivo).
        $maxId = (int) MailNotification::query()->max('id');
        $rows = MailHistoryQuery::build($filters)->where('id', '<=', $maxId)->count();
        $maxRows = (int) config('mail_history.export_max_rows', self::EXPORT_MAX_ROWS);

        if ($rows > $maxRows) {
            throw CodedUnprocessable::because('EXPORT_TOO_LARGE', 'from', "La exportación tiene {$rows} filas y el máximo es {$maxRows}. Acote el rango de fechas.");
        }

        SecurityEventLogger::log(SecurityEventLogger::contextFromRequest($request), 'MAIL_HISTORY_EXPORTED', 'SUCCESS', 'Exportación del historial de correos', $request->user(), [
            'filters' => $filters,
            'rows' => $rows,
        ]);

        $filename = 'historial-correos-'.now(Organization::DEFAULT_TIMEZONE)->format('Ymd-Hi').'.csv';

        return response()->stream(function () use ($filters, $maxId) {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Fecha', 'Estado', 'Tipo', 'Categoría', 'Organización', 'Usuario destinatario', 'Correo destinatario', 'Asunto', 'Intentos', 'Último error', 'Reenvío de'], ',', '"', '');

            self::stableRows($filters, $maxId)->each(function (MailNotification $mail) use ($output) {
                $user = $mail->recipientUser;

                fputcsv($output, array_map(self::csvCell(...), [
                    $mail->created_at?->setTimezone(Organization::DEFAULT_TIMEZONE)->format('Y-m-d H:i:s'),
                    MailNotification::STATUS_LABELS[$mail->status] ?? $mail->status,
                    $mail->event?->name ?? MailTypes::label($mail->mail_type),
                    self::CATEGORY_LABELS[$mail->category] ?? $mail->category,
                    $mail->organization?->legal_name,
                    $user === null ? null : ($user->person?->full_name ?? $user->username),
                    $mail->recipient_email,
                    $mail->subject,
                    (string) $mail->attempts,
                    $mail->last_error,
                    $mail->parent?->uuid,
                ]), ',', '"', '');
            });

            fclose($output);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** Revisión de seguridad M3: quién consultó qué correo, sin su contenido. */
    private function logView(Request $request, MailNotification $mail, string $view): void
    {
        SecurityEventLogger::log(SecurityEventLogger::contextFromRequest($request), 'MAIL_HISTORY_VIEWED', 'SUCCESS', 'Consulta de un correo del historial', $request->user(), [
            'mail_uuid' => $mail->uuid,
            'view' => $view,
        ]);
    }

    /**
     * Code review 3: las filas de la lista en su mismo orden (`created_at` e
     * `id` descendentes), paginadas por clave (keyset), no por OFFSET: una
     * inserción concurrente no duplica ni corre filas.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, MailNotification>
     */
    private static function stableRows(array $filters, int $maxId): LazyCollection
    {
        $chunk = max(1, (int) config('mail_history.export_chunk', 1000));

        return LazyCollection::make(function () use ($filters, $maxId, $chunk) {
            $after = null;

            do {
                $page = MailHistoryQuery::build($filters)
                    ->where('id', '<=', $maxId)
                    ->when($after !== null, fn ($query) => $query->whereRaw('(created_at, id) < (?, ?)', $after))
                    ->with([...MailHistoryRowResource::RELATIONS, 'parent:id,uuid'])
                    ->limit($chunk)
                    ->get();

                foreach ($page as $mail) {
                    yield $mail;
                }

                $last = $page->last();
                $after = $last === null ? null : [$last->getRawOriginal('created_at'), $last->id];
            } while ($page->count() === $chunk);
        });
    }

    /** Neutraliza fórmulas de hoja de cálculo (CSV injection). */
    private static function csvCell(?string $value): string
    {
        $value ??= '';

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    private function authorizeOrNotFound(Request $request, string $ability, mixed $arguments): void
    {
        if (! Gate::forUser($request->user())->allows($ability, $arguments)) {
            abort(404, MailNotification::NOT_FOUND_MESSAGE);
        }
    }

    /** El permiso se revisa antes de buscar: un correo ajeno y uno inexistente son iguales. */
    private function findOrNotFound(Request $request, string $uuid, string $ability): MailNotification
    {
        $this->authorizeOrNotFound($request, 'viewAny', MailNotification::class);

        $mail = Str::isUuid($uuid) ? MailNotification::query()->where('uuid', $uuid)->first() : null;

        abort_if($mail === null, 404, MailNotification::NOT_FOUND_MESSAGE);
        $this->authorizeOrNotFound($request, $ability, $mail);

        return $mail;
    }

    private function throttle(string $key, int $perMinute, string $message): void
    {
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            throw new ThrottleRequestsException($message, headers: ['Retry-After' => RateLimiter::availableIn($key)]);
        }

        RateLimiter::hit($key, 60);
    }
}
