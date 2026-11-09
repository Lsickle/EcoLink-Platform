# Tasks: Programación de recorridos de recolección (spec 012, primera entrega)

**Input**: `specs/012-programacion-recorridos/` (plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md)

**Tests**: obligatorios (constitución IV, TDD). Cada tarea de implementación va precedida de su test que falla. Backend con Pest (`docker compose exec -T laravel.test php artisan test --compact --filter=...`; no la suite completa en TDD), web con Vitest (`yarn vitest run <ruta>` en `frontend/apps/next`).

**Rutas**: backend en `backend/`, web en `frontend/apps/next/` y `frontend/packages/app/`. Planificador nuevo: `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php`, servicios en `backend/app/Services/`, web en `frontend/apps/next/features/admin/collection-routes/`.

**Trazabilidad**: nombres de test y comentarios con FR-XXX, D3/D4/D5/D7/D9 y S1/S2/S6/S8 (research.md).

## Phase 1: Setup

- [X] T001 Confirmar línea base verde antes de tocar nada y anotar el resultado en este archivo: backend `--filter='TransportSchedule|TransportRoute|UnloadRequest|ManifestUnload|ManifestLoad|PlantReception|ServiceRequest|Vehicle'`; web `features/admin/transport-schedules features/admin/service-requests features/admin/unload-requests`.
  - Resultado 2026-11-09 (backend, antes de tocar nada): 775 tests en verde (4029 aserciones). La línea base web queda para la fase web.
- [X] T002 [P] Crear las factories/estados de apoyo que usarán los tests en `backend/database/factories/TransportRouteFactory.php` (estado `trip()`) y `backend/database/factories/TransportRouteStopFactory.php` (estados `pickup()`/`unload()`), sin cambiar los defaults actuales (`GROUP`).
- [X] T003 [P] Crear el helper de escenario de pruebas `backend/tests/Support/CollectionRouteScenario.php`: Gestor G con dos plantas, Subgestor S en cadena, Generadores A/B (directo) y C (cadena y delegada), vehículos (1000 kg / 10 m³, sin m³, fuera de servicio), conductores y auxiliar, solicitudes `APPROVED` con `flow_type` (quickstart "Preparación").

## Phase 2: Foundational (bloquea todas las historias)

