---
description: "Tareas de implementación — 004 Declarar un residuo a partir de un residuo preaprobado"
---

# Tasks: Declarar un residuo a partir de un residuo preaprobado

**Input**: `specs/004-declarar-desde-preaprobado/`: plan.md, spec.md, research.md (D1–D9), data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios. La constitución (Principio IV) exige TDD con el skill `tdd`. Cada test se escribe primero y tiene que fallar antes de la implementación.

**Comandos**:
- Backend (desde `backend/`): `docker compose exec -T laravel.test php artisan test --compact <archivo>`, más `vendor/bin/pint --dirty` dentro del contenedor.
- Frontend (desde `frontend/apps/next`): `yarn vitest run <archivo>`, `yarn tsc --noEmit -p .` y ESLint comparado con la línea base.

**Delegación**:
- Las tareas backend las hace `backend-laravel` y las frontend `frontend-web`, ambos desde el hilo principal.
- El frontend de cada historia arranca cuando su contrato backend está en verde.

## Formato: `[ID] [P?] [Story] Descripción`

---

## Phase 1: Setup

- [X] T001 Confirmar el entorno: Sail arriba, migraciones al día y línea base de ESLint/tsc del frontend anotada en `specs/004-declarar-desde-preaprobado/quickstart.md`. Para ESLint/tsc basta con anotar el conteo actual de errores.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T002 Escribir la migración `backend/database/migrations/2026_11_04_000001_add_preapproved_source_to_wastes.php` (data-model.md):
  - `preapproved_source_approval_id`: FK nullable a `waste_treatment_approvals` con `nullOnDelete`, más un índice;
  - `preapproved_source_mode`: `varchar(20)` nullable;
  - un `down()` reversible.
- [X] T003 Agregar a `backend/app/Models/Waste.php`:
  - las constantes `PREAPPROVED_SOURCE_TEMPLATE`/`_SUGGESTION`;
  - la relación `preapprovedSourceApproval()` y `isClassificationLocked()`.
  Las columnas nuevas quedan fuera de `$fillable` y de `validationRules()`.
- [X] T004 [P] Escribir el test `backend/tests/Feature/Admin/PreapprovedVisibilityServiceTest.php`, que falla primero. Casos:
  - relación directa activa, visible;
  - relación inactiva, no visible;
  - Gestor alcanzado vía Subgestor con ambas relaciones activas, visible;
  - Subgestor con una de las dos relaciones inactiva, no visible;
  - la propia organización, excluida;
  - un preaprobado inactivo, no visible;
  - una evaluación técnica no `APPROVED` o inactiva, no visible (FR-004);
  - un residuo que no es `PREAPPROVED`, no visible.
- [X] T005 Implementar `backend/app/Services/PreapprovedVisibilityService.php` con `visibleGestorOrganizationIds(int)` y `visibleApprovalsQuery(int)` (research D2) hasta que T004 pase.

**Checkpoint**: migración aplicada, `PreapprovedVisibilityServiceTest` en verde.

---

## Phase 3: User Story 1 — Solo se ven preaprobados con relación comercial activa (P1) 🎯 MVP

**Goal**: cerrar la exposición entre organizaciones de la sugerencia pasiva (FR-001–FR-005, FR-017).

**Independent Test**: un Generador con relación solo con el Gestor A recibe en `preapproved-matches` los preaprobados de A y nunca los de B. Intentar `use` con un preaprobado de B responde 404, el mismo cuerpo que con un id inexistente.

- [X] T006 [US1] Agregar tests a `backend/tests/Feature/Admin/WasteTreatmentApprovalControllerTest.php`, que fallan primero:
  - `preapproved-matches` filtra por visibilidad, incluido el Gestor vía Subgestor;
  - la regla se calcula sobre la organización dueña del residuo, aunque declare staff o un Gestor a nombre del Generador (FR-002);
  - `use` con un preaprobado no visible responde 404 indistinguible (FR-005).
