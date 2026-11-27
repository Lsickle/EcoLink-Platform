# Implementation Plan: Administración de la bandeja de notificaciones

**Branch**: `main` (sin rama propia) | **Date**: 2026-11-26 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/023-plantillas-notificaciones/spec.md`

## Summary

El Administrador de EcoLink administra desde Administración → Notificaciones los 36 avisos de la bandeja: texto (título y cuerpo con variables), activación en la bandeja, criticidad y roles que ven el aviso, con vista previa, notificación de prueba en su bandeja e historial con restaurar. Los correos no cambian (Clarification 14).

**Diseño técnico**:
- **Tablas**: `notification_templates` (vigente por aviso y canal `IN_APP`), `notification_template_recipients` (roles), `notification_template_versions` (historial); columnas nuevas `exposed_variables` y `recipient_mode` en `notification_events` e `is_test` en `inbox_notifications` (R1, data-model).
- **Migración** a la versión 1 con el texto actual y 6 críticos; el seeder deja de pisar lo administrado (R2).
- **Render** con la plantilla vigente y respaldo al texto del sistema (R3); roles filtran solo la bandeja, con respaldo a todos los del permiso (R5).
- **API** `/api/admin/notification-events…` con concurrencia por versión (R6), vista previa y prueba (R7), solo staff con permisos propios (R8).
- **Web**: lista y pantalla de configuración en el grupo Administración; etiqueta "Prueba" en la bandeja.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito

**Primary Dependencies**: `InboxNotifier`/`InboxMessage`/`NotificationEventSeeder` (spec 022), `SecurityEventLogger`, `CodedConflict`/`CodedUnprocessable`. Sin dependencias nuevas.

**Storage**: PostgreSQL 17: tres tablas nuevas y tres columnas.

**Testing**: Pest, Vitest + Testing Library

**Target Platform**: API `/api/admin`, web `apps/next`

**Project Type**: monorepo web

**Performance Goals**: el render con plantilla no agrega consultas por destinatario (una carga por evento); pantallas de administración < 300 ms.

**Constraints**: sin cambio visible al migrar; el correo nunca depende de esta configuración; un texto inválido nunca rompe la acción; solo staff.

**Scale/Scope**: 36 avisos; pocos administradores.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ✅ Se consultó `esquema-bd` (punto 28 de la 022; `notification_templates`, `notification_template_recipients` del diseño canónico). Se usan los nombres canónicos; `channel` limitado a `IN_APP` por decisión del usuario. Se registra al cerrar. |
| II. Trazabilidad | ✅ CU-055/056, RN-NOT-023/027/036/037/047/051/100; tests con `spec 023 FR-xxx`. |
| III. No reinterpretación | ✅ 18 aclaraciones; el desvío del canon (correo fuera) está en la Trazabilidad de la spec. |
| IV. TDD | ✅ |
| V. Seguridad | ✅ Revisión obligatoria: acceso solo staff, roles que no amplíen permisos, render de variables. |

**Re-check post-diseño**: sin violaciones.

## Project Structure

```text
backend/
├── database/migrations/2026_11_27_00000{1..4}_*.php
├── database/seeders/NotificationEventSeeder.php       # variables, recipient_mode; no pisa lo administrado
├── database/seeders/{PermissionSeeder,RolePermissionSeeder}.php
├── app/Models/{NotificationTemplate,NotificationTemplateVersion}.php (+ NotificationEvent, InboxNotification)
├── app/Policies/NotificationEventPolicy.php
├── app/Services/Notifications/{NotificationTemplateService,TemplateRenderer}.php
├── app/Services/Notifications/InboxNotifier.php        # plantilla vigente + roles
├── app/Http/Controllers/Api/Admin/NotificationEventController.php
├── app/Http/Requests/Admin/{UpdateNotificationEvent,PreviewNotificationTemplate,RestoreNotificationTemplate}Request.php
├── app/Http/Resources/{NotificationEvent,NotificationEventRow,NotificationTemplateVersion}Resource.php (+ InboxNotificationResource)
├── routes/api.php, app/Providers/AppServiceProvider.php
└── tests/Feature/NotificationTemplates/*.php

frontend/
├── packages/app/features/admin/{notificationEventsApi,notificationEventsTypes}.ts (+ test)
├── apps/next/app/(dashboard)/admin/notification-events/{page.tsx,[code]/page.tsx}
├── apps/next/features/admin/notification-events/{NotificationEventsListScreen,NotificationEventScreen,TemplateEditor,RecipientRolesField,VersionHistory}.tsx (+ tests)
├── apps/next/features/notifications/{NotificationsPanel,NotificationsScreen}.tsx   # etiqueta "Prueba"
└── apps/next/config/sidebar-nav.tsx                                               # Administración → Notificaciones
```

## Fases

1. **Base**: migraciones, modelos, seeder sin pisar, permisos, policy, `TemplateRenderer` (validación y render con respaldo).
2. **US1/US2**: `InboxNotifier` con plantilla vigente; API de detalle, edición, vista previa y prueba; pantallas.
3. **US3**: roles en la bandeja.
4. **US4**: historial y restaurar.
5. **US5**: lista con filtros y menú.
6. **Cierre**: seguridad, `/code-review`, navegador, `esquema-bd`, memoria, commit cuando el usuario lo pida.

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| `channel` solo `IN_APP` | Decisión del usuario: el correo se configura por desarrollo | Plantillas de correo: descartadas por HTML, adjuntos e imágenes |
| `is_test` en `inbox_notifications` | Distinguir la prueba del administrador | Tabla aparte de pruebas: duplicaría la bandeja |
