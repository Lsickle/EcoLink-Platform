# API Contract: Distribución de pesos (spec 020)

Prefijo `/api/admin`, autenticación Sanctum. Todo lo invisible responde **404** con el cuerpo estándar. Errores con código: 422 `{code, message, errors}` y 409 `{code, message}` (`CodedConflict`).

## 1. `GET weight-distributions?tab=&page=`

- **Tabs**: `pending | draft | confirmed | awaiting_conciliation`. Por defecto, `pending`.
- **Fila**:
  ```json
  {
    "uuid": "…",                  // null en awaiting_conciliation
    "reception": {"uuid": "…", "weighed_at": "…", "route_code": "…", "receiving_organization": {"id": 1, "name": "…"}, "mode": "PLATFORM|EXTERNAL"},
    "mode": "SUBGESTOR|AUTOMATIC",
    "status": {"code": "DRAFT|CONFIRMED", "name": "…"},
    "group_count": 2,
    "generator_count": 5,
    "total_base_kg": "1234.500",
    "draft_saved_at": null,
    "confirmed_at": null,
    "can_manage": true
  }
  ```
- **meta**: `{"counts": {"pending": 3, "draft": 1, "confirmed": 12, "awaiting_conciliation": 2}}`, más la paginación estándar (≤ 50).

- En `pending`, un descargue con base y **sin distribución preparada** (falló o no ha corrido la preparación, FR-024) aparece con `uuid: null`, `status: null` y `"needs_preparation": true`.

## 1b. `POST unload-receptions/{reception_uuid}/weight-distribution` (solicitar distribución)

- Para usuarios de la transportadora con `weight_distributions.manage`. Prepara la distribución de forma síncrona (Readiness) y es idempotente.
- **201**: la distribución creada (detalle §2). En modo AUTOMATIC llega ya CONFIRMED.
- **200**: ya existía; devuelve la existente.
- **422**: `NOT_READY` (recepción sin cerrar o con un grupo esperando conciliación).
- **404**: idéntico para quien no ve la recepción. **403**: staff, receptora o rol sin permiso.

## 2. `GET weight-distributions/{uuid}`

```json
{
  "data": {
    "uuid": "…", "mode": "SUBGESTOR", "status": {"code": "DRAFT", "name": "Borrador"},
    "version": 3, "structure_hash": "…",
    "reception": {"uuid": "…", "weighed_at": "…", "route_code": "…", "receiving_organization": {"id": 1, "name": "…"}},
    "groups": [
      {"id": 10, "treatment": {"id": 1, "name": "Incineración"}, "gestor": {"id": 2, "name": "…"},
       "base_kg": "500.000", "base_source": "AGREED|SCALE", "conciliation_uuid": "…|null",
       "sum_kg": "499.000", "difference_kg": "-1.000"}
    ],
    "columns": [{"key": "10:55", "group_id": 10, "waste": {"id": 55, "name": "…"}}],
    "rows": [{"key": "7:31", "generator": {"id": 7, "name": "…"}, "branch": {"id": 31, "name": "…"}}],
    "cells": {"10:55:31": {"quantity_kg": "120.500", "suggested_kg": "118.000", "loaded_kg": "120.000|null", "line_count": 1}},
    "confirmed_at": null, "confirmed_by": null,
    "timeline": [{"type": "CREATED|DRAFT_SAVED|IMPORT_ACCEPTED|IMPORT_REJECTED|CONFIRMED|AUTO_CONFIRMED", "at": "…", "user": {"name": "…"}, "organization": {"name": "…"}, "detail": {}}],
    "permissions": {"manage": true}
  }
}
```

- **Llaves**: celda = `{group_id}:{waste_id}:{branch_id}`; fila = `{generator_id}:{branch_id}`. Las celdas que no aparecen en `cells` están bloqueadas.

## 3. `PUT weight-distributions/{uuid}` (guardar borrador)

- **Body**: `{"expected_version": 3, "cells": {"10:55:31": "120.5", …}}`. Se envían **todas** las celdas habilitadas (reemplazo completo). Una celda vacía viaja como `null` y se guarda vacía; confirmar la rechaza (`GROUPS_UNBALANCED`, con las vacías contadas por grupo en `empty_count`).
- **200**: devuelve el detalle (§2), con `version` + 1.
- **409**: `DISTRIBUTION_CHANGED`.
- **422**:
  - `CONFIRMED_IMMUTABLE`;
  - `UNKNOWN_CELL` (llave bloqueada o inexistente) y `MISSING_CELL`, los dos con `cells: [llaves]`;
  - validación por celda (`errors["cells.10:55:31"]`): no numérico, negativo o más de 3 decimales.
