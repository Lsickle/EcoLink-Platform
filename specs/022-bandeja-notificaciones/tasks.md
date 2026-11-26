# Tasks: Bandeja de notificaciones en la web

**Input**: Design documents from `/specs/022-bandeja-notificaciones/`

**Prerequisites**:
- `plan.md`;
- `spec.md`: Clarifications 1–15, FR-001…FR-017;
- `research.md`: R1–R9;
- `data-model.md`, `contracts/api.md`, `quickstart.md`.

**Tests**: obligatorios (TDD, constitución IV). Cada test se escribe primero y se ve en rojo. Los nombres llevan la spec y el requisito, por ejemplo `spec 022 FR-008`.

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…` (`--parallel` en regresiones). Un solo agente corre Pest a la vez.
- Suite completa: `composer test`, con `next dev` apagado.
- Pint: `vendor/bin/sail bin pint --dirty --format agent`.
- Vitest: `cd frontend/apps/next && npx vitest run <ruta>`; tipos: `npx tsc --noEmit -p .`.
- Tras tocar jobs o notificaciones: `docker restart backend-laravel.queue-1`.

**Precedentes**:

| Pieza | Precedente |
|---|---|
| Catálogo sembrado por la plataforma | `WeightDistributionStatusSeeder`, `CertificateStatusSeeder` |
| Destinatarios por permiso | `B/app/Services/OrganizationNotifier.php`, `User::activeUsersInOrganizationWithPermission` |
| Job afterCommit idempotente | `B/app/Jobs/PrepareWeightDistribution.php`, `PrepareCertificates.php` |
| Consulta RBAC por permiso vigente | `User::queryPermission` (`B/app/Models/User.php`) |
| Limitadores | `AppServiceProvider::configureRateLimiting()` |
| Comando diario | `bulk-imports:purge-files` en `B/routes/console.php` |
| Sondeo con `visibilitychange` | `W/features/home/HomeScreen.tsx` |
| Encabezado | `W/components/site-header.tsx` |
| Pantalla con pestañas y filtros | `W/features/admin/certificates/CertificatesInboxScreen.tsx` |

**Esquema**: consultar `esquema-bd` (`notifications`, `notification_events`, `notification_templates`) antes de las migraciones.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo: backend `--parallel --filter='Notification|ServiceRequest|Conciliation|Certificate|WeightDistribution|CollectionRoute|WasteEvaluation|Relationship|ManifestLoad|ReceptionSchedule'`; Vitest de `W/components/` y `W/features/home/`.
- [X] T002 Inventario verificado de los avisos de negocio: para cada clase de `B/app/Notifications/` revisar el punto de disparo, los destinatarios reales (permiso, rol, usuario o dirección), los datos disponibles y si contiene datos personales; actualizar la tabla de `data-model.md` §3 (código, permiso, `event_key`, ruta web del elemento) y anotar las diferencias al final de este archivo. Confirmar que quedan fuera `UserInvitation`, `InvitationRevoked`, `PasswordRecoveryCode`, `PasswordResetConfirmation` y el reenvío de invitación de la carga masiva.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T003 Migraciones según `data-model.md` §1–§2: `B/database/migrations/2026_11_26_000001_create_notification_events_table.php` (CHECK de `criticality`) y `…000002_create_inbox_notifications_table.php` (UNIQUE (`event_key`, `user_id`), CHECK de `href` y de archivo⇒leída, índices incl. el parcial de no leídas). Test `B/tests/Feature/Notifications/InboxSchemaTest.php`. `migrate`, `rollback --step=2`, `migrate`.
- [X] T004 [P] `B/app/Models/NotificationEvent.php`, `NotificationEventSeeder` (idempotente, con los tipos de T002, textos en español con `{variables}`, criticidad y permiso), registrado en `DatabaseSeeder`; factory. Test `NotificationEventSeederTest` (idempotencia, todos los tipos de §3, ningún texto base pide datos personales).
- [X] T005 [P] `B/app/Models/InboxNotification.php` (+ factory con estados `unread`, `read`, `archived`), `B/app/Notifications/Inbox/InboxMessage.php` (valor inmutable: `eventCode`, `params`, `entityType`, `entityUuid`, `href`, `eventKey`, `permission`) y la interfaz `B/app/Notifications/Contracts/InboxNotification.php` (`toInbox(): InboxMessage`). Test unitario de `InboxMessage` (render de variables, rechazo de `href` absoluto o `//`, longitud de título y cuerpo).
- [X] T006 `B/app/Services/Notifications/InboxNotifier.php` (`deliver(InboxNotification, iterable $users, ?string $permission)`; `deliverToOrganization(int $orgId, string $permission, InboxNotification)` con todos los usuarios activos con el permiso, sin excluir correos placeholder; `deliverToEmails(array $emails, InboxNotification)` por dirección sin distinguir mayúsculas; evento inactivo → nada; `try/catch` con `report()`) y `B/app/Jobs/WriteInboxNotifications.php` (afterCommit, cola `default`, 3 intentos, INSERT en lote `ON CONFLICT (event_key, user_id) DO NOTHING`, `failed()` audita `INBOX_DELIVERY_FAILED` sin contenido). Tests `InboxNotifierTest` (idempotencia con reintento, sin usuarios → nada, usuarios inactivos fuera, otra organización fuera, fallo no propaga).
- [X] T007 `B/app/Services/Notifications/InboxQuery.php`: alcance visible del actor (usuario + organización actual + `permission_code` nulo o vigente por subconsulta a roles/permisos), conteo de no leídas, últimas 10, listado con filtros `status`/`category`/`from`/`to`. Test `InboxQueryTest` (permiso retirado → no se ve ni cuenta; devuelto → vuelve; cambio de organización → no se ve; staff solo lo suyo).

