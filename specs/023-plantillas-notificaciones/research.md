# Research: Administración de la bandeja de notificaciones (spec 023)

## R1. Modelo: defaults del sistema + plantilla vigente + versiones

- **Decision**:
  - `notification_events` (spec 022) sigue siendo el catálogo del **sistema**: `default_title`/`default_body` son el texto por defecto (lo que actualiza el seeder) y se agregan `exposed_variables` (jsonb: `[{name, description, example}]`, forma canónica) y `recipient_mode` (`ORGANIZATION_PERMISSION` | `FIXED`, para saber si admite roles). `is_active` y `criticality` pasan a ser **administrados**.
  - `notification_templates` (nombre canónico): **una fila vigente por aviso y canal**, con `channel` CHECK `IN_APP` (el correo quedó fuera, Clarification 14), `title`, `body`, `version`, `updated_by`. UNIQUE (`notification_event_id`, `channel`).
  - `notification_template_recipients` (nombre canónico): roles elegidos para la bandeja (`notification_template_id`, `role_id`).
  - `notification_template_versions`: instantánea completa (`title`, `body`, `is_active`, `criticality`, `role_ids`, `reason` EDIT|RESTORE|MIGRATION, `restored_from_version`), solo inserción.
- **Rationale**: separa lo que cambia el despliegue (defaults, variables) de lo que cambia el administrador (texto vigente, activación, criticidad, roles), y usa los nombres del diseño canónico para que la spec 024 no los rehaga.
- **Alternatives**: columnas `custom_title` en `notification_events` (mezcla sistema y administración; sin historial limpio); JSON de configuración (sin integridad referencial con `roles`).

## R2. Migración sin cambio visible y seeder que no pisa

- **Decision**: la migración crea, por cada evento, su plantilla `IN_APP` con el texto por defecto actual (versión 1, `reason = MIGRATION`) y marca críticos los 6 de la Clarification 6 (`criticality = CRITICAL`): `certificate.available`, `certificate.pending_enablement`, `conciliation.awaiting_response`, `weight_distribution.pending`, `manifest_load.signed`, `reception.scheduled` (de recepción solo la cita programada) y `relationship.created` (revisión de seguridad M1); 7 en total, decisiones del usuario 2026-11-26. `NotificationEventSeeder` deja de escribir `is_active` y `criticality` en eventos existentes (solo al crearlos) y nunca toca `notification_templates`; si aparece un evento nuevo, crea su plantilla con el default.
- **Rationale**: FR-009 (sin cambio visible; actualizaciones que no pisan lo editado).

## R3. Render con respaldo

- **Decision**: `InboxNotifier` arma el texto con la plantilla vigente; si la plantilla usa una variable que el evento ya no expone, si falta un parámetro o si el resultado queda vacío o excede el largo, usa `default_title`/`default_body` y registra `NOTIFICATION_TEMPLATE_RENDER_FAILED` (código del evento, sin contenido). Validación de variables al guardar: solo `{nombre}` de `exposed_variables`; llaves sueltas o desconocidas → 422 `UNKNOWN_VARIABLE` con la lista.
- **Rationale**: FR-006, FR-008; el render ya ocurre dentro del `safely()` de la spec 022, así que nunca afecta la acción ni el correo.

## R4. Activación y criticidad

- **Decision**: `is_active = false` → `InboxNotifier` no crea filas (ya lo hace la 022); el correo no consulta este campo (Clarification 15). Desactivar un `CRITICAL` → 422 `CRITICAL_CANNOT_BE_DISABLED`; el CHECK `NOT (criticality = 'CRITICAL' AND is_active = false)` lo garantiza en la base.

## R5. Roles para la bandeja

- **Decision**: solo en eventos con `recipient_mode = ORGANIZATION_PERMISSION`. `InboxNotifier::deliverToOrganization()` filtra los usuarios con el permiso a los que tienen alguno de los roles elegidos (activo, no vencido, en esa organización); si el filtro deja vacío, usa todos los del permiso (Clarification 13). Los roles elegibles son los roles de sistema (`roles` de la plataforma). Eventos `FIXED` (usuario concreto, por dirección, por rol propio de la planta) → 422 `RECIPIENTS_FIXED` al intentar elegir roles. `relationship.created` es `ORGANIZATION_PERMISSION`: sus controladores entregan la bandeja con `deliverToOrganization()` (decisión del usuario 2026-11-26); `conciliation.agreed` sigue `FIXED`.

## R6. Concurrencia, historial y restaurar

- **Decision**: `notification_templates.version` entero; `PUT` exige `expected_version` → 409 `TEMPLATE_CHANGED`. Cada cambio inserta una fila en `notification_template_versions`. Restaurar copia **solo el título y el cuerpo** de una versión anterior (Clarification 21, decisión del usuario 2026-11-26); la activación, la criticidad y los roles actuales se mantienen. Crea una versión nueva (`reason = RESTORE`, `restored_from_version`) con la configuración resultante. El texto se revalida contra las variables que el aviso ofrece hoy (422 `UNKNOWN_VARIABLE`).

## R7. Vista previa y prueba

- **Decision**: `POST …/preview` renderiza título y cuerpo (enviados, aún sin guardar) con los `example` de `exposed_variables`. `POST …/test` crea en la bandeja del actor una fila `inbox_notifications` con `is_test = true` (columna nueva, DEFAULT false), `href` nulo, `permission_code` nulo, `event_key = test:{event}:{uuid}`; limitador 10/min. La bandeja la muestra con la etiqueta "Prueba"; se depura como cualquier leída.

## R8. Acceso

- **Decision**: permisos `notifications.templates.read` (1) y `notifications.templates.manage` (2), asignados solo a ADMINISTRADOR; la policy además exige `User::isPlatformStaff()` (los ADMINISTRADOR de organizaciones cliente tienen el permiso por rol pero no pasan). Para todo otro actor, 404 idéntico. Menú en el grupo "Administración" con `notifications.templates.read` y `staffOnly`.

## R9. Auditoría

- `SecurityEventLogger`: `NOTIFICATION_TEMPLATE_UPDATED` (campos cambiados, versión), `NOTIFICATION_TEMPLATE_RESTORED`, `NOTIFICATION_TEMPLATE_TEST_SENT`, `NOTIFICATION_TEMPLATE_RENDER_FAILED`; sin el texto completo en la metadata.
