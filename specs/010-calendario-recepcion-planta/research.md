# Research: Spec 010 — Calendario de recepción en planta y notificación de agendamiento

Verificado contra el código el 2026-11-07, después del commit 435c97a. Rutas relativas a `backend/` o `frontend/`.

## Línea base

- **`plant_reception_schedules`** (`2026_07_21_000005`, más `2026_11_08_000003`):
  - `status` VARCHAR(30) **sin CHECK**, con valor por defecto `PROPOSED`. Valores en uso: PROPOSED, COUNTER_PROPOSED, CONFIRMED y SUPERSEDED.
  - `proposed_by_role` y `proposed_by_user_id` son **NOT NULL**.
  - `dock_location_id` es NULL.
  - Para el historial existen `version_number` y `parent_schedule_id`; `reschedule` crea una fila nueva y la anterior queda SUPERSEDED.
  - Un índice único parcial permite **una sola cita activa por solicitud** (`is_active AND deleted_at IS NULL`).
- **Servicio**: tiene `propose`, `counterPropose`, `confirm` y `reschedule`, todos con `lockForUpdate` (`lockUnchanged`) y 409. Cada transición se registra en `WorkflowLog` con `process_type = PLANT_RECEPTION_SCHEDULE`.
- **Policy**: `proposeOn` y `manage` aceptan a los dos lados (`receptionScheduleSideOf`). `view` delega en `UnloadRequest::isAccessibleBy`.
- **Manifiesto**: `ManifestUnloadController::assertUnloadRequestReadyForUnload` (442-448) exige que la cita esté `CONFIRMED`.
- **Fuga hallada**: `UnloadRequestController::show` (153) carga `activeReceptionSchedule` sin pasar por `present()`. Así les expone a los tenants `proposed_by_user_id`, `confirmed_by`, etc., y no trae `*_by_side`.
- **Correo**:
  - no hay `app/Mail`; hay 11 Notifications (`ShouldQueue`, `MailMessage`, sin vistas propias);
  - `OrganizationNotifier` descarta los correos de relleno (`sin-correo.invalid`);
  - `EscapesMarkdown` sirve para escapar el texto que escriben otras organizaciones;
  - la cola es `database` con el worker `laravel.queue`, y en local se usa Mailpit (8025);
  - en tests el correo va a `array` y la cola es `sync`;
  - **no hay ningún mecanismo para registrar fallos** de envío;
  - modelo a copiar: `ServiceRequestSubmittedNotification`.
- **Destinatarios**:
  - no hay un helper de usuarios por código de rol; el más cercano es `User::activeUsersInOrganizationWithPermission` (334-358);
  - los roles `ADMINISTRADOR` y `LOGÍSTICA` (con tilde) son globales;
  - el correo del conductor está en `people.email`, que admite NULL;
  - el creador de la solicitud es `unload_requests.created_by`. En las solicitudes de recolección ese usuario es del Gestor o del transportador, **no del Generador**.
- **Zona horaria**: `organizations.timezone` existe (por defecto `America/Bogota`) y **no se usa** en ninguna conversión.
- **Calendario**:
  - `components/event-calendar.tsx` acepta todas las `CalendarOptions` (`editable`, `droppable`, `eventDrop`, `eventResize`, `eventReceive`, `snapDuration`, `defaultTimedEventDuration`, `eventAllow`, `timeZone`, `locale`);
  - `TransportScheduleCalendarWorkspace` usa `Draggable` + `eventReceive` con `revert()` inmediato y deja el estado en React;
  - **no hay** ningún `eventDrop`/`eventResize` en uso;
  - en Vitest no se renderiza FullCalendar: se prueba el hook de estado y se reemplaza el workspace por un stub.

## Decisiones

### R1 — Estados en la misma tabla
- **Decision**: se usa la misma tabla con estos estados:
  - `DRAFT` y `SCHEDULED` para la cita vigente;
  - `CANCELLED` (con `is_active = false`);
  - `SUPERSEDED` se conserva solo como estado histórico de las filas viejas.

  Columnas nuevas:
  - `has_unnotified_changes` (bool, false por defecto);
  - `last_notified_at` y `last_notified_by` (FK users, NULL);
  - `last_notified_start_at` y `last_notified_end_at` (timestamptz, NULL): el horario que conoce el Generador, que se usa para el "horario anterior" del correo;
  - `cancelled_at` y `cancelled_by` (FK users, NULL).
- **Rationale**: como `status` no tiene CHECK, basta con migrar los datos. El índice único parcial sigue sirviendo: al cancelar, la fila sale de vigente y la solicitud vuelve al panel.
- **Alternatives**: una tabla nueva. Rechazada, porque duplicaría el vínculo con el manifiesto y la Policy.