**Checkpoint**: tablas, catálogo, notificador idempotente y consulta con permiso listos.

---

## Phase 3: User Story 2 — Recibir en la bandeja los avisos de negocio (P1) 🎯 MVP (parte 1)

**Goal**: cada aviso de negocio crea notificaciones para sus destinatarios, además del correo de siempre.

**Independent Test**: enviar una solicitud de servicio → el usuario del gestor con `service_requests.evaluate` tiene una notificación y el correo; uno sin el permiso y uno de otra organización, nada.

- [X] T008 [P] [US2] `B/tests/Feature/Notifications/InboxDeliveryByPermissionTest.php`: para cada aviso que pasa por `OrganizationNotifier` (incluidos `WeightDistributionPending` y los 4 de certificados), se crean filas para todos los usuarios activos con el permiso (también con correo placeholder), con el `permission_code`, el texto esperado y el `href`; sin usuarios elegibles no hay filas aunque el correo caiga a la organización; la matriz no recibe; el correo sigue igual (`Notification::fake()`).
- [X] T009 [P] [US2] `B/tests/Feature/Notifications/InboxDeliveryDirectTest.php`: por rol (`UnloadRequestResourcesChanged`, `AdditionalWasteAdded`), a usuario concreto (`CrewAssignmentChanged`, `ConciliationAgreed`), vínculos (`GeneratorRelationshipCreated`) y por dirección (`ReceptionSchedule`, `ManifestLoadSigned`: solo usuarios activos con esa dirección; direcciones externas sin fila).
- [X] T010 [P] [US2] `B/tests/Feature/Notifications/InboxDeliveryGuardsTest.php`: idempotencia (mismo evento dos veces → una fila por usuario), exclusiones de cuenta y seguridad (FR-006), texto sin datos personales ni notas (FR-002; un caso por tipo con datos de prueba que incluyan nombres de personas y notas), fallo del job no revierte la acción ni el correo (FR-004).
- [X] T011 [US2] `toInbox()` en las notificaciones de negocio de `B/app/Notifications/` según `data-model.md` §3 (después de T002), y enganche: `OrganizationNotifier::notify()` llama a `InboxNotifier::deliverToOrganization()`; las llamadas directas en `CollectionRouteReassignmentNotifier`, `CollectionStopAdditionalWaste`, `ConciliationService`, `GeneratorGestorRelationshipController`, `GeneratorSubgestorRelationshipController`, `PlantReceptionScheduleService` y `ManifestLoadDeliveryService` llaman a `deliver()` / `deliverToEmails()` con los mismos destinatarios del correo.

