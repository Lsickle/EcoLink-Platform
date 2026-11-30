<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Módulo Usuarios y Seguridad -- primer lote RBAC. Alcance confirmado:
// solo se siembra el rol ADMINISTRADOR (los otros 8 roles del catálogo
// canónico, incluido AUDITOR, quedan fuera de este lote) y el catálogo fijo
// de 16 permisos de Usuarios/Roles/Permisos/Auditoría (15 originales +
// `users.deactivate`, separado de `users.activate` en el lote 3 -- hallazgo
// Medio de especialista-seguridad, mínimo privilegio). Desde 2026-07-14,
// ADMINISTRADOR también queda con `audit.read`/`audit.export` -- confirmado
// explícitamente por el usuario del proyecto (ver cabecera de
// RolePermissionSeeder). Desde 2026-07-15 (primer módulo real del dominio
// Residuos), el catálogo crece a 20 permisos con `waste_streams.read`/
// `waste_streams.manage`/`un_codes.read`/`un_codes.manage`, también
// asignados a ADMINISTRADOR. Batch 1/3 de Catálogos Maestros (mismo día):
// crece a 26 permisos con `geography.read`/`geography.manage`/
// `branch_types.read`/`branch_types.manage`/`organizational_areas.read`/
// `organizational_areas.manage` -- GAP señalado al hilo principal (sin
// `Catálogo de Permisos.md` disponible en esta sesión, códigos nuevos
// creados por consistencia con el patrón `.read`/`.manage` ya establecido,
// no por confirmación de negocio). Batch 2/3 de Catálogos Maestros (RESPEL,
// mismo día): crece a 32 permisos con `hazard_characteristics.read`/
// `hazard_characteristics.manage`/`waste_categories.read`/
// `waste_categories.manage`/`physical_states.read`/`physical_states.manage`
// -- mismo GAP, mismo patrón. Batch 3/3 (último) de Catálogos Maestros
// (mismo día): crece a 38 permisos con `packaging_types.read`/
// `packaging_types.manage`/`packaging_conditions.read`/
// `packaging_conditions.manage`/`vehicle_types.read`/`vehicle_types.manage`
// -- mismo GAP, mismo patrón. CRUD de Sedes + Contactos (2026-07-15, mismo
// GAP -- `Catálogo de Permisos.md` no cubre `branches`/`contacts`): crece a
// 46 permisos con `contacts.read`/`contacts.create`/`contacts.update` (sin
// `.delete`, criterio "solo revocar") y `branches.read`/`branches.create`/
// `branches.update`/`branches.activate`/`branches.deactivate`. CRUD de
// Vehículos (CU-051, 2026-07-16, mismo GAP de nomenclatura -- ver docblock
// de `PermissionSeeder`): crece a 51 permisos con `vehicles.read`/
// `vehicles.create`/`vehicles.update`/`vehicles.activate`/
// `vehicles.deactivate`. Este lote también siembra el segundo rol del
// catálogo canónico, `LOGÍSTICA` (rol #7 de 9), SOLO con `vehicles.read`
// (decisión ya confirmada: "los coordinadores de logística también pueden
// ver los vehículos de su organización" -- ver, no crear/editar). Módulo
// Tratamiento (RN-063/D-R02, 2026-07-17, mismo GAP -- ver docblock de
// `PermissionSeeder`): crece a 61 permisos con `treatments.read`/
// `treatments.create`/`treatments.update`/`treatments.activate`/
// `treatments.deactivate` y `branch_treatments.read`/`.create`/`.update`/
// `.activate`/`.deactivate`. Núcleo del Módulo Residuos (2026-07-18, mismo
// GAP -- ver docblock de `PermissionSeeder`): crece a 78 permisos con
// `waste_types.read`/`.manage`, `measurement_units.read`/`.manage`,
// `generation_frequencies.read`/`.manage`, `waste_operational_statuses.read`/
// `.manage` (4 catálogos maestros nuevos) y `wastes.read`/`.create`/
// `.update`/`.activate`/`.deactivate`/`.submit`/`.review`/`.classify`/
// `.reject` (CRUD + workflow de declaración). "Evaluación del Gestor"
// (`waste_treatment_approvals`, 2026-07-19, mismo GAP -- ver docblock de
// `PermissionSeeder`): crece a 82 permisos con `treatment_approvals.read`/
// `.create`/`.update`/`.evaluate`. "Residuos Preaprobados" (2026-07-19,
// mismo GAP): crece a 84 permisos con `preapproved_wastes.read`/`.manage`.
// CU-021 "Configurar Workflow" (2026-07-20, hallazgo especialista-seguridad):
// crece a 85 permisos con el permiso ÚNICO `workflows.manage`. Módulo
// Solicitudes de Servicio, Fase 1b (2026-07-19, mismo GAP): crece a 90
// permisos con `service_requests.read`/`.create`/`.update`/`.cancel`/
// `.evaluate`. Módulo Programación Logística, Fase 2a (2026-07-19, mismo
// GAP): crece a 94 permisos con `transport_schedules.read`/`.create`/
// `.update`/`.cancel`. Gap real de contrato detectado por el agente de
// frontend (2026-07-19, mismo GAP): crece a 99 permisos con
// `transport_personnel.read`/`.create`/`.update` y
// `transport_routes.read`/`.create`. Módulo Manifiesto de Cargue, Fase 3
// (2026-07-20, mismo GAP): crece a 104 permisos con `manifest_loads.read`/
// `.create`/`.update`/`.sign`/`.cancel`. Fase 4 "Cita de Recepción en
// Planta (bilateral)" (2026-07-21, mismo GAP): crece a 113 permisos con
// `branch_locations.read`/`.create`/`.update`, `unload_requests.read`/
// `.create`/`.update`/`.decide` y `plant_reception_schedules.read`/`.manage`.
// "Modalidad 3" (revisión especialista-seguridad, 2026-07-21, mismo GAP):
// crece a 116 permisos con `gestor_carrier_authorizations.read`/`.create`/
// `.revoke`. Módulo Manifiesto de Descargue, Fase 5 -- última fase del plan
// (2026-07-22, mismo GAP): crece a 121 permisos con `manifest_unloads.read`/
// `.create`/`.update`/`.sign`/`.cancel`. Cadena Generador -> Subgestor ->
// Gestor en Declaración de Residuos (2026-08-09): crece a 124 permisos con
// `generator_subgestor_relationships.read`/`.create`/`.revoke`. Carga
// Masiva de Generadores (CSV) por Subgestor/Gestor (2026-08-11): crece a
// 127 permisos con `generator_gestor_relationships.read`/`.create`/
// `.revoke` (vínculo DIRECTO Generador<->Gestor, sin permiso nuevo
// dedicado a la carga masiva en sí -- reutiliza estos dos módulos). Este
// test file no se había actualizado tras el primero de esos dos lotes --
// corregido aquí de una vez para ambos. ADMINISTRADOR queda con los 127
// permisos del catálogo completo.

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

