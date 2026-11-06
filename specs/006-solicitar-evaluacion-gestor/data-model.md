# Data Model: Solicitudes de evaluación

## Tabla nueva: `waste_evaluation_requests`

```sql
CREATE TABLE waste_evaluation_requests (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  waste_id BIGINT NOT NULL,
  requested_by_organization_id BIGINT NOT NULL,   -- Generador (raíz) o Subgestor (reenvío)
  recipient_organization_id BIGINT NOT NULL,      -- Gestor o Subgestor destinatario
  recipient_role VARCHAR(20) NOT NULL,            -- GESTOR | SUBGESTOR
  parent_request_id BIGINT NULL,                  -- reenvío S→G: apunta a la solicitud de S
  status VARCHAR(20) NOT NULL DEFAULT 'PENDING',  -- PENDING | FORWARDED | ASSIGNED | DECLINED
  waste_treatment_approval_id BIGINT NULL,        -- se llena al asignar (o al registrar la delegada)
  decline_reason TEXT NULL,
  declined_by BIGINT NULL,
  declined_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- UNIQUE (waste_id, recipient_organization_id) WHERE status IN ('PENDING','FORWARDED')   -- FR-004
  -- INDEX (recipient_organization_id, status), INDEX (requested_by_organization_id), INDEX (parent_request_id)
  -- FK waste_id -> wastes.id ON DELETE CASCADE
  -- FK requested_by_organization_id, recipient_organization_id -> organizations.id ON DELETE RESTRICT
  -- FK parent_request_id -> waste_evaluation_requests.id ON DELETE CASCADE
  -- FK waste_treatment_approval_id -> waste_treatment_approvals.id ON DELETE SET NULL
  -- FK declined_by, created_by -> users.id ON DELETE SET NULL
```

## Estados y transiciones

| Desde | Acción | Hacia | Quién |
|---|---|---|---|
| — | Generador solicita | PENDING (raíz, `recipient_role` GESTOR o SUBGESTOR) | Generador (`wastes.update` + `treatment_approvals.create`) |
| PENDING (S) | S reenvía a G | FORWARDED; se crea una hija PENDING para G | Subgestor (`treatment_approvals.create`) |
| PENDING (G) | G asigna tratamiento | ASSIGNED; se crea la evaluación (técnico PENDING) y se enlaza. Si es hija, la raíz también pasa a ASSIGNED, enlazada a la misma evaluación | Gestor (`treatment_approvals.evaluate`) |
| PENDING (S) | S registra la delegada para un Gestor externo | ASSIGNED; se enlaza a la evaluación delegada (técnico APPROVED) | Subgestor (`treatment_approvals.assign_delegated`) |
| PENDING | Destinatario declina con motivo | DECLINED | Destinatario |
| FORWARDED (S) | La hija de G queda DECLINED | vuelve a PENDING (S puede reenviar a otro o declinar) | automático |

Una solicitud ASSIGNED o DECLINED es final.

**Reglas de validación**

- Raíz: `recipient` debe tener relación activa con el Generador del residuo, como Gestor (`generator_gestor_relationships`) o como Subgestor (`generator_subgestor_relationships`). Si es ambas cosas, cuenta como Gestor.
- Hija: G debe tener vínculo activo `subgestor_gestor_relationships` con S y operar en EcoLink. Si G es externo, se usa la delegada.
- Residuo en DEC o REV. No puede ser un preaprobado de referencia ni una plantilla.

## Efecto sobre el residuo (`WasteEvaluationStatusService`)

- **Trabajo de evaluación activo** = solicitudes PENDING o FORWARDED del residuo + evaluaciones `is_active` cuyo estado técnico no es REJECTED.
- Crear una solicitud: DEC → REV.
- Declinar, o rechazar técnicamente una evaluación: si no queda trabajo activo ni tratamiento viable → DEC. Si queda, el residuo sigue en REV (corrige R4; pendiente de confirmación).
- No se tocan residuos APR ni SUS (regla existente).

## Cambios en tablas existentes

| Tabla | Cambio |
|---|---|
| `waste_treatment_approvals` | Sin cambio de esquema. Solo se actualiza su definición en `esquema-bd` (R9). |
| `security_logs` | Eventos nuevos: `WASTE_EVALUATION_REQUESTED`, `WASTE_EVALUATION_FORWARDED`, `WASTE_EVALUATION_ASSIGNED`, `WASTE_EVALUATION_DECLINED`, con `waste_id` y `waste_evaluation_request_id`. |

## Derivados

- **Contraparte visible para el Generador**: la `recipient_organization_id` de la solicitud raíz. Para las evaluaciones creadas desde una raíz a S, `forwarded_by_organization_id` = S, y `CommercialCounterpartyService` ya la resuelve como S.
