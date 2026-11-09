# API Contract: Spec 012

Prefijo `/api/admin`. Auth Sanctum. Errores de validación: 422 `{message, errors}`; conflicto de versión: 409 `{message, collection_route}`; sin permiso o sin acceso: 403. Fechas en ISO 8601 UTC; `date` en `Y-m-d` interpretado en America/Bogota.

**Quién es quién** en este contrato:
- **Programadora**: la organización dueña del recorrido (`transport_routes.organization_id`): el Gestor en el flujo directo, el Subgestor en la cadena y la delegada, o un transportador autorizado **por esa misma organización** (Modalidad 3, D3; uno autorizado solo por el Gestor no programa solicitudes de cadena). Usuarios ADMINISTRADOR o LOGÍSTICA (permisos `transport_schedules.*`). Platform staff puede todo, con `organization_id` explícito.
- **Gestor de la cadena**: solo lectura (`transport_schedules.read`), vista filtrada (research R3).
- **Generador**: no usa estos endpoints (403 / lista vacía); ve sus recolecciones en `GET /service-requests/{id}`.

## Nuevos: `/collection-routes`

### GET `/collection-routes/board?date=YYYY-MM-DD[&organization_id=]`

Tablero del día (US2). Solo programadora. Una consulta de vehículos y una de recorridos (totales precalculados).

```json
{
  "date": "2026-11-12",
  "vehicles": [
    {
      "id": 4, "plate_number": "TSX123", "vehicle_type": { "id": 2, "name": "Camión" },
      "operational_status": "ACTIVE", "is_assignable": true,
      "capacity_kg": 1000, "capacity_m3": 10,
      "routes": [
        {
          "id": 51, "route_code": "RUTA-31-AB12CD34", "status": { "code": "CONF", "name": "Confirmada" },
          "departure_at": "2026-11-12T12:00:00Z", "planned_end_at": "2026-11-12T17:00:00Z",
          "pickup_count": 6, "unload_count": 1,
          "total_km": 42.5, "km_is_partial": false,
          "max_load_kg": 1200, "max_load_m3": 7.4,
          "has_missing_weight": false, "has_missing_volume": true,
          "is_exclusive": false, "version": 3
        }
      ]
    }
  ],
  "pending_count": 37
}
```

- `is_assignable: false` si el vehículo está inactivo o fuera de servicio (US2-4); sigue mostrando sus recorridos.
- `capacity_*: null` = "sin capacidad registrada".

### GET `/collection-routes/pending-items`

Solicitudes con residuos sin programar que le toca programar a la organización (FR-008, FR-009). Parámetros: `department_id`, `municipality_id`, `locality_id`, `search` (código de solicitud o nombre del Generador), `page`, `per_page` (≤ 50).

```json
{
  "data": [
    {
      "id": 812, "request_code": "SOL-2026-0812", "flow_type": "CHAIN",
      "is_exclusive_service": false, "requested_collection_date": "2026-11-12",
      "scheduling_status": "PARTIAL",
      "generator": { "id": 77, "legal_name": "Clínica Norte" },
      "branch": { "id": 140, "name": "Sede Calle 80", "address": "...", "municipality": { "id": 1, "name": "Bogotá" }, "locality": { "id": 11, "name": "Suba" } },
      "gestor_organization_id": 31,
      "items": [
        { "id": 3001, "waste": { "id": 9, "name": "Biosanitarios", "code": "A4020" },
          "estimated_quantity": 120, "measurement_unit": { "code": "KG" },
          "estimated_weight_kg": 120, "estimated_volume_m3": null }
      ]
    }
  ],
  "meta": { "current_page": 1, "last_page": 2, "total": 37 },
  "facets": {
    "departments": [ { "id": 11, "name": "Bogotá D.C." }, { "id": 25, "name": "Cundinamarca" } ],
    "municipalities": [ { "id": 1, "name": "Bogotá", "department_id": 11 }, { "id": 5, "name": "Mosquera", "department_id": 25 } ],
    "localities": [ { "id": 11, "name": "Suba", "municipality_id": 1 } ]
  }
}
```

- Solo ítems `ACCEPTED` sin fila activa en `transport_schedule_items`. `gestor_organization_id` solo cuando `flow_type = CHAIN` (para elegir planta).
- `facets` (hallazgo de navegador 2026-11-09; LOGÍSTICA no tiene `geography.read`): opciones de los filtros geográficos, calculadas sobre **todas** las pendientes que le toca programar a la organización, **sin paginar y sin aplicar** `department_id`/`municipality_id`/`locality_id`/`search` (las opciones no se colapsan al escoger una). Solo valores presentes en las sedes de esas solicitudes, por nombre. El departamento sale de `branches.department_id` o del municipio. Va en esta respuesta (no en un endpoint aparte) porque comparte la consulta y la autorización del panel.

