<?php

use App\Http\Controllers\Api\Admin\BranchController;
use App\Http\Controllers\Api\Admin\BranchGeolocationBatchController;
use App\Http\Controllers\Api\Admin\BranchGeolocationController;
use App\Http\Controllers\Api\Admin\BranchLocationController;
use App\Http\Controllers\Api\Admin\BranchTreatmentController;
use App\Http\Controllers\Api\Admin\BranchTypeController;
use App\Http\Controllers\Api\Admin\BranchWasteController;
use App\Http\Controllers\Api\Admin\BusinessRoleController;
use App\Http\Controllers\Api\Admin\CancellationReasonController;
use App\Http\Controllers\Api\Admin\CertificateController;
use App\Http\Controllers\Api\Admin\CollectionRouteController;
use App\Http\Controllers\Api\Admin\CollectionStopQuantityController;
use App\Http\Controllers\Api\Admin\ConciliationController;
use App\Http\Controllers\Api\Admin\ContactController;
use App\Http\Controllers\Api\Admin\CountryController;
use App\Http\Controllers\Api\Admin\DepartmentController;
use App\Http\Controllers\Api\Admin\FileController;
use App\Http\Controllers\Api\Admin\GenerationFrequencyController;
use App\Http\Controllers\Api\Admin\GeneratorBulkImportController;
use App\Http\Controllers\Api\Admin\GeneratorBulkImportInvitedEmailController;
use App\Http\Controllers\Api\Admin\GeneratorGestorRelationshipController;
use App\Http\Controllers\Api\Admin\GeneratorSubgestorRelationshipController;
use App\Http\Controllers\Api\Admin\GeocodingController;
use App\Http\Controllers\Api\Admin\GestorCarrierAuthorizationController;
use App\Http\Controllers\Api\Admin\HazardCharacteristicController;
use App\Http\Controllers\Api\Admin\HomeSummaryController;
use App\Http\Controllers\Api\Admin\LinkedOrganizationController;
use App\Http\Controllers\Api\Admin\LocalityController;
use App\Http\Controllers\Api\Admin\MailHistoryController;
use App\Http\Controllers\Api\Admin\ManifestLoadController;
use App\Http\Controllers\Api\Admin\ManifestUnloadController;
use App\Http\Controllers\Api\Admin\MeasurementUnitController;
use App\Http\Controllers\Api\Admin\MunicipalityController;
use App\Http\Controllers\Api\Admin\MyNotificationsController;
use App\Http\Controllers\Api\Admin\NotificationEventController;
use App\Http\Controllers\Api\Admin\OrganizationalAreaController;
use App\Http\Controllers\Api\Admin\OrganizationController;
use App\Http\Controllers\Api\Admin\OrganizationStatusController;
use App\Http\Controllers\Api\Admin\PackagingConditionController;
use App\Http\Controllers\Api\Admin\PackagingTypeController;
use App\Http\Controllers\Api\Admin\PermissionController;
use App\Http\Controllers\Api\Admin\PhysicalStateController;
use App\Http\Controllers\Api\Admin\PlantReceptionScheduleController;
use App\Http\Controllers\Api\Admin\PreapprovedWasteController;
use App\Http\Controllers\Api\Admin\ReceptionGroupHandlingController;
use App\Http\Controllers\Api\Admin\RespelStatusController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\ServiceRequestController;
use App\Http\Controllers\Api\Admin\SidebarModuleController;
use App\Http\Controllers\Api\Admin\StorageInventoryController;
use App\Http\Controllers\Api\Admin\StorageLayoutController;
use App\Http\Controllers\Api\Admin\SubgestorGestorRelationshipController;
use App\Http\Controllers\Api\Admin\ThirdPartyCertificateController;
use App\Http\Controllers\Api\Admin\TransportPersonnelController;
use App\Http\Controllers\Api\Admin\TransportRouteController;
use App\Http\Controllers\Api\Admin\TransportScheduleController;
use App\Http\Controllers\Api\Admin\TreatmentController;
use App\Http\Controllers\Api\Admin\TreatmentExecutionController;
use App\Http\Controllers\Api\Admin\UnCodeController;
use App\Http\Controllers\Api\Admin\UnloadReceptionController;
use App\Http\Controllers\Api\Admin\UnloadRequestController;
use App\Http\Controllers\Api\Admin\UserManagementController;
use App\Http\Controllers\Api\Admin\VehicleController;
use App\Http\Controllers\Api\Admin\VehicleTypeController;
use App\Http\Controllers\Api\Admin\WasteBulkImportController;
use App\Http\Controllers\Api\Admin\WasteCategoryController;
use App\Http\Controllers\Api\Admin\WasteController;
use App\Http\Controllers\Api\Admin\WasteEvaluationRequestController;
use App\Http\Controllers\Api\Admin\WasteOperationalStatusController;
use App\Http\Controllers\Api\Admin\WastePreapprovedSourceController;
use App\Http\Controllers\Api\Admin\WasteQuantityController;
use App\Http\Controllers\Api\Admin\WasteStreamController;
use App\Http\Controllers\Api\Admin\WasteTreatmentApprovalController;
use App\Http\Controllers\Api\Admin\WasteTypeController;
use App\Http\Controllers\Api\Admin\WeightDistributionController;
use App\Http\Controllers\Api\Admin\WorkflowController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\InvitationRequestController;
use App\Http\Controllers\Api\PasswordRecoveryController;
use App\Http\Controllers\Api\Public\CertificateVerificationController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// RN-181: login y aceptación de invitación son públicos; el resto exige
// sesión Sanctum (cookie web o token Bearer móvil, según cómo se autenticó
// el cliente).
//
// Mecanismo de invitación (reemplaza el registro público): `POST /register`
// se ELIMINÓ -- ya no existe alta pública de usuarios. `POST
// /invitations/accept` es el nuevo punto de entrada público, pero requiere
// una invitación previa emitida por un admin (o el comando de consola
// `user:create-admin` para el primer usuario) -- no es alta libre.
//
// Hallazgo CRÍTICO (especialista-seguridad, 2026-07-13): /login lleva rate
// limiting dedicado (ver AppServiceProvider::configureRateLimiting()) -- sin
// él, quedaba abierto a fuerza bruta distribuida y DoS por costo de bcrypt.
// Mismo criterio aplicado a `invitation-accept` desde su creación.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::post('/invitations/accept', [InvitationController::class, 'accept'])->middleware('throttle:invitation-accept');

// Solicitud de invitación (tarea 2 del mecanismo de invitación, reemplaza el
// registro público): formulario público donde alguien pide acceso, revisado
// después por un ADMINISTRADOR vía admin/invitation-requests/*.
Route::post('/invitation-requests', [InvitationRequestController::class, 'store'])->middleware('throttle:invitation-request');