test('siembra exactamente 162 permisos con los códigos exactos del catálogo', function () {
    // 136 desde la spec 014: + transport_routes.execute/.read_assigned/.void_checkpoint.
    // 137 desde la spec 015: + unload_receptions.weigh; 138: + organizations.update_unload_tolerance (US5; T029 lo renombró desde organizations.update).
    // 140 desde la spec 019: + conciliations.read/.manage.
    // 142 desde la spec 020: + weight_distributions.read/.manage; 143 con la anulación (T055): + weight_distributions.annul.
    // 146 desde la spec 021 (T005): + certificates.read/.manage/.revoke.
    // 148 desde la spec 023 (T005, R8): + notifications.templates.read/.manage.
    // 151 desde la spec 024 (T005, R7): + notifications.history.read/.resend/.export.
    // 154 desde la spec 025 (T005, R5): + treatments.executions.read/.manage/.close_balance.
    // 156 desde la spec 026 (T005, R5): + storage_areas.read/.manage; 157 desde la 028 (+ waste_quantities.correct); 158 desde la 027 (+ storage_inventory.operate).
    // 161 desde la 029 (+ certificates.sign_operations/.sign_plant_direction/.sign_logistics); 162 (+ unload_receptions.read).
    expect(Permission::query()->count())->toBe(162);

    $expectedCodes = [
        'users.create', 'users.read', 'users.update', 'users.delete', 'users.activate', 'users.deactivate', 'users.reset-password',
        'roles.create', 'roles.read', 'roles.update', 'roles.delete', 'roles.assign',
        'permissions.read', 'permissions.assign',
        'audit.read', 'audit.export',
        'waste_streams.read', 'waste_streams.manage',
        'un_codes.read', 'un_codes.manage',
        'geography.read', 'geography.manage',
        'branch_types.read', 'branch_types.manage',
        'organizational_areas.read', 'organizational_areas.manage',
        'hazard_characteristics.read', 'hazard_characteristics.manage',
        'waste_categories.read', 'waste_categories.manage',
        'physical_states.read', 'physical_states.manage',
        'packaging_types.read', 'packaging_types.manage',
        'packaging_conditions.read', 'packaging_conditions.manage',
        'vehicle_types.read', 'vehicle_types.manage',
        'contacts.read', 'contacts.create', 'contacts.update',
        'branches.read', 'branches.create', 'branches.update', 'branches.activate', 'branches.deactivate',
        'vehicles.read', 'vehicles.create', 'vehicles.update', 'vehicles.activate', 'vehicles.deactivate',
        'treatments.read', 'treatments.create', 'treatments.update', 'treatments.activate', 'treatments.deactivate',
        'branch_treatments.read', 'branch_treatments.create', 'branch_treatments.update', 'branch_treatments.activate', 'branch_treatments.deactivate',
        'waste_types.read', 'waste_types.manage',
        'measurement_units.read', 'measurement_units.manage',
        'generation_frequencies.read', 'generation_frequencies.manage',
        'waste_operational_statuses.read', 'waste_operational_statuses.manage',
        'wastes.read', 'wastes.create', 'wastes.update', 'wastes.activate', 'wastes.deactivate',
        'wastes.submit', 'wastes.review', 'wastes.classify', 'wastes.reject', 'wastes.suspend',
        'treatment_approvals.read', 'treatment_approvals.create', 'treatment_approvals.update', 'treatment_approvals.evaluate', 'treatment_approvals.approve',
        'preapproved_wastes.read', 'preapproved_wastes.manage',
        'workflows.manage',
        'service_requests.read', 'service_requests.create', 'service_requests.update', 'service_requests.cancel', 'service_requests.evaluate',
        'transport_schedules.read', 'transport_schedules.create', 'transport_schedules.update', 'transport_schedules.cancel',
        'transport_personnel.read', 'transport_personnel.create', 'transport_personnel.update',
        'transport_routes.read', 'transport_routes.create',
        // Spec 014 (data-model §5).
        'transport_routes.execute', 'transport_routes.read_assigned', 'transport_routes.void_checkpoint',
        'manifest_loads.read', 'manifest_loads.create', 'manifest_loads.update', 'manifest_loads.sign', 'manifest_loads.cancel',
        'branch_locations.read', 'branch_locations.create', 'branch_locations.update',
        'unload_requests.read', 'unload_requests.create', 'unload_requests.update', 'unload_requests.decide',
        'plant_reception_schedules.read', 'plant_reception_schedules.manage',
        'gestor_carrier_authorizations.read', 'gestor_carrier_authorizations.create', 'gestor_carrier_authorizations.revoke',
        'manifest_unloads.read', 'manifest_unloads.create', 'manifest_unloads.update', 'manifest_unloads.sign', 'manifest_unloads.cancel',
        // Spec 015 (data-model §8, R9): pesos de la planta y firma del receptor.
        'unload_receptions.weigh',
        // Spec 015 (US5): tolerancia de descargue de la propia organización.
        'organizations.update_unload_tolerance',
        'generator_subgestor_relationships.read', 'generator_subgestor_relationships.create', 'generator_subgestor_relationships.revoke',
        'generator_gestor_relationships.read', 'generator_gestor_relationships.create', 'generator_gestor_relationships.revoke',
        // Fase 2 (2026-08-15): vínculo Subgestor-Gestor y asignación delegada.
        'subgestor_gestor_relationships.read', 'subgestor_gestor_relationships.create', 'subgestor_gestor_relationships.revoke',
        'treatment_approvals.assign_delegated',
        // Spec 019 (R4): conciliación de pesos de descargue.
        'conciliations.read', 'conciliations.manage',
        // Spec 020 (R8): distribución de pesos de descargue.
        'weight_distributions.read', 'weight_distributions.manage', 'weight_distributions.annul',
        // Spec 021 (R10): certificados.
        'certificates.read', 'certificates.manage', 'certificates.revoke',
        // Spec 029 (FR-001): firmar por casilla.
        'certificates.sign_operations', 'certificates.sign_plant_direction', 'certificates.sign_logistics',
        // Spec 029 (Clarification 13): ver recepciones del lado de la planta.
        'unload_receptions.read',
        // Spec 023 (R8): administración de la bandeja de notificaciones.
        'notifications.templates.read', 'notifications.templates.manage',
        // Spec 024 (R7): historial de correos.
        'notifications.history.read', 'notifications.history.resend', 'notifications.history.export',
        // Spec 025 (R5): registro de tratamientos del gestor.
        'treatments.executions.read', 'treatments.executions.manage', 'treatments.executions.close_balance',
        // Spec 026 (R5): diseño de áreas de almacenamiento por sede.
        'storage_areas.read', 'storage_areas.manage',
        // Spec 028 (contracts §5): corrección manual de cantidades.
        'waste_quantities.correct',
        // Spec 027 (R7): operar el inventario de almacenamiento.
        'storage_inventory.operate',
    ];

    expect(Permission::query()->pluck('code')->sort()->values()->all())
        ->toBe(collect($expectedCodes)->sort()->values()->all());
});

