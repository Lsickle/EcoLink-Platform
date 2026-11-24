# Tasks: Distribución de pesos de descargue

**Input**: Design documents from `/specs/020-distribucion-pesos/`

**Prerequisites**:
- `plan.md`;
- `spec.md`: Clarifications 1–19, FR-001…FR-023 y FR-020b;
- `research.md`: R1–R12. R2 es el motor de workflow y R3 exige el rol SUBGESTOR (decisiones del 2026-11-23);
- `data-model.md`, `contracts/api.md`, `quickstart.md`.

**Tests**: obligatorios (TDD, constitución IV). Cada test se escribe primero y se ve en rojo. Los nombres llevan la spec y el requisito, por ejemplo `spec 020 FR-009`.

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`. Un solo agente corre Pest a la vez.
- Suite completa: `composer test` (en paralelo), con `next dev` apagado.
- Pint: `vendor/bin/sail bin pint --dirty --format agent`.
- Vitest: `cd frontend/apps/next && npx vitest run <ruta>`.
- Tipos: `npx tsc --noEmit -p .`.
- Después de tocar eventos, listeners o notificaciones: `docker restart backend-laravel.queue-1`.

**Precedentes** (leer el equivalente antes de cada tarea):

| Pieza | Precedente |
|---|---|
| Motor de workflow | `ConciliationStatusSeeder`, `ConciliationWorkflowSeeder`, `ConciliationWorkflowService` y sus tests (spec 019) |
| Triggers de inmutabilidad | Migraciones `2026_11_22_00000{2,3}` de `conciliations` y `conciliation_proposals` |
| 404 idéntico y visibilidad | `Conciliation::findVisibleOrFail`, `ConciliationPolicy::applyVisibility` / `partiesClause` |
| Bandeja | `B/app/Services/ConciliationInboxQuery.php` y `W/features/admin/conciliations/ConciliationsInboxScreen.tsx` |
| Correos | `ConciliationAwaitingResponseNotification` y `OrganizationNotifier` |
| Plantillas .xlsx | `B/app/Services/Spreadsheets/{SafeXlsxReader,TemplateHeaderWriter}.php` (specs 001/018) |
| Mayor resto | `UnloadReceptionService::splitDeclared` (línea ~380) |
| Escenario de test | `B/tests/Support/ConciliationScenario.php` |
| Badge en la 015 | `W/features/admin/unload-receptions/ConciliationBadge.tsx` |

**Esquema**: consultar `esquema-bd` antes de las migraciones (`conciliation_items`, `unload_reception_groups`, `unload_reception_group_items`, `transport_schedule_items`, `waste_service_request_items`, `waste_service_requests`).

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo:
  - backend con `--filter='UnloadReception|Conciliation|SafeXlsxReader|Workflow|RbacSeeder|BulkImport'`;
  - Vitest de `W/features/admin/unload-receptions/`, `W/features/admin/conciliations/` y `W/config/sidebar-nav.test.tsx`.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T002 Migraciones según `data-model.md` §0–§4:
  - `B/database/migrations/2026_11_23_000001_create_weight_distribution_statuses_table.php`;
  - `…000002_create_weight_distributions_table.php`: UNIQUE `unload_reception_id`, CHECK de `mode`, CHECK `confirmed_by_user_id IS NULL OR mode = 'SUBGESTOR'`, índices, triggers `weight_distributions_frozen` y `weight_distributions_no_delete`;
  - `…000003_create_weight_distribution_groups_table.php`: UNIQUE `unload_reception_group_id`, CHECK `base_kg >= 0`, CHECK `base_source`, CHECK `base_source <> 'AGREED' OR conciliation_id IS NOT NULL`, trigger sin UPDATE ni DELETE;
  - `…000004_create_weight_distribution_lines_table.php`: UNIQUE `unload_reception_group_item_id`, CHECK ≥ 0 en `suggested_kg` y `quantity_kg`, trigger `weight_distribution_lines_frozen` (UPDATE o DELETE con la distribución confirmada);
  - `…000005_create_weight_distribution_imports_table.php`: CHECK de `status`, trigger sin UPDATE ni DELETE.

  Test `B/tests/Feature/WeightDistribution/WeightDistributionSchemaTest.php`, que verifica los CHECK, los UNIQUE y que una distribución confirmada, sus líneas, sus grupos y los imports no se pueden modificar ni borrar. Probar `migrate`, `migrate:rollback --step=5` y otra vez `migrate`.
- [X] T003 [P] Catálogo y workflow (R2):
  - `B/app/Models/WeightDistributionStatus.php`;
  - `B/database/seeders/WeightDistributionStatusSeeder.php`, con DRAFT "Borrador" (inicial) y CONFIRMED "Confirmada" (final);
  - `B/database/seeders/WeightDistributionWorkflowSeeder.php`: workflow de sistema `code=WEIGHT_DISTRIBUTION`, `entity_type=WEIGHT_DISTRIBUTION`, v1 PUBLISHED, transición DRAFT → CONFIRMED con ADMINISTRADOR, `LOGÍSTICA` y OPERACIONES, binding (`weight_distributions`, `weight_distribution_status_id`, `weight_distribution_statuses`);
  - registrar los dos en `B/database/seeders/DatabaseSeeder.php`, después de `ConciliationWorkflowSeeder`;
  - `WEIGHT_DISTRIBUTION` en `Workflow::ENTITY_TYPES`, en `WorkflowController::CLONE_UNSUPPORTED_ENTITY_TYPES` y en `P/features/admin/types.ts`.

  Tests `B/tests/Feature/WeightDistribution/WeightDistributionStatusSeederTest.php` y `WeightDistributionWorkflowSeederTest.php`: idempotencia, `Workflow::resolveFor('WEIGHT_DISTRIBUTION', …)` resuelve, roles de la transición, y clonar el workflow responde 422.
- [X] T004 [P] Permisos (R8):
  - `weight_distributions.read` (prioridad 1) y `weight_distributions.manage` (prioridad 2), módulo `weight_distributions`, en `B/database/seeders/PermissionSeeder.php`;
  - asignarlos a ADMINISTRADOR, `LOGÍSTICA` y OPERACIONES en `B/database/seeders/RolePermissionSeeder.php`;
  - actualizar los conteos y listas de `B/tests/Feature/RbacSeederTest.php`.

  Test `B/tests/Feature/WeightDistribution/Spec020PermissionsSeedTest.php`: CONDUCTOR_AUXILIAR y TECNICO_AMBIENTAL no reciben los permisos.
- [X] T005 Modelos y factories (data-model §1–§4):
  - `B/app/Models/WeightDistribution.php`:
    - relaciones `reception`, `carrierOrganization`, `receivingOrganization`, `status`, `groups`, `lines`, `imports`;
    - `isConfirmed()`, `isAutomatic()`, `statusCode()`, `inboxTab()` (pending/draft/confirmed);
    - `NOT_FOUND_MESSAGE`, `findVisibleOrFail(string $uuid, User $actor)` y `scopeVisibleTo(User)` (R8);
    - `weight_distribution_status_id`, `version`, `confirmed_*`, `structure_hash` y `mode` fuera de `$fillable`.
  - `WeightDistributionGroup.php`, `WeightDistributionLine.php` (con `group`, `groupItem`, `generator`, `branch`, `waste`) y `WeightDistributionImport.php`.
  - En `B/app/Models/UnloadReception.php`: `weightDistribution(): HasOne`.
  - Factories `B/database/factories/WeightDistribution{,Group,Line,Import}Factory.php`, con los estados `subgestor`, `automatic`, `draftSaved` y `confirmed`.

  Test `B/tests/Feature/WeightDistribution/WeightDistributionModelTest.php`, para `inboxTab()` y `visibleTo` (transportadora, receptora PLATFORM, receptora EXTERNAL, ajena, staff).
- [X] T006 [P] Extraer `B/app/Services/WeightDistribution/LargestRemainder.php` de `UnloadReceptionService::splitDeclared` (R5):
  - `split(string $totalKg, array $weightsByKey): array<key, string kg>`, en gramos enteros con bcmath;
  - pesos nulos o 0 reciben 0; si todos son nulos o 0, partes iguales; desempate estable por llave;
  - `splitDeclared` pasa a usarlo.

  Test `B/tests/Unit/WeightDistribution/LargestRemainderTest.php` (suma exacta al gramo, partes iguales, total 0, desempate estable, total con 3 decimales). Los tests `--filter=UnloadReception` deben seguir en verde **sin cambios**.
- [X] T007 [P] Escenario de test `B/tests/Support/WeightDistributionScenario.php`, construido sobre `ConciliationScenario`, con:
  - transportadora Subgestor S (rol de negocio SUBGESTOR activo), receptora PLATFORM B, generadores G1–G3 con sedes; dos grupos dentro de tolerancia; un generador con dos líneas del mismo residuo en el mismo grupo; una línea sin `loaded_weight_kg`;
  - variante con un grupo fuera de tolerancia (conciliación OPEN y luego AGREED);
  - variante EXTERNAL;
  - generador en autotransporte;
  - gestor que recoge (transportadora = receptora);
  - transportador sin rol SUBGESTOR;
  - recepción sin cerrar;
  - organización ajena C, staff y usuarios por rol (ADMINISTRADOR, LOGÍSTICA, OPERACIONES, CONDUCTOR_AUXILIAR).
- [X] T008 `B/app/Services/WeightDistribution/WeightDistributionMatrix.php` (R6):
  - deriva las líneas por la cadena del data-model (group_item → transport_schedule_items → waste_service_request_items → waste_service_requests);
  - arma filas (generador, sede), columnas (grupo, residuo) y celdas `{group_id}:{waste_id}:{branch_id}` con `quantity_kg`, `suggested_kg`, `loaded_kg` y `line_count`;
  - base, suma y diferencia por grupo;
  - `structureHash()` (SHA-256 de llaves ordenadas + bases);
  - `splitCellAcrossLines()` reparte la cantidad de una celda entre sus líneas con `LargestRemainder` (Clarification 14);
  - consultas acotadas (una por bloque, sin N+1).

  Test `B/tests/Feature/WeightDistribution/WeightDistributionMatrixTest.php`: dos líneas del mismo residuo se suman en una celda, celdas sin carga ausentes, orden de filas y columnas, la huella cambia si cambia una base, número de consultas acotado.
- [X] T009 `B/app/Services/WeightDistribution/WeightDistributionWorkflowService.php`, copia de `ConciliationWorkflowService` (R2):
  - `transition(WeightDistribution, User, 'CONFIRMED', attributes)` con `assertActorAuthorizedForTransition`, flujo único `resolveFor('WEIGHT_DISTRIBUTION', null)` (R2; `carrier_organization_id` solo es el tenant del `WorkflowLog`);
  - `transitionAsSystem(WeightDistribution, ?User $trigger, 'CONFIRMED', attributes)` sin revisión de rol, con `WorkflowLog` `source='system'` y `user_id` = el disparador;
  - `actorMayConfirm(User, WeightDistribution): bool`.

  Test `B/tests/Feature/WeightDistribution/WeightDistributionWorkflowServiceTest.php`: los dos caminos escriben `WorkflowLog`; sin transición configurada, 422; con un rol fuera de la transición, 403 en `transition`.
- [X] T010 `B/app/Policies/WeightDistributionPolicy.php` (`view`, `manage`), registrada (R8):
  - `view`: la transportadora con `read`; la receptora con `read` solo en PLATFORM (`ConciliationPolicy::partiesClause`); el staff con `read`;
  - `manage`: la transportadora, organización activa, modo SUBGESTOR, `manage`, `actorMayConfirm` y estado DRAFT;
  - lo invisible, `denyAsNotFound`.

  Test `B/tests/Feature/WeightDistribution/WeightDistributionPolicyTest.php`, matriz por rol y por organización: la ajena no ve; la receptora EXTERNAL no ve; el staff ve y no gestiona; la automática no la gestiona nadie; una confirmada no se gestiona; una organización inactiva no gestiona.

**Checkpoint**: tablas, motor, permisos, matriz, policy y escenario listos; la spec 015 sin regresión.

---

## Phase 3: User Story 1 — Distribuir en pantalla (P1) 🎯 MVP

**Goal**: el Subgestor abre la matriz con la sugerencia, guarda borradores y confirma cuando cada grupo cuadra.

**Independent Test**: con el escenario S (dos grupos, tres generadores), la matriz trae la sugerencia sumando la base; un borrador descuadrado se guarda; confirmar descuadrado da 422 con la diferencia; cuadrado, queda CONFIRMED e inmutable.

### Tests (rojo primero)

- [X] T011 [P] [US1] `B/tests/Feature/WeightDistribution/WeightDistributionReadinessTest.php` (R3, R4, FR-001–FR-004, FR-006):
  - recepción CLOSED de S con todos los grupos con base → distribución SUBGESTOR en DRAFT con `draft_saved_at` NULL, bases SCALE congeladas y sugerencias que suman cada base;
  - grupo fuera de tolerancia sin AGREED → no crea nada; con AGREED → base AGREED con `conciliation_id`;
  - recepción sin cerrar → no crea nada;
  - idempotente: llamarla dos veces deja una sola distribución;
  - línea sin peso → sugerencia 0; grupo sin ningún peso → partes iguales;
  - evento `WEIGHT_DISTRIBUTION_CREATED` en `SecurityEventLogger`.
- [X] T012 [P] [US1] `B/tests/Feature/WeightDistribution/WeightDistributionSaveConfirmTest.php` (contracts §3–§4):
  - `PUT` con todas las celdas guarda el borrador aunque no cuadre, sube `version`, fija `draft_saved_at/by`, reparte celdas de varias líneas entre esas líneas al gramo;
  - 409 `DISTRIBUTION_CHANGED` con `expected_version` vieja (FR-012);
  - 422 `UNKNOWN_CELL`, `MISSING_CELL` y validación por celda (texto, negativo, más de 3 decimales);
  - `POST confirm` descuadrado → 422 `GROUPS_UNBALANCED` con la diferencia por grupo; cuadrado → CONFIRMED con `confirmed_at/by` y `WorkflowLog`;
  - grupo con base 0: todas sus celdas en 0 para confirmar;
  - después de confirmar, `PUT` y `confirm` → 422 `CONFIRMED_IMMUTABLE` (FR-010);
  - la recepción, los grupos, el MDE y la conciliación quedan byte a byte iguales (FR-021);
  - 404 idéntico para la ajena; 403 para el staff, la receptora y CONDUCTOR_AUXILIAR;
  - eventos `WEIGHT_DISTRIBUTION_DRAFT_SAVED` y `WEIGHT_DISTRIBUTION_CONFIRMED`.
- [X] T013 [P] [US1] `B/tests/Feature/WeightDistribution/WeightDistributionShowTest.php` (contracts §2): forma del detalle (groups, columns, rows, cells, permissions), celdas sin carga ausentes, `permissions.manage` según la policy, consultas acotadas.

### Implementación

- [X] T014 [US1] `B/app/Services/WeightDistribution/WeightDistributionReadiness.php` (R3, R4): `evaluate(UnloadReception, ?User $trigger)` en transacción con `lockForUpdate` de la recepción; modo por R3 (`activeBusinessRoleCodes()` contiene SUBGESTOR, transportadora ≠ receptora, alguna línea con generador ≠ transportadora); congela bases y crea líneas con la sugerencia; la violación del UNIQUE se trata como "ya existe". La rama AUTOMATIC queda como punto de extensión para T024.
- [X] T015 [US1] `B/app/Services/WeightDistribution/WeightDistributionService.php`: `saveDraft(WeightDistribution, User, int $expectedVersion, array $cells)` y `confirm(WeightDistribution, User, int $expectedVersion)`, con `lockForUpdate`, chequeo de versión, validación de suma en gramos y errores con `CodedUnprocessable` / `CodedConflict`.
- [X] T016 [US1] `B/app/Http/Requests/Admin/SaveWeightDistributionRequest.php`, `B/app/Http/Controllers/Api/Admin/WeightDistributionController.php` (`show`, `update`, `confirm`) y rutas en `B/routes/api.php`.
- [X] T017 [US1] `B/app/Http/Resources/WeightDistributionResource.php` (contracts §2), con eager load y `permissions`. La línea de tiempo queda en T037.
- [X] T018 [P] [US1] Cliente y tipos en `P/features/admin/weightDistributionTypes.ts` y `P/features/admin/weightDistributionApi.ts`: `getWeightDistribution`, `saveWeightDistributionDraft`, `confirmWeightDistribution`. Test `P/features/admin/weightDistributionApi.test.ts`.
- [X] T019 [US1] `W/features/admin/weight-distributions/DistributionMatrix.tsx`, con su test:
  - encabezado de dos niveles (tratamiento · gestor / residuo), filas generador / sede;
  - celdas bloqueadas en gris, entrada con coma usando `parseDecimalInput`;
  - por grupo: base, suma y diferencia en vivo, resaltando los descuadrados;
  - modo solo lectura.
- [X] T020 [US1] `W/features/admin/weight-distributions/WeightDistributionScreen.tsx` y `W/app/(dashboard)/admin/weight-distributions/[uuid]/page.tsx`, con su test:
  - "Guardar borrador" y "Confirmar distribución" (con diálogo de confirmación) según `permissions.manage`;
  - 422 `GROUPS_UNBALANCED` → resalta los grupos;
  - 409 `DISTRIBUTION_CHANGED` → aviso y recarga;
  - confirmada → solo lectura con quién y cuándo.

**Checkpoint**: US1 de punta a punta (escenarios 1–2 de `quickstart.md`, sin el correo).

---

## Phase 4: User Story 3 — Distribución automática y enganches (P1)

**Goal**: los descargues sin Subgestor quedan confirmados solos en cuanto tienen base, y la distribución se crea en el momento justo.

**Independent Test**: cerrar un descargue de un generador en autotransporte dentro de tolerancia → CONFIRMED, modo AUTOMATIC, sin intervención.

- [X] T021 [P] [US3] `B/tests/Feature/WeightDistribution/WeightDistributionAutomaticTest.php` (FR-016, R3):
  - generador en autotransporte, gestor que recoge y transportador sin rol SUBGESTOR → AUTOMATIC CONFIRMED en la misma transacción, `confirmed_by_user_id` NULL, `WorkflowLog` con `source='system'`;
  - líneas sin peso → 0; grupo sin ningún peso → partes iguales;
  - evento `WEIGHT_DISTRIBUTION_AUTO_CONFIRMED`; sin correo;
  - `PUT` y `confirm` sobre una automática → 403.
- [X] T022 [P] [US3] `B/tests/Feature/WeightDistribution/WeightDistributionHooksTest.php` (R4, FR-024, Clarification 20):
  - `UnloadReceptionService::completeStop()` despacha `PrepareWeightDistribution` después del commit (`Queue::fake()`), y al ejecutarlo se crea la distribución cuando todos los grupos tienen base;
  - `ConciliationService::accept()` y `registerSingleParty()` lo despachan al acordar; con otra conciliación aún pendiente, el job no crea nada;
  - **si Readiness lanza una excepción, el cierre y el acuerdo quedan hechos** (recepción CLOSED, conciliación AGREED) y no hay distribución; se registra `WEIGHT_DISTRIBUTION_PREPARE_FAILED`;
  - el job es idempotente y reintenta (3 intentos).
- [X] T022b [P] [US3] `B/tests/Feature/WeightDistribution/WeightDistributionRequestTest.php` (contracts §1b): "Solicitar distribución" crea la que falta (201; AUTOMATIC llega CONFIRMED); si ya existe, 200 con la existente; 422 `NOT_READY` sin cierre o con conciliación pendiente; 404 idéntico para la ajena; 403 para staff, receptora y CONDUCTOR_AUXILIAR; evento de auditoría.
- [X] T023 [P] [US3] `B/tests/Feature/WeightDistribution/BackfillWeightDistributionsTest.php` (R12): sin `--actor` falla; crea las faltantes de recepciones CLOSED; idempotente; no toca las existentes.
- [X] T024 [US3] Rama AUTOMATIC en `WeightDistributionReadiness` con `WeightDistributionWorkflowService::transitionAsSystem`.
- [X] T025 [US3] `B/app/Jobs/PrepareWeightDistribution.php` (`ShouldQueue`, `afterCommit`, `tries=3`, backoff, `failed()` registra `WEIGHT_DISTRIBUTION_PREPARE_FAILED`) y su despacho desde `B/app/Services/UnloadReceptionService.php` (`completeStop`) y `B/app/Services/ConciliationService.php` (`accept`, `registerSingleParty`). El despacho es lo único que se agrega a esas transacciones: la preparación nunca corre dentro de ellas.
- [X] T025b [US3] "Solicitar distribución": `WeightDistributionPolicy::request` (transportadora, organización activa, `weight_distributions.manage`), `WeightDistributionController::request` y la ruta `POST unload-receptions/{reception}/weight-distribution` (contracts §1b).
- [X] T026 [US3] `B/app/Console/Commands/BackfillWeightDistributions.php` (`weight-distributions:backfill --actor=`), por lotes.
- [X] T027 [US3] Web: en `WeightDistributionScreen`, etiqueta "Automática" y solo lectura. Se prueba en el test de T020.

**Checkpoint**: escenario 4 de `quickstart.md`; escenario 2 (esperando conciliación → por distribuir) en backend.

---

## Phase 5: User Story 2 — Plantilla de Excel (P1)

**Goal**: descargar la matriz como .xlsx, llenarla fuera de línea y cargarla con validación completa.

**Independent Test**: descargar y cargar sin cambios → borrador igual a la sugerencia; con un texto, un negativo y un valor en celda bloqueada → rechazo con los tres errores ubicados.

- [X] T028 [P] [US2] `B/tests/Unit/Spreadsheets/SafeXlsxReaderTest.php` (ampliar): con `cachedFormulaValues` se lee `getOldCalculatedValue()` y nunca se calcula; sin la opción, las fórmulas siguen rechazadas como en las specs 001/018.
- [X] T029 [P] [US2] `B/tests/Feature/WeightDistribution/WeightDistributionTemplateTest.php` (contracts §5, FR-013): hojas "Distribucion" y "_meta" oculta; encabezados; base por grupo; sugerencia o valores del borrador; celdas bloqueadas con relleno gris; `uuid`, `version` y `structure_hash` en `_meta`; nombre del archivo; 403 sin `manage`; 422 si está confirmada; 404 para la ajena.
- [X] T030 [P] [US2] `B/tests/Feature/WeightDistribution/WeightDistributionImportTest.php` (contracts §6, FR-014, FR-015):
  - plantilla sin cambios → ACCEPTED y borrador igual; con cambios → borrador reemplazado entero; descuadrada → aceptada como borrador;
  - todos los errores en una sola respuesta, con fila, columna, encabezado y código: `NOT_NUMERIC`, `NEGATIVE`, `TOO_MANY_DECIMALS`, `EMPTY_REQUIRED`, `LOCKED_CELL_FILLED`, `STRUCTURE_CHANGED`, `FORMULA_WITHOUT_VALUE`; el borrador no cambia;
  - fórmula con valor guardado → se toma el valor;
  - `TEMPLATE_OTHER_DISTRIBUTION`, `TEMPLATE_OUTDATED` (huella distinta) y aceptada con `version` distinta pero misma huella;
  - `INVALID_FILE`: no xlsx, más de 2 MB, zip bomb, más de 500 filas o 300 columnas;
  - `CONFIRMED_IMMUTABLE`;
  - registro en `weight_distribution_imports` (sha256, resultado, hasta 200 errores) y eventos `WEIGHT_DISTRIBUTION_IMPORT_ACCEPTED/REJECTED`; el archivo no se guarda.
- [X] T031 [US2] Opción `cachedFormulaValues` en `B/app/Services/Spreadsheets/SafeXlsxReader.php`.
- [X] T032 [US2] `B/app/Services/WeightDistribution/WeightDistributionTemplate.php` (R7), reutilizando `TemplateHeaderWriter` donde aplique.
- [X] T033 [US2] `B/app/Services/WeightDistribution/WeightDistributionImporter.php` (R7), que valida entero y aplica por `WeightDistributionService::saveDraft` (sin `expected_version`, reemplazo completo), más `B/app/Http/Requests/Admin/ImportWeightDistributionRequest.php`, `WeightDistributionController::template` / `import` y sus rutas.
- [X] T034 [P] [US2] Cliente: `downloadWeightDistributionTemplate` e `importWeightDistribution` (multipart) en `P/features/admin/weightDistributionApi.ts`, ampliando su test.
- [X] T035 [US2] `W/features/admin/weight-distributions/TemplateImportPanel.tsx`, con su test: descargar plantilla, cargar archivo, lista de errores con fila, columna y motivo, y aviso de que debe descargar una plantilla nueva ante `TEMPLATE_OUTDATED` / `TEMPLATE_OTHER_DISTRIBUTION`. Integrarlo en `WeightDistributionScreen`.

**Checkpoint**: escenario 3 de `quickstart.md`.

---

## Phase 6: User Story 4 — Bandeja, aviso, línea de tiempo e integración (P2)

**Goal**: bandeja con pestañas, correo al Subgestor, línea de tiempo y estado de la distribución en las pantallas de la 015 y la 019.

**Independent Test**: con un descargue en cada situación, cada uno aparece en su pestaña; la ajena no ve ninguno; al quedar "Por distribuir" llega un correo a quien tiene `weight_distributions.manage`.

- [X] T036 [P] [US4] `B/tests/Feature/WeightDistribution/WeightDistributionInboxTest.php` (contracts §1, R10): pestañas `pending`, `draft`, `confirmed` y `awaiting_conciliation` con `meta.counts`; en `pending`, los descargues con base y sin distribución aparecen con `uuid` null y `needs_preparation: true` (FR-024); otra pestaña, 422; la receptora PLATFORM ve solo `draft` y `confirmed` sin `can_manage`; el staff ve todo; la ajena no ve nada; paginación hasta 50; consultas acotadas.
- [X] T037 [P] [US4] Ampliar `WeightDistributionShowTest` con la línea de tiempo (CREATED, DRAFT_SAVED, IMPORT_ACCEPTED, IMPORT_REJECTED, CONFIRMED, AUTO_CONFIRMED), armada con `workflow_logs`, `weight_distribution_imports` y los eventos de guardado (FR-019).
- [X] T038 [P] [US4] `B/tests/Feature/WeightDistribution/WeightDistributionPendingNotificationTest.php` (R9, FR-020b), con `Event::fake()` y `Notification::fake()`: el evento se despacha después del commit solo en modo SUBGESTOR; el listener envía `WeightDistributionPendingNotification` a los usuarios con `weight_distributions.manage` de la transportadora; no a generadores ni a la receptora; el contenido escapa Markdown; un fallo del correo no revierte.
- [X] T039 [P] [US4] `B/tests/Feature/WeightDistribution/WeightDistributionBadgeTest.php` (contracts §7): `UnloadReceptionResource` y `ConciliationResource` incluyen `weight_distribution` (AWAITING_CONCILIATION, NOT_PREPARED, PENDING, DRAFT o CONFIRMED, `mode` y `can_request`); sin `weight_distributions.read`, solo `status`; sin N+1.
- [X] T040 [US4] `B/app/Services/WeightDistribution/WeightDistributionInboxQuery.php`, `B/app/Http/Resources/WeightDistributionRowResource.php` y `WeightDistributionController::index`.
- [X] T041 [US4] `B/app/Events/WeightDistributionPending.php`, `B/app/Listeners/NotifyWeightDistributionPending.php` y `B/app/Notifications/WeightDistributionPendingNotification.php` (`ShouldQueue`, `afterCommit`, `EscapesMarkdown`, `MailBlock`). Despacho desde Readiness.
- [X] T042 [US4] Línea de tiempo en `WeightDistributionResource`, y el campo `weight_distribution` en `UnloadReceptionResource` y `ConciliationResource`, con eager load.
- [X] T043 [P] [US4] Cliente: `listWeightDistributions` y `requestWeightDistribution` en `P/features/admin/weightDistributionApi.ts` y el tipo `weight_distribution` en los tipos de recepción y conciliación, ampliando sus tests.
- [X] T044 [US4] Web, bandeja: `W/features/admin/weight-distributions/WeightDistributionsInboxScreen.tsx` y `W/app/(dashboard)/admin/weight-distributions/page.tsx`, con su test (pestañas en la URL `?tab=` con conteos, estado vacío, filas de "Esperando conciliación" sin enlace a la matriz, y en las filas con `needs_preparation` un botón "Solicitar distribución" que abre la matriz al terminar). Ítem "Distribución de pesos" en el grupo Certificados de `W/config/sidebar-nav.tsx` con permiso `weight_distributions.read`, y su test.
- [X] T045 [US4] Web, integración:
  - línea de tiempo en `WeightDistributionScreen`, ampliando el test de T020;
  - `W/features/admin/unload-receptions/WeightDistributionBadge.tsx` (Esperando conciliación, Sin preparar, Por distribuir, Borrador, Confirmada, Automática; enlace solo con `uuid`; con `can_request`, el botón "Solicitar distribución"), con su test;
  - usarlo en `UnloadReceptionDetailScreen.tsx` y en `W/features/admin/conciliations/ConciliationDetailScreen.tsx`, ajustando sus tests.

**Checkpoint**: escenarios 1 (con correo) y 5 de `quickstart.md`.

---

## Phase 6b: User Story 5 — Anulación y endurecimiento (P2, tras T047)

**Goal**: anular una confirmada con motivo y re-preparar con el modo vigente (Clarification 21, FR-025); aplicar H1, H3 y FR-026 de la revisión de seguridad.

**Independent Test**: confirmar, anular con motivo → "Anulada" con quién/cuándo/por qué, nueva distribución del mismo descargue, la anulada enlaza a la nueva.

- [X] T052 [P] [US5] `B/tests/Feature/WeightDistribution/WeightDistributionAnnulmentSchemaTest.php`: migración `2026_11_24_000001` (estado ANNULLED, columnas, CHECK, UNIQUE parcial, triggers que solo permiten la transición de anulación y luego `replaced_by_distribution_id`); una anulada no cambia más; las líneas siguen congeladas; dos vigentes por descargue imposibles; rollback.
- [X] T053 [P] [US5] `B/tests/Feature/WeightDistribution/WeightDistributionAnnulTest.php` (contracts §4b): 200 con `ANNULLED` y `WorkflowLog`; motivo obligatorio (1–2000); 422 `NOT_CONFIRMED` y `ALREADY_ANNULLED`; 409 `DISTRIBUTION_CHANGED`; 403 staff, receptora, sin `annul`; 404 ajena; se despacha `PrepareWeightDistribution` y se crea la nueva con el modo vigente (SUBGESTOR → DRAFT; AUTOMATIC → CONFIRMED; si el rol SUBGESTOR se activó después, la nueva es SUBGESTOR); `replaced_by_distribution_id` fijado; detalle de la anulada y de la nueva (`annulled_predecessors`, timeline `ANNULLED`, `permissions.annul`); la bandeja no muestra la anulada; el resumen §7 describe la vigente; auditoría `WEIGHT_DISTRIBUTION_ANNULLED` sin el motivo; las cantidades de la anulada no cambian.
- [X] T054 [P] Tests de endurecimiento: H1 (429 en la carga 11 por minuto de import, plantilla, solicitar y anular, sin fila en `weight_distribution_imports`), H3 (`transitionAsSystem` con una SUBGESTOR lanza y no escribe `WorkflowLog`), FR-026 (un no-parte que ve la recepción recibe `weight_distribution: null`).
- [X] T055 [US5] Backend: migración, seeders (estado, transición, permiso `weight_distributions.annul` + `RbacSeederTest`), `WeightDistributionService::annul`, `WeightDistributionPolicy::annul`, request, `WeightDistributionController::annul` y ruta, Readiness con la vigente (ignora anuladas y enlaza `replaced_by`), resource §2/§4b, inbox y summary sobre la vigente; H1, H3 y FR-026.
- [X] T056 [P] [US5] Web: `annulWeightDistribution` en el cliente; botón "Anular distribución" en `WeightDistributionScreen` con `permissions.annul`, diálogo con motivo obligatorio y aviso de que se preparará una nueva; vista de anulada (banner "Anulada", motivo, quién y cuándo, enlace a la nueva o "preparándose"); en la nueva, aviso de las anuladas anteriores con enlace; evento `ANNULLED` en la línea de tiempo; 429 con mensaje. Tests.
- [X] T057 Linear: issues de deuda H4–H10 y H12 de T047 (H6 enlazado a la 019) → ECO-433 a ECO-440.

- [X] T058 Correcciones de la revisión de seguridad de la anulación (A1, A2, A3, A4, A7) y Pint de la 020:
  - A1: la rama de borrador del trigger rechaza `annulled_at`, `replaced_by_distribution_id` y el estado ANNULLED;
  - A2: `transitionAsSystem` solo DRAFT → CONFIRMED;
  - A3: tests de la matriz de actores de la anulación (organización inactiva, receptora EXTERNAL, rol fuera de la transición, generador en autotransporte) y de FR-026 en la vista de planta y en la conciliación;
  - A4: limitador de anulación también por organización (30/min);
  - A7: `annulled_predecessors` filtra por la misma transportadora y receptora;
  - Pint en los 4 archivos de la 020 marcados por T046 y en las líneas tocadas de `AppServiceProvider` y `UnloadReceptionService`.
  Deuda: A5 → ECO-441, A6 → ECO-442, A8 → ECO-435, A9 → ECO-443.

## Phase 7: Polish & cierre

- [X] T046 Pint, `npx tsc --noEmit -p .`, Vitest de `W/features/admin/` y `composer test` completo en verde (con `next dev` apagado). Anotar los resultados al final de este archivo.
- [X] T047 Revisión de seguridad con `especialista-seguridad`: aislamiento multi-tenant, 404 idéntico, policy frente al motor y a `transitionAsSystem`, staff y receptora EXTERNAL, plantilla subida (tamaño, zip bomb, fórmulas, inyección de fórmulas en la descarga con nombres de organizaciones), concurrencia, datos personales en la auditoría y en el correo. Aplicar los hallazgos con su test; lo que se difiera va a Linear.
- [X] T048 `/code-review` sobre el diff y aplicar las correcciones.
- [X] T049 Prueba en navegador de los escenarios 1–5 de `quickstart.md`, incluida la plantilla abierta en Excel/LibreOffice. Verificar que los Select cargan sus opciones y que la consola no muestra errores.
- [X] T050 Documentación:
  - actualizar `esquema-bd` (las 5 tablas y el desvío de `conciliation_items`, R1) y, con permiso, su copia en OneDrive;
  - con permiso, Notion "Catálogos y Estados": 3 estados en el motor (Borrador, Confirmada, Anulada);
  - memoria del proyecto;
  - pasos de despliegue: migraciones, `PermissionSeeder`, `RolePermissionSeeder`, `WeightDistributionStatusSeeder`, `WeightDistributionWorkflowSeeder`, `weight-distributions:backfill --actor=` y reinicio de la cola.
- [X] T051 Commit solo cuando el usuario lo pida: `feat(distribucion): distribución de pesos de descargue entre generadores (spec 020, CU-073.8)`, sin `.specify/feature.json`.

---

## Dependencies & Execution Order

- **Setup (T001)**, luego **Foundational (T002–T010)**:
  - T002 primero;
  - T003, T004, T006 y T007 en paralelo después de T002;
  - T005 después de T002;
  - T008 después de T005 y T006;
  - T009 después de T003 y T005;
  - T010 después de T004, T005 y T009.
- **US1 (T011–T020)** depende de Foundational. Tests T011–T013 en paralelo, luego T014 → T015 → T016 → T017. T018 en paralelo con el backend; T019–T020 después de T018.
- **US3 (T021–T027)** depende de T014 y T015. Va antes que US2 porque los enganches hacen que las distribuciones existan sin intervención.
- **US2 (T028–T035)** depende de T015 y T017. T028 y T031 se pueden adelantar en paralelo con US1.
- **US4 (T036–T045)** depende de T014 y T017. El backend de US4 puede avanzar en paralelo con el frontend de US2.
- **Cierre (T046–T051)** al final, en orden.

### Parallel Example: User Story 1

```text
T011 ReadinessTest  |  T012 SaveConfirmTest  |  T013 ShowTest
→ T014 Readiness → T015 servicio → T016 controlador → T017 resource
   en paralelo: T018 cliente TS → T019 matriz → T020 pantalla
