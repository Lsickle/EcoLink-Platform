# Tasks: Registro de tratamientos del gestor

**Input**: `/specs/025-registro-tratamientos/` — spec.md (Clarifications 1–9, FR-001…FR-018), plan.md, research.md R1–R6, data-model.md, contracts/api.md, quickstart.md.

**Tests**: TDD obligatorio, nombres `spec 025 FR-xxx`. **Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**: Pest filtrado `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…` (un solo agente corre Pest); suite completa con `COMPOSER_PROCESS_TIMEOUT=0`. Pint `--dirty`. Vitest y `tsc` como siempre.

**Precedentes**: specs 019/020 (servicios con `version`, `lockForUpdate`, workflow de sistema no clonable, `CodedConflict`/`CodedUnprocessable`, 404 idéntico), spec 021 (`CertificateReadiness`, `CertificateService`, evidencias/archivos con `StoredFileWriter`), `DocumentSequence`, `W/features/admin/weight-distributions/*`, `W/features/admin/certificates/*`.

## Phase 1: Setup
- [X] T001 Línea base anotada: `--parallel --filter='WeightDistribution|Certificate|Treatment|Workflow|Rbac|Permission|UnloadReception'`; Vitest de `W/features/admin/certificates` y `weight-distributions`.
- [X] T002 Verificar contra el código: cómo `certificate_items` se relaciona con `weight_distribution_lines` (para saber qué líneas respaldan cada ítem), qué datos da la línea para "recibido el" (fecha de la recepción) y cómo se resuelve el gestor dueño de la recepción. Anotarlo en `data-model.md`; si algo contradice research R1/R4, detenerse y reportar.

## Phase 2: Foundational
- [X] T003 Migraciones `2026_11_29_000001..4` (data-model §1–§6, CHECKs, triggers de inmutabilidad) + test de esquema.
- [X] T004 [P] Modelos + factories.
- [X] T005 [P] Permisos `treatments.executions.read/.manage/.close_balance` (OPERACIONES, TECNICO_AMBIENTAL, ADMINISTRADOR) + `RbacSeederTest`; `WasteTreatmentExecutionPolicy` (organización gestora dueña + business role gestor; 404) + test.
- [X] T006 [P] `TreatmentExecutionWorkflowSeeder` (`TREATMENT_EXECUTION`, 4 estados, transiciones y roles; no clonable) + test.
- [X] T007 `TreatmentBalance` (saldo, tratado, comprometido, cerrado por línea; consultas sin N+1) + test unitario.

## Phase 3: US1 + US2 — Pendientes, registrar y finalizar (P1) 🎯 MVP
- [X] T008 [P] [US1] Test `TreatmentPendingApiTest` (FR-001, FR-002, contracts §1): solo distribuciones CONFIRMED de recepciones PLATFORM del gestor; EXTERNAL excluidas; saldo; filtros; 404 a otros.
- [X] T009 [P] [US2] Test `TreatmentExecutionLifecycleTest` (FR-003–FR-010, contracts §2–§9): crear (mezcla, habilitación vigente, mismo tratamiento y sede), editar con `expected_version`, cantidades ≤ saldo (con dos tratamientos simultáneos sobre la misma línea), outputs, evidencias (tipo/tamaño), finalizar (fechas, evidencia requerida, cantidades > 0), inmutable, anular con motivo, cierre de saldo (solo saldo restante, no con cantidad comprometida, auditado), historial de workflow.
- [X] T010 [US1/US2] `TreatmentPendingQuery`, `TreatmentExecutionService`, `TreatmentWorkflowService`, controller, requests, resources, rutas.
- [X] T011 [P] [US1] Cliente `P/features/admin/treatmentExecutions{Api,Types}.ts` + test.
- [X] T012 [US1] `TreatmentPendingScreen` + página: filtros, selección múltiple (mismo tratamiento y sede), "Crear tratamiento", "Cerrar saldo" (diálogo con justificación). Menú Tratamientos → Pendientes / Tratamientos. Tests.
- [X] T013 [US2] `TreatmentExecutionScreen` + página: cabecera, fechas, método, observaciones, cantidades por residuo con saldo, `OutputsEditor`, `EvidenceList` (subir/borrar en proceso), finalizar (fecha de fin; avisos de evidencia requerida), anular con motivo, historial; solo lectura si finalizado/anulado. Tests.

