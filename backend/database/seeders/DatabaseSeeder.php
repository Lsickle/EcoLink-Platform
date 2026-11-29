<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(UserStatusSeeder::class);
        $this->call(PermissionSeeder::class);
        $this->call(RoleSeeder::class);
        $this->call(RolePermissionSeeder::class);
        $this->call(BusinessRoleSeeder::class);
        // Catálogo de los 7 grupos temáticos del sidebar (2026-09-28) --
        // redundante e idempotente respecto al backfill de la migración
        // `2026_09_28_000003_backfill_organization_sidebar_modules_table`
        // (dev/CI únicamente, ver docblock del seeder).
        $this->call(SidebarModuleSeeder::class);
        $this->call(OrganizationStatusSeeder::class);
        // Debe correr justo después de OrganizationStatusSeeder (necesita el
        // estado ACT) y antes de cualquier consumidor del gate de plataforma
        // (p. ej. user:create-admin) -- ver PlatformOrganizationSeeder.
        $this->call(PlatformOrganizationSeeder::class);
        // Incidente 2026-07-16: la cuenta admin real del proyecto
        // (luisdelahoz0@gmail.com) solo se creaba a mano vía
        // `user:create-admin` y nunca quedaba sembrada -- cada reset de la
        // BD de desarrollo la borraba. Debe correr justo después de
        // PlatformOrganizationSeeder (misma dependencia que el comando que
        // reutiliza), ver docblock de PlatformAdminSeeder.
        $this->call(PlatformAdminSeeder::class);
        // Cuentas de los socios de EcoLink, mismo rol ADMINISTRADOR (2026-11-27).
        $this->call(PlatformPartnersSeeder::class);
        // Batch 1/3 de Catálogos Maestros (2026-07-15): orden en cascada
        // países -> departamentos -> municipios -> localidades (cada
        // seeder reconstruye el mapeo padre->hijo consultando la fuente
        // JSON + la tabla ya sembrada, ver docblock de cada uno).
        $this->call(CountrySeeder::class);
        $this->call(DepartmentSeeder::class);
        $this->call(MunicipalitySeeder::class);
        $this->call(LocalitySeeder::class);
        $this->call(BranchTypeSeeder::class);
        $this->call(WasteStreamSeeder::class);
        $this->call(UnCodeSeeder::class);
        // Batch 2/3 de Catálogos Maestros (RESPEL): 3 catálogos globales sin
        // dependencias entre sí ni con los anteriores.
        $this->call(HazardCharacteristicSeeder::class);
        $this->call(WasteCategorySeeder::class);
        $this->call(PhysicalStateSeeder::class);
        // Batch 3/3 (último) de Catálogos Maestros: 3 catálogos globales sin
        // dependencias entre sí ni con los anteriores. `packaging_types`
        // tiene datos reales; `packaging_conditions`/`vehicle_types` son
        // PROVISIONALES (ver AVISO en sus propios seeders).
        $this->call(PackagingTypeSeeder::class);
        $this->call(PackagingConditionSeeder::class);
        $this->call(VehicleTypeSeeder::class);

        // Módulo Tratamiento (RN-063/D-R02): catálogo GLOBAL de 15
        // tratamientos ambientales reales -- sin dependencias de otros
        // seeders de este bloque.
        $this->call(TreatmentSeeder::class);

        // Motor de Workflow genérico (D-WF-01/D-WF-02): catálogo BASE
        // "respel_statuses" (11 filas, bajo la organización PLATAFORMA --
        // debe correr DESPUÉS de PlatformOrganizationSeeder, ya sembrado
        // arriba) + workflow BASE "RESPEL" con sus transiciones/roles
        // (debe correr DESPUÉS de RoleSeeder, ya sembrado arriba, y de
        // RespelStatusSeeder por dependencia lógica de vocabulario).
        // `WasteTreatmentApprovalController` ya consume este motor
        // (`technical_status_id`/`commercial_status_id` FK reales, item
        // 17/D-WF-02) -- este orden de siembra es requisito, no solo
        // documentación.
        $this->call(RespelStatusSeeder::class);
        $this->call(WorkflowSeeder::class);

        // Núcleo del Módulo Residuos (declaración + clasificación): 4
        // catálogos globales nuevos, mismo patrón exacto que los Batches 1-3
        // de Catálogos Maestros -- sin dependencias entre sí ni con los
        // anteriores.
        $this->call(WasteTypeSeeder::class);
        $this->call(MeasurementUnitSeeder::class);
        $this->call(GenerationFrequencySeeder::class);
        $this->call(WasteOperationalStatusSeeder::class);

        // Datos de demostración (no de catálogo crítico): 3 organizaciones
        // reales (Generador/Gestor/Subgestor) con sedes y contactos -- ver
        // docblock de DemoOrganizationsSeeder.
        $this->call(DemoOrganizationsSeeder::class);

        // Catálogo Maestro "Áreas Organizacionales": jerarquía de demo (1
        // raíz + 3 hijas) por cada una de las 3 organizaciones demo -- debe
        // correr DESPUÉS de DemoOrganizationsSeeder (ya corrió arriba).
        $this->call(OrganizationalAreaSeeder::class);

        // CRUD de Vehículos (CU-051): 15 vehículos de demo (5 por
        // organización) -- debe correr DESPUÉS de DemoOrganizationsSeeder y
        // VehicleTypeSeeder (ambos ya corrieron arriba).
        $this->call(DemoVehiclesSeeder::class);

        // Módulo Tratamiento: habilita branch_treatments de demo en las 3
        // sedes de la organización Gestor -- debe correr DESPUÉS de
        // DemoOrganizationsSeeder, TreatmentSeeder y WasteStreamSeeder
        // (todos ya corrieron arriba).
        $this->call(DemoBranchTreatmentsSeeder::class);

        // Núcleo del Módulo Residuos: 5 residuos de demo cada una para
        // Immetal (Generador) y LogVerde (Subgestor) -- NO para EcoTrata
        // (Gestor), clasificados con corrientes Y/A que calzan con los
        // `branch_treatments` ya sembrados de EcoTrata, sin ninguna
        // `WasteTreatmentApproval` creada -- debe correr DESPUÉS de
        // DemoOrganizationsSeeder, DemoBranchTreatmentsSeeder (dependencia
        // lógica) y los catálogos del núcleo de Residuos (todos ya
        // sembrados arriba).
        $this->call(DemoWastesSeeder::class);

        // "Residuos Preaprobados": 3 residuos de referencia de EcoTrata
        // (única organización demo con branch_treatments), cada uno con una
        // WasteTreatmentApproval ya aprobada (ambos ejes) -- alimenta con
        // datos reales el mecanismo de matching dinámico ya existente
        // (WasteTreatmentApprovalController::preapprovedMatches()) contra
        // los residuos de Immetal/LogVerde recién sembrados arriba. Debe
        // correr DESPUÉS de DemoBranchTreatmentsSeeder y DemoWastesSeeder
        // (dependencia lógica, sin FK directa).
        $this->call(DemoPreapprovedWastesSeeder::class);

        // 15 usuarios de demo (5 por organización, mezcla ADMINISTRADOR/
        // LOGÍSTICA/OPERACIONES) -- debe correr DESPUÉS de
        // DemoOrganizationsSeeder y de RoleSeeder (roles LOGÍSTICA y
        // OPERACIONES, ya sembrados arriba).
        $this->call(DemoUsersSeeder::class);

        // Vincula a Immetal (Generador) con LogVerde (Subgestor) y EcoTrata
        // (Gestor) -- habilita probar en staging la visibilidad cross-tenant
        // Subgestor/Gestor->Generador (pedido explícito del usuario,
        // 2026-08-11) sin crear la relación a mano. Debe correr DESPUÉS de
        // DemoUsersSeeder (usa a Ricardo Peña/Diana López como actor).
        $this->call(DemoGeneratorRelationshipsSeeder::class);

        // Módulo Solicitudes de Servicio, Fase 1a (D-S02/D-S04/D-S09/D-S10):
        // 4 catálogos globales nuevos (sin dependencias entre sí) + el
        // workflow BASE "Solicitud de Servicio" (entity_type=SERVICE) --
        // debe correr DESPUÉS de WorkflowSeeder/RespelStatusSeeder (mismo
        // motor de Workflow genérico) y de los seeders de Residuos/
        // Tratamiento ya sembrados arriba (dependencia real:
        // waste_treatment_approvals/wastes deben existir antes de que el
        // siguiente lote -- controller/policies -- pueda crear solicitudes
        // reales; este lote solo siembra catálogo+workflow, sin datos de
        // demo de waste_service_requests todavía). ServiceRequestWorkflowSeeder
        // depende de BusinessRoleSeeder (GENERATOR/GESTOR) y RoleSeeder
        // (ADMINISTRADOR), ambos ya sembrados arriba.
        $this->call(ServiceStatusSeeder::class);
        $this->call(ServiceItemStatusSeeder::class);
        $this->call(CancellationReasonSeeder::class);
        $this->call(CarteraStatusSeeder::class);
        $this->call(ServiceRequestWorkflowSeeder::class);

        // Módulo Programación Logística, Fase 2a (D-PRG-01 a D-PRG-14):
        // catálogo BASE "transport_statuses" (7 filas, bajo la organización
        // PLATAFORMA -- debe correr DESPUÉS de PlatformOrganizationSeeder,
        // ya sembrado arriba) + workflow BASE "Programación de Transporte"
        // (entity_type=SCHEDULING) -- debe correr DESPUÉS de RoleSeeder
        // (rol LOGÍSTICA/ADMINISTRADOR, ya sembrados arriba). Sin datos de
        // demo de transport_schedules todavía -- esta fase es solo esquema +
        // catálogo + workflow, sin controller/policies (próxima tarea).
        $this->call(TransportStatusSeeder::class);
        $this->call(TransportScheduleWorkflowSeeder::class);
        // Spec 012 (FR-019): workflow del recorrido de recolección.
        $this->call(TransportRouteWorkflowSeeder::class);

        // Vista "Programación por Localidad" (mapa de Bogotá): datos demo de
        // `transport_schedules` repartidos en 6 localidades (Chapinero + 5
        // sedes nuevas de Immetal) -- debe correr DESPUÉS de
        // DemoOrganizationsSeeder, DemoVehiclesSeeder,
        // DemoBranchTreatmentsSeeder, LocalitySeeder (todos ya sembrados
        // arriba) y TransportStatusSeeder/TransportScheduleWorkflowSeeder
        // (recién sembrados). Ver docblock de DemoTransportSchedulesSeeder.
        $this->call(DemoTransportSchedulesSeeder::class);

        // Módulo Manifiesto de Cargue, Fase 3: catálogo BASE
        // "manifest_statuses" (8 filas, bajo la organización PLATAFORMA --
        // debe correr DESPUÉS de PlatformOrganizationSeeder, ya sembrado
        // arriba) + workflow BASE "Manifiesto de Cargue" (entity_type=MANIFEST)
        // -- debe correr DESPUÉS de RoleSeeder (rol LOGÍSTICA, ya sembrado
        // arriba). Sin datos de demo de manifest_loads todavía.
        $this->call(ManifestStatusSeeder::class);
        $this->call(ManifestLoadWorkflowSeeder::class);

        // Módulo Cita de Recepción en Planta, Fase 4: catálogo BASE
        // "unload_request_statuses" (DRAFT/SUBMITTED/APPROVED/REJECTED) +
        // workflow BASE "Solicitud de Descargue" (entity_type=TRANSPORT) --
        // debe correr DESPUÉS de RoleSeeder (rol LOGÍSTICA, ya sembrado
        // arriba). Sin datos de demo de unload_requests todavía.
        $this->call(UnloadRequestStatusSeeder::class);
        $this->call(UnloadRequestWorkflowSeeder::class);

        // Módulo Manifiesto de Descargue, Fase 5 (última fase del plan):
        // workflow BASE "MANIFEST_UNLOAD" (entity_type=MANIFEST, MISMO
        // catálogo `manifest_statuses` de Fase 3, sin catálogo nuevo) --
        // debe correr DESPUÉS de ManifestStatusSeeder (ya sembrado arriba,
        // vocabulario compartido) y de RoleSeeder (rol LOGÍSTICA, ya
        // sembrado arriba). Sin datos de demo de manifest_unloads todavía.
        $this->call(ManifestUnloadWorkflowSeeder::class);

        // Spec 019 (research R2, D-WF-06): catálogo `conciliation_statuses`
        // (OPEN/AGREED) y workflow de sistema CONCILIATION. Después de
        // RoleSeeder (roles de la transición). Se corre al desplegar.
        $this->call(ConciliationStatusSeeder::class);
        $this->call(ConciliationWorkflowSeeder::class);

        // Spec 020 (research R2, D-WF-06): catálogo `weight_distribution_statuses`
        // (DRAFT/CONFIRMED/ANNULLED) y workflow de sistema WEIGHT_DISTRIBUTION. Después
        // de RoleSeeder (roles de la transición). Se corre al desplegar.
        $this->call(WeightDistributionStatusSeeder::class);
        $this->call(WeightDistributionWorkflowSeeder::class);

        // Spec 021 (research R6, D-WF-06): catálogo `certificate_statuses`
        // (DRAFT/ISSUED/REVOKED) y workflow de sistema CERTIFICATE. Después
        // de RoleSeeder (roles de la transición). Se corre al desplegar.
        $this->call(CertificateStatusSeeder::class);
        $this->call(CertificateWorkflowSeeder::class);

        // Spec 025 (research R3): catálogo `treatment_execution_statuses`
        // (PENDING/IN_PROGRESS/FINALIZED/CANCELLED) y workflow de sistema
        // TREATMENT_EXECUTION. Después de RoleSeeder. Se corre al desplegar.
        $this->call(TreatmentExecutionStatusSeeder::class);
        $this->call(TreatmentExecutionWorkflowSeeder::class);

        // Spec 022 (T004, data-model §3): catálogo de tipos de aviso de la
        // bandeja de notificaciones. Se corre al desplegar.
        $this->call(NotificationEventSeeder::class);

        // Spec 028 (T015, research R5, FR-018): resumen de cantidades por
        // etapa de los residuos y lotes existentes (idempotente). Al final:
        // lee los datos de todos los módulos.
        $this->call(WasteQuantityBackfillSeeder::class);
    }
}
