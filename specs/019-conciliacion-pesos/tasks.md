# Tasks: Conciliación de pesos de descargue

**Input**: Design documents from `/specs/019-conciliacion-pesos/`

**Prerequisites**:
- `plan.md`;
- `spec.md`: Clarifications 1–11, FR-001…FR-025;
- `research.md`: R1–R12. R2 es el motor de workflow, decisión del 2026-11-22;
- `data-model.md`, `contracts/api.md`, `quickstart.md`.

**Tests**: obligatorios (TDD, constitución IV). Cada test se escribe primero y se ve en rojo. Los nombres llevan la spec y el requisito, por ejemplo `spec 019 FR-007`.

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`.
- Suite completa: `composer test` (en paralelo), con `next dev` apagado.
- Pint: `vendor/bin/sail bin pint --dirty --format agent`.
- Vitest: `cd frontend/apps/next && npx vitest run <ruta>`.
- Tipos: `npx tsc --noEmit -p .`.
- Después de tocar notificaciones o jobs: `docker restart backend-laravel.queue-1`.

**Precedentes** (leer el equivalente antes de cada tarea):

| Pieza | Precedente |
|---|---|
| Motor de workflow | `ManifestStatusSeeder`, `ManifestUnloadWorkflowSeeder`, `ManifestUnloadWorkflowService` y `ManifestUnloadWorkflowSeederTest` |
| Triggers de inmutabilidad | Migraciones de `unload_receptions` (spec 015) |
| 404 idéntico | `WasteBulkImport::findVisibleOrFail` |
| Organización activa | `AssertsBulkImportOrganizationsActive` |
| Correos | `UnloadRequestResourcesChangedNotification` y `OrganizationNotifier` |
| Tarjeta del Inicio | `UnloadsToResolveCard` y `UnloadsToResolveCardTest` |
| Escenario de test | `B/tests/Support/UnloadReceptionScenario.php` |

**Esquema**: consultar `esquema-bd` antes de las migraciones: `conciliations` y `unload_reception_groups`.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo:
  - backend con `--filter='UnloadReception|UnloadsToResolveCard|FileController|ManifestUnloadWorkflow|DocumentSequence|HomeSummary'`;
  - Vitest de `W/features/admin/unload-receptions/`, `W/features/admin/manifest-unloads/` y `W/features/admin/collection-routes/UnloadReceptionPanel*`.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T002 Migraciones según `data-model.md` §0–§2:
  - `B/database/migrations/2026_11_22_000001_create_conciliation_statuses_table.php`;
  - `…000002_create_conciliations_table.php`, con los CHECK de turno y acuerdo, los índices y el trigger `conciliations_frozen_when_agreed` más el de DELETE;
  - `…000003_create_conciliation_proposals_table.php`, con el UNIQUE parcial de PENDING y los triggers que solo permiten insertar y responder.

  Test `B/tests/Feature/ConciliationSchemaTest.php`, que verifica:
  - los CHECK;
  - que una conciliación acordada queda congelada y no se puede borrar;
  - que una propuesta solo admite PENDING → ACCEPTED o REJECTED;
  - que no puede haber dos PENDING.

  Probar `migrate`, después `migrate:rollback --step=3` y otra vez `migrate`.
- [X] T003 [P] Catálogo y workflow (R2):
  - `B/app/Models/ConciliationStatus.php`;
  - `B/database/seeders/ConciliationStatusSeeder.php`, con OPEN "Abierta" (inicial) y AGREED "Acordada" (final), bajo la organización plataforma;
  - `B/database/seeders/ConciliationWorkflowSeeder.php`: workflow de sistema `code=CONCILIATION` con `entity_type=CONCILIATION`, la versión 1 PUBLISHED, la transición OPEN → AGREED con roles ADMINISTRADOR, `LOGÍSTICA` y OPERACIONES, y el binding (`conciliations`, `conciliation_status_id`, `conciliation_statuses`);
  - registrar los dos en `B/database/seeders/DatabaseSeeder.php`, después de `ManifestUnloadWorkflowSeeder`.

  Tests `B/tests/Feature/ConciliationStatusSeederTest.php` y `B/tests/Feature/ConciliationWorkflowSeederTest.php`, que verifican que los seeders son idempotentes, que `Workflow::resolveFor('CONCILIATION', $org, 'conciliations')` resuelve el workflow, y los roles de la transición.
- [X] T004 [P] Permisos (R4):
  - `conciliations.read` (prioridad 1) y `conciliations.manage` (prioridad 2), módulo `conciliations`, en `B/database/seeders/PermissionSeeder.php`;
  - asignarlos a ADMINISTRADOR, `LOGÍSTICA` y OPERACIONES en `B/database/seeders/RolePermissionSeeder.php`.

  Test `B/tests/Feature/Spec019PermissionsSeedTest.php`: CONDUCTOR_AUXILIAR y TECNICO_AMBIENTAL no reciben los permisos.
- [X] T005 Modelos y factories (data-model §1–§2, §5):
  - `B/app/Models/Conciliation.php`:
    - relaciones `group`, `reception`, `route`, `manifestUnload`, las organizaciones, `conciliationStatus` y `proposals` (ordenadas por `sequence`);
    - `pendingProposal()`, `isAgreed()`, `statusCode()`;
    - `NOT_FOUND_MESSAGE`, `findVisibleOrFail(string $uuid, User $actor)` y `scopeVisibleTo(User)`;
    - `agreed_*`, `awaiting_organization_id` y `conciliation_status_id` fuera de `$fillable`.
  - `B/app/Models/ConciliationProposal.php`, con la relación `evidence()` a `files` por `entity_type` y `entity_id`.
  - En `B/app/Models/UnloadReceptionGroup.php`: `conciliation(): HasOne`, `conciliatedWeightKg()` (R10) y el scope `awaitingConciliationFor(User)`.
  - `CONCILIATION_PROPOSAL` en `File::ENTITY_MODELS`.
  - Constante `DocumentSequence::CONCILIATION`.
  - Factories `B/database/factories/ConciliationFactory.php` y `ConciliationProposalFactory.php`, con los estados `open`, `agreed` y `singleParty`.

  Test `B/tests/Feature/Conciliation/ConciliationModelTest.php`, para `conciliatedWeightKg()` (R10) y `visibleTo`.
- [X] T006 [P] Extraer `B/app/Services/StoredFileWriter.php` de `FileController::store()` (R7): nombre en el servidor, disco por defecto, `storage_provider`, hash y metadatos, sin chequeo de hash duplicado.
  - `FileController::store` pasa a usarlo.
  - `B/tests/Feature/Admin/FileControllerTest.php` y `FileControllerManifestLoadTest.php` deben seguir en verde **sin cambios**.
  - Agregar `B/tests/Unit/StoredFileWriterTest.php`.
- [X] T007 [P] Escenario de test `B/tests/Support/ConciliationScenario.php`, construido sobre `UnloadReceptionScenario`, con estos casos:
  - recepción CLOSED en modo PLATFORM con un grupo fuera de tolerancia y otro dentro, entre la transportadora A y la receptora B;
  - recepción EXTERNAL;
  - misma organización transportadora y receptora;
  - recepción sin cerrar;
  - organización ajena C;
  - usuario staff;
  - usuarios por rol (ADMINISTRADOR, LOGÍSTICA, OPERACIONES y CONDUCTOR_AUXILIAR).
- [X] T008 `B/app/Services/ConciliationWorkflowService.php`, copia de `ManifestUnloadWorkflowService` (R2):
  - `transition(Conciliation, User, 'AGREED', attributes)` resuelve el workflow por `carrier_organization_id` y escribe el estado y los atributos en una sola escritura;
  - registra un `WorkflowLog` con `process_type=CONCILIATION` y el tenant de la transportadora;
  - revisa el rol con `assertActorAuthorizedForTransition`.

  Test `B/tests/Feature/Conciliation/ConciliationWorkflowServiceTest.php`:
  - la transición escribe el `WorkflowLog`;
  - sin la transición configurada, 422;
  - si una organización personaliza su workflow y quita un rol, 403.
- [X] T009 `B/app/Policies/ConciliationPolicy.php` (`view`, `act`, `open`, `registerSingleParty`) y `ConciliationProposalPolicy.php` (`view` delega en la conciliación), según R4, registrados.

  Test `B/tests/Feature/Conciliation/ConciliationPolicyTest.php`, con una matriz por rol y por organización:
  - la tercera organización no ve;
  - el staff ve y no actúa;
  - una organización inactiva no actúa;
  - en bilateral solo actúa la organización a la que le toca;
  - en una sola parte solo actúa la transportadora.

**Checkpoint**: tablas, motor, permisos, policy y escenario listos; la spec 015 y los archivos sin regresión.

---

## Phase 3: User Story 1 — Proponer y acordar (P1) 🎯 MVP

**Goal**: abrir con propuesta, aceptar y contraproponer, con concurrencia, inmutabilidad, auditoría y correos.

**Independent Test**: en un grupo PLATFORM, A propone 480 kg, B contrapropone 470 kg y A acepta:
- queda AGREED en 470;
- el MDE y la báscula no cambian;
- el historial tiene 2 propuestas.

### Tests (rojo primero)

- [X] T010 [P] [US1] `B/tests/Feature/Conciliation/ConciliationOpenTest.php`, sobre `POST conciliations` (contracts §3):
  - abre OPEN con el turno en la otra parte y la propuesta #1 PENDING;
  - número `CNC-{año}-000001` por transportadora (FR-014);
  - copia fija del comparativo (FR-013);
  - evidencias opcionales, de 0 a 5, guardadas como `CONCILIATION_EVIDENCE`;
  - 422 `NOT_REQUIRING_CONCILIATION`, 422 `RECEPTION_NOT_CLOSED` y 409 `CONCILIATION_EXISTS` con el uuid;
  - 404 idéntico para la tercera organización;
  - 403 para el staff y para CONDUCTOR_AUXILIAR;
  - warning `ABOVE_LOADED`;
  - validación de `quantity_kg` (≥ 0, hasta 3 decimales) y de `reason` (1–2000);
  - evento `CONCILIATION_OPENED` sin el motivo en metadata (R12).
- [X] T011 [P] [US1] `B/tests/Feature/Conciliation/ConciliationRespondTest.php`, sobre accept y counter (contracts §5–§6):
  - aceptar deja AGREED con `agreed_*` y escribe `WorkflowLog` OPEN → AGREED;
  - contraproponer marca la anterior REJECTED, crea una nueva PENDING y pasa el turno;
  - 422 `SAME_AS_REJECTED`;
  - 403 si no es el turno del actor;
  - 409 `CONCILIATION_CHANGED` cuando el `proposal_uuid` no es el pendiente o la conciliación ya está acordada (FR-019);
  - después de AGREED no admite más acciones (FR-010);
  - el MDE, la recepción y el grupo quedan byte a byte iguales (FR-012, SC-003);
  - eventos `CONCILIATION_COUNTERED` y `CONCILIATION_AGREED`.
- [X] T012 [P] [US1] `B/tests/Feature/Conciliation/ConciliationNotificationsTest.php`, con `Notification::fake()`:
  - al abrir y al contraproponer, `ConciliationAwaitingResponseNotification` a los usuarios con `conciliations.manage` de la organización a la que le toca;
  - al aceptar, `ConciliationAgreedNotification` a quien hizo la propuesta aceptada, o a su organización si el usuario está inactivo;
  - en una sola parte, sin correo;
  - el contenido escapa el Markdown y no incluye el motivo completo (FR-024);
  - un fallo del correo no revierte la acción (FR-025).

### Implementación

- [X] T013 [US1] `B/app/Services/ConciliationService.php` (R3, R5–R7, R12):
  - `open()`: `lockForUpdate` sobre el grupo; modo calculado; número de referencia; inserción OPEN; propuesta #1; evidencias con `StoredFileWriter`; auditoría. La violación del UNIQUE se traduce a `CONCILIATION_EXISTS`.
  - `accept()`: `lockForUpdate`; turno; `proposal_uuid`; propuesta ACCEPTED; `ConciliationWorkflowService::transition('AGREED', agreed_*)`.
  - `counter()`.

  Todo en una transacción. Los errores salen con `CodedUnprocessable`.
- [X] T014 [US1] `B/app/Http/Requests/` (`StoreConciliationRequest` y `CounterConciliationRequest`, con evidencias pdf/jpg/jpeg/png/webp de 10 MB y máximo 5), `B/app/Http/Controllers/Api/Admin/ConciliationController.php` (`store`, `show`, `accept`, `counter`) y las rutas en `B/routes/api.php`.
- [X] T015 [US1] `B/app/Http/Resources/ConciliationResource.php` (contracts §4): `status` y `status_name` del catálogo, propuestas con sus evidencias, timeline y `permissions` según la policy. Se carga sin N+1.
- [X] T016 [P] [US1] `B/app/Notifications/ConciliationAwaitingResponseNotification.php` y `ConciliationAgreedNotification.php` (R8): `ShouldQueue`, `afterCommit`, `EscapesMarkdown` y `MailBlock`. Se envían desde el servicio por `OrganizationNotifier`.
- [X] T017 [P] [US1] Cliente y tipos en `P/features/admin/conciliationTypes.ts` y `P/features/admin/conciliationApi.ts`: `listConciliations`, `getConciliationGroup`, `openConciliation` (multipart), `getConciliation`, `acceptConciliation` y `counterConciliation`. Test `P/features/admin/conciliationApi.test.ts`.
- [X] T018 [US1] `W/features/admin/conciliations/ConciliationProposalForm.tsx`, con su test:
  - cantidad con coma usando `parseDecimalInput`;
  - motivo obligatorio;
  - hasta 5 archivos;
  - advertencia `ABOVE_LOADED`;
  - en modo contrapropuesta, bloqueo de la cantidad igual a la rechazada.
- [X] T019 [US1] `W/features/admin/conciliations/ConciliationGroupScreen.tsx` y `W/app/(dashboard)/admin/conciliations/groups/[groupId]/page.tsx`, con su test:
  - comparativo y formulario de apertura;
  - si ya existe una conciliación, redirige al detalle;
  - 409 `CONCILIATION_EXISTS` → redirige.
- [X] T020 [US1] `W/features/admin/conciliations/ConciliationDetailScreen.tsx` y `W/app/(dashboard)/admin/conciliations/[uuid]/page.tsx`, con su test:
  - encabezado, comparativo y propuestas;
  - botones "Aceptar" y "Rechazar y contraproponer" según `permissions`;
  - 409 `CONCILIATION_CHANGED` → aviso y recarga.

**Checkpoint**: US1 completa de punta a punta (escenarios 1–3 de `quickstart.md`).

---

## Phase 4: User Story 2 — Bandeja e Inicio (P1)

**Goal**: cuatro pestañas (las del staff distintas), filtros, contadores del Inicio y menú.

**Independent Test**: con A, B y C, cada usuario ve solo lo suyo en la pestaña correcta, y los contadores del Inicio coinciden con la bandeja.

- [X] T021 [P] [US2] `B/tests/Feature/Conciliation/ConciliationInboxTest.php`, sobre `GET conciliations` (contracts §1):
  - las pestañas `to_conciliate`, `awaiting_me`, `awaiting_other` y `agreed` para el tenant, y `open`, `agreed` y `to_conciliate` para el staff; con otra pestaña, 422;
  - filtros por contraparte, sede y fechas de pesaje;
  - la tercera organización no ve nada;
  - grupos fuera de tolerancia antiguos incluidos;
  - paginación hasta 50;
  - número de consultas acotado, sin N+1.

  Agregar `GET conciliations/groups/{group}` (contracts §2) con 404 idéntico. Agregar `GET conciliations/filters` (contracts §1b), con opciones que salen solo de lo visible para el actor; un test verifica que no filtra organizaciones de una tercera.
- [X] T025b [US2] Web: en `ConciliationsInboxScreen`, los Select de otra organización y de sede pasan a usar `GET conciliations/filters` en lugar de `organizations/search` y `branches`. Ajustar el test.
- [X] T022 [P] [US2] `B/tests/Feature/HomeSummary/ConciliationsPendingCardTest.php` (R9): `awaiting_me` y `to_conciliate` para los dos lados, el `href` según los conteos, oculta sin `conciliations.read`, y el staff no la ve (audiencia tenant). Ajustar `UnloadsToResolveCardTest.php`: sin el desglose de 30 días (FR-023).
- [X] T023 [US2] Backend de la bandeja:
  - `B/app/Services/ConciliationInboxQuery.php`;
  - `B/app/Http/Resources/ConciliationRowResource.php` y `ConciliationGroupResource.php`;
  - `ConciliationController::index` y `group`, con sus rutas.
- [X] T024 [US2] Tarjeta del Inicio:
  - `B/app/Services/HomeSummary/Cards/ConciliationsPendingCard.php`, registrada en `HomeSummaryService`, módulo CERTIFICADOS;
  - quitar el desglose de conciliación de `UnloadsToResolveCard.php`;
  - retirar `CarrierUnloadFollowUpQuery::conciliationInWindow` si queda sin uso;
  - ajustar `P/features/home/cardCatalog.ts` y su test.
- [X] T025 [US2] Bandeja web:
  - `W/features/admin/conciliations/ConciliationsInboxScreen.tsx` y `W/app/(dashboard)/admin/conciliations/page.tsx`, con su test: pestañas en la URL (`?tab=`), filtros, estado vacío, pestañas del staff, y en "Por conciliar" un enlace a `groups/[groupId]`;
  - ítem "Conciliación de pesos" en el grupo Certificados de `W/config/sidebar-nav.tsx`, con permiso `conciliations.read`, y el test del menú.

**Checkpoint**: MVP (US1 + US2) usable (escenarios 4–6 de `quickstart.md`).

---

## Phase 5: User Story 3 — Una sola parte (P2)

**Goal**: con un gestor externo o una misma organización, registrar AGREED en un paso con evidencia obligatoria.

**Independent Test**: en una recepción EXTERNAL, el transportador registra 455 kg con un PDF, y queda AGREED con una sola entrada marcada "una sola parte".

- [X] T026 [P] [US3] `B/tests/Feature/Conciliation/ConciliationSinglePartyTest.php`:
  - EXTERNAL y misma organización → `mode=SINGLE_PARTY`, AGREED en la misma petición, propuesta ACCEPTED respondida por el mismo actor, y `WorkflowLog` OPEN → AGREED;
  - 422 `EVIDENCE_REQUIRED` sin archivo;
  - 403 si el actor no es de la transportadora;
  - sin correo;
  - evento `CONCILIATION_SINGLE_PARTY_AGREED`.
- [X] T027 [US3] En `ConciliationService::open()`, la vía de una sola parte (R2: inserta OPEN y transiciona por el motor en la misma transacción). La policy expone `can_register_single_party` en §2.
- [X] T028 [US3] Web: el formulario en `ConciliationGroupScreen` cambia el texto a "Registrar cantidad conciliada", exige al menos un archivo y explica por qué no hay contraparte. Se prueba en el test de T019.

**Checkpoint**: escenarios 7–8 de `quickstart.md`.

---

## Phase 6: User Story 4 — Detalle, línea de tiempo e integración con la spec 015 (P2)

**Goal**: timeline, descarga de evidencias con autorización y estado de conciliación en las pantallas de la spec 015.

**Independent Test**: un usuario de cada parte y uno de staff ven el mismo detalle y descargan la evidencia. La tercera organización recibe 404.

- [X] T029 [P] [US4] `B/tests/Feature/Conciliation/ConciliationEvidenceDownloadTest.php`:
  - `GET files/{id}/download` para `CONCILIATION_PROPOSAL`: las dos partes y el staff, 200 con `nosniff` y CSP sandbox; la tercera organización, 404;
  - `POST files` con `entity_type=CONCILIATION_PROPOSAL`, 422.

  Agregar también el timeline (OPENED, COUNTERED, AGREED y SINGLE_PARTY_AGREED) al test de detalle de T011.
- [X] T030 [P] [US4] `B/tests/Feature/Admin/UnloadReceptionConciliationBadgeTest.php` (contracts §7): `GET collection-routes/{id}/stops/{stop}/reception` y `GET unload-receptions/{reception}` incluyen `conciliation` por grupo (NONE, OPEN o AGREED, y null dentro de tolerancia), sin N+1.
- [X] T031 [US4] Backend:
  - `ENTITY_FILE_CATEGORIES['CONCILIATION_PROPOSAL'] = []` y la autorización de descarga con `ConciliationProposalPolicy` en `FileController`;
  - timeline en `ConciliationResource`;
  - el campo `conciliation` por grupo en `B/app/Http/Resources/UnloadReceptionResource.php`, con eager load.
- [X] T032 [US4] Web:
  - timeline y descarga de evidencias en `ConciliationDetailScreen`, ampliando el test de T020;
  - convertir `W/features/admin/unload-receptions/ConciliationBadge.tsx` en un badge con estado y enlace ("Por conciliar", "Conciliación abierta" o "Acordada: X kg"), con su test;
  - actualizar sus usos por grupo en `UnloadReceptionDetailScreen.tsx`, `W/features/admin/manifest-unloads/RouteManifestUnloadDetail.tsx` y `W/features/admin/collection-routes/UnloadReceptionPanel.tsx`;
  - conservar la marca general de la recepción en `UnloadReceptionsListScreen.tsx`;
  - ajustar los tests existentes de esas pantallas.

**Checkpoint**: escenarios 9–10 de `quickstart.md`.

---

## Phase 7: Polish & cierre

- [X] T033 Pint, `npx tsc --noEmit -p .`, Vitest de `W/features/admin/` y `composer test` completo en verde (con `next dev` apagado). Anotar los resultados al final de este archivo.
- [X] T034 Revisión de seguridad con `especialista-seguridad`: aislamiento multi-tenant, 404 idéntico, turno y policy frente al motor, staff, evidencias (tipo, tamaño, descarga), concurrencia, datos personales en la auditoría y en el correo. Aplicar los hallazgos con su test.
- [X] T034b Correcciones de T034 y Pint en los 12 archivos de la 019: H1, H2, H3, H4 (extensión en la descarga), H6, H7, H5 (aviso) y el resto como deuda en Linear (H4 escaneo, H5 anonimización, H8, H9, H10, H11, H12).
- [X] T035 `/code-review` sobre el diff y aplicar las correcciones.
- [X] T036 Prueba en navegador de los escenarios 1–10 de `quickstart.md`. Verificar que los Select cargan sus opciones (memoria del proyecto) y que la consola no muestra errores.
- [X] T037 Documentación:
  - actualizar `esquema-bd` (`conciliation_statuses`, `conciliations` adaptada, `conciliation_proposals` y los desvíos de R1) y, con permiso, su copia en OneDrive;
  - con permiso, Notion "Catálogos y Estados": 2 estados cargados en el motor;
  - memoria del proyecto;
  - pasos de despliegue: migraciones, `ConciliationStatusSeeder`, `ConciliationWorkflowSeeder`, permisos y reinicio de la cola.
- [X] T038 Commit solo cuando el usuario lo pida: `feat(conciliacion): conciliación de pesos de descargue por grupo (spec 019, CU-073)`, sin `.specify/feature.json`.

---

## Dependencies & Execution Order

- **Setup (T001)**, luego **Foundational (T002–T009)**:
  - T002 primero;
  - T003, T004, T006 y T007 en paralelo después de T002;
  - T005 después de T002;
  - T008 después de T003 y T005;
  - T009 después de T004 y T005.
- **US1 (T010–T020)** depende de Foundational.
  - Los tests T010–T012 en paralelo, luego T013 → T014 → T015.
  - T016 y T017 en paralelo con T013–T015.
  - El frontend (T018–T020) después de T017.
- **US2 (T021–T025)** depende de Foundational, y para los datos de las pestañas, de T013. El backend de US2 puede avanzar en paralelo con el frontend de US1.
- **US3 (T026–T028)** depende de T013 y T019.
- **US4 (T029–T032)** depende de T015. T030 y T031 (la parte de la spec 015) se pueden hacer en paralelo con US3.
- **Cierre (T033–T038)** al final, en orden.

### Parallel Example: User Story 1

```text
T010 ConciliationOpenTest  |  T011 ConciliationRespondTest  |  T012 ConciliationNotificationsTest
→ T013 servicio → T014 controlador → T015 resource
   en paralelo: T016 notificaciones  |  T017 cliente TS → T018 → T019 → T020
