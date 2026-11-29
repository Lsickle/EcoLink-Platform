# API Contracts: spec 027

Prefijo `/api/admin`. Errores de negocio `{message, errors, code, …}`. Fuera de alcance → 404 idéntico al inexistente. Lectura: `storage_areas.read`; escritura: `storage_inventory.operate` (403 antes de buscar). Limitador de escrituras como la 026.

## §1 Mapa
- `GET branches/{id}/storage-inventory` → `{branch, floors:[…layout de la 026…], spaces:[{id, capacity_unit, max_capacity, warn_pct, crit_pct, used, percent, level, lots_count}], permissions:{operate}}`.
- `GET storage-spaces/{id}/contents` → `{space, used, free, items:[{placement_uuid, lot:{uuid, kind, name, generators_count?, wastes_count?, generator?, service_request?, waste?}, quantity_kg, quantity_l, first_placed_at, first_placed_by:{name}|null}]}`.
- `GET branches/{id}/storage-inventory/unplaced` → `[{lot:{…}, treatment, received_at, unplaced_kg}]`.
- `GET branches/{id}/storage-inventory/search?q=` → `[{lot:{…}, placements:[{space:{id,name}, area:{id,name}, floor:{id,name}, quantity_kg, quantity_l}]}]` (q ≥ 2 caracteres; residuo, agrupado, generador, solicitud, código).

## §2 Movimientos
- `POST storage-placements` `{lot_uuid, space_id, quantity_kg, quantity_l?}` → 201 placement. 422 `CAPACITY_EXCEEDED` (`free`), `UNPLACED_EXCEEDED` (`unplaced_kg`), `LITERS_REQUIRED`, `WRONG_BRANCH`.
- `POST storage-placements/{uuid}/transfer` `{to_space_id, quantity_kg, quantity_l_out?, quantity_l_in?}` → 200 `{from, to}`. 422 `CAPACITY_EXCEEDED`, `QUANTITY_EXCEEDS_STORED`, `SAME_SPACE`, `LITERS_REQUIRED`.
- `POST storage-placements/{uuid}/withdraw` `{type: DELIVERY|SHRINKAGE, quantity_kg, quantity_l?, destination?, reference?, reason?}` → 200. 422 `QUANTITY_EXCEEDS_STORED`, `DESTINATION_REQUIRED`, `REASON_REQUIRED`.
- `POST storage-placements/{uuid}/treat` `{quantity_kg, quantity_l?, execution_uuid? | new:{branch_id?, treatment_id, started_on?}}` → 200 `{execution_uuid}`. Errores de Tratamientos (`QUANTITY_EXCEEDS_BALANCE`, `DIFFERENT_TREATMENT_OR_BRANCH`, mezcla, `TREATMENT_NOT_ENABLED`) + `QUANTITY_EXCEEDS_STORED`; la ejecución debe ser de la sede del espacio (`WRONG_BRANCH`).
- `GET storage-placements/{uuid}/movements`, `GET storage-spaces/{id}/movements`, `GET received-lots/{uuid}/storage-movements` → historial.

## §3 Tratamientos (cambios a la 028)
- `POST treatment-executions` y `PUT treatment-executions/{uuid}`: por lote, `storage_sources:[{placement_uuid, quantity_kg, quantity_l?}]`. Si el lote tiene cantidad almacenada y la entrada crece sin fuentes → 422 `STORAGE_SOURCES_REQUIRED` con `{lot_uuid, placements:[…]}`. Σ fuentes ≤ aumento de la entrada.
- Anular una ejecución o quitar un lote: regresos automáticos (FR-012a); la respuesta trae `storage_returns:[{space, quantity_kg, quantity_l, to_unplaced}]`.
- Pendientes: cada fila agrega `stored_kg` y `placements_count`.

## §4 Manejo (028)
- `HANDLING_LOCKED` también cuando hay almacenamiento.

## §5 Aviso
- Evento `storage.space_level_reached` en la bandeja, con `{space_name, area_name, floor_name, branch_name, level, percent}` y enlace al inventario de la sede.

## Detalles de la implementación (backend, T001–T016)

Diferencias y precisiones respecto de lo anterior, para la web (T017–T021):

