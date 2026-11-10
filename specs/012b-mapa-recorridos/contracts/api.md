# API Contract: Spec 012b

**Convenciones**:
- Prefijo `/api/admin` y autenticación Sanctum, como en la 012.
- Errores de validación: 422 `{message, errors}`. Conflicto de versión: 409. Sin permiso o sin acceso: 403, o 404 cuando no se debe revelar que el recurso existe.
- **Servicio externo no disponible**: 503 `{message, code, retry_after?}`, con la cabecera `Retry-After` cuando se conoce. Códigos:
  - `GEOCODER_UNAVAILABLE`, `GEOCODER_QUOTA_EXCEEDED` y `GEOCODER_BUSY`, del buscador de direcciones;
  - `ROUTING_UNAVAILABLE`, `ROUTING_QUOTA_EXCEEDED` y `ROUTING_NOT_CONFIGURED`, del servicio de rutas y de optimización.
  - **Tope diario por organización** (M2, revisión de seguridad 2026-11-10): "Calcular km", "Sugerir orden" y el buscador (`location/suggest` + `geocoding/search`) tienen un tope diario por organización. Al superarlo, la misma respuesta: 503 con `GEOCODER_QUOTA_EXCEEDED` o `ROUTING_QUOTA_EXCEEDED`, `retry_after` (segundos) y el mensaje "…no está disponible, intente mañana". El front lo trata igual que la cuota del proveedor. Ver "Nuevos *rate limiters*".
- Fechas en ISO 8601 UTC. Coordenadas en grados decimales, `latitude` y `longitude`, en ese orden y con nombre; nunca un arreglo `[lng, lat]` en la API propia.
- Ningún endpoint devuelve la clave de ORS ni datos crudos del proveedor (FR-021).

**Quién es quién**: igual que en la 012.
- **Programadora** es la organización que programa: el Gestor en el flujo directo y el Subgestor en la cadena y la delegada, o su transportador autorizado.
- **Dueña** es la organización dueña de la sede.
- **Gestor de la cadena** solo lee.
- **Generador** no usa estos endpoints, salvo la ubicación de sus propias sedes como dueño.

Objeto **`location`** reutilizado en todas las respuestas:

```json
{ "status": "CONFIRMED", "latitude": 4.6533816, "longitude": -74.0836333 }
```

- `status`: `NONE` | `PENDING` | `CONFIRMED`.
- `latitude` y `longitude` solo vienen con `status = CONFIRMED`; en los otros casos son `null`. La excepción es el panel de pendientes, donde una sede `PENDING` puede traer `suggested` (abajo).

## Ubicación de sedes

### GET `/branches/{branch}/location`

Panel de ubicación (US1).
- **Permiso**: dueña con `branches.read`, o programadora autorizada (`BranchLocationPolicy::manageAsScheduler`, research R6.2). Cualquier otro actor: **404**.

```json
{
  "data": {
    "branch_id": 140,
    "address": "Cl 80 # 70-15", "municipality": { "id": 1, "name": "Bogotá D.C." }, "department": { "id": 11, "name": "Bogotá D.C." },
    "location": { "status": "PENDING", "latitude": 4.6901, "longitude": -74.0812 },
    "is_previous_location": true,
    "suggested": { "latitude": 4.6912345, "longitude": -74.0823456, "suggested_at": "2026-11-11T14:00:00Z", "status": "FOUND", "precision": "STREET", "approximate": false },
    "source": "MANUAL",
    "confirmed": { "at": "2026-11-01T10:00:00Z", "by": { "id": 33, "name": "Ana Ruiz" }, "organization": { "id": 77, "legal_name": "Clínica Norte" }, "by_owner": true },
    "municipality_center": { "latitude": 4.7110, "longitude": -74.0721 },
    "location_version": 3,
    "can_confirm": true, "can_suggest": true,
    "blocked_reason": null,
    "attribution": "Búsqueda: © colaboradores de OpenStreetMap (Nominatim)"
  }
}
```

- En el panel, `location` con `status: "PENDING"` muestra lat/lng **solo** si `is_previous_location: true`, es decir, la ubicación anterior a un cambio de dirección (US1-4). Se presenta como "ubicación anterior, no vigente". Esta es la única excepción a la regla del objeto `location`, y vale solo para este panel y solo para quien puede confirmar.
- `confirmed.by` (nombre de la persona) se envía solo a la dueña. Es minimización (Ley 1581).
- `confirmed.organization` (M1, revisión de seguridad 2026-11-10) se envía solo a la dueña, al staff de EcoLink o cuando quien consulta es la misma organización que confirmó. Al resto de programadoras **no** se le envía la clave `organization` (revelaría qué otra organización atiende al mismo Generador): solo `at` y `by_owner` (booleano). El front no debe asumir que `organization` existe.
- `municipality_center` es `null` si no se pudo obtener; el mapa centra entonces en `NEXT_PUBLIC_MAP_DEFAULT_CENTER`.
- `can_confirm: false` + `blocked_reason: "LOCATION_CONFIRMED_BY_OWNER"` para la programadora cuando la dueña confirmó (prevalece, FR-006).

