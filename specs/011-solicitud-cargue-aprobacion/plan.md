# Implementation Plan: Condiciones y aprobación de la Solicitud de Cargue

**Branch**: `011-solicitud-cargue-aprobacion` (se trabaja sobre `main`, como en las specs 004–010) | **Date**: 2026-11-08 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/011-solicitud-cargue-aprobacion/spec.md`

## Summary

La Solicitud de Cargue pasa de decidirse por residuo a decidirse completa.
- **Flujo directo**: un paso, que decide el Gestor.
- **Cadena**: dos pasos. Primero el Subgestor y, si aprueba (estado nuevo `INTERMEDIARY_APPROVED`), el Gestor, que antes no la ve.
- **Cartera**: se revisa contra el destinatario.
- **Revalidación**: todo se revalida al enviar y al aprobar, con 409 si otra persona decidió primero.
- **Servicio exclusivo**: se registra en la solicitud.

**Enfoque técnico**:
- **Datos**: una migración aditiva con 6 columnas, más una migración de datos para las solicitudes en curso; un estado nuevo y transiciones en los seeders idempotentes.
- **Servidor**:
  - un servicio nuevo, `ServiceRequestDecisionService`, con dos endpoints (`approve`, `reject`), en reemplazo de la decisión por ítem;
  - la visibilidad, en un scope del modelo;
  - la revalidación, extraída a métodos compartidos por `store`, `update` y `submit`;
  - una notificación nueva.
- **Pantallas**: panel de decisión en el detalle, estado nuevo en el listado, y en el asistente la opción de servicio exclusivo y los destinatarios bloqueados.

Detalle: [research.md](research.md), [data-model.md](data-model.md), [contracts/api.md](contracts/api.md), [quickstart.md](quickstart.md).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript / React 19 / Next.js 16 (Solito)

**Primary Dependencies**:
- **Backend**: Sanctum; motor de Workflow propio; Notifications en cola (`database`), plantilla EcoLink 360 (`MailBlock`).
- **Web**: shadcn/ui, Tailwind; `api-client.ts` con `ConflictError` (spec 010).

**Storage**: PostgreSQL 17. 1 migración aditiva, 1 migración de datos y filas de seeder.

**Testing**: Pest (Feature), Vitest + Testing Library

**Target Platform**: web (panel admin)

**Project Type**: monorepo web (backend API + frontend Next)

**Performance Goals**: la lista y el detalle siguen en menos de 1 s con los volúmenes actuales. El scope de visibilidad usa columnas indexadas (`counterparty_organization_id`, `gestor_organization_id`, `organization_id`).

**Constraints**:
- aislamiento multi-tenant: el Gestor no ve la solicitud de la cadena antes de tiempo;
- la máscara de la spec 006 se conserva;
- sin cambios de permisos;
- Programación de Recolección sin cambios de comportamiento, salvo la defensa de la cabecera `APPROVED`.

**Scale/Scope**:
- 2 migraciones y 2 seeders tocados;
- 1 servicio y 1 notificación nuevos;
- 1 controlador ampliado (2 endpoints nuevos, 2 eliminados);
- 2 notificaciones ajustadas;
- 3 pantallas web ajustadas (asistente, detalle y listado).

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se consultó `esquema-bd`: `waste_service_requests` no tiene ninguna de las columnas nuevas y está desfasada (usa `workflow_status`). Gap declarado en `data-model.md`; mandan las migraciones. Al cerrar hay que actualizar la skill. |
| II. Trazabilidad | ✅ Tests y comentarios citan spec 011 FR-xxx, D-S23/D-S25, spec 006/008/009, RN-056. |
| III. No reinterpretación | ✅ Las 9 decisiones las dio el usuario (2026-11-08). Hay una corrección a la spec que se le señala: el personal de EcoLink hoy **sí** decide; se conserva así. |
| IV. TDD | ✅ Cada tarea empieza con el test que falla (skill `tdd`). |
| V. Seguridad | ✅ Toca visibilidad entre organizaciones (Gestor en cadena) y autorización por paso. Se programa la revisión de `especialista-seguridad` antes de cerrar. |

**Resultado**: pasa. Re-evaluado después del diseño de la Fase 1: sin cambios.

## Project Structure

### Documentation (this feature)

```text
specs/011-solicitud-cargue-aprobacion/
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
├── database/migrations/2026_11_08_100001_add_decision_and_exclusive_to_waste_service_requests_table.php  # nueva
├── database/migrations/2026_11_08_100002_reset_in_flight_service_request_item_decisions.php              # nueva (datos, FR-028)
├── database/seeders/ServiceStatusSeeder.php              # + INTERMEDIARY_APPROVED
├── database/seeders/ServiceRequestWorkflowSeeder.php     # + transiciones del paso intermedio y cancelación
├── app/Models/WasteServiceRequest.php                    # fillable, casts, relaciones de quién decidió, requiresIntermediaryApproval(), pendingDeciderOrganizationId(), visibleTo()
├── app/Services/ServiceRequestDecisionService.php        # nuevo: approve/reject con lock, 409, vínculos, correos
├── app/Services/ServiceRequestApprovalService.php        # se retira approveItem/rejectItem/recalculateHeaderStatus; transitionHeader se conserva
├── app/Policies/ServiceRequestPolicy.php                 # view() con visibilidad nueva; decide()
├── app/Http/Controllers/Api/Admin/ServiceRequestController.php   # approve, reject; index/show; counterparties (cartera); store/update/submit (revalidación, exclusivo); reopen
├── app/Http/Controllers/Api/Admin/TransportScheduleController.php # cabecera APPROVED (FR-027)
├── app/Notifications/ServiceRequestIntermediaryApprovedNotification.php  # nueva
├── app/Notifications/ServiceRequestDecidedNotification.php        # motivo, paso, exclusivo
├── app/Notifications/ServiceRequestSubmittedNotification.php      # exclusivo
├── routes/api.php                                        # + approve/reject, - items/{item}/approve|reject
└── tests/Feature/Admin/ServiceRequestDecisionTest.php    # nuevo; se ajustan ServiceRequestControllerTest y los tests de notificaciones

