# Research: Bandeja de notificaciones (spec 022)

## R1. Modelo: tablas propias, compatibles con el diseño canónico

- **Decision**:
  - `notification_events`: catálogo de **tipos de aviso** con la forma del diseño canónico de `esquema-bd` (`code` UNIQUE, `name`, `category` = módulo, `criticality`, `is_active`, más `default_title` y `default_body` con variables `{…}`, `permission_code` sugerido y `entity_type`). La spec 023 le agrega plantillas (`notification_templates.notification_event_id`) sin migrar nada.
  - `inbox_notifications`: una fila por **usuario y evento** (la bandeja). No se llama `notifications` para no chocar con el registro canónico de envíos (QUEUED/SENT…, plantilla obligatoria), que construye la spec 024, ni con la tabla del canal `database` de Laravel.
- **Rationale**: la bandeja necesita leído/archivado por usuario y revisión de permiso; el registro canónico es de entregas de correo. Separarlos deja que 023/024 crezcan sin reescribir datos.
- **Alternatives**: canal `database` de Laravel (tabla `notifications` con `data` JSON, `read_at`): sin archivo, sin permiso ni tenant en columnas, sin idempotencia, y choca de nombre con el canon; la tabla canónica `notifications` ampliada: obliga a `template_id` nulo y mezcla estados de entrega con lectura.

## R2. Dónde se generan: `InboxNotifier` explícito en los puntos de envío

- **Decision**: cada notificación de negocio implementa la interfaz `App\Notifications\Contracts\InboxNotification` con `toInbox(): InboxMessage` (código del tipo, parámetros sin datos personales, `entity_type`, `entity_uuid`, ruta web, clave de evento). Los puntos de envío llaman a `InboxNotifier::deliver(InboxNotification $n, iterable $users, ?string $permission)` además del correo:
  - **`OrganizationNotifier::notify()`** (la mayoría y los 5 eventos por permiso): a **todos** los usuarios activos con el permiso, incluidos los que tienen correo placeholder (el correo los excluye, la bandeja no); sin usuarios, no hay bandeja (no aplica el correo de respaldo de la organización, FR-007).
  - **Por rol** (`UnloadRequestResourcesChanged`, `AdditionalWasteAdded`) y **directos** (`CrewAssignmentChanged`, `ConciliationAgreed` al proponente, `GeneratorRelationshipCreated`): los mismos usuarios del `Notification::send` actual.
  - **Por dirección** (`ReceptionSchedule` de la spec 010, `ManifestLoadSigned` de la spec 013): usuarios activos cuya dirección coincide (sin distinguir mayúsculas) (Clarification 14).
  - **Excluidos** (FR-006): `UserInvitation`, `InvitationRevoked`, `PasswordRecoveryCode`, `PasswordResetConfirmation` y el correo de reenvío de invitación de la carga masiva.
- **Rationale**: el correo filtra destinatarios (placeholder, respaldo de organización) de forma distinta a la bandeja; un canal personalizado en `via()` heredaría esos filtros y dependería de cada `ShouldQueue`.
- **Alternatives**: canal `inbox` en `via()` (no llega a usuarios con correo placeholder, y el respaldo a la organización caería en un destinatario anónimo); listener de `NotificationSent` (solo si el correo salió bien: contradice FR-004).

## R3. Fan-out en cola e idempotencia

- **Decision**: `InboxNotifier::deliver()` resuelve los ids de usuario y despacha `WriteInboxNotifications` (cola `default`, `afterCommit`, 3 intentos) con el mensaje ya armado. El job inserta en lote con `INSERT … ON CONFLICT (event_key, user_id) DO NOTHING`. Todo dentro de `try/catch` con `report()`: un fallo no afecta la acción ni el correo (FR-004).
- **Clave de evento** (`event_key`, FR-003): la define cada tipo de forma **determinista** a partir del elemento y su versión, p. ej. `conciliation.awaiting_response:{conciliation_id}:proposal:{proposal_id}`, `certificate.available:{certificate_id}:v{version_number}`, `weight_distribution.pending:{distribution_id}`. Así, si el listener o el job se reintentan, no se duplica. El catálogo de claves por tipo va en `data-model.md` §3.
- **Cola**: el proyecto usa `QUEUE_CONNECTION=database`; el worker ya escucha `default`.