### R2 — Mover una cita se hace en la misma fila, sin crear versiones
- **Decision**: mover o redimensionar actualiza `scheduled_*` en la misma fila. El historial (FR-004) se guarda en dos lugares:
  - `WorkflowLog`, con `previous_status` y metadata `{from:{start,end}, to:{start,end}}` en cada cambio;
  - la tabla de notificaciones (R3), que guarda cada horario notificado.

  Ya no se crean filas SUPERSEDED.
- **Rationale**: arrastrar en el calendario produce muchos cambios pequeños. Si cada uno fuera una versión, el historial se llenaría de ruido. Lo que importa es lo que se notificó.

### R3 — Registro de notificaciones y fallos
- **Decision**: dos tablas nuevas.
  - `plant_reception_schedule_notifications`:
    - `id`, `uuid`, `tenant_organization_id`, `plant_reception_schedule_id`;
    - `kind` (`SCHEDULED`/`CHANGED`/`CANCELLED`);
    - `slot_start_at`/`slot_end_at` y `previous_start_at`/`previous_end_at` (NULL);
    - `notified_by`, `notified_at` y auditoría.
  - `plant_reception_schedule_notification_recipients`:
    - `id`, `notification_id`, `email`, `user_id` (NULL);
    - `source` (`CREATOR`/`LOGISTICS`/`ADMIN`/`DRIVER`/`INTERMEDIARY`);
    - `status` (`QUEUED`/`SENT`/`FAILED`), `sent_at`, `failed_at` y `error` (texto corto).
- **Envío**: una Notification en cola por destinatario, `ReceptionScheduleNotification` (`ShouldQueue`), que lleva el id del destinatario.
  - Al enviarse, un listener del evento `NotificationSent` marca SENT.
  - Si falla, el método `failed(Throwable)` de la Notification (Laravel lo llama cuando la notificación en cola agota los reintentos) marca FAILED y guarda el error.
- **Rationale**: FR-017 exige registrar los fallos y hoy no hay nada que lo haga. Así el detalle puede mostrar "Enviado / Falló" por destinatario.

### R4 — Destinatarios
- **Decision**: un servicio nuevo, `ReceptionScheduleRecipientResolver`. El "Generador" es la organización dueña de la **sede de origen** de la solicitud: en autotransporte coincide con el transportador, y en recolección es el Generador real. Destinatarios:
  1. `created_by`, solo si es un usuario activo de la organización Generadora;
  2. los usuarios activos de esa organización con rol `LOGÍSTICA`;
  3. los usuarios activos de esa organización con rol `ADMINISTRADOR`;
  4. el `people.email` del conductor, si existe y la persona está activa;
  5. en la cadena (`requiresIntermediaryApproval()`), los usuarios activos del Subgestor destinatario con rol `LOGÍSTICA`, `ADMINISTRADOR` u `OPERACIONES` (decisión 14).

  Se eliminan los correos repetidos (comparando en minúsculas) y los de relleno (`UserProvisioningService::hasPlaceholderEmail`).
- **Nuevo scope**: `User::activeUsersInOrganizationWithRoles(int $orgId, array $roleCodes)`, construido igual que `activeUsersInOrganizationWithPermission`.
- **Decisión del usuario (14)**: en la cadena, reciben el correo los usuarios activos del Subgestor con rol `LOGÍSTICA`, `ADMINISTRADOR` u `OPERACIONES`.

### R5 — Zona horaria y contenido del correo
- **Decision**: el correo formatea el día y las horas con `receivingBranch.organization.timezone` (por defecto `America/Bogota`), en español (`Carbon::locale('es')`).
- **Contenido**:
  - asunto: «Cita de recepción programada|modificada|cancelada — SOL-…»;
  - cuerpo: Generador, sede receptora con dirección, municipio y departamento, día, horas y, si es un cambio, el horario anterior;
  - el texto «Si no está de acuerdo, comuníquese directamente con la planta receptora»;
  - un enlace al detalle (`FRONTEND_URL`).

  Todo el texto que proviene de otras organizaciones pasa por `escapeMarkdown`. No se incluyen datos del conductor.

### R6 — API
- **Decision**: se retiran las rutas `counter-propose`, `confirm` y `reschedule`. La API queda así:
  - `POST unload-requests/{id}/reception-schedule`: crea la cita en DRAFT. Reemplaza a `propose`, solo para la receptora.
  - `PATCH plant-reception-schedules/{id}`: cambia el horario. Si está en DRAFT, la actualiza en la misma fila; si está en SCHEDULED, además marca `has_unnotified_changes`.
  - `POST plant-reception-schedules/{id}/notify`: notifica y devuelve la notificación con sus destinatarios.
  - `DELETE plant-reception-schedules/{id}`: en DRAFT, borrado lógico; en SCHEDULED, cancela (ver R11).
  - `GET plant-reception-schedules/{id}/notifications`: historial de envíos, solo para la receptora y el personal de EcoLink.
  - `GET plant-reception-schedules`: el calendario existente, más el filtro `status` y la visibilidad por lado (R7).
  - `GET unload-requests` con los filtros nuevos `without_reception_schedule=1` y `service_modality=SELF_TRANSPORT`, para el panel de pendientes.
