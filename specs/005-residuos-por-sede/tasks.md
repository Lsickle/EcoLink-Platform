# Tasks: Residuos por sede mediante exclusiones

**Input**: Design documents from `/specs/005-residuos-por-sede/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: OBLIGATORIOS (constitución, principio IV: TDD). Dentro de cada historia, el test se escribe primero y debe fallar antes de implementar. Backend: tests filtrados (`sail artisan test --filter=...`), no la suite completa.

**Organization**: por historia de usuario (spec.md). Rutas reales del monorepo: `backend/`, `frontend/apps/next/`, `frontend/packages/app/`.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: paralelizable (archivos distintos, sin dependencias pendientes)
- **[Story]**: US1–US5 de spec.md

---

## Phase 1: Setup

**Purpose**: dejar el esquema canónico al día antes de escribir la migración (constitución, principio I).

- [X] T001 Agregar `branch_waste_exclusions` (DDL y FKs de data-model.md) y marcar `wastes.branch_id` como "obsoleta para residuos de Generador (spec 005, FR-022)" en `.claude/skills/esquema-bd/SKILL.md`; replicar el mismo cambio en la copia canónica del skill en el repo de documentación (`C:\Users\david\OneDrive\Proyecto Web - Gestion de Servicios Ambientales`).

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: tabla, modelo y scope que usan todas las historias.

**⚠️ CRITICAL**: ninguna historia empieza antes de terminar esta fase.

- [X] T002 Test que falla en `backend/tests/Feature/Admin/BranchWasteExclusionTest.php`: la tabla existe con UNIQUE (branch_id, waste_id); `Waste::appliesToBranch($branchId)` devuelve los residuos sin exclusión en esa sede; borrar sede o residuo borra sus exclusiones en cascada.
- [X] T003 Migración `backend/database/migrations/2026_11_05_000001_create_branch_waste_exclusions_table.php` según data-model.md (UNIQUE, índice por `waste_id`, FKs con `CASCADE`, `created_by` con `SET NULL`).
- [X] T004 Modelo `backend/app/Models/BranchWasteExclusion.php` y relaciones `Branch::excludedWastes()` en `backend/app/Models/Branch.php` y `Waste::excludedBranches()` + `scopeAppliesToBranch()` en `backend/app/Models/Waste.php`; factory `backend/database/factories/BranchWasteExclusionFactory.php`. T002 en verde.

**Checkpoint**: el modelo de exclusiones existe y se puede consultar.

---

## Phase 3: User Story 1 - Excluir un residuo de una sede desde el detalle de la sede (Priority: P1) 🎯 MVP

**Goal**: pestaña Residuos en el detalle de la sede para ver Aplica/Excluido y, con `branches.update`, excluir o volver a incluir.

**Independent Test**: organización con 2 sedes y 3 residuos; excluir R1 de A → Excluido en A, Aplica en B; incluirlo → Aplica en A (quickstart 1–4, 11).

### Tests for User Story 1 ⚠️

- [X] T005 [US1] Tests que fallan en `backend/tests/Feature/Admin/BranchWasteExclusionTest.php` para `GET /api/admin/branches/{branch}/wastes`: lista solo residuos de Generador de la organización de la sede (no preaprobados ni plantillas), con `is_excluded`, `excluded_at`, `excluded_by`, búsqueda por nombre o código, filtro `excluded`, paginación y `can_manage`; 403 sin `branches.read` o con sede ajena; el personal de EcoLink ve la sede de cualquier organización (FR-006, FR-008).
- [X] T006 [US1] Tests que fallan en el mismo archivo para `POST` y `DELETE /api/admin/branches/{branch}/wastes/{waste}/exclusion`: idempotentes (201/200 y 200), 403 sin `branches.update`, 403 con sede de otra organización (FR-009), 422 con residuo de otra organización, preaprobado o plantilla (FR-004), `created_by` guardado (FR-002), `SecurityLog` `BRANCH_WASTE_EXCLUDED`/`BRANCH_WASTE_INCLUDED` solo cuando cambia algo, y ambos visibles en `GET /branches/{branch}/activity` (FR-010); excluir no modifica `waste_treatment_approvals` (FR-005).
- [X] T007 [P] [US1] Tests que fallan en `frontend/apps/next/features/admin/BranchDetailScreen.test.tsx`: pestaña "Residuos" con carga perezosa, tabla con estado Aplica/Excluido, búsqueda, botón Excluir/Incluir que llama al cliente y refresca la fila, y sin botones cuando `can_manage` es false.

### Implementation for User Story 1

- [X] T008 [US1] Controlador `backend/app/Http/Controllers/Api/Admin/BranchWasteController.php` (`index`, `exclude`, `include`) según contracts/api.md, con autorización vía `BranchPolicy` (`view`/`update`) y validación de misma organización; registrar `SecurityLog` con `metadata.branch_id` y `metadata.waste_id`. Comentarios con FR-0XX de la spec 005.
- [X] T009 [US1] Rutas en `backend/routes/api.php` junto a `branches/{branch}/users|contacts|activity`: `GET branches/{branch}/wastes`, `POST` y `DELETE branches/{branch}/wastes/{waste}/exclusion`.
- [X] T010 [US1] Agregar `BRANCH_WASTE_EXCLUDED` y `BRANCH_WASTE_INCLUDED` a `BRANCH_EVENTS` en `backend/app/Http/Controllers/Api/Admin/BranchController.php`. T005 y T006 en verde.
- [X] T011 [P] [US1] Tipos `AdminBranchWaste`/`BranchWastesResponse` en `frontend/packages/app/features/admin/types.ts` y funciones `fetchBranchWastes`, `excludeBranchWaste`, `includeBranchWaste` en `frontend/packages/app/features/admin/api.ts`.
- [X] T012 [US1] Pestaña "Residuos" en `frontend/apps/next/features/admin/BranchDetailScreen.tsx` (agregar `'residuos'` al estado `activeTab`, carga perezosa como Tratamientos, `<Table>` con búsqueda y paginación, botones según `can_manage`; textos de la pestaña Auditoría para los dos eventos nuevos). T007 en verde.

**Checkpoint**: US1 funciona y se demuestra sola (MVP).

---

## Phase 4: User Story 2 - La solicitud de servicio solo ofrece los residuos de la sede (Priority: P1)

**Goal**: residuos elegibles filtrados por Sede Solicitante; el backend rechaza ítems de residuos excluidos; el asistente marca los ítems que no aplican al cambiar de sede.

**Independent Test**: R1 aprobado y excluido de A → no se ofrece con sede A, sí con sede B; guardar un ítem de R1 con sede A → 422 (quickstart 5–7).

### Tests for User Story 2 ⚠️

- [X] T013 [US2] Tests que fallan en `backend/tests/Feature/Admin/ServiceRequestControllerTest.php`: `eligible-wastes?branch_id=A` omite residuos excluidos de A (FR-011); `branch_id` de otra organización → 422; sin `branch_id` sigue igual; `POST` con ítem excluido de la sede → 422 `items.{i}.waste_id` con nombre de residuo y sede (FR-012); `PUT` que cambia `branch_id` a una sede donde un ítem existente está excluido → 422 (FR-013); `POST /service-requests/{id}/submit` con un ítem cuyo residuo se excluyó de la sede después de guardar el borrador → 422 (FR-012, "al enviar"); solicitud fuera de DRAFT no se afecta (FR-014). Citar RN-056 y D-S06.
- [X] T014 [P] [US2] Tests que fallan en `frontend/apps/next/features/admin/service-requests/ServiceRequestWizard.test.tsx`: `fetchEligibleWastesForCounterparty` se llama con la sede elegida y se vuelve a llamar al cambiarla; ítems ya agregados que no aplican en la nueva sede se marcan y "Enviar" queda deshabilitado hasta quitarlos; el error 422 de `items.{i}.waste_id` se muestra.

### Implementation for User Story 2

- [X] T015 [US2] `eligibleWastes()` en `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php`: aceptar `branch_id` opcional, validar que pertenece a la organización generadora y aplicar `appliesToBranch` en el `whereHas('waste', ...)`.
- [X] T016 [US2] Validación de ítems en `store()` y `update()` del mismo controlador (bucle existente de D-S06): una sola consulta de exclusiones para la sede efectiva y los `waste_id` del payload; en `update()` validar todos los ítems resultantes cuando cambia `branch_id`; en `submit()` revalidar los ítems guardados contra la sede (junto a las validaciones existentes de aprobación y cantidad). T013 en verde.
- [X] T017 [US2] Cliente: parámetro opcional `branchId` en `fetchEligibleWastesForCounterparty` en `frontend/packages/app/features/admin/api.ts`.
- [X] T018 [US2] `frontend/apps/next/features/admin/service-requests/ServiceRequestWizard.tsx`: pasar `state.branchId` al pedir residuos elegibles, recargar al cambiar la sede, marcar los ítems no aplicables antes de guardar (el backend rechaza guardar y enviar con ellos, FR-012/FR-013), sumar un ítem "Residuos aplican en la sede" a la lista de verificación y bloquear el envío. T014 en verde.

**Checkpoint**: US1 + US2 dan la funcionalidad completa de exclusión con efecto real.

---

## Phase 5: User Story 3 - Declarar un residuo sin elegir sede (Priority: P2)

**Goal**: quitar "Sede Generadora" del asistente y dejar de usar `wastes.branch_id` en residuos de Generador.

**Independent Test**: declarar un residuo completo sin sede → se declara y aparece Aplica en todas las sedes (quickstart 8).

### Tests for User Story 3 ⚠️

- [X] T019 [P] [US3] Tests que fallan en `backend/tests/Feature/Admin/WasteControllerTest.php`: `POST`/`PUT /api/admin/wastes` ignoran `branch_id` (no se guarda); `submit` declara sin sede; `GET /api/admin/wastes` ya no filtra por `branch_id`; un residuo declarado aplica en todas las sedes (`appliesToBranch`), también el declarado a partir de un preaprobado (spec 004, US3-3). Ajustar los tests existentes que envían o esperan `branch_id` en residuos de Generador.
- [X] T020 [P] [US3] Tests que fallan en `frontend/apps/next/features/admin/waste/WasteWizard.test.tsx` (no hay campo "Sede Generadora", ni ítem de sede en las listas de verificación, ni sede en el resumen; se declara sin sede) y en `frontend/apps/next/features/admin/waste/WasteDetailScreen.test.tsx` (el encabezado no muestra la sede del residuo). Ajustar los tests existentes que la esperaban (p. ej. el de los `*` del Paso 1).

### Implementation for User Story 3

- [X] T021 [US3] `backend/app/Http/Controllers/Api/Admin/WasteController.php`: quitar `branch_id` de las reglas de validación (`store`/`update`), de `assertBranchBelongsToOrganization` en esos flujos y del filtro de `index()`; dejar comentario con FR-022 y R4. No tocar `PreapprovedWasteController`. T019 en verde.
- [X] T022 [US3] `frontend/apps/next/features/admin/waste/WasteWizard.tsx`: quitar el campo Sede Generadora del Paso 1, la carga de sedes, `branchId` del estado y del payload, los ítems de sede en `finalChecklist`/`stepChecklist` y la sede del resumen y de la confirmación. Quitar `branch` de `frontend/apps/next/features/admin/waste/WasteDetailScreen.tsx` (línea del encabezado). T020 en verde.

**Checkpoint**: el asistente declara para toda la organización.

---

## Phase 6: User Story 4 - Carga masiva con sede opcional (Priority: P2)

**Goal**: columna `sede` opcional; con sede → exclusiones para las demás sedes activas.

**Independent Test**: organización con sedes A, B, C; fila sin sede → aplica en las 3; fila con sede A → excluido de B y C (quickstart 9).

### Tests for User Story 4 ⚠️

- [X] T023 [P] [US4] Tests que fallan en `backend/tests/Feature/Admin/WasteBulkImportTemplateTest.php`: el encabezado `sede` no lleva `*` rojo y su nota explica "vacío = todas las sedes; con sede = solo esa sede" (FR-017, modifica FR-003 de la spec 003).
- [X] T024 [P] [US4] Tests que fallan en `backend/tests/Feature/Admin/WasteBulkImportControllerTest.php`: fila sin sede se acepta y no crea exclusiones (FR-018); fila con sede A crea exclusiones para B y C activas y no para una sede inactiva (FR-019); sede inexistente, inactiva o ambigua sigue rechazando la fila (FR-020); si la fila falla, no quedan exclusiones (misma transacción). Ajustar el test existente que exigía sede.

### Implementation for User Story 4

- [X] T025 [US4] `backend/app/Services/WasteBulkImportTemplate.php`: sacar `sede` de los obligatorios y cambiar su nota. T023 en verde.
- [X] T026 [US4] `backend/app/Services/WasteBulkImportService.php`: quitar `sede` de `REQUIRED_COLUMNS`; `resolveBranchId` devuelve `null` si viene vacía; ya no escribir `wastes.branch_id`; si hay sede, dentro de la transacción de la fila insertar exclusiones para las demás sedes activas de la organización; el resultado por fila informa la sede o "Todas las sedes". Actualizar el docblock (FR-011 de la spec 003 modificado). T024 en verde.
- [X] T026b [US4] `frontend/apps/next/features/admin/WasteBulkImportScreen.tsx` (+ `WasteBulkImportScreen.test.tsx`, test primero): la columna Sede del resultado muestra "Todas las sedes" cuando `branch_name` es null, y el texto de ayuda deja claro que la sede es opcional.

**Checkpoint**: carga masiva coherente con el modelo de exclusiones.

---

## Phase 7: User Story 5 - Una sede nueva recibe todos los residuos (Priority: P3)

**Goal**: verificar que crear una sede no requiere pasos adicionales.

**Independent Test**: crear sede D → todos los residuos Aplica en D, incluidos los cargados solo para A (quickstart 10).

- [X] T027 [US5] Test en `backend/tests/Feature/Admin/BranchWasteExclusionTest.php`: con residuos excluidos de varias sedes, crear una sede por `POST /api/admin/branches` → `GET /branches/{nueva}/wastes` los lista todos con `is_excluded = false` y `eligible-wastes?branch_id={nueva}` ofrece todos los aprobados (FR-003). Casos límite: un residuo excluido de todas las sedes no se ofrece en ninguna; una sede inactivada y reactivada conserva sus exclusiones. Debe pasar sin código nuevo; si falla, corregir en `BranchController::store()`.

**Checkpoint**: las cinco historias funcionan.

---

## Phase 8: Polish & Cross-Cutting Concerns

- [X] T028 Revisión de seguridad con `especialista-seguridad` sobre `BranchWasteController`, la validación de ítems y el `branch_id` de `eligible-wastes` (IDOR de sede/residuo, aislamiento multi-tenant, personal de EcoLink); aplicar los hallazgos críticos o altos (constitución, principio V).
- [X] T029 [P] Correr `qa-test-runner`: Pest filtrado de los 5 archivos de test tocados + `composer test` completo una vez al final, Vitest de las 3 pantallas y `npx tsc --noEmit -p .` en `frontend/apps/next`.
- [X] T030 [P] Registrar en Linear (team EcoLink, `lote:residuos-*`) la deuda "eliminar `wastes.branch_id` para residuos de Generador" (R4). Registrado: ECO-416; tope de per_page transversal: ECO-417.
- [X] T031 Validación manual en navegador con los escenarios de `specs/005-residuos-por-sede/quickstart.md` (incluido que los Select de sede cargan opciones).
- [X] T032 `/code-review` del diff y commits con Conventional Commits: `feat(residuos): ... (spec 005)`.

---

## Phase 9: User Story 6 - Sucursales desde el detalle del residuo (Priority: P2, agregada 2026-11-05)

**Goal**: pestaña Sucursales en el detalle del residuo para ver y gestionar exclusiones (FR-023 a FR-025).

**Independent Test**: excluir el residuo de una sede desde su detalle y verlo Excluido en la pestaña Residuos de esa sede.

- [X] T034 [US6] Tests que fallan en `backend/tests/Feature/Admin/BranchWasteExclusionTest.php` para `GET /api/admin/wastes/{waste}/branches` según contracts/api.md: todas las sedes de la organización con `is_excluded`/`excluded_at`/`excluded_by`, `can_manage`, 403 sin `branches.read` o sin acceso al residuo, personal de EcoLink ve cualquiera, 422 con preaprobado de referencia o plantilla.
- [X] T035 [US6] Implementar el endpoint (acción nueva en `backend/app/Http/Controllers/Api/Admin/BranchWasteController.php` o controlador hermano) y su ruta en `backend/routes/api.php`. T034 en verde.
- [X] T036 [P] [US6] Tests que fallan en `frontend/apps/next/features/admin/waste/WasteDetailScreen.test.tsx` y en un test nuevo del panel: pestaña Sucursales visible solo con `branches.read` y solo para residuos de Generador, carga perezosa, estados Aplica/Excluido, botones según `can_manage`, ícono "?" con la explicación (FR-025).
- [X] T037 [US6] Cliente `fetchWasteBranches` en `frontend/packages/app/features/admin/api.ts` y `types.ts`; panel `frontend/apps/next/features/admin/waste/WasteBranchesPanel.tsx`, reutilizando `excludeBranchWaste`/`includeBranchWaste`; pestaña en `WasteDetailScreen.tsx`. T036 en verde.

## Dependencies & Execution Order

### Phase Dependencies

- **Setup (T001)** → **Foundational (T002–T004)** → historias.
- **US1 (Phase 3)** y **US2 (Phase 4)** dependen solo de Foundational; pueden avanzar en paralelo (backend de US2 no necesita la pestaña).
- **US3 (Phase 5)** es independiente de US1/US2 en código, pero se entrega después de US1 (spec: sin exclusiones, quitar el campo dejaría sin forma de expresar "no aplica").
- **US4 (Phase 6)** depende de Foundational (inserta exclusiones).
- **US5 (Phase 7)** depende de US1 (endpoint de la pestaña) y de T015 (US2).
- **Polish** al final.

### Within Each User Story

- Tests primero, en rojo → backend → cliente (`api.ts`/`types.ts`) → pantalla.
- `ServiceRequestController.php` lo tocan T015 y T016: secuenciales.
- `WasteBulkImportService.php` y `WasteBulkImportTemplate.php`: archivos distintos, pero T025 antes de T026 por claridad del diff.

### Parallel Opportunities

- T007 (test frontend US1) en paralelo con T005/T006.
- T011 (cliente) en paralelo con T008–T010.
- T014 en paralelo con T013; T019 y T020; T023 y T024.
- Tras Foundational: backend de US1, US2, US3 y US4 tocan controladores distintos y pueden ir en paralelo si se usan agentes separados.

## Parallel Example: User Story 1

```text
backend-laravel: T005, T006 → T008, T009, T010
frontend-web:    T007, T011 → T012 (contra el contrato de contracts/api.md)
```

## Implementation Strategy

### MVP First

1. Setup + Foundational (T001–T004).
2. US1 (T005–T012): la organización ya puede marcar exclusiones.
3. US2 (T013–T018): las exclusiones restringen solicitudes. **Primer punto de entrega con valor real.**

### Incremental Delivery

4. US3 (T019–T022): quitar la sede del asistente, que es el pedido original.
5. US4 (T023–T026): carga masiva.
6. US5 (T027): verificación.
7. Polish (T028–T032).

### Ejecución con subagentes

- `backend-laravel`: T001–T006, T008–T010, T013, T015, T016, T019, T021, T023–T027.
- `frontend-web`: T007, T011, T012, T014, T017, T018, T020, T022, T026b.
- `qa-test-runner`: T029. `especialista-seguridad`: T028.

## Notes

- `[P]` = archivos distintos, sin dependencias pendientes.
- Verificar que cada test falla antes de implementar.
- Commit por historia o grupo lógico.
- No tocar `PreapprovedWasteController` ni el catálogo de preaprobados (fuera de alcance).
