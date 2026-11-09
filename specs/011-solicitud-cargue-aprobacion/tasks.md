# Tasks: Condiciones y aprobación de la Solicitud de Cargue (spec 011)

**Input**: `specs/011-solicitud-cargue-aprobacion/` (plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md)

**Tests**: obligatorios (constitución IV, TDD). Cada tarea de implementación va precedida de su test que falla. Backend con Pest (`docker compose exec -T laravel.test php artisan test --compact --filter=...`), web con Vitest.

**Rutas**: backend en `backend/`, web en `frontend/apps/next/` y `frontend/packages/app/`.

## Phase 1: Setup

- [X] T001 Confirmar línea base verde de los tests de solicitudes de cargue antes de tocar nada: `--filter='ServiceRequest|TransportSchedule'` en backend y `features/admin/service-requests` en web; anotar el resultado en este archivo
  - **Resultado (2026-11-08)**: backend `--filter='ServiceRequest|TransportSchedule'` 210 passed (936 assertions, 175 s); web `features/admin/service-requests` 3 archivos, 41 passed. Línea base verde.

## Phase 2: Foundational (bloquea todas las historias)

- [X] T002 Test que falla de la migración y los seeders en `backend/tests/Feature/Admin/ServiceRequestDecisionFoundationTest.php`:
  - columnas nuevas de `data-model.md`;
  - estado `INTERMEDIARY_APPROVED`;
  - transiciones `UNDER_REVIEW→INTERMEDIARY_APPROVED` (SUBGESTOR), `INTERMEDIARY_APPROVED→APPROVED|REJECTED` (GESTOR) e `INTERMEDIARY_APPROVED→CANCELLED` (GENERATOR);
  - seeders idempotentes.
- [X] T003 Migración `backend/database/migrations/2026_11_08_100001_add_decision_and_exclusive_to_waste_service_requests_table.php`: `is_exclusive_service`, `intermediary_decided_by/at`, `decided_by/at`, `rejection_reason`, con índices en las FK.
- [X] T004 [P] `INTERMEDIARY_APPROVED` ("Aprobada por el Subgestor", global, no final) en `backend/database/seeders/ServiceStatusSeeder.php`.
- [X] T005 [P] Transiciones nuevas y `INTERMEDIARY_APPROVED` en `NON_FINAL_STATUSES`, en `backend/database/seeders/ServiceRequestWorkflowSeeder.php`.
- [X] T006 Test que falla del modelo en `backend/tests/Feature/Admin/ServiceRequestDecisionFoundationTest.php`:
  - `requiresIntermediaryApproval()`;
  - `pendingDeciderOrganizationId()`: directo, cadena paso 1, cadena paso 2, estados sin paso, fila vieja sin destinatario;
  - `visibleTo()`/`isVisibleTo()`, según research R3:
    - el Gestor de la cadena no ve la solicitud antes del paso 1;
    - el destinatario no ve Borradores;
    - las filas viejas siguen visibles por evaluación.
- [X] T007 Implementar en `backend/app/Models/WasteServiceRequest.php`:
  - fillable y casts;
  - relaciones `intermediaryDecidedByUser`/`decidedByUser`;
  - los métodos de T006;
  - los accesores `pending_decider_organization_id`, `requires_intermediary_approval` y `rejected_step`, sin `$appends` global.
- [X] T008 Migración de datos `backend/database/migrations/2026_11_08_100002_reset_in_flight_service_request_item_decisions.php` (FR-028), con su test en el archivo de T002: las solicitudes `SUBMITTED`/`UNDER_REVIEW` pasan a `UNDER_REVIEW` con sus ítems en `PENDING`, y las demás no cambian.

**Checkpoint**: modelo y catálogo listos; ningún endpoint cambió todavía.

## Phase 3: User Story 1 — Decisión completa en el flujo directo (P1) 🎯 MVP

**Goal**: el Gestor aprueba o rechaza la solicitud completa; el Generador ve el motivo y puede reabrir.

**Independent Test**: escenarios 1–6 de la US1 (quickstart 1 y 2).