test('los permisos sembrados son un catálogo global (tenant_organization_id nulo) y activo', function () {
    expect(Permission::query()->whereNotNull('tenant_organization_id')->exists())->toBeFalse()
        ->and(Permission::query()->where('is_active', false)->exists())->toBeFalse()
        ->and(Permission::query()->where('is_system', false)->exists())->toBeFalse();
});

test('governance.view y security.view NUNCA se siembran (D-U12)', function () {
    expect(Permission::query()->whereIn('code', ['governance.view', 'security.view'])->exists())->toBeFalse();
});

test('siembra ADMINISTRADOR, LOGÍSTICA, TECNICO_AMBIENTAL, OPERACIONES, CONDUCTOR_AUXILIAR (spec 014) y DIRECCION_PLANTA (spec 029)', function () {
    expect(Role::query()->count())->toBe(6);

    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->first();
    expect($administrador)->not->toBeNull()
        ->and($administrador->is_system)->toBeTrue()
        ->and($administrador->tenant_organization_id)->toBeNull();

    $logistica = Role::query()->where('code', 'LOGÍSTICA')->first();
    expect($logistica)->not->toBeNull()
        ->and($logistica->is_system)->toBeTrue()
        ->and($logistica->tenant_organization_id)->toBeNull();

    // Verificación de RBAC/privacidad por rol de negocio (2026-08-09):
    // TECNICO_AMBIENTAL (rol #5) y OPERACIONES (rol #6) del catálogo
    // canónico, sembrados para que ningún operador de Residuos necesite
    // ADMINISTRADOR completo -- ver docblock de RoleSeeder.
    $tecnicoAmbiental = Role::query()->where('code', 'TECNICO_AMBIENTAL')->first();
    expect($tecnicoAmbiental)->not->toBeNull()
        ->and($tecnicoAmbiental->is_system)->toBeTrue()
        ->and($tecnicoAmbiental->tenant_organization_id)->toBeNull();

    $operaciones = Role::query()->where('code', 'OPERACIONES')->first();
    expect($operaciones)->not->toBeNull()
        ->and($operaciones->is_system)->toBeTrue()
        ->and($operaciones->tenant_organization_id)->toBeNull();
});