- [X] T004 Test que falla del esquema en `backend/tests/Feature/CollectionRouteSchemaTest.php`: columnas, CHECKs e índices de `data-model.md` (`transport_routes`, `transport_route_stops` con UNIQUE diferible, `transport_schedules.destination_branch_id` NULL-able, `transport_schedule_items.actual_*`, `vehicles.max_volume_m3`, `waste_service_requests.flow_type`, `unload_requests.transport_route_id` + índice parcial por planta, `unload_request_items.transport_schedule_item_id/origin_branch_id/generator_organization_id`, `plant_reception_schedule_notification_recipients.recipient_organization_id`); filas viejas de `transport_routes` quedan `GROUP` y sus paradas `PICKUP`.
- [X] T005 Migración `backend/database/migrations/2026_11_10_000001_add_trip_columns_to_transport_routes_table.php` (columnas, CHECKs `trip_required` y auxiliar ≠ conductor, índices).
- [X] T006 Migración `backend/database/migrations/2026_11_10_000002_add_stop_type_and_execution_to_transport_route_stops_table.php` (`transport_schedule_id` NULL-able, `stop_type`, `unload_branch_id`, `unload_stop_id`, `unload_request_id`, `planned_arrival_at`, `leg_km`, `execution_status`, `not_collected_reason`, `executed_*`, CHECK por tipo, UNIQUE `(transport_route_id, stop_sequence)` recreada `DEFERRABLE INITIALLY DEFERRED`).
- [X] T007 [P] Migración `backend/database/migrations/2026_11_10_000003_add_route_support_to_transport_schedules_and_items.php`: `transport_schedules.destination_branch_id` NULL-able; `transport_schedule_items.actual_quantity/actual_weight_kg/actual_volume_m3`.
- [X] T008 [P] Migración `backend/database/migrations/2026_11_10_000004_add_max_volume_m3_to_vehicles_table.php`.
- [X] T009 [P] Migración `backend/database/migrations/2026_11_10_000005_add_route_links_to_unload_requests_tables.php`: `unload_requests.transport_route_id` + índice único parcial `(transport_route_id, receiving_branch_id)`; `unload_request_items.transport_schedule_item_id`, `origin_branch_id`, `generator_organization_id` e índices; `plant_reception_schedule_notification_recipients.recipient_organization_id`.
- [X] T010 Test que falla del `flow_type` en `backend/tests/Feature/Admin/ServiceRequestFlowTypeTest.php`: `submit()` fija `DIRECT`/`CHAIN`/`DELEGATED` con la regla de research R2; `reopen()` lo limpia; cambiar luego `delegated_by_organization_id` no lo altera (FR-014); el backfill asigna `flow_type` a toda solicitud no Borrador y `DIRECT` a las filas sin destinatario.
- [X] T011 Migración `backend/database/migrations/2026_11_10_000006_add_flow_type_to_waste_service_requests_table.php` (columna, CHECK, índice) + migración de datos `2026_11_10_000007_backfill_flow_type_on_waste_service_requests.php`.
- [X] T012 Implementar `flow_type` en `backend/app/Models/WasteServiceRequest.php` (cast, `schedulingOrganizationId()`, scope `schedulableBy(int)`) y en `submit()`/`reopen()` de `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php`; `flow_type` oculto para el Generador dueño (máscara spec 011).
- [X] T013 Test que falla de `SchedulingAuthorization` en `backend/tests/Feature/Admin/SchedulingAuthorizationTest.php`: directo → Gestor; cadena y delegada → Subgestor; el Gestor de la cadena y el de referencia de la delegada no pueden; Modalidad 3 (D3): puede el transportador autorizado por la organización a la que le toca, no el autorizado solo por el Gestor en la cadena; filas viejas sin destinatario → evaluador.
- [X] T014 Crear `backend/app/Services/SchedulingAuthorization.php` (`canSchedule(WasteServiceRequest, int $orgId)`, `assertItemsSchedulable(...)` con los chequeos por ítem actuales: misma solicitud, `ACCEPTED`, cabecera `APPROVED`, no programado).
- [X] T015 Test que falla de regresión del flujo viejo en `backend/tests/Feature/Admin/TransportScheduleControllerTest.php` (S8, SC-003): `POST /transport-schedules` de una cadena por el Gestor → 422 genérico; por el Subgestor → 201; delegada por el Subgestor → 201 (deuda spec 011 resuelta); los demás casos actuales siguen verdes.
- [X] T016 Reemplazar `canScheduleFor()` y la titularidad de `resolveAndValidateItems()` por `SchedulingAuthorization` en `backend/app/Http/Controllers/Api/Admin/TransportScheduleController.php`; `itemAlreadyScheduled()` pasa a mirar solo el índice (activo y no borrado).
- [X] T017 Test que falla de `LoadMeasurementService` en `backend/tests/Unit/LoadMeasurementServiceTest.php`: KG/TON/LB → kg; M3/LT → m³; `estimated_weight` → kg (S1); medidas del ítem en cm × `container_quantity`; volumen de cabecera solo con un único residuo (S1); sin dato → NULL; capacidad del vehículo solo `KG`/`TON` (S2), 0/NULL → sin capacidad.
- [X] T018 Crear `backend/app/Services/LoadMeasurementService.php` (conversión por ítem y capacidad del vehículo).
- [X] T019 Test que falla de `max_volume_m3` en `backend/tests/Feature/Admin/VehicleControllerTest.php` (`POST`/`PUT` aceptan `min:0.001` nullable y lo devuelven).
- [X] T020 `max_volume_m3` en `backend/app/Models/Vehicle.php` (fillable, cast) y en las reglas de `backend/app/Http/Controllers/Api/Admin/VehicleController.php`.
- [X] T021 Test que falla de seeders en `backend/tests/Feature/CollectionRouteWorkflowSeederTest.php`: workflow `TRANSPORT_ROUTE` (`BOR→CONF`, `CONF→EJEC`, `EJEC→FIN`, `BOR|CONF→CANC`; ADMINISTRADOR y LOGÍSTICA) ligado a `transport_routes.transport_status_id`; en `TRANSPORT_SCHEDULE`: `BOR→CONF` nueva, `EJEC→CANC` nueva, `CONF→EJEC`/`EJEC→FIN` con LOGÍSTICA; `CANCELLED` en `unload_request_statuses`; en `UNLOAD_REQUEST`: `APPROVED|INTERMEDIARY_APPROVED→SUBMITTED` y `SUBMITTED|INTERMEDIARY_APPROVED|APPROVED→CANCELLED` (D5); todos idempotentes.
- [X] T022 [P] Crear `backend/database/seeders/TransportRouteWorkflowSeeder.php` y registrarlo en `backend/database/seeders/DatabaseSeeder.php`.
- [X] T023 [P] Aristas nuevas en `backend/database/seeders/TransportScheduleWorkflowSeeder.php`.
- [X] T024 [P] `CANCELLED` en `backend/database/seeders/UnloadRequestStatusSeeder.php` y aristas nuevas en `backend/database/seeders/UnloadRequestWorkflowSeeder.php`.
- [X] T025 Test que falla en `backend/tests/Feature/Admin/TransportScheduleWorkflowServiceTest.php`: al pasar a `FIN` los ítems siguen `is_active` (el residuo recogido no vuelve a pendientes); en `CANC` se apagan.
- [X] T026 Cambiar `backend/app/Services/TransportScheduleWorkflowService.php` (`:74-82`) para apagar ítems solo en `CANC`.
- [X] T027 Test que falla + corrección de `estimated_arrival_at` en `backend/tests/Feature/Admin/UnloadRequestAutomationTest.php` y `backend/app/Services/UnloadRequestAutomationService.php:115`: `planned_arrival_at` (columna inexistente) → `pickup_window_end ?? scheduled_pickup_at`.
- [X] T028 Modelos: `backend/app/Models/TransportRoute.php` (casts, relaciones `transportStatus`, `vehicle`, `driver`, `assistant`, `startBranch`, `stops` ordenadas, scopes `trips()`/`groups()`), `backend/app/Models/TransportRouteStop.php` (constantes de tipo y estado, `unloadStop`, `unloadBranch`, `unloadRequest`), `backend/app/Models/TransportScheduleItem.php` y `backend/app/Models/UnloadRequestItem.php` (columnas nuevas).

