# Research: spec 016 — reasignación rápida de recorridos y servicios

Hechos del código verificados el 2026-11-14. Las decisiones citan las decisiones del usuario (1–4) y las aclaraciones (5–7).

## R1. Tramos del recorrido

**Hechos.** El recorrido guarda un solo vehículo y una tripulación (`transport_routes.vehicle_id`, `transport_personnel_id`, `assistant_personnel_id`), y cada programación tiene una copia (`upsertSchedule`, `CollectionRouteEditor.php:777`). Lo único histórico son las marcas (`transport_route_checkpoints.recorded_by`), `transport_route_stops.executed_by` y las firmas (`manifest_load_signatures.person_id`). No hay registro de cambios de vehículo ni de tripulación.

**Decision.** Tabla nueva `transport_route_segments`, solo inserción (trigger como `transport_route_checkpoints`). Cada fila es un tramo:

- `kind`: `START` (al salir del inicio), `TRANSFER` (cambia el vehículo) o `CREW_CHANGE` (cambia conductor o auxiliar).
- Vehículo, conductor y auxiliar del tramo.
- `started_at`: hora del servidor.
- `recorded_by`, `reason` (obligatorio salvo en `START`) y `source` (`USER` o `BACKFILL`).

Se registra en `start` y en cada reasignación En ruta. Una migración crea el tramo `START` de los recorridos En ruta o Finalizados con `started_at` y los recursos actuales.

**Rationale.** Da la historia que piden la decisión 2 y la FR-011. Habilita la solo lectura del que sale (R7) y la firma remota de los pendientes (R6). Las columnas del recorrido siguen siendo el tramo vigente, así que nada de lo existente cambia de lectura.

**Alternatives considered.**
- Solo eventos de auditoría: no se pueden consultar para permisos.
- Copiar los recursos en cada marca: no cubre los manifiestos.

## R2. Acción única de reasignación de recursos

**Decision.** `POST /collection-routes/{route}/reassign`, con vehículo, conductor y auxiliar opcionales.

- **En CONF**: actualiza el recorrido y las copias de sus programaciones. No crea tramo; queda en la auditoría.
- **En EJEC**: crea un tramo (`TRANSFER` si cambia el vehículo, `CREW_CHANGE` si no) con motivo obligatorio. Actualiza el recorrido y las copias de las programaciones **no finalizadas**.
- **Validaciones**:
  - las de planificación (`validatedHeader`, `vehicleProblem`, personal asignable, auxiliar distinto del conductor);
  - `CollectionRouteCrew::assertReady` sobre la tripulación nueva, que hoy el editor no exige;
  - advertencia de capacidad contra la carga a bordo (EJEC) o la programada (CONF).
- **Permiso**: `transport_schedules.update` (Logística y ADMINISTRADOR). El staff puede actuar, como en la aclaración 26 de la 014. El rol Conductor/Auxiliar recibe 403.

**Alternatives considered.** Tres endpoints (antes de salir, transbordo y cambio de tripulación): duplican validaciones.

## R3. Solicitud de Descargue al reasignar (decisión 4)

**Hechos.** `syncForRoute` compara vehículo y tripulación. Si cambian y la UR estaba APPROVED, la devuelve a SUBMITTED y anula la cita (D5). En EJEC eso deja sin cita a un vehículo que ya va en camino.

**Decision.** El cambio de recursos actualiza solo el encabezado de las UR vigentes del recorrido (vehículo, conductor y auxiliar) **sin** devolver la aprobación ni anular la cita. A la planta se le avisa con un correo nuevo, `UnloadRequestResourcesChangedNotification`. Las UR finales (`REJECTED`, `EXTERNAL_CLOSED`, `RECEIVED`, `CANCELLED`) no se tocan.

**Rationale.** Cambiar la placa o el conductor no cambia lo que se entrega. Es el mismo criterio que el residuo adicional de la 014 (decisión 20): avisar sin anular.

**Confirmado por el usuario (2026-11-14, aclaración 8 de la spec)**: un cambio de vehículo o tripulación, antes de salir o en plena ruta, mantiene la aprobación y la cita de la Solicitud de Descargue; solo actualiza sus datos y avisa a la planta. En un traspaso, las líneas se agregan o retiran sin anular la aprobación.

## R4. Traspaso de recolecciones (decisión 1, aclaración 6)

**Hechos.** El editor no admite paradas de otro recorrido. Quitar una parada en CONF cancela su programación. `transport_route_stops.transport_schedule_id` es UNIQUE y el borrado de paradas es físico. Las marcas y los manifiestos referencian la parada con `restrictOnDelete`.