test('OPERACIONES queda con wastes.*/treatment_approvals.read+create/relaciones comerciales/service_requests.* (lado declarante, relaciones con Generadores SOLO read+revoke) + el lado PLANTA RECEPTORA de descargue (unload_requests.read+decide/plant_reception_schedules.*/manifest_unloads.*/contacts.read)', function () {
    $operaciones = Role::query()->where('code', 'OPERACIONES')->firstOrFail();

    $codes = $operaciones->permissions()->pluck('code')->sort()->values()->all();

    expect($codes)->toBe(collect([
        'wastes.read', 'wastes.create', 'wastes.update', 'wastes.activate', 'wastes.deactivate',
        // SIN `wastes.reject` (WF-WST-014, decisión 2026-11-05): pedir
        // corrección es del Gestor (ADMINISTRADOR y TECNICO_AMBIENTAL).
        'wastes.submit', 'wastes.review', 'wastes.classify',
        'treatment_approvals.read', 'treatment_approvals.create',
        // Decisión del usuario (2026-10-12, hallazgo de seguridad): SIN los dos
        // `.create` -- junto con `contacts.read` permitían autoasignarse una
        // relación con cualquier Generador y leer sus contactos. Conserva
        // `.read` y `.revoke`.
        'generator_subgestor_relationships.read', 'generator_subgestor_relationships.revoke',
        'generator_gestor_relationships.read', 'generator_gestor_relationships.revoke',
        // Solicitudes de Servicio (2026-08-19): hasta hoy los cinco estaban
        // SOLO en ADMINISTRADOR y el rol operativo no podía ni crear una.
        'service_requests.read', 'service_requests.create', 'service_requests.update', 'service_requests.cancel',
        // `evaluate` también aquí: un SUBGESTOR puede ser destinatario, y su
        // rol operativo es este. A un GENERADOR no le habilita nada -- la
        // Policy exige además SER el destinatario, y nunca lo es.
        'service_requests.evaluate',
        // Reparto por lado (2026-10-12, decisión del usuario): OPERACIONES es
        // el lado PLANTA RECEPTORA -- decide la solicitud de descargue,
        // coordina la cita de recepción y gestiona el manifiesto de descargue.
        'unload_requests.read', 'unload_requests.decide',
        'plant_reception_schedules.read', 'plant_reception_schedules.manage',
        // Spec 009 (decisión del usuario, 2026-11-07): solo lectura de los
        // muelles, para escoger el muelle en el panel de la cita.
        'branch_locations.read',
        'manifest_unloads.read', 'manifest_unloads.create', 'manifest_unloads.update', 'manifest_unloads.sign', 'manifest_unloads.cancel',
        // Spec 015 (data-model §8, R9): pesos de la planta y firma del receptor.
        'unload_receptions.weigh',
        // Selector de `receiver_person_id` (firmante receptor del manifiesto).
        'contacts.read',
        // Spec 019 (R4): conciliación de pesos de descargue.
        'conciliations.read', 'conciliations.manage',
        // Spec 020 (R8): distribución de pesos de descargue.
        'weight_distributions.read', 'weight_distributions.manage', 'weight_distributions.annul',
        // Spec 021 (R10): certificados, sin `.revoke` (Clarification 18).
        'certificates.read', 'certificates.manage',
        // Spec 029 (FR-002): firma como Operaciones.
        'certificates.sign_operations',
        // Spec 029 (Clarification 13): lectura de recepciones (ya pesaba).
        'unload_receptions.read',
        // Spec 025 (R5, Clarification 5): registra y finaliza tratamientos.
        'treatments.executions.read', 'treatments.executions.manage', 'treatments.executions.close_balance',
        // Spec 026 (R5): ve el diseño de áreas de almacenamiento (solo lectura).
        'storage_areas.read',
        // Spec 027 (R7): opera el inventario de almacenamiento.
        'storage_inventory.operate',
    ])->sort()->values()->all());
});

// Desde 2026-08-19 TECNICO_AMBIENTAL ya no coincide EXACTAMENTE con
// `GESTOR_ONLY_CODES`: se le sumaron los dos de Solicitudes de Servicio, que
// deliberadamente NO son exclusivos de Gestor -- si lo fueran, una organización
// Subgestora no podría recibirlos, y desde el destinatario único un Subgestor sí
// evalúa las solicitudes que se le dirigen.
test('TECNICO_AMBIENTAL queda con GESTOR_ONLY_CODES de evaluación más las Solicitudes de Servicio', function () {
    $tecnicoAmbiental = Role::query()->where('code', 'TECNICO_AMBIENTAL')->firstOrFail();

    $codes = $tecnicoAmbiental->permissions()->pluck('code')->sort()->values()->all();

    expect($codes)->toBe(collect([
        'treatment_approvals.read', 'treatment_approvals.update', 'treatment_approvals.evaluate',
        'preapproved_wastes.read', 'preapproved_wastes.manage',
        'service_requests.read', 'service_requests.evaluate',
        // WF-WST-014 (decisión 2026-11-05): el técnico del Gestor pide corrección.
        'wastes.reject',
        // Spec 021 (R10, Clarification 9): revisa y firma el certificado.
        'certificates.read', 'certificates.manage',
        // Spec 025 (R5, Clarification 5): registra y finaliza tratamientos.
        'treatments.executions.read', 'treatments.executions.manage', 'treatments.executions.close_balance',
        // Spec 026 (R5): ve el diseño de áreas de almacenamiento (solo lectura).
        'storage_areas.read',
    ])->sort()->values()->all());

    // Los de Solicitudes NO entran al conjunto exclusivo de Gestor.
    expect(Permission::GESTOR_ONLY_CODES)->not->toContain('service_requests.evaluate')
        ->and(Permission::GESTOR_ONLY_CODES)->not->toContain('service_requests.read');
});