- [X] T007 [US1] Filtrar `preapprovedMatches()` y `usePreapprovedMatch()` en `backend/app/Http/Controllers/Api/Admin/WasteTreatmentApprovalController.php` con `PreapprovedVisibilityService`, usando `waste.organization_id`.
- [X] T008 [US1] Correr el archivo de test completo de `WasteTreatmentApprovalControllerTest.php`. Ajustar las fixtures existentes que dependían de ver preaprobados sin relación, creando la relación activa sin cambiar el sentido del test.

**Checkpoint**: US1 se puede entregar sola.

---

## Phase 4: User Story 4 — Sugerencia pasiva: herencia diferida a la declaración (P2)

> Va antes que US2 porque US2 reutiliza el servicio de herencia y la herencia dentro de `submit()` (plan, orden de implementación).

**Goal**: usar la sugerencia en un Borrador solo deja elegido el tratamiento; al declarar se hereda la aprobación técnica y el residuo queda Clasificado (FR-011–FR-013, FR-017b, FR-017c, FR-019).

**Independent Test**:
- en un Borrador, `use` responde 200 con `inherited:false` y el residuo sigue en `BR`;
- `submit` deja el residuo en `CLS` con la evaluación técnica `APPROVED` heredada;
- si antes de declarar se quitan las corrientes y los UN compartidos, el residuo queda `DEC` y la respuesta trae `preapproved_warning`.

### Tests

- [X] T009 [P] [US4] Agregar y reescribir tests en `backend/tests/Feature/Admin/WasteTreatmentApprovalControllerTest.php`:
  - `use` en `BR` registra el origen con `mode=SUGGESTION`, sin crear evaluación ni cambiar el estado, y emite `WASTE_PREAPPROVED_SOURCE_SET`;
  - `use` en `DEC`/`REV` hereda en el momento y responde 201, como hoy;
  - `use` con una evaluación activa del mismo `branch_treatment_id` responde 422 (FR-012).
  Hay que reescribir primero los tests actuales que esperan `CLS` desde `BR`.
- [X] T010 [P] [US4] Agregar tests de `submit` en `backend/tests/Feature/Admin/WasteControllerTest.php`:
  - con origen `SUGGESTION` válido, hereda (`CLS`, `technical_status=APPROVED` con quién y cuándo del origen, comercial `DRAFT`, `is_preapproved=true`, `preapproved_by_organization_id`), emite `WASTE_TREATMENT_APPROVAL_PREAPPROVED_INHERITED` y la respuesta trae `inherited_treatment_approval`;
  - si fallan las validaciones de la declaración, no hay herencia y el residuo sigue en `BR`;
  - con el origen ya no visible, o sin corriente/UN compartidos, queda `DEC`, se limpia el origen, la respuesta trae `preapproved_warning` y se emite `WASTE_PREAPPROVED_INHERITANCE_SKIPPED`;
  - nunca pasa a `APR`.

### Implementación

- [X] T011 [US4] Extraer `backend/app/Services/PreapprovedTreatmentInheritanceService.php` con `inherit(Waste, WasteTreatmentApproval $source, User $actor)` desde el cuerpo actual de `usePreapprovedMatch()`. Hace:
  - la copia de términos y el `forceFill` técnico desde el origen;
  - `is_preapproved` y `preapproved_by_organization_id`;
  - el paso a `CLS` vía la lógica de `syncWasteStatus`;
  - la auditoría.
  Agregar `canInherit(Waste, WasteTreatmentApproval): ?string` (motivo de rechazo o `null`) para revalidar visibilidad, duplicado y, en `SUGGESTION`, la coincidencia por corriente/UN.
- [X] T012 [US4] Cambiar `usePreapprovedMatch()` en `backend/app/Http/Controllers/Api/Admin/WasteTreatmentApprovalController.php`:
  - con el residuo en `BR`: `forceFill` del origen (`SUGGESTION`), 200 `{waste, inherited:false}`;
  - fuera de `BR`: delegar en el servicio, 201 `{treatment_approval, inherited:true}`.
  Actualizar el docblock viejo que dice "pendiente del Gestor".
