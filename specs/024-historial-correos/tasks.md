# Tasks: Historial de correos con evidencia de envío

**Input**: `/specs/024-historial-correos/` — spec.md (Clarifications 1–9, FR-001…FR-014), plan.md, research.md R1–R8, data-model.md, contracts/api.md, quickstart.md.

**Tests**: obligatorios (TDD), nombres con `spec 024 FR-xxx`. **Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**: Pest filtrado `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…` (un solo agente corre Pest); suite completa con `COMPOSER_PROCESS_TIMEOUT=0`. Pint `vendor/bin/sail bin pint --dirty --format agent`. Vitest `cd frontend/apps/next && npx vitest run <ruta>`; `npx tsc --noEmit -p .`. Tras tocar listeners o jobs: `docker restart backend-laravel.queue-1`.

**Precedentes**: staff-only, 404 idéntico, permisos y menú de la spec 023 (`NotificationEventPolicy`, `AuthorizesNotificationEvent`); `InboxNotifier::safely()`; listeners `MarkManifestLoadRecipientSent`; streaming de exportaciones existentes si las hay; `W/features/admin/notification-events/*`.

---

## Phase 1: Setup

- [X] T001 Línea base anotada al final: `--parallel --filter='Notification|Inbox|Mail|Rbac|Permission|Manifest|Reception|Certificate'`; Vitest de `W/features/admin/notification-events` y `W/config/sidebar-nav.test.tsx`.
- [X] T002 Inventario de las 30 clases de `B/app/Notifications`: `mail_type`, categoría (BUSINESS si implementa `InboxNotification`), secretos que llevan (para `MasksMailHistory`) y adjuntos. Anotarlo en `data-model.md` §3 y reportar cualquier correo que no salga por notificaciones.

## Phase 2: Foundational

- [X] T003 Migraciones `B/database/migrations/2026_11_28_000001_create_notifications_table.php` y `…000002_create_notification_deliveries_table.php` (CHECKs, índices, triggers de inmutabilidad con excepción `ecolink.mail_prune`). Test `B/tests/Feature/MailHistory/MailHistorySchemaTest.php`.
- [X] T004 [P] Modelos `MailNotification` / `MailNotificationDelivery` + factories.
- [X] T005 [P] Permisos `notifications.history.read` / `.resend` / `.export` (solo ADMINISTRADOR) + `MailHistoryPolicy` (permiso **y** staff); `RbacSeederTest`; test de policy.
- [X] T006 [P] `MasksMailHistory` + implementación en las clases de cuenta y `SecretMasker` (valores exactos + filtro genérico de URLs con `token|signature|code|expires` y códigos de 6 dígitos). Test unitario con los correos reales de recuperación, invitación y confirmación.

## Phase 3: US1 + US2 — Captura, lista y detalle (P1) 🎯 MVP

- [X] T007 [P] [US1] `B/tests/Feature/MailHistory/MailCaptureTest.php` (FR-001–FR-005): con el mailer `array`, un aviso de negocio a 2 usuarios crea 2 entradas BUSINESS con HTML, texto, organización y `ACCEPTED`; ruta anónima por dirección; recuperación de contraseña sin el código en ninguna columna; manifiesto con adjunto (metadatos + `file_id`); fallo del transporte en cola → intentos y `FAILED` con motivo; reintento sobre la misma entrada; intento sin confirmación cerrado por el comando; un error al registrar no impide el envío; inmutabilidad.
- [X] T008 [US1] Listeners, `MailContext`, `MailHistoryRecorder`, comando `notifications:close-stale-mail` (cada 15 min) y registro en el scheduler.
- [X] T009 [P] [US1] `B/tests/Feature/MailHistory/MailHistoryApiTest.php` (contracts §1–§3, FR-007, FR-008, FR-013): filtros, orden, paginación, `mail_types`; detalle con línea de tiempo, padre y reenvíos; `/html` con CSP y solo BUSINESS; 404 para no staff (ADMINISTRADOR de cliente incluido).
- [X] T010 [US1] `MailHistoryController` (`index`, `show`, `html`), resources, rutas.
- [X] T011 [P] [US1] Cliente `P/features/admin/mailHistoryTypes.ts`, `mailHistoryApi.ts` + test.
- [X] T012 [US1] `W/features/admin/mail-history/MailHistoryListScreen.tsx` + página: filtros en la URL (estado, categoría, tipo, organización, destinatario, fechas, asunto), tabla paginada; ítem "Historial de correos" en Administración (staff, `notifications.history.read`); tests.
- [X] T013 [US2] `MailHistoryDetailScreen.tsx` + `DeliveryTimeline.tsx` + página: asunto, texto, HTML en iframe `sandbox` (solo BUSINESS), adjuntos, línea de tiempo, enlaces a original y reenvíos; tests.

