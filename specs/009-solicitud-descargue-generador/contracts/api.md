# API Contract: Spec 009

Todas bajo `/api/admin`, autenticación Sanctum. Los errores de validación responden 422 con `{message, errors:{campo:[...]}}`, como el resto de la API.

## Nuevos endpoints de apoyo al formulario

### `GET unload-requests/counterparties`
Policy `create` (`unload_requests.create`). El personal de EcoLink pasa `organization_id`.

```json
{ "counterparties": [
  { "id": 12, "legal_name": "EcoGestor SAS", "tax_id": "900...", "role": "GESTOR", "cartera_blocked": false }
] }
```

### `GET unload-requests/receiving-branches?target_organization_id=12`
- 422 si el destinatario no está en `counterparties`.
- Solo sedes activas.
- Si el destinatario es un Subgestor, se agrega un grupo por cada Gestor con `subgestor_gestor_relationships` activo (excepción a la spec 006, solo aquí).

```json
{ "groups": [
  { "organization": { "id": 30, "legal_name": "SubGestor SAS", "role": "SUBGESTOR", "is_target": true },
    "branches": [ { "id": 5, "name": "Planta Norte", "address": "Cra 1 # 2-3",
                    "municipality": { "id": 1, "name": "Bogotá" }, "department": { "id": 1, "name": "Cundinamarca" } } ] },
  { "organization": { "id": 12, "legal_name": "EcoGestor SAS", "role": "GESTOR", "is_target": false },
    "branches": [ ... ] }
] }
```

### `GET unload-requests/eligible-wastes?target_organization_id=&origin_branch_id=&receiving_branch_id=`
- `receiving_branch_id` es opcional. Si es de una organización distinta del destinatario (dos pasos), se aplica además el filtro FR-010.
- La forma es la misma que `service-requests/eligible-wastes`, sin el id de la evaluación porque el ítem de descargue no lo guarda:

```json
{ "wastes": [ { "waste": { "id": 7, "name": "Aceite usado", "code": "R-007", "waste_category": { "id": 1, "name": "..." } },
                "treatments": [ "Incineración" ] } ] }
```

## Endpoints existentes que cambian

### `POST unload-requests` (store)
Cuerpo:
```json
{ "target_organization_id": 12, "receiving_branch_id": 5, "origin_branch_id": 3,
  "vehicle_id": null, "transport_personnel_id": null, "estimated_arrival_at": "2026-11-10T08:00:00-05:00",
  "priority": "NORMAL",
  "items": [ { "waste_id": 7, "requested_quantity": 120.5, "unit_of_measure": "KG", "packaging_type": "Caneca" } ] }
```
- Se ignoran `service_modality`, `carrier_organization_id` (salvo personal de EcoLink), `manifest_load_id` y `transport_schedule_id`.
- La solicitud nace en `DRAFT` y `SELF_TRANSPORT`.
- 422 por cualquier regla de `data-model.md`. Las claves de error son `target_organization_id`, `receiving_branch_id`, `origin_branch_id`, `items.{i}.waste_id`, `items.{i}.requested_quantity`, `vehicle_id` y `transport_personnel_id`.

### `PUT unload-requests/{id}` (nuevo)
Mismo cuerpo y reglas que `store`. Solo en `DRAFT` y Policy `manage`. Reemplaza los ítems. 422 si no está en Borrador.

### `DELETE unload-requests/{id}` (nuevo)
Solo en `DRAFT` y Policy `manage`. Soft delete. 204.

### `POST unload-requests/{id}/submit`
- Además de lo actual, exige `vehicle_id` y `transport_personnel_id`.
- Revalida todas las reglas de guardado.
- 422 con las claves del campo que falla.

### `POST unload-requests/{id}/approve`
- **Un paso**, en `SUBMITTED`: decide la organización receptora → `APPROVED`.
- **Dos pasos**, en `SUBMITTED`: decide el destinatario (Subgestor) → `INTERMEDIARY_APPROVED`.
- **Dos pasos**, en `INTERMEDIARY_APPROVED`: decide la organización receptora (Gestor) → `APPROVED`.
- Si el actor no es quien decide el paso actual: 403.
- 422 si el vínculo que la sustenta no está activo (FR-023).

### `POST unload-requests/{id}/reject`
Igual que hoy (`rejection_reason` obligatorio). Decide quien corresponde al paso actual (`SUBMITTED` o `INTERMEDIARY_APPROVED`) → `REJECTED`.

### `GET unload-requests` / `GET unload-requests/{id}`
- Visibles también para el destinatario.
- Cargan además `targetOrganization:id,legal_name`, `originBranch`, `intermediaryDecidedBy` y el campo calculado `pending_decider_organization_id`. Lo usa el frontend para mostrar los botones.
- `index` acepta `status=INTERMEDIARY_APPROVED`.

## Frontend (`frontend/packages/app/features/admin`)

- **api.ts**:
  - nuevas: `fetchUnloadRequestCounterparties`, `fetchUnloadRequestReceivingBranches`, `fetchUnloadRequestEligibleWastes`, `updateUnloadRequest`, `deleteUnloadRequest`;
  - `createUnloadRequest` con el payload nuevo.
- **types.ts**:
  - `CreateUnloadRequestPayload` suma `target_organization_id`;
  - `AdminUnloadRequest` suma `target_organization`, `pending_decider_organization_id` y el estado `INTERMEDIARY_APPROVED`.