## Phase 4: US3 — Certificado (P1)
- [X] T014 [P] [US3] Test `CertificateRequiresTreatmentTest` (FR-011–FR-014, contracts §10–§11): emitir rechaza `TREATMENT_PENDING` con lista; con todo tratado emite con fechas mín/máx y métodos unidos; emitidos previos intactos; edición manual de fechas/método deshabilitada en borradores; anular distribución con tratamientos → `TREATMENT_EXISTS`; regresión de los tests de la spec 021 que usaban fechas manuales (ajustarlos, no borrarlos).
- [X] T015 [US3] Cambios en `CertificateReadiness`, `CertificateService`, `CertificateDraftBuilder`/presenter y en la anulación de distribución.
- [X] T016 [US3] Web de certificados: fechas y método en solo lectura con enlace a tratamientos; mensaje `TREATMENT_PENDING` con la lista; tests.

## Phase 5: US4 — Consulta (P2)
- [X] T017 [P] [US4] Test: lista de tratamientos con filtros; estado de tratamiento por ítem en la solicitud para generador y Subgestor sin evidencias ni observaciones (contracts §12).
- [X] T018 [US4] Endpoint de lista + ampliación del detalle de la solicitud.
- [X] T019 [US4] `TreatmentExecutionsListScreen` + estado de tratamiento por residuo en la pantalla de la solicitud del generador; tests.

## Phase 6: Cierre
- [X] T020 Suites completas en verde (con `next dev` apagado) + Pint.
- [X] T021 Revisión de seguridad.
- [X] T022 `/code-review` y correcciones.
- [X] T023 Navegador (Playwright en WSL) con `quickstart.md`.
- [X] T024 `esquema-bd`, memoria, despliegue (migraciones, seeders de permisos y workflow, `queue:restart`).
- [X] T025 Commit (2026-11-27): `feat(tratamientos): registro de tratamientos del gestor (spec 025, CU-039–040)`.

## Línea base y resultados

### Backend (2026-11-27, T001–T010, T014, T015, T017, T018)

