# API Contract: Spec 014

Prefijo `/api/admin`. Auth Sanctum. Mismas convenciones que la 012/013:
- 422 `{message, errors, code?}` para validación y reglas de negocio;
- 409 `{message, collection_route}` para conflicto de versión (`expected_version` obligatorio en toda acción del recorrido);
- 403 sin permiso o sin acceso; 404 si la parada no es del recorrido.

Fechas en ISO 8601 UTC. El cliente las muestra siempre en `America/Bogota` (FR-027).

**Quién es quién**:
- **Logística**: usuario ADMINISTRADOR o LOGÍSTICA del transportador (`transport_schedules.update` + `transport_routes.execute`). Ejecuta cualquier recorrido de su organización, anula marcas (`transport_routes.void_checkpoint`) y agrega o retira residuos adicionales.
- **Conductor/Auxiliar**: usuario con el rol `CONDUCTOR_AUXILIAR` y una ficha ligada (`transport_routes.execute` + `transport_routes.read_assigned`). Solo ve y ejecuta los recorridos donde su ficha es `transport_personnel_id` o `assistant_personnel_id`. En cualquier otro, 403.

## 1. Marcas de paso

### POST `/collection-routes/{route}/start` (ajustado: "Registrar salida" del punto de inicio, FR-001)

Cuerpo sin cambios: `{ expected_version }`. Además de pasar a EJEC (validaciones de la 012), crea la marca `DEPARTURE` del inicio. `started_at` = `recorded_at` de esa marca.

### POST `/collection-routes/{route}/stops/{stop}/arrive` (nuevo, FR-002, FR-009)

`{ expected_version }` → 200 `{ collection_route }`.

422 con `code`:
- `ROUTE_NOT_EXECUTING`: el recorrido no está En ruta;
- `STOP_NOT_PENDING`: la parada ya tiene resultado, está SKIPPED o CANCELLED;
- `ALREADY_RECORDED`: ya hay una llegada vigente; `errors.stop: ["La llegada ya se registró a las 10:42."]` y `recorded_at`.

### POST `/collection-routes/{route}/stops/{stop}/depart` (nuevo, FR-002, FR-007, FR-008, FR-010)

`{ expected_version }` → 200 `{ collection_route }`. Si era el último punto pendiente de salida, el recorrido queda `FIN` en la misma respuesta (`finished_at` = `recorded_at`).

422 con `code`:
- `ARRIVAL_REQUIRED`;
- `OUTCOME_REQUIRED`: "Marque Recogido, No recogido o Descargado antes de registrar la salida.";
- `MANIFEST_NOT_SIGNED`: `manifest_load: { id, manifest_number, status: { code, name } }`;
- `ALREADY_RECORDED`.

### POST `/collection-routes/{route}/finish` (retirado, FR-010)

410 `{ message: "El recorrido se finaliza al registrar la salida del último punto." }`.

### POST `/collection-routes/{route}/stops/{stop}/collect` · `/not-collected` · `/unload` (ajustados, FR-006)

Cuerpos sin cambios. Nuevo 422 `code: ARRIVAL_REQUIRED` si la parada no tiene llegada vigente. El rol Conductor/Auxiliar puede llamarlos en sus recorridos asignados.

### POST `/collection-routes/{route}/checkpoints/{checkpoint}/void` (nuevo, FR-014 a FR-018)

`{ expected_version, reason }` (`reason` de 3 a 1000 caracteres) → 200 `{ collection_route }`. Solo con `transport_routes.void_checkpoint`.

422 con `code`:
- `ROUTE_CLOSED`: FIN o CANC;
- `LATER_CHECKPOINT_EXISTS`: incluye la marca posterior que hay que anular primero;
- `MANIFEST_EXISTS`: "La llegada ya está en el manifiesto MAN-…; use Corregir.";
- `OUTCOME_EXISTS`: llegada de un descargue o de un No recogido con resultado;
- `ALREADY_VOIDED`.

## 2. Forma de las marcas en `collection_route`

En el recorrido:

```json
"start_departure": { "id": 91, "recorded_at": "2026-11-12T12:05:10Z", "recorded_by": { "id": 7, "name": "Andrea Rojas" }, "source": "USER", "can_void": false } | null
```

En cada parada:

```json
"checkpoints": {
  "arrival":   { "id": 92, "recorded_at": "…", "recorded_by": {…} | null, "source": "USER|BACKFILL", "can_void": true } | null,
  "departure": { … } | null,
  "dwell_seconds": 1260 | null,
  "voided": [{ "id": 88, "checkpoint_type": "ARRIVAL", "recorded_at": "…", "recorded_by": {…}, "voided_at": "…", "voided_by": {…}, "void_reason": "…" }]
},
"permissions": { "can_arrive": true, "can_depart": false, "can_add_additional_waste": true }
```

