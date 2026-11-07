# Implementation Plan: Calendario de recepción en planta y notificación de agendamiento

**Branch**: `010-calendario-recepcion-planta` (se trabaja sobre `main`, como en las specs 004–009) | **Date**: 2026-11-07 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/010-calendario-recepcion-planta/spec.md`

## Summary

La cita de recepción en planta deja de ser bilateral. La planta receptora la crea en un calendario arrastrando las solicitudes de autotransporte Aprobadas desde un panel de pendientes; la cita nace en Borrador con 1 hora. La ajusta moviéndola o redimensionándola, con un mínimo de 15 minutos y un máximo de 24 horas. Con "Notificar agendamiento" pasa a Programada y se envía un correo a los destinatarios del Generador, y al Subgestor en la cadena.

Mover una cita Programada la deja con "cambios sin notificar". Quitarla la cancela y se notifica la cancelación. El manifiesto exige que la cita esté Programada. Las citas existentes se migran.

**Enfoque técnico**:
- **Base de datos**: la misma tabla con estados nuevos, que no requieren CHECK, y columnas de notificación. Se agregan dos tablas para registrar cada envío y su resultado por destinatario.
- **Servicio**: se reescribe `PlantReceptionScheduleService` con las operaciones crear, mover, notificar y quitar, manteniendo el bloqueo de fila y el 409. La Policy queda solo para el lado que recibe.
- **Correo**: una Notification en cola por destinatario, que se marca como enviada o fallida.
- **Pantallas**: un workspace de FullCalendar nuevo, con su hook de estado testeable, que reemplaza la agenda. El panel de la cita en el detalle de la solicitud se simplifica.

Detalle: [research.md](research.md), [data-model.md](data-model.md), [contracts/api.md](contracts/api.md).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript / React 19 / Next.js 16

**Primary Dependencies**:
- **Backend**: Laravel Notifications en una cola `database` con el worker `laravel.queue`, y Mailpit en local.
- **Web**: FullCalendar 7 (`@fullcalendar/react`, `interaction`), a través de `components/event-calendar.tsx`. No se agrega ninguna dependencia.

**Storage**: PostgreSQL 17, con una migración aditiva, una migración de datos y 2 tablas nuevas.

**Testing**: Pest con `Notification::fake()`; Vitest con Testing Library. FullCalendar se reemplaza por un stub: la lógica se prueba en el hook.

**Target Platform**: web (panel admin)

**Project Type**: monorepo web

**Performance Goals**: el calendario de una semana con hasta 200 citas y 100 pendientes carga en menos de 1 s. Notificar responde de inmediato porque los correos van a la cola.

**Constraints**:
- zona horaria: la API guarda UTC; el correo usa la zona de la organización receptora;
- concurrencia: 409;
- sin datos del conductor en el correo;
- el lado que pide nunca ve un Borrador.

**Scale/Scope**:
- backend: 3 migraciones (columnas, tablas y datos), 1 servicio reescrito, 1 resolutor de destinatarios, 1 Notification más su listener, el controlador, la Policy y las rutas;
- web: 1 pantalla y 1 workspace nuevos con su hook y su panel; se reescribe el panel del detalle.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ✅ Las columnas y tablas nuevas están declaradas en data-model.md. Se actualiza `esquema-bd` al cerrar. |
| II. Trazabilidad | ✅ Se citan la spec 010 (FR-xxx, decisiones 1–12), la spec 009 decisión 14 (reemplazada), RN-RCP-015 y D-PRG-02. |
| III. No reinterpretación | ✅ El usuario confirmó R11 (decisión 13) y R4 (decisión 14) el 2026-11-07. |
| IV. TDD | ✅ |
| V. Seguridad | ✅ Toca autorización (lados y visibilidad del Borrador), correo a terceros y datos personales (correos de los destinatarios enmascarados). Revisión de `especialista-seguridad` antes de cerrar. |

**Resultado**: pasa.

## Project Structure

```text
backend/
├── database/migrations/2026_11_08_00000{4,5,6}_*.php        # columnas, tablas de notificación, migración de datos
├── app/Models/PlantReceptionSchedule.php                     # estados, casts, relación notifications, present
├── app/Models/PlantReceptionScheduleNotification{,Recipient}.php   # nuevos
├── app/Models/User.php                                       # scope activeUsersInOrganizationWithRoles
├── app/Services/PlantReceptionScheduleService.php            # create/move/notify/remove (reescrito)
├── app/Services/ReceptionScheduleRecipientResolver.php       # nuevo
├── app/Notifications/ReceptionScheduleNotification.php       # nueva (ShouldQueue, failed())
├── app/Listeners/MarkReceptionScheduleRecipientSent.php      # NotificationSent
├── app/Policies/PlantReceptionSchedulePolicy.php             # solo el lado que recibe
├── app/Http/Controllers/Api/Admin/PlantReceptionScheduleController.php
├── app/Http/Controllers/Api/Admin/UnloadRequestController.php     # presentar la cita, filtros del panel
├── app/Http/Controllers/Api/Admin/ManifestUnloadController.php    # gate SCHEDULED
├── database/seeders/PermissionSeeder.php                    # nombre de .manage
├── routes/api.php
└── tests/Feature/Admin/{PlantReceptionScheduleControllerTest,ReceptionScheduleNotificationTest,ManifestUnloadControllerTest,UnloadRequestGeneratorSelfTransportTest}.php

