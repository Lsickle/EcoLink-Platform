# Tasks: Horas de llegada y salida por punto del recorrido, y residuo adicional en el punto

**Input**: Design documents from `/specs/014-horas-llegada-salida/`

**Prerequisites**: plan.md, spec.md, research.md (R1–R12), data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios (constitución IV, TDD). En cada historia, los tests se escriben primero y deben fallar antes de implementar. Los nombres de test llevan los IDs de trazabilidad (FR-xxx, RN-xxx, CU-035.5, CU-037.3).

**Organization**: por historia de usuario. Rutas relativas a la raíz del repo: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…` · `cd frontend/apps/next && yarn vitest run <ruta>` · Pint: `docker compose exec -T laravel.test vendor/bin/pint --dirty --format agent`.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: se puede hacer en paralelo (archivos distintos, sin dependencias pendientes)
- **[Story]**: US1–US5 según spec.md

---

## Phase 1: Setup

- [X] T001 Confirmar el punto de partida: `main` limpio, Sail arriba y en verde `--filter='CollectionRoute|ManifestLoad|TransportPersonnel'` en `B/tests` y `yarn vitest run features/admin/collection-routes features/admin/transport-personnel` en `W`. Anotar los conteos en `specs/014-horas-llegada-salida/tasks.md` (sección "Conteo de tareas").

---

## Phase 2: Foundational (bloquea todas las historias)

### Esquema

- [X] T002 Test de esquema y trigger (FR-003, FR-004, FR-005, RN-187) en `B/tests/Feature/RouteCheckpointSchemaTest.php`:
  - columnas y CHECKs de data-model §1;
  - el único parcial rechaza dos marcas vigentes del mismo punto y tipo, y deja una nueva tras anular;
  - DELETE falla;
  - UPDATE de `recorded_at`/`recorded_by`/`checkpoint_type` falla;
  - anular una vez funciona y anular dos veces falla;
  - el punto de inicio no admite `ARRIVAL`.
- [X] T003 Migración `B/database/migrations/2026_11_13_000001_create_transport_route_checkpoints_table.php`:
  - tabla, CHECKs, único parcial con `COALESCE(transport_route_stop_id, 0)` e índice `(transport_route_id, recorded_at)`;
  - trigger plpgsql `transport_route_checkpoints_append_only` con el patrón de `2026_11_12_000004`/`000006` (`DB::unprepared`, `down` con `DROP … IF EXISTS`).
- [X] T004 [P] Modelo `B/app/Models/TransportRouteCheckpoint.php`:
  - constantes `TYPE_ARRIVAL`/`TYPE_DEPARTURE` y `SOURCE_USER`/`SOURCE_BACKFILL`;
  - relaciones route, stop, recordedBy, voidedBy;
  - scope `active()`, sin `updated_at`.
  - Factory en `B/database/factories/TransportRouteCheckpointFactory.php`.
  - Relaciones `TransportRoute::checkpoints()` y `TransportRouteStop::checkpoints()` en sus modelos.
- [X] T005 [P] Test de columnas nuevas en `B/tests/Feature/Spec014ColumnsSchemaTest.php`:
  - `transport_personnel.user_id` (único, FK `nullOnDelete`);
  - `waste_service_request_items.added_on_site_*` / `on_site_plant_warning` / `withdrawn_*` con sus CHECKs de todo-o-nada (data-model §2 y §3).
- [X] T006 Migraciones `B/database/migrations/2026_11_13_000002_add_user_id_to_transport_personnel_table.php` y `2026_11_13_000003_add_on_site_columns_to_waste_service_request_items_table.php`. Actualizar `$fillable`/casts y relaciones en `B/app/Models/TransportPersonnel.php` (`user()`) y `B/app/Models/WasteServiceRequestItem.php`.

### Rol, permisos y workflows

- [X] T007 Test de datos sembrados en `B/tests/Feature/Spec014RolesPermissionsSeedTest.php`:
  - rol de sistema `CONDUCTOR_AUXILIAR` (no editable, tenant NULL);
  - permisos `transport_routes.execute`, `transport_routes.read_assigned`, `transport_routes.void_checkpoint` asignados según data-model §5, más `manifest_loads.sign`/`.read` al rol nuevo;
  - el rol nuevo en las transiciones de ejecución de los workflows de recorrido, programación y manifiesto, y **no** en las de planificación (BOR→CONF, cancelar);
  - idempotencia (correr dos veces).
- [X] T008 Sembrar en `B/database/seeders/RoleSeeder.php`, `PermissionSeeder.php` y `RolePermissionSeeder.php` (constante nueva `CONDUCTOR_AUXILIAR_PERMISSION_CODES`), y en `TransportRouteWorkflowSeeder.php`, `TransportScheduleWorkflowSeeder.php` y `ManifestLoadWorkflowSeeder.php` (research R7).

### Autorización base y ayudantes de test

- [X] T009 Test en `B/tests/Feature/Admin/CollectionRouteExecutePolicyTest.php` para `CollectionRoutePolicy::execute()`:
  - con `transport_schedules.update` ejecuta cualquier recorrido de su organización;
  - sin `transport_routes.execute` → 403;
  - otra organización → 403.
  - La regla por asignación se prueba en US3.
- [X] T010 Implementar `execute(User, TransportRoute)` en `B/app/Policies/CollectionRoutePolicy.php`. En `B/app/Http/Controllers/Api/Admin/CollectionRouteController.php::execute()` (`:948`), las acciones start/collect/not-collected/unload usan `execute` en vez de `manage`.
- [X] T011 Ayudantes en `B/tests/Support/CollectionRouteScenario.php` y `B/tests/Support/ManifestLoadScenario.php`:
  - `depart(route, stop|null)`, `arrive(route, stop)`, `voidCheckpoint(...)`;
  - `collect()` existente pasa a registrar la llegada antes si falta. **Diferido a US1** (se hace cuando exista el endpoint `arrive`; en Phase 2 `collect()` no cambia).
  - Así los ~10 tests actuales que ejecutan recorridos siguen valiendo con el orden estricto.

**Checkpoint**: esquema, datos sembrados y policy base listos; la suite de recorridos sigue en verde.

---

## Phase 3: User Story 1 — Registrar llegada y salida en cada punto (P1) 🎯 MVP

**Goal**: marcas de llegada y salida con orden estricto; la salida del inicio pone En ruta y la del último punto finaliza.

**Independent Test**: quickstart escenarios 1–5 con `s12-g-log`.

### Tests (primero, deben fallar)

- [X] T012 [P] [US1] `B/tests/Feature/Admin/RouteCheckpointStartTest.php` (FR-001, CU-035.5): `start` crea la marca `DEPARTURE` con parada NULL; `started_at` = `recorded_at`; `recorded_by` = actor; un segundo `start` → 422 y sigue habiendo una marca.
- [X] T013 [P] [US1] `B/tests/Feature/Admin/RouteCheckpointArriveDepartTest.php` (FR-002 a FR-009, CU-037.3):
  - `arrive` y `depart` en PICKUP y UNLOAD;
  - códigos `ROUTE_NOT_EXECUTING`, `STOP_NOT_PENDING`, `ARRIVAL_REQUIRED`, `OUTCOME_REQUIRED`, `MANIFEST_NOT_SIGNED` (con número y estado), `ALREADY_RECORDED` (con hora);
  - collect / not-collected / unload sin llegada → `ARRIVAL_REQUIRED`;
  - salida de un No recogido sin manifiesto;
  - 409 con versión vieja;
  - 404 con parada de otro recorrido;
  - la hora es la del servidor (`Carbon::setTestNow`).
- [X] T014 [P] [US1] `B/tests/Feature/Admin/RouteCheckpointAutoFinishTest.php` (FR-010):
  - la salida del último punto pendiente deja FIN con `finished_at` = hora de la marca, y las programaciones en su estado final como hoy;
  - los puntos SKIPPED/CANCELLED no cuentan;
  - la salida de un punto intermedio no finaliza;
  - `POST …/finish` → 410.
- [X] T015 [P] [US1] `B/tests/Feature/Admin/RouteCheckpointConcurrencyTest.php` (FR-005): dos `arrive` concurrentes sobre la misma parada → una marca, el otro 422 `ALREADY_RECORDED` o 409 (nunca 500), con el patrón de `CollectionRouteKmConcurrencyTest`.
- [X] T016 [P] [US1] `B/tests/Feature/Admin/RouteCheckpointPresenterTest.php` (FR-024): `collection_route` trae `start_departure`, y por parada `checkpoints.arrival/departure/dwell_seconds/voided[]` y `permissions.can_arrive/can_depart`, según contracts §2.
- [X] T017 [P] [US1] `B/tests/Feature/RouteCheckpointBackfillTest.php` (FR-026):
  - recorridos EJEC y FIN reciben la salida del inicio (`started_at`), y llegada y salida (`executed_at`) por parada resuelta, con `source = BACKFILL` y `recorded_by = NULL`;
  - BOR, CONF y CANC no cambian;
  - idempotente;
  - los manifiestos conservan `content_hash`.

### Implementación

- [X] T018 [US1] Servicio `B/app/Services/CollectionRouteCheckpoints.php` (research R3, R4):
  - `arrive`, `depart` y `recordStartDeparture`, con el `lockAndCheckVersion` de `CollectionRouteEditor` y el `lockForUpdate` de la parada;
  - reglas de orden estricto con excepción tipada → 422 con `code`;
  - auto-finalizar reutilizando la lógica de `CollectionRouteExecution::finish` (extraer a un método privado común).
- [X] T019 [US1] En `B/app/Services/CollectionRouteExecution.php`:
  - `start` llama a `recordStartDeparture` en la misma transacción y usa su hora para `started_at`;
  - `collect`, `notCollected` y `unload` exigen la llegada vigente (`ARRIVAL_REQUIRED`).
- [X] T020 [US1] Rutas y controlador:
  - `POST …/stops/{stop}/arrive` y `…/depart` en `B/routes/api.php` y `CollectionRouteController` (vía `execute()`, evento de seguridad `COLLECTION_ROUTE_ARRIVE`/`_DEPART`, RN-100);
  - `finish` → 410;
  - mapear la excepción de orden a 422 en `withVersionConflict`/`execute`.
- [X] T021 [US1] Presentar marcas y `permissions` por parada en el presentador del recorrido (`B/app/Services/CollectionRoutePresenter.php` o el que arma `collection_route`). Carga ansiosa de checkpoints con recordedBy/voidedBy, sin N+1.
- [X] T022 [US1] Migración de datos `B/database/migrations/2026_11_13_000004_backfill_transport_route_checkpoints.php` (research R9), con el patrón de `2026_11_10_000007` (SQL en constante, `down` vacío, `INSERT … WHERE NOT EXISTS`).
- [X] T023 [US1] Actualizar los tests existentes que usan `/finish` o marcan sin llegada (`CollectionRouteExecutionTest.php`, `CollectionRouteManifestIssueTest.php`, `CollectionRouteCorrectQuantitiesTest.php`, `CollectionRouteIssueMissingManifestTest.php` y los demás que encuentre `grep -rlE "stops/.*/(collect|not-collected|unload)|/finish" B/tests`) para usar los ayudantes de T011 y la auto-finalización. Correr `--filter=CollectionRoute` en verde.

- [X] T023a [US1] Aclaración 21 de la spec: un punto SKIPPED con llegada vigente acepta `depart` (hoy da `STOP_NOT_PENDING`), y la auto-finalización exige su salida. Los SKIPPED/CANCELLED sin llegada no cuentan. Test en `B/tests/Feature/Admin/RouteCheckpointAutoFinishTest.php` y ajuste en `B/app/Services/CollectionRouteCheckpoints.php`.

- [X] T023b [US1] Aclaración 23: un punto CANCELLED con llegada vigente acepta `depart` y la auto-finalización exige su salida, igual que SKIPPED (T023a). Test en `B/tests/Feature/Admin/RouteCheckpointAutoFinishTest.php`, ajuste en `B/app/Services/CollectionRouteCheckpoints.php` y `can_depart` en `B/app/Http/Resources/CollectionRouteResource.php`.

**Checkpoint**: US1 funciona por API con Logística.

---

## Phase 4: User Story 2 — Hora de llegada en el manifiesto de cargue (P1) 🎯 MVP

**Goal**: plantilla v3 con la llegada congelada y todas las horas en Bogotá.

**Independent Test**: quickstart escenario 6.

### Tests

- [X] T024 [P] [US2] `B/tests/Feature/Admin/ManifestLoadArrivalSnapshotTest.php` (FR-011, FR-013):
  - el snapshot de un manifiesto nuevo trae `arrived_at` = llegada vigente, `timezone = America/Bogota` y `template_version = v3`;
  - "Corregir" genera un reemplazo con la misma `arrived_at`;
  - `GET /manifest-loads/{id}` expone `arrived_at`;
  - un manifiesto v2 existente queda intacto (hash igual).
- [X] T025 [P] [US2] En `B/tests/Feature/Pdf/ManifestLoadPdfRendererTest.php` (FR-012, FR-027):
  - filas "Hora de llegada al punto" y "Hora de generación del manifiesto" en hora de Bogotá aunque el snapshot traiga otra `timezone`;
  - "—" sin `arrived_at`;
  - "Plantilla v3";
  - ya no aparece "Fecha y hora de la recolección".
  - Actualizar los tests de v2 que fijan la versión.

### Implementación

- [X] T026 [US2] `B/app/Services/ManifestLoadIssuer.php::buildSnapshot`: `arrived_at` desde la llegada vigente de la parada (`ManifestLoadCanonical::utc`) y `timezone` fija `America/Bogota`. `B/app/Models/ManifestLoad.php`: `TEMPLATE_VERSION = 'v3'`.
- [X] T027 [US2] `B/app/Services/ManifestLoadPdfRenderer.php` y `B/resources/views/pdf/manifest-load.blade.php`: zona fija `America/Bogota` en `local()`, las dos filas nuevas y el comentario de la plantilla v3.
- [X] T028 [US2] `B/app/Services/ManifestLoadPresenter.php`: `arrived_at`. Tipo en `P/features/admin/` (tipos de manifest-loads).

---

## Phase 5: User Story 4 — Anular una marca hecha por error (P3, la usan US3 y US5 en la UI)

**Goal**: anulación con motivo, en orden inverso y con las reglas de manifiesto y resultado.

**Independent Test**: quickstart escenario 7.

- [X] T029 [P] [US4] `B/tests/Feature/Admin/RouteCheckpointVoidTest.php` (FR-014 a FR-018):
  - anular con motivo deja `voided_*` y habilita registrar de nuevo;
  - sin motivo → 422;
  - sin `transport_routes.void_checkpoint` → 403;
  - `LATER_CHECKPOINT_EXISTS`;
  - `MANIFEST_EXISTS` (llegada de un PICKUP con manifiesto);
  - `OUTCOME_EXISTS` (llegada de un UNLOAD o un No recogido con resultado);
  - `ROUTE_CLOSED` en FIN o CANC;
  - `ALREADY_VOIDED`;
  - anular la salida del inicio no cambia el estado EJEC;
  - la marca anulada aparece en `voided[]`.
- [X] T030 [US4] `void()` en `B/app/Services/CollectionRouteCheckpoints.php`. Ruta `POST …/checkpoints/{checkpoint}/void` (el checkpoint debe ser del recorrido: 404 si no) en `CollectionRouteController`, con evento de seguridad `COLLECTION_ROUTE_CHECKPOINT_VOIDED` y `permissions.can_void` en el presentador.

---

## Phase 6: User Story 3 — El conductor y el auxiliar ejecutan su propio recorrido (P2)

**Goal**: rol Conductor/Auxiliar con alcance por asignación y vínculo con la ficha.

**Independent Test**: quickstart escenarios 8 y 11.

### Tests

- [X] T031 [P] [US3] `B/tests/Feature/Admin/TransportPersonnelUserLinkTest.php` (FR-020, FR-022a):
  - el ADMINISTRADOR liga un usuario existente y uno recién invitado con el rol;
  - 422: otra organización, sin el rol, ficha ya ligada, usuario ya ligado;
  - LOGÍSTICA sin `transport_personnel.update` → 403;
  - `DELETE` desliga;
  - revocar el rol `CONDUCTOR_AUXILIAR` al usuario desliga la ficha.
- [X] T032 [P] [US3] `B/tests/Feature/Admin/ConductorAuxiliarScopeTest.php` (FR-021, FR-023, SC-005):
  - `GET /collection-routes` solo trae los recorridos donde la ficha es conductor o auxiliar;
  - sin ficha → vacío con `meta.unlinked`;
  - `GET /collection-routes/{id}` de otro recorrido de la misma organización → 403;
  - `board`, `pending-items`, `resources`, `update`, `confirm`, `cancel`, `km`, `correct-quantities`, `issue-manifest`, `additional-wastes` y `void` → 403;
  - cambiar el conductor quita el acceso;
  - otra organización → 403.
- [X] T033 [P] [US3] `B/tests/Feature/Admin/ConductorAuxiliarExecutionTest.php` (FR-022):
  - en su recorrido: start, arrive, collect con cantidades, firma del encargado en sitio y firma de conductor, depart, not-collected, unload;
  - las mismas acciones en un recorrido no asignado → 403;
  - firmar o ver (`GET /manifest-loads/{id}`, `/pdf`) un manifiesto de un recorrido no asignado → 403;
  - el listado de manifiestos se acota igual.

### Implementación

- [X] T034 [US3] Servicio `B/app/Services/TransportPersonnelUserLink.php` (link/unlink con las validaciones de data-model §2) y endpoints `POST`/`DELETE /transport-personnel/{personnel}/user` en `B/app/Http/Controllers/Api/Admin/TransportPersonnelController.php` y `B/routes/api.php`. Hook al revocar el rol en `RoleController` (o el servicio de revocación) para desligar.
- [X] T035 [US3] `B/app/Policies/CollectionRoutePolicy.php`:
  - `view` y `execute` aceptan `transport_routes.read_assigned` / `.execute` solo si `user->transportPersonnel` (relación inversa por `transport_personnel.user_id`) es `transport_personnel_id` o `assistant_personnel_id` del recorrido, de la misma organización y activo;
  - método auxiliar `isAssignedTo(User, TransportRoute)`.
- [X] T036 [US3] `CollectionRouteController::index`: rama "asignados" cuando el usuario no tiene `transport_schedules.read` (consulta por `transport_personnel_id`/`assistant_personnel_id` de su ficha), con `meta.unlinked`.
- [X] T037 [US3] `B/app/Policies/ManifestLoadPolicy.php` (`view`, `pdf`, `recordSignature`) y el listado de manifiestos: si el actor es Conductor/Auxiliar (sin `transport_schedules.read`), solo los manifiestos cuyo recorrido (parada → recorrido) le está asignado.
- [X] T038 [US3] `User::transportPersonnel()` (hasOne por `user_id`) en `B/app/Models/User.php`. `GET /api/user` incluye `transport_personnel_id` para que el frontend sepa si está ligado.

- [X] T038a [US3] Aclaración 22: el Conductor/Auxiliar solo ve y ejecuta sus recorridos en CONF, EJEC o FIN (no BOR ni CANC), en el listado (`assignedIndex`), en `view`/`execute` (`CollectionRoutePolicy::isAssignedTo` o equivalente) y en sus manifiestos. Tests en `B/tests/Feature/Admin/ConductorAuxiliarScopeTest.php`.

---

## Phase 7: User Story 5 — Agregar un residuo adicional del Generador en el punto (P2)

**Goal**: Logística agrega antes de Recogido un residuo elegible; llega a la solicitud, la carga, el manifiesto y el descargue con su marca.

**Independent Test**: quickstart escenario 9.

### Tests

- [X] T039 [P] [US5] `B/tests/Feature/Admin/AdditionalWasteEligibilityTest.php` (FR-029):
  - `GET …/additional-wastes` solo trae aprobaciones de `WasteEligibilityService::eligibleApprovals` del Generador, la contraparte y la sede del punto;
  - excluye los ya activos en la programación, los excluidos de la sede y las aprobaciones vencidas;
  - `treatment_plant` es null en cadena o delegada;
  - `unload_stops` en cadena se limita a `unloadScope`.
- [X] T040 [P] [US5] `B/tests/Feature/Admin/AdditionalWasteAddTest.php` (FR-028, FR-030, FR-031, FR-032):
  - crea el ítem de la solicitud (ACCEPTED, snapshots, `added_on_site_*`), el ítem de programación y la línea en la Solicitud de Descargue del punto elegido;
  - advertencia `PLANT_NOT_TREATMENT_BRANCH` con `on_site_plant_warning`;
  - Solicitud de Descargue APPROVED sigue APPROVED con su cita, y se encola `AdditionalWasteAddedNotification` (`Notification::fake`) a LOGÍSTICA y ADMINISTRADOR de la planta;
  - 422: `NOT_ELIGIBLE`, `ALREADY_IN_STOP`, `MANIFEST_EXISTS`, `INVALID_UNLOAD_STOP`;
  - Conductor/Auxiliar → 403;
  - recorrido no EJEC → 422;
  - advertencia de capacidad en la respuesta si se excede (FR-016 de la 012, sin bloquear).
- [X] T041 [P] [US5] `B/tests/Feature/Admin/AdditionalWasteFlowTest.php` (FR-033, FR-034, FR-036):
  - `collect` exige la cantidad del residuo agregado;
  - el manifiesto trae la línea con `added_on_site: true` en el snapshot y la marca en el PDF;
  - con cantidad 0 no entra al manifiesto;
  - `unload` registra su peso real en su línea de descargue;
  - el detalle de la solicitud de servicio para el Generador muestra `added_on_site`.
- [X] T042 [P] [US5] `B/tests/Feature/Admin/AdditionalWasteWithdrawTest.php` (FR-035):
  - retirar con motivo deja `withdrawn_*`, desactiva el ítem de programación y la línea de descargue, y el ítem sigue visible como retirado;
  - sin motivo → 422;
  - con manifiesto → 422;
  - ítem no agregado en sitio → 422.

### Implementación

- [X] T043 [US5] Servicio `B/app/Services/CollectionStopAdditionalWaste.php` (research R10): `eligible`, `add` y `withdraw` en transacción con locks del recorrido y la parada y versión optimista. Inserción directa de la línea de descargue (sin `syncForRoute`) y aviso después del commit.
- [X] T044 [US5] Notificación `B/app/Notifications/AdditionalWasteAddedNotification.php` (`ShouldQueue`, mail, `EscapesMarkdown`, patrón de `ReceptionScheduleNotification`), sin datos ocultos en cadena o delegada.
- [X] T045 [US5] Endpoints `GET`/`POST …/stops/{stop}/additional-wastes` y `POST …/additional-wastes/{item}/withdraw` en `CollectionRouteController` y `B/routes/api.php` (`manage` con `transport_schedules.update`, eventos de seguridad), y `permissions.can_add_additional_waste` en el presentador.
- [X] T046 [US5] Manifiesto y presentadores:
  - `ManifestLoadIssuer::createLines/buildSnapshot`: `added_on_site` en la línea;
  - plantilla PDF: "Incluido en sitio a solicitud del Generador" bajo el nombre;
  - `ManifestLoadPresenter`;
  - presentador de la solicitud de servicio (`added_on_site`, `withdrawn`);
  - programación del recorrido y líneas de la Solicitud de Descargue (`added_on_site: boolean`).
- [X] T047 [US5] Verificar `CollectionRouteExecution::applyActualQuantities` y `UnloadRequestAutomationService::applyActualsForUnload` con el ítem nuevo. Si un ítem de programación activo no tiene línea de descargue, `applyActualsForUnload` debe fallar con 422 en vez de saltarlo en silencio (test en T041).

- [X] T047a [US5] ✓ REEMPLAZADA por la spec 015 (2026-11-14: el residuo adicional entra a su grupo del descargue por totales). Antes: ⏸ PAUSADA (2026-11-13): el usuario planteó el descargue por totales con reparto proporcional (futura spec 015), que haría innecesario este cambio. No implementar hasta que el usuario valide el análisis. Aclaración 24 (descargue por residuo). Tests primero en `B/tests/Feature/Admin/AdditionalWasteOtherUnloadTest.php`:
  - `unload_stops` ofrece los descargues posteriores al punto y no descargados;
  - el residuo agregado a otro descargue registra su peso al descargar ESE descargue y no el del punto;
  - el descargue del punto no exige ni registra ese residuo;
  - el descargue elegido exige el manifiesto firmado de la recolección de origen (RN-193) y que esa recolección esté resuelta;
  - el descargue elegido no queda SKIPPED si recibe ese residuo;
  - la carga a bordo lo cuenta hasta su descargue;
  - un descargue anterior al punto o ya UNLOADED → `INVALID_UNLOAD_STOP`.
  - Implementación: migración `transport_schedule_items.unload_stop_id`; noción de "descargue efectivo" usada en `UnloadRequestAutomationService` (`applyActualsForUnload`, `desiredForPlant`/`syncForRoute`), `CollectionRouteExecution` (`unload`: recolecciones resueltas y `assertManifestsSigned`; `skipUnloadWithoutCollections`), `CollectionRouteLoadCalculator` y `CollectionStopAdditionalWaste`.

---

## Phase 8: Revisión de seguridad (constitución V)

- [X] T048 Invocar `especialista-seguridad` sobre el backend de la 014. Alcance:
  - research R7: IDOR entre recorridos del mismo transportador, firmas fuera de lo asignado, manifiestos del rol nuevo;
  - vínculo usuario↔ficha y personas compartidas;
  - inmutabilidad de las marcas;
  - residuo adicional: elegibilidad, contraparte, cadena y delegada, y datos en el correo a la planta;
  - backfill.
  - Registrar los hallazgos en `specs/014-horas-llegada-salida/research.md` (sección "Revisión de seguridad").
- [X] T049 (parte técnica hecha 2026-11-13: H2, H3-aviso, H7, H8-evento; decisiones de negocio resueltas en las aclaraciones 25–28 y 37–40) Cerrar los hallazgos aceptados con TDD (test que reproduce → arreglo) y llevar al usuario los que requieran decisión (constitución III).

- [ ] T049a ✗ CANCELADA (reemplazada por US6, aclaraciones 31–32). Aclaración 25 (H1): en `B/app/Policies/ManifestLoadPolicy.php::recordSignature` (o el servicio de firmas), si el actor ve solo lo asignado (`CollectionRoutePolicy::seesOnlyAssigned`), el rol DRIVER solo se permite cuando su ficha es la del conductor del manifiesto (`manifest_loads.transport_personnel_id`); el Auxiliar → 403 para DRIVER y sí puede GENERATOR_REPRESENTATIVE en sitio. Logística sin cambios. Tests primero.
- [X] T049b Aclaración 27 (H6): para el actor que ve solo lo asignado, los recorridos FIN y sus manifiestos son visibles solo si `finished_at` está dentro de los últimos 30 días (constante en `CollectionRoutePolicy`), en `isAssignedTo`, `assignedRoutes` y `ManifestLoad::withinAssignment`. `CollectionRouteResource` (personal del recorrido) no devuelve el `document_number` del otro miembro de la tripulación a ese actor. Frontend: tolerar el documento ausente. Tests primero.

## Phase 8b: User Story 6 — Cuentas personales y firmas del transportador (aclaraciones 29–32)

- [X] T064 [US6] Tests primero en `B/tests/Feature/Admin/TransportPersonnelUserLinkTest.php`: ligar una cuenta cuya `person_id` difiere de la ficha → 422 `PERSON_MISMATCH` (antes era aviso); misma persona → OK.
- [X] T065 [US6] "Crear cuenta desde la ficha": endpoint `POST /api/admin/transport-personnel/{transportPersonnel}/user-invitation` (ADMINISTRADOR) que invita un usuario nuevo **reutilizando la persona de la ficha** (variante de `UserProvisioningService::createPendingUser` que acepta una persona existente), con el rol CONDUCTOR_AUXILIAR y la ficha ya ligada; correo de invitación como hoy. 422 si la ficha ya tiene cuenta, si la persona ya tiene usuario o si no hay correo (permite enviarlo en el cuerpo si la persona no tiene). Tests primero.
- [X] T066 [US6] Aclaración 30: `confirm` y `start` del recorrido responden 422 (`CREW_ACCOUNT_REQUIRED`, con quién falta) si el conductor o el auxiliar asignado no tiene una cuenta activa ligada. Tests primero; ajustar los escenarios de test existentes para ligar cuentas a sus fichas.
- [X] T067 [US6] Aclaración 31 (firma en sitio): la firma del transportador en sitio solo la registra un usuario con alcance por asignación que sea el conductor o el auxiliar del recorrido del manifiesto; la firma toma la persona de SU ficha (no la del conductor del manifiesto) y guarda en qué calidad firmó (conductor o auxiliar). Logística → 403 en sitio. La captura de la firma del encargado del Generador en sitio también la registra el conductor o el auxiliar. Decidir en el plan cómo guardar la calidad (columna nueva en `manifest_load_signatures`, que es solo inserción) y reflejarlo en el snapshot/PDF ("Conductor" o "Auxiliar"). Tests primero.
- [X] T068 [US6] Aclaración 32 (firma remota en correcciones): la firma del transportador remota solo la registra Logística (ADMINISTRADOR o LOGÍSTICA del transportador) y solo en un manifiesto de reemplazo (otro manifiesto anulado apunta a él con `replaced_by_manifest_load_id`); a su nombre, `capture_mode` REMOTE, y el PDF dice "Firma remota del transportador por {nombre}". En el original → 422. El staff de EcoLink sigue sin firmar (013, M1). Tests primero.
- [X] T069 [US6] Web: en la ficha, "Crear cuenta" e indicador de cuenta ligada; en el recorrido, aviso de tripulación sin cuenta antes de confirmar; en el manifiesto, la acción de firma remota del transportador para Logística solo en reemplazos, y la etiqueta "Conductor"/"Auxiliar" en las firmas. Tests Vitest primero.

- [X] T070 [US6] Aclaración 34 (manifiestos sin recorrido): en el flujo de programación suelta (`POST /manifest-loads` → generar → firmar), la firma del transportador en sitio solo la registra el conductor de la programación con su cuenta ligada (`signer_capacity` CONDUCTOR; auxiliar si la programación lo tiene), la del encargado en sitio también la captura él, y Logística → 403 en sitio. Confirmar/ejecutar la programación exige la cuenta activa del conductor (`CREW_ACCOUNT_REQUIRED`). Tests primero; ajustar escenarios de la 013.
- [X] T071 [US6] Backend para la web: `status` de la cuenta ligada en la respuesta de la ficha (`withLinkedUser`) y `missing_crew` en el detalle del recorrido (`CollectionRouteResource`) para avisar antes de confirmar. Tests primero.
- [X] T072 [US6] Web: usar `status` y `missing_crew` (aviso previo en el editor); filtrar la lista de "Ligar cuenta" a la cuenta de la misma persona de la ficha; texto "Pendiente de la firma del transportador (conductor o auxiliar)"; firma en sitio en manifiestos sin recorrido según T070. Tests Vitest primero.

- [X] T073 [US6] Aclaración 39: la firma en sitio (encargado y transportador) se permite a un usuario que es el conductor o el auxiliar asignado del manifiesto (misma persona que su ficha), aunque además tenga LOGÍSTICA o ADMINISTRADOR. Sin ser asignado, Logística sigue sin firmar en sitio. Tests primero en `B/tests/Feature/Admin/ManifestLoadCarrierSignatureTest.php`.

---

## Phase 9: Web

- [X] T050 [P] Cliente y tipos en `P/features/admin/api.ts` y `P/features/admin/collectionRouteTypes.ts`:
  - `arriveCollectionRouteStop`, `departCollectionRouteStop`, `voidCollectionRouteCheckpoint`;
  - `listAdditionalWastes`, `addAdditionalWaste`, `withdrawAdditionalWaste`;
  - `linkTransportPersonnelUser`, `unlinkTransportPersonnelUser`;
  - tipos de `checkpoints`, `start_departure`, `permissions` por parada, `added_on_site` y `arrived_at`.
- [X] T051 [P] [US1] Tests Vitest en `W/features/admin/collection-routes/CollectionRouteStopList.test.tsx` y `CollectionRouteEditorScreen.test.tsx`:
  - "Registrar salida" del inicio en lugar de "Poner en ruta";
  - sin "Finalizar recorrido";
  - por parada: "Registrar llegada" habilita Recogido / No recogido / Descargado, y "Registrar salida" solo con resultado;
  - el 422 `MANIFEST_NOT_SIGNED` muestra el número y el enlace a firmar;
  - horas programada, llegada y salida, quién y tiempo en el punto, en hora de Bogotá con `formatTime` (TZ distinta en el test);
  - "completada al desplegar" cuando `source = BACKFILL`;
  - el recorrido pasa a Finalizado tras la última salida.
- [X] T052 [US1] Implementar en `W/features/admin/collection-routes/CollectionRouteEditorScreen.tsx` y `CollectionRouteStopList.tsx` (botones, estados, `runAction` con los códigos 422 nuevos, historial de anuladas tachado).
- [X] T053 [P] [US4] Test y componente `W/features/admin/collection-routes/CheckpointVoidDialog.tsx` (+ `.test.tsx`): motivo obligatorio, muestra la marca a anular, maneja `LATER_CHECKPOINT_EXISTS` y `MANIFEST_EXISTS` ("use Corregir"). Solo con `can_void`.
- [X] T054 [P] [US5] Test y componente `W/features/admin/collection-routes/AdditionalWasteDialog.tsx` (+ `.test.tsx`):
  - lista de elegibles y selector del punto de descargue (verificar que el Select carga opciones, memoria `feedback_selects_not_showing_options`);
  - advertencia de planta y de capacidad;
  - retiro con motivo;
  - marca "Incluido en sitio a solicitud del Generador" en el punto.
  - Solo con `can_add_additional_waste`.
- [X] T055 [P] [US3] Test y pantalla `W/features/admin/collection-routes/MyRoutesScreen.tsx` (+ `.test.tsx`) y `W/app/(dashboard)/admin/my-routes/page.tsx`:
  - listado de recorridos asignados;
  - aviso sin ficha;
  - abre el editor en modo ejecución sin acciones de planificación.
  - Ítem "Mis recorridos" en `W/config/sidebar-nav.tsx` con `transport_routes.read_assigned`.
- [X] T056 [US3] El editor respeta los permisos del rol (`useRequireAuth` acepta `transport_schedules.read` o `transport_routes.read_assigned` en `W/app/(dashboard)/admin/collection-routes/[id]/page.tsx`). Oculta planificar, guardar, confirmar, cancelar, Corregir y residuo adicional cuando no hay permiso.
- [X] T057 [P] [US3] Test y sección "Cuenta de usuario" en `W/features/admin/transport-personnel/TransportPersonnelDetailScreen.tsx` (+ test): ligar un usuario de la organización con el rol (selector que carga opciones), desligar y errores 422.
- [X] T058 [P] [US2] `W/features/admin/manifest-loads/ManifestLoadDetailScreen.tsx` (+ test): "Hora de llegada al punto" y "Hora de generación del manifiesto"; marca de inclusión en las líneas. Detalle de la solicitud de servicio (`W/features/admin/service-requests/`): marca y retiro del residuo agregado.

---

## Phase 10: Cierre

- [X] T059 Suite completa backend (`composer test`, en paralelo, con `next dev` apagado) y `yarn vitest run` y chequeo de tipos en `W`. Todo en verde.
- [X] T060 `/code-review` sobre el diff de la 014 y cerrar los hallazgos con TDD.
- [X] T061 Quickstart manual en el navegador (escritorio y celular emulado, Playwright si hace falta), escenarios 1–11, con los usuarios S12 y una cuenta Conductor/Auxiliar.
- [X] T062 [P] Reflejar en el repo de documentación (`/mnt/c/Users/david/OneDrive/Proyecto Web - Gestion de Servicios Ambientales/.claude/skills/esquema-bd/SKILL.md`) la tabla `transport_route_checkpoints` y las columnas nuevas (gap declarado), y recopiar la skill a `.claude/skills/esquema-bd` de este repo. Pedir confirmación al usuario antes de editar el repo de docs.
- [X] T061a Hallazgos de la prueba en navegador (2026-11-13), backend: B1 búsqueda de contactos del Generador para el Conductor/Auxiliar asignado; I1 marcar llegada/salida sin 409 por versión desactualizada (responder `ALREADY_RECORDED` con la hora); M5 rótulo "Hora de recolección" en reemplazos (aclaración 41); M7 mensaje 403 "no tiene permiso" en acciones que el rol no tiene; M9 hora de vencimiento de la invitación en hora de Bogotá.
- [X] T061b Hallazgos de la prueba en navegador, web: I2 detalle del recorrido en celular (390 px); M1 residuo adicional sin cantidad precargada y peso obligatorio; M2 advertencia de planta antes de confirmar; M3 residuo retirado en "Recolecciones"; M4 "Salida" del encabezado en hora de Bogotá; M6 "Registrar salida" deshabilitado con tripulación sin cuenta; M7 textos y `*` en "Motivo"; M9 fecha de licencia en la ficha y entrada del conductor a "Mis recorridos"; I1 mostrar la marca existente; M5 rótulo en el detalle.
- [X] T063 Commit (`feat(programacion): …` con CU-035.5/CU-037.3) y actualizar la memoria `project_spec014_horas_llegada_salida`.

---

## Dependencies

- **Setup (T001)** → **Foundational (T002–T011)** → historias.
- **US1 (T012–T023)**: depende solo de Foundational. Es el MVP.
- **US2 (T024–T028)**: depende de US1 (la llegada debe existir al generar).
- **US4 (T029–T030)**: depende de US1.
- **US3 (T031–T038)**: depende de Foundational y de US1 (ejecuta las acciones de US1). Independiente de US2, US4 y US5.
- **US5 (T039–T047)**: depende de US1 (orden estricto en el punto) y de US2 (snapshot v3 para `added_on_site`).
- **Seguridad (T048–T049)**: después de todo el backend, antes de la Web.
- **Web (T050–T058)**: T050 primero; luego cada pantalla por su historia.
- **Cierre (T059–T063)**: al final.

## Parallel opportunities

- Foundational: T004 ∥ T005; T007 ∥ T009 (archivos distintos).
- Tests de cada historia marcados [P] se escriben en paralelo (T012–T017; T031–T033; T039–T042).
- Después de US1: US3 y US4 en paralelo; US2 antes que US5.
- Web: T053, T054, T055, T057 y T058 en paralelo después de T050–T052.

## Parallel Example: User Story 1

```text
Tests en paralelo: T012 (start), T013 (arrive/depart), T014 (auto-finish), T015 (concurrencia), T016 (presentador), T017 (backfill)
Luego en secuencia: T018 → T019 → T020 → T021 → T022 → T023
```

## Implementation Strategy

1. **MVP = Foundational + US1 + US2**: Logística registra horas con orden estricto y el manifiesto lleva la llegada. Se puede validar y desplegar aunque el rol nuevo y el residuo adicional no estén.
2. **Incremento 2**: US4 (anular) y US3 (rol Conductor/Auxiliar).
3. **Incremento 3**: US5 (residuo adicional).
4. Revisión de seguridad, Web y Cierre.

## Conteo de tareas

- Total: 63 (Setup 1 · Foundational 10 · US1 12 · US2 5 · US4 2 · US3 8 · US5 9 · Seguridad 2 · Web 9 · Cierre 5).
- Línea base (T001, 2026-11-11): backend `--filter='CollectionRoute|ManifestLoad|TransportPersonnel'` 449 passed; Vitest collection-routes + transport-personnel + manifest-loads 26 archivos / 260 passed.
