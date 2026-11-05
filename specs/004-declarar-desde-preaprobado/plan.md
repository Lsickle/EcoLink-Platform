# Implementation Plan: Declarar un residuo a partir de un residuo preaprobado

**Branch**: `004-declarar-desde-preaprobado` (se trabaja sobre `main`, igual que en las specs 001–003) | **Date**: 2026-11-04 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `specs/004-declarar-desde-preaprobado/spec.md`

## Summary

La tarjeta "Residuo Preaprobado" del asistente se habilita. El Generador elige un preaprobado de un Gestor con el que tiene relación comercial activa, y el servidor copia al Borrador los datos, la clasificación (que queda fija) y la ficha de seguridad. Al declarar, y solo después de las validaciones de la declaración, el residuo hereda la aprobación técnica del tratamiento del preaprobado y queda Clasificado. Así funciona desde la Fase 3 y el usuario lo confirmó el 2026-11-04.

En el mismo cambio:
- la sugerencia pasiva pasa a usar la misma regla de visibilidad;
- se corrige el defecto que llevaba un Borrador directo a Clasificado;
- se corrigen dos textos que no describían el comportamiento real;
- el preaprobado gana una ficha de seguridad opcional.

Diseño en [research.md](./research.md), con las decisiones D1–D9.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19 / Next.js 16 (frontend web)

**Primary Dependencies**: Sanctum; Laravel Filesystem (`Storage::copy`); Base UI + shadcn en el frontend; Solito (`frontend/packages/app`)

**Storage**: PostgreSQL 17. Una migración con 2 columnas nuevas en `wastes` (data-model.md). Los archivos van al disco por defecto (S3 en producción).

**Testing**: Pest 4 (backend, `tests/Feature/Admin/*`); Vitest + Testing Library (frontend)

**Target Platform**: web (asistente de declaración, detalle de residuo, formulario y detalle de preaprobado)

**Project Type**: monorepo web: `backend/` (API) + `frontend/apps/next` + `frontend/packages/app`

**Performance Goals**: catálogo y sugerencias en < 1 s con decenas de relaciones por Generador. La consulta de visibilidad son dos subconsultas indexadas por `generator_organization_id`.

**Constraints**:
- todo control (visibilidad, bloqueo de clasificación, ventana de la ficha) en el servidor;
- 404 indistinguible para preaprobados no visibles;
- herencia atómica con `submit()` (misma transacción).

**Scale/Scope**: 3 endpoints nuevos y 7 modificados (contracts/api.md), 2 servicios, 1 migración, unas 6 pantallas o componentes frontend.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ⚠️ Las columnas `wastes.preapproved_source_*` no están en `esquema-bd`. Se declaran como gap (research D1, data-model.md), y una tarea lleva el DDL al skill. No se inventa otra estructura. |
| II. Trazabilidad | ✅ Comentarios y tests citan la Fase 3 (`014a1b8`), las decisiones del usuario 2026-11-03/04 y los IDs FR-xxx de la spec. La regla de la ficha cita el commit `d31fcdf`. |
| III. No reinterpretación silenciosa | ✅ La contradicción con la Fase 3 (herencia contra pendiente) se le planteó al usuario y él la resolvió (2026-11-04). También se le planteó la ventana de la ficha. No queda ninguna pendiente. |
| IV. TDD | ✅ Cada tarea arranca con un test que falla (skill `tdd`). Algunos tests actuales de `usePreapprovedMatch` sobre residuos en `BR` cambian de expectativa; se reescriben primero. |
| V. Revisión de seguridad | ✅ Requerida (FR-020, research D9): `especialista-seguridad` revisa antes de cerrar. |

**Gate**: pasa. El gap de esquema queda declarado, no cuenta como violación.

**Re-check post-diseño**: sin cambios. El diseño no agrega dependencias ni proyectos.

## Project Structure

### Documentation (this feature)

```text
specs/004-declarar-desde-preaprobado/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md            # /speckit-tasks
```

### Source Code