- [X] T013 [US4] Integrar la herencia en `submit()` de `backend/app/Http/Controllers/Api/Admin/WasteController.php`, dentro de una transacción y después de las validaciones existentes (contracts/api.md). Devolver `inherited_treatment_approval` y `preapproved_warning`.
- [X] T014 [P] [US4] Agregar al cliente `frontend/packages/app/features/admin/api.ts`:
  - `submitWaste` tipado con `inherited_treatment_approval` y `preapproved_warning`;
  - la respuesta de `usePreapprovedMatch` con `inherited`.
- [X] T015 [US4] Escribir los tests primero y luego cambiar `frontend/apps/next/features/admin/waste/WasteWizard.tsx` y `WasteWizard.test.tsx`. Hay que cubrir:
  - el mensaje al usar la sugerencia en Borrador: "Tratamiento elegido. Al declarar, el residuo heredará la aprobación técnica y quedará Clasificado; falta la aprobación final.";
  - al declarar, mostrar el aviso `preapproved_warning` si viene, o confirmar la herencia;
  - el botón Declarar ya no falla después de usar la sugerencia.
- [X] T016 [P] [US4] Escribir los tests primero y luego cambiar `frontend/apps/next/features/admin/waste/WasteDetailScreen.tsx` y `WasteDetailScreen.test.tsx`: el mensaje de la sugerencia en el detalle (`DEC`/`REV`) dice que la aprobación técnica quedó heredada y que el residuo pasó a Clasificado.
- [X] T017 [P] [US4] Escribir los tests primero y luego cambiar el texto "Al usarlo" de `frontend/apps/next/features/admin/waste/PreapprovedTreatmentInfo.tsx` y su `.test.tsx` (FR-017c). Hoy el test afirma "no queda aprobado automáticamente"; hay que reemplazar esa aserción por la del texto real.

**Checkpoint**: escenario 5 del quickstart verificable con tests.

---

## Phase 5: User Story 2 — Declarar a partir de un preaprobado con la tarjeta (P1)

**Goal**: la tarjeta "Residuo Preaprobado" queda habilitada. El servidor copia datos, clasificación (fija) y SDS. Al declarar se hereda (FR-006–FR-016, FR-018).

**Independent Test**:
- aplicar un preaprobado visible a un Borrador deja la clasificación idéntica y `mode=TEMPLATE`;
- `PUT waste-streams` responde 422;
- `submit` deja el residuo en `CLS`;
- `DELETE preapproved-source` vuelve a dejar editable la clasificación.

### Tests

- [X] T018 [P] [US2] Escribir el test `backend/tests/Feature/Admin/WastePreapprovedSourceTest.php`, que falla primero:
  - **catálogo**: solo muestra los visibles, con búsqueda ILIKE, `per_page` ≤ 50 y sin precios ni notas internas; si el residuo no está en `BR`, 422; sin `update` sobre el residuo, 403;
  - **POST**:
    - copia los campos y la clasificación, y omite los catálogos inactivos;
    - recalcula `waste_danger` y fija `TEMPLATE`;
    - responde 404 indistinguible si no es visible o no existe;
    - responde 422 fuera de `BR`;
    - volver a aplicar reemplaza todo (FR-015);
    - emite `WASTE_PREAPPROVED_SOURCE_SET`;
  - **DELETE**: limpia el origen sin tocar los datos, emite `_CLEARED` y responde 422 fuera de `BR`;
  - **cambios posteriores**: si el Gestor cambia el preaprobado, el residuo no se modifica (FR-016).
