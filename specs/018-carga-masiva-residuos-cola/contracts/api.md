# API: spec 018 — carga masiva de Residuos en segundo plano

Prefijo `/api/admin`, `auth:sanctum`, usuario activo y tope `api-authenticated` de 300/min.

## POST /wastes/bulk-import (cambia)

- **Throttle:** `waste-bulk-import`, sin cambios.
- **Petición:** igual que hoy, `multipart/form-data` con `file` (.xlsx de hasta 5 MB) y `on_behalf_of_organization_id`, que es obligatorio para staff y opcional para quien tiene una relación activa con el Generador.
- **202 Accepted** (antes era 200 con el resultado): `{ "data": WasteBulkImport }`, con `status = "QUEUED"`.
- **422:**
  - un archivo inválido de forma global, con los mismos mensajes de hoy;
  - staff sin `on_behalf_of_organization_id`;
  - una organización destino inactiva: "La organización seleccionada está inactiva." en `on_behalf_of_organization_id`, o "Tu organización está inactiva." en `organization`.
- **403:** sin `wastes.create`, o sin relación activa con el Generador indicado. Este caso se audita como hoy.
- **429:** límite de frecuencia.
- **503:** no se pudo encolar. La carga queda `FAILED` y el mensaje es "No se pudo poner la carga en cola. Vuelve a subir el archivo.".

## GET /wastes/bulk-imports (nuevo)

Cargas de los últimos 30 días, de la más reciente a la más antigua, con el alcance de `WasteBulkImportPolicy::view`:
- el actor ve las suyas;
- con `wastes.create`, también las de su organización como subidora o como dueña de los residuos;
- el staff ve todas, con un filtro opcional `on_behalf_of_organization_id`.

Admite `page` y `per_page` (20 por defecto, 50 como máximo). Los elementos no traen `items` ni `errors`.

```json
{ "data": [ /* WasteBulkImport sin items ni errors */ ], "meta": { "current_page": 1, "per_page": 20, "total": 3, "last_page": 1 } }
```

## GET /wastes/bulk-imports/{uuid} (nuevo)

- **200:** `{ "data": WasteBulkImport }`. `items` y `errors` vienen cuando el estado es `COMPLETED` o `FAILED`; mientras está en `QUEUED` o `PROCESSING`, `items` es `null`.
- **404:** "No se encontró la carga masiva." Es la misma respuesta para una carga inexistente, un uuid mal formado o una carga no visible.

## Recurso `WasteBulkImport`

```json
{
  "uuid": "…",
  "status": "QUEUED | PROCESSING | COMPLETED | FAILED",
  "acting_organization": { "id": 31, "legal_name": "Generador S.A.S." },
  "original_filename": "residuos-noviembre.xlsx",
  "file_available": true,
  "total_rows": 1000,
  "processed_rows": 420,
  "created": 410,
  "error_count": 10,
  "failed_at_row": null,
  "failure_reason": null,
  "created_at": "2026-11-21T15:04:05Z",
  "started_at": "…",
  "finished_at": null,
  "errors": [ { "row": 7, "message": "Fila 7: faltan cantidad." } ],
  "items": [
    { "row": 2, "waste_id": 901, "name": "Aceite usado", "code": "RES-0901", "branch_name": "Planta Norte", "waste_danger_name": "Tóxico" }
  ]
}
```

- `errors` reúne `parse_errors` y los ítems `ERROR`, ordenados por fila, en el mismo formato de hoy.
- `items` solo trae los `CREATED`, con los mismos campos que el `wastes[]` de hoy (`id` pasa a ser `waste_id`). Si `branch_name` es `null`, la pantalla muestra "Todas las sedes".
- Con el resultado síncrono desaparecen `created`, `errors` y `wastes` en la raíz de la respuesta del POST: el POST ahora devuelve la carga.