- [X] T009 [US1] Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestDecisionTest.php`:
  - `POST /service-requests/{id}/approve` del Gestor deja `APPROVED`, ítems `ACCEPTED` y `decided_*`;
  - `reject` exige `reason` y deja `REJECTED` con `rejection_reason`;
  - 422 al decidir en Borrador, Aprobada, Rechazada o Cancelada;
  - 403 a otra organización o sin `service_requests.evaluate`;
  - Técnico Ambiental, Operaciones y Administrador pueden decidir;
  - el staff puede decidir;
  - las rutas `items/{item}/approve|reject` ya no existen (404);
  - `reopen` limpia `decided_*`/`rejection_reason` y deja los ítems `PENDING`.
- [X] T010 [US1] Crear `backend/app/Services/ServiceRequestDecisionService.php`:
  - `approve(WasteServiceRequest, User, ?string $expectedStatus)` y `reject(..., string $reason, ...)`;
  - en transacción con `lockForUpdate()`;
  - valida el paso con `pendingDeciderOrganizationId()`;
  - aplica la transición con `ServiceRequestApprovalService::transitionHeader`;
  - marca los ítems `ACCEPTED` en el último paso;
  - escribe `decided_*` o `intermediary_decided_*`.
- [X] T011 [US1] Agregar `decide(User, WasteServiceRequest)` en `backend/app/Policies/ServiceRequestPolicy.php`: permiso `service_requests.evaluate` y organización del paso actual, o staff. Quitar `evaluateItem`.
- [X] T012 [US1] En `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php`:
  - endpoints `approve`/`reject` con `logSecurityEvent`;
  - eliminar `approveItem`/`rejectItem`;
  - `reopen` limpia las columnas de decisión y pasa todos los ítems a `PENDING`.
  - Rutas en `backend/routes/api.php`: + `service-requests/{serviceRequest}/approve|reject`, − `items/{item}/approve|reject`.
- [X] T013 [US1] Retirar `approveItem`/`rejectItem`/`transitionItem`/`recalculateHeaderStatus`/`assertActorOwnsItemGestor` de `backend/app/Services/ServiceRequestApprovalService.php`. Mover el aviso de decisión a `ServiceRequestDecisionService`. Retirar `WasteServiceRequestItem::isEvaluableBy` si queda sin uso.
- [X] T014 [US1] Correo de decisión en `backend/app/Notifications/ServiceRequestDecidedNotification.php`:
  - motivo de rechazo y servicio exclusivo en una `MailBlock::details`;
  - botón "Ver la solicitud";
  - test en `backend/tests/Feature/Admin/ServiceRequestDecisionTest.php` (correo al Generador, motivo escapado).
- [X] T015 [US1] Ajustar `backend/tests/Feature/Admin/ServiceRequestControllerTest.php` y demás tests que usaban la decisión por ítem: reescribir a la decisión completa, sin borrar casos de cobertura (aislamiento entre Gestores, máscara spec 006).

**Checkpoint**: flujo directo completo en el backend.

## Phase 4: User Story 2 — Dos pasos en la cadena (P1)

**Goal**: decide primero el Subgestor y luego el Gestor, que antes no ve la solicitud.

**Independent Test**: escenarios 1–8 de la US2 (quickstart 3 y 4).

- [X] T016 [US2] Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestDecisionTest.php`:
  - el Gestor de la cadena no ve la solicitud en `index` ni en `show` (403) antes del paso 1, ni puede decidirla;
  - el Subgestor aprueba → `INTERMEDIARY_APPROVED` + `intermediary_decided_*`;
  - el Subgestor no puede volver a decidir;
  - el Gestor aprueba → `APPROVED`, o rechaza → `REJECTED`;
  - si el Subgestor rechaza, el Gestor nunca la ve;
  - después del paso 1, el Gestor la sigue viendo aunque se cancele;
  - reabrir y reenviar vuelve a empezar por el Subgestor;
  - el Generador puede cancelar en `INTERMEDIARY_APPROVED`.
- [X] T017 [US2] Aplicar `visibleTo()` en `index`/`show` de `ServiceRequestController.php` y en `ServiceRequestPolicy::view()`. Acotar la condición vieja por evaluación a `counterparty_organization_id IS NULL` (research R3).
- [X] T018 [US2] Agregar en `index` el filtro `status=INTERMEDIARY_APPROVED`. Agregar con `append()` en `index`/`show` los campos de `contracts/api.md`, respetando la máscara de la spec 006.
- [X] T019 [US2] Nueva `backend/app/Notifications/ServiceRequestIntermediaryApprovedNotification.php`, con audiencia `gestor`|`generator`:
  - avisar al Gestor (`service_requests.evaluate`) y al Generador (`service_requests.read`);
  - en la cadena, copia de la decisión final al Subgestor si no decidió él;
  - tests de destinatarios exactos, incluido que si el Subgestor rechaza el Gestor no recibe nada.

**Checkpoint**: US1 y US2 completas en el backend.

## Phase 5: User Story 3 — Cartera contra el destinatario (P2)

**Independent Test**: escenarios 1–4 de la US3 (quickstart 5).