**Decision.** `POST /collection-routes/{route}/transfer-stops` con `stop_ids`, `target_route_id`, `expected_version`, `target_expected_version` y `reason`.

- **Elegibles**: paradas PICKUP en PENDING, **sin ninguna marca** (ni anulada), sin manifiesto y sin recepción ni línea de descargue declarada. Si no se cumple, 422 `STOP_NOT_TRANSFERABLE`.
- **Destino**: otro recorrido de la misma organización en BOR, CONF o EJEC, distinto del origen y no FIN ni CANC (aclaración 6).
- **Movimiento**: la parada se mueve (UPDATE de `transport_route_id`) en una transacción que bloquea los dos recorridos en orden de id para evitar deadlocks.
  - En BOR o CONF: se agrega al final y se reasigna su descargue con `assignUnloads` (hacerlo reutilizable).
  - En EJEC: se ubica justo antes del primer descargue PENDING compatible. Si no hay ninguno, 422 `NO_PENDING_COMPATIBLE_UNLOAD`.
  - Se renumeran los dos recorridos.
- **Programación**: se copian los recursos del destino y el estado se alinea con él (BOR, CONF o EJEC) por el workflow.
- **Solicitudes de Descargue**: en el origen, las líneas de esa programación se desactivan; en el destino, se agregan (reutilizando `appendLines` / `ensureForRemainder` de la 015) sin devolver la aprobación (R3).
- **Recálculo**: km (012b) y totales de los dos recorridos.
- **Origen vacío**: se queda en su estado. Un CONF vacío no puede salir (regla actual); un EJEC sigue con sus descargues.

## R5. Transbordo y manifiestos firmados (decisión 2)

**Decision.**
- Los manifiestos de cargue y sus PDF no cambian.
- `ManifestLoadPresenter` agrega `transfers`: los tramos `TRANSFER` posteriores a la generación del manifiesto (de placa a placa, hora, motivo, conductor nuevo), fuera de `content_snapshot`.
- El detalle del recorrido muestra todos los tramos.
- `ManifestUnloadIssuer` toma el vehículo y la tripulación vigentes, que ya son los del recorrido, y su snapshot agrega `transfers` (los tramos `TRANSFER` del recorrido) para "mencionar el transbordo".
- Los manifiestos nuevos toman del recorrido el vehículo y el conductor vigentes. No hay cambio de código.

## R6. Firma remota de pendientes (aclaración 5)

**Decision.** Nueva regla `ManifestLoad::allowsRemoteCarrierSignature()`: es un reemplazo **o** existe un tramo del recorrido con `started_at` posterior a `created_at` del manifiesto. Se usa en `recordSignature`, en `remoteCarrierSignatureOnOriginal` y en `captureModeFor` / `ManifestLoadActorContext`. Para la tripulación nueva sigue en ON_SITE; para Logística, REMOTE.

## R7. Solo lectura del que sale (aclaración 7)

**Decision.**
- `CollectionRoutePolicy::view` acepta además al usuario cuya ficha aparece en un tramo anterior del recorrido (o que tiene marcas `recorded_by` o paradas `executed_by` en él), dentro de la ventana de 30 días.
- `execute` y `recordSignature` siguen usando solo la tripulación actual.
- El recurso, para ese actor, solo incluye las paradas que ejecutó (marcas o `executed_by`) y marca `read_only: true`.
- `ManifestLoadPolicy` / `scopeWithinAssignment`: además, los manifiestos con una firma DRIVER de la persona del actor, con la misma ventana.

## R8. Avisos (decisión 4)

- **Generadores**: `CollectionScheduleNotification` con un evento nuevo, `REASSIGNED`. Lleva los cambios (vehículo, conductor, auxiliar, recorrido, fecha) y respeta D9/D10. Se envía después del commit.
- **Plantas**: `UnloadRequestResourcesChangedNotification` (nuevo) a LOGÍSTICA, ADMINISTRADOR y OPERACIONES de la organización de la planta.
- **Tripulación**: `CrewAssignmentChangedNotification` (nuevo) al usuario ligado a cada ficha que entra o sale.
- Todos van en cola, con `EscapesMarkdown`.

## R9. Auditoría

Eventos de seguridad `COLLECTION_ROUTE_REASSIGNED`, `COLLECTION_ROUTE_SEGMENT_STARTED` y `COLLECTION_ROUTE_STOPS_TRANSFERRED` (origen y destino). En EJEC, un `WorkflowLog` directo con `event_code TRANSPORT_ROUTE_SEGMENT`, porque no hay transición de estado.