## R4. Visibilidad al leer (FR-008, FR-016)

- **Decision**: toda consulta de la bandeja filtra por `user_id = actor` **y** `tenant_organization_id = organización actual del actor` **y** (`permission_code IS NULL` **o** el permiso está entre los vigentes del actor, por subconsulta a `user_roles → role_permissions → permissions` como `User::queryPermission`). Una notificación ajena o invisible responde 404 idéntico.
- **Rationale**: decisión del usuario (Clarification 3). El permiso se guarda en la fila al crearla.

## R5. Texto y enlace

- **Texto**: `title` y `body` se renderizan al crear con el `default_title`/`default_body` del tipo y parámetros limitados (códigos, números, nombres de organizaciones). Se prohíben notas, motivos y nombres de personas (FR-002); un test por tipo lo verifica.
- **Enlace**: `href` relativo de la web (p. ej. `/admin/certificates/{uuid}`), validado al crear (debe empezar por `/` y no por `//`). Al abrir, la web marca leída y navega; si la pantalla de destino responde no encontrado, muestra su propio aviso ("ya no disponible", FR-012). No se expone nada del elemento en la bandeja.

## R6. API del usuario (no choca con CU-058)

- **Decision**: rutas bajo `/api/admin/me/notifications` (prefijo existente del API autenticado):
  - `GET me/notifications/summary` (contador de no leídas + 10 últimas no archivadas) — la que consulta la campana cada 60 s;
  - `GET me/notifications` (página con filtros);
  - `PATCH me/notifications/{uuid}` (`read`, `archived`);
  - `POST me/notifications/read-all`.
- **Limitador** `inbox` (60/min por usuario), dentro del límite general de 300/min (FR-017).
- **Caché**: sin caché del contador (la consulta usa un índice parcial por usuario y no leídas); se mide antes de agregar caché.

## R7. Depuración (FR-015)

- **Decision**: comando `notifications:prune-inbox`, programado diario en `routes/console.php` (como `bulk-imports:purge-files`), borra por lotes las filas con `GREATEST(read_at, archived_at) < now() - 30 días`. Desde la revisión de seguridad (Clarification 20) también borra las no leídas de más de 180 días y las de usuarios desactivados o borrados. Requiere el scheduler en producción (ya lo exigen los otros comandos diarios).

## R8. Frontend

- **Decision**: sin dependencias nuevas. Hook `useNotificationSummary` con `setTimeout` de 60 s solo con `document.visibilityState === 'visible'` y consulta inmediata en `visibilitychange` (patrón de `HomeScreen.tsx`); se detiene ante 401 o 403. Componentes `NotificationBell` (en `components/site-header.tsx`, junto a `ThemeToggle`), `NotificationsPanel` (popover con las 10 últimas, "Marcar todas como leídas", "Ver todas") y la pantalla `/admin/notifications` con filtros y paginación. Cliente en `packages/app/features/notifications/`.
- **Alternatives**: TanStack Query o SWR (no se justifican para un solo endpoint periódico); tiempo real (descartado por el usuario).

## R9. Seguridad y auditoría

- Las acciones del usuario sobre su bandeja no se auditan en `security_logs` (no cambian datos de negocio). Sí se registra `INBOX_DELIVERY_FAILED` (sin contenido) cuando el job falla definitivamente.
- Revisión de `especialista-seguridad` al cerrar: aislamiento por usuario/tenant, revisión de permiso, texto sin datos sensibles, enlaces.