frontend/
├── packages/app/features/admin/{api.ts,types.ts}         # approveServiceRequest, rejectServiceRequest; campos nuevos; - funciones por ítem
└── apps/next/features/admin/service-requests/
    ├── ServiceRequestWizard.tsx (+ test)                  # servicio exclusivo, destinatario bloqueado, cantidad > 0, fecha
    ├── ServiceRequestDetailScreen.tsx (+ test)            # paso actual, panel Aprobar/Rechazar, motivo, quién decidió; sin acciones por ítem
    └── ServiceRequestsListScreen.tsx (+ test)             # estado nuevo, filtro, marca exclusivo
```

**Structure Decision**: monorepo existente, sin carpetas base nuevas.

## Orden de implementación sugerido

1. **Fundación**: migraciones, seeders (estado y transiciones), métodos del modelo. Tests del seeder y del modelo.
2. **US1 + US2 backend**: `ServiceRequestDecisionService`, endpoints, policy y visibilidad, retiro de la decisión por ítem, correos. Es el núcleo; las dos historias comparten el servicio.
3. **US3 backend**: cartera contra el destinatario y `cartera_blocked`.
4. **US4 backend**: revalidación en `submit`/`store`/`update`, vínculos al aprobar, 409. Defensa en Programación (FR-027).
5. **US6 backend**: servicio exclusivo.
6. **Web**: api y tipos, detalle (US5), listado, asistente (US3/US6/US4).
7. **Cierre**: `especialista-seguridad`; `qa-test-runner` (suites completas); `/code-review`; quickstart en el navegador; actualizar `esquema-bd`.

## Complexity Tracking

| Elemento | Por qué hace falta | Alternativa más simple rechazada |
|---|---|---|
| Estado `INTERMEDIARY_APPROVED` y columnas `intermediary_decided_*` | Decisión 1: dos aprobaciones, con autor y fecha cada una, y la visibilidad del Gestor depende de la primera | Inferir el paso del `workflow_logs`: consultas costosas en el listado y frágiles |
| Eliminar los endpoints por ítem en vez de dejarlos | Dejarlos permitiría decidir sin respetar el paso del Subgestor | Mantenerlos deshabilitados: código muerto con riesgo de reactivarse |
| Migración de datos de solicitudes en curso | Sin ella quedarían ítems aceptados sueltos en solicitudes pendientes, que Programación podría agendar | Ignorarlas: rompe FR-027 |