test('ADMINISTRADOR queda con todos los permisos de Usuarios, Roles, Permisos, Auditoría, Corrientes de Residuos, Códigos UN, Catálogos Maestros (geografía/tipos de sede/áreas organizacionales/características de peligrosidad/categorías de residuo/estados físicos/tipos de embalaje/estados del embalaje/tipos de vehículo), Sedes + Contactos, Vehículos, Tratamiento (tratamientos + tratamientos por sede), núcleo del Módulo Residuos (tipos de residuo/unidades de medida/frecuencias de generación/estados operativos + CRUD/workflow de residuos) y Evaluación del Gestor (waste_treatment_approvals)', function () {
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();

    $codes = $administrador->permissions()->pluck('code')->sort()->values()->all();

    $expected = collect([
        'users.create', 'users.read', 'users.update', 'users.delete', 'users.activate', 'users.deactivate', 'users.reset-password',
        'roles.create', 'roles.read', 'roles.update', 'roles.delete', 'roles.assign',
        'permissions.read', 'permissions.assign',
        'audit.read', 'audit.export',
        'waste_streams.read', 'waste_streams.manage',
        'un_codes.read', 'un_codes.manage',
        'geography.read', 'geography.manage',
        'branch_types.read', 'branch_types.manage',
        'organizational_areas.read', 'organizational_areas.manage',
        'hazard_characteristics.read', 'hazard_characteristics.manage',
        'waste_categories.read', 'waste_categories.manage',
        'physical_states.read', 'physical_states.manage',
        'packaging_types.read', 'packaging_types.manage',
        'packaging_conditions.read', 'packaging_conditions.manage',
        'vehicle_types.read', 'vehicle_types.manage',
        'contacts.read', 'contacts.create', 'contacts.update',
        'branches.read', 'branches.create', 'branches.update', 'branches.activate', 'branches.deactivate',
        'vehicles.read', 'vehicles.create', 'vehicles.update', 'vehicles.activate', 'vehicles.deactivate',
        'treatments.read', 'treatments.create', 'treatments.update', 'treatments.activate', 'treatments.deactivate',
        'branch_treatments.read', 'branch_treatments.create', 'branch_treatments.update', 'branch_treatments.activate', 'branch_treatments.deactivate',
        'waste_types.read', 'waste_types.manage',
        'measurement_units.read', 'measurement_units.manage',
        'generation_frequencies.read', 'generation_frequencies.manage',
        'waste_operational_statuses.read', 'waste_operational_statuses.manage',
        'wastes.read', 'wastes.create', 'wastes.update', 'wastes.activate', 'wastes.deactivate',
        'wastes.submit', 'wastes.review', 'wastes.classify', 'wastes.reject', 'wastes.suspend',
        'treatment_approvals.read', 'treatment_approvals.create', 'treatment_approvals.update', 'treatment_approvals.evaluate', 'treatment_approvals.approve',
        'preapproved_wastes.read', 'preapproved_wastes.manage',
        'workflows.manage',
        'service_requests.read', 'service_requests.create', 'service_requests.update', 'service_requests.cancel', 'service_requests.evaluate',
        'transport_schedules.read', 'transport_schedules.create', 'transport_schedules.update', 'transport_schedules.cancel',
        'transport_personnel.read', 'transport_personnel.create', 'transport_personnel.update',
        'transport_routes.read', 'transport_routes.create',
        // Spec 014 (data-model §5): ejecutar y anular marcas; `.read_assigned` es solo del Conductor/Auxiliar.
        'transport_routes.execute', 'transport_routes.void_checkpoint',
        'manifest_loads.read', 'manifest_loads.create', 'manifest_loads.update', 'manifest_loads.sign', 'manifest_loads.cancel',
        'branch_locations.read', 'branch_locations.create', 'branch_locations.update',
        'unload_requests.read', 'unload_requests.create', 'unload_requests.update', 'unload_requests.decide',
        'plant_reception_schedules.read', 'plant_reception_schedules.manage',
        'gestor_carrier_authorizations.read', 'gestor_carrier_authorizations.create', 'gestor_carrier_authorizations.revoke',
        'manifest_unloads.read', 'manifest_unloads.create', 'manifest_unloads.update', 'manifest_unloads.sign', 'manifest_unloads.cancel',
        // Spec 015 (data-model §8, R9): pesos de la planta y firma del receptor.
        'unload_receptions.weigh',
        // Spec 015 (US5): tolerancia de descargue de la propia organización.
        'organizations.update_unload_tolerance',
        'generator_subgestor_relationships.read', 'generator_subgestor_relationships.create', 'generator_subgestor_relationships.revoke',
        'generator_gestor_relationships.read', 'generator_gestor_relationships.create', 'generator_gestor_relationships.revoke',
        // Fase 2 (2026-08-15): vínculo Subgestor-Gestor y asignación delegada.
        'subgestor_gestor_relationships.read', 'subgestor_gestor_relationships.create', 'subgestor_gestor_relationships.revoke',
        'treatment_approvals.assign_delegated',
        // Spec 019 (R4): conciliación de pesos de descargue.
        'conciliations.read', 'conciliations.manage',
        // Spec 020 (R8): distribución de pesos de descargue.
        'weight_distributions.read', 'weight_distributions.manage', 'weight_distributions.annul',
        // Spec 021 (R10): certificados.
        'certificates.read', 'certificates.manage', 'certificates.revoke',
        // Spec 029 (FR-001): firmar por casilla.
        'certificates.sign_operations', 'certificates.sign_plant_direction', 'certificates.sign_logistics',
        // Spec 029 (Clarification 13): ver recepciones del lado de la planta.
        'unload_receptions.read',
        // Spec 023 (R8): administración de la bandeja de notificaciones.
        'notifications.templates.read', 'notifications.templates.manage',
        // Spec 024 (R7): historial de correos.
        'notifications.history.read', 'notifications.history.resend', 'notifications.history.export',
        // Spec 025 (R5): registro de tratamientos del gestor.
        'treatments.executions.read', 'treatments.executions.manage', 'treatments.executions.close_balance',
        // Spec 026 (R5): diseño de áreas de almacenamiento por sede.
        'storage_areas.read', 'storage_areas.manage',
        // Spec 028 (contracts §5): corrección manual de cantidades.
        'waste_quantities.correct',
        // Spec 027 (R7): operar el inventario de almacenamiento.
        'storage_inventory.operate',
    ])->sort()->values()->all();

    expect($codes)->toBe($expected);
});

