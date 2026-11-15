# API Contract: Spec 015

Prefijo `/api/admin`. Auth Sanctum. Convenciones de la 012–014:
- 422 `{message, errors, code?}` con `CodedUnprocessable`;
- 409 si cambió la versión (`expected_version`);
- 403 sin permiso o sin acceso; 404 si el recurso no pertenece al padre.

Fechas en ISO 8601 UTC; el cliente las muestra en America/Bogota. Pesos en kg con 3 decimales.

**Actores**:
- **Tripulación**: Conductor/Auxiliar asignado (`transport_routes.execute`, alcance por asignación de la 014).
- **Logística**: del transportador.
- **Planta**: OPERACIONES o ADMINISTRADOR de la organización receptora (`unload_receptions.weigh`), con acceso por su Solicitud de Descargue.
- **Staff**: personal de EcoLink.

## 1. Recepción en el recorrido (transportador)

### GET `/collection-routes/{route}/stops/{stop}/reception`

Tripulación o Logística, con la parada UNLOAD y su llegada registrada. La primera llamada crea la recepción en `OPEN` y fija el modo. Exige:
- recolecciones del descargue resueltas;
- manifiestos de cargue firmados (`MANIFEST_NOT_SIGNED`, como hoy).

T038a (B1, aclaración 18): si el descargue no tiene Solicitud de Descargue pero recibe un remanente de un parcial anterior de la misma receptora, al crear la recepción se crea en la misma transacción la UR de esa planta y recorrido (como `syncForRoute()`: número `SOL-…`, `SUBMITTED` o `EXTERNAL` si es gestor de referencia, `transport_route_id`, `receiving_branch_id`) con una línea por ítem del remanente (`requested_quantity` = kg pendientes, `unit_of_measure = KG`), y se liga a la parada. Si la planta ya tiene UR en el recorrido, se reutiliza y se le agregan las líneas del remanente que no tenga activas. Sin remanente ni UR sigue el 422 en `stop`.

US4 (T027): cada grupo trae además `remainder_kg` (parte de lo cargado que viene del remanente de un parcial anterior), `pending_unload` y, si el grupo es parcial, `estimated_split { is_estimate: true, items[] { transport_schedule_item_id, loaded_weight_kg, unloaded_weight_kg, remaining_weight_kg } }` (reparto proporcional ESTIMADO, no es "la macro"). `still_on_board` puede traer `reason: "REMAINDER"` (remanente para otra receptora, `unload_stop_id: null`).

Respuesta 200:

```json
{ "reception": {
    "id": 5, "status": "OPEN", "mode": "PLATFORM|EXTERNAL", "version": 1,
    "plant": { "id": 27, "name": "Planta Mosquera P1" }, "receiving_organization": { "id": 7, "name": "…" },
    "groups": [{ "id": 11, "treatment": { "id": 3, "name": "Incineración" }, "gestor": { "id": 7, "name": "Veolia" },
                 "waste_count": 12, "generator_count": 7, "loaded_weight_kg": "340.000", "missing_weight_count": 0,
                 "declared_unload_kg": null, "partial_reason": null, "remaining_kg": "0.000",
                 "received_weight_kg": null, "discrepancy_kg": null, "discrepancy_percentage": null,
                 "tolerance_percent": null, "requires_conciliation": false }],
    "still_on_board": [{ "treatment": {…}, "gestor": {…}, "loaded_weight_kg": "85.000", "reason": "OTHER_PLANT" }],
    "receipts": [{ "id": 90, "original_filename": "manifiesto-veolia.pdf", "uploaded_at": "…" }],
    "manifest_unload": { "id": 3, "manifest_number": "MDE-2026-000001", "status": { "code": "GENERATED", "name": "Generado" } } | null,
    "permissions": { "can_declare": true, "can_weigh": false, "can_upload_receipt": false, "can_close": false }
} }
```

### Recepción en el detalle del recorrido

`GET /collection-routes/{id}` trae en cada parada UNLOAD `reception: { id, status, mode, requires_conciliation } | null`. Es `null` mientras nadie haya abierto la recepción: este detalle no la crea (la abre `GET …/reception`). Las paradas de recolección no traen la clave. Se carga junto con las paradas (una sola consulta, sin N+1).

### POST `/collection-routes/{route}/stops/{stop}/reception/declare`