// CU-009 (recorte MVP): recuperación de contraseña por autoservicio, sin
// sesión -- los 3 pasos comparten el limiter `password-recovery` a
// propósito (se tratan como un solo presupuesto de intentos por IP+correo,
// ver AppServiceProvider::configureRateLimiting()).
Route::post('/password/forgot', [PasswordRecoveryController::class, 'forgot'])->middleware('throttle:password-recovery');
Route::post('/password/verify-code', [PasswordRecoveryController::class, 'verifyCode'])->middleware('throttle:password-recovery');
Route::post('/password/reset', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:password-recovery');

// Spec 021 (T036; contracts §9; FR-023 a FR-025; research R9): verificación
// pública del certificado por el token del QR. Primer endpoint de lectura
// público: fuera de `auth:sanctum` y de `throttle:api-authenticated`, con su
// propio limitador por IP (`certificate-verify`) y sin el middleware
// stateful de Sanctum (no abre sesión ni deja cookies XSRF/sesión).
// T042 H11: acepta cualquier token (con barras o puntos) para que todo
// token inválido dé el mismo 404 del controlador.
Route::get('/public/certificates/verify/{token}', [CertificateVerificationController::class, 'show'])
    ->where('token', '.*')
    ->middleware('throttle:certificate-verify')
    ->withoutMiddleware([EnsureFrontendRequestsAreStateful::class])
    ->name('public.certificates.verify');

// Hallazgo Alto (especialista-seguridad, 2026-07-13): `active` corta con
// 403 si la sesión pertenece a una cuenta bloqueada/inactiva -- ver
// EnsureUserIsActive. Corre para TODO el grupo (incluye logout/me/password),
// no solo Admin/*.
// Spec 017 (T034, aclaración 21): tope general de 300/min por usuario.
Route::middleware(['auth:sanctum', 'active', 'throttle:api-authenticated'])->group(function () {
    // Cambio de contraseña obligatorio en el primer login (confirmado por
    // el usuario, 2026-08-11): estas 3 rutas quedan explícitamente
    // nombradas para que `EnsureUserIsActive` las deje pasar aunque
    // `must_change_password` esté en true -- ver docblock del middleware.
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/user', [AuthController::class, 'me'])->name('user.me');
    Route::put('/password', [AuthController::class, 'changePassword'])->name('password.update');

    // CU-006/007/008 (Gestionar Usuarios/Roles/Permisos) -- gateadas por
    // Policy (App\Policies), que a su vez delega en User::hasPermission().
    // AVISO: sin prefijo `/api/v1/` -- las specs fuente lo usan, pero el
    // resto de la app (rutas de arriba) no versiona todavía; se sigue la
    // convención ya establecida en vez de introducir una inconsistencia.
    Route::prefix('admin')->name('admin.')->group(function () {
        // Spec 017 (T003, contracts/api.md): resumen de pendientes de Inicio.
        Route::get('home-summary', HomeSummaryController::class)->name('home-summary')->middleware('throttle:home-summary-refresh');

        // Spec 022 (contracts/api.md, research R6): bandeja del usuario
        // autenticado. Limitador propio `inbox` (60/min por usuario), dentro
        // del general de 300/min (FR-017).
        Route::middleware('throttle:inbox')->prefix('me/notifications')->name('me.notifications.')->group(function () {
            Route::get('summary', [MyNotificationsController::class, 'summary'])->name('summary');
            Route::get('/', [MyNotificationsController::class, 'index'])->name('index');
            Route::post('read-all', [MyNotificationsController::class, 'readAll'])->name('read-all');
            Route::patch('{uuid}', [MyNotificationsController::class, 'update'])->name('update');
        });

        // Spec 023 (contracts/api.md, research R6–R8): administración de la
        // bandeja de los avisos, solo staff ADMINISTRADOR (404 para el resto).
        Route::prefix('notification-events')->name('notification-events.')->group(function () {
            Route::get('/', [NotificationEventController::class, 'index'])->name('index');
            Route::get('{code}', [NotificationEventController::class, 'show'])->name('show');
            Route::put('{code}', [NotificationEventController::class, 'update'])->name('update');
            Route::post('{code}/preview', [NotificationEventController::class, 'preview'])->name('preview');
            // Limitador de la prueba dentro del controlador, después de autorizar (404 primero).
            Route::post('{code}/test', [NotificationEventController::class, 'test'])->name('test');
            Route::get('{code}/versions', [NotificationEventController::class, 'versions'])->name('versions');
            Route::post('{code}/versions/{version}/restore', [NotificationEventController::class, 'restore'])->name('restore');
        });

        // Spec 024 (contracts/api.md, research R4, R5, R7): historial de
        // correos con evidencia de envío, solo staff ADMINISTRADOR (404 para
        // el resto). Limitadores de reenvío y exportación dentro del
        // controlador, después de autorizar (404 primero).
        Route::prefix('mail-history')->name('mail-history.')->group(function () {
            Route::get('/', [MailHistoryController::class, 'index'])->name('index');
            Route::get('export', [MailHistoryController::class, 'export'])->name('export');
            Route::get('{uuid}', [MailHistoryController::class, 'show'])->name('show');
            Route::get('{uuid}/html', [MailHistoryController::class, 'html'])->name('html');
            Route::post('{uuid}/resend', [MailHistoryController::class, 'resend'])->name('resend');
        });

        Route::get('users', [UserManagementController::class, 'index'])->name('users.index');
        Route::post('users', [UserManagementController::class, 'store'])->name('users.store');
        Route::get('users/{user}', [UserManagementController::class, 'show'])->name('users.show');
        Route::put('users/{user}', [UserManagementController::class, 'update'])->name('users.update');
        Route::post('users/{user}/activate', [UserManagementController::class, 'activate'])->name('users.activate');
        Route::post('users/{user}/deactivate', [UserManagementController::class, 'deactivate'])->name('users.deactivate');
        Route::post('users/{user}/resend-invitation', [UserManagementController::class, 'resendInvitation'])->name('users.resend-invitation');
        // Hallazgo Medio (especialista-seguridad, 2026-07-14): sin
        // throttle, un admin podía spamear el correo OTP del usuario
        // objetivo o invalidar repetidamente un reset de autoservicio en
        // curso -- ver AppServiceProvider::configureRateLimiting().
        Route::post('users/{user}/reset-password', [UserManagementController::class, 'resetPassword'])->name('users.reset-password')->middleware('throttle:admin-password-reset');
        Route::get('users/{user}/activity', [UserManagementController::class, 'activity'])->name('users.activity');
        Route::post('users/{user}/roles/{role}/revoke', [UserManagementController::class, 'revokeRole'])->name('users.roles.revoke');

        Route::get('invitation-requests', [InvitationRequestController::class, 'index'])->name('invitation-requests.index');
        Route::post('invitation-requests/{invitationRequest}/approve', [InvitationRequestController::class, 'approve'])->name('invitation-requests.approve');
        Route::post('invitation-requests/{invitationRequest}/reject', [InvitationRequestController::class, 'reject'])->name('invitation-requests.reject');

        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
        Route::get('roles/{role}', [RoleController::class, 'show'])->name('roles.show');
        Route::put('roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::delete('roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
        Route::post('roles/{role}/activate', [RoleController::class, 'activate'])->name('roles.activate');
        Route::post('roles/{role}/deactivate', [RoleController::class, 'deactivate'])->name('roles.deactivate');
        Route::post('roles/{role}/assign', [RoleController::class, 'assignToUser'])->name('roles.assign');
        Route::get('roles/{role}/users', [RoleController::class, 'users'])->name('roles.users');
        Route::get('roles/{role}/activity', [RoleController::class, 'activity'])->name('roles.activity');

        Route::get('permissions', [PermissionController::class, 'index'])->name('permissions.index');
        // `matrix-by-module` debe ir ANTES de `{permission}` -- si no, Laravel
        // intenta resolver "matrix-by-module" como route-model-binding de un
        // id de permiso y la ruta nunca hace match.
        Route::get('permissions/matrix-by-module', [PermissionController::class, 'matrixByModule'])->name('permissions.matrix-by-module');
        Route::get('permissions/{permission}', [PermissionController::class, 'show'])->name('permissions.show');
        Route::get('permissions/{permission}/roles', [PermissionController::class, 'roles'])->name('permissions.roles');
        Route::get('permissions/{permission}/users', [PermissionController::class, 'users'])->name('permissions.users');
        Route::get('permissions/{permission}/activity', [PermissionController::class, 'activity'])->name('permissions.activity');
        Route::post('permissions/{permission}/assign', [PermissionController::class, 'assignToRole'])->name('permissions.assign');
        Route::post('permissions/{permission}/revoke', [PermissionController::class, 'revokeFromRole'])->name('permissions.revoke');

        // Primer módulo real del dominio Residuos: catálogos "Corrientes de
        // Residuos" (Y/A) y "Códigos UN" -- independientes entre sí (ver
        // WasteStreamController/UnCodeController). `import` va ANTES de
        // `{wasteStream}`/`{unCode}` -- mismo criterio ya aplicado con
        // `permissions/matrix-by-module` (evita colisión de route-model-binding).
        Route::post('waste-streams/import', [WasteStreamController::class, 'import'])->name('waste-streams.import');
        Route::get('waste-streams', [WasteStreamController::class, 'index'])->name('waste-streams.index');
        Route::post('waste-streams', [WasteStreamController::class, 'store'])->name('waste-streams.store');
        Route::get('waste-streams/{wasteStream}', [WasteStreamController::class, 'show'])->name('waste-streams.show');
        Route::put('waste-streams/{wasteStream}', [WasteStreamController::class, 'update'])->name('waste-streams.update');
        Route::post('waste-streams/{wasteStream}/activate', [WasteStreamController::class, 'activate'])->name('waste-streams.activate');
        Route::post('waste-streams/{wasteStream}/deactivate', [WasteStreamController::class, 'deactivate'])->name('waste-streams.deactivate');

        Route::post('un-codes/import', [UnCodeController::class, 'import'])->name('un-codes.import');
        Route::get('un-codes', [UnCodeController::class, 'index'])->name('un-codes.index');
        Route::post('un-codes', [UnCodeController::class, 'store'])->name('un-codes.store');
        Route::get('un-codes/{unCode}', [UnCodeController::class, 'show'])->name('un-codes.show');
        Route::put('un-codes/{unCode}', [UnCodeController::class, 'update'])->name('un-codes.update');
        Route::post('un-codes/{unCode}/activate', [UnCodeController::class, 'activate'])->name('un-codes.activate');
        Route::post('un-codes/{unCode}/deactivate', [UnCodeController::class, 'deactivate'])->name('un-codes.deactivate');

        // Batch 1/3 de Catálogos Maestros: geografía en cascada (D-P01) +
        // Tipos de Sede + Áreas Organizacionales. Los 4 catálogos geográficos
        // (`countries`/`departments`/`municipalities`/`localities`) son de
        // solo lectura (sin store/update, ver docblock de cada controller) --
        // `branch-types` y `organizational-areas` sí tienen CRUD completo.
        Route::get('countries', [CountryController::class, 'index'])->name('countries.index');
        Route::get('countries/{country}', [CountryController::class, 'show'])->name('countries.show');
        Route::post('countries/{country}/activate', [CountryController::class, 'activate'])->name('countries.activate');
        Route::post('countries/{country}/deactivate', [CountryController::class, 'deactivate'])->name('countries.deactivate');

        Route::get('departments', [DepartmentController::class, 'index'])->name('departments.index');
        Route::get('departments/{department}', [DepartmentController::class, 'show'])->name('departments.show');
        Route::post('departments/{department}/activate', [DepartmentController::class, 'activate'])->name('departments.activate');
        Route::post('departments/{department}/deactivate', [DepartmentController::class, 'deactivate'])->name('departments.deactivate');

        Route::get('municipalities', [MunicipalityController::class, 'index'])->name('municipalities.index');
        Route::get('municipalities/{municipality}', [MunicipalityController::class, 'show'])->name('municipalities.show');
        Route::post('municipalities/{municipality}/activate', [MunicipalityController::class, 'activate'])->name('municipalities.activate');
        Route::post('municipalities/{municipality}/deactivate', [MunicipalityController::class, 'deactivate'])->name('municipalities.deactivate');

        Route::get('localities', [LocalityController::class, 'index'])->name('localities.index');
        Route::get('localities/{locality}', [LocalityController::class, 'show'])->name('localities.show');
        Route::post('localities/{locality}/activate', [LocalityController::class, 'activate'])->name('localities.activate');
        Route::post('localities/{locality}/deactivate', [LocalityController::class, 'deactivate'])->name('localities.deactivate');

        Route::get('branch-types', [BranchTypeController::class, 'index'])->name('branch-types.index');
        Route::post('branch-types', [BranchTypeController::class, 'store'])->name('branch-types.store');
        Route::get('branch-types/{branchType}', [BranchTypeController::class, 'show'])->name('branch-types.show');
        Route::put('branch-types/{branchType}', [BranchTypeController::class, 'update'])->name('branch-types.update');
        Route::post('branch-types/{branchType}/activate', [BranchTypeController::class, 'activate'])->name('branch-types.activate');
        Route::post('branch-types/{branchType}/deactivate', [BranchTypeController::class, 'deactivate'])->name('branch-types.deactivate');

        Route::get('organizational-areas', [OrganizationalAreaController::class, 'index'])->name('organizational-areas.index');
        Route::post('organizational-areas', [OrganizationalAreaController::class, 'store'])->name('organizational-areas.store');
        Route::get('organizational-areas/{organizationalArea}', [OrganizationalAreaController::class, 'show'])->name('organizational-areas.show');
        Route::put('organizational-areas/{organizationalArea}', [OrganizationalAreaController::class, 'update'])->name('organizational-areas.update');
        Route::post('organizational-areas/{organizationalArea}/activate', [OrganizationalAreaController::class, 'activate'])->name('organizational-areas.activate');
        Route::post('organizational-areas/{organizationalArea}/deactivate', [OrganizationalAreaController::class, 'deactivate'])->name('organizational-areas.deactivate');

        // Batch 2/3 de Catálogos Maestros (RESPEL): 3 catálogos globales
        // nuevos relacionados con residuos peligrosos -- CRUD completo,
        // mismo patrón exacto que branch-types/organizational-areas (sin
        // tenant scoping, sin import CSV).
        Route::get('hazard-characteristics', [HazardCharacteristicController::class, 'index'])->name('hazard-characteristics.index');
        Route::post('hazard-characteristics', [HazardCharacteristicController::class, 'store'])->name('hazard-characteristics.store');
        Route::get('hazard-characteristics/{hazardCharacteristic}', [HazardCharacteristicController::class, 'show'])->name('hazard-characteristics.show');
        Route::put('hazard-characteristics/{hazardCharacteristic}', [HazardCharacteristicController::class, 'update'])->name('hazard-characteristics.update');
        Route::post('hazard-characteristics/{hazardCharacteristic}/activate', [HazardCharacteristicController::class, 'activate'])->name('hazard-characteristics.activate');
        Route::post('hazard-characteristics/{hazardCharacteristic}/deactivate', [HazardCharacteristicController::class, 'deactivate'])->name('hazard-characteristics.deactivate');

        Route::get('waste-categories', [WasteCategoryController::class, 'index'])->name('waste-categories.index');
        Route::post('waste-categories', [WasteCategoryController::class, 'store'])->name('waste-categories.store');
        Route::get('waste-categories/{wasteCategory}', [WasteCategoryController::class, 'show'])->name('waste-categories.show');
        Route::put('waste-categories/{wasteCategory}', [WasteCategoryController::class, 'update'])->name('waste-categories.update');
        Route::post('waste-categories/{wasteCategory}/activate', [WasteCategoryController::class, 'activate'])->name('waste-categories.activate');
        Route::post('waste-categories/{wasteCategory}/deactivate', [WasteCategoryController::class, 'deactivate'])->name('waste-categories.deactivate');

        Route::get('physical-states', [PhysicalStateController::class, 'index'])->name('physical-states.index');
        Route::post('physical-states', [PhysicalStateController::class, 'store'])->name('physical-states.store');
        Route::get('physical-states/{physicalState}', [PhysicalStateController::class, 'show'])->name('physical-states.show');
        Route::put('physical-states/{physicalState}', [PhysicalStateController::class, 'update'])->name('physical-states.update');
        Route::post('physical-states/{physicalState}/activate', [PhysicalStateController::class, 'activate'])->name('physical-states.activate');
        Route::post('physical-states/{physicalState}/deactivate', [PhysicalStateController::class, 'deactivate'])->name('physical-states.deactivate');

        // Batch 3/3 (último) de Catálogos Maestros: `packaging-types` tiene
        // datos REALES confirmados (29 valores); `packaging-conditions` y
        // `vehicle-types` son PROVISIONALES, sin fuente de negocio
        // confirmada (ver AVISO en sus seeders/migraciones). CRUD completo,
        // mismo patrón exacto que hazard-characteristics/waste-categories.
        Route::get('packaging-types', [PackagingTypeController::class, 'index'])->name('packaging-types.index');
        Route::post('packaging-types', [PackagingTypeController::class, 'store'])->name('packaging-types.store');
        Route::get('packaging-types/{packagingType}', [PackagingTypeController::class, 'show'])->name('packaging-types.show');
        Route::put('packaging-types/{packagingType}', [PackagingTypeController::class, 'update'])->name('packaging-types.update');
        Route::post('packaging-types/{packagingType}/activate', [PackagingTypeController::class, 'activate'])->name('packaging-types.activate');
        Route::post('packaging-types/{packagingType}/deactivate', [PackagingTypeController::class, 'deactivate'])->name('packaging-types.deactivate');

        Route::get('packaging-conditions', [PackagingConditionController::class, 'index'])->name('packaging-conditions.index');
        Route::post('packaging-conditions', [PackagingConditionController::class, 'store'])->name('packaging-conditions.store');
        Route::get('packaging-conditions/{packagingCondition}', [PackagingConditionController::class, 'show'])->name('packaging-conditions.show');
        Route::put('packaging-conditions/{packagingCondition}', [PackagingConditionController::class, 'update'])->name('packaging-conditions.update');
        Route::post('packaging-conditions/{packagingCondition}/activate', [PackagingConditionController::class, 'activate'])->name('packaging-conditions.activate');
        Route::post('packaging-conditions/{packagingCondition}/deactivate', [PackagingConditionController::class, 'deactivate'])->name('packaging-conditions.deactivate');

        Route::get('vehicle-types', [VehicleTypeController::class, 'index'])->name('vehicle-types.index');
        Route::post('vehicle-types', [VehicleTypeController::class, 'store'])->name('vehicle-types.store');
        Route::get('vehicle-types/{vehicleType}', [VehicleTypeController::class, 'show'])->name('vehicle-types.show');
        Route::put('vehicle-types/{vehicleType}', [VehicleTypeController::class, 'update'])->name('vehicle-types.update');
        Route::post('vehicle-types/{vehicleType}/activate', [VehicleTypeController::class, 'activate'])->name('vehicle-types.activate');
        Route::post('vehicle-types/{vehicleType}/deactivate', [VehicleTypeController::class, 'deactivate'])->name('vehicle-types.deactivate');

        // CRUD de Organizaciones vs. Figma -- exclusivo de platform staff
        // (OrganizationController::isPlatformStaff(), sin Policy de modelo).
        // `organizations/search` y `organizations/contacts/search` van ANTES
        // de `organizations/{organization}` -- mismo criterio que
        // `permissions/matrix-by-module` (evita colisión de
        // route-model-binding).
        Route::get('organizations/search', [OrganizationController::class, 'search'])->name('organizations.search');
        Route::get('organizations/contacts/search', [OrganizationController::class, 'searchContacts'])->name('organizations.contacts.search');
        Route::get('organizations', [OrganizationController::class, 'index'])->name('organizations.index');
        Route::post('organizations', [OrganizationController::class, 'store'])->name('organizations.store');
        Route::get('organizations/{organization}', [OrganizationController::class, 'show'])->name('organizations.show');
        Route::put('organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
        Route::post('organizations/{organization}/activate', [OrganizationController::class, 'activate'])->name('organizations.activate');
        Route::post('organizations/{organization}/deactivate', [OrganizationController::class, 'deactivate'])->name('organizations.deactivate');
        Route::get('organizations/{organization}/branches', [OrganizationController::class, 'branches'])->name('organizations.branches');
        // D-P02 / L-08: reemplaza la ruta vieja `organizations/{organization}/people`
        // (apuntaba a OrganizationController::people(), basado en la FK 1:1
        // `people.organization_id`) -- ahora apunta a contacts(), basado en
        // el pivote N:N `organization_contacts`.
        Route::get('organizations/{organization}/contacts', [OrganizationController::class, 'contacts'])->name('organizations.contacts');
        Route::post('organizations/{organization}/contacts', [OrganizationController::class, 'storeContact'])->name('organizations.contacts.store');
        Route::put('organizations/{organization}/contacts/{organizationContact}', [OrganizationController::class, 'updateContact'])->name('organizations.contacts.update');
        Route::post('organizations/{organization}/contacts/{organizationContact}/revoke', [OrganizationController::class, 'revokeContact'])->name('organizations.contacts.revoke');
        Route::get('organizations/{organization}/users', [OrganizationController::class, 'users'])->name('organizations.users');
        Route::get('organizations/{organization}/activity', [OrganizationController::class, 'activity'])->name('organizations.activity');
        Route::post('organizations/{organization}/business-roles/{businessRole}/assign', [OrganizationController::class, 'assignBusinessRole'])->name('organizations.business-roles.assign');
        Route::post('organizations/{organization}/business-roles/{businessRole}/revoke', [OrganizationController::class, 'revokeBusinessRole'])->name('organizations.business-roles.revoke');
        // Cambio explícito de cuál business_role activo es el "primario"
        // (panel admin, checkboxes de tipos de organización) -- ver
        // Organization::setPrimaryBusinessRole().
        Route::post('organizations/{organization}/business-roles/{businessRole}/set-primary', [OrganizationController::class, 'setPrimaryBusinessRole'])->name('organizations.business-roles.set-primary');
        // Fase 2: Gestor operativo (evalua dentro de EcoLink) vs de referencia.
        Route::post('organizations/{organization}/business-roles/{businessRole}/operating-mode', [OrganizationController::class, 'setBusinessRoleOperatingMode'])->name('organizations.business-roles.operating-mode');
        // Spec 015 (US5, contracts §3): tolerancia de descargue del gestor.
        Route::put('organizations/{organization}/business-roles/{businessRole}/unload-tolerance', [OrganizationController::class, 'setBusinessRoleUnloadTolerance'])->name('organizations.business-roles.unload-tolerance');
        // Spec 015 (US5, contracts §3): tolerancia de la organización propia (ADMINISTRADOR).
        Route::get('my-organization/unload-tolerances', [OrganizationController::class, 'myUnloadTolerances'])->name('my-organization.unload-tolerances');

        // Módulos de sidebar (2026-09-28): habilitación/deshabilitación POR
        // ORGANIZACIÓN INDIVIDUAL de los 7 grupos temáticos del sidebar del
        // frontend -- distinto de business-roles (por TIPO de organización).
        // Mismo gate/patrón que assign/revoke de business-roles arriba.
        Route::get('sidebar-modules', [SidebarModuleController::class, 'index'])->name('sidebar-modules.index');
        Route::get('organizations/{organization}/sidebar-modules', [SidebarModuleController::class, 'forOrganization'])->name('organizations.sidebar-modules.index');
        Route::post('organizations/{organization}/sidebar-modules/{sidebarModule}/enable', [SidebarModuleController::class, 'enable'])->name('organizations.sidebar-modules.enable');
        Route::post('organizations/{organization}/sidebar-modules/{sidebarModule}/disable', [SidebarModuleController::class, 'disable'])->name('organizations.sidebar-modules.disable');

        // Catálogos de solo lectura consumidos por el formulario de
        // Organizaciones (ids reales, no asumidos) -- ver docblock de
        // BusinessRoleController/OrganizationStatusController.
        Route::get('business-roles', [BusinessRoleController::class, 'index'])->name('business-roles.index');
        Route::get('organization-statuses', [OrganizationStatusController::class, 'index'])->name('organization-statuses.index');

        // Módulo standalone "Contactos" -- distinto de
        // `organizations/{organization}/contacts*` (ese sigue gestionando
        // vínculos DENTRO del contexto de una organización, sin colisión de
        // path: `admin/contacts` vs `admin/organizations/{organization}/
        // contacts`). Único lugar donde se editan los datos propios de
        // `Person` (ver ContactController::update()).
        Route::get('contacts', [ContactController::class, 'index'])->name('contacts.index');
        Route::get('contacts/{person}', [ContactController::class, 'show'])->name('contacts.show');
        Route::patch('contacts/{person}', [ContactController::class, 'update'])->name('contacts.update');

        // CRUD de Sedes (Branches) vs. Figma -- acceso DUAL (platform staff
        // gestiona todas, un admin de tenant solo las de su organización,
        // ver BranchPolicy/Branch::isAccessibleBy()).
        // Spec 012b (contracts "Ubicación de sedes"): rutas fijas ANTES de
        // `branches/{branch}`. Solo escriben la ubicación (FR-006 opción B);
        // no confundir con Muelles (`branch-locations`).
        Route::get('branches/location-review', [BranchGeolocationController::class, 'review'])->name('branches.location-review');
        Route::post('branches/location-suggestions/batches', [BranchGeolocationBatchController::class, 'store'])->name('branches.location-batches.store');
        Route::get('branches/location-suggestions/batches/active', [BranchGeolocationBatchController::class, 'active'])->name('branches.location-batches.active');
        Route::get('branches/location-suggestions/batches/{batch}', [BranchGeolocationBatchController::class, 'show'])->name('branches.location-batches.show');
        Route::post('branches/location-suggestions/batches/{batch}/cancel', [BranchGeolocationBatchController::class, 'cancel'])->name('branches.location-batches.cancel');
        Route::get('branches/{branch}/location', [BranchGeolocationController::class, 'show'])->middleware('throttle:branch-location-show')->name('branches.location.show');
        Route::post('branches/{branch}/location/suggest', [BranchGeolocationController::class, 'suggest'])->middleware('throttle:geocoding-suggest')->name('branches.location.suggest');
        Route::post('branches/{branch}/location/confirm', [BranchGeolocationController::class, 'confirm'])->middleware('throttle:branch-location-confirm')->name('branches.location.confirm');
        Route::post('geocoding/search', [GeocodingController::class, 'search'])->middleware('throttle:geocoding-suggest')->name('geocoding.search');

        Route::get('branches', [BranchController::class, 'index'])->name('branches.index');
        Route::post('branches', [BranchController::class, 'store'])->name('branches.store');
        Route::get('branches/{branch}', [BranchController::class, 'show'])->name('branches.show');
        Route::put('branches/{branch}', [BranchController::class, 'update'])->name('branches.update');
        Route::post('branches/{branch}/activate', [BranchController::class, 'activate'])->name('branches.activate');
        Route::post('branches/{branch}/deactivate', [BranchController::class, 'deactivate'])->name('branches.deactivate');
        Route::post('branches/{branch}/set-primary', [BranchController::class, 'setPrimary'])->name('branches.set-primary');
        Route::get('branches/{branch}/users', [BranchController::class, 'users'])->name('branches.users');
        Route::get('branches/{branch}/contacts', [BranchController::class, 'contacts'])->name('branches.contacts');
        Route::get('branches/{branch}/activity', [BranchController::class, 'activity'])->name('branches.activity');
        // Spec 005 (US1): pestaña Residuos de la sede -- exclusiones sede<->residuo.
        Route::get('branches/{branch}/wastes', [BranchWasteController::class, 'index'])->name('branches.wastes.index');
        Route::post('branches/{branch}/wastes/{waste}/exclusion', [BranchWasteController::class, 'exclude'])->name('branches.wastes.exclude');
        Route::delete('branches/{branch}/wastes/{waste}/exclusion', [BranchWasteController::class, 'include'])->name('branches.wastes.include');
        // Spec 005 (US6): pestaña Sucursales del detalle del residuo.
        Route::get('wastes/{waste}/branches', [BranchWasteController::class, 'wasteBranches'])->name('wastes.branches');

        // CRUD de Vehículos vs. CU-051.1/.2/.3/.4 -- acceso DUAL, mismo
        // patrón exacto que Sedes (platform staff gestiona todos, un admin
        // de tenant o LOGÍSTICA (solo lectura) solo los de su organización,
        // ver VehiclePolicy/Vehicle::isAccessibleBy()).
        Route::get('vehicles', [VehicleController::class, 'index'])->name('vehicles.index');
        Route::post('vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
        Route::get('vehicles/{vehicle}', [VehicleController::class, 'show'])->name('vehicles.show');
        Route::put('vehicles/{vehicle}', [VehicleController::class, 'update'])->name('vehicles.update');
        Route::post('vehicles/{vehicle}/activate', [VehicleController::class, 'activate'])->name('vehicles.activate');
        Route::post('vehicles/{vehicle}/deactivate', [VehicleController::class, 'deactivate'])->name('vehicles.deactivate');
        Route::get('vehicles/{vehicle}/activity', [VehicleController::class, 'activity'])->name('vehicles.activity');

        // Módulo Tratamiento: catálogo GLOBAL "Tratamientos" -- gestionado
        // EXCLUSIVAMENTE por platform staff (TreatmentPolicy), lectura
        // disponible para cualquier actor con `treatments.read`.
        Route::get('treatments', [TreatmentController::class, 'index'])->name('treatments.index');
        Route::post('treatments', [TreatmentController::class, 'store'])->name('treatments.store');
        Route::get('treatments/{treatment}', [TreatmentController::class, 'show'])->name('treatments.show');
        Route::put('treatments/{treatment}', [TreatmentController::class, 'update'])->name('treatments.update');
        Route::post('treatments/{treatment}/activate', [TreatmentController::class, 'activate'])->name('treatments.activate');
        Route::post('treatments/{treatment}/deactivate', [TreatmentController::class, 'deactivate'])->name('treatments.deactivate');

        // Habilitación de Tratamientos por Sede -- acceso DUAL, mismo patrón
        // que Sedes/Vehículos (ver BranchTreatmentPolicy/
        // BranchTreatment::isAccessibleBy()). Restricción de negocio:
        // SOLO organizaciones GESTOR (can_treat_waste=true) pueden tener
        // branch_treatments, validado en BranchTreatmentController::store().
        Route::get('branch-treatments', [BranchTreatmentController::class, 'index'])->name('branch-treatments.index');
        Route::post('branch-treatments', [BranchTreatmentController::class, 'store'])->name('branch-treatments.store');
        // Debe declararse ANTES de la ruta con {branchTreatment} -- de lo
        // contrario "available" se interpretaría como un id.
        Route::get('branch-treatments/available', [BranchTreatmentController::class, 'available'])->name('branch-treatments.available');
        Route::get('branch-treatments/{branchTreatment}', [BranchTreatmentController::class, 'show'])->name('branch-treatments.show');
        Route::put('branch-treatments/{branchTreatment}', [BranchTreatmentController::class, 'update'])->name('branch-treatments.update');
        Route::post('branch-treatments/{branchTreatment}/activate', [BranchTreatmentController::class, 'activate'])->name('branch-treatments.activate');
        Route::post('branch-treatments/{branchTreatment}/deactivate', [BranchTreatmentController::class, 'deactivate'])->name('branch-treatments.deactivate');
        Route::get('branch-treatments/{branchTreatment}/activity', [BranchTreatmentController::class, 'activity'])->name('branch-treatments.activity');
        Route::put('branch-treatments/{branchTreatment}/allowed-waste-streams', [BranchTreatmentController::class, 'syncAllowedWasteStreams'])->name('branch-treatments.allowed-waste-streams.sync');
        Route::put('branch-treatments/{branchTreatment}/allowed-un-codes', [BranchTreatmentController::class, 'syncAllowedUnCodes'])->name('branch-treatments.allowed-un-codes.sync');

        // Núcleo del Módulo Residuos (declaración + clasificación): 4
        // catálogos globales nuevos, mismo patrón exacto que
        // hazard-characteristics/waste-categories/physical-states.
        Route::get('waste-types', [WasteTypeController::class, 'index'])->name('waste-types.index');
        Route::post('waste-types', [WasteTypeController::class, 'store'])->name('waste-types.store');
        Route::get('waste-types/{wasteType}', [WasteTypeController::class, 'show'])->name('waste-types.show');
        Route::put('waste-types/{wasteType}', [WasteTypeController::class, 'update'])->name('waste-types.update');
        Route::post('waste-types/{wasteType}/activate', [WasteTypeController::class, 'activate'])->name('waste-types.activate');
        Route::post('waste-types/{wasteType}/deactivate', [WasteTypeController::class, 'deactivate'])->name('waste-types.deactivate');

        Route::get('measurement-units', [MeasurementUnitController::class, 'index'])->name('measurement-units.index');
        Route::post('measurement-units', [MeasurementUnitController::class, 'store'])->name('measurement-units.store');
        Route::get('measurement-units/{measurementUnit}', [MeasurementUnitController::class, 'show'])->name('measurement-units.show');
        Route::put('measurement-units/{measurementUnit}', [MeasurementUnitController::class, 'update'])->name('measurement-units.update');
        Route::post('measurement-units/{measurementUnit}/activate', [MeasurementUnitController::class, 'activate'])->name('measurement-units.activate');
        Route::post('measurement-units/{measurementUnit}/deactivate', [MeasurementUnitController::class, 'deactivate'])->name('measurement-units.deactivate');

        Route::get('generation-frequencies', [GenerationFrequencyController::class, 'index'])->name('generation-frequencies.index');
        Route::post('generation-frequencies', [GenerationFrequencyController::class, 'store'])->name('generation-frequencies.store');
        Route::get('generation-frequencies/{generationFrequency}', [GenerationFrequencyController::class, 'show'])->name('generation-frequencies.show');
        Route::put('generation-frequencies/{generationFrequency}', [GenerationFrequencyController::class, 'update'])->name('generation-frequencies.update');
        Route::post('generation-frequencies/{generationFrequency}/activate', [GenerationFrequencyController::class, 'activate'])->name('generation-frequencies.activate');
        Route::post('generation-frequencies/{generationFrequency}/deactivate', [GenerationFrequencyController::class, 'deactivate'])->name('generation-frequencies.deactivate');

        Route::get('waste-operational-statuses', [WasteOperationalStatusController::class, 'index'])->name('waste-operational-statuses.index');
        Route::post('waste-operational-statuses', [WasteOperationalStatusController::class, 'store'])->name('waste-operational-statuses.store');
        Route::get('waste-operational-statuses/{wasteOperationalStatus}', [WasteOperationalStatusController::class, 'show'])->name('waste-operational-statuses.show');
        Route::put('waste-operational-statuses/{wasteOperationalStatus}', [WasteOperationalStatusController::class, 'update'])->name('waste-operational-statuses.update');
        Route::post('waste-operational-statuses/{wasteOperationalStatus}/activate', [WasteOperationalStatusController::class, 'activate'])->name('waste-operational-statuses.activate');
        Route::post('waste-operational-statuses/{wasteOperationalStatus}/deactivate', [WasteOperationalStatusController::class, 'deactivate'])->name('waste-operational-statuses.deactivate');

        // Núcleo del Módulo Residuos: CRUD de `wastes` + workflow de
        // declaración (BR/DEC/REV/CLS/RCH) + clasificación N:M (corrientes
        // Y/A, códigos UN, características de peligrosidad). Acceso DUAL,
        // mismo patrón exacto que Sedes/Vehículos/Tratamientos por Sede.
        Route::get('wastes', [WasteController::class, 'index'])->name('wastes.index');
        Route::post('wastes', [WasteController::class, 'store'])->name('wastes.store');
        // Carga Masiva de Residuos (CSV) -- pedido explícito del usuario,
        // 2026-08-11. Registrada ANTES de `wastes/{waste}` para evitar
        // colisión de route-model-binding con el segmento "bulk-import"
        // (mismo cuidado que `waste-streams/import`/`un-codes/import`).
        Route::post('wastes/bulk-import', [WasteBulkImportController::class, 'store'])->name('wastes.bulk-import')->middleware('throttle:waste-bulk-import');
        // Plantilla .xlsx por organización (spec 003-carga-masiva-residuos-excel,
        // research R3) -- mismo cuidado de orden que la ruta de arriba.
        Route::get('wastes/bulk-import/template', [WasteBulkImportController::class, 'template'])->name('wastes.bulk-import.template')->middleware('throttle:waste-bulk-import-template');
        // Spec 018 (FR-010, FR-011, research R7): historial y resultado de las
        // cargas en segundo plano; mismo orden ANTES de `wastes/{waste}`.
        Route::get('wastes/bulk-imports', [WasteBulkImportController::class, 'index'])->name('wastes.bulk-imports.index');
        Route::get('wastes/bulk-imports/{bulkImportUuid}', [WasteBulkImportController::class, 'show'])->name('wastes.bulk-imports.show');
        Route::get('wastes/next-code', [WasteController::class, 'nextCode'])->name('wastes.next-code');
        Route::get('wastes/{waste}', [WasteController::class, 'show'])->name('wastes.show');
        Route::put('wastes/{waste}', [WasteController::class, 'update'])->name('wastes.update');
        Route::post('wastes/{waste}/activate', [WasteController::class, 'activate'])->name('wastes.activate');
        Route::post('wastes/{waste}/deactivate', [WasteController::class, 'deactivate'])->name('wastes.deactivate');
        Route::get('wastes/{waste}/activity', [WasteController::class, 'activity'])->name('wastes.activity');
        Route::post('wastes/{waste}/submit', [WasteController::class, 'submit'])->name('wastes.submit');
        // `start-review` y `classify` (transiciones manuales DEC->REV y
        // REV->CLS) se retiraron (decisión 2026-11-05): desde la del
        // 2026-08-14 esas transiciones las dispara la evaluación del Gestor
        // (WasteEvaluationStatusService::syncWasteStatus).
        Route::post('wastes/{waste}/reject', [WasteController::class, 'reject'])->name('wastes.reject');
        Route::post('wastes/{waste}/suspend', [WasteController::class, 'suspend'])->name('wastes.suspend');
        Route::post('wastes/{waste}/reactivate', [WasteController::class, 'reactivate'])->name('wastes.reactivate');
        Route::put('wastes/{waste}/waste-streams', [WasteController::class, 'syncWasteStreams'])->name('wastes.waste-streams.sync');
        Route::put('wastes/{waste}/un-codes', [WasteController::class, 'syncUnCodes'])->name('wastes.un-codes.sync');
        Route::put('wastes/{waste}/hazard-characteristics', [WasteController::class, 'syncHazardCharacteristics'])->name('wastes.hazard-characteristics.sync');
        Route::get('wastes/{waste}/files', [WasteController::class, 'files'])->name('wastes.files');

        // "Evaluación del Gestor" (waste_treatment_approvals) -- mecanismo
        // de invitación simple: el Generador elige un branch_treatment_id
        // de un Gestor y crea la solicitud, esa elección ES la invitación.
        // Acceso CRUZADO controlado (distinto del dual platform-staff-vs-
        // tenant del resto del proyecto) -- ver
        // WasteTreatmentApproval::isAccessibleBy()/isEditableBy() y
        // WasteTreatmentApprovalPolicy.
        Route::get('wastes/{waste}/treatment-approvals', [WasteTreatmentApprovalController::class, 'indexForWaste'])->name('wastes.treatment-approvals.index');
        Route::post('wastes/{waste}/treatment-approvals', [WasteTreatmentApprovalController::class, 'storeForWaste'])->name('wastes.treatment-approvals.store')->middleware('throttle:treatment-approval-request');
        // Fase 2: registrar la evaluacion de un Gestor DE REFERENCIA, que la
        // resolvio fuera de la plataforma. Mismo rate limit que la solicitud normal.
        Route::post('wastes/{waste}/delegated-treatment-approvals', [WasteTreatmentApprovalController::class, 'storeDelegatedForWaste'])->name('wastes.delegated-treatment-approvals.store')->middleware('throttle:treatment-approval-request');
        // Spec 006: el Generador pide la evaluación a una contraparte sin escoger tratamiento.
        Route::get('wastes/{waste}/evaluation-counterparties', [WasteEvaluationRequestController::class, 'counterparties'])->name('wastes.evaluation-counterparties');
        Route::post('wastes/{waste}/evaluation-requests', [WasteEvaluationRequestController::class, 'store'])->name('wastes.evaluation-requests.store')->middleware('throttle:treatment-approval-request');
        Route::get('evaluation-requests', [WasteEvaluationRequestController::class, 'index'])->name('evaluation-requests.index');
        Route::get('evaluation-requests/{evaluationRequest}', [WasteEvaluationRequestController::class, 'show'])->name('evaluation-requests.show');
        Route::post('evaluation-requests/{evaluationRequest}/assign-treatment', [WasteEvaluationRequestController::class, 'assignTreatment'])->name('evaluation-requests.assign-treatment')->middleware('throttle:treatment-approval-request');
        Route::post('evaluation-requests/{evaluationRequest}/forward', [WasteEvaluationRequestController::class, 'forward'])->name('evaluation-requests.forward')->middleware('throttle:treatment-approval-request');
        Route::post('evaluation-requests/{evaluationRequest}/decline', [WasteEvaluationRequestController::class, 'decline'])->name('evaluation-requests.decline')->middleware('throttle:treatment-approval-request');

        // Preaprobación automática ("Tratamiento Preaprobado Detectado").
        // Hallazgo B2 (especialista-seguridad, 2026-11-04): solo ids numéricos
        // -- con un texto, el binding llegaba a PostgreSQL y respondía 500.
        Route::get('wastes/{waste}/preapproved-matches', [WasteTreatmentApprovalController::class, 'preapprovedMatches'])->name('wastes.preapproved-matches.index')->whereNumber('waste');
        Route::post('wastes/{waste}/preapproved-matches/{treatmentApproval}/use', [WasteTreatmentApprovalController::class, 'usePreapprovedMatch'])->name('wastes.preapproved-matches.use')->whereNumber(['waste', 'treatmentApproval']);

        // Spec 004 (US2, research D4/D7): tarjeta "Residuo Preaprobado" --
        // catálogo de preaprobados visibles y origen TEMPLATE del Borrador.
        // Hallazgo M3: el POST copia archivos, así que lleva límite de tasa.
        Route::get('wastes/{waste}/preapproved-catalog', [WastePreapprovedSourceController::class, 'catalog'])->name('wastes.preapproved-catalog.index')->whereNumber('waste');
        Route::post('wastes/{waste}/preapproved-source', [WastePreapprovedSourceController::class, 'store'])->name('wastes.preapproved-source.store')->whereNumber('waste')->middleware('throttle:preapproved-source-apply');
        Route::delete('wastes/{waste}/preapproved-source', [WastePreapprovedSourceController::class, 'destroy'])->name('wastes.preapproved-source.destroy')->whereNumber('waste');

        Route::get('treatment-approvals', [WasteTreatmentApprovalController::class, 'index'])->name('treatment-approvals.index');
        Route::get('treatment-approvals/{treatmentApproval}', [WasteTreatmentApprovalController::class, 'show'])->name('treatment-approvals.show');
        Route::put('treatment-approvals/{treatmentApproval}', [WasteTreatmentApprovalController::class, 'update'])->name('treatment-approvals.update');
        Route::post('treatment-approvals/{treatmentApproval}/approve-technical', [WasteTreatmentApprovalController::class, 'approveTechnical'])->name('treatment-approvals.approve-technical');
        Route::post('treatment-approvals/{treatmentApproval}/reject-technical', [WasteTreatmentApprovalController::class, 'rejectTechnical'])->name('treatment-approvals.reject-technical');
        Route::post('treatment-approvals/{treatmentApproval}/approve-commercial', [WasteTreatmentApprovalController::class, 'approveCommercial'])->name('treatment-approvals.approve-commercial');
        Route::post('treatment-approvals/{treatmentApproval}/reject-commercial', [WasteTreatmentApprovalController::class, 'rejectCommercial'])->name('treatment-approvals.reject-commercial');
        Route::post('treatment-approvals/{treatmentApproval}/quote', [WasteTreatmentApprovalController::class, 'quote'])->name('treatment-approvals.quote');
        Route::post('treatment-approvals/{treatmentApproval}/negotiate', [WasteTreatmentApprovalController::class, 'negotiate'])->name('treatment-approvals.negotiate');
        Route::post('treatment-approvals/{treatmentApproval}/cancel', [WasteTreatmentApprovalController::class, 'cancel'])->name('treatment-approvals.cancel');
        // Spec 008 (contracts/api.md): aprobación técnica y registro comercial del Subgestor.
        Route::post('treatment-approvals/{treatmentApproval}/intermediary/approve-technical', [WasteTreatmentApprovalController::class, 'approveIntermediaryTechnical'])->name('treatment-approvals.intermediary.approve-technical');
        Route::post('treatment-approvals/{treatmentApproval}/intermediary/reject-technical', [WasteTreatmentApprovalController::class, 'rejectIntermediaryTechnical'])->name('treatment-approvals.intermediary.reject-technical');
        Route::post('treatment-approvals/{treatmentApproval}/intermediary/quote', [WasteTreatmentApprovalController::class, 'quoteIntermediary'])->name('treatment-approvals.intermediary.quote');
        Route::post('treatment-approvals/{treatmentApproval}/intermediary/negotiate', [WasteTreatmentApprovalController::class, 'negotiateIntermediary'])->name('treatment-approvals.intermediary.negotiate');
        Route::post('treatment-approvals/{treatmentApproval}/intermediary/approve-commercial', [WasteTreatmentApprovalController::class, 'approveIntermediaryCommercial'])->name('treatment-approvals.intermediary.approve-commercial');
        Route::post('treatment-approvals/{treatmentApproval}/intermediary/reject-commercial', [WasteTreatmentApprovalController::class, 'rejectIntermediaryCommercial'])->name('treatment-approvals.intermediary.reject-commercial');
        Route::post('treatment-approvals/{treatmentApproval}/intermediary/cancel', [WasteTreatmentApprovalController::class, 'cancelIntermediary'])->name('treatment-approvals.intermediary.cancel');

        // "Residuos Preaprobados" -- residuos de referencia
        // (waste_type_id=PREAPPROVED) de una organización Gestor, con una
        // WasteTreatmentApproval auto-aprobada desde su creación. Alimenta
        // el mecanismo de "Tratamiento Preaprobado Detectado" ya existente
        // arriba (preapprovedMatches()/usePreapprovedMatch()). Mismo
        // parámetro {waste} que las rutas `wastes/*` -- sin colisión real
        // (cada definición de ruta resuelve su propio binding), ambas
        // referencian el mismo modelo Waste.
        Route::get('preapproved-wastes', [PreapprovedWasteController::class, 'index'])->name('preapproved-wastes.index');
        Route::post('preapproved-wastes', [PreapprovedWasteController::class, 'store'])->name('preapproved-wastes.store');
        Route::get('preapproved-wastes/{waste}', [PreapprovedWasteController::class, 'show'])->name('preapproved-wastes.show');
        Route::put('preapproved-wastes/{waste}', [PreapprovedWasteController::class, 'update'])->name('preapproved-wastes.update');
        Route::post('preapproved-wastes/{waste}/activate', [PreapprovedWasteController::class, 'activate'])->name('preapproved-wastes.activate');
        Route::post('preapproved-wastes/{waste}/deactivate', [PreapprovedWasteController::class, 'deactivate'])->name('preapproved-wastes.deactivate');

        // CU-021 "Configurar Workflow" -- administración del motor de
        // Workflow genérico (item 17/D-WF-01). `import`/`export` no
        // aplican aquí (a diferencia de los catálogos maestros) -- ver
        // docblock de WorkflowController/WorkflowPolicy para el criterio de
        // autorización (platform staff sobre el BASE de cualquier
        // entity_type; un admin de organización Gestor solo sobre EL SUYO,
        // vía clone()).
        // Catálogo de solo lectura consumido por el formulario de
        // transiciones de Workflow (from_status_code/to_status_code) --
        // ver docblock de RespelStatusController.
        Route::get('respel-statuses', [RespelStatusController::class, 'index'])->name('respel-statuses.index');

        Route::get('workflows', [WorkflowController::class, 'index'])->name('workflows.index');
        Route::get('workflows/{workflow}', [WorkflowController::class, 'show'])->name('workflows.show');
        Route::post('workflows/{workflow}/clone', [WorkflowController::class, 'clone'])->name('workflows.clone');
        Route::post('workflows/{workflow}/versions', [WorkflowController::class, 'storeVersion'])->name('workflows.versions.store');
        Route::post('workflows/{workflow}/versions/{version}/publish', [WorkflowController::class, 'publishVersion'])->name('workflows.versions.publish');
        Route::post('workflows/{workflow}/transitions', [WorkflowController::class, 'storeTransition'])->name('workflows.transitions.store');
        Route::put('workflows/{workflow}/transitions/{transition}', [WorkflowController::class, 'updateTransition'])->name('workflows.transitions.update');
        Route::delete('workflows/{workflow}/transitions/{transition}', [WorkflowController::class, 'destroyTransition'])->name('workflows.transitions.destroy');

        // Módulo Solicitudes de Servicio, Fase 1b (D-S01/D-S02/D-S04/D-S06/
        // D-S09/D-S12/D-S25/D-S27) -- CRUD + ciclo de vida temprano
        // (DRAFT->SUBMITTED->UNDER_REVIEW->APPROVED/REJECTED, CANCELLED) +
        // aprobación/rechazo de la solicitud completa (spec 011). Las transiciones
        // APPROVED->SCHEDULED->IN_EXECUTION->COMPLETED pertenecen al futuro
        // módulo de Programación/Dispatch (Fase 2), sin endpoint todavía --
        // ver docblock de ServiceRequestController.
        Route::get('service-requests', [ServiceRequestController::class, 'index'])->name('service-requests.index');
        // ANTES de la ruta con {serviceRequest}: si no, 'counterparties' se
        // captura como un id de solicitud.
        Route::get('service-requests/counterparties', [ServiceRequestController::class, 'counterparties'])->name('service-requests.counterparties');
        Route::get('service-requests/eligible-wastes', [ServiceRequestController::class, 'eligibleWastes'])->name('service-requests.eligible-wastes');
        Route::post('service-requests', [ServiceRequestController::class, 'store'])->name('service-requests.store');
        Route::get('service-requests/{serviceRequest}', [ServiceRequestController::class, 'show'])->name('service-requests.show');
        Route::put('service-requests/{serviceRequest}', [ServiceRequestController::class, 'update'])->name('service-requests.update');
        Route::post('service-requests/{serviceRequest}/submit', [ServiceRequestController::class, 'submit'])->name('service-requests.submit');
        Route::post('service-requests/{serviceRequest}/cancel', [ServiceRequestController::class, 'cancel'])->name('service-requests.cancel');
        Route::post('service-requests/{serviceRequest}/reopen', [ServiceRequestController::class, 'reopen'])->name('service-requests.reopen');
        // Spec 011 (FR-001, R1): decisión sobre la solicitud COMPLETA, en uno o
        // dos pasos. Las rutas por ítem (items/{item}/approve|reject) se
        // eliminaron: dejarlas permitiría saltarse el paso del Subgestor.
        Route::post('service-requests/{serviceRequest}/approve', [ServiceRequestController::class, 'approve'])->name('service-requests.approve');
        Route::post('service-requests/{serviceRequest}/reject', [ServiceRequestController::class, 'reject'])->name('service-requests.reject');

        // Catálogo de solo lectura de motivos de cancelación (D-S09) -- ver
        // docblock de CancellationReasonController.
        Route::get('cancellation-reasons', [CancellationReasonController::class, 'index'])->name('cancellation-reasons.index');

        // Módulo Programación Logística, Fase 2a (D-PRG-01 a D-PRG-14) --
        // CRUD + ciclo de vida temprano (BOR->PEND->PROG->CONF, CANC) +
        // agrupación simple en ruta. Las transiciones CONF->EJEC->FIN
        // pertenecen al futuro módulo de Transporte/Ejecución (CU-035-037),
        // sin endpoint todavía -- ver docblock de TransportScheduleController.
        Route::get('transport-schedules', [TransportScheduleController::class, 'index'])->name('transport-schedules.index');
        // Vista "Programación por Localidad" (mapa de Bogotá) -- ANTES de la
        // ruta con {schedule}: si no, Laravel la captura como el
        // route-model-binding de {schedule} (intenta resolver un
        // TransportSchedule con id literal "locality-summary").
        Route::get('transport-schedules/locality-summary', [TransportScheduleController::class, 'localitySummary'])->name('transport-schedules.locality-summary');
        Route::post('transport-schedules', [TransportScheduleController::class, 'store'])->name('transport-schedules.store');
        Route::get('transport-schedules/{schedule}', [TransportScheduleController::class, 'show'])->name('transport-schedules.show');
        Route::put('transport-schedules/{schedule}', [TransportScheduleController::class, 'update'])->name('transport-schedules.update');
        Route::post('transport-schedules/{schedule}/submit', [TransportScheduleController::class, 'submit'])->name('transport-schedules.submit');
        Route::post('transport-schedules/{schedule}/confirm', [TransportScheduleController::class, 'confirm'])->name('transport-schedules.confirm');
        Route::post('transport-schedules/{schedule}/cancel', [TransportScheduleController::class, 'cancel'])->name('transport-schedules.cancel');
        Route::post('transport-schedules/{schedule}/route', [TransportScheduleController::class, 'assignToRoute'])->name('transport-schedules.assign-route');

        // Spec 012 -- Planificador de recorridos de recolección (contracts/api.md).
        // `board` y `pending-items` ANTES de `{route}` para que no se resuelvan
        // como un id. `{stop}` va con scopeBindings: debe ser parada de `{route}`.
        Route::get('collection-routes/board', [CollectionRouteController::class, 'board'])->name('collection-routes.board');
        Route::get('collection-routes/pending-items', [CollectionRouteController::class, 'pendingItems'])->name('collection-routes.pending-items');
        Route::get('collection-routes/unload-branches', [CollectionRouteController::class, 'unloadBranches'])->name('collection-routes.unload-branches');
        Route::get('collection-routes/resources', [CollectionRouteController::class, 'resources'])->name('collection-routes.resources');
        // Spec 012b (US5): puntos de pendientes, ANTES de `{route}`.
        Route::get('collection-routes/pending-items/map', [CollectionRouteController::class, 'pendingItemsMap'])->name('collection-routes.pending-items.map');
        Route::get('collection-routes', [CollectionRouteController::class, 'index'])->name('collection-routes.index');
        Route::post('collection-routes', [CollectionRouteController::class, 'store'])->name('collection-routes.store');
        Route::get('collection-routes/{route}', [CollectionRouteController::class, 'show'])->name('collection-routes.show');
        Route::put('collection-routes/{route}', [CollectionRouteController::class, 'update'])->name('collection-routes.update');
        Route::post('collection-routes/{route}/confirm', [CollectionRouteController::class, 'confirm'])->name('collection-routes.confirm');
        Route::post('collection-routes/{route}/cancel', [CollectionRouteController::class, 'cancel'])->name('collection-routes.cancel');
        Route::post('collection-routes/{route}/start', [CollectionRouteController::class, 'start'])->name('collection-routes.start');
        // Spec 016 (US1, US4): reasignación rápida de vehículo y tripulación.
        Route::post('collection-routes/{route}/reassign', [CollectionRouteController::class, 'reassign'])->name('collection-routes.reassign');
        // Spec 016 (US2): traspaso de recolecciones pendientes a otro recorrido.
        Route::post('collection-routes/{route}/transfer-stops', [CollectionRouteController::class, 'transferStops'])->name('collection-routes.transfer-stops');
        // Spec 014 (FR-010): retirado, responde 410.
        Route::post('collection-routes/{route}/finish', [CollectionRouteController::class, 'finish'])->name('collection-routes.finish');
        // Spec 012b (US2, US4): km reales y "Sugerir orden".
        Route::get('collection-routes/{route}/km', [CollectionRouteController::class, 'kmStatus'])->name('collection-routes.km.show');
        Route::post('collection-routes/{route}/km', [CollectionRouteController::class, 'calculateKm'])->middleware('throttle:route-km')->name('collection-routes.km.calculate');
        Route::post('collection-routes/{route}/suggest-order', [CollectionRouteController::class, 'suggestOrder'])->middleware('throttle:route-optimization')->name('collection-routes.suggest-order');
        Route::scopeBindings()->group(function () {
            Route::post('collection-routes/{route}/stops/{stop}/collect', [CollectionRouteController::class, 'collect'])->name('collection-routes.stops.collect');
            // Spec 013 (US4, FR-011): corrige lo real y reemplaza el manifiesto (RN-195).
            Route::post('collection-routes/{route}/stops/{stop}/correct-quantities', [CollectionRouteController::class, 'correctQuantities'])->name('collection-routes.stops.correct-quantities');
            // Spec 013, quinta ronda: manifiesto de una recolección Recogida antes de la 013.
            Route::post('collection-routes/{route}/stops/{stop}/issue-manifest', [CollectionRouteController::class, 'issueManifest'])->name('collection-routes.stops.issue-manifest');
            Route::post('collection-routes/{route}/stops/{stop}/not-collected', [CollectionRouteController::class, 'notCollected'])->name('collection-routes.stops.not-collected');
            // Spec 015 (FR-016, R8): retirado, responde 410; lo reemplaza la recepción del punto.
            Route::post('collection-routes/{route}/stops/{stop}/unload', [CollectionRouteController::class, 'unload'])->name('collection-routes.stops.unload');
            // Spec 015 (US1, contracts §1): recepción del punto de descargue (transportador).
            Route::get('collection-routes/{route}/stops/{stop}/reception', [UnloadReceptionController::class, 'show'])->name('collection-routes.stops.reception.show');
            Route::post('collection-routes/{route}/stops/{stop}/reception/declare', [UnloadReceptionController::class, 'declare'])->name('collection-routes.stops.reception.declare');
            Route::post('collection-routes/{route}/stops/{stop}/reception/external-close', [UnloadReceptionController::class, 'externalClose'])->name('collection-routes.stops.reception.external-close');
            // Spec 014 (US1, FR-002): marcas de llegada y salida por punto.
            Route::post('collection-routes/{route}/stops/{stop}/arrive', [CollectionRouteController::class, 'arrive'])->name('collection-routes.stops.arrive');
            Route::post('collection-routes/{route}/stops/{stop}/depart', [CollectionRouteController::class, 'depart'])->name('collection-routes.stops.depart');
            // Spec 014 (US5, FR-028 a FR-035): residuo adicional del Generador en el punto (solo Logística).
            Route::get('collection-routes/{route}/stops/{stop}/additional-wastes', [CollectionRouteController::class, 'additionalWastes'])->name('collection-routes.stops.additional-wastes.index');
            Route::post('collection-routes/{route}/stops/{stop}/additional-wastes', [CollectionRouteController::class, 'addAdditionalWaste'])->name('collection-routes.stops.additional-wastes.store');
            Route::post('collection-routes/{route}/stops/{stop}/additional-wastes/{item}/withdraw', [CollectionRouteController::class, 'withdrawAdditionalWaste'])->whereNumber('item')->name('collection-routes.stops.additional-wastes.withdraw');
            // Spec 028 (Clarification 21, contracts §5): cargada de los residuos de la parada y su historial.
            Route::get('collection-routes/{route}/stops/{stop}/items/{scheduleItem}/loaded-history', [CollectionStopQuantityController::class, 'loadedHistory'])->whereNumber('scheduleItem')->name('collection-routes.stops.items.loaded-history');
            Route::post('collection-routes/{route}/stops/{stop}/items/{scheduleItem}/loaded-correction', [CollectionStopQuantityController::class, 'correctLoaded'])->whereNumber('scheduleItem')->name('collection-routes.stops.items.loaded-correction');
            // Spec 014 (US4, FR-014 a FR-018): anular una marca; debe ser del recorrido (404 si no).
            Route::post('collection-routes/{route}/checkpoints/{checkpoint}/void', [CollectionRouteController::class, 'voidCheckpoint'])->name('collection-routes.checkpoints.void');
        });

        // "Modalidad 3" (revisión especialista-seguridad, Fase 4) --
        // `gestor_carrier_authorizations`: un Gestor autoriza explícitamente
        // a una organización Transportadora INDEPENDIENTE. Ver docblock de
        // GestorCarrierAuthorizationController.
        Route::get('gestor-carrier-authorizations', [GestorCarrierAuthorizationController::class, 'index'])->name('gestor-carrier-authorizations.index');
        Route::post('gestor-carrier-authorizations', [GestorCarrierAuthorizationController::class, 'store'])->name('gestor-carrier-authorizations.store');
        Route::get('gestor-carrier-authorizations/{authorization}', [GestorCarrierAuthorizationController::class, 'show'])->name('gestor-carrier-authorizations.show');
        Route::post('gestor-carrier-authorizations/{authorization}/revoke', [GestorCarrierAuthorizationController::class, 'revoke'])->name('gestor-carrier-authorizations.revoke');

        // Cadena Generador -> Subgestor -> Gestor en Declaración de Residuos
        // (confirmado por stakeholders reales, 2026-08-09) --
        // `generator_subgestor_relationships`: un Subgestor registra
        // explícitamente qué organizaciones Generadoras son sus clientes.
        // Ver docblock de GeneratorSubgestorRelationshipController.
        Route::get('generator-subgestor-relationships', [GeneratorSubgestorRelationshipController::class, 'index'])->name('generator-subgestor-relationships.index');
        Route::post('generator-subgestor-relationships', [GeneratorSubgestorRelationshipController::class, 'store'])->name('generator-subgestor-relationships.store');
        Route::get('generator-subgestor-relationships/{relationship}', [GeneratorSubgestorRelationshipController::class, 'show'])->name('generator-subgestor-relationships.show');
        Route::post('generator-subgestor-relationships/{relationship}/revoke', [GeneratorSubgestorRelationshipController::class, 'revoke'])->name('generator-subgestor-relationships.revoke');

        // Vínculo comercial DIRECTO Generador -> Gestor (Carga Masiva de
        // Generadores, confirmado por el usuario 2026-08-11) -- mismo
        // patrón que generator-subgestor-relationships, roles invertidos.
        // Ver docblock de GeneratorGestorRelationshipController.
        Route::get('generator-gestor-relationships', [GeneratorGestorRelationshipController::class, 'index'])->name('generator-gestor-relationships.index');
        Route::post('generator-gestor-relationships', [GeneratorGestorRelationshipController::class, 'store'])->name('generator-gestor-relationships.store');
        Route::get('generator-gestor-relationships/{relationship}', [GeneratorGestorRelationshipController::class, 'show'])->name('generator-gestor-relationships.show');
        Route::post('generator-gestor-relationships/{relationship}/revoke', [GeneratorGestorRelationshipController::class, 'revoke'])->name('generator-gestor-relationships.revoke');

        // Fase 2: vinculo Subgestor -> Gestor. Acota a que Gestores puede
        // delegarle una asignacion de tratamiento cada Subgestor.
        Route::get('subgestor-gestor-relationships', [SubgestorGestorRelationshipController::class, 'index'])->name('subgestor-gestor-relationships.index');
        Route::post('subgestor-gestor-relationships', [SubgestorGestorRelationshipController::class, 'store'])->name('subgestor-gestor-relationships.store');
        Route::get('subgestor-gestor-relationships/{relationship}', [SubgestorGestorRelationshipController::class, 'show'])->name('subgestor-gestor-relationships.show');
        Route::post('subgestor-gestor-relationships/{relationship}/revoke', [SubgestorGestorRelationshipController::class, 'revoke'])->name('subgestor-gestor-relationships.revoke');

        // Spec 007: vínculos de la organización del actor por perspectiva
        // (gestores/generadores/subgestores), unión de las relaciones de
        // arriba según sus roles organizacionales activos. Solo lectura; los
        // tres endpoints de arriba no cambian. Ver LinkedOrganizationController.
        Route::get('linked-organizations', [LinkedOrganizationController::class, 'index'])->name('linked-organizations.index');

        // Carga Masiva de Generadores (CSV) -- autoservicio de
        // Subgestor/Gestor, confirmado por el usuario 2026-08-11. Ver
        // docblock de GeneratorBulkImportController.
        Route::post('generators/bulk-import', [GeneratorBulkImportController::class, 'store'])->name('generators.bulk-import')->middleware('throttle:generator-bulk-import');
        Route::get('generators/bulk-import/template', [GeneratorBulkImportController::class, 'template'])->name('generators.bulk-import.template')->middleware('throttle:generator-bulk-import-template');
        // Spec 001 (FR-008, FR-009, research R7): historial y resultado de las
        // cargas en segundo plano, por uuid. Sin limiter propio: el sondeo
        // cabe en el tope general de la API.
        Route::get('generators/bulk-imports', [GeneratorBulkImportController::class, 'index'])->name('generators.bulk-imports.index');
        Route::get('generators/bulk-imports/{bulkImportUuid}', [GeneratorBulkImportController::class, 'show'])->name('generators.bulk-imports.show');
        // Spec 001 (FR-023): corrección del correo de un administrador invitado
        // todavía pendiente. Ver GeneratorBulkImportInvitedEmailController.
        Route::put('generators/bulk-imports/{bulkImportUuid}/items/{row}/invited-email', [GeneratorBulkImportInvitedEmailController::class, 'update'])
            ->whereNumber('row')
            ->name('generators.bulk-imports.items.invited-email')
            ->middleware('throttle:bulk-import-invited-email');

        // CRUD de Conductores (`transport_personnel`, CU-030/D-PRG-03/D-PRG-04)
        // -- gap real: `TransportScheduleController` ya exigía
        // `transport_personnel_id` desde Fase 2a sin ningún endpoint para
        // darlos de alta. Ver docblock de TransportPersonnelController.
        Route::get('transport-personnel', [TransportPersonnelController::class, 'index'])->name('transport-personnel.index');
        Route::post('transport-personnel', [TransportPersonnelController::class, 'store'])->name('transport-personnel.store');
        Route::get('transport-personnel/{transportPersonnel}', [TransportPersonnelController::class, 'show'])->name('transport-personnel.show');
        Route::put('transport-personnel/{transportPersonnel}', [TransportPersonnelController::class, 'update'])->name('transport-personnel.update');
        // Spec 014 (US3, FR-022a): cuenta Conductor/Auxiliar ligada a la ficha.
        Route::post('transport-personnel/{transportPersonnel}/user', [TransportPersonnelController::class, 'linkUser'])->name('transport-personnel.user.link');
        Route::delete('transport-personnel/{transportPersonnel}/user', [TransportPersonnelController::class, 'unlinkUser'])->name('transport-personnel.user.unlink');
        // Spec 014 (US6, T065, aclaración 29): crear la cuenta de la persona de la ficha.
        Route::post('transport-personnel/{transportPersonnel}/user-invitation', [TransportPersonnelController::class, 'inviteUser'])->name('transport-personnel.user.invitation');

        // CRUD MÍNIMO de Rutas (`transport_routes`, CU-059) -- gap real:
        // `TransportScheduleController::assignToRoute()` ya exigía
        // `transport_route_id` sin ningún endpoint para crear/listar rutas.
        // Sin update()/cancel() en este lote -- ver docblock de
        // TransportRouteController.
        Route::get('transport-routes', [TransportRouteController::class, 'index'])->name('transport-routes.index');
        Route::post('transport-routes', [TransportRouteController::class, 'store'])->name('transport-routes.store');
        Route::get('transport-routes/{route}', [TransportRouteController::class, 'show'])->name('transport-routes.show');

        // Módulo Manifiesto de Cargue, Fase 3 -- documento/registro firmado en
        // la planta del Generador ANTES de que el vehículo transporte los
        // residuos hacia el Gestor. Ciclo cubierto: Draft->Generated
        // (generate)->PartiallySigned/Signed (sign, automático)->InTransit
        // (startTransit). Cancelled alcanzable solo desde Generated/
        // PartiallySigned. Ver docblock de ManifestLoadController.
        Route::get('manifest-loads', [ManifestLoadController::class, 'index'])->name('manifest-loads.index');
        Route::post('manifest-loads', [ManifestLoadController::class, 'store'])->name('manifest-loads.store');
        // Spec 013 (FR-022): antes de `manifest-loads/{manifestLoad}`.
        Route::get('manifest-loads/retention-expired', [ManifestLoadController::class, 'retentionExpired'])->name('manifest-loads.retention-expired');
        Route::get('manifest-loads/{manifestLoad}', [ManifestLoadController::class, 'show'])->name('manifest-loads.show');
        Route::post('manifest-loads/{manifestLoad}/generate', [ManifestLoadController::class, 'generate'])->name('manifest-loads.generate');
        // Spec 013: la firma sin trazo se retiró (410); se borra al cerrar.
        Route::post('manifest-loads/{manifestLoad}/sign', [ManifestLoadController::class, 'sign'])->name('manifest-loads.sign');
        // Spec 013 (FR-004 a FR-008, FR-020): firma con trazo, en sitio o remota.
        Route::post('manifest-loads/{manifestLoad}/signatures', [ManifestLoadController::class, 'storeSignature'])
            ->middleware('throttle:manifest-signatures')->name('manifest-loads.signatures.store');
        // Spec 013 (US1-5, SC-003): el PDF guardado, nunca regenerado.
        Route::get('manifest-loads/{manifestLoad}/pdf', [ManifestLoadController::class, 'pdf'])->name('manifest-loads.pdf');
        // Spec 013 (FR-017, P7): reenvío del correo con el PDF.
        Route::post('manifest-loads/{manifestLoad}/deliveries', [ManifestLoadController::class, 'resend'])
            ->middleware('throttle:manifest-resend')->name('manifest-loads.deliveries.store');
        Route::post('manifest-loads/{manifestLoad}/start-transit', [ManifestLoadController::class, 'startTransit'])->name('manifest-loads.start-transit');
        Route::post('manifest-loads/{manifestLoad}/cancel', [ManifestLoadController::class, 'cancel'])->name('manifest-loads.cancel');

        // Fase 4 "Cita de Recepción en Planta (bilateral)" -- CRUD mínimo de
        // Muelles (`branch_locations`), ver docblock de BranchLocationController.
        Route::get('branch-locations', [BranchLocationController::class, 'index'])->name('branch-locations.index');
        Route::post('branch-locations', [BranchLocationController::class, 'store'])->name('branch-locations.store');
        Route::get('branch-locations/{branchLocation}', [BranchLocationController::class, 'show'])->name('branch-locations.show');
        Route::put('branch-locations/{branchLocation}', [BranchLocationController::class, 'update'])->name('branch-locations.update');

        // Fase 4 -- `unload_requests` (Draft->Submitted->Approved/Rejected).
        // La mayoría nace automáticamente al confirmar una transport_schedule
        // (D-PRG-13, ver TransportScheduleController::confirm()); store() cubre
        // la creación manual en autotransporte (spec 009, R5). Ver docblock de UnloadRequestController.
        Route::get('unload-requests', [UnloadRequestController::class, 'index'])->name('unload-requests.index');
        Route::post('unload-requests', [UnloadRequestController::class, 'store'])->name('unload-requests.store');
        // Spec 009 (R8/R9): apoyo al formulario. ANTES de `{unloadRequest}`
        // para que no se resuelvan como un id.
        Route::get('unload-requests/counterparties', [UnloadRequestController::class, 'counterparties'])->name('unload-requests.counterparties');
        Route::get('unload-requests/receiving-branches', [UnloadRequestController::class, 'receivingBranches'])->name('unload-requests.receiving-branches');
        Route::get('unload-requests/eligible-wastes', [UnloadRequestController::class, 'eligibleWastes'])->name('unload-requests.eligible-wastes');
        Route::get('unload-requests/{unloadRequest}', [UnloadRequestController::class, 'show'])->name('unload-requests.show');
        // Spec 009 (FR-018, R11): editar y eliminar el Borrador.
        Route::put('unload-requests/{unloadRequest}', [UnloadRequestController::class, 'update'])->name('unload-requests.update');
        Route::delete('unload-requests/{unloadRequest}', [UnloadRequestController::class, 'destroy'])->name('unload-requests.destroy');
        Route::post('unload-requests/{unloadRequest}/submit', [UnloadRequestController::class, 'submit'])->name('unload-requests.submit');
        Route::post('unload-requests/{unloadRequest}/approve', [UnloadRequestController::class, 'approve'])->name('unload-requests.approve');
        Route::post('unload-requests/{unloadRequest}/reject', [UnloadRequestController::class, 'reject'])->name('unload-requests.reject');

        // Fase 4 -- `plant_reception_schedules`, sobre un unload_request ya
        // Aprobado. Capa de servicio propia (PlantReceptionScheduleService), NO
        // el motor de Workflow genérico. Spec 010 (research R6): la programa
        // solo la planta receptora desde el calendario; se retiraron
        // counter-propose, confirm y reschedule.
        Route::get('plant-reception-schedules', [PlantReceptionScheduleController::class, 'index'])->name('plant-reception-schedules.index');
        // Spec 010 (code-review 10): sedes del selector del calendario.
        Route::get('plant-reception-schedules/branches', [PlantReceptionScheduleController::class, 'branches'])->name('plant-reception-schedules.branches');
        Route::get('unload-requests/{unloadRequest}/reception-schedule', [PlantReceptionScheduleController::class, 'show'])->name('unload-requests.reception-schedule.show');
        Route::post('unload-requests/{unloadRequest}/reception-schedule', [PlantReceptionScheduleController::class, 'store'])->name('unload-requests.reception-schedule.store')->middleware('throttle:reception-schedule-notify');
        Route::patch('plant-reception-schedules/{schedule}', [PlantReceptionScheduleController::class, 'update'])->name('plant-reception-schedules.update');
        Route::delete('plant-reception-schedules/{schedule}', [PlantReceptionScheduleController::class, 'destroy'])->name('plant-reception-schedules.destroy')->middleware('throttle:reception-schedule-notify');
        Route::post('plant-reception-schedules/{schedule}/notify', [PlantReceptionScheduleController::class, 'notify'])->name('plant-reception-schedules.notify')->middleware('throttle:reception-schedule-notify');
        Route::get('plant-reception-schedules/{schedule}/notifications', [PlantReceptionScheduleController::class, 'notifications'])->name('plant-reception-schedules.notifications');

        // Módulo Manifiesto de Descargue, Fase 5 (última fase del plan) --
        // documento/registro firmado en la planta del Gestor al descargar los
        // residuos, con firmas del receptor y del conductor. Ciclo cubierto:
        // Draft->Generated (generate)->PartiallySigned/Signed (sign,
        // automático)->Closed (complete). Cancelled alcanzable solo desde
        // Generated/PartiallySigned. Ver docblock de ManifestUnloadController.
        Route::get('manifest-unloads', [ManifestUnloadController::class, 'index'])->name('manifest-unloads.index');
        Route::post('manifest-unloads', [ManifestUnloadController::class, 'store'])->name('manifest-unloads.store');
        Route::get('manifest-unloads/{manifestUnload}', [ManifestUnloadController::class, 'show'])->name('manifest-unloads.show');
        Route::get('manifest-unloads/{manifestUnload}/files', [ManifestUnloadController::class, 'files'])->name('manifest-unloads.files');
        // Spec 015 (US2, contracts §2): MDE del recorrido -- firmas con trazo y PDF.
        Route::post('manifest-unloads/{manifestUnload}/signatures', [ManifestUnloadController::class, 'storeSignature'])
            ->middleware('throttle:manifest-signatures')->name('manifest-unloads.signatures.store');
        Route::get('manifest-unloads/{manifestUnload}/pdf', [ManifestUnloadController::class, 'pdf'])->name('manifest-unloads.pdf');
        // Spec 015 (US2, contracts §2): la recepción vista por la planta receptora.
        Route::get('unload-receptions', [UnloadReceptionController::class, 'index'])->name('unload-receptions.index');
        // Spec 015 (US4, contracts §4): antes de `{reception}`.
        Route::get('unload-receptions/pending-unload', [UnloadReceptionController::class, 'pendingUnload'])->name('unload-receptions.pending-unload');
        Route::get('unload-receptions/{reception}', [UnloadReceptionController::class, 'showForPlant'])->name('unload-receptions.show');
        Route::post('unload-receptions/{reception}/weigh', [UnloadReceptionController::class, 'weigh'])->name('unload-receptions.weigh');
        // Spec 015 (T029, aclaración 15): corregir el peso antes de las dos firmas.
        Route::post('unload-receptions/{reception}/reweigh', [UnloadReceptionController::class, 'reweigh'])->name('unload-receptions.reweigh');
        Route::post('manifest-unloads/{manifestUnload}/inspect-items', [ManifestUnloadController::class, 'inspectItems'])->name('manifest-unloads.inspect-items');
        Route::post('manifest-unloads/{manifestUnload}/generate', [ManifestUnloadController::class, 'generate'])->name('manifest-unloads.generate');
        Route::post('manifest-unloads/{manifestUnload}/sign', [ManifestUnloadController::class, 'sign'])->name('manifest-unloads.sign');
        Route::post('manifest-unloads/{manifestUnload}/complete', [ManifestUnloadController::class, 'complete'])->name('manifest-unloads.complete');
        Route::post('manifest-unloads/{manifestUnload}/cancel', [ManifestUnloadController::class, 'cancel'])->name('manifest-unloads.cancel');

        // Spec 019 (US1, contracts §3 a §6): conciliación de pesos de descargue.
        // Spec 019 (US2, contracts §1, §1b y §2): `filters` y `groups/{group}` antes de `{conciliation}`.
        Route::get('conciliations', [ConciliationController::class, 'index'])->name('conciliations.index');
        Route::get('conciliations/filters', [ConciliationController::class, 'filters'])->name('conciliations.filters');
        Route::get('conciliations/groups/{group}', [ConciliationController::class, 'group'])->name('conciliations.group');
        Route::post('conciliations', [ConciliationController::class, 'store'])->name('conciliations.store');
        Route::get('conciliations/{conciliation}', [ConciliationController::class, 'show'])->name('conciliations.show');
        Route::post('conciliations/{conciliation}/accept', [ConciliationController::class, 'accept'])->name('conciliations.accept');
        Route::post('conciliations/{conciliation}/counter', [ConciliationController::class, 'counter'])->name('conciliations.counter');

        // Spec 020 (US1, contracts §2 a §4): distribución de pesos de descargue.
        // Spec 020 (US4, contracts §1): bandeja, antes de `{distribution}`.
        Route::get('weight-distributions', [WeightDistributionController::class, 'index'])->name('weight-distributions.index');
        Route::get('weight-distributions/{distribution}', [WeightDistributionController::class, 'show'])->name('weight-distributions.show');
        Route::put('weight-distributions/{distribution}', [WeightDistributionController::class, 'update'])->name('weight-distributions.update');
        Route::post('weight-distributions/{distribution}/confirm', [WeightDistributionController::class, 'confirm'])->name('weight-distributions.confirm');
        // Spec 020 (US5, contracts §4b, FR-025): anular una confirmada; H1 (revisión T047): limitador propio.
        Route::post('weight-distributions/{distribution}/annul', [WeightDistributionController::class, 'annul'])->name('weight-distributions.annul')->middleware('throttle:weight-distribution-annul');
        // Spec 020 (US2, contracts §5 y §6): plantilla de Excel.
        Route::get('weight-distributions/{distribution}/template', [WeightDistributionController::class, 'template'])->name('weight-distributions.template')->middleware('throttle:weight-distribution-template');
        Route::post('weight-distributions/{distribution}/import', [WeightDistributionController::class, 'import'])->name('weight-distributions.import')->middleware('throttle:weight-distribution-import');
        // Spec 020 (US3, contracts §1b, FR-024): "Solicitar distribución" (reintento manual).
        Route::post('unload-receptions/{reception}/weight-distribution', [WeightDistributionController::class, 'request'])->name('unload-receptions.weight-distribution.request')->middleware('throttle:weight-distribution-request');

        // Spec 021 (US1 y US2, contracts §1 a §6): certificados de tratamiento y disposición.
        // `filters` antes de `{certificate}`.
        Route::get('certificates', [CertificateController::class, 'index'])->name('certificates.index');
        Route::get('certificates/filters', [CertificateController::class, 'filters'])->name('certificates.filters');
        Route::get('certificates/{certificate}', [CertificateController::class, 'show'])->name('certificates.show');
        Route::put('certificates/{certificate}', [CertificateController::class, 'update'])->name('certificates.update');
        Route::post('certificates/{certificate}/issue', [CertificateController::class, 'issue'])->name('certificates.issue')->middleware('throttle:manifest-signatures');
        Route::get('certificates/{certificate}/pdf', [CertificateController::class, 'pdf'])->name('certificates.pdf');
        Route::post('certificates/{certificate}/enable', [CertificateController::class, 'enable'])->name('certificates.enable');
        Route::post('certificates/{certificate}/retain', [CertificateController::class, 'retain'])->name('certificates.retain');
        Route::post('certificates/{certificate}/request-correction', [CertificateController::class, 'requestCorrection'])->name('certificates.request-correction');
        Route::post('certificates/{certificate}/answer-correction', [CertificateController::class, 'answerCorrection'])->name('certificates.answer-correction');
        Route::post('certificates/{certificate}/revoke', [CertificateController::class, 'revoke'])->name('certificates.revoke');
        // Spec 021 (T039; contracts §8; FR-026, FR-027): certificado del tercero (gestor externo).
        Route::get('service-requests/{serviceRequestUuid}/third-party-certificates', [ThirdPartyCertificateController::class, 'index'])->name('service-requests.third-party-certificates.index');
        Route::post('service-requests/{serviceRequestUuid}/third-party-certificates', [ThirdPartyCertificateController::class, 'store'])->name('service-requests.third-party-certificates.store')->middleware('throttle:files-upload');
        Route::get('third-party-certificates/{certificate}/file', [ThirdPartyCertificateController::class, 'file'])->name('third-party-certificates.file');

        // Spec 026 (contracts §1–§5): diseño de áreas de almacenamiento por sede.
        Route::get('branches/{branch}/storage-layout', [StorageLayoutController::class, 'show'])->name('storage-layout.show');
        Route::post('branches/{branch}/storage-floors', [StorageLayoutController::class, 'storeFloor'])->middleware('throttle:storage-layout-write')->name('storage-floors.store');
        Route::put('storage-floors/{floor}', [StorageLayoutController::class, 'updateFloor'])->middleware('throttle:storage-layout-write')->name('storage-floors.update');
        Route::delete('storage-floors/{floor}', [StorageLayoutController::class, 'destroyFloor'])->middleware('throttle:storage-layout-write')->name('storage-floors.destroy');
        Route::post('storage-floors/{floor}/areas', [StorageLayoutController::class, 'storeArea'])->middleware('throttle:storage-layout-write')->name('storage-areas.store');
        Route::put('storage-areas/{area}', [StorageLayoutController::class, 'updateArea'])->middleware('throttle:storage-layout-write')->name('storage-areas.update');
        Route::delete('storage-areas/{area}', [StorageLayoutController::class, 'destroyArea'])->middleware('throttle:storage-layout-write')->name('storage-areas.destroy');

        // Spec 027 (contracts §1 y §2): inventario de almacenamiento por sede.
        Route::get('branches/{branch}/storage-inventory', [StorageInventoryController::class, 'show'])->name('storage-inventory.show');
        Route::get('branches/{branch}/storage-inventory/unplaced', [StorageInventoryController::class, 'unplaced'])->name('storage-inventory.unplaced');
        Route::get('branches/{branch}/storage-inventory/search', [StorageInventoryController::class, 'search'])->middleware('throttle:storage-inventory-search')->name('storage-inventory.search');
        Route::get('storage-spaces/{space}/contents', [StorageInventoryController::class, 'contents'])->name('storage-spaces.contents');
        Route::get('storage-spaces/{space}/movements', [StorageInventoryController::class, 'spaceMovements'])->name('storage-spaces.movements');
        Route::get('storage-placements/{placement}/movements', [StorageInventoryController::class, 'placementMovements'])->name('storage-placements.movements');
        Route::get('received-lots/{lot}/storage-movements', [StorageInventoryController::class, 'lotMovements'])->name('received-lots.storage-movements');
        Route::get('received-lots/{lot}/storage-placements', [StorageInventoryController::class, 'lotPlacements'])->name('received-lots.storage-placements');
        Route::post('storage-placements', [StorageInventoryController::class, 'place'])->middleware('throttle:storage-inventory-write')->name('storage-placements.store');
        Route::post('storage-placements/{placement}/transfer', [StorageInventoryController::class, 'transfer'])->middleware('throttle:storage-inventory-write')->name('storage-placements.transfer');
        Route::post('storage-placements/{placement}/withdraw', [StorageInventoryController::class, 'withdraw'])->middleware('throttle:storage-inventory-write')->name('storage-placements.withdraw');
        Route::post('storage-placements/{placement}/treat', [StorageInventoryController::class, 'treat'])->middleware('throttle:storage-inventory-write')->name('storage-placements.treat');

        // Spec 025 (contracts §1–§9): registro de tratamientos del gestor.
        // Spec 028 (contracts §5): resumen de cantidades, historial y corrección a mano.
        Route::get('service-request-items/{item}/quantity-history', [WasteQuantityController::class, 'itemHistory'])->name('service-request-items.quantity-history');
        Route::post('service-request-items/{item}/quantity-corrections', [WasteQuantityController::class, 'correct'])->name('service-request-items.quantity-corrections');
        Route::get('received-lots/{lot}/quantity-history', [WasteQuantityController::class, 'lotHistory'])->name('received-lots.quantity-history');
        // Spec 028 (contracts §1): manejo Agrupado / Por residuo de un grupo recibido.
        Route::put('reception-group-handlings/{handling}', [ReceptionGroupHandlingController::class, 'update'])->name('reception-group-handlings.update');
        Route::get('treatment-executions/pending', [TreatmentExecutionController::class, 'pending'])->name('treatment-executions.pending');
        Route::post('treatment-executions/balance-closures', [TreatmentExecutionController::class, 'closeBalance'])->name('treatment-executions.close-balance');
        // Spec 028 (Clarification 22): cierres de un lote con sus evidencias y descarga de una evidencia.
        Route::get('treatment-executions/lots/{lot}/balance-closures', [TreatmentExecutionController::class, 'lotClosures'])->name('treatment-executions.lots.balance-closures');
        Route::get('treatment-executions/balance-closures/{closure}/evidences/{file}', [TreatmentExecutionController::class, 'downloadClosureEvidence'])->name('treatment-executions.balance-closures.evidences.download');
        Route::get('treatment-executions', [TreatmentExecutionController::class, 'index'])->name('treatment-executions.index');
        Route::post('treatment-executions', [TreatmentExecutionController::class, 'store'])->name('treatment-executions.store');
        Route::get('treatment-executions/{execution}', [TreatmentExecutionController::class, 'show'])->name('treatment-executions.show');
        Route::put('treatment-executions/{execution}', [TreatmentExecutionController::class, 'update'])->name('treatment-executions.update');
        Route::post('treatment-executions/{execution}/evidences', [TreatmentExecutionController::class, 'storeEvidence'])->name('treatment-executions.evidences.store')->middleware('throttle:files-upload');
        Route::get('treatment-executions/{execution}/evidences/{file}', [TreatmentExecutionController::class, 'downloadEvidence'])->name('treatment-executions.evidences.download');
        Route::delete('treatment-executions/{execution}/evidences/{file}', [TreatmentExecutionController::class, 'destroyEvidence'])->name('treatment-executions.evidences.destroy');
        Route::post('treatment-executions/{execution}/finalize', [TreatmentExecutionController::class, 'finalize'])->name('treatment-executions.finalize');
        Route::post('treatment-executions/{execution}/cancel', [TreatmentExecutionController::class, 'cancel'])->name('treatment-executions.cancel');

        // Subsistema TRANSVERSAL de archivos (esquema-bd: `files`). La
        // autorización real vive SIEMPRE en la entidad dueña (Policy
        // resuelta por FileController vía `File::resolveEntity()`) -- NO
        // hay permiso `files.*` propio, ver docblock de FileController.
        Route::post('files', [FileController::class, 'store'])->name('files.store')->middleware('throttle:files-upload');
        Route::get('files/{file}', [FileController::class, 'show'])->name('files.show');
        Route::get('files/{file}/download', [FileController::class, 'download'])->name('files.download');
        Route::delete('files/{file}', [FileController::class, 'destroy'])->name('files.destroy');
    });
});