**Checkpoint**: todos los avisos de negocio dejan notificaciones correctas.

---

## Phase 4: User Story 1 — Ver y atender mis notificaciones (P1) 🎯 MVP (parte 2)

**Goal**: campana con contador, panel con las últimas, abrir marca leída y navega, "marcar todas".

**Independent Test**: con una notificación, la campana muestra 1; abrirla navega al elemento y baja a 0.

- [X] T012 [P] [US1] `B/tests/Feature/Notifications/MyNotificationsApiTest.php` (contracts §1, §3, §4): `summary` con `unread_count` y 10 últimas no archivadas; `PATCH` leída/no leída/archivar/desarchivar (archivar marca leída); `read-all` solo las visibles del actor; ajena, de otra organización o con permiso retirado → 404 idéntico; 422 cuerpo vacío; 401 sin sesión; 429 por el limitador `inbox`.
- [X] T013 [US1] `B/app/Http/Controllers/Api/Admin/MyNotificationsController.php` (`summary`, `update`, `readAll`), `UpdateMyNotificationRequest`, `InboxNotificationResource`, rutas `me/notifications/summary`, `me/notifications/{uuid}` (PATCH), `me/notifications/read-all` en `B/routes/api.php` y limitador `inbox` (60/min por usuario) en `AppServiceProvider`.
- [X] T014 [P] [US1] Cliente y tipos `P/features/notifications/notificationsTypes.ts`, `P/features/notifications/notificationsApi.ts` (`getNotificationSummary`, `listNotifications`, `updateNotification`, `markAllNotificationsRead`) + test.
- [X] T015 [US1] `W/features/notifications/NotificationBell.tsx` y `NotificationsPanel.tsx`, con tests: icono con contador ("9+" desde 10), panel con las 10 últimas (no leídas destacadas, título, cuerpo, módulo, tiempo relativo en español), clic → marca leída y navega a `href`, "Marcar todas como leídas", "Ver todas" → `/admin/notifications`, estado vacío, accesible (botón con `aria-label` que incluye el número, panel con foco manejado). Integrar en `W/components/site-header.tsx` junto a `ThemeToggle`.

**Checkpoint**: MVP (US2 + US1) usable: escenario 1 de `quickstart.md`.

---

## Phase 5: User Story 3 — Ver todas, filtrar y archivar (P2)

**Goal**: página con filtros, paginación y archivo; depuración diaria.

**Independent Test**: con 25 notificaciones, paginar, filtrar no leídas y archivar una.

- [X] T016 [P] [US3] `B/tests/Feature/Notifications/MyNotificationsListTest.php` (contracts §2): `status` `active|unread|archived`, `category`, `from`/`to` (Bogotá), paginación ≤ 50, `meta.categories`, orden por fecha descendente, solo visibles del actor.
- [X] T017 [P] [US3] `B/tests/Feature/Notifications/PruneInboxNotificationsTest.php` (FR-015): borra leídas o archivadas de más de 30 días, conserva no leídas y las recientes; programado diario.
- [X] T018 [US3] `MyNotificationsController::index`; `B/app/Console/Commands/PruneInboxNotifications.php` (`notifications:prune-inbox`, por lotes) y su programación diaria en `B/routes/console.php`.
- [X] T019 [US3] `W/features/notifications/NotificationsScreen.tsx` + `W/app/(dashboard)/admin/notifications/page.tsx`, con test: pestañas Activas / No leídas / Archivadas en `?status=`, filtros de módulo y fechas, paginación, acciones por fila (marcar leída/no leída, archivar/desarchivar), "Marcar todas como leídas", estado vacío.