Tripulación o Logística, con la recepción en `OPEN`:

```json
{ "expected_version": 1, "groups": [{ "id": 11, "declared_unload_kg": 340 }, { "id": 12, "declared_unload_kg": 60, "partial_reason": "Tambor con fuga" }] }
```

→ 200 `{ reception }` en `DECLARED`. Antes vuelve a validar las exigencias de la apertura y recalcula los grupos (conservan su id). 422:
- `RECEPTION_NOT_OPEN` (sin recepción abierta o ya declarada);
- `ROUTE_NOT_EXECUTING` (en `status`: el recorrido ya no está `EJEC`) y `STOP_NOT_PENDING` (en `stop`: la parada ya no está `PENDING`) -- revisión de código, hallazgo 2, igual que `weigh`;
- `DECLARED_EXCEEDS_LOADED` (`group_id`): solo si el grupo está completo (`missing_weight_count = 0`). Revisión de código, hallazgo 3: si el grupo tiene residuos sin peso (`missing_weight_count > 0`), `loaded_weight_kg` es solo lo que tiene peso y se puede declarar más; en ese caso `remaining_kg = 0` (nunca negativo), `partial_reason` no se pide y los ítems con peso bajan completos en el reparto estimado (lo de más queda en los sin peso, `unloaded_weight_kg` NULL). Declarar menos de lo cargado sigue siendo parcial (motivo obligatorio);
- `PARTIAL_REASON_REQUIRED`;
- `GROUP_NOT_IN_RECEPTION`;
- `GROUPS_MISSING` (falta algún grupo; `missing_group_ids`); un grupo repetido → 422 en `groups`.

409 `{ message, current_version }` si la versión no coincide.

Desde `DECLARED`, `POST …/stops/{pickup}/correct-quantities` de una recolección de ese descargue → 422 `RECEPTION_DECLARED` (con la recepción `OPEN` se permite y la siguiente consulta recalcula los grupos).

### POST `/collection-routes/{route}/stops/{stop}/reception/external-close`

Solo en modo `EXTERNAL`, recepción en `DECLARED`; lo hace la tripulación o Logística (`UnloadReceptionPolicy::closeExternal`; T029/T4: el servicio vuelve a verificar el modo y responde 403 en PLATFORM aunque se llame directo):

```json
{ "expected_version": 2, "groups": [{ "id": 11, "received_weight_kg": 204 }] }
```

Exige el recorrido `EJEC` (422 `ROUTE_NOT_EXECUTING` en `status`) y la parada `PENDING` (422 `STOP_NOT_PENDING` en `stop`) -- revisión de código, hallazgo 2. Exige al menos un comprobante subido antes de cerrar (`RECEIPT_REQUIRED`). Con el sexto comprobante: 422 en `file`, "Este descargue ya tiene el máximo de 5 comprobantes del gestor." (T028a). Calcula la diferencia y la tolerancia, pasa la recepción a `CLOSED` y la parada a `UNLOADED`. → 200 `{ reception }` (vista del transportador). No genera MDE.
- En una recepción PLATFORM → 403 (FR-005).
- 422 `RECEPTION_NOT_DECLARED` si no está en `DECLARED`; `GROUP_NOT_IN_RECEPTION` / `GROUPS_MISSING` como en `declare`; 409 con `current_version`.
- `weighed_by`/`weighed_at` guardan quién registró lo recibido (la tripulación o Logística).
- T028a (aclaración 11): la Solicitud de Descargue de esa planta pasa a `EXTERNAL_CLOSED` cuando ya no le queda otro descargue pendiente en el recorrido (dos descargues en la misma planta comparten UR).

### Campo `received_weight_declared_by` (T029, N3)

Toda vista de la recepción (transportador, planta y listados `side=plant|carrier`) trae `received_weight_declared_by`: `CARRIER` en EXTERNAL (lo registra el transportador con el comprobante del gestor) y `PLANT` en PLATFORM. Se deriva del modo.

### Comprobante

