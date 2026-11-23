# Implementation Plan: Conciliación de pesos de descargue

**Branch**: `main` (sin rama propia) | **Date**: 2026-11-21 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/019-conciliacion-pesos/spec.md`

## Summary

Cada grupo tratamiento + gestor que la spec 015 marcó fuera de tolerancia, en un descargue cerrado, se puede conciliar entre la organización transportadora y la receptora. El mecanismo son propuestas alternadas: aceptar, o rechazar con contrapropuesta. Con un gestor externo, o cuando transportadora y receptora son la misma organización, concilia una sola parte, con evidencia.

**Diseño técnico**:
- **Tablas**: tres nuevas.
  - `conciliation_statuses`: catálogo del motor de workflow (D-WF-06), con Abierta y Acordada.
  - `conciliations`: adaptada del esquema, una por grupo.
  - `conciliation_proposals`.
  
  Llevan triggers de inmutabilidad.
- **Estado**: lo gobierna el motor de workflow con la transición OPEN → AGREED (`ConciliationWorkflowSeeder`).
- **Backend**: servicio con bloqueo de filas; policy por partes y turno; 404 idéntico; permisos `conciliations.read` y `conciliations.manage`.
- **Evidencias**: en `files`, subidas en la misma petición de la propuesta.
- **Avisos**: correos en cola y una tarjeta nueva en el Inicio.
- **Spec 015**: badges de conciliación en las pantallas.
- **Frontend**: bandeja con pestañas y detalle con historial.

MDE, recepción y báscula no se tocan. `UnloadReceptionGroup::conciliatedWeightKg()` es el punto de entrada para la distribución.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19, Next.js 16 + Solito (web)

**Primary Dependencies**: Sanctum, `SecurityEventLogger`, `DocumentSequence`, `OrganizationNotifier`, subsistema `files`, HomeSummary (spec 017), `parseDecimalInput` (spec 015)

**Storage**: PostgreSQL 17, con dos tablas nuevas y triggers. Archivos en el disco por defecto (S3 en producción).

**Testing**: Pest (Feature) y Vitest + Testing Library

**Target Platform**: API REST `/api/v1/admin` y web `apps/next`. Móvil fuera de alcance.

**Project Type**: monorepo web (backend Laravel + frontend Next/Solito)

**Performance Goals**: bandeja paginada (≤ 50) con una consulta por pestaña, sin N+1; responder en < 2 minutos de interacción (SC-002).

**Constraints**:
- 404 idéntico entre tenants.
- Inmutabilidad de lo acordado y del MDE.
- Concurrencia: gana la primera acción (FR-019).
- Correos después del commit.

**Scale/Scope**: decenas de grupos fuera de tolerancia por organización y mes; ≤ 10 propuestas por conciliación en la práctica.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se consultó `esquema-bd` (conciliations, conciliation_items, unload_reception_*). Los desvíos están declarados en research R1 y se registran en `esquema-bd` al cerrar. |
| II. Trazabilidad | ✅ CU-073.x, RN-CNC-*, RTX-004 y RN-127 en la spec. Los tests llevan `spec 019 FR-xxx` en el nombre. |
| III. No reinterpretación silenciosa | ✅ Se cumple D-WF-06: el estado va por el motor de workflow, decisión del usuario del 2026-11-22. Se cargan solo Abierta y Acordada (también decisión del usuario, R2). Los demás desvíos de CU-073 están aprobados (tabla de trazabilidad de la spec). |
| IV. TDD | ✅ Las tareas van test primero (Pest y Vitest). |
| V. Revisión de seguridad | ✅ Obligatoria antes de cerrar: aislamiento multi-tenant, policy de turno, evidencias. Tarea dedicada con `especialista-seguridad`. |

**Re-check post-diseño**: sin violaciones. R2 cerrado el 2026-11-22.

## Project Structure

### Documentation (this feature)

```text
specs/019-conciliacion-pesos/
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
├── database/migrations/2026_11_22_000001_create_conciliation_statuses_table.php
├── database/migrations/2026_11_22_000002_create_conciliations_table.php
├── database/migrations/2026_11_22_000003_create_conciliation_proposals_table.php
├── database/seeders/{ConciliationStatus,ConciliationWorkflow}Seeder.php + DatabaseSeeder     # D-WF-06
├── database/factories/{Conciliation,ConciliationProposal}Factory.php
├── database/seeders/{PermissionSeeder,RolePermissionSeeder}.php        # conciliations.read/manage
├── app/Models/{Conciliation,ConciliationProposal,ConciliationStatus}.php                  # + UnloadReceptionGroup, File, DocumentSequence
├── app/Policies/{Conciliation,ConciliationProposal}Policy.php
├── app/Services/ConciliationService.php                                 # abrir, aceptar, contraproponer, una sola parte
├── app/Services/ConciliationWorkflowService.php                         # OPEN → AGREED por el motor (patrón ManifestUnloadWorkflowService)
├── app/Services/ConciliationInboxQuery.php                              # pestañas + "por conciliar"
├── app/Services/StoredFileWriter.php                                    # extraído de FileController::store
├── app/Http/Controllers/Api/Admin/ConciliationController.php
├── app/Http/Resources/{Conciliation,ConciliationRow,ConciliationGroup}Resource.php
├── app/Notifications/{ConciliationAwaitingResponse,ConciliationAgreed}Notification.php
├── app/Services/HomeSummary/Cards/ConciliationsPendingCard.php          # + UnloadsToResolveCard
├── app/Http/Resources/UnloadReceptionResource.php                       # badge por grupo
├── routes/api.php
└── tests/Feature/Conciliation/*.php, tests/Support/ConciliationScenario.php

frontend/
├── packages/app/features/admin/{conciliationApi,conciliationTypes}.ts (+ test)
├── apps/next/app/(dashboard)/admin/conciliations/{page.tsx,[uuid]/page.tsx,groups/[groupId]/page.tsx}
├── apps/next/features/admin/conciliations/{ConciliationsInboxScreen,ConciliationDetailScreen,ConciliationGroupScreen,ConciliationProposalForm}.tsx (+ tests)
├── apps/next/features/admin/unload-receptions/ConciliationBadge.tsx              # existente (spec 015): badge con estado y enlace
├── apps/next/features/admin/unload-receptions/UnloadReceptionDetailScreen.tsx   # badge
├── apps/next/features/admin/manifest-unloads/RouteManifestUnloadDetail.tsx      # badge
├── apps/next/features/admin/collection-routes/UnloadReceptionPanel.tsx          # badge
└── apps/next/config/sidebar-nav.tsx                                             # "Conciliación de pesos" en Certificados
```

**Structure Decision**: la estructura existente del monorepo. El backend sigue el patrón de la spec 015 (servicio + policy + resource) y el frontend el de `unload-receptions/`.

## Fases

1. **Base**:
   - migraciones con triggers;
   - catálogo `conciliation_statuses` y `ConciliationWorkflowSeeder`, con `ConciliationWorkflowService`;
   - modelos y factories;
   - permisos;
   - `DocumentSequence::CONCILIATION`;
   - `StoredFileWriter` (refactor con los tests actuales de `FileController` en verde);
   - escenario de test.
2. **US1 + US2 (MVP)**:
   - servicio: abrir, aceptar y contraproponer;
   - policy y 404;
   - endpoints §1–§6;
   - correos;
   - Inicio;
   - bandeja, detalle y formulario web.
3. **US3**: la conciliación de una sola parte (EXTERNAL y misma organización) con evidencia obligatoria.
4. **US4 y la integración con la 015**:
   - línea de tiempo;
   - descarga de evidencias;
   - badges en la recepción y el recorrido.
5. **Cierre**:
   - revisión de seguridad;
   - `/code-review`;
   - prueba en navegador (quickstart);
   - `esquema-bd` actualizado (y su copia en OneDrive, con permiso);
   - Notion "Catálogos y Estados", con permiso;
   - memoria;
   - commit cuando el usuario lo pida.

## Complexity Tracking

| Desvío | Por qué | Alternativa más simple descartada |
|---|---|---|
| Tabla `conciliation_proposals`, que no está en el DDL | Propuestas alternadas con historial (Clarification 2) | JSON en `conciliations`: pierde restricciones y auditoría por fila |
| Motor de workflow para un solo paso | D-WF-06, decisión del usuario del 2026-11-22: así los estados futuros entran por configuración | Columna con CHECK: descartada por el usuario |
| Extraer `StoredFileWriter` | La evidencia debe guardarse en la misma transacción que la propuesta (R7) | Usar `POST /files` en dos pasos: deja la conciliación de una sola parte sin evidencia en la ventana intermedia |
