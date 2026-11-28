# Research: Diseño de áreas de almacenamiento (spec 026)

## R1. Modelo: pisos, áreas y espacios (canon D-TRT)

- **Decision**:
  - `storage_floors` (nueva): `branch_id`, `name`, `sort_order`, `version`.
  - `storage_areas` (nueva): `storage_floor_id`, `name`, `shape` (RECT|POLYGON|ELLIPSE), `x`, `y` (m enteros), `width`, `length` (RECT), `points` jsonb (POLYGON, relativos al área), `radius_x`, `radius_y` (ELLIPSE), `layout` jsonb (árbol de cortes de las RECT: `{space_id}` o `{dir: 'V'|'H', at, a, b}` con posiciones absolutas en m), `version` (control optimista).
  - **Espacio = fila de `branch_locations`** (canon: "reutiliza esta tabla", D-TRT 2026-07-10) con columnas nuevas: `location_type` (DOCK|STORAGE; las filas actuales quedan DOCK), `storage_area_id`, `height_m`, `max_capacity`, `capacity_unit` (KG|L), `warn_pct`, `crit_pct`, y la huella `coordinate_x/y`, `canvas_width/height` (m, para las hojas RECT). Las pantallas y listados de **muelles** filtran `location_type = DOCK`; nada de lo existente cambia.
- **Rationale**: el inventario (spec 027, `waste_storage_placements.branch_location_id`) referencia el espacio; un espacio es estable aunque se mueva una línea.
- **Alternatives**: tabla `storage_spaces` aparte (duplica el concepto de ubicación interna que el canon ya unificó); espacios dentro del jsonb (sin FK para el inventario).

## R2. Guardar el diseño de un área como documento

- **Decision**: `PUT storage-areas/{area}` recibe el área completa (geometría + árbol + propiedades de cada espacio, con `space_id` existentes o `null` para nuevos) y `expected_version`. El servicio valida geometría, sincroniza `branch_locations` (crea, actualiza, borra lógicamente) en una transacción con bloqueo del área, y devuelve el área con los `space_id` definitivos. El lienzo edita en memoria y guarda con "Guardar cambios" (y auto-guardado al soltar una línea, con la misma versión).
- **Rationale**: un solo punto valida que el árbol sea coherente (líneas dentro de su celda, ≥ 1 m, sin cruces) y aplica FR-009 en el servidor.

## R3. Validaciones geométricas (servidor, fuente de verdad)

- Medidas y coordenadas enteras ≥ 1; líneas dentro del rectángulo de su nodo con ≥ 1 m a cada lado; el árbol cubre exactamente el área.
- Polígono: 3–50 vértices enteros, sin lados que se crucen (prueba de intersección de segmentos), superficie > 0.
- Elipse: radios enteros ≥ 1.
- Umbrales: 1 ≤ warn < crit ≤ 100; capacidad > 0; unidad KG|L.
- Capacidad al dividir: reparto proporcional a la superficie (lo calcula la web; el servidor solo valida > 0).

## R4. Bloqueo con residuos (FR-009)

- `StorageSpaceUsage::hasStock(locationIds)` lee `waste_storage_placements` cuando exista (spec 027); en esta spec devuelve siempre falso detrás de esa interfaz, con test de contrato para que la 027 lo conecte. El servicio rechaza 422 `SPACE_HAS_STOCK` si un espacio con stock desaparece, se divide (deja de ser hoja), cambia de unidad, achica sus medidas o baja su capacidad por debajo de lo almacenado.
- **Forma de un espacio con stock (revisión de seguridad 026, R3 y R7(c))**: no cambia de forma. En un rectángulo, la hoja con stock conserva su id y sus medidas (`canvas_width`/`canvas_height`; puede moverse si se mueve el área entera, pero no crecer ni achicarse) y no absorbe un espacio que desaparece; en una elipse, los radios no cambian; en un polígono, los `points` quedan idénticos (solo se traslada el área). Tampoco baja su `height_m`. Sí cambian nombre, umbrales y la capacidad mientras no baje de lo almacenado.
- **Contrato de bloqueo para la spec 027 (revisión de seguridad 026, R2)**: ingreso, traslado y cambio de capacidad toman `lockForUpdate` sobre la fila del área (`storage_areas`) antes de escribir, en la misma transacción; un traslado entre áreas bloquea las dos en orden de id. El rediseño (`updateArea`/`deleteArea`) ya bloquea esa fila antes de consultar `StorageSpaceUsage`, así ingreso y rediseño quedan en serie. El rollback de la migración `2026_11_30_000003` debe negarse si hay estancias (la 027 lo conecta a `waste_storage_placements`).

## R5. Acceso

- Permisos `storage_areas.read` (ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL) y `storage_areas.manage` (ADMINISTRADOR). Policy: organización de la sede = la del actor y con rol de negocio gestor o subgestor; staff de EcoLink con `.read` lee y con `.manage` diseña (Clarification 8). Resto: 404 idéntico.

## R6. Lienzo (web)

- SVG con React, sin dependencias (Clarification 2), portando el prototipo a componentes: `StorageCanvas` (cuadrícula, zoom, cotas), `RectAreaShape` (celdas, líneas arrastrables con pointer capture), `PolygonAreaShape` (vértices, "+" en lados), `EllipseAreaShape`, `FloorsPanel`, `SpacePropertiesPanel`, `NewAreaDialog`. Lógica geométrica pura en `storageGeometry.ts` (layout, dividers, linesIn, límites de arrastre, superficie, cruce de segmentos) con tests unitarios.