### GET `/collection-routes/unload-branches?service_request_ids[]=&service_request_ids[]=[&organization_id=]`

Sedes donde puede descargar un recorrido de la organización que programa con esas solicitudes (las recolecciones del editor). Mismo criterio que el 422 `stops.N.unload_branch_id` al guardar (`CollectionRouteEditor::unloadOrganizationIds()`, punto único):

- **Directo (Gestor)**: sus sedes.
- **Cadena (Subgestor)**: sus sedes + las del Gestor de cada solicitud CHAIN, solo con `SubgestorGestorRelationship::isActiveBetween(destinatario, Gestor)` (vínculo inactivo o borrado: no aparecen y guardar con ellas da 422).
- **Delegada**: solo las del Subgestor (usuario, 2026-11-09).
- Sin `service_request_ids`: solo las propias. Ids que no existen, no están `APPROVED` o no le toca programar a la organización se ignoran.
- Solo sedes `is_active = true`; no filtra por `branch_type` (igual que la validación).

```json
{
  "data": [
    { "id": 70, "name": "Acopio Subgestor", "address": "Cra 1 # 2-3",
      "municipality": { "id": 5, "name": "Mosquera" },
      "organization": { "id": 40, "legal_name": "Subgestor SAS" }, "is_own": true },
    { "id": 55, "name": "Planta Mosquera", "address": "…", "municipality": null,
      "organization": { "id": 31, "legal_name": "Gestor SAS" }, "is_own": false }
  ]
}
```

- Orden: propias primero, luego por nombre. Sin paginar. De la organización ajena solo `id` y `legal_name`.
- **403**: sin `transport_schedules.create`/`.update`, sin organización, u organización sin `can_transport_waste` (Generador). **422**: `organization_id` enviado por quien no es EcoLink (requerido para EcoLink); más de 150 ids.

### GET `/collection-routes/resources[?organization_id=]`

Recursos de la cabecera del editor de la organización que programa, en una sola llamada (hallazgo de navegador 2026-11-09: LOGÍSTICA no tiene `branches.read` y recibía 403 en `/branches`; los permisos del rol no cambian). Mismos criterios que valida `CollectionRouteEditor` al guardar.

```json
{
  "data": {
    "vehicles": [
      { "id": 12, "plate_number": "TSX123", "vehicle_type": { "id": 2, "name": "Furgón" },
        "operational_status": "ACTIVE", "max_load_capacity": "1000.00", "capacity_unit": "KG",
        "max_volume_m3": "10.000", "capacity_kg": 1000, "capacity_m3": 10,
        "branch_id": 60, "is_assignable": true }
    ],
    "drivers": [ { "id": 21, "person": { "id": 501, "full_name": "Luis Pérez", "document_number": "1012345678" } } ],
    "assistants": [ { "id": 21, "person": { "id": 501, "full_name": "Luis Pérez", "document_number": "1012345678" } } ],
    "start_branches": [ { "id": 60, "name": "Base Fontibón", "address": "Cl 17 # 100-20", "organization_id": 31 } ]
  }
}
```

- `vehicles`: activos (`is_active`) de la organización, por placa. Uno fuera de servicio se lista con `is_assignable: false` (el editor lo muestra "no disponible" y el guardado lo rechaza). `max_load_capacity`/`max_volume_m3` como en `/vehicles`; `capacity_kg`/`capacity_m3` convertidos (como el tablero).
- `drivers` y `assistants`: personal activo cuya persona conserva vínculo activo con la organización (`AssertsTransportPersonnelIsAssignable`), por nombre. **El modelo no distingue conductor de auxiliar**: las dos listas son el mismo conjunto; el guardado sigue impidiendo auxiliar = conductor.
- `start_branches`: sedes activas de la organización, por nombre.
- **403**: mismo criterio que `unload-branches` (sin `transport_schedules.create`/`.update`, sin organización u organización sin `can_transport_waste`, p. ej. un Generador). **422**: `organization_id` enviado por quien no es EcoLink; requerido para EcoLink.

### GET `/collection-routes?date_from=&date_to=&status=&vehicle_id=`

