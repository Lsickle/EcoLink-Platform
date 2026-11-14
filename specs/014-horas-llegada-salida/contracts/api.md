# API Contract: Spec 014

Prefijo `/api/admin`. Auth Sanctum. Mismas convenciones que la 012/013:
- 422 `{message, errors, code?}` para validación y reglas de negocio;
- 409 `{message, collection_route}` para conflicto de versión (`expected_version` obligatorio en toda acción del recorrido; T061a: las marcas de paso no lo comparan, ver §1);
- 403 sin permiso o sin acceso; 404 si la parada no es del recorrido. T061a (M7): si el usuario ve el recorrido (vista completa o la de solo lectura del Gestor de la cadena) pero su rol no tiene la acción, `message = "No tiene permiso para esta acción."`; si no lo ve, `"No tiene acceso a este recorrido."`.

Fechas en ISO 8601 UTC. El cliente las muestra siempre en `America/Bogota` (FR-027).

**Quién es quién**:
- **Logística**: usuario ADMINISTRADOR o LOGÍSTICA del transportador (`transport_schedules.update` + `transport_routes.execute`). Ejecuta cualquier recorrido de su organización, anula marcas (`transport_routes.void_checkpoint`) y agrega o retira residuos adicionales.
- **Conductor/Auxiliar**: usuario con el rol `CONDUCTOR_AUXILIAR` y una ficha ligada (`transport_routes.execute` + `transport_routes.read_assigned`). Solo ve y ejecuta los recorridos donde su ficha es `transport_personnel_id` o `assistant_personnel_id`. En cualquier otro, 403.

## 1. Marcas de paso

**T061a (I1, prueba en navegador)**: `arrive`, `depart` y `start` (como salida del inicio de un recorrido ya En ruta) siguen exigiendo `expected_version` en el cuerpo, pero **no lo comparan**: la acción se valida contra el estado real bajo el lock. Desde una pestaña desactualizada, una acción válida responde 200 y una marca ya existente responde 422 `ALREADY_RECORDED` con `recorded_at` y la hora en el mensaje (igual que con la versión al día), nunca 409. El 409 sigue en `start` de un recorrido Confirmado (el recorrido pudo reprogramarse), en la carrera que resuelve el índice único y en el resto de acciones (`collect`, `not-collected`, `unload`, `void`, `correct-quantities`, residuo adicional, etc.).

### POST `/collection-routes/{route}/start` (ajustado: "Registrar salida" del punto de inicio, FR-001)

Cuerpo sin cambios: `{ expected_version }`. Además de pasar a EJEC (validaciones de la 012), crea la marca `DEPARTURE` del inicio. `started_at` = `recorded_at` de esa marca.

### POST `/collection-routes/{route}/stops/{stop}/arrive` (nuevo, FR-002, FR-009)

`{ expected_version }` → 200 `{ collection_route }`.

422 con `code`:
- `ROUTE_NOT_EXECUTING`: el recorrido no está En ruta;
- `STOP_NOT_PENDING`: la parada ya tiene resultado, está SKIPPED o CANCELLED;
- `ALREADY_RECORDED`: ya hay una llegada vigente; `errors.stop: ["La llegada ya se registró a las 10:42."]` y `recorded_at`.

### POST `/collection-routes/{route}/stops/{stop}/depart` (nuevo, FR-002, FR-007, FR-008, FR-010)

`{ expected_version }` → 200 `{ collection_route }`. Si era el último punto pendiente de salida, el recorrido queda `FIN` en la misma respuesta (`finished_at` = `recorded_at`); además del evento `COLLECTION_ROUTE_DEPART` queda `COLLECTION_ROUTE_FINISHED` (T049, H8).

422 con `code`:
- `ARRIVAL_REQUIRED`;
- `OUTCOME_REQUIRED`: "Marque Recogido, No recogido o Descargado antes de registrar la salida.";
- `MANIFEST_NOT_SIGNED`: `manifest_load: { id, manifest_number, status: { code, name } | null }` (`null` si el estado no se encuentra; el mensaje dice "sin estado", T049 H7);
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

