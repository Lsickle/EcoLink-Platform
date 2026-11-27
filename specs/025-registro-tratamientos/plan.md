# Implementation Plan: Registro de tratamientos del gestor

**Branch**: `main` | **Date**: 2026-11-27 | **Spec**: [spec.md](spec.md)

## Summary

El gestor registra tratamientos sobre los residuos distribuidos (líneas de distribución de pesos confirmadas), por partes y con saldo, con subproductos, evidencias y cierre de saldo justificado; el certificado exige tratamiento para emitir y toma de ahí fechas y método.

**Diseño técnico** (research R1–R6): tablas `waste_treatment_executions`, `_inputs`, `_outputs`, `_execution_files`, `_balance_closures` + `treatments.requires_evidence`; flujo de sistema `TREATMENT_EXECUTION` (4 estados); saldo con bloqueo de líneas; integración con `CertificateService::issue`/`CertificateReadiness` y con la anulación de la distribución; permisos `treatments.executions.*`.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito
**Primary Dependencies**: motor de workflow, `DocumentSequence`, `StoredFileWriter`, servicios de certificados (spec 021) y distribución (spec 020). Sin dependencias nuevas.
**Storage**: PostgreSQL 17 (5 tablas + 1 columna); evidencias en el disco de archivos existente.
**Testing**: Pest, Vitest.
**Constraints**: nunca tratar más de lo distribuido (concurrencia); finalizado inmutable; certificados emitidos no cambian.
**Scale/Scope**: decenas de tratamientos diarios por gestor.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ✅ `esquema-bd` (`waste_treatment_executions`, `_inputs`, `treatment_execution_statuses`); se ajusta la entrada a `weight_distribution_lines` y los estados al motor (desvíos en la spec). |
| II. Trazabilidad | ✅ CU-039/040, RN-TRT-015–039, RN-067, RN-128, RN-199. |
| III. No reinterpretación | ✅ 9 aclaraciones; desvíos en la tabla de la spec. |
| IV. TDD | ✅ |
| V. Seguridad | ✅ Revisión: aislamiento por gestor, evidencias, lo que ve el generador, concurrencia de saldos. |

## Project Structure

```text
backend/
├── database/migrations/2026_11_29_00000{1..4}_*.php
├── database/seeders/{TreatmentExecutionWorkflowSeeder,PermissionSeeder,RolePermissionSeeder}.php
├── app/Models/{WasteTreatmentExecution,WasteTreatmentExecutionInput,WasteTreatmentOutput,WasteTreatmentBalanceClosure}.php
├── app/Services/Treatments/{TreatmentPendingQuery,TreatmentExecutionService,TreatmentBalance,TreatmentWorkflowService}.php
├── app/Policies/WasteTreatmentExecutionPolicy.php
├── app/Http/Controllers/Api/Admin/TreatmentExecutionController.php (+ Requests, Resources)
├── app/Services/Certificates/{CertificateReadiness,CertificateService,CertificateDraftBuilder}.php   # exigir tratamiento, fechas y método
├── app/Services/WeightDistribution/*                                                              # bloquear anulación
└── tests/Feature/TreatmentExecutions/*.php

frontend/
├── packages/app/features/admin/{treatmentExecutionsApi,treatmentExecutionsTypes}.ts
├── apps/next/app/(dashboard)/admin/treatments/{pending,executions,executions/[uuid]}/page.tsx
├── apps/next/features/admin/treatments/{TreatmentPendingScreen,TreatmentExecutionsListScreen,TreatmentExecutionScreen,OutputsEditor,EvidenceList,CloseBalanceDialog}.tsx
├── apps/next/features/admin/certificates/*          # fechas/método de solo lectura, error TREATMENT_PENDING
├── apps/next/features/... solicitud del generador   # estado de tratamiento por residuo
└── apps/next/config/sidebar-nav.tsx                 # grupo Tratamientos
```

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| Entrada por `weight_distribution_lines` | Es la única unidad con kg por residuo en el flujo construido | `manifest_unload_items` (no se llena) |
| `entity_type TREATMENT_EXECUTION` | `TREATMENT` ya es la aprobación RESPEL | Reusar `TREATMENT` (choque) |