### POST `/branches/{branch}/location/suggest`

Pide una sugerencia para la dirección **guardada** de la sede (US1-1, US1-3).
- **Permiso**: el mismo de `confirm`. Throttle `geocoding-suggest`: 10 por minuto por usuario.
- Es sincrónico; pasa por el throttle global de 1 consulta por segundo (research R3).

Petición: `{ "expected_location_version": 3 }`

**200**:

```json
{
  "data": {
    "candidates": [
      { "latitude": 4.6912345, "longitude": -74.0823456, "label": "Calle 80, Engativá, Bogotá", "precision": "STREET", "approximate": false },
      { "latitude": 4.6890000, "longitude": -74.0790000, "label": "Calle 80, Barrios Unidos, Bogotá", "precision": "STREET", "approximate": false }
    ],
    "location": { "status": "PENDING", "latitude": null, "longitude": null },
    "suggested": { "latitude": 4.6912345, "longitude": -74.0823456, "suggested_at": "…", "status": "FOUND", "precision": "STREET", "approximate": false },
    "warnings": [ { "code": "FAR_FROM_MUNICIPALITY", "distance_km": 63.2, "message": "El punto está a 63 km de Bogotá D.C." } ],
    "location_version": 4
  }
}
```

- `from_cache` ya **no** se envía (B4, revisión de seguridad 2026-11-10): queda solo en los logs del servidor.

- El primer candidato queda en `suggested_*`. Una sede `NONE` pasa a `PENDING`. Una `CONFIRMED` **no cambia de estado**: la sugerencia se ofrece como alternativa y la ubicación confirmada sigue vigente hasta que alguien confirme otra.
- Sin resultado: `candidates: []`, `suggested.status: "NOT_FOUND"` y estado sin cambios. La pantalla centra en `municipality_center` para marcar a mano (US1-3).
- `label` es el `display_name` del proveedor, recortado. No se guarda.
- `precision` (hallazgo web 2026-11-10), en cada candidato y en `suggested`: `ADDRESS` (casa o edificio), `STREET` (calle), `NEIGHBOURHOOD` (barrio, localidad, vereda) o `MUNICIPALITY` (solo el centro del municipio o de la ciudad); `null` si el proveedor no lo informa o la sugerencia es anterior al campo. Con Nominatim sale de `addresstype`, luego `category`/`class`, luego `type` y por último `place_rank`; sin ninguno de esos datos se asume `MUNICIPALITY`. `approximate` es `true` solo con `MUNICIPALITY`: la sugerencia sigue siendo `FOUND` y se muestra como referencia, pero la UI debe pedir mover el punto. La sede **nunca** se confirma sola (SC-006); la confirmación sigue siendo manual. `suggested.precision` se guarda en `branches.location_suggestion_precision` y se limpia al cambiar la dirección.
- **409**: `expected_location_version` desactualizado `{message, location_version}`; o `LOCATION_CONFIRMED_BY_OWNER` para la programadora.
- **422**: la sede no tiene dirección o municipio (`address`).
- **503**: `GEOCODER_UNAVAILABLE`, `GEOCODER_QUOTA_EXCEEDED` o `GEOCODER_BUSY`. El panel sigue permitiendo marcar a mano.

### POST `/branches/{branch}/location/confirm`

Confirma un punto (US1-2, FR-002, FR-006, FR-007). **Única vía hacia `CONFIRMED`** (SC-006).

```json
{ "expected_location_version": 4, "latitude": 4.6915, "longitude": -74.0819, "acknowledge_warnings": false }
```

- **Permiso**:
  - dueña: `branches.update` + misma organización, o staff;
  - programadora: `manageAsScheduler` (`transport_schedules.update`, sede de un Generador con alguna solicitud que pueda programar, research R6.2), y solo si la dueña no la confirmó (si no, **409** `LOCATION_CONFIRMED_BY_OWNER`).
  - Cualquier otro: **404**.