- **Todas las escrituras** bloquean la fila, responden 409 si hubo un cambio concurrente y vuelven a evaluar la Policy.
- **Validación del horario** (FR-009/FR-012): el inicio debe ser ≥ ahora; la duración, entre 15 minutos y 24 horas, en múltiplos de 15 minutos; la fecha, el día local de inicio (regla existente).

### R7 — Autorización y visibilidad
- **Decision**:
  - `PlantReceptionSchedulePolicy::proposeOn`/`manage`: solo `SIDE_RECEIVING` o el personal de EcoLink (FR-002 y FR-024).
  - `view`, `index` y `show`, para el lado que pide (transportador, o Subgestor en la cadena): solo `SCHEDULED` o `CANCELLED`, nunca `DRAFT` (FR-003).
  - `UnloadRequestController::show` pasa la cita por el mismo presentador y oculta `DRAFT` al lado que pide. Así también se cierra la fuga de la línea base.

### R8 — Manifiesto
- **Decision**: `assertUnloadRequestReadyForUnload` exige `SCHEDULED`, con el mensaje «La cita de recepción en planta de esta solicitud todavía no está Programada (notificada al Generador).». Se ajustan los fixtures de `ManifestUnloadControllerTest` para que creen y notifiquen la cita.

### R9 — Migración de datos (FR-022)
- **Decision**: una migración de datos, con `down` que no hace nada y queda documentado.
  - Las filas activas `CONFIRMED` pasan a `SCHEDULED`, con `last_notified_at = confirmed_at`, `last_notified_by = confirmed_by`, `last_notified_* = scheduled_*` y sin cambios pendientes.
  - Las filas activas `PROPOSED` pasan a `DRAFT`.
  - Las filas activas `COUNTER_PROPOSED` pasan a `DRAFT`, tomando como horario `counter_proposed_*`, que es la última propuesta.
  - Las filas `SUPERSEDED` no se tocan.
  - Las columnas `counter_*`, `confirmed_*` y `counter_proposed_by_role` se conservan, ya sin uso, como historial. No se eliminan en esta spec.

### R10 — Frontend
- **Decision**:
  - **Agenda**: la ruta `/admin/unload-requests/agenda` se queda; el sidebar pasa a decir "Calendario de Recepciones". La pantalla nueva `ReceptionCalendarScreen` carga `ReceptionCalendarWorkspace` con `dynamic(..., {ssr:false})`, igual que la Programación de Recolección.
  - **Calendario**: `EventCalendar` con `editable`, `droppable`, `snapDuration: '00:15'`, `defaultTimedEventDuration: '01:00'` y `timeZone: 'local'`. `eventAllow` impide horarios en el pasado y respeta los límites de duración. `eventReceive`/`eventDrop`/`eventResize` llaman a la API y, si falla, hacen `revert()` (en un 409 recargan). Las vistas son semana (la inicial), día, mes y lista.
  - **Estado**: un hook testeable `useReceptionCalendarState`, con las operaciones `createDraft`, `moveSlot`, `notify`, `remove` y la recarga.
  - **Panel**: `PendingUnloadRequestsPanel` muestra las tarjetas con la fecha deseada. Al pasar el cursor, el calendario dibuja un evento de fondo (`display: 'background'`) en la fecha deseada.
  - **Evento**: un diálogo con los datos, el estado, la última notificación y los destinatarios con su resultado, y los botones "Notificar agendamiento", "Quitar" y "Ver solicitud".
  - **Detalle de la solicitud**: el panel actual se reemplaza por `ReceptionSchedulePanel`.
    - Para la receptora: crear y editar con inicio y fin, notificar, quitar e historial de envíos.
    - Para el lado que pide: solo lectura, con el aviso de que los desacuerdos se tratan con la planta.

    Se eliminan contraproponer, confirmar, reprogramar y la lógica de lados del frontend.
  - **Manifiesto**: el botón exige `SCHEDULED`.

### R11 — Cancelar una cita Programada (confirmado por el usuario: decisión 13)
- **Hallazgo**: la spec dice que la cita cancelada "debe notificarse" (FR-018), pero una cita cancelada ya no se ve en el calendario. Hay que definir dónde se pulsa la notificación.
- **Propuesta**: "Quitar" sobre una cita Programada abre un diálogo **"Cancelar y notificar"**, que cancela y envía el correo de cancelación en el mismo paso. Si no hay destinatarios, no cancela y avisa. Así no queda ninguna cancelación sin notificar.
- **Alternativa**: cancelar sin enviar y mostrar en el detalle de la solicitud "Cita cancelada — sin notificar", con su botón.

### R12 — Permisos
- **Decision**: se reutilizan `plant_reception_schedules.read` y `.manage`. El nombre visible de `.manage` pasa a «Programar y notificar citas de recepción en planta» (`PermissionSeeder`). Los roles no cambian.