- [X] T020 [US3] Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestConditionsTest.php`:
  - `counterparties` marca `cartera_blocked`;
  - `store`/`submit` dan 422 en `counterparty_organization_id` con bloqueo contra el destinatario;
  - un bloqueo contra el Gestor de la cadena no impide pedir al Subgestor;
  - un bloqueo que aparece después del Borrador impide el envío.
- [X] T021 [US3] Implementar en `ServiceRequestController.php`:
  - `counterparties()` con `cartera_blocked` (`WasteEligibilityService::carteraBlocks`);
  - en `store`, una sola comprobación de cartera contra el destinatario, en lugar de la comprobación por ítem.

## Phase 6: User Story 4 — Revalidación al enviar y al decidir (P2)

**Independent Test**: escenarios 1–6 de la US4 (quickstart 6 y 7).

- [X] T022 [US4] Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestConditionsTest.php`:
  - `submit` reúne en un solo 422, con la clave del ítem:
    - vínculo inactivo (Generador↔destinatario y Subgestor↔Gestor);
    - cartera;
    - residuo no APR, borrado o excluido de la sede;
    - evaluación inactiva o no técnicamente completa;
    - cantidad 0 o unidad inactiva;
    - fecha pasada.
  - `store`/`update` rechazan cantidad 0 y fecha pasada;
  - `approve` da 422 si un vínculo se inactivó, y `reject` sigue funcionando;
  - 409 con `expected_status` desactualizado.
- [X] T023 [US4] Extraer la validación por ítem de `resolveAndValidateItems()` a métodos reutilizables. Aplicarla en `submit` junto con los vínculos, la cartera, la sede y la fecha (`ServiceRequestController.php`). En `itemValidationRules()`: `estimated_quantity` `gt:0`. En `headerValidationRules()`: fecha `after_or_equal:today`, en la zona de la organización.
- [X] T024 [US4] En `ServiceRequestDecisionService.php`:
  - revisar los vínculos al aprobar;
  - comparar `expected_status` y lanzar el conflicto (409 con la versión vigente).
- [X] T025 [P] [US4] FR-027: test y defensa de la cabecera `APPROVED` en `backend/app/Http/Controllers/Api/Admin/TransportScheduleController.php` (`resolveAndValidateItems`). Test en `backend/tests/Feature/Admin/TransportScheduleControllerTest.php`.

## Phase 7: User Story 6 — Servicio exclusivo (P3, backend)

- [X] T026 [US6] Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestConditionsTest.php`:
  - `is_exclusive_service` se guarda en `store`/`update` en Borrador y no cambia después de enviar;
  - sale en `index`/`show`;
  - los correos de envío y decisión dicen "Servicio exclusivo".
- [X] T027 [US6] Implementar en `ServiceRequestController.php` (reglas, `store`/`update`), `ServiceRequestSubmittedNotification.php` y `ServiceRequestDecidedNotification.php`: tabla `MailBlock::details` con solicitud, generador, residuos y servicio exclusivo.

## Phase 7b: Decisiones del usuario del 2026-11-09 (backend)

- [X] T027a Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestDelegatedAndGeneratorViewTest.php` e implementación:
  - evaluación delegada de un paso (`WasteServiceRequest::isFullyDelegatedToCounterparty()`, `requiresIntermediaryApproval()`, `pendingDeciderOrganizationId()`): decide el Subgestor, queda `APPROVED`, sin correo al Gestor ni vínculo Subgestor↔Gestor como requisito; con un ítem no delegado, dos pasos;
  - el Generador no recibe correo en el primer paso (`ServiceRequestIntermediaryApprovedNotification` solo al Gestor);
  - vista del Generador (`ServiceRequestController::generatorChainView()`): `INTERMEDIARY_APPROVED` como `UNDER_REVIEW`, sin `intermediary_decided_*`, `requires_intermediary_approval: false`, `rejected_step: FINAL`; filtro `status`; cancelar sin cambios;
  - spec.md (decisiones 9 y 10, FR-004/FR-013/FR-021/FR-022/FR-026, matriz de correos), research.md (R2, R7, R7b) y contracts/api.md.
  - **Para la web (Phase 8)**: el Generador ya no recibe `INTERMEDIARY_APPROVED` ni `intermediary_decided_*`; el banner "Pendiente de la aprobación final del Gestor" no aplica a él.

## Phase 8: Web (US5, más las partes de pantalla de US3, US4 y US6)

