# Tasks: Administración de la bandeja de notificaciones

**Input**: Design documents from `/specs/023-plantillas-notificaciones/`

**Prerequisites**: `plan.md`; `spec.md` (Clarifications 1–18, FR-001…FR-017); `research.md` R1–R9; `data-model.md`; `contracts/api.md`; `quickstart.md`.

**Tests**: obligatorios (TDD). Nombres con `spec 023 FR-xxx`.

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**: Pest filtrado `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…` (`--parallel` en regresiones; un solo agente corre Pest). Pint `vendor/bin/sail bin pint --dirty --format agent`. Vitest `cd frontend/apps/next && npx vitest run <ruta>`; `npx tsc --noEmit -p .`. Tras tocar `InboxNotifier`: `docker restart backend-laravel.queue-1`.

**Precedentes**: `B/app/Services/Notifications/{InboxNotifier,InboxQuery}.php`, `B/app/Notifications/Inbox/InboxMessage.php`, `B/database/seeders/NotificationEventSeeder.php` (spec 022); catálogos staff-only (memoria "Catálogos globales solo EcoLink"); concurrencia por versión de `WeightDistributionService`; `W/features/admin/certificates/CertificatesInboxScreen.tsx` (lista con filtros); `W/features/notifications/*`.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final: backend `--parallel --filter='Notification|Inbox|Rbac|Permission'`; Vitest de `W/features/notifications/` y `W/config/sidebar-nav.test.tsx`.
- [X] T002 Definir en `NotificationEventSeeder` las **variables expuestas** de los 36 avisos (nombre, descripción en español, ejemplo) a partir de los parámetros reales de cada `toInbox()`, y su `recipient_mode` (`ORGANIZATION_PERMISSION` si pasa por `deliverToOrganization`; `FIXED` si es a usuario concreto, por dirección o por rol de planta). Anotar la tabla resultante en `data-model.md` §1 y confirmar que ninguna variable es un dato personal, nota, motivo, sede o placa.

---

## Phase 2: Foundational

- [X] T003 Migraciones `B/database/migrations/2026_11_27_000001_add_admin_columns_to_notification_events.php` (`exposed_variables`, `recipient_mode`, CHECK crítico⇒activo, críticos iniciales), `…000002_create_notification_templates_table.php` (+ datos: plantilla `IN_APP` v1 por evento con el texto actual), `…000003_create_notification_template_recipients_and_versions.php` (versión 1 `MIGRATION` por plantilla; trigger solo inserción en versiones) y `…000004_add_is_test_to_inbox_notifications.php`. Test `B/tests/Feature/NotificationTemplates/NotificationTemplateSchemaTest.php` (CHECK, UNIQUE, trigger, datos migrados = texto actual, 6 críticos). `migrate`, `rollback --step=4`, `migrate`.
- [X] T004 [P] Modelos `NotificationTemplate`, `NotificationTemplateVersion` (+ factories); relaciones en `NotificationEvent` e `is_test` en `InboxNotification`. Ajustar `NotificationEventSeeder` para que en eventos existentes no escriba `is_active` ni `criticality` ni toque plantillas, y cree plantilla v1 para eventos nuevos. Test `NotificationEventSeederTest` (idempotencia sin pisar lo editado).
- [X] T005 [P] Permisos `notifications.templates.read` (1) y `.manage` (2) en `PermissionSeeder`, solo ADMINISTRADOR en `RolePermissionSeeder`; actualizar `RbacSeederTest`. `B/app/Policies/NotificationEventPolicy.php` (`viewAny`, `view`, `manage`: permiso **y** `isPlatformStaff()`; lo demás 404). Test `NotificationEventPolicyTest` (staff ADMINISTRADOR sí; ADMINISTRADOR de cliente no; otros roles no).
- [X] T006 `B/app/Services/Notifications/TemplateRenderer.php`: `validate(string $text, array $variables): array` (variables desconocidas o llaves mal formadas), `render(string $text, array $params): string`, `renderWithFallback(template, defaults, params)` (respaldo y registro `NOTIFICATION_TEMPLATE_RENDER_FAILED`), límites de largo. Test unitario.

**Checkpoint**: esquema, datos migrados, permisos, policy y renderer listos.

---

## Phase 3: User Story 1 + 2 — Editar texto, activar y críticos (P1) 🎯 MVP

**Goal**: editar título y cuerpo, vista previa, prueba en la bandeja propia, activar/desactivar en la bandeja, criticidad.

**Independent Test**: editar el título de "Solicitud de servicio enviada" → la próxima notificación lo usa y el correo no cambia; desactivar un aviso → no aparece en la campana pero sale el correo; desactivar un crítico → 422.

