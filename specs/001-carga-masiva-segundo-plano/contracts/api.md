# API: spec 001 — carga masiva de Generadores en segundo plano

Prefijo `/api/admin`, `auth:sanctum`, usuario activo, tope general `api-authenticated` (300/min).

## POST /generators/bulk-import (cambia)

Throttle `generator-bulk-import` sin cambio (5/h por usuario, 10/h por organización).

**Petición:** igual que hoy (`multipart/form-data`): `file` (.xlsx, ≤ 5 MB), `on_behalf_of_organization_id` (obligatorio y exclusivo de staff), `link_as` (obligatorio solo con ambas capacidades).

**Respuestas:**
- **202 Accepted** (antes 200 con el resultado):
  ```json
  { "data": { /* GeneratorBulkImport, ver abajo, status = "QUEUED" */ } }
  ```
- **422**: archivo inválido de forma global (no es Excel, sin hoja "Generadores", archivo comprimido sobredimensionado, > 5 MB), `link_as` inválido. Mismos mensajes que hoy. No se crea la carga (FR-001).
- **403**: sin capacidad o permiso, como hoy.
- **429**: límite de frecuencia, como hoy.

## GET /generators/bulk-imports (nuevo)

Cargas de los últimos 30 días, de la más reciente a la más antigua.

- No staff: las de `created_by = actor` y, si el actor tiene `users.update`, también las de su organización (`acting_organization_id = tenant del actor`) (aclaración 6).
- Staff: todas; filtro opcional `on_behalf_of_organization_id`.
- `page`, `per_page` (por defecto 20, máximo 50).

```json
{
  "data": [ /* GeneratorBulkImport sin `items` ni `errors` (usa `error_count`) */ ],
  "meta": { "current_page": 1, "per_page": 20, "total": 3, "last_page": 1 }
}
```

## GET /generators/bulk-imports/{uuid} (nuevo)

- **200**: `GeneratorBulkImport` con `items` cuando `status` es `COMPLETED` o `FAILED`. Mientras está `QUEUED` o `PROCESSING`, `items` es `null` (el avance se lee de los contadores).
- **404**: no existe, **o** el actor no es quien la ejecutó, ni usuario de la organización actora con `users.update`, ni staff (FR-008, aclaración 6). Mismo cuerpo en los dos casos.

## Recurso `GeneratorBulkImport`

```json
{
  "uuid": "…",
  "status": "QUEUED | PROCESSING | COMPLETED | FAILED",
  "acting_organization": { "id": 12, "legal_name": "…" },
  "link_as": "gestor | subgestor | null",
  "original_filename": "clientes-noviembre.xlsx",
  "file_available": true,
  "total_rows": 1000,
  "processed_rows": 420,
  "created": 380,
  "linked_existing": 30,
  "error_count": 10,
  "failed_at_row": null,
  "failure_reason": null,
  "created_at": "2026-11-19T15:04:05Z",
  "started_at": "…",
  "finished_at": null,
  "errors": [ { "row": 7, "message": "…" } ],
  "items": [
    {
      "row": 2,
      "outcome": "CREATED",
      "legal_name": "…",
      "tax_id": "900111222",
      "organization_id": 345,
      "branches_created": 2,
      "invited_username": "acme-sas",
      "invited_email": "a***@acme.com",
      "invitation_status": "PENDING | ACCEPTED | INACTIVE",
      "can_correct_email": true
    },
    {
      "row": 5,
      "outcome": "LINKED_EXISTING",
      "legal_name": "(del archivo)",
      "tax_id": "800222333",
      "organization_id": null,
      "branches_created": 0,
      "invited_username": null,
      "invited_email": null
    }
  ]
}
```

- `errors` = `parse_errors` más los ítems `ERROR` (`{row, message}`), ordenados por fila. Es el mismo formato de hoy.
- `acting_organization` solo lleva `id` y `legal_name` de la organización actora, que el usuario ya conoce.
- `invited_email` va enmascarado (helper `TransportPersonnelUserLink::maskEmail` de M2 de la 014: dos caracteres y dominio): quien carga ya lo conoce, y así no se repite completo en pantallas ni en logs.
- **No** hay `temporary_password` en ninguna respuesta (FR-012, SC-003). Se quitan `user_created`, `username` y `temporary_password` del resultado viejo.
- Para `LINKED_EXISTING`, `organization_id` es `null` y `legal_name` viene del archivo (FR-006).

- `invitation_status` y `can_correct_email` solo para `CREATED`. `can_correct_email` es verdadero si el administrador sigue pendiente y el actor puede corregirlo (FR-023).

## PUT /generators/bulk-imports/{uuid}/items/{row}/invited-email (nuevo, FR-023)

Corrige el correo de un administrador todavía pendiente y reenvía la invitación (30 días). Throttle propio (por ejemplo 20/h por usuario).

- **Petición:** `{ "email": "nuevo@empresa.com" }`.
- **Autorización:** staff, o usuario de la organización actora de la carga con permiso de gestión de usuarios. Si la carga no es visible para el actor → 404 (mismo cuerpo que el show).
- **200:** el ítem actualizado (`invited_email` enmascarado).
- **422:** correo inválido o en uso (mensaje único de FR-014), o el administrador ya activó su cuenta ("Este administrador ya activó su cuenta; ya no se puede corregir el correo.").

## Aceptación de invitaciones (sin cambio de contrato)

`POST /api/invitations/accept` mantiene su petición, sus respuestas y su mensaje genérico. Cambia cómo se localiza la invitación (research R5, R10.5), y además se rechaza con el mismo mensaje genérico si el usuario ya no está pendiente de activación o la invitación ya se aceptó (FR-025).