- Se acepta aunque algún grupo no cuadre (FR-008).

## 4. `POST weight-distributions/{uuid}/confirm`

- **Body**: `{"expected_version": 4}`.
- **200**: devuelve el detalle, en CONFIRMED.
- **409**: `DISTRIBUTION_CHANGED`.
- **422**:
  - `GROUPS_UNBALANCED` con `groups: [{"id": 10, "base_kg": "500.000", "sum_kg": "499.000", "difference_kg": "-1.000", "empty_count": 0}]`;
  - `CONFIRMED_IMMUTABLE`.
- **403**: rol fuera de la transición.

## 4b. `POST weight-distributions/{uuid}/annul` (FR-025)

- **Body**: `{"expected_version": 5, "reason": "…"}` (`reason` 1–2000, obligatorio).
- **200**: el detalle (§2) de la distribución, ahora `ANNULLED`, con `annulled_at`, `annulled_by`, `annulment_reason` y `replaced_by_uuid` (null hasta que corra la preparación). Después del commit se despacha `PrepareWeightDistribution`.
- **409**: `DISTRIBUTION_CHANGED`. **422**: `NOT_CONFIRMED`, `ALREADY_ANNULLED`, validación del motivo. Reservado para la spec de certificados: `CERTIFIED`.
- **403**: staff, receptora o sin `weight_distributions.annul`. **404** idéntico para ajenos.
- En §2 se agregan, siempre presentes (null / [] si no aplican): `annulled_at`, `annulled_by` (`{name}`), `annulment_reason`, `replaced_by_uuid`, `annulled_predecessors: [{uuid, annulled_at, annulled_by: {name}, reason}]` (las anuladas del mismo descargue creadas antes que esta, en orden cronológico: la más antigua primero), `permissions.annul` y el evento de línea de tiempo `ANNULLED` con `detail.reason`. El 422 de validación del motivo va en `errors.reason`. El estado `ANNULLED` en §1 no aparece en ninguna pestaña; en §7 el resumen describe la distribución vigente.

## 5. `GET weight-distributions/{uuid}/template`

- Descarga el `.xlsx` (R7). Content-Disposition `distribucion-{route_code}-{fecha}.xlsx`.
- Requiere `manage`, y sirve solo en DRAFT.

## 6. `POST weight-distributions/{uuid}/import` (multipart `file`)

- **200**: `{"data": {"import": {"uuid": "…", "status": "ACCEPTED"}, "distribution": {…§2}}}`. El borrador queda reemplazado.
- **422**:
  - `IMPORT_REJECTED` con `{"import": {"uuid", "status": "REJECTED", "error_count": 3}, "errors": [{"row": 7, "column": "E", "header": "Incineración · X / Aceite usado", "code": "NEGATIVE", "message": "…"}]}`;
  - `TEMPLATE_OUTDATED` o `TEMPLATE_OTHER_DISTRIBUTION`;
  - `INVALID_FILE` (no es xlsx, pesa más de 2 MB, zip bomb);
  - `CONFIRMED_IMMUTABLE`.

## 7. Integración en resources existentes

- **`UnloadReceptionResource`** agrega `weight_distribution`:
  - solo para las partes de la distribución (FR-017) y el staff; para cualquier otro que vea la recepción, `weight_distribution: null` (FR-026);
  - `{"status": "AWAITING_CONCILIATION|NOT_PREPARED|PENDING|DRAFT|CONFIRMED", "mode": "SUBGESTOR|AUTOMATIC|null", "uuid": "…|null", "can_request": true}`. `NOT_PREPARED` es un descargue con base y sin distribución, y `can_request` indica si el actor puede solicitarla (§1b);
  - sin `weight_distributions.read`, solo `status`, sin `uuid`.
- **`ConciliationResource`** agrega `weight_distribution` con la misma forma, para el descargue de la conciliación.

## 8. Aviso

- **Evento**: `WeightDistributionPending{distributionId, organizationId, permission: "weight_distributions.manage"}`.
- **Correo**: "Tienes un descargue por distribuir", con la ruta, la planta, la fecha, el total y un enlace a `/admin/weight-distributions/{uuid}`.
