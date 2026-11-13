# Data Model: spec 014

Convenciones del proyecto: PostgreSQL 17, `timestamptz` en UTC, FKs con nombre por defecto de Laravel. Las tablas y columnas nuevas **no están en `esquema-bd`** (gap declarado en research R1 y R6). Hay que reflejarlas en el repo de documentación.

## 1. `transport_route_checkpoints` (nueva) — marca de paso

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `uuid` | uuid UNIQUE | `gen_random_uuid()` |
| `tenant_organization_id` | bigint NOT NULL FK organizations | = `transport_routes.organization_id` (transportador) |
| `transport_route_id` | bigint NOT NULL FK transport_routes | `restrictOnDelete` |
| `transport_route_stop_id` | bigint NULL FK transport_route_stops | `NULL` = punto de inicio |
| `checkpoint_type` | varchar(20) NOT NULL | `ARRIVAL` \| `DEPARTURE` |
| `recorded_at` | timestamptz NOT NULL | hora del servidor (RN-186) |
| `recorded_by` | bigint NULL FK users | NULL solo con `source = BACKFILL` |
| `source` | varchar(20) NOT NULL DEFAULT `USER` | `USER` \| `BACKFILL` |
| `sync_status` | varchar(30) NOT NULL DEFAULT `SYNCED` | reservado para la app (RN-184) |
| `device_captured_at` | timestamptz NULL | reservado para la app |
| `offline_integrity_hash` | varchar(128) NULL | reservado para la app (RN-185) |
| `voided_at` | timestamptz NULL | |
| `voided_by` | bigint NULL FK users | |
| `void_reason` | text NULL | |
| `created_at` | timestamptz NOT NULL | sin `updated_at` (solo inserción) |

**Restricciones**
- CHECK `checkpoint_type IN ('ARRIVAL','DEPARTURE')`; CHECK `source IN ('USER','BACKFILL')`.
- CHECK el punto de inicio solo tiene salida: `transport_route_stop_id IS NOT NULL OR checkpoint_type = 'DEPARTURE'`.
- CHECK `source = 'BACKFILL' OR recorded_by IS NOT NULL`.
- CHECK anulación completa o vacía: `(voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL)`.
- UNIQUE parcial: `(transport_route_id, COALESCE(transport_route_stop_id, 0), checkpoint_type) WHERE voided_at IS NULL`. Hay una marca vigente por punto y tipo (FR-005) y protege la doble pulsación.
- Índice `(transport_route_id, recorded_at)` para el orden y la regla "sin marca posterior".
- La parada debe ser del mismo recorrido: se valida en el servicio.

**Trigger `transport_route_checkpoints_append_only`** (`BEFORE UPDATE OR DELETE`):
- DELETE → excepción.
- UPDATE → excepción si cambia cualquier columna distinta de `voided_at`, `voided_by` y `void_reason`, o si `OLD.voided_at IS NOT NULL` (se anula una sola vez).

**Estados derivados** (no se guardan): una marca es *vigente* (`voided_at IS NULL`) o *anulada*. El tiempo en el punto es la salida vigente menos la llegada vigente.

## 2. `transport_personnel` (existente) — vínculo con la cuenta

| Columna nueva | Tipo | Notas |
|---|---|---|
| `user_id` | bigint NULL UNIQUE FK users `nullOnDelete` | cuenta Conductor/Auxiliar ligada (R6) |

Validaciones (servicio): `users.tenant_organization_id = transport_personnel.organization_id`; el usuario tiene el rol `CONDUCTOR_AUXILIAR`; la ficha está activa. Al revocar el rol al usuario, se desliga la ficha.

## 3. `waste_service_request_items` (existente) — residuo adicional

| Columna nueva | Tipo | Notas |
|---|---|---|
| `added_on_site_at` | timestamptz NULL | marca "Incluido en sitio a solicitud del Generador" |
| `added_on_site_by` | bigint NULL FK users | |
| `added_on_site_stop_id` | bigint NULL FK transport_route_stops | punto donde se agregó |
| `on_site_plant_warning` | boolean NOT NULL DEFAULT false | la planta del tratamiento no era la del descargue elegido |
| `withdrawn_at` | timestamptz NULL | retiro antes de Recogido (FR-035) |
| `withdrawn_by` | bigint NULL FK users | |
| `withdrawal_reason` | text NULL | |

CHECKs: los tres `added_on_site_*` todos o ninguno; los tres `withdrawn_*` todos o ninguno, y solo si `added_on_site_at IS NOT NULL`.

`transport_schedule_items` y `unload_request_items` no cambian: llegan a la marca por `waste_service_request_item_id` / `transport_schedule_item_id`. Al retirar, `transport_schedule_items.is_active = false` y la línea de descargue se desactiva con el mecanismo existente (`deactivateLinesForSchedule` acotado al ítem).

## 4. `manifest_loads.content_snapshot` (existente) — plantilla v3

Claves nuevas en snapshots generados desde v3 (los anteriores no cambian):
- `arrived_at`: string UTC `Y-m-d\TH:i:s\Z` o `null`.
- `timezone`: siempre `America/Bogota`.
- `lines[].added_on_site`: `true` solo en las líneas de un ítem agregado en sitio (la clave no aparece en las demás).

`template_version = 'v3'`.

## 5. Roles y permisos (datos sembrados)

- Rol de sistema `CONDUCTOR_AUXILIAR` ("Conductor/Auxiliar"), `tenant_organization_id NULL`, `is_system = true`, `is_editable = false`.
- Permisos nuevos:
  - `transport_routes.execute` → ADMINISTRADOR, LOGÍSTICA, CONDUCTOR_AUXILIAR;
  - `transport_routes.read_assigned` → CONDUCTOR_AUXILIAR;
  - `transport_routes.void_checkpoint` → ADMINISTRADOR, LOGÍSTICA.
- CONDUCTOR_AUXILIAR también recibe `manifest_loads.sign` y `manifest_loads.read` (acotados a lo asignado por la policy).
- `workflow_transition_roles`: CONDUCTOR_AUXILIAR en las transiciones de ejecución de los workflows de recorrido, programación y manifiesto (research R7).

## 6. Transiciones afectadas

```text
Recorrido:  CONF --(salida del inicio)--> EJEC --(salida del último punto pendiente)--> FIN
Parada:     PENDING --(llegada)--> PENDING+llegada --(Recogido|No recogido|Descargado)--> resuelta --(salida)--> resuelta+salida
            SKIPPED / CANCELLED: sin marcas, no cuentan para finalizar
```
