# API Contract: Spec 016

Prefijo `/api/admin`. Auth Sanctum. 422 con `code` (`CodedUnprocessable`) y 409 por versión, como en las specs 012–015. Actor: Logística o ADMINISTRADOR del transportador (`transport_schedules.update`); el staff puede actuar (014, aclaración 26). El Conductor/Auxiliar recibe 403.

## POST `/collection-routes/{route}/reassign`

```json
{ "expected_version": 7, "vehicle_id": 12, "transport_personnel_id": 9, "assistant_personnel_id": 11, "reason": "Conductor incapacitado" }
```

- Los campos que no se envían no cambian. Debe cambiar al menos uno (si no, 422 `NOTHING_TO_CHANGE`).
- **CONF**: el motivo es opcional; no crea tramo.
- **EJEC**: el motivo es obligatorio; crea un tramo `TRANSFER` (si cambia el vehículo) o `CREW_CHANGE`.
- En BOR, FIN o CANC responde 422 `ROUTE_NOT_REASSIGNABLE`; en BOR se usa el editor.
- Otros 422:
  - validación de recursos (`vehicle_id`, `transport_personnel_id`, `assistant_personnel_id`);
  - `CREW_ACCOUNT_REQUIRED` con `missing_crew` (014).
- Respuesta 200: `{ collection_route, warnings: [{code: "CAPACITY_EXCEEDED_KG"|…}] }`.

## POST `/collection-routes/{route}/transfer-stops`

```json
{ "expected_version": 7, "target_route_id": 15, "target_expected_version": 3, "stop_ids": [41, 42], "reason": "Vehículo sin cupo" }
```

- **Origen**: CONF o EJEC.
- **Destino**: BOR, CONF o EJEC, de la misma organización y distinto del origen.
- **422**:
  - `STOP_NOT_TRANSFERABLE`: la parada tiene una marca, un resultado, un manifiesto o una recepción; incluye `stop_ids`;
  - `TARGET_NOT_AVAILABLE`;
  - `NO_PENDING_COMPATIBLE_UNLOAD`: destino EJEC o CONF sin un descargue pendiente compatible (en BOR se acepta sin descargue, aclaración 12); incluye `stop_ids`;
  - `PICKUP_WINDOW_DATE_MISMATCH`: la recolección tiene franja propia pactada y el destino sale otro día (aclaración 14). El día se mide en America/Bogota: fecha de `pickup_window_start` contra fecha de `departure_at` del destino. Incluye `stop_ids`;
  - `PLANT_NOT_TREATMENT_BRANCH`: aclaración 16 de la 015;
  - `stop_ids` (validación, sin `code`): servicio exclusivo (FR-031 de la 012) que no quedaría solo en el destino.
- **Posición** en destino BOR o CONF: después de la última recolección y antes de los descargues finales (aclaración 12). En EJEC: justo antes del primer descargue pendiente compatible.
- **Programación**: toma el estado del destino, incluso hacia atrás (CONF→BOR, EJEC→CONF, EJEC→BOR), por transiciones automáticas del workflow (aclaración 11).
- **Solicitud de Descargue del destino** (aclaraciones 8 y 22): las líneas se agregan a la UR abierta de la planta, sin anular su aprobación ni su cita. Si la UR de esa planta en el destino está Rechazada, Recibida o Cerrada (externa), se abre una UR nueva para la planta en ese recorrido, como un remanente, y la cerrada no se toca. Ya no se responde 422 `UNLOAD_REQUEST_NOT_OPEN`. En la base, la unicidad por planta y recorrido cuenta solo las UR abiertas (migración `2026_11_15_000004`).
- **Solicitud de Descargue del origen** que queda sin líneas activas: se cancela por el camino normal y se libera su cita (aclaración 13). El aviso a la planta llega con T017–T018.
- **409** si la versión de cualquiera de los dos recorridos no coincide.
- **Respuesta 200**: `{ source_route, target_route, warnings }`.

## Cambios en respuestas existentes

- `collection_route` agrega `segments: [{sequence, kind, vehicle: {id, plate_number}, driver: {id, name}, assistant: {…}|null, started_at, recorded_by: {name}|null, reason, source}]`.
- Para quien salió del recorrido (solo lectura, aclaración 7): `read_only: true` y solo sus paradas.
- `collection_route` (detalle) y cada fila de `GET /collection-routes` (con y sin `scope=assigned`) agregan `view: "full" | "chain" | "past_crew"`, la marca explícita de la vista recibida. `read_only` se mantiene (`true` en `chain` y `past_crew`):
  - `full`: la organización que programa, el staff y la tripulación vigente;
  - `chain`: el Gestor de la cadena (`CollectionRouteReadOnlyView`, sin `version`);
  - `past_crew`: quien salió del recorrido (aclaraciones 7 y 20).
- `collection_route` (detalle) agrega en cada parada `transferable: bool`: si la parada se puede traspasar con `POST …/transfer-stops`, con la misma regla del servicio (`CollectionRouteStopTransfer::eligibleStopIds()`): recolección PENDING, sin `executed_by`/`executed_at` ni resultado, con la programación en BOR, CONF o EJEC, sin ninguna marca (vigente o anulada), sin manifiesto (incluidos los anulados o borrados) y sin recepción ni ítems de grupo de recepción. Solo puede ser `true` en la vista `full` de quien gestiona el recorrido (`CollectionRoutePolicy::manage`: Logística y el staff) y con el recorrido Confirmado o En ruta (los estados de origen del traspaso). Para la tripulación, `past_crew`, los descargues y los recorridos en otro estado va en `false`. Es guía de interfaz: el traspaso revalida todo. La vista `chain` no lo trae.
- **Recepciones de quien salió** (aclaración 23): ve en solo lectura, con sus comprobantes, la recepción que declaró (`unload_receptions.declared_by`) o la del descargue que cerró (`executed_by` de la parada), aunque la haya terminado la tripulación nueva. Las demás, 403.
- `collection_route` solo lo ve el transportador (y el staff); el Generador y la planta no reciben `segments` (sus vistas se arman aparte). Ahí va el `reason`.
- `collection_route` (detalle) agrega en el `manifest_load` de cada parada `can_view: bool`: si el actor puede abrir ese manifiesto (`GET /manifest-loads/{id}`). En la vista `past_crew` sigue `ManifestLoadPolicy::view` (quien salió solo abre los manifiestos que firmó, aclaración 20; el de una parada suya que firmó otro va en `false` y su detalle responde 403). En `full` va siempre en `true`. La vista `chain` no trae `manifest_load`. Es guía de interfaz: el detalle del manifiesto revalida.
- `manifest_load` (detalle) agrega `transfers: [{from_plate, to_plate, at, new_driver_name}]`: los tramos `TRANSFER` posteriores a su generación. **Sin `reason`**, para todos los actores (aclaración 10).
- **Firma remota del transportador** (`POST /manifest-loads/{id}/signatures`): también se admite cuando hay un tramo posterior a la generación del manifiesto (aclaración 5). Ya no responde `REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED` en ese caso.
- **Snapshot del MDE** de recorrido: `transfers: [{from_plate, to_plate, at, new_driver_name}]`, **sin `reason`** (aclaración 10); la sección "Transbordo" del PDF tampoco lo muestra. `template_version` sube a `v2`; los MDE ya emitidos conservan la suya (también en el pie y la metadata de su PDF).