**Checkpoint**: esquema, catálogos, quién programa y conversión listos; las pantallas viejas siguen verdes (T001 vuelve a correr igual salvo T015).

## Phase 3: User Story 1 — Armar un recorrido con varias recolecciones (P1) 🎯 MVP

**Goal**: crear y editar en Borrador un recorrido con recolecciones en orden y descargues.

**Independent Test**: quickstart 1 y 2.

- [X] T029 [US1] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteEditTest.php`:
  - `POST /collection-routes` crea Borrador con vehículo, conductor, auxiliar y base (default `vehicles.branch_id`) (FR-001, FR-002);
  - `PUT` con paradas en orden: crea una `transport_schedule` `BOR` por solicitud con sus ítems, `scheduled_pickup_at` y recursos copiados del recorrido;
  - reordenar renumera `stop_sequence` sin colisión y recalcula `unload_stop_id` (primer descargue posterior compatible, FR-004) y `destination_branch_id`;
  - quitar una recolección en Borrador hace soft delete y libera el índice;
  - residuos parciales: la solicitud queda `PARTIAL` y los demás residuos siguen pendientes (FR-007);
  - un residuo en otro recorrido o en una programación vieja → 422 (FR-006);
  - misma solicitud dos veces en un recorrido → 422; más de 150 paradas → 422;
  - planta incompatible → 422; planta que no es la del tratamiento → solo advertencia (S6);
  - vehículo inactivo o fuera de servicio, personal no asignable, auxiliar = conductor, base ajena → 422;
  - `expected_version` distinto → 409 con la versión vigente (FR-026).
- [X] T030 [US1] Crear `backend/app/Services/CollectionRouteEditor.php`: diff por `transport_schedule_id`/`id`, asignación de descargue, validaciones de research R7, renumeración en una transacción con `lockForUpdate()` y control de `version`; mapea `UniqueConstraintViolationException` a 422 `stops.N.items`.
- [X] T031 [US1] Crear `backend/app/Policies/CollectionRoutePolicy.php` (programadora: `transport_schedules.read/create/update/cancel` + dueña del recorrido; staff) y `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php` con `index`, `show` (vista completa), `store`, `update`; rutas en `backend/routes/api.php`.
- [X] T032 [US1] Presenter de la vista completa `backend/app/Http/Resources/CollectionRouteResource.php` (cabecera, paradas, ítems, `cumulative_km`, `load_after`, `warnings`) con eager loading acotado (sin N+1).
- [X] T033 [US1] Precalcular totales del recorrido (`pickup_count`, `unload_count`, máximos de carga, faltantes, km) al guardar, en `backend/app/Services/CollectionRouteEditor.php`; test en `CollectionRouteEditTest.php`.
- [X] T034 [US1] `scheduling_status`, `unscheduled_items_count` e `is_scheduled` por ítem en `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php` (index/show), con su test en `backend/tests/Feature/Admin/ServiceRequestSchedulingStatusTest.php`.

**Checkpoint**: se puede armar y editar un Borrador por API.

## Phase 4: User Story 2 — Tablero del día por vehículo (P1)

**Goal**: carriles por vehículo con sus recorridos y pendientes filtrables.

**Independent Test**: quickstart 3.

- [X] T035 [P] [US2] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteBoardTest.php`: `GET /collection-routes/board?date=` devuelve vehículos de la organización con sus recorridos del día en orden de salida (zona America/Bogota), totales precalculados, `is_assignable: false` para inactivo/fuera de servicio, `capacity_*` NULL sin capacidad; dos recorridos del mismo vehículo; aislamiento por organización; número fijo de consultas (sin N+1, SC-002 con 10 vehículos y 200 recolecciones).
- [X] T036 [P] [US2] Tests que fallan en `backend/tests/Feature/Admin/CollectionRoutePendingItemsTest.php`: solo solicitudes `APPROVED` que le toca programar a la organización con ítems `ACCEPTED` sin programar; filtros `municipality_id`/`locality_id`/`search`; paginación ≤ 50; `estimated_weight_kg/volume_m3` calculados; `gestor_organization_id` solo en `CHAIN`.
- [X] T037 [US2] Implementar `board()` y `pendingItems()` en `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php` (rutas antes de `{route}` en `backend/routes/api.php`).
- [X] T038 [US2] Advertencia de cruces de vehículo, conductor o auxiliar (FR-005) en `backend/app/Services/CollectionRouteEditor.php`, con test en `CollectionRouteEditTest.php`.

