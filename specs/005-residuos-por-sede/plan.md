# Implementation Plan: Residuos por sede mediante exclusiones

**Branch**: `005-residuos-por-sede` | **Date**: 2026-11-05 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `/specs/005-residuos-por-sede/spec.md`

## Summary

Un residuo aplica en todas las sedes de su organización salvo donde se excluya. Se agrega la tabla `branch_waste_exclusions` (ausencia de fila = aplica), una pestaña **Residuos** en el detalle de la sede para excluir e incluir (permiso `branches.update`, personal de EcoLink incluido), el filtro por Sede Solicitante en solicitudes de servicio (backend obligatorio, frontend como reflejo), la eliminación de "Sede Generadora" del asistente de declaración y la sede opcional en la carga masiva (con sede = exclusiones para las demás sedes activas). `wastes.branch_id` queda sin uso para residuos de Generador, sin migrar datos (decisión B del usuario).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19 / Next.js 16 + Solito (frontend web)

**Primary Dependencies**: Sanctum; PhpSpreadsheet (ya usado por la plantilla de la spec 003); shadcn/ui (Tabs, Table, Switch/Button)

**Storage**: PostgreSQL 17, tabla nueva `branch_waste_exclusions` (ver [data-model.md](./data-model.md))

**Testing**: Pest (backend, tests filtrados durante TDD); Vitest + Testing Library (frontend); `tsc --noEmit`

**Target Platform**: web (backend API + frontend Next.js); móvil fuera de alcance

**Project Type**: monorepo web (backend Laravel + frontend Next.js/Solito)

**Performance Goals**: la pestaña Residuos responde paginada (15 por página) con una sola consulta con `LEFT JOIN`/`EXISTS` sobre las exclusiones, sin N+1; la validación de ítems de solicitud agrega una consulta por solicitud, no una por ítem

**Constraints**: aislamiento multi-tenant (sede y residuo de la misma organización); transacción por fila en la carga masiva (spec 003) incluye las exclusiones

**Scale/Scope**: decenas de sedes y cientos de residuos por organización. 3 endpoints nuevos, 4 modificados, 3 pantallas tocadas (detalle de sede, asistente de declaración, asistente de solicitud) y la plantilla Excel

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principio | Estado | Cómo se cumple |
|-----------|--------|----------------|
| I. Esquema como fuente de verdad | ✅ con gap declarado | Tabla nueva no presente en `esquema-bd`: se declara en data-model.md y se agrega al skill (y a la copia canónica del repo de docs) en la misma tarea que la migración. `wastes.branch_id` se marca obsoleta allí. |
| II. Trazabilidad | ✅ | Tests y comentarios citan FR-0XX de la spec 005, RN-056 (solicitud pertenece a sucursal), D-S06 (validación de ítems) y FR-003/FR-011 de la spec 003 que se modifican. |
| III. No reinterpretación silenciosa | ✅ | Las decisiones abiertas se consultaron (sede nueva, filtro en solicitudes, asistente, permisos, datos existentes). Las decisiones de diseño restantes (permiso reutilizado, columna conservada) están en research.md y se reportan al usuario. Desviación de la spec 003 señalada explícitamente. |
| IV. TDD | ✅ | Cada tarea empieza por el test que falla (skill `tdd`). |
| V. Revisión de seguridad | ⚠️ requerida | Toca autorización y aislamiento multi-tenant (endpoints nuevos sobre sede ajena, IDOR de `waste_id`/`branch_id`, filtro en solicitudes). `especialista-seguridad` revisa antes de cerrar. |

Re-check post-diseño: sin violaciones nuevas; Complexity Tracking vacío.

## Project Structure

### Documentation (this feature)

```text
specs/005-residuos-por-sede/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/api.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── database/migrations/2026_11_05_*_create_branch_waste_exclusions_table.php   # nueva
├── app/Models/{Branch,Waste}.php                                                # relaciones + scope appliesToBranch
├── app/Http/Controllers/Api/Admin/BranchWasteController.php                     # nueva: index / exclude / include
├── app/Http/Controllers/Api/Admin/BranchController.php                          # BRANCH_EVENTS + 2 eventos
├── app/Http/Controllers/Api/Admin/ServiceRequestController.php                  # eligibleWastes(branch_id) + validación de ítems
├── app/Http/Controllers/Api/Admin/WasteController.php                           # quitar branch_id (reglas, filtro index)
├── app/Services/WasteBulkImportService.php                                      # sede opcional + exclusiones
├── app/Services/WasteBulkImportTemplate.php                                     # encabezado sin * y nota nueva
├── routes/api.php
└── tests/Feature/Admin/{BranchWasteExclusionTest,ServiceRequestControllerTest,WasteBulkImportControllerTest,WasteControllerTest}.php

frontend/
├── packages/app/features/admin/{api.ts,types.ts}                                # cliente de los endpoints
└── apps/next/features/admin/
    ├── BranchDetailScreen.tsx (+ test)                                          # pestaña Residuos
    ├── waste/WasteWizard.tsx (+ test)                                           # quitar Sede Generadora
    ├── waste/WasteDetailScreen.tsx (+ test)                                     # dejar de mostrar waste.branch
    └── service-requests/ServiceRequestWizard.tsx (+ test)                       # eligible-wastes por sede, ítems no aplicables

.claude/skills/esquema-bd/SKILL.md                                               # tabla nueva + nota de obsolescencia
```

**Structure Decision**: monorepo existente (`backend/` Laravel, `frontend/apps/next` + `frontend/packages/app`). Ejecución por capas con los subagentes `backend-laravel` y luego `frontend-web`, y al final `qa-test-runner` y `especialista-seguridad`.

## Complexity Tracking

Sin violaciones que justificar.
