# Implementation Plan: Diseño de áreas de almacenamiento por sede

**Branch**: `main` | **Date**: 2026-11-28 | **Spec**: [spec.md](spec.md)

## Summary

El Administrador del gestor o subgestor (y el staff de EcoLink) diseña las áreas de almacenamiento de cada sede en un lienzo a pantalla completa: pisos, áreas rectangulares divisibles con líneas arrastrables y cotas, formas libres y elipses; cada espacio con medidas, alto, capacidad en kg o L y umbrales de alerta. El inventario es la spec 027.

**Diseño técnico** (research R1–R6): `storage_floors` y `storage_areas` (geometría y árbol de cortes en jsonb, versión) + espacios como filas `branch_locations` con `location_type = STORAGE` (canon D-TRT; los muelles quedan `DOCK`); guardado del área como documento con validación geométrica en el servidor y bloqueo de cambios sobre espacios con stock (interfaz lista para la 027); lienzo SVG en React sin dependencias, portado del prototipo aprobado.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito
**Primary Dependencies**: ninguna nueva (SVG nativo).
**Storage**: PostgreSQL 17 — 2 tablas nuevas, columnas nuevas en `branch_locations`.
**Testing**: Pest, Vitest (geometría pura con tests unitarios; componentes con Testing Library; arrastre con eventos de puntero).
**Constraints**: medidas enteras en m; el servidor es la fuente de verdad de la geometría; muelles sin cambios de comportamiento.
**Scale/Scope**: decenas de espacios por piso.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ✅ `esquema-bd` (`branch_locations` con canvas, D-TRT; `waste_storage_placements` para la 027). Desvío: pisos y áreas como tablas nuevas; `branch_locations` real era mínima (solo muelles). Se registra al cerrar. |
| II. Trazabilidad | ✅ D-TRT, CU-075–077 (provisionales); tests `spec 026 FR-xxx`. |
| III. No reinterpretación | ✅ 10 aclaraciones; desvío de react-konva (CLAUDE.md "recomendado") decidido por el usuario. |
| IV. TDD | ✅ |
| V. Seguridad | ✅ Revisión: aislamiento por organización, validación de geometría y jsonb, staff. |

## Project Structure

```text
backend/
├── database/migrations/2026_11_30_00000{1..3}_*.php
├── app/Models/{StorageFloor,StorageArea}.php (+ BranchLocation: tipo y espacio)
├── app/Services/Storage/{StorageLayoutService,StorageGeometry,StorageSpaceUsage}.php
├── app/Policies/{StorageFloorPolicy,StorageAreaPolicy}.php
├── app/Http/Controllers/Api/Admin/{StorageLayoutController,StorageFloorController,StorageAreaController}.php (+ Requests, Resources)
├── app/Http/Controllers/Api/Admin/BranchLocationController.php   # filtrar DOCK
└── tests/Feature/Storage/*.php, tests/Unit/Storage/StorageGeometryTest.php

frontend/
├── packages/app/features/admin/{storageLayoutApi,storageLayoutTypes}.ts (+ test)
├── apps/next/app/(dashboard)/admin/branches/[id]/storage/page.tsx
├── apps/next/features/admin/storage/{StorageDesignerScreen,StorageCanvas,RectAreaShape,PolygonAreaShape,EllipseAreaShape,FloorsPanel,SpacePropertiesPanel,NewAreaDialog,storageGeometry}.ts(x) (+ tests)
└── apps/next/features/admin/branches/BranchDetailScreen.tsx   # botón "Áreas de almacenamiento"
```

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| SVG en vez de react-konva | Decisión del usuario tras el prototipo; testeable y con drag nativo | react-konva (canvas no inspeccionable en tests) |
| Árbol de cortes en jsonb | El diseño se edita y valida como documento | Tabla de divisiones (consultas recursivas sin necesidad) |