Lista paginada. Programadora: sus recorridos. Gestor de la cadena: los que incluyen sus solicitudes o sus plantas, con la vista de solo lectura (abajo) y `read_only: true`.

### GET `/collection-routes/{id}`

**Programadora** (vista completa):

```json
{
  "collection_route": {
    "id": 51, "route_code": "RUTA-31-AB12CD34", "version": 3, "read_only": false,
    "status": { "code": "BOR", "name": "Borrador" },
    "route_date": "2026-11-12", "departure_at": "2026-11-12T12:00:00Z", "planned_end_at": null,
    "vehicle": { "id": 4, "plate_number": "TSX123", "capacity_kg": 1000, "capacity_m3": 10 },
    "driver": { "id": 8, "person": { "full_name": "Luis Pérez", "document_type": "CC", "document_number": "..." } },
    "assistant": null,
    "start_branch": { "id": 20, "name": "Base Fontibón" },
    "return_leg_km": null, "total_km": 30.0, "km_is_partial": true,
    "is_exclusive": false,
    "stops": [
      {
        "id": 901, "stop_sequence": 1, "stop_type": "PICKUP", "execution_status": "PENDING",
        "leg_km": 12.5, "cumulative_km": 12.5,
        "transport_schedule_id": 3301, "schedule_number": "PRG-31-XYZ",
        "service_request": { "id": 812, "request_code": "SOL-2026-0812", "flow_type": "CHAIN", "is_exclusive_service": false },
        "branch": { "id": 140, "name": "Sede Calle 80", "locality": { "id": 11, "name": "Suba" } },
        "pickup_window_start": "2026-11-12T13:00:00Z", "pickup_window_end": "2026-11-12T14:00:00Z",
        "unload_stop_id": 905,
        "items": [
          { "id": 7001, "waste_service_request_item_id": 3001, "waste": { "name": "Biosanitarios" },
            "scheduled_quantity": 120, "measurement_unit": { "code": "KG" },
            "estimated_weight_kg": 120, "estimated_volume_m3": null,
            "actual_quantity": null, "actual_weight_kg": null, "actual_volume_m3": null }
        ],
        "load_after": { "kg": 120, "m3": 0, "missing_weight": false, "missing_volume": true },
        "not_collected_reason": null, "executed_at": null
      },
      {
        "id": 905, "stop_sequence": 2, "stop_type": "UNLOAD", "execution_status": "PENDING",
        "leg_km": 17.5, "cumulative_km": 30.0,
        "unload_branch": { "id": 55, "name": "Planta Mosquera", "organization_id": 31 },
        "planned_arrival_at": "2026-11-12T15:30:00Z",
        "unload_request": null,
        "load_after": { "kg": 0, "m3": 0, "missing_weight": false, "missing_volume": false }
      }
    ],
    "warnings": [
      { "code": "CAPACITY_EXCEEDED_KG", "stop_id": 903, "stop_index": 2, "message": "La carga supera la capacidad en kg (1200 de 1000)." },
      { "code": "RESOURCE_OVERLAP", "field": "transport_personnel_id", "other_route_id": 49, "stop_id": null, "stop_index": null, "message": "El conductor tiene otro recorrido que se cruza en hora." },
      { "code": "MISSING_VOLUME", "stop_id": 901, "stop_index": 0, "message": "Sin dato de volumen." }
    ]
  }
}
```

Advertencias posibles: `CAPACITY_EXCEEDED_KG`, `CAPACITY_EXCEEDED_M3`, `MISSING_WEIGHT`, `MISSING_VOLUME`, `RESOURCE_OVERLAP`, `PLANT_NOT_TREATMENT_BRANCH` (S6).

- Toda advertencia trae `stop_id` y `stop_index`. `stop_index` es la posición de la parada en `stops` **empezando en 0**, igual que los errores `stops.N` del 422. Las del recorrido completo (`RESOURCE_OVERLAP`) traen ambos en `null`. En capacidad, faltantes y `PLANT_NOT_TREATMENT_BRANCH` la parada es la recolección.
- `PLANT_NOT_TREATMENT_BRANCH` no aplica a una recolección **delegada** que descarga en una sede de la organización que programa: en la delegada la planta esperada es la del Subgestor (hallazgo de navegador 2026-11-09). En la cadena sí se advierte.

