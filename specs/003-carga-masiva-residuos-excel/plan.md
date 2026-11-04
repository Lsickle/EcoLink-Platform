# Implementation Plan: Carga masiva de residuos con plantilla Excel

**Branch**: `003-carga-masiva-residuos-excel` | **Date**: 2026-11-03 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `/specs/003-carga-masiva-residuos-excel/spec.md`

## Summary

La carga masiva de residuos pasa de CSV a una plantilla Excel generada por organización, como la de Generadores: listas desplegables de sede (sedes activas de la organización) y de los catálogos de un solo valor (por nombre), encabezados obligatorios con `*` rojo y una nota por columna. La carga solo acepta `.xlsx`, lo lee con las mismas salvaguardas que la de Generadores, exige los datos de la declaración (nombre, sede, categoría, cantidad, unidad, frecuencia y al menos una corriente Y/A o un código UN) y resuelve los catálogos por nombre sin mayúsculas ni tildes. Se comparte con la carga de Generadores la lectura segura y la escritura de encabezados, y se le aplican los hallazgos de seguridad de aquella que aplican aquí (tope de 1000 filas, auditoría dentro de la transacción, huella del archivo, límites por organización).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19, Next.js 16 + Solito (frontend web)

**Primary Dependencies**: `phpoffice/phpspreadsheet ^5.10` (ya incorporada, verificada por stack-advisor 2026-11-02); shadcn/ui en el frontend

**Storage**: PostgreSQL 17, sin cambios de esquema

**Testing**: Pest 4 (backend), Vitest + Testing Library (frontend)

**Target Platform**: servidor Linux (Sail en local); navegador

**Project Type**: monorepo web (API Laravel + Next.js)

**Performance Goals**: una carga de 1000 filas dentro del tiempo de espera de la petición (SC-005)

**Constraints**: procesamiento síncrono; contenido descomprimido ≤ 50 MB; archivo ≤ 5 MB; 1000 filas de datos por archivo

**Scale/Scope**: 1 endpoint nuevo (plantilla), 1 cambiado (carga), 1 clase nueva de plantilla, 1 lector compartido, 1 pantalla del frontend

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principio | Estado | Cómo se cumple |
|---|---|---|
| I. Esquema como fuente de verdad | ✅ | Sin cambios de esquema; las columnas usadas ya existen (`data-model.md`). Consultar `esquema-bd` si en implementación aparece una columna nueva. |
| II. Trazabilidad | ✅ | Comentarios y tests citan RN-047, CU de carga masiva, la decisión del usuario 2026-11-03 y los hallazgos de seguridad (#3, #4, #5, #9) del commit 0ddcb8a. |
| III. Sin reinterpretación silenciosa | ✅ | Las cuatro decisiones de alcance las tomó el usuario. Supuestos documentados en la spec (tope de 1000 filas). Gap señalado en research R6: la carga exige sede aunque `submit()` no. |
| IV. TDD | ✅ | Cada tarea empieza por el test que falla; los tests actuales de Generadores protegen el refactor del lector compartido. |
| V. Revisión de seguridad | ✅ | Subida de archivos, autorización a nombre de terceros y aislamiento multi-tenant: `especialista-seguridad` antes de cerrar. |
| Workflow Tier 2 | ✅ | spec → plan → tasks → implement, con `/code-review` y verificación antes de cerrar. |

Re-check post-diseño: sin cambios; no hay violaciones que justificar.

## Project Structure

### Documentation (this feature)

```text
specs/003-carga-masiva-residuos-excel/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   └── api.md
├── checklists/
│   └── requirements.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── app/
│   ├── Http/Controllers/Api/Admin/
│   │   └── WasteBulkImportController.php      # template() nuevo; store() con .xlsx y huella del archivo
│   ├── Providers/AppServiceProvider.php       # throttles waste-bulk-import (+organización) y -template
│   └── Services/
│       ├── Spreadsheets/                      # NUEVO: lector seguro y encabezados compartidos
│       ├── GeneratorBulkImportService.php     # usa el lector compartido (sin cambio de comportamiento)
│       ├── GeneratorBulkImportTemplate.php    # usa el ayudante de encabezados compartido
│       ├── WasteBulkImportService.php         # .xlsx, obligatorios, catálogos por nombre, tope 1000
│       └── WasteBulkImportTemplate.php        # NUEVO: plantilla por organización
├── routes/api.php                             # GET wastes/bulk-import/template antes de wastes/{waste}
└── tests/Feature/Admin/
    ├── WasteBulkImportControllerTest.php      # se reescribe a .xlsx
    ├── WasteBulkImportTemplateTest.php        # NUEVO
    └── GeneratorBulkImport*Test.php           # sin cambios: deben seguir en verde

frontend/
├── packages/app/features/admin/api.ts         # downloadWasteBulkImportTemplate()
└── apps/next/features/admin/
    ├── WasteBulkImportScreen.tsx              # descarga de plantilla, .xlsx, sin tabla de códigos
    └── WasteBulkImportScreen.test.tsx
```

**Structure Decision**: monorepo existente (`backend/` Laravel, `frontend/apps/next` + `frontend/packages/app`). La lógica nueva vive junto a sus equivalentes de la carga de Generadores; lo compartido va a `backend/app/Services/Spreadsheets/`.

## Complexity Tracking

Sin violaciones de la constitución que justificar.