- [X] T007 [P] [US1] `B/tests/Feature/NotificationTemplates/InboxUsesTemplateTest.php` (FR-004, FR-008, FR-009): `InboxNotifier` usa la plantilla vigente; texto con variable que ya no existe o parámetro faltante → texto por defecto + registro; tras la migración el texto es idéntico al de la 022; el correo no cambia (`Notification::fake()`).
- [X] T008 [P] [US1] `B/tests/Feature/NotificationTemplates/NotificationEventUpdateTest.php` (contracts §2–§5, FR-002, FR-003, FR-005–FR-007, FR-015, FR-016): detalle; `PUT` de texto, activación y criticidad crea versión y audita; 409 `TEMPLATE_CHANGED`; 422 `UNKNOWN_VARIABLE`, `CRITICAL_CANNOT_BE_DISABLED`, vacío o largo; desactivar → `InboxNotifier` no crea filas y el correo sale; `preview` con ejemplos; `test` crea una fila `is_test` solo en la bandeja del actor, sin `href`, limitador 10/min; 404 para no staff.
- [X] T009 [US1] Integrar `TemplateRenderer` en `InboxNotifier` (una carga de plantilla por evento, no por destinatario); `B/app/Services/Notifications/NotificationTemplateService.php` (`update`, `preview`, `sendTest` con `lockForUpdate` y versión); `NotificationEventController` (`show`, `update`, `preview`, `test`), requests, `NotificationEventResource`, rutas y limitador; `is_test` en `InboxNotificationResource`.
- [X] T010 [P] [US1] Cliente `P/features/admin/notificationEventsTypes.ts` y `notificationEventsApi.ts` (list, get, update, preview, test, versions, restore) + test.
- [X] T011 [US1] `W/features/admin/notification-events/NotificationEventScreen.tsx` + `W/app/(dashboard)/admin/notification-events/[code]/page.tsx` + `TemplateEditor.tsx`, con tests: título y cuerpo con contador de largo, inserción de variables desde la lista (con descripción y ejemplo), validación local de `{variable}`, vista previa (llama a `preview`), "Probar en mi bandeja", interruptor de activación (deshabilitado si es crítico, con explicación), selector de criticidad, guardar con `expected_version`, 409 → aviso y recarga, aviso visible de que **el correo no cambia** con esta configuración.
- [X] T012 [P] [US1] Etiqueta "Prueba" para `is_test` en `W/features/notifications/NotificationsPanel.tsx` y `NotificationsScreen.tsx` (+ tests).

**Checkpoint**: escenarios 1–3 de `quickstart.md`.

---

## Phase 4: User Story 3 — Roles en la bandeja (P2)

- [X] T013 [P] [US3] `B/tests/Feature/NotificationTemplates/InboxRecipientRolesTest.php` (FR-010–FR-012): con roles elegidos la bandeja llega solo a usuarios con rol **y** permiso; si nadie cumple, a todos los del permiso; el correo llega a los de siempre; `role_ids` en un evento `FIXED` → 422 `RECIPIENTS_FIXED`; rol inexistente → 422 `UNKNOWN_ROLE`; roles vencidos o inactivos no cuentan.
- [X] T014 [US3] Filtro por roles en `InboxNotifier::deliverToOrganization()`, guardado de `role_ids` en `NotificationTemplateService::update` (con versión) y `available_roles` en el detalle.
- [X] T015 [US3] `W/features/admin/notification-events/RecipientRolesField.tsx` (+ test) en la pantalla: selección de roles con explicación ("solo quienes además tienen el permiso; si nadie cumple, todos los del permiso; el correo no cambia"); en eventos `FIXED`, destinatarios mostrados como fijos.

---

## Phase 5: User Story 4 — Historial y restaurar (P2)

- [X] T016 [P] [US4] `B/tests/Feature/NotificationTemplates/NotificationTemplateVersionsTest.php` (contracts §6–§7, FR-013, FR-014): cada cambio crea versión; lista más reciente primero; restaurar crea versión `RESTORE` y queda vigente; 409; 422 si la versión tiene una variable que ya no existe o desactivaría un crítico; versiones inmutables; auditoría `NOTIFICATION_TEMPLATE_RESTORED`.
- [X] T017 [US4] `NotificationTemplateService::restore`, `NotificationEventController::versions` / `restore`, `NotificationTemplateVersionResource`, rutas.
- [X] T018 [US4] `W/features/admin/notification-events/VersionHistory.tsx` (+ test): lista de versiones con usuario, fecha, motivo y qué cambió; "Restaurar" con confirmación.

