# API Contracts: spec 028

Prefijo `/api/v1/admin`. Errores de negocio `{message, errors, code, …}`. Fuera de alcance → 404 idéntico al inexistente. Concurrencia con `expected_version` → 409.

## §1 Manejo de grupos de una recepción (FR-001–FR-003, FR-016)

- `GET unload-receptions/{id}` (existente, vista de planta): cada grupo agrega
  `handling: {mode, suggested_mode, grouped_name, version, can_change, locked_reason, lots: [{uuid, kind, name, unloaded_kg, conciliated_kg, treated_kg, certified_kg}]}`.
- `PUT reception-group-handlings/{id}` `{expected_version, mode, grouped_name?}` → 200 handling.
  - 422 `HANDLING_LOCKED` si algún lote del grupo tiene inputs, cierres, compromisos o (027) estancias.
  - 422 `NAME_REQUIRED` si GROUPED sin nombre (se propone "Agrupado {tratamiento} · {número MDE}").
  - Permiso: `treatments.executions.manage` + rol ADMINISTRADOR u OPERACIONES de `gestor_organization_id`.

## §2 Tratamientos (cambios a la spec 025)

- `GET treatment-executions/pending` → filas por **lote**: `{lot_uuid, kind, name, generator?, service_request?, waste?, treatment, branch, weighed_at, cap_kg, treated_kg, closed_kg, in_progress_kg, balance_kg, available_kg, distribution: CONFIRMED|PENDING}`. En GROUPED, `generator`, `service_request` y `waste` son null y se agrega `generators_count`, `wastes_count`.
- `POST treatment-executions` `{lot_uuids:[...], branch_id?}` (reemplaza `line_ids`).
- `PUT treatment-executions/{uuid}`: `inputs:[{lot_uuid, quantity_kg}]`, `add_lot_uuids`, `remove_lot_uuids` (reemplazan los de `line_id`). Errores existentes conservan su código; `QUANTITY_EXCEEDS_BALANCE` trae `lot_uuid` y `available_kg`.
- `POST treatment-executions/balance-closures` `{lot_uuid, quantity_kg?, justification}` (reemplaza `POST …/lines/{line}/close-balance`). PER_WASTE sin distribución → 422 `DISTRIBUTION_REQUIRED`.
- Detalle: `inputs[]` por lote `{lot_uuid, kind, name, generator?, service_request?, waste?, weighed_at, cap_kg, balance_kg, quantity_kg}`.

## §3 Certificados (cambios a la spec 021)

- `GET certificates/{uuid}`: `treatment_summary` por ítem pasa a `{lots:[{lot_uuid, kind, name, needed_kg, available_kg, missing_kg}], ready: bool, treated_from, treated_until, methods}` (fechas y métodos: en borrador, vista previa de la asignación; en emitido, lo comprometido).
- `GET certificates?tab=…&ready_to_issue=1`: filtro de borradores listos (FR-012).
- `POST certificates/{uuid}/issue` (existente): 422 `TREATMENT_PENDING` con `missing:[{lot_uuid, name, needed_kg, available_kg, missing_kg}]`; emisión atómica con compromisos (FR-009).
- Revocar (existente): libera compromisos (FR-011).

## §4 Distribución

- Anular: se elimina 422 `TREATMENT_EXISTS`; se mantiene `CERTIFIED`.

## §5 Resumen de cantidades (FR-019–FR-025)

- `GET service-requests/{id}` (existente): cada ítem agrega `quantities: {initial_kg, loaded_kg, unloaded_kg, conciliated_kg, distributed_kg, treated_kg, certified_kg}`, `treatment_status` (PENDING | IN_PROGRESS | TREATED | CERTIFIED) y `can_correct: [stages]`. El gestor solo ve las etapas desde descargada de sus ítems; el generador y el Subgestor, todo lo de su ítem.
- `GET service-request-items/{id}/quantity-history` → `[{stage, old_kg, new_kg, source, reason, user:{name}|null, created_at}]` (mismas reglas de visibilidad; el nombre del usuario solo para su propia organización y staff).
- `GET received-lots/{uuid}/quantity-history` → historial del lote (gestor dueño y staff).
- `POST service-request-items/{id}/quantity-corrections` `{stage: INITIAL|LOADED|UNLOADED|CONCILIATED, value_kg, reason}` → 200 ítem.
  - 403 si el usuario no es ADMINISTRADOR de la organización responsable de esa etapa ni staff.
  - 422 `STAGE_NOT_CORRECTABLE` para DISTRIBUTED, TREATED, CERTIFIED; `REASON_REQUIRED`; `value_kg` 0–999.999.999,999 con 3 decimales.
  - Permiso nuevo `waste_quantities.correct` (ADMINISTRADOR) + staff.

