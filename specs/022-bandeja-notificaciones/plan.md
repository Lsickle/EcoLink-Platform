# Implementation Plan: Bandeja de notificaciones en la web

**Branch**: `main` (sin rama propia) | **Date**: 2026-11-26 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/022-bandeja-notificaciones/spec.md`

## Summary

Cada aviso de negocio que hoy sale por correo deja además una notificación en la bandeja de cada usuario que debe recibirla. La web muestra una campana con el contador de no leídas, un panel con las últimas y una página con filtros, archivo y paginación, y consulta cada 60 s con la pestaña visible.

**Diseño técnico**:
- **Tablas**: `notification_events` (catálogo de tipos de aviso con la forma canónica, base de la spec 023) e `inbox_notifications` (una fila por usuario y evento). No se usa la tabla `notifications` ni el canal `database` de Laravel (R1).
- **Generación**: interfaz `InboxNotification::toInbox()` en las notificaciones de negocio y `InboxNotifier::deliver()` llamado en los puntos de envío, empezando por `OrganizationNotifier` (R2). Fan-out en job con inserción idempotente por (`event_key`, `user_id`) (R3).
- **Lectura**: filtro por usuario, organización actual y permiso vigente (R4).
- **API**: `/api/admin/me/notifications…`, limitador `inbox` (R6). **Depuración** diaria a 30 días (R7).
- **Web**: `NotificationBell` en el encabezado, panel y página `/admin/notifications`; sondeo propio con `visibilitychange`, sin dependencias nuevas (R8).

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito

**Primary Dependencies**: notificaciones de Laravel (solo correo, existentes), `OrganizationNotifier`, `User::activeUsersInOrganizationWithPermission`, colas (`database`, cola `default`), scheduler; `apiFetch` en la web. Sin dependencias nuevas.

**Storage**: PostgreSQL 17, dos tablas nuevas.

**Testing**: Pest (Feature y Unit), Vitest + Testing Library

**Target Platform**: API `/api/admin` y web `apps/next`

**Project Type**: monorepo web

**Performance Goals**: `summary` < 100 ms con índice parcial; fan-out de 100 destinatarios en un solo INSERT; sin demora en la acción que dispara (job en cola).

**Constraints**: idempotencia por evento y usuario; aislamiento por usuario y organización; revisión de permiso al leer; texto sin datos personales; el correo no cambia de comportamiento.

**Scale/Scope**: decenas de avisos por usuario y día como máximo; ~25 tipos de aviso.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se consultó `esquema-bd` (`notifications`, `notification_events`, `notification_templates`, `notification_preferences`: diseño sin DDL). `notification_events` sigue la forma canónica; `inbox_notifications` es tabla nueva declarada (R1). Se registra en `esquema-bd` al cerrar. |
| II. Trazabilidad | ✅ CU-055–058, RN-NOT-004/029/036/037/041/047, RN-176/179/182/188 en la spec; tests con `spec 022 FR-xxx`. |
| III. No reinterpretación silenciosa | ✅ 15 aclaraciones del usuario; la extensión del canal interno está declarada en la Trazabilidad de la spec. |
| IV. TDD | ✅ Tareas test primero. |
| V. Revisión de seguridad | ✅ Obligatoria: aislamiento por usuario y tenant, revisión de permiso, texto sin datos sensibles, enlaces. |

**Re-check post-diseño**: sin violaciones.

## Project Structure

### Documentation (this feature)

```text
specs/022-bandeja-notificaciones/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── database/migrations/2026_11_26_00000{1,2}_create_{notification_events,inbox_notifications}_table.php
├── database/seeders/NotificationEventSeeder.php (+ DatabaseSeeder)
├── database/factories/{NotificationEvent,InboxNotification}Factory.php
├── app/Models/{NotificationEvent,InboxNotification}.php
├── app/Notifications/Contracts/InboxNotification.php + app/Notifications/Inbox/InboxMessage.php
├── app/Notifications/*Notification.php          # toInbox() en las ~25 de negocio
├── app/Services/Notifications/{InboxNotifier,InboxQuery}.php
├── app/Jobs/WriteInboxNotifications.php
├── app/Services/OrganizationNotifier.php          # + InboxNotifier
├── app/Services/{CollectionRouteReassignmentNotifier,CollectionStopAdditionalWaste,ConciliationService,PlantReceptionScheduleService,ManifestLoadDeliveryService}.php
├── app/Http/Controllers/Api/Admin/{GeneratorGestorRelationship,GeneratorSubgestorRelationship}Controller.php
├── app/Http/Controllers/Api/Admin/MyNotificationsController.php
├── app/Http/Requests/Admin/UpdateMyNotificationRequest.php
├── app/Http/Resources/InboxNotificationResource.php
├── app/Console/Commands/PruneInboxNotifications.php + routes/console.php
├── app/Providers/AppServiceProvider.php            # limitador inbox
├── routes/api.php
└── tests/Feature/Notifications/*.php

frontend/
├── packages/app/features/notifications/{notificationsApi,notificationsTypes}.ts (+ test)
├── apps/next/features/notifications/{useNotificationSummary.ts,NotificationBell.tsx,NotificationsPanel.tsx,NotificationsScreen.tsx} (+ tests)
├── apps/next/app/(dashboard)/admin/notifications/page.tsx
└── apps/next/components/site-header.tsx            # campana
```

**Structure Decision**: la del monorepo; patrón de servicio + job + resource de las specs 020/021.

## Fases

1. **Base**: migraciones, catálogo y seeder, modelos y factories, `InboxMessage`/interfaz, `InboxNotifier` y job idempotente, `InboxQuery` con revisión de permiso.
2. **US2 (avisos)**: `toInbox()` y enganche en cada punto de envío; tests por tipo (destinatarios, permiso, texto sin datos personales, idempotencia, aislamiento, exclusiones).
3. **US1 (campana)**: API `summary`, `PATCH`, `read-all`; campana y panel con enlace.
4. **US3 (página)**: listado con filtros y paginación, archivo; depuración diaria.
5. **US4 (sondeo)**: hook de 60 s con `visibilitychange`.
6. **Cierre**: revisión de seguridad; `/code-review`; navegador; `esquema-bd` (y OneDrive/Notion con permiso); memoria; commit cuando el usuario lo pida.

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| Tabla `inbox_notifications` aparte de la `notifications` canónica | La bandeja (leído/archivado por usuario) y el registro de envíos de correo (spec 024) son cosas distintas | Una sola tabla: mezcla estados de entrega con lectura y obliga a plantilla nula |
| Llamadas explícitas a `InboxNotifier` en lugar de un canal en `via()` | El correo excluye usuarios con correo placeholder y cae al correo de la organización; la bandeja no debe heredar esos filtros | Canal `inbox`: perdería destinatarios y crearía filas para destinatarios anónimos |