**Gestor de la cadena** (`read_only: true`): solo `id, route_code, read_only, status, route_date, departure_at, vehicle {id, plate_number, vehicle_type_id}, driver, assistant` (columnas de persona de la spec 009) y `stops` filtradas a sus recolecciones (`flow_type = CHAIN` y su `gestor_organization_id`) y sus descargues, renumeradas 1..n, con `stop_type, execution_status, branch|unload_branch, pickup_window_*|planned_arrival_at, items {waste, scheduled_quantity, measurement_unit, actual_quantity}` y `unload_request {id, request_number}`. **Sin** `version`, km, `load_after`, `warnings`, conteos, base, ni datos de otras solicitudes.

- **403**: el actor no es programadora ni Gestor con alguna parada visible; en la delegada el Gestor de referencia siempre 403 (FR-017).

### POST `/collection-routes`

Crea un recorrido en Borrador (US1). Paradas opcionales (mismo formato que `PUT`).

```json
{
  "vehicle_id": 4, "transport_personnel_id": 8, "assistant_personnel_id": null,
  "start_branch_id": 20, "departure_at": "2026-11-12T12:00:00Z", "planned_end_at": null,
  "return_leg_km": null, "observations": null,
  "stops": []
}
```

- **403**: sin `transport_schedules.create` o la organización no tiene `can_transport_waste`.
- **422**: vehículo inactivo/fuera de servicio o de otra organización (`vehicle_id`); conductor/auxiliar no asignable o iguales; base ajena (`start_branch_id`); errores de paradas como en `PUT`.
- **201**: `{ collection_route }` (vista completa).

### PUT `/collection-routes/{id}`

Reemplaza cabecera y paradas en orden (editar Borrador, reprogramar Confirmado, reasignar recurso inválido; FR-023, FR-025).

```json
{
  "expected_version": 3,
  "vehicle_id": 4, "transport_personnel_id": 8, "assistant_personnel_id": 12,
  "start_branch_id": 20, "departure_at": "2026-11-12T12:00:00Z", "planned_end_at": "2026-11-12T17:00:00Z",
  "return_leg_km": 8,
  "stops": [
    { "stop_type": "PICKUP", "transport_schedule_id": 3301,
      "service_request_id": 812,
      "items": [ { "waste_service_request_item_id": 3001, "scheduled_quantity": 120 } ],
      "pickup_window_start": "2026-11-12T13:00:00Z", "pickup_window_end": "2026-11-12T14:00:00Z",
      "leg_km": 12.5 },
    { "stop_type": "PICKUP", "service_request_id": 830,
      "items": [ { "waste_service_request_item_id": 3050, "scheduled_quantity": 2, "container_quantity": 4 } ],
      "leg_km": null },
    { "stop_type": "UNLOAD", "id": 905, "unload_branch_id": 55, "planned_arrival_at": "2026-11-12T15:30:00Z", "leg_km": 17.5 }
  ]
}
```

- El orden del array es el orden (`stop_sequence` lo asigna el servidor). Recolección existente: `transport_schedule_id`; nueva: sin él. Descargue existente: `id`. Lo que no viene se quita (Borrador: soft delete; Confirmado: `CANC` + aviso).
- `unload_stop_id` lo calcula el servidor (primer descargue posterior compatible).
- Solo en `BOR` o `CONF`; en `EJEC`/`FIN`/`CANC` → 422 `status`.
- **403**: no es la programadora (incluido el Gestor de la cadena).
- **409**: `expected_version` ≠ `version`.
- **422** (todos juntos): `stops.N.service_request_id` (no disponible para su organización: mensaje genérico T033), `stops.N.items.M.waste_service_request_item_id` (no pertenece, no aceptado, ya programado en otro recorrido o programación), `stops.N.service_request_id` duplicada en el recorrido, `stops.N.unload_branch_id` (planta no compatible), `stops` (exclusivo con otras paradas o descargue no inmediato; > 150 paradas), recursos como en `POST`. Exceso de capacidad y cruces **no** son 422 (van en `warnings`).
- **200**: `{ collection_route, notified_generators: [77, 80] }` (en Confirmado, a quién se avisó).

### POST `/collection-routes/{id}/confirm`

```json
{ "expected_version": 4 }
```

- Solo `BOR`. **422**: sin recolecciones (`stops`), recolecciones sin descargue (`stops.N.unload_stop_id`, con la lista), solicitud ya no `APPROVED` / vínculo inactivo / cartera bloqueada (`stops.N.service_request_id`), recurso inválido (`vehicle_id`, `transport_personnel_id`, `assistant_personnel_id`).
- **200**: `{ collection_route, unload_requests: [{ id, request_number, receiving_branch_id }], warnings }`. Recolecciones `BOR→CONF`, una UR por planta, correo a cada Generador.