```

## Implementation Strategy

1. **MVP = US1 + US2**: Foundational, luego US1, luego US2. Validar los escenarios 1–6 de `quickstart.md`.
2. **Incremento**: US3 (gestor externo y misma organización), después US4 (timeline, evidencias, badges de la spec 015).
3. **Cierre**: seguridad → `/code-review` → navegador → documentación → commit cuando el usuario lo pida.

Agentes: el backend va con `backend-laravel` y el frontend con `frontend-web`. La verificación de suites la hace `qa-test-runner`.

---

## Línea base y resultados

**T001 (2026-11-22, backend)**: `docker compose exec -T laravel.test php artisan test --compact --filter='UnloadReception|UnloadsToResolveCard|FileController|ManifestUnloadWorkflow|DocumentSequence|HomeSummary'` → 256 passed (3312 assertions), 539 s. El Vitest de la línea base queda para el agente de frontend.

**Foundational (T002–T009, backend)**, tests nuevos en verde:
- `ConciliationSchemaTest` (17), `ConciliationStatusSeederTest` (2), `ConciliationWorkflowSeederTest` (6), `Spec019PermissionsSeedTest` (8);
- `Conciliation/ConciliationModelTest` (13), `Conciliation/ConciliationPolicyTest` (10), `Conciliation/ConciliationWorkflowServiceTest` (6), `Conciliation/ConciliationScenarioTest` (2), `Unit/StoredFileWriterTest` (6);
- `FileControllerTest` y `FileControllerManifestLoadTest` sin cambios, en verde.
- Migraciones: `migrate`, `migrate:rollback --step=3` y `migrate` otra vez sobre la base de desarrollo, sin errores.
- `RbacSeederTest` actualizado (conteos 138 → 140 permisos, ADMINISTRADOR 139, LOGÍSTICA 31, OPERACIONES 33, y las listas exactas por rol); 16 passed.
- Regresión `--filter='Rbac|Permission|Workflow|Conciliation|StoredFileWriter|Spec014|Spec015|Spec019|Role|Sidebar'`: 659 en verde tras el ajuste de `RbacSeederTest`.
- Línea base + nuevos `--filter='UnloadReception|UnloadsToResolveCard|FileController|ManifestUnloadWorkflow|DocumentSequence|HomeSummary|RbacSeeder|Conciliation|StoredFileWriter|Spec019'`: 342 passed (3738 assertions), 574 s.

**US1 backend (T010–T016)**: `ConciliationOpenTest` (25), `ConciliationRespondTest` (12), `ConciliationNotificationsTest` (8) y `ConciliationPolicyTest` (11, con `respond`) en verde. Regresión `--filter='Conciliation|FileController|StoredFileWriter|UnloadReception|DocumentSequence'`: 273 passed (3180 assertions), 566 s.

(T033 se completa al cierre.)

**T033: verificación completa (2026-11-22, QA)**. Corrida con `next dev` apagado y sin procesos `artisan test` huérfanos.
- `composer test` (Pest `--parallel`): 4968 passed (30499 assertions).
- `npx tsc --noEmit -p .`: 0 errores.
- Vitest completo: 2921/2922. El único fallo es `WasteStreamsListScreen.test.tsx`, por timeout bajo carga; corrido solo pasa 3 de 3. Es intermitente y no tiene que ver con la 019.
- Pint `--test`: falla en 12 archivos de la 019. Está pendiente corregirlos con la tarea T034b.

**T034: revisión de seguridad (2026-11-22)**. Sin hallazgos críticos. Decisiones del usuario:
- H2: en un descargue EXTERNAL solo ven la conciliación la transportadora y el staff.
- H1: el flujo del motor es único del sistema; CONCILIATION no se puede clonar.
- H7: sin `conciliations.read`, la etiqueta muestra solo el estado, sin enlace ni cantidad.
- H5: aviso de datos personales en el formulario; la anonimización queda como deuda en Linear.

**T035–T036 (2026-11-22)**:
- `/code-review`: 10 hallazgos aplicados. Regresión backend: 644 pasaron y 1 falló; ese test se ajustó y su archivo pasa 25 de 25. No se repitió la regresión completa.
- Navegador: los 10 escenarios pasan.
  - B1 corregido: `weighed_at` en el detalle.
  - O1 (spec 015, fuera de alcance): `GET unload-receptions/{uuid}` responde 500 en vez de 404.
  - O2: la tarjeta del Inicio tiene un solo enlace.
- Datos QA creados en la base local: los grupos 7–10, el usuario staff `qa019-staff` (606), las conciliaciones 1–4 y los files 111–112.
