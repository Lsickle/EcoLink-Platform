# Contratos API — Spec 019

Todas las rutas van bajo `/api/admin` (el prefijo real de `routes/api.php`), con autenticación Sanctum y `throttle` general (300 por minuto, spec 017). `agreed_by` y `responded_by` tienen la forma `{ user, organization } | null`, igual que `proposed_by`. Las organizaciones son `{ id, name }`.

Cuando algo no es visible, la respuesta es un **404 idéntico** al de un id inexistente (FR-016).

Los códigos de error 422 y 409 van en el cuerpo `{ message, code, errors }` (`CodedUnprocessable`).

## 1. `GET conciliations`

Bandeja (FR-020). Requiere el permiso `conciliations.read`.

Query:
- `tab`: `awaiting_me | awaiting_other | agreed | open | to_conciliate`. Para el staff solo valen `open | agreed | to_conciliate`; con otra pestaña, 422.
- `counterpart_organization_id?`
- `receiving_branch_id?`
- `weighed_from?`, `weighed_to?` (fecha)
- `page`, `per_page` (≤ 50)

Respuesta para `tab=to_conciliate`, una fila por grupo:

```json
{ "data": [ { "group_id": 812, "reception_uuid": "…", "route": {"id": 12, "code": "REC-…"},
  "weighed_at": "…", "receiving_branch": {"id": 9, "name": "Planta Norte"},
  "treatment": {"id": 3, "name": "Incineración"}, "gestor": {"id": 20, "name": "Veolia"},
  "carrier_organization": {...}, "receiving_organization": {...}, "mode": "BILATERAL",
  "loaded_weight_kg": "520.000", "declared_unload_kg": "500.000", "received_weight_kg": "470.000",
  "discrepancy_kg": "-30.000", "discrepancy_percentage": "-6.00", "tolerance_percent": "3.00",
  "can_open": true, "can_register_single_party": false } ], "meta": { … } }
```

`can_open` (bilateral) y `can_register_single_party` (una sola parte) siguen las
mismas reglas que los `permissions` de §2: a lo sumo uno de los dos es `true`.

En las demás pestañas, cada fila es una conciliación, con estos campos:
- `uuid`, `reference_number`, `status`, `status_name`, `mode`;
- `awaiting_organization`;
- `last_proposal: { quantity_kg, organization, created_at } | null`;
- `agreed_quantity_kg`;
- los mismos datos del grupo.

## 1b. `GET conciliations/filters`

Opciones de los filtros de la bandeja. Requiere `conciliations.read`. Sale **solo** de los grupos y conciliaciones visibles para el actor (FR-016): nunca lista organizaciones o sedes con las que no comparte un grupo.

```json
{ "data": { "counterpart_organizations": [ {"id": 20, "name": "Veolia"} ],
            "receiving_branches": [ {"id": 9, "name": "Planta Norte", "organization_id": 20} ] } }
```

Para un tenant, `counterpart_organizations` es la otra parte de cada grupo. Para el staff, son todas las organizaciones transportadoras y receptoras de los grupos.

## 2. `GET conciliations/groups/{group}`

Comparativo de un grupo sin conciliación, para el formulario de apertura (US1). Requiere `conciliations.read`.

Respuesta:
- Sin conciliación: `{ "data": { …datos del grupo de §1…, "permissions": { "can_open", "can_register_single_party" } } }`.
- Si ya existe una conciliación: 200 con `{ "data": { "conciliation_uuid": "…" } }`, y el frontend redirige.

## 3. `POST conciliations` (multipart)

Abrir una conciliación (FR-005), o registrar la de una sola parte (FR-011). Requiere `conciliations.manage`.

Campos:
- `unload_reception_group_id`
- `quantity_kg`: decimal ≥ 0, hasta 3 decimales
- `reason`: 1–2000 caracteres
- `evidence[]`: 0–5 archivos de hasta 10 MB (pdf, jpg, png, webp); en una sola parte, de 1 a 5

El modo lo decide el servidor (R3). Si es `SINGLE_PARTY`, la conciliación nace `AGREED`.

**201**: `{ "data": <detalle §4>, "warnings": [] | ["ABOVE_LOADED"] }`. `warnings` va en el nivel superior y siempre está presente.

**Errores**:

| Código | Respuesta | Cuándo |
|---|---|---|
| 404 | — | Grupo no visible |
| 403 | — | Staff, sin permiso, o organización inactiva |
| 422 | `NOT_REQUIRING_CONCILIATION` | El grupo está dentro de tolerancia |
| 422 | `RECEPTION_NOT_CLOSED` | La recepción no está cerrada |
| 422 | `EVIDENCE_REQUIRED` | Una sola parte sin archivo |
| 403 | — | En una sola parte, el actor no es de la transportadora |
| 409 | `CONCILIATION_EXISTS`; cuerpo `{ message, code, conciliation_uuid }`, con `conciliation_uuid` en la raíz | El grupo ya tiene conciliación |

