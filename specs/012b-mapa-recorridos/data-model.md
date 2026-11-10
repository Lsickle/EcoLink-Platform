# Data Model: Spec 012b

Todas las migraciones son aditivas (columnas NULL-able o con default) y no cambian filas existentes, salvo el backfill de `leg_km_source` indicado abajo. Mandan las migraciones reales sobre `esquema-bd`; los gaps están al final. Prefijo de fecha sugerido: `2026_11_11_*`.

## branches: ubicación de la sede

Migración `2026_11_11_000001_add_location_columns_to_branches_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `latitude` | decimal(10,7) | sí | Último punto **confirmado**, con el nombre y el tipo de `esquema-bd`. Solo cuenta si `location_status = CONFIRMED` (FR-003). Con `PENDING` es la "ubicación anterior" (US1-4). |
| `longitude` | decimal(10,7) | sí | Ídem. |
| `location_status` | varchar(20), default `'NONE'` | no | `NONE` (sin ubicación) \| `PENDING` (por confirmar) \| `CONFIRMED`. |
| `location_source` | varchar(20) | sí | `SUGGESTED` (se confirmó la sugerencia tal cual) \| `MANUAL` (se movió o se marcó a mano). NULL si nunca se confirmó. |
| `location_confirmed_by` | FK users, nullOnDelete | sí | Quién confirmó (FR-001, FR-006). |
| `location_confirmed_by_organization_id` | FK organizations, nullOnDelete | sí | De qué organización: la dueña o la que programa (FR-006). |
| `location_confirmed_at` | timestamptz | sí | Cuándo. |
| `suggested_latitude` | decimal(10,7) | sí | Última sugerencia del buscador. |
| `suggested_longitude` | decimal(10,7) | sí | Ídem. |
| `location_suggested_at` | timestamptz | sí | Fecha de la última sugerencia (Key Entities). |
| `location_suggestion_status` | varchar(20) | sí | `FOUND` \| `NOT_FOUND` \| `FAILED` (servicio caído). NULL = nunca se pidió. |
| `location_suggestion_provider` | varchar(30) | sí | `nominatim`, `fake`, … (auditoría; SC-007). |
| `location_suggestion_precision` | varchar(20) | sí | Hallazgo web 2026-11-10 (migración aditiva `2026_11_11_000006`): hasta dónde llegó el buscador en la última sugerencia. `ADDRESS` (casa o edificio) | `STREET` (calle) | `NEIGHBOURHOOD` (barrio, localidad, vereda) | `MUNICIPALITY` (solo el centro del municipio o la ciudad = **aproximada**). NULL = sin sugerencia, sin resultado o anterior a la columna. Se limpia al cambiar la dirección. No cambia la confirmación manual. |
| `location_version` | integer, default 0 | no | Concurrencia de la ubicación (409). Sube en cada escritura de ubicación. **No** se cruza con la edición general de la sede. |

- CHECK `branches_location_status_check`: `location_status IN ('NONE','PENDING','CONFIRMED')`.
- CHECK `branches_location_source_check`: `location_source IS NULL OR location_source IN ('SUGGESTED','MANUAL')`.
- CHECK `branches_location_confirmed_check`: `location_status <> 'CONFIRMED' OR (latitude IS NOT NULL AND longitude IS NOT NULL AND location_confirmed_at IS NOT NULL)`.
- CHECK `branches_location_range_check`: `latitude` entre -90 y 90, y `longitude` entre -180 y 180, cuando no son NULL; lo mismo para `suggested_*`.
- CHECK `branches_location_suggestion_precision_check`: `location_suggestion_precision IS NULL OR location_suggestion_precision IN ('ADDRESS','STREET','NEIGHBOURHOOD','MUNICIPALITY')`.
- Índice `(organization_id, location_status)` para el listado de sedes por confirmar.
- **No van en `Fillable`**: solo las escriben `BranchLocationService` (confirmar, sugerir) y `BranchController::update()` (volver a `PENDING`, FR-004). Mismo criterio que `is_primary`.

### Estados de la ubicación

```text
NONE ──(sugerencia FOUND, individual o en lote)──────> PENDING      # suggested_* llenos
NONE ──(sugerencia NOT_FOUND o FAILED)───────────────> NONE         # location_suggestion_status lo indica ("sin resultado")
NONE | PENDING ──(confirmar, una persona)────────────> CONFIRMED    # latitude/longitude = punto elegido; location_confirmed_*
CONFIRMED ──(confirmar otro punto, autorizado)───────> CONFIRMED    # sobrescribe; ver "prevalece" abajo
CONFIRMED ──(cambia address/municipality/department/locality)──> PENDING   # conserva latitude/longitude como "anterior"; nueva sugerencia en cola
```

- Ningún camino automático llega a `CONFIRMED` (FR-005, SC-006).
- **Prevalece el dueño** (FR-006): si `location_status = CONFIRMED` y `location_confirmed_by_organization_id = organization_id`, la organización que programa recibe 409 `LOCATION_CONFIRMED_BY_OWNER` al confirmar o al pedir una sugerencia. El dueño siempre puede sobrescribir.

### Validaciones al confirmar

- `latitude` ∈ [-90, 90] y `longitude` ∈ [-180, 180], numéricos con hasta 7 decimales.
- `expected_location_version` = `location_version`; si no coincide, 409.
- Advertencias (FR-007): fuera del recuadro de Colombia, o a más de 50 km del punto de referencia del municipio (research R6.3/R6.4). Sin `acknowledge_warnings: true`, 422 `location` con `warnings[]`.
- `source`: `SUGGESTED` solo si el punto coincide con `suggested_*` (tolerancia de 1e-6); si no, el servidor guarda `MANUAL`.

## branch_location_batches: lote de sugerencias (FR-005, US6)

Migración `2026_11_11_000002_create_branch_location_batches_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `id` | bigint PK | no | |
| `uuid` | uuid, default `gen_random_uuid()` | no | Convención del proyecto. |
| `organization_id` | FK organizations, cascadeOnDelete | sí | Alcance. NULL = todas las organizaciones (solo staff de EcoLink). |
| `status` | varchar(30), default `'QUEUED'` | no | `QUEUED` \| `RUNNING` \| `PAUSED_RATE_LIMITED` \| `DONE` \| `FAILED` \| `CANCELLED`. |
| `include_not_found` | boolean, default false | no | Reintentar también las que dieron "sin resultado". |
| `total` | integer, default 0 | no | Sedes a procesar (se fija al crear). |
| `processed` | integer, default 0 | no | Sedes procesadas. |
| `found` | integer, default 0 | no | Con sugerencia. |
| `not_found` | integer, default 0 | no | Sin resultado. |
| `failed` | integer, default 0 | no | Con error del servicio. |
| `cache_hits` | integer, default 0 | no | Resueltas desde la caché (sin consulta). |
| `last_branch_id` | bigint | sí | Cursor: el siguiente bloque sigue desde aquí (orden por id). |
| `message` | text | sí | Último aviso (p. ej. "cuota agotada, se reanuda en 60 s"). |
| `requested_by` | FK users, nullOnDelete | sí | Quién lo lanzó. |
| `started_at` / `finished_at` | timestamptz | sí | |
| `created_at` / `updated_at` | timestamptz | no | |