**General**
- Errores de negocio: `{message, errors: {campo: [..]}, code, ...extra}` (como la 025/028). 404 fuera de alcance siempre con `message: "El recurso no existe."`.
- Orden de respuestas en escrituras: sin `storage_inventory.operate` → 403 (antes de buscar); validación → 422 por campo; sede/espacio/estancia/residuo inexistente o de otra organización → 404; staff de EcoLink → 403 (solo lee, aunque su rol tenga el permiso).
- Limitador `storage-inventory-write` (60/min por usuario) en los cuatro POST de movimientos.
- Cantidades: `quantity_kg` y litros `> 0`, hasta 3 decimales, máx. 999.999.999; las respuestas devuelven strings con 3 decimales.
- Residuo recibido (`lot`) en todas las respuestas: los campos de la 028 (`TreatmentExecutionResource::lotFields`: `lot_uuid`, `kind`, `name`, `generator`, `service_request`, `waste`, `generators_count`, `wastes_count`, `weighed_at`, `received_at`) más `uuid` (alias de `lot_uuid`) y `treatment: {id, name}`.

**§1 Mapa**
- `GET branches/{id}/storage-inventory` → `permissions: {operate, manage}` (`manage` = puede diseñar en la 026; sirve para "invitar a diseñar" si no hay áreas). `spaces[]` trae también `name`; `percent` con 2 decimales (string); `level` `GREEN|YELLOW|RED`; `max_capacity` string.
- `GET storage-spaces/{id}/contents` → `space` = `{id, name, capacity_unit, max_capacity, warn_pct, crit_pct, used, percent, level, area:{id,name}, floor:{id,name}}`; `items[]` solo estancias con cantidad, por fecha de ingreso; `first_placed_by.name` = nombre de la persona del usuario (o su usuario).
- `GET .../unplaced` → `data[]` ordenado por recepción; solo filas con `unplaced_kg > 0`.
- `GET .../search?q=` (2–100 caracteres; 422 `q`) → hasta 50 residuos de la sede, **almacenados o por ubicar**, con `unplaced_kg` además de `placements[]` (cada una con `placement_uuid`). Coincide (sin distinguir mayúsculas) por nombre del agrupado, nombre o código del residuo, código de la solicitud o razón social del generador; un agrupado coincide por cualquiera de los residuos, solicitudes o generadores de su grupo.

**§2 Movimientos**
- `POST storage-placements` → 201 `data` = `{placement_uuid, lot, quantity_kg, quantity_l, first_placed_at, first_placed_by, space:{id, name, capacity_unit}, unplaced_kg}` (`unplaced_kg` = lo que le queda por ubicar al residuo después del movimiento). `lot_uuid` o `space_id` fuera de alcance → 404; `space_id` que no es un espacio STORAGE (p. ej. un muelle) → 404. En un espacio en kg, `quantity_l` se ignora.
- `CAPACITY_EXCEEDED` trae `free` **en la unidad del espacio** y `unit` (`KG|L`). `QUANTITY_EXCEEDS_STORED` trae `stored_kg` (o `stored_l` si lo que sobra son los litros). `UNPLACED_EXCEEDED` trae `unplaced_kg`.
- `POST .../transfer` → `data: {from, to}` con la forma de la estancia. `WRONG_BRANCH` también aplica al destino (otra sede de la organización).
- `POST .../withdraw` → `data` = la estancia. `type` fuera de `DELIVERY|SHRINKAGE` → 422 de validación (`type`). Destino ≤ 200, referencia ≤ 100, justificación ≤ 1000 caracteres; en blanco cuenta como ausente.
- `POST .../treat` → `data: {execution_uuid, execution_code}`. Cuerpo: `execution_uuid` **o** `new` (excluyentes). `new.branch_id` es opcional (por defecto, la sede del espacio). Exige además `treatments.executions.manage` (403). Un tratamiento finalizado o anulado → 422 `NOT_EDITABLE`; ajeno o inexistente → 404. Si el tratamiento cambió mientras tanto → 409 `EXECUTION_CHANGED`. El máximo de `QUANTITY_EXCEEDS_BALANCE` (`available_kg`) es el total que el residuo puede tener en ese tratamiento.
- Historial (`.../movements`, `received-lots/{uuid}/storage-movements`): paginado (`?page=`, 50 por página, `meta: {current_page, last_page, per_page, total}`), más reciente primero. Cada fila: `{uuid, type, created_at, user:{name}, lot, quantity_kg, quantity_l_out, quantity_l_in, from:{id,name}|null, to:{id,name}|null, execution:{uuid,code}|null, destination, reference, reason, balances}`. El de una estancia = movimientos de ese residuo que entran o salen de ese espacio.
- **Libro (desvío del data-model)**: en vez de un solo `quantity_l`, `quantity_l_out` (litros que salen de un espacio en litros) y `quantity_l_in` (litros que entran a un espacio en litros); un traslado entre unidades lleva ambos. Un `RETURN` lleva en `from` el espacio del que había salido hacia el tratamiento y en `to` ese mismo espacio, o `null` si volvió a Por ubicar. `balances` = `{from?|to?: {space_id, unit, before, after}}` en la unidad de cada espacio.

