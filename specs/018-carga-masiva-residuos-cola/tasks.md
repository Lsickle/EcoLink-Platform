# Tasks: Carga masiva de Residuos en segundo plano

**Input**: Design documents from `/specs/018-carga-masiva-residuos-cola/`

**Prerequisites**: plan.md, spec.md (aclaración 1, FR-001…FR-016), research.md (R1–R9), data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios (TDD, constitución IV). Primero el test, en rojo. Los nombres llevan la spec y el requisito (`spec 018 FR-009`, `R6`).

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`
- Suite completa: `composer test`, en paralelo y con `next dev` apagado.
- Pint: `vendor/bin/sail bin pint --dirty --format agent`
- Vitest: `cd frontend/apps/next && npx vitest run <ruta>`. Tipos: `npx tsc --noEmit -p .`
- Después de cambiar el job: `docker restart backend-laravel.queue-1`.

**Precedente**: todo copia la spec 001 (commit 4ac7f49). Revisar el archivo equivalente de Generadores antes de cada tarea: `ProcessGeneratorBulkImportJob`, `GeneratorBulkImportStarter`, `GeneratorBulkImportPolicy`, `GeneratorBulkImport::findVisibleOrFail`, `GeneratorBulkImportResource`, `PurgeBulkImportFilesCommand` y `GeneratorBulkImportScreen`. Los tests de la 001 no deben cambiar de comportamiento.

**Esquema**: consultar `esquema-bd` antes de las migraciones, y verificar las longitudes de `wastes.name` y `wastes.code`.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo: backend `--filter='WasteBulkImport|GeneratorBulkImport|PurgeBulkImportFiles|BranchWasteExclusion'` y Vitest de `W/features/admin/WasteBulkImportScreen.test.tsx` y `W/features/admin/GeneratorBulkImportScreen.test.tsx`.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T002 Migraciones `B/database/migrations/2026_11_21_000001_create_waste_bulk_imports_table.php` y `2026_11_21_000002_create_waste_bulk_import_items_table.php`, según data-model.md:
  - CHECK de `status` y de `outcome`;
  - UNIQUE `waste_bulk_import_items_import_row_unique`;
  - índices;
  - `waste_id` con `ON DELETE SET NULL`.

  Agregar `tests/Feature/WasteBulkImportSchemaTest.php`. Probar `migrate`, después `migrate:rollback --step=2` y otra vez `migrate`.
- [X] T003 [P] Modelos y factories:
  - `B/app/Models/WasteBulkImport.php`: estados, `isFinal()`, `NOT_FOUND_MESSAGE` (el mismo texto de la 001), `findVisibleOrFail()`, `scopeRecent()`, relaciones `items`, `resultItems`, `errorItems`, `creator` y `actingOrganization`. Estado, cursor y contadores quedan fuera de `$fillable`.
  - `B/app/Models/WasteBulkImportItem.php`.
  - Factories con los estados `queued`, `processing`, `completed` y `failed`, y `created` y `error` para los ítems.
- [X] T004 Trait `B/app/Jobs/Concerns/ProcessesBulkImportFile.php`, extraído de `ProcessGeneratorBulkImportJob`: `withLocalCopy`, `temporaryPath`, `temporaryDirectory`, `retryUntil`, `middleware` y las constantes de la ventana de reintento. El job de Generadores pasa a usarlo. Todos los tests de `ProcessGeneratorBulkImportJobTest` y de `PurgeBulkImportFilesCommandTest` deben seguir en verde sin cambiarlos.

**Checkpoint**: tablas y modelos listos; Generadores sin regresión.

---

## Phase 3: User Stories 1 y 2 — carga en cola y reanudación sin duplicados (P1) 🎯 MVP

**Goal**:
- 202 inmediato;
- proceso por bloques de 200 con el cursor en la transacción de cada residuo;
- el mismo resultado de hoy;
- historial y detalle con visibilidad compartida.

Cubre FR-001…FR-008, FR-010, FR-011, R1, R2, R4, R5 y R7.

**Independent Test**: subir 450 filas y recibir 202 en `QUEUED`. Al ejecutar los bloques, el resultado es igual al síncrono de hoy. Si se interrumpe en la fila 250 y se reintenta, hay exactamente un residuo y un `WASTE_CREATED` por fila válida.

### Tests (rojo)

- [X] T005 [P] [US1] Equivalencia en `B/tests/Feature/Jobs/ProcessWasteBulkImportJobTest.php`. **Escribirlo antes de quitar `import()`.** Con un archivo mixto (filas completas con sede, sin sede, peligrosas con corrientes, con errores de catálogo, de obligatorios y de clasificación, más filas vacías):
  - los residuos creados, sus clasificaciones, `branch_waste_exclusions`, los `parse_errors` y los ítems de la carga coinciden con el resultado de `WasteBulkImportService::import()` actual sobre el mismo archivo (comparación en vivo dentro de una transacción revertida, como en la 001);
  - después se congela el resultado como literal.
- [X] T006 [P] [US2] Tests del job en el mismo archivo:
  - bloques de 200 (configurable en tests); el primer bloque fija `total_rows`, `total_valid_rows` y `parse_errors`; cada bloque despacha el siguiente; el último pasa a `COMPLETED`;
  - **reanudación (FR-005, SC-003)**: una excepción simulada en la fila N y el reintento dan un solo residuo por fila, un solo `WASTE_CREATED` por `waste_id` y un `BRANCH_WASTE_EXCLUDED` por exclusión;
  - una fila con su ítem ya registrado se salta sin error (`insertOrIgnore`);
  - una pérdida de conexión se relanza y no se convierte en error de fila;
  - el evento `WASTE_BULK_IMPORT_EXECUTED` se emite una sola vez y lleva `bulk_import_id`, `file_sha256` y `file_name`;
  - una carga en estado final no se toca;
  - `failed()` deja la carga `FAILED`, con `failed_at_row` y el evento correspondiente;
  - los eventos por fila llevan `origin = QUEUE`, `requested_at` y la IP guardada;
  - no queda ningún temporal en `tmp-bulk/`;
  - configuración: `$tries = 0`, `$maxExceptions = 3`, `retryUntil`, `WithoutOverlapping` y la cola `bulk-import`.
- [X] T007 [P] [US1] Tests del POST en `B/tests/Feature/Admin/WasteBulkImportControllerTest.php` (adaptar los existentes):
  - un archivo válido responde 202 en `QUEUED`, deja `{uuid}.xlsx` en el disco falso, registra `WASTE_BULK_IMPORT_QUEUED` y despacha a `bulk-import`;
  - un archivo inválido responde 422 con el mensaje de hoy, sin carga ni archivo;
  - una organización destino inactiva responde 422, para staff y para no staff, tanto propia como de un Generador;
  - un despacho fallido responde 503 y deja la carga `FAILED`, el archivo conservado y el evento registrado;
  - se mantienen el 403 sin relación (auditado como hoy) y el 429;
  - los tests que hoy leen `created`, `errors` y `wastes` pasan a leer el resultado del show, con la cola `sync` y un helper como `bulkImportResult()` de la 001;
  - usar `Storage::fake` y un `useStoragePath()` temporal, sin tocar el storage real.
- [X] T008 [P] [US1] Tests en `B/tests/Feature/Admin/WasteBulkImportQueryTest.php` (index y show):
  - **visibilidad (aclaración 1)**:
    - responde 200 para el dueño, para un usuario de la organización que subió la carga con `wastes.create`, para un usuario del Generador con `wastes.create` y para staff;
    - responde 404, con el mismo cuerpo que un uuid inexistente o mal formado, para un usuario de cualquiera de las dos organizaciones sin `wastes.create` y para un usuario de una tercera organización;
  - el historial muestra 30 días, ordenado del más reciente al más antiguo, con el mismo alcance que `view`; staff puede filtrar por `on_behalf_of_organization_id`; `per_page` máximo 50; sin `items` ni `errors`;
  - el detalle en curso trae `items` en null; terminado, trae `items` (solo `CREATED`) y `errors` ordenados;
  - `file_available` queda en false tras la purga.

### Implementación

- [X] T009 [US1] `B/app/Services/WasteBulkImportService.php`:
  - `parse(string $path)` público y determinista;
  - `initialize()` condicional;
  - `processRange(WasteBulkImport $import, int $from, int $limit, array $auditContext)`: cada fila, en su transacción, escribe el residuo, sus clasificaciones y exclusiones, su ítem, `next_row_index` con `GREATEST`, los contadores y la auditoría, usando `SecurityEventLogger` con el contexto en lugar de `request()`; los eventos `WASTE_CREATED` y `BRANCH_WASTE_EXCLUDED` conservan los textos y la metadata de hoy;
  - quitar `import()` cuando T005 quede congelado.

  T005 en verde.
- [X] T010 [US1] `B/app/Jobs/ProcessWasteBulkImportJob.php`, usando el trait de T004:
  - `BLOCK_SIZE = 200` con un `$blockSize` estático para tests;
  - `markProcessing`, `markCompleted` y `markFailed` condicionales;
  - `isStillAuthorized()` por ahora con `return true` y un TODO apuntando a T016;
  - `failed()`.

  T006 en verde, salvo los casos de autorización.
- [X] T011 [US1] `B/app/Services/WasteBulkImportStarter.php` y `store()` en `B/app/Http/Controllers/Api/Admin/WasteBulkImportController.php`:
  - autorización y `resolveActingOrganization` sin cambios;
  - organización activa;
  - `assertReadable`;
  - guardar el archivo y crear la carga `QUEUED` con `uploader_organization_id` (el tenant del actor, o NULL si es staff), la IP y el user agent;
  - despachar fuera de la transacción;
  - 202, o 503 si falla el despacho.

  T007 en verde.
- [X] T012 [US1] `B/app/Policies/WasteBulkImportPolicy.php` (`view`), `B/app/Http/Resources/WasteBulkImportResource.php` y `WasteBulkImportItemResource.php` según el contrato, `index()` y `show()` en el controller, y las rutas en `B/routes/api.php`. T008 en verde.
- [X] T013 [US1] Pint y la regresión `--filter='WasteBulkImport|GeneratorBulkImport|BranchWasteExclusion|PurgeBulkImportFiles'` en verde.

**Checkpoint**: el backend de la carga de Residuos funciona en cola, de punta a punta.

---

## Phase 4: User Story 3 — los cambios de autorización detienen la carga (P2)

**Goal**: implementar FR-009 / R3.

**Independent Test**: con una carga en cola a nombre de un Generador, revocar la relación hace que el siguiente bloque deje la carga `FAILED` sin residuos nuevos.

- [X] T014 [US3] Tests en `ProcessWasteBulkImportJobTest.php` (rojo). Cada caso es un dataset y en todos la carga queda `FAILED` con `AUTHORIZATION_CHANGED_REASON`, registra `WASTE_BULK_IMPORT_FAILED` y no crea residuos en ese bloque. Los casos son:
  - el actor queda desactivado;
  - el actor pierde `wastes.create`;
  - el actor cambia de tenant;
  - la organización destino se inactiva;
  - la relación con el Generador se revoca (Subgestor y Gestor).

  Además: staff a nombre de cualquier organización sigue autorizado, y una carga propia (autoservicio) no exige relación.
- [X] T015 [US3] Mismo test: si la autorización cambia entre el bloque 1 y el 2, se conserva lo creado en el bloque 1.
- [X] T016 [US3] Implementar `isStillAuthorized()` en `ProcessWasteBulkImportJob`, como describe R3. T014 y T015 en verde.

---

## Phase 5: Web (US1)

**Goal**:
- la pantalla de Residuos con avance, historial y resultado;
- un hook compartido con Generadores.

Cubre FR-014…FR-016 y R7.

- [X] T017 [P] [US1] Tests del hook en `W/features/admin/bulk-import/useBulkImportPolling.test.ts` (rojo), con timers falsos. El hook:
  - sondea cada 3 s solo con la pestaña visible;
  - se detiene en `COMPLETED` o `FAILED`, ante un `NotFoundError` y al desmontar;
  - en el historial, "Ver más" no duplica uuids y lo que llega del sondeo actualiza la fila del historial.

  Es la lógica que hoy vive en `GeneratorBulkImportScreen`.
- [X] T018 [US1] Implementar `W/features/admin/bulk-import/useBulkImportPolling.ts`, genérico sobre el tipo de carga y sus funciones fetch, y hacer que `GeneratorBulkImportScreen.tsx` lo use. T017 en verde, y **los 26 tests de `GeneratorBulkImportScreen.test.tsx` sin cambios y en verde**.
- [X] T019 [P] [US1] Tipos y cliente en `P/features/admin/types.ts` y `P/features/admin/api.ts`:
  - `WasteBulkImport` y su ítem, con `total_rows: number | null`;
  - `importWastesBulk` devuelve la carga (202);
  - `fetchWasteBulkImports` y `fetchWasteBulkImport`;
  - quitar `WasteBulkImportResult` si ya no tiene uso.

  Tests en `P/features/admin/api.test.ts`.
- [X] T020 [US1] Tests en `W/features/admin/WasteBulkImportScreen.test.tsx` (rojo):
  - al subir muestra "En cola" y luego "Procesando N de M filas", y el resultado conserva las columnas de hoy (nombre, código, sede o "Todas las sedes", peligrosidad) y los errores por fila;
  - "Cargas recientes" muestra la organización destino;
  - una carga "Fallida" muestra el motivo y la fila;
  - en staff, el historial se filtra por "En nombre de";
  - se conservan los tests actuales de autorización, selector de Generador vinculado y plantilla.
- [X] T021 [US1] Implementar `W/features/admin/WasteBulkImportScreen.tsx` con el hook. T020 en verde, `tsc` limpio y la suite de `W/features/admin` sin regresiones.

---

## Phase 6: User Story 4 — limpieza (P3)

**Goal**: FR-012 / R6.

- [X] T022 [US4] Tests en `B/tests/Feature/PurgeBulkImportFilesCommandTest.php` (rojo):
  - una carga de Residuos de hace 31 días pierde su archivo y conserva el resultado;
  - una de 29 días, o en `QUEUED` o `PROCESSING`, lo conserva;
  - **el archivo de una carga de Residuos viva de más de 31 días no se borra como huérfano**;
  - un huérfano real sigue borrándose;
  - el resumen cuenta las cargas de las dos tablas.
- [X] T023 [US4] Extender `B/app/Console/Commands/PurgeBulkImportFilesCommand.php` a las dos tablas, tanto en la purga de cargas vencidas como en la referencia de huérfanos. T022 en verde, y los tests de Generadores también.

---

## Phase 7: Polish & cierre

- [X] T024 [P] `esquema-bd`: agregar `waste_bulk_imports` y `waste_bulk_import_items` a `.claude/skills/esquema-bd/SKILL.md`.
- [X] T025 Revisión de la implementación con `especialista-seguridad` (constitución V), enfocada en:
  - escritura entre tenants desde la cola;
  - visibilidad compartida entre dos organizaciones;
  - 404 idéntico;
  - disco y purga compartidos;
  - auditoría.

  Corregir los hallazgos con su test.
- [X] T026 `/code-review` del diff y corrección de lo confirmado.
- [X] T027 Suites completas: `composer test`, Vitest completo y `tsc`, con `next dev` apagado. 2026-11-21: backend 4791 passed; Vitest 2833 de 2835 (los 2 fallos, RolesListScreen y UnCodesListScreen, son timeouts por carga y pasan aislados); tsc limpio.
- [X] T028 Prueba en navegador, escenarios 1–10 de `quickstart.md`, incluida la reanudación reiniciando el worker.
- [X] T029 Actualizar la memoria (`project_spec001_carga_masiva_cola.md` o una nota propia de la 018, y MEMORY.md).

---

## Dependencies & Execution Order

- Setup (T001) → Foundational (T002–T004) → US1+US2 (T005–T013) → US3 (T014–T016).
- La web (T017–T021) puede empezar después de T004, con la API simulada. T019 y T021 dependen del contrato, que ya está fijo.
- US4 (T022–T023) depende de T002 y T003.
- Cierre al final: T025 antes de T026, y los dos antes de T028.

### Parallel Opportunities

- T003 en paralelo con T004, después de T002.
- Los tests T005–T008 en paralelo.
- La web (T017–T021) en paralelo con el backend de las fases 3 y 4.
- US4 en paralelo con US3.

## Implementation Strategy

- **MVP**: US1 + US2 (fases 1–3). Sin la reanudación segura no se puede encolar, porque una fila reprocesada duplicaría residuos.
- US3 va justo después y antes de desplegar: cierra la escritura en nombre de un Generador cuando la relación ya se revocó.
- US4 extiende una limpieza que ya existe.

## Prueba en navegador (T028)

2026-11-21: 10 de 10 escenarios OK (reanudación con un bloque cortado a medias: 600 residuos y 600 WASTE_CREATED distintos). Corregido después: started_at y finished_at del mismo reloj (las dos cargas). Anotado: el efecto de Generadores vinculados no captura su error sin permiso (previo a la 018). Datos QA: residuos "QA018 …" (1705, Borrador) y 6 cargas en `waste_bulk_imports`.

## Línea base (T001)

2026-11-21: backend filtrado 282 passed (1734 aserciones); Vitest Waste + Generator 45 passed.