En los tres endpoints (GET, POST y withdraw), quien programa debe seguir autorizado para la solicitud del punto, como en `collect` (T049, revisión de seguridad H2). Si el Gestor revocó la Modalidad 3, la respuesta es 422 y no se escribe nada:

```json
{ "message": "Su organización ya no está autorizada para atender esta solicitud (por ejemplo, se revocó la autorización del Gestor como transportador).",
  "errors": { "stop": ["Su organización ya no está autorizada para atender esta solicitud (…)."] },
  "code": "CARRIER_NOT_AUTHORIZED" }
```

### GET `/collection-routes/{route}/stops/{stop}/additional-wastes` (nuevo, FR-028, FR-029)

```json
{ "eligible": [{ "waste_treatment_approval_id": 55, "waste": { "id": 9, "name": "Aceites usados", "code": "RES-0101" },
                 "treatment": { "name": "Incineración" }, "treatment_plant": { "id": 27, "name": "Planta Mosquera" } | null,
                 "plant_in_route": true, "unload_stop_ids": [41] }],
  "unload_stops": [{ "id": 41, "stop_sequence": 4, "branch": { "id": 27, "name": "Planta Mosquera" } }] }
```

`treatment_plant` es `null` cuando la planta no se debe ver (cadena o delegada, D9/D10). `unload_stops` trae los descargues del recorrido válidos para el ítem (en cadena, solo los de `unloadScope`). `unload_stop_ids` (spec 015, aclaración 16): los de `unload_stops` válidos para ese residuo, sin la planta de otro gestor.

### POST `/collection-routes/{route}/stops/{stop}/additional-wastes` (nuevo, FR-030 a FR-032)

```json
{ "expected_version": 12, "waste_treatment_approval_id": 55, "unload_stop_id": 41 }
```

→ 201 `{ collection_route, warnings: [{ code: "PLANT_NOT_TREATMENT_BRANCH", message }] }`.

422 si quien programa ya no está autorizado (`CARRIER_NOT_AUTHORIZED`), si el residuo no es elegible (`NOT_ELIGIBLE`), ya está en el punto (`ALREADY_IN_STOP`), la parada tiene manifiesto (`MANIFEST_EXISTS`) o el descargue no es válido (`INVALID_UNLOAD_STOP`). Spec 015 (aclaración 16): si el descargue es la planta de otro gestor, 422 `PLANT_NOT_TREATMENT_BRANCH` (ya no advertencia; ver contracts §8 de la 015). Avisa a la planta por correo si su Solicitud de Descargue ya estaba aprobada (sin cambiar su estado ni su cita).

### POST `/collection-routes/{route}/stops/{stop}/additional-wastes/{item}/withdraw` (nuevo, FR-035)

`{ expected_version, reason }` → 200 `{ collection_route }`. `{item}` es el `waste_service_request_item_id`. 422 si quien programa ya no está autorizado (`CARRIER_NOT_AUTHORIZED`), si el ítem no fue agregado en sitio, ya fue retirado o la parada ya tiene manifiesto.

### Marcas en otras respuestas

- Ítems de la solicitud de servicio (detalle para el Generador y el transportador): `added_on_site: { at, by: { name } } | null`, `withdrawn: { at, reason } | null`.
- Ítems de programación del recorrido y líneas de la Solicitud de Descargue: `added_on_site: boolean`.
- Manifiesto (`ManifestLoadPresenter`): `arrived_at` y, en las líneas, `added_on_site`.

## 4. Conductor/Auxiliar y fichas

### GET `/collection-routes` (ajustado, FR-021)