**§3 Tratamientos**
- `storage_sources` es una lista **plana** en el cuerpo (no anidada por lote): cada estancia identifica su residuo. Una estancia que no es de un residuo del tratamiento → 422 `UNKNOWN_PLACEMENT` (`storage_sources.N.placement_uuid`).
- `storage_sources` **ausente** con un residuo almacenado que crece → 422 `STORAGE_SOURCES_REQUIRED` `{lot_uuid, placements:[{placement_uuid, space:{id,name}, quantity_kg, quantity_l}]}`. `storage_sources: []` = el usuario indicó que no sale nada de un espacio.
- Lo que crece sin salir de un espacio es tratado directo y debe estar por ubicar: si el grupo usa el almacenamiento y no alcanza → 422 `UNPLACED_EXCEEDED` (`excess_kg`, campo `storage_sources`). Ojo: al **crear**, cada residuo entra con todo su saldo (regla de la 028), así que desde Pendientes hay que indicar lo almacenado para que lo demás quepa en Por ubicar.
- Σ fuentes de un residuo > lo que crece → 422 `STORAGE_SOURCES_EXCEEDED` (`lot_uuid`, `increase_kg`).
- Bajar la cantidad de un residuo regresa primero lo que salió de los espacios (lo último que salió, primero); quitarlo o anular regresa todo. Las respuestas de `POST`, `PUT` y `cancel` traen `storage_returns` **al nivel de `data`** (junto a ella, no dentro): `[{space:{id,name}, quantity_kg, quantity_l, to_unplaced}]`.
- Pendientes: `stored_kg` (string) y `placements_count` en cada fila.

**§4 Manejo**: `HANDLING_LOCKED` con el mensaje "El grupo tiene residuos en el almacenamiento; ya no se puede cambiar entre Agrupado y Por residuo." (cualquier movimiento del libro, aunque ya no quede nada almacenado).

**§5 Aviso**: categoría nueva `storage` en el catálogo de avisos (023; la web puede necesitar su etiqueta). Título "Espacio de almacenamiento en {level}" y cuerpo "El espacio {space_name} ({area_name}, {floor_name}, sede {branch_name}) llegó al {percent} % de su capacidad."; `level` llega como "amarillo" o "rojo"; `percent` con 2 decimales. `entity_type` `STORAGE_SPACE` con el uuid del espacio; `href` `/admin/branches/{id}/storage-inventory`. Criticidad inicial NORMAL. `branch_locations.storage_alert_level` NULL = nunca avisado (verde).

**Clarifications 20–22 (decisiones del usuario)**
- **Sede inactiva** (Clarification 21): `POST storage-placements` y `.../transfer` → 422 `BRANCH_INACTIVE` (campo `space_id`). `withdraw`, `treat` y las fuentes de Tratamientos sí funcionan. En el mapa, `permissions.operate` sigue en `true` (las salidas se permiten); la web debe ocultar ubicar y trasladar con `branch.is_active = false`. Un regreso hacia un espacio de una sede inactiva va a Por ubicar (`to_unplaced: true`). Ojo: crear un tratamiento **nuevo** en una sede inactiva sigue negado por la 025 (`TREATMENT_NOT_ENABLED`); desde el mapa solo se puede agregar a uno sin finalizar de esa sede.
- **Cantidades al crear** (Clarification 22): `POST treatment-executions` acepta `quantities:[{lot_uuid, quantity_kg}]` (opcional; `lot_uuid` debe estar en `lot_uuids`, sin repetir; `quantity_kg > 0`, 3 decimales). Si falta un residuo, entra con todo su saldo. Más que lo que admite el grupo → 422 `QUANTITY_EXCEEDS_BALANCE`.