**Checkpoint**: escenarios 3 y 6 de `quickstart.md`.

---

## Phase 6: User Story 4 — Aviso de nuevas sin recargar (P2)

**Goal**: el contador se actualiza cada 60 s con la pestaña visible.

**Independent Test**: con la pestaña visible, una notificación nueva sube el contador en ≤ 60 s; oculta, no consulta.

- [X] T020 [US4] `W/features/notifications/useNotificationSummary.ts` + test (temporizadores falsos): consulta al montar, cada 60 s solo con `document.visibilityState === 'visible'`, inmediata en `visibilitychange` a visible, se detiene ante 401/403, respeta `Retry-After` en 429; compartido por la campana y la página (al actuar en la página, la campana se refresca).

**Checkpoint**: escenario 5 de `quickstart.md`.

---

## Phase 7: Polish & cierre

- [X] T021 Pint, `npx tsc --noEmit -p .`, Vitest completo y `composer test` completo en verde (con `next dev` apagado). Anotar resultados.
- [X] T022 Revisión de seguridad con `especialista-seguridad`: aislamiento por usuario y organización, revisión de permiso al leer, 404 idéntico, texto sin datos sensibles por tipo, `href` (open redirect, rutas externas), destinatarios por dirección (que una dirección compartida no filtre avisos a otra organización), limitador, idempotencia, depuración. Aplicar hallazgos con test; lo diferido a Linear con permiso.
- [X] T023 `/code-review` sobre el diff y aplicar correcciones.
- [X] T024 Prueba en navegador de los escenarios 1–6 de `quickstart.md`. Consola sin errores; campana accesible; sin scroll horizontal a 390 px.
- [X] T025 Documentación: `esquema-bd` (`notification_events` con forma canónica e `inbox_notifications`, y la extensión del canal interno) y, con permiso, su copia en OneDrive; con permiso, Notion; memoria; pasos de despliegue (migraciones, `NotificationEventSeeder`, scheduler activo para `notifications:prune-inbox`, reinicio de la cola).
- [X] T026 Commit solo cuando el usuario lo pida: `feat(notificaciones): bandeja de notificaciones en la web con avisos de negocio por permiso (spec 022, CU-055–058)`, sin `.specify/feature.json`.

---

## Dependencies & Execution Order

- **Setup (T001–T002)**, luego **Foundational (T003–T007)**: T003 primero; T004 y T005 en paralelo; T006 después de T004 y T005; T007 después de T005.
- **US2 (T008–T011)** depende de T006 (y T002 para los textos).
- **US1 (T012–T015)** depende de T007; puede ir en paralelo con US2. T014 en paralelo con el backend.
- **US3 (T016–T019)** depende de T013.
- **US4 (T020)** depende de T014–T015.
- **Cierre (T021–T026)** al final.

### Parallel Example

```text
T008 | T009 | T010 (tests US2)   ‖   T012 (test US1) → T013   ‖   T014 → T015
→ T011 (enganches) ;  T016 | T017 → T018 → T019 ;  T020
```

## Implementation Strategy

1. **MVP = US2 + US1**: los avisos llegan a la bandeja y se ven en la campana. Validar el escenario 1.
2. **Incremento**: US3 (página, archivo, depuración) y US4 (sondeo de 60 s).
3. **Cierre**: seguridad → `/code-review` → navegador → documentación → commit cuando el usuario lo pida.

Agentes: backend con `backend-laravel`, frontend con `frontend-web`, suites con `qa-test-runner`.

---

## Línea base y resultados

(T001 se completa al empezar.)

### Backend (agente backend-laravel, 2026-11-26)

