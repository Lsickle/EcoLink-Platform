# Data Model: Spec 012

Todas las migraciones son aditivas (NULL-able o con default) y no cambian filas existentes salvo los backfills indicados. Mandan las migraciones reales sobre `esquema-bd` (gaps al final).

## transport_routes (recorrido = `route_kind = 'TRIP'`)

Migración `2026_11_10_000001_add_trip_columns_to_transport_routes_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `route_kind` | varchar(20), default `'GROUP'` | no | `GROUP` = agrupación del Tablero de Despacho (filas actuales); `TRIP` = recorrido del planificador. |
| `transport_status_id` | FK transport_statuses, restrict | sí | Estado del recorrido (`BOR, CONF, EJEC, FIN, CANC`). NULL en `GROUP`. |
| `vehicle_id` | FK vehicles, restrict | sí | Vehículo (FR-001). |
| `transport_personnel_id` | FK transport_personnel, restrict | sí | Conductor. |
| `assistant_personnel_id` | FK transport_personnel, restrict | sí | Auxiliar opcional, ≠ conductor. |
| `start_branch_id` | FK branches, restrict | sí | Punto de partida (FR-002); default `vehicles.branch_id`. |
| `departure_at` | timestamptz | sí | Hora de salida. `route_date` (ya existe) = su día en America/Bogota. |
| `planned_end_at` | timestamptz | sí | Fin estimado (para advertir cruces, FR-005). |
| `return_leg_km` | decimal(10,2) | sí | Tramo de regreso a la base (opcional). |
| `total_km` | decimal(10,2) | sí | Suma de tramos (precalculado). |
| `km_is_partial` | boolean, default true | no | Algún tramo sin km (US8). |
| `pickup_count` / `unload_count` | integer, default 0 | no | Precalculados para el tablero. |
| `planned_max_load_kg` / `planned_max_load_m3` | decimal(18,3) | sí | Máximo de carga a bordo del recorrido (FR-012). En ejecución usa lo real. |
| `has_missing_weight` / `has_missing_volume` | boolean, default false | no | Algún residuo sin dato en esa dimensión. |
| `version` | integer, default 1 | no | Concurrencia optimista (FR-026). |
| `confirmed_at` / `confirmed_by` | timestamptz / FK users nullOnDelete | sí | Confirmación. |
| `started_at` / `started_by` | idem | sí | En ruta. |
| `finished_at` / `finished_by` | idem | sí | Finalizado. |
| `cancelled_at` / `cancelled_by` | idem | sí | Cancelación. |
| `cancellation_reason` | text | sí | Obligatorio al cancelar (FR-024). |

- CHECK `transport_routes_trip_required_check`: `route_kind <> 'TRIP' OR (transport_status_id IS NOT NULL AND vehicle_id IS NOT NULL AND transport_personnel_id IS NOT NULL AND start_branch_id IS NOT NULL AND departure_at IS NOT NULL)` (D-PRG-03: vehículo y conductor nunca NULL, también en Borrador).
- CHECK `assistant_personnel_id IS NULL OR assistant_personnel_id <> transport_personnel_id`.
- Índices: `(organization_id, route_kind, route_date)`, `(vehicle_id, route_date)`, `(transport_personnel_id, route_date)`.

## transport_route_stops

Migración `2026_11_10_000002_add_stop_type_and_execution_to_transport_route_stops_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `transport_schedule_id` | **pasa a NULL-able** (sigue UNIQUE) | sí | La recolección. NULL en descargues. |
| `stop_type` | varchar(20), default `'PICKUP'` | no | `PICKUP` \| `UNLOAD`. |
| `unload_branch_id` | FK branches, restrict | sí | Planta del descargue. |
| `unload_stop_id` | FK transport_route_stops, nullOnDelete | sí | En recolecciones: descargue asignado (primer descargue posterior compatible, FR-004). Lo calcula el servidor. |
| `unload_request_id` | FK unload_requests, nullOnDelete | sí | En descargues: la UR de esa planta (al confirmar). |
| `planned_arrival_at` | timestamptz | sí | Llegada estimada a la planta (descargues) → `unload_requests.estimated_arrival_at`. La franja de las recolecciones vive en `transport_schedules.pickup_window_*`. |
| `leg_km` | decimal(10,2) | sí | Km del tramo desde la parada anterior (o la base). |
| `execution_status` | varchar(20) | sí | NULL en `GROUP`; en `TRIP` ver estados abajo. |
| `not_collected_reason` | text | sí | Obligatorio en `NOT_COLLECTED`. |
| `executed_at` / `executed_by` | timestamptz / FK users nullOnDelete | sí | Quién marcó la parada (ejecución web en nombre del conductor). |

