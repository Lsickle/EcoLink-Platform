# Tasks: Aprobación técnica del Subgestor y estados técnico y comercial independientes

**Input**: Design documents from `/specs/008-aprobacion-tecnica-comercial/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios por la constitución (principio IV). Cada tarea de implementación va después de su test, que primero debe fallar.

**Antes de correr tests**: verificar que no haya ningún `artisan test` huérfano en el contenedor y correr solo tests filtrados.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: se puede hacer en paralelo (archivos distintos, sin dependencias pendientes)
- **[Story]**: historia de usuario de spec.md

---

## Phase 1: Setup

- [x] T001 Confirmar línea base del área en verde:
  - backend: `--filter="WasteTreatmentApproval|WasteEvaluationRequest|ServiceRequest|PreapprovedTreatmentInheritance|WasteController"`;
  - frontend: `npx vitest run features/admin/waste features/admin/service-requests`.

  Anotar fallos previos si los hay. Contar en la base local los residuos CLS de evaluación directa (insumo de T030).

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: esquema, modelo, regla del residuo, viabilidad y políticas. Ninguna historia puede cerrarse sin esto.

### Esquema y modelo

- [x] T002 Test de migración en `backend/tests/Feature/Admin/WasteTreatmentApprovalIntermediaryMigrationTest.php`:
  - las columnas de data-model.md existen;
  - las dos CHECK rechazan `intermediary_*_status_id` sin intermediario y el caso inverso;
  - backfill (research R5):
    - delegadas → técnico intermediario APPROVED;
    - reenviadas con residuo APR → APPROVED;
    - reenviadas sin APR → PENDING;
    - comercial intermediario → `COM_DRAFT`;
    - directas → NULL.
- [x] T003 Migración `backend/database/migrations/2026_11_07_000001_add_intermediary_reviews_to_waste_treatment_approvals.php`: columnas, FK, CHECK y backfill. Los tipos de precio, moneda y unidad se copian de las columnas del Gestor (consultar `esquema-bd`). Actualizar `.claude/skills/esquema-bd/SKILL.md` en la misma tarea (principio I).
- [x] T004 `backend/app/Models/WasteTreatmentApproval.php`:
  - atributos virtuales `intermediary_technical_status` e `intermediary_commercial_status`, con el mismo patrón que `technical_status`/`commercial_status`;
  - `hasIntermediary()` e `intermediaryOrganizationId()` (`delegated_by ?? forwarded_by`);
  - `isTechnicallyComplete()`: `is_active`, técnico APPROVED y técnico intermediario NULL o APPROVED;
  - `isTechnicallyRejected()`;
  - al crear una evaluación con intermediario (reenvío en `TreatmentApprovalCreator`, delegada en `storeDelegatedForWaste`), inicializar los estados `intermediary_*`.

  Tests unitarios o de feature de estos métodos.

### Regla del residuo y viabilidad

- [x] T005 Tests en `backend/tests/Feature/Admin/WasteEvaluationStatusServiceTest.php` (o en el test existente del controlador), con la tabla de research R2:
  - directa: técnico → APR;
  - cadena: Gestor → CLS y Subgestor → APR;
  - rechazo del Gestor o del Subgestor → `returnToDeclaredIfIdle`;
  - APR nunca se alcanza desde SUS ni desde BR.
- [x] T006 `backend/app/Services/WasteEvaluationStatusService.php`:
  - `syncAfterTechnicalChange(Request, User, WasteTreatmentApproval)` según R2;
  - `hasActiveEvaluationWork()` excluye las evaluaciones con cualquier técnico REJECTED;
  - guarda: `transitionWaste()` a APR solo desde REV o CLS.
- [x] T007 [P] Tests y cambio en `backend/app/Models/Waste.php`: `hasViableTreatment()`, `scopeWithViableTreatment()` y `scopeWithoutViableTreatment()` usan "técnicamente completa" (R3), en una sola consulta.

### Políticas

- [x] T008 Tests de políticas en `backend/tests/Feature/Admin/WasteTreatmentApprovalPolicyTest.php` (nuevo) para las 4 políticas de research R4:
  - permiso correcto, organización correcta y condición extra;
  - el personal de EcoLink pasa todas;
  - el Gestor no pasa las del intermediario y el Subgestor no pasa las del Gestor;
  - el Subgestor no pasa `evaluateIntermediaryTechnical` mientras el técnico del Gestor no esté APPROVED.
- [x] T009 Implementar `evaluateTechnical`, `evaluateIntermediaryTechnical`, `evaluateCommercial` y `evaluateIntermediaryCommercial` en `backend/app/Policies/WasteTreatmentApprovalPolicy.php`. Retirar `approveFinal`.

**Checkpoint**: esquema, regla y políticas en verde. El flujo todavía usa los endpoints viejos.

---

## Phase 3: User Story 1 - Directa: la técnica deja el residuo Aprobado (Priority: P1) 🎯 MVP

**Goal**: con la aprobación técnica del Gestor el residuo queda APR, sin "Aprobar Residuo".

**Independent Test**: asignar el tratamiento, aprobar lo técnico, ver el residuo APR y que entra en una solicitud de servicio.

- [x] T010 [US1] Tests en `backend/tests/Feature/Admin/WasteTreatmentApprovalControllerTest.php`:
  - `approve-technical` en una evaluación directa deja el residuo APR;
  - `POST …/approve-final` responde 404;
  - `reject-technical` mantiene la regla vigente.

  Ajustar o retirar los tests existentes que usaban `approve-final`, documentando cada uno.
- [x] T011 [US1] En `backend/app/Http/Controllers/Api/Admin/WasteTreatmentApprovalController.php`:
  - `approveTechnical` y `rejectTechnical` autorizan con `evaluateTechnical` y llaman a `syncAfterTechnicalChange`;
  - eliminar `approveFinal`;
  - quitar la ruta `approve-final` en `backend/routes/api.php`.
- [x] T012 [US1] Tests y cambio en `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php` (~l. 827): el ítem exige residuo APR y evaluación técnicamente completa (R9), con el mensaje de contracts/api.md. Los listados que alimentan el asistente aplican el mismo criterio; ubicarlos y testearlos.
- [x] T013 [P] [US1] `backend/app/Services/PreapprovedTreatmentInheritanceService.php` usa `syncAfterTechnicalChange`, que deja el residuo APR porque la herencia siempre crea una evaluación directa, sin intermediario (hallazgo U1 del análisis). Ajustar sus tests.
- [x] T014 [US1] Frontend:
  - `frontend/packages/app/features/admin/api.ts` y `types.ts`: quitar `approveFinal`;
  - `frontend/apps/next/features/admin/waste/TreatmentApprovalDetailScreen.tsx`: retirar el bloque "Aprobar Residuo";
  - buscar y retirar cualquier otra referencia al paso final (`WasteDetailScreen`, textos);
  - tests en `TreatmentApprovalDetailScreen.test.tsx`.

---

## Phase 4: User Story 2 - Con Subgestor: Gestor y luego Subgestor (Priority: P1)

**Goal**: dos aprobaciones técnicas en orden; el residuo queda CLS y después APR.

**Independent Test**: cadena completa. El Subgestor no puede aprobar antes que el Gestor; con el residuo CLS no aparece en el asistente; con las dos aprobaciones queda APR.

- [x] T015 [US2] Tests:
  - `approve-technical` del Gestor en una cadena deja el residuo CLS;
  - `intermediary/approve-technical`:
    - antes del Gestor → 422;
    - después → APR;
    - por un usuario del Gestor → 403;
    - sin intermediario → 422;
  - `intermediary/reject-technical`:
    - sin `notes` → 422;
    - con `notes` → el residuo vuelve a DEC si no le queda otro trabajo activo, y no cambia si le queda;
  - una solicitud de servicio con un residuo CLS de cadena → 422.
- [x] T016 [US2] Rutas y acciones `intermediary/approve-technical` y `intermediary/reject-technical` en el controlador y en `routes/api.php`. Workflow resuelto con la organización intermediaria (R4), log de la transición y del evento de seguridad, y `syncAfterTechnicalChange`.
- [x] T017 [US2] Correo `backend/app/Notifications/WasteIntermediaryTechnicalPendingNotification.php` (R8): se envía cuando el Gestor aprueba en una cadena, por `OrganizationNotifier` con el permiso de evaluar, y con los nombres escapados con `EscapesMarkdown`. Tests: se envía, no se envía en una evaluación directa, y sin enlaces Markdown.
- [x] T018 [US2] Exponer `can_evaluate_technical`, `can_evaluate_intermediary_technical` y `pending_technical` en `show` e `index` de evaluaciones (contracts/api.md), sin N+1. Además, `WasteEvaluationStatusService::evaluatingOrganizations()` (spec 006 FR-018) muestra al Subgestor en la etapa "pendiente de su aprobación técnica" cuando la técnica del Gestor ya está aprobada y la suya no (hallazgo C1 del análisis). Tests de ambas cosas.
- [x] T019 [US2] Frontend en `TreatmentApprovalDetailScreen.tsx`:
  - sección "Aprobación técnica del Subgestor", con "Aprobar Técnico" y "Rechazar Técnico" (motivo obligatorio) según `can_evaluate_intermediary_technical`;
  - los botones técnicos del Gestor según `can_evaluate_technical`;
  - aviso "Falta la aprobación técnica del Gestor / del Subgestor" con `pending_technical` (FR-014);
  - cliente en `api.ts`;
  - tests.

---

## Phase 5: User Story 3 - Evaluación delegada (Priority: P2)

**Goal**: el registro delegado deja el residuo APR.

**Independent Test**: registrar una evaluación delegada y ver el residuo APR.

- [x] T020 [US3] Tests y cambio en `storeDelegatedForWaste`: técnico del Gestor y del intermediario APPROVED, comercial del intermediario `COM_DRAFT`, residuo APR (decisión 4).

---

## Phase 6: User Story 4 - Comercial independiente del Gestor y del Subgestor (Priority: P2)

**Goal**: dos registros comerciales, cada uno de su dueño, sin efecto en el residuo.

**Independent Test**: en una cadena, aprobar la comercial del Subgestor y negociar la del Gestor. El residuo no cambia y cada uno ve y edita solo lo suyo.

- [x] T021 [US4] Tests de las acciones comerciales del Gestor:
  - autorizan con `evaluateCommercial` (permiso de aprobar);
  - un usuario con solo `evaluate` recibe 403;
  - `approve-commercial` sin precio → 200;
  - ningún cambio comercial modifica el residuo, incluido el rechazo o la cancelación con el residuo APR.
- [x] T022 [US4] Cambio en `quote`, `negotiate`, `approveCommercial`, `rejectCommercial` y `cancel`: política nueva y sin exigir precio. Verificar que no llaman a la regla del residuo.
- [x] T023 [US4] Tests y rutas nuevas `intermediary/quote`, `intermediary/negotiate`, `intermediary/approve-commercial`, `intermediary/reject-commercial` e `intermediary/cancel`, con `evaluateIntermediaryCommercial` y el workflow de la organización intermediaria. Sin efecto en el residuo.
- [x] T024 [US4] Tests y cambio de `update()` por grupo de campos (R4, contracts):
  - el Gestor no puede editar `intermediary_*`;
  - el Subgestor no puede editar los campos técnicos ni los comerciales del Gestor;
  - un grupo con su eje en estado final → 422;
  - un pedido mixto exige las dos autorizaciones.
- [x] T025 [US4] Exponer `can_evaluate_commercial`, `can_evaluate_intermediary_commercial` y los campos `intermediary_*` solo para el Subgestor y para EcoLink. El Gestor no recibe los términos comerciales del Subgestor. Tests.
- [x] T026 [US4] Frontend en `TreatmentApprovalDetailScreen.tsx`:
  - sección "Evaluación comercial del Subgestor" con sus términos y acciones según `can_evaluate_intermediary_commercial`;
  - las acciones comerciales del Gestor según `can_evaluate_commercial`;
  - "Aprobar Comercial" sin exigir precio;
  - términos editables por grupo;
  - tests.

---

## Phase 7: User Story 5 - Los dos estados visibles (Priority: P2)

**Goal**: técnico y comercial por separado, según la perspectiva de cada organización, sin datos del Gestor para el Generador.

**Independent Test**: con estados distintos en cada eje, entrar como Generador, Subgestor, Gestor y EcoLink.

- [x] T027 [US5] Tests y cambio de la máscara del Generador en `backend/app/Services/CommercialCounterpartyService.php` (R6):
  - `technical_status` combinado, con `technical_stage: "INTERMEDIARY"`;
  - comercial y términos del Subgestor cuando hay intermediario;
  - sin ningún `intermediary_*` crudo ni datos del Gestor;
  - `can_*` en false.

  Revisar todos los endpoints que hoy enmascaran (evaluaciones, residuo, solicitudes de servicio, actividad; spec 006) y cubrir con tests que no salga nada del Gestor (SC-004).
- [x] T028 [US5] `evaluation_summary` en `GET /api/admin/wastes/{waste}` y en el listado (contracts), tomado de la evaluación vigente más avanzada y calculado por perspectiva, con eager loading y sin N+1. Tests: directa, cadena y Generador.
- [x] T029 [US5] Frontend:
  - `WasteDetailScreen.tsx`: "Evaluación técnica" y "Evaluación comercial" por separado, con "En evaluación del Subgestor";
  - `WastesListScreen.tsx`: columnas o badges de los dos estados;
  - `TreatmentApprovalsListScreen.tsx`: columnas técnica y comercial por perspectiva, y para el Subgestor las del Gestor y las suyas. Verificar con un test de backend que el índice le devuelve al Subgestor las evaluaciones que reenvió (hallazgo F1 del análisis);
  - tests.

---

## Phase 8: Compatibilidad de datos (FR-015, FR-016)

- [x] T030 Test y comando `backend/app/Console/Commands/ApprovePendingClassifiedWastes.php` (nombre a ajustar):
  - pasa a APR los residuos CLS cuya evaluación vigente es directa y técnicamente completa;
  - registra `WASTE_APPROVED` con el motivo "paso final retirado (spec 008)";
  - deja intactos los de cadena y los APR;
  - es idempotente;
  - tiene modo `--dry-run`.

  Correrlo en la base local después de `--dry-run`.

---

## Phase 9: Polish & Cross-Cutting

- [x] T031 Revisión de seguridad (`especialista-seguridad`) sobre:
  - las políticas nuevas;
  - las rutas del intermediario;
  - `update()` por grupo;
  - la máscara del Generador;
  - `evaluation_summary`;
  - la migración y su backfill.

  Corregir los hallazgos con test.
- [x] T032 Suite backend completa (`php artisan test --parallel`) y después Vitest completo y `npx tsc --noEmit -p .`, uno a la vez.
- [x] T033 Verificación en el navegador según `quickstart.md` (los 5 escenarios).
- [x] T034 Actualizar la memoria del proyecto (spec 008, reemplaza el "Aprobar Residuo" y la decisión de las tres etapas) y marcar las tareas.

### Decisiones del usuario tras la revisión de seguridad (2026-11-06, spec.md decisiones 7–10, research R11)

- [x] T035 A3: herencia de un preaprobado alcanzado solo vía Subgestor = cadena (`forwarded_by`, técnica del Subgestor PENDING, residuo CLS, aviso al Subgestor). Criterio con varios Subgestores: vínculo Generador↔Subgestor activo más antiguo. Tests en `WasteTreatmentApprovalControllerTest` (A3).
- [x] T036 M4: el Generador de una cadena solo recibe `requires_*` de la técnica del Gestor; sin `technical_notes`, `restrictions` ni `detailed_notes` del Gestor. `WASTE_RETURNED_TO_DECLARED` neutralizado al leer para el Generador cuando lo rechazó el Gestor de la cadena. Tests en `WasteTreatmentApprovalIntermediaryTest` (M4).
- [x] T037 B2: congelar acciones y edición de términos de una evaluación de cadena sin vínculo activo (Gestor: Subgestor↔Gestor; Subgestor: además Generador↔Subgestor); EcoLink exento; `can_*`. Tests en `WasteTreatmentApprovalIntermediaryTest` (B2).
- [x] T038 Permisos: `treatment_approvals.evaluate` y `treatment_approvals.approve` asignables en organizaciones Subgestoras (`Permission::TREATMENT_EVALUATION_CODES`). Tests en `PermissionControllerTest` y `RoleControllerTest`.

---

## Dependencies & Execution Order

- **Fase 2 bloquea todo**: T002 → T003 → T004; T005 → T006; T007 en paralelo con T005/T006; T008 → T009.
- **US1** depende de la fase 2. T014 (frontend) puede empezar cuando T011 esté en verde.
- **US2** depende de US1 (comparten `approveTechnical` y la regla).
- **US3** depende de T004 y T006.
- **US4** depende de la fase 2 y es independiente de US2 y US3 en el backend. En el frontend comparte archivo con US2, así que va en secuencia.
- **US5** depende de US2 y US4 (necesita los estados del intermediario).
- **Fase 8** depende de T006.
- **Fase 9** va al final.

### Parallel Opportunities

- El backend (agente `backend-laravel`) avanza en el orden de las fases.
- El frontend (agente `frontend-web`) puede tomar T014, T019, T026 y T029 en cuanto cada contrato esté implementado, o en paralelo contra contracts/api.md con mocks.
- T007 y T013 tocan archivos propios.

## Implementation Strategy

### MVP

Fase 2 y US1: en una evaluación directa la técnica deja el residuo Aprobado y desaparece el paso extra. Es el caso más común.

### Incremental

Después US2 (la regla nueva de la cadena), US3, US4 (comercial del Subgestor), US5 (visibilidad), datos y cierre.

### Subagentes

- `backend-laravel`: T002–T013, T015–T018, T020–T025, T027, T028, T030.
- `frontend-web`: T014, T019, T026, T029.
- `especialista-seguridad`: T031.
- `qa-test-runner`: T032.