Con `transport_routes.read_assigned` y sin `transport_schedules.read`, solo devuelve los recorridos donde la ficha ligada al usuario es conductor o auxiliar. La ficha ligada solo cuenta si es de la **misma persona** que la cuenta (`users.person_id = transport_personnel.person_id`); un vínculo heredado de otra persona, o una cuenta sin persona, se trata como "sin ficha ligada" en todo el alcance por asignación (listado, detalle, manifiestos, firmas) (revisión US6, M1). Si el usuario no tiene ficha ligada, devuelve una lista vacía con `meta.unlinked: true`. `board`, `pending-items` y `resources` siguen exigiendo `transport_schedules.read` (403 para el rol).

**`?scope=assigned` ("Mis recorridos", revisión de código, hallazgos 3 y 5).** Para cualquier usuario con `transport_routes.read_assigned` — también el que además es LOGÍSTICA o ADMINISTRADOR —, devuelve solo los recorridos donde su ficha ligada (misma persona) es conductor o auxiliar, con las mismas reglas de arriba: estados CONF, EJEC y FIN (aclaración 22), los FIN solo durante 30 días desde `finished_at` (aclaración 27), y `meta.unlinked` (`true` sin ficha, con `data: []`; `false` con ficha). Acepta los mismos filtros (`date_from`, `date_to`, `status`, `vehicle_id`) y `per_page`/`page`. Orden del servidor: primero En ruta (EJEC), luego Confirmados (CONF) por salida (`departure_at`) ascendente, luego Finalizados (FIN) del más reciente al más viejo (`finished_at` descendente); los EJEC entre sí también por salida ascendente y el `id` desempata. Sin el permiso → 403 (aunque tenga `transport_schedules.read`). Otro valor de `scope` → 422 `scope`. Sin `scope` el listado no cambia: Logística ve su organización y el Conductor/Auxiliar puro sus asignados, ordenados por salida descendente.

### POST `/transport-personnel/{personnel}/user` (nuevo, FR-022a; ajustado por T064, aclaración 29)

`{ user_id }` → 200 `{ transport_personnel, warnings }`. Solo ADMINISTRADOR del transportador (`transport_personnel.update` + misma organización) o el personal de EcoLink. `warnings` queda siempre `[]` (se conserva por compatibilidad).

422 si:
- el usuario es de otra organización;
- no está activo ni pendiente de activar;
- no tiene el rol `CONDUCTOR_AUXILIAR`;
- la ficha ya tiene usuario;
- el usuario ya está ligado a otra ficha;
- **la cuenta es de otra persona que la ficha** (`users.person_id` ≠ `transport_personnel.person_id`, o la cuenta no tiene persona). Se evalúa la última, con `code`:

```json
{ "message": "…", "errors": { "user_id": ["La cuenta pertenece a otra persona que la ficha: la cuenta es de Juan Pérez y la ficha, de Carlos Gómez. Cada conductor o auxiliar debe tener su propia cuenta; puede crearla desde la ficha."] },
  "code": "PERSON_MISMATCH" }
```

Evento de seguridad `TRANSPORT_PERSONNEL_USER_LINKED` (sin `person_mismatch`: ya no hay vínculos de otra persona).

### POST `/transport-personnel/{personnel}/user-invitation` (nuevo, T065, aclaración 29)

"Crear cuenta desde la ficha". Misma autorización que ligar. Cuerpo `{ username?, email? }`.

- Crea un usuario `PENDING_ACTIVATION` **de la persona de la ficha** (no crea otra persona), en la organización de la ficha, con el rol `CONDUCTOR_AUXILIAR`, lo liga a la ficha y envía la invitación por correo como `POST /users`. Todo en una transacción.
- `email`: si la persona tiene correo, se usa ese (otro distinto en el cuerpo → 422 `email`). Si no tiene, es obligatorio, debe estar libre en `people.email` y `users.email` (sin distinguir mayúsculas) y queda también en la persona.
- `username`: opcional; si falta se genera a partir del correo, como en la aprobación de solicitudes de invitación.