```text
backend/
├── database/migrations/2026_11_04_000001_add_preapproved_source_to_wastes.php   # NUEVO
├── app/Models/Waste.php                                   # relación, constantes, isClassificationLocked()
├── app/Services/PreapprovedVisibilityService.php          # NUEVO (D2)
├── app/Services/PreapprovedTreatmentInheritanceService.php# NUEVO (D3), extraído de usePreapprovedMatch()
├── app/Services/PreapprovedSourceApplier.php              # NUEVO (D4/D6): copia datos, clasificación y SDS
├── app/Http/Controllers/Api/Admin/WastePreapprovedSourceController.php  # NUEVO: catalog/store/destroy
├── app/Http/Controllers/Api/Admin/WasteController.php     # submit(), sync*() (bloqueo), show()
├── app/Http/Controllers/Api/Admin/WasteTreatmentApprovalController.php # preapprovedMatches(), usePreapprovedMatch()
├── app/Http/Controllers/Api/Admin/FileController.php      # authorizeEntity(), guarda SDS en destroy()
├── app/Http/Controllers/Api/Admin/PreapprovedWasteController.php # show(): sds_file
├── routes/api.php
└── tests/Feature/Admin/
    ├── PreapprovedVisibilityServiceTest.php               # NUEVO
    ├── WastePreapprovedSourceTest.php                     # NUEVO
    ├── WasteControllerTest.php                            # submit con herencia, bloqueo de sync
    ├── WasteTreatmentApprovalControllerTest.php           # matches filtrados, use en BR
    ├── FileControllerTest.php                             # SDS del preaprobado, guarda de destroy, ventana APR
    └── PreapprovedWasteControllerTest.php                 # sds_file en show

frontend/
├── packages/app/features/admin/api.ts                     # fetchWastePreapprovedCatalog, applyPreapprovedSource,
│                                                          # clearPreapprovedSource; tipos; submitWaste devuelve warning
└── apps/next/features/admin/waste/
    ├── PreapprovedPicker.tsx (+ .test.tsx)                # NUEVO: catálogo con búsqueda
    ├── WasteWizard.tsx (+ .test.tsx)                      # tarjeta habilitada, clasificación bloqueada,
    │                                                      # sugerencia oculta en TEMPLATE, mensajes, aviso al declarar
    ├── WasteDetailScreen.tsx (+ .test.tsx)                # origen visible; mensajes de la sugerencia
    ├── PreapprovedTreatmentInfo.tsx (+ .test.tsx)         # texto real (FR-017c)
    ├── CreatePreapprovedWasteForm.tsx (+ .test.tsx)       # SDS opcional (crear/editar)
    └── PreapprovedWasteDetailScreen.tsx (+ .test.tsx)     # ver/reemplazar/quitar SDS
```

**Structure Decision**: se usa la estructura existente del monorepo, sin carpetas base nuevas. Los servicios van en `app/Services/`, como `WasteBulkImportService`.

## Orden de implementación (para `/speckit-tasks`)

1. **Fundación** (bloquea todo): migración, modelo y `PreapprovedVisibilityService` con sus tests.
2. **US1, visibilidad**: filtrar `preapprovedMatches()` y `usePreapprovedMatch()` (404). Es la exposición que cierra; se puede entregar sola.
3. **US4, defecto de la sugerencia**:
   - `PreapprovedTreatmentInheritanceService`;
   - `use` en `BR` solo fija el origen;
   - herencia dentro de `submit()`;
   - textos (asistente, detalle, tooltip).
   Va antes que US2 porque US2 reutiliza la herencia diferida.
4. **US2, tarjeta**:
   - catálogo, aplicar y quitar;
   - bloqueo de `sync*()`;
   - `show()` con `preapproved_source`;
   - `PreapprovedPicker`;
   - asistente.
5. **US3, ficha**:
   - SDS en el preaprobado (`FileController::authorizeEntity()`, formulario y detalle);
   - copia al aplicar;
   - guarda de `destroy()`;
   - tests de la ventana `APR`/`SUS`.
6. **Cierre**: llevar el DDL a `esquema-bd`, `composer test`, vitest, tsc, ESLint contra la línea base, `especialista-seguridad`, `/code-review` y prueba en el navegador (quickstart).

Delegación: el backend lo hace `backend-laravel` y el frontend `frontend-web`, ambos desde el hilo principal. El frontend arranca cuando estén listos los contratos de cada historia.

## Complexity Tracking

Sin violaciones de la constitución que justificar.