`POST /files` con `entity_type=UNLOAD_RECEPTION`, `entity_id`, `file_category=UNLOAD_RECEIPT` y `file` (pdf o imagen, máximo 10 MB, hasta 5 archivos). Para la descarga se usa `GET /files/{id}/download`, autorizada por la policy de la recepción.
- Subir y borrar (`UnloadReceptionPolicy::update`): tripulación asignada o Logística, solo en EXTERNAL y mientras no esté `CLOSED` (después, 403).
- Ver y descargar (`UnloadReceptionPolicy::view`): quien ejecuta o ve el recorrido, o la planta en PLATFORM. Otra organización → 403.
- La recepción expone `receipts[] { id, original_filename, mime_type, file_size_bytes, uploaded_at }`.

### POST `/collection-routes/{route}/stops/{stop}/unload` (retirado)

410 `{ message: "El descargue se registra en la recepción del punto." }`.

### Salida del punto (spec 014)

`depart` en una parada UNLOAD exige la recepción `CLOSED`. Si no lo está: 422 `RECEPTION_NOT_CLOSED` con `reception_status` (`null` sin recepción) y `missing`, una lista con uno de:
- `DECLARATION`: falta declarar lo que se descarga (sin recepción u `OPEN`);
- `PLANT_WEIGHT`: "falta el peso de la planta" (PLATFORM, `DECLARED`);
- `SIGNATURES`: "faltan las firmas del manifiesto" (PLATFORM, `WEIGHED`);
- `RECEIPT`: "falta el comprobante y registrar lo descargado" (EXTERNAL).

## 2. Recepción en la planta (OPERACIONES de la receptora)

### GET `/unload-receptions?status=DECLARED`

Lista las recepciones PLATFORM de las plantas de la organización del usuario (`unload_receptions.weigh`, por su Solicitud de Descargue), ya declaradas: las `OPEN` no salen. Filtros `status` (`DECLARED|WEIGHED|CLOSED`) y `requires_conciliation`. Respuesta `{ data: [reception], meta: { current_page, last_page, per_page, total } }`. Sin el permiso o del staff → 403.

Cada `reception` (vista de planta): `id, status, mode, version, requires_conciliation, plant, receiving_organization, route { route_code, carrier_name, vehicle_plate, driver_name }, arrived_at, declared_at, weighed_at, closed_at, groups[], manifest_unload, permissions { can_weigh }`. Respeta el enmascarado de cadena y delegada: sin `still_on_board`, sin residuos ni paradas de los Generadores (de los sin peso, solo `missing_weight_count`).

### GET `/unload-receptions/{reception}`

Detalle con la misma vista de planta. Sin datos de otros puntos del recorrido. Una recepción `OPEN` de su planta → 404; fuera de su planta → 403.

### POST `/unload-receptions/{reception}/weigh`

Modo `PLATFORM`, recepción en `DECLARED`:

```json
{ "expected_version": 2, "groups": [{ "id": 11, "received_weight_kg": 343.2 }] }
```

- Calcula la diferencia con la tolerancia del gestor y la copia en el grupo.
- Fija `requires_conciliation`.
- Genera el manifiesto `MDE-…` en `GENERATED` con su snapshot.
- La recepción pasa a `WEIGHED`.

→ 200 `{ reception }` (vista de planta). El transportador, el staff y otra organización reciben 403 (FR-005); en EXTERNAL, 403. 422 `RECEPTION_NOT_DECLARED` si no está en `DECLARED`; `GROUP_NOT_IN_RECEPTION` / `GROUPS_MISSING` como en `declare`; 409 con `current_version`.

- `discrepancy_kg = recibido − declarado`; `discrepancy_percentage` sobre lo declarado, a 2 decimales. Si lo declarado es 0, el porcentaje es `null` y concilia si se recibió algo.
- T029 (T7): exige además el recorrido `EJEC` (422 en `status`) y la parada `PENDING` (422 en `stop`); desde la revisión de código (hallazgo 2) llevan `code` `ROUTE_NOT_EXECUTING` / `STOP_NOT_PENDING` (también en `reweigh`, `declare` y `external-close`).
- `permissions` de la vista de planta: `{ can_weigh, can_reweigh }`.

### POST `/unload-receptions/{reception}/reweigh` (T029, aclaración 15)

La planta (OPERACIONES o ADMINISTRADOR de la receptora, `unload_receptions.weigh`, misma autorización que `weigh`) corrige el peso **antes de las dos firmas**:

```json
{ "expected_version": 3, "reason": "Báscula descalibrada", "groups": [{ "id": 11, "received_weight_kg": 341.0 }] }
```

