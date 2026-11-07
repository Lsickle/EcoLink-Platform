# Tasks: Solicitud de descargue creada por el Generador (autotransporte)

**Input**: Design documents from `/specs/009-solicitud-descargue-generador/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios por la constitución (principio IV). Cada tarea de implementación va después de su test, que primero debe fallar (skill `tdd`).

**Antes de correr tests**: verificar que no haya ningún `artisan test` huérfano en el contenedor y correr solo tests filtrados (la suite completa solo en la fase final).

**Ejecutores**:
- Backend: agente `backend-laravel`.
- Web: agente `frontend-web`.
- Verificación: `qa-test-runner`.
- Revisión: `especialista-seguridad`.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: se puede hacer en paralelo (archivos distintos, sin dependencias pendientes)
- **[Story]**: historia de usuario de spec.md

---

## Phase 1: Setup

- [x] T001 Confirmar la línea base en verde y anotar los fallos previos si los hay:
  - backend: `vendor/bin/sail artisan test --compact --filter="UnloadRequest|ServiceRequest|PlantReceptionSchedule|ManifestUnload|TransportSchedule"`;
  - frontend: `npx vitest run features/admin/unload-requests features/admin/service-requests components/app-sidebar.test.tsx` (en `frontend/apps/next`).
  - **Línea base backend registrada (2026-11-06)**: 339 pasan, 0 fallan (`--parallel`, 230 s). Sin fallos previos. La línea base frontend queda a cargo de `frontend-web`.

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: esquema, estados, workflow, modelo, servicio de elegibilidad y visibilidad. Ninguna historia puede cerrarse sin esto.

### Esquema, estados y workflow

- [x] T002 Test de migración en `backend/tests/Feature/UnloadRequestTargetOrganizationSchemaTest.php`:
  - existen `unload_requests.target_organization_id` (FK `organizations`, NULL, indexada), `intermediary_decided_by` (FK `users`, NULL) e `intermediary_decided_at` (NULL);
  - las filas existentes quedan con NULL.
- [x] T003 Migración `backend/database/migrations/2026_11_06_000001_add_target_and_intermediary_decision_to_unload_requests_table.php` (data-model.md), con `down()`.
  - **Nota**: el prefijo `2026_11_06_000001` ya lo usaba `create_waste_evaluation_requests_table` y ya había migraciones del `2026_11_07`. El archivo real es `2026_11_08_000001_add_target_and_intermediary_decision_to_unload_requests_table.php`.
- [x] T004 Ampliar `backend/tests/Feature/UnloadRequestWorkflowSeederTest.php`:
  - existe el estado `INTERMEDIARY_APPROVED` ("Pendiente del Gestor", no inicial, no final);
  - existen las transiciones SUBMITTED→INTERMEDIARY_APPROVED, INTERMEDIARY_APPROVED→APPROVED e INTERMEDIARY_APPROVED→REJECTED;
  - **todas** las transiciones de `UNLOAD_REQUEST` admiten ADMINISTRADOR, además de LOGÍSTICA (envío) u OPERACIONES (decisión) (R4, decisión 10);
  - el seeder sigue siendo idempotente (correrlo dos veces no duplica nada).
- [x] T005 Agregar `INTERMEDIARY_APPROVED` a `backend/database/seeders/UnloadRequestStatusSeeder.php`, y las 3 transiciones y el rol ADMINISTRADOR en todas a `backend/database/seeders/UnloadRequestWorkflowSeeder.php`.

### Modelo y motor

- [x] T006 [P] Tests unitarios y de feature del modelo en `backend/tests/Feature/UnloadRequestModelTest.php`:
  - `requiresIntermediaryApproval()`: verdadero solo con destinatario distinto de la organización receptora;
  - `pendingDeciderOrganizationId()` en cada estado (data-model.md);
  - `isAccessibleBy()`: incluye al destinatario.
- [x] T007 Implementar en `backend/app/Models/UnloadRequest.php`:
  - `target_organization_id` en fillable;
  - relaciones `targetOrganization()` e `intermediaryDecidedBy()`;
  - `requiresIntermediaryApproval()`, `pendingDeciderOrganizationId()` y el append `pending_decider_organization_id`;
  - `isAccessibleBy()` ampliado.
- [x] T008 Test de `UnloadRequestWorkflowService`: al pasar a `INTERMEDIARY_APPROVED` se llenan `intermediary_decided_by/at` y no `decided_by/at`; al pasar a APPROVED o REJECTED, como hoy. Implementar en `backend/app/Services/UnloadRequestWorkflowService.php`.

### Servicio de elegibilidad compartido (R6, refactor sin cambio de comportamiento)

- [x] T009 Tests del servicio en `backend/tests/Feature/WasteEligibilityServiceTest.php`:
  - `eligibleApprovals()` devuelve solo residuos de la organización, en APR, con evaluación técnicamente completa atribuible a la contraparte y no excluidos de la sede;
  - con `$evaluatorGestorId`, solo las evaluaciones de ese Gestor con `forwarded_by` o `delegated_by` = contraparte (FR-010);
  - `branchExclusionErrors()` da los mismos mensajes que hoy;
  - `carteraBlocks($generatorOrgId, $counterpartyOrgId)`.
- [x] T010 Crear `backend/app/Services/WasteEligibilityService.php` moviendo la lógica de `eligibleWastes`, `branchExclusionErrors` y la consulta de cartera desde `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php`. Ese controlador pasa a usar el servicio **sin cambiar** respuestas ni mensajes.
- [x] T011 Correr `--filter=ServiceRequest` **sin modificar** sus tests: deben seguir verdes (SC-005, R6).

### Visibilidad

- [x] T012 Test en `backend/tests/Feature/Admin/UnloadRequestGeneratorSelfTransportTest.php` (archivo nuevo, helpers propios de la cadena G/A/S/B del quickstart):
  - `index` y `show` muestran la solicitud al destinatario;
  - un tercero sin relación recibe 403 o no la ve;
  - el actor sin tenant sigue con lista vacía.
- [x] T013 Implementar la visibilidad por destinatario en `index` y `show` de `backend/app/Http/Controllers/Api/Admin/UnloadRequestController.php`. Cargar `targetOrganization:id,legal_name`, `originBranch` e `intermediaryDecidedBy`, y aceptar el filtro `status=INTERMEDIARY_APPROVED`.

**Checkpoint**: la base está lista y las solicitudes automáticas y de cargue siguen verdes.

---

## Phase 3: User Story 1 — El Generador crea y envía una solicitud de descargue a un Gestor (Priority: P1) 🎯 MVP

**Goal**: el Generador crea, edita y elimina el Borrador y envía una solicitud a un Gestor vinculado. El Gestor la decide en un paso.

**Independent Test**: escenario 1 del quickstart.

### Backend — tests primero

- [x] T014 [US1] Tests de `GET unload-requests/counterparties` en `UnloadRequestGeneratorSelfTransportTest.php`:
  - solo vinculados activos, con `role` y `cartera_blocked`;
  - gateado por `unload_requests.create`;
  - EcoLink con `organization_id`.
- [x] T015 [US1] Tests de `GET unload-requests/receiving-branches` (destinatario Gestor):
  - un solo grupo con las sedes activas del Gestor, con dirección, municipio y departamento;
  - 422 si el destinatario no está vinculado;
  - no aparecen sedes inactivas.
- [x] T016 [US1] Tests de `GET unload-requests/eligible-wastes`: misma regla de elegibilidad que la solicitud de cargue; filtra por la sede de origen (spec 005); 422 si la sede de origen no es propia.
- [x] T017 [US1] Tests de `POST unload-requests`. Errores con su clave:
  - la solicitud nace en DRAFT, `SELF_TRANSPORT` (aunque se envíe COLLECTION, R5), transportador = actor y `target_organization_id` guardado;
  - 422 por:
    - destinatario no vinculado;
    - sede receptora de otra organización;
    - sede de origen ajena o inactiva;
    - residuo ajeno o no elegible;
    - residuo excluido de la sede de origen;
    - cantidad 0;
    - unidad inexistente;
    - fecha en el pasado;
    - vehículo inactivo o ajeno;
    - conductor no asignable;
    - cartera bloqueada (FR-016a).
- [x] T018 [US1] Tests de `PUT` y `DELETE unload-requests/{id}`:
  - solo en DRAFT, solo el transportador;
  - PUT reemplaza los ítems y aplica las mismas reglas;
  - DELETE hace soft delete;
  - 422 fuera de Borrador; 403 para otra organización.
- [x] T019 [US1] Tests de `submit`:
  - 422 sin vehículo o sin conductor;
  - revalida (residuo que dejó de estar APR, vínculo revocado, cartera bloqueada);
  - un usuario con **solo** ADMINISTRADOR puede enviar (R4).
- [x] T020 [US1] Tests de decisión en un paso:
  - el Gestor dueño de la sede aprueba o rechaza;
  - un usuario con solo ADMINISTRADOR puede decidir (R4);
  - 422 al aprobar si se revocó el vínculo Generador↔Gestor (FR-023); rechazar sí se permite.
- [x] T021 [US1] Ajustar `backend/tests/Feature/Admin/UnloadRequestControllerTest.php`: los tests de la creación manual "anticipada" pasan a usar destinatario y autotransporte (R5). Los de la automatización desde la programación **no se tocan** y deben seguir verdes (FR-026).

### Backend — implementación

  - **Nota (2026-11-06)**: por R5 también se ajustaron los *fixtures* (no las aserciones) de `PlantReceptionScheduleControllerTest` y `ManifestUnloadControllerTest`, que creaban su solicitud con la creación manual vieja. Helper compartido `selfTransportUnloadRequestPayload()` en `tests/Pest.php`; el fixture de "misma organización" (Modalidad 1) se arma como la automatización (D-PRG-13).
- [x] T022 [US1] Endpoints `counterparties`, `receivingBranches` (solo el caso Gestor por ahora) y `eligibleWastes` en `backend/app/Http/Controllers/Api/Admin/UnloadRequestController.php`, con sus rutas en `backend/routes/api.php`, declaradas **antes** de `unload-requests/{unloadRequest}`.
- [x] T023 [US1] Reescribir la validación de `store()` y crear `update()` y `destroy()` en `UnloadRequestController.php`:
  - las reglas de data-model.md, con `WasteEligibilityService`;
  - `assertVehicleBelongsToOrganization` más estricto (activo, `operational_status = ACTIVE`, sin eliminados);
  - `service_modality` fijada por el servidor;
  - log de auditoría `UNLOAD_REQUEST_UPDATED` y `UNLOAD_REQUEST_DELETED`.
- [x] T024 [US1] `submit()`: exige vehículo y conductor y revalida todas las reglas. `approve()`: verifica FR-023. Policy `decide()` en `backend/app/Policies/UnloadRequestPolicy.php` basada en `pendingDeciderOrganizationId()`.
- [x] T025 [US1] Correr `--filter=UnloadRequest`, `--filter=PlantReceptionSchedule`, `--filter=ManifestUnload` y `--filter=TransportSchedule`, y `vendor/bin/sail bin pint --dirty --format agent`.

### Web — tests primero

- [x] T026 [P] [US1] Tipos y funciones en `frontend/packages/app/features/admin/types.ts` y `api.ts`:
  - `fetchUnloadRequestCounterparties`, `fetchUnloadRequestReceivingBranches`, `fetchUnloadRequestEligibleWastes`, `updateUnloadRequest`, `deleteUnloadRequest`;
  - `target_organization_id` en el payload;
  - `target_organization`, `pending_decider_organization_id` y el estado `INTERMEDIARY_APPROVED` en `AdminUnloadRequest`.
- [x] T027 [US1] Tests de `frontend/apps/next/features/admin/unload-requests/UnloadRequestForm.test.tsx`:
  - campos obligatorios con `<Label required>` (convención del proyecto);
  - el selector de destinatario lista los vinculados y explica la cartera bloqueada;
  - la sede receptora muestra nombre y dirección;
  - al cambiar el destinatario o la sede de origen se quitan los residuos no elegibles y se avisa;
  - cantidad > 0;
  - guardar Borrador sin vehículo;
  - enviar exige vehículo y conductor;
  - los errores 422 del servidor se muestran en su campo.
- [x] T028 [US1] Tests de `UnloadRequestsListScreen.test.tsx`:
  - el botón "Nueva solicitud de descargue" solo aparece con `unload_requests.create`;
  - aparece la columna Destinatario;
  - el filtro de estado incluye "Pendiente del Gestor".
- [x] T029 [US1] Tests de `UnloadRequestDetailScreen.test.tsx`:
  - muestra destinatario, sede de origen y conductor;
  - Editar y Eliminar solo en Borrador para el transportador;
  - Aprobar y Rechazar solo si `pending_decider_organization_id` = la organización del usuario.

### Web — implementación

- [x] T030 [US1] Crear `frontend/apps/next/features/admin/unload-requests/UnloadRequestForm.tsx`, un formulario de una página con tres secciones:
  - **Destinatario y sedes**: destinatario, sede receptora, sede de origen;
  - **Residuos**: tabla de elegibles; cada ítem con cantidad, unidad (código de `measurement_units`) y embalaje;
  - **Transporte**: vehículo y conductor propios activos (`fetchVehicles`/`fetchTransportPersonnel`, como `CreateTransportScheduleForm.tsx`), fecha estimada y prioridad.

  Acciones: "Guardar borrador" y "Enviar solicitud". Verificar en el navegador que los Select cargan sus opciones (memoria: Selects que no muestran opciones).
- [x] T031 [US1] Páginas `frontend/apps/next/app/(dashboard)/admin/unload-requests/new/page.tsx` y `[id]/edit/page.tsx`, con `SetPageTitle` y el guard `unload_requests.create` o `.update`.
- [x] T032 [US1] Ajustar `UnloadRequestsListScreen.tsx` (botón, columna, estado y badge nuevos) y `UnloadRequestDetailScreen.tsx` (datos nuevos; botones Editar, Eliminar con AlertDialog, Aprobar y Rechazar según `pending_decider_organization_id`).
- [x] T033 [US1] Correr `npx vitest run features/admin/unload-requests` y el chequeo de tipos (`npx tsc --noEmit` en `frontend/apps/next`).

**Checkpoint**: la US1 funciona de punta a punta (MVP).

---

## Phase 4: User Story 2 — El Generador lleva residuos a un Subgestor, a una sede del propio Subgestor (Priority: P1)

**Goal**: el destinatario Subgestor, en su propia sede, decide en un paso.

**Independent Test**: escenario 2 del quickstart.

- [x] T034 [US2] Tests en `UnloadRequestGeneratorSelfTransportTest.php`:
  - con un Subgestor como destinatario, `receiving-branches` incluye el grupo del Subgestor (`is_target: true`);
  - `eligible-wastes` solo da los residuos atribuibles al Subgestor;
  - crear, enviar y decidir: decide el Subgestor en un paso (SUBMITTED→APPROVED);
  - cartera Generador↔Subgestor bloqueada → 422.
- [x] T035 [US2] Ajustar lo que falle en `UnloadRequestController.php` (se espera poco: la lógica de la US1 ya es por destinatario). Añadir un test web en `UnloadRequestForm.test.tsx` con un Subgestor como destinatario.
  - **Backend (2026-11-07)**: no hizo falta ningún cambio; los tests de T034 pasaron con la lógica de la US1. Falta el test web (`frontend-web`).

**Checkpoint**: las US1 y US2 funcionan independientemente.

---

## Phase 5: User Story 3 — Con un Subgestor, el Generador descarga en una sede del Gestor y aprueban los dos (Priority: P2)

**Goal**: sedes de los Gestores de la cadena, filtro FR-010 y aprobación en dos pasos.

**Independent Test**: escenario 3 del quickstart.

### Backend

- [x] T036 [US3] Tests de `receiving-branches` con un Subgestor como destinatario:
  - grupo del Subgestor más un grupo por cada Gestor con `subgestor_gestor_relationships` activo, con `legal_name` e `is_target: false`;
  - no aparecen los Gestores con vínculo revocado.
- [x] T037 [US3] Tests de `eligible-wastes` y `store` con una sede del Gestor B: solo residuos con `organization_id = B` y `forwarded_by` o `delegated_by = S` (FR-010). Un residuo de S evaluado por otro Gestor → 422.
- [x] T038 [US3] Tests de la aprobación en dos pasos:
  - B no puede aprobar ni rechazar en SUBMITTED (403);
  - S aprueba → INTERMEDIARY_APPROVED, con `intermediary_decided_by/at`;
  - B aprueba → APPROVED;
  - S rechaza en SUBMITTED → REJECTED con motivo;
  - B rechaza en INTERMEDIARY_APPROVED → REJECTED;
  - S no puede decidir en INTERMEDIARY_APPROVED;
  - revocar S↔B → 422 al aprobar en cualquier paso, rechazar sí se permite (FR-023);
  - con APPROVED se puede proponer la cita de recepción en la sede de B (FR-027).
- [x] T039 [US3] Test de la excepción a la spec 006: los endpoints existentes del Generador (preaprobados, evaluaciones, `service-requests/eligible-wastes`) **siguen** ocultando a B (FR-007, SC-004).
- [x] T040 [US3] Implementar:
  - los grupos de la cadena en `receivingBranches`;
  - el filtro del Gestor evaluador en `eligibleWastes` y en la validación de `store`/`update`/`submit`;
  - en `approve()`, la transición según el paso (SUBMITTED→INTERMEDIARY_APPROVED cuando `requiresIntermediaryApproval()`);
  - en `reject()`, el decisor según `pendingDeciderOrganizationId()`;
  - en FR-023, también el vínculo Subgestor↔Gestor.

  Archivos: `UnloadRequestController.php` y `UnloadRequestPolicy.php`.

### Web

- [x] T041 [US3] Tests en `UnloadRequestForm.test.tsx` y `UnloadRequestDetailScreen.test.tsx`:
  - las sedes aparecen agrupadas por organización, con el nombre del Gestor;
  - el detalle muestra "Pendiente del Gestor" y quién aprobó el primer paso;
  - solo quien decide el paso actual ve Aprobar y Rechazar.
- [x] T042 [US3] Implementar el Select agrupado de sedes (`SelectGroup` y `SelectLabel`) en `UnloadRequestForm.tsx`, y el paso intermedio en `UnloadRequestDetailScreen.tsx`.

**Checkpoint**: las tres historias funcionan.

---

## Phase 5b: Ajustes de la prueba en navegador (2026-11-07, decisiones 12 y 13)

- [x] T050 Test en `backend/tests/Feature/Admin/TransportPersonnelControllerTest.php` (o el archivo existente de conductores):
  - un Administrador de una organización con `can_generate_waste` y sin `can_transport_waste` puede crear, editar y listar su personal de transporte (FR-028);
  - una organización sin ninguna de las dos capacidades sigue recibiendo 403;
  - el Generador sigue sin poder crear programaciones de transporte ni rutas (no hereda nada más).
- [x] T051 Implementar FR-028 en `backend/app/Policies/TransportPersonnelPolicy.php` (`can_transport_waste` **o** `can_generate_waste`), y revisar si la pantalla de registro de conductores oculta algo por capacidad.
  - **Revisión**: el backend de conductores solo filtraba por capacidad en `create()`. En el frontend ninguna pantalla de personal de transporte usa `can_transport_waste` (solo programaciones, vínculos y autorizaciones), pero no se verificó en el navegador.
- [x] T052 Test de migración y de validación del auxiliar:
  - nueva columna `unload_requests.assistant_personnel_id` (FK `transport_personnel`, NULL, ON DELETE RESTRICT, como `transport_schedules.assistant_personnel_id`);
  - en store, update y submit: opcional; si viene, debe ser propio, activo, con vínculo activo y distinto del conductor (FR-014a);
  - el detalle lo carga.
- [x] T053 Implementar T052: migración, modelo y `UnloadRequestController`, reutilizando `AssertsTransportPersonnelIsAssignable`.
  - Migración `2026_11_08_000002_add_assistant_personnel_id_to_unload_requests_table.php`.
- [x] T054 Web: campo "Auxiliar" opcional en `UnloadRequestForm.tsx` (excluye al conductor elegido), en el detalle y en los tipos. Tests primero.

---

## Phase 6: Polish & Cross-Cutting Concerns

- [x] T043 Revisión de `especialista-seguridad` sobre el backend de la spec 009. Debe cubrir:
  - la visibilidad por destinatario;
  - la exposición de sedes de terceros y la excepción a la spec 006;
  - el IDOR en sedes, residuos, vehículos y conductores;
  - la Policy por paso;
  - el rol ADMINISTRADOR en el workflow.

  Presentar los hallazgos al usuario uno por uno antes de aplicarlos (memoria: revisar decisiones punto por punto).
- [x] T044 Aplicar los hallazgos aprobados con TDD.
- [x] T044a (A, decisión 14) Separar "ver" de "operar" en la cita de recepción:
  - el transportador, la receptora y, en la US3, el Subgestor destinatario operan la cita;
  - el Subgestor se registra con su propio rol, no como `GENERATOR`, y actúa del lado que pide: lo que propone el Gestor lo confirma el Generador o el Subgestor, y lo que proponen ellos lo confirma el Gestor;
  - tests de las tres partes y de un tercero sin relación (403).
- [x] T044b (B, decisión 15) `show()` y `index` solo exponen del conductor y del auxiliar el nombre, el tipo y número de documento y la licencia, y del vehículo la placa, el tipo y el estado. Test que comprueba que no salen `birth_date`, `gender`, `email`, `phone` ni `address`.
- [x] T044c (E) El destinatario y la receptora no ven los Borradores (ni en `index` ni en `isAccessibleBy`); el transportador sí.
- [x] T044d (C, D, F) `lockForUpdate` y nueva lectura del estado en `transition()`, `submit()` y `update()`; `rejection_reason` en la misma escritura; guarda contra NULL en `receivingOrganizationId()`. Tests de concurrencia simulada (estado cambiado entre la autorización y la escritura → 409/422).
- [x] T044e (G, H, I y endurecimiento 1, 2 y 5):
  - auditoría con `from`/`to`, organización decisora y motivo de rechazo;
  - `metadata` fuera del payload; `priority` con `Rule::in`; tope de la cantidad; `per_page` y `receiving_branch_id` validados;
  - campos del transportador fuera de `$fillable`;
  - `store()` exige `can_generate_waste`;
  - `intermediaryDecidedBy` sin `username`: solo la organización y la fecha.
  - **Notas (2026-11-07)**: `proposed_by_role` admite el valor nuevo `INTERMEDIARY` (VARCHAR(30) sin CHECK, sin migración). Cambios de forma de la API: `intermediary_decided_by` ya no viaja (ni como id ni como objeto); `vehicle`, `transport_personnel(.person)` y `assistant_personnel(.person)` traen solo las columnas de la decisión 15, y `vehicle.vehicle_type {id, name}`; `metadata` ya no se acepta en store/update; `priority` solo LOW/MEDIUM/HIGH/CRITICAL/NORMAL; `index` responde 422 con `per_page` fuera de 1..100. Pendiente de decisión: `branch_locations.read` para OPERACIONES (hallazgo de la prueba en navegador), no aplicado.
- [x] T045 Actualizar `.claude/skills/esquema-bd/SKILL.md` (y la copia del repo de docs) con las 3 columnas nuevas de `unload_requests` y el estado `INTERMEDIARY_APPROVED`.
  - **Nota (2026-11-07)**: `.claude/skills/esquema-bd` es una *junction* al repo de docs: es el mismo archivo, así que una sola edición actualiza las dos rutas. Agregado el punto 20 (spec 009) y referencias en el punto 18.
- [x] T046 `qa-test-runner`: `composer test` (en paralelo), toda la suite Vitest y `tsc`.
- [x] T047 `/code-review` sobre el diff de la spec 009.
- [x] T048 Verificación en el navegador con los escenarios 1 a 6 de `quickstart.md`, con usuarios de G, A, S y B. Confirmar que los Select cargan sus opciones.
- [x] T049 Commits con Conventional Commits y scope de dominio, p. ej. `feat(descargue): el Generador crea solicitudes de descargue en autotransporte (spec 009)`. El cambio del sidebar va en su propio commit: `feat(servicios): Solicitudes de Descargue en Servicios y Solicitudes de Cargue`.

---

## Dependencies & Execution Order

- **Setup (F1)** → **Foundational (F2)**: bloquea todo.
  - T002→T003; T004→T005; T006→T007; T008 después de T005/T007; T009→T010→T011; T012→T013.
- **US1 (F3)**: depende de F2.
  - Backend: T014–T021 (tests) → T022–T025.
  - Web: T026 en paralelo con el backend. T027–T029 → T030–T033 necesitan el backend de US1 para la verificación real, pero los tests web van con mocks.
- **US2 (F4)**: depende de US1.
- **US3 (F5)**: depende de US1. Puede ir en paralelo con US2 si se coordina el mismo controlador; mejor en secuencia.
- **Polish (F6)**: al final. T043 puede empezar en cuanto termine el backend de US3.

## Parallel Opportunities

- F2: T006 y T009 en paralelo (archivos distintos).
- US1: T026 (tipos/API web) en paralelo con T014–T024 (backend). Los tests web T027–T029 en paralelo entre sí.
- US3: los tests backend T036–T039 en paralelo entre sí. T041 en paralelo con T040.

## Implementation Strategy

1. **MVP**: F1 + F2 + US1. Validar el escenario 1 del quickstart y hacer demo al usuario.
2. **US2**: incremento pequeño, sobre todo de cobertura.
3. **US3**: dos pasos y la excepción a la spec 006.
4. **Polish**: seguridad, QA, revisión, navegador y commits.