### POST `/collection-routes/{id}/cancel`

```json
{ "expected_version": 4, "reason": "Vehículo varado." }
```

- `reason` obligatorio, 3–2000. Solo `BOR`/`CONF` (en `EJEC` → 422). Recolecciones a `CANC` (residuos a pendientes), URs `CANCELLED`, aviso a Generadores (si estaba Confirmado).

### POST `/collection-routes/{id}/start`

`{ "expected_version": 5 }`. Solo `CONF`; **422** si un recurso dejó de ser válido. **422** `stops` "El recorrido no tiene recolecciones. Agregue una o cancele el recorrido." si no queda ninguna recolección activa (no cancelada), p. ej. porque el Generador canceló la única; el recorrido sigue `CONF` (no se cancela solo). Recorrido y recolecciones a `EJEC`.

### POST `/collection-routes/{id}/stops/{stop}/collect`

```json
{ "expected_version": 6, "items": [ { "transport_schedule_item_id": 7001, "actual_quantity": 115 } ] }
```

- Solo recorrido `EJEC` y parada `PICKUP` `PENDING`; todos los ítems de la recolección deben venir; `actual_quantity` ≥ 0. Parada `COLLECTED`, programación `FIN`.

### POST `/collection-routes/{id}/stops/{stop}/not-collected`

`{ "expected_version": 6, "reason": "El Generador no estaba." }` — motivo obligatorio (3–2000). Parada `NOT_COLLECTED`, programación `CANC`, residuos a pendientes, aviso al Generador. Si un descargue queda sin recolecciones recogidas, pasa a `SKIPPED` y su UR se cancela.

### POST `/collection-routes/{id}/stops/{stop}/unload`

`{ "expected_version": 7 }`. Solo `UNLOAD` `PENDING` con todas sus recolecciones resueltas (**422** con las que faltan). Parada `UNLOADED`; la UR de la planta toma las cantidades reales.

### POST `/collection-routes/{id}/finish`

`{ "expected_version": 8 }`. **422** `stops` con las paradas sin resolver. Recorrido `FIN`; ya no se edita.

Todas las acciones: **403** si no es la programadora; **409** por versión.

## Cambiados

### `GET /service-requests` (index) y `GET /service-requests/{id}` (show)

- Campos nuevos: `scheduling_status` (`UNSCHEDULED` | `PARTIAL` | `SCHEDULED`, solo si está `APPROVED`), `unscheduled_items_count`; por ítem `is_scheduled: bool`.
- `flow_type`: visible para destinatario, Gestor y staff; **omitido para el Generador** (máscara spec 011).
- `index?schedulable=1` (hallazgo de navegador 2026-11-09, Calendario viejo): solo las solicitudes que el actor puede programar (`schedulableBy()`, la regla de `SchedulingAuthorization`: Gestor en el directo, Subgestor en la cadena y la delegada, o su transportador autorizado). El Gestor ya no ve como disponible una solicitud de cadena. Para EcoLink, `organization_id` pasa a ser la organización que programa (sin él, lista vacía). Sin el parámetro, el listado no cambia.
- `show`, solo para el Generador dueño: `collections[]`:

```json
{
  "collections": [
    { "transport_schedule_id": 3301, "date": "2026-11-12",
      "pickup_window_start": "2026-11-12T13:00:00Z", "pickup_window_end": "2026-11-12T14:00:00Z",
      "status": "CONFIRMED", "vehicle": { "plate_number": "TSX123" }, "driver": { "full_name": "Luis Pérez" },
      "items": [ { "waste_service_request_item_id": 3001, "scheduled_quantity": 120, "actual_quantity": null } ],
      "not_collected_reason": null }
  ]
}
```

  `status`: `DRAFT` no se muestra; `CONFIRMED`, `IN_ROUTE`, `COLLECTED`, `NOT_COLLECTED`, `CANCELLED`. Cada recolección suma `reception: { status, date, start_at, end_at } | null` (cita vigente de la UR de su planta) y, **solo en el flujo directo**, `plant: { name, address }`; en la cadena `plant` no viene (D9). Sin código de recorrido ni otras paradas.

### `POST /service-requests/{id}/submit`

Fija `flow_type`. `reopen` lo limpia.

### `POST /service-requests/{id}/cancel`

Si tiene recolecciones en recorridos: en `BOR`/`CONF` se quitan (programación `CANC`), en `EJEC` la parada pasa a `CANCELLED`; versión del recorrido +1; aviso a Logística de la programadora.