## Phase 4: US3 — Reenvío (P2)

- [X] T014 [P] [US3] `B/tests/Feature/MailHistory/MailResendTest.php` (FR-009–FR-011): reenvío BUSINESS crea entrada hija con su evidencia y auditoría `MAIL_RESENT`; ACCOUNT → 422 `NOT_RESENDABLE`; usuario desactivado → `RECIPIENT_UNAVAILABLE`; manifiesto re-adjunta el PDF verificando la huella, si no `ATTACHMENT_UNAVAILABLE`; limitador; fallo del reenvío deja evidencia; 404 sin `.resend`.
- [X] T015 [US3] `MailResender`, job `ResendLoggedMail`, endpoint `resend`.
- [X] T016 [US3] Botón "Reenviar" con confirmación en el detalle (oculto con `resend_blocked_reason`, explicando el motivo); test.

## Phase 5: US4 — Exportación (P3)

- [X] T017 [P] [US4] `B/tests/Feature/MailHistory/MailHistoryExportTest.php` (FR-012): mismas filas que la lista con filtros, sin cuerpo, BOM, fórmulas neutralizadas, límite 50 000, auditoría, limitador, 404 sin `.export`.
- [X] T018 [US4] Endpoint `export` en streaming.
- [X] T019 [US4] Botón "Exportar CSV" en la lista con los filtros actuales; test.

## Phase 6: Polish & cierre

- [X] T020 `notifications:prune-mail-history` diario (12 meses, por lotes, con `ecolink.mail_prune`) + test (FR-006).
- [X] T021 Pint, `tsc`, Vitest y `composer test` completos en verde (con `next dev` apagado).
- [X] T022 Revisión de seguridad (`especialista-seguridad`): enmascarado, HTML guardado y su vista, CSV, reenvío, acceso, inmutabilidad.
- [X] T023 `/code-review` y correcciones.
- [X] T024 Navegador (Playwright, ver memoria "Playwright en WSL") con los escenarios de `quickstart.md`.
- [X] T025 `esquema-bd`, memoria, despliegue (migraciones, seeders de permisos, scheduler, `queue:restart`).
- [X] T026 (27f8cbc, push 2026-11-27) Commit cuando el usuario lo pida: `feat(notificaciones): historial de correos con evidencia de envío (spec 024, CU-058)`, sin `.specify/feature.json`.

## Dependencies

T001–T002 → T003 → (T004 ‖ T005 ‖ T006) → US1/US2 → US3 y US4 en paralelo → cierre. Frontend en paralelo contra el contrato.

## Línea base y resultados

**T001 (línea base, 2026-11-26)**: `--parallel --filter='Notification|Inbox|Mail|Rbac|Permission|Manifest|Reception|Certificate'` → 1496 tests (1490 en verde + 6 de `RbacSeederTest` en rojo a propósito: el archivo ya traía los conteos nuevos de T005). Vitest: lo corre el agente de frontend.

