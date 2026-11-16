# Data Model: spec 016

Las tablas y columnas nuevas no están en `esquema-bd` (gap declarado); se reflejan al cerrar.

## 1. `transport_route_segments` (nueva, solo inserción)

| Columna | Tipo | Notas |
|---|---|---|
| `id`, `uuid` | | |
| `tenant_organization_id` | bigint NOT NULL FK | = organización del recorrido |
| `transport_route_id` | bigint NOT NULL FK | `restrictOnDelete` |
| `sequence` | int NOT NULL | 1, 2, 3… por recorrido; UNIQUE (`transport_route_id`, `sequence`) |
| `kind` | varchar(20) NOT NULL | `START` \| `TRANSFER` \| `CREW_CHANGE` |
| `vehicle_id` | bigint NOT NULL FK vehicles | |
| `transport_personnel_id` | bigint NOT NULL FK transport_personnel | conductor del tramo |
| `assistant_personnel_id` | bigint NULL FK transport_personnel | |
| `started_at` | timestamptz NOT NULL | hora del servidor |
| `recorded_by` | bigint NULL FK users | NULL solo con `source = BACKFILL` |
| `reason` | text NULL | obligatorio si `kind <> 'START'` |
| `source` | varchar(20) NOT NULL DEFAULT `USER` | `USER` \| `BACKFILL` |
| `created_at` | timestamptz NOT NULL | |

CHECKs: `kind` y `source` en sus listas; `kind = 'START' OR reason IS NOT NULL`; `source = 'BACKFILL' OR recorded_by IS NOT NULL`; auxiliar distinto del conductor. Trigger `BEFORE UPDATE OR DELETE` → excepción. Backfill: un `START` por recorrido EJEC o FIN con `started_at` y los recursos actuales.

## 2. Sin cambios de columnas en tablas existentes

- **Recorrido y programaciones**: siguen guardando los recursos vigentes. El tramo vigente es el de mayor `sequence`.
- **Paradas**: el traspaso actualiza `transport_route_id`, `stop_sequence` y `unload_stop_id`.
- **Solicitudes de Descargue**: se actualiza su encabezado (vehículo y tripulación) y sus líneas (R3, R4).

## 3. Snapshot del manifiesto de descargue

`transfers: [{from_plate, to_plate, at, reason}]` (R5). La plantilla del PDF lo muestra como "Transbordo".

## 4. Notificaciones nuevas

`UnloadRequestResourcesChangedNotification` y `CrewAssignmentChangedNotification`. Además, el evento `REASSIGNED` en `CollectionScheduleNotification`.
