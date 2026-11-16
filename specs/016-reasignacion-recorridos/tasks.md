# Tasks: Reasignación rápida de recorridos y servicios

**Input**: Design documents from `/specs/016-reasignacion-recorridos/`

**Prerequisites**: plan.md, spec.md (decisiones 1–4, aclaraciones 5–8), research.md (R1–R9), data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios (TDD). Primero el test, en rojo. Los nombres llevan IDs (FR-xxx, RN-100).

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`
- Suite completa: `… --parallel`
- Pint: `vendor/bin/pint --dirty --format agent`
- Vitest: `yarn vitest run <ruta>`
- Tipos: `npx tsc --noEmit -p .`

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo:
  - `--filter='CollectionRoute|ManifestLoad|UnloadReception|UnloadRequest|RouteCheckpoint'` en `B`;
  - Vitest de `features/admin/collection-routes` y `features/admin/manifest-loads`.

---

## Phase 2: Foundational

- [X] T002 Test de esquema y trigger en `B/tests/Feature/RouteSegmentSchemaTest.php`:
  - columnas y CHECK de data-model §1;
  - UNIQUE (`transport_route_id`, `sequence`);
  - UPDATE y DELETE fallan.
- [X] T003 Migración `B/database/migrations/2026_11_15_000001_create_transport_route_segments_table.php` (tabla y trigger de solo inserción, con el patrón de `transport_route_checkpoints`) y modelo `B/app/Models/TransportRouteSegment.php` con su factory y la relación `TransportRoute::segments()`.
- [X] T004 Tests y migración de backfill `2026_11_15_000002_backfill_transport_route_segments.php`: un tramo `START` por recorrido EJEC o FIN con `started_at` y los recursos actuales (`source BACKFILL`), idempotente.
- [X] T005 Tramo `START` en `CollectionRouteExecution::start`, en la misma transacción que la salida del inicio de la 014. Test en `B/tests/Feature/Admin/RouteSegmentStartTest.php`. Incluye el `segments` en `CollectionRouteResource`.

---

## Phase 3: User Story 1 + User Story 4 — Reasignar recursos (P1/P2) 🎯 MVP

- [X] T006 [P] [US1] `B/tests/Feature/Admin/RouteReassignTest.php`. En CONF:
  - cambia el conductor, el auxiliar o el vehículo sin crear tramo y actualiza las copias en las programaciones;
  - valida los recursos y `CREW_ACCOUNT_REQUIRED`;
  - `NOTHING_TO_CHANGE`; advertencia de capacidad;
  - 409 si la versión no coincide;
  - la tripulación recibe 403 y otra organización también;
  - en BOR, FIN o CANC → `ROUTE_NOT_REASSIGNABLE`;
  - el conductor que sale deja de ver el recorrido y el que entra lo ve.
- [X] T007 [P] [US4] En el mismo archivo, EJEC sin cambio de vehículo:
  - motivo obligatorio;
  - crea un tramo `CREW_CHANGE` con la hora del servidor;
  - las marcas y firmas anteriores conservan su autor;
  - el nuevo registra marcas a su nombre.
- [X] T008 [P] [US1] `B/tests/Feature/Admin/RouteReassignUnloadRequestTest.php` (aclaración 8): una UR APPROVED con cita queda APPROVED con su cita y el encabezado actualizado. Las UR finales no se tocan.
- [X] T009 [US1] `B/app/Services/CollectionRouteReassignment.php`, endpoint `POST /collection-routes/{route}/reassign` y ruta. Reutiliza `CollectionRouteEditor` (validaciones, `upsertSchedule` de los recursos, `refreshTotals`) y `CollectionRouteCrew::assertReady`. Actualiza el encabezado de las UR sin `syncForRoute`. Evento `COLLECTION_ROUTE_REASSIGNED` y `WorkflowLog` de tramo.

---

## Phase 4: User Story 3 — Transbordo (P1)

- [X] T010 [P] [US3] `B/tests/Feature/Admin/RouteTransferVehicleTest.php`:
  - EJEC con cambio de vehículo crea un tramo `TRANSFER`;
  - el manifiesto firmado conserva su huella y su detalle muestra `transfers`;
  - los manifiestos nuevos y el MDE usan el vehículo nuevo, y el snapshot del MDE trae `transfers`;
  - la recepción declarada sigue y la tripulación nueva firma el MDE.
- [X] T011 [P] [US3] `B/tests/Feature/Admin/ManifestLoadRemoteAfterSegmentTest.php` (aclaración 5): un manifiesto generado antes del tramo admite la firma remota de Logística; uno generado después, no.
- [X] T012 [US3] `ManifestLoadPresenter` (`transfers`), `ManifestUnloadIssuer` (snapshot `transfers`, más la plantilla del PDF de descargue), `ManifestLoad::allowsRemoteCarrierSignature()` en `ManifestLoadPolicy::recordSignature`, `remoteCarrierSignatureOnOriginal`, `captureModeFor` y `ManifestLoadActorContext` (R5, R6).

---

## Phase 5: User Story 2 — Traspaso de recolecciones (P1)

- [X] T013 [P] [US2] `B/tests/Feature/Admin/TransferStopsTest.php`:
  - de CONF a BOR o CONF: sale del origen y entra en el destino con su descargue; renumera; km y totales de los dos; la programación queda con los recursos del destino; las líneas de las UR salen y entran sin anular la aprobación;
  - de EJEC a EJEC: queda antes del primer descargue pendiente compatible; `NO_PENDING_COMPATIBLE_UNLOAD`;
  - `STOP_NOT_TRANSFERABLE`: marca anulada, resultado, manifiesto, recepción;
  - destino FIN o CANC u otra organización → 422;
  - 409 por cualquiera de las dos versiones;
  - `PLANT_NOT_TREATMENT_BRANCH`;
  - concurrencia: dos traspasos cruzados no dejan un deadlock (500).
- [X] T014 [US2] `B/app/Services/CollectionRouteStopTransfer.php` y endpoint `POST /collection-routes/{route}/transfer-stops`. `assignUnloads` reutilizable. Estado de la programación alineado por el workflow. Líneas de UR con `appendLines` / desactivación. Evento `COLLECTION_ROUTE_STOPS_TRANSFERRED`.

---

## Phase 6: Solo lectura del que sale (aclaración 7)

- [X] T015 [P] `B/tests/Feature/Admin/PastCrewReadOnlyTest.php`:
  - quien salió ve en solo lectura sus paradas (marcas o `executed_by`) y los manifiestos que firmó, dentro de la ventana de 30 días;
  - no ejecuta (403);
  - no ve las paradas ajenas;
  - pasada la ventana, 403.
- [X] T016 `CollectionRoutePolicy::view`, `CollectionRouteResource` (`read_only` y filtro de paradas), `ManifestLoadPolicy` y `scopeWithinAssignment` (R7).

---

## Phase 7: User Story 5 — Avisos (P2)

- [X] T017 [P] [US5] `B/tests/Feature/Admin/ReassignmentNotificationsTest.php` (`Notification::fake`):
  - `CollectionScheduleNotification REASSIGNED` al Generador, respetando D9/D10 y con la fecha nueva en un traspaso;
  - `UnloadRequestResourcesChangedNotification` a la planta;
  - `CrewAssignmentChangedNotification` al que entra y al que sale;
  - todo después del commit.
- [X] T018 [US5] Notificaciones en `B/app/Notifications/` y su envío desde los dos servicios.

---

## Phase 8: Seguridad

- [X] T019 `especialista-seguridad` sobre el backend de la 016:
  - solo lectura histórica;
  - firma remota ampliada;
  - traspasos entre recorridos (IDOR de `stop_ids` y `target_route_id`);
  - avisos;
  - tramos inmutables.
- [X] T020 Cerrar los hallazgos con TDD y llevar al usuario los de negocio.

---

## Phase 9: Web

- [X] T021 [P] Cliente y tipos (`P/features/admin/api.ts`, `collectionRouteTypes.ts`): `reassignCollectionRoute`, `transferCollectionRouteStops`, `segments`, `read_only`, `transfers`.
- [X] T022 [P] [US1] [US3] [US4] `W/features/admin/collection-routes/ReassignResourcesDialog.tsx` (+ test):
  - selectores de vehículo, conductor y auxiliar (prop `items`, opciones verificadas);
  - motivo obligatorio en ruta (`<Label required>`);
  - avisos de capacidad y `CREW_ACCOUNT_REQUIRED`.

  Botón "Reasignar" en el editor para Logística, en CONF y EJEC.
- [X] T023 [P] [US2] `W/features/admin/collection-routes/TransferStopsDialog.tsx` (+ test): elegir las paradas pendientes elegibles y el recorrido destino (Borrador, Confirmado o En ruta de la organización) con su fecha; manejar los 422.
- [X] T024 [P] [US3] `RouteSegmentsCard.tsx` (historia de tramos en el detalle del recorrido) y el anexo "Transbordo" en `W/features/admin/manifest-loads/ManifestLoadDetailScreen.tsx` (+ tests).
- [X] T025 [P] Vista de solo lectura para quien salió (`read_only`): sin acciones de ejecución.

---

## Phase 10: Cierre

- [X] T026 Suites completas de backend y frontend, más el chequeo de tipos. (2026-11-15: backend 4399/4399; Vitest 2560/2562 — 2 inestables por carrera afterEach/cleanup, corregidos con `cleanup()`; tsc 0 errores.)
- [X] T027 `/code-review` y cierre de los hallazgos.
- [X] T028 Prueba en el navegador con los escenarios de quickstart.
- [X] T029 `esquema-bd` (este repo y, con permiso, el repo de documentación).
- [X] T030 Commit y memoria `project_spec016_reasignacion`.

---

## Dependencies

- **Base**: T001 → T002–T005 → historias.
- **Historias**:
  - US1 y US4 (T006–T009) primero.
  - US3 (T010–T012) depende de T009.
  - US2 (T013–T014) es independiente de US3.
  - La solo lectura (T015–T016) depende de los tramos.
  - US5 (T017–T018) depende de T009 y T014.
- **Al final**: seguridad, luego web, luego cierre.

## Implementation Strategy

1. **MVP**: base + US1 y US4. Con eso se reasigna la tripulación antes y durante la ruta.
2. **Después**: US3 (transbordo), US2 (traspaso), solo lectura y avisos.
3. **Al final**: seguridad, web y cierre.

## Conteo de tareas

- Total: 30. Setup 1 · Base 4 · US1/US4 4 · US3 3 · US2 2 · Solo lectura 2 · US5 2 · Seguridad 2 · Web 5 · Cierre 5.
- Línea base (T001, 2026-11-15): backend `--filter='CollectionRoute|ManifestLoad|UnloadReception|UnloadRequest|RouteCheckpoint'` 940 passed.
