# Tasks: Calendario de recepción en planta y notificación de agendamiento

**Input**: Design documents from `/specs/010-calendario-recepcion-planta/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios por la constitución (principio IV). Cada tarea de implementación va después de su test, que primero debe fallar.

**Antes de correr tests**: verificar que no haya ningún `artisan test` huérfano en el contenedor y correr solo tests filtrados. En Git Bash, Sail no corre: usar `docker compose exec -T laravel.test …`.

**Ejecutores**:
- Backend: `backend-laravel`.
- Web: `frontend-web`.
- Verificación: `qa-test-runner`.
- Revisión: `especialista-seguridad`.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [x] T001 Confirmar la línea base en verde y anotar los fallos previos si los hay:
  - [x] backend: `--filter="PlantReception|UnloadRequest|ManifestUnload"` — 314 pasan, 0 fallos (2026-11-07, `--parallel`);
  - [x] frontend: `npx vitest run features/admin/unload-requests` en `frontend/apps/next` — 5 archivos, 96 tests en verde, 0 fallos (2026-11-07).

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: esquema, migración de datos, modelo, Policy y servicio base. Ninguna historia puede cerrarse sin esto.

### Esquema y datos

- [x] T002 Test de esquema en `backend/tests/Feature/PlantReceptionScheduleNotificationSchemaTest.php`:
  - las columnas nuevas de `plant_reception_schedules` (data-model.md);
  - las dos tablas nuevas, con sus FK y su índice único `(notification_id, lower(email))`.
- [x] T003 Migraciones en `backend/database/migrations/`:
  - `2026_11_08_000004_add_notification_fields_to_plant_reception_schedules_table.php`;
  - `2026_11_08_000005_create_plant_reception_schedule_notifications_tables.php`.
- [x] T004 Test de la migración de datos (R9, FR-022), con un método público `backfill()` probado como en `2026_11_08_000003`:
  - CONFIRMED activas → SCHEDULED, con `last_notified_*` y `last_notified_at = confirmed_at`;
  - PROPOSED activas → DRAFT;
  - COUNTER_PROPOSED activas → DRAFT, con el horario contrapropuesto;
  - SUPERSEDED, sin cambios.
- [x] T005 Migración `2026_11_08_000006_migrate_plant_reception_schedules_to_scheduling_model.php`.
- [x] T006 Modelos:
  - `PlantReceptionSchedule`: constantes `STATUS_DRAFT`, `STATUS_SCHEDULED` y `STATUS_CANCELLED`; casts; relación `notifications()`; `isVigente()`;
  - modelos nuevos `PlantReceptionScheduleNotification` y `PlantReceptionScheduleNotificationRecipient`, con factories;
  - la factory de `PlantReceptionSchedule` pasa a `DRAFT` por defecto, con un estado `scheduled()`.

### Policy y visibilidad

- [x] T007 Tests de Policy y visibilidad en `backend/tests/Feature/Admin/PlantReceptionScheduleControllerTest.php`. Este archivo se **reescribe**: los tests del flujo bilateral se reemplazan, porque el flujo dejó de existir.
  - `proposeOn`/`manage`: solo el lado que recibe o el personal de EcoLink. Lado que pide y tercero → 403 (FR-002, FR-024).
  - El lado que pide no ve un DRAFT ni en `index` ni en `show` (FR-003).
- [x] T008 Implementar en `backend/app/Policies/PlantReceptionSchedulePolicy.php` y en `PlantReceptionScheduleController::index`/`show`.

**Checkpoint**: esquema migrado, datos viejos convertidos, Policy cerrada.

---

## Phase 3: User Story 1 — La planta programa arrastrando al calendario (P1) 🎯 MVP

**Goal**: crear y mover una cita en Borrador desde el calendario, con el panel de pendientes.

**Independent Test**: escenario 1 del quickstart.

### Backend

- [x] T009 [US1] Tests de servicio y API:
  - **crear** (`POST unload-requests/{id}/reception-schedule`): DRAFT; RN-RCP-015 (solo sobre Aprobadas); 409 si ya hay cita vigente; reglas de horario (pasado, menos de 15 min, más de 24 h, no múltiplo de 15 min, día local); 403 para el lado que pide;
  - **mover** (`PATCH`): DRAFT se actualiza en la misma fila; 409 concurrente con un listener `retrieved`, como en la spec 009; `WorkflowLog` con el horario anterior y el nuevo (FR-004);
  - **quitar un DRAFT** (`DELETE`): borrado lógico; la solicitud vuelve a quedar sin cita.
- [x] T010 [US1] Reescribir `backend/app/Services/PlantReceptionScheduleService.php`:
  - operaciones `create`, `move` y `remove` (solo DRAFT por ahora);
  - se conservan `lockUnchanged`, `utc` y el log;
  - se retiran `counterPropose`, `confirm`, `reschedule` y la lógica de lados de confirmación.
- [x] T011 [US1] Controlador y rutas (`routes/api.php`): crear, `PATCH` y `DELETE`; se retiran `counter-propose`, `confirm` y `reschedule`. `present()` según contracts/api.md.
- [x] T012 [US1] Filtros del panel en `UnloadRequestController::index` (`service_modality`, `without_reception_schedule`) y campos de la tarjeta (`estimated_arrival_at`, cantidad, vehículo, organización de origen). Test primero.

### Web

- [x] T013 [P] [US1] Tipos y funciones API en `frontend/packages/app/features/admin/{types.ts,api.ts}`, según contracts/api.md; se retiran las funciones del flujo viejo. Tests de `api.test.ts`.
- [x] T014 [US1] Tests del hook `frontend/apps/next/features/admin/unload-requests/reception-calendar/useReceptionCalendarState.test.ts`:
  - carga pendientes y citas por sede y por rango (`start_from`/`start_to`);
  - `createDraft`, que saca la solicitud del panel;
  - `moveSlot`, con revert ante 422 y recarga ante 409;
  - validación local de pasado y duración.
- [x] T015 [US1] Implementar `useReceptionCalendarState.ts`.
- [x] T016 [P] [US1] Tests e implementación de `PendingUnloadRequestsPanel.tsx`:
  - tarjetas con número, Generador, cantidad, vehículo y fecha deseada;
  - `data-event` con `duration: '01:00'`;
  - callback de hover para resaltar la fecha deseada.
- [x] T017 [US1] `ReceptionCalendarWorkspace.tsx`, con `EventCalendar`:
  - `editable`, `droppable`, `snapDuration: '00:15'`, `defaultTimedEventDuration: '01:00'`, `timeZone: 'local'`, locale español;
  - `eventAllow` para el pasado y la duración;
  - `eventReceive`/`eventDrop`/`eventResize` conectados al hook;
  - evento de fondo para la fecha deseada;
  - selector de sede; el personal de EcoLink escoge antes la organización.
- [x] T018 [US1] `ReceptionCalendarScreen.tsx` (+test con stub del workspace, `dynamic` sin SSR) y la página `app/(dashboard)/admin/unload-requests/agenda/page.tsx`. En el sidebar, "Calendario de Recepciones". Se eliminan `PlantReceptionAgendaScreen` y su test.

**Checkpoint**: la planta arrastra, crea y mueve Borradores.

---

## Phase 4: User Story 2 — Notificar agendamiento por correo (P1)

**Goal**: notificar (DRAFT → SCHEDULED), marca de cambios sin notificar, reenvío, cancelación con correo, visibilidad del Generador.

**Independent Test**: escenarios 2 a 5 del quickstart.

### Backend

- [x] T019 [US2] Tests de `ReceptionScheduleRecipientResolver`:
  - creador solo si es de la organización Generadora (la de la sede de origen);
  - Logística y Administrador de esa organización;
  - conductor con correo;
  - en la cadena, Logística, Administrador y Operaciones del Subgestor (decisión 14);
  - sin repetidos, sin correos de relleno, sin inactivos;
  - en recolección, el creador del Gestor no entra.
- [x] T020 [US2] Implementar `app/Services/ReceptionScheduleRecipientResolver.php` y el scope `User::activeUsersInOrganizationWithRoles`.
- [x] T021 [US2] Tests de notificar (`POST …/notify`) con `Notification::fake()`:
  - DRAFT → SCHEDULED con `kind SCHEDULED`; registro de la notificación y de sus destinatarios en `QUEUED`; una notificación por destinatario;
  - `last_notified_*` y `has_unnotified_changes = false`;
  - mover una SCHEDULED → `has_unnotified_changes = true` y el lado que pide ve la hora nueva;
  - notificar de nuevo → `kind CHANGED` con el horario anterior; reenvío sin cambios → `kind SCHEDULED`;
  - sin destinatarios → 422 y el estado no cambia (FR-016);
  - 409 concurrente;
  - correos enmascarados en la respuesta.
- [x] T022 [US2] Tests de la Notification y del registro:
  - el contenido del correo (asunto, sede con dirección, horas en `organizations.timezone`, horario anterior, texto de desacuerdo, sin datos del conductor, `escapeMarkdown`);
  - el listener de `NotificationSent` marca SENT;
  - `failed()` marca FAILED con el error, y la cita sigue SCHEDULED (FR-017).
- [x] T023 [US2] Implementar:
  - `app/Notifications/ReceptionScheduleNotification.php`;
  - `app/Listeners/MarkReceptionScheduleRecipientSent.php`, registrado si hace falta;
  - `notify` en el servicio, el controlador y la ruta.
- [x] T024 [US2] Tests e implementación de quitar una SCHEDULED (decisión 13, FR-018): `DELETE` cancela y notifica `kind CANCELLED` en un paso; sin destinatarios → 422 y no cancela; la solicitud vuelve a quedar sin cita.
- [x] T025 [US2] `GET plant-reception-schedules/{id}/notifications`, solo para la receptora y el personal de EcoLink. Test de 403 para el lado que pide.

### Web

- [x] T026 [US2] Tests e implementación de `ReceptionEventDialog.tsx`:
  - datos de la cita, estado, fecha deseada y última notificación;
  - destinatarios del último envío con su resultado;
  - botones "Notificar agendamiento", "Quitar" ("Cancelar y notificar" si está Programada) y "Ver solicitud";
  - 422 sin destinatarios; 409.
- [x] T027 [US2] El hook (`notify`, `remove`) y el workspace: colores o etiquetas por estado, marca "Cambios sin notificar" y diálogo al hacer clic.

**Checkpoint**: la planta notifica y el correo llega.

---

## Phase 5: User Story 3 — Detalle de la solicitud y recolección (P2)

**Goal**: el detalle reemplaza el panel viejo, la recolección se programa desde el detalle, el manifiesto exige SCHEDULED y el lado que pide ve en solo lectura.

**Independent Test**: escenarios 4, 6 y 8 del quickstart.

- [x] T028 [US3] Backend:
  - `UnloadRequestController::show` presenta `active_reception_schedule` con el presentador común y oculta DRAFT al lado que pide (cierra la fuga de la línea base, R7);
  - `ManifestUnloadController` exige SCHEDULED (FR-021).

  Tests primero. Ajustar los fixtures de `ManifestUnloadControllerTest` (`muApprovedUnloadRequestFixture`: crear y notificar) y del bloque "decisión 14" de `UnloadRequestGeneratorSelfTransportTest`, que pasa a: el Subgestor ve la cita y recibe el correo, sin acciones.
- [x] T029 [US3] Web: tests e implementación de `ReceptionSchedulePanel.tsx`, que reemplaza `PlantReceptionSchedulePanel` y su test:
  - para la receptora: crear y editar con inicio y fin (helpers `dateTimeLocal`), notificar, quitar o cancelar y notificar, historial de envíos;
  - para el lado que pide: solo lectura con el aviso de desacuerdo;
  - acceso al calendario para la planta.
- [x] T030 [US3] Web: `UnloadRequestDetailScreen`:
  - usa el panel nuevo;
  - el botón del manifiesto exige `SCHEDULED`;
  - se elimina la lógica de lados (`scheduleSide`) que quede sin uso.

---

## Phase 6: Polish & Cross-Cutting Concerns

- [x] T031 `PermissionSeeder`: nombre visible de `plant_reception_schedules.manage` (R12); ajustar `RbacSeederTest` si fija el nombre.
- [x] T032 Revisión de `especialista-seguridad`:
  - visibilidad del Borrador;
  - Policy solo para el lado que recibe;
  - correo a terceros (destinatarios, enmascarado, contenido, `escapeMarkdown`);
  - migración de datos;
  - 409.

  Presentar los hallazgos al usuario uno por uno.
- [x] T033 Aplicar los hallazgos aprobados con TDD.
- [x] T033a (M1) `error` del destinatario: guardar un código genérico (`TRANSPORT_AUTH`/`RECIPIENT_REJECTED`/`QUEUE_UNAVAILABLE`/`UNKNOWN`); el detalle solo va a `report()`.
- [x] T033b (M2) Throttle con nombre `reception-schedule-notify` en notify, destroy y store (por usuario y cita, y por usuario).
- [x] T033c (B2) Revalidar dentro del bloqueo que la solicitud siga APPROVED en move, notify y cancel; 422 si existe un manifiesto de descargue activo; el gate del manifiesto lee la cita con `lockForUpdate`.
- [x] T033d (decisión 15) El manifiesto se bloquea si `has_unnotified_changes`.
- [x] T033e (B1) El filtro `without_reception_schedule` fuera del lado que recibe solo considera SCHEDULED.
- [x] T033f (decisión 16, B4) El Generador de la sede de origen ve en solo lectura la solicitud de recolección y su cita Programada (`isAccessibleBy`, `receptionScheduleSideOf` o equivalente, `index`). Tests de que no ve borradores ni tiene acciones.
- [x] T033g (decisión 17, B3) Sub-migración: notificación `SCHEDULED` "migrada" sin destinatarios, con `notified_by` NULL y `last_notified_by` en NULL para las citas migradas.
- [x] T033h (S1, S3, S4) Normalizar el espacio en blanco en los textos del correo; FK de tenant RESTRICT en la tabla de notificaciones; corregir el comentario obsoleto de `UnloadRequest`.
- [x] T034 Actualizar `esquema-bd` (las columnas nuevas, las 2 tablas, los estados nuevos y las rutas retiradas).
- [x] T035 `qa-test-runner`: suite completa de backend y de Vitest, y `tsc`.
- [x] T036 `/code-review`.
- [x] T037 Navegador con Mailpit: escenarios 1 a 8 del quickstart, con hernan.castillo, camilo.mendoza, carolina.vargas y JoseCaribe.
- [x] T038 Commit: `feat(descargue): calendario de recepción en planta y notificación de agendamiento por correo (spec 010)`.

---

## Dependencies & Execution Order

- **F1 → F2**: bloquean todo. Dentro de F2: T002→T003, T004→T005; T006 después de T003; T007→T008.
- **US1 (F3)**:
  - backend: T009→T010→T011, y T012 en paralelo;
  - web: T013 en paralelo con el backend; T014→T015; T016 en paralelo; T017 y T018 después de T015 y T016.
- **US2 (F4)**: depende de US1. T019→T020; T021–T022→T023; T024 y T025 después de T023; web T026–T027 después de T023, aunque sus tests se pueden escribir antes con mocks.
- **US3 (F5)**: el backend T028 depende de US2 (el manifiesto necesita notificar). La web T029–T030 depende de T013.
- **Polish**: al final.

## Parallel Opportunities

- Backend y web en paralelo en todas las historias, con los tests de web sobre mocks.
- T012 ∥ T009–T011; T016 ∥ T014–T015; T019 ∥ T021–T022 (tests).

## Implementation Strategy

1. **MVP**: F1 + F2 + US1 + US2. Calendario, borradores y notificación son el mínimo útil: sin notificar, el Generador no se entera.
2. **US3**: detalle, recolección y manifiesto.
3. **Polish**: seguridad, QA, revisión, navegador y commit.
