# API Contract: Spec 011

Prefijo `/api/admin/service-requests`. Auth Sanctum. Errores de validación: 422 `{message, errors}`; conflicto: 409.

## Nuevos

### POST `/{serviceRequest}/approve`

Aprueba el paso actual.

```json
{ "expected_status": "UNDER_REVIEW" }
```

- **403**: el actor no es de la organización que decide el paso actual (`pending_decider_organization_id`), no tiene `service_requests.evaluate`, o no ve la solicitud (FR-007, FR-011). Staff puede.
- **409**: `expected_status` no coincide con el estado actual (otra persona decidió primero, FR-010). Cuerpo: `{ message, service_request }` con la versión vigente.
- **422**: no hay paso pendiente (Borrador, Aprobada, Rechazada, Cancelada), o un vínculo dejó de estar activo (FR-019): `errors.relationship`.
- **200**: `{ service_request }`. Resultado:
  - cadena, primer paso → `INTERMEDIARY_APPROVED`, `intermediary_decided_by/at`;
  - último paso → `APPROVED`, `decided_by/at`, ítems `ACCEPTED`;
  - delegada (todos los ítems evaluados por delegación del Subgestor destinatario, decisión 2026-11-09) → un solo paso: el Subgestor deja `APPROVED`; no se revisa el vínculo Subgestor↔Gestor.

### POST `/{serviceRequest}/reject`

```json
{ "expected_status": "UNDER_REVIEW", "reason": "Las cantidades no corresponden a lo acordado." }
```

- `reason`: obligatorio, string, 3–2000.
- Mismos 403/409/422 de estado que `approve` (sin la revisión de vínculos).
- **200**: `{ service_request }` en `REJECTED` con `rejection_reason`, `decided_by/at`.

## Eliminados

- `POST /items/{item}/approve`
- `POST /items/{item}/reject`

## Cambiados

### GET `/` (index) y GET `/{id}` (show)

- Visibilidad nueva (research R3). Un Gestor de cadena recibe 403 en `show` y no ve la fila en `index` hasta que el Subgestor apruebe.
- Campos nuevos en cada solicitud:

```json
{
  "is_exclusive_service": true,
  "rejection_reason": null,
  "intermediary_decided_at": "2026-11-08T15:00:00Z",
  "intermediary_decided_by_user": { "id": 7, "username": "ana.ruiz" },
  "decided_at": null,
  "decided_by_user": null,
  "pending_decider_organization_id": 31,
  "requires_intermediary_approval": true,
  "rejected_step": null
}
```

- `*_by_user` es `{ id, username }` (`users` no tiene columna `name`).
- `index` acepta `status=INTERMEDIARY_APPROVED`.
- Los nombres de quien decidió siguen la máscara de la spec 006 para el Generador (no se revela el Gestor detrás del Subgestor si hoy no se revela).

#### Vista del Generador dueño en una solicitud de dos pasos (decisión 2026-11-09, research R7b)

| Campo | Subgestor, Gestor, EcoLink | Generador |
|---|---|---|
| `service_status` / `service_status_id` | `INTERMEDIARY_APPROVED` | el de `UNDER_REVIEW` |
| `intermediary_decided_at`, `intermediary_decided_by`, `intermediary_decided_by_user` | presentes | ausentes |
| `requires_intermediary_approval` | `true` | `false` |
| `rejected_step` | `INTERMEDIARY` o `FINAL` | `FINAL` (si está Rechazada) |
| `pending_decider_organization_id` | Subgestor o Gestor | la contraparte (Subgestor) |
| `decided_by`, `decided_by_user` | el usuario que decidió | `null` si decidió el Gestor |
| `gestor_organization_id` | el Gestor | la contraparte (spec 006, sin cambios) |
| filtro `status=UNDER_REVIEW` | solo `UNDER_REVIEW` | también sus `INTERMEDIARY_APPROVED` |
| filtro `status=INTERMEDIARY_APPROVED` | sí | no devuelve las suyas |

`POST /{id}/cancel` no cambia: el Generador cancela también en ese estado.

### GET `/counterparties`

Cada destinatario suma `"cartera_blocked": bool`.

### POST `/` (store) y PATCH `/{id}` (update)

- Nuevo campo `is_exclusive_service` (boolean, opcional; solo en Borrador).
- `items.*.estimated_quantity`: `gt:0`.
- `requested_collection_date`: `after_or_equal:today` (zona de la organización).
- Cartera contra `counterparty_organization_id` (422 en `counterparty_organization_id`).

### POST `/{id}/submit`

Revalidación completa (research R5); 422 con todos los errores, por ítem (`items.N.campo`).

### POST `/{id}/reopen`

Limpia `intermediary_decided_*`, `decided_*`, `rejection_reason`; ítems a `PENDING`.

## Programación de Recolección

`POST /api/admin/transport-schedules`: 422 en `items.N.waste_service_request_item_id` si la solicitud no está `APPROVED` (FR-027).
