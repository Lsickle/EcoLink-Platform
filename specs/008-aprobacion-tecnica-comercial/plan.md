# Implementation Plan: Aprobación técnica del Subgestor y estados técnico y comercial independientes

**Branch**: `008-aprobacion-tecnica-comercial` | **Date**: 2026-11-06 (reescrito el mismo día) | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `/specs/008-aprobacion-tecnica-comercial/spec.md`

## Summary

Lo técnico es lo único que decide el estado del residuo, y lo comercial sigue siendo independiente.

**Estado del residuo**:
- en una evaluación **directa**, la aprobación técnica del Gestor deja el residuo **Aprobado**;
- se elimina "Aprobar Residuo";
- **con Subgestor**, la técnica del Gestor deja el residuo **Clasificado** y habilita la del Subgestor, que lo deja **Aprobado** ([research R2](./research.md)).

**Lo que hay que construir**:
- **Columnas nuevas**: la técnica y la comercial del Subgestor se guardan como columnas `intermediary_*` en la misma evaluación (R1).
- **Políticas por dueño**: cada acción y cada grupo de términos tiene su política (R4). Lo técnico usa el permiso de evaluar y lo comercial el de aprobar.
- **Viabilidad, bandeja y solicitudes**: exigen todas las aprobaciones técnicas (R3, R9).
- **Lo que ve el Generador**: un solo estado técnico y la comercial de su contraparte, sin datos del Gestor (R6).
- **Los dos estados en el residuo**: técnico y comercial se ven por separado en el residuo y en Evaluaciones (R7).
- **Correo** al Subgestor cuando le toca aprobar (R8).
- **Datos existentes**: se completan con un backfill (R5).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19 / Next.js 16 + Solito

**Primary Dependencies**: `WasteEvaluationStatusService`, `CommercialCounterpartyService` (spec 006), motor de workflow `TREATMENT`, `OrganizationNotifier`, `EscapesMarkdown`

**Storage**: PostgreSQL 17. Una migración con 11 columnas, 2 CHECK y backfill ([data-model.md](./data-model.md)).

**Testing**: Pest filtrado, Vitest, `tsc --noEmit`. Las suites completas se corren al cerrar, una después de la otra.

**Target Platform**: web

**Project Type**: monorepo web

**Performance Goals**: viabilidad y `evaluation_summary` se calculan con una consulta y sin N+1 en los listados.

**Constraints**:
- el Generador nunca recibe datos del Gestor de una cadena;
- APR y SUS quedan congelados;
- BR no admite acciones;
- lo comercial no toca el residuo.

**Scale/Scope**:
- backend: 1 migración, 7 rutas nuevas, 1 ruta eliminada, 8 acciones con autorización nueva, `update()` por grupo, regla del residuo, viabilidad, máscara, resumen en residuos, solicitud de servicio y 1 correo;
- frontend: detalle y listado de evaluaciones, detalle y listado de residuos, asistente de solicitud.

## Constitution Check

| Principio | Estado | Cómo se cumple |
|---|---|---|
| I. Esquema | ✅ con tarea | `esquema-bd` se actualiza en la misma tarea que la migración. |
| II. Trazabilidad | ✅ | Los comentarios y tests citan los FR-0XX de la spec 008 y las decisiones del 2026-11-06. Lo comercial sigue sin bloquear, como en la decisión del 2026-08-14. |
| III. No reinterpretación | ✅ | Todas las decisiones del usuario del 2026-11-06 están en la spec. FR-016 y el correo al Subgestor los confirmó ese mismo día. |
| IV. TDD | ✅ | Cada tarea empieza por el test que falla. |
| V. Seguridad | ⚠️ requerida | El Subgestor pasa a escribir sobre evaluaciones del Gestor y cambia la máscara del Generador. `especialista-seguridad` revisa antes de cerrar. |

## Project Structure

### Documentation

```text
specs/008-aprobacion-tecnica-comercial/
├── plan.md, research.md, data-model.md, quickstart.md
├── contracts/api.md
└── tasks.md   # /speckit-tasks
```

### Source Code

```text
backend/
├── database/migrations/2026_11_0x_*_add_intermediary_reviews_to_waste_treatment_approvals.php   # + backfill R5
├── app/Models/WasteTreatmentApproval.php                 # atributos virtuales intermediary_*_status
├── app/Models/Waste.php                                  # viabilidad con el técnico del Subgestor
├── app/Services/WasteEvaluationStatusService.php         # syncAfterTechnicalChange, trabajo activo
├── app/Services/CommercialCounterpartyService.php        # máscara del Generador (R6)
├── app/Policies/WasteTreatmentApprovalPolicy.php         # 4 políticas por dueño
├── app/Http/Controllers/Api/Admin/WasteTreatmentApprovalController.php  # sin approveFinal, rutas del intermediario, update por grupo, can_*
├── app/Http/Controllers/Api/Admin/WasteController.php     # evaluation_summary
├── app/Http/Controllers/Api/Admin/ServiceRequestController.php          # técnicamente completa
├── app/Services/PreapprovedTreatmentInheritanceService.php
├── app/Notifications/WasteIntermediaryTechnicalPendingNotification.php
├── app/Console/Commands/…                                 # FR-016 (confirmado)
├── routes/api.php
└── tests/Feature/Admin/…

frontend/
├── packages/app/features/admin/{api.ts,types.ts}
├── apps/next/features/admin/waste/TreatmentApprovalDetailScreen.tsx (+ test)
├── apps/next/features/admin/waste/TreatmentApprovalsListScreen.tsx (+ test)
├── apps/next/features/admin/waste/WasteDetailScreen.tsx, WastesListScreen.tsx (+ tests)
└── apps/next/features/admin/service-requests/ServiceRequestWizard.tsx (si filtra en el cliente)
```

## Fases

1. **Backend** (agente `backend-laravel`):
   - migración y backfill, y `esquema-bd`;
   - regla del residuo y viabilidad;
   - políticas, rutas y `update()`;
   - máscara del Generador y `evaluation_summary`;
   - solicitud de servicio;
   - correo;
   - comando FR-016.
2. **Frontend** (agente `frontend-web`):
   - detalle de la evaluación: secciones Gestor y Subgestor, botones por `can_*`, aviso de lo que falta, sin "Aprobar Residuo";
   - listados con estado técnico y comercial;
   - detalle y listado del residuo con los dos estados;
   - asistente de solicitud.
3. **Cierre**:
   - revisión de seguridad;
   - suites completas;
   - navegador según [quickstart.md](./quickstart.md);
   - memoria.

## Complexity Tracking

| Decisión | Por qué | Alternativa descartada |
|---|---|---|
| 11 columnas `intermediary_*` en lugar de una tabla aparte | Viabilidad y máscara se resuelven en una fila, sin JOIN, en los scopes que alimentan listados y solicitudes | Tabla 1:1: más normalizada, pero añade un JOIN en cada scope y otro modelo con su propia política (research R1) |