---

## Phase 6: User Story 5 — Lista de avisos y menú (P3)

- [X] T019 [P] [US5] `B/tests/Feature/NotificationTemplates/NotificationEventListTest.php` (contracts §1, FR-001, FR-016, FR-017): 36 avisos con filtros `category`, `active`, `criticality`, `meta.categories`; 404 para no staff.
- [X] T020 [US5] `NotificationEventController::index` y `NotificationEventRowResource`.
- [X] T021 [US5] `W/features/admin/notification-events/NotificationEventsListScreen.tsx` + `W/app/(dashboard)/admin/notification-events/page.tsx` (+ test): agrupados por módulo, estado, criticidad, último cambio, filtros; ítem "Notificaciones" en el grupo "Administración" de `W/config/sidebar-nav.tsx` con `notifications.templates.read` y solo staff, y su test.

---

## Phase 7: Polish & cierre

- [X] T022 Pint, `tsc`, Vitest completo y `composer test` completo en verde (con `next dev` apagado). Anotar resultados.
- [X] T023 Revisión de seguridad con `especialista-seguridad`: acceso solo staff (ADMINISTRADOR de clientes fuera), que los roles nunca amplíen destinatarios más allá del permiso, render de variables (inyección, largo), notificación de prueba, auditoría.
- [X] T024 `/code-review` y correcciones.
- [X] T025 Prueba en navegador de los escenarios 1–6 de `quickstart.md`.
- [X] T026 Documentación: `esquema-bd` (tablas y columnas nuevas) y, con permiso, OneDrive y Notion; memoria; pasos de despliegue (migraciones, seeders de permisos, `NotificationEventSeeder`, reinicio de la cola).
- [X] T027 Commit 9c6bf41 (2026-11-26). Commit solo cuando el usuario lo pida: `feat(notificaciones): administración de la bandeja de notificaciones (spec 023, CU-055–056)`, sin `.specify/feature.json`.

---

## Dependencies & Execution Order

- T001–T002 → T003 → (T004 ‖ T005 ‖ T006) → US1/US2 (T007–T012) → US3 (T013–T015) y US4 (T016–T018) en paralelo → US5 (T019–T021) → cierre.
- Frontend (T010–T012, T015, T018, T021) en paralelo con el backend contra el contrato.

## Implementation Strategy

1. **MVP = US1 + US2**: editar, probar, activar y críticos.
2. **Incremento**: US3 (roles), US4 (historial), US5 (lista y menú).
3. **Cierre**: seguridad → `/code-review` → navegador → documentación → commit cuando el usuario lo pida.

---

## Línea base y resultados

(T001 se completa al empezar.)

**Backend (2026-11-26)**