`can_void` va **en cada marca vigente** (`start_departure`, `arrival`, `departure`), no en `permissions` de la parada (implementación US4, T030): es `true` solo si el usuario tiene `transport_routes.void_checkpoint` sobre el recorrido, el recorrido no está FIN/CANC, la marca es la última vigente del recorrido (`recorded_at`, desempate por `id`) y, si es una llegada, el punto no tiene manifiesto vigente ni resultado (Recogido, No recogido, Descargado). El servidor revalida todo al anular.

`can_depart` también es `true` en un punto SKIPPED con llegada vigente y sin salida (aclaración 21, T023a).

`recorded_by` es `null` con `source = BACKFILL`; la interfaz muestra "completada al desplegar".

## 3. Residuo adicional (US5)

Solo Logística (`transport_schedules.update`), recorrido EJEC, parada PICKUP `PENDING` sin manifiesto.

### GET `/collection-routes/{route}/stops/{stop}/additional-wastes` (nuevo, FR-028, FR-029)

```json
{ "eligible": [{ "waste_treatment_approval_id": 55, "waste": { "id": 9, "name": "Aceites usados", "code": "RES-0101" },
                 "treatment": { "name": "Incineración" }, "treatment_plant": { "id": 27, "name": "Planta Mosquera" } | null,
                 "plant_in_route": true }],
  "unload_stops": [{ "id": 41, "stop_sequence": 4, "branch": { "id": 27, "name": "Planta Mosquera" } }] }
```

`treatment_plant` es `null` cuando la planta no se debe ver (cadena o delegada, D9/D10). `unload_stops` trae los descargues del recorrido válidos para el ítem (en cadena, solo los de `unloadScope`).

### POST `/collection-routes/{route}/stops/{stop}/additional-wastes` (nuevo, FR-030 a FR-032)

```json
{ "expected_version": 12, "waste_treatment_approval_id": 55, "unload_stop_id": 41 }
```

→ 201 `{ collection_route, warnings: [{ code: "PLANT_NOT_TREATMENT_BRANCH", message }] }`.

422 si el residuo no es elegible (`NOT_ELIGIBLE`), ya está en el punto (`ALREADY_IN_STOP`), la parada tiene manifiesto (`MANIFEST_EXISTS`) o el descargue no es válido (`INVALID_UNLOAD_STOP`). Avisa a la planta por correo si su Solicitud de Descargue ya estaba aprobada (sin cambiar su estado ni su cita).

### POST `/collection-routes/{route}/stops/{stop}/additional-wastes/{item}/withdraw` (nuevo, FR-035)

`{ expected_version, reason }` → 200 `{ collection_route }`. `{item}` es el `waste_service_request_item_id`. 422 si el ítem no fue agregado en sitio, ya fue retirado o la parada ya tiene manifiesto.

### Marcas en otras respuestas

- Ítems de la solicitud de servicio (detalle para el Generador y el transportador): `added_on_site: { at, by: { name } } | null`, `withdrawn: { at, reason } | null`.
- Ítems de programación del recorrido y líneas de la Solicitud de Descargue: `added_on_site: boolean`.
- Manifiesto (`ManifestLoadPresenter`): `arrived_at` y, en las líneas, `added_on_site`.

## 4. Conductor/Auxiliar y fichas

### GET `/collection-routes` (ajustado, FR-021)

Con `transport_routes.read_assigned` y sin `transport_schedules.read`, solo devuelve los recorridos donde la ficha ligada al usuario es conductor o auxiliar. Si el usuario no tiene ficha ligada, devuelve una lista vacía con `meta.unlinked: true`. `board`, `pending-items` y `resources` siguen exigiendo `transport_schedules.read` (403 para el rol).

### POST `/transport-personnel/{personnel}/user` (nuevo, FR-022a)

`{ user_id }` → 200 `{ transport_personnel }`. Solo ADMINISTRADOR del transportador (`transport_personnel.update` + misma organización).

422 si:
- el usuario es de otra organización;
- no tiene el rol `CONDUCTOR_AUXILIAR`;
- la ficha ya tiene usuario;
- el usuario ya está ligado a otra ficha.

### DELETE `/transport-personnel/{personnel}/user` (nuevo)

Desliga la cuenta → 200. Revocar el rol al usuario (`/users/{user}/roles/{role}/revoke`) también desliga.

## 5. Manifiesto de cargue (plantilla v3, FR-011 a FR-013)

- `GET /manifest-loads/{id}` agrega `arrived_at` (de la instantánea; `null` en los anteriores).
- PDF: filas "Hora de llegada al punto" y "Hora de generación del manifiesto" en hora de Bogotá; marca "Incluido en sitio a solicitud del Generador" en las líneas con `added_on_site`; pie "Plantilla v3".
- El rol Conductor/Auxiliar puede ver, descargar y firmar (encargado en sitio o conductor) solo los manifiestos de sus recorridos asignados. En otros, 403.