- CHECK: `stop_type = 'PICKUP' AND transport_schedule_id IS NOT NULL AND unload_branch_id IS NULL` o `stop_type = 'UNLOAD' AND transport_schedule_id IS NULL AND unload_branch_id IS NOT NULL`.
- `UNIQUE(transport_route_id, stop_sequence)` se recrea como **constraint `DEFERRABLE INITIALLY DEFERRED`** para renumerar en una transacción sin colisiones.

## transport_schedules (cada recolección)

| Cambio | Uso |
|---|---|
| `destination_branch_id` **pasa a NULL-able** | Una recolección en Borrador aún sin descargue. En recorridos = `unload_branch_id` del descargue asignado. El flujo viejo lo sigue exigiendo por validación. |

Sin columnas nuevas: vehículo, conductor, auxiliar y `scheduled_pickup_at` se copian del recorrido; `pickup_window_start/end` = franja de la parada; `estimated_weight_kg/volume_m3` = suma de sus ítems.

## transport_schedule_items

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `actual_quantity` | decimal(18,3) | sí | Cantidad real al marcar Recogido (FR-028), en la unidad de `measurement_unit_id`. |
| `actual_weight_kg` | decimal(18,3) | sí | Real convertido a kg (NULL = sin dato). |
| `actual_volume_m3` | decimal(18,3) | sí | Real convertido a m³. |

`estimated_weight_kg`/`estimated_volume_m3` (ya existen) pasan a calcularse en el servidor con `LoadMeasurementService` (research R4); NULL = sin dato.

**Regla de liberación del índice** `transport_schedule_items_active_unique`: `is_active` se apaga solo al pasar la programación a `CANC` (cancelada, quitada de un Confirmado, No recogido). En `FIN` (Recogido) los ítems siguen activos y no vuelven a pendientes. Quitar una recolección de un Borrador hace soft delete de la programación y de sus ítems.

## vehicles

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `max_volume_m3` | decimal(12,3) | sí | Capacidad en m³ (FR-010). `max_load_capacity` + `capacity_unit` (KG/TON) = capacidad en kg. |

## waste_service_requests

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `flow_type` | varchar(20), CHECK `IN ('DIRECT','CHAIN','DELEGATED')` | sí | Fijado en `submit()` (FR-014); NULL en Borrador; `reopen()` lo limpia. Backfill para todas las no Borrador. Índice `(flow_type, service_status_id)`. |

**Estado de programación** (FR-007): derivado, no guardado. Sobre ítems `ACCEPTED` activos: ninguno con fila activa en `transport_schedule_items` → `UNSCHEDULED`; algunos → `PARTIAL`; todos → `SCHEDULED`. Se expone como `scheduling_status` y `unscheduled_items_count` (subconsulta con el índice parcial).

## unload_requests / unload_request_items / unload_request_statuses

| Tabla | Cambio | Uso |
|---|---|---|
| `unload_requests` | `transport_route_id` FK transport_routes, nullOnDelete, NULL | UR creada por un recorrido. `transport_schedule_id` queda NULL en ellas. |
| `unload_requests` | índice único parcial `(transport_route_id, receiving_branch_id) WHERE deleted_at IS NULL AND is_active AND transport_route_id IS NOT NULL` | Una UR activa por planta y recorrido (SC-006). |
| `unload_request_items` | `transport_schedule_item_id` FK transport_schedule_items, nullOnDelete, NULL | Trazabilidad por residuo y Generador; cantidades reales al Descargado. |
| `unload_request_items` | `origin_branch_id` FK branches, restrict, NULL | Sede de recolección de la línea (denormalizada al crear, inmutable; research R16). |
| `unload_request_items` | `generator_organization_id` FK organizations, restrict, NULL + índices `(unload_request_id, generator_organization_id)` y `(generator_organization_id)` | Generador dueño de la línea: visibilidad y filtro "ve solo lo suyo" (D4). NULL en UR viejas (rige `origin_branch_id` de la cabecera). |
| `plant_reception_schedule_notification_recipients` | `recipient_organization_id` FK organizations, nullOnDelete, NULL | Generador para el que se armó el correo de la cita (personalizado por destinatario, R16). |
| `unload_request_statuses` | código nuevo `CANCELLED` "Cancelada", final | UR de una planta que sale del recorrido o de un recorrido cancelado (`is_active = false`). |

### Workflow `UNLOAD_REQUEST` (transiciones nuevas; ADMINISTRADOR y LOGÍSTICA)

```text
APPROVED | INTERMEDIARY_APPROVED ──(reprogramación que la afecta, D5)──> SUBMITTED   # limpia decided_*, intermediary_decided_*, rejection_reason
SUBMITTED | INTERMEDIARY_APPROVED | APPROVED ──(planta sale / recorrido cancelado)──> CANCELLED
```