/**
 * Hallazgo Alto (revisión de seguridad Programación/Dispatch, 2026-07-19,
 * decisión confirmada por el usuario): `transport_schedules.*` se agrega a
 * LOGÍSTICA -- sin esto, un usuario con SOLO este rol quedaba bloqueado en
 * TODO el ciclo de `TransportScheduleController`, pese a que
 * `TransportScheduleWorkflowSeeder` YA lo autorizaba como actor de workflow
 * (ver `TransportScheduleControllerTest`, "un actor con SOLO el rol
 * LOGÍSTICA real..."). `transport_personnel.read` (mismo criterio que
 * `vehicles.read`, solo lectura) y `transport_routes.read`/`.create`
 * (completo, mismo criterio que `transport_schedules.*`) se agregan en el
 * mismo lote que resuelve el gap real de contrato señalado por el agente de
 * frontend -- ver docblock de `RolePermissionSeeder::LOGISTICA_PERMISSION_CODES`.
 */
test('LOGÍSTICA queda con el lado TRANSPORTADOR: vehicles.read + contacts.read + transport_personnel.read + service_requests.read/branches.read/geography.read (solo lectura) + transport_schedules.*/transport_routes.*/manifest_loads.*/plant_reception_schedules.*/gestor_carrier_authorizations.* completos + unload_requests.read/create/update + manifest_unloads.read/sign', function () {
    $logistica = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();

    $codes = $logistica->permissions()->pluck('code')->sort()->values()->all();

    expect($codes)->toBe(collect([
        'vehicles.read',
        'contacts.read',
        'transport_schedules.read', 'transport_schedules.create', 'transport_schedules.update', 'transport_schedules.cancel',
        'transport_personnel.read',
        'transport_routes.read', 'transport_routes.create',
        // Spec 014 (data-model §5): ejecutar y anular marcas; `.read_assigned` es solo del Conductor/Auxiliar.
        'transport_routes.execute', 'transport_routes.void_checkpoint',
        'manifest_loads.read', 'manifest_loads.create', 'manifest_loads.update', 'manifest_loads.sign', 'manifest_loads.cancel',
        // Reparto por lado (2026-10-12, decisión del usuario): SIN
        // `unload_requests.decide` ni `manifest_unloads.create/update/cancel`
        // -- exclusivos de la planta receptora, ahora en OPERACIONES.
        'unload_requests.read', 'unload_requests.create', 'unload_requests.update',
        'plant_reception_schedules.read', 'plant_reception_schedules.manage',
        'gestor_carrier_authorizations.read', 'gestor_carrier_authorizations.create', 'gestor_carrier_authorizations.revoke',
        'manifest_unloads.read', 'manifest_unloads.sign',
        // Calendario viejo de Programación Logística (decisión del usuario,
        // 2026-11-09): solo lectura, ver LogisticaCalendarPermissionsTest.
        'service_requests.read', 'branches.read', 'geography.read',
        // Spec 019 (R4): conciliación de pesos de descargue.
        'conciliations.read', 'conciliations.manage',
        // Spec 020 (R8): distribución de pesos de descargue.
        'weight_distributions.read', 'weight_distributions.manage', 'weight_distributions.annul',
        // Spec 021 (R10): certificados, sin `.revoke` (Clarification 18).
        'certificates.read', 'certificates.manage',
        // Spec 029 (FR-002): firma como Logística.
        'certificates.sign_logistics',
    ])->sort()->values()->all());
});

/**
 * Reparto por lado (2026-10-12): dev local y staging corren `migrate --seed`
 * SIN `:fresh`, así que quitar un código del array no basta -- las filas ya
 * sembradas de `role_permissions` siguen activas. El seeder debe DESACTIVARLAS
 * (`is_active=false`, nunca borrarlas -- mismo criterio que
 * `PermissionController::revokeFromRole()`).
 */
