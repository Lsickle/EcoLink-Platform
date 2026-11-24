# Implementation Plan: Distribución de pesos de descargue

**Branch**: `main` (sin rama propia) | **Date**: 2026-11-23 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/020-distribucion-pesos/spec.md`

## Summary

Cada descargue cerrado cuyos grupos tienen base reparte esa base entre las líneas de sus grupos (generador + sede + residuo) en una **matriz por descargue**. La base es la cantidad acordada (spec 019) o el peso de báscula (spec 015).
- **Con Subgestor**: la reparte el Subgestor en pantalla o con una plantilla .xlsx. Guarda borradores y confirma cuando cada grupo cuadra al gramo.
- **Sin Subgestor**: el sistema reparte en proporción al peso cargado y confirma solo.

**Diseño técnico**:
- **Tablas**: cinco nuevas.
  - `weight_distribution_statuses`: catálogo del motor de workflow (D-WF-06), con Borrador y Confirmada.
  - `weight_distributions`: una por descargue.
  - `weight_distribution_groups`: la base de cada grupo, congelada.
  - `weight_distribution_lines`: una por línea del grupo; es la base certificable.
  - `weight_distribution_imports`: el registro de las plantillas cargadas.

  Llevan triggers de inmutabilidad.
- **Estado**: lo gobierna el motor de workflow, con la transición DRAFT → CONFIRMED (`WeightDistributionWorkflowSeeder`, flujo único del sistema).
- **Disponibilidad**: un evaluador idempotente (`WeightDistributionReadiness`) corre en un job en cola (`PrepareWeightDistribution`) que se despacha después del cierre de la recepción (spec 015) y del acuerdo de la conciliación (spec 019). Un fallo no revierte el cierre ni el acuerdo (Clarification 20). Se reintenta con "Solicitar distribución" (endpoint) o con el comando de backfill.
- **Plantilla**: con PhpSpreadsheet. La lectura usa `SafeXlsxReader`, extendido para tomar el valor ya calculado de una fórmula sin evaluarla.
- **Aviso**: un evento de dominio `WeightDistributionPending`. Su listener envía un correo por `OrganizationNotifier` a quien tiene `weight_distributions.manage`. Así el futuro sistema de notificaciones solo agrega otro listener.
- **Frontend**: bandeja con pestañas, matriz editable, descarga y carga de la plantilla, y badges en las pantallas de la 015 y la 019.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19, Next.js 16 + Solito (web)

**Primary Dependencies**:
- Sanctum, `SecurityEventLogger`, `OrganizationNotifier`, motor de workflow (D-WF-01/06);
- PhpSpreadsheet ^5.10 con `SafeXlsxReader` y `TemplateHeaderWriter`;
- `ConciliationPolicy::partiesClause`, `CodedConflict` y `CodedUnprocessable`.

**Storage**: PostgreSQL 17, con cinco tablas nuevas y triggers. La plantilla cargada no se guarda: solo su hash y el resultado.

**Testing**: Pest (Feature y Unit) y Vitest + Testing Library

**Target Platform**: API REST `/api/admin` y web `apps/next`. Móvil fuera de alcance.

**Project Type**: monorepo web

**Performance Goals**:
- matriz de hasta 200 filas × 60 columnas sin N+1, con una consulta por bloque;
- validación de una plantilla de 200 filas en < 30 s (SC-003), en la práctica < 3 s, de forma síncrona;
- bandeja paginada (≤ 50).

**Constraints**:
- suma exacta al gramo (enteros en gramos con bcmath);
- 404 idéntico;
- inmutabilidad al confirmar;
- concurrencia optimista por `version`;
- correos después del commit;
- nunca se evalúa una fórmula en el servidor.

**Scale/Scope**: decenas de descargues por Subgestor y mes; matrices de 2–50 filas típicas, hasta 200.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se consultó `esquema-bd` (`conciliation_items`, `unload_reception_*`, `workflows`). El desvío de `conciliation_items` está declarado (research R1) y se registra en `esquema-bd` al cerrar. |
| II. Trazabilidad | ✅ CU-073.8, RN-CNC-*, RN-127 y RN-RCP-067 en la spec. Los tests llevan `spec 020 FR-xxx`. |
| III. No reinterpretación silenciosa | ✅ Las 18 aclaraciones son del usuario o están señaladas (Clarifications 12–18). El modo Subgestor exige el rol de negocio SUBGESTOR activo (Clarification 19, research R3). |
| IV. TDD | ✅ Las tareas van test primero. |
| V. Revisión de seguridad | ✅ Obligatoria: aislamiento multi-tenant, policy por modo, plantilla subida (zip bomb, fórmulas, tamaño). |

**Re-check post-diseño**: sin violaciones.

## Project Structure

### Documentation (this feature)

```text
specs/020-distribucion-pesos/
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
├── database/migrations/2026_11_23_00000{1..5}_create_weight_distribution_*.php
├── database/seeders/{WeightDistributionStatus,WeightDistributionWorkflow}Seeder.php (+ DatabaseSeeder, PermissionSeeder, RolePermissionSeeder)
├── database/factories/WeightDistribution*Factory.php
├── app/Models/{WeightDistribution,WeightDistributionGroup,WeightDistributionLine,WeightDistributionImport,WeightDistributionStatus}.php   # + Workflow::ENTITY_TYPES
├── app/Policies/WeightDistributionPolicy.php
├── app/Services/WeightDistribution/
│   ├── WeightDistributionReadiness.php     # ¿tiene base? crea la distribución y la confirma si es automática
│   ├── WeightDistributionMatrix.php        # filas, columnas, celdas y bases; huella de estructura
│   ├── LargestRemainder.php                # reparto en gramos, extraído de UnloadReceptionService::splitDeclared
│   ├── WeightDistributionService.php       # guardar borrador, confirmar
│   ├── WeightDistributionWorkflowService.php
│   ├── WeightDistributionTemplate.php      # .xlsx de descarga
│   ├── WeightDistributionImporter.php      # lectura y validación por celda
│   └── WeightDistributionInboxQuery.php
├── app/Events/WeightDistributionPending.php + app/Listeners/NotifyWeightDistributionPending.php
├── app/Notifications/WeightDistributionPendingNotification.php
├── app/Jobs/PrepareWeightDistribution.php
├── app/Console/Commands/BackfillWeightDistributions.php
├── app/Http/Controllers/Api/Admin/WeightDistributionController.php
├── app/Http/Requests/Admin/{SaveWeightDistributionRequest,ImportWeightDistributionRequest}.php
├── app/Http/Resources/{WeightDistribution,WeightDistributionRow}Resource.php
├── app/Services/UnloadReceptionService.php        # completeStop → Readiness
├── app/Services/ConciliationService.php           # accept / registerSingleParty → Readiness
├── app/Services/Spreadsheets/SafeXlsxReader.php   # opción de valor calculado de las fórmulas
├── app/Http/Resources/{UnloadReceptionResource,ConciliationResource}.php  # estado de la distribución
├── routes/api.php
└── tests/Feature/WeightDistribution/*.php, tests/Support/WeightDistributionScenario.php

frontend/
├── packages/app/features/admin/{weightDistributionApi,weightDistributionTypes}.ts (+ test)
├── packages/app/features/admin/types.ts                         # entity_type WEIGHT_DISTRIBUTION
├── apps/next/app/(dashboard)/admin/weight-distributions/{page.tsx,[uuid]/page.tsx}
├── apps/next/features/admin/weight-distributions/{WeightDistributionsInboxScreen,WeightDistributionScreen,DistributionMatrix,TemplateImportPanel}.tsx (+ tests)
├── apps/next/features/admin/unload-receptions/*  + conciliations/ConciliationDetailScreen.tsx   # badge
└── apps/next/config/sidebar-nav.tsx                                # "Distribución de pesos" en Certificados
```

**Structure Decision**: la estructura existente del monorepo. El backend sigue el patrón de la spec 019 (servicio, policy, motor de workflow, resource) y la plantilla el de las specs 001/018.

## Fases

1. **Base**:
   - migraciones y triggers;
   - catálogo, workflow y servicio del motor;
   - modelos y factories;
   - permisos;
   - `LargestRemainder`, extraído con los tests de la 015 en verde;
   - `WeightDistributionMatrix`;
   - escenario de test.
2. **US1 (MVP)**:
   - Readiness (modo Subgestor);
   - guardar borrador y confirmar;
   - policy y 404;
   - endpoints;
   - pantalla de la matriz.
3. **US3**:
   - distribución automática;
   - enganches en la 015 y la 019;
   - backfill.
4. **US2**:
   - plantilla de descarga;
   - importador;
   - registro de cargas;
   - panel de carga.
5. **US4**:
   - bandeja;
   - evento, listener y correo;
   - badges en la 015 y la 019;
   - menú.
6. **Cierre**:
   - revisión de seguridad;
   - `/code-review`;
   - prueba en navegador;
   - `esquema-bd` (y su copia en OneDrive, con permiso);
   - Notion "Catálogos y Estados", con permiso;
   - memoria;
   - commit cuando el usuario lo pida.

## Complexity Tracking

| Desvío | Por qué | Alternativa más simple descartada |
|---|---|---|
| Tablas nuevas en vez de `conciliation_items` | Los grupos dentro de tolerancia no tienen conciliación (R1) | `conciliation_items` con `conciliation_id` nulo: rompe su significado |
| Motor de workflow para dos estados | Decisión del usuario del 2026-11-23 (D-WF-06): uniforme con la 019 | Columna con CHECK: descartada por el usuario |
| `weight_distribution_groups` con la base congelada | Trazabilidad: la base usada queda junto a la distribución confirmada | Recalcularla desde la conciliación y el grupo: si alguien corrige datos de origen, se pierde con qué base se confirmó |
| Opción de "valor calculado" en `SafeXlsxReader` | Decisión del usuario: aceptar fórmulas sin evaluarlas | Rechazar fórmulas: el usuario eligió aceptarlas |