- Recepción `WEIGHED` con el MDE en `GENERATED` o `PARTIALLY_SIGNED`; recorrido `EJEC` y parada `PENDING`.
- Recalcula diferencia, tolerancia y conciliación de cada grupo (mismo cálculo de `weigh`); `weighed_by/at` = quien corrige.
- El MDE vigente pasa a `VOIDED` (`is_active = false`, `void_reason`, `voided_by`, `voided_at`, `retention_until` = anulación + 5 años) y `replaced_by_manifest_unload_id` apunta al nuevo. **Sus firmas se conservan** (no se borran ni se copian).
- Se genera un MDE nuevo en `GENERATED` con el siguiente número `MDE-{año}-{NNNNNN}` y su instantánea; la recepción enlaza el nuevo y sigue `WEIGHED`. Las firmas empiezan de cero (RECEIVER y luego CARRIER).
- → 200 `{ reception }` (vista de planta).
- 422 `RECEPTION_NOT_WEIGHED` (todavía no se pesó); 422 `MANIFEST_SIGNED` si ya hay dos firmas (la recepción está `CLOSED`: la diferencia va a conciliación); 422 en `reason` (obligatorio, máx. 2000); `GROUP_NOT_IN_RECEPTION` / `GROUPS_MISSING` como en `weigh`; 409 con `current_version`.
- Transportador, staff, otra organización o EXTERNAL → 403.
- El MDE anulado se sigue viendo por `GET /manifest-unloads/{id}` con `status.code = VOIDED`, `void { reason, voided_at, voided_by }`, `replaced_by { id, manifest_number }`; el nuevo trae `replaces`. Firmar el anulado → 403/422.

### POST `/manifest-unloads/{manifest}/signatures`

Igual que en la 013:

```json
{ "role": "RECEIVER|CARRIER", "signature_png": "data:image/png;base64,…", "expected_version": 1 }
```

- **RECEIVER**: firma OPERACIONES de la receptora, con su persona.
- **CARRIER**: firma el conductor o el auxiliar asignado, con su ficha y `signer_capacity`. Si es la misma persona que firmó como RECEIVER → 422 `SAME_SIGNER` en `role` (T029/T2, aclaración 13: aplica siempre, también cuando la receptora es la organización transportadora).
- El orden es RECEIVER y luego CARRIER. Ambas son en sitio (`capture_mode` ON_SITE; aclaración 6). El campo de la imagen se llama `signature_png`, como en la 013.
- `manifest_unloads.receiver_person_id` (NOT NULL en la Fase 5) pasa a nullable para los manifiestos de recorrido y se llena con la persona de quien firma como RECEIVER; un usuario OPERACIONES sin persona no puede firmar (422).
- `driver_signer_person_id` también pasa a nullable y se llena con la persona de quien firma como CARRIER. Un CHECK sigue exigiendo las dos personas en los manifiestos de la Fase 5 (sin parada).
- Con las dos firmas: el manifiesto queda `SIGNED`, se genera el PDF inmutable, la recepción pasa a `CLOSED` y la parada a `UNLOADED`.
- 409 `{ message, current_version }` si cambió la versión del manifiesto. La imagen inválida → 422 en `signature_png`.
- Respuesta `{ manifest_unload }` con `id, manifest_number, status, version, content_hash, document_hash, content` (la instantánea), `signed_at, retention_until, has_pdf, signatures[] { role, signer_name, signer_capacity, capture_mode, signed_at }, permissions { can_sign_receiver, can_sign_carrier }`.
- Flujo viejo de la Fase 5: `/signatures` sobre un manifiesto sin recorrido → 422; `POST /manifest-unloads/{id}/sign` sobre uno de recorrido → 422. La imagen de la firma no se sirve por `/files` (403) y ni el PDF ni las firmas se borran.

- Aclaración 13: la instantánea trae `receiver_is_carrier` (la receptora es la organización del recorrido) y el PDF lo indica junto al transportador: "(Receptora = transportador)".
- T029 (T1): `cancel`, `complete`, `inspect-items` y `generate` de la Fase 5 sobre un MDE de recorrido → 403 (`ManifestUnloadPolicy::manage/cancel`). El flujo viejo no cambia.
- T029 (T5): `GET /manifest-unloads` (listado de la Fase 5) no incluye `content_snapshot`; la instantánea solo sale por el detalle.