## Detalles de la implementación (backend, 2026-11-28)

Ajustes respecto de lo de arriba, para el agente web. Rutas reales con prefijo `/api/admin` (como el resto del proyecto).

### §1 Manejo de grupos
- `handling` solo viene en `GET unload-receptions/{id}` (detalle de planta) y solo para el gestor del grupo y el staff; en los listados de recepciones el campo es `null` (evita N+1).
- `handling` = `{id, mode, suggested_mode, grouped_name, proposed_name, version, can_change, locked_reason, lots}`; se agregan `id` (para el PUT) y `proposed_name` (para precargar). `lots[].name` = el nombre del agrupado, o el residuo si es Por residuo.
- `PUT reception-group-handlings/{id}` responde `{data: handling}`. Códigos: 409 `HANDLING_CHANGED` (versión distinta; código nuevo); 422 `HANDLING_LOCKED`; 422 `NAME_REQUIRED` (trae `proposed_name`). Renombrar un agrupado sin cambiar el modo se permite aunque tenga movimiento (FR-003 bloquea solo la elección). Un tratamiento anulado también bloquea el cambio de modo (sus entradas siguen apuntando al lote).
- Acceso: sin `treatments.executions.manage` → 403 antes de buscar; otra organización o inexistente → 404 idéntico; staff o usuario del gestor sin rol OPERACIONES ni ADMINISTRADOR → 403.

### §2 Tratamientos
- Pendientes, una fila por lote: `lot_uuid, kind, name, generator, service_request, waste, generators_count, wastes_count, weighed_at` (+ alias `received_at`), `cap_kg, distributed_kg, distribution (CONFIRMED|PENDING), treated_kg, closed_kg, in_progress_kg, balance_kg, available_kg, difference_kg`, más los que ya existían (`gestor_organization_id, treatment, branch, receiving_branch, eligible_branches`). `generators_count`/`wastes_count` siempre vienen (null en Por residuo). Se quitan `line_id` y `committed_kg` (ahora `in_progress_kg`).
  - `balance_kg` = saldo que se muestra (agrupado: tope − tratado − cerrado; Por residuo con distribución: distribuido − tratado − cerrado, negativo = diferencia; sin distribución: el remanente del grupo).
  - `available_kg` = lo que el grupo todavía admite (control duro por grupo, R3).
- `POST treatment-executions`: sigue exigiendo `branch_id` y `treatment_id`; `lot_uuids` (uuid) reemplaza `line_ids`.
- `PUT treatment-executions/{uuid}`: `inputs[].lot_uuid`, `add_lot_uuids`, `remove_lot_uuids`. Los códigos se conservan (`LINE_NOT_PENDING`, `DIFFERENT_TREATMENT_OR_BRANCH`, `UNKNOWN_LINE`, `ZERO_QUANTITY`, `QUANTITY_EXCEEDS_BALANCE`); sus datos traen `lot_uuids`/`lot_uuid`. `QUANTITY_EXCEEDS_BALANCE` trae `{lot_uuid, available_kg, balance_kg}` (`balance_kg` = `available_kg`, alias de la 025).
- Detalle: `inputs[]` = campos del lote + campos de saldo de arriba + `balance_kg` = lo que el lote todavía puede tomar en este tratamiento + `quantity_kg`.
- `POST treatment-executions/balance-closures` `{lot_uuid, quantity_kg?, justification}` → `{data: {lot_uuid, ...campos de saldo}}`. Sin `quantity_kg` cierra todo el saldo. Códigos: `DISTRIBUTION_REQUIRED`, `NO_BALANCE`, `LINE_IN_PROGRESS`, `NO_TREATMENT_YET`, `QUANTITY_EXCEEDS_BALANCE` (trae `lot_uuid`, `available_kg`); uuid mal formado o ajeno → 404. Se elimina `POST …/lines/{line}/close-balance`.

