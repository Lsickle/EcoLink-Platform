# API Contracts: Solicitudes de evaluación

Prefijo `/api/admin`, autenticación con Sanctum.

## Nuevos

### `GET /wastes/{waste}/evaluation-counterparties`
Lista lo que muestra el modal del Generador (FR-001).
- **Auth**: el actor es dueño del residuo o personal de EcoLink, y tiene `treatment_approvals.create`.
- **200**: `{ "counterparties": [{ "id": 3, "legal_name": "EcoTrata S.A.S.", "tax_id": "900...", "role": "GESTOR", "has_active_request": false }] }`. Usa `CommercialCounterpartyService::counterpartiesFor()`. No incluye tratamientos.

### `POST /wastes/{waste}/evaluation-requests`
El Generador crea la solicitud raíz (FR-002 a FR-005).
- **Body**: `{ "recipient_organization_id": 3 }`. Cualquier `branch_treatment_id` → **422**.
- **422**: destinatario sin relación activa; ya hay una solicitud activa al mismo destinatario; residuo fuera de DEC o REV.
- **201**: la solicitud. El residuo pasa a REV. Se avisa al destinatario (FR-015).

### `GET /evaluation-requests?scope=received|sent&status=`
- `received`: el actor es de `recipient_organization_id`.
- `sent`: el actor es de `requested_by_organization_id`. Para el Generador, el destinatario visible es la contraparte raíz.
- Paginado, con `per_page` acotado a 100.

### `GET /evaluation-requests/{id}`
Detalle con los datos técnicos del residuo (corrientes, códigos UN, características, cantidades, archivos). Oculta al Generador cuando hay intermediario (R8).
- **Auth**: destinatario, solicitante o personal de EcoLink.

### `POST /evaluation-requests/{id}/forward`
El Subgestor reenvía (FR-010).
- **Body**: `{ "gestor_organization_id": 7 }`.
- **Auth**: el actor es del Subgestor destinatario y tiene `treatment_approvals.create`.
- **422**: G sin vínculo activo con S; G no opera en EcoLink (se indica usar la delegada); estado distinto de PENDING.
- **200**: la raíz queda FORWARDED y se crea la hija PENDING. Se avisa a G.

### `POST /evaluation-requests/{id}/assign-treatment`
El Gestor asigna el tratamiento (FR-007).
- **Body**: `{ "branch_treatment_id": 15 }`.
- **Auth**: el actor es del Gestor destinatario y tiene `treatment_approvals.evaluate`.
- **422**: tratamiento de otra organización, inactivo o sin capacidad de tratar el residuo; estado distinto de PENDING.
- **200**: crea la evaluación con `TreatmentApprovalCreator`. `forwarded_by` = S si la raíz fue a S. La solicitud (y su raíz) pasa a ASSIGNED. Si hubo reenvío, se avisa a S (FR-012).

### `POST /evaluation-requests/{id}/decline`
El destinatario declina (FR-014).
- **Body**: `{ "reason": "..." }`, obligatorio, máximo 1000 caracteres.
- **Auth**: destinatario con el permiso de su papel (Gestor `evaluate`, Subgestor `create`).
- **200**: la solicitud queda DECLINED.
  - Si es una hija, la raíz de S vuelve a PENDING y se avisa a S. El Generador no recibe aviso.
  - Si es una raíz, se avisa al Generador.
  - El estado del residuo se ajusta según data-model.md.

## Formas de respuesta (fijadas 2026-11-05, etapa 1)

- **Solicitud serializada** (listado y detalle):
  `{ id, uuid, waste_id, status, recipient_role, parent_request_id, waste_treatment_approval_id, decline_reason, declined_at, created_at, waste: {id, code, name}, requested_by_organization: {id, legal_name} | null, recipient_organization: {id, legal_name} }`.
  `requested_by_organization` es null cuando hay que ocultarle el Generador al destinatario (R8).
- **`GET /evaluation-requests`**: paginado plano de Laravel (`data`, `current_page`, `last_page`, `total`, ...), con `per_page` acotado a 100. Filtros: `scope` (received|sent), `status` y `waste_id` (opcional; solo dentro del alcance del actor).
- **`GET /evaluation-requests/{id}`**: `{ evaluation_request: {...solicitud, waste: {..., waste_stream_assignments, waste_un_codes, waste_hazard_characteristics, quantity, measurement_unit, physical_state, waste_category, files: [{id, original_filename, file_category}]}}, abilities: { can_assign, can_forward, can_decline, can_register_delegated } }`. El backend calcula las `abilities`; el cliente no deduce permisos.
- **POST** (`store`, `forward`, `assign-treatment`, `decline`): devuelven `{ evaluation_request }`. `assign-treatment` agrega `treatment_approval: {id}`.

## Modificados

- **`POST /wastes/{waste}/treatment-approvals`** (`storeForWaste`): solo queda el modo `offer` (Gestor vinculado ofrece su tratamiento). El dueño y el Subgestor reciben **403** y usan las solicitudes.
- **`POST /wastes/{waste}/delegated-treatment-approvals`**: acepta un `evaluation_request_id` opcional; si viene, enlaza la solicitud del Subgestor y la deja ASSIGNED.
- **`GET /wastes/{waste}`**: `treatment_approval_mode` pasa a `request` (dueño) / `offer` (Gestor vinculado) / `null`. Además, para el dueño y el personal de EcoLink, agrega `evaluating_organizations` (FR-018), calculado sobre el mismo "trabajo activo" de data-model.md:
  `[{ "organization": {"id": 9, "legal_name": "Subgestor S"}, "role": "SUBGESTOR", "stage": "PENDING|FORWARDED|IN_EVALUATION", "since": "2026-11-06T..." }]`.
  - **Generador**: una entrada por contraparte visible. Una cadena S→G se muestra como S con `stage` FORWARDED o IN_EVALUATION.
  - **EcoLink**: entradas reales. En una cadena se agrega `forwarded_to: {id, legal_name}`.
  - Para otros actores no se envía.
- **`GET /wastes/{waste}/treatment-approvals`** y **`GET /treatment-approvals/{id}`**: si el actor es del lado del Generador y la evaluación tiene intermediario, `organization` se reemplaza por la contraparte y no se envían datos que identifiquen al Gestor (FR-013).
- **Correos al Generador** (`WasteRejectedNotification` y los nuevos): nombran a la contraparte, no al Gestor real, cuando hay intermediario.
- **`GET /service-requests/eligible-wastes`** y el detalle de la solicitud de servicio: para el Generador, `gestor_name` y la organización de la evaluación muestran la contraparte cuando hay intermediario.
- **`GET /wastes/{waste}/activity`**: en los eventos de una evaluación con intermediario, el Generador ve la organización del Subgestor como actor, sin el usuario del Gestor.
- **`approveTechnical` / `approveFinal`**: sin cambios, porque toda evaluación nace con tratamiento.
- **`rejectTechnical`**: el regreso a DEC usa la regla de trabajo activo (R4).

## Correos nuevos

| Notificación | Para | Permiso |
|---|---|---|
| `WasteEvaluationRequestedNotification` | Destinatario de la raíz o del reenvío | Gestor `treatment_approvals.evaluate`; Subgestor `treatment_approvals.create` |
| `WasteEvaluationAssignedNotification` | Subgestor, cuando G asigna en un reenvío | `treatment_approvals.create` |
| `WasteEvaluationDeclinedNotification` | Solicitante: el Generador (raíz) con `wastes.update`, o S (hija) con `treatment_approvals.create` | — |
