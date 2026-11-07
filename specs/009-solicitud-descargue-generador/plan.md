# Implementation Plan: Solicitud de descargue creada por el Generador (autotransporte)

**Branch**: `009-solicitud-descargue-generador` (se trabaja sobre `main`, como en las specs 004–008) | **Date**: 2026-11-06 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/009-solicitud-descargue-generador/spec.md`

## Summary

El Generador crea, edita, elimina (en Borrador) y envía solicitudes de descargue en **autotransporte** hacia un Gestor o Subgestor vinculado.
- **Escoge**: el destinatario, la sede receptora (con dirección), su sede de origen, los residuos elegibles con cantidades, y su vehículo y conductor (obligatorios al enviar).
- **En la US3** (destinatario Subgestor, sede de un Gestor de su cadena), la decisión pasa por un estado intermedio nuevo, `INTERMEDIARY_APPROVED`: primero aprueba el Subgestor, luego el Gestor.

**Enfoque técnico**:
- **Datos**: una columna de destinatario y dos de auditoría del primer paso, más el estado y las transiciones nuevas en el seeder idempotente del workflow.
- **Servidor**:
  - tres endpoints de apoyo al formulario y dos de edición y eliminación;
  - todas las validaciones en el servidor, extrayendo la elegibilidad, la cartera y las exclusiones por sede de `ServiceRequestController` a un servicio compartido.
- **Pantallas**: un formulario de una página para crear y editar, más ajustes al listado y al detalle.

Detalle: [research.md](research.md), [data-model.md](data-model.md), [contracts/api.md](contracts/api.md).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript / React 19 / Next.js 16 (Solito)

**Primary Dependencies**:
- **Backend**: Sanctum; el motor de Workflow propio (`workflows`/`workflow_transitions`).
- **Web**: shadcn/ui, Tailwind; los componentes `Label required` y Select existentes.

**Storage**: PostgreSQL 17. Una migración aditiva en `unload_requests` y filas nuevas de seeder (estado y transiciones).

**Testing**: Pest (backend, Feature), Vitest + Testing Library (web)

**Target Platform**: web (panel admin). La app móvil queda fuera de alcance.

**Project Type**: monorepo web (backend API + frontend Next)

**Performance Goals**: el formulario carga destinatarios, sedes y residuos en menos de 1 s con los volúmenes actuales (≤100 sedes por organización, ≤100 ítems por solicitud).

**Constraints**:
- aislamiento multi-tenant;
- la excepción a la spec 006 confinada al endpoint `receiving-branches`;
- cero cambios de comportamiento en las solicitudes automáticas (FR-026) y en la solicitud de cargue (R6).

**Scale/Scope**:
- 1 migración y 2 seeders tocados;
- 1 servicio nuevo;
- 1 controlador ampliado (5 endpoints nuevos);
- 2 páginas nuevas y 2 pantallas ajustadas.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se consultó `esquema-bd` (D-PRG-02/05, D-RCP-02). Las columnas nuevas se declaran en `data-model.md`. Gap: `esquema-bd` está desactualizado en `branches`; mandan las migraciones. Al cerrar hay que actualizar la skill con las 3 columnas nuevas. |
| II. Trazabilidad | ✅ Los tests y comentarios citan spec 009 FR-xxx, D-PRG-02, D-RCP-02, spec 005/006/008. |
| III. No reinterpretación | ✅ Los hallazgos R4 (ADMINISTRADOR en todas las transiciones del workflow) y R5 (la creación manual pasa a ser solo autotransporte) los confirmó el usuario el 2026-11-06. La excepción a la spec 006 también la decidió el usuario. |
| IV. TDD | ✅ Cada tarea backend y web empieza con el test que falla (skill `tdd`). |
| V. Seguridad | ✅ Toca el aislamiento multi-tenant (visibilidad por destinatario, sedes de otras organizaciones, excepción a la spec 006). Se programa la revisión de `especialista-seguridad` sobre el backend antes de cerrar, como la T031 de la spec 008. |

**Resultado**: pasa. Re-evaluado después del diseño de la Fase 1: sin cambios.

## Project Structure

### Documentation (this feature)

```text
specs/009-solicitud-descargue-generador/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── database/migrations/2026_11_06_xxxxxx_add_target_and_intermediary_decision_to_unload_requests_table.php   # nueva
├── database/seeders/UnloadRequestStatusSeeder.php        # + INTERMEDIARY_APPROVED
├── database/seeders/UnloadRequestWorkflowSeeder.php      # + 3 transiciones, + ADMINISTRADOR (R4)
├── app/Models/UnloadRequest.php                          # fillable, relaciones, requiresIntermediaryApproval(), pendingDeciderOrganizationId(), isAccessibleBy()
├── app/Services/WasteEligibilityService.php              # nuevo (extraído de ServiceRequestController)
├── app/Services/UnloadRequestWorkflowService.php         # intermediary_decided_*
├── app/Policies/UnloadRequestPolicy.php                  # decide() según el paso
├── app/Http/Controllers/Api/Admin/UnloadRequestController.php   # counterparties, receivingBranches, eligibleWastes, update, destroy; store/submit/approve/reject/index/show
├── app/Http/Controllers/Api/Admin/ServiceRequestController.php  # usa WasteEligibilityService, mismo comportamiento
├── routes/api.php
└── tests/Feature/Admin/UnloadRequestGeneratorSelfTransportTest.php   # nuevo; UnloadRequestControllerTest y UnloadRequestWorkflowSeederTest se ajustan

