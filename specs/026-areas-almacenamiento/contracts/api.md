# API Contract: Diseño de áreas (spec 026)

Prefijo `/api/admin`, Sanctum. 404 idéntico fuera del alcance (R5).

1. `GET branches/{branch}/storage-layout` → `{data: {branch {id,name}, floors: [{id, name, sort_order, version, areas: [area]}], permissions {manage}}}`; `area` = `{id, name, shape, x, y, width, length, radius_x, radius_y, points, layout, version, spaces: [{id, name, height_m, max_capacity, capacity_unit, warn_pct, crit_pct, area_m2, volume_m3, has_stock}]}`.
2. `POST branches/{branch}/storage-floors` `{name}` → 201 piso. `PUT storage-floors/{floor}` `{name, sort_order, expected_version}`. `DELETE storage-floors/{floor}` → 422 `FLOOR_HAS_AREAS`.
3. `POST storage-floors/{floor}/areas` `{name, shape, x, y, width, length | radius_x, radius_y | points, height_m, max_capacity, capacity_unit, warn_pct, crit_pct}` → 201 área con su único espacio.
4. `PUT storage-areas/{area}` `{expected_version, name, x, y, width, length, radius_x, radius_y, points, layout, spaces: [{id|null, key, name, height_m, max_capacity, capacity_unit, warn_pct, crit_pct}]}` (en `layout`, las hojas nuevas usan `{"key": "tmp-1"}`) → 200 área; 409 `AREA_CHANGED` (+ `current_version`); 422 `INVALID_GEOMETRY` (con `errors.*`), `SPACE_HAS_STOCK` (con `space_ids`), `INVALID_THRESHOLDS`.
5. `DELETE storage-areas/{area}` → 422 `SPACE_HAS_STOCK`.

## Detalles de la implementación (backend, 2026-11-28)

Cambios y precisiones respecto de §1–§5; los acuerdos con la web van marcados con **(A)**.

- **Geometría** (metros enteros, JSON numéricos enteros). Desde el /code-review (hallazgo 1), `x`, `y`, `length`, `width`, `radius_x`, `radius_y`, `height_m`, `warn_pct` y `crit_pct` son `integer:strict`: `"20"`, `"70"` o `20.5` → 422 del campo **sin `code`**. Los valores dentro de `points` y de `layout` siguen respondiendo `INVALID_GEOMETRY`:
  - RECT: `x`, `y` = esquina superior izquierda; **`length` = eje X (largo), `width` = eje Y (ancho)** **(A)**.
  - ELLIPSE: **`x`, `y` = centro**, con `x >= radius_x` y `y >= radius_y` **(A)**.
  - POLYGON: `x`, `y` = origen; `points` relativos (3–50 vértices, absolutos ≥ 0, sin lados que se crucen ni se toquen, con superficie).
  - Los campos de otra forma se ignoran y se guardan en null. La forma no cambia en el PUT.
  - Límites técnicos: medidas y posiciones ≤ 1000 m; ≤ 100 espacios por área.