## 4. `GET conciliations/{uuid}`

Detalle (FR-021, US4). Requiere `conciliations.read`.

```json
{ "data": { "uuid": "…", "reference_number": "CNC-2026-000001", "status": "OPEN", "status_name": "Abierta", "mode": "BILATERAL",
  "group": { …comparativo copiado (FR-013)… , "treatment": {…}, "gestor": {…} },
  "reception": {"uuid": "…", "receiving_branch": {…}}, "route": {"id": 12, "code": "…"},
  "manifest_unload": {"id": 5, "number": "MDE-2026-000004"} | null,
  "carrier_organization": {…}, "receiving_organization": {…},
  "awaiting_organization": {…} | null,
  "proposals": [ { "uuid": "…", "sequence": 1, "quantity_kg": "480.000", "reason": "…",
      "status": "REJECTED", "proposed_by": {"user": "Ana P.", "organization": {…}}, "created_at": "…",
      "responded_by": {…} | null, "responded_at": "…" | null,
      "evidence": [ {"id": 991, "original_filename": "acta.pdf", "mime_type": "application/pdf", "size_bytes": 12345} ] } ],
  "agreed_quantity_kg": null, "agreed_at": null, "agreed_by": null,
  "timeline": [ {"type": "OPENED|COUNTERED|AGREED|SINGLE_PARTY_AGREED", "at": "…", "user": "…", "organization": "…", "quantity_kg": "…"} ],
  "permissions": { "can_accept": false, "can_counter": false } } }
```

Las evidencias se descargan con el endpoint existente `GET files/{id}/download`, autorizado por `ConciliationProposalPolicy`.

## 5. `POST conciliations/{uuid}/accept`

Acepta la última propuesta pendiente (FR-006, FR-008). Requiere `conciliations.manage`.

Body: `{ "proposal_uuid": "…" }`.

**200**: el detalle, con `status = AGREED`.

**Errores**:

| Código | Respuesta | Cuándo |
|---|---|---|
| 404 | — | No visible |
| 403 | — | Staff, sin permiso, o el turno no es de la organización del actor |
| 409 | `CONCILIATION_CHANGED` | La propuesta enviada ya no es la pendiente, o el estado ya no es OPEN |
| 422 | (validación `conciliation_status`) | El workflow configurado no tiene la transición OPEN → AGREED. Es un error de configuración del motor |
| 403 | — | El motor rechaza el rol del actor, por ejemplo si la organización personalizó el workflow |

## 6. `POST conciliations/{uuid}/counter` (multipart)

Rechaza la propuesta pendiente y contrapropone (FR-007). Requiere `conciliations.manage`.

Campos: `proposal_uuid`, `quantity_kg`, `reason`, `evidence[]` (0–5).

**200**: `{ "data": <detalle>, "warnings": [...] }`, con el turno pasado a la otra organización.

**Errores**:

| Código | Respuesta | Cuándo |
|---|---|---|
| 422 | `SAME_AS_REJECTED` | La cantidad es igual a la rechazada |
| 409 / 403 / 404 | — | Los mismos casos de §5 |

## 7. Cambios en endpoints existentes

- **`GET collection-routes/{id}/stops/{stop}/reception`** (transportador) y **`GET unload-receptions/{reception}`** (planta): cada grupo agrega `conciliation: { status: "NONE"|"OPEN"|"AGREED", uuid, reference_number, agreed_quantity_kg }`. Va con `null` si el grupo no requiere conciliación.
- **`GET home/summary`**:
  - tarjeta nueva `conciliations_pending` (R9); cada entrada de su `breakdown` agrega `href` opcional con la pestaña de la bandeja (`/admin/conciliations?tab=awaiting_me|to_conciliate`), y las demás tarjetas no lo envían (FR-023);
  - `unloads_to_resolve` pierde el desglose `conciliation`.
- **`GET files/{id}/download`**: acepta archivos `CONCILIATION_PROPOSAL`. `POST files` rechaza ese `entity_type` con 422, porque no tiene categorías permitidas.

## 8. Correos

| Notificación | Cuándo | A quién |
|---|---|---|
| `ConciliationAwaitingResponseNotification` | Al abrir una bilateral, o al contraproponer | Organización a la que le toca responder (permiso `conciliations.manage`) |
| `ConciliationAgreedNotification` | Al aceptar | Usuario que hizo la propuesta aceptada |

Detalle en research R8.