### GET `/manifest-unloads/{manifest}` y `/pdf`

Ver (para un manifiesto de recorrido, con la forma de arriba) y descargar (el PDF solo si coincide con su huella; si no, 409; sin PDF todavía, 404). Lo pueden hacer:
- la receptora;
- el transportador (tripulación asignada dentro de su ventana, o Logística);
- el staff.

## 3. Tolerancia

### PUT `/organizations/{organization}/business-roles/{businessRole}/unload-tolerance`

Cuerpo `{ unload_tolerance_percent: 2.5 | null }`, con un valor entre 0 y 100 (el 422 nombra el atributo "porcentaje de tolerancia", T038a M1). Solo para el rol que trata residuos o el rol SUBGESTOR (aclaración 10, T014a); otro rol → 422.
- Rol SUBGESTOR: su ADMINISTRADOR (`organizations.update_unload_tolerance` y misma organización) o el staff. Se aplica cuando la receptora es el Subgestor (delegada).
- Si la organización opera en la plataforma: su ADMINISTRADOR (`organizations.update_unload_tolerance` y misma organización) o el staff.
- T029 (T9): el permiso se llamaba `organizations.update`; se renombró y el anterior se retira de las bases ya sembradas. `PUT /organizations/{id}` sigue siendo solo del staff.
- T029 (T8): con varios roles que tratan residuos, la tolerancia aplicada es la del rol principal (`is_primary_role`) y después la del menor `business_role_id`.
- Si es de referencia: solo el staff.

### GET `/my-organization/unload-tolerances`

Tolerancia de la organización PROPIA del usuario (`tenant_organization_id`), para el ADMINISTRADOR o cualquiera con `organizations.update_unload_tolerance`. Respuesta 200:

```json
{ "data": [{ "business_role_id": 4, "code": "GESTOR", "name": "Gestor", "unload_tolerance_percent": "2.50" | null, "can_edit": true }] }
```

- Lista las filas activas de los roles que admiten tolerancia (los que tratan residuos y SUBGESTOR, aclaración 10). Si no tiene ninguno, `data: []`.
- `can_edit` aplica las mismas reglas que el PUT (`UnloadTolerance::ownAdminCanEdit`): un rol que trata residuos de un gestor de referencia → `false` (solo el staff lo edita).
- Sin el permiso → 403. El staff → 403: no tiene organización propia de gestor; consulta el detalle de la organización.

El detalle de la organización expone `gestor_unload_tolerance_percent` (rol que trata residuos) y `subgestor_unload_tolerance_percent` (rol SUBGESTOR).

## 4. Pendientes

- `GET /unload-receptions/pending-unload`: Logística del transportador (`transport_schedules.read`, su organización; tripulación y staff → 403). Lista los grupos con `pending_unload`: `{ data: [{ group_id, reception_id, route { id, route_code }, stop_id, plant, treatment, gestor, remaining_kg, partial_reason, closed_at }], meta }`.
- `GET /unload-receptions?requires_conciliation=1`: transportador y receptora. Lista lo pendiente de conciliación (FR-013).
  - `side=plant` (por defecto con `unload_receptions.weigh`): la vista de la planta de §2.
  - `side=carrier` (por defecto sin ese permiso): Logística del transportador; las recepciones de los recorridos de su organización en los dos modos, con la vista de la planta más `route.id`, `stop_id` y `permissions` del transportador.
- Revisión de código (hallazgos 4 y 5): los tres listados filtran el acceso en la consulta -- planta: receptora + Solicitud de Descargue accesible; transportador y `pending-unload`: recorridos (trip) de su organización --, así que `meta.total` y `meta.last_page` cuentan solo lo visible; y cargan las filas por lote (sin N+1).

## 5. Anular la llegada a un descargue (ajuste sobre la 014)

`POST …/checkpoints/{checkpoint}/void` de la llegada a una parada UNLOAD cuya recepción está `DECLARED` o `WEIGHED` → 422 `RECEPTION_EXISTS` con `reception_status` (con `CLOSED` la parada ya está `UNLOADED`: sigue el 422 `OUTCOME_EXISTS`). Con la recepción `OPEN` se anula como antes. `can_void` de esa llegada es `false`.

## 6. Archivos (T029, T6)

