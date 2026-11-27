# Implementation Plan: Historial de correos con evidencia de envío

**Branch**: `main` (sin rama propia) | **Date**: 2026-11-26 | **Spec**: [spec.md](spec.md)

## Summary

Registrar todos los correos que envía EcoLink (una entrada por destinatario) con su evidencia de intento, aceptación o fallo, y darle al staff de EcoLink una pantalla para buscarlos, ver el detalle, reenviar avisos de negocio y exportar a CSV. Retención de 12 meses.

**Diseño técnico** (research R1–R8):
- **Captura global** con eventos del framework (`NotificationSending`, `MessageSending`, `MessageSent`, `JobExceptionOccurred`/`JobFailed`) y cierre diario de intentos sin confirmación; sin tocar los puntos de envío. El registro nunca rompe el envío.
- **Tablas canónicas** `notifications` y `notification_deliveries` con forma reducida (canal EMAIL, sin plantilla), inmutables salvo el estado.
- **Contenido**: avisos de negocio con HTML y texto; cuenta y seguridad solo texto enmascarado (`MasksMailHistory` + filtro genérico); adjuntos como metadatos.
- **Reenvío** de avisos de negocio por cola, enlazado al original; el PDF del manifiesto se re-adjunta desde `files` verificando la huella.
- **Exportación** CSV en streaming con límite y protección de fórmulas.
- **Acceso** solo staff con permisos propios; menú Administración → Historial de correos.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito

**Primary Dependencies**: eventos de notificaciones, correo y cola de Laravel; `SecurityEventLogger`; patrón staff-only y 404 de la spec 023. Sin dependencias nuevas.

**Storage**: PostgreSQL 17 (dos tablas nuevas); los adjuntos no se copian.

**Testing**: Pest (`Notification::fake()` no dispara los eventos de correo: los tests de captura usan el mailer `array` real), Vitest.

**Performance Goals**: el registro agrega ≤ 3 escrituras por destinatario; lista < 300 ms con índices; exportación en streaming.

**Constraints**: nunca romper un envío; ningún secreto en la base; inmutabilidad; solo staff.

**Scale/Scope**: decenas a cientos de correos al día; 12 meses ≈ < 200 000 filas.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ✅ `esquema-bd` punto 10 (`notifications`, `notification_deliveries`). Nombres canónicos con desvíos justificados (R8); se registra al cerrar. |
| II. Trazabilidad | ✅ CU-058.1–.8, RN-NOT-128–172, RN-178/180; tests con `spec 024 FR-xxx`. |
| III. No reinterpretación | ✅ 9 aclaraciones; desvíos del canon en la tabla de la spec. |
| IV. TDD | ✅ |
| V. Seguridad | ✅ Revisión obligatoria: enmascarado de secretos, HTML guardado (CSP/iframe sandbox), CSV, acceso staff, reenvío. |

## Project Structure

```text
backend/
├── database/migrations/2026_11_28_00000{1,2}_*.php
├── app/Models/{MailNotification,MailNotificationDelivery}.php      # tablas notifications / notification_deliveries
├── app/Notifications/Contracts/MasksMailHistory.php                # + implementación en las clases de cuenta
├── app/Services/MailHistory/{MailHistoryRecorder,MailContext,SecretMasker,MailResender}.php
├── app/Listeners/MailHistory/*.php                                  # NotificationSending, MessageSending, MessageSent, JobExceptionOccurred, JobFailed
├── app/Jobs/ResendLoggedMail.php
├── app/Console/Commands/{CloseStaleMailAttempts,PruneMailHistory}.php + routes/console.php
├── app/Policies/MailHistoryPolicy.php
├── app/Http/Controllers/Api/Admin/MailHistoryController.php (+ Resources, Requests)
├── database/seeders/{PermissionSeeder,RolePermissionSeeder}.php
└── tests/Feature/MailHistory/*.php

frontend/
├── packages/app/features/admin/{mailHistoryApi,mailHistoryTypes}.ts (+ test)
├── apps/next/app/(dashboard)/admin/mail-history/{page.tsx,[uuid]/page.tsx}
├── apps/next/features/admin/mail-history/{MailHistoryListScreen,MailHistoryDetailScreen,DeliveryTimeline}.tsx (+ tests)
└── apps/next/config/sidebar-nav.tsx
```

## Fases

1. **Base**: migraciones, modelos, permisos, policy, `SecretMasker`.
2. **US1/US2**: captura (listeners, contexto, cierre de intentos), lista y detalle.
3. **US3**: reenvío.
4. **US4**: exportación.
5. **Cierre**: depuración de 12 meses, seguridad, `/code-review`, navegador, `esquema-bd`, commit cuando el usuario lo pida.

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| `notifications` sin `notification_template_id` | El correo no tiene plantillas administrables (spec 023) | Plantilla ficticia por clase |
| Trigger de inmutabilidad con excepción de depuración | RN-NOT-130/155 + retención de 12 meses | Borrado lógico (crecería sin límite) |