- Índice único parcial `branch_location_batches_active_unique` sobre `(COALESCE(organization_id, 0)) WHERE status IN ('QUEUED','RUNNING','PAUSED_RATE_LIMITED')`: un solo lote activo por alcance (409).
- El lote **nunca** confirma: solo escribe `suggested_*`, `location_suggested_at`, `location_suggestion_*` y `location_status` `NONE` → `PENDING`.

## transport_route_stops: tramo que llega a la parada (FR-008, FR-010)

Migración `2026_11_11_000003_add_leg_calculation_columns_to_transport_route_stops_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `leg_km` | decimal(10,2), **ya existe** | sí | Km del tramo desde la parada anterior (o la base). |
| `leg_km_source` | varchar(20) | sí | `CALCULATED` \| `MANUAL`. NULL = sin km. |
| `leg_duration_seconds` | integer | sí | Duración estimada del tramo (solo calculado; un tramo manual no tiene duración). |
| `leg_geometry` | text | sí | Línea del tramo, en polyline precisión 5 (formato canónico, research R1.1/R5). Solo en `CALCULATED`. |
| `leg_km_signature` | varchar(64) | sí | `sha256(proveedor\|perfil\|origen\|destino)`, con las coordenadas confirmadas redondeadas a 6 decimales. Si cambia, el tramo calculado se vacía y se recalcula (research R4). |
| `leg_km_provider` | varchar(30) | sí | `ors`, `fake`, … (auditoría). |
| `leg_calculated_at` | timestamptz | sí | |

- CHECK `transport_route_stops_leg_km_source_check`: `leg_km_source IS NULL OR leg_km_source IN ('CALCULATED','MANUAL')`.
- CHECK: `leg_km_source <> 'CALCULATED' OR leg_km IS NOT NULL`. Un tramo calculado pendiente queda con `leg_km_source = NULL` hasta que llega el valor.
- **Backfill** (en la misma migración): `UPDATE transport_route_stops SET leg_km_source = 'MANUAL' WHERE leg_km IS NOT NULL`. Son los km de la 012, escritos a mano.

## transport_routes: regreso y estado del cálculo

Migración `2026_11_11_000004_add_km_calculation_columns_to_transport_routes_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `return_leg_km` | decimal(10,2), **ya existe** | sí | |
| `return_leg_km_source` | varchar(20) | sí | `CALCULATED` \| `MANUAL`. |
| `return_leg_duration_seconds` | integer | sí | |
| `return_leg_geometry` | text | sí | polyline5. |
| `return_leg_km_signature` | varchar(64) | sí | |
| `return_leg_km_provider` | varchar(30) | sí | |
| `return_leg_calculated_at` | timestamptz | sí | |
| `total_duration_seconds` | integer | sí | Suma de las duraciones calculadas (solo informativo; no se suman los tiempos de atención). |
| `km_calc_status` | varchar(20), default `'IDLE'` | no | `IDLE` \| `PENDING` \| `DONE` \| `PARTIAL` \| `UNAVAILABLE` \| `QUOTA_EXCEEDED` \| `NOT_CONFIGURED`. |
| `km_calc_version` | integer | sí | `version` del recorrido para la que se pidió el cálculo. El job descarta si `version` cambió. |
| `km_calc_requested_at` / `km_calc_finished_at` | timestamptz | sí | |
| `km_calc_message` | text | sí | Mensaje del último cálculo (p. ej. "No se encontró una vía cerca de la sede X"). |

