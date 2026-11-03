# Tasks: Normalización de la identificación de organizaciones

**Input**: Design documents from `/specs/002-normalizacion-nit/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: Obligatorios: la constitución (principio IV) exige TDD en cambios Tier 2. Cada test se escribe y se ve fallar antes de su implementación.

**Comandos** (ver quickstart.md):
- Backend: `cd backend && docker compose exec -T laravel.test php artisan test --compact <archivo>`
- Frontend: `cd frontend/apps/next && yarn vitest run <archivo>`
- Tipos: `yarn tsc --noEmit -p .`
- Pint: `docker compose exec -T laravel.test vendor/bin/pint --dirty --format agent`

## Phase 1: Setup

- [x] T001 Confirmar contra el consultor público de la DIAN 3 NIT reales adicionales con su dígito de verificación (incluido uno de persona natural de 10 dígitos y uno con dígito 0 o 1) para usarlos como vectores de prueba compartidos, y registrarlos en specs/002-normalizacion-nit/research.md §1. Si no se pueden confirmar, usar solo `900123456 → 8` y vectores calculados a mano con el algoritmo documentado, indicándolo.

## Phase 2: Foundational (regla compartida; bloquea todas las historias)

- [x] T002 [P] Escribir el test unitario (debe fallar) de normalización por tipo, dígito de verificación, mensajes de error, `searchKey()` y el valor reservado `ECOLINK-PLATFORM`, con los vectores de T001, en backend/tests/Unit/TaxIdNormalizerTest.php
- [x] T003 Implementar `normalize()`, `errorFor()`, `checkDigit()` y `searchKey()` según data-model.md en backend/app/Services/TaxIdNormalizer.php hasta pasar T002
- [x] T004 [P] Escribir el test (debe fallar) del helper gemelo, con los mismos vectores y mensajes que T002, en frontend/packages/app/features/admin/taxId.test.ts
- [x] T005 Implementar `nitCheckDigit()`, `normalizeTaxId()` y `formatTaxId()` en frontend/packages/app/features/admin/taxId.ts hasta pasar T004

**Checkpoint**: ambas implementaciones pasan los mismos vectores.

## Phase 3: User Story 1 — Un mismo NIT escrito de distintas formas es la misma organización (P1) 🎯 MVP

**Goal**: RN-002 compara el valor normalizado en el alta de organizaciones y en la carga masiva.

**Independent Test**: Con NIT `900123456` existente, crear `900.123.456-8` da 422 por duplicado; `900123456-1` da 422 por dígito de verificación.

- [x] T006 [US1] Escribir los tests (deben fallar) de `store()`: se guarda normalizado (NIT, CC, Pasaporte), duplicado por variante de formato (RN-002), dígito de verificación incorrecto, formato inválido, valor reservado y CC/NIT con el mismo número pueden coexistir, en backend/tests/Feature/Admin/OrganizationControllerTest.php
- [x] T007 [US1] En `store()` normalizar `tax_id` antes de `validate()` y agregar a la regla `tax_id` de `validationRules()` un closure que falle con `TaxIdNormalizer::errorFor()`, en backend/app/Http/Controllers/Api/Admin/OrganizationController.php, hasta pasar T006
- [x] T008 [US1] Escribir los tests (deben fallar) de la carga masiva: filas `900.111.222` y `900111222` forman el mismo Generador, un NIT existente escrito con puntos se vincula, una identificación inválida es error de fila, y el error de formato es el mismo para un NIT de una organización no Generadora que para uno nuevo (hallazgo #2), en backend/tests/Feature/Admin/GeneratorBulkImportControllerTest.php
- [x] T009 [US1] Normalizar `identificacion` según `tipo_identificacion` en `parseAndGroup()` antes de agrupar, y reportar como error de fila el valor inválido, en backend/app/Services/GeneratorBulkImportService.php, hasta pasar T008
- [x] T010 [P] [US1] Escribir el test (debe fallar) de validación en cliente: el formulario muestra el error del dígito de verificación y no envía, en frontend/apps/next/features/admin/CreateOrganizationForm.test.tsx
- [x] T011 [US1] Validar `taxId` con `normalizeTaxId()` en el esquema del formulario de frontend/apps/next/features/admin/CreateOrganizationForm.tsx hasta pasar T010

**Checkpoint**: alta y carga masiva rechazan duplicados por formato.

## Phase 4: User Story 4 — Migración de las identificaciones existentes (P1)

**Goal**: Los datos ya guardados quedan normalizados, sin choques silenciosos.

**Independent Test**: Migración sobre datos mixtos → normalizados; con un choque → excepción con el listado y sin cambios; Plataforma intacta.

- [x] T012 [US4] Escribir los tests (deben fallar) de la migración: normaliza sin validar el dígito de verificación guardado, se detiene sin cambios si hay choques entre organizaciones activas o valores no normalizables (listándolos), ignora la Plataforma, normaliza las eliminadas sin incluirlas en el chequeo de choques, en backend/tests/Feature/NormalizeOrganizationsTaxIdTest.php
- [x] T013 [US4] Implementar la migración de datos (con la regla repetida a propósito o invocando `TaxIdNormalizer` con `verifyCheckDigit=false`; documentar la elección) en backend/database/migrations/2026_11_03_000002_normalize_organizations_tax_id.php hasta pasar T012
- [x] T014 [US4] Cambiar los NIT demo `900123456-1`, `900234567-2` y `900345678-3` a su número base en todos los seeders que los usan (backend/database/seeders/DemoOrganizationsSeeder.php, DemoBranchTreatmentsSeeder.php, DemoGeneratorRelationshipsSeeder.php, DemoPreapprovedWastesSeeder.php, DemoTransportSchedulesSeeder.php, DemoUsersSeeder.php, DemoVehiclesSeeder.php, DemoWastesSeeder.php, OrganizationalAreaSeeder.php) y verificar con grep que no queda ninguno con guion
- [x] T015 [US4] Correr la migración en la base local y verificar con psql: ningún NIT con puntos, espacios ni guion, y `ECOLINK-PLATFORM` intacto. Si hay choques, detenerse y reportarlos al usuario.

## Phase 5: User Story 2 — La identificación se muestra en formato legible (P2)

**Goal**: NIT `900.123.456-8` y CC `1.127.607.127` en listados y detalles.

**Independent Test**: El detalle de una organización NIT `900123456` muestra `900.123.456-8`.

- [x] T016 [P] [US2] Escribir los tests (deben fallar) de presentación en frontend/apps/next/features/admin/OrganizationDetailScreen.test.tsx y frontend/apps/next/features/admin/OrganizationsListScreen.test.tsx
- [x] T017 [US2] Usar `formatTaxId()` en frontend/apps/next/features/admin/OrganizationDetailScreen.tsx, frontend/apps/next/features/admin/OrganizationsListScreen.tsx y frontend/apps/next/features/admin/LinkedGeneratorDetailScreen.tsx hasta pasar T016

## Phase 6: User Story 3 — El buscador encuentra el NIT en cualquier formato (P2)

**Goal**: Buscar `900.123.456-8` encuentra `900123456`.

**Independent Test**: `GET /api/admin/organizations?search=900.123.456-8` devuelve la organización.

- [x] T018 [US3] Escribir los tests (deben fallar) de búsqueda por variantes de formato en `index()` y `search()`, en backend/tests/Feature/Admin/OrganizationControllerTest.php
- [x] T019 [US3] Agregar `orWhere('tax_id', 'ILIKE', ...)` con `TaxIdNormalizer::searchKey()` en `index()` y `search()` de backend/app/Http/Controllers/Api/Admin/OrganizationController.php hasta pasar T018

## Phase 7: Polish & Cross-Cutting

- [x] T020 Pint sobre los archivos PHP modificados; `yarn tsc --noEmit -p .`; lint de los archivos frontend modificados comparado con la línea base
- [x] T021 Suites completas: backend (`composer test`) y frontend (`yarn vitest run`)
- [x] T022 Revisión de seguridad con `especialista-seguridad` (principio V): deduplicación, carga masiva y migración
- [x] T023 Verificación en el navegador según quickstart.md (si el servidor de desarrollo está disponible; si no, reportarlo). 2026-11-03: listado, búsqueda y alta verificados; el detalle de organización quedó pendiente porque el servidor de desarrollo dejó de servir las rutas con `[id]` (caída de su proceso auxiliar, ajena al cambio). 2026-11-03 (retomado): detalle de organización (`900.123.456-8 (NIT)`), detalle de generador vinculado (`NIT 900.123.456-8`) y `ECOLINK-PLATFORM` intacto, verificados.
- [x] T024 Commit `fix(organizaciones): normalizar la identificación según su tipo (RN-002)` cuando el usuario lo apruebe

## Dependencies & Execution Order

- Phase 1 → Phase 2 (los vectores alimentan ambos tests).
- Phase 2 bloquea todas las historias.
- US1 (Phase 3) y US4 (Phase 4) son P1. Se recomienda US1 antes que US4: la migración reutiliza la regla ya probada en el alta.
- US2 y US3 dependen solo de Phase 2 y pueden ir en paralelo con US1/US4.
- Phase 7 al final.

## Parallel Opportunities

- T002 ∥ T004 (backend y frontend, archivos distintos).
- T010 ∥ T006–T009 (frontend vs backend).
- T016–T017 (frontend) ∥ T018–T019 (backend).

## Implementation Strategy

1. **MVP**: Phases 1–3 (US1). Ya cierra el hueco de duplicados para todo dato nuevo.
2. **US4** inmediatamente después, para que los datos existentes cumplan la misma regla. Sin ella, un NIT viejo con guion no choca con su variante sin guion.
3. **US2 y US3**: mejoras de presentación y búsqueda.
4. **Phase 7**: verificación, revisión de seguridad y commit.