### `/transport-schedules` (pantallas viejas)

- `POST /`: titularidad con `SchedulingAuthorization` (quién programa según `flow_type`; Modalidad 3 desde la organización a la que le toca). Mismo 422 genérico.
- `PUT /{id}`, `POST /{id}/submit|confirm|cancel|route`: **422** `transport_schedule` si la programación es una recolección de un recorrido.
- `GET /{id}`: suma `collection_route: { id, route_code } | null`.
- `GET /` (index; hallazgo 2026-11-09, Tablero de Despacho viejo): cada fila suma `collection_route: { id, route_code } | null` (solo recorridos `TRIP`; una ruta `GROUP` da `null`). Filtro opcional `in_collection_route=0|1` (boolean, **422** si no lo es): `0` deja solo las que no están en un recorrido, `1` solo las que sí. Sin el parámetro, el listado no cambia (Calendario, listado y mapa por localidad). El Tablero de Despacho debe pedir `in_collection_route=0` (o excluir las filas con `collection_route`) para no ofrecerlas como "sin ruta asignada", ya que asignarlas da 422.

### `/transport-routes`

- `GET /`: filtra `route_kind = GROUP` (el Tablero de Despacho no ve recorridos).
- `POST /transport-schedules/{id}/route`: **422** si la ruta es `TRIP`.

### `/vehicles`

- `POST`/`PUT`: campo `max_volume_m3` (numeric, `min:0.001`, nullable). Respuestas lo incluyen.

### `/unload-requests`

- `GET /{id}`: suma `transport_route: { id, route_code, departure_at } | null` (solo para transportador y receptora) y por ítem `transport_schedule_item_id`, `origin_branch_id`, `generator_organization_id` (solo transportador, receptora, destinatario y staff).
- Estado `CANCELLED` en filtros y catálogo.
- `estimated_arrival_at` de la UR de un recorrido (R5): `planned_arrival_at` del primer descargue en esa planta; si no se indicó, `planned_end_at` del recorrido; si tampoco, `departure_at`. Nunca queda vacía.

#### Generador incluido en una UR agrupada (D4, research R16) — aislamiento entre organizaciones

- `GET /` y `GET /{id}` (y `GET /{id}/files`): la UR es visible para cada organización que sea `generator_organization_id` de alguna línea activa, desde `SUBMITTED`. Un Generador no incluido: fuera del listado y **403** en `show`.
- Vista para el Generador (presenter propio, no se filtra la respuesta completa):

| Campo | Transportador, receptora, destinatario, staff | Generador incluido |
|---|---|---|
| `items` | todas las líneas | solo las suyas, cada una con `origin_branch: { id, name }` (su propia sede; nunca la de otro Generador) |
| `origin_branch` / `origin_organization` | sede/organización de cabecera (o NULL si hay varias) | su propia sede y organización |
| `receiving_branch` | sede + organización | directo: sede (nombre, dirección) y organización; **cadena (D9): ausente** (ni nombre, ni dirección, ni organización; máscara 011) |
| `transport_route`, totales, conteo de líneas, `transport_discrepancy_notes`, `metadata`, `created_by`, `updated_by` | presentes | ausentes |
| `vehicle`, `transport_personnel`, `assistant_personnel` | columnas de la spec 009 | iguales |
| cita vigente (`active_reception_schedule`) | completa | fecha, horario y estado de la recepción (en la cadena, solo esto, D9) |

- Acciones sobre la UR o la cita: **403** para el Generador (sin cambios respecto a la spec 010).
- Correo de la cita (notificar, cambiar, cancelar): uno por Generador incluido, con su razón social y sin los demás (en la cadena, D9: solo fecha, horario y estado; sin nombre, dirección ni organización de la planta); el conductor recibe uno con "Generador: Varios".

#### Reprogramación (D5, research R17)

- `PUT /collection-routes/{id}` en Confirmado: la UR de cada planta afectada que esté `INTERMEDIARY_APPROVED`/`APPROVED` vuelve a `SUBMITTED` (`decided_*`, `intermediary_decided_*` y `rejection_reason` en NULL) y su cita se anula (`DRAFT` sin correo; `SCHEDULED` → `CANCELLED` con correo a los Generadores). Planta que sale → UR `CANCELLED` y cita anulada. La respuesta suma `unload_requests_reset: [{ id, request_number }]` y `unload_requests_cancelled: [...]`.