- **T001 línea base**: `--parallel --filter='WeightDistribution|Certificate|Treatment|Workflow|Rbac|Permission|UnloadReception'` → 1345 passed (9733 assertions), 389 s. Vitest no lo corrió el backend (frontend fuera de este alcance).
- **T002**: sin contradicción con R1/R4; notas en `data-model.md` (§ T002). Gestor dueño = `unload_reception_groups.gestor_organization_id`; sede = `unload_receptions.receiving_branch_id`; recibido = `weighed_at`. Desvío: estado por catálogo `treatment_execution_statuses` + FK (no `status VARCHAR`).
- **Tests nuevos** (`tests/Feature/TreatmentExecutions/`): Schema 10, Model 3, Spec025PermissionsSeed 9, Policy 11, WorkflowSeeder 6, Balance 4, PendingApi 7, Lifecycle 21, CertificateRequiresTreatment 8, Query 4; + 1 en `Admin/TreatmentControllerTest` (`requires_evidence`).
- **Tests de la spec 021 ajustados (no borrados)**: Issue (2 reescritos: `INCOMPLETE_DATES` → `TREATMENT_PENDING` y método derivado; +1), Draft (fechas/método a mano → `TREATMENT_DATA_DERIVED`), Show (`treatment_summary`), DistributionGuard ("revocar y anular" → `TREATMENT_EXISTS`), Revoke/Download/Notifications/Verification/T042 (fechas manuales → `TreatmentScenario::treatCertificate()`; T042 trata al firmar). `RbacSeederTest`: conteos 151→154, ADMINISTRADOR 150→153, OPERACIONES 38→41, TECNICO_AMBIENTAL 10→13.
- **Regresión final**: `--parallel --filter='Treatment|WeightDistribution|Certificate|Workflow|Rbac|Permission|UnloadReception|ServiceRequest|Conciliation'` → **1804 passed (12765 assertions)**, 271 s; `--filter='File|Sidebar|Organization'` → 542 passed. Sin procesos huérfanos antes ni después.
- **Base de desarrollo**: migraciones `2026_11_29_000001`–`000004` aplicadas; `PermissionSeeder`, `RolePermissionSeeder`, `TreatmentExecutionStatusSeeder`, `TreatmentExecutionWorkflowSeeder`; `queue:restart`. Pint `--dirty` y explícito sobre los archivos nuevos.
- **Decisiones del usuario 2026-11-27 (Clarifications 10–12)**: staff en solo lectura, sede elegible entre las del gestor, cierre de saldo con tratamiento finalizado previo (`NO_TREATMENT_YET`, migración `2026_11_29_000005`). `TreatmentDecisionsTest` 6 tests; ajustados (sin borrar) Policy, PendingApi, Lifecycle, Query (el staff ya no espera 404), Schema y Model (cierres con tratamiento finalizado previo). Regresión con el mismo filtro: **1810 passed (12804 assertions)**, 256 s; sin huérfanos. Migración aplicada en desarrollo y cola reiniciada.
- **Revisión de seguridad (2026-11-27; Clarifications 14 y 15)**: M1 (tope 20 evidencias / 100 MB contando quitadas, cuota 500/día por organización), M2 (`TREATMENT_NOT_VALID_ON_DATES`), M3 (migración `2026_11_29_000006`), B1, B2, B3, B5 (`StoredFileWriter::safeOriginalName`) e I2. `TreatmentSecurityReviewTest` 15 tests (rojo → verde); ajustado `WasteTreatmentExecutionPolicyTest` (ejecución del Subgestor con sede y habilitación propias) y la factory por defecto (habilitación coherente). Regresión `--parallel --filter='Treatment|WeightDistribution|Certificate|Workflow|Rbac|Permission|UnloadReception|ServiceRequest|Conciliation|File|Waste|Manifest'` → **2937 passed (20293 assertions)**, 374 s; sin huérfanos. Migración aplicada en desarrollo, cola reiniciada, Pint.
- **Duda 1 (matriz, 2026-11-27)**: la matriz directa del generador ve todos los ítems (`ServiceRequestTreatmentStatus::gestorScopeFor()`, test nuevo en `TreatmentSecurityReviewTest`); `--parallel --filter='Treatment|ServiceRequest'` en verde. La matriz sigue sin abrir el detalle de la solicitud (403 de `ServiceRequestPolicy`).
- **/code-review (2026-11-27)**: código único por organización (migración 000007), ítem sin fechas → TREATMENT_PENDING, `item_id` en `pending`, `from`/`to` en día de Bogotá, filtros `eligible_branch_id`/`available_only`. `TreatmentCodeReviewTest` 6 tests (rojo → verde).
  Regresión con el filtro de siempre: 1831 passed + 1 ajustado (la aserción exacta de `pending` en `CertificateRequiresTreatmentTest` ahora incluye `item_id`); `--filter='TreatmentExecutions|Certificate'` → 390 passed. Migración 000007 aplicada en desarrollo y cola reiniciada.

### Cierre (2026-11-27)
- T020: backend 6010 passed; Vitest 3498/3498; tsc 0; Pint (routes/api.php corregido).
- T021: seguridad sin críticos/altos; M1–M3, B1–B3, B5, I2 aplicados; aclaraciones 14–15.
- T022: /code-review 6 hallazgos corregidos (código único por gestor, agregar residuos por sede elegible, ítem sin fechas, item_id, días de Bogotá, tipos).
- T023: navegador con datos reales (TRT-2026-000001/2, cierre de saldo, CER-2026-000005).
- T024: esquema-bd punto 31, memoria; ECO-450.
