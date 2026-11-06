# API Contract: Aprobación técnica del Subgestor y estados técnico y comercial independientes

Base: `/api/admin/treatment-approvals/{treatmentApproval}`. Todas las rutas requieren sesión. Si el actor no puede acceder a la evaluación (`isAccessibleBy`), la respuesta es 404 o 403, como hoy.

## Eliminada

| Ruta | Cambio |
|---|---|
| `POST …/approve-final` | **Se elimina**. Responde 404. |

## Gestor: rutas existentes con autorización nueva

| Ruta | Política | Efecto en el residuo |
|---|---|---|
| `POST …/approve-technical` | `evaluateTechnical` | Directa → APR. Con Subgestor → CLS, y correo al Subgestor. |
| `POST …/reject-technical` | `evaluateTechnical` | `returnToDeclaredIfIdle`, como hoy. |
| `POST …/quote`, `…/negotiate`, `…/approve-commercial`, `…/reject-commercial`, `…/cancel` | `evaluateCommercial` (permiso de aprobar) | **Ninguno**. `approve-commercial` ya no exige precio. |

## Subgestor: rutas nuevas

| Ruta | Política | Efecto en el residuo |
|---|---|---|
| `POST …/intermediary/approve-technical` | `evaluateIntermediaryTechnical` | APR |
| `POST …/intermediary/reject-technical` (body: `notes` obligatorio) | `evaluateIntermediaryTechnical` | `returnToDeclaredIfIdle` |
| `POST …/intermediary/quote`, `…/intermediary/negotiate`, `…/intermediary/approve-commercial`, `…/intermediary/reject-commercial`, `…/intermediary/cancel` | `evaluateIntermediaryCommercial` | **Ninguno** |

**Errores**:
- **403**: el actor no es la organización dueña de la acción o no tiene el permiso.
- **422**:
  - el Subgestor intenta aprobar lo técnico antes que el Gestor;
  - el eje ya está en un estado final;
  - la evaluación no tiene intermediario;
  - el residuo está en BR o SUS.

## `PUT …` (update)

Los campos se agrupan por dueño (research R4):
- técnicos → `evaluateTechnical`;
- comerciales del Gestor → `evaluateCommercial`;
- `intermediary_unit_price`, `intermediary_currency`, `intermediary_billing_unit`, `intermediary_commercial_notes` → `evaluateIntermediaryCommercial`.

Responde 422 si se edita un grupo cuyo eje ya está en un estado final. Un pedido con campos de varios grupos exige todas las autorizaciones que correspondan.

## `GET …` (show) e index de evaluaciones

Campos nuevos para quien no es el Generador:

```json
{
  "intermediary_technical_status": "PENDING",
  "intermediary_commercial_status": "DRAFT",
  "intermediary_unit_price": null,
  "can_evaluate_technical": false,
  "can_evaluate_intermediary_technical": true,
  "can_evaluate_commercial": false,
  "can_evaluate_intermediary_commercial": true,
  "pending_technical": ["INTERMEDIARY"]
}
```

- Los campos `intermediary_*` solo los reciben el Subgestor y EcoLink. El Gestor no recibe los términos comerciales del Subgestor.
- `pending_technical` es una lista con `GESTOR` y/o `INTERMEDIARY`. La UI la usa para el aviso de FR-014.

**Para el Generador** (research R6):
- `technical_status` llega combinado (`APPROVED` / `REJECTED` / `PENDING`) y con `technical_stage: "INTERMEDIARY"` cuando falta solo la aprobación del Subgestor;
- `commercial_status` y los términos llegan con los valores de la contraparte (el Subgestor si hubo);
- sin ningún campo `intermediary_*` ni datos del Gestor;
- todos los `can_*` en `false`.

## Residuos

`GET /api/admin/wastes/{waste}` y `GET /api/admin/wastes` agregan:

```json
{ "evaluation_summary": { "technical_status": "PENDING", "technical_stage": "INTERMEDIARY", "commercial_status": "NEGOTIATING" } }
```

- Se toma de la evaluación vigente más avanzada.
- Se calcula para el actor con las reglas de research R6 y R7.
- Es `null` si el residuo no tiene ninguna evaluación vigente.

## Solicitud de Servicio

Para crear un ítem, el residuo debe estar APR y la evaluación debe estar técnicamente completa (research R3). Si no, responde 422 con "La evaluación indicada no tiene todas sus aprobaciones técnicas." Lo comercial no se exige.