- [X] T019 [P] [US2] Agregar tests a `backend/tests/Feature/Admin/WasteControllerTest.php`:
  - los tres `sync*()` responden 422 con `TEMPLATE` en `BR` y en `CLS`, también para staff (D5);
  - con `SUGGESTION` o sin origen, siguen funcionando;
  - `GET wastes/{id}` incluye `preapproved_source`, y después de declarar se conserva (FR-014);
  - `submit` con `TEMPLATE` hereda y no exige coincidencia (la clasificación es la del origen).
- [X] T020 [P] [US2] Agregar un test a `backend/tests/Feature/Admin/WasteTreatmentApprovalControllerTest.php`: `preapproved-matches` devuelve `[]` con `TEMPLATE` (FR-018).

### Implementación

- [X] T021 [US2] Implementar `backend/app/Services/PreapprovedSourceApplier.php`:
  - `apply(Waste, WasteTreatmentApproval, User)`: copia los campos con `forceFill`, sincroniza la clasificación omitiendo inactivos, recalcula `waste_danger`, fija el origen y deja un hook para la SDS de T030;
  - `clear(Waste, User)`.
- [X] T022 [US2] Crear `backend/app/Http/Controllers/Api/Admin/WastePreapprovedSourceController.php` con `catalog`, `store` y `destroy` (contracts/api.md), y registrar las rutas en `backend/routes/api.php` bajo el grupo admin de residuos.
- [X] T023 [US2] Aplicar el bloqueo en `syncWasteStreams`, `syncUnCodes` y `syncHazardCharacteristics` de `backend/app/Http/Controllers/Api/Admin/WasteController.php` (422, mensaje de contracts/api.md), y agregar `preapproved_source` en `show()`.
- [X] T024 [US2] Devolver `[]` en `preapprovedMatches()` cuando el residuo está en `TEMPLATE`, en `backend/app/Http/Controllers/Api/Admin/WasteTreatmentApprovalController.php`.
- [X] T025 [P] [US2] Agregar al cliente `frontend/packages/app/features/admin/api.ts`:
  - `fetchWastePreapprovedCatalog`, `applyPreapprovedSource` y `clearPreapprovedSource`;
  - los tipos `PreapprovedCatalogItem` y `PreapprovedSource`;
  - `preapproved_source` en el tipo del residuo.
- [X] T026 [P] [US2] Escribir los tests primero y luego crear `frontend/apps/next/features/admin/waste/PreapprovedPicker.tsx` y `PreapprovedPicker.test.tsx`. Es el catálogo con búsqueda y paginación; muestra nombre, Gestor, corrientes y UN, y tratamiento con su sede. Debe tener estado vacío ("No hay residuos preaprobados de tus Gestores") y estado de carga.
- [X] T027 [US2] Escribir los tests primero y luego cambiar `frontend/apps/next/features/admin/waste/WasteWizard.tsx` y `WasteWizard.test.tsx`:
  - **tarjeta**: habilitada, sin "Próximamente"; al elegirla se guarda el Borrador (`persist()`) y se abre `PreapprovedPicker`;
  - **al aplicar**: se refrescan los datos desde la respuesta y la clasificación se muestra bloqueada, con la explicación y el preaprobado de origen;
  - **cambio de opción**: volver a "Residuo Nuevo" llama a `clearPreapprovedSource`, y elegir otro reemplaza;
  - **sugerencia pasiva**: oculta con `TEMPLATE`;
  - **reapertura**: al reabrir un Borrador con origen se restaura el modo.
- [X] T028 [P] [US2] Escribir los tests primero y luego cambiar `frontend/apps/next/features/admin/waste/WasteDetailScreen.tsx` y su `.test.tsx` para mostrar el origen (`preapproved_source`: preaprobado, Gestor y modo) en el detalle del residuo.

**Checkpoint**: escenarios 2–4 del quickstart verificables con tests.

---

## Phase 6: User Story 3 — Ficha de seguridad del preaprobado y ajuste posterior (P2)

**Goal**:
- el Gestor adjunta una SDS opcional al preaprobado;
- esa SDS se copia al residuo al aplicar;
- el Generador puede reemplazarla hasta `APR`/`SUS`;
- en un residuo peligroso no se puede quitar la ficha sin reemplazarla (FR-010b, FR-016b–e).