test('re-ejecutar el seeder sobre una base con el reparto VIEJO desactiva (sin borrar) los 4 permisos del lado receptor que LOGÍSTICA ya tenía', function () {
    $logistica = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $retiredCodes = ['unload_requests.decide', 'manifest_unloads.create', 'manifest_unloads.update', 'manifest_unloads.cancel'];
    $retiredPermissionIds = Permission::query()->whereIn('code', $retiredCodes)->pluck('id');

    // Estado viejo: los 4 códigos activos en LOGÍSTICA.
    foreach ($retiredPermissionIds as $permissionId) {
        RolePermission::query()->updateOrCreate(
            ['role_id' => $logistica->id, 'permission_id' => $permissionId],
            ['is_active' => true],
        );
    }

    $actor = User::factory()->create();
    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $logistica->id, 'is_active' => true]);

    expect($actor->hasPermission('unload_requests.decide'))->toBeTrue();

    $this->seed(RolePermissionSeeder::class);

    $rows = RolePermission::query()
        ->where('role_id', $logistica->id)
        ->whereIn('permission_id', $retiredPermissionIds)
        ->get();

    expect($rows)->toHaveCount(4)
        ->and($rows->every(fn (RolePermission $row) => $row->is_active === false))->toBeTrue()
        ->and($rows->every(fn (RolePermission $row) => $row->deleted_at === null))->toBeTrue();

    foreach ($retiredCodes as $code) {
        expect($actor->hasPermission($code))->toBeFalse();
    }

    // Lo que LOGÍSTICA conserva sigue activo, y ADMINISTRADOR no pierde nada.
    expect($actor->hasPermission('unload_requests.create'))->toBeTrue()
        ->and($actor->hasPermission('manifest_unloads.sign'))->toBeTrue()
        ->and(RolePermission::query()->where('role_id', $logistica->id)->where('is_active', true)->count())->toBe(37);

    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();

    // 135 desde la spec 014: todo el catálogo menos transport_routes.read_assigned; 136 desde la 015 (+ unload_receptions.weigh); 137 (+ organizations.update_unload_tolerance).
    // 139 desde la spec 019 (+ conciliations.*); 142 desde la spec 020 (+ weight_distributions.read/.manage/.annul); 145 desde la 021 (+ certificates.*); 147 desde la 023 (+ notifications.templates.*); 150 desde la 024 (+ notifications.history.*); 153 desde la 025 (+ treatments.executions.*); 155 desde la 026 (+ storage_areas.*); 156 desde la 028 (+ waste_quantities.correct); 157 desde la 027 (+ storage_inventory.operate).
    // 161 desde la 029 (+ certificates.sign_*, unload_receptions.read).
    expect(RolePermission::query()->where('role_id', $administrador->id)->where('is_active', true)->count())->toBe(161);

    // Idempotente: otra corrida no reactiva ni duplica nada.
    $this->seed(RolePermissionSeeder::class);

    expect(RolePermission::query()->where('role_id', $logistica->id)->count())->toBe(41)
        ->and(RolePermission::query()->where('role_id', $logistica->id)->where('is_active', true)->count())->toBe(37);
});

/**
 * Decisión del usuario (2026-10-12, hallazgo de seguridad): con `contacts.read`
 * + los dos `.create` de relaciones comerciales, un usuario OPERACIONES podía
 * autoasignarse una relación con cualquier Generador y leer sus contactos vía
 * `OrganizationController::contacts()`. Mismo patrón de retiro explícito que
 * LOGÍSTICA: la fila se DESACTIVA, nunca se borra.
 */
test('re-ejecutar el seeder sobre una base ya sembrada desactiva (sin borrar) los 2 permisos .create de relaciones con Generadores que OPERACIONES ya tenía', function () {
    $operaciones = Role::query()->where('code', 'OPERACIONES')->firstOrFail();
    $retiredCodes = ['generator_subgestor_relationships.create', 'generator_gestor_relationships.create'];
    $retiredPermissionIds = Permission::query()->whereIn('code', $retiredCodes)->pluck('id');

    // Estado viejo: los 2 códigos activos en OPERACIONES.
    foreach ($retiredPermissionIds as $permissionId) {
        RolePermission::query()->updateOrCreate(
            ['role_id' => $operaciones->id, 'permission_id' => $permissionId],
            ['is_active' => true],
        );
    }

    $actor = User::factory()->create();
    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $operaciones->id, 'is_active' => true]);

    expect($actor->hasPermission('generator_subgestor_relationships.create'))->toBeTrue()
        ->and($actor->hasPermission('generator_gestor_relationships.create'))->toBeTrue();

    $this->seed(RolePermissionSeeder::class);

    $rows = RolePermission::query()
        ->where('role_id', $operaciones->id)
        ->whereIn('permission_id', $retiredPermissionIds)
        ->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->every(fn (RolePermission $row) => $row->is_active === false))->toBeTrue()
        ->and($rows->every(fn (RolePermission $row) => $row->deleted_at === null))->toBeTrue();

    foreach ($retiredCodes as $code) {
        expect($actor->hasPermission($code))->toBeFalse();
    }

    // Conserva `.read`/`.revoke` y el resto; ADMINISTRADOR no pierde los `.create`.
    foreach (['generator_subgestor_relationships.read', 'generator_subgestor_relationships.revoke', 'generator_gestor_relationships.read', 'generator_gestor_relationships.revoke', 'contacts.read'] as $code) {
        expect($actor->hasPermission($code))->toBeTrue();
    }

    // 30 desde la spec 009 (2026-11-07): + `branch_locations.read`; 31 desde la 015: + `unload_receptions.weigh`.
    // 36 desde la spec 020: + `weight_distributions.read`/`.manage`/`.annul`; 38 desde la 021: + `certificates.read`/`.manage`; 41 desde la 025: + `treatments.executions.*`; 42 desde la 026: + `storage_areas.read`; 43 desde la 027: + `storage_inventory.operate`.
    expect(RolePermission::query()->where('role_id', $operaciones->id)->where('is_active', true)->count())->toBe(45);

    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    $administradorCodes = $administrador->permissions()->wherePivot('is_active', true)->pluck('code')->all();

    expect($administradorCodes)->toHaveCount(161)
        ->and($administradorCodes)->toContain('generator_subgestor_relationships.create')
        ->and($administradorCodes)->toContain('generator_gestor_relationships.create');

    // Idempotente: otra corrida no reactiva ni duplica nada.
    $this->seed(RolePermissionSeeder::class);

    // 32 filas / 30 activas desde la spec 009 (2026-11-07): + `branch_locations.read`; 33 / 31 desde la 015.
    // 38 / 36 desde la spec 020; 40 / 38 desde la 021; 43 / 41 desde la 025; 44 / 42 desde la 026; 45 / 43 desde la 027.
    expect(RolePermission::query()->where('role_id', $operaciones->id)->count())->toBe(47)
        ->and(RolePermission::query()->where('role_id', $operaciones->id)->where('is_active', true)->count())->toBe(45);
});