- **Solo escribe la ubicación**: `latitude`, `longitude`, `location_status`, `location_source` (lo determina el servidor: `SUGGESTED` si coincide con `suggested_*` y `MANUAL` si no), `location_confirmed_by`, `location_confirmed_by_organization_id`, `location_confirmed_at` y `location_version`. Cualquier otro campo del cuerpo se ignora.
- **422**:
  - `latitude`/`longitude` fuera de rango o no numéricos;
  - `location` con `warnings[]` (`OUTSIDE_COLOMBIA`, `FAR_FROM_MUNICIPALITY`, `MUNICIPALITY_DISTANCE_UNVERIFIED`) cuando `acknowledge_warnings` no es `true`. El front muestra las advertencias y reenvía con `true`.
- **409**: versión desactualizada, o `LOCATION_CONFIRMED_BY_OWNER`.
- **200**: `{ data: <igual que GET /location> }`.
- **No depende de ningún servicio externo**: la referencia del municipio sale de la caché y, si no está, se omite esa advertencia con `MUNICIPALITY_DISTANCE_UNVERIFIED`. Con todo caído, se confirma igual.
- **429**: throttle `branch-location-confirm`, 20 por minuto por usuario (M3, revisión de seguridad 2026-11-10).
- Efecto en recorridos: los recorridos `BOR`, `CONF` o `EJEC` que tienen esta sede como base, recolección o planta despachan el recálculo de km (job, sin subir su versión; research R4). Los de **otras** organizaciones (no la que confirmó) quedan marcados con `branch_location_changed_at` y el aviso `BRANCH_LOCATION_CHANGED` en su detalle (ver "Cambios en `GET /collection-routes/{id}`").

### POST `/geocoding/search`

Sugerencia sin sede, para el formulario de **crear** sede (US1).
- **Permiso**: `branches.create` o `branches.update`.
- Throttle `geocoding-suggest` (por usuario, por organización y tope diario por organización) y el mismo throttle global.

```json
{ "address": "Cl 80 # 70-15", "municipality_id": 1, "department_id": 11 }
```

- **200**: `{ data: { candidates: [...], municipality_center, warnings: [] } }`. Cada candidato trae `precision` y `approximate` (ver `suggest`).
- **422**: falta `address` o `municipality_id`, o el municipio no existe.
- **503**: códigos `GEOCODER_*`.

### `POST /branches` y `PUT /branches/{branch}` (ajustados)

- `POST /branches` acepta `location` opcional: `{ latitude, longitude, acknowledge_warnings }`. Si viene, la sede nace `CONFIRMED` con el creador como confirmador, y se aplican las mismas validaciones y advertencias de `confirm` (422 `location.*`). Si no viene, la sede nace `NONE` y se despacha la sugerencia en cola.
- `PUT /branches/{branch}`: si cambia `address`, `municipality_id`, `department_id` o `locality_id` (FR-004), una sede `CONFIRMED` pasa a `PENDING` (conserva el punto como anterior), `location_version` +1 y se despacha la sugerencia nueva en cola. La respuesta suma `location` y `location_reset: true|false`. `latitude`/`longitude` **no** se aceptan en este endpoint; si vienen, se ignoran.
- `GET /branches` y `GET /branches/{branch}` suman `location` (objeto estándar) para quien ya ve la sede.

### GET `/branches/location-review`

Listado de sedes por confirmar (US6-2).

| Parámetro | Valores |
|---|---|
| `scope` | `own` (por defecto): sedes de la organización del actor (`branches.read`). `schedulable`: sedes de Generadores clientes que el actor puede confirmar (`manageAsScheduler`; LOGÍSTICA y ADMINISTRADOR con `transport_schedules.update`). Staff: `organization_id` opcional. |
| `status[]` | `NONE`, `PENDING`, `CONFIRMED` (por defecto `NONE` y `PENDING`). |
| `department_id`, `municipality_id`, `search` (nombre o dirección), `page`, `per_page` (≤ 50) | |

```json
{
  "data": [
    { "id": 140, "name": "Sede Calle 80", "address": "Cl 80 # 70-15",
      "municipality": { "id": 1, "name": "Bogotá D.C." },
      "organization": { "id": 77, "legal_name": "Clínica Norte" },
      "location": { "status": "PENDING", "latitude": null, "longitude": null },
      "suggested": { "latitude": 4.6912345, "longitude": -74.0823456, "status": "FOUND", "suggested_at": "…", "precision": "MUNICIPALITY", "approximate": true },
      "pending_requests_count": 2,
      "can_confirm": true, "blocked_reason": null, "location_version": 4 }
  ],
  "meta": { "current_page": 1, "last_page": 3, "total": 61 },
  "counts": { "NONE": 12, "PENDING": 49, "CONFIRMED": 210 },
  "facets": { "departments": [ { "id": 11, "name": "Bogotá D.C." } ], "municipalities": [ { "id": 1, "name": "Bogotá D.C.", "department_id": 11 } ] }
}
```