- CHECKs análogos a los de las paradas para `return_leg_km_source` y `km_calc_status`.
- **Backfill**: `return_leg_km_source = 'MANUAL' WHERE return_leg_km IS NOT NULL`. Las filas `GROUP` quedan `IDLE`.
- **El job de km no cambia `version`** (research R4). Solo escribe columnas `leg_*`, `return_leg_*`, `total_km`, `km_is_partial`, `total_duration_seconds` y `km_calc_*`, y siempre bajo `lockForUpdate()` con la versión intacta.

### Estados del cálculo de km

```text
IDLE | DONE | PARTIAL | UNAVAILABLE | QUOTA_EXCEEDED | NOT_CONFIGURED
   ──(guardar / confirmar / "Calcular km" con algún tramo calculable)──> PENDING     # km_calc_version = version
PENDING ──(job: todos los tramos calculables escritos, sin faltantes)──> DONE
PENDING ──(job: faltan coordenadas confirmadas en algún tramo)─────────> PARTIAL
PENDING ──(job: timeout/5xx tras reintentos)───────────────────────────> UNAVAILABLE  # km existentes intactos
PENDING ──(job: 429/cuota)─────────────────────────────────────────────> QUOTA_EXCEEDED
PENDING ──(sin ORS_API_KEY)────────────────────────────────────────────> NOT_CONFIGURED
PENDING ──(job: version ≠ km_calc_version)──> (sin cambio; el job más nuevo decide)
```

En `FIN` y `CANC` no se despacha cálculo (edge case: "solo si el recorrido no está Finalizado").

### Reglas del tramo

- **Puntos del recorrido**: base (`start_branch_id`) → sede de cada recolección (`transport_schedules.source_branch_id`) o planta de cada descargue (`unload_branch_id`), en `stop_sequence` → base (regreso). Una parada `CANCELLED` o `NOT_COLLECTED` en ejecución sigue siendo un punto del orden planificado (los km son planificados).
- **Calculable**: los dos extremos con `location_status = CONFIRMED` y el origen distinto de `MANUAL`.
- **Al guardar**:
  - en un tramo `CALCULATED` cuya firma cambió, `leg_km`, la duración, la geometría y el origen pasan a NULL;
  - un tramo `MANUAL` se conserva aunque cambie la firma (US2-5);
  - `PUT` con `leg_km_source = 'MANUAL'`: se guarda el `leg_km` enviado;
  - con `'CALCULATED'`: se ignora el valor enviado.