- **Árbol `layout`**: `dir` es `"V"` o `"H"` (mayúsculas); `at` absoluto desde la esquina del área; `a` izquierda/arriba, `b` derecha/abajo. Las hojas nuevas son `{"key": "tmp-N"}` (letras, números, `-`, `_`, hasta 40). **Postgres (jsonb) devuelve las claves reordenadas** (`a, b, at, dir`): compárese por contenido, no por orden.
- **`spaces[]` del PUT**: `id` del espacio existente y `key: null`; para uno nuevo, `id: null` y `key: "tmp-N"` **(A)**. Debe haber exactamente un espacio por hoja; cada `id` debe ser un espacio vigente de esa área (si no → `INVALID_GEOMETRY` en `errors.layout` o `errors.spaces`). Una elipse o un polígono llevan un solo espacio, el actual. Las hojas que desaparecen se borran lógicamente.
- **Respuestas**: GET layout → `{data}`; POST piso → 201 `{data: piso}` con `areas: []`; PUT piso → 200 `{data: piso}` con **sus áreas actuales** (no `[]`, para no vaciar el estado de la web) **(A, con esta precisión)**; POST área → 201 `{data: área}`; PUT área → 200 `{data: área}`; **los DELETE → 204** **(A)**. **Los DELETE exigen `expected_version`** en el cuerpo (sin él → 422 `errors.expected_version`; distinto → 409) — revisión de seguridad R7(b).
- **`branch`** del GET: `{id, name, is_active}` **(A)**. Con la sede inactiva, `permissions.manage = false` y toda escritura → 403 **(A)**.
- **`spaces[]` de la respuesta**: además de §1, `stored_quantity` (decimal con 3 cifras; hoy `"0.000"`, vía `StorageSpaceUsage`) **(A)**. `max_capacity` es texto con 3 decimales (`"20000.000"`); `area_m2` y `volume_m3`, números con 2 decimales. En una RECT, los espacios salen en el orden de las hojas del árbol.
- **PUT piso**: `{name, sort_order, expected_version}`, los tres obligatorios **(A)**; versión vieja → 409 **`FLOOR_CHANGED`** (+ `current_version`). Nombre de piso único por sede sin distinguir mayúsculas → 422 `errors.name`.
- **Errores con código** (todos con `message`, `errors` y `code`, patrón `CodedUnprocessable`) **(A)**: 409 `FLOOR_CHANGED`, `AREA_CHANGED` (+ `current_version`); 422 `INVALID_GEOMETRY`, `INVALID_THRESHOLDS` (en `errors.warn_pct` o `errors.spaces.N.warn_pct`; incluye rojo > 100 y amarillo < 1), `FLOOR_HAS_AREAS`, `SPACE_HAS_STOCK` (+ `space_ids`, en `errors.spaces`; también en DELETE de piso, antes que `FLOOR_HAS_AREAS`). Tipos inválidos (capacidad ≤ 0, unidad fuera de KG/L, alto < 1, forma desconocida) → 422 sin `code`.
- **Acceso**: sin `storage_areas.read` (GET) o `.manage` (escrituras) → 403 antes de buscar; id inexistente, no numérico, de otra organización o de una sede que no es de gestor/subgestor → el mismo 404 (`"El recurso no existe."`); OPERACIONES y TECNICO_AMBIENTAL → 403 al escribir.
- **FR-009 en el servidor** (revisión de seguridad R3 y R7(c)): un espacio con stock debe seguir como hoja con su `id`, con la misma unidad, capacidad ≥ lo almacenado, `height_m` no menor y **sin cambiar de forma**: en RECT, la misma celda (posición y medidas dentro del área); en ELLIPSE, los mismos radios; en POLYGON, los mismos `points`. Solo se traslada si se mueve el área entera. Puede cambiar nombre, umbrales, subir el alto y la capacidad. Cualquier otra cosa → 422 `SPACE_HAS_STOCK`.

### Revisión de seguridad (2026-11-28)

- **Topes (R5)**: 50 pisos por sede → 422 `FLOOR_LIMIT` (`errors.storage_floor`); 200 áreas por piso → 422 `AREA_LIMIT` (`errors.storage_area`).
- **Limitador (R5)**: las 6 escrituras (POST/PUT/DELETE de pisos y áreas) pasan por `storage-layout-write`, 60 por minuto por usuario → 429. El GET no.
- **Entradas (R4)**: en el POST/PUT de área, `spaces` que no sea lista o tenga más de 100 elementos, `layout` que no sea objeto y `points` que no sea lista → 422 sin `code`, antes de validar cada espacio.
- **Carreras (R7(a))**: si la fila desaparece entre la búsqueda y el bloqueo, el mismo 404 `"El recurso no existe."`.
- **Auditoría (R6)**: `STORAGE_AREA_UPDATED` guarda `space_changes` = `{"<id>": {"<campo>": {"from", "to"}}}` solo para `max_capacity`, `capacity_unit`, `warn_pct`, `crit_pct` y `height_m` que cambiaron.
- **MDE (R1)**: `POST manifest-unloads/{id}/inspect-items` ya no acepta `items.*.storage_location_id` con valor (422 `prohibited`); `null` o ausente siguen valiendo. La spec 027 definirá cómo se ubica un residuo.