`GET /files/{id}/download` responde siempre con `X-Content-Type-Options: nosniff` y `Content-Security-Policy: sandbox` (además de `Content-Disposition: attachment`).

## 7. Solicitud de Descargue de un gestor externo (T028a, aclaración 11)

Estados nuevos del catálogo `unload_request_statuses`:

| Código | Nombre | Final |
|---|---|---|
| `EXTERNAL` | Gestor externo, sin aprobación en EcoLink | no |
| `EXTERNAL_CLOSED` | Cerrada con el comprobante del gestor externo | sí |

- `syncForRoute()` crea la UR de una planta de gestor de referencia (mismo criterio que `UnloadReceptionService::modeFor()`) directamente en `EXTERNAL`; una `SUBMITTED` existente pasa a `EXTERNAL` si la receptora quedó de referencia, y vuelve a `SUBMITTED` si vuelve a operar en EcoLink.
- `EXTERNAL` no tiene decisor (`pending_decider_organization_id = null`), no sale en `?status=SUBMITTED` y `approve`/`reject` no aplican (no hay transición).
- Al cerrar la recepción externa pasa a `EXTERNAL_CLOSED` (transición automática), cuando no le queda otro descargue pendiente del recorrido. Una UR que todavía estaba `SUBMITTED` pasa por `EXTERNAL` en el mismo cierre.
- Transiciones sembradas: `SUBMITTED ↔ EXTERNAL` y `EXTERNAL → CANCELLED` (LOGÍSTICA y ADMINISTRADOR), `EXTERNAL → EXTERNAL_CLOSED` (automática).

## 7b. Solicitud de Descargue de una planta de EcoLink: "Recibida" (T038a, aclaración 17)

| Código | Nombre | Final |
|---|---|---|
| `RECEIVED` | Recibida | sí |

- Al cerrar una recepción PLATFORM (segunda firma del MDE), la UR de esa planta pasa a `RECEIVED` (transición automática, sin rol) desde `SUBMITTED`, `INTERMEDIARY_APPROVED` o `APPROVED`, cuando no le queda otro descargue pendiente del recorrido. No exige aprobación previa.
- `RECEIVED` no tiene decisor (`pending_decider_organization_id = null`), no sale en `?status=SUBMITTED` y `syncForRoute()` no la toca.

## 8. Planificación: planta de otro gestor (T029, aclaración 16)

Al guardar (`POST`/`PUT /collection-routes`) y al confirmar:

- Una recolección no se asigna a la planta de **otro gestor**: la organización de la planta trata residuos y no es la dueña de la sede del tratamiento aprobado de sus residuos. La asignación toma primero un descargue posterior que corresponda; si solo queda el de otro gestor → 422 `code: PLANT_NOT_TREATMENT_BRANCH` con `errors["stops.N.unload_branch_id"]` (N = la parada de descargue). Al confirmar → 422 en `stops.N.unload_stop_id` (N = la recolección).
- Excepción: la delegada con la planta del Subgestor (organización del recorrido). La sede del gestor de referencia en la delegada (T025a) es del propio gestor, así que pasa.
- Sigue siendo **solo advertencia** `PLANT_NOT_TREATMENT_BRANCH`: otra sede del mismo gestor, y la sede de una organización que no trata residuos (transportador autorizado, Subgestor en la cadena).
- **Residuo adicional en el punto** (spec 014, `POST …/stops/{stop}/additional-wastes`): misma regla con el gestor del tratamiento del residuo que se agrega → 422 `code: PLANT_NOT_TREATMENT_BRANCH` con `errors.unload_stop_id`, sin escribir nada. Los demás casos siguen con la advertencia en `warnings`. El `GET` de elegibles agrega por residuo `unload_stop_ids`: los descargues de `unload_stops` válidos para ese residuo (sin la planta de otro gestor; puede venir vacío). `unload_stops` no cambia.
- **`GET /collection-routes/unload-branches?service_request_ids[]=…`**: no lista una planta que sea de otro gestor para **todas** las solicitudes dadas (gestores = dueños de la sede del tratamiento de sus ítems ACEPTADOS). Si sirve a alguna se lista, porque la lista es una sola para el editor; la validación por recolección queda al guardar/confirmar. Sin `service_request_ids` no hay contexto y no se filtra.
