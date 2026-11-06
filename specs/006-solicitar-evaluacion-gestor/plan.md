# Implementation Plan: Solicitar la evaluación a un Gestor o Subgestor sin escoger tratamiento

**Branch**: `006-solicitar-evaluacion-gestor` | **Date**: 2026-11-05 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `/specs/006-solicitar-evaluacion-gestor/spec.md`

## Summary

El Generador deja de escoger tratamiento: pide la evaluación a una contraparte, sea Gestor directo o Subgestor. Se modela con una tabla nueva, `waste_evaluation_requests` ([research R1](./research.md)), con cadena de reenvío y declinación propias.

- El Gestor asigna el tratamiento, y en ese momento se crea la evaluación existente, sin cambios en `waste_treatment_approvals`.
- El Subgestor reenvía eligiendo solo el Gestor, o usa la asignación delegada si el Gestor es externo.
- El servidor oculta al Gestor cuando el Generador pidió a un intermediario.
- Se agregan correos de solicitud, asignación y declinación.
- El menú pasa a "Gestores Externos Vinculados".

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19 / Next.js 16 + Solito

**Primary Dependencies**: Sanctum; notificaciones de Laravel por correo en cola (patrón `OrganizationNotifier`)

**Storage**: PostgreSQL 17. Tabla nueva con UNIQUE parcial ([data-model.md](./data-model.md))

**Testing**: Pest con tests filtrados; Vitest; `tsc --noEmit`. Sin suites completas en paralelo con el servidor, por la memoria limitada.

**Target Platform**: web

**Project Type**: monorepo web

**Performance Goals**: los listados de solicitudes paginados con tope de 100 y sin N+1. Una consulta para "trabajo activo" del residuo.

**Constraints**:
- aislamiento entre organizaciones: la solicitud solo la ven el solicitante, el destinatario y EcoLink;
- ocultar al Gestor del lado del Generador, en el servidor;
- no alterar las invariantes de `waste_treatment_approvals`.

**Scale/Scope**: 7 endpoints nuevos y 6 modificados; 3 correos; 4 pantallas (modal del detalle del residuo, sección de solicitudes en evaluaciones, pestaña Tratamientos, detalle de la solicitud) más el menú.

## Constitution Check

| Principio | Estado | Cómo se cumple |
|---|---|---|
| I. Esquema | ✅ con gap declarado | La tabla nueva y la definición real de `waste_treatment_approvals` se agregan a `esquema-bd` en la misma tarea que la migración (R9). |
| II. Trazabilidad | ✅ | Se citan FR-0XX de la spec 006, WF-WST-001/014, y las decisiones del 2026-08-14 y del 2026-11-05. |
| III. No reinterpretación | ✅ | R4, R5 y R6 confirmados por el usuario el 2026-11-05: el residuo vuelve a Declarado solo sin trabajo activo; en el Subgestor atienden ADMINISTRADOR y OPERACIONES; la ocultación incluye Solicitudes de Servicio y la pestaña Actividad. |
| IV. TDD | ✅ | Cada tarea empieza por el test que falla. |
| V. Seguridad | ⚠️ requerida | Endpoints nuevos entre organizaciones, ocultación de datos y cadena de reenvío. `especialista-seguridad` revisa antes de cerrar. |

## Project Structure

### Documentation

```text
specs/006-solicitar-evaluacion-gestor/
├── plan.md, research.md, data-model.md, quickstart.md
├── contracts/api.md
└── tasks.md   # /speckit-tasks
```

### Source Code

```text
backend/
├── database/migrations/2026_11_06_*_create_waste_evaluation_requests_table.php
├── app/Models/WasteEvaluationRequest.php (+ factory)
├── app/Policies/WasteEvaluationRequestPolicy.php
├── app/Services/TreatmentApprovalCreator.php           # extraído de storeForWaste
├── app/Services/WasteEvaluationStatusService.php       # trabajo activo + regla de regreso a DEC
├── app/Services/CommercialCounterpartyService.php      # helper para ocultar al Gestor
├── app/Http/Controllers/Api/Admin/WasteEvaluationRequestController.php
├── app/Http/Controllers/Api/Admin/WasteTreatmentApprovalController.php   # retira modos owner/forward, oculta, rejectTechnical
├── app/Http/Controllers/Api/Admin/WasteController.php  # treatment_approval_mode, correo de rechazo con contraparte
├── app/Notifications/WasteEvaluation{Requested,Assigned,Declined}Notification.php
├── routes/api.php
└── tests/Feature/Admin/WasteEvaluationRequestTest.php (+ ajustes a WasteTreatmentApprovalControllerTest)

frontend/
├── packages/app/features/admin/{api.ts,types.ts}
├── apps/next/features/admin/waste/WasteDetailScreen.tsx              # modal de contrapartes, pestaña con solicitudes
├── apps/next/features/admin/waste/EvaluationRequestsPanel.tsx        # recibidas/enviadas (nuevo)
├── apps/next/features/admin/waste/EvaluationRequestDetailScreen.tsx  # reenviar / asignar / declinar (nuevo)
├── apps/next/app/(dashboard)/admin/evaluation-requests/[id]/page.tsx
├── apps/next/config/sidebar-nav.tsx + subgestor-gestor-relationships/page.tsx   # "Gestores Externos Vinculados"
└── tests de cada pantalla

.claude/skills/esquema-bd/SKILL.md
```

**Structure Decision**: monorepo existente, con los subagentes `backend-laravel` y luego `frontend-web` contra [contracts/api.md](./contracts/api.md). Al final, `qa-test-runner` (en serie) y `especialista-seguridad`.

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|---|---|---|
| Tabla nueva en vez de reutilizar `waste_treatment_approvals` | Solicitud sin tratamiento, reenvío en cadena y declinación | Hacer anulable `branch_treatment_id` rompe dos invariantes y obliga a proteger unos 15 puntos de backend y 3 pantallas (R1) |
