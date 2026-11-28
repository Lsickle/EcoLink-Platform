# Data Model: Diseño de áreas de almacenamiento (spec 026)

Migraciones `2026_11_30_00000{1..3}`.

1. `storage_floors`: id, uuid, branch_id FK RESTRICT, name varchar(100), sort_order int, version int, created_by/updated_by, timestamps, deleted_at. UNIQUE (branch_id, name) entre no borrados.
2. `storage_areas`: id, uuid, storage_floor_id FK RESTRICT, name varchar(150), shape CHECK (RECT, POLYGON, ELLIPSE), x int ≥ 0, y int ≥ 0, width int NULL, length int NULL, radius_x int NULL, radius_y int NULL, points jsonb NULL, layout jsonb NULL, version int, created_by/updated_by, timestamps, deleted_at. CHECK por forma (RECT ⇒ width/length/layout; ELLIPSE ⇒ radios; POLYGON ⇒ points).
3. `branch_locations` (columnas nuevas): location_type varchar(20) NOT NULL DEFAULT 'DOCK' CHECK (DOCK, STORAGE); storage_area_id FK NULL RESTRICT; height_m int NULL; max_capacity numeric(14,3) NULL; capacity_unit varchar(2) NULL CHECK (KG, L); warn_pct smallint NULL; crit_pct smallint NULL; coordinate_x, coordinate_y, canvas_width, canvas_height int NULL. CHECK: STORAGE ⇒ storage_area_id, height_m ≥ 1, max_capacity > 0, capacity_unit, 1 ≤ warn_pct < crit_pct ≤ 100. Índice (storage_area_id) WHERE location_type = 'STORAGE'.

`layout` de una RECT: `{"space_id": 12}` o `{"dir": "V", "at": 8, "a": {...}, "b": {...}}` (posiciones absolutas en m desde la esquina del área).

## Usos existentes de `branch_locations` (T002, 2026-11-28)

Hoy la tabla solo tiene `id, uuid, tenant_organization_id, branch_id, code, name, is_active, timestamps, deleted_at, created_by, updated_by` (migración `2026_07_21_000001`); todas sus filas son muelles y pasan a `location_type = DOCK`. Ninguno de estos usos contradice R1:

| Uso | Cómo queda |
|---|---|
| `BranchLocationController` (`GET/POST/PUT branch-locations`, pestaña "Muelles" del detalle de la sede, `BranchLocationsPanel`) | `index` filtra `location_type = DOCK`; `show`/`update` de una fila STORAGE → 404; `store` crea siempre DOCK. Es el único listado y la única selección de muelles de la web. |
| `plant_reception_schedules.dock_location_id` (`PlantReceptionSchedule::dockLocation()`) | La API ya no lo acepta desde la spec 010; la relación se acota a DOCK. Sin cambio de datos. |
| `manifest_unload_items.storage_location_id` (`ManifestUnloadItem::storageLocation()`, `ManifestUnloadController::inspectItems()`, flujo viejo de la Fase 5) | **No se filtra a DOCK**: por nombre y por `esquema-bd` (`waste_storage_placements`) es la ubicación de **almacenamiento** del residuo, no un muelle. Se deja sin cambios para la spec 027 (ver dudas en el resumen). La web no lo envía. |
| `vehicle_checkins.dock_location_id` | La tabla no existe en el código. |
| Permisos `branch_locations.*` ("muelles") | Sin cambios; los espacios de almacenamiento usan `storage_areas.*`. |

## Precisiones de la implementación (T003, 2026-11-28)

- `storage_floors`: el UNIQUE es `(branch_id, lower(name)) WHERE deleted_at IS NULL` (sin distinguir mayúsculas); CHECK nombre no vacío y `version >= 1`.
- `storage_areas`: CHECKs `storage_areas_{shape,position,version,rect,ellipse,polygon}_check`; la elipse exige `x >= radius_x` y `y >= radius_y` (centro); `layout` objeto jsonb y `points` arreglo jsonb.
- `branch_locations`: `branch_locations_dock_check` (un DOCK no lleva ninguna columna de espacio), `branch_locations_storage_check`, `branch_locations_capacity_unit_check`, `branch_locations_footprint_check`. La huella (`coordinate_x/y`, `canvas_width/height`) es **relativa a la esquina del área** y NULL en elipses y polígonos. Los espacios llevan `code = ESP-XXXXXXXX` (aleatorio; la columna es NOT NULL y única por sede), `tenant_organization_id` = organización de la sede y `branch_id` de su piso. El rollback de la 000003 borra las filas STORAGE.
