# API contracts — 004

Todas las rutas van bajo `/api/v1/admin`, con `auth:sanctum` + `active`. "Visible" significa visible según `PreapprovedVisibilityService` (research D2), calculado sobre `waste.organization_id`.

## NUEVO `GET wastes/{waste}/preapproved-catalog`
- **Auth**: `Gate::authorize('update', $waste)`. El residuo tiene que estar en `BR`; si no, 422.
- **Query**: `search?` (por nombre, ILIKE), `page?`, `per_page?` (máximo 50).
- **200**:
```json
{
  "data": [{
    "treatment_approval_id": 10,
    "preapproved_waste": { "id": 30, "name": "Aceite usado", "description": null,
      "waste_streams": [{ "id": 119, "code": "Y9", "tipo": "Y" }],
      "un_codes": [{ "id": 5, "code": "UN1203" }],
      "hazard_characteristics": [{ "id": 2, "code": "INF", "name": "Inflamable" }],
      "has_sds": true },
    "organization": { "id": 2, "legal_name": "EcoGestor SAS" },
    "branch_treatment": { "id": 10, "treatment": { "id": 4, "name": "Incineración" }, "branch": { "id": 3, "name": "Planta Norte" } }
  }],
  "current_page": 1, "last_page": 1, "total": 1, "per_page": 15
}
```
- No expone precios, notas internas del Gestor ni archivos.

## NUEVO `POST wastes/{waste}/preapproved-source`
- **Body**: `{ "treatment_approval_id": int }`.
- **Auth**: `update` sobre `$waste` y `treatment_approvals.create`. El residuo tiene que estar en `BR`; si no, 422.
- Si la evaluación no existe o no es visible, responde **404** con el mismo cuerpo en ambos casos (FR-005).
- **Efecto** (transacción):
  - copia los datos y la clasificación;
  - recalcula `waste_danger`;
  - copia la SDS si el preaprobado tiene una activa;
  - fija `preapproved_source_approval_id` y `mode=TEMPLATE`.
- **200**: `{ "waste": <waste con clasificación, archivos SDS y preapproved_source> }`.

## NUEVO `DELETE wastes/{waste}/preapproved-source`
- **Auth**: `update`. El residuo tiene que estar en `BR`; si no, 422.
- **Efecto**: limpia las dos columnas de origen y nada más.
- **200**: `{ "waste": ... }`.

## CAMBIA `GET wastes/{waste}/preapproved-matches`
- Filtra los resultados con el servicio de visibilidad.
- Devuelve `[]` si el residuo tiene `mode=TEMPLATE`.

## CAMBIA `POST wastes/{waste}/preapproved-matches/{treatmentApproval}/use`
- La validación existente (candidato válido por corriente/UN) se mantiene, y se agrega la visibilidad: si no es visible, **404**.
- **Residuo en `BR`**: solo fija el origen (`mode=SUGGESTION`). No crea evaluación ni cambia el estado.
  - **200**: `{ "waste": ..., "inherited": false }`.
- **Residuo fuera de `BR`**: mismo comportamiento que hoy, vía `PreapprovedTreatmentInheritanceService`.
  - **201**: `{ "treatment_approval": ..., "inherited": true }`.
- Si ya existe una evaluación activa del mismo `branch_treatment_id`, responde **422**.

## CAMBIA `POST wastes/{waste}/submit`
- Las validaciones previas (nombre, campos, clasificación, SDS) no cambian.
- Si el residuo tiene origen, en la misma transacción:
  - revalida que el origen siga visible (y, en modo `SUGGESTION`, que siga coincidiendo por corriente/UN);
  - si es válido, hereda (evaluación técnica `APPROVED` copiada del origen, comercial `DRAFT`) y el residuo queda `CLS`;
  - si no es válido, el residuo queda `DEC` y se limpia el origen.
- **200**: `{ "waste": ..., "inherited_treatment_approval": {...} | null, "preapproved_warning": string | null }`.

## CAMBIA `PUT wastes/{waste}/waste-streams | un-codes | hazard-characteristics`
- Si `mode=TEMPLATE`, responde **422**: `{"errors": {"<campo>_ids": ["La clasificación viene de un residuo preaprobado y no se puede modificar."]}}`.

## CAMBIA `GET wastes/{waste}`
- Agrega `preapproved_source`: `{ mode, treatment_approval_id, preapproved_waste: {id, name}, organization: {id, legal_name} } | null`.

## CAMBIA `POST files` / `DELETE files/{file}` / `GET files/{file}[/download]`
- Si la entidad es un residuo `PREAPPROVED`, autoriza con `PreapprovedWastePolicy` (`update` para subir y borrar, `view` para ver).
- `DELETE` responde **422** si se intenta borrar la última SDS activa de un residuo peligroso fuera de `BR`.

## CAMBIA `GET preapproved-wastes/{waste}`
- Agrega `sds_file: {id, original_filename, uploaded_at} | null`.