- **T001 línea base**: backend `--parallel --filter='Notification|ServiceRequest|Conciliation|Certificate|WeightDistribution|CollectionRoute|WasteEvaluation|Relationship|ManifestLoad|ReceptionSchedule'` → 1839 passed (323 s). Vitest `components` + `features/home` → 18 archivos, 230 passed.
- **T002 diferencias con el borrador de data-model §3** (tabla ya corregida):
  - Un código por variante en vez de uno por clase: `service_request.approved`/`.rejected` (antes `.decided`); `collection.scheduled|rescheduled|removed|cancelled|not_collected|reassigned` (CollectionSchedule tiene 6 eventos); `crew.assigned|unassigned|changed`; `unload_request.resources_changed|lines_added|lines_removed|cancelled`; `reception.scheduled|changed|cancelled`. Total 36 tipos de 23 clases.
  - `conciliation.agreed` no va por `OrganizationNotifier`: va al usuario que propuso (si está activo) y solo si no, a su organización por permiso. La bandeja replica eso (al proponente aunque tenga correo placeholder).
  - `waste_evaluation.*` y `waste.intermediary_technical_pending` no llevaban el id de la solicitud ni de la evaluación: se agregó un parámetro opcional al constructor para la ruta y la clave.
  - Los avisos de recepción no nombran la planta (en la cadena el correo la oculta, spec 012 D9).
  - Exclusiones FR-006 verificadas: `UserInvitation`, `InvitationRevoked` (reenvío de invitación de la carga masiva), `PasswordRecoveryCode`, `PasswordResetConfirmation`.
- **T003–T007**: migraciones aplicadas en desarrollo (`migrate`, `rollback --step=2`, `migrate`) y `NotificationEventSeeder` sembrado.
- **T008–T011, T012–T013, T016–T018**: tests `tests/Feature/Notifications/*` y `tests/Unit/Notifications/InboxMessageTest.php`: 121 en verde. Regresión final `--parallel --filter='Notification|Inbox|ServiceRequest|Conciliation|Certificate|WeightDistribution|CollectionRoute|WasteEvaluation|Relationship|ManifestLoad|ReceptionSchedule|AdditionalWaste'` → 1990 passed (331 s). Pint sin cambios pendientes. Cola reiniciada.
- **Clarification 16 (2026-11-26)**: el texto lleva el nombre del residuo (con su código) en `waste_evaluation.*`, `waste.intermediary_technical_pending`, `waste.rejected` y `collection.additional_waste`, y el del tratamiento en `waste_evaluation.assigned` y `waste.intermediary_technical_pending`. Regresión `--parallel --filter='Notification|Inbox'` → 293 passed; `NotificationEventSeeder` re-sembrado en desarrollo.

### T022: correcciones (agente backend-laravel, 2026-11-26)

Hallazgos de la revisión de seguridad, decididos por el usuario (Clarifications 19 y 20; FR-007, FR-015). TDD: cada test en rojo antes de su corrección.

