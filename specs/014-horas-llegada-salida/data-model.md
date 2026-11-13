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

Validaciones (servicio): `users.tenant_organization_id = transport_personnel.organization_id`; el usuario tiene el rol `CONDUCTOR_AUXILIAR`; la ficha está activa; **la cuenta es de la misma persona que la ficha** (`users.person_id = transport_personnel.person_id`, T064, aclaración 29; si no, 422 `PERSON_MISMATCH`). Al revocar el rol al usuario, se desliga la ficha.

"Crear cuenta desde la ficha" (T065) reutiliza `transport_personnel.person_id` como `users.person_id` (`UserProvisioningService::createPendingUserForPerson`); si la persona no tenía correo, el de la invitación se guarda también en `people.email`.

"Cuenta activa para operar" (T066, aclaración 30, `CollectionRouteCrew::accountReady`): `user_id` apunta a un usuario no borrado, `is_active`, estado `ACTIVE`, con el rol vigente, de la organización y de la persona de la ficha.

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

`transport_schedule_items` gana `unload_stop_id` (bigint NULL, FK `transport_route_stops`, `restrictOnDelete`): el descargue propio del ítem (aclaración 24). NULL = hereda el `unload_stop_id` de su parada de recolección. Solo lo fija el residuo adicional. El **descargue efectivo** de un ítem es `COALESCE(transport_schedule_items.unload_stop_id, parada.unload_stop_id)`.

`unload_request_items` no cambia: llegan a la marca por `waste_service_request_item_id` / `transport_schedule_item_id`. Al retirar, `transport_schedule_items.is_active = false` y la línea de descargue se desactiva con el mecanismo existente (`deactivateLinesForSchedule` acotado al ítem).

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

## 7. `manifest_load_signatures` (existente) — calidad del firmante del transportador (T067, T068)

**Decisión de diseño**: columna nueva en la tabla de firmas (no en `manifest_loads` ni en el snapshot de contenido), porque la calidad es un hecho de la firma y no del contenido firmado: el `content_hash` no cambia y el encargado sigue firmando el mismo contenido.

| Columna nueva | Tipo | Notas |
|---|---|---|
| `signer_capacity` | varchar(20) NULL | `CONDUCTOR` \| `AUXILIAR` en la firma `DRIVER` en sitio; `NULL` en el encargado y en la firma remota del transportador |

Migración `2026_11_13_000005`:
- `ADD COLUMN` y los CHECK no disparan el trigger `manifest_load_signatures_append_only` (es `BEFORE UPDATE OR DELETE` por fila): las firmas existentes no se reescriben y la tabla sigue siendo solo de inserción.
- CHECK `manifest_load_signatures_capacity_check`: `signer_capacity` es `NULL` o (`CONDUCTOR`/`AUXILIAR` con `signer_role = 'DRIVER'` y `capture_mode = 'ON_SITE'`).
- CHECK `manifest_load_signatures_on_site_capacity_check` **NOT VALID**: toda firma `DRIVER` `ON_SITE` nueva lleva calidad. Las anteriores a la spec quedan sin calidad (no se infiere) y se rotulan "Conductor" como en la 013.
- Se elimina `manifest_load_signatures_remote_role_check` (la remota era solo del encargado): ahora también puede ser remota la del transportador. La regla "solo en un reemplazo y solo Logística/ADMINISTRADOR" la aplican la política y el servicio. `manifest_load_signatures_driver_person_check` se mantiene: la remota del transportador lleva la persona del usuario.

Valor de la calidad: la de la ficha del actor en el recorrido del manifiesto (`transport_personnel_id` → `CONDUCTOR`, `assistant_personnel_id` → `AUXILIAR`). En el flujo sin recorrido, desde T070 (aclaración 34) es igual pero con la programación suelta: la ficha del actor frente a `transport_schedules.transport_personnel_id` → `CONDUCTOR` y `transport_schedules.assistant_personnel_id` → `AUXILIAR` (antes de T070 lo registraba Logística con la ficha del manifiesto y se guardaba `CONDUCTOR`).

Huella (`ManifestLoadCanonical::signaturePayload`): `signer_capacity` entra en el JSON de `document_hash` **solo cuando no es nulo**. Así las firmas anteriores (y la remota) conservan exactamente el JSON con el que se calculó su `document_hash`, y los vectores de `ManifestCanonicalTest` no cambian. `capture_mode` y `remote_recorded_by` ya distinguían la firma remota.

PDF: el rótulo sale de la calidad ("Conductor" / "Auxiliar"; remota: "Transportador" con "Firma remota del transportador por {nombre}"). El nombre y el documento son los de la firma (`signer_name`, `signer_document_*`), es decir, de quien firmó.

## 6. Transiciones afectadas

```text
Recorrido:  CONF --(salida del inicio)--> EJEC --(salida del último punto pendiente)--> FIN
Parada:     PENDING --(llegada)--> PENDING+llegada --(Recogido|No recogido|Descargado)--> resuelta --(salida)--> resuelta+salida
            SKIPPED / CANCELLED: sin marcas, no cuentan para finalizar
```