- [X] T028 [P] En `frontend/packages/app/features/admin/api.ts` y `types.ts`:
  - `approveServiceRequest(id, {expectedStatus})` y `rejectServiceRequest(id, {expectedStatus, reason})`;
  - campos nuevos;
  - `cartera_blocked`;
  - retirar las funciones por ítem.
- [X] T029 [US5] Tests que fallan en `frontend/apps/next/features/admin/service-requests/ServiceRequestDetailScreen.test.tsx`:
  - banner del paso ("Pendiente del Subgestor", "Pendiente de la aprobación final del Gestor", Aprobada, Rechazada con motivo y paso);
  - "Aprobar solicitud"/"Rechazar solicitud" solo para quien decide;
  - el rechazo exige motivo;
  - 409 muestra el aviso y recarga;
  - no hay acciones por ítem;
  - insignia de servicio exclusivo.
- [X] T030 [US5] Implementar en `ServiceRequestDetailScreen.tsx`: panel de decisión (diálogo con motivo para rechazar), quién decidió cada paso y retiro de las acciones por ítem.
- [X] T031 [P] [US5] `ServiceRequestsListScreen.tsx` (+ test): etiqueta y filtro "Aprobada por el Subgestor", e insignia de exclusivo.
- [X] T032 [US3] [US4] [US6] `ServiceRequestWizard.tsx` (+ test):
  - casilla "Servicio exclusivo" en el paso 1, también en el resumen;
  - destinatarios con bloqueo de cartera marcados y deshabilitados;
  - cantidad > 0;
  - fecha deseada no pasada;
  - errores por ítem del envío.

## Phase 9: Polish & cierre

- [X] T033 Revisión de `especialista-seguridad` del backend: visibilidad del Gestor en la cadena, autorización por paso, rutas retiradas, escape en correos. Aplicar los hallazgos con su test.
  - Aplicados (2026-11-09) los hallazgos 1–5 y el del `per_page`: máscara del Generador en store/update/submit/reopen/cancel; Programación exige que la solicitud se vea desde la organización que programa (o el Gestor que autorizó al transportador) y responde un 422 genérico en `waste_service_request_id`; `lockForUpdate` en submit/reopen/cancel; sin `updated_by` en la vista del Generador; `per_page` ≤ 100. Tests en `ServiceRequestSecurityReviewTest.php` y `TransportScheduleControllerTest.php`. Quedan los hallazgos 6, 7, 9 y 10.
- [X] T034 `qa-test-runner`: suites completas de backend y web, más el chequeo de tipos.
- [X] T035 `/code-review` del diff completo y aplicar las correcciones.
  - Aplicados (2026-11-09) los 8 hallazgos: decisión del staff en filas viejas con varios Gestores; respaldo al workflow base para el paso intermedio en workflows propios; migración 100002 por catálogo; sede activa al enviar; index sin N+1 (`withDecisionAggregates`); `SubgestorGestorRelationship::isActiveBetween()` y `Organization::DEFAULT_TIMEZONE` compartidos; paso calculado una vez en el lock; docblock de visibilidad. Además `organization_timezone` en `/api/user`. Tests en `ServiceRequestCodeReviewTest.php` y `AuthTest.php`.
- [X] T036 Verificación en el navegador según `quickstart.md`, escenarios 1–8: Generador, Subgestor y Gestor, con los correos en Mailpit.
- [X] T037 Actualizar `.claude/skills/esquema-bd/SKILL.md`: columnas nuevas de `waste_service_requests` y el estado `INTERMEDIARY_APPROVED`. Actualizar la memoria `project_solicitud_cargue_specs_011_013.md` con el commit.

## Dependencies

- Phase 2 bloquea todo.
- US1 → US2: comparten `ServiceRequestDecisionService`.
- US3, US4 y US6 dependen de Phase 2. US4 (T024) depende de T010. US3, US4 y US6 tocan el mismo controlador, así que van en secuencia.
- Web (Phase 8) depende de los contratos de Phases 3–7. T028 puede empezar cuando T012 esté listo.
- Polish al final.

## Parallel opportunities

- T004 ∥ T005 (seeders distintos).
- T025 (Programación) ∥ T022–T024.
- T028 ∥ el backend de US3, US4 y US6. T031 ∥ T030 (archivos distintos).

## Implementation Strategy

- **MVP**: Phases 1–3 (flujo directo con decisión completa), demostrable sola.
- **Después**: US2 (cadena), que completa la decisión 1 del usuario; luego US3, US4 y US6 en el backend; la web en un bloque; y el cierre.
- **Commits sugeridos**: uno al terminar el backend de US1+US2, otro con US3, US4 y US6, y otro con la web y el cierre. Solo con la aprobación del usuario.