## Phase 5: User Story 3 — Capacidad en kg y m³ (P1) 🎯 MVP

**Goal**: carga a bordo por parada frente a la capacidad, solo advertir.

**Independent Test**: quickstart 4.

- [X] T039 [US3] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteCapacityTest.php`: al agregar residuos se guardan `estimated_weight_kg/volume_m3` con `LoadMeasurementService`; `load_after` sube en recolecciones y baja en descargues; exceso → `warnings` `CAPACITY_EXCEEDED_KG/M3` y el guardado responde 200 (decisión 5); faltantes → `MISSING_WEIGHT/VOLUME`; vehículo sin capacidad → `capacity_* = null`; máximos del recorrido en el tablero.
- [X] T040 [US3] Cálculo de carga a bordo y advertencias en `backend/app/Services/CollectionRouteLoadCalculator.php`, usado por el editor y el resource.

## Phase 6: User Story 4 — Quién programa según el flujo (P1) 🎯 MVP

**Goal**: programa quien le toca; el Gestor de la cadena ve en solo lectura lo suyo; en la delegada no ve nada.

**Independent Test**: quickstart 5.

- [X] T041 [US4] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteAuthorizationTest.php`:
  - el Subgestor ve en pendientes y programa cadena y delegada con sus recursos; el Gestor no las ve y `PUT`/`POST` con ellas → 422 genérico;
  - recursos o solicitudes de otra organización → 422 (FR-015);
  - transportador autorizado por el Subgestor sí; autorizado solo por el Gestor no (D3).
- [X] T042 [US4] Tests que fallan de aislamiento en `backend/tests/Feature/Admin/CollectionRouteChainGestorViewTest.php` (SC-004):
  - el Gestor ve en `index`/`show` el recorrido del Subgestor con `read_only: true`, solo sus recolecciones de cadena y sus descargues, renumeradas, sin km, carga, `warnings`, `version`, conteos ni base;
  - no ve recolecciones de otras solicitudes, de otro Gestor ni de la delegada (FR-017: recorrido solo con delegadas → 403);
  - toda acción → 403.
- [X] T043 [US4] `viewAsChainGestor` en `backend/app/Policies/CollectionRoutePolicy.php` y scope de lista en `CollectionRouteController::index()`.
- [X] T044 [US4] Presenter `backend/app/Http/Resources/CollectionRouteReadOnlyView.php` armado desde cero (columnas de persona de la spec 009).

**Checkpoint MVP**: Fases 1–2 + US1 + US3 + US4 en backend.

## Phase 7: User Story 5 — Confirmar, avisar, reprogramar y cancelar (P1)

**Goal**: confirmar crea una Solicitud de Descargue por planta y avisa a los Generadores; reprogramar y cancelar las actualizan.

**Independent Test**: quickstart 6, 7 y 8.

- [X] T045 [US5] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteConfirmTest.php`:
  - `confirm` exige recolecciones y descargue para todas (422 con la lista), revalida solicitud `APPROVED`, vínculos, cartera y recursos (FR-020, edge cases);
  - pasa recorrido y recolecciones a `CONF`; crea una UR `SUBMITTED` por planta (dos visitas a la misma planta = una UR, SC-006) con líneas por residuo, `transport_schedule_item_id`, `origin_branch_id`, `generator_organization_id`, ETA del primer descargue, `origin_branch_id` de cabecera siempre NULL (corrección de seguridad);
  - `confirm` repetido o concurrente no duplica (índice parcial).
- [X] T046 [US5] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteRescheduleTest.php`:
  - `PUT` en Confirmado: cambio de franja/fecha/vehículo/personal actualiza las recolecciones y las UR; reasignar un recurso inválido sin cancelar (FR-025);
  - quitar una recolección → `CANC`, residuos a pendientes;
  - planta nueva → UR nueva; planta que sale → UR `CANCELLED` y cita anulada (D5);
  - UR `APPROVED`/`INTERMEDIARY_APPROVED` afectada → vuelve a `SUBMITTED` con `decided_*`, `intermediary_decided_*`, `rejection_reason` limpios; cita `DRAFT` anulada sin correo; cita `SCHEDULED` → `CANCELLED` con correo a cada Generador incluido (D5, research R17);
  - reordenar sin cambiar la ETA no toca la UR; una UR `REJECTED` no se toca;
  - en `EJEC` no se reprograma fecha ni vehículo (US5-5).