**Independent Test**:
- el Gestor sube la SDS a su preaprobado y otro Gestor recibe 403/404;
- al aplicar ese preaprobado, el residuo tiene su propia fila `files` con otro `storage_path`;
- reemplazarla en `CLS` funciona y en `APR` responde 403;
- borrar la última SDS de un peligroso en `DEC` responde 422.

### Tests

- [X] T029 [P] [US3] Agregar tests a `backend/tests/Feature/Admin/FileControllerTest.php`:
  - subir, ver, descargar y borrar la SDS de un preaprobado con la autorización de `PreapprovedWastePolicy`: el Gestor dueño puede y otra organización no;
  - el reemplazo deja la anterior inactiva y emite `FILE_UPLOADED` (FR-016e);
  - con el residuo en `CLS` el Generador puede reemplazar; en `APR` y `SUS` recibe 403 y staff sí puede (FR-016c);
  - `DELETE` de la última SDS activa de un peligroso fuera de `BR` responde 422, y en `BR` sigue permitido (FR-016d).
- [X] T030 [P] [US3] Agregar tests a `backend/tests/Feature/Admin/WastePreapprovedSourceTest.php`:
  - aplicar un preaprobado con SDS crea una copia independiente: fila nueva y archivo copiado en el disco fake;
  - borrar la SDS del preaprobado no afecta la copia;
  - la copia emite `FILE_UPLOADED` con `copied_from_file_id`;
  - reaplicar reemplaza la copia anterior;
  - sin SDS en el preaprobado, el residuo no recibe ficha.
  Además, `submit` de un peligroso con la SDS heredada pasa la validación (FR-010).
- [X] T031 [P] [US3] Agregar un test a `backend/tests/Feature/Admin/PreapprovedWasteControllerTest.php`: `GET preapproved-wastes/{id}` incluye `sds_file`, o `null` si no tiene.

### Implementación

- [X] T032 [US3] Implementar en `backend/app/Http/Controllers/Api/Admin/FileController.php`:
  - `authorizeEntity()`, que usa `PreapprovedWastePolicy` para residuos `PREAPPROVED` y `Gate` para el resto, aplicado en store/show/download/destroy;
  - la guarda de `destroy()` (D6).
- [X] T033 [US3] Implementar la copia de la SDS en `backend/app/Services/PreapprovedSourceApplier.php`: `Storage::copy`, una fila `files` nueva, `replacePreviousSds()` del destino y la auditoría. Extraer a un método reutilizable si `FileController::replacePreviousSds()` es privado.
- [X] T034 [US3] Agregar `sds_file` en `show()` de `backend/app/Http/Controllers/Api/Admin/PreapprovedWasteController.php`.
- [X] T035 [P] [US3] Escribir los tests primero y luego cambiar `frontend/apps/next/features/admin/waste/CreatePreapprovedWasteForm.tsx` y `.test.tsx`: SDS opcional al crear y al editar (adjuntar, reemplazar y quitar) con las reglas de tipo y tamaño ya usadas en el asistente.
- [X] T036 [P] [US3] Escribir los tests primero y luego cambiar `frontend/apps/next/features/admin/waste/PreapprovedWasteDetailScreen.tsx` y `.test.tsx` para ver y descargar la SDS del preaprobado.
- [X] T037 [US3] Escribir los tests primero y luego cambiar `frontend/apps/next/features/admin/waste/WasteWizard.tsx` y `WasteWizard.test.tsx`:
  - la SDS heredada aparece adjunta al aplicar y se puede reemplazar;
  - al editar un residuo `APR`/`SUS`, el reemplazo muestra el mensaje del servidor;
  - en un peligroso fuera de `BR` no se ofrece quitar la ficha, solo reemplazarla.