frontend/
├── packages/app/features/admin/{api.ts,types.ts}
└── apps/next/
    ├── config/sidebar-nav.tsx                                # "Calendario de Recepciones"
    ├── app/(dashboard)/admin/unload-requests/agenda/page.tsx
    └── features/admin/unload-requests/
        ├── reception-calendar/ReceptionCalendarScreen.tsx (+test)
        ├── reception-calendar/ReceptionCalendarWorkspace.tsx
        ├── reception-calendar/useReceptionCalendarState.ts (+test)
        ├── reception-calendar/PendingUnloadRequestsPanel.tsx (+test)
        ├── reception-calendar/ReceptionEventDialog.tsx (+test)
        ├── ReceptionSchedulePanel.tsx (+test)                # reemplaza PlantReceptionSchedulePanel
        ├── UnloadRequestDetailScreen.tsx (+test)
        └── (se eliminan) PlantReceptionAgendaScreen.tsx, PlantReceptionSchedulePanel.tsx y sus tests
```

## Orden de implementación sugerido

1. **Base de datos**: migraciones (columnas, tablas y datos) y modelos, con sus tests de esquema y de migración de datos.
2. **Servicio y Policy**: create, move, notify y remove; la visibilidad del Borrador; el resolutor de destinatarios; la Notification y el listener. Tests con `Notification::fake`.
3. **API**: rutas nuevas, retiro de las viejas, filtros del panel en `unload-requests`, la presentación en `UnloadRequestController::show` y el gate del manifiesto. Se ajustan los fixtures de ManifestUnload y de la spec 009.
4. **Web**: tipos, api y el hook `useReceptionCalendarState`; después el panel de pendientes, el diálogo del evento, el workspace y la pantalla; el sidebar; y el panel del detalle.
5. **Cierre**: `especialista-seguridad`, `qa-test-runner`, `/code-review`, navegador con Mailpit, `esquema-bd` y commits.

## Complexity Tracking

| Elemento | Por qué hace falta | Alternativa más simple rechazada |
|---|---|---|
| 2 tablas de notificación | FR-017 exige registrar el resultado por destinatario y permitir el reenvío | Solo `last_notified_at`: no deja ver qué correo falló |
| Listener `NotificationSent` y `failed()` | No existe ningún mecanismo para registrar fallos | `failed_jobs`: no se puede consultar desde la UI ni asociar a la cita |