- Con `scope=schedulable`, `organization` trae solo `id` y `legal_name` (dato que la programadora ya ve en pendientes), y `pending_requests_count` cuenta solo las solicitudes que esa organización puede programar **y que tienen residuos sin programar** (hallazgo D 2026-11-10: mismo criterio de `pending-items`; una solicitud con todos sus residuos en un recorrido activo no cuenta).
- **403**: `scope=schedulable` sin `transport_schedules.update`.
- `facets` (hallazgo web 2026-11-10; igual que `facets` de `pending-items` en la 012, porque LOGÍSTICA no tiene `geography.read`): `{ "departments": [{ "id", "name" }], "municipalities": [{ "id", "name", "department_id" }] }`, ordenados por nombre. Se calculan sobre **todas** las sedes del alcance que el actor puede ver (`own` o `schedulable`, con la misma regla de autorización del listado), **sin paginar y sin aplicar** `status[]`, `department_id`, `municipality_id` ni `search` (las opciones no se colapsan al escoger una). El departamento sale de la sede o de su municipio.

### Lote de sugerencias (FR-005, US6-1)

#### POST `/branches/location-suggestions/batches`

```json
{ "organization_id": null, "include_not_found": false }
```

- **Permiso**: staff de EcoLink (`organization_id` opcional; null = todas) o ADMINISTRADOR con `branches.update` (siempre su organización; un `organization_id` ajeno da 422).
- **202**: `{ data: <batch> }`.
- **409**: ya hay un lote activo para ese alcance, `{ message, data: <batch activo> }`.
- **422**: `total = 0` ("No hay sedes sin ubicación").

#### GET `/branches/location-suggestions/batches/active`

Hallazgo web 2026-11-10: el lote **activo** (`QUEUED`, `RUNNING` o `PAUSED_RATE_LIMITED`) del alcance del actor, para retomar el *polling* al recargar la página.
- **Permiso y alcance**: los mismos del `POST`. Staff: `?organization_id=` opcional (ausente = el lote global de todas las organizaciones). ADMINISTRADOR con `branches.update`: siempre su organización; un `organization_id` ajeno da **422**. Sin permiso, **403**.
- **200**: `{ data: <batch> }` con la misma forma del `POST` y del `GET /{batch}`, o `{ data: null }` si no hay lote activo.

#### GET `/branches/location-suggestions/batches/{batch}`

Progreso, consultado con *polling* cada 3 s. Mismo permiso que el que lo lanzó: misma organización o staff.

```json
{
  "data": {
    "id": 5, "status": "RUNNING", "organization_id": 31,
    "total": 120, "processed": 47, "found": 30, "not_found": 15, "failed": 2, "cache_hits": 6,
    "estimated_seconds_left": 85,
    "message": null, "started_at": "…", "finished_at": null
  }
}
```

- `status`: `QUEUED`, `RUNNING`, `PAUSED_RATE_LIMITED`, `DONE`, `FAILED` o `CANCELLED`.
- `estimated_seconds_left` = (`total` − `processed`) × 1,1 s.

#### POST `/branches/location-suggestions/batches/{batch}/cancel`

Detiene el lote: el siguiente bloque no se despacha. **200**: `{ data: <batch> }`.

## Recorridos: km reales

### Cambios en `GET /collection-routes/{id}` (vista completa, programadora)

Se agregan campos; ninguno existente cambia de forma.

