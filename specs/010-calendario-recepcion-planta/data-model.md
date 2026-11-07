# Data Model: Spec 010

## `plant_reception_schedules` — cambios (migración aditiva más migración de datos)

| Columna | Tipo | Null | Nota |
|---|---|---|---|
| `has_unnotified_changes` | boolean | no, por defecto false | Se marca al mover una cita SCHEDULED y al cancelar sin notificar. |
| `last_notified_at` | timestamptz | sí | Fecha del último envío. |
| `last_notified_by` | FK users | sí, SET NULL | Quién hizo el último envío. |
| `last_notified_start_at` / `last_notified_end_at` | timestamptz | sí | Horario que conoce el Generador; es el "horario anterior" del correo CHANGED. |
| `cancelled_at` / `cancelled_by` | timestamptz / FK users | sí | Cancelación. |

**Estados** (VARCHAR, sin CHECK):
- **`DRAFT`**: vigente y no notificada. Solo la ve la receptora.
- **`SCHEDULED`**: vigente y notificada al menos una vez.
- **`CANCELLED`**: `is_active = false`. La solicitud vuelve a quedar sin cita.
- **`SUPERSEDED`**: solo se conserva en filas históricas.

En las filas nuevas, `proposed_by_role` y `proposed_by_user_id` (NOT NULL) se llenan con `RECEPTION_COORDINATOR` y el actor; en el personal de plataforma, el actor. Las columnas `counter_*`, `confirmed_*`, `counter_proposed_by_role`, `version_number` y `parent_schedule_id` dejan de escribirse.

```mermaid
stateDiagram-v2
  [*] --> DRAFT: crear (arrastrar / detalle)
  DRAFT --> DRAFT: mover / redimensionar
  DRAFT --> SCHEDULED: notificar (correo SCHEDULED)
  DRAFT --> [*]: quitar (soft delete)
  SCHEDULED --> SCHEDULED: mover (has_unnotified_changes = true)
  SCHEDULED --> SCHEDULED: notificar (correo CHANGED o reenvío; flag = false)
  SCHEDULED --> CANCELLED: cancelar y notificar (correo CANCELLED)
  CANCELLED --> [*]
```

## `plant_reception_schedule_notifications` (nueva)

`id`, `uuid`, `tenant_organization_id` (la receptora), `plant_reception_schedule_id` (FK, RESTRICT), `kind` (`SCHEDULED`/`CHANGED`/`CANCELLED`), `slot_start_at`, `slot_end_at`, `previous_start_at` (NULL), `previous_end_at` (NULL), `notified_by` (FK users), `notified_at`, `created_at`, `updated_at`.

**Regla de `kind`**:
- `SCHEDULED`: el primer envío, o un reenvío sin cambios;
- `CHANGED`: cuando `last_notified_*` existe y difiere del horario actual;
- `CANCELLED`: la cancelación.

## `plant_reception_schedule_notification_recipients` (nueva)

`id`, `notification_id` (FK, CASCADE), `email`, `user_id` (FK users, NULL), `source` (`CREATOR`/`LOGISTICS`/`ADMIN`/`DRIVER`/`INTERMEDIARY`), `status` (`QUEUED`/`SENT`/`FAILED`), `sent_at`, `failed_at`, `error` (VARCHAR 500, NULL), `created_at`, `updated_at`. Es único por `(notification_id, lower(email))`.

**Exposición**: estas filas solo las ven la receptora y el personal de EcoLink. El lado que pide ve solo `last_notified_at`.

## Reglas (servidor)

| Acción | Quién | Reglas |
|---|---|---|
| crear | receptora o personal de EcoLink | solicitud APPROVED sin cita vigente; inicio ≥ ahora; duración de 15 min a 24 h, en múltiplos de 15 min; fecha = día local de inicio |
| mover | ídem | DRAFT o SCHEDULED; mismas reglas de horario; si está SCHEDULED, `has_unnotified_changes = true` |
| notificar | ídem | DRAFT o SCHEDULED, o la cancelación; al menos un destinatario, o 422; registra la notificación y los destinatarios, encola los correos, actualiza `last_notified_*` y deja `has_unnotified_changes = false` |
| quitar | ídem | DRAFT: soft delete e `is_active = false`. SCHEDULED: CANCELLED, `is_active = false` y envío de la cancelación (R11) |
| ver | receptora, lado que pide, personal de EcoLink | el lado que pide no ve DRAFT |
| manifiesto | (existente) | exige SCHEDULED |

Todas las escrituras: `lockForUpdate`, nueva lectura y 409, re-evaluación de la Policy y `WorkflowLog` con `previous_status`/`new_status` y metadata del horario.