**Revisión de seguridad y Clarifications 23–25 (2026-11-29)**
- **Residuo (`lot`)**: los recursos de Tratamientos (Pendientes, entradas del detalle) y del inventario traen `treatment: {id, name}`. En el inventario, además `over_placed_kg` (Clarification 25: lo ubicado de más cuando la conciliación bajó el tope; las mermas del grupo lo descuentan). Por ubicar incluye también los residuos con `over_placed_kg > 0` aunque `unplaced_kg` sea 0.
- **Nuevo** `GET received-lots/{uuid}/storage-placements` (`storage_areas.read`; 404 fuera de la organización) → `data: [{placement_uuid, space:{id,name}, area:{id,name}, floor:{id,name}, quantity_kg, quantity_l}]`, solo estancias con cantidad.
- **`STORAGE_SOURCES_REQUIRED`** trae `lots: [{lot_uuid, placements}]` con **todos** los residuos almacenados que crecen sin fuentes propias (`lot_uuid`/`placements` repiten el primero). Sin `storage_sources`: todos los que crecen. Con `storage_sources` (incluso `[]`): los de un grupo que no alcanza en Por ubicar; si en ese grupo ninguno está almacenado sin fuentes, sigue `UNPLACED_EXCEEDED`.
- **Tratar desde el mapa** (Clarification 23): con la sede del espacio inactiva, `new.branch_id` es obligatorio (422 de validación `new.branch_id`) y puede ser otra sede activa del gestor con el tratamiento habilitado; `execution_uuid` puede ser de cualquier sede del gestor. Pasa por la policy de tratamientos: un tratamiento ajeno → 404; sin actuar como gestor → 403.
- **Técnico ambiental** (Clarification 24): puede enviar `storage_sources` en `POST/PUT treatment-executions`.
- **Organización inactiva**: sus miembros reciben 404 en el diseño (026) y el inventario; el staff sigue viendo.
- **Limitador** `storage-inventory-search`: 30 búsquedas por minuto (429).
- **Por ubicar**: hasta 500 filas (las recepciones más antiguas primero); la búsqueda filtra en la base y trae hasta 50.
- **026, cambio de unidad** (M1): un espacio con residuo salido hacia un tratamiento sin finalizar no cambia de unidad (422 `SPACE_HAS_STOCK`, `space_ids`). Una estancia en 0 se adapta sola a la nueva unidad; un regreso a un espacio que cambió de unidad va a Por ubicar.
- **Aviso** (B3): el mismo espacio y nivel no se avisa otra vez antes de 1 hora (el nivel sí se actualiza).
- **Historial** (B5): `from`, `to` y la estancia se leen aunque el espacio esté borrado.
- **Sedes para tratar** (Cl. 23, pedido de la web): cada ítem de `GET storage-spaces/{id}/contents` y cada fila de la búsqueda traen `eligible_branches: [{id, name}]`, las sedes activas del gestor con el tratamiento del residuo habilitado y vigente (mismo cálculo que Pendientes; no incluye una sede inactiva). Las respuestas de los movimientos (estancia) también lo traen.
- **Por residuo** (Clarification 26, /code-review): `unplaced_kg` (Por ubicar, búsqueda, estancia) y el tope de `POST storage-placements` son **del propio residuo**: su cantidad (distribuida si hay distribución confirmada; si no, la descargada estimada) menos lo ubicado y lo tratado directo, sin pasar del remanente del grupo. Ubicar más → 422 `UNPLACED_EXCEEDED` con `unplaced_kg` del residuo. Reemplaza "cada residuo muestra el remanente del grupo".
- `POST treatment-executions`: `lot_uuids` con elementos que no son texto → 422 de validación (antes 500).