### §3 Certificados
- `treatment_summary` por ítem: `{lots, ready, treated_from, treated_until, methods, executions, balance_kg, is_treated}`. Se conservan `executions`, `balance_kg` (= lo que falta) e `is_treated` (= `ready`). `lots` y `executions` solo para el gestor emisor y el staff; vacíos para generador, Subgestor y matriz (el disponible de un agrupado suma kilos de otros generadores). En un emitido: `lots[].needed_kg` = lo comprometido y `available_kg` = null.
- 422 `TREATMENT_PENDING` trae `missing:[{lot_uuid, kind, name, needed_kg, available_kg, missing_kg}]` y conserva `pending:[{item_id, waste, generator, balance_kg}]`.
- `GET certificates?tab=drafts&ready_to_issue=1`: el filtro solo aplica a `drafts`. Las filas de `drafts` traen además `ready_to_issue: bool`.

### §4 Distribución
- También desaparece la condición de tratamientos en `permissions.annul`.

### §5 Resumen de cantidades
- `quantities` trae solo las claves que el actor ve: generador, matriz, Subgestor y staff, las 7; el gestor del residuo, las 5 desde `unloaded_kg`; los demás, `{}`. Las columnas `*_kg` crudas no salen en el JSON del ítem.
- `treatment_status` suma `CERTIFIED`.
- Historiales: `{data: [...]}`. El del ítem responde 404 si el actor no ve el residuo, y el gestor solo recibe sus etapas. El del lote pide `treatments.executions.read` (403) y ser el gestor dueño o staff (404).
- Corrección: orden 403 (sin `waste_quantities.correct`) → 404 (no ve el residuo) → 422 por campo (`stage` entre las 7 etapas, `value_kg`) → 422 `STAGE_NOT_CORRECTABLE` (trae `process`) → 422 `REASON_REQUIRED` → 403 (no es el ADMINISTRADOR responsable de la etapa ni staff). Responde `{data: {id, quantities, can_correct}}`.
- `waste_quantity_events.source` admite además `HANDLING_CHANGE` (lotes recreados al cambiar el modo).

### Auditoría (FR-017)
`RECEPTION_GROUP_HANDLING_CHANGED`, `CERTIFICATE_LOTS_COMMITTED`, `CERTIFICATE_LOTS_RELEASED`, `WASTE_QUANTITY_CORRECTED` (sin el motivo).

### Decisiones del 2026-11-28 (Clarifications 19 a 21)
- **Origen heredado (Clarification 19).** `certificate_lot_commitments.is_legacy`; el CHECK exige exactamente uno entre tratamiento, cierre o heredado, y solo la migración crea compromisos heredados. En el `treatment_summary` de un certificado emitido, cada lote trae `legacy_kg` (los kilos respaldados como "emitido antes de Tratamientos"; `0.000` si no hay). Los compromisos heredados cuentan como comprometidos: el disponible del lote nunca queda negativo.
- **Cierre fuera del tope del grupo (Clarification 20).**
  - `available_kg` (lo que el grupo todavía admite) = tope − tratado − en curso del grupo; ya no resta lo cerrado.
  - El cierre de saldo se limita al saldo del lote: si se pasa, 422 `QUANTITY_EXCEEDS_BALANCE` con `available_kg` = el saldo del lote.
  - Por residuo sin distribución, `balance_kg` = tope − tratado del grupo.
- **Cargada desde la parada (Clarification 21)**, dentro de `collection-routes/{route}/stops/{stop}` (parada de recolección; `{scheduleItem}` = `transport_schedule_item_id`, el id que ya usa "Recogido"):
  - `POST …/items/{scheduleItem}/loaded-correction` `{value_kg, reason}` → `{data: {transport_schedule_item_id, loaded_kg}}`.
    - Quien no ve el recorrido → 403 "No tiene acceso a este recorrido.". Quien lo ve sin ser de su organización (ni staff) → 403.
    - Parada de descargue, o ítem que no es de la programación de la parada → 404.
    - Sin `waste_quantities.correct` o sin el rol ADMINISTRADOR (salvo staff) → 403.
    - 422 por campo; motivo vacío → 422 `REASON_REQUIRED`.
  - `GET …/items/{scheduleItem}/loaded-history` → `{data: [...]}` con la misma forma del historial del ítem, solo la etapa LOADED y las mismas reglas de acceso (sin el permiso de corrección).

