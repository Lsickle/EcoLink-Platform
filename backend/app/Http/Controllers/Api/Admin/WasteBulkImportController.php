<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\AssertsBulkImportOrganizationsActive;
use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Resources\WasteBulkImportResource;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteBulkImport;
use App\Policies\WasteBulkImportPolicy;
use App\Services\SecurityEventLogger;
use App\Services\Spreadsheets\SafeXlsxReader;
use App\Services\WasteBulkImportStarter;
use App\Services\WasteBulkImportTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Carga Masiva de Residuos (Excel .xlsx desde la spec
 * 003-carga-masiva-residuos-excel, 2026-11-03; antes CSV) -- pedido explícito
 * del usuario, 2026-08-11, mismo patrón que `GeneratorBulkImportController`.
 * Reutiliza el permiso que YA gobierna la declaración manual de un residuo
 * (`wastes.create`, ver `WastePolicy::create()`) -- no se creó un permiso
 * dedicado a "carga masiva" en sí.
 *
 * Tres escenarios de `$actingOrganizationId` (`resolveActingOrganization()`,
 * compartido por la carga y la plantilla, research R3):
 * 1) Autoservicio (default): un Generador/Subgestor/Gestor declara SUS
 *    propios residuos -- ya funcionaba así en `WasteController::store()`
 *    sin restricción de business_role, sin cambios de autorización aquí.
 * 2) `on_behalf_of_organization_id` explícito por un actor NO platform
 *    staff: SOLO válido si `$actor->hasActiveGeneratorRelationshipWith()`
 *    -- pieza nueva de este lote (antes, ninguna organización podía crear
 *    residuos a nombre de otra sin ser platform staff).
 * 3) `on_behalf_of_organization_id` por platform staff: sin restricción,
 *    mismo criterio que `GeneratorBulkImportController`.
 *
 * Spec 018: la carga se procesa en segundo plano (`ProcessWasteBulkImportJob`)
 * y se consulta con `index()`/`show()`, igual que la de Generadores (spec 001).
 */
class WasteBulkImportController extends Controller
{
    use AssertsBulkImportOrganizationsActive, LogsSecurityEvents;

    public function __construct(private readonly WasteBulkImportStarter $starter) {}

    /**
     * Spec 018 (FR-001, FR-002, FR-008, research R2): la carga pasa a la cola.
     * En la petición se valida todo lo que hoy rechaza el archivo completo
     * (autorización, organización a nombre de la cual se carga, tipo, tamaño,
     * hoja de captura y archivo comprimido sobredimensionado), más la
     * organización destino activa; si algo falla no queda ninguna carga. Si
     * pasa, `WasteBulkImportStarter` guarda el archivo, crea la carga QUEUED y
     * despacha el job, y se responde 202 (o 503 si no se pudo encolar).
     *
     * La auditoría por residuo (`WASTE_CREATED`, `BRANCH_WASTE_EXCLUDED`) y la
     * del lote (`WASTE_BULK_IMPORT_EXECUTED`) las emite ahora la cola, con el
     * contexto de esta petición (R5).
     */
    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        Gate::authorize('create', Waste::class);

        $actingOrganization = $this->resolveActingOrganization($request, $actor, 'carga masiva de Residuos');

        // Spec 018 (R2, hallazgo del /code-review de la spec 001) y aclaración
        // 2 (decisión del usuario, 2026-11-21): el job exige la organización
        // de quien sube y la destino activas antes de cada bloque
        // (`ProcessWasteBulkImportJob::authorizationFailure()`); sin esto la
        // subida respondía 202 y la carga fallaba después. Mismos campos y
        // mensajes que la carga de Generadores.
        $this->assertBulkImportOrganizationsActive($actor, $actingOrganization);

        // Solo la plantilla Excel (decisión 1 del usuario, 2026-11-03; spec
        // 003, FR-008): el CSV anterior deja de aceptarse. El contenido real
        // lo valida `SafeXlsxReader` (no confía en la extensión).
        // FR-008: el mensaje pide usar la plantilla, no el genérico de Laravel.
        $request->validate(
            ['file' => ['required', 'file', 'mimes:xlsx', 'max:5120']],
            ['file.mimes' => 'El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.'],
        );

        // Spec 018 (FR-001): lo que hoy rechaza el archivo completo se valida
        // aquí, sin leer celdas, con el mismo mensaje.
        $file = $request->file('file');
        SafeXlsxReader::assertReadable($file->getRealPath(), WasteBulkImportTemplate::CAPTURE_SHEET);

        $import = $this->starter->start($file, $actingOrganization, $actor, SecurityEventLogger::contextFromRequest($request));
        $import->setRelation('actingOrganization', $actingOrganization);