```json
{
  "collection_route": {
    "...": "campos de la 012",
    "start_branch": { "id": 20, "name": "Base Fontibón", "location": { "status": "CONFIRMED", "latitude": 4.6782, "longitude": -74.1469 } },
    "return_leg_km": 8.4, "return_leg_km_source": "CALCULATED", "return_leg_duration_seconds": 960,
    "return_leg_geometry": "_p~iF~ps|U_ulLnnqC_mqNvxq`@",
    "total_km": 42.5, "km_is_partial": false, "total_duration_seconds": 5400,
    "km_calculation": {
      "status": "DONE", "requested_at": "…", "finished_at": "…", "message": null,
      "attribution": "Rutas: © openrouteservice.org by HeiGIT | datos © colaboradores de OpenStreetMap"
    },
    "capabilities": { "routing": true, "routing_reason": null, "optimization": true, "suggest_order": true, "suggest_order_reason": null },
    "missing_locations": [
      { "branch_id": 155, "name": "Sede Chía", "role": "PICKUP", "stop_id": 903, "location_status": "PENDING", "can_confirm": true }
    ],
    "stops": [
      {
        "...": "campos de la 012",
        "leg_km": 12.5, "leg_km_source": "CALCULATED", "leg_duration_seconds": 1500,
        "leg_geometry": "a~l~Fjk~uOwHJy@P",
        "branch": { "id": 140, "name": "Sede Calle 80", "address": "…", "locality": { "id": 11, "name": "Suba" },
                    "location": { "status": "CONFIRMED", "latitude": 4.6915, "longitude": -74.0819 } }
      },
      {
        "stop_type": "UNLOAD",
        "leg_km": null, "leg_km_source": null, "leg_duration_seconds": null, "leg_geometry": null,
        "unload_branch": { "id": 55, "name": "Planta Mosquera", "organization_id": 31,
                           "location": { "status": "NONE", "latitude": null, "longitude": null } }
      }
    ]
  }
}
```

- `branch_location_changed_at` (M3, revisión de seguridad 2026-11-10): fecha ISO de la última vez que **otra** organización (la dueña de la sede, otra programadora o el staff) confirmó la ubicación de una sede del recorrido (base, recolección o planta) y por eso se recalcularon sus km sin subir la versión; `null` si nunca pasó. Mientras no sea `null`, `warnings[]` trae además:
  ```json
  { "code": "BRANCH_LOCATION_CHANGED", "at": "2026-11-10T15:30:00.000000Z", "message": "La ubicación de una sede cambió; km recalculados (10/11/2026 10:30)." }
  ```
  La marca no se borra sola (ver pendiente en el informe de la revisión). Si confirma la misma organización del recorrido, no se marca. No va en la vista de solo lectura del Gestor de la cadena.
- `leg_geometry` y `return_leg_geometry`: polyline5. El front la decodifica; un tramo sin geometría se dibuja como recta punteada si ambos extremos tienen coordenada.
- `missing_locations[]`: sedes del recorrido sin ubicación confirmada (FR-011), con `role` = `START`, `PICKUP` o `UNLOAD`, y `can_confirm` según `BranchLocationPolicy`. El front ofrece "Confirmar ubicación" cuando `can_confirm`.
- `capabilities`:
  - `routing` y `optimization` son `false` sin clave o con el circuit breaker abierto (research R10);
  - `routing_reason` (hallazgo web 2026-11-10), como `suggest_order_reason`: `NOT_CONFIGURED` o `QUOTA_EXCEEDED` cuando `routing` es `false`; o, con `routing: true`, `UNAVAILABLE` / `QUOTA_EXCEEDED` si la última corrida del cálculo de **este** recorrido terminó así (caída del servicio, cuota del proveedor o tope diario de la organización; se puede reintentar "Calcular km"); `null` si no hay problema;
  - `suggest_order` es `false` también si el estado no es `BOR`/`CONF` o si el servicio es exclusivo, con `suggest_order_reason` (`STATUS`, `EXCLUSIVE_SERVICE`, `NOT_CONFIGURED`, `QUOTA_EXCEEDED`).
- **Vista de solo lectura del Gestor de la cadena** (`read_only: true`): sus recolecciones y sus plantas suman `location` (solo confirmadas). **No** se agregan `start_branch`, `leg_*`, `return_leg_*`, `km_calculation`, `missing_locations` ni `capabilities`: sin base, sin línea y sin km (research R7).
- **Generador**: sin cambios en ninguna respuesta.

### Cambios en `POST /collection-routes` y `PUT /collection-routes/{id}`

Por parada:

```json
{ "stop_type": "PICKUP", "transport_schedule_id": 3301, "...": "…", "leg_km": 12.5, "leg_km_source": "MANUAL" }
```

Y en la cabecera: `"return_leg_km": 8, "return_leg_km_source": "CALCULATED"`.

- `leg_km_source` / `return_leg_km_source`: `MANUAL` | `CALCULATED`, opcional.
  - `MANUAL` guarda el `leg_km` enviado (puede ser `null` para dejarlo vacío a propósito).
  - `CALCULATED` **ignora** `leg_km`: el servidor conserva el calculado si el tramo no cambió, o lo vacía y lo recalcula.
  - **Sin el campo** (compatibilidad): un `leg_km` distinto del guardado se trata como `MANUAL`; uno igual o ausente conserva el origen actual.
- Validación: `Rule::in(['MANUAL','CALCULATED'])`; `leg_km` numérico de 0 a 100.000, como en la 012.
- **Respuesta** (201 o 200), además de lo de la 012: `km_calculation.status` = `PENDING` si se despachó el cálculo. Los tramos por recalcular vienen con `leg_km: null` y `leg_km_source: null`.
- Concurrencia, 409 y 422: sin cambios respecto a la 012. **El guardado nunca devuelve 503**: el cálculo va en cola.

### Cambios en `POST /collection-routes/{id}/confirm`

Igual que en la 012. Después del commit despacha el cálculo de km y suma `km_calculation` a la respuesta. **Nunca** falla por el servicio de rutas (FR-009, SC-004).

### POST `/collection-routes/{id}/km`

"Calcular km" (US2, FR-009).
- **Permiso**: `manage` (programadora, `transport_schedules.update`).

```json
{ "expected_version": 5, "reset_manual_stop_ids": [903], "reset_manual_return_leg": false }
```

- `reset_manual_stop_ids` / `reset_manual_return_leg`: tramos `MANUAL` que el usuario pide **recalcular** (FR-010, "salvo que el usuario pida recalcular ese tramo"). Pasan a `CALCULATED` pendiente. Si hay alguno, es una edición del usuario: **sube `version`**. Sin resets, la versión no cambia.
- Además vacía y recalcula los `CALCULATED` cuya firma cambió y los que quedaron sin km por un fallo anterior.
- Estado: `BOR`, `CONF` o `EJEC`. En `FIN` o `CANC`: 422 `status` ("Un recorrido finalizado no recalcula km").
- **202**: `{ collection_route }` (vista completa, con `km_calculation.status = "PENDING"`).
- **200**: `{ collection_route }` con `km_calculation.status = "DONE"` o `"PARTIAL"` si no hay nada calculable (todo manual, o faltan coordenadas). `missing_locations` dice qué falta.
- **409**: versión.
- **503** `ROUTING_NOT_CONFIGURED` / `ROUTING_QUOTA_EXCEEDED`: sin clave o con el circuit breaker abierto, se responde enseguida y no se encola. También `ROUTING_QUOTA_EXCEEDED` al superar el tope diario de la organización (150). Una caída que ocurre durante el job no es 503: queda en `km_calculation.status`.

### GET `/collection-routes/{id}/km`

Endpoint liviano para el *polling* del editor (research R4). Mismo permiso que `show` en la vista completa. El Gestor de la cadena recibe 403: no ve km.

```json
{
  "data": {
    "version": 5,
    "km_calculation": { "status": "DONE", "finished_at": "…", "message": null },
    "total_km": 42.5, "km_is_partial": false, "total_duration_seconds": 5400,
    "return_leg": { "km": 8.4, "source": "CALCULATED", "duration_seconds": 960, "geometry": "…" },
    "legs": [ { "stop_id": 901, "km": 12.5, "source": "CALCULATED", "duration_seconds": 1500, "geometry": "…" } ],
    "missing_locations": [ ]
  }
}
```

`version` permite al front saber si su estado local corresponde: si difiere de la suya, no aplica los tramos y avisa "el recorrido cambió, recargue".

## Recorridos: "Sugerir orden"

### POST `/collection-routes/{id}/suggest-order`

US4, FR-016 a FR-019. **No guarda nada.**
- **Permiso**: `manage` (programadora). Throttle `route-optimization`: 6 por minuto por usuario.

```json
{ "expected_version": 5, "exclude_missing_locations": true }
```

**200**:

```json
{
  "proposal": {
    "based_on_version": 5,
    "stops": [
      { "stop_type": "PICKUP", "transport_schedule_id": 3305, "stop_id": 907 },
      { "stop_type": "PICKUP", "transport_schedule_id": 3301, "stop_id": 901 },
      { "stop_type": "UNLOAD", "id": 905, "unload_branch_id": 55 },
      { "stop_type": "PICKUP", "transport_schedule_id": 3310, "stop_id": 912 },
      { "stop_type": "UNLOAD", "id": null, "unload_branch_id": 55, "is_new": true },
      { "stop_type": "PICKUP", "transport_schedule_id": 3320, "stop_id": 920, "excluded": true }
    ],
    "km_current": 61.3, "km_proposed": 44.8, "km_difference": -16.5,
    "duration_current_seconds": 9100, "duration_proposed_seconds": 7300,
    "compared_stops_count": 7,
    "issues": [
      { "code": "WINDOW_LATE", "transport_schedule_id": 3310, "stop_id": 912,
        "eta": "2026-11-12T16:40:00Z", "window_end": "2026-11-12T16:00:00Z",
        "message": "Llegaría a las 11:40, después de su franja (hasta las 11:00)." },
      { "code": "CAPACITY_NOT_VERIFIED_M3", "transport_schedule_id": 3301, "stop_id": 901, "message": "Sin dato de volumen: no se verificó la capacidad en m³." },
      { "code": "EXCLUDED_PICKUP_WITHOUT_LOCATION", "transport_schedule_id": 3320, "stop_id": 920, "branch_id": 160, "message": "La sede no tiene ubicación confirmada; queda al final." }
    ],
    "unload_changes": [ { "unload_branch_id": 55, "visits_current": 1, "visits_proposed": 2 } ],
    "attribution": "Rutas y optimización: © openrouteservice.org by HeiGIT | datos © colaboradores de OpenStreetMap"
  }
}
```

- `proposal.stops` usa el **formato del `PUT`**: la recolección existente con su `transport_schedule_id` y el descargue existente con su `id`. Un descargue nuevo trae `id: null` e `is_new: true`. Las excluidas van al final con `excluded: true` (FR-018). `stop_id` es solo para la UI, que resalta y empareja con su estado local.
- Para **aceptar**, el front reordena su estado local con este arreglo, conservando los residuos, las franjas y los km `MANUAL` que ya tiene, y luego guarda con `PUT /collection-routes/{id}` (`expected_version = based_on_version`). En `CONF` es una reprogramación (FR-019).
- `km_current` y `km_proposed` se calculan sobre las mismas paradas incluidas, de la base a la base (`compared_stops_count`).
- **Comparación de km** (corrección de `/code-review`, 2026-11-10): `km_proposed` y la duración propuesta salen de la respuesta del optimizador (`summary`), sin consultas Directions adicionales. `km_current` sale de los km guardados del recorrido. Por eso los tres valores `km_*` pueden venir en `null`, y se agrega `km_comparison: { "available": bool, "message": string | null }`. Con `available: false`, la UI muestra `message` en vez de los km; por ejemplo, cuando hay paradas sin asignar o km actuales incompletos. Un km nulo se muestra como "—".
- **Códigos de `issues`**:
  - `WINDOW_LATE`;
  - `CAPACITY_EXCEEDED_KG` y `CAPACITY_EXCEEDED_M3`;
  - `CAPACITY_NOT_VERIFIED_KG` y `CAPACITY_NOT_VERIFIED_M3`;
  - `UNASSIGNED_BY_OPTIMIZER`: el optimizador no pudo ubicarla cumpliendo ventanas y capacidad; queda al final, seguida de su descargue;
  - `EXCLUDED_PICKUP_WITHOUT_LOCATION`, `EXCLUDED_NO_UNLOAD_ASSIGNED` y `EXCLUDED_PLANT_WITHOUT_LOCATION`.

  Con `issues`, la propuesta **igual se puede aceptar** (US4-4).
- **422** (no se propone nada; US4-5 y US4-6):

  | `errors` clave | Código | Mensaje |
  |---|---|---|
  | `status` | `STATUS` | "Sugerir orden solo aplica a recorridos en Borrador o Confirmado." |
  | `stops` | `EXCLUSIVE_SERVICE` | "Un servicio exclusivo tiene un orden fijo: no aplica Sugerir orden." |
  | `stops` | `TOO_MANY_STOPS` | "Sugerir orden admite hasta 50 recolecciones con ubicación (este recorrido tiene N)." |
  | `stops` | `NOTHING_TO_OPTIMIZE` | "Hacen falta al menos 2 recolecciones con ubicación confirmada." |
  | `start_branch_id` | `BASE_WITHOUT_LOCATION` | "Confirme la ubicación de la base para sugerir un orden." |
  | `stops` | `MISSING_LOCATIONS` | Solo con `exclude_missing_locations: false`, con la lista de sedes. |
  | `stops` | `UNROUTABLE_POINT` | "No se encontró una vía cerca de la sede X; revise su ubicación." |

  Forma: `{ message, code, errors: { <clave>: [mensaje] }, missing_locations? }`.
- **409**: `expected_version` ≠ `version` → `{ message, collection_route }`. Típicamente, el editor tiene una versión vieja.
- **503**: `ROUTING_UNAVAILABLE`, `ROUTING_QUOTA_EXCEEDED` o `ROUTING_NOT_CONFIGURED`. "El servicio de optimización no está disponible; puede seguir ordenando a mano." `ROUTING_QUOTA_EXCEEDED` también al superar el tope diario de la organización (40).
- **Tiempo**: menos de 15 s para 50 recolecciones (SC-003). Timeouts: 12 s para la optimización y 8 s por consulta de rutas.

## Pendientes en el mapa (US5, FR-013)

### Cambios en `GET /collection-routes/pending-items`

- Cada fila suma `branch.location` (objeto estándar) y, si la sede está `PENDING`, `branch.suggested: { latitude, longitude }` (se dibuja como "por confirmar").
- Filtro nuevo `service_request_ids[]` (≤ 200): trae el detalle (con ítems) de las solicitudes seleccionadas en el mapa para "Agregar a recorrido". Respeta `schedulableBy` como siempre; los ids que no le tocan se ignoran.

### GET `/collection-routes/pending-items/map`

Puntos livianos de **todas** las pendientes que le toca programar a la organización, sin paginar, para la vista de mapa.
- **Permiso y filtros**: los mismos de `pending-items` (`department_id`, `municipality_id`, `locality_id`, `search`; US5-3).

```json
{
  "data": {
    "points": [
      { "service_request_id": 812, "request_code": "SOL-2026-0812", "branch_id": 140, "branch_name": "Sede Calle 80",
        "generator": { "id": 77, "legal_name": "Clínica Norte" },
        "latitude": 4.6915, "longitude": -74.0819, "location_status": "CONFIRMED",
        "unscheduled_items_count": 2, "requested_collection_date": "2026-11-12", "is_exclusive_service": false }
    ],
    "without_location": [
      { "service_request_id": 830, "request_code": "SOL-2026-0830", "branch_id": 160, "branch_name": "Sede Chía",
        "location_status": "NONE", "can_confirm": true }
    ],
    "truncated": false, "limit": 1000
  }
}
```

- `points`: sedes `CONFIRMED`, y `PENDING` con su punto sugerido (`location_status: "PENDING"`; el mapa lo dibuja con marcador hueco y la leyenda "ubicación por confirmar"). Ver la decisión pendiente P6 de `plan.md`.
- `without_location`: el resto (US5-1, "las sin ubicación se listan aparte").
- `truncated: true` si hay más de `limit` (1000). El front pide usar filtros.
- **Selección por área**: se resuelve en el navegador (punto en polígono sobre `points`). Luego el front pide `pending-items?service_request_ids[]=…` y usa el flujo de la 012 para "Agregar a recorrido nuevo o existente". No hay endpoint de selección en el servidor.
- **403**: igual que `pending-items`.

## Resumen de permisos

| Endpoint | Quién |
|---|---|
| `GET /branches/{id}/location` | dueña (`branches.read`) o programadora autorizada (R6.2); el resto, 404 |
| `POST …/location/suggest`, `POST …/location/confirm` | dueña (`branches.update`) o programadora autorizada (`transport_schedules.update` + solicitud programable en la sede), salvo que la dueña la haya confirmado (409) |
| `POST /geocoding/search` | `branches.create` o `branches.update` |
| `GET /branches/location-review` | `scope=own`: `branches.read`; `scope=schedulable`: `transport_schedules.update` |
| `POST/GET …/location-suggestions/batches` | staff, o ADMINISTRADOR con `branches.update` (su organización) |
| `GET/POST /collection-routes/{id}/km` | programadora (`view` / `manage`) |
| `POST /collection-routes/{id}/suggest-order` | programadora (`manage`) |
| `GET /collection-routes/pending-items/map` | igual que `pending-items` |

## Nuevos *rate limiters* (`AppServiceProvider`)

| Nombre | Límite | Uso |
|---|---|---|
| `geocoding-suggest` | 10 por minuto por usuario; 30 por minuto por organización (B1); **300 al día por organización** (M2) | `location/suggest` y `geocoding/search` |
| `route-optimization` | 6 por minuto por usuario; **40 al día por organización** (M2) | `suggest-order` |
| `route-km` | 12 por minuto por usuario; **150 al día por organización** (M2) | `POST /collection-routes/{id}/km` |
| `branch-location-confirm` | 20 por minuto por usuario (M3) | `POST /branches/{branch}/location/confirm` |

Los límites por minuto dan **429** de Laravel, distinto del 503 por cuota del proveedor. Los **diarios por organización** (revisión de seguridad 2026-11-10) dan el **503** de cuota (`GEOCODER_QUOTA_EXCEEDED` / `ROUTING_QUOTA_EXCEEDED`, `retry_after`, "intente mañana"), igual que la cuota del proveedor (FR-022). Ventana de 24 h desde la primera consulta del día.

Además, el cálculo de km **en cola** (guardar, confirmar, recálculo por ubicación) tiene un tope de **400 al día por organización**: al superarlo, el job no llama al proveedor y deja `km_calculation.status = "QUOTA_EXCEEDED"` con el mismo mensaje; los km existentes no cambian.

Todos los valores son configurables (`GEO_DAILY_*`, `GEO_GEOCODING_PER_MINUTE_PER_ORG`, `GEO_CONFIRM_PER_MINUTE` en `.env`).

**Colas** (B1): los km van a `geo-routing`; las sugerencias de ubicación (individuales y lotes), a `geo-geocode`. El worker procesa `--queue=geo-routing,geo-geocode,default`.