- **H1 (Clarification 19)**: `InboxNotifier::deliver()`/`deliverToEmails()` aceptan `expectedOrganizationIds` (lista o closure; lista vacía = nadie) y descartan a los usuarios cuya organización actual no está en ella. Recepción y manifiesto de cargue: con `user_id`, `deliver([user_id])`; solo con dirección, `deliverToEmails()`; ambos restringidos a `UnloadRequest::participatingOrganizationIds()` (transportador, destinatario/Subgestor, planta receptora, Generadores) y `ManifestLoad::participatingOrganizationIds()` (las mismas partes que `scopeAccessibleBy()`: transportador, Generador, dueño de la sede de destino y Gestor de la cadena). Conciliación acordada: a la bandeja del proponente solo si sigue en `proposed_by_organization_id`; si no, a esa organización por permiso (el correo no cambia).
- **H2a**: `conciliation.agreed` guarda `conciliations.manage` (`ConciliationPolicy::MANAGE_PERMISSION`).
- **H2b**: `unload_request.*` y `collection.additional_waste` guardan `unload_requests.read` (`UnloadRequestPolicy::READ_PERMISSION`, nueva constante, la que exige `view`; LOGÍSTICA, ADMINISTRADOR y OPERACIONES lo tienen). `crew.*` siguen sin permiso. `data-model.md` §2, §3 y estados actualizados.
- **H3**: `safely()` corre la resolución, la carga del tipo y `toInbox()` en `DB::transaction()` (savepoint dentro de la transacción del llamador); el despacho después del commit va con `rescue()`.
- **H4 (Clarification 20)**: `notifications:prune-inbox` borra además las no leídas de más de 180 días y todas las de usuarios desactivados o borrados.
- **H5**: migración `2026_11_26_000003_harden_inbox_notifications_href_check` (CHECK sin `\` ni caracteres de control). `migrate`, `rollback --step=1`, `migrate` en desarrollo.
- **H6**: `User::grantedPermissionsQuery()` es la cadena común de `hasPermission()` e `InboxQuery`; dataset de 12 casos que compara ambos.
- **H7 (frontend)**: tras un 403 el sondeo se reanuda cuando cambia `useAuth().user`; sin 403 previo no reinicia nada.
- **Tests**: `tests/Feature/Notifications/InboxSecurityHardeningTest.php` (9 nuevos), `InboxSchemaTest` (+1), `PruneInboxNotificationsTest` (+2, uno ajustado: la no leída de 400 días ya se borra), `InboxQueryTest` (+12 del dataset), `InboxDeliveryDirectTest` (2 aserciones de permiso ajustadas). Filtrado de lo tocado → 58 passed. Regresión `--parallel --filter='Notification|Inbox|Conciliation|ReceptionSchedule|ManifestLoad|CollectionRoute|AdditionalWaste|User|Permission|Rbac'` → 1533 passed (247 s). Vitest `features/notifications` → 6 archivos, 55 passed (+2); `tsc --noEmit` limpio. Pint sin pendientes. Cola reiniciada.
- **Correo de la conciliación acordada (decisión del usuario, 2026-11-26)**: el correo sigue la misma regla que la bandeja: al proponente solo si sigue activo y en `proposed_by_organization_id`; si no, por `OrganizationNotifier` a esa organización con `conciliations.manage`. Test nuevo en `ConciliationNotificationsTest` (en rojo primero). Regresión `--parallel --filter='Conciliation|Inbox'` → 328 passed. Pint sin pendientes.

### T023: revisión de código (agente backend-laravel, 2026-11-26)

- **Clave de las correcciones de certificado (FR-003)**: `CertificateCorrectionRequested`/`CertificateCorrectionAnswered` llevan `deliveryEventId` (el `certificate_delivery_events` creado en `CertificateDeliveryService::apply()`), los listeners lo pasan a `CertificateNotification::detailsFor($certificate, $deliveryEventId)` y la clave usa `delivery_event_id` (antes `last_delivery_event_id` = el último evento al correr el listener: dos correcciones antes del worker compartían clave y la segunda se perdía por `ON CONFLICT`). Test nuevo en `CertificateNotificationsTest` (en rojo primero). Regresión `--parallel --filter='Certificate|Inbox|Notification'` → 569 passed. Pint sin pendientes. Cola reiniciada.

**T021 (2026-11-26, QA)**: `composer test` 5655 passed (35683 assertions); Vitest 3250/3252 (2 timeouts intermitentes ajenos, pasan aislados); tsc 0 errores; Pint aplicado a los 10 archivos de la 022 (319 tests de Notification|Inbox en verde después).

**T024 (2026-11-26, navegador, Chromium headless)**: pasan los 7 escenarios (aviso en la campana en 57 s sin recargar, "9+", panel, página con pestañas/filtros/paginación/archivo, visibilidad y permiso retirado con "ya no disponible", sondeo solo con la pestaña visible, depuración 30/180 días, textos sin notas ni personas, 390 px sin scroll). Corregido: el 422 del PATCH nombraba el campo en inglés (`attributes()` en `UpdateMyNotificationRequest`). Observación de la spec 021 que sigue: el aviso de corrección respondida se pierde si el Subgestor habilita antes de que la cola lo procese.