→ 201 `{ transport_personnel, invited_email_masked }` (con `user: { id, username, name, status, is_operational }`). `invited_email_masked` es el correo destino enmascarado — dos primeras letras del usuario y el dominio completo, p. ej. `ju***@dominio.com` — para que quien invita confirme el destino (revisión US6, M2). Evento de seguridad `TRANSPORT_PERSONNEL_USER_INVITED` (`transport_personnel_id`, `organization_id`, `target_user_id`, `invited_email` — el correo destino completo — y `person_email_set: bool` — si en esa invitación se fijó `people.email` porque la persona no tenía).

Autorización (revisión de código, hallazgo 4): además de la de ligar, la del alta normal de usuarios (`POST /users`: `users.create`) y poder asignar el rol `CONDUCTOR_AUXILIAR` con la regla de ese alta (rol global o de la organización del actor). Sin alguna de ellas → 403 y no se crea nada.

422 (`errors.transport_personnel`) si la ficha está inactiva, ya tiene cuenta, **la persona de la ficha ya no tiene un vínculo activo (`organization_contacts.is_active`) con la organización de la ficha** (misma regla que al registrar la ficha; revisión US6, M2) o su persona ya tiene un usuario (hay que ligar ese); 422 `email` o `username` por las reglas de arriba. 403 sin permiso u otra organización.

### POST `/collection-routes/{route}/confirm` y `/start` (ajustados, T066, aclaración 30)

Si el conductor o el auxiliar asignado (si lo hay) no tiene una cuenta **activa** ligada a su ficha — usuario no borrado, `is_active`, estado `ACTIVE` (una invitación pendiente no basta), rol `CONDUCTOR_AUXILIAR` vigente, de la organización de la ficha y de la misma persona —, 422:

```json
{ "message": "…", "errors": { "crew": ["No se puede confirmar ni poner en ruta: el auxiliar (Luis Rojas) no tiene una cuenta activa de EcoLink ligada a su ficha. Créela desde la ficha de personal."] },
  "code": "CREW_ACCOUNT_REQUIRED",
  "missing_crew": [{ "role": "AUXILIAR", "transport_personnel_id": 12, "name": "Luis Rojas" }] }
```

`role` es `CONDUCTOR` o `AUXILIAR`, en ese orden. En `start` aplica a la salida del inicio desde Confirmado (no a volver a registrarla tras anularla).

### POST `/transport-schedules/{schedule}/confirm` (ajustado, T070, aclaraciones 34 y 36)

La programación suelta (sin recorrido, flujo de la 013) sigue la misma regla: después de revalidar al conductor y al auxiliar (422 `transport_personnel_id`/`assistant_personnel_id` si dejaron de ser asignables, sin cambios), si alguno no tiene cuenta activa ligada a su ficha responde 422 `CREW_ACCOUNT_REQUIRED` con la misma forma de arriba (`errors.crew`: "No se puede confirmar la programación: …"). No transiciona ni crea la solicitud de descargue. Es la única transición humana de la programación suelta hacia CONF; CONF→EJEC no tiene endpoint.

### Cuenta ligada en la ficha (T071)

Todas las respuestas que devuelven la ficha (`GET`/`PUT /transport-personnel/{personnel}`, ligar, desligar, crear cuenta) traen:

```json
"user": { "id": 7, "username": "lrojas", "name": "Luis Rojas", "status": "PENDING_ACTIVATION", "is_operational": false }
```

- `status`: código de estado del usuario (`ACTIVE`, `PENDING_ACTIVATION`, `SUSPENDED`, …).
- `is_operational`: si cuenta como cuenta activa para confirmar y poner en ruta (misma regla que `CREW_ACCOUNT_REQUIRED`: activo, estado `ACTIVE`, rol `CONDUCTOR_AUXILIAR` vigente, misma organización y misma persona).
- `user: null` si la ficha no tiene cuenta.