- **T001 línea base**: `--parallel --filter='Notification|Inbox|Rbac|Permission'` → 486 passed (3060 assertions), 134 s.
- **T002**: tabla de variables y `recipient_mode` en `data-model.md` §1 (22 ORGANIZATION_PERMISSION, 14 FIXED). Ninguna variable es dato personal, nota, motivo, sede ni placa.
- **T003**: `migrate` → `rollback --step=4` → `migrate` en la base de desarrollo sin errores; 36 plantillas v1 y 36 versiones MIGRATION, 8 críticos, 0 textos distintos del default.
- **Tests nuevos (spec 023)**: `NotificationTemplateSchemaTest` 9, `NotificationEventSeederTest` +5, `NotificationEventPolicyTest` 5, `TemplateRendererTest` (Unit) 11, `InboxUsesTemplateTest` 7, `NotificationEventUpdateTest` 23, `InboxRecipientRolesTest` 8, `NotificationTemplateVersionsTest` 8, `NotificationEventListTest` 4.
- **Tests de la 022 ajustados por cambios intencionales**: `InboxNotifierTest` (desactivar `certificate.available` exige quitarle antes la criticidad), `MyNotificationsApiTest` (`is_test` en la notificación); `RbacSeederTest` 146→148 permisos y ADMINISTRADOR 145→147.
- **Regresión** `--parallel --filter='Notification|Inbox|Rbac|Permission|Certificate|Conciliation|WeightDistribution'` → 1168 passed (8484 assertions), 181 s. Pint `--dirty` passed.
- Seeders corridos en desarrollo: `PermissionSeeder`, `RolePermissionSeeder`, `NotificationEventSeeder`. Cola reiniciada (`docker restart backend-laravel.queue-1`).
- **Suite backend completa** `--parallel` (extra, porque `InboxNotifier` lo usan todos los módulos) → 5736 passed (36671 assertions), 767 s (`next dev` probablemente encendido). Sin procesos de test huérfanos al terminar.
- **Decisiones del usuario aplicadas (2026-11-26, TDD)**: (1) `relationship.created` pasa a ORGANIZATION_PERMISSION y los controladores de vínculos entregan la bandeja con `deliverToOrganization()` (mismos destinatarios; correo sin cambio); (2) restaurar copia solo título y cuerpo; (3) críticos iniciales 6 (de recepción solo `reception.scheduled`). Base de desarrollo: rollback/migrate de las 4 migraciones (no había ediciones administradas) + `NotificationEventSeeder`; quedan 6 críticos, 23 ORG / 13 FIXED. Regresión `--parallel --filter='Notification|Inbox|Rbac|Permission|Certificate|Conciliation|WeightDistribution|Relationship|Link|Vinculo|BulkImport|UserProvisioning'` → 1710 passed (11888 assertions). Pint passed; cola reiniciada; sin huérfanos.
- **Revisión de seguridad aplicada (2026-11-26, TDD)**: M1 `relationship.created` crítico inicial (7 críticos); M2/B1/B2 regla `App\Rules\InboxPlainText` (sin URLs, correos ni dominios; UTF-8 válido; sin `\p{Cc}` salvo `\t\n\r` ni bidi) en PUT, preview, test y restore; B3 trigger `BEFORE TRUNCATE`; B4 preview sin recortar con `length` y `near_limit`, y prueba con 422 `RENDERED_TOO_LONG`; I2 `permission_codes` en el detalle; I3 `expectedOrganizationIds` en `deliverToOrganization()`. Base de desarrollo: rollback/migrate de las 4 migraciones (sin ediciones administradas) + `NotificationEventSeeder`. Regresión con el filtro de la ronda anterior → 1742 passed (12125 assertions). Pint passed; cola reiniciada.
- **Revisión de código aplicada (2026-11-26, TDD)**: (1) solo se validan los roles agregados; detalle con `roles[].is_available`; la relación incluye roles borrados para poder quitarlos; (2) texto sin editar se arma y recorta como en la 022 sin registrar fallo; (3) limitador de la prueba en el controlador tras autorizar (404 siempre para no staff; 429 con `Retry-After`); (4) `is_active` casteado a bool antes de comparar. Regresión `--parallel` con el filtro anterior + `TemplateRenderer|InboxPlainText` → 1751 passed (12181 assertions). Pint passed; cola reiniciada; sin huérfanos.

### Cierre (2026-11-26)

- T022: backend `composer test` 5778 passed (requiere `COMPOSER_PROCESS_TIMEOUT=0`: la suite ya supera los 900 s de composer); Vitest 3358/3361 (3 timeouts de carga que pasan solos); `tsc` 0 errores; Pint aplicado a los archivos nuevos de la 023 (la deuda de Pint en 108 archivos es anterior).
- T023: revisión de seguridad sin críticos ni altos; M1, M2, B1–B4, I2, I3 aplicados (aclaraciones 22–23). Pendiente: confirmar MFA del staff.
- T024: `/code-review` con 6 hallazgos, todos corregidos (roles inactivos, falsos RENDER_FAILED, 404 antes del 429, versión fantasma, conteo por puntos de código, `esquema-bd`).
- T025: Chrome no está instalado en WSL (requiere sudo); validación de punta a punta contra la API real con staff y ADMINISTRADOR de cliente: lista (36/7 críticos/23 ORG), 404 al cliente, variables desconocidas y URL → 422, vista previa, prueba en la bandeja (is_test, sin href), crítico no desactivable, 409, guardado sin cambio, FIXED rechaza roles, historial y restaurar solo texto; páginas web 200. **Navegador (Playwright + Chromium headless en WSL, 2026-11-26)**: lista por módulo, filtros (7 críticos, 0 inactivos), editor con variable desconocida y dominio bloqueados, inserción de variable, vista previa con largo, prueba en la campana con etiqueta "Prueba", roles, desactivar, crítico bloquea el interruptor, historial con qué cambió, confirmación de restaurar (solo texto; roles y activación se mantienen), "Vínculo creado" crítico con sus dos permisos, ADMINISTRADOR de cliente sin menú y redirigido al inicio, móvil 390 px sin scroll horizontal, modo oscuro. Sin errores de consola (salvo un 401 previo al login).
- T026: `esquema-bd` punto 29 y bloques DDL; memoria. Datos QA: `collection.additional_waste` v2–v3 y `service_request.submitted` v2–v5 (ambos de vuelta al texto original, activos y sin roles); 2 notificaciones de prueba en la bandeja de `qa019-staff`.