- [X] T047 [US5] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteCancelTest.php`: motivo obligatorio; desde `BOR`/`CONF`; residuos a pendientes; UR `CANCELLED` y citas anuladas; desde `EJEC` → 422.
- [X] T048 [US5] Crear `UnloadRequestAutomationService::syncForRoute()` en `backend/app/Services/UnloadRequestAutomationService.php` (agrupar por planta, crear, actualizar, devolver a `SUBMITTED` vía `UnloadRequestWorkflowService`, cancelar).
- [X] T049 [US5] Crear `PlantReceptionScheduleService::voidForUnloadRequestReset()` en `backend/app/Services/PlantReceptionScheduleService.php` (Borrador sin correo; Programada → `CANCELLED` con correo), con test en `backend/tests/Feature/Admin/PlantReceptionScheduleVoidTest.php`.
- [X] T050 [US5] `confirm`, `cancel` y la reprogramación en `backend/app/Services/CollectionRouteLifecycle.php` y `CollectionRouteController` (transacción, `lockForUpdate`, versión, `logSecurityEvent`, correos después del commit).
- [X] T051 [US5] Tests que fallan de correos en `backend/tests/Feature/Admin/CollectionRouteNotificationTest.php` (matriz de research R13): confirmar → cada Generador con fecha, franja, residuos, placa y conductor; reprogramar → solo afectados; quitar/cancelar → aviso con motivo; en la cadena el remitente es el Subgestor y nunca aparece el Gestor; el Gestor no recibe nada; reordenar sin cambios → ningún correo.
- [X] T052 [US5] Crear `backend/app/Notifications/CollectionScheduleNotification.php` (eventos CONFIRMED, UPDATED, REMOVED, CANCELLED, NOT_COLLECTED; plantilla EcoLink 360, `MailBlock`, en cola).
- [X] T053 [US5] Tests que fallan de guardas viejas en `backend/tests/Feature/Admin/TransportScheduleControllerTest.php` y `backend/tests/Feature/Admin/TransportRouteControllerTest.php`: `PUT`, `submit`, `confirm`, `cancel` y `route` sobre una recolección de recorrido → 422; `assignToRoute` a una ruta `TRIP` → 422; `GET /transport-routes` no lista `TRIP`; `GET /transport-schedules/{id}` trae `collection_route` (FR-033).
- [X] T054 [US5] Guardas en `backend/app/Http/Controllers/Api/Admin/TransportScheduleController.php` y filtro `groups()` en `backend/app/Http/Controllers/Api/Admin/TransportRouteController.php`.
- [X] T055 [US5] Test que falla + implementación de la cancelación por el Generador (edge case) en `backend/tests/Feature/Admin/ServiceRequestCancelScheduledTest.php` y `ServiceRequestController::cancel()`: en `BOR`/`CONF` se quita la recolección; en `EJEC` la parada queda `CANCELLED`; versión +1; aviso a Logística (`backend/app/Notifications/CollectionRemovedByGeneratorNotification.php`).

## Phase 8: Vista del Generador (FR-018, FR-018a, D4, D9)

**Goal**: el Generador ve sus recolecciones y, en la UR agrupada, solo lo suyo; en la cadena sin la planta.

**Independent Test**: quickstart 6b y 12.

- [X] T056 Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestCollectionsViewTest.php`: `collections[]` en `GET /service-requests/{id}` para el Generador dueño con fecha, franja, estado, placa, conductor, residuos, `reception`; `plant` solo en el flujo directo; en la cadena sin planta (D9), sin `flow_type`, sin Gestor; sin código de recorrido ni otras paradas; cubre programaciones viejas.
- [X] T057 Implementar `collections[]` en `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php::show()` (presenter `backend/app/Http/Resources/GeneratorCollectionsView.php`).
- [X] T058 Tests que fallan de aislamiento en `backend/tests/Feature/Admin/UnloadRequestGroupedGeneratorViewTest.php` (D4, D9, SC-004):
  - cada Generador incluido ve la UR (`index`, `show`, `files`) con solo sus líneas y su sede; sin totales, `transport_route`, notas, `metadata` ni auditoría;
  - un Generador no incluido → fuera de la lista y 403;
  - en la cadena, `receiving_branch` ausente: solo fecha, horario y estado de la recepción (D9); en directo, sede completa;
  - transportador, receptora y destinatario ven todas las líneas; las UR viejas se comportan como hoy (spec 010, decisión 16);
  - el Generador no tiene acciones sobre la UR ni la cita (403).