### `missing_crew` en `GET /collection-routes/{route}` (T071)

El detalle del recorrido trae `missing_crew` con la misma forma que el 422 (`[{ role, transport_personnel_id, name }]`, `[]` si no falta nadie), para avisar antes de confirmar. Solo para quien gestiona el recorrido (`manage`: Logística, ADMINISTRADOR, personal de EcoLink); al Conductor/Auxiliar le llega `null`. Solo se calcula en Borrador y Confirmado (antes de confirmar y de poner en ruta); en En ruta, Finalizado y Cancelado llega `[]` a quien gestiona (revisión de código, hallazgo 7). También sale en las respuestas de las acciones que devuelven el recorrido completo.

### DELETE `/transport-personnel/{personnel}/user` (nuevo)

Desliga la cuenta → 200. Revocar el rol al usuario (`/users/{user}/roles/{role}/revoke`) también desliga.

## 5. Manifiesto de cargue (plantilla v3, FR-011 a FR-013)

- `GET /manifest-loads/{id}` agrega `arrived_at` (de la instantánea; `null` en los anteriores).
- T061a (M5, aclaración 41): `GET /manifest-loads/{id}` agrega `is_replacement` (booleano: otro manifiesto anulado apunta a este). En un reemplazo, la fila del PDF con `collected_at` se rotula "Hora de recolección" en vez de "Hora de generación del manifiesto" (mismo valor, la hora de la recolección original; la instantánea no cambia). La web debe rotular igual.
- PDF: filas "Hora de llegada al punto" y "Hora de generación del manifiesto" en hora de Bogotá; marca "Incluido en sitio a solicitud del Generador" en las líneas con `added_on_site`; pie "Plantilla v3".
- El rol Conductor/Auxiliar puede ver, descargar y firmar (encargado en sitio o transportador) solo los manifiestos de sus recorridos asignados y (T070) los de sus programaciones sueltas. En otros, 403.
- T070 (aclaración 34): un manifiesto sin recorrido es visible para el conductor o el auxiliar de su programación si ésta está en CONF, EJEC o FIN (no Borrador, Pendiente, Programada ni Cancelada, como la aclaración 22); ya firmado, solo durante 30 días desde `signed_at` (aclaración 27, la programación suelta no registra cuándo terminó). Aplica a `GET /manifest-loads` (listado), `GET /manifest-loads/{id}`, el PDF y la firma.
- Revisión de código (hallazgo 9): "programación suelta" es la que **no** tiene parada en ningún recorrido (`transport_route_stops.transport_schedule_id`). Una programación que pertenece a un recorrido solo da alcance por la asignación al recorrido, nunca por esta rama, aunque el manifiesto no cuelgue de la parada.

### Firmas de un manifiesto de recorrido (T067 y T068, aclaraciones 31 y 32)

`POST /manifest-loads/{id}/signatures` mantiene su cuerpo (spec 013). Cambia quién registra cada firma cuando el manifiesto cuelga de una parada de recorrido (`transport_route_stop_id`). **T070 (aclaración 34)**: los manifiestos sin recorrido siguen la misma tabla, con el conductor o el auxiliar **de la programación** (`transport_schedules.transport_personnel_id` / `assistant_personnel_id`) en lugar del recorrido; como nunca son reemplazos, ahí Logística/ADMINISTRADOR → 403 en los dos roles. El orden sigue siendo encargado → transportador (`role = DRIVER`).

| Firma | Quién la registra | `capture_mode` | Firmante |
|---|---|---|---|
| Encargado, en sitio | Conductor o auxiliar asignado al recorrido | `ON_SITE` | contacto o datos libres (013) |
| Encargado, remota | Usuario del Generador (013, sin cambio) | `REMOTE` | la persona del usuario |
| Transportador, en sitio | Conductor o auxiliar asignado al recorrido | `ON_SITE` | la persona de **su** ficha; `signer_capacity` = `CONDUCTOR` o `AUXILIAR` |
| Transportador, remota | ADMINISTRADOR o LOGÍSTICA del transportador, **solo en un reemplazo** (otro manifiesto anulado tiene `replaced_by_manifest_load_id` = este) | `REMOTE` | la persona del usuario; `signer_capacity` = `null` |