Verificado: hoy no existe ninguna de estas aristas; `UnloadRequestWorkflowService::transition()` solo exige la arista sembrada y el rol (no mira `is_final`).

### Cita de recepción (`plant_reception_schedules`, spec 010) al volver la UR a Enviada o cancelarse

```text
DRAFT     ──> anulada sin correo (is_active = false)
SCHEDULED ──> CANCELLED (is_active = false) + correo de cita cancelada a cada Generador incluido
```

La planta crea una cita nueva después de reaprobar (una cita solo existe sobre una UR `APPROVED`; research R17).

`manifest_unloads` y `manifest_loads`: sin cambios (research R5).

## Estados y transiciones

### Recorrido (workflow nuevo `TRANSPORT_ROUTE`, binding `transport_routes.transport_status_id`; roles ADMINISTRADOR y LOGÍSTICA)

```text
BOR ──confirm──> CONF ──start──> EJEC ──finish──> FIN
BOR ──cancel──> CANC
CONF ──cancel──> CANC
CONF ──PUT (reprogramar)──> CONF        # versión +1, avisos, sync de UR
EJEC: solo marcar paradas; no cambia fecha, vehículo ni personal (FR-023, US5-5)
FIN, CANC: solo lectura
```

### Recolección (`transport_schedules`, workflow `TRANSPORT_SCHEDULE`)

```text
BOR ──(confirmar recorrido)──> CONF      # transición nueva directa BOR→CONF
CONF ──(start)──> EJEC                    # +LOGÍSTICA
EJEC ──(Recogido)──> FIN                  # +LOGÍSTICA; ítems siguen activos
EJEC ──(No recogido / cancelada)──> CANC  # transición nueva; ítems liberados
BOR|CONF ──(quitar / cancelar recorrido)──> CANC   # en BOR: soft delete
```

### Parada (`execution_status`)

```text
PICKUP: PENDING ──> COLLECTED | NOT_COLLECTED (motivo) | CANCELLED (solicitud cancelada En ruta)
UNLOAD: PENDING ──> UNLOADED (recolecciones asignadas resueltas) | SKIPPED (todas no recogidas)
```

## Reglas de validación (resumen; detalle en research R7/R11)

- Recursos y base de la organización que programa; vehículo `is_active` y `operational_status = ACTIVE`; personal asignable (activo y vinculado); auxiliar ≠ conductor.
- Solicitud `APPROVED`, programable por la organización (`SchedulingAuthorization`), ítems `ACCEPTED` de esa solicitud, sin otra fila activa (índice).
- Una recolección por solicitud por recorrido; al menos un residuo por recolección; cantidad programada > 0.
- Planta: sede de la organización que programa o, si `flow_type = CHAIN`, del `gestor_organization_id` de la solicitud. Si no es la sede del tratamiento aprobado del residuo, solo advertencia (supuesto S6). Recolección sin descargue posterior compatible → permitido en Borrador, 422 al confirmar.
- Capacidad en kg del vehículo solo con `capacity_unit` `KG`/`TON` (S2); volumen de la cabecera solo si la solicitud tiene un único residuo; `estimated_weight` en kg (S1).
- Exclusivo: exactamente `[recolección, descargue]`.
- Capacidad y cruces: solo advertencias.
- Escrituras con `expected_version` (409).
- `stops`: máx. 150.

## Gaps frente a `esquema-bd`

- `transport_routes` y `transport_route_stops` no están en la skill (solo en migraciones); tampoco `gestor_carrier_authorizations`.
- `transport_schedules` en la skill tiene `planned_pickup_date`, `planned_departure_at`, `planned_arrival_at`, `route_notes`, `logistics_observations`; la migración real usa `scheduled_pickup_at` y no tiene `planned_arrival_at` (por eso `UnloadRequestAutomationService:115` lee una columna inexistente). `transport_schedule_items` en la skill tiene `unit_of_measure`/`route_sequence`; la real usa `measurement_unit_id` y no tiene `route_sequence`.
- `vehicles` en la skill: `vehicle_type` texto y UNIQUE planos; la real usa `vehicle_type_id` e índices parciales. Ninguna tiene capacidad en m³.
- `waste_service_requests`: la skill no tiene `flow_type` (ni las columnas de la spec 011).
- `waste_service_request_items.height/width/length/estimated_weight` sin unidad declarada en ninguna de las dos fuentes (research R4; supuesto S1: cm y kg).
- `unload_requests.transport_route_id`, `unload_request_items.transport_schedule_item_id/origin_branch_id/generator_organization_id`, `plant_reception_schedule_notification_recipients.recipient_organization_id`, estado `CANCELLED` y las aristas nuevas del workflow: nuevos.
- Se actualiza la skill al cerrar la spec, como en la 011.