- [X] T059 `includedGeneratorOrganizationIds()` y `generatorViewerOrganizationId()` en `backend/app/Models/UnloadRequest.php`, ampliar `isAccessibleBy()` y el `whereHas` de `UnloadRequestController::index()` en `backend/app/Http/Controllers/Api/Admin/UnloadRequestController.php`.
- [X] T060 Presenter `backend/app/Http/Resources/UnloadRequestGeneratorView.php` (armado desde cero) aplicado en `index`, `show` y `files`.
- [X] T061 Tests que fallan del correo de la cita en `backend/tests/Feature/Admin/ReceptionScheduleGroupedRecipientsTest.php`: un correo por Generador incluido (LOGÍSTICA y ADMINISTRADOR) con su razón social y sin los demás; en la cadena sin nombre, dirección ni organización de la planta (D9); conductor con "Generador: Varios"; deduplicación por organización; `recipient_organization_id` guardado.
- [X] T062 Ampliar `backend/app/Services/ReceptionScheduleRecipientResolver.php` y `backend/app/Notifications/ReceptionScheduleNotification.php` (contenido por destinatario).

## Phase 9: User Story 6 — Ejecución desde la web (P2)

**Goal**: En ruta, Recogido/No recogido, Descargado y Finalizado.

**Independent Test**: quickstart 9.

- [X] T063 [US6] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteExecutionTest.php`:
  - `start` solo desde `CONF` con recursos válidos; recorrido y recolecciones a `EJEC`;
  - `collect` exige todos los ítems con `actual_quantity` ≥ 0; guarda reales convertidos; programación `FIN`; residuos siguen consumidos; la carga usa lo real;
  - `not-collected` exige motivo; programación `CANC`; residuos a pendientes; aviso al Generador; descargue sin nada recogido → `SKIPPED` y UR cancelada;
  - `unload` solo con sus recolecciones resueltas (422 con las faltantes); UR con cantidades reales (FR-029);
  - `finish` exige todo resuelto (422 con la lista); después nada se edita;
  - 403 a no programadora; 409 por versión.
- [X] T064 [US6] `start`, `collect`, `notCollected`, `unload`, `finish` en `backend/app/Services/CollectionRouteExecution.php` y `CollectionRouteController`, con rutas en `backend/routes/api.php`.

## Phase 10: User Story 7 — Servicio exclusivo (P2)

**Goal**: un recorrido exclusivo es [recolección, descargue].

**Independent Test**: quickstart 10.

- [X] T065 [US7] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteExclusiveTest.php`: agregar una exclusiva a un recorrido con otras → 422; agregar otra recolección a uno exclusivo → 422; descargue intermedio o paradas extra → 422; repartir residuos de una exclusiva en otro recorrido también exclusivo; recorrido [exclusiva, descargue] se confirma; `is_exclusive` en tablero y detalle.
- [X] T066 [US7] Regla de exclusivo (FR-031) en `backend/app/Services/CollectionRouteEditor.php` y `is_exclusive` en los resources.

## Phase 11: User Story 8 — Kilómetros estimados a mano (P3)

**Goal**: km por tramo, acumulado y total parcial.

**Independent Test**: quickstart 11.

- [X] T067 [US8] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteKmTest.php`: `leg_km` y `return_leg_km` guardados; `cumulative_km` por parada; `total_km` y `km_is_partial` en detalle y tablero.
- [X] T068 [US8] Cálculo de km en `backend/app/Services/CollectionRouteLoadCalculator.php` y totales en el editor.

## Phase 12: Web — cliente, tablero y pendientes (US1, US2)

- [X] T069 [P] Tipos y funciones de API (`fetchCollectionRouteBoard`, `fetchCollectionRoutePendingItems`, `fetchCollectionRoutes`, `fetchCollectionRoute`, `createCollectionRoute`, `updateCollectionRoute`, `confirm/cancel/start/collect/notCollected/unload/finish`) en `frontend/packages/app/features/admin/api.ts`, con 409 → `ConflictError`; tests en `frontend/apps/next/features/admin/api.test.ts`.
- [X] T070 [US2] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/CollectionRouteBoardScreen.test.tsx`: carriles por vehículo, bloques en orden con estado, paradas, km (parcial), barras kg/m³ en rojo al exceder, "sin capacidad registrada", vehículo no asignable sin botón de nuevo recorrido, navegación de fecha.
- [X] T071 [US2] `frontend/apps/next/features/admin/collection-routes/CollectionRouteBoardScreen.tsx` y página `frontend/apps/next/app/(dashboard)/admin/collection-routes/page.tsx` (reutiliza `ScheduleDateNavigator`).
- [X] T072 [US2] Tests que fallan + implementación del panel de pendientes `frontend/apps/next/features/admin/collection-routes/PendingCollectionsPanel.tsx` (`.test.tsx`): filtros de municipio y localidad, selección en lote, "Agregar a recorrido nuevo / existente", paginación.
- [X] T073 [P] Entrada "Planificador de recorridos" para ADMINISTRADOR y LOGÍSTICA en `frontend/apps/next/config/sidebar-nav.tsx` (FR-034), con su test.