- El servidor deduce el modo: el Conductor/Auxiliar siempre `ON_SITE`; Logística/ADMINISTRADOR del transportador, para `DRIVER`, `REMOTE`.
- **T073 (aclaraciones 39 y 40)**: un usuario con LOGÍSTICA o ADMINISTRADOR **y** CONDUCTOR_AUXILIAR que es el conductor o el auxiliar asignado de **ese** manifiesto (recorrido o programación suelta; ficha ligada de su misma persona, M1) firma como tripulación: los dos roles en sitio, `capture_mode = ON_SITE`, `signer_capacity` según su ficha; `signing_mode = ON_SITE` y `carrier_signer` con sus datos. También en un reemplazo asignado a él: el servidor fija `ON_SITE` (no se le ofrece la remota en ese manifiesto; la remota la puede registrar otro usuario de Logística). Sin estar asignado actúa como Logística (encargado → 403; transportador en un original → 422 `REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED`; en un reemplazo, remota).
- Logística o ADMINISTRADOR: el encargado → 403; el transportador en un original → 422 `{ code: "REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED", errors: { role: [...] } }`.
- La firma remota del transportador exige `content_hash` (como la remota del encargado, B2) y que el usuario tenga persona activa (si no, 422 `person_id`).
- Conductor/Auxiliar no asignado, otros roles del transportador, otras organizaciones → 403. El personal de EcoLink sigue sin firmar (013, M1) → 403.
- Revisión US6 (M1, aclaración 29): una cuenta ligada a la ficha de **otra persona** no tiene alcance por asignación → 403. Como defensa en profundidad, si aun así llegara a registrarse la firma del transportador en sitio con ese vínculo, responde 422 `{ code: "PERSON_MISMATCH", errors: { role: [...] } }`. La migración `2026_11_13_000006_unlink_mismatched_transport_personnel_users` desliga los vínculos heredados de otra persona.

Respuesta de `GET /manifest-loads/{id}`:
- cada firma gana `signer_capacity` (`CONDUCTOR` | `AUXILIAR` | `null`);
- `signing_mode` se calcula para el siguiente firmante (si el actor puede firmarlo);
- `carrier_signer` nuevo: si el actor puede firmar como transportador, `{ capture_mode, signer_capacity, signer_name, signer_document_type, signer_document_number }` con sus propios datos (nunca los del otro miembro de la tripulación); si no, `null`.

PDF (plantilla v3): el bloque del transportador se rotula "Conductor" o "Auxiliar" con el nombre y el documento de quien firmó (las firmas anteriores a esta spec, sin calidad, siguen como "Conductor"); la remota se rotula "Transportador" con "Firma remota del transportador por {nombre}". `signer_capacity` entra en `document_hash` solo cuando tiene valor (ver data-model §7).

## 6. Búsqueda de contactos del Generador para la tripulación (T061a, B1)

`GET /organizations/contacts/search?q=…&transport_schedule_id=…` (spec 013): además de Logística (`contacts.read` + `transport_schedules.read` sobre la programación), la acepta el Conductor/Auxiliar **sin** `contacts.read` cuando su ficha (misma persona) está asignada al recorrido que incluye esa programación (`CollectionRoutePolicy::isAssignedTo`) o, si es suelta, a la programación (`isAssignedToSchedule`). Resultados: los mismos que vería Logística (contactos con vínculo activo de la organización de la sede de origen; `q` obligatorio). Sin `transport_schedule_id`, con una programación no asignada, de otra organización o inexistente → 403 (para quien no tiene `contacts.read`, la inexistente también es 403, no 404).

