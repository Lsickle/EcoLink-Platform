# Tasks: Carga masiva de residuos con plantilla Excel

**Input**: Design documents from `/specs/003-carga-masiva-residuos-excel/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: Obligatorios: la constitución (principio IV) exige TDD en cambios Tier 2. Cada test se escribe y se ve fallar antes de su implementación.

**Comandos** (ver quickstart.md):
- Backend: `cd backend && docker compose exec -T laravel.test php artisan test --compact <archivo o --filter>`
- Frontend: `cd frontend/apps/next && yarn vitest run <archivo>`
- Tipos: `yarn tsc --noEmit -p .`
- Pint: `docker compose exec -T laravel.test vendor/bin/pint --dirty --format agent`

## Phase 1: Setup

- [X] T001 Correr la línea base: `--filter="GeneratorBulkImport|WasteBulkImport"` en backend y `features/admin/WasteBulkImportScreen.test.tsx` en frontend, y anotar en esta tarea cuántos tests pasan. Deben quedar en verde (los de Generadores sin tocar) al final del refactor de la Phase 2.
  - **Línea base backend (2026-11-03)**: `--filter="GeneratorBulkImport|WasteBulkImport"` → 82 passed (421 assertions): `GeneratorBulkImport` 61 passed (342 assertions), `WasteBulkImport` 21 passed (79 assertions). Línea base frontend: a cargo del agente de la Phase 6.

## Phase 2: Foundational (lectura segura y encabezados compartidos; bloquea todas las historias)

**Purpose**: research R1 y R2. Sin cambio de comportamiento en la carga de Generadores.

- [X] T002 [P] Escribir el test unitario (debe fallar) del lector seguro compartido: lee solo la hoja pedida, solo las N columnas pedidas, hasta el tope de filas + 2, devuelve filas indexadas por número de fila de Excel, no calcula fórmulas, rechaza un no-xlsx, una hoja faltante (mensaje con el nombre de la hoja) y un zip con contenido descomprimido > 50 MB; y la normalización de encabezado que quita el ` *` final, en backend/tests/Unit/Spreadsheets/SafeXlsxReaderTest.php
- [X] T003 Crear `SafeXlsxReader` en backend/app/Services/Spreadsheets/SafeXlsxReader.php moviendo `readCaptureSheet()`, `assertSafeArchive()`, `cellToString()`, `MAX_UNCOMPRESSED_BYTES` y la limpieza del `*` del encabezado desde backend/app/Services/GeneratorBulkImportService.php, parametrizado por hoja, número de columnas y tope de filas, hasta pasar T002
- [X] T004 Hacer que backend/app/Services/GeneratorBulkImportService.php use `SafeXlsxReader` (borrar los métodos movidos) y verificar que `--filter=GeneratorBulkImport` sigue igual que en T001
- [X] T005 [P] Escribir el test unitario (debe fallar) del ayudante de encabezados: encabezado obligatorio en RichText con el texto en negrita y ` *` rojo (`FF0000`), opcional como texto plano, y nota con autor "EcoLink" y el texto dado, en backend/tests/Unit/Spreadsheets/TemplateHeaderWriterTest.php
- [X] T006 Crear `TemplateHeaderWriter` en backend/app/Services/Spreadsheets/TemplateHeaderWriter.php moviendo `writeHeader()` de backend/app/Services/GeneratorBulkImportTemplate.php (parametrizado por obligatorios y notas), hacer que la plantilla de Generadores lo use, y verificar que `--filter=GeneratorBulkImportTemplate` sigue en verde

**Checkpoint**: la carga y la plantilla de Generadores pasan exactamente los mismos tests que en T001.

## Phase 3: User Story 1 — Descargar una plantilla Excel lista para la organización (P1) 🎯 MVP

**Goal**: `GET /api/admin/wastes/bulk-import/template` entrega la plantilla de la organización resuelta (contracts/api.md, data-model.md).

**Independent Test**: descargar la plantilla para un Generador con sedes y comprobar encabezados, `*` rojo, notas y listas de sedes y catálogos activos.

- [X] T007 [P] [US1] Escribir los tests (deben fallar) de autorización y resolución de organización de la plantilla: Generador descarga la suya; Subgestor/Gestor con relación activa descarga la del Generador; sin relación activa → 403 y evento `WASTE_BULK_IMPORT_EXECUTED` FAILURE; staff sin `on_behalf_of_organization_id` → 422; sin permiso de crear residuos → 403; límite `waste-bulk-import-template` → 429, en backend/tests/Feature/Admin/WasteBulkImportTemplateTest.php
- [X] T008 [P] [US1] Escribir los tests (deben fallar) del contenido de la plantilla: hoja activa "Residuos" con las 16 columnas en el orden de data-model.md; `*` rojo en las 8 obligatorias y en ninguna otra; nota no vacía en las 16, y la de corrientes/UN dice que basta con una; hojas `Sedes`/`Categorias`/`EstadosFisicos`/`Unidades`/`Frecuencias` VERY HIDDEN con solo los activos y no borrados (la de sedes solo con las de la organización resuelta); validación de lista en las 5 columnas hasta la fila 1001 y no en la 1002; columnas de texto según data-model.md, en backend/tests/Feature/Admin/WasteBulkImportTemplateTest.php
- [X] T009 [US1] Crear backend/app/Services/WasteBulkImportTemplate.php (`CAPTURE_SHEET = 'Residuos'`, `COLUMNS`, `REQUIRED_COLUMNS`, `NOTES`, `LAST_ROW = WasteBulkImportService::MAX_ROWS + 1`, `build(Organization)`) con las hojas de catálogo y rangos con nombre, usando `TemplateHeaderWriter`, hasta pasar T008
- [X] T010 [US1] Extraer la resolución de organización de `store()` a un método privado y agregar `template()` en backend/app/Http/Controllers/Api/Admin/WasteBulkImportController.php; registrar `GET wastes/bulk-import/template` antes de las rutas `wastes/{waste}` en backend/routes/api.php; agregar el limitador `waste-bulk-import-template` (10/min por usuario) en backend/app/Providers/AppServiceProvider.php, hasta pasar T007
- [X] T011 [US1] Fijar `WasteBulkImportService::MAX_ROWS = 1000` como constante pública (hoy privada y 10.000) en backend/app/Services/WasteBulkImportService.php, con el comentario de la decisión (hallazgo #4 de la carga de Generadores, tope del usuario 2026-11-03), y ajustar los tests de tope existentes

**Checkpoint**: la plantilla se descarga y se puede revisar en Excel.

## Phase 4: User Story 2 — Subir el Excel diligenciado y obtener residuos completos (P1)

**Goal**: la carga lee la hoja "Residuos", exige los datos de la declaración y resuelve catálogos por nombre (data-model.md, reglas 1–10).

**Independent Test**: una fila completa crea un residuo en Borrador con sus clasificaciones; una sin categoría se reporta con su número.

- [X] T012 [US2] Reescribir el helper de archivos de prueba de CSV a .xlsx (hoja "Residuos", mismas filas descritas como texto separado por comas, como `gbiCsvFile()`), y migrar los tests existentes a los nombres de columna nuevos de data-model.md, en backend/tests/Feature/Admin/WasteBulkImportControllerTest.php. Los que dependan de comportamiento que cambia (unidad por defecto KG, solo `nombre` obligatorio, 10.000 filas) se convierten a la regla nueva y se reportan en el resumen.
- [X] T013 [P] [US2] Escribir los tests (deben fallar) de obligatorios: fila completa crea el residuo en Borrador con sede, categoría, cantidad, unidad, frecuencia y clasificaciones; faltan campos → error "Fila N: faltan …" con los nombres; sin corrientes ni UN → error de "al menos una"; solo corrientes o solo UN → válida; fila vacía intermedia ignorada; archivo solo con encabezados → aviso; encabezados con ` *` reconocidos, en backend/tests/Feature/Admin/WasteBulkImportControllerTest.php
- [X] T014 [P] [US2] Escribir los tests (deben fallar) de resolución por nombre: "kilogramo" y "Metro Cubico" se reconocen; valor inactivo, borrado o inexistente → error con el valor; nombre ambiguo (dos activos con el mismo nombre normalizado) → error de ambigüedad; sede de otra organización → error; estado físico opcional resuelto por nombre, en backend/tests/Feature/Admin/WasteBulkImportControllerTest.php
- [X] T015 [P] [US2] Escribir los tests (deben fallar) de números y fechas: cantidad o peso no numérico o negativo → error; `fecha_generacion` como texto `AAAA-MM-DD` y como fecha de Excel (número de serie) → misma fecha guardada; fecha inválida → error, en backend/tests/Feature/Admin/WasteBulkImportControllerTest.php
- [X] T016 [US2] En backend/app/Services/WasteBulkImportService.php: leer con `SafeXlsxReader` (hoja `WasteBulkImportTemplate::CAPTURE_SHEET`, `count(COLUMNS)` columnas, `MAX_ROWS`); aplicar las reglas de data-model.md (obligatorios, al menos corriente/UN, resolución por nombre normalizado con `Str::ascii` + mayúsculas + `squish` solo entre activos, ambigüedad, sede de la organización, conversión de fecha serial con `PhpOffice\PhpSpreadsheet\Shared\Date`); quitar el valor por defecto KG de la unidad; mantener corrientes/UN/peligrosidad por código, tipo `OPERATIONAL`, estado `ACTIVE` y una transacción por fila, hasta pasar T012–T015

**Checkpoint**: una carga real desde la plantilla crea residuos declarables.

## Phase 5: User Story 3 — Rechazo seguro de archivos inválidos o maliciosos (P1)

**Goal**: las salvaguardas de la carga de Generadores y sus hallazgos #3, #4, #5 y #9 aplican a residuos (research R7).

**Independent Test**: CSV, Excel sin hoja "Residuos", fórmula, zip inflado, celda en XFD y más de 1000 filas tienen el tratamiento de contracts/api.md.

- [X] T017 [P] [US3] Escribir los tests (deben fallar): CSV → 422 "no es un Excel válido"; sin hoja "Residuos" → 422 con el nombre de la hoja; fórmula leída como texto y rechazada como valor; zip con contenido descomprimido > 50 MB → 422; celda en XFD ignorada; 1001 filas → 1000 procesadas y error de tope; límite `waste-bulk-import` por organización (10/h) → 429; evento del lote con `file_sha256` y `file_name`; un error en una fila no deja el evento `WASTE_CREATED` de esa fila, en backend/tests/Feature/Admin/WasteBulkImportControllerTest.php
- [X] T018 [US3] En backend/app/Http/Controllers/Api/Admin/WasteBulkImportController.php cambiar la validación a `mimes:xlsx|max:5120`, agregar `file_sha256` y `file_name` al evento del lote, y mover el `WASTE_CREATED` de cada residuo dentro de su transacción (pasar un callback o el registro al servicio en backend/app/Services/WasteBulkImportService.php); agregar el límite por organización a `waste-bulk-import` en backend/app/Providers/AppServiceProvider.php, hasta pasar T017

**Checkpoint**: backend completo; `--filter="WasteBulkImport|GeneratorBulkImport"` en verde.

## Phase 6: User Story 4 — Pantalla de carga con la nueva plantilla (P2)

**Goal**: la pantalla descarga la plantilla de la organización elegida y sube el .xlsx (FR-019).

**Independent Test**: elegir un Generador vinculado, descargar la plantilla, subir un archivo y ver el resultado por fila.

- [X] T019 [P] [US4] Escribir los tests (deben fallar) del cliente de API: `downloadWasteBulkImportTemplate()` pide `/api/admin/wastes/bulk-import/template` con `on_behalf_of_organization_id` cuando se indica, y guarda `plantilla-carga-masiva-residuos.xlsx`, en frontend/packages/app/features/admin/api.test.ts (o el archivo de tests de api existente)
- [X] T020 [US4] Agregar `downloadWasteBulkImportTemplate()` en frontend/packages/app/features/admin/api.ts y actualizar el comentario de `importWastesBulk()` a Excel, hasta pasar T019
- [X] T021 [P] [US4] Escribir los tests (deben fallar) de la pantalla: el botón "Descargar plantilla" llama a `downloadWasteBulkImportTemplate()` con la organización elegida (propia, Generador vinculado o la de staff) y está deshabilitado mientras falte elegirla; el input de archivo acepta `.xlsx`; ya no se muestra la tabla de códigos ni la plantilla CSV; los errores por fila se muestran con su número, en frontend/apps/next/features/admin/WasteBulkImportScreen.test.tsx
- [X] T022 [US4] Actualizar frontend/apps/next/features/admin/WasteBulkImportScreen.tsx (descarga de plantilla, `accept=".xlsx"`, sin tabla de columnas/códigos ni CSV generado en cliente; textos en español) siguiendo GeneratorBulkImportScreen.tsx, hasta pasar T021

**Checkpoint**: flujo completo desde la pantalla.

## Phase 7: Polish & Cross-Cutting

- [X] T023 Pint sobre los PHP modificados; `yarn tsc --noEmit -p .`; lint de los archivos frontend modificados comparado con la línea base. 2026-11-03: Pint passed; tsc sin errores; lint de WasteBulkImportScreen sin problemas.
- [X] T024 Suites completas: backend (`composer test`) y frontend (`yarn vitest run`). 2026-11-03: backend 2097 passed (8045 assertions); frontend 1439/1441 (las 2 que fallan son intermitencias conocidas del menú de acciones de Base UI y de UnloadRequestDetailScreen, pasan solas).
- [X] T025 Revisión de seguridad con `especialista-seguridad` (principio V): lectura del archivo, autorización de plantilla y carga a nombre de terceros, fuga de sedes entre organizaciones, auditoría. 2026-11-03: recomienda cerrar, sin hallazgos Críticos/Altos/Medios. Aplicados B2 (file_name recortado a 255, también en Generadores) y B4 (test de nombre de sede con fórmula; el 403 por relación revocada ya estaba cubierto). Pendientes opcionales: B1 batch_id en auditoría, B3 confirmar memory_limit en producción, B5 validar nombres de sede, B6 docblock de hasActiveGeneratorRelationshipWith().
- [X] T026 Verificación en el navegador según quickstart.md (descargar, abrir el Excel generado, subir una fila completa y una incompleta, declarar el residuo creado). 2026-11-03: plantilla de org 2 por la API desde la sesión (200, xlsx); carga desde la pantalla con una fila completa ("kilogramo" en minúscula) → residuo 83 RES-0005 en Borrador con categoría, cantidad, unidad, frecuencia, sede y 1 corriente; fila sin categoría → "Fila 3: faltan categoria_residuo.". No se declaró el residuo desde el asistente (queda como dato de prueba en Borrador). Corregidos textos de la pantalla: "creado(s) en Borrador" y la frase obsoleta de la ficha de seguridad.
- [X] T027 Commit(s) cuando el usuario lo apruebe, scope `residuos`. 2026-11-03: commit único con scope `residuos` (aprobado por el usuario), tras corregir los mensajes de CSV y de organización faltante.

## Dependencies & Execution Order

- Phase 1 → Phase 2 (línea base antes del refactor).
- Phase 2 bloquea todas las historias (lector y encabezados compartidos).
- US1 (Phase 3) antes que US2: la carga usa `WasteBulkImportTemplate::CAPTURE_SHEET`/`COLUMNS` y `MAX_ROWS`.
- US2 (Phase 4) antes que US3 (Phase 5): T017/T018 tocan el mismo servicio y controller.
- US4 (Phase 6) depende solo del contrato; puede ir en paralelo con Phases 4–5 una vez hecha la Phase 3.
- Phase 7 al final.

## Parallel Opportunities

- T002 ∥ T005 (archivos distintos).
- T007 ∥ T008 (mismo archivo de test, pero bloques independientes; escribir en una sola pasada si se prefiere).
- T013 ∥ T014 ∥ T015 (bloques de test independientes).
- Phase 6 (frontend: T019–T022) ∥ Phases 4–5 (backend), con agentes distintos.

## Implementation Strategy

- **MVP**: Phases 1–3 (plantilla descargable). Ya aporta valor y valida la autorización por organización.
- **Incremento 2**: Phases 4–5 (carga del Excel con obligatorios y salvaguardas). A partir de aquí el CSV deja de aceptarse.
- **Incremento 3**: Phase 6 (pantalla). Hasta entonces la pantalla sigue ofreciendo CSV, que el backend ya rechaza: entregar Phases 4–6 juntas para no dejar la pantalla rota.
- Cierre: Phase 7 con revisión de seguridad y verificación en el navegador antes del commit.