        return (new WasteBulkImportResource($import))->response()->setStatusCode(202);
    }

    /**
     * Spec 018 (FR-011, aclaración 1, research R4, R7): cargas de los últimos
     * 30 días, de la más reciente a la más antigua, con el mismo alcance que
     * `WasteBulkImportPolicy::view()`. El staff ve todas, con un filtro
     * opcional por organización destino.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'on_behalf_of_organization_id' => ['sometimes', 'integer'],
        ]);

        $imports = WasteBulkImport::query()
            ->recent()
            ->when(
                $actor->isPlatformStaff(),
                fn ($query) => $query->when(isset($data['on_behalf_of_organization_id']), fn ($query) => $query->where('acting_organization_id', $data['on_behalf_of_organization_id'])),
                fn ($query) => $query->where(function ($query) use ($actor) {
                    $query->where('created_by', $actor->id);

                    if ($actor->tenant_organization_id !== null && $actor->hasPermission(WasteBulkImportPolicy::DECLARE_WASTES_PERMISSION)) {
                        $query->orWhere('uploader_organization_id', $actor->tenant_organization_id)
                            ->orWhere('acting_organization_id', $actor->tenant_organization_id);
                    }
                }),
            )
            ->with(['actingOrganization:id,legal_name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20);

        return WasteBulkImportResource::collection($imports);
    }

    /**
     * Spec 018 (FR-006, FR-010, SC-006, research R7): estado, avance y, si
     * terminó, el resultado. Una carga que el actor no puede ver responde
     * igual que una inexistente.
     */
    public function show(Request $request, string $bulkImportUuid): WasteBulkImportResource
    {
        $import = WasteBulkImport::findVisibleOrFail($request->user(), $bulkImportUuid);
        $import->load(['actingOrganization:id,legal_name', 'errorItems']);

        if ($import->isFinal()) {
            $import->load(['resultItems']);
        }

        return new WasteBulkImportResource($import);
    }

    /**
     * Plantilla .xlsx de la organización resuelta (spec
     * 003-carga-masiva-residuos-excel, FR-001; decisión 4 del usuario,
     * 2026-11-03): trae las sedes activas de esa organización, así que exige
     * EXACTAMENTE la misma autorización que `store()` -- si no, la plantilla
     * filtraría las sedes de una organización a la que no se puede cargar.
     */
    public function template(Request $request): StreamedResponse
    {
        $actor = $request->user();
        Gate::authorize('create', Waste::class);

        $actingOrganization = $this->resolveActingOrganization($request, $actor, 'descarga de la plantilla de carga masiva de Residuos');

        $spreadsheet = WasteBulkImportTemplate::build($actingOrganization);

        return response()->streamDownload(
            fn () => (new Xlsx($spreadsheet))->save('php://output'),
            'plantilla-carga-masiva-residuos.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Organización a nombre de la cual se carga (o se arma la plantilla), ver
     * los tres escenarios del docblock de la clase.
     */
    private function resolveActingOrganization(Request $request, User $actor, string $attempt): Organization
    {
        if ($actor->isPlatformStaff()) {
            $request->validate(['on_behalf_of_organization_id' => ['required', 'integer', 'exists:organizations,id']]);
            $actingOrganizationId = $request->integer('on_behalf_of_organization_id');
        } elseif ($request->filled('on_behalf_of_organization_id')) {
            $onBehalfOfOrganizationId = $request->integer('on_behalf_of_organization_id');

            // Hallazgo Medio (especialista-seguridad, 2026-08-12): este es el
            // primer endpoint de ESCRITURA cross-tenant del proyecto -- a
            // diferencia de los rechazos de lectura ya auditados, un intento
            // de declarar residuos a nombre de una organización SIN relación
            // activa queda registrado como `SecurityLog` FAILURE (antes solo
            // se logueaba el resultado exitoso final). La plantilla registra
            // el mismo evento (contracts/api.md, spec 003).
            if (! $actor->hasActiveGeneratorRelationshipWith($onBehalfOfOrganizationId)) {
                $this->logSecurityEvent(
                    $request, 'WASTE_BULK_IMPORT_EXECUTED', 'FAILURE',
                    "Intento de {$attempt} a nombre de la organización #{$onBehalfOfOrganizationId} SIN relación comercial activa.",
                    $actor,
                    ['on_behalf_of_organization_id' => $onBehalfOfOrganizationId],
                );

                abort(403, 'No tiene una relación comercial activa con esa organización.');
            }

            $actingOrganizationId = $onBehalfOfOrganizationId;
        } else {
            $actingOrganizationId = $actor->tenant_organization_id;
        }

        $actingOrganization = Organization::query()->find($actingOrganizationId);
        abort_unless($actingOrganization !== null, 422, 'Organización actora inválida.');

        return $actingOrganization;
    }
}