### Revisión de seguridad (2026-11-28)
- **Cierre de saldo de un agrupado (Clarification 22).** `POST treatment-executions/balance-closures` acepta multipart con `evidences[]`: PDF, JPG o PNG de hasta 10 MB, máximo 10 archivos (la misma validación que las evidencias de tratamiento).
  - Si lo cerrado del agrupado con este cierre supera el 5 % del tope (`TreatmentExecutionService::GROUPED_CLOSURE_FREE_PERCENT`): sin el rol ADMINISTRADOR, 422 `CLOSURE_REQUIRES_ADMIN` (con `free_limit_kg` y `closed_kg`); sin evidencias, 422 `EVIDENCE_REQUIRED`.
  - Las evidencias quedan en `files` (`entity_type = TREATMENT_BALANCE_CLOSURE`, `file_category = CLOSURE_EVIDENCE`) y en `waste_treatment_balance_closure_files`. Todavía no hay endpoint de descarga.
  - La auditoría `TREATMENT_BALANCE_CLOSED` trae `exceeds_free_limit` y `evidence_file_ids`. En la base, un trigger diferido exige la evidencia.
- **Manejo (§1).** Se agrega `can_rename` (renombrar un agrupado, también con movimiento). `can_change` queda solo para elegir el modo. Un PUT sin cambios responde 200 sin subir la versión ni auditar. La auditoría trae `renamed` real, `from_name` y `to_name`.
- **Solicitud (§5).** Cada ítem trae `lot_kind`: `GROUPED`, `PER_WASTE` o `null` (`GROUPED` si alguna parte está en un agrupado).
- **Historiales.** Cada fila trae `user_hidden`. `user: null` con `user_hidden: false` es el sistema o la carga inicial; `user_hidden: true` es alguien de otra organización.
- **Parada.** Cada ítem de la parada en `GET collection-routes/{id}` trae `can_correct_loaded`. La corrección exige la parada Recogida (o Descargada); si no, 422 `STOP_NOT_COLLECTED`.
- **Bandeja (B6).** `ready_to_issue=1` evalúa como máximo los 200 borradores más recientes de la pestaña (`CertificateInboxQuery::READY_TO_ISSUE_LIMIT`). La respuesta trae `meta.ready_to_issue_limit` y `meta.ready_to_issue_truncated`. La marca `ready_to_issue` de cada fila se calcula solo sobre la página.
- **Base de datos (sin cambio de contrato).**
  - El modo no cambia si el grupo tiene movimiento. La spec 027 debe sumar las estancias a esta regla.
  - Los compromisos se controlan también por lote: lo tratado más lo cerrado y, en Por residuo, lo distribuido.
  - Sin TRUNCATE en compromisos, manejos ni lotes.
  - La auditoría `CERTIFICATE_LEGACY_COMMITMENTS` deja una entrada por certificado con compromiso heredado.
  - Los rollbacks de 000001, 000002 y 000003 no corren en producción.

- **Evidencias de los cierres (Clarification 22).** Gestor dueño y staff, con `treatments.executions.read`. Sin el permiso → 403. Para los demás, o si el lote, el cierre o la evidencia no existen → 404 idéntico. La descarga genérica `files/{id}/download` no las sirve.
  - `GET treatment-executions/lots/{lot_uuid}/balance-closures` → `{data: [{uuid, quantity_kg, justification, closed_at, closed_by: {name}, evidences: [{uuid, name, size, uploaded_at}]}]}`.
  - `GET treatment-executions/balance-closures/{closure_uuid}/evidences/{file_uuid}` → el archivo como adjunto, con `X-Content-Type-Options: nosniff` y `Content-Security-Policy: sandbox`, como `downloadEvidence` de la spec 025.

### /code-review (2026-11-28)
- **Pendientes y saldos.** Cada fila (y los campos de saldo del detalle y del cierre) trae `free_closure_limit_kg`: el 5 % del tope en un agrupado, `null` en Por residuo. Junto con `closed_kg`, la web ya no repite la regla de la Clarification 22.
- **Emisión.** Si ni los tratamientos usados ni el ítem traen método, responde 422 `TREATMENT_PENDING` con `pending[{item_id, …}]` y `missing: []`.
- **Corrección a mano.** Corregir al mismo valor responde 200 sin evento en el historial ni auditoría.
- **Visibilidad.** Los transportadores del ítem (incluido un gestor que recoge con su propio recorrido) ven la etapa `loaded_kg` y su historial. `can_correct` siempre es un subconjunto de las claves de `quantities`.
- **Base de datos.** `waste_quantity_events.user_id` pasa a ON DELETE RESTRICT (el historial es legal y conserva a su autor; SET NULL chocaba con el trigger de solo inserción). Lo aplica la migración `2026_12_01_000004`.