frontend/
├── packages/app/features/admin/{api.ts,types.ts}
└── apps/next/
    ├── app/(dashboard)/admin/unload-requests/new/page.tsx         # nueva
    ├── app/(dashboard)/admin/unload-requests/[id]/edit/page.tsx   # nueva
    └── features/admin/unload-requests/
        ├── UnloadRequestForm.tsx (+ .test.tsx)                    # nuevo
        ├── UnloadRequestsListScreen.tsx (+ test)                  # botón, columna Destinatario, estado nuevo
        └── UnloadRequestDetailScreen.tsx (+ test)                 # destinatario, origen, conductor, botones por paso, editar/eliminar
```

**Structure Decision**: monorepo existente. Backend en `backend/`, web en `frontend/apps/next` con el cliente compartido en `frontend/packages/app`. No se crean carpetas base nuevas.

## Orden de implementación sugerido

1. **Fundación**: migración, seeders (estado y transiciones), modelo y servicio de workflow. Tests del seeder y del modelo.
2. **R6, refactor sin cambio de comportamiento**: `WasteEligibilityService`. Los tests de `ServiceRequest*` deben seguir verdes sin tocarlos.
3. **US1 backend**: endpoints de apoyo; `store`, `update` y `destroy`; `submit` con revalidación; visibilidad.
4. **US1 web**: formulario, página nueva y de edición, listado y detalle.
5. **US2**: Subgestor con sede propia (sobre todo tests; la lógica es la misma de la US1).
6. **US3**: sedes de la cadena, filtro FR-010, dos pasos (Policy, approve/reject, FR-023) y su UI.
7. **Revisión**: `especialista-seguridad` y ajustes; `qa-test-runner`; `/code-review`; verificación en navegador (quickstart); actualizar `esquema-bd`.

## Complexity Tracking

| Elemento | Por qué hace falta | Alternativa más simple rechazada |
|---|---|---|
| Estado `INTERMEDIARY_APPROVED` y 2 columnas | La decisión 7 exige dos aprobaciones con autor y fecha cada una | Reutilizar `decided_by`: pierde quién aprobó el primer paso |
| Servicio `WasteEligibilityService` (refactor de un controlador ajeno) | FR-009 exige la misma regla de elegibilidad que la solicitud de cargue | Duplicar la lógica: las dos reglas se separarían con el tiempo |
