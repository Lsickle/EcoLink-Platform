# API Contract: Spec 010

Todas las rutas van bajo `/api/admin`. Las horas viajan en ISO 8601: se envían con offset o en UTC y vuelven en UTC (`Z`).

## Representación de la cita (`present()`, común a todas las respuestas)

```json
{ "id": 12, "unload_request_id": 7, "receiving_branch_id": 27, "status": "SCHEDULED",
  "scheduled_date": "2026-11-10", "scheduled_start_at": "2026-11-10T13:00:00Z", "scheduled_end_at": "2026-11-10T14:00:00Z",
  "has_unnotified_changes": false, "last_notified_at": "2026-11-07T20:10:00Z",
  "last_notified_start_at": "...", "last_notified_end_at": "...", "is_active": true,
  "unload_request": { "id": 7, "request_number": "SOL-2-…", "service_modality": "SELF_TRANSPORT",
                      "estimated_arrival_at": "…", "generator_organization": { "id": 2, "legal_name": "…" } } }
```

- Para quien no es personal de EcoLink se ocultan los ids de usuario, igual que hoy.
- Los campos `proposed_by_*`, `counter_*` y `confirmed_*` dejan de exponerse.

## Endpoints

### `GET plant-reception-schedules?receiving_branch_id=&start_from=&start_to=&status=`
- Es el calendario, con la misma forma que hoy.
- `status` acepta DRAFT, SCHEDULED o CANCELLED.
- El lado que pide nunca recibe filas DRAFT.
- Solo devuelve citas vigentes, salvo que se pida `status=CANCELLED`.

### `GET unload-requests?receiving_branch_id=&status=APPROVED&service_modality=SELF_TRANSPORT&without_reception_schedule=1`
- Alimenta el panel de pendientes.
- Las filas agregan `estimated_arrival_at`, `total_quantity` y la unidad, `vehicle {plate_number}` y `origin_organization {id, legal_name}`.

### `POST unload-requests/{unloadRequest}/reception-schedule`
- Body: `{ "scheduled_date": "2026-11-10", "scheduled_start_at": "2026-11-10T08:00:00-05:00", "scheduled_end_at": "2026-11-10T09:00:00-05:00" }`.
- Respuesta 201 con la cita en DRAFT.
- 403 si quien llama no es la receptora.
- 409 si ya existe una cita vigente.
- 422 por reglas de horario (pasado, duración, múltiplos de 15, día local).

### `PATCH plant-reception-schedules/{schedule}`
- Body: los mismos 3 campos.
- Respuesta 200 con la cita actualizada. Si estaba en SCHEDULED, `has_unnotified_changes` pasa a true.
- 409 si hubo un cambio concurrente.
- 422 si la cita está en CANCELLED, o por reglas de horario.

### `POST plant-reception-schedules/{schedule}/notify`
- Respuesta 200 con:
  ```json
  { "plant_reception_schedule": { ... },
    "notification": { "id": 3, "kind": "CHANGED", "slot_start_at": "...", "previous_start_at": "...", "notified_at": "...",
                      "recipients": [ { "email": "a***@immetal.com", "source": "LOGISTICS", "status": "QUEUED" } ] } }
  ```
- El correo de cada destinatario se enmascara en la respuesta: primera letra, `***` y el dominio.
- 422 `{"errors":{"recipients":["No hay destinatarios con correo para notificar este agendamiento."]}}` si no hay a quién enviar. En ese caso el estado no cambia.

### `DELETE plant-reception-schedules/{schedule}`
- Si la cita está en DRAFT: 204.
- Si está en SCHEDULED: cancela y notifica (R11). Responde 200 con la cita CANCELLED y la notificación.
- 422 si no hay destinatarios para la cancelación, y en ese caso la cita no se cancela.

### `GET plant-reception-schedules/{schedule}/notifications`
- Solo para la receptora y el personal de EcoLink.
- Devuelve las notificaciones en orden descendente, con sus destinatarios: `status`, `sent_at`, `failed_at` y `error`. El correo va enmascarado, salvo para el personal de EcoLink.

### Se retiran
- `POST plant-reception-schedules/{id}/counter-propose`
- `POST plant-reception-schedules/{id}/confirm`
- `POST plant-reception-schedules/{id}/reschedule`

Se eliminan las rutas y los métodos.

## Frontend (`packages/app/features/admin`)

- `api.ts`:
  - nuevas: `createReceptionSchedule`, `updateReceptionSchedule`, `notifyReceptionSchedule`, `removeReceptionSchedule`, `fetchReceptionScheduleNotifications`;
  - `fetchUnloadRequests` acepta `serviceModality` y `withoutReceptionSchedule`;
  - se retiran `propose…`, `counterPropose…`, `confirm…` y `reschedule…`.
- `types.ts`: `AdminPlantReceptionSchedule` cambia de estados y campos. Hay tipos nuevos para la notificación y sus destinatarios.