- **Parcial** (FR-011): `km_is_partial = true` si algún tramo de ida tiene `leg_km` NULL, **o** si `return_leg_km` es NULL y la base está `CONFIRMED`. Cambia el criterio de `CollectionRouteLoadCalculator` (research R5).
- **Sedes que faltan confirmar**: se calculan al responder (`missing_locations[]`), no se guardan.

## Propuesta de orden (no se guarda)

Resultado temporal de `POST /collection-routes/{id}/suggest-order` (research R9). Estructura en `contracts/api.md`. Sin tablas ni columnas.

## Caché (sin tablas nuevas)

Store por defecto (`CACHE_STORE`, hoy `database`):

| Clave | TTL | Contenido |
|---|---|---|
| `geo:nominatim:{sha256(consulta normalizada)}` | 90 días con resultado; 7 días sin resultado | candidatos `[{latitude, longitude, display_name, importance}]` |
| `geo:nominatim:municipality:{municipality_id}` | 365 días | punto de referencia del municipio (research R6.4) |
| `geo:nominatim:throttle` (candado) y `geo:nominatim:last_at` | 10 s / 1 min | throttle global de 1 consulta por segundo (research R3) |
| `geo:ors:quota_exceeded` | 30 min | circuit breaker tras un 429 (research R8) |
| `geo:nominatim:unavailable` | 10 min | ídem, para el buscador |

`display_name` del buscador solo se usa en la respuesta de la sugerencia (para elegir entre varios candidatos). No se guarda en `branches`.

## Configuración (no es esquema, pero es contrato)

- `config/services.php`: claves `geo`, `nominatim` y `ors` (research R1.1).
- `backend/.env.example`:
  - `GEOCODER_PROVIDER=nominatim`, `ROUTING_PROVIDER=ors`, `ROUTE_OPTIMIZER_PROVIDER=ors`;
  - `ORS_API_KEY=` (vacía);
  - `NOMINATIM_USER_AGENT`, `NOMINATIM_CONTACT_EMAIL`;
  - `ROUTE_PICKUP_SERVICE_MINUTES=20`, `ROUTE_UNLOAD_SERVICE_MINUTES=20`.
- `phpunit.xml`: `GEOCODER_PROVIDER=fake`, `ROUTING_PROVIDER=fake`, `ROUTE_OPTIMIZER_PROVIDER=fake`.
- `frontend/apps/next/.env.example`: `NEXT_PUBLIC_MAP_STYLE_URL`, `NEXT_PUBLIC_MAP_ATTRIBUTION`, `NEXT_PUBLIC_MAP_DEFAULT_CENTER`.
- `backend/compose.yaml`: `laravel.queue` → `php artisan queue:work --queue=geo-routing,geo-geocode,default --tries=3 --backoff=3` (colas separadas tras la revisión de seguridad B1: `geo-routing` para km y `geo-geocode` para sugerencias y lotes).

## Gaps frente a `esquema-bd`

- `branches.latitude/longitude decimal(10,7)` están en la skill pero **no** en las migraciones reales. Se crean ahora con el mismo nombre y tipo.
- Las demás columnas `location_*` y `suggested_*` de `branches`, y la tabla `branch_location_batches`: nuevas, no están en la skill.
- `transport_route_stops.leg_*` y `transport_routes.return_leg_*` / `km_calc_*` / `total_duration_seconds`: nuevas. La skill (hallazgo 11) dice "No hay tablas de rutas, paradas/waypoints, tramos ni polilíneas". Desde la 012 hay rutas y paradas; con esta spec, también tramos y polilíneas en columnas.
- `transport_schedules.planned_distance_km` / `planned_duration_minutes` existen en la migración real (`2026_07_20_000014`) y en la skill, pero **no se usan**: el km de una recolección de recorrido es el del tramo de su parada. No se rellenan, para no duplicar el dato; queda anotado por si un reporte viejo las lee.
- `municipalities` no tiene coordenadas en ninguna de las dos fuentes (research R6.4).
- `addresses` (con `latitude/longitude`, RN-BRA-022) está en la skill y no existe en las migraciones (D-P01). Esta spec no la crea.
- Se actualiza la skill al cerrar la spec, como en la 011 y la 012.
