# Implementation Plan: Normalización de la identificación de organizaciones

**Branch**: `002-normalizacion-nit` (se trabaja en `main`, sin rama, según la convención del repo) | **Date**: 2026-11-03 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/002-normalizacion-nit/spec.md`

## Summary

La identificación de una organización se normaliza según su tipo antes de validarla y guardarla:

- NIT: solo el número base, comprobando el dígito de verificación si se escribe.
- CC y CE: solo dígitos.
- Pasaporte y Tax ID: en mayúsculas, sin espacios.

Así RN-002 compara números y no formatos. Una regla en el backend (`TaxIdNormalizer`) se usa en el alta de organizaciones, en la carga masiva y en la migración de los datos existentes. Un helper gemelo en el frontend (`taxId.ts`) valida en el formulario y formatea la presentación (`900.123.456-8`). Ambos se prueban con los mismos vectores. La búsqueda acepta cualquier formato. Ver [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19 / Next.js 16 (frontend web).

**Primary Dependencies**: Ninguna nueva.

**Storage**: PostgreSQL 17. Sin columnas nuevas; migración solo de datos sobre `organizations.tax_id`.

**Testing**: Pest (backend), Vitest + Testing Library (frontend).

**Target Platform**: API REST + web (`frontend/apps/next`). La lógica compartida va en `frontend/packages/app`.

**Project Type**: Web application (monorepo backend + frontend).

**Performance Goals**: Sin impacto. La normalización es O(longitud del valor) y la búsqueda agrega un `OR` sobre una columna ya indexada.

**Constraints**:
- La migración no debe aplicar nada si encuentra choques o valores no normalizables.
- La organización Plataforma no se toca.

**Scale/Scope**: Unas decenas de organizaciones en la base local; volumen de producción desconocido. La migración procesa todas en memoria, lo que es aceptable hasta decenas de miles.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Consultado `esquema-bd`: `tax_id VARCHAR(30) NOT NULL`, unicidad compuesta con `tax_id_type` (RN-002 / T-04). Sin cambios de estructura. |
| II. Trazabilidad | ✅ RN-002 y el hallazgo #11 (especialista-seguridad, 2026-11-03) se citan en código, tests y commit. |
| III. No reinterpretación silenciosa | ✅ Las cuatro decisiones abiertas las resolvió el usuario el 2026-11-03 (registradas en la spec). Los rangos de CE, Pasaporte y Tax ID son supuestos declarados. |
| IV. TDD | ✅ Cada pieza empieza con su test (ver orden en tasks). |
| V. Revisión de seguridad | ✅ Toca la validación de la carga masiva y la deduplicación de organizaciones: se pide una pasada de `especialista-seguridad` antes de cerrar. |

Re-evaluado después del diseño (Phase 1): sin violaciones.

## Project Structure

### Documentation (this feature)

```text
specs/002-normalizacion-nit/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── app/Services/TaxIdNormalizer.php                       # NUEVO: regla única de normalización
├── app/Http/Controllers/Api/Admin/OrganizationController.php   # store(): normaliza antes de validar; index()/search(): búsqueda por clave
├── app/Services/GeneratorBulkImportService.php            # normaliza antes de agrupar
├── database/migrations/2026_11_03_000002_normalize_organizations_tax_id.php   # NUEVO: migración de datos
├── database/seeders/Demo*Seeder.php, OrganizationalAreaSeeder.php            # NIT demo normalizados
└── tests/
    ├── Unit/TaxIdNormalizerTest.php                       # NUEVO
    ├── Feature/Admin/OrganizationControllerTest.php       # alta y búsqueda
    ├── Feature/Admin/GeneratorBulkImportControllerTest.php
    └── Feature/NormalizeOrganizationsTaxIdTest.php            # NUEVO (mismo lugar que los otros tests de backfill)

frontend/
├── packages/app/features/admin/taxId.ts (+ taxId.test.ts) # NUEVO: gemelo del backend
└── apps/next/features/admin/
    ├── CreateOrganizationForm.tsx                         # validación en cliente
    ├── OrganizationDetailScreen.tsx                       # formato de presentación
    ├── OrganizationsListScreen.tsx                        # formato en "Ver NIT"
    └── LinkedGeneratorDetailScreen.tsx                    # formato de presentación
```

**Structure Decision**: Monorepo existente (`backend/` + `frontend/apps/next` + `frontend/packages/app`). La regla de dominio del backend va en `app/Services`, donde viven los otros helpers de dominio; el gemelo del frontend va en `packages/app/features/admin` junto a `formatDate.ts` y `riskLevel.ts`.

## Riesgos

- **Choques en datos reales**: la migración se detiene y los lista. La resolución (fusionar o corregir) es manual y está fuera de esta funcionalidad.
- **Seeders demo**: buscan por `tax_id` literal. Si alguno queda con el formato viejo, no encuentra su organización y el seed demo sale incompleto, sin error visible. Se cubre con un grep de verificación en las tareas.
- **Vectores de prueba**: solo `900123456 → 8` está verificado a mano. Los demás deben confirmarse contra la DIAN antes de fijarlos en los tests (ver research §1).

## Complexity Tracking

Sin violaciones de la constitución que justificar.
