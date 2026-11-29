# Implementation Plan: Residuo agrupado, resumen de cantidades por etapa y certificación desde lo tratado

**Branch**: `main` | **Date**: 2026-11-28 | **Spec**: [spec.md](spec.md)

## Summary

El gestor maneja cada grupo cerrado de un descargue como **Agrupado** (un solo residuo) o **Por residuo**; trata por partes sin esperar la distribución; cada certificado se emite cuando lo tratado (más lo cerrado) y aún no comprometido de sus lotes alcanza lo distribuido, comprometiendo kilos en orden cronológico; cada residuo de solicitud lleva un resumen de cantidades por etapa con historial.

**Diseño** (research R1–R8): tablas nuevas `reception_group_handlings` (modo y punto de bloqueo del grupo), `received_lots` (unidad que se trata, certifica y —027— almacena), `certificate_lot_commitments` y `waste_quantity_events`; columnas de etapa en `waste_service_request_items`; inputs y cierres de tratamiento pasan de líneas de distribución a lotes (migración determinista); un único `WasteQuantityLedger` actualiza el resumen dentro de la transacción de cada proceso.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito
**Primary Dependencies**: ninguna nueva.
**Storage**: PostgreSQL 17 — 4 tablas nuevas, columnas nuevas, triggers reescritos (data-model.md).
**Testing**: Pest (servicios, triggers, concurrencia con transacciones), Vitest.
**Constraints**: emisión y tratamiento atómicos con orden de bloqueo único; triggers de inmutabilidad de las specs 015/020/021 intactos; certificados emitidos no cambian.
**Scale/Scope**: grupos con hasta cientos de residuos (hospitalarios); asignación cronológica en una consulta por lote.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ✅ `esquema-bd` revisado; desvío documentado: `received_lots` y compromisos no existen en el canon (el canon tenía `waste_storage_placements` por residuo); se registra en el punto 33 al cerrar. |
| II. Trazabilidad | ✅ Clarifications 1–14, FR-001–FR-025, specs 015/019/020/021/025 citadas en "Cambios a lo especificado antes"; tests `spec 028 FR-xxx`. |
| III. No reinterpretación | ✅ Todas las reglas nuevas confirmadas por el usuario el 2026-11-28; supuestos técnicos confirmados (Clarifications 15–18). |
| IV. TDD | ✅ |
| V. Seguridad | ✅ Revisión antes de cerrar: alcance por organización de lotes e historial, corrección manual (quién), concurrencia de emisión, no exposición entre generadores del agrupado. |

## Project Structure

```text
backend/
├── database/migrations/2026_12_01_00000{1..7}_*.php     # tablas, columnas, triggers, migración de datos
├── app/Models/{ReceptionGroupHandling,ReceivedLot,CertificateLotCommitment,WasteQuantityEvent}.php
├── app/Services/ReceivedLots/{ReceivedLotFactory,ReceptionGroupHandlingService,GroupCap}.php
├── app/Services/Treatments/{TreatmentBalance,TreatmentPendingQuery,TreatmentExecutionService,ServiceRequestTreatmentStatus}.php   # a lotes
├── app/Services/Certificates/{CertificateLotAvailability,CertificateTreatmentSummary,CertificateService,CertificateInboxQuery}.php
├── app/Services/Quantities/{WasteQuantityLedger,WasteQuantityCorrection}.php + Console quantities:backfill + WasteQuantityBackfillSeeder
├── app/Services/{UnloadReceptionService,CollectionRouteExecution,ConciliationService}.php, WeightDistribution/*   # llamadas al ledger y a la fábrica de lotes
├── app/Http/Controllers/Api/Admin/{ReceptionGroupHandlingController,WasteQuantityController}.php (+ cambios en TreatmentExecutionController, CertificateController, ServiceRequestController, UnloadReceptionController)
└── tests/Feature/{ReceivedLots,Quantities}/*, ajustes en Treatments/*, Certificates/*, WeightDistribution/*

frontend/
├── packages/app/features/admin/{treatmentExecutions*,certificate*,unloadReception*,types}.ts, wasteQuantities{Api,Types}.ts
└── apps/next/features/admin/{treatments,certificates,unload-receptions,service-requests}/*
```

## Fases de implementación

1. **Esquema y migración de datos** (lotes, handlings, remapeo de inputs/cierres, compromisos de certificados emitidos) con tests de migración.
2. **Lotes y modo**: creación al cerrar, cambio de modo, tope del grupo.
3. **Tratamientos a lotes**: pendientes, saldo, mezcla, bloqueo, cierres; fin de `TREATMENT_EXISTS`.
4. **Certificación desde lo tratado**: disponibilidad, asignación cronológica, emisión atómica, revocación, bandeja "listos".
5. **Resumen de cantidades**: ledger en cada proceso, corrección manual, historial, backfill.
6. **Web**: recepción (modo), pendientes y detalle por lote, borrador y bandeja, resumen e historial en la solicitud.
7. Cierre: suites, revisión de seguridad, `/code-review`, navegador, `esquema-bd` punto 33, memoria.

## Supuestos técnicos confirmados por el usuario (2026-11-28, Clarifications 15–18)

- La conciliada se ve solo a nivel de grupo; en cada residuo queda igual a su descargada.
- Un lote admite varios cierres de saldo.
- En Por residuo, cerrar saldo exige la distribución confirmada.
- "Inicial" = peso estimado declarado en la solicitud (kg).

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| Entidad `received_lots` fuera del canon | El modo se elige tras el cierre y los grupos están congelados; da una unidad común para tratar, certificar y almacenar | Columna en grupos (rompe inmutabilidad de la 015); líneas de distribución (no existen antes de distribuir y cambian al anular) |
| Columnas de resumen redundantes | Pedido explícito del usuario; consulta e historial baratos | Calcular al leer (sin historial) |