test('ADMINISTRADOR queda con los permisos de auditoría (audit.read/audit.export) -- confirmado explícitamente por el usuario 2026-07-14', function () {
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();

    $codes = $administrador->permissions()->pluck('code')->all();

    expect($codes)->toContain('audit.read')
        ->and($codes)->toContain('audit.export');
});

test('marca is_critical=true solo en los 5 permisos confirmados por el usuario (users.deactivate queda fuera)', function () {
    $expectedCritical = [
        'users.delete',
        'roles.delete',
        'users.reset-password',
        'roles.assign',
        'permissions.assign',
    ];

    expect(Permission::query()->where('is_critical', true)->pluck('code')->sort()->values()->all())
        ->toBe(collect($expectedCritical)->sort()->values()->all());

    expect(Permission::query()->where('is_critical', false)->count())->toBe(162 - count($expectedCritical));
});

test('los seeders son idempotentes (correr dos veces no duplica filas)', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect(Permission::query()->count())->toBe(162)
        ->and(Role::query()->count())->toBe(6)
        ->and(Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail()->permissions()->count())->toBe(161)
        // 27 desde 2026-11-09: + `service_requests.read`/`branches.read`/`geography.read` (Calendario viejo).
        // 29 desde la spec 014: + `transport_routes.execute`/`.void_checkpoint`; 31 desde la 019: + `conciliations.*`; 34 desde la 020: + `weight_distributions.*`; 36 desde la 021: + `certificates.read`/`.manage`.
        ->and(Role::query()->where('code', 'LOGÍSTICA')->firstOrFail()->permissions()->count())->toBe(37)
        ->and(Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->firstOrFail()->permissions()->count())->toBe(4)
        // 30 desde la spec 009 (2026-11-07): + `branch_locations.read`; 31 desde la 015: + `unload_receptions.weigh`; 33 desde la 019: + `conciliations.*`; 36 desde la 020: + `weight_distributions.*`; 38 desde la 021: + `certificates.read`/`.manage`; 41 desde la 025: + `treatments.executions.*`; 43 desde la 027: + `storage_areas.read` (026) y `storage_inventory.operate`.
        ->and(Role::query()->where('code', 'OPERACIONES')->firstOrFail()->permissions()->count())->toBe(45)
        // 10 desde la spec 021: + `certificates.read`/`.manage`; 13 desde la 025: + `treatments.executions.*`; 14 desde la 026: + `storage_areas.read`.
        ->and(Role::query()->where('code', 'TECNICO_AMBIENTAL')->firstOrFail()->permissions()->count())->toBe(14);
});

// WF-WST-014 (decisión 2026-11-05): pedir corrección pasa al lado Gestor. Una
// base ya sembrada con `wastes.reject` activo en OPERACIONES lo pierde (fila
// desactivada, no borrada) y TECNICO_AMBIENTAL lo gana.
test('WF-WST-014 (decisión 2026-11-05): tras el seeder, TECNICO_AMBIENTAL tiene wastes.reject y OPERACIONES ya no, aunque lo tuviera', function () {
    $operaciones = Role::query()->where('code', 'OPERACIONES')->firstOrFail();
    $tecnicoAmbiental = Role::query()->where('code', 'TECNICO_AMBIENTAL')->firstOrFail();
    $rejectId = Permission::query()->where('code', 'wastes.reject')->value('id');

    // Estado viejo: OPERACIONES con wastes.reject activo.
    RolePermission::query()->updateOrCreate(
        ['role_id' => $operaciones->id, 'permission_id' => $rejectId],
        ['is_active' => true],
    );

    $this->seed(RolePermissionSeeder::class);

    $row = RolePermission::query()->where('role_id', $operaciones->id)->where('permission_id', $rejectId)->sole();
    expect($row->is_active)->toBeFalse()
        ->and($row->deleted_at)->toBeNull()
        ->and($tecnicoAmbiental->permissions()->wherePivot('is_active', true)->pluck('code')->all())->toContain('wastes.reject');
});

test('spec 010 R12: el nombre visible de plant_reception_schedules.manage es el de programar y notificar', function () {
    $this->seed(PermissionSeeder::class);

    expect(Permission::query()->where('code', 'plant_reception_schedules.manage')->value('name'))
        ->toBe('Programar y notificar citas de recepción en planta');
});

test('spec 010 R12: volver a sembrar actualiza el nombre de un permiso ya existente', function () {
    $this->seed(PermissionSeeder::class);
    Permission::query()->where('code', 'plant_reception_schedules.manage')->update(['name' => 'Proponer/contraproponer/confirmar/reprogramar citas de recepción en planta']);

    $this->seed(PermissionSeeder::class);

    expect(Permission::query()->where('code', 'plant_reception_schedules.manage')->value('name'))
        ->toBe('Programar y notificar citas de recepción en planta');
});
