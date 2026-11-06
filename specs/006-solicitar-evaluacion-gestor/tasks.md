# Tasks: Solicitar la evaluación a un Gestor o Subgestor sin escoger tratamiento

**Input**: Design documents from `/specs/006-solicitar-evaluacion-gestor/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: OBLIGATORIOS (constitución, principio IV). En cada historia, el test se escribe primero y se ve fallar. Backend con tests filtrados, sin suites completas en paralelo con el servidor (memoria limitada).

**Organization**: por historia de usuario (spec.md US1–US7).

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Agregar `waste_evaluation_requests` (DDL de data-model.md) y actualizar la definición real de `waste_treatment_approvals` (`technical_status_id`/`commercial_status_id`, `forwarded_by_organization_id`, `delegated_by_organization_id`, `detailed_notes`, `requires_*`) en `.claude/skills/esquema-bd/SKILL.md` (research R9).

---

## Phase 2: Foundational (Blocking Prerequisites)

**⚠️ CRITICAL**: ninguna historia empieza antes de terminar esta fase.

- [X] T002 Tests que fallan en `backend/tests/Feature/Admin/WasteEvaluationRequestTest.php`: la tabla existe con UNIQUE parcial `(waste_id, recipient_organization_id)` para PENDING/FORWARDED (una segunda solicitud activa al mismo destinatario falla en la base; una declinada no bloquea); relaciones del modelo (`waste`, `recipient`, `requester`, `parent`, `children`, `treatmentApproval`).
- [X] T003 Migración `backend/database/migrations/2026_11_06_000001_create_waste_evaluation_requests_table.php`, modelo `backend/app/Models/WasteEvaluationRequest.php` (constantes de estado y papel) y factory. T002 en verde.
- [X] T004 Tests que fallan del servicio `WasteEvaluationStatusService` en `backend/tests/Feature/Admin/WasteEvaluationRequestTest.php` (regla de R4):
  - una solicitud PENDING cuenta como trabajo activo;
  - declinar o rechazar técnicamente con otra evaluación pendiente deja el residuo en REV;
  - sin trabajo activo ni tratamiento viable, pasa a DEC;
  - con una evaluación técnica aprobada se mantiene;
  - no toca APR ni SUS.
  Incluir un test de regresión de `rejectTechnical` con dos evaluaciones PENDING, que hoy pasa a DEC por error.
- [X] T005 Implementar en `backend/app/Services/WasteEvaluationStatusService.php` el cálculo de trabajo activo y la regla de regreso a DEC. Aplicarla en `WasteTreatmentApprovalController::rejectTechnical` (l.339-386). Ajustar los tests existentes de `rejectTechnical` en `tests/Feature/Admin/WasteTreatmentApprovalControllerTest.php` que esperaban el comportamiento viejo. T004 en verde.
- [X] T006 Extraer `backend/app/Services/TreatmentApprovalCreator.php` desde `WasteTreatmentApprovalController::storeForWaste` (l.648-704): validaciones de capacidad, operativo y duplicado, creación, auditoría `WASTE_TREATMENT_APPROVAL_CREATED` y sincronización a REV. Parámetro opcional `forwardedByOrganizationId`. Refactor sin cambio de comportamiento: los tests existentes de `storeForWaste` siguen en verde.
- [X] T007 Helper `CommercialCounterpartyService::visibleEvaluatorFor(WasteTreatmentApproval, User $viewer)` en `backend/app/Services/CommercialCounterpartyService.php`, con tests: devuelve la contraparte (intermediario) si el viewer es del lado del Generador, y el Gestor real en cualquier otro caso.

**Checkpoint**: modelo, regla de estado, creador de evaluaciones y helper de ocultación listos.

---

## Phase 3: User Story 1 - El Generador solicita a una contraparte (Priority: P1) 🎯 MVP

**Independent Test**: quickstart 1-2.

- [X] T008 [US1] Tests que fallan para `GET /wastes/{waste}/evaluation-counterparties` y `POST /wastes/{waste}/evaluation-requests` (contracts/api.md):
  - lista Gestores y Subgestores activos con papel y NIT, sin tratamientos;
  - excluye relaciones inactivas y Gestores alcanzables solo vía Subgestor;
  - una organización que es Gestor y Subgestor aparece una vez, como Gestor;
  - 422 con `branch_treatment_id`, con destinatario sin relación, con duplicado activo y con residuo fuera de DEC/REV;
  - permite paralelo a otro destinatario;
  - el residuo pasa a REV;
  - 403 para quien no es dueño ni EcoLink.
- [X] T009 [US1] `backend/app/Policies/WasteEvaluationRequestPolicy.php` y `backend/app/Http/Controllers/Api/Admin/WasteEvaluationRequestController.php` (`counterparties`, `store`), con rutas en `backend/routes/api.php` y auditoría `WASTE_EVALUATION_REQUESTED`. T008 en verde.
- [X] T010 [US1] Retirar los modos `owner` y `forward` de `storeForWaste` (solo queda `offer`); el dueño y el Subgestor reciben 403. `treatment_approval_mode` pasa a `request`/`offer`/`null` en `WasteController::show`. Tests y ajustes de los existentes que usaban esos modos.
- [X] T011 [P] [US1] Tests que fallan en `frontend/apps/next/features/admin/waste/WasteDetailScreen.test.tsx`:
  - con `request`, el modal lista contrapartes con razón social, NIT y papel, sin tratamientos;
  - enviar llama a `createEvaluationRequest(wasteId, recipientId)`;
  - una contraparte con `has_active_request` aparece deshabilitada;
  - estado vacío "sin Gestores ni Subgestores vinculados".
- [X] T012 [US1] Cliente en `frontend/packages/app/features/admin/api.ts` y `types.ts` (`fetchEvaluationCounterparties`, `createEvaluationRequest`, tipos `EvaluationCounterparty` y `WasteEvaluationRequest`). Rehacer `TreatmentApprovalRequestDialog` en `WasteDetailScreen.tsx` para el modo `request`, conservando el modo `offer`. T011 en verde.

---

## Phase 4: User Story 2 - El Gestor asigna el tratamiento (Priority: P1)

**Independent Test**: quickstart 3.

- [X] T013 [US2] Tests que fallan para `GET /evaluation-requests?scope=received`, `GET /evaluation-requests/{id}` y `POST /evaluation-requests/{id}/assign-treatment`:
  - el Gestor destinatario la ve y otro Gestor recibe 403 (FR-006);
  - el detalle trae los datos técnicos del residuo y oculta al Generador cuando hay intermediario;
  - asignar con un tratamiento propio activo crea la evaluación (técnico PENDING) y deja la solicitud ASSIGNED;
  - 422 con tratamiento ajeno, inactivo o incompatible;
  - 403 sin `treatment_approvals.evaluate`;
  - la evaluación creada sigue el flujo existente: `approveTechnical` lleva a CLS;
  - el Gestor destinatario puede pedir corrección (`WastePolicy::reject`) con la solicitud pendiente y el residuo en REV.
- [X] T014 [US2] Implementar `index`, `show` y `assignTreatment` en `WasteEvaluationRequestController` (usa `TreatmentApprovalCreator`). Ampliar `WastePolicy::reject` en REV al destinatario de una solicitud pendiente. Auditoría `WASTE_EVALUATION_ASSIGNED`. T013 en verde.
- [X] T015 [P] [US2] Tests que fallan en `frontend/apps/next/features/admin/waste/EvaluationRequestsPanel.test.tsx` y `EvaluationRequestDetailScreen.test.tsx`:
  - listado de recibidas con "pendiente de asignar tratamiento";
  - el detalle muestra el residuo;
  - el Gestor elige un tratamiento propio (Select con opciones reales) y asigna;
  - 422 visible.
- [X] T016 [US2] Implementar `EvaluationRequestsPanel.tsx` (sección en la pantalla de evaluaciones de tratamiento), `EvaluationRequestDetailScreen.tsx` y la ruta `frontend/apps/next/app/(dashboard)/admin/evaluation-requests/[id]/page.tsx`, más el cliente (`fetchEvaluationRequests`, `fetchEvaluationRequest`, `assignEvaluationRequestTreatment`). La pestaña Tratamientos del residuo muestra también las solicitudes pendientes. T015 en verde.

---

## Phase 5: User Story 3 - El Subgestor reenvía o usa la delegada (Priority: P1)

**Independent Test**: quickstart 4-6.

- [X] T017 [US3] Tests que fallan para `POST /evaluation-requests/{id}/forward` y la delegada enlazada:
  - S con `treatment_approvals.create` reenvía a un G vinculado que opera en EcoLink: la raíz pasa a FORWARDED y se crea una hija PENDING para G;
  - 422 con G sin vínculo activo con S y con G externo (mensaje que indica usar la delegada);
  - G asigna en la hija: evaluación con `forwarded_by` = S, raíz e hija ASSIGNED;
  - `POST /wastes/{waste}/delegated-treatment-approvals` con `evaluation_request_id` de una raíz a S deja la raíz ASSIGNED, enlazada a la evaluación delegada;
  - la vista de recibidas de S muestra la raíz "pendiente de reenviar o atender".
- [X] T018 [US3] Implementar `forward` en `WasteEvaluationRequestController`, propagar la asignación de la hija a la raíz y aceptar `evaluation_request_id` en `storeDelegatedForWaste`. Auditoría `WASTE_EVALUATION_FORWARDED`. T017 en verde.
- [X] T019 [P] [US3] Tests que fallan en `EvaluationRequestDetailScreen.test.tsx` para el papel Subgestor:
  - Select de sus Gestores vinculados, solo los que operan en EcoLink, para reenviar;
  - botón "Registrar evaluación externa" para Gestores externos, que lleva a la delegada con la solicitud enlazada.
- [X] T020 [US3] Implementar las acciones del Subgestor en `EvaluationRequestDetailScreen.tsx` y el cliente (`forwardEvaluationRequest`, `fetchSubgestorLinkedGestors` o el endpoint existente de relaciones). T019 en verde.

---

## Phase 6: User Story 4 - El Generador ve al Subgestor (Priority: P2)

**Independent Test**: quickstart 5.

- [X] T021 [US4] Tests que fallan (backend) para el Generador sobre una evaluación con intermediario:
  - `GET /wastes/{waste}/treatment-approvals` y `GET /treatment-approvals/{id}` muestran a S como `organization` y no exponen la razón social, la sede ni el NIT de G;
  - `GET /service-requests/eligible-wastes` y el detalle de la solicitud de servicio muestran a S en `gestor_name` y en la organización de la evaluación;
  - `GET /wastes/{waste}/activity` muestra la organización de S como actor en los eventos de esa evaluación, sin el usuario de G;
  - `GET /evaluation-requests?scope=sent` del Generador muestra a S;
  - para el propio G y para EcoLink no se oculta nada;
  - `GET /wastes/{waste}` incluye `evaluating_organizations` (FR-018): para el Generador muestra la contraparte con su etapa; para EcoLink, las organizaciones reales y `forwarded_to`; excluye declinadas, asignadas y evaluaciones rechazadas; no se envía a Gestores ni Subgestores.
- [X] T022b [P] [US4] Tests que fallan y luego implementación en `WasteDetailScreen.tsx`: con el residuo En Revisión y `evaluating_organizations`, mostrar en el encabezado o en la pestaña General "En evaluación por:" con cada organización y su etapa (Pendiente, Reenviada, En evaluación). Para EcoLink, mostrar "S → G" cuando hay `forwarded_to` (FR-018).
- [X] T022 [US4] Aplicar `visibleEvaluatorFor` en `WasteTreatmentApprovalController::indexForWaste` y `show`, `ServiceRequestController::eligibleWastes` y `show`, `WasteController::activity` y el listado `sent` del Generador. Agregar `evaluating_organizations` en `WasteController::show` usando el cálculo de trabajo activo de `WasteEvaluationStatusService`. T021 en verde.

---

## Phase 7: User Story 5 - Declinar (Priority: P2)

**Independent Test**: quickstart 7-8.

- [X] T023 [US5] Tests que fallan para `POST /evaluation-requests/{id}/decline`:
  - motivo obligatorio;
  - permiso según el papel;
  - raíz declinada sin otro trabajo activo → residuo en DEC;
  - con otra evaluación activa → sigue en REV;
  - hija declinada por G → la raíz de S vuelve a PENDING;
  - no se puede declinar algo ya ASSIGNED o DECLINED.
- [X] T024 [US5] Implementar `decline` en `WasteEvaluationRequestController` usando la regla de T005. Auditoría `WASTE_EVALUATION_DECLINED`. T023 en verde.
- [X] T025 [P] [US5] Tests que fallan y luego implementación del botón "Declinar" con motivo en `EvaluationRequestDetailScreen.tsx` (cliente `declineEvaluationRequest`).

---

## Phase 8: User Story 6 - Avisos (Priority: P2)

- [X] T026 [US6] Tests que fallan con `Notification::fake()`:
  - `WasteEvaluationRequestedNotification` al crear la raíz: al Gestor con `treatment_approvals.evaluate`, o al Subgestor con `treatment_approvals.create`;
  - la misma notificación al reenviar, a G, nombrando a S;
  - `WasteEvaluationAssignedNotification` a S cuando G asigna en una hija;
  - `WasteEvaluationDeclinedNotification`: al Generador (`wastes.update`) cuando se declina una raíz, a S cuando se declina una hija, y nunca al Generador en ese caso;
  - `WasteRejectedNotification` nombra a la contraparte (S) y no a G cuando hay intermediario;
  - nadie fuera de los destinatarios recibe correo.
- [X] T027 [US6] Crear las 3 notificaciones en `backend/app/Notifications/` (en cola, solo correo, en español, patrón de `WasteRejectedNotification`), enviarlas con `OrganizationNotifier` desde el controlador y ajustar `requestedBy` en `WasteController::reject`. T026 en verde.

---

## Phase 8b: Recomendación de compatibilidad (FR-019, FR-020)

- [X] T027b Backend: `GET /branch-treatments/available` acepta `own_only=1`: solo tratamientos activos de la organización del actor, con `compatibility` calculada contra el residuo (`waste_id` o corrientes/UN) y sin excluir nada por compatibilidad. Tests: `own_only` no devuelve tratamientos de otras organizaciones; un tratamiento `mismatch` sí aparece (al final); `assign-treatment` y "ofrecer" aceptan un tratamiento `mismatch` (sin bloqueo, FR-019); la delegada sigue limitada a Gestores vinculados al Subgestor (FR-020).
- [X] T027c [P] Frontend: el Select de "Asignar tratamiento" en `EvaluationRequestDetailScreen.tsx` y el diálogo "Ofrecer mi Tratamiento" en `WasteDetailScreen.tsx` usan `available` con `own_only` y muestran el `CompatibilityBadge` junto a cada opción, más un texto: "Recomendación según las corrientes registradas en el tratamiento; no impide asignarlo". Un `mismatch` se puede elegir y asignar.

## Phase 9: User Story 7 - Menú (Priority: P3)

- [X] T028 [P] [US7] Test que falla y cambio de "Gestores Vinculados" a "Gestores Externos Vinculados" en `frontend/apps/next/config/sidebar-nav.tsx:118` y en `frontend/apps/next/app/(dashboard)/admin/subgestor-gestor-relationships/page.tsx` (metadata y `SetPageTitle`).

---

## Phase 10: Polish & Cross-Cutting

- [X] T029 Revisión de `especialista-seguridad`: acceso entre organizaciones en `evaluation-requests` (ver, reenviar, asignar, declinar), ocultación completa del Gestor al Generador, UNIQUE parcial y concurrencia, cadena de reenvío.
- [X] T029b Correcciones de la revisión de seguridad: A1 (estado del residuo en assign/forward/decline/delegada y cierre de solicitudes al pedir corrección), A2 (ocultar `branch_treatment_id`, `branchTreatment` y licencia al Generador; cerrar `available` sin `own_only`/`delegated_only` para quien no es EcoLink), M1 (unicidad separada raíz/hija y `has_active_request` solo con raíces), M2 (ids de G fuera de las respuestas del Generador y de la descripción de la delegada), M3 (Actividad: terceros vinculados no ven eventos `WASTE_EVALUATION_*` ajenos), M4 (acceso a archivos con ASSIGNED solo mientras la evaluación siga activa y no rechazada), M5 (bloqueo de fila del residuo), B1, B2, B4, B6, B7 y B3 (enlazar la raíz de S al registrar la delegada sin id).
- [x] T029c [US8] Diseñar y especificar con el usuario la ocultación de "con qué Gestores trabaja el Subgestor" en el catálogo de preaprobados (spec 004) y en la herencia; luego implementarla. Hecho 2026-11-06: catálogo, preapproved-matches y `preapproved_source` muestran al Subgestor (sin sede del Gestor) al Generador que llega al Gestor solo vía Subgestor; `preapproved_by_organization_id` oculto en toda serialización del residuo. La herencia vía Subgestor forma cadena (spec 008, T035). Decisión del usuario 2026-11-06: el NOMBRE del preaprobado (texto del Gestor) se muestra tal cual; nombrarlo sin revelarse es responsabilidad del Gestor.
- [X] T030 `qa-test-runner` en serie: Pest filtrado de las áreas tocadas y luego `php artisan test --parallel`; Vitest de `features/admin/waste` y del sidebar; `tsc`.
- [X] T031 Validación en navegador con los escenarios de quickstart.md (incluidos los Selects con opciones reales).
- [X] T032 `/code-review` y commits Conventional Commits `feat(residuos): ... (spec 006)`.

---

## Dependencies & Execution Order

- **Setup → Foundational (T002–T007) → US1 → US2 → US3.** US2 necesita las solicitudes de US1; US3 necesita la asignación de US2.
- **US4, US5 y US6** dependen de US3, porque cubren la cadena completa. Entre sí van en paralelo por backend, salvo que tocan el mismo controlador: van secuenciales en `WasteEvaluationRequestController`.
- **US7** es independiente y puede ir en cualquier momento.
- Frontend: T011/T012 después de T008/T009 (contrato fijo); T015/T016 después de T013; T019/T020 después de T017.

### Parallel Opportunities

- Los tests de frontend [P] van en paralelo con la implementación del backend de la misma historia, contra contracts/api.md.
- T028 en cualquier momento.

## Implementation Strategy

### MVP

Setup, Foundational, US1 y US2 (T001–T016): el Generador pide a un Gestor directo y el Gestor asigna. Corrige el incumplimiento normativo para los Generadores con Gestor directo.

### Incremental

US3 (Subgestor) → US4 (ocultación) → US5 (declinar) → US6 (correos) → US7 → Polish.

### Subagentes

- `backend-laravel`: T001–T010, T013, T014, T017, T018, T021–T024, T026, T027.
- `frontend-web`: T011, T012, T015, T016, T019, T020, T022b, T025, T027c, T028.
- `especialista-seguridad`: T029. `qa-test-runner`: T030.
