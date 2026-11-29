# Implementation Plan: Inventario de almacenamiento por sede

**Branch**: `main` | **Date**: 2026-11-28 | **Spec**: [spec.md](spec.md)

## Summary

Inventario de los espacios diseñados en la 026 con los residuos recibidos de la 028: ubicar desde "Por ubicar", trasladar, sacar a tratamiento (mapa o Pendientes), entregar a otro gestor y registrar mermas; mapa con ocupación por colores, búsqueda, historial y aviso en la campana al cruzar umbrales.

**Diseño** (research R1–R8): `storage_placements` (saldo por residuo recibido y espacio) + `storage_movements` (libro de solo inserción); por ubicar calculado por grupo (R2); orden de bloqueo extendido (handling → áreas → ejecución); `StorageSpaceUsage` real; tratamientos con `storage_sources` y regresos automáticos; evento de bandeja con nivel recordado por espacio.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito
**Primary Dependencies**: ninguna nueva (SVG y arrastre con eventos de puntero propios).
**Storage**: PostgreSQL 17 — 2 tablas nuevas, 1 columna, triggers (data-model.md).
**Testing**: Pest (servicios, triggers, concurrencia), Vitest + Testing Library (arrastre con eventos de puntero).
**Constraints**: capacidad nunca excedida ni saldos negativos con concurrencia; no romper el rediseño de la 026 ni los tratamientos/certificados de la 028.
**Scale/Scope**: decenas de espacios por piso, cientos de estancias por sede.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ✅ `esquema-bd` revisado; desvío del canon D-TRT (saldo + libro en vez de fila por estancia) documentado; punto 34 al cerrar. |
| II. Trazabilidad | ✅ Clarifications 1–19, FR-001–FR-023, CU-076/077, CU-071.8; tests `spec 027 FR-xxx`. |
| III. No reinterpretación | ✅ Reglas confirmadas por el usuario (incluida la revisión sobre la 028). |
| IV. TDD | ✅ |
| V. Seguridad | ✅ Revisión antes de cerrar: alcance por organización, concurrencia de capacidad, privacidad entre generadores del agrupado en búsqueda y aviso. |

## Project Structure

```text
backend/
├── database/migrations/2026_12_02_00000{1..3}_*.php
├── app/Models/{StoragePlacement,StorageMovement}.php
├── app/Services/Storage/{StorageInventoryService,StorageInventoryQuery,UnplacedQuantity,PlacementStorageSpaceUsage,StorageAlertLevel}.php
├── app/Services/Treatments/TreatmentExecutionService.php (storage_sources, regresos)
├── app/Http/Controllers/Api/Admin/StorageInventoryController.php (+ Requests)
├── database/seeders/{PermissionSeeder,RolePermissionSeeder,NotificationEventSeeder}.php
└── tests/Feature/StorageInventory/*

frontend/
├── packages/app/features/admin/storageInventory{Api,Types}.ts
└── apps/next/features/admin/storage/inventory/* + app/(dashboard)/admin/branches/[id]/storage-inventory/page.tsx
```

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| Saldo + libro en vez de `waste_storage_placements` del canon | Salidas parciales y traslados sin partir filas; mapa barato; trazabilidad completa | Fila por estancia con retiro (partir filas en cada salida parcial) |