```

### Parallel Example: User Story 2

```text
T028 SafeXlsxReaderTest | T029 TemplateTest | T030 ImportTest
→ T031 reader → T032 plantilla → T033 importador + endpoints
   en paralelo: T034 cliente → T035 panel
```

## Implementation Strategy

1. **MVP = US1 + US3**: Foundational, US1 y luego US3. Con eso todo descargue cerrado tiene distribución (manual o automática). Validar los escenarios 1, 2 y 4 de `quickstart.md`.
2. **Incremento**: US2 (plantilla), después US4 (bandeja, correo, línea de tiempo y badges).
3. **Cierre**: seguridad → `/code-review` → navegador → documentación → commit cuando el usuario lo pida.

Agentes: el backend va con `backend-laravel` y el frontend con `frontend-web`. La verificación de suites la hace `qa-test-runner`.

---

## Línea base y resultados

**T001 (2026-11-23, backend y web)**, sin procesos `artisan test` huérfanos:
- backend `docker compose exec -T laravel.test php artisan test --compact --filter='UnloadReception|Conciliation|SafeXlsxReader|Workflow|RbacSeeder|BulkImport'` → 883 passed (6804 assertions), 1077 s;
- Vitest `features/admin/unload-receptions/`, `features/admin/conciliations/` y `config/sidebar-nav.test.tsx` → 10 archivos, 113 passed.

**Foundational (T002–T010, backend)**. Todos los tests nuevos se vieron en rojo primero (82 fallidos sin migraciones, servicios, modelos ni permisos) y luego en verde:
- `WeightDistribution/WeightDistributionSchemaTest` (11), `WeightDistributionStatusSeederTest` (2), `WeightDistributionWorkflowSeederTest` (7, incluye el 422 al clonar), `Spec020PermissionsSeedTest` (8);
- `WeightDistribution/WeightDistributionModelTest` (8), `WeightDistributionScenarioTest` (3), `WeightDistributionMatrixTest` (10), `WeightDistributionWorkflowServiceTest` (7), `WeightDistributionPolicyTest` (11);
- `Unit/WeightDistribution/LargestRemainderTest` (9);
- `RbacSeederTest` actualizado: 140 → 142 permisos, ADMINISTRADOR 139 → 141, LOGÍSTICA 31 → 33 (37 filas), OPERACIONES 33 → 35 (37 filas), y las listas exactas por rol; 16 passed.
- Los 76 nuevos más `RbacSeederTest`: 92 passed (399 assertions), 91 s.
- T006: `UnloadReceptionService::splitDeclared` usa `LargestRemainder`; `--filter=UnloadReception` sin cambios en los tests → 119 passed (2353 assertions), 585 s.
- Migraciones: `migrate`, `migrate:rollback --step=5` y `migrate` otra vez sobre la base de desarrollo, sin errores. Los seeders nuevos no se corrieron sobre la base de desarrollo.
- Regresión `--filter='Workflow|Rbac|Permission|Spec01|Spec020|Role|Sidebar|WeightDistribution|LargestRemainder|DatabaseSeeder'`: 692 passed (2843 assertions), 483 s.
- Pint `--dirty`: sin cambios pendientes.
- Ajuste del 2026-11-23 (coordinador): `weight_distribution_lines.quantity_kg` es NULL-able (celda vacía del borrador, FR-008), con CHECK `quantity_kg IS NULL OR quantity_kg >= 0`.

**US1 y US3 backend (T011–T017, T021–T026 con T022b y T025b, 2026-11-24)**. Tests escritos primero y vistos en rojo (30 de US1 por clases inexistentes; 27 de US3 por job, comando, endpoint y rama AUTOMATIC faltantes), luego en verde:
- `WeightDistributionReadinessTest` (9), `WeightDistributionSaveConfirmTest` (16, con dataset de 4 valores inválidos), `WeightDistributionShowTest` (5), `WeightDistributionAutomaticTest` (7, dataset de 3 recepciones), `WeightDistributionHooksTest` (10), `WeightDistributionRequestTest` (8), `BackfillWeightDistributionsTest` (3).
- `--filter='WeightDistribution|LargestRemainder'`: 134 passed (751 assertions), 226 s.
- Regresión `--filter='WeightDistribution|LargestRemainder|UnloadReception|Conciliation'`: 439 passed (4379 assertions), 1072 s.
- Regresión adicional (el job corre síncrono en tests tras cada cierre): `--filter='ManifestUnload|AdditionalWaste|HomeSummary|Spec015'`: 231 passed (2226 assertions), 524 s.
- Pint `--dirty`: pasa. Cola reiniciada (`docker restart backend-laravel.queue-1`) tras crear `PrepareWeightDistribution`.
- Desvíos/decisiones técnicas a confirmar: evento nuevo `WEIGHT_DISTRIBUTION_REQUESTED` (no está en R11); el despacho va por `PrepareWeightDistribution::dispatchAfterCommit()` (`DB::afterCommit` + `report()` si falla al encolar); `GROUPS_UNBALANCED` incluye `empty_count`; el detalle no expone `empty_count` por grupo.

**US2 y US4 backend (T028–T033, T036–T042, 2026-11-24)**. Tests escritos primero y vistos en rojo (3 del lector por la opción y `dimensions()` inexistentes; 8 de la plantilla y 19 del import sin clase ni rutas; 10 de bandeja y línea de tiempo; 10 de aviso y badges), luego en verde:
- `Unit/Spreadsheets/SafeXlsxReaderTest` (+4: `cachedFormulaValues` con y sin valor guardado, sin la opción igual que antes, `dimensions()`), 17 en total;
- `WeightDistributionTemplateTest` (8), `WeightDistributionImportTest` (19, con datasets de 4 cambios de estructura y 5 archivos inválidos), `WeightDistributionInboxTest` (7), `WeightDistributionShowTest` (+2 de línea de tiempo, 7), `WeightDistributionPendingNotificationTest` (4), `WeightDistributionBadgeTest` (7).
- Regresión `--parallel --filter='WeightDistribution|LargestRemainder|SafeXlsxReader|BulkImport|UnloadReception|Conciliation'`: 840 passed, 1 failed (7119 assertions), 241 s. El fallo es una colisión aleatoria de faker (`countries_name_unique` = "Colombia") en `GeneratorBulkImportTemplateTest`, que no se tocó; corrido solo, 7 passed.
- Pint `--dirty`: pasa. Cola reiniciada tras crear el evento, el listener y la notificación.
- Decisiones técnicas a confirmar: ver el resumen de entrega (fila oculta de llaves de columna en la plantilla, respuesta de errores tope 200, registros REJECTED también para `INVALID_FILE`/`TEMPLATE_*`, `DRAFT_SAVED` desde `security_logs` con `source`, `total_base_kg` null sin distribución).

**T047: revisión de seguridad (2026-11-24)**. Sin hallazgos críticos ni altos. Decisiones del usuario:
- H1 (limitadores propios) y H3 (`transitionAsSystem` solo AUTOMATIC): se corrigen antes de cerrar (T054–T055).
- H2: la receptora PLATFORM sigue viendo los nombres completos en la línea de tiempo (Clarification 23).
- H11: el estado de la distribución solo va a las partes y al staff (Clarification 22, FR-026).
- Sin vía de corrección de una confirmada → se agrega la anulación (Clarification 21, US5, FR-025).
- H4–H10 y H12: deuda en Linear (T057).

**US5 y endurecimiento backend (T052–T055, 2026-11-24)**. Tests escritos primero y vistos en rojo (53 fallidos: migración, estado, transición, permiso, endpoint, limitadores, H3 y FR-026 inexistentes), luego en verde:
- nuevos: `WeightDistributionAnnulmentSchemaTest` (8, incluido el rollback `down()`/`up()` dentro de la transacción del test), `WeightDistributionAnnulTest` (18, con dataset de 4 validaciones), `WeightDistributionHardeningTest` (8: H1 import por usuario y por organización, plantilla, solicitar, anular; H3; FR-026 ×2);
- ajustados: `WeightDistributionStatusSeederTest` (3 estados, CONFIRMED no final), `WeightDistributionWorkflowSeederTest` (2 transiciones, 6 roles), `Spec020PermissionsSeedTest` (`.annul` prioridad 3), `WeightDistributionSchemaTest` (nombres de los UNIQUE nuevos), `WeightDistributionWorkflowServiceTest` (el camino de `transitionAsSystem` sin transición usa una AUTOMATIC, por H3), `WeightDistributionShowTest` (`permissions` con `annul`), `RbacSeederTest` (143 permisos; ADMINISTRADOR 142; LOGÍSTICA 34 activos / 38 filas; OPERACIONES 36 / 38).
- Regresión `--parallel --filter='WeightDistribution|LargestRemainder|RbacSeeder|UnloadReception|Conciliation|Workflow'`: 748 passed (5840 assertions), 163 s. Adicional `--parallel --filter='Permission|Role|Spec01|DatabaseSeeder|HomeSummary|ManifestUnload|AdditionalWaste|Sidebar'`: 589 passed (3729 assertions), 104 s. Sin procesos `artisan test` huérfanos.
- Base de desarrollo: `migrate`, `migrate:rollback --step=1` y `migrate` de `2026_11_24_000001` sin errores; corridos por primera vez allí `PermissionSeeder`, `RolePermissionSeeder`, `WeightDistributionStatusSeeder` y `WeightDistributionWorkflowSeeder` (3 estados, 2 transiciones, 3 permisos en LOGÍSTICA). Pint `--dirty` pasa. Cola reiniciada.
- Decisiones técnicas a confirmar: `annulled_predecessors` = anuladas del mismo descargue creadas antes que la consultada, la más antigua primero; el `down()` falla a propósito si ya hay anuladas; el trigger (b) exige que `replaced_by_distribution_id` sea del mismo descargue; `WEIGHT_DISTRIBUTION_CREATED` lleva `replaces_distribution_id`; `assertNotCertified()` en `WeightDistributionService` es el punto vacío para el `CERTIFIED` de la spec de certificados.


**T046 (2026-11-24, QA)**: `composer test` 5220 passed (32237 assertions); `tsc` 0 errores; Vitest 3056/3059 (3 timeouts intermitentes en archivos ajenos, pasan aislados 47/47); Pint marca 4 archivos de la 020 (se corrigen en T058).

**T058 (2026-11-24, backend)**: TDD; 5 tests en rojo antes de implementar (A1, A2 ×2, A4, A7); los 6 de A3 pasaron a la primera (no revelaron bugs).
- A1: la rama de borrador del trigger `weight_distributions_immutable()` rechaza `annulled_at`, `replaced_by_distribution_id` o estado ANNULLED ("un borrador no se anula ni se enlaza"), aunque el mismo UPDATE fije `confirmed_at`. Migración `2026_11_24_000001` editada en sitio; base de desarrollo sin anuladas (0 filas), `migrate:rollback --step=1` + `migrate` sin errores.
- A2: `transitionAsSystem` exige origen DRAFT y destino CONFIRMED (`LogicException` antes de escribir).
- A3: `WeightDistributionAnnulTest` +4 (organización inactiva 403, receptora EXTERNAL 404 idéntico, rol fuera de la transición 403, generador en autotransporte 200 con nueva AUTOMATIC CONFIRMED); `WeightDistributionHardeningTest` +2 de FR-026 (`presentForPlant` no-parte y EXTERNAL; `ConciliationResource` no-parte).
- A4: `weight-distribution-annul` = 10/min por usuario + 30/min por organización (la clave por usuario pasa a `user:<id>`).
- A7: `annulled_predecessors` filtra por `carrier_organization_id` y `receiving_organization_id` de la consultada.
- Pint sobre los 82 PHP nuevos/modificados del backend: corrigió 7 (los 4 de T046, `WeightDistributionAnnulTest`, `AppServiceProvider` —una comilla en una línea previa a la 020— y `UnloadReceptionService` —import de `ManifestUnload`, línea previa a la 020—); `pint --test` sobre los 82 pasa.
- Regresión `--parallel --filter='WeightDistribution|LargestRemainder|SafeXlsxReader|RbacSeeder|UnloadReception|Conciliation|Workflow'`: 776 passed (5954 assertions), sin huérfanos.

**T048 (code review)**: TDD, 9 tests nuevos en rojo antes de implementar (1 seguía en verde como guarda). (1) FR-014: el importador lee el área completa hasta los topes de `dimensions()` (507 filas × 303 columnas) y reporta `STRUCTURE_CHANGED` por cualquier celda con valor a la derecha de la matriz (en cualquier fila: encabezados, datos y pie) o debajo del pie; las celdas vacías o solo con formato no cuentan (4 casos de dataset + 1 de "solo formato → aceptada"). (2) FR-007: `SafeXlsxReader::numberToDecimal()` normaliza el float crudo a 15 cifras significativas sin notación científica (`cellToString()` de las specs 001/018 no cambia); el importador rechaza con `NOT_NUMERIC` "El valor es demasiado grande." los no finitos o de más de 12 dígitos enteros (2 tests de importación + 1 unitario: `123456789.123` y `123456789012.345` exactos, `=0.1+0.2` → `0.300`, `1e15` y `1234567890123` → demasiado grande, `12.3456` → `TOO_MANY_DECIMALS`). (3) Borrado `WeightDistribution::inboxTab()` y su test del modelo (la cobertura equivalente de `WeightDistributionSummary::statusOf()` ya está en `WeightDistributionBadgeTest`, PENDING → DRAFT → CONFIRMED). (4) `weight-distributions:backfill` cuenta aparte "Ya existentes" (`created=false` con distribución) (+1 test). Regresión `--parallel --filter='WeightDistribution|SafeXlsxReader|BulkImport'`: 590 passed (3913 assertions); Pint sobre los 8 archivos tocados; sin huérfanos.

**T049 (2026-11-24, navegador)**: los 6 escenarios pasan (US1–US5 y anulación), consola sin errores, sin scroll horizontal a 390 px. Bug corregido: el nombre de la plantilla salía con el uuid porque CORS no exponía `Content-Disposition` (`backend/config/cors.php`). Observaciones de UX no bloqueantes: el badge muestra "Sin preparar" hasta recargar justo después de acordar; la columna Acciones de la bandeja queda fuera de vista a 1440 px; la matriz no indica si la base es acordada o de báscula. Fuera de alcance (spec 015): `/admin/unload-receptions/{uuid}` da 500 (ECO-432), el staff recibe 403 en esa pantalla y el encabezado sigue en "Pendiente de conciliación" tras acordar.