## Phase 13: Web — editor del recorrido (US1, US3, US5, US6, US7, US8, D7)

- [X] T074 Instalar las dependencias aprobadas con versión exacta, sin `^`: `@dnd-kit/core@6.3.1`, `@dnd-kit/sortable@10.0.0`, `@dnd-kit/utilities@3.2.2` en `frontend/apps/next/package.json` (D7, research R10).
- [X] T075 [US1] Tests que fallan del estado del editor en `frontend/apps/next/features/admin/collection-routes/useCollectionRouteEditor.test.ts`: `moveStop(from, to)`, agregar/quitar recolecciones y descargues, asignación al primer descargue posterior, `load_after` por parada sumando valores ya convertidos, faltantes y exceso.
- [X] T076 [US1] `frontend/apps/next/features/admin/collection-routes/useCollectionRouteEditor.ts`.
- [X] T077 [US1] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/CollectionRouteEditorScreen.test.tsx`: cabecera (vehículo, conductor, auxiliar, base, salida, fin), lista de paradas, subir/bajar y número de posición, arrastre (`@dnd-kit/sortable`) con anuncios en español (`accessibility.announcements`, `screenReaderInstructions`), advertencias, 409 → aviso de recarga, errores 422 por parada.
- [X] T078 [US1] `frontend/apps/next/features/admin/collection-routes/CollectionRouteEditorScreen.tsx`, `CollectionRouteStopList.tsx` y página `frontend/apps/next/app/(dashboard)/admin/collection-routes/[id]/page.tsx`.
- [X] T079 [US3] Barras y avisos de capacidad por parada en `frontend/apps/next/features/admin/collection-routes/LoadBar.tsx` (`.test.tsx`).
- [X] T080 [US5] Acciones Confirmar (con lista de faltantes), Reprogramar (aviso de Generadores y UR afectadas) y Cancelar con motivo en `CollectionRouteEditorScreen.tsx`, con tests.
- [X] T081 [US6] Ejecución: En ruta, Recogido con cantidades reales (propuesta = estimada), No recogido con motivo, Descargado, Finalizar, en `frontend/apps/next/features/admin/collection-routes/StopExecutionDialog.tsx` (`.test.tsx`).
- [X] T082 [US7] Indicador de exclusivo y bloqueo de agregar paradas en el editor, con test.
- [X] T083 [US8] km por tramo, regreso, acumulado y total parcial en el editor, con test.
- [X] T084 [US4] Vista de solo lectura del Gestor de la cadena (sin acciones, km ni carga) en `frontend/apps/next/features/admin/collection-routes/CollectionRouteReadOnlyView.tsx` (`.test.tsx`).

## Phase 14: Web — vehículo, Solicitud de Cargue, Solicitud de Descargue y Calendario

- [X] T085 [P] Campo "Capacidad (m³)" en el formulario y detalle del vehículo (`frontend/apps/next/features/admin/` pantallas de vehículos), con test (FR-010).
- [X] T086 [P] Bloque "Recolecciones" en el detalle de la Solicitud de Cargue para el Generador (`frontend/apps/next/features/admin/service-requests/`), con planta solo en directo y fecha/estado de recepción en la cadena (D9); estado "programada parcialmente"; con test.
- [X] T087 [P] Vista de la Solicitud de Descargue para el Generador incluido (solo sus líneas; en la cadena sin planta, D9) en `frontend/apps/next/features/admin/unload-requests/`, con test.
- [X] T088 [P] Calendario y panel de pendientes viejos: ocultar residuos con `is_scheduled` (FR-033) en `frontend/apps/next/features/admin/transport-schedules/useTransportScheduleCalendarState.ts` y `PendingRequestsPanel.tsx`; las acciones viejas sobre una recolección de recorrido muestran "gestionar desde el planificador" en `TransportScheduleDetailScreen.tsx`; tests actualizados.
- [X] T089 [P] Estado `CANCELLED` de la UR en etiquetas y filtros web (`frontend/apps/next/features/admin/unload-requests/`), con test.

## Phase 15: Cierre

- [X] T090 Revisión de `especialista-seguridad` (constitución V) sobre el diff completo, con foco en: aislamiento del Gestor de la cadena (CollectionRouteReadOnlyView, SC-004); del Generador en la UR agrupada (líneas, sede, correo, `files`; D4); D9 (la planta en la cadena no aparece en API, correo ni bloque de recolecciones); la delegada (FR-017); Modalidad 3 (D3); `voidForUnloadRequestReset` sin Policy. Corregir hallazgos con su test.
- [X] T091 `qa-test-runner`: suites completas de backend (`composer test`, en paralelo) y web, más `tsc`; corregir regresiones con el agente de dominio.
- [X] T092 `/code-review` del diff y aplicar lo pertinente.
- [X] T093 Verificación en el navegador con `quickstart.md` (escenarios 1–14, incluidos 6b y el arrastre con teclado), confirmando que los Select cargan opciones (memoria `feedback_selects_not_showing_options`).
- [X] T094 [P] Actualizar `.claude/skills/esquema-bd/SKILL.md` con los gaps de `data-model.md` (tablas `transport_routes`/`stops`, columnas nuevas, `flow_type`, `CANCELLED`, aristas de workflow).
- [X] T095 [P] Actualizar la memoria del proyecto (`project_programacion_logistica_calendario.md` y entrada nueva de la spec 012 en `MEMORY.md`) con decisiones D3–D9, supuestos S1/S2/S6/S8 y deuda abierta (012b).

## Dependencies

- Phase 1 → Phase 2 → historias. Dentro de Phase 2: migraciones (T004–T011) antes de modelos y servicios (T012–T028).
- US1 (Phase 3) es base de US2, US3, US4, US5, US7 y US8 (todas usan `CollectionRouteEditor`).
- US3 depende de T018 (`LoadMeasurementService`) y de US1.
- US4 depende de T014 y de US1.
- US5 depende de US1 y de T021–T024 (workflows y `CANCELLED`); T048 antes de T050; T049 antes de T048.
- Phase 8 (Generador) depende de US5 (las UR agrupadas las crea `syncForRoute`).
- US6 depende de US5 (necesita recorridos Confirmados y UR); US7 y US8 solo de US1.
- Web: Phase 12 depende de los endpoints de US1/US2; Phase 13 de T074 y de US1, US3, US5, US6; Phase 14 de Phase 8 y T034.
- Cierre después de todo.

## Parallel opportunities

- Phase 1: T002 y T003.
- Phase 2: T007, T008, T009 (migraciones independientes); T022, T023, T024 (seeders); T017–T020 en paralelo con T013–T016.
- Tras US1: US2 (T035/T036 en paralelo), US3, US4, US7 y US8 pueden avanzar en paralelo (archivos de test distintos; coordinar ediciones de `CollectionRouteEditor.php`).
- Web: T069 y T073 en paralelo; Phase 14 (T085–T089) en paralelo entre sí.
- Cierre: T094 y T095.

## Implementation Strategy

- **MVP (backend)**: Phase 1 + Phase 2 + US1 + US3 + US4. Se puede armar y editar un recorrido por API con capacidad y advertencias, programando quien le toca (también en las pantallas viejas), y el Gestor de la cadena ve lo suyo en solo lectura.
- **Incremento 2**: US2 (tablero y pendientes) y US5 (confirmar, UR por planta, vuelta a Enviada, correos, guardas viejas).
- **Incremento 3**: vista del Generador (Phase 8), US6, US7, US8.
- **Incremento 4**: web (Phases 12–14).
- **Cierre**: Phase 15. Seguridad antes de dar por cerrado cualquier flujo de aislamiento.

## Conteo de tareas

| Fase | Tareas |
|---|---|
| Phase 1 Setup | 3 (T001–T003) |
| Phase 2 Foundational | 25 (T004–T028) |
| US1 (backend) | 6 (T029–T034) |
| US2 (backend) | 4 (T035–T038) |
| US3 (backend) | 2 (T039–T040) |
| US4 (backend) | 4 (T041–T044) |
| US5 (backend) | 11 (T045–T055) |
| Vista del Generador | 7 (T056–T062) |
| US6 (backend) | 2 (T063–T064) |
| US7 (backend) | 2 (T065–T066) |
| US8 (backend) | 2 (T067–T068) |
| Web: cliente, tablero, pendientes | 5 (T069–T073) |
| Web: editor | 11 (T074–T084) |
| Web: vehículo, solicitudes, Calendario | 5 (T085–T089) |
| Cierre | 6 (T090–T095) |
| **Total** | **95** |

Por historia, sumando backend y web: US1 10 (T029–T034, T075–T078), US2 7 (T035–T038, T070–T072), US3 3 (T039, T040, T079), US4 5 (T041–T044, T084), US5 12 (T045–T055, T080), US6 3 (T063, T064, T081), US7 3 (T065, T066, T082), US8 3 (T067, T068, T083).
