# API Contract: Carga masiva de residuos (Excel)

Ambos endpoints están bajo el grupo `auth:sanctum` + `active` de `/api/admin`, exigen `Gate::authorize('create', Waste::class)` y resuelven la organización con la misma regla (ver research R3).

## Resolución de la organización (`on_behalf_of_organization_id`)

| Actor | Parámetro | Organización resultante | Rechazo |
|---|---|---|---|
| Platform staff | Obligatorio | La indicada (debe existir) | 422 si falta o no existe |
| Subgestor/Gestor | Opcional | La indicada, solo con relación comercial activa con ese Generador | 403 sin relación activa (+ evento `WASTE_BULK_IMPORT_EXECUTED` FAILURE) |
| Cualquier otro (o sin parámetro) | — | Su propio tenant | — |

## GET `/api/admin/wastes/bulk-import/template` (nuevo)

- **Query**: `on_behalf_of_organization_id` (según la tabla).
- **Throttle**: `waste-bulk-import-template` (por usuario, mismo criterio que `generator-bulk-import-template`: 10/min).
- **200**: archivo `plantilla-carga-masiva-residuos.xlsx` (`application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`), descarga. Contenido según `data-model.md`; las sedes son las activas de la organización resuelta.
- **403**: sin permiso para crear residuos, o sin relación activa con el Generador indicado.
- **422**: staff sin `on_behalf_of_organization_id` u organización inexistente.
- **429**: límite superado.

## POST `/api/admin/wastes/bulk-import` (cambia)

- **Body** (multipart): `file` (obligatorio), `on_behalf_of_organization_id` (según la tabla).
- **Validación del archivo**: `file|mimes:xlsx|max:5120`. Antes: `mimes:csv,txt`. Un CSV ahora da 422.
- **Throttle**: `waste-bulk-import`: 5/hora por usuario (hoy) **y** 10/hora por organización (nuevo, hallazgo #9 de la carga de Generadores).
- **422 de archivo** (sin procesar filas; mismos textos que la carga de Generadores, cambiando el nombre de la hoja):
  - "El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo."
  - "El archivo no tiene la hoja "Residuos". Descarga la plantilla y llénala ahí."
  - "El archivo es demasiado grande para procesarse." (contenido descomprimido > 50 MB)
- **200**: misma forma que hoy:

```json
{
  "created": 2,
  "errors": [
    { "row": 4, "message": "Fila 4: faltan categoria_residuo, cantidad." },
    { "row": 1002, "message": "Se alcanzó el máximo de 1000 filas por archivo; el resto no se procesó." }
  ],
  "wastes": [
    { "id": 120, "name": "Aceite usado", "code": "RES-0120", "branch_name": "Planta Norte", "waste_danger": "T", "waste_danger_name": "Tóxico" }
  ]
}
```

- **Auditoría**:
  - `WASTE_CREATED` por residuo, registrado dentro de la transacción de su fila.
  - `WASTE_BULK_IMPORT_EXECUTED` por lote, con `created`, `errors_count`, `on_behalf_of_organization_id`, `file_sha256` y `file_name` (nuevos).

## Frontend (`frontend/packages/app/features/admin/api.ts`)

- `downloadWasteBulkImportTemplate(options: { onBehalfOfOrganizationId?: number })` (nuevo): descarga la plantilla con `fetchAuthenticatedBlob` + `saveBlob`, igual que `downloadGeneratorBulkImportTemplate()`.
- `importWastesBulk(file, options)`: sin cambio de firma; el comentario pasa de CSV a Excel.