**Backend T001–T010, T014–T015, T017–T018, T020 (2026-11-26)**:
- `tests/Feature/MailHistory/*` + `tests/Unit/Notifications/MailHistorySecretMaskerTest.php`: 80 tests en verde (408 aserciones), todos vistos en rojo antes de implementar.
- Regresión `--parallel --filter='Mail|Notification|Inbox|Rbac|Permission|Manifest|Reception|Certificate|Invitation|Password|Relationship|BulkImport'`: **2074 en verde**, 0 fallos (565 s). Sin huérfanos antes ni después.
- Pint `--dirty` sin cambios pendientes. Migraciones `2026_11_28_000001`/`000002` y `PermissionSeeder` + `RolePermissionSeeder` corridos en la base de desarrollo; cola reiniciada. Humo real (cola `database` + Mailpit): una entrada SENT con `QUEUED, ATTEMPT, ACCEPTED`.
- Desvíos del research: el fallo se captura con `NotificationFailed` (no `JobExceptionOccurred`/`JobFailed`); `mail_key` = id de la notificación + huella de la dirección; el cierre de intentos corre cada 15 min (research decía diario); un correo que falla antes de armarse crea su entrada sin contenido y la completa una sola vez en el reintento (excepción del trigger); las imágenes en línea (logo) no cuentan como adjuntos. Detalle en el reporte al hilo principal.

**Correcciones de la revisión de seguridad (backend, 2026-11-26)**: M1 (reenvío bloqueado si el destinatario cambió de organización o el correo de la organización cambió; `recipient_kind`; `resend_address`/`resend_blocked_message`; el job revalida), M2 (test de arquitectura sobre `app/Notifications`; cuenta sin `MasksMailHistory` no guarda cuerpo), M3 (HTML 90 días, resto 12 meses, `parent_notification_id` SET NULL, `MAIL_HISTORY_VIEWED`, R6), B1 (CSP de `/html`), B3, B4, B5(a), B8, `ShouldBeEncrypted` en el código de recuperación; `deliveries[].unconfirmed`. Migraciones `2026_11_28` editadas y rehechas en desarrollo. 111 tests de la spec en verde.

**Correcciones del code review (backend, 2026-11-26)**: motivo ≤ 500 caracteres; cada reintento que falla antes de armarse suma ATTEMPT + FAILED; exportación por clave estable con tope de `id`; cierre de envíos sin salir de la cola a los 60 min y FAILED en el job sin HTML; detalle sin descargar adjuntos (una descarga por adjunto en el job); `notification_send_id` indexado; motivo propio para lo que no llegó a armarse; `X-EcoLink-Mail-Id` aleatorio por mensaje; imports ordenados. 119 tests de la spec; regresión 2103 en verde.

### Cierre (2026-11-26)

- T022: revisión de seguridad sin críticos ni altos; M1–M3, B1, B3–B5, B8 aplicados; decisiones del usuario: bloquear reenvío si cambió la organización, HTML 90 días, recuperación de contraseña cifrada en cola (aclaraciones 12–13). B2 (Markdown en correos de negocio) no se abrió en Linear.
- T023: `/code-review` con 9 hallazgos, todos corregidos (motivo > 500, intentos repetidos antes de armar, exportación estable, entradas en cola eternas, detalle sin descargar adjuntos, `notification_send_id`, motivo "no llegó a armarse", cabecera aleatoria, Pint).
- T024: navegador con correos reales (Mailpit): recuperación enmascarada sin reenvío, aviso de negocio, fallo con Mailpit apagado (3 intentos + FAILED), reenvío enlazado y SENT, filtros, CSV, HTML en iframe sandbox (logo `cid:` bloqueado por la CSP, esperado), ADMINISTRADOR de cliente redirigido.
- T025: `esquema-bd` punto 30 y bloques DDL; memoria. Datos QA: `notifications` 1–5.
- T021: backend `composer test` 5897 passed; Vitest 3424/3424; `tsc` 0; Pint aplicado a 6 archivos de la 024 (119 tests de la spec siguen verdes).
