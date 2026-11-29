<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Geo\CachedGeocoder;
use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\FakeGeocoder;
use App\Services\Geo\FakeRouteOptimizer;
use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\GeoDailyQuota;
use App\Services\Geo\NominatimGeocoder;
use App\Services\Geo\NullRouteOptimizer;
use App\Services\Geo\NullRoutingService;
use App\Services\Geo\OpenRouteServiceOptimizer;
use App\Services\Geo\OpenRouteServiceRouting;
use App\Services\Storage\PlacementStorageSpaceUsage;
use App\Services\Storage\StorageSpaceUsage;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->registerGeoProviders();

        // Spec 026 (research R4): sin inventario todavía; la spec 027 registra la real.
        // Spec 027 (research R4): la ocupación real del inventario (antes, `EmptyStorageSpaceUsage`).
        $this->app->bind(StorageSpaceUsage::class, PlacementStorageSpaceUsage::class);
    }

    /**
     * Spec 012b (research R1.1, R10, FR-020, SC-007): el proveedor de cada
     * servicio externo se elige por configuración (`config/services.php`).
     * Los fakes son singletons para que los tests los configuren; los
     * contratos se resuelven en cada uso (`bind`), así un cambio de
     * configuración surte efecto. Sin `ORS_API_KEY`, `ors` resuelve Null
     * ("no disponible"). Un proveedor desconocido falla con un mensaje claro.
     */
    private function registerGeoProviders(): void
    {
        $this->app->singleton(FakeGeocoder::class);
        $this->app->singleton(FakeRoutingService::class);
        $this->app->singleton(FakeRouteOptimizer::class);

        $this->app->bind(Geocoder::class, fn ($app) => new CachedGeocoder(match ($provider = config('services.geo.geocoder')) {
            'nominatim' => $app->make(NominatimGeocoder::class),
            'fake' => $app->make(FakeGeocoder::class),
            default => throw new InvalidArgumentException("GEOCODER_PROVIDER desconocido: '{$provider}'. Valores admitidos: nominatim, fake."),
        }));

        $hasOrsKey = fn () => trim((string) config('services.ors.api_key')) !== '';

        $this->app->bind(RoutingService::class, fn ($app) => match ($provider = config('services.geo.routing')) {
            'ors' => $hasOrsKey() ? $app->make(OpenRouteServiceRouting::class) : new NullRoutingService,
            'fake' => $app->make(FakeRoutingService::class),
            default => throw new InvalidArgumentException("ROUTING_PROVIDER desconocido: '{$provider}'. Valores admitidos: ors, fake."),
        });

        $this->app->bind(RouteOptimizer::class, fn ($app) => match ($provider = config('services.geo.optimizer')) {
            'ors' => $hasOrsKey() ? $app->make(OpenRouteServiceOptimizer::class) : new NullRouteOptimizer,
            'fake' => $app->make(FakeRouteOptimizer::class),
            default => throw new InvalidArgumentException("ROUTE_OPTIMIZER_PROVIDER desconocido: '{$provider}'. Valores admitidos: ors, fake."),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        self::assertManifestDiskIsSafe($this->app->isProduction());
        self::assertBulkImportDiskIsSafe($this->app->isProduction());
        self::assertFrontendUrlIsSafe($this->app->isProduction());
        $this->configureRateLimiting();
    }

    /**
     * Spec 013, cuarta ronda (H1, decisión del usuario 2026-11-10): en
     * producción el PDF firmado y las firmas viven en S3 (bucket privado; el
     * versionado y Object Lock quedan como tarea de despliegue). Con otro
     * driver la app no arranca.
     */
    public static function assertManifestDiskIsSafe(bool $isProduction): void
    {
        if ($isProduction && config('filesystems.disks.'.config('filesystems.manifests_disk', 'manifests').'.driver') !== 's3') {
            throw new RuntimeException('En producción MANIFEST_DISK debe ser s3: el PDF firmado del manifiesto no se guarda en disco local.');
        }
    }

    /**
     * Spec 001 (research R3, R10.8, T005): mismo criterio que la guarda de
     * `manifests`. En producción el Excel de la carga masiva (datos personales
     * de terceros) vive en S3 privado; con otro driver la app no arranca.
     */
    public static function assertBulkImportDiskIsSafe(bool $isProduction): void
    {
        if (! $isProduction) {
            return;
        }

        $disk = 'filesystems.disks.'.config('filesystems.bulk_imports_disk', 'bulk_imports');

        if (config("{$disk}.driver") !== 's3') {
            throw new RuntimeException('En producción BULK_IMPORT_DISK debe ser s3: el archivo de la carga masiva no se guarda en disco local.');
        }

        // Revisión de seguridad H9 (R10.8): sin prefijo propio, la limpieza de
        // `bulk-imports:purge-files` recorrería la raíz del bucket y podría ver
        // (y borrar) archivos de otros módulos si el bucket se comparte.
        if (trim((string) config("{$disk}.root"), ' /') === '') {
            throw new RuntimeException('En producción BULK_IMPORT_PREFIX no puede estar vacío: el disco de la carga masiva necesita un prefijo propio en el bucket.');
        }
    }

    /**
     * Spec 021 (T042 H3, revisión de seguridad 2026-11-25; research R9): el
     * QR impreso en el certificado firmado apunta a `app.frontend_url`
     * (`CertificateService::verificationUrl()`) y no se puede corregir
     * después de emitido. En producción esa URL debe ser https y no local
     * (localhost, *.localhost, 127.x, ::1, 0.0.0.0); si no, la app no
     * arranca.
     */
    public static function assertFrontendUrlIsSafe(bool $isProduction): void
    {
        if (! $isProduction) {
            return;
        }

        $url = trim((string) config('app.frontend_url'));
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        $isLocal = $host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_starts_with($host, '127.')
            || $host === '::1'
            || $host === '0.0.0.0';

        if (! str_starts_with(strtolower($url), 'https://') || $isLocal) {
            throw new RuntimeException('En producción FRONTEND_URL debe ser una URL https pública: es el enlace del QR de los certificados firmados.');
        }
    }

    /**
     * Hallazgo CRÍTICO (revisión especialista-seguridad, 2026-07-13):
     * /api/login (y, en su momento, /api/register -- eliminado junto con el
     * registro público, ver AuthController) no tenían ningún límite de tasa,
     * lo que permitía fuerza bruta distribuida (evitando el umbral de
     * bloqueo por cuenta de RN-033 atacando muchas cuentas distintas desde
     * el mismo origen) y DoS por el costo de CPU de bcrypt (rounds=12) sin
     * límite de requests. `invitation-accept` (mecanismo de invitación que
     * reemplaza el registro) lleva el mismo tratamiento desde su creación.
     */
    private function configureRateLimiting(): void
    {
        // Limit #1, por IP + valor del campo `login` combinados: limita
        // cuántos intentos por minuto puede hacer un mismo origen contra la
        // MISMA cuenta, además del bloqueo binario de RN-033 (5 intentos
        // fallidos). Se usa 10/min, no 5, a propósito: RN-033 ya bloquea la
        // cuenta al 5º intento fallido, y verificar ese comportamiento
        // (incluyendo el intento adicional que confirma que sigue
        // bloqueada) requiere 6 requests contra la misma cuenta en un solo
        // flujo -- un límite de 5 chocaría con ese caso legítimo.
        //
        // Limit #2, hallazgo Alta (especialista-seguridad, 2026-07-13,
        // segunda pasada): el Limit #1 protege una cuenta puntual contra
        // fuerza bruta, pero no evita "password spraying" -- un atacante
        // desde una sola IP probando contraseñas comunes contra miles de
        // cuentas DISTINTAS, ninguna de las cuales individualmente supera el
        // balde de 10/min. RateLimiter::for() acepta devolver un array de
        // Limit; Laravel aplica el más restrictivo que se supere. Este
        // segundo Limit, por IP sola (sin combinar con `login`), actúa como
        // techo agregado: 30/min es un criterio propio de este lote, alto
        // para no afectar tráfico legítimo agregado (varias personas detrás
        // de la misma IP/NAT corporativa) pero suficiente para acotar el
        // volumen de spraying posible por minuto -- no está confirmado con
        // negocio.
        RateLimiter::for('login', function (Request $request) {
            // RN-181: mismo criterio de normalización que el limiter
            // 'password-recovery' -- evita que variar mayúsculas del mismo
            // login (username o email) abra baldes independientes.
            $normalizedLogin = Str::lower(trim((string) $request->input('login')));

            return [
                Limit::perMinute(10)->by($request->ip().'|'.$normalizedLogin),
                Limit::perMinute(30)->by($request->ip()),
            ];
        });

        // Mecanismo de invitación (reemplaza el registro público, limiter
        // 'register' eliminado junto con AuthController::register()): por
        // IP sola, mismo criterio que 'register' tenía -- evita que un mismo
        // origen agote invitaciones ajenas por fuerza bruta del token (40
        // caracteres, espacio enorme, pero igual se acota el volumen de
        // intentos/minuto como defensa en profundidad, mismo espíritu que
        // password-recovery). 5/min es un criterio propio de este lote, no
        // confirmado con negocio.
        // Spec 021 (T036; FR-025; research R9; Clarification 17): verificación
        // pública del certificado, sin CAPTCHA. 30/min y 300/h por IP; claves
        // distintas por ventana para que los dos baldes no compartan contador.
        // La IP vive solo en la caché del limitador, nunca en la base.
        // T042 H11: el 429 también lleva `no-store` y `noindex`, como el 200 y el 404.
        RateLimiter::for('certificate-verify', function (Request $request) {
            $tooMany = fn (Request $request, array $headers) => response()->json(
                ['message' => 'Demasiadas consultas de verificación. Espere un momento e intente de nuevo.'],
                429,
                [...$headers, 'Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex'],
            );

            return [
                Limit::perMinute(30)->by('minute|'.$request->ip())->response($tooMany),
                Limit::perHour(300)->by('hour|'.$request->ip())->response($tooMany),
            ];
        });

        RateLimiter::for('invitation-accept', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Solicitud de invitación (tarea 2 del mecanismo de invitación,
        // reemplaza el registro público): mismo criterio que
        // 'invitation-accept' -- por IP sola, 5/min, evita que un mismo
        // origen agote el endpoint público con solicitudes de spam/enumeración
        // masiva. Criterio propio de este lote, no confirmado con negocio.
        RateLimiter::for('invitation-request', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // CU-009 (recuperación de contraseña por autoservicio): mismo
        // patrón dual que 'login' -- los 3 endpoints (forgot/verify-code/
        // reset) comparten este único limiter a propósito, tratados como un
        // solo presupuesto de intentos por IP+correo (son pasos de una
        // misma operación). Limit #1 (5/min por IP+email) es la defensa
        // real contra fuerza bruta del código OTP de 6 dígitos -- RN-032
        // equivalente aquí sin contador persistido por código (ver aviso en
        // PasswordRecoveryController). Se usa 5, no 10 como en login: no
        // existe aquí un bloqueo binario tipo RN-033 que requiera dejar
        // margen para un intento adicional de verificación, así que puede
        // ser más estricto. Limit #2 (20/min por IP sola) es el mismo techo
        // agregado que 'login' aplica contra un atacante repartiendo
        // intentos entre muchos correos distintos desde el mismo origen --
        // más bajo que el de login (30) porque este flujo no tiene el
        // volumen legítimo de un login normal.
        // RN-181 (2026-08-08): la clave del Limit #1 se normalizaba con el
        // valor CRUDO de `email` -- dos requests con el mismo correo en
        // distinta capitalización abrían baldes INDEPENDIENTES, duplicando
        // de facto el presupuesto real de intentos (5/min por variación de
        // mayúsculas, no 5/min por correo). Se normaliza igual que el resto
        // de la capa de identidad (`Str::lower(trim(...))`) para que ambas
        // variaciones compartan el mismo balde.
        RateLimiter::for('password-recovery', function (Request $request) {
            $normalizedEmail = Str::lower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by($request->ip().'|'.$normalizedEmail),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        // Hallazgo Medio (especialista-seguridad, 2026-07-14): `POST
        // /admin/users/{user}/reset-password` (CU-006.9) dispara un correo
        // real (OTP) al usuario OBJETIVO sin ningún límite de tasa -- un
        // admin malicioso o con sesión comprometida podía spamear el buzón
        // del usuario objetivo, o "grief-ear" (invalidar) un reset de
        // autoservicio legítimo en curso reemplazando repetidamente el
        // código OTP vigente. Clave por actor+objetivo (no solo por IP,
        // como `login`/`password-recovery`): el actor ya está autenticado,
        // así que lo relevante es acotar cuántos resets puede disparar UN
        // admin contra UN mismo usuario objetivo por minuto, no el volumen
        // agregado de la IP. `$request->route('user')` puede devolver el
        // id crudo del parámetro de ruta o el modelo `User` ya resuelto
        // según el orden de la pipeline de middleware -- se normaliza a su
        // clave primaria en ambos casos para que la clave del limiter sea
        // estable. 5/min es un criterio propio de este lote, mismo orden de
        // magnitud que `password-recovery`, no confirmado con negocio.
        // Spec 010 (T033b, revisión de seguridad M2): crear, quitar y
        // "Notificar agendamiento" de una cita de recepción -- cada
        // notificación manda correos a terceros. Por usuario y cita (o
        // solicitud, al crear): 3/min y 10/hora; por usuario: 60/hora. Topes
        // propios de esta revisión, no confirmados con negocio. 429 con
        // mensaje en español; el frontend lee `Retry-After`.
        RateLimiter::for('reception-schedule-notify', function (Request $request) {
            $userId = $request->user()?->id ?? $request->ip();
            $schedule = $request->route('schedule');
            $unloadRequest = $request->route('unloadRequest');
            $target = $schedule !== null
                ? 's'.($schedule instanceof Model ? $schedule->getKey() : $schedule)
                : 'u'.($unloadRequest instanceof Model ? $unloadRequest->getKey() : $unloadRequest);
            $tooMany = fn (Request $request, array $headers) => response()->json([
                'message' => 'Demasiadas acciones sobre esta cita de recepción. Espere un momento e intente de nuevo.',
            ], 429, $headers);

            return [
                Limit::perMinute(3)->by("reception-schedule:{$userId}|{$target}")->response($tooMany),
                Limit::perHour(10)->by("reception-schedule-hour:{$userId}|{$target}")->response($tooMany),
                Limit::perHour(60)->by("reception-schedule-user:{$userId}")->response($tooMany),
            ];
        });

        RateLimiter::for('admin-password-reset', function (Request $request) {
            $targetUser = $request->route('user');
            $targetUserId = $targetUser instanceof User ? $targetUser->getKey() : $targetUser;

            return Limit::perMinute(5)->by($request->user()?->id.'|'.$targetUserId);
        });

        // Hallazgo Media (especialista-seguridad, Módulo Residuos,
        // 2026-07-16): `POST /admin/files` no tenía ningún límite de tasa --
        // más allá del tope de CANTIDAD por categoría/entidad ya impuesto por
        // FileController, un actor autenticado podía spamear cargas sin techo
        // agregado por minuto. Por usuario (ya pasó auth:sanctum, no hace
        // falta IP): 30/min es un criterio propio de este lote, alto para no
        // afectar ráfagas legítimas (ej. las 5 fotos del wizard casi
        // simultáneas), no confirmado con negocio.
        RateLimiter::for('files-upload', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?? $request->ip());
        });

        // Mismo hallazgo, `POST /admin/wastes/{waste}/treatment-approvals` --
        // evita que un actor spamee solicitudes de evaluación a volumen alto,
        // en profundidad junto al 422 de duplicado (ver
        // WasteTreatmentApprovalController::storeForWaste()). 10/min por
        // usuario, criterio propio de este lote.
        RateLimiter::for('treatment-approval-request', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Hallazgo M3 (especialista-seguridad, spec 004, 2026-11-04):
        // `POST /admin/wastes/{waste}/preapproved-source` copia la SDS del
        // preaprobado en cada llamada. Mismo patrón y tope que el de arriba:
        // 10/min por usuario, criterio propio, no confirmado con negocio.
        RateLimiter::for('preapproved-source-apply', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Hallazgo Alto (especialista-seguridad, 2026-08-11, Carga Masiva
        // de Generadores): a diferencia de todos los endpoints sensibles de
        // arriba, `POST /admin/generators/bulk-import` no tenía ningún
        // limiter dedicado -- puede crear hasta 1000 organizaciones+
        // usuarios ACTIVOS por request (ver `GeneratorBulkImportService::MAX_ROWS`).
        // 5/hora por actor es una operación de "carga masiva" ocasional, no
        // interactiva -- criterio propio de este lote, no confirmado con
        // negocio.
        //
        // Hallazgo #9 (2026-11-03): además, 10/hora por ORGANIZACIÓN, o un
        // tenant con N administradores tendría 5×N cargas por hora. También
        // criterio propio, no confirmado con negocio.
        RateLimiter::for('generator-bulk-import', function (Request $request) {
            $user = $request->user();

            return [
                Limit::perHour(5)->by('user:'.($user?->id ?? $request->ip())),
                Limit::perHour(10)->by('organization:'.($user?->tenant_organization_id ?? $request->ip())),
            ];
        });

        // Hallazgo #9 (2026-11-03): la plantilla se arma en cada descarga con
        // los catálogos vigentes (decenas de consultas); sin límite era una
        // forma barata de cargar el servidor.
        RateLimiter::for('generator-bulk-import-template', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Spec 001 (FR-023, contrato): cada corrección del correo de un
        // administrador invitado reenvía una invitación; 20 por hora por
        // usuario evita usarla para enviar correos en masa.
        // Revisión de seguridad H4 (T041): además, 20 por hora por
        // ORGANIZACIÓN (mismo esquema que `generator-bulk-import`), o un
        // tenant con N administradores tendría 20×N correos por hora. Todo el
        // staff de EcoLink comparte la clave `staff`.
        RateLimiter::for('bulk-import-invited-email', function (Request $request) {
            $user = $request->user();
            $organizationKey = $user?->isPlatformStaff() ? 'staff' : ($user?->tenant_organization_id ?? $request->ip());

            return [
                Limit::perHour(20)->by('user:'.($user?->id ?? $request->ip())),
                Limit::perHour(20)->by('organization:'.$organizationKey),
            ];
        });

        // Mismo criterio que `generator-bulk-import` de arriba -- `POST
        // /admin/wastes/bulk-import` puede crear hasta 1000 residuos por
        // request (ver `WasteBulkImportService::MAX_ROWS`), operación
        // ocasional, no interactiva.
        //
        // Hallazgo #9 de la carga de Generadores (2026-11-03), aplicado aquí
        // por la spec 003 (research R7): además, 10/hora por ORGANIZACIÓN del
        // actor. Criterio propio, no confirmado con negocio.
        RateLimiter::for('waste-bulk-import', function (Request $request) {
            $user = $request->user();

            return [
                Limit::perHour(5)->by('user:'.($user?->id ?? $request->ip())),
                Limit::perHour(10)->by('organization:'.($user?->tenant_organization_id ?? $request->ip())),
            ];
        });

        // Hallazgo #9 de la carga de Generadores (2026-11-03), aplicado a
        // Residuos por la spec 003-carga-masiva-residuos-excel (research R7):
        // la plantilla se arma en cada descarga con las sedes y los catálogos
        // vigentes. Mismo criterio que `generator-bulk-import-template`.
        RateLimiter::for('waste-bulk-import-template', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });

        // Spec 020 H1 (revisión de seguridad T047, research R13): límites
        // propios de la distribución de pesos, además de los 300/min de toda
        // la API. La carga de la plantilla lee un .xlsx de hasta 2 MB: 10/min
        // por usuario y 30/min por organización (todos sus usuarios); el 429
        // sale antes del controlador, así que no deja fila en
        // `weight_distribution_imports`. La plantilla se arma en cada descarga
        // (10/min), "Solicitar distribución" prepara de forma síncrona (10/min)
        // y anular despacha la preparación de una nueva (10/min). Criterio
        // propio, no confirmado con negocio.
        RateLimiter::for('weight-distribution-import', function (Request $request) {
            $user = $request->user();

            return [
                Limit::perMinute(10)->by('user:'.($user?->id ?? $request->ip())),
                Limit::perMinute(30)->by('organization:'.($user?->tenant_organization_id ?? 'user:'.($user?->id ?? $request->ip()))),
            ];
        });

        foreach (['weight-distribution-template', 'weight-distribution-request'] as $limiter) {
            RateLimiter::for($limiter, fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?? $request->ip()));
        }

        // T058 A4: anular, además, 30/min por organización (como la importación).
        RateLimiter::for('weight-distribution-annul', function (Request $request) {
            $user = $request->user();

            return [
                Limit::perMinute(10)->by('user:'.($user?->id ?? $request->ip())),
                Limit::perMinute(30)->by('organization:'.($user?->tenant_organization_id ?? 'user:'.($user?->id ?? $request->ip()))),
            ];
        });

        // Spec 012b (contracts "Nuevos rate limiters"): protegen el endpoint
        // por usuario, aparte del throttle global de Nominatim (R3) y de la
        // cuota del proveedor (503). 429 de Laravel.
        // M2 (revisión de seguridad 2026-11-10): además, un tope DIARIO por
        // organización (`GeoDailyQuota`, 503 "intente mañana", FR-022).
        RateLimiter::for('geocoding-suggest', fn (Request $request) => [
            Limit::perMinute(10)->by('geo-suggest:'.($request->user()?->id ?? $request->ip())),
            // B1: por minuto y por organización (todos sus usuarios).
            Limit::perMinute((int) config('services.geo.geocoding_per_minute_per_org', 30))
                ->by('geo-suggest-org:'.($request->user()?->tenant_organization_id ?? 'user:'.($request->user()?->id ?? $request->ip()))),
            GeoDailyQuota::limit(GeoDailyQuota::GEOCODING, $request),
        ]);
        // Revisión 2026-11-10: `GET branches/{id}/location` puede geocodificar
        // el centro del municipio; mismo tope por organización que el buscador.
        RateLimiter::for('branch-location-show', fn (Request $request) => Limit::perMinute((int) config('services.geo.geocoding_per_minute_per_org', 30))
            ->by('geo-location-show-org:'.($request->user()?->tenant_organization_id ?? 'user:'.($request->user()?->id ?? $request->ip()))));
        // Revisión 2026-11-10: en `route-optimization` y `route-km` solo queda
        // el tope por minuto. El cupo DIARIO lo cobra el controlador después
        // de validar disponibilidad y elegibilidad (`GeoDailyQuota::consumeForRequest`),
        // así un 422 o un 503 (sin clave, breaker abierto) no lo gasta.
        RateLimiter::for('route-optimization', fn (Request $request) => Limit::perMinute(6)->by('route-opt:'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('route-km', fn (Request $request) => Limit::perMinute(12)->by('route-km:'.($request->user()?->id ?? $request->ip())));
        // M3 (revisión de seguridad 2026-11-10): confirmar una ubicación
        // recalcula km de recorridos (también de otras organizaciones).
        RateLimiter::for('branch-location-confirm', fn (Request $request) => Limit::perMinute((int) config('services.geo.confirm_per_minute', 20))
            ->by('geo-confirm:'.($request->user()?->id ?? $request->ip())));
        // Spec 013 (research R3.8, R5.6, T034): firmas del manifiesto (cada una
        // procesa una imagen) y reenvíos del correo (manda correos a terceros).
        RateLimiter::for('manifest-signatures', fn (Request $request) => Limit::perMinute(20)
            ->by('manifest-signatures:'.($request->user()?->id ?? $request->ip()))
            ->response(fn (Request $request, array $headers) => response()->json(['message' => 'Demasiadas firmas seguidas. Espere un momento e intente de nuevo.'], 429, $headers)));
        // Spec 026 (revisión de seguridad R5): escrituras del diseño de áreas
        // de almacenamiento, 60 por minuto por usuario.
        RateLimiter::for('storage-layout-write', fn (Request $request) => Limit::perMinute(60)
            ->by('storage-layout-write:'.($request->user()?->id ?? $request->ip())));

        // Spec 027 (contracts): movimientos del inventario, como el diseño de la 026.
        RateLimiter::for('storage-inventory-write', fn (Request $request) => Limit::perMinute(60)
            ->by('storage-inventory-write:'.($request->user()?->id ?? $request->ip())));

        // Spec 027 (revisión B2): el buscador del inventario.
        RateLimiter::for('storage-inventory-search', fn (Request $request) => Limit::perMinute(30)
            ->by('storage-inventory-search:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('manifest-resend', fn (Request $request) => Limit::perMinute(6)
            ->by('manifest-resend:'.($request->user()?->id ?? $request->ip()))
            ->response(fn (Request $request, array $headers) => response()->json(['message' => 'Espere un momento antes de reenviar.'], 429, $headers)));

        // Spec 017 (T034, aclaración 21): recalcular el resumen de Inicio
        // (`refresh=1`) pasa por todas las tarjetas; sin `refresh` se sirve de
        // la caché y no gasta este balde.
        RateLimiter::for('home-summary-refresh', fn (Request $request) => $request->boolean('refresh')
            ? Limit::perMinute(10)->by('home-summary-refresh:'.($request->user()?->id ?? $request->ip()))
                ->response(fn (Request $request, array $headers) => response()->json(['message' => 'Ya actualizó el resumen varias veces. Espere un momento e intente de nuevo.'], 429, $headers))
            : Limit::none());
        // Spec 017 (T034, aclaración 21, hallazgo de la revisión T033): tope
        // general de la API autenticada, por usuario (IP si no hay sesión).
        RateLimiter::for('api-authenticated', fn (Request $request) => Limit::perMinute(300)
            ->by('api-authenticated:'.($request->user()?->id ?? $request->ip())));
        // Spec 022 (FR-017, research R6): la campana consulta cada 60 s por
        // pestaña visible; 60/min por usuario deja margen a varias pestañas y
        // a las acciones del panel sin afectar el resto de la API.
        RateLimiter::for('inbox', fn (Request $request) => Limit::perMinute(60)
            ->by('inbox:'.($request->user()?->id ?? $request->ip())));
    }
}
