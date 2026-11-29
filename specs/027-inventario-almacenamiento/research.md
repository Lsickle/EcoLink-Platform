# Research: spec 027

Base: código de las specs 026 (`app/Services/Storage/*`, `StorageLayoutService` con `lockForUpdate` sobre `storage_areas`, interfaz `StorageSpaceUsage` hoy `EmptyStorageSpaceUsage`), 028 (`received_lots`, `reception_group_handlings` como punto de bloqueo del grupo, `GroupCap`, `WasteQuantityLedger`, `TreatmentExecutionService` por lotes) y 022/023 (`NotificationEventSeeder::EVENTS`, `InboxNotifier::deliverToOrganization`).

## R1 — Saldo por estancia + libro de movimientos

**Decisión**: dos tablas.
- `storage_placements`: saldo vigente de un residuo recibido en un espacio (`received_lot_id`, `branch_location_id`, `quantity_kg`, `quantity_l`). UNIQUE `(received_lot_id, branch_location_id)`: ubicar de nuevo el mismo residuo en el mismo espacio suma a la fila. Cantidades ≥ 0 (CHECK); una fila en 0 queda como historia.
- `storage_movements`: libro de solo inserción. Tipos: `PLACE` (desde Por ubicar), `TRANSFER` (origen → destino, una fila con ambos), `TREATMENT` (salida a una ejecución), `RETURN` (regreso por tratamiento anulado o residuo quitado; destino = espacio o NULL = Por ubicar), `DELIVERY` (entrega a otro gestor: destino y referencia), `SHRINKAGE` (merma o ajuste: justificación). Cada fila: kg, litros, espacios origen/destino, lote, ejecución (si aplica), motivo/destino/referencia, usuario, fecha, y los saldos antes/después de los espacios afectados (auditoría FR-023).

**Por qué**: el canon D-TRT (`waste_storage_placements`, una fila por estancia con retiro) no representa salidas parciales sin partir filas; saldo + libro da consultas baratas del mapa y trazabilidad completa. Se documenta el desvío en `esquema-bd`.

## R2 — Por ubicar (Clarification 18, FR-003)

`por_ubicar(grupo) = tope(grupo) − Σ PLACE + Σ RETURN a Por ubicar − tratado_directo(grupo)`, donde `tratado_directo = Σ cantidades de entradas de ejecuciones no anuladas de los lotes del grupo − Σ (TREATMENT − RETURN) de esas ejecuciones desde el almacenamiento` (nunca negativo). Se calcula por grupo: en GROUPED es del único lote. En PER_WASTE (Clarification 26) el tope del grupo se sigue aplicando y cada residuo tiene además su propio remanente con la misma fórmula por lote, sobre su cantidad (la distribuida si hay distribución confirmada; si no, `received_lots.unloaded_kg`); se ubica y se muestra el menor de los dos.

## R3 — Bloqueos

Orden global (extiende el de la 028): distribuciones `FOR SHARE` → `reception_group_handlings` `FOR UPDATE` (id) → `storage_areas` `FOR UPDATE` (id asc; traslado entre dos áreas bloquea ambas) → ejecución `FOR UPDATE` → ledger. El rediseño de la 026 solo toma `storage_areas`, así que no hay ciclo. Los tratamientos de la 028 que toquen almacenamiento (FR-011) toman las áreas involucradas después del handling.

## R4 — Integración con la 026 y la 028

- `StorageSpaceUsage` real (`PlacementStorageSpaceUsage`) desde `storage_placements`; se registra en el contenedor en lugar de `EmptyStorageSpaceUsage`. El `down()` de la migración 000003 de la 026 ya consulta `waste_storage_placements` si existe: se ajusta al nombre real `storage_placements`.
- Trigger B1 de la 028 (`reception_group_handlings`): el cambio de modo también se niega si algún lote tiene estancias con cantidad o movimientos (FR-020); `ReceptionGroupHandlingService::lockedReason()` lo refleja.
- `WasteQuantityLedger`: la entrega suma `delivered_kg` del lote con origen `STORAGE`.

## R5 — Tratamiento desde el almacenamiento

- **Desde el mapa** (FR-010): un endpoint crea la ejecución (o agrega/aumenta la entrada en una En proceso de la misma sede y tratamiento) **y** registra el `TREATMENT` en la misma transacción, reutilizando `TreatmentExecutionService` (mismas validaciones: tope, mezcla, sede habilitada).
- **Desde Tratamientos** (FR-011): `POST/PUT treatment-executions` aceptan `storage_sources:[{placement_uuid, quantity_kg, quantity_l?}]` por lote; si el lote tiene estancias con cantidad y no se envían, 422 `STORAGE_SOURCES_REQUIRED` con las ubicaciones. Suma de fuentes ≤ cantidad de la entrada.
- **Anulación / quitar residuo** (FR-012a): por cada espacio, lo neto salido hacia esa ejecución (`TREATMENT − RETURN`) regresa si cabe; lo que no cabe va a Por ubicar (`RETURN` con destino NULL).
- **Bajar la cantidad de una entrada** con fuentes de almacenamiento: devuelve primero a los espacios en orden inverso (misma regla de cupo).

## R6 — Aviso de ocupación (FR-021)

- Columna `storage_alert_level` (GREEN/YELLOW/RED) en `branch_locations` (espacios STORAGE): último nivel avisado. Tras cada movimiento, en la misma transacción se calcula el nivel nuevo; si sube a YELLOW o RED respecto del guardado, se programa el aviso (`afterCommit`); si baja, solo se actualiza la columna (así el siguiente cruce vuelve a avisar).
- Evento nuevo en `NotificationEventSeeder::EVENTS`: `storage.space_level_reached` (categoría `storage`, permiso `storage_inventory.operate`, entidad `STORAGE_SPACE`), plantilla con variables sin datos de generadores (`space_name`, `area_name`, `floor_name`, `branch_name`, `level`, `percent`). Destinatarios: OPERACIONES y ADMINISTRADOR de la organización dueña (roles de la plantilla 023 + permiso).

## R7 — Permisos

- Lectura del inventario: `storage_areas.read` (ya lo tienen ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL; staff lee).
- Operar: nuevo `storage_inventory.operate` (ADMINISTRADOR, OPERACIONES). Staff solo lectura.

## R8 — Web

Página nueva `/admin/branches/[id]/storage-inventory` (botón "Inventario" junto a "Áreas de almacenamiento" y entrada de menú). Reutiliza `StorageCanvas` y las formas de la 026 en modo de solo lectura de geometría, con relleno por nivel de ocupación. Arrastre con eventos de puntero propios (sin librerías): desde "Por ubicar" o desde el contenido de un espacio hacia un espacio del plano, hacia la otra columna o hacia la zona "Tratar". Teclado: acciones equivalentes con botones ("Ubicar en…", "Trasladar a…", "Tratar…").