- [X] T037b [US3] Escribir los tests primero y luego agregar en `frontend/apps/next/features/admin/waste/WasteDetailScreen.tsx` (+ test) un botón «Reemplazar ficha» en la pestaña de evidencias, visible para el lado dueño en Declarado, En Revisión y Clasificado. Decisión del usuario del 2026-11-04: no se reabre el asistente después de declarar. Mostrar el mensaje del servidor si responde 403 o 422.

**Checkpoint**: escenarios 6–7 del quickstart verificables con tests.

---

## Phase 7: Polish & cierre

- [X] T038 Llevar el DDL de las dos columnas nuevas de `wastes` al skill `esquema-bd` del repo de documentación (`C:\Users\david\OneDrive\Proyecto Web - Gestion de Servicios Ambientales`) y sincronizar la copia en `.claude/skills/esquema-bd/SKILL.md` (Principio I).
- [X] T039 [P] Correr Pint (`vendor/bin/pint --dirty`) y la suite backend completa (`composer test`), vía `qa-test-runner`.
- [X] T040 [P] Correr en el frontend `yarn vitest run`, `yarn tsc --noEmit -p .` y ESLint, y compararlos con la línea base de T001.
- [X] T041 Hacer la revisión `especialista-seguridad` sobre el alcance de research D9: visibilidad, IDOR por `treatment_approval_id`, copia de archivos entre organizaciones y autorización de archivos del preaprobado (FR-020). Atender los hallazgos.
- [X] T042 Correr `/code-review` sobre el diff completo y atender los hallazgos confirmados.
- [X] T043 Verificar en el navegador los 8 escenarios de `specs/004-declarar-desde-preaprobado/quickstart.md`. Con el servidor de Next detenido por memoria, pedir confirmación antes de arrancarlo.
- [ ] T044 Actualizar la memoria `project_pending_declare_from_preapproved.md` con el estado final y ofrecer el commit al usuario (`feat(residuos): declarar desde un residuo preaprobado (spec 004)`), sin hacerlo hasta que lo pida.

---

## Dependencies & Execution Order

- **Setup (T001)** → **Foundational (T002–T005)** → historias.
- **US1 (T006–T008)**: solo depende de Foundational. Es el MVP: cierra la exposición entre organizaciones.
- **US4 (T009–T017)**: depende de US1 (T007 toca el mismo controlador).
- **US2 (T018–T028)**: depende de US4 (T011 servicio de herencia, T013 `submit()`).
- **US3 (T029–T037)**:
  - T032 y T034 solo dependen de Foundational;
  - T033 depende de T021;
  - T037 depende de T027.
- **Polish (T038–T044)**: después de todas las historias. T038 puede hacerse en cualquier momento después de T002.

### Mismo archivo, en secuencia
- `WasteTreatmentApprovalController.php`: T007 → T012 → T024.
- `WasteController.php`: T013 → T023.
- `PreapprovedSourceApplier.php`: T021 → T033.
- `WasteWizard.tsx`: T015 → T027 → T037.
- `WasteDetailScreen.tsx`: T016 → T028.

## Parallel Examples

- **Foundational**: T004 (test) en paralelo con T002/T003.
- **US4**: T009 y T010 en paralelo (archivos de test distintos). Una vez estén los contratos, T014, T016 y T017 en paralelo.
- **US2**: T018, T019 y T020 en paralelo. Después de T022, T025, T026 y T028 en paralelo con `frontend-web`.
- **US3**: T029, T030 y T031 en paralelo. T035 y T036 en paralelo.

## Implementation Strategy

1. **MVP**: Setup, Foundational y US1. Cierra la exposición de preaprobados entre organizaciones y se puede entregar o commitear sola si el usuario lo pide.
2. **US4**: corrige el defecto Borrador→Clasificado y los textos falsos. Es otra entrega independiente.
3. **US2**: habilita la tarjeta, que es el objetivo principal de la spec.
4. **US3**: la ficha de seguridad.
5. **Cierre**: esquema, suites, seguridad, revisión y navegador.
