<?php

namespace App\Services\HomeSummary;

use App\Models\Organization;
use App\Models\User;
use App\Services\HomeSummary\Cards\ClientBranchesToConfirmCard;
use App\Services\HomeSummary\Cards\ConciliationsPendingCard;
use App\Services\HomeSummary\Cards\EvaluationsAwaitingCard;
use App\Services\HomeSummary\Cards\EvaluationsWaitingCard;
use App\Services\HomeSummary\Cards\InvitationRequestsCard;
use App\Services\HomeSummary\Cards\LoadRequestsAwaitingCard;
use App\Services\HomeSummary\Cards\LoadRequestsInProgressCard;
use App\Services\HomeSummary\Cards\MyRoutesTodayCard;
use App\Services\HomeSummary\Cards\OrganizationsToReviewCard;
use App\Services\HomeSummary\Cards\OwnBranchesToConfirmCard;
use App\Services\HomeSummary\Cards\ReceptionsTodayCard;
use App\Services\HomeSummary\Cards\ReceptionsToRegisterCard;
use App\Services\HomeSummary\Cards\RetentionExpiredCard;
use App\Services\HomeSummary\Cards\RoutesTodayCard;
use App\Services\HomeSummary\Cards\ToScheduleCard;
use App\Services\HomeSummary\Cards\UnloadRequestsAwaitingCard;
use App\Services\HomeSummary\Cards\UnloadRequestsInProgressCard;
use App\Services\HomeSummary\Cards\UnloadsToResolveCard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 017 (T003, research R1/R3, contracts/api.md): arma el resumen de
 * Inicio del usuario. Decide en el servidor qué tarjetas le aplican con las
 * mismas cuatro condiciones del menú lateral -- permiso (OR), módulo
 * habilitado para su organización (`Organization::enabledSidebarModuleCodes`),
 * audiencia staff/tenant (aclaración 1) y perspectiva de negocio -- nunca por
 * nombre de rol (FR-003). Cada tarjeta se calcula aislada: si una falla queda
 * `unavailable` y las demás siguen (FR-009).
 */
class HomeSummaryService
{
    /** Orden de los grupos (data-model "Orden"; el del menú lateral). */
    public const MODULE_ORDER = ['ORGANIZACION', 'RESIDUOS', 'SERVICIOS', 'LOGISTICA', 'OPERACIONES', 'CERTIFICADOS', HomeSummaryCard::MODULE_PLATFORM];

    /** @var list<HomeSummaryCard> */
    private array $cards;

    /** @param  list<HomeSummaryCard>|null  $cards  NULL = catálogo de {@see self::defaultCards()} */
    public function __construct(?array $cards = null)
    {
        $this->cards = $cards ?? self::defaultCards();
    }

    /**
     * Registro único de tarjetas, en el orden del catálogo (data-model). Las
     * historias US2–US6 agregan las suyas aquí.
     *
     * @return list<HomeSummaryCard>
     */
    public static function defaultCards(): array
    {
        return [
            new OwnBranchesToConfirmCard,
            new ClientBranchesToConfirmCard,
            new EvaluationsAwaitingCard,
            new EvaluationsWaitingCard,
            new LoadRequestsAwaitingCard,
            new UnloadRequestsAwaitingCard,
            new LoadRequestsInProgressCard,
            new UnloadRequestsInProgressCard,
            new ReceptionsTodayCard,
            new RoutesTodayCard,
            new ToScheduleCard,
            new UnloadsToResolveCard,
            new MyRoutesTodayCard,
            new ReceptionsToRegisterCard,
            new ConciliationsPendingCard,
            new InvitationRequestsCard,
            new OrganizationsToReviewCard,
            new RetentionExpiredCard,
        ];
    }

    /** Aclaración 19: vida de la caché del resumen. */
    public const CACHE_TTL_SECONDS = 300;

    /**
     * Spec 017 (T034, aclaración 19): resumen en la caché por defecto de la
     * app durante 5 minutos. La clave lleva el usuario, su tenant y un hash
     * de sus permisos efectivos, los módulos habilitados y los roles de
     * negocio activos: un cambio de rol, de módulo o de tipo de organización
     * no sirve tarjetas viejas. `$refresh` recalcula y reescribe.
     * `generated_at` es el momento del cálculo. `v2` (spec 019 FR-023): el
     * desglose admite `href` por contador; las entradas `v1` no se reutilizan.
     *
     * @return array{generated_at: string, today: string, timezone: string, cards: list<array<string, mixed>>}
     */
    public function cachedSummary(User $user, bool $refresh = false): array
    {
        // Revisión T036a: el contexto se resuelve una vez y sirve para la clave y el cálculo.
        $context = $this->resolveContext($user);
        $key = $this->cacheKey($user, $context);

        if (! $refresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $summary = $this->summarize($user, $context);
        Cache::put($key, $summary, self::CACHE_TTL_SECONDS);

        return $summary;
    }

    /**
     * Lo que decide qué tarjetas ve el usuario (R3): si es staff, su
     * organización, sus permisos efectivos (una consulta), los módulos
     * habilitados y los roles de negocio activos.
     *
     * @return array{is_staff: bool, organization: Organization|null, permissions: list<string>, modules: list<string>, business_roles: list<string>}
     */
    private function resolveContext(User $user): array
    {
        // Una sola consulta fresca de la organización (no la relación en caché
        // del modelo); mismo criterio que `User::isPlatformStaff()`.
        $tenant = $user->tenant_organization_id === null ? null : Organization::query()->find($user->tenant_organization_id);
        $isStaff = $tenant?->is_platform_tenant === true;
        $organization = $isStaff ? null : $tenant;

        $permissions = $user->effectivePermissionCodes();
        sort($permissions);
        $modules = $organization?->enabledSidebarModuleCodes() ?? [];
        sort($modules);
        $businessRoles = $organization?->activeBusinessRoleCodes() ?? [];
        sort($businessRoles);

        return ['is_staff' => $isStaff, 'organization' => $organization, 'permissions' => $permissions, 'modules' => $modules, 'business_roles' => $businessRoles];
    }

    /** @param  array{is_staff: bool, organization: Organization|null, permissions: list<string>, modules: list<string>, business_roles: list<string>}  $context */
    private function cacheKey(User $user, array $context): string
    {
        $fingerprint = hash('sha256', json_encode([
            $context['is_staff'], $context['permissions'], $context['modules'], $context['business_roles'], $context['organization']?->timezone,
        ], JSON_THROW_ON_ERROR));

        return 'home_summary:v2:'.$user->id.':'.($user->tenant_organization_id ?? 'none').':'.$fingerprint;
    }

    /**
     * @param  array{is_staff: bool, organization: Organization|null, permissions: list<string>, modules: list<string>, business_roles: list<string>}|null  $context
     * @return array{generated_at: string, today: string, timezone: string, cards: list<array<string, mixed>>}
     */
    public function summarize(User $user, ?array $context = null): array
    {
        $context ??= $this->resolveContext($user);

        $timezone = $context['organization']?->timezone ?: Organization::DEFAULT_TIMEZONE;
        $now = now($timezone);
        $today = $now->toDateString();

        $cards = $user->rememberingPermissions(function () use ($user, $context, $today) {
            $visible = $this->visibleCards($context);

            return array_map(fn (HomeSummaryCard $card) => $this->present($card, $user, $today), $visible);
        });

        return [
            'generated_at' => $now->toIso8601String(),
            'today' => $today,
            'timezone' => $timezone,
            'cards' => $cards,
        ];
    }

    /**
     * @param  array{is_staff: bool, organization: Organization|null, permissions: list<string>, modules: list<string>, business_roles: list<string>}  $context
     * @return list<HomeSummaryCard>
     */
    private function visibleCards(array $context): array
    {
        $isStaff = $context['is_staff'];

        if (! $isStaff && $context['organization'] === null) {
            return [];
        }

        // Permisos efectivos: mismo criterio que `User::hasPermission()`, ya resueltos.
        $hasPermission = fn (string $code) => in_array($code, $context['permissions'], true);

        $visible = array_values(array_filter($this->cards, function (HomeSummaryCard $card) use ($isStaff, $context, $hasPermission) {
            $audience = $isStaff ? HomeSummaryCard::AUDIENCE_STAFF : HomeSummaryCard::AUDIENCE_TENANT;
            if ($card->audience() !== $audience) {
                return false;
            }

            if (! $isStaff && $card->module() !== HomeSummaryCard::MODULE_PLATFORM && ! in_array($card->module(), $context['modules'], true)) {
                return false;
            }

            $requiredRoles = $card->businessRoles();
            if (! $isStaff && $requiredRoles !== null && array_intersect($requiredRoles, $context['business_roles']) === []) {
                return false;
            }

            if (! array_all($card->requiredPermissions(), $hasPermission)) {
                return false;
            }

            $permissions = $card->permissions();

            return $permissions === [] || array_any($permissions, $hasPermission);
        }));

        $position = array_flip(array_map(fn (HomeSummaryCard $card) => spl_object_id($card), $visible));
        usort($visible, fn (HomeSummaryCard $a, HomeSummaryCard $b) => [self::moduleIndex($a), $position[spl_object_id($a)]] <=> [self::moduleIndex($b), $position[spl_object_id($b)]]);

        return $visible;
    }

    private static function moduleIndex(HomeSummaryCard $card): int
    {
        $index = array_search($card->module(), self::MODULE_ORDER, true);

        return $index === false ? count(self::MODULE_ORDER) : $index;
    }

    /** @return array<string, mixed> */
    private function present(HomeSummaryCard $card, User $user, string $today): array
    {
        $base = ['key' => $card->key(), 'module' => $card->module(), 'label' => $card->label()];

        try {
            // Hallazgo #3 (T033): número, desglose y enlace en el mismo savepoint.
            $result = self::isolated(fn () => [...$card->measure($user, $today), 'href' => $card->href($user, $today)]);

            return [
                ...$base,
                'status' => 'ok',
                'count' => max(0, $result['count']),
                'breakdown' => array_values(array_filter($result['breakdown'], fn (array $entry) => $entry['count'] > 0)),
                'href' => $result['href'],
            ];
        } catch (Throwable $exception) {
            // FR-009 (contracts): solo la `key` y la clase de la excepción; el
            // mensaje puede traer datos y no se registra al usuario.
            Log::warning('home_summary.card_unavailable', ['key' => $card->key(), 'exception' => $exception::class]);

            return [
                ...$base,
                'status' => 'unavailable',
                'count' => null,
                'breakdown' => [],
                'href' => rescue(fn () => self::isolated(fn () => $card->href($user, $today)), '/', report: false),
            ];
        }
    }

    /**
     * Dentro de una transacción ya abierta (p. ej. los tests), un error SQL de
     * Postgres invalidaría las consultas de las tarjetas siguientes: cada una
     * va en su propio savepoint. Sin transacción, se ejecuta tal cual.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private static function isolated(callable $callback): mixed
    {
        return DB::transactionLevel() > 0 ? DB::transaction($callback) : $callback();
    }
}
