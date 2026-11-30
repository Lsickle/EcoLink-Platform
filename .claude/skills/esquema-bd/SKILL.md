---
name: esquema-bd
description: Esquema completo de la base de datos de EcoLink en formato DDL compacto, con mapeo de claves foráneas. Úsalo antes de crear o modificar modelos, migraciones, repositorios o cualquier código que dependa de la estructura de tablas, para evitar inconsistencias de nombres, tipos o relaciones. No asumas la estructura de una tabla de memoria — consulta este skill primero.
---

# Esquema de Base de Datos — EcoLink

## ⚠️ Estado: BORRADOR (pendiente de validación por `arquitecto-datos`)

Este esquema se generó **directamente** a partir de `diccionario.csv` y `relaciones.csv`, sin pasar todavía por la auditoría de coherencia del subagente `arquitecto-datos` (que valida cruces contra reglas de negocio RN-XXX y casos de uso CU-XXX). Trátalo como la mejor referencia estructural disponible hoy, **no como fuente definitiva**. Cuando `arquitecto-datos` corra su auditoría completa, este archivo debe regenerarse/corregirse con sus hallazgos confirmados, y este aviso debe eliminarse.

## 🚩 Gaps ya detectados solo con el cruce estructural (antes de tocar reglas de negocio)

Estos son hallazgos automáticos, de pura consistencia entre `diccionario.csv` y `relaciones.csv` — todavía no se validaron contra RN-XXX/CU-XXX, pero ya son evidencia de que el modelo necesita la auditoría completa antes de generar migraciones reales:

1. **Tabla referenciada inexistente**: 7 campos declaran `Tabla Referencia = persons`, pero esa tabla no existe en el diccionario — la tabla real se llama `people`. Afecta a: `audit_logs.person_id`, `document_logs.person_id`, `manifest_loads.generator_signer_person_id`, `manifest_loads.driver_signer_person_id`, `manifest_unloads.receiver_person_id`, `manifest_unloads.driver_signer_person_id`, `security_logs.person_id`. **Esto es un bug real de datos, no una ambigüedad de negocio — se puede corregir sin esperar validación humana**, pero igual queda documentado aquí para que `arquitecto-datos` lo confirme y lo cierre formalmente.

2. **106 de 208 relaciones FK sin regla ON DELETE / ON UPDATE definida**: el diccionario marca 208 campos como llave foránea (con tabla y campo de referencia), pero `relaciones.csv` solo documenta la regla de borrado/actualización para 102 de ellas. Los 106 casos restantes están marcados en este DDL como `ON DELETE ??SIN DEFINIR?? ON UPDATE ??SIN DEFINIR??`. **No se debe generar una migración real con estas reglas sin definir** — muchas involucran tablas de auditoría y logs (`audit_logs`, `security_logs`, `workflow_logs`, `document_logs`, `integration_logs`) donde probablemente aplique RESTRICT o SET NULL por la regla RN-158 (los registros de auditoría no pueden eliminarse físicamente), pero eso es una decisión de negocio, no una que deba tomar este esquema por su cuenta.

3. ~~**RN-041** (ambigüedad de cardinalidad residuo↔corriente)~~ — **RESUELTO 2026-07-05** (decisión D-R01 + arquitecto-datos, módulo Residuos y Corrientes, `docs\_migracion\residuos-corrientes\`). Ver punto **14** más abajo para el modelado técnico completo.

4. ~~**RN-063** (compatibilidad residuo↔tratamiento, "¿se valida por corriente?")~~ — **RESUELTO 2026-07-05** (decisión D-R02 + arquitecto-datos, mismo módulo). Ver punto **14** más abajo.

## 🔧 Cambios de esquema pendientes derivados de reglas nuevas (RN-181 a RN-190) — por validar `arquitecto-datos`

Estas reglas se agregaron el 2026-07-03 (ver `REGLAS DE NEGOCIO – ECOLINK.md`) **después** de generar el DDL de abajo, por lo que el esquema del cuerpo de este documento **todavía no las refleja** — el DDL sigue siendo una derivación fiel de `diccionario.csv`/`relaciones.csv` tal como están hoy. Lo siguiente son los cambios de esquema que estas reglas implican, propuestos como punto de partida, **pendientes de que `arquitecto-datos` los valide y de que se apliquen primero en `diccionario.csv` (fuente de verdad) antes de regenerar el DDL**. No están incluidos abajo para no romper la fidelidad DDL↔CSV verificada.

1. **Operación offline (RN-184, RN-185, RN-186, RN-187)** — columnas nuevas en las tablas que capturan registros en campo (candidatas: `manifest_loads`, `manifest_unloads`, `manifest_load_items`, `manifest_unload_items`, y `files` para evidencia fotográfica; el conjunto exacto lo confirma `arquitecto-datos`):
   - `sync_status VARCHAR(30) NOT NULL DEFAULT 'SYNCED'` — RN-184 (valores tipo `PENDING_SYNC` / `SYNCED`; registros creados en servidor nacen `SYNCED`, los capturados offline nacen `PENDING_SYNC`).
   - `device_captured_at TIMESTAMPTZ NULL` — RN-186 (marca de tiempo del dispositivo, informativa; el `created_at`/hora de recepción del servidor sigue siendo la autoritativa).
   - `offline_integrity_hash VARCHAR(128) NULL` — RN-185 (hash/firma del payload al momento de captura offline, para detectar manipulación antes de sincronizar).
   - `synced_at TIMESTAMPTZ NULL` (opcional) — momento de confirmación del servidor; una vez sincronizado, el registro es inmutable (RN-187, refuerza RN-158).
   - **Alternativa a evaluar por `arquitecto-datos`**: en vez de columnas por tabla, una tabla genérica de cola/seguimiento de sincronización (`offline_sync_queue` o similar). Decisión de modelado, no la toma este skill.
   - "Quién capturó" ya está cubierto por las FKs de firmante/uploader existentes (`generator_signer_person_id`, `driver_signer_person_id`, `receiver_person_id`, `uploaded_by_user_id`).

2. **RN-188 (visibilidad matriz→hija)** — **no requiere columna nueva**: `organizations.parent_organization_id` ya existe en el diccionario. Lo que falta es la **lógica de control de acceso** (scope de solo lectura, un solo nivel), no el esquema.

3. **RN-181 (autenticación)** — Sanctum agrega la tabla `personal_access_tokens`, y Laravel las tablas `sessions` / `password_reset_tokens`, vía migraciones del framework. **No están en `diccionario.csv`** (no son tablas de negocio) — `arquitecto-datos` debe tenerlas presentes para no marcarlas como "faltantes" cuando aparezcan en el código.

4. **RN-183 (cifrado/minimización en dispositivo)** — es almacenamiento **del lado del dispositivo móvil** (SQLite cifrado en el teléfono), no afecta el esquema del PostgreSQL del servidor. Se anota aquí solo para dejar claro que NO implica cambios en este DDL.

5. **RN-189 (cargo obligatorio para todos los contactos)** — `people.position_id` hoy es `BIGINT NULL`; debe pasar a **NOT NULL** para los registros que representan contactos (el cargo se toma de `positions`). `arquitecto-datos` debe confirmar si aplica a toda la tabla `people` o solo a los registros en rol de contacto (la tabla `people` mezcla personas del sistema y contactos — ver hallazgo H9 del inventario). También revisar los formularios de CU-003, que marcan Cargo como opcional.

5-bis. **Contacto↔Organización = N:N — falta la tabla pivote `organization_contacts`** (decisión **D3 (2026-07-03)** reafirmada como **D-P02 revisada (2026-07-04)**; confirmada por la pantalla Figma `Detalle Contacto` `506:3762` y por RN-018 / RN-CON-029 / RN-CON-030 / CU-003.5, que ya la citan). **Bug de modelo:** hoy la relación se implementa como FK única `people.organization_id → organizations` (N:1 en `relaciones.csv` línea 32 y en el DDL de `people`), lo cual **contradice el N:N normado y diseñado**. `arquitecto-datos` debe:
   - (a) **Crear la pivote `organization_contacts`** (N:N, patrón idéntico a `organization_business_roles`). Columnas conocidas por la UI y RN-018: `id`, `uuid`, `tenant_organization_id`, `contact_id/people_id → people.id`, `organization_id → organizations.id`, `branch_id → branches.id NULL` (RN-018: "y a múltiples sucursales de cada organización" — el vínculo puede bajar a sucursal), `position_id → positions.id` (cargo por vínculo, RN-189), `relationship_type` (catálogo: Empleado/Consultor/Externo — visto en UI), `is_primary BOOLEAN` (organización/vínculo principal), `start_date`, `is_active`, auditoría estándar. **UNIQUE** sugerido `(contact_id, organization_id, branch_id)`.
   - (b) Decidir el destino de **`people.organization_id`**: eliminarlo, o conservarlo como *organización principal derivada* (= el vínculo con `is_primary = true`). No debe seguir siendo la relación de pertenencia.
   - (c) Actualizar `diccionario.csv` (añadir tabla `organization_contacts`) y `relaciones.csv` (línea 32 deja de ser la pertenencia; añadir las FK de la pivote como `Muchos a Muchos (Pivot) / N:M`) **en la re-exportación limpia** de `tablasMER.xlsx` (ver P-T06: esos CSV tienen corrupción de columnas y no deben editarse a mano). Mientras tanto, esta entrada es la especificación de record del N:N.
   - Nota: `CU-003.5` y `RN-CON-030` **ya especifican N:N** — el trabajo pendiente es solo de modelo de datos, no de reglas/CU.

6. **RN-190 (catálogos: default de sistema + activación por organización)** — patrón transversal con implicaciones de modelo en `positions` y, potencialmente, en todos los catálogos parametrizables:
   - `positions` **no tiene** `is_system` (a diferencia de `treatments`, `waste_streams`, `roles`, `permissions`, `business_roles`, `*_statuses`, que sí lo tienen). Agregar `is_system BOOLEAN NOT NULL DEFAULT false` para distinguir valores por defecto del sistema (`is_system=true`, `tenant_organization_id`/`organization_id` NULL) de valores propios de una organización (`is_system=false`, org seteada).
   - **Un `is_system` + `is_active` global NO basta**: la regla exige que cada organización pueda activar/desactivar cada valor del sistema **de forma independiente**. Eso requiere estado de activación **por organización**, no un booleano global en la fila del catálogo. Diseño candidato: una tabla puente `organization_position_settings` (`organization_id`, `position_id`, `is_active`) — por eficiencia, almacenar solo las excepciones (desactivaciones), asumiendo "activo por defecto para todas". El catálogo efectivo de una organización = (valores del sistema no desactivados para ella) ∪ (sus valores propios).
   - **Nota**: para `business_roles` este patrón ya existe parcialmente vía la tabla puente `organization_business_roles`. `arquitecto-datos` debe decidir si se generaliza un mecanismo único (una tabla de settings polimórfica por catálogo) o se replica por catálogo, y **auditar qué catálogos parametrizables deben cumplir RN-190 y cuáles ya lo hacen** (hoy es inconsistente).
   - **RBAC**: el permiso de activar/desactivar valores de catálogo por organización pertenece al **administrador del sistema**, no al administrador de la organización (RN-190) — impacta el diseño de `roles`/`permissions`.

7. **Conductor como extensión 1:1 de `people`** (decisión de modelado 2026-07-03, al catalogar CU-052; no proviene de un RN — el RN-091 "todo conductor deberá estar registrado" ya existe, esto es su implementación):
   - La tabla `transport_personnel` está **referenciada** (`manifest_loads.transport_personnel_id`, `manifest_unloads.transport_personnel_id`, `transport_schedules.transport_personnel_id`) pero **no está definida** en el diccionario — otro hueco (como `locations`).
   - Decisión: modelar al conductor como **extensión 1:1 de `people`** (mismo patrón que `users.person_id → people`), no como entidad separada con identidad duplicada. La tabla de conductor (que define/unifica `transport_personnel`) debe tener **FK `person_id → people.id` con constraint UNIQUE (1:1)** y contener solo los atributos propios del rol: número/categoría/vencimiento de licencia, permisos de mercancías peligrosas, organización transportadora asociada (RN-090).
   - **Spec 014 (migración `2026_11_13_000002`, aclaraciones 29–30)**: la tabla real `transport_personnel` (ya implementada: `organization_id` NOT NULL = transportador dueño de la ficha, `person_id` UNIQUE, licencia, `has_hazmat_permit`, `is_active`, soft-delete) gana `user_id BIGINT NULL UNIQUE FK users.id ON DELETE SET NULL`: la cuenta de EcoLink del conductor o auxiliar. Solo la escriben los servicios (fuera de `$fillable`). Reglas de aplicación: la cuenta es de la **misma persona** que la ficha (`users.person_id = transport_personnel.person_id`; si no, 422 `PERSON_MISMATCH`), de la misma organización y con el rol de sistema `CONDUCTOR_AUXILIAR`. La migración `2026_11_13_000006` desliga vínculos de otra persona.
   - `arquitecto-datos` debe: (a) definir esta tabla, (b) decidir su nombre final (`drivers` o mantener `transport_personnel`), (c) reapuntar los FK `transport_personnel_id` a ella, y (d) corregir de paso el typo `driver_signer_person_id -> persons.id` → `people.id` (ver gap #1 de la sección de arriba).
   - Beneficio: cero duplicación de datos personales; una persona que es contacto y conductor = un único registro en `people`.

8. **Hallazgos adicionales al redactar las specs CU-051/CU-052** (Vehículos y Conductores, 2026-07-03) — por validar `arquitecto-datos`:
   - **Campos de licencia de conductor** (`license_number`, `license_category`, `license_expiration_date`, permisos) **no existen en ninguna tabla** — van en la tabla `drivers`/`transport_personnel` (extensión 1:1 de `people`, ver punto 7).
   - **Documentos de vehículo**: `vehicles` solo tiene `soat_expiration_date` y `technical_inspection_expiration`. Para documentos arbitrarios (licencia de tránsito, pólizas) con tipo+número+emisor+vigencia se necesita una tabla `vehicle_documents` nueva, o usar el repositorio genérico `files` con metadatos.
   - **Permisos especiales de conductor** (mercancías peligrosas, CU-052.7): no hay tabla; candidata `driver_permits`.
   - **Tabla de notificaciones ausente**: no hay tabla `notifications` en el DDL, pese a que el Módulo 14 y RN-149/177/178 exigen persistir alertas de vencimiento documental (CU-051.6, CU-052.6). Debe definirse.
   - **Cardinalidad conductor↔organización transportadora abierta** (CU-052.8): las specs asumieron N:N (tabla puente `driver_organizations`) por coherencia con RN-094/095 y el patrón multiempresa, pero podría ser 1:N (`carrier_organization_id` en la tabla de conductor). **Decisión pendiente de `arquitecto-datos`.**

9. **Hallazgos al redactar las specs CU-053/CU-054** (Integraciones, 2026-07-03) — el DDL solo tiene las tablas de **bitácora** (`integration_logs`, `integration_requests`, `integration_responses`, `integration_payloads`), que dan pleno respaldo a CU-054 (consulta). Faltan las tablas de **configuración** de integración (todo CU-053):
   - `integrations` (definición: sistema, endpoint, tipo, método, formato) — no existe.
   - `integration_credentials` (credenciales cifradas, CU-053.2) — no existe; coordinar con `especialista-seguridad` (cifrado en reposo, RTX-007).
   - `integration_field_mappings` (mapeo origen→destino, CU-053.6) — no existe.
   - `integration_dedup_rules` (config anti-duplicados, CU-053.7) — no existe. La *detección* sí tiene respaldo (`integration_payloads.payload_hash` UNIQUE), pero no la *configuración de la regla*.
   - Enlace padre-hijo entre reintentos (CU-054.7): existe `integration_responses.retry_number` / `integration_logs.attempt_number`, pero no un `parent_integration_log_id` para vincular el reintento con la transacción original. Pendiente si se requiere el vínculo explícito.

10. ~~**Hallazgo al redactar las specs CU-055 a CU-058**~~ **RESUELTO — Módulo Notificaciones, paso 2 (arquitecto-datos)** (2026-07-11, `docs\_migracion\notificaciones\02-arquitecto-datos.md`, CU-055 a CU-058, namespace `RN-NOT-001..172`). Diseño completo de 7 tablas nuevas (estructura validada contra las 28 specs reales, pendiente de aplicarse en `diccionario.csv`/`relaciones.csv` antes de regenerar el DDL de abajo):
    - **`notification_templates`**: `id, uuid, tenant_organization_id NULL FK organizations ON DELETE RESTRICT, is_system, code UNIQUE(tenant_organization_id, code), name, description, subject, body, is_active DEFAULT false, notification_event_id NULL FK notification_events ON DELETE RESTRICT, additional_recipients JSONB, variable_defaults JSONB, metadata JSONB, deleted_at, auditoría`.
    - **`notification_template_channels`**: `id, notification_template_id FK ON DELETE CASCADE, channel VARCHAR (EMAIL habilitado en MVP; SMS/WHATSAPP/PUSH/IN_APP post-MVP), subject_override, body_override, priority, is_enabled`. `UNIQUE(notification_template_id, channel)`.
    - **`notification_template_recipients`**: `id, notification_template_id FK ON DELETE CASCADE, role_id FK roles.id ON DELETE RESTRICT`. `UNIQUE(notification_template_id, role_id)`.
    - **`notification_events`**: `id, uuid, tenant_organization_id NULL FK organizations ON DELETE RESTRICT, is_system, code UNIQUE, name, description, category, criticality DEFAULT NORMAL, exposed_variables JSONB, conditions JSONB, is_active`. Correlaciona por convención (no FK) con `workflow_logs.event_code` para eventos de cambio de estado. **Implementada en la spec 022** (2026-11-26, migración `2026_11_26_000001`; diseño reemplazado): toma `uuid`, `code` UNIQUE, `name`, `category`, `criticality` e `is_active` y agrega `permission_code`, `entity_type`, `default_title` y `default_body`; **no** lleva `tenant_organization_id`, `is_system`, `description`, `exposed_variables` ni `conditions` (catálogo de sistema escrito solo por seeder). Ver punto 28 y su bloque `CREATE TABLE`.
    - **`notifications`**: `id, uuid, tenant_organization_id FK organizations ON DELETE RESTRICT, notification_template_id FK ON DELETE RESTRICT, notification_event_id NULL FK ON DELETE SET NULL, channel, recipient_user_id NULL FK users ON DELETE SET NULL, recipient_email, rendered_subject, rendered_body, status DEFAULT QUEUED, is_test DEFAULT false, sent_at, failed_reason, parent_notification_id NULL FK notifications.id (self-ref) ON DELETE RESTRICT (reenvíos, CU-058.7), triggered_by_user_id NULL FK users ON DELETE SET NULL`. Sin `deleted_at` (RN-NOT-130 inmutabilidad vs. RN-NOT-156 retención — mismo hueco abierto que RTX-003, no resuelto).
    - **`notification_deliveries`**: `id, notification_id FK ON DELETE CASCADE, event_type (QUEUED/ACCEPTED/SENT/OPENED/BOUNCED/FAILED), occurred_at, external_message_id, error_message, raw_provider_payload JSONB`. Fuente de verdad de la línea de tiempo; `notifications.status` es cache del último evento.
    - **`notification_preferences`**: `id, user_id FK users ON DELETE CASCADE, scope_type CHECK(CHANNEL/EVENT), channel NULL, notification_event_id NULL FK ON DELETE CASCADE, is_enabled`. `UNIQUE(user_id, scope_type, channel, notification_event_id)`.
    - **Estado tras la spec 022** (2026-11-26): de este diseño solo existe `notification_events`. `notification_templates` y `notification_template_recipients` se construyeron en la spec 023 con forma reducida, solo canal bandeja (punto 29); `notification_template_channels` no se construye (el correo se queda en código); `notifications` y `notification_deliveries` se construyeron en la spec 024 como historial de correos (punto 30); `notification_preferences` sigue sin construir (preferencias fuera por decisión del usuario). La bandeja de la 022 **no** usa `notifications`: tiene su propia tabla `inbox_notifications` (punto 28).
    - **`notification_event_automations` DESCARTADA (D-NOT-01)**: en vez de tabla separada, `workflow_automatic_actions` se generalizó (ver item 17 arriba) para anclarse también a `notification_event_id` — es el único mecanismo "cuando ocurre X, haz Y" del sistema.
    - **Preguntas abiertas, no resueltas**: ¿plantillas/eventos globales o por organización? (aplicado patrón D-R05 por precedente, sin evidencia directa en las specs); mapeo "tipo de notificación" (CU-057.3) ↔ `notification_events` (inferencia sin confirmación literal); redundancia CU-055.5/.6 (canal/destinatarios en plantilla) vs. CU-021.9 (otra vez en la transición) — para el Paso 3; retención de `notifications`/`notification_deliveries` (RN-NOT-156).
    - **Colisión de namespace resuelta (D-NOT-02)**: `CU-014.10` (Solicitudes, ya migrado) reutilizaba `RN-NOT-001..007` con contenido distinto (idempotencia, opt-out, reintentos, escalamiento) — namespace local de `CU-014.10` retirado a favor del canon `RN-NOT-001..172`; esas 4 capacidades quedan como backlog post-MVP real, no descartadas.

11. **Hallazgos al redactar specs de Programación (CU-059/060) y Manifiestos (CU-031/032)** (2026-07-03):
   - **`manifest_loads` (y `manifest_unloads`) sin campo de estado propio** (solo `is_active`/`deleted_at`), pese a que RN-111/RN-118 exigen estado operativo e historial. **Resuelto 2026-07-10 (D-MAN-01)**: el usuario eligió el catálogo del Workflow de Manifiestos (8 estados: Draft/Generated/PartiallySigned/Signed/InTransit/Received/Closed/Cancelled) sobre el Catálogo de Estados general (9 estados) que competía con él. Tabla `manifest_statuses` creada + columna `manifest_status_id` añadida a `manifest_loads`/`manifest_unloads` (punto 18/19 abajo); seed de los 8 valores aún pendiente de cargar.
   - **Nomenclatura FK inconsistente**: `manifest_load_items.approved_treatment_id` apunta a `approved_waste_treatments`, pero la tabla real es `waste_treatment_approvals`. **Corregido 2026-07-10** en el DDL (punto 18/19 abajo), junto con `persons`→`people` en `manifest_loads.generator_signer_person_id`/`driver_signer_person_id` y `manifest_unloads.receiver_person_id`/`driver_signer_person_id` (mismo tipo de desincronización DDL↔diccionario).
   - **Sin soporte de rutas/mapas** (CU-060, post-MVP): solo `branches.latitude/longitude`. No hay tablas de rutas, paradas/waypoints, tramos ni polilíneas; `transport_schedules` tiene `planned_distance_km`/`planned_duration_minutes` pero no secuencia de paradas. Depende de integración de mapas diferida.
     - **SUPERADO**: la spec 012 creó recorridos y paradas (punto **22**) y la spec 012b agregó tramos calculados con geometría (polilínea en columnas) y la ubicación real de las sedes (punto **23**). `transport_schedules.planned_distance_km`/`planned_duration_minutes` siguen sin usarse en recorridos: el km de una recolección es el del tramo de su parada.
   - **Catálogo de zonas/rutas inexistente** (CU-059.3): los grupos por zona son constructo de sesión hasta confirmarse como `transport_schedules`.
   - **Horario operativo de sucursal**: `branches` no tiene campo de ventana horaria permitida (CU-059.5).

12. **Hallazgos al redactar specs de Transporte (CU-035/036)** (2026-07-03) — el módulo de transporte casi no tiene respaldo de *ejecución* en el DDL:
   - **No existe entidad de ejecución de transporte** (headline): `transport_schedules` es **solo planificación** (`planned_departure_at`, `planned_arrival_at`, `planned_distance_km`), sin campos de salida/llegada reales ni tracking. Candidata: tabla `transport_executions`. Afecta todo CU-035 y el detalle de CU-036/CU-037.
   - Sin campos de **ubicación/GPS de ejecución** (depende de `locations` inexistente y de mapas diferidos), sin **kilometraje/odómetro** (`start_odometer_km` / `vehicles.current_odometer_km`).
   - **No existe tabla de novedades de transporte** (`transport_incidents`/`transport_events`) ni catálogo `transport_incident_types`; CU-036 se apoya provisionalmente en `workflow_logs`.
   - Estados de excepción por novedad (detenido/desvío/cancelado) no catalogados en `transport_statuses`.

13. **Hallazgo al redactar specs de Workflow (CU-020/021)** (2026-07-03) — el esquema respalda la *ejecución* de transiciones (vía `workflow_logs` + catálogos `*_statuses`), pero **falta toda la capa de *definición* de workflow** (CU-021 Configurar Workflow): no existen `workflows`, `workflow_transitions`, `workflow_transition_roles`, `workflow_transition_rules`, `workflow_automatic_actions`, `workflow_versions`, `workflow_entity_bindings`, `workflow_service_bindings`. Hoy los estados/transiciones están "hardcodeados" vía los catálogos `*_statuses` y sus flags (`is_initial`/`is_final`/`sort_order`), sin un motor de workflow parametrizable como exige RN-170 ("reglas de workflow parametrizables por administradores"). `arquitecto-datos` debe decidir si se construye el motor de workflow configurable o se mantiene el enfoque de catálogos de estado fijos. También falta la tabla puente `organization_status_settings` para la activación de estados del sistema por organización (RN-190).

14. **Módulo Residuos y Corrientes — resuelve RN-041/RN-063** (2026-07-05, decisiones D-R01..D-R02 + auditoría `arquitecto-datos` + validación del usuario — `docs\_migracion\residuos-corrientes\`). Cambios validados, pendientes solo de aplicarse primero en `diccionario.csv`/`relaciones.csv` (fuente de verdad) antes de regenerar el DDL de abajo:
    - **`waste_streams`** (existente): agregar `tipo ENUM('Y','A') NOT NULL` (discriminador confirmado empíricamente contra el catálogo fuente — mutuamente excluyente por código). Evaluar consolidar `code`/`basel_code`/`respel_code` en un único `code` (D-R01 confirma una sola fuente `CODIGO_CORRIENTE`). **Mover** `un_code`/`un_name`/`hazard_class`/`packing_group` a la nueva tabla `un_codes` (hoy asumen 1:1 corriente↔UN, lo cual D-R01 refuta empíricamente — son catálogos independientes).
    - **`un_codes`** (**nueva**): `id, uuid, code, description, hazard_class, packing_group, is_system, is_active, metadata, auditoría estándar`.
    - **`waste_categories`** (**nueva**, 4º eje de clasificación, independiente de Y/A/UN, RN-190): `id, uuid, code, name, description, is_system, is_active, auditoría` — sin `tenant_organization_id` (catálogo global, solo `ADMINISTRADOR` agrega valores). Seed real verificado (8 valores): `INDUSTRIAL`, `HOSPITALARIO_Y_SIMILARES`, `APROVECHABLE`, `ORGANICO`, `POSCONSUMO`, `RCD`, `ESPECIAL`, `ORDINARIO`.
    - **`organization_waste_categories`** (**nueva**, pivote de activación — patrón confirmado por el usuario, **distinto** al de `positions`): `id, organization_id FK, waste_category_id FK, is_active, activated_by, activated_at, auditoría`. Permite que varias organizaciones activen/compartan el mismo valor global simultáneamente (a diferencia de `positions.organization_id` nullable simple).
    - **`wastes.waste_category_id`** (**nueva columna**, FK a `waste_categories`, cardinalidad N:1 — pendiente de que `arquitecto-datos` confirme formalmente en el paso 3, evidencia hoy apunta a mutuamente excluyente).
    - **`waste_stream_assignments`** (existente): se **reinterpreta** (no se renombra) como el pivote residuo↔corriente-Y/A ya correcto estructuralmente — corregir solo su descripción ("solo RESPEL" → "corrientes Y/A, todas RESPEL por definición del catálogo").
    - **`waste_un_codes`** (**nueva**, pivote residuo↔UN): espejo estructural de `waste_stream_assignments` — `id, waste_id FK, un_code_id FK, is_primary, classified_source/by/at, valid_from/until, auditoría`.
    - **`wastes.waste_stream_id`** (FK singular existente): **descartada** como mecanismo principal de pertenencia; pendiente decidir si se elimina o se conserva como cache/atajo denormalizado de la "corriente principal Y/A" (paralelo a `people.organization_id`/D-P02 del piloto) — `arquitecto-datos` debe cerrarlo en el paso 3.
    - Regla **"todo residuo debe tener al menos una corriente Y/A o un código UN"**: no expresable como constraint de columna — documentar como regla de aplicación (`EXISTS` en `waste_stream_assignments` OR `EXISTS` en `waste_un_codes`), no de esquema.
      - **CORREGIDA 2026-11-05 (decisión del usuario, RN-041/D-R01 + RN-044)**: las corrientes Y/A son todas RESPEL, así que un residuo no peligroso no tenía ninguna aplicable y no se podía declarar. Regla vigente (aplicación, no esquema; en `WasteController::submit()`, carga masiva y `PreapprovedWasteController::store()`):
        - **R1**: si el residuo tiene al menos una característica de peligrosidad (`waste_hazard_characteristics`) → exige al menos una corriente Y/A (`waste_stream_assignments`) o un código UN (`waste_un_codes`).
        - **R2 (RN-044)**: si el residuo tiene al menos una corriente Y/A → exige al menos una característica de peligrosidad.
        - Sin características y sin corrientes Y/A: corrientes, códigos UN y características son opcionales (un código UN solo, sin características, también vale). La exigencia de ficha de seguridad para peligrosos no cambia.
    - **`branch_treatment_allowed_waste_streams`** (**nueva**, resuelve RN-063/D-R02): `id, branch_treatment_id FK, waste_stream_id FK, auditoría` — corrientes Y/A permitidas para ese tratamiento en esa sede/gestor, según su licencia ambiental.
    - **`branch_treatment_allowed_un_codes`** (**nueva**, mismo patrón): `id, branch_treatment_id FK, un_code_id FK, auditoría`.
    - **Confirmado por el usuario**: las corrientes permitidas de un tratamiento cubren **solo los 3 ejes de corriente (Y/A/UN)**, NO el eje "Categoría de Residuo" — no hace falta `branch_treatment_allowed_waste_categories`.
    - **`waste_treatment_approvals.waste_id`**: la FK tiene hoy `ON DELETE CASCADE`, en conflicto con RN-048/RN-049 (confirmado por `arquitecto-datos`) — **corregir a `ON DELETE RESTRICT`** (confirmado por el usuario; consistente con la otra FK de la misma tabla, `branch_treatment_id`, que ya es `RESTRICT`).
    - **Características de Peligrosidad — RESUELTO 2026-07-05, revisión de D-R04 (issue L-34)**: la lectura inicial (subsistema completo `hazard_features`/`hazard_features_requests`/`hazard_versions` con workflow de aprobación, `risk_score`, evidencias SDS) fue **corregida por el usuario** — las specs `CU-010.7`/`CU-011.7` sobre-diseñaron un caso de uso simple. Modelo real, ya aplicado:
      - **Corriente (Y/A): sin select manual** — su peligrosidad es implícita por pertenecer a la lista regulatoria. Las columnas booleanas de `waste_streams` (`is_flammable`/`is_corrosive`/`is_reactive`/`is_toxic`/`is_biological`) quedan como indicadores de referencia poblados en la carga del catálogo, no editables vía CU. `CU-010.7` fue **retirado**.
      - **Residuo: multi-select real** sobre un catálogo nuevo — `hazard_characteristics` (`id, uuid, code, name, risk_level INTEGER, description, is_system, is_active`, solo `ADMINISTRADOR` gestiona el catálogo) + pivote N:M `waste_hazard_characteristics` (`id, waste_id FK, hazard_characteristic_id FK, auditoría estándar`). Al mostrar las características de un residuo, se ordenan por `risk_level` descendente. **Seed real confirmado 2026-07-05** (`Catalogos\Tipo de Residuos.xlsx`, nombre de archivo mal escrito — es el catálogo real de Características de Peligrosidad), con `risk_level` confirmado por el usuario (mayor = más peligroso):

| code | risk_level |
|---|---|
| RADIOACTIVO | 9 |
| EXPLOSIVO | 9 |
| TOXICO | 7 |
| INFECCIOSO | 7 |
| CORROSIVO | 5 |
| REACTIVO | 5 |
| INFLAMABLE | 3 |
| ECOTOXICO | 3 |
| IRRITANTE | 1 |

      **Etiqueta cualitativa derivada (issue L-32, confirmado 2026-07-05)**: la UI (frame Figma "Características de Peligrosidad") muestra el riesgo como texto (Crítico/Alto/Medio/Bajo), no como número — se mantiene `risk_level` como INTEGER en BD (para ordenar con precisión) y la UI **deriva** la etiqueta por rango, sin guardar texto: `9=Crítico`, `7=Alto`, `5=Medio`, `3=Bajo`, `1=Mínimo`.
      **Dos campos nuevos confirmados en `wastes`** (issue L-32, revisando el mismo frame): `requires_special_ppe BOOLEAN NOT NULL DEFAULT false` (EPP especial — nuevo, sigue el mismo patrón manual-por-residuo que `requires_special_transport`/`requires_sds`/`requires_characterization`, ya existentes). La columna "Categoría" vista en ese mismo frame **no es un atributo nuevo de `hazard_characteristics`** — es una referencia a "Categoría de Residuo" (D-R05, catálogo global + activación por organización, ya modelado); su lista de valores semilla sigue evolucionando (el usuario mencionó `RAEE` como ejemplo adicional no incluido en los 8 valores del Excel).
      - **`wastes.waste_danger`** (varchar de un solo valor) — **DECISIÓN 2026-07-05 (L-38, confirmada por el usuario): se conserva como campo derivado/cache**, no se elimina. Pasa a ser un valor calculado automáticamente (trigger o lógica de aplicación al guardar `waste_hazard_characteristics`) que refleja la característica de **mayor `risk_level`** entre las seleccionadas para ese residuo — útil para listados rápidos sin hacer join contra la pivote. Ya no es editable directamente por el usuario. Esto resuelve el punto (c) de abajo (ya no aplica la pregunta NULL/`NO_APLICA` como decisión de negocio — sigue el mismo patrón: sin filas en la pivote ⇒ `waste_danger` queda NULL).
      - **RN-053 (método de disposición permitido) — RESUELTO 2026-07-05 (L-40, confirmado por el usuario)**: no hace falta un catálogo nuevo — el "método de disposición" ya existe como `treatments.treatment_type` (varchar, default `DISPOSAL`). El método permitido de un residuo se deriva de los `treatment_type` de los tratamientos con los que sea compatible (vía `branch_treatment_allowed_waste_streams`/`_un_codes`, D-R02/D-R06) — no se modela como campo propio en `wastes`.
      - **CU-012.10 (Relacionar Descripción Detallada) — RESUELTO 2026-07-05 (L-36)**: mismo patrón de sobre-diseño que CU-011.7 (CMS completo con versionado/multi-idioma/aprobación/búsqueda). El requerimiento real es un campo de texto libre simple — se agrega `detailed_notes TEXT NULL` a `waste_treatment_approvals`, no se construyen `descriptions`/`description_versions`/`description_templates`.
      - Las tablas `hazard_features`, `hazard_features_requests`, `hazard_versions`, `approval_requests` (del subsistema descartado) **NO se construyen**.
    - (a) ~~colisión de namespace `RN-WST-XXX`~~ **RESUELTO 2026-07-05** (issue L-17): el workflow se renombró a `RN-WFL-WST-XXX`, `RN-WST-XXX` queda exclusivo del catálogo de corrientes.
    - (b) ~~normalizar como catálogo FK los campos hoy `varchar`~~ **RESUELTO 2026-07-05 (L-41, confirmado por el usuario: SÍ normalizar)**. 6 catálogos nuevos, patrón idéntico a `business_roles`/`positions` (`id, uuid, code, name, is_system, is_active` + auditoría estándar), seed tomado literalmente del dominio ya documentado en el diccionario (no inventado):
      - `physical_states` (SOLID/LIQUID/GAS/SLUDGE) — **compartido** entre `waste_streams.physical_state` y `wastes.physical_state` (mismo dominio en ambas tablas hoy); ambas columnas pasan a `physical_state_id FK`.
      - `packing_groups` (I/II/III) — `waste_streams.packing_group` → `packing_group_id FK`.
      - `waste_types` (OPERATIONAL/COMMON/TEMPLATE/PREAPPROVED/TEMPORARY) — `wastes.waste_type` → `waste_type_id FK`.
      - `measurement_units` (KG/TON/LT/M3) — `wastes.measurement_unit` → `measurement_unit_id FK`.
      - `generation_frequencies` (DAILY/WEEKLY/MONTHLY/OCCASIONAL) — `wastes.generation_frequency` → `generation_frequency_id FK`.
      - `waste_operational_statuses` (ACTIVE/PENDING/SUSPENDED/ARCHIVED) — `wastes.operational_status` → `operational_status_id FK`. Nombre con prefijo `waste_` para no confundirse con el `status` de 13 estados del workflow (`# Workflow de Residuos.md`) — **ver hallazgo nuevo abajo, son conceptos distintos y ninguno de los dos es el otro**.
    - (c) ~~default incorrecto `wastes.waste_danger = 'OPERATIONAL'`~~ **RESUELTO** (corregido a `-` en L-07; el campo se conserva como derivado/cache, ver arriba L-38).
    - (d) gaps de RN — **todos resueltos 2026-07-05**: RN-043/RN-047 (`description`/`code` nullable) **confirmado intencional** (L-39, workflow "Draft" — la obligatoriedad se valida a nivel de aplicación en la transición Draft→PendingValidation, no como constraint de columna); RN-048 (historial de `wastes`) **cubierto por `audit_logs` existente** (L-42, no hace falta tabla nueva); RN-055 (última verificación ambiental) **se agrega** `wastes.last_classification_review_at TIMESTAMPTZ NULL` (L-42); RN-053 (métodos de disposición) **resuelto vía `treatments.treatment_type`** (L-40, ver arriba). Campos sin RN asociada (`mixing_compatibility`, temperaturas de tratamiento, capacidades de sede, precios de aprobación) **confirmados intencionales, sin RN dedicada** (L-43).
    - ~~**Hallazgo: `wastes` no tiene columna `status` para el ciclo de 13 estados**~~ **CORREGIDO 2026-07-05 (issue L-22/L-23, D-R07, 2 aclaraciones del usuario)**: el ciclo real de `wastes` no es de 13 estados ni de 8 — `# Workflow de Residuos.md` estaba sobre-diseñado (mismo patrón que CU-011.7/CU-012.10), conflacionando **declaración** (del residuo) + **evaluación de tratamiento** (por Gestor) + etapas de otras entidades en un solo ciclo. Modelo real:
      - **`wastes.status`**: solo la **declaración**, 4 valores — `Borrador(BR)/Declarado(DEC)/En Revisión(REV)/Clasificado(CLS)` (+ `Rechazado(RCH)`, reversible a `Borrador`). **Agregar `wastes.status VARCHAR(20) NOT NULL DEFAULT 'BR'`** — columna real pendiente de añadir al DDL.
      - **Evaluación de tratamiento por Gestor**: NO es un estado de `wastes` — un mismo residuo `Clasificado` puede ser evaluado por **varios Gestores en paralelo**, cada uno de forma independiente (`TECNICO_AMBIENTAL` no es un rol aparte de EcoLink, es un cargo dentro de la organización Gestor — eje 3, `positions`). Ya modelado: `waste_treatment_approvals` (`organization_id`=Gestor, `waste_id`, `branch_treatment_id`, `technical_status`/`commercial_status` — columnas **ya existentes**, sin cambios necesarios). Esto también resuelve L-23 (tab "Aprobación" en Vista Gestor): no hay hueco de permisos, `TECNICO_AMBIENTAL`/`COMERCIAL` ya tienen Approve en Matriz CRUD §4.5 sobre esta tabla.
      - Las etapas posteriores a una evaluación aprobada (recolección/transporte/tratamiento/certificación) **tampoco son estados de `wastes`** — pertenecen a otras entidades (Manifiesto, ejecución de Tratamiento, Certificado).
      - Detalle completo en `# Workflow de Residuos.md` (reescrito dos veces el mismo día) y `04-decisiones-arquitecto-datos.md` (D-R07).

15. **Módulo Solicitudes de Servicio — resuelve D-S00 a D-S32** (2026-07-06, auditoría `arquitecto-datos`/`arquitecto-soluciones` + validación del usuario — `docs\_migracion\solicitudes\`). Cambios validados, pendientes de aplicarse primero en `diccionario.csv`/`relaciones.csv` antes de regenerar el DDL de abajo:
    - **`service_statuses`** (existente): `ALTER TABLE ADD COLUMN organization_id BIGINT NULL` (NULL=catálogo global, valor=estado propio de un Gestor, D-S02) — `is_system_status` ya cumplía el rol de "semilla global" (D-S05), no requirió columna nueva. Seed confirmado (9 valores): `DRAFT/SUBMITTED/UNDER_REVIEW/APPROVED/REJECTED/SCHEDULED/IN_EXECUTION/COMPLETED/CANCELLED` (`QUOTED` del enum viejo queda descartado del catálogo base).
    - **`organization_service_statuses`** (**nueva**, pivote de activación, patrón D-R05): `id, uuid, organization_id FK, service_status_id FK, is_active, activated_by, activated_at, auditoría`. `UNIQUE(organization_id, service_status_id)`.
    - **`waste_service_requests.workflow_status`** (existente, VARCHAR) → **se reemplaza** por `service_status_id BIGINT NOT NULL FK service_statuses.id ON DELETE RESTRICT` (nombre corregido: no `waste_service_status_id` como anticipaba `relaciones.csv`, evita prefijo redundante).
    - **`service_task_types`** (**nueva**, patrón D-R05): `id, uuid, organization_id NULL, code, name, description, sort_order, is_system, is_active, metadata, auditoría`. `UNIQUE` parcial `(organization_id, code)`. Seed exacto pendiente (issue S-38, no confirmado — no inventar).
    - **`organization_service_task_types`** (**nueva**, pivote de activación): `id, uuid, organization_id FK, service_task_type_id FK, is_active, activated_by, activated_at, auditoría`. `UNIQUE(organization_id, service_task_type_id)`.
    - **`waste_service_request_tasks`** (**nueva**, checklist real por solicitud, D-S03.3): `id, uuid, tenant_organization_id, service_request_id FK ON DELETE CASCADE, service_task_type_id FK ON DELETE RESTRICT, is_completed BOOLEAN DEFAULT false, completed_by, completed_at, observations, auditoría`. `UNIQUE(service_request_id, service_task_type_id)`. Reemplaza `tasks`/`work_orders` de las specs (D-S03.3).
    - **`service_item_statuses`** (**nueva**, catálogo separado, D-S10): representa la **viabilidad de recolección** de un ítem, distinto de `waste_treatment_approvals` (aprobación de tratamiento) y de `service_statuses` (cabecera). **Confirmado por el usuario (issue S-37, 2026-07-06): sigue el mismo patrón D-R05/D-S02** — catálogo global (`organization_id NULL`, `is_system`) + pivote `organization_service_item_statuses` para personalización por Gestor: `id, uuid, organization_id NULL, code, name, is_system, is_active, auditoría`.
    - **`organization_service_item_statuses`** (**nueva**, pivote de activación, mismo patrón): `id, uuid, organization_id FK, service_item_status_id FK, is_active, activated_by, activated_at, auditoría`.
    - **`waste_service_request_items.item_status`** (existente, VARCHAR) → pasa a `service_item_status_id FK service_item_statuses.id`.
    - **Seed de `service_task_types` (S-38) y de `service_item_statuses` queda pendiente de definición por el equipo de negocio** — no se inventa, confirmado explícitamente por el usuario.
    - **`cancellation_reasons`** (**nueva**, patrón D-R05, D-S09): `id, uuid, organization_id NULL, code, name, is_other BOOLEAN, is_system, is_active, auditoría`.
    - **`organization_cancellation_reasons`** (**nueva**, pivote de activación): `id, uuid, organization_id FK, cancellation_reason_id FK, is_active, activated_by, activated_at, auditoría`.
    - **`waste_service_requests`**: agregar `cancellation_reason_id FK cancellation_reasons.id NULL`, `cancellation_details TEXT NULL` (obligatorio en UI cuando `is_other=true`), `cancelled_by BIGINT NULL`, `cancelled_at TIMESTAMPTZ NULL` (RN-SOL-009 con columnas dedicadas, no `metadata` JSONB).
    - **`cartera_statuses`** (**nueva**, catálogo, D-S04): `id, uuid, code, name, description, blocks_new_requests BOOLEAN, is_system, is_active, auditoría`. **Seed real confirmado en vivo (Figma "Estados de Cartera")**: `AL_DIA` (Bajo riesgo, no bloquea), `POR_VENCER` (Medio, no bloquea), `VENCIDA` (Alto, `blocks_new_requests=false`, sí bloquea certificados), `EN_COBRO` (Crítico, `blocks_new_requests=true`), `JURIDICO` (Crítico, `blocks_new_requests=true`), `CASTIGADA` (Crítico, `blocks_new_requests=true`, estado final).
    - **`organization_cartera_statuses`** (**nueva**, D-S04/D-S12): `id, uuid, generator_organization_id FK organizations ON DELETE RESTRICT, gestor_organization_id FK organizations ON DELETE RESTRICT, cartera_status_id FK, reason, blocked_at, blocked_by, unblocked_at, unblocked_by, observations, is_active, auditoría`. `UNIQUE(generator_organization_id, gestor_organization_id) WHERE is_active` — un solo registro vigente por par, historial vía `audit_logs` (D-S12).
    - **`waste_service_requests`**: agregar `requested_by BIGINT NULL` (distinto de `created_by` — D-S08), `created_by BIGINT NULL`, `updated_by BIGINT NULL` (patrón de auditoría estándar, faltaban).
    - **`waste_service_request_items.stackable`** → renombrar a `is_stackable` (D-S11/hallazgo de nomenclatura, sigue el patrón `is_`/`requires_` del resto de la tabla).
    - **`waste_service_request_items.physical_state`** (VARCHAR) → `physical_state_id FK physical_states.id` (reutiliza el catálogo de Residuos, D-S11, L-41).
    - **`waste_service_requests.volume_unit`** / **`waste_service_request_items.weight_unit`** (VARCHAR) → `measurement_unit_id FK measurement_units.id` (reutiliza el catálogo de Residuos); **se amplía el seed de `measurement_units` agregando `LB`** (no estaba en KG/TON/LT/M3).
    - **`waste_service_requests.last_verified_at`**: no aplica aquí — ver en su lugar `wastes.last_classification_review_at` (Residuos, L-42), sin relación.
    - **Corrección de nomenclatura de FK**: `waste_service_request_items.service_request_id` y `transport_schedules.waste_service_request_id` referencian la misma tabla con nombres distintos — **se unifica a `waste_service_request_id`** en ambas (bajo riesgo, impacto amplio en código ya escrito — aplicar con cuidado).
    - **`relaciones.csv` fantasma `requesting_organization_id`**: corregir a `organization_id` (la columna real de `waste_service_requests`) — era un typo, no un campo real.
    - **Campos Personalizados** (`custom_field_definitions`, `custom_field_placements`, `custom_field_values`) — **decisión TRANSVERSAL** (D-S19, no exclusiva de Solicitudes), ver `docs\_migracion\_transversal\campos-personalizados.md` para el diseño completo. Reemplaza el `custom_field_definitions`/`custom_field_definition_versions`/`custom_field_values` de las specs originales (que tenían versionado dedicado, descartado — usar `audit_logs`).
    - Las tablas `requests`, `request_items`, `request_versions`, `validation_rules`, `request_validation_versions`, `route_replan_jobs`, `priority_rules`, `drafts`, `draft_versions`, `draft_shares`, `request_templates`, `request_change_justifications` (de las specs originales) **NO se construyen** — quedan descartadas o resueltas por tablas ya existentes (D-S03/D-S17/D-S18/D-S20/D-S21/D-S22).
    - **Hallazgo transversal, no exclusivo de Solicitudes (D-S15)**: 3 formas distintas de "catálogo de estado" coexisten en el esquema — (a) simple `code/name/is_system` (`treatments`/`waste_streams`); (b) "workflow" `system_code/display_name/sequence_order/is_initial_status/is_terminal_status/is_system_status/blocks_editing` (`service_statuses`/`certificate_statuses`); (c) variante `code/name/sort_order/is_initial/is_final` sin `is_system` (`transport_statuses`). Se canoniza **hacia adelante** la variante (b) para catálogos nuevos; las 2 variantes existentes no se tocan ahora — reconciliación transversal futura.

16. **Módulo Usuarios y Seguridad — resuelve D-U01 a D-U08** (2026-07-07, auditoría `arquitecto-datos` + validación del usuario — `docs\_migracion\usuarios-seguridad\`). Cambios validados, pendientes de aplicarse primero en `diccionario.csv`/`relaciones.csv` antes de regenerar el DDL de abajo:
    - **`user_roles`** (**nueva**, CRÍTICO, D-U01): no existía ninguna estructura para asignar roles a usuarios pese a que RN-027 y CU-006.7 la dan por sentada. Pivote N:M, mismo patrón que `role_permissions`: `id, uuid, tenant_organization_id, user_id FK users.id, role_id FK roles.id, assigned_by FK users.id, assigned_at, expires_at, is_active, auditoría`. `UNIQUE(user_id, role_id)`. Un usuario puede tener múltiples roles.
    - **`user_statuses`** (**nueva**, catálogo, D-U02): `users.status_usuario_id` referenciaba una tabla inexistente. Patrón catálogo simple: `id, uuid, code, name, is_system, is_active, auditoría`. Seed en `UPPER_SNAKE_CASE`: `PENDING_ACTIVATION/ACTIVE/LOCKED/SUSPENDED/INACTIVE`. `users.status_usuario_id` → renombrado a `users.user_status_id FK user_statuses.id`.
    - **`audit_logs`/`security_logs`** (D-U03): reglas ON DELETE ausentes por completo en `relaciones.csv` — se fijan `user_id → SET NULL`, `person_id → SET NULL` (preserva evidencia forense aunque se borre el actor), `tenant_organization_id → RESTRICT`. FK `person_id` corregido de `persons` (inexistente) a `people` (H2, aplicado ya en `diccionario.csv`).
    - **`ADMIN_GENERAL`/`USER_ADMIN`** (D-U04): códigos ad-hoc usados en 26 de los 44 specs del módulo, no existen en el catálogo canónico de 11 roles — ambos mapean a `ADMINISTRADOR`. Pendiente de reescribir las 26 specs (ejecución por lotes).
    - **`positions.created_by`/`updated_by`** (D-U05): `updated_by` tenía `ON DELETE CASCADE` (riesgo real: borrar el usuario editor borraba el cargo). Corregido a `created_by=RESTRICT`/`updated_by=SET NULL`, alineado al patrón dominante del resto de catálogos del proyecto. Ya aplicado en `relaciones.csv` (incluye corrección de descripciones desalineadas, H6).
    - **`password_histories`** (**nueva**, D-U06): RN-039 ("no reutilizar contraseñas recientes") sin tabla de respaldo. `id, user_id FK users.id, password_hash, created_at`. Se asume N=5 (últimas 5 contraseñas), estándar de industria, a validar formalmente con negocio si difiere.
    - **RN ad-hoc de CU-007/008/009** (D-U07): 8 prefijos propios (`RN-RBAC-XXX`, `RN-AUTH-XXX`, `RN-SEC-XXX`, `RN-PRIV-XXX`, `RN-OPS-XXX`, `RN-AUD-XXX`, `RN-PW-XXX`, `RN-HIS-REC-XXX`) nunca reconciliados con el catálogo maestro. A diferencia de `RN-WFL-WST-XXX` en Residuos (preservado, L-17), aquí el usuario eligió **renumerar** al catálogo maestro, continuando desde **RN-192** (el maestro llega hasta RN-191). Pendiente: inventariar conteo exacto por prefijo, asignar rango, reescribir 26 specs — tarea de ejecución por lotes, no resuelta todavía.
    - **`role_permissions`**: agregado `UNIQUE(role_id, permission_id)` (H8, no existía — permitía duplicar la asignación).
    - **`users.mfa_enabled`** → renombrado a **`users.is_mfa_enabled`** (H10, convención `is_`/`has_` del resto del esquema). Ya aplicado en `diccionario.csv`.
    - **Login/logout/MFA/recuperar contraseña sin permisos RBAC** (D-U08): documentado explícitamente en `Catálogo de Permisos.md` como diseño intencional (acciones de pre-autenticación), no como hueco — `users.reset-password` sigue siendo la acción administrativa distinta (CU-006.9).
    - Tablas de framework (`personal_access_tokens`, `sessions`, `password_reset_tokens`, Sanctum/Laravel) siguen sin fila propia en `diccionario.csv` por ser tablas de infraestructura, no de negocio — confirmado como diseño esperado (punto 3, más arriba).

17. **Módulo Workflow — resuelve D-WF-01 a D-WF-06** (2026-07-07, auditoría `arquitecto-datos` + validación del usuario — `docs\_migracion\workflow\`). Decisión central: **motor de workflow configurable** (no se formalizó el enfoque de catálogos fijos — RN-170 exige transiciones/roles parametrizables, imposible sin tablas de definición propias). Cambios validados, pendientes de aplicarse primero en `diccionario.csv`/`relaciones.csv` antes de regenerar el DDL de abajo:
    - **`workflows`** (**nueva**, D-WF-01, `entity_type` ampliado por D-WF-08): `id, uuid, tenant_organization_id NULL, code, name, description, entity_type (WASTE/SERVICE/TRANSPORT/MANIFEST/CERTIFICATE/CONCILIATION/TREATMENT/ORGANIZATION/BRANCH/CONTACT/SCHEDULING/DOCUMENT — 12 valores, ampliado desde los 7 iniciales de `workflow_logs.process_type` para cubrir los 8 workflows de entidad reales + Organización/Sucursal/Contacto), is_system, is_active, current_version_id FK workflow_versions.id NULL, auditoría`.
    - **`workflow_versions`** (**nueva**, D-WF-01): `id, uuid, workflow_id FK ON DELETE CASCADE, version_number, status (DRAFT/PUBLISHED/ARCHIVED), published_at, published_by, created_by, created_at`. Nunca se borra una versión — preserva el historial de qué reglas regían cada transición pasada.
    - **`workflow_transitions`** (**nueva**, D-WF-01): `id, uuid, workflow_version_id FK ON DELETE CASCADE, from_status_code, to_status_code (códigos, no IDs — evita FK polimórfica hacia la fila correcta según organización), is_automatic, requires_approval, created_at`.
    - **`workflow_transition_roles`** (**nueva**, D-WF-01): `id, workflow_transition_id FK ON DELETE CASCADE, role_id FK roles.id NULL, business_role_id FK business_roles.id NULL` — exactamente uno de los dos no-nulo. **Extendida (D-CER-04, módulo Certificados)**: `requires_platform_tenant BOOLEAN NOT NULL DEFAULT false` — cuando `true`, el `role_id` solo autoriza si el **usuario** (no el registro que transiciona) pertenece al tenant marcado `organizations.is_platform_tenant=true` (EcoLink), habilitando un override de plataforma independiente del tenant dueño del registro. Usado en la transición `RevokeCertificate` (`entity_type=CERTIFICATE`): 2 filas con `role_id=ADMINISTRADOR`, una con `requires_platform_tenant=false` (autoriza al `ADMINISTRADOR` del propio tenant emisor del certificado) y otra con `requires_platform_tenant=true` (autoriza al `ADMINISTRADOR` de EcoLink sobre cualquier certificado). Sin este flag, el motor solo podía expresar autorización scoped al tenant del registro, nunca un override cruzado de tenant.
    - **`workflow_transition_rules`** (**nueva**, D-WF-01): `id, workflow_transition_id FK ON DELETE CASCADE, rule_type (FIELD_REQUIRED/ALL_ITEMS_APPROVED/CUSTOM_VALIDATOR/...), rule_definition JSONB, error_message`.
    - **`workflow_automatic_actions`** (**nueva**, D-WF-01): `id, workflow_transition_id FK ON DELETE CASCADE, action_type (NOTIFY/CREATE_ENTITY/CALL_WEBHOOK/...), action_config JSONB, execution_order, is_active`. **Generalizada (D-NOT-01, módulo Notificaciones)**: `workflow_transition_id` pasa a `NULL`-able; se agrega `notification_event_id BIGINT NULL FK notification_events.id ON DELETE CASCADE`; `CHECK` exactamente uno de los dos no-nulo. Único mecanismo "cuando ocurre X, haz Y" del sistema — cubre tanto transiciones de workflow como eventos de notificación no ligados a una transición (ej. `DOCUMENT_EXPIRING`, origen temporal/cron). `notification_event_automations` como tabla separada queda descartada por esta generalización. **Ampliada de nuevo (D-NOT-03)**: `notification_channel_override VARCHAR(20) NULL`, `notification_recipients_override JSONB NULL` — cuando `action_type='NOTIFY'` y no son NULL, sustituyen el canal/destinatarios de la plantilla (`notification_template_channels`/`notification_template_recipients`) para esa transición específica (resuelve la redundancia CU-055.5/.6 vs. CU-021.9: la plantilla es el default, la transición puede sobre-escribir).
    - **`workflow_entity_bindings`** (**nueva**, D-WF-01): `id, workflow_id FK ON DELETE CASCADE, entity_table, status_catalog_table, status_column`. `UNIQUE(entity_table)` — una entidad, un workflow activo. Hace explícita la relación "esta entidad usa este catálogo", hoy implícita en código.
    - **`workflow_service_bindings`** (**nueva**, D-WF-01): `id, workflow_id FK ON DELETE CASCADE, scope_type, scope_id` — para cuando un mismo `entity_type` necesita workflows distintos según sub-contexto.
    - **`organization_status_settings`** (**nueva**, D-WF-01, resuelve también RN-190 de forma unificada): `id, organization_id FK ON DELETE CASCADE, status_catalog_table, status_id, is_active`. `UNIQUE(organization_id, status_catalog_table, status_id)` — reemplaza las 4 implementaciones distintas e inconsistentes de activación por organización ya encontradas en `service_statuses`/`certificate_statuses`/`transport_statuses`/`organization_statuses`.
    - **RN-WF-005/007 (retroceso desde estado final / reapertura formal)** (D-WF-05): no requieren tabla nueva — se modelan como `workflow_transition` adicional desde un estado final hacia uno no-final, con `requires_approval=true` y `workflow_transition_roles` restringido (ej. solo `ADMINISTRADOR`).
    - **`respel_statuses`** (D-WF-02, **revierte parcialmente D-R07**): se recupera el catálogo huérfano. `waste_treatment_approvals.technical_status`/`commercial_status` (hoy `VARCHAR` hardcodeado) pasan a `technical_status_id`/`commercial_status_id FK respel_statuses.id` (mismo catálogo genérico, dos usos). Códigos prefijados por dominio para evitar colisión de `code` único: técnico `TECH_PENDING/TECH_UNDER_REVIEW/TECH_APPROVED/TECH_REJECTED/TECH_RESTRICTED`; comercial `COM_DRAFT/COM_QUOTED/COM_NEGOTIATING/COM_APPROVED/COM_REJECTED/COM_CANCELLED`.
    - **`conciliation_statuses`** (**nueva**, D-WF-06): `conciliations.status` (`VARCHAR`) se reemplaza por `conciliation_status_id FK conciliation_statuses.id` — consistente con la pantalla Figma "Estados de Conciliación" ya diseñada. **Aplicado en la spec 019** (2026-11-22, migración `2026_11_22_000001`): solo `OPEN`/`AGREED`, ver punto 25.
    - **`transport_schedules.transport_status_id`**: FK corregida de `transport_service_statuses` (inexistente) a `transport_statuses` — ya aplicado en `diccionario.csv`.
    - **`security_logs.event_type`**: agregado valor `WORKFLOW_TRANSITION_DENIED` al catálogo de valores permitidos — ya aplicado en `diccionario.csv`.
    - **`workflow_logs`**: sin cambios de estructura. Confirmado que sus dos pares polimórficos (`process_type`/`process_id` y `related_entity`/`related_entity_id`) tienen roles distintos, no son redundantes (D-WF-04) — el primero identifica la entidad principal que transiciona, el segundo una entidad secundaria opcional mencionada en el evento. Confirmado también que no necesita columnas offline propias (D-WF-03) — hereda el estado sincronizado de la entidad subyacente.
    - **Diferido intencionalmente**: granularidad/convención de los 15 permisos ad-hoc `workflow.*` vs. los 6 de `Catálogo de Permisos.md` — misma razón que en Usuarios y Seguridad (matriz de roles/permisos del negocio aún incompleta, ver `project_roles_permisos_incompletos`).
    - **C4/Matriz CRUD (D-WF-07/D-WF-09/D-WF-10/D-WF-11)**: se creó el dominio propio "Workflow Domain" en `Mapa de Modulos.md` (4 componentes: Definition/Transition Config/Execution/History Service, dominios renumerados 4→8), se reescribió el pseudocódigo del motor a las 5 fases completas, se corrigió el bug de `reopenClosedOperation()`, y se agregó la sección 13 a la Matriz CRUD — todo ya aplicado directamente. Las copias desactualizadas de `2-Levantamiento y análisis de requerimientos\` (`Mapa de Modulos.md`, `Matriz CRUD Formal...md`) se **abandonaron formalmente** (D-0) y quedaron renombradas `(DEPRECATED) ...`.
    - **`entity_type` — alcance final (D-WF-12)**: confirmado en vivo contra Figma que existen 4 pantallas adicionales ("Estados de Vehículo", "Estados de Cartera", "Estados de Usuario", "Estados del Embalaje") con el mismo patrón visual de motor de workflow — **no se amplía** `entity_type` para incluirlas. Quedan documentadas como catálogos de estado simples (patrón D-S15 opción b), no gobernadas por `workflows`/`workflow_transitions`/etc. Ampliación futura posible si el negocio lo decide explícitamente, no se infiere del parecido visual.

18. **Módulo Programación Logística — resuelve D-PRG-01 a D-PRG-08** (2026-07-07, decisión de proceso del usuario + auditoría `arquitecto-datos` — `docs\_migracion\programacion-logistica\`). Decisión central: **dos modalidades de transporte** (recolección por Gestor/Subgestor vs. autotransporte del Generador) unificadas por un mecanismo de **coordinación bilateral de cita de recepción en planta** (propuesta + confirmación/contrapropuesta), en vez de agendas aisladas como hoy.
    - **`unload_requests`** (**nueva**, D-PRG-02): `id, uuid, tenant_organization_id, request_number, receiving_branch_id FK branches, manifest_load_id FK manifest_loads NULL (NULL = anticipada o autotransporte sin cargue), transport_schedule_id FK transport_schedules NULL (bridge nuevo hacia Programación Logística), origin_branch_id NULL, carrier_organization_id NULL, vehicle_id NULL, transport_personnel_id NULL, estimated_arrival_at, priority, status, submitted_at, decided_by, decided_at, rejection_reason, transport_discrepancy_notes, auditoría`. Gobernada por el motor de Workflow (`workflows`/`workflow_transitions`, `entity_type` ampliado) para su grafo grueso Borrador→Enviada→Aprobada/Rechazada.
      - **ACTUALIZADO spec 009 (2026-11-06/07)**: 4 columnas nuevas y un estado intermedio -- ver punto **20**.
      - **ACTUALIZADO spec 012 (2026-11-10)**: `transport_route_id`, UNIQUE parcial por planta y recorrido, estado `CANCELLED` y aristas nuevas -- ver punto **22**.
    - **`unload_request_items`** (**nueva**, D-PRG-02): `id, uuid, tenant_organization_id, unload_request_id FK ON DELETE CASCADE, manifest_load_item_id FK manifest_load_items NULL, waste_id FK wastes, requested_quantity, unit_of_measure, packaging_type, line_number, auditoría`.
      - **ACTUALIZADO spec 012 (2026-11-10)**: `transport_schedule_item_id`, `origin_branch_id`, `generator_organization_id` -- ver punto **22**.
    - **`plant_reception_schedules`** (**nueva**, D-PRG-02): `id, uuid, tenant_organization_id, unload_request_id FK (solo sobre solicitudes Aprobadas, RN-RCP-015), receiving_branch_id, dock_location_id FK branch_locations ("muelle"), scheduled_date, scheduled_start_at, scheduled_end_at, proposed_by_role (LOGISTICS_COORDINATOR/GENERATOR/RECEPTION_COORDINATOR, + INTERMEDIARY desde la spec 009 -- ver punto **20**), proposed_by_user_id, proposed_at, counter_proposed_date, counter_proposed_start_at, counter_proposed_end_at, counter_proposed_by, counter_proposed_at, confirmed_by, confirmed_at, status, reschedule_reason, rejection_reason, version_number, parent_schedule_id (historial de reprogramaciones), auditoría`. A diferencia de `unload_requests`, la franja propuesta/contrapropuesta vive en campos dedicados, no en el motor de Workflow (el motor no transporta payload de negocio) — patrón híbrido, mismo criterio que `waste_service_requests` (D-S09).
      - **ACTUALIZADO spec 010 (2026-11-07)**: la cita ya no es bilateral; la programa solo la planta receptora. Estados, columnas nuevas y 2 tablas de notificación -- ver punto **21**.
    - **`transport_schedules.vehicle_id`/`transport_personnel_id` en autotransporte** (D-PRG-03): **no quedan NULL** — el Generador registra sus propios vehículo/conductor y quedan asignados igual que en recolección. La modalidad se infiere por la organización propietaria del recurso asignado, no por un campo discriminador aparte.
    - **RN-090 sin cambio de texto** (D-PRG-04): para registrar vehículos propios, el Generador debe tener también `business_roles.can_transport_waste = true` (doble rol de negocio GENERADOR + TRANSPORTADOR). Como consecuencia, RN-097/RN-098 (vehículo/conductor asignado en toda ruta) se cumplen sin excepción textual en ninguna modalidad.
    - **`manifest_unloads.manifest_load_id` / `manifest_unload_items.manifest_load_item_id` pasan a NULL-able** (D-PRG-05, corrige integridad referencial que antes bloqueaba físicamente el caso sin cargue): ruta alterna de trazabilidad vía `unload_request_id`/`unload_request_item_id`. **Manifiesto de carga**: siempre se genera y firma en Modalidad 1 (recolección); en Modalidad 2 (autotransporte) es **opcional** — el Generador puede generarlo voluntariamente para sus propios vehículos. **Manifiesto de descarga**: siempre se genera, en ambas modalidades.
    - **Nuevo paso "Definir Destino" en CU-026** (D-PRG-06): llena y valida `transport_schedules.destination_branch_id` (existente en el DDL pero huérfano dentro de este módulo — sí se usa activamente fuera, en Manifiestos/Transporte/Documental) en el momento de disparar la solicitud de cita hacia el Coordinador de Recepción.
    - **Autoridad de namespace** (D-PRG-07): `RN-PRG-001` a `RN-PRG-308` (verificado continuo, sin huecos) es la fuente autoritativa, mismo criterio que `RN-WFL-WST-XXX` en Residuos. `RN-SCH-001..014` del workflow doc queda como referencia secundaria de alto nivel — salvo `RN-SCH-014` ("disponibilidad de plantas receptoras"), que ahora se aterriza formalmente en `plant_reception_schedules`.
    - **`transport_statuses` sin `is_system`/activación por organización**: diferido a la reconciliación transversal de catálogos ya prevista (D-S15), no se resuelve en este módulo (D-PRG-08).
    - **Correcciones técnicas aplicadas** (sin ambigüedad de negocio): FK `manifest_load_items.approved_treatment_id` corregida de `approved_waste_treatments` (inexistente) a `waste_treatment_approvals`; FK `persons`→`people` en `manifest_loads.generator_signer_person_id`/`driver_signer_person_id` y `manifest_unloads.receiver_person_id`/`driver_signer_person_id`.

19. **Módulo Recepción en Planta — paso 2 (arquitecto-datos)** (2026-07-08, `docs\_migracion\recepcion-planta\01-arquitecto-datos.md`, CU-066 a CU-072, namespace `RN-RCP-001..109`). Auditó las 6 verificaciones cruzadas heredadas de Programación Logística + 1 hallazgo nuevo.
    - **Completado el DDL de D-PRG-05** (decisión ya confirmada en Programación Logística, nunca aplicada al DDL real): `manifest_unloads.manifest_load_id` y `manifest_unload_items.manifest_load_item_id` pasan a `NULL`; se agregan `manifest_unloads.unload_request_id` y `manifest_unload_items.unload_request_item_id` (la "ruta alterna de trazabilidad" que D-PRG-05 exigía y que no existía). Ya aplicado arriba en las tablas correspondientes.
    - **Corrección técnica aplicada** (mismo patrón que `persons`→`people`): FK `manifest_unload_items.storage_location_id` corregida de `locations` (geográfica, no aplica) a `branch_locations` (ubicación interna operativa — es la que ya usa `plant_reception_schedules.dock_location_id`).
    - **Pendiente de aplicar a `Diccionario_de_datos.csv`** (AI Context, copia canónica D-P10): las 2 columnas nuevas y las 2 relajaciones a NULL de este punto todavía no están propagadas al CSV — solo están en este DDL compacto. Se difiere la edición directa del CSV por el riesgo de corrupción ya visto en P-T06/L-28; debe hacerse en la próxima re-exportación desde Excel, no a mano.
    - **Bloqueante real, no resuelto**: `CU-069.3` (Verificar Compatibilidad de Residuos) sigue citando el motor genérico `waste_compatibility_rules`, descartado por D-R02 (Residuos/Corrientes) en favor de `branch_treatments` + corrientes/UN permitidos por gestor. El reemplazo natural depende de que `waste_un_codes` y `branch_treatment_allowed_waste_streams`/`_un_codes` (diseñadas en D-R01/D-R02) se materialicen en el DDL real — hoy tampoco están aplicadas. Sin resolver — pendiente de confirmación del usuario.
    - **Decisiones confirmadas por el usuario (2026-07-08)**:
      - **D-RCP-01**: se adopta ya el patrón D-R02 para `CU-069.3` (Verificar Compatibilidad de Residuos) — deja de referenciar el motor genérico `waste_compatibility_rules` (descartado) y pasa a consultar `branch_treatments` + corrientes/UN permitidos del gestor receptor. Dependencia explícita, no bloqueante para el resto del módulo: `waste_un_codes`/`branch_treatment_allowed_waste_streams`/`_un_codes` (diseñadas en D-R01/D-R02) deben materializarse en el DDL real antes de poder construir código para este subcaso.
      - **D-RCP-02**: `unload_requests` **sí** lleva columna explícita de modalidad — `service_modality VARCHAR(20) NOT NULL DEFAULT 'COLLECTION'` (valores `COLLECTION`/`SELF_TRANSPORT`). El usuario prefirió el discriminador explícito sobre la inferencia indirecta usada en `transport_schedules` (D-PRG-03) — **precedente distinto a propósito, no error de consistencia**: evita depender de un JOIN implícito en cada validación de modalidad (CU-066.5 FA-02, CU-068, CU-072).
      - **D-RCP-03**: no se crea catálogo `difference_reasons` — `manifest_unload_items.rejection_reason`/`conciliation_items.discrepancy_reason` quedan como texto libre (spec 019: el motivo va en `conciliation_proposals.reason`, texto libre; `conciliation_items` aún no se crea), mismo criterio que otros catálogos "pendientes de definición" mientras el negocio no lo pida explícitamente.
      - **D-RCP-04**: `RN-RCP-016`/`RN-RCP-017` quedan documentadas como hueco de numeración sin explicación (nunca existieron o se perdieron) — no bloqueante, no se inventa contenido.
      - **Tablas nuevas candidatas del módulo** (necesarias, no redundantes con `manifest_unload_items`; heredan patrón offline RN-181-190 — `sync_status`/`device_captured_at`/`offline_integrity_hash`/`synced_at`): `vehicle_checkins`, `vehicle_checkin_incidents`, `reception_inspections`, `reception_inspection_items`, `weight_tickets`, `difference_tickets` (con `discrepancy_reason` texto libre, sin catálogo por D-RCP-03). Diseño completo de columnas queda para el paso 3/ejecución de lotes — mismo tratamiento en prosa que `unload_requests`/`plant_reception_schedules` (D-PRG-02), sin bloque `CREATE TABLE` propio todavía.
    - **Recepción en Planta sigue sin componente C4 propio** (confirma D-PRG-10) — corresponde al paso 3 (`arquitecto-soluciones`), no se resuelve aquí.
    - **Paso 3 (arquitecto-soluciones) y ejecución de lotes (2026-07-08/09)**: dominio C4 nuevo "Plant Reception Service Domain" (#10) aplicado en `Mapa de Modulos.md`; nueva §15 en `Matriz CRUD Formal...md`; roles reconciliados en `roles-canonicos.md` (N-2 resuelta, D-RCP-08). **DDL completo aplicado** (RCP-17) para las 6 tablas candidatas: `vehicle_checkins`, `vehicle_checkin_incidents`, `reception_inspections`, `reception_inspection_items`, `weight_tickets` (con `stream_breakdown` JSONB simplificado, normalización relacional diferida), `difference_tickets` (con `discrepancy_reason` texto libre, D-RCP-03) — todas con patrón offline RN-181-190. **D-RCP-14 aplicado** (RCP-18): `manifest_unloads.manifest_number` pasa a NULL-able (numeración diferida al servidor bajo captura offline). **Numeración duplicada "8" corregida** (RCP-20): "API Gateway" ya no numerado, por ser componente transversal.
    - **Gap transversal documentado, no resuelto (RCP-19)**: `manifest_unloads`/`manifest_loads` siguen sin campo de estado propio (RN-111/118/120, candidato `manifest_status_id` → catálogo de estados de manifiesto) — no exclusivo de Recepción en Planta, afecta también al futuro módulo "Manifiestos" (aún no auditado en el pipeline). Condiciona si CU-071/CU-072 deben integrarse al motor de Workflow genérico (`entity_type=MANIFEST`) — decisión diferida a cuando se audite ese módulo.

20. **Spec 009 — Solicitud de descargue creada por el Generador (autotransporte)** (2026-11-06/07, decisiones del usuario 1 a 15 de `specs/009-solicitud-descargue-generador/spec.md`, D-RCP-02, D-PRG-02). **Aplicado en migraciones reales** (`backend/database/migrations/2026_11_08_000001_add_target_and_intermediary_decision_to_unload_requests_table.php` y `2026_11_08_000002_add_assistant_personnel_id_to_unload_requests_table.php`); no está en `diccionario.csv`.
    - **`unload_requests`** -- columnas nuevas, todas NULL (las filas que nacen de una programación, D-PRG-13, quedan en NULL salvo el auxiliar):
      - `target_organization_id BIGINT NULL FK organizations.id ON DELETE RESTRICT` + INDEX -- destinatario escogido por el Generador (Gestor o Subgestor con vínculo activo). No siempre es el dueño de la sede receptora: si es un Subgestor y la sede es de un Gestor de su cadena, la aprobación es **en dos pasos** (R1/R2; se deriva, no hay bandera guardada: `target_organization_id` no NULL y distinto de la organización de `receiving_branch_id`).
      - `intermediary_decided_by BIGINT NULL FK users.id ON DELETE SET NULL` e `intermediary_decided_at TIMESTAMPTZ NULL` -- quién y cuándo aprobó el **primer paso** (Subgestor). `decided_by`/`decided_at` siguen siendo la decisión final (R3). La API no expone `intermediary_decided_by` (revisión de seguridad T044e): el primer paso se muestra con el destinatario y la fecha.
      - `assistant_personnel_id BIGINT NULL FK transport_personnel.id ON DELETE RESTRICT` -- auxiliar opcional (decisión 13, FR-014a), mismo patrón que `transport_schedules.assistant_personnel_id`. Propio, activo, con vínculo activo y distinto del conductor (validación de aplicación).
      - La creación manual es **solo autotransporte** (R5): `service_modality = SELF_TRANSPORT` y `carrier_organization_id` = organización del Generador, fijados por el servidor.
    - **`unload_request_statuses`** -- estado nuevo (seeder `UnloadRequestStatusSeeder`): `INTERMEDIARY_APPROVED` = "Pendiente del Gestor" (`sort_order` 3, ni inicial ni final). APPROVED pasa a 4 y REJECTED a 5. Transiciones nuevas del workflow `UNLOAD_REQUEST`: SUBMITTED→INTERMEDIARY_APPROVED, INTERMEDIARY_APPROVED→APPROVED, INTERMEDIARY_APPROVED→REJECTED. ADMINISTRADOR autoriza todas las transiciones (R4).
    - **`plant_reception_schedules.proposed_by_role`** -- valor nuevo `INTERMEDIARY` (decisión 14): el Subgestor destinatario de una solicitud de dos pasos gestiona la cita del mismo lado que el Generador, con su propio rol. VARCHAR(30) sin CHECK: no requirió migración. **Reemplazado por la spec 010** (decisión 10, punto **21**): el Subgestor ya no opera la cita; `INTERMEDIARY` queda solo en filas históricas.

21. **Spec 010 — Calendario de recepción en planta y notificación de agendamiento** (2026-11-07, decisiones del usuario 1 a 14 de `specs/010-calendario-recepcion-planta/spec.md`, research R1–R12, D-PRG-02, RN-RCP-015). **Aplicado en migraciones reales**: `backend/database/migrations/2026_11_08_000004_add_notification_fields_to_plant_reception_schedules_table.php`, `2026_11_08_000005_create_plant_reception_schedule_notifications_tables.php` y `2026_11_08_000006_migrate_plant_reception_schedules_to_scheduling_model.php` (migración de datos, `down()` vacío). La cita la programa **solo la organización dueña de la sede receptora** (o el personal de EcoLink); se eliminan propuesta, contrapropuesta, confirmación y reprogramación (decisión 1). El Generador y, en la cadena, el Subgestor solo ven la cita Programada o Cancelada, en solo lectura, y reciben el correo (decisiones 6, 9, 10 y 14).
    - **`plant_reception_schedules.status`** (VARCHAR(30) sin CHECK, sin cambio de esquema) -- estados nuevos:
      - `DRAFT` -- vigente, todavía no notificada; solo la ve la receptora (FR-003). Nace al crear la cita (1 hora por defecto en el calendario; de 15 min a 24 h, en múltiplos de 15 min).
      - `SCHEDULED` -- vigente y notificada al menos una vez ("Notificar agendamiento"). Mover una Programada actualiza la misma fila y marca `has_unnotified_changes`. El manifiesto de descargue exige este estado y sin cambios sin notificar (FR-021, decisión 15).
      - `CANCELLED` -- `is_active = false`; cancelada y notificada en un paso (decisión 13). La solicitud vuelve a quedar sin cita vigente (el índice único parcial `plant_reception_schedules_active_unique` no cambia).
      - Quitar un `DRAFT` es borrado lógico (`deleted_at`, `is_active = false`).
      - `SUPERSEDED` queda solo en filas históricas. Migración de datos (decisión 12, FR-022): vigentes `CONFIRMED` → `SCHEDULED` (con `last_notified_at = COALESCE(confirmed_at, updated_at)`, `last_notified_by` NULL por la decisión 17, `last_notified_* = scheduled_*`); `PROPOSED` → `DRAFT`; `COUNTER_PROPOSED` → `DRAFT` tomando el horario `counter_proposed_*`. Ya no existen `PROPOSED`/`COUNTER_PROPOSED`/`CONFIRMED`.
    - **`plant_reception_schedules`** -- columnas nuevas:
      - `has_unnotified_changes BOOLEAN NOT NULL DEFAULT false`;
      - `last_notified_at TIMESTAMPTZ NULL`, `last_notified_by BIGINT NULL FK users.id ON DELETE SET NULL`;
      - `last_notified_start_at TIMESTAMPTZ NULL`, `last_notified_end_at TIMESTAMPTZ NULL` -- horario que conoce el Generador (el "horario anterior" del correo de cambio, y el horario del correo de cancelación);
      - `cancelled_at TIMESTAMPTZ NULL`, `cancelled_by BIGINT NULL FK users.id ON DELETE SET NULL`;
      - `updated_at` pasa a `TIMESTAMPTZ(6)` (`2026_11_08_000008_increase_updated_at_precision_on_plant_reception_schedules_table.php`): la API acepta `expected_updated_at` en PATCH/notify/DELETE (concurrencia optimista, 409 si no coincide) y dos cambios en el mismo segundo deben distinguirse.
    - **Columnas sin uso desde la spec 010** (se conservan como historial, no se eliminan): `counter_proposed_date`, `counter_proposed_start_at`, `counter_proposed_end_at`, `counter_proposed_by`, `counter_proposed_at`, `counter_proposed_by_role`, `confirmed_by`, `confirmed_at`, `reschedule_reason`, `version_number`, `parent_schedule_id`. Mover la cita ya no crea filas nuevas (R2): el historial de horarios queda en `workflow_logs` (`process_type = PLANT_RECEPTION_SCHEDULE`, metadata `{from, to}`) y en la tabla de notificaciones. `proposed_by_role`/`proposed_by_user_id` siguen NOT NULL: las filas nuevas llevan `RECEPTION_COORDINATOR` y el actor. `dock_location_id` deja de aceptarse por la API (no hay muelles por ahora).
    - **`plant_reception_schedule_notifications`** (**nueva**, R3, FR-017): `id, uuid, tenant_organization_id FK organizations.id ON DELETE RESTRICT (la receptora; RESTRICT por la revisión de seguridad S3, para no borrar en silencio el historial), plant_reception_schedule_id FK plant_reception_schedules.id ON DELETE RESTRICT, kind VARCHAR(20) (SCHEDULED / CHANGED / CANCELLED), slot_start_at TIMESTAMPTZ, slot_end_at TIMESTAMPTZ, previous_start_at TIMESTAMPTZ NULL, previous_end_at TIMESTAMPTZ NULL, notified_by BIGINT NULL FK users.id ON DELETE SET NULL, notified_at TIMESTAMPTZ, is_migrated BOOLEAN NOT NULL DEFAULT false, created_at, updated_at`. INDEX `(plant_reception_schedule_id, notified_at)`. `kind`: SCHEDULED en el primer envío o un reenvío sin cambios; CHANGED si el horario difiere del último notificado; CANCELLED en la cancelación. `is_migrated` (decisión 17): entrada SCHEDULED "Migrada desde el flujo anterior (confirmada el …)" que la migración `2026_11_08_000007_add_migrated_notifications_to_plant_reception_schedules.php` crea para cada Programada vigente sin ningún envío (las migradas desde Confirmada), sin destinatarios, con `notified_by` NULL y `notified_at = COALESCE(confirmed_at, last_notified_at, updated_at)`, el mismo criterio que la 000006; esas citas quedan con `last_notified_by` NULL. Idempotente, recorrida con `chunkById`.
    - **`plant_reception_schedule_notification_recipients`** (**nueva**, R3/R4): `id, notification_id FK plant_reception_schedule_notifications.id ON DELETE CASCADE, email VARCHAR(255), user_id BIGINT NULL FK users.id ON DELETE SET NULL, source VARCHAR(20) (CREATOR / LOGISTICS / ADMIN / DRIVER / INTERMEDIARY), status VARCHAR(20) DEFAULT 'QUEUED' (QUEUED / SENT / FAILED), sent_at TIMESTAMPTZ NULL, failed_at TIMESTAMPTZ NULL, error VARCHAR(500) NULL, created_at, updated_at`. UNIQUE `(notification_id, lower(email))` (`prs_notification_recipients_email_unique`; **spec 012**: pasa a incluir `COALESCE(recipient_organization_id, 0)` y se agrega `recipient_organization_id` -- ver punto **22**). SENT lo marca un listener de `NotificationSent`; FAILED, el `failed()` de la notificación en cola. Solo los ven la receptora y el personal de EcoLink (correo enmascarado para la receptora).
    - **Destinatarios** (R4, decisiones 9, 10 y 14): la organización "Generadora" es la dueña de `unload_requests.origin_branch_id`. Reciben: `created_by` si es usuario activo del Generador; usuarios activos del Generador con rol `LOGÍSTICA` y con rol `ADMINISTRADOR`; `people.email` del conductor asignado (`transport_personnel_id`) si la persona está activa; en la cadena (`target_organization_id` distinto del dueño de la sede receptora), usuarios activos del Subgestor con rol `LOGÍSTICA`, `ADMINISTRADOR` u `OPERACIONES`. Sin repetidos (en minúsculas) ni correos de relleno (`sin-correo.invalid`). La zona horaria del correo es `organizations.timezone` de la receptora.
    - **API**: se **retiran** `POST plant-reception-schedules/{id}/counter-propose`, `/confirm` y `/reschedule`. Quedan `POST unload-requests/{id}/reception-schedule` (crea DRAFT), `PATCH plant-reception-schedules/{id}` (mueve), `DELETE plant-reception-schedules/{id}` (quita el DRAFT o cancela y notifica la SCHEDULED), `POST plant-reception-schedules/{id}/notify`, `GET plant-reception-schedules/{id}/notifications` y `GET plant-reception-schedules/branches` (sedes del selector del calendario).
    - **Permisos** (R12): se reutilizan `plant_reception_schedules.read`/`.manage`; el nombre visible de `.manage` pasa a «Programar y notificar citas de recepción en planta». Los roles no cambian.

22. **Spec 012 — Programación de recorridos de recolección** (2026-11-10, `specs/012-programacion-recorridos/data-model.md`, research R1–R17, decisiones del usuario D3/D4/D5/D9/D10). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_10_000001` a `000008` (000007 y 000008 son migraciones de datos, `down()` vacío). `transport_routes`, `transport_route_stops`, `transport_schedules`, `transport_schedule_items`, `vehicles` y `waste_service_requests` ya están actualizadas en sus bloques `CREATE TABLE`; los workflows y estados nuevos, en la nota encima de `waste_service_requests`. Aquí lo que solo vive en prosa:
    - **`unload_requests.transport_route_id`** `BIGINT NULL FK transport_routes.id ON DELETE SET NULL` -- UR creada por un recorrido (`transport_schedule_id` queda NULL en ellas). UNIQUE parcial `unload_requests_route_branch_active_unique (transport_route_id, receiving_branch_id) WHERE deleted_at IS NULL AND is_active = true AND transport_route_id IS NOT NULL` -- una UR activa por planta y recorrido (SC-006). **Spec 016 (migración 2026_11_15_000004, aclaraciones 22, 24 y 25)**: el UNIQUE se reemplaza por el INDEX no único `unload_requests_route_branch_active_index` (mismo filtro) más el TRIGGER `unload_requests_route_branch_open_unique` (con `pg_advisory_xact_lock` por recorrido y planta, SQLSTATE 23505): una sola UR **abierta** por planta y recorrido; las cerradas (`UnloadRequest::CLOSED_STATUSES`: REJECTED, EXTERNAL_CLOSED, RECEIVED, CANCELLED) pueden convivir con una abierta. No es índice parcial por estado porque el estado es FK a un catálogo por organización.
    - **`unload_requests.origin_branch_id` siempre NULL en las UR de recorrido** (D9, revisión de seguridad 2026-11-09): cada línea lleva su sede. La migración 000008 limpia las que se crearon con la sede del primer Generador.
    - **`unload_request_items`** -- columnas nuevas, todas NULL (R16, D4):
      - `transport_schedule_item_id BIGINT NULL FK transport_schedule_items.id ON DELETE SET NULL` -- trazabilidad por residuo; cantidades reales al Descargado.
      - `origin_branch_id BIGINT NULL FK branches.id ON DELETE RESTRICT` -- sede de recolección de la línea (denormalizada al crear, inmutable).
      - `generator_organization_id BIGINT NULL FK organizations.id ON DELETE RESTRICT` + INDEX `(unload_request_id, generator_organization_id)` e INDEX `(generator_organization_id)` -- Generador dueño de la línea: cada Generador ve solo lo suyo (D4). NULL en UR viejas (rige `origin_branch_id` de la cabecera).
    - **`plant_reception_schedule_notification_recipients.recipient_organization_id`** `BIGINT NULL FK organizations.id ON DELETE SET NULL` -- Generador para el que se armó el correo de la cita (personalizado, R16). El UNIQUE `prs_notification_recipients_email_unique` pasa a `(notification_id, lower(email), COALESCE(recipient_organization_id, 0))`: un mismo correo en dos Generadores recibe dos correos.
    - **Cita de recepción** al volver la UR a SUBMITTED o cancelarse (R17): `DRAFT` se anula sin correo (`is_active = false`); `SCHEDULED` pasa a `CANCELLED` con correo de cancelación a cada Generador incluido. La planta crea una cita nueva después de reaprobar.
    - Sin cambios: `manifest_unloads`, `manifest_loads` (R5).

23. **Spec 012b — Mapa de recorridos y ubicación de sedes** (2026-11-11, `specs/012b-mapa-recorridos/data-model.md`, research R1–R9). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_11_000001` a `000006`, todas aditivas. `branches`, `branch_location_batches` (nueva), `transport_route_stops` y `transport_routes` ya están actualizadas en sus bloques `CREATE TABLE`. Aquí lo que solo vive en prosa:
    - **Estado de la ubicación de la sede** (`branches.location_status`, FR-001 a FR-006):
      - `NONE` (sin ubicación) -> `PENDING` cuando el buscador da una sugerencia `FOUND` (individual o en lote); con `NOT_FOUND`/`FAILED` sigue en `NONE` y `location_suggestion_status` lo indica.
      - `NONE | PENDING` -> `CONFIRMED` solo cuando una persona confirma un punto (`latitude`/`longitude` + `location_confirmed_*`). **Ningún camino automático confirma** (FR-005, SC-006): el buscador y el lote solo escriben `suggested_*` y `location_suggestion_*`.
      - `CONFIRMED` -> `PENDING` al cambiar `address`/municipio/departamento/localidad (FR-004): `latitude`/`longitude` quedan como "ubicación anterior, no vigente" y se encola una sugerencia nueva.
      - **Solo lo `CONFIRMED` cuenta para km** (FR-003): un tramo es calculable si sus dos extremos están `CONFIRMED` y su origen no es `MANUAL`. Las sedes que faltan se devuelven en `missing_locations[]` (no se guardan).
      - **FR-006, opción B** (decisión del usuario 2026-11-09): confirma la organización dueña de la sede **o** la organización que programa el recorrido; quedan `location_confirmed_by` y `location_confirmed_by_organization_id`. **Si confirmó el dueño, prevalece**: con `CONFIRMED` y `location_confirmed_by_organization_id = organization_id`, la que programa recibe 409 `LOCATION_CONFIRMED_BY_OWNER` al confirmar o pedir sugerencia; el dueño siempre puede sobrescribir. La que programa nunca edita la dirección ni otros datos de la sede.
      - `location_version` es la concurrencia propia de la ubicación (`expected_location_version`, 409); no se cruza con la edición general de la sede. Las columnas `location_*`/`suggested_*` no van en `$fillable` (solo las escriben `BranchLocationService` y `BranchController::update()`).
      - `location_suggestion_precision` (migración 000006): `MUNICIPALITY` = solo el centro del municipio, sugerencia aproximada que la UI pide mover.
    - **Origen del km** (`transport_route_stops.leg_km_source`, `transport_routes.return_leg_km_source`, FR-008/FR-010): `CALCULATED` (lo escribe el job con el proveedor de rutas; trae duración, geometría polyline5 y firma) | `MANUAL` (lo escribe el usuario; sin duración ni geometría) | NULL (sin km o cálculo pendiente). Un tramo `CALCULATED` cuya firma (`sha256(proveedor|perfil|origen|destino)`, coordenadas a 6 decimales) cambia se vacía y se recalcula; uno `MANUAL` se conserva aunque cambie la firma. Backfill: los km de la spec 012 quedaron `MANUAL`. `km_is_partial = true` si falta algún `leg_km` de ida, o `return_leg_km` con la base `CONFIRMED` (FR-011).
    - **Estado del cálculo** (`transport_routes.km_calc_status`): `IDLE` -> `PENDING` (al guardar/confirmar/"Calcular km"; `km_calc_version = version`) -> `DONE` | `PARTIAL` | `UNAVAILABLE` | `QUOTA_EXCEEDED` | `NOT_CONFIGURED`. El job **no sube `version`** (R4) y descarta si `version <> km_calc_version`. No se despacha en `FIN`/`CANC`.
    - **`transport_routes.branch_location_changed_at`** (migración 000005, M3 de la revisión de seguridad 2026-11-10): OTRA organización cambió la ubicación de una sede del recorrido y eso recalculó sus km sin subir la versión; el detalle lo muestra como aviso `BRANCH_LOCATION_CHANGED`.
    - **Colas** (`backend/compose.yaml`, research R4, B1 2026-11-10): `queue:work --queue=geo-routing,geo-geocode,default`. `geo-routing` = km de recorridos (`CalculateRouteKmJob`), con prioridad; `geo-geocode` = sugerencias de ubicación individuales y por lote (`SuggestBranchLocationJob`, `SuggestBranchLocationsJob`), con el throttle global de 1 consulta/s de Nominatim. El `data-model.md` todavía dice una sola cola `geo`: manda el código.
    - **Caché sin tablas** (store por defecto): claves `geo:nominatim:*` y `geo:ors:quota_exceeded`; ver `data-model.md`.
    - Gaps que siguen: `municipalities` sin coordenadas; `addresses` (RN-BRA-022) sigue sin existir (D-P01).

24. **Spec 013 — Manifiesto de cargue en PDF firmado** (2026-11-12, `specs/013-manifiesto-cargue-pdf/data-model.md`, research R1–R10, decisiones P1–P12 y cuarta/quinta ronda del `plan.md`). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_12_000001` a `000007`, todas aditivas. `manifest_loads` y las tablas nuevas `manifest_load_signatures`, `manifest_load_deliveries`, `manifest_load_delivery_recipients` y `document_sequences` ya están en sus bloques `CREATE TABLE`. Aquí lo que solo vive en prosa:
    - **`manifest_statuses`**: valor nuevo `VOIDED` "Anulado" (sort_order 9, final; amplía D-MAN-01 de 8 a 9). Workflow `MANIFEST_LOAD`: transiciones automáticas y sin rol `DRAFT|GENERATED|PARTIALLY_SIGNED|SIGNED|IN_TRANSIT -> VOIDED` (RN-195, FR-012). Las dispara solo `ManifestLoadIssuer` (corregir cantidades o cancelar la recolección). `Cancelled` queda para el flujo viejo antes de firmar; en un recorrido no se cancela a mano ni pasa a `IN_TRANSIT` (P2, P11).
    - **Ciclo**: en un recorrido el manifiesto nace `GENERATED` al marcar "Recogido", con las cantidades reales y solo las líneas mayores que 0 (FR-001). En el flujo viejo nace en `DRAFT` con las cantidades programadas (FR-003, P12). La primera firma lo pasa a `PARTIALLY_SIGNED`; la segunda, a `SIGNED`, y en la misma transacción se fijan `document_hash`, el PDF (`pdf_file_id`, `pdf_sha256`), `signed_at` y `retention_until`. Corregir cantidades anula el vigente y crea uno nuevo enlazado con `replaced_by_manifest_load_id`.
    - **RN-193**: `unload` de un recorrido se rechaza mientras alguna recolección `COLLECTED` de ese descargue no tenga su manifiesto activo `SIGNED` o `IN_TRANSIT`.
    - **`files`**: `entity_type` nuevo `MANIFEST_LOAD` con categorías `MANIFEST_PDF` y `SIGNATURE`, en el disco `manifests` (`MANIFEST_DISK`; en producción la app no arranca si no es `s3`). `FileController` no sube ni borra archivos `MANIFEST_LOAD` y nunca sirve una `SIGNATURE`. `files.expires_at` no se usa: la conservación vive en `manifest_loads.retention_until`.
    - **Inmutabilidad (RN-MAN-017, RN-MAN-019, RN-MAN-022, SC-006)**: tres triggers. `manifest_loads_immutable_documents` protege el documento, las huellas, `signed_at` y `retention_until` y no deja borrar un manifiesto firmado. `manifest_load_signatures_append_only` impide UPDATE y DELETE de firmas. `manifest_load_deliveries_no_delete` impide borrar envíos y destinatarios.
    - **D-MAN-03 sin cambio**: con el consecutivo `MAN-{año}-{NNNNNN}` dos transportadoras pueden tener el mismo número; es único por organización, no global.
    - Gaps que siguen: `notification_deliveries` (punto 82) sigue **sin construir**; los envíos del manifiesto viven en sus propias tablas, como en la spec 010. Deuda de despliegue: versionado y Object Lock del bucket S3.

25. **Spec 019 — Conciliación de pesos de descargue** (2026-11-22, `specs/019-conciliacion-pesos/data-model.md`, research R1–R12, CU-073, D-WF-06, D-RCP-03). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_22_000001` a `000003`, todas aditivas. `conciliation_statuses` y `conciliation_proposals` (nuevas) y `conciliations` (reemplaza el DDL documentado) ya están en sus bloques `CREATE TABLE`. Aquí lo que solo vive en prosa:
    - **Desvíos aprobados del DDL documentado de `conciliations`** (research R1/R2, spec 019, 2026-11-22): una conciliación **por grupo** tratamiento + gestor (`unload_reception_group_id` UNIQUE) con referencias explícitas a `unload_receptions`, `transport_routes` y `manifest_unloads` (opcional). `requesting_organization_id`/`counterpart_organization_id` -> `carrier_organization_id`, `receiving_organization_id`, `opened_by_organization_id` y `awaiting_organization_id` (partes fijas, turno alterno). `reason`/`description` pasan a cada propuesta (`conciliation_proposals.reason TEXT NOT NULL`). `status VARCHAR` -> `conciliation_status_id` FK `conciliation_statuses` (D-WF-06). `agreed_quantity NOT NULL DEFAULT 0` -> `agreed_quantity_kg NULL` (distingue un 0 acordado de "sin acordar"). `reference_number` UNIQUE global -> UNIQUE (`tenant_organization_id`, `reference_number`). Se eliminan `disputed_quantity`, `allows_certificate_generation` (lo decide la spec de certificados), `transport_schedule_id`, `manifest_load_id` (la trazabilidad a residuos la da `unload_reception_group_items`), `is_active`, `deleted_at`, `metadata` (no se borra ni se desactiva) y `counterpart_user_id` (-> `agreed_by_user_id` + `agreed_by_organization_id`). **`conciliation_items` no se crea**: es por residuo y pertenece a la distribución de pesos (spec siguiente).
    - **Estado (R2, decisión del usuario 2026-11-22)**: motor de Workflow genérico, `entity_type = CONCILIATION`. Solo dos estados: `OPEN` "Abierta" (inicial) y `AGREED` "Acordada" (final); los demás de Notion no se cargan, las contrapropuestas cambian el turno, no el estado. Workflow de sistema `CONCILIATION` (`ConciliationStatusSeeder` + `ConciliationWorkflowSeeder`, en `DatabaseSeeder`; **correr al desplegar**): una transición `OPEN -> AGREED` (ADMINISTRADOR, LOGÍSTICA, OPERACIONES) y el `workflow_entity_bindings` (`conciliations`, `conciliation_status_id`, `conciliation_statuses`). Flujo único: `CONCILIATION` está en `CLONE_UNSUPPORTED_ENTITY_TYPES` (una parte no define qué roles de la otra aceptan). Un CHECK no puede leer el código del catálogo, así que la invariante va sobre `agreed_at`/`awaiting_organization_id`. En SINGLE_PARTY se inserta `OPEN` y se acuerda en la misma transacción.
    - **Número**: `CNC-{año}-{000001}` por organización transportadora (`document_sequences`, `sequence_code = CONCILIATION`, R6).
    - **`files`**: `entity_type` nuevo `CONCILIATION_PROPOSAL` con categoría `CONCILIATION_EVIDENCE` (R7): PDF/JPG/PNG/WEBP hasta 10 MB, hasta 5 por propuesta (mínimo 1 en SINGLE_PARTY), sin chequeo de hash duplicado. Se suben en la misma petición multipart que la propuesta; `POST /files` no los acepta (`ENTITY_FILE_CATEGORIES['CONCILIATION_PROPOSAL'] = []`); la descarga usa `GET files/{file}/download` con `ConciliationProposalPolicy::view`.
26. **Spec 020 — Distribución de pesos de descargue** (2026-11-23/24, `specs/020-distribucion-pesos/data-model.md`, research R1–R13, CU-073.8, D-WF-06, Clarification 15/19/21, FR-001 a FR-026). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_23_000001` a `000005` (tablas nuevas) y `2026_11_24_000001` (anulación), todas aditivas. `weight_distribution_statuses`, `weight_distributions`, `weight_distribution_groups`, `weight_distribution_lines` y `weight_distribution_imports` (nuevas) ya están en sus bloques `CREATE TABLE`, con el estado final tras todas las migraciones. Ninguna columna nueva en tablas existentes. Aquí lo que solo vive en prosa:
    - **Desvío aprobado: `conciliation_items` no se crea** (research R1): su DDL es por residuo y exige `conciliation_id`, pero los grupos dentro de tolerancia no tienen conciliación. Las líneas (`weight_distribution_lines`) cuelgan de `unload_reception_group_items` y las bases (`weight_distribution_groups`) de `unload_reception_groups`. `unload_reception_group_items.unloaded_weight_kg` (estimado de la 015) no se toca. Generador, sede y residuo de cada línea se denormalizan al crear por la cadena `unload_reception_group_items.transport_schedule_item_id` -> `transport_schedule_items.waste_service_request_item_id` -> `waste_service_request_items.service_request_id` -> `waste_service_requests.organization_id`/`branch_id`; `waste_id = transport_schedule_items.waste_id` (el servicio que solicitó el generador, Clarification 15). Cantidades en kg `DECIMAL(18,3)`, calculadas en gramos enteros (bcmath); la sugerencia es por mayor resto (R5).
    - **Estado (R2, R13, D-WF-06)**: motor de Workflow genérico, `entity_type = WEIGHT_DISTRIBUTION` (nuevo en `Workflow::ENTITY_TYPES`; la BD no tiene CHECK). Tres estados en `weight_distribution_statuses`: `DRAFT` "Borrador" (inicial), `CONFIRMED` "Confirmada" (**no final** desde la anulación) y `ANNULLED` "Anulada" (final). "Por distribuir" / "En borrador" no son estados: son DRAFT con `draft_saved_at` NULL o fijado. Workflow de sistema `WEIGHT_DISTRIBUTION` v1 PUBLISHED (`WeightDistributionStatusSeeder` + `WeightDistributionWorkflowSeeder`, en `DatabaseSeeder`): transiciones `DRAFT -> CONFIRMED` y `CONFIRMED -> ANNULLED`, ambas humanas con ADMINISTRADOR, LOGÍSTICA y OPERACIONES, y el `workflow_entity_bindings` (`weight_distributions`, `weight_distribution_status_id`, `weight_distribution_statuses`). Guardar borradores no es transición. **Flujo único**: `WEIGHT_DISTRIBUTION` está en `CLONE_UNSUPPORTED_ENTITY_TYPES` (igual que CONCILIATION) y el servicio resuelve siempre el workflow de sistema. Un CHECK no puede leer el código del catálogo, así que "`confirmed_at` va con CONFIRMED" lo verifica el servicio.
    - **Modo (R3, Clarification 19)**, en `weight_distributions.mode`, deducido al crear: `SUBGESTOR` si la transportadora (`unload_receptions.tenant_organization_id`) tiene el rol de negocio SUBGESTOR activo, es distinta de la receptora y alguna línea tiene un generador distinto de ella; `AUTOMATIC` en los demás casos (autotransporte, gestor que recoge, transportador sin rol Subgestor). La AUTOMATIC se inserta DRAFT y se confirma en la misma transacción por `transitionAsSystem()` (sin revisión de rol, sin `confirmed_by_user_id`; `workflow_logs.source = 'system'` con `user_id` = quien disparó el cierre/acuerdo); en BD, CHECK `confirmed_by_user_id IS NULL OR mode = 'SUBGESTOR'`.
    - **Anulación (R13, Clarification 21, FR-025; migración `2026_11_24_000001`)**: transición `CONFIRMED -> ANNULLED` con motivo obligatorio (`annulment_reason`, 1–2000) y `expected_version`. La fila conserva sus valores. El UNIQUE de `unload_reception_id` pasa a **UNIQUE parcial sobre la vigente** (`weight_distributions_current_reception_unique ... WHERE annulled_at IS NULL`) y los UNIQUE de grupos y líneas pasan a ser por distribución (`(weight_distribution_id, unload_reception_group_id)` y `(weight_distribution_id, unload_reception_group_item_id)`), porque la nueva reutiliza los mismos grupos y líneas de la 015. Tras el commit se despacha `PrepareWeightDistribution`: Readiness crea la nueva con el **modo vigente** y fija una sola vez `replaced_by_distribution_id` en la anulada. El trigger `weight_distributions_frozen` (reescrito) solo permite: un borrador sin anular/enlazar/ANNULLED; sobre una confirmada, (a) el UPDATE que la anula una vez cambiando solo estado, `annulled_*`, `annulment_reason`, `version`, `updated_at`; (b) después, fijar una vez `replaced_by_distribution_id` con una del mismo descargue. Líneas y grupos siguen congelados (`weight_distribution_lines_frozen` mira `confirmed_at`, que la anulada conserva). Rollback falla si ya hay anuladas. Desde la spec 021 (ECO-441), la anulación se rechaza con 422 `CERTIFIED` si la distribución respalda un certificado emitido vigente (servicio + trigger `weight_distributions_not_certified`); ver punto 27.
    - **Permisos** (`PermissionSeeder`, `RolePermissionSeeder`): `weight_distributions.read` (prioridad 1), `weight_distributions.manage` (prioridad 2) y `weight_distributions.annul` (prioridad 3), para ADMINISTRADOR, LOGÍSTICA y OPERACIONES. `WeightDistributionPolicy` exige además ser la transportadora (la receptora solo consulta si la recepción es PLATFORM; staff con `read`) y, para gestionar, modo SUBGESTOR, estado DRAFT y un rol de la transición.
    - **Base certificable (FR-022)**: las líneas (`weight_distribution_lines.quantity_kg`) de la distribución **CONFIRMED no anulada** del descargue. Al confirmar (servicio): ninguna `quantity_kg` NULL y, por grupo, Σ `quantity_kg` = `weight_distribution_groups.base_kg` (base `AGREED` = cantidad acordada de la conciliación de la 019, o `SCALE` = peso de báscula de la 015).
    - **Correr al desplegar**: `WeightDistributionStatusSeeder` y `WeightDistributionWorkflowSeeder` (el primero corrige con `updateOrCreate` el `is_final` de CONFIRMED en bases ya sembradas), los permisos (`PermissionSeeder`, `RolePermissionSeeder`) y, después de los seeders, `php artisan weight-distributions:backfill --actor=<user id>` (obligatorio el actor; idempotente; prepara las distribuciones de las recepciones CLOSED sin distribución, R12).
27. **Spec 021 — Certificados de tratamiento y disposición** (2026-11-25, `specs/021-certificados/data-model.md`, research R1–R14, D-WF-06, D-CER-04, D-CER-05, ECO-441). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_25_000001` a `000007` (tablas nuevas), `000008` (`document_sequences` y trigger en `weight_distributions`) y `000009` (trigger de emisión, revisión de seguridad T042 H1), todas aditivas. `certificate_statuses` y `certificates` (reemplazan el DDL documentado) y `certificate_items`, `certificate_item_sources`, `certificate_delivery_events`, `certificate_downloads`, `certificate_verifications` y `third_party_certificates` (nuevas) ya están en sus bloques `CREATE TABLE`, con el estado final tras todas las migraciones. Ninguna columna nueva en tablas existentes. Aquí lo que solo vive en prosa:
    - **Desvío aprobado del DDL documentado de `certificates`** (research R1, Clarifications 1 y 5): **sin `waste_treatment_execution_id`** (el módulo Tratamientos no existe). Un certificado **por solicitud de servicio y gestor emisor**: ancla `service_request_id` + `gestor_organization_id` (`tenant_organization_id` = gestor emisor), con UNIQUE parcial `certificates_current_unique ... WHERE is_current` (FR-003). Sus residuos van en `certificate_items` (uno por `waste_id`) y cada residuo se enlaza a las `weight_distribution_lines` confirmadas que suma (`certificate_item_sources`, con el `waste_service_request_item_id`). Se eliminan `file_id` (-> `pdf_file_id` + `signature_file_id`), `certificate_type`, `title`, `description`, `parent_certificate_id`, `is_current_version` (-> `is_current`), `is_signed`/`signed_at`/`digital_signature_hash` (-> `signed_by_user_id`, `signer_*`, `signature_sha256`, `signed_content_hash`, `pdf_sha256`, `signed_ip`, `signed_user_agent`), `delivered_*`/`acknowledged_at` (-> `delivery_status` + `made_available_*` + `certificate_delivery_events`), `is_revoked` (-> `revoked_at`/`revoked_by_user_id`), `observations`, `is_active`, `metadata` y `deleted_at` (no se desactiva; solo se borra un borrador). `issued_at NOT NULL DEFAULT now()` -> NULL hasta emitir; `certificate_code VARCHAR(100) NOT NULL` -> `VARCHAR(20) NULL`. CER-30 queda resuelto con "revoke" (`certificates.revoke`).
    - **Desvío aprobado de `certificate_statuses`** (data-model §0, R6): no usa la variante documentada `system_code/display_name/sequence_order/is_*_status/...` (CER-20) sino la forma de `weight_distribution_statuses` (`code/name/sort_order/is_initial/is_final`, catálogo BASE bajo la organización plataforma, UNIQUE (`tenant_organization_id`, `code`)). El hallazgo D-S15 (punto de Solicitudes) que la cita como ejemplo de la variante (b) queda desactualizado para esta tabla.
    - **Estado (R6, D-WF-06)**: motor de Workflow genérico, `entity_type = CERTIFICATE` (ya estaba en `Workflow::ENTITY_TYPES`). Tres estados: `DRAFT` "Borrador" (inicial), `ISSUED` "Emitido" y `REVOKED` "Revocado" (final). "Vencido" no es estado (`expires_at < now()`). Workflow de sistema `CERTIFICATE` v1 PUBLISHED (`CertificateStatusSeeder` + `CertificateWorkflowSeeder`, en `DatabaseSeeder`): transiciones humanas `DRAFT -> ISSUED` (firmar y emitir: ADMINISTRADOR, OPERACIONES y TECNICO_AMBIENTAL; Clarification 9, FR-007) e `ISSUED -> REVOKED` (ADMINISTRADOR; Clarification 18, FR-020, D-CER-04), y el `workflow_entity_bindings` (`certificates`, `certificate_status_id`, `certificate_statuses`). El ADMINISTRADOR de EcoLink pasa la misma transición; `CertificatePolicy` decide el alcance (el del gestor emisor revoca lo suyo, el de EcoLink cualquiera), sin la columna `requires_platform_tenant` del DDL documentado. **Flujo único**: `CERTIFICATE` está en `CLONE_UNSUPPORTED_ENTITY_TYPES` (como CONCILIATION y WEIGHT_DISTRIBUTION) y el servicio resuelve siempre el workflow de sistema. Guardar el borrador y la entrega no son transiciones.
    - **Versiones (R6)**: al revocar, `is_current` pasa a false y se prepara un nuevo DRAFT con `replaces_certificate_id` y `version_number + 1`. Al anular una distribución, el borrador ligado (sin número ni PDF) se **borra** en la misma transacción (auditoría `CERTIFICATE_DRAFT_DISCARDED`) y se regenera con la nueva.
    - **Entrega fuera del motor (Clarification 7)**: `certificates.delivery_status` ∈ `AVAILABLE`, `PENDING_ENABLEMENT`, `RETAINED`, `CORRECTION_REQUESTED` (NULL en borrador). Sin Subgestor, al emitir pasa a AVAILABLE; con Subgestor, a PENDING_ENABLEMENT, y sus acciones (habilitar, retener, pedir corrección) y la respuesta del gestor quedan en `certificate_delivery_events` (FR-014, FR-015).
    - **Numeración global (R7, FR-008, Clarification 11)**: `CER-{año}-{000001}` con `DocumentSequence::next(<organización plataforma>, 'CERTIFICATE', <año America/Bogota>)` dentro de la transacción de emisión; una sola serie para todos los gestores. El CHECK de `document_sequences.sequence_code` admite `CERTIFICATE` (migración `000008`). Un fallo al renderizar revierte la emisión y no consume número.
    - **Token de verificación (R9)**: 32 bytes aleatorios en base64url, impreso en el QR con la URL `{FRONTEND_URL}/verificar/{token}`. En la base, `verification_token_hash = sha256(token)` (UNIQUE, para buscar) y `verification_token_encrypted` (cifrado con la clave de la aplicación, solo para el enlace "Ver la versión vigente" de un certificado reemplazado). Ruta pública `GET /api/public/certificates/verify/{token}` fuera de `auth:sanctum`, limitador `certificate-verify` por IP (30/min y 300/h, solo en caché); cada consulta queda en `certificate_verifications` **sin IP ni user agent** (Clarification 17, RN-CER-028).
    - **Triggers**: inmutabilidad de lo emitido (`certificates_immutable`, `certificates_no_delete_issued`, `certificate_items_frozen`, `certificate_item_sources_frozen`; FR-009, D-CER-05); solo inserción en `certificate_delivery_events`, `certificate_downloads` y `certificate_verifications`; `third_party_certificates_guard`. **ECO-441** (R13, FR-022, migración `000008`): `weight_distributions_not_certified` (BEFORE UPDATE en `weight_distributions`) impide anular una distribución cuyas líneas están en `certificate_item_sources` de un certificado con `issued_at` y sin `revoked_at`; con solo un borrador, la anulación sigue. Defensa en profundidad de `WeightDistributionService::assertNotCertified()` (422 `CERTIFIED`). **`certificates_issue_requires_confirmed_sources`** (migración `000009`): al emitir, rechaza si alguna fuente pertenece a una distribución sin confirmar, anulada o fuera de CONFIRMED (defensa de `CertificateService::issue()`, `SOURCES_NOT_CONFIRMED`). Ambos leen `annulled_at` por `to_jsonb` porque el rollback de `2026_11_24_000001` quita la columna.
    - **`files`**: `entity_type` nuevo `CERTIFICATE` (disco `manifests`) con categorías `CERTIFICATE_PDF` y `SIGNATURE`; `entity_type` y categoría `THIRD_PARTY_CERTIFICATE` para el PDF del gestor externo (≤ 10 MB), que `FileController` no sirve: se descarga por `ThirdPartyCertificateController`. Cada descarga del PDF propio queda en `certificate_downloads` (FR-019, RN-136).
    - **Retención 5 años (FR-030)**: `expires_at = retain_until = issued_at + 5 años` (servicio); `certificates_no_delete_issued` impide borrar un emitido. RTX-003 sigue pendiente para manifiestos; no aplica aquí.
    - **Permisos** (`PermissionSeeder`, `RolePermissionSeeder`; research R10, Clarification 20, FR-028; cierra CER-28): `certificates.read` (prioridad 1), `certificates.manage` (prioridad 2) y `certificates.revoke` (prioridad 3). ADMINISTRADOR los tres; LOGÍSTICA, OPERACIONES y TECNICO_AMBIENTAL `read` y `manage` (sin `revoke`). `CertificatePolicy` exige además la perspectiva (gestor emisor, Subgestor, generador o su matriz solo lectura, staff); firmar lo restringe el motor (DRAFT -> ISSUED) y revocar, ISSUED -> REVOKED.
    - **Correr al desplegar**: las migraciones `2026_11_25_000001` a `000009`; `CertificateStatusSeeder` y `CertificateWorkflowSeeder`; los permisos (`PermissionSeeder`, `RolePermissionSeeder`); después de los seeders, `php artisan certificates:backfill --actor=<user id>` (obligatorio el actor; idempotente; prepara los borradores de los pares solicitud + gestor con distribuciones confirmadas, R14). En producción `FRONTEND_URL` debe ser una URL **https** pública (la app no arranca si no: es el enlace del QR de los certificados firmados).

28. **Spec 022 — Bandeja de notificaciones** (2026-11-26, `specs/022-bandeja-notificaciones/data-model.md`, research R1–R7, CU-055–058, RN-NOT-004/029/037/041/047, Clarifications 3 y 20, FR-001 a FR-017). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_26_000001` (`notification_events`), `000002` (`inbox_notifications`) y `000003` (endurece el CHECK de `href`, revisión de seguridad T022 H5), todas aditivas. `notification_events` (reemplaza el diseño del punto 10) e `inbox_notifications` (nueva) ya están en sus bloques `CREATE TABLE`, con el estado final tras todas las migraciones. Ninguna columna nueva en tablas existentes. Aquí lo que solo vive en prosa:
    - **Extensión declarada del canon** (decisión del usuario, Trazabilidad de la spec): RN-NOT-004/029 y CU-055.5 ("Notificación Interna (próximamente)") dejaban el canal interno fuera del MVP, solo correo. La spec 022 lo agrega como bandeja por usuario. El correo no cambia; la bandeja se escribe además, y un fallo de la bandeja no afecta la acción ni el correo (FR-004).
    - **`notification_events` (R1)**: catálogo de **tipos de aviso** con la forma canónica del punto 10 (`code` UNIQUE, `name`, `category` = módulo, `criticality`, `is_active`) más `permission_code` (permiso sugerido del tipo), `entity_type` (para el enlace) y `default_title`/`default_body` con variables `{…}`. Desvío: sin `tenant_organization_id`, `is_system`, `description`, `exposed_variables` ni `conditions`. Es la base de la spec 023, que le colgará `notification_templates.notification_event_id` sin migrar datos. **36 tipos** en `NotificationEventSeeder` (en `DatabaseSeeder`; idempotente, `updateOrCreate` por `code`), todos `criticality = NORMAL` hasta que la spec 024 decida cuáles son críticos; categorías `service_requests`, `logistics`, `wastes`, `relationships`, `conciliation`, `weight_distribution`, `certificates` y `reception`. Los textos solo llevan códigos o números del elemento, nombres de organizaciones, de residuos y de tratamientos (FR-002, RN-NOT-047, Clarification 16): nunca nombres de personas, notas, motivos, sedes ni placas. Desde la 023 los textos serán administrables y el seeder deberá dejar de sobrescribirlos. Origen, destinatarios, permiso, `event_key` y `href` de cada tipo: `data-model.md` §3.
    - **`inbox_notifications` (R1)**: una fila por **usuario y evento**, con `title`/`body` ya renderizados. **No es** la tabla `notifications` del canon (registro de envíos QUEUED/SENT con plantilla obligatoria, punto 10), que queda para la spec 024, ni la del canal `database` de Laravel. Sin `updated_at`: solo cambian `read_at` y `archived_at`; archivada implica leída (CHECK, FR-011).
    - **Idempotencia (R3, FR-003)**: UNIQUE (`event_key`, `user_id`). `InboxNotifier` resuelve los usuarios y despacha `WriteInboxNotifications` (cola `default`, `afterCommit`, 3 intentos), que inserta en lote con `INSERT … ON CONFLICT (event_key, user_id) DO NOTHING`. La clave es determinista por elemento y versión (p. ej. `certificate.available:{uuid}:v{version_number}`); donde el elemento no tiene versión natural, `{código}:{elemento}:{sha1 del contenido}:{segundo del envío}`, armada antes de encolar.
    - **Revisión de permiso al leer (R4, FR-008, FR-016, Clarification 3)**: `inbox_notifications.permission_code` guarda el permiso que pasó el punto de disparo (no necesariamente el `permission_code` sugerido del tipo). Toda consulta filtra por `user_id` = actor, `tenant_organization_id` = organización actual del actor y (`permission_code IS NULL` o el permiso está entre los vigentes del actor, por `user_roles -> role_permissions -> permissions`). Una ajena o invisible responde 404 idéntico; retirar el permiso oculta la notificación y devolverlo la vuelve a mostrar.
    - **Enlace (R5)**: `href` relativo de la web (p. ej. `/admin/certificates/{uuid}`). CHECK en BD: empieza por `/`, no por `//` y, desde la migración `000003`, sin `\` ni caracteres de control (mismo criterio que `InboxMessage::isSafeHref()`).
    - **Depuración diaria (R7, FR-015, Clarification 20)**: `php artisan notifications:prune-inbox` (`Schedule::command(...)->daily()` en `routes/console.php`) borra por lotes las **leídas o archivadas** con `GREATEST(read_at, archived_at)` de más de **30 días**, las **no leídas** creadas hace más de **180 días** y todas las de usuarios **desactivados** (`users.is_active = false`) o **borrados** (`users.deleted_at`). El research R7 dejaba intactas las no leídas; lo cambió la Clarification 20 (T022 H4). El borrado físico de un usuario ya las elimina por `ON DELETE CASCADE`.
    - **Correr al desplegar**: las migraciones `2026_11_26_000001` a `000003`; `NotificationEventSeeder`; el **scheduler** activo en producción (sin él no corre `notifications:prune-inbox`); reiniciar los workers (`queue:restart`) y drenar o vaciar antes la cola, porque cambió la firma de eventos que se procesan en cola (p. ej. `CertificateCorrectionRequested`/`CertificateCorrectionAnswered` llevan ahora `deliveryEventId`).

29. **Spec 023 — Administración de la bandeja de notificaciones** (2026-11-26, `specs/023-plantillas-notificaciones/data-model.md`, research R1–R9, CU-055/056, RN-NOT-023/027/036/037/047/051/100, Clarifications 1–23). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_27_000001` (columnas `exposed_variables`, `recipient_mode` y CHECK crítico⇒activo en `notification_events`, críticos iniciales), `000002` (`notification_templates` + v1 por aviso con el texto actual), `000003` (`notification_template_recipients`, `notification_template_versions` + versión `MIGRATION`, triggers) y `000004` (`inbox_notifications.is_test`). Bloques `CREATE TABLE` actualizados. En prosa:
    - **Desvío del canon (punto 10), confirmado por el usuario (Clarification 14)**: solo se administra la **bandeja**; los correos se quedan en código porque llevan HTML, adjuntos e imágenes. Por eso `notification_templates` no tiene `tenant_organization_id`, `is_system`, `code`, `subject`, `additional_recipients`, `variable_defaults`, `metadata` ni `deleted_at`: es **una fila vigente por aviso y canal** (`channel` CHECK = `IN_APP`) con `title`/`body`/`version`; plantillas globales (Clarification 1). `notification_template_recipients` es una tabla puente con PK compuesta (sin `id` propio) que guarda roles de sistema. `notification_template_channels` no se construye. Si algún día se administra el correo, se agrega `channel = 'EMAIL'` al CHECK y las columnas que falten.
    - **Críticos iniciales (7)**: `certificate.available`, `certificate.pending_enablement`, `conciliation.awaiting_response`, `weight_distribution.pending`, `manifest_load.signed`, `reception.scheduled` y `relationship.created` (este último por la revisión de seguridad). 23 avisos `ORGANIZATION_PERMISSION` y 13 `FIXED`.
    - **Render (R3)**: `TemplateRenderer` arma la plantilla vigente en una sola pasada; si un texto **editado** falla (variable retirada, parámetro faltante, vacío o largo) usa `default_title`/`default_body` y registra `NOTIFICATION_TEMPLATE_RENDER_FAILED`. Un texto sin editar que pasa el largo se recorta como en la 022, sin registro.
    - **Roles (R5)**: filtran solo la bandeja (`InboxNotifier::deliverToOrganization`), por intersección con los usuarios con el permiso; si nadie cumple, todos los del permiso. El correo no cambia.
    - **Texto (regla `App\Rules\InboxPlainText`)**: texto plano UTF-8 sin URLs, correos ni dominios, sin caracteres de control ni bidi (revisión de seguridad M2/B1/B2).
    - **Correr al desplegar**: las migraciones `2026_11_27_000001` a `000004`; `PermissionSeeder`, `RolePermissionSeeder` (permisos `notifications.templates.read`/`.manage`, solo ADMINISTRADOR; la policy exige además staff) y `NotificationEventSeeder` (corrige `recipient_mode` y variables tras la migración); `queue:restart`.

30. **Spec 024 — Historial de correos con evidencia** (2026-11-26, `specs/024-historial-correos/data-model.md`, research R1–R8, CU-058, RN-NOT-128–172, RN-178/180, Clarifications 1–13). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_28_000001` (`notifications`) y `000002` (`notification_deliveries`). Bloques `CREATE TABLE` agregados. En prosa:
    - **Desvío del canon (punto 10)**: `notifications` es solo el historial de **correos** (`channel` = `EMAIL`), sin `notification_template_id` (el correo no tiene plantillas administrables, spec 023), sin `tenant_organization_id` (consulta solo el staff) y con `mail_type`, `category`, `recipient_kind`, `html_body`, `attachments`, `mail_key` y `notification_send_id`. `notification_deliveries` sin `raw_provider_payload` ni eventos OPENED/BOUNCED (sin proveedor definido, Clarification 3). `notification_preferences` no se construye (Clarification 1). La bandeja sigue en `inbox_notifications` (punto 28).
    - **Captura**: listeners globales (`app/Listeners/MailHistory/`: `NotificationSending`, `MessageSending`, `MessageSent`, `NotificationFailed`); cabecera `X-EcoLink-Mail-Id` aleatoria por mensaje; `notifications:close-stale-mail` cada 15 min cierra intentos sin confirmación y entradas en cola de más de 60 min. Nunca rompe un envío.
    - **Secretos**: las notificaciones de cuenta implementan `MasksMailHistory`; un test de arquitectura exige que toda notificación implemente `InboxNotification` o `MasksMailHistory`. `PasswordRecoveryCodeNotification` es `ShouldBeEncrypted`.
    - **Retención (Clarifications 9 y 13)**: `notifications:prune-mail-history` diario: `html_body` a NULL a los 90 días; filas y evidencia a los 12 meses (RTX-003 sigue abierta para documentos regulatorios).
    - **Seguridad**: eventos `MAIL_HISTORY_VIEWED`, `MAIL_RESENT`, `MAIL_HISTORY_EXPORTED`. Permisos `notifications.history.read` / `.resend` / `.export` solo ADMINISTRADOR + staff.
    - **Correr al desplegar**: migraciones `2026_11_28_000001`–`000002`; `PermissionSeeder`, `RolePermissionSeeder`; scheduler activo; `queue:restart` (la recuperación de contraseña ahora viaja cifrada).

31. **Spec 025 — Registro de tratamientos del gestor** (2026-11-27, `specs/025-registro-tratamientos/data-model.md`, research R1–R6, CU-039/040, RN-TRT-015–039, RN-067, RN-128, RN-199, Clarifications 1–15). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_29_000001`–`000007`. Tablas reales (forma final):
    - `treatments.requires_evidence` BOOLEAN NOT NULL DEFAULT false (catálogo global, staff-only).
    - `treatment_execution_statuses` (catálogo del motor: PENDING, IN_PROGRESS, FINALIZED, CANCELLED).
    - `waste_treatment_executions`: id, uuid, code VARCHAR(20) (`TRT-AAAA-000001`, secuencia `TREATMENT_EXECUTION` por gestor; UNIQUE (organization_id, code)), organization_id (gestor), branch_id, treatment_id, branch_treatment_id, treatment_execution_status_id, started_on/finished_on DATE, method_applied VARCHAR(200), observations TEXT, responsible_user_id, cancellation_reason VARCHAR(500), version, created_by, finalized_by/at, cancelled_by/at, timestamps. CHECKs: fin ≥ inicio; finalizado ⇒ fechas y finalized_by; anulado ⇒ motivo no vacío; no ambos; version ≥ 1.
    - `waste_treatment_execution_inputs`: execution_id, **weight_distribution_line_id** (no `manifest_unload_items` como el diseño: en el flujo de recorridos no se llena), quantity_kg NUMERIC ≥ 0; UNIQUE (execution, línea).
    - `waste_treatment_outputs`: kind SUBPRODUCT|RESULTING_WASTE, description VARCHAR(300), quantity > 0, measurement_unit_id, destination VARCHAR(300) (registro descriptivo; no crea `wastes`).
    - `waste_treatment_execution_files` (evidencias; UNIQUE file_id; `files.entity_type = TREATMENT_EXECUTION`).
    - `waste_treatment_balance_closures`: línea UNIQUE, organization_id, quantity_kg > 0, justification VARCHAR(500), closed_by; solo inserción; exige un tratamiento finalizado del mismo gestor sobre la línea.
    - **Triggers**: `waste_treatment_executions_guard`/`_consistency` (finalizado y anulado inmutables, sin borrado; sede y habilitación de la misma organización; organización, sede, tratamiento y habilitación no cambian), `_inputs_frozen`/`_inputs_confirmed_line` (línea de distribución CONFIRMED, recepción PLATFORM del mismo gestor; Σ finalizado + cerrado ≤ distribuido), `_outputs_frozen`, `_execution_files_frozen`, `_balance_closures_guard`/`_no_truncate`, y `weight_distributions_with_treatments` (no se anula una distribución con tratamientos o cierres).
    - **Desvíos del diseño (`waste_treatment_executions` de D-TRT-04)**: 4 estados en vez de 7; `entity_type` del motor `TREATMENT_EXECUTION` (TREATMENT ya es la aprobación RESPEL); sin `waste_storage_placements` ni etapas catalogadas. El certificado (punto 27) exige tratamiento para emitir y toma `treated_from`/`treated_until`/`disposal_method` de los tratamientos (`CertificateTreatmentSummary`); RN-128 queda cubierta.
    - **Correr al desplegar**: migraciones `2026_11_29_000001`–`000007`; `TreatmentExecutionStatusSeeder`, `TreatmentExecutionWorkflowSeeder`, `PermissionSeeder`, `RolePermissionSeeder` (`treatments.executions.read/.manage/.close_balance`); `queue:restart`.

32. **Spec 026 — Diseño de áreas de almacenamiento por sede** (2026-11-28, `specs/026-areas-almacenamiento/data-model.md`, research R1–R6, D-TRT, CU-075–077 provisionales, Clarifications 1–10). **Aplicado en migraciones reales** `backend/database/migrations/2026_11_30_000001`–`000003`. En prosa (forma real):
    - **`branch_locations` real era mínima** (id, uuid, tenant_organization_id, branch_id, code, name, is_active, auditoría, deleted_at) y solo guardaba **muelles** (citas de recepción, `plant_reception_schedules.dock_location_id`). Se le agregan: `location_type` VARCHAR(20) NOT NULL DEFAULT 'DOCK' CHECK (DOCK, STORAGE); `storage_area_id` FK NULL RESTRICT; `height_m` INT; `max_capacity` NUMERIC(14,3); `capacity_unit` VARCHAR(2) CHECK (KG, L); `warn_pct`/`crit_pct` SMALLINT (1 ≤ warn < crit ≤ 100); `coordinate_x/y`, `canvas_width/height` INT (huella relativa a la esquina del área). CHECK: STORAGE ⇒ área, alto ≥ 1, capacidad > 0, unidad y umbrales. Los espacios llevan código `ESP-XXXXXXXX`. Todos los listados de muelles filtran DOCK. **El diseño canónico de `branch_locations` (parent_location_id, risk_level, requires_ppe, metadata, coordinate_x/y DECIMAL) no se construyó**: los pisos y áreas son tablas propias.
    - `storage_floors`: branch_id, name (único por sede sin distinguir mayúsculas), sort_order, version, auditoría, deleted_at.
    - `storage_areas`: storage_floor_id, name, shape (RECT, POLYGON, ELLIPSE), x/y INT (esquina; centro en ELLIPSE), length (eje X) y width (eje Y) en RECT, radius_x/y en ELLIPSE, points jsonb en POLYGON, `layout` jsonb (árbol de cortes de RECT: `{space_id}` o `{dir: 'V'|'H', at, a, b}` en m absolutos desde la esquina), version, auditoría, deleted_at.
    - **Reglas**: medidas enteras ≤ 1000 m, ≤ 100 espacios por área, ≤ 50 pisos por sede, ≤ 200 áreas por piso. Un espacio con residuos no cambia de forma ni baja su alto, su capacidad no baja de lo almacenado y no se borra (ni su área ni su piso); la ocupación sale de `StorageSpaceUsage` (vacía hasta la spec 027). **La spec 027 debe hacer `lockForUpdate` sobre `storage_areas` al ingresar, trasladar o cambiar capacidad.** `manifest_unload_items.storage_location_id` quedó `prohibited` en la API (IDOR previo) hasta que la 027 defina la ubicación.
    - Permisos `storage_areas.read` (ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL) y `.manage` (ADMINISTRADOR); diseñan el administrador de la organización dueña (gestor/subgestor) y el staff.
    - **Correr al desplegar**: migraciones `2026_11_30_000001`–`000003`; `PermissionSeeder`, `RolePermissionSeeder`.

33. **Spec 028 — Residuo agrupado, resumen de cantidades por etapa y certificación desde lo tratado** (2026-11-28, `specs/028-residuo-agrupado-certificacion/data-model.md`, research R1–R8, Clarifications 1–22). **Aplicado en migraciones reales** `backend/database/migrations/2026_12_01_000001`–`000004`. En prosa (forma real):
    - `reception_group_handlings` (1 por `unload_reception_groups` de recepción PLATFORM cerrada; los grupos de la 015 siguen congelados): `mode` GROUPED | PER_WASTE (lo elige el gestor; sugerido GROUPED si intermedió un Subgestor), `suggested_mode`, `grouped_name`, `version`, `chosen_by/at`. Es el punto de bloqueo `FOR UPDATE` del grupo. Trigger: no cambia `mode` con lotes con entradas, cierres o compromisos (la 027 debe sumar estancias); sin DELETE ni TRUNCATE.
    - `received_lots` ("residuo recibido"; unidad que se trata, certifica y —027— almacena): GROUPED = 1 por grupo (`unload_reception_group_item_id` NULL), PER_WASTE = 1 por group_item; `uuid`, gestor, sede receptora, tratamiento; resumen `unloaded_kg`, `conciliated_kg`, `treated_kg`, `certified_kg`, `delivered_kg` (este lo llena la 027).
    - `waste_treatment_execution_inputs` y `waste_treatment_balance_closures` apuntan a `received_lot_id` (se eliminó `weight_distribution_line_id`); los cierres ya no son UNIQUE (varios por lote). Tope del grupo = `conciliatedWeightKg() ?? received_weight_kg`; lo **tratado** del grupo no lo supera; el **cierre** se limita al saldo del lote (no cuenta contra el tope). Cierre de un agrupado por encima del 5 % del tope: solo ADMINISTRADOR y con evidencia (`waste_treatment_balance_closure_files`, constraint trigger diferido). Cierre Por residuo exige distribución confirmada. Se eliminó `weight_distributions_with_treatments` (se anula una distribución con tratamientos si no tiene certificados emitidos).
    - `certificate_lot_commitments`: kilos de un tratamiento finalizado, de un cierre o **heredados** (`is_legacy`, solo los crea la migración para certificados emitidos antes de Tratamientos) asignados a un certificado emitido, en orden cronológico (`finished_on, finalized_at, id`, cierres al final); `released_at` al revocar. Guard por origen y por lote (≤ finalizado + cerrado; Por residuo ≤ distribuido); sin DELETE ni TRUNCATE. Emitir exige que el disponible de cada lote alcance lo distribuido del ítem; fechas y método del certificado salen de los tratamientos usados.
    - `waste_service_request_items`: `initial_kg`, `loaded_kg`, `unloaded_kg`, `conciliated_kg`, `distributed_kg`, `treated_kg`, `certified_kg` (resumen por etapa, ocultos en el JSON crudo). `waste_quantity_events`: historial de solo inserción (`subject_type` REQUEST_ITEM | RECEIVED_LOT, `stage`, `old_kg`, `new_kg`, `source`, `source_ref`, `reason` obligatorio si MANUAL, `user_id` FK **RESTRICT**). Lo escribe `WasteQuantityLedger` en la transacción de cada proceso; corrección manual solo de INITIAL/LOADED/UNLOADED/CONCILIATED.
    - **Orden de bloqueo global**: distribuciones `FOR SHARE` → `reception_group_handlings` `FOR UPDATE` (id) → ejecución o certificado → ledger (lotes y luego ítems).
    - Permiso `waste_quantities.correct` (ADMINISTRADOR) + staff. Los `down()` de 000001–000003 se niegan en producción.
    - **Correr al desplegar**: migraciones `2026_12_01_000001`–`000004` (la 000002 migra datos: lotes PER_WASTE para todo lo cerrado, remapeo de tratamientos y cierres, compromisos de certificados emitidos —heredados si no hay tratado—); `PermissionSeeder`, `RolePermissionSeeder`, `WasteQuantityBackfillSeeder` (idempotente; también `quantities:backfill`).

34. **Spec 027 — Inventario de almacenamiento por sede** (2026-11-29, `specs/027-inventario-almacenamiento/data-model.md`, research R1–R8, CU-076/077, CU-071.8, Clarifications 1–26). **Aplicado en migraciones reales** `backend/database/migrations/2026_12_02_000001`–`000002`. En prosa (forma real):
    - **Desvío del canon D-TRT `waste_storage_placements`** (fila por estancia con retiro): se construyó **saldo + libro**.
    - `storage_placements`: saldo de un `received_lot` (spec 028) en un espacio STORAGE (`branch_locations`); UNIQUE `(received_lot_id, branch_location_id)`; `quantity_kg` ≥ 0 y `quantity_l` (solo y siempre en espacios en L); copia `storage_area_id`, `organization_id`; sin DELETE ni TRUNCATE; capacidad por espacio con trigger diferido; misma sede de recepción y misma organización del lote.
    - `storage_movements`: libro de solo inserción; `type` PLACE, TRANSFER, TREATMENT, RETURN, DELIVERY, SHRINKAGE; `from_location_id`/`to_location_id`; `quantity_kg`, `quantity_l_out`, `quantity_l_in`; `waste_treatment_execution_id` (TREATMENT/RETURN; NULL en DELIVERY/SHRINKAGE); `destination`/`reference` (DELIVERY), `reason` (SHRINKAGE); `balances` jsonb; `user_id` RESTRICT. Trigger BEFORE INSERT de coherencia (organización del lote, espacios de la sede).
    - `branch_locations.storage_alert_level` (GREEN/YELLOW/RED; último aviso) para el evento `storage.space_level_reached` (un aviso por cruce, enfriamiento de 1 h por espacio y nivel; nombra la sede por excepción, Cl. 20).
    - **Por ubicar**: grupo = tope − ingresado + regresos a Por ubicar − tratado directo; en Por residuo además tope **por residuo** (distribuida o descargada, Cl. 26). `over_placed_kg` si la conciliación baja el tope bajo lo ubicado (Cl. 25).
    - Integraciones: `StorageSpaceUsage` real (`PlacementStorageSpaceUsage`, con `withPendingReturns`) protege el rediseño de la 026; el trigger de modo de la 028 cuenta el almacenamiento; tratamientos con `storage_sources` (el Técnico ambiental puede usarlas, Cl. 24) y regresos automáticos; la entrega a otro gestor llena `received_lots.delivered_kg`. Sede inactiva: solo salidas (Cl. 21); desde su mapa se trata en otra sede activa (Cl. 23).
    - **Orden de bloqueo**: distribuciones `FOR SHARE` → `reception_group_handlings` → `storage_areas` (id) → ejecución → ledger.
    - Permiso `storage_inventory.operate` (ADMINISTRADOR, OPERACIONES); lectura con `storage_areas.read`.
    - **Correr al desplegar**: migraciones `2026_12_02_000001`–`000002`; `PermissionSeeder`, `RolePermissionSeeder`, `NotificationEventSeeder`.

35. **Spec 029 — Certificado PDF: tres firmas, sin vigencia, transportador y logo del gestor** (2026-11-30, `specs/029-certificado-pdf-firmas/`, Clarifications 1–15). **Aplicado en migraciones reales** `backend/database/migrations/2026_12_03_000001` y `2026_12_04_000001`. En prosa (forma real):
    - `certificate_signatures`: una fila por casilla (`slot` OPERATIONS | PLANT_DIRECTION | LOGISTICS; UNIQUE `(certificate_id, slot)`), con usuario, nombre y documento **tomados de la persona del usuario** (no editables), trazo (`signature_file_id` + `signature_sha256`), IP, navegador, `signed_content_hash` (huella del borrador **incluido el resumen de tratamiento**: fechas y métodos) y `signed_at`; inmutables tras emitir (trigger). Se exigen las tres para emitir; la misma persona puede firmar varias casillas si tiene los permisos.
    - `certificates`: los emitidos nuevos tienen `expires_at` NULL (**sin vigencia**; `retain_until` = emisión + 5 años); las columnas de firma única quedan solo para los emitidos antes de la 029 (`signed_by_user_id` = quien firmó la última casilla). Trigger `certificates_issue_requires_three_signatures`: emitir exige las tres filas.
    - Permisos `certificates.sign_operations`, `certificates.sign_plant_direction`, `certificates.sign_logistics` (por defecto: OPERACIONES, DIRECCION_PLANTA y LOGÍSTICA cada uno el suyo; ADMINISTRADOR los tres; el Técnico ambiental ya no firma). La transición DRAFT → ISSUED del motor **no restringe roles**: decide el permiso de la casilla. Rol de sistema nuevo **DIRECCION_PLANTA** (lee certificados, tratamientos, recepciones, inventario y sedes; firma su casilla). Permiso nuevo `unload_receptions.read` (lectura del lado planta; pesar sigue con `.weigh`).
    - Firma: el cliente envía `content_hash` (obligatorio); si no coincide bajo bloqueo → 409 `SIGNED_CONTENT_CHANGED`; trazo alterado → 422 y se libera la casilla; trazo ilegible → 503 sin descartar.
    - PDF (carta horizontal): logo del gestor (`organizations.logo_file_id`, máx. 2 MB / 2000 px; si no, razón social) y EcoLink pequeño; transportador(es) con razón social, NIT y placas; sin corriente, peligrosidad, método ni vigencia; emisión con hora (America/Bogota); tres firmas en una fila.
    - **Correr al desplegar**: migraciones `2026_12_03_000001` y `2026_12_04_000001`; `RoleSeeder`, `PermissionSeeder`, `RolePermissionSeeder`, `CertificateWorkflowSeeder`.

## Convención de este documento

- `PK` = llave primaria. `FK` = llave foránea (detallada en comentario debajo de cada tabla, con la regla ON DELETE/ON UPDATE cuando está definida).
- Los tipos incluyen longitud/precisión donde aplica (`VARCHAR(255)`, `DECIMAL(12,2)`).
- No se incluyen aquí las columnas de metadatos de cumplimiento del diccionario original (Sensibilidad del Dato, Clasificación, Origen del Dato, Frecuencia de Actualización, Responsable, Observaciones) — esas viven en `diccionario.csv` original, para uso del `curador-documentacion` o auditoría regulatoria, no para trabajo de código día a día.
- Las reglas de negocio (RN-XXX) **no están anotadas campo por campo todavía** — eso es trabajo pendiente de `arquitecto-datos`. Cuando ese subagente corra, debe insertar comentarios `-- RN-XXX: ...` junto a los campos que cada regla regula, igual que se hizo a modo de ejemplo en la conversación de diseño de este skill.

---

## Esquema (48 tablas; desde la spec 012b, `branch_location_batches` además; desde la spec 013, `manifest_load_signatures`, `manifest_load_deliveries`, `manifest_load_delivery_recipients` y `document_sequences`; desde la spec 014, `transport_route_checkpoints`; desde la spec 015, `unload_receptions`, `unload_reception_groups`, `unload_reception_group_items` y `manifest_unload_signatures`; desde la spec 016, `transport_route_segments`; desde la spec 001, `user_invitations` (existía, gap del documento), `generator_bulk_imports` y `generator_bulk_import_items`; desde la spec 018, `waste_bulk_imports` y `waste_bulk_import_items`; desde la spec 019, `conciliation_statuses` y `conciliation_proposals`; desde la spec 020, `weight_distribution_statuses`, `weight_distributions`, `weight_distribution_groups`, `weight_distribution_lines` y `weight_distribution_imports`; desde la spec 021, `certificate_items`, `certificate_item_sources`, `certificate_delivery_events`, `certificate_downloads`, `certificate_verifications` y `third_party_certificates`; desde la spec 022, `notification_events` (implementada) e `inbox_notifications`; desde la spec 023, `notification_templates`, `notification_template_recipients` y `notification_template_versions`; desde la spec 024, `notifications` y `notification_deliveries`; desde la spec 026, `storage_floors` y `storage_areas`; desde la spec 027, `storage_placements` y `storage_movements`; desde la spec 029, `certificate_signatures`; desde la spec 028, `reception_group_handlings`, `received_lots`, `certificate_lot_commitments`, `waste_quantity_events` y `waste_treatment_balance_closure_files`; desde la spec 025, `treatment_execution_statuses`, `waste_treatment_executions`, `waste_treatment_execution_inputs`, `waste_treatment_outputs`, `waste_treatment_execution_files` y `waste_treatment_balance_closures`)

-- audit_logs: Auditoría de cambios de datos
CREATE TABLE audit_logs (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NULL,
  tenant_organization_id BIGINT NULL,
  user_id BIGINT NULL,
  person_id BIGINT NULL,
  entity_name VARCHAR(100) NOT NULL,
  entity_id BIGINT NULL,
  entity_uuid UUID NULL,
  action VARCHAR(30) NOT NULL,
  action_summary VARCHAR(500) NULL,
  old_values JSONB NULL,
  new_values JSONB NULL,
  changed_fields JSONB NULL,
  reason TEXT NULL,
  ip_address INET NULL,
  user_agent TEXT NULL,
  source VARCHAR(50) NOT NULL DEFAULT APPLICATION,
  correlation_id UUID NULL,
  metadata JSONB NULL DEFAULT '{}',
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK person_id -> persons.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- branch_location_batches: Lote de sugerencias de ubicación de sedes (NUEVO spec 012b, FR-005, US6)
-- Migración 2026_11_11_000002. NUNCA confirma: solo escribe branches.suggested_* / location_suggestion_* y NONE -> PENDING (SC-006).
CREATE TABLE branch_location_batches (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  organization_id BIGINT NULL,                    -- alcance; NULL = todas las organizaciones (solo staff EcoLink)
  status VARCHAR(30) NOT NULL DEFAULT 'QUEUED',   -- QUEUED | RUNNING | PAUSED_RATE_LIMITED | DONE | FAILED | CANCELLED
  include_not_found BOOLEAN NOT NULL DEFAULT false, -- reintentar también las NOT_FOUND
  total INTEGER NOT NULL DEFAULT 0,
  processed INTEGER NOT NULL DEFAULT 0,
  found INTEGER NOT NULL DEFAULT 0,
  not_found INTEGER NOT NULL DEFAULT 0,
  failed INTEGER NOT NULL DEFAULT 0,
  cache_hits INTEGER NOT NULL DEFAULT 0,
  last_branch_id BIGINT NULL,                     -- cursor (orden por id); sin FK
  message TEXT NULL,
  requested_by BIGINT NULL,
  started_at TIMESTAMPTZ NULL,
  finished_at TIMESTAMPTZ NULL,
  created_at TIMESTAMPTZ NULL,
  updated_at TIMESTAMPTZ NULL
);
  -- CHECK branch_location_batches_status_check: status IN ('QUEUED','RUNNING','PAUSED_RATE_LIMITED','DONE','FAILED','CANCELLED')
  -- UNIQUE INDEX branch_location_batches_active_unique ((COALESCE(organization_id, 0))) WHERE status IN ('QUEUED','RUNNING','PAUSED_RATE_LIMITED')  -- un lote activo por alcance (409)
  -- FK organization_id -> organizations.id  ON DELETE CASCADE
  -- FK requested_by -> users.id  ON DELETE SET NULL

-- branch_locations: Ubicaciones internas operativas
CREATE TABLE branch_locations (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  branch_id BIGINT NOT NULL,
  parent_location_id BIGINT NULL,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  location_type VARCHAR(50) NOT NULL DEFAULT STORAGE,
  description TEXT NULL,
  max_capacity DECIMAL(12,2) NULL DEFAULT 0,
  capacity_unit VARCHAR(20) NOT NULL DEFAULT KG,
  risk_level VARCHAR(20) NULL DEFAULT LOW,
  requires_ppe BOOLEAN NOT NULL DEFAULT false,
  coordinate_x DECIMAL(10,2) NULL,
  coordinate_y DECIMAL(10,2) NULL,
  canvas_width DECIMAL(10,2) NULL,   -- D-TRT (2026-07-10): footprint del área en el canvas visual de almacenamiento (junto con coordinate_x/y)
  canvas_height DECIMAL(10,2) NULL,  -- D-TRT: idem
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- Confirmado (D-TRT, Módulo 9 Almacenamiento y Tratamiento, 2026-07-10): el "canvas configurable de áreas" pedido por el usuario se
  -- modela por SUCURSAL (branch_id), no por organización — el almacenamiento físico ocurre en una planta concreta. Reutiliza esta tabla
  -- ya existente y consumida por CU-071.8 (Recepción en Planta), no se crea tabla nueva a nivel organización.
  -- FK parent_location_id -> branch_locations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE CASCADE  ON UPDATE CASCADE

-- branch_treatments: Tratamientos habilitados por sede
CREATE TABLE branch_treatments (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  branch_id BIGINT NOT NULL,
  treatment_id BIGINT NOT NULL,
  internal_code VARCHAR(50) NULL UNIQUE,
  operational_name VARCHAR(255) NULL,
  max_capacity DECIMAL(14,2) NULL DEFAULT 0,
  capacity_unit VARCHAR(20) NOT NULL DEFAULT KG,
  daily_capacity DECIMAL(14,2) NULL,
  monthly_capacity DECIMAL(14,2) NULL,
  environmental_license_number VARCHAR(100) NULL,
  valid_from DATE NULL,
  valid_until DATE NULL,
  requires_manual_approval BOOLEAN NOT NULL DEFAULT false,
  allows_mixed_waste BOOLEAN NOT NULL DEFAULT false,
  requires_weight_validation BOOLEAN NOT NULL DEFAULT true,
  operational_status VARCHAR(30) NOT NULL DEFAULT ACTIVE,
  observations TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK treatment_id -> treatments.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- branch_waste_exclusions: Residuos de la organización que NO se generan en una sede (NUEVO spec 005, 2026-11-05)
--   Modelo por exclusión: la AUSENCIA de fila (branch_id, waste_id) = el residuo aplica en esa sede (FR-001).
--   Una sede nueva no tiene filas, así que recibe todos los residuos de la organización (FR-003).
--   Sede y residuo deben ser de la misma organización (FR-004, validado en aplicación).
--   Solo residuos de Generador: wastes.is_template = false y waste_type distinto de PREAPPROVED
--   (preaprobado del catálogo del Gestor). OJO: NO filtrar por wastes.is_preapproved -- la herencia
--   de la spec 004 lo pone en true sobre residuos del Generador declarados desde un preaprobado.
--   Sin estados ni soft delete: volver a incluir borra la fila; el historial queda en security_logs
--   (eventos BRANCH_WASTE_EXCLUDED / BRANCH_WASTE_INCLUDED, metadata.branch_id + metadata.waste_id; FR-010).
CREATE TABLE branch_waste_exclusions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,   -- = organization_id (convención de las tablas por tenant)
  organization_id BIGINT NOT NULL,      -- organización dueña de la sede y del residuo
  branch_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by BIGINT NULL                -- quién excluyó (FR-002)
);
  -- UNIQUE (branch_id, waste_id)
  -- INDEX (waste_id)
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE
  -- FK branch_id -> branches.id  ON DELETE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL

-- branches: Sedes operativas de organizaciones
-- latitude/longitude y location_*/suggested_*: spec 012b (migraciones 2026_11_11_000001 y 000006); estados en el punto 23.
CREATE TABLE branches (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  code VARCHAR(50) NULL,                   -- unicidad COMPUESTA con organization_id (RN-BRA-004 / T-04), no global
  name VARCHAR(255) NOT NULL,
  branch_type VARCHAR(50) NOT NULL DEFAULT OPERATIVE,
  address VARCHAR(255) NULL,
  location_id BIGINT NULL,
  latitude DECIMAL(10,7) NULL,              -- RN-BRA-022. Spec 012b: creada en 2026_11_11_000001 (antes solo estaba en la skill). Último punto confirmado; solo cuenta con location_status = CONFIRMED (FR-003)
  longitude DECIMAL(10,7) NULL,             -- ídem
  phone VARCHAR(50) NULL,
  email VARCHAR(255) NULL,
  environmental_license VARCHAR(255) NULL,
  license_expiration_date DATE NULL,
  operational_capacity DECIMAL(12,2) NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL,
  location_status VARCHAR(20) NOT NULL DEFAULT 'NONE', -- spec 012b: NONE | PENDING | CONFIRMED
  location_source VARCHAR(20) NULL,         -- spec 012b: SUGGESTED (sugerencia tal cual) | MANUAL; NULL si nunca se confirmó
  location_confirmed_by BIGINT NULL,        -- spec 012b (FR-001, FR-006)
  location_confirmed_by_organization_id BIGINT NULL, -- spec 012b (FR-006 B): la dueña o la que programa; si es la dueña, prevalece
  location_confirmed_at TIMESTAMPTZ NULL,
  suggested_latitude DECIMAL(10,7) NULL,    -- spec 012b: última sugerencia del buscador (nunca confirma, SC-006)
  suggested_longitude DECIMAL(10,7) NULL,
  location_suggested_at TIMESTAMPTZ NULL,
  location_suggestion_status VARCHAR(20) NULL, -- spec 012b: FOUND | NOT_FOUND | FAILED; NULL = nunca se pidió
  location_suggestion_provider VARCHAR(30) NULL, -- spec 012b: nominatim, fake, ... (auditoría, SC-007)
  location_version INTEGER NOT NULL DEFAULT 0, -- spec 012b: concurrencia propia de la ubicación (409)
  location_suggestion_precision VARCHAR(20) NULL -- spec 012b (000006): ADDRESS | STREET | NEIGHBOURHOOD | MUNICIPALITY (aproximada); NULL = sin sugerencia
);
  -- CHECK branches_location_status_check: location_status IN ('NONE','PENDING','CONFIRMED')
  -- CHECK branches_location_source_check: location_source IS NULL OR IN ('SUGGESTED','MANUAL')
  -- CHECK branches_location_suggestion_status_check: location_suggestion_status IS NULL OR IN ('FOUND','NOT_FOUND','FAILED')
  -- CHECK branches_location_confirmed_check: location_status <> 'CONFIRMED' OR (latitude, longitude, location_confirmed_at NOT NULL)
  -- CHECK branches_location_range_check: latitude/suggested_latitude BETWEEN -90 AND 90, longitude/suggested_longitude BETWEEN -180 AND 180 (cuando no son NULL)
  -- CHECK branches_location_suggestion_precision_check: location_suggestion_precision IS NULL OR IN ('ADDRESS','STREET','NEIGHBOURHOOD','MUNICIPALITY')
  -- INDEX (organization_id, location_status)  -- spec 012b: sedes por confirmar
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK location_confirmed_by -> users.id  ON DELETE SET NULL  (spec 012b)
  -- FK location_confirmed_by_organization_id -> organizations.id  ON DELETE SET NULL  (spec 012b)
  -- FK location_id -> locations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- business_roles: Catálogo roles operacionales
CREATE TABLE business_roles (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL UNIQUE,
  description TEXT NULL,
  parent_business_role_id BIGINT NULL,
  can_generate_waste BOOLEAN NOT NULL DEFAULT false,
  can_transport_waste BOOLEAN NOT NULL DEFAULT false,
  can_treat_waste BOOLEAN NOT NULL DEFAULT false,
  can_approve_treatments BOOLEAN NOT NULL DEFAULT false,
  can_issue_manifests BOOLEAN NOT NULL DEFAULT false,
  requires_environmental_license BOOLEAN NOT NULL DEFAULT false,
  requires_transport_authorization BOOLEAN NOT NULL DEFAULT false,
  ui_color VARCHAR(20) NULL,
  ui_icon VARCHAR(100) NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  system_status VARCHAR(20) NOT NULL DEFAULT ACTIVE,
  is_system_role BOOLEAN NOT NULL DEFAULT true,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK parent_business_role_id -> business_roles.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- certificate_delivery_events: Entrega por el Subgestor (habilitar, retener, pedir corrección) y respuesta del gestor (NUEVO spec 021, migración 2026_11_25_000005; FR-014, FR-015, research R6 y R11)
CREATE TABLE certificate_delivery_events (
  id BIGINT PK AUTOINCREMENT,
  certificate_id BIGINT NOT NULL,
  event_type VARCHAR(24) NOT NULL,                -- ENABLED | RETAINED | CORRECTION_REQUESTED | CORRECTION_ANSWERED
  note TEXT NULL,                                 -- obligatoria (1–2000) salvo en ENABLED; puede tener datos personales: no va a la metadata de la auditoría
  user_id BIGINT NOT NULL,
  organization_id BIGINT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at: solo inserción
);
  -- INDEX (certificate_id)
  -- CHECK certificate_delivery_events_event_type_check: event_type IN ('ENABLED','RETAINED','CORRECTION_REQUESTED','CORRECTION_ANSWERED')
  -- CHECK certificate_delivery_events_note_check: (note IS NULL AND event_type = 'ENABLED') OR (note IS NOT NULL AND char_length(btrim(note)) > 0 AND char_length(note) <= 2000)
  -- TRIGGER certificate_delivery_events_append_only: BEFORE UPDATE OR DELETE -> excepción (FR-029)
  -- FK certificate_id -> certificates.id  ON DELETE RESTRICT
  -- FK user_id -> users.id  ON DELETE RESTRICT;  FK organization_id -> organizations.id  ON DELETE RESTRICT

-- certificate_downloads: Cada descarga del PDF del certificado (NUEVO spec 021, migración 2026_11_25_000006; FR-019, RN-136, RN-CER-016, research R11)
CREATE TABLE certificate_downloads (
  id BIGINT PK AUTOINCREMENT,
  certificate_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  organization_id BIGINT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at: solo inserción
);
  -- INDEX (certificate_id)
  -- TRIGGER certificate_downloads_append_only: BEFORE UPDATE OR DELETE -> excepción (función compartida certificate_logs_append_only())
  -- FK certificate_id -> certificates.id  ON DELETE RESTRICT
  -- FK user_id -> users.id  ON DELETE RESTRICT;  FK organization_id -> organizations.id  ON DELETE RESTRICT

-- certificate_item_sources: Líneas de distribución confirmadas (spec 020) que suma cada residuo del certificado (NUEVO spec 021, migración 2026_11_25_000004; research R1 y R13, ECO-441)
CREATE TABLE certificate_item_sources (
  certificate_item_id BIGINT NOT NULL,
  weight_distribution_line_id BIGINT NOT NULL,    -- base de ECO-441: weight_distributions_not_certified la consulta por aquí
  waste_service_request_item_id BIGINT NOT NULL,  -- trazabilidad al servicio solicitado
  quantity_kg DECIMAL(18,3) NOT NULL              -- copia de weight_distribution_lines.quantity_kg
);
  -- PK (certificate_item_id, weight_distribution_line_id)
  -- INDEX (weight_distribution_line_id); INDEX (waste_service_request_item_id)
  -- CHECK certificate_item_sources_quantity_kg_check: quantity_kg >= 0
  -- TRIGGER certificate_item_sources_frozen: BEFORE INSERT OR UPDATE OR DELETE -> excepción si el certificado (vía certificate_items) tiene issued_at (FR-009)
  -- FK certificate_item_id -> certificate_items.id  ON DELETE CASCADE
  -- FK weight_distribution_line_id -> weight_distribution_lines.id  ON DELETE RESTRICT
  -- FK waste_service_request_item_id -> waste_service_request_items.id  ON DELETE RESTRICT

-- certificate_items: Un residuo por fila del certificado (NUEVO spec 021, migración 2026_11_25_000003; FR-002, FR-005, FR-006, research R2 y R5, Clarifications 10 y 25)
CREATE TABLE certificate_items (
  id BIGINT PK AUTOINCREMENT,
  certificate_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  quantity_kg DECIMAL(18,3) NOT NULL,             -- Σ de las líneas confirmadas (FR-002); los residuos en 0 kg no entran (Clarification 25)
  treatment_id BIGINT NOT NULL,                   -- del ítem de la solicitud
  treatment_name_snapshot VARCHAR(255) NOT NULL,
  disposal_method VARCHAR(500) NOT NULL,          -- precargado del tratamiento, editable en borrador (Clarification 10, FR-005)
  first_received_on DATE NULL,                    -- R5: fecha (America/Bogota) del primer pesaje
  treated_from DATE NULL,                         -- obligatorias para emitir; treated_from >= first_received_on y <= hoy los valida el servicio (FR-006)
  treated_until DATE NULL,
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE (certificate_id, waste_id)
  -- CHECK certificate_items_quantity_kg_check: quantity_kg > 0
  -- CHECK certificate_items_treated_range_check: treated_from IS NULL OR treated_until IS NULL OR treated_from <= treated_until
  -- TRIGGER certificate_items_frozen: BEFORE INSERT OR UPDATE OR DELETE -> excepción si el certificado tiene issued_at (FR-009); en borrador se editan y se borran en cascada al descartarlo (R6)
  -- FK certificate_id -> certificates.id  ON DELETE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE RESTRICT
  -- FK treatment_id -> treatments.id  ON DELETE RESTRICT

-- certificate_statuses: Estados del certificado (spec 021, migración 2026_11_25_000001; D-WF-06, research R6)
-- Reemplaza el DDL de diseño anterior (variante system_code/display_name/sequence_order/is_*_status, CER-20): sigue la forma de los catálogos del motor de las specs 019 y 020; desvío aprobado en el punto 27.
CREATE TABLE certificate_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,         -- catálogo BASE bajo la organización plataforma
  code VARCHAR(50) NOT NULL,                      -- DRAFT | ISSUED | REVOKED (catálogo del Workflow, entity_type CERTIFICATE)
  name VARCHAR(100) NOT NULL,
  description TEXT NULL,
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT FALSE,
  is_final BOOLEAN NOT NULL DEFAULT FALSE,
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- UNIQUE (tenant_organization_id, code)
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE
  -- Mismas columnas que weight_distribution_statuses. certificates.certificate_status_id -> certificate_statuses.id
  -- Seed (CertificateStatusSeeder) — code/sort_order/is_initial/is_final:
  --   DRAFT "Borrador" (1, initial) · ISSUED "Emitido" (2) · REVOKED "Revocado" (3, final). "Vencido" no es estado (se calcula con expires_at) ni la entrega (delivery_status). Ver punto 27.

-- certificate_verifications: Cada verificación pública del certificado, sin IP ni user agent (NUEVO spec 021, migración 2026_11_25_000006; FR-025, RN-CER-027/028, research R9, Clarification 17)
CREATE TABLE certificate_verifications (
  id BIGINT PK AUTOINCREMENT,
  certificate_id BIGINT NULL,                     -- NULL en NOT_FOUND
  result VARCHAR(12) NOT NULL,                    -- VALID | REVOKED | REPLACED | EXPIRED | NOT_FOUND
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at: solo inserción
);
  -- INDEX (certificate_id)
  -- CHECK certificate_verifications_result_check: result IN ('VALID','REVOKED','REPLACED','EXPIRED','NOT_FOUND')
  -- TRIGGER certificate_verifications_append_only: BEFORE UPDATE OR DELETE -> excepción (función compartida certificate_logs_append_only())
  -- FK certificate_id -> certificates.id  ON DELETE RESTRICT

-- certificates: Certificado de tratamiento y disposición, uno por solicitud de servicio y gestor emisor (spec 021, migraciones 2026_11_25_000002 y 2026_11_25_000009; research R1, R4, R6, R7, R8 y R9, Clarifications 1 y 5)
-- Reemplaza el DDL de diseño anterior (waste_treatment_execution_id, file_id, certificate_type, is_revoked, delivered_at, acknowledged_at, parent_certificate_id...); desvíos aprobados en el punto 27.
CREATE TABLE certificates (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE,
  tenant_organization_id BIGINT NOT NULL,         -- = gestor emisor
  gestor_organization_id BIGINT NOT NULL,         -- igual al tenant; explícito para consultas (R1)
  service_request_id BIGINT NOT NULL,             -- ancla (R1), sin waste_treatment_execution_id
  generator_organization_id BIGINT NOT NULL,      -- = waste_service_requests.organization_id
  generator_branch_id BIGINT NOT NULL,            -- = waste_service_requests.branch_id
  subgestor_organization_id BIGINT NULL,          -- Subgestor que intermedió (R4)
  certificate_status_id BIGINT NOT NULL,          -- D-WF-06: gobernado por el motor de Workflow (entity_type CERTIFICATE)
  is_current BOOLEAN NOT NULL DEFAULT true,       -- false al revocar (R6)
  version_number INTEGER NOT NULL DEFAULT 1,      -- +1 en la nueva versión tras revocar
  replaces_certificate_id BIGINT NULL,            -- versión anterior revocada
  certificate_code VARCHAR(20) NULL UNIQUE,       -- CER-{año}-{000001}, serie GLOBAL (document_sequences, CERTIFICATE, organización plataforma; R7); al emitir
  issued_at TIMESTAMPTZ NULL,                     -- manda el CHECK de emitido
  expires_at TIMESTAMPTZ NULL,                    -- issued_at + 5 años (servicio)
  retain_until TIMESTAMPTZ NULL,                  -- issued_at + 5 años (FR-030, servicio)
  signed_by_user_id BIGINT NULL,                  -- responsable técnico que firma
  signer_name VARCHAR(200) NULL,
  signer_document_type VARCHAR(20) NULL,
  signer_document_number VARCHAR(50) NULL,
  signature_file_id BIGINT NULL,                  -- files (entity_type CERTIFICATE, file_category SIGNATURE)
  signature_sha256 CHAR(64) NULL,
  signed_content_hash CHAR(64) NULL,              -- sha256 del JSON canónico de la instantánea (pie del PDF)
  pdf_sha256 CHAR(64) NULL,                       -- sha256 de los bytes del PDF
  pdf_file_id BIGINT NULL,                        -- files (entity_type CERTIFICATE, file_category CERTIFICATE_PDF); inmutable
  signed_ip VARCHAR(45) NULL,
  signed_user_agent VARCHAR(500) NULL,
  verification_token_hash CHAR(64) NULL UNIQUE,   -- sha256 del token del QR (R9); para buscar
  verification_token_encrypted TEXT NULL,         -- token cifrado con la clave de la app; solo para el enlace "Ver la versión vigente" (R9)
  delivery_status VARCHAR(24) NULL,               -- entrega, NO estado del motor (Clarification 7): AVAILABLE | PENDING_ENABLEMENT | RETAINED | CORRECTION_REQUESTED; NULL en borrador
  made_available_at TIMESTAMPTZ NULL,             -- habilitación por el Subgestor (o emisión sin Subgestor)
  made_available_by BIGINT NULL,
  revoked_at TIMESTAMPTZ NULL,
  revoked_by_user_id BIGINT NULL,
  revocation_reason TEXT NULL,                    -- 1–2000 (RN-133)
  version INTEGER NOT NULL DEFAULT 1,             -- concurrencia optimista (expected_version)
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE INDEX certificates_current_unique (service_request_id, gestor_organization_id) WHERE is_current -- FR-003: uno vigente por solicitud y gestor
  -- INDEX (gestor_organization_id, certificate_status_id); INDEX (subgestor_organization_id, delivery_status); INDEX (generator_organization_id, delivery_status); INDEX (service_request_id); INDEX (replaces_certificate_id)
  -- CHECK certificates_issued_check: issued_at, certificate_code, expires_at, retain_until, pdf_file_id y verification_token_hash van todos NULL o todos NOT NULL
  -- CHECK certificates_delivery_issued_check: (delivery_status IS NULL) = (issued_at IS NULL)
  -- CHECK certificates_delivery_status_check: delivery_status IS NULL OR IN ('AVAILABLE','PENDING_ENABLEMENT','RETAINED','CORRECTION_REQUESTED')
  -- CHECK certificates_made_available_check: (made_available_at IS NULL) = (made_available_by IS NULL) AND (made_available_at IS NULL OR issued_at IS NOT NULL)
  -- CHECK certificates_revocation_check: revoked_at, revoked_by_user_id y revocation_reason van todos o ninguno
  -- CHECK certificates_revocation_reason_check: revocation_reason IS NULL OR (char_length(btrim(revocation_reason)) > 0 AND char_length(revocation_reason) <= 2000)
  -- CHECK certificates_revoked_issued_check: revoked_at IS NULL OR issued_at IS NOT NULL
  -- CHECK certificates_current_check: is_current OR revoked_at IS NOT NULL
  -- CHECK certificates_version_number_check: version_number >= 1 AND version >= 1
  -- CHECK certificates_replaces_check: replaces_certificate_id IS NULL OR replaces_certificate_id <> id
  -- (servicio, no CHECK: estado DRAFT/ISSUED/REVOKED coherente con issued_at/revoked_at; el CHECK no lee el código del catálogo)
  -- TRIGGER certificates_immutable: BEFORE UPDATE, función certificates_guard_update(): con OLD.issued_at NULL (borrador) todo se permite;
  --   emitido -> solo cambian delivery_status, made_available_at, made_available_by, is_current, revoked_at, revoked_by_user_id, revocation_reason, certificate_status_id, version, updated_at;
  --   la revocación es una sola vez (ya revocado, revoked_*, is_current y el estado no cambian); is_current no vuelve a true; el estado solo pasa a REVOKED (FR-009, FR-020, D-CER-05)
  -- TRIGGER certificates_no_delete_issued: BEFORE DELETE -> excepción si issued_at IS NOT NULL; solo se borra un borrador, al anular su distribución (R6, RN-130)
  -- TRIGGER certificates_issue_requires_confirmed_sources: BEFORE UPDATE (migración 2026_11_25_000009, T042 H1): cuando issued_at pasa de NULL a NOT NULL, excepción si alguna
  --   certificate_item_sources -> weight_distribution_lines pertenece a una distribución sin confirmed_at, con annulled_at o con estado distinto de CONFIRMED (FR-022, ECO-441)
  -- FK tenant_organization_id, gestor_organization_id, generator_organization_id, subgestor_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK service_request_id -> waste_service_requests.id  ON DELETE RESTRICT
  -- FK generator_branch_id -> branches.id  ON DELETE RESTRICT
  -- FK certificate_status_id -> certificate_statuses.id  ON DELETE RESTRICT
  -- FK replaces_certificate_id -> certificates.id  ON DELETE RESTRICT
  -- FK signed_by_user_id, made_available_by, revoked_by_user_id -> users.id  ON DELETE RESTRICT
  -- FK signature_file_id, pdf_file_id -> files.id  ON DELETE RESTRICT

-- conciliation_items: Detalle de residuos conciliados
-- NO CREADA — pertenece a la distribución de pesos (spec siguiente). La spec 019 (research R1) no la construye: es por residuo y no aplica a la conciliación por grupo. DDL de diseño, sin migración.
-- La spec 020 (research R1) TAMPOCO la usa: la distribución de pesos va en weight_distribution_groups/weight_distribution_lines, colgadas de unload_reception_groups/unload_reception_group_items (los grupos dentro de tolerancia no tienen conciliation_id). Ver punto 26.
CREATE TABLE conciliation_items (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  conciliation_id BIGINT NOT NULL,
  waste_service_request_item_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  waste_description VARCHAR(500) NOT NULL,
  unit_of_measure VARCHAR(20) NOT NULL DEFAULT KG,
  declared_quantity NUMERIC(18,3) NULL,
  scheduled_quantity NUMERIC(18,3) NULL,
  loaded_quantity NUMERIC(18,3) NULL,
  received_quantity NUMERIC(18,3) NULL,
  weighed_quantity NUMERIC(18,3) NULL,
  discrepancy_quantity NUMERIC(18,3) NULL,
  disputed_quantity NUMERIC(18,3) NULL,
  agreed_quantity NUMERIC(18,3) NOT NULL DEFAULT 0,
  discrepancy_percentage NUMERIC(8,2) NULL,
  discrepancy_reason VARCHAR(200) NULL
);
  -- FK conciliation_id -> conciliations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_service_request_item_id -> waste_service_request_items.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_id -> wastes.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- conciliation_proposals: Propuestas de cantidad de una conciliación, con su motivo (NUEVO spec 019, migración 2026_11_22_000003; FR-005 a FR-008, D-RCP-03)
CREATE TABLE conciliation_proposals (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE,
  conciliation_id BIGINT NOT NULL,
  sequence SMALLINT NOT NULL,                     -- orden de la propuesta dentro de la conciliación
  proposed_by_user_id BIGINT NOT NULL,
  proposed_by_organization_id BIGINT NOT NULL,
  quantity_kg DECIMAL(18,3) NOT NULL,
  reason TEXT NOT NULL,                           -- D-RCP-03: texto libre, sin catálogo difference_reasons
  status VARCHAR(10) NOT NULL,                    -- PENDING | ACCEPTED | REJECTED; en SINGLE_PARTY la única nace ACCEPTED con responded_* = quien propone
  responded_by_user_id BIGINT NULL,
  responded_by_organization_id BIGINT NULL,
  responded_at TIMESTAMPTZ NULL,
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE (conciliation_id, sequence)
  -- UNIQUE INDEX conciliation_proposals_one_pending_unique (conciliation_id) WHERE status = 'PENDING' -- a lo sumo una pendiente: el turno
  -- CHECK status IN ('PENDING','ACCEPTED','REJECTED'); CHECK quantity_kg >= 0; CHECK char_length(btrim(reason)) > 0
  -- CHECK response_check: PENDING sin responded_*; ACCEPTED/REJECTED con los tres responded_* (by_user, by_organization, at)
  -- TRIGGER conciliation_proposals_respond_only: BEFORE UPDATE -> solo una PENDING pasa a ACCEPTED/REJECTED, cambiando únicamente status, responded_* y updated_at (FR-010)
  -- TRIGGER conciliation_proposals_no_delete: BEFORE DELETE -> excepción (FR-010)
  -- Evidencias: files (entity_type CONCILIATION_PROPOSAL, file_category CONCILIATION_EVIDENCE), ver punto 25
  -- FK conciliation_id -> conciliations.id  ON DELETE RESTRICT
  -- FK proposed_by_user_id -> users.id  ON DELETE RESTRICT;  FK proposed_by_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK responded_by_user_id -> users.id  ON DELETE RESTRICT;  FK responded_by_organization_id -> organizations.id  ON DELETE RESTRICT

-- conciliation_statuses: Estados de conciliación (NUEVO spec 019, migración 2026_11_22_000001; D-WF-06, research R2)
CREATE TABLE conciliation_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,         -- catálogo BASE bajo la organización plataforma
  code VARCHAR(50) NOT NULL,                      -- OPEN | AGREED (catálogo del Workflow, entity_type CONCILIATION)
  name VARCHAR(100) NOT NULL,
  description TEXT NULL,
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT FALSE,
  is_final BOOLEAN NOT NULL DEFAULT FALSE,
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- UNIQUE (tenant_organization_id, code)
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE
  -- Mismas columnas que unload_request_statuses. conciliations.conciliation_status_id -> conciliation_statuses.id
  -- Seed (ConciliationStatusSeeder, decisión del usuario 2026-11-22) — code/sort_order/is_initial/is_final:
  --   OPEN "Abierta" (initial) · AGREED "Acordada" (final). Los otros estados de Notion no se cargan; ver punto 25.

-- conciliations: Conciliación de pesos de un grupo tratamiento + gestor fuera de tolerancia (spec 019, migración 2026_11_22_000002; CU-073, research R1, R2, R3, R5 y R6)
-- Reemplaza el DDL de diseño anterior (requesting/counterpart, status VARCHAR, items por residuo); desvíos aprobados en el punto 25.
CREATE TABLE conciliations (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE,
  tenant_organization_id BIGINT NOT NULL,         -- transportadora (= organización del recorrido)
  reference_number VARCHAR(30) NOT NULL,          -- CNC-{año}-{000001} por transportadora (document_sequences, CONCILIATION; R6)
  unload_reception_group_id BIGINT NOT NULL UNIQUE, -- una conciliación por grupo (FR-001)
  unload_reception_id BIGINT NOT NULL,
  transport_route_id BIGINT NOT NULL,
  manifest_unload_id BIGINT NULL,                 -- MDE del punto, si existe
  carrier_organization_id BIGINT NOT NULL,
  receiving_organization_id BIGINT NOT NULL,
  mode VARCHAR(15) NOT NULL,                      -- BILATERAL | SINGLE_PARTY
  conciliation_status_id BIGINT NOT NULL,         -- D-WF-06: gobernado por el motor de Workflow (entity_type CONCILIATION)
  awaiting_organization_id BIGINT NULL,           -- turno: a quién le toca responder; NULL = acordada
  opened_by_user_id BIGINT NOT NULL,
  opened_by_organization_id BIGINT NOT NULL,
  loaded_weight_kg DECIMAL(18,3) NOT NULL,        -- pesos del grupo copiados al abrir (FR-013)
  declared_unload_kg DECIMAL(18,3) NULL,
  received_weight_kg DECIMAL(18,3) NULL,
  discrepancy_kg DECIMAL(18,3) NULL,
  discrepancy_percentage DECIMAL(8,2) NULL,
  tolerance_percent DECIMAL(5,2) NULL,
  agreed_quantity_kg DECIMAL(18,3) NULL,          -- NULL = sin acordar (distingue un 0 acordado)
  agreed_at TIMESTAMPTZ NULL,
  agreed_by_user_id BIGINT NULL,
  agreed_by_organization_id BIGINT NULL,
  version INTEGER NOT NULL DEFAULT 1,
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE conciliations_tenant_reference_unique (tenant_organization_id, reference_number)
  -- INDEX (carrier_organization_id, conciliation_status_id); INDEX (receiving_organization_id, conciliation_status_id); INDEX (unload_reception_id)
  -- INDEX conciliations_awaiting_open_index (awaiting_organization_id) WHERE agreed_at IS NULL
  -- CHECK mode IN ('BILATERAL','SINGLE_PARTY'); CHECK agreed_quantity_kg IS NULL OR agreed_quantity_kg >= 0
  -- CHECK turn_check: (agreed_at IS NULL) = (awaiting_organization_id IS NOT NULL) -- sin acordar hay turno, acordada no
  -- CHECK agreed_check: agreed_quantity_kg, agreed_at, agreed_by_user_id y agreed_by_organization_id van todos o ninguno
  -- CHECK awaiting_party_check: awaiting_organization_id IS NULL OR IN (carrier_organization_id, receiving_organization_id)
  -- TRIGGER conciliations_frozen_when_agreed: BEFORE UPDATE con OLD.agreed_at IS NOT NULL -> excepción (FR-010)
  -- TRIGGER conciliations_no_delete: BEFORE DELETE -> excepción (FR-009)
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK unload_reception_group_id -> unload_reception_groups.id  ON DELETE RESTRICT
  -- FK unload_reception_id -> unload_receptions.id  ON DELETE RESTRICT
  -- FK transport_route_id -> transport_routes.id  ON DELETE RESTRICT
  -- FK manifest_unload_id -> manifest_unloads.id  ON DELETE RESTRICT
  -- FK carrier_organization_id, receiving_organization_id, awaiting_organization_id, opened_by_organization_id, agreed_by_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK conciliation_status_id -> conciliation_statuses.id  ON DELETE RESTRICT
  -- FK opened_by_user_id, agreed_by_user_id -> users.id  ON DELETE RESTRICT

-- custom_field_values: Valores de campos personalizados
CREATE TABLE custom_field_values (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  organization_id BIGINT NOT NULL,
  custom_field_id BIGINT NOT NULL,
  entity_type VARCHAR(100) NOT NULL,
  entity_id BIGINT NOT NULL,
  value_json JSONB NOT NULL DEFAULT '{}',
  value_search VARCHAR(1000) NULL,
  value_hash VARCHAR(128) NULL,
  field_version INTEGER NOT NULL DEFAULT 1,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  captured_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by BIGINT NULL,
  updated_at TIMESTAMPTZ NULL,
  updated_by BIGINT NULL,
  traceability_uuid UUID NULL,
  effective_from TIMESTAMPTZ NULL DEFAULT now(),
  effective_to TIMESTAMPTZ NULL,
  source_type VARCHAR(50) NOT NULL DEFAULT USER,
  source_reference VARCHAR(255) NULL
);
  -- FK organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK custom_field_id -> custom_fields.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK created_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK updated_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- custom_fields: Definición de campos dinámicos
CREATE TABLE custom_fields (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  organization_id BIGINT NOT NULL,
  entity_type VARCHAR(100) NOT NULL,
  field_name VARCHAR(100) NOT NULL,
  field_label VARCHAR(255) NOT NULL,
  description TEXT NULL,
  field_type VARCHAR(50) NOT NULL,
  max_length INTEGER NULL,
  decimal_precision SMALLINT NULL,
  is_required BOOLEAN NOT NULL DEFAULT FALSE,
  is_readonly BOOLEAN NOT NULL DEFAULT FALSE,
  is_visible BOOLEAN NOT NULL DEFAULT TRUE,
  is_searchable BOOLEAN NOT NULL DEFAULT FALSE,
  options_json JSONB NULL DEFAULT '{}',
  default_value TEXT NULL,
  validation_rules JSONB NULL DEFAULT '{}',
  display_order INTEGER NOT NULL DEFAULT 0,
  field_group VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by BIGINT NULL,
  updated_at TIMESTAMPTZ NULL,
  updated_by BIGINT NULL
);
  -- FK organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK created_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK updated_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- detailed_descriptions: Catálogo homologado de descripciones de residuos
CREATE TABLE detailed_descriptions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(255) NOT NULL UNIQUE,
  description TEXT NOT NULL,
  keywords TEXT NULL,
  category VARCHAR(100) NULL,
  is_hazardous BOOLEAN NOT NULL DEFAULT TRUE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);

-- document_logs: Auditoría documental
CREATE TABLE document_logs (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NULL,
  tenant_organization_id BIGINT NULL,
  user_id BIGINT NULL,
  person_id BIGINT NULL,
  document_type VARCHAR(50) NOT NULL,
  document_id BIGINT NOT NULL,
  document_uuid UUID NULL,
  document_name VARCHAR(500) NULL,
  action VARCHAR(50) NOT NULL,
  document_version INTEGER NOT NULL DEFAULT 1,
  previous_version INTEGER NULL,
  document_status VARCHAR(50) NULL,
  file_hash VARCHAR(128) NULL,
  file_size_bytes BIGINT NULL,
  digitally_signed BOOLEAN NOT NULL DEFAULT FALSE,
  signed_by_user_id BIGINT NULL,
  signed_at TIMESTAMPTZ NULL,
  recipient VARCHAR(500) NULL,
  observations TEXT NULL,
  correlation_id UUID NULL,
  metadata JSONB NULL DEFAULT '{}',
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK person_id -> people.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR?? (CER-29: corregido persons→people, mismo bug H2 ya corregido en audit_logs/manifest_loads/manifest_unloads/reception_inspections)
  -- FK signed_by_user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- files: Repositorio documental transversal
CREATE TABLE files (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  entity_type VARCHAR(100) NOT NULL,
  entity_id BIGINT NOT NULL,
  file_category VARCHAR(50) NOT NULL DEFAULT GENERAL,
  original_filename VARCHAR(500) NOT NULL,
  stored_filename VARCHAR(500) NOT NULL UNIQUE,
  file_extension VARCHAR(20) NOT NULL,
  mime_type VARCHAR(150) NOT NULL,
  file_size_bytes BIGINT NOT NULL DEFAULT 0,
  file_hash_sha256 VARCHAR(128) NULL UNIQUE,
  storage_provider VARCHAR(50) NOT NULL DEFAULT LOCAL,
  bucket_name VARCHAR(255) NULL,
  storage_path TEXT NOT NULL UNIQUE,
  public_url TEXT NULL,
  visibility_level VARCHAR(30) NOT NULL DEFAULT INTERNAL,
  version_number INTEGER NOT NULL DEFAULT 1,
  parent_file_id BIGINT NULL,
  expires_at TIMESTAMPTZ NULL,
  ocr_processed BOOLEAN NOT NULL DEFAULT false,
  ocr_text TEXT NULL,
  ai_tags JSONB NULL DEFAULT {},
  description TEXT NULL,
  uploaded_by_user_id BIGINT NULL,
  uploaded_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK parent_file_id -> files.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK uploaded_by_user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- inbox_notifications: Bandeja de notificaciones, una fila por usuario y evento (NUEVO spec 022, migraciones 2026_11_26_000002 y 2026_11_26_000003; FR-001, FR-003, FR-011, research R1, R3, R4, R5 y R7). No es la tabla `notifications` del canon (spec 024)
CREATE TABLE inbox_notifications (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  user_id BIGINT NOT NULL,                        -- destinatario
  tenant_organization_id BIGINT NOT NULL,         -- organización en que la recibió; se filtra por la organización actual al leer (R4)
  notification_event_id BIGINT NOT NULL,
  permission_code VARCHAR(100) NULL,              -- el que pasó el punto de disparo; se revisa al leer (R4). NULL = sin revisión de permiso
  event_key VARCHAR(200) NOT NULL,                -- idempotencia (FR-003)
  title VARCHAR(200) NOT NULL,                    -- renderizado al crear, sin datos personales (FR-002)
  body VARCHAR(500) NOT NULL,
  entity_type VARCHAR(60) NULL,
  entity_uuid UUID NULL,
  href VARCHAR(300) NULL,                         -- ruta relativa de la web (R5)
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),  -- sin updated_at: solo cambian read_at y archived_at
  read_at TIMESTAMPTZ NULL,
  archived_at TIMESTAMPTZ NULL
);
  -- UNIQUE (event_key, user_id)  (inbox_notifications_event_key_user_id_unique; INSERT ... ON CONFLICT DO NOTHING en WriteInboxNotifications)
  -- INDEX inbox_notifications_user_created_index (user_id, created_at DESC)
  -- INDEX PARCIAL inbox_notifications_unread_index (user_id) WHERE read_at IS NULL AND archived_at IS NULL  (contador de no leídas)
  -- INDEX (read_at); INDEX (archived_at)  (depuración)
  -- CHECK inbox_notifications_href_check: href IS NULL OR (href LIKE '/%' AND href NOT LIKE '//%' AND href !~ '[\\\x01-\x1f\x7f]')  (sin \ ni caracteres de control desde la migración 000003)
  -- CHECK inbox_notifications_archived_read_check: archived_at IS NULL OR read_at IS NOT NULL  (archivada => leída, FR-011)
  -- FK user_id -> users.id  ON DELETE CASCADE
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK notification_event_id -> notification_events.id  ON DELETE RESTRICT
  -- Depuración diaria notifications:prune-inbox: leídas/archivadas > 30 días, no leídas > 180 días, usuarios inactivos o borrados (punto 28)

-- integration_logs: Auditoría de integraciones
CREATE TABLE integration_logs (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NULL,
  tenant_organization_id BIGINT NULL,
  user_id BIGINT NULL,
  external_system VARCHAR(255) NOT NULL,
  integration_type VARCHAR(50) NOT NULL,
  direction VARCHAR(20) NOT NULL DEFAULT OUTBOUND,
  entity_type VARCHAR(100) NULL,
  entity_id BIGINT NULL,
  operation VARCHAR(50) NOT NULL,
  endpoint VARCHAR(1000) NULL,
  request_method VARCHAR(10) NULL,
  response_code INTEGER NULL,
  result VARCHAR(20) NOT NULL DEFAULT SUCCESS,
  response_time_ms INTEGER NULL,
  attempt_number SMALLINT NOT NULL DEFAULT 1,
  correlation_id UUID NULL,
  request_hash VARCHAR(128) NULL,
  response_hash VARCHAR(128) NULL,
  error_message TEXT NULL,
  metadata JSONB NULL DEFAULT '{}',
  started_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  completed_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- integration_payloads: Evidencias de intercambio de datos
CREATE TABLE integration_payloads (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NULL,
  integration_log_id BIGINT NOT NULL,
  tenant_organization_id BIGINT NULL,
  correlation_id UUID NULL,
  payload_type VARCHAR(30) NOT NULL,
  payload_format VARCHAR(30) NOT NULL,
  entity_type VARCHAR(100) NULL,
  entity_id BIGINT NULL,
  file_name VARCHAR(500) NULL,
  file_extension VARCHAR(20) NULL,
  mime_type VARCHAR(150) NULL,
  payload_size_bytes BIGINT NULL,
  payload_hash VARCHAR(128) NOT NULL UNIQUE,
  payload_content BYTEA / TEXT NULL,
  storage_path VARCHAR(2000) NULL,
  storage_provider VARCHAR(50) NULL,
  is_compressed BOOLEAN NOT NULL DEFAULT FALSE,
  is_encrypted BOOLEAN NOT NULL DEFAULT FALSE,
  encryption_algorithm VARCHAR(50) NULL,
  expires_at TIMESTAMPTZ NULL,
  metadata JSONB NULL DEFAULT '{}',
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK integration_log_id -> integration_logs.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- integration_requests: Detalle de solicitudes de integración
CREATE TABLE integration_requests (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NULL,
  integration_log_id BIGINT NOT NULL,
  correlation_id UUID NULL,
  tenant_organization_id BIGINT NULL,
  direction VARCHAR(20) NOT NULL DEFAULT OUTBOUND,
  external_system VARCHAR(255) NOT NULL,
  endpoint VARCHAR(1000) NULL,
  request_method VARCHAR(10) NULL,
  request_headers JSONB NULL DEFAULT '{}',
  request_payload JSONB NULL,
  payload_size_bytes BIGINT NULL,
  payload_hash VARCHAR(128) NULL,
  content_type VARCHAR(100) NULL,
  entity_type VARCHAR(100) NULL,
  entity_id BIGINT NULL,
  source_ip INET NULL,
  technical_user VARCHAR(255) NULL,
  processing_status VARCHAR(30) NOT NULL DEFAULT RECEIVED,
  received_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  metadata JSONB NULL DEFAULT '{}'
);
  -- FK integration_log_id -> integration_logs.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- integration_responses: Detalle de respuestas de integración
CREATE TABLE integration_responses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NULL,
  integration_log_id BIGINT NOT NULL,
  correlation_id UUID NULL,
  tenant_organization_id BIGINT NULL,
  external_system VARCHAR(255) NOT NULL,
  integration_type VARCHAR(50) NOT NULL,
  endpoint VARCHAR(1000) NULL,
  response_code INTEGER NULL,
  status_message VARCHAR(1000) NULL,
  result VARCHAR(20) NOT NULL DEFAULT SUCCESS,
  response_headers JSONB NULL DEFAULT '{}',
  response_payload JSONB NULL,
  payload_size_bytes BIGINT NULL,
  payload_hash VARCHAR(128) NULL,
  content_type VARCHAR(100) NULL,
  entity_type VARCHAR(100) NULL,
  entity_id BIGINT NULL,
  response_time_ms INTEGER NULL,
  retry_number SMALLINT NOT NULL DEFAULT 0,
  technical_error TEXT NULL,
  business_error TEXT NULL,
  responded_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  metadata JSONB NULL DEFAULT '{}',
  external_transaction_id VARCHAR(255) NULL,
  external_reference VARCHAR(255) NULL
);
  -- FK integration_log_id -> integration_logs.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- manifest_load_items: Detalle de residuos cargados
CREATE TABLE manifest_load_items (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  manifest_load_id BIGINT NOT NULL,
  transport_schedule_item_id BIGINT NULL,
  waste_id BIGINT NOT NULL,
  approved_treatment_id BIGINT NULL,
  declared_quantity NUMERIC(18,3) NOT NULL DEFAULT 0,
  unit_of_measure VARCHAR(20) NOT NULL DEFAULT KG,
  actual_weight_kg NUMERIC(18,3) NULL,
  actual_volume_m3 NUMERIC(18,3) NULL,
  container_quantity INTEGER NULL,
  packaging_type VARCHAR(100) NULL,
  internal_container_code VARCHAR(100) NULL,
  packaging_condition VARCHAR(50) NULL,
  transport_approved BOOLEAN NOT NULL DEFAULT TRUE,
  special_handling_required BOOLEAN NOT NULL DEFAULT FALSE,
  observations TEXT NULL,
  line_number INTEGER NOT NULL DEFAULT 1,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_load_id -> manifest_loads.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK transport_schedule_item_id -> transport_schedule_items.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_id -> wastes.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK approved_treatment_id -> waste_treatment_approvals.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??  -- corregido (era approved_waste_treatments, inexistente; diccionario ya lo tenía correcto)

-- manifest_loads: Manifiestos de carga de residuos
-- Migraciones 2026_07_20_000020 (base), 000022 (índice activo) y spec 013 2026_11_12_000001/000004/000006. Ver punto 24.
CREATE TABLE manifest_loads (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,         -- = carrier_organization_id
  manifest_number VARCHAR(50) NOT NULL,           -- D-MAN-03: único por organización. Spec 013 (P5): nuevos MAN-{año}-{NNNNNN} por transportadora y año (document_sequences); los viejos conservan MAN-{org}-{8 aleatorios}
  manifest_status_id BIGINT NOT NULL,             -- D-MAN-01 + spec 013 (P2): 9 estados, VOIDED "Anulado"
  transport_schedule_id BIGINT NOT NULL,          -- FR-002: uno vigente por recolección
  generator_branch_id BIGINT NOT NULL,
  carrier_organization_id BIGINT NOT NULL,
  vehicle_id BIGINT NOT NULL,
  transport_personnel_id BIGINT NOT NULL,
  load_date DATE NOT NULL DEFAULT CURRENT_DATE,
  load_started_at TIMESTAMPTZ NULL,
  load_completed_at TIMESTAMPTZ NULL,
  declared_total_weight_kg NUMERIC(18,3) NULL,
  declared_total_volume_m3 NUMERIC(18,3) NULL,
  generator_signer_person_id BIGINT NULL,         -- spec 013 (hallazgo 3): pasa a NULL-able; caché de la firma del encargado (FR-006)
  generator_signed_at TIMESTAMPTZ NULL,           -- caché de manifest_load_signatures
  driver_signer_person_id BIGINT NOT NULL,        -- RN-192: conductor derivado de la programación o del recorrido
  driver_signed_at TIMESTAMPTZ NULL,              -- caché de manifest_load_signatures
  pdf_file_id BIGINT NULL,                        -- spec 013: PDF final (files MANIFEST_LOAD/MANIFEST_PDF), generado una sola vez (RN-MAN-019)
  observations TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,        -- se apaga en CANCELLED y VOIDED (libera manifest_loads_active_unique)
  sync_status VARCHAR(30) NOT NULL DEFAULT 'SYNCED', -- RN-183-187, sin uso
  device_captured_at TIMESTAMPTZ NULL,
  offline_integrity_hash VARCHAR(128) NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  transport_route_stop_id BIGINT NULL,            -- spec 013: parada que lo generó al marcar "Recogido" (FR-001); NULL en el flujo viejo
  version INTEGER NOT NULL DEFAULT 1,             -- spec 013 (R3.7): concurrencia de firmas y transiciones (409)
  content_snapshot JSONB NULL,                    -- spec 013 (R1.3, FR-010): instantánea de lo que se imprime; sin planta fuera del flujo directo (P1, D9/D10)
  content_hash CHAR(64) NULL,                     -- SHA-256 del JSON canónico de la instantánea (lo que firma cada firmante)
  document_hash CHAR(64) NULL,                    -- SHA-256 de content_hash + firmas: "Huella del documento" impresa en el PDF
  template_version VARCHAR(20) NULL,              -- 'v1'
  collected_at TIMESTAMPTZ NULL,                  -- executed_at de la parada, o load_date en el flujo viejo
  signed_at TIMESTAMPTZ NULL,                     -- hora del servidor de la segunda firma (RN-MAN-016)
  retention_until DATE NULL,                      -- FR-021, RN-MAN-022: firma (America/Bogota) + 5 años; anulado sin firma: anulación + 5 (P6). "Vencido" se calcula, no se escribe
  voided_at TIMESTAMPTZ NULL,                     -- RN-195
  voided_by BIGINT NULL,
  void_reason TEXT NULL,
  replaced_by_manifest_load_id BIGINT NULL,       -- FR-013: manifiesto que lo reemplazó al corregir cantidades
  pdf_sha256 CHAR(64) NULL                        -- spec 013 cuarta ronda (M2): SHA-256 de los bytes del PDF; descarga y correo verifican contra este valor
);
  -- UNIQUE(tenant_organization_id, manifest_number)  -- D-MAN-03
  -- UNIQUE INDEX manifest_loads_active_unique (transport_schedule_id) WHERE is_active AND deleted_at IS NULL
  -- INDEX (transport_route_stop_id); INDEX manifest_loads_retention_until_index (retention_until) WHERE pdf_file_id IS NOT NULL OR voided_at IS NOT NULL  -- FR-022
  -- CHECK manifest_loads_document_requires_pdf_check: document_hash IS NULL OR pdf_file_id IS NOT NULL
  -- CHECK manifest_loads_document_requires_pdf_hash_check: document_hash IS NULL OR pdf_sha256 IS NOT NULL  (NOT VALID)
  -- CHECK manifest_loads_void_check: voided_at IS NULL OR (void_reason IS NOT NULL AND is_active = false)
  -- CHECK manifest_loads_replaced_check: replaced_by_manifest_load_id IS NULL OR replaced_by_manifest_load_id <> id
  -- TRIGGER manifest_loads_immutable_documents (BEFORE UPDATE OR DELETE; RN-MAN-019, RN-MAN-022): rechaza cambiar pdf_file_id, document_hash,
  --   content_hash, content_snapshot o pdf_sha256 una vez fijados; con signed_at fijado, tampoco signed_at ni retention_until;
  --   rechaza DELETE y deleted_at en un manifiesto con firmas.
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE;  FK carrier_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK manifest_status_id -> manifest_statuses.id  ON DELETE RESTRICT
  -- FK transport_schedule_id -> transport_schedules.id  ON DELETE RESTRICT
  -- FK generator_branch_id -> branches.id  ON DELETE RESTRICT
  -- FK vehicle_id -> vehicles.id  ON DELETE RESTRICT
  -- FK transport_personnel_id -> transport_personnel.id  ON DELETE RESTRICT
  -- FK generator_signer_person_id, driver_signer_person_id -> people.id  ON DELETE RESTRICT
  -- FK pdf_file_id -> files.id  ON DELETE SET NULL
  -- FK transport_route_stop_id -> transport_route_stops.id  ON DELETE RESTRICT
  -- FK voided_by -> users.id  ON DELETE SET NULL
  -- FK replaced_by_manifest_load_id -> manifest_loads.id  ON DELETE RESTRICT

-- manifest_load_signatures: Firmas del manifiesto de cargue (NUEVO spec 013, migración 2026_11_12_000002; FR-004 a FR-007, FR-020, RN-MAN-016, RN-MAN-017, P9, P10)
-- Una fila por rol, solo inserción. Orden: encargado y después conductor (FR-005).
CREATE TABLE manifest_load_signatures (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,         -- = carrier_organization_id
  manifest_load_id BIGINT NOT NULL,
  signer_role VARCHAR(30) NOT NULL,               -- GENERATOR_REPRESENTATIVE | DRIVER
  person_id BIGINT NULL,                          -- contacto del Generador, persona del usuario (remota) o persona del conductor
  is_registered_contact BOOLEAN NOT NULL,         -- = (person_id IS NOT NULL); false = "no registrado como contacto" (FR-006, solo en sitio)
  signer_name VARCHAR(200) NOT NULL,              -- copia al firmar
  signer_document_type VARCHAR(20) NOT NULL,      -- lista cerrada en la API: CC, CE, TI, PA, PEP, PPT, NIT (sin tabla de catálogo)
  signer_document_number VARCHAR(50) NOT NULL,
  signature_file_id BIGINT NOT NULL,              -- PNG recodificado con GD (files MANIFEST_LOAD/SIGNATURE); nunca se sirve fuera del PDF
  signature_sha256 CHAR(64) NOT NULL,
  signed_content_hash CHAR(64) NOT NULL,          -- content_hash que vio el firmante
  signed_at TIMESTAMPTZ NOT NULL DEFAULT now(),   -- hora del servidor (RN-MAN-016)
  recorded_by BIGINT NOT NULL,
  recorded_by_organization_id BIGINT NOT NULL,
  capture_mode VARCHAR(10) NOT NULL,              -- ON_SITE | REMOTE; lo fija el servidor. Spec 014: en sitio firman el conductor o el auxiliar asignados (a su nombre); REMOTE = encargado del Generador a nombre propio, o el transportador por Logística solo en manifiestos de reemplazo (aclaración 32). El personal de EcoLink no firma
  signer_capacity VARCHAR(20) NULL,               -- spec 014 (migración 2026_11_13_000005, aclaración 31): CONDUCTOR | AUXILIAR en la firma DRIVER en sitio; NULL en las demás y en firmas anteriores (se leen como Conductor). Fuera del snapshot; entra en document_hash solo si tiene valor
  ip_address VARCHAR(45) NULL,                    -- P10: solo lo ve el personal de EcoLink
  user_agent VARCHAR(500) NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at ni deleted_at
);
  -- UNIQUE (manifest_load_id, signer_role)
  -- CHECK signer_role IN ('GENERATOR_REPRESENTATIVE','DRIVER'); CHECK signer_role <> 'DRIVER' OR (person_id IS NOT NULL AND is_registered_contact)
  -- CHECK is_registered_contact = (person_id IS NOT NULL); CHECK capture_mode IN ('ON_SITE','REMOTE')
  -- (spec 014: se eliminó manifest_load_signatures_remote_role_check — la firma DRIVER remota de Logística en reemplazos es válida; la restricción la impone la aplicación)
  -- CHECK manifest_load_signatures_capacity_check: signer_capacity IS NULL OR (signer_capacity IN ('CONDUCTOR','AUXILIAR') AND signer_role = 'DRIVER' AND capture_mode = 'ON_SITE')
  -- CHECK manifest_load_signatures_on_site_capacity_check NOT VALID: signer_role <> 'DRIVER' OR capture_mode <> 'ON_SITE' OR signer_capacity IS NOT NULL  -- solo filas nuevas
  -- TRIGGER manifest_load_signatures_append_only: BEFORE UPDATE OR DELETE -> excepción (RN-MAN-017)
  -- FK tenant_organization_id, recorded_by_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK manifest_load_id -> manifest_loads.id  ON DELETE RESTRICT
  -- FK person_id -> people.id  ON DELETE RESTRICT
  -- FK signature_file_id -> files.id  ON DELETE RESTRICT
  -- FK recorded_by -> users.id  ON DELETE RESTRICT

-- manifest_load_deliveries: Envíos del PDF firmado (NUEVO spec 013, migraciones 2026_11_12_000003 y 000007; FR-016, FR-017, RN-180, RN-MAN-021)
CREATE TABLE manifest_load_deliveries (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  manifest_load_id BIGINT NOT NULL,
  kind VARCHAR(20) NOT NULL,                      -- INITIAL (al quedar firmado) | RESEND (manual: transportador o personal de EcoLink, P7)
  requested_by BIGINT NULL,                       -- NULL en INITIAL
  requested_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- CHECK kind IN ('INITIAL','RESEND'); INDEX (manifest_load_id, requested_at)
  -- TRIGGER manifest_load_deliveries_no_delete: BEFORE DELETE -> excepción (RN-180; cuarta ronda, B3)
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK manifest_load_id -> manifest_loads.id  ON DELETE RESTRICT
  -- FK requested_by -> users.id  ON DELETE SET NULL

-- manifest_load_delivery_recipients: Destinatario de un envío y su resultado (NUEVO spec 013, mismo patrón que la spec 010)
CREATE TABLE manifest_load_delivery_recipients (
  id BIGINT PK AUTOINCREMENT,
  delivery_id BIGINT NOT NULL,
  email VARCHAR(255) NULL,                        -- NULL si NO_EMAIL (encargado sin correo o no registrado, P8)
  display_name VARCHAR(200) NOT NULL,
  user_id BIGINT NULL,
  person_id BIGINT NULL,
  source VARCHAR(30) NOT NULL,                    -- SIGNER | GENERATOR_LOGISTICA | GENERATOR_ADMIN | MANUAL
  status VARCHAR(20) NOT NULL DEFAULT 'QUEUED',   -- QUEUED | SENT | FAILED | NO_EMAIL
  sent_at TIMESTAMPTZ NULL,
  failed_at TIMESTAMPTZ NULL,
  error VARCHAR(50) NULL,                         -- solo código genérico: QUEUE_UNAVAILABLE | MAIL_TRANSPORT | INTEGRITY_MISMATCH | UNKNOWN
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- UNIQUE INDEX manifest_load_delivery_recipients_email_unique (delivery_id, lower(email)) WHERE email IS NOT NULL
  -- CHECK status IN ('QUEUED','SENT','FAILED','NO_EMAIL'); CHECK status <> 'NO_EMAIL' OR email IS NULL
  -- TRIGGER manifest_load_delivery_recipients_no_delete: BEFORE DELETE -> excepción (RN-180; cuarta ronda, B3)
  -- FK delivery_id -> manifest_load_deliveries.id  ON DELETE RESTRICT  (cuarta ronda; antes CASCADE)
  -- FK user_id -> users.id  ON DELETE SET NULL;  FK person_id -> people.id  ON DELETE SET NULL

-- document_sequences: Consecutivo por organización, tipo de documento y año (NUEVO spec 013 P5, migración 2026_11_12_000005)
-- Solo lo usa DocumentSequence::next() con INSERT ... ON CONFLICT DO UPDATE ... RETURNING dentro de la transacción del documento:
-- seguro con concurrencia y un rollback no consume número. Sin backfill.
CREATE TABLE document_sequences (
  organization_id BIGINT NOT NULL,                -- para manifiestos: la transportadora
  sequence_code VARCHAR(30) NOT NULL,             -- 'MANIFEST_LOAD' | 'MANIFEST_UNLOAD' (spec 015) | 'CONCILIATION' (spec 019, CNC-) | 'CERTIFICATE' (spec 021, CER-, serie global con la organización plataforma)
  year SMALLINT NOT NULL,                         -- año en organizations.timezone de la transportadora; reinicio anual
  last_value INTEGER NOT NULL DEFAULT 0,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- PK (organization_id, sequence_code, year)
  -- CHECK last_value >= 0; CHECK year BETWEEN 2000 AND 9999; CHECK sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD','CONCILIATION','CERTIFICATE') (spec 019, migración 2026_11_22_000002; CERTIFICATE desde la spec 021, migración 2026_11_25_000008)
  -- FK organization_id -> organizations.id  ON DELETE RESTRICT

-- manifest_unload_items: Detalle de residuos descargados
CREATE TABLE manifest_unload_items (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  manifest_unload_id BIGINT NOT NULL,
  manifest_load_item_id BIGINT NULL,             -- D-PRG-05: NULL-able (Modalidad 2 sin manifiesto de carga)
  unload_request_item_id BIGINT NULL,             -- D-PRG-05: ruta alterna de trazabilidad cuando manifest_load_item_id es NULL
  waste_id BIGINT NOT NULL,
  received_quantity NUMERIC(18,3) NOT NULL DEFAULT 0,
  rejected_quantity NUMERIC(18,3) NOT NULL DEFAULT 0,
  unit_of_measure VARCHAR(20) NOT NULL DEFAULT KG,
  received_weight_kg NUMERIC(18,3) NULL,
  rejected_weight_kg NUMERIC(18,3) NULL DEFAULT 0,
  received_volume_m3 NUMERIC(18,3) NULL,
  received_container_quantity INTEGER NULL,
  reception_condition VARCHAR(50) NOT NULL DEFAULT Conforme,
  rejection_reason TEXT NULL,
  inspection_approved BOOLEAN NOT NULL DEFAULT TRUE,
  storage_location_id BIGINT NULL,
  received_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  observations TEXT NULL,
  line_number INTEGER NOT NULL DEFAULT 1,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_unload_id -> manifest_unloads.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_load_item_id -> manifest_load_items.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK unload_request_item_id -> unload_request_items.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_id -> wastes.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK storage_location_id -> branch_locations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??  -- corregido (era locations, inexistente; mismo patrón que persons->people)

-- manifest_unloads: Manifiestos de descarga de residuos
CREATE TABLE manifest_unloads (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  manifest_number VARCHAR(50) NULL,               -- D-RCP-14: NULL-able hasta sincronizar (numeración diferida bajo captura offline, RN-RCP-099); D-MAN-03: único por organización, no global — ver UNIQUE compuesto abajo
  manifest_status_id BIGINT NOT NULL,             -- D-MAN-01 (2026-07-10): mismo catálogo `manifest_statuses` que manifest_loads — cierra el gap RCP-19
  manifest_load_id BIGINT NULL,                  -- D-PRG-05: NULL-able (Modalidad 2 sin manifiesto de carga)
  unload_request_id BIGINT NULL,                  -- D-PRG-05: ruta alterna de trazabilidad cuando manifest_load_id es NULL
  receiving_branch_id BIGINT NOT NULL,
  receiving_organization_id BIGINT NOT NULL,
  vehicle_id BIGINT NOT NULL,
  transport_personnel_id BIGINT NOT NULL,
  unload_date DATE NOT NULL DEFAULT CURRENT_DATE,
  unload_started_at TIMESTAMPTZ NULL,
  unload_completed_at TIMESTAMPTZ NULL,
  received_total_weight_kg NUMERIC(18,3) NULL,
  rejected_total_weight_kg NUMERIC(18,3) NULL DEFAULT 0,
  received_total_volume_m3 NUMERIC(18,3) NULL,
  received_as_expected BOOLEAN NOT NULL DEFAULT TRUE,
  receiver_person_id BIGINT NOT NULL,
  receiver_signed_at TIMESTAMPTZ NULL,
  driver_signer_person_id BIGINT NOT NULL,
  driver_signed_at TIMESTAMPTZ NULL,
  pdf_file_id BIGINT NULL,
  incidents TEXT NULL,
  observations TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- UNIQUE(tenant_organization_id, manifest_number)  -- D-MAN-03: reemplaza el UNIQUE global anterior; NULL-able por D-RCP-14 no participa en el índice hasta poblarse
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_status_id -> manifest_statuses.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_load_id -> manifest_loads.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK unload_request_id -> unload_requests.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK receiving_branch_id -> branches.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK receiving_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK vehicle_id -> vehicles.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK transport_personnel_id -> transport_personnel.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK receiver_person_id -> people.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??  -- corregido (era persons, inexistente; diccionario ya lo tenía correcto)
  -- FK driver_signer_person_id -> people.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??  -- corregido (era persons, inexistente; diccionario ya lo tenía correcto)
  -- FK pdf_file_id -> files.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- Spec 015 (migraciones 2026_11_14_000004, 000006, 000008): manifiesto de descargue de RECORRIDO (planta que opera en EcoLink)
  --   transport_route_stop_id BIGINT NULL FK transport_route_stops (NULL = flujo viejo de la Fase 5, creado desde la UR con cita)
  --   content_snapshot JSONB NULL, content_hash CHAR(64) NULL, document_hash CHAR(64) NULL, pdf_sha256 CHAR(64) NULL,
  --   template_version VARCHAR(20) NULL, signed_at TIMESTAMPTZ NULL, retention_until DATE NULL (5 años, supuesto; RTX-003 pendiente para el MDE),
  --   version INTEGER NOT NULL DEFAULT 1, voided_at/voided_by/void_reason, replaced_by_manifest_unload_id FK manifest_unloads (corrección antes de firmar, aclaración 15)
  --   receiver_person_id y driver_signer_person_id pasan a NULL-able; un CHECK las sigue exigiendo cuando transport_route_stop_id IS NULL (Fase 5)
  --   Número MDE-{año}-{000001} por organización receptora (document_sequences, tipo MANIFEST_UNLOAD) en los de recorrido
  --   UNIQUE INDEX manifest_unloads_active_unique (unload_request_id, COALESCE(transport_route_stop_id, 0)) WHERE is_active AND deleted_at IS NULL AND unload_request_id IS NOT NULL
  --   TRIGGER manifest_unloads_immutable_documents: congela snapshot, hashes, PDF (con pdf_sha256), signed_at y retención una vez fijados
  --   Estados nuevos usados: VOIDED (anulado por reweigh); los endpoints de la Fase 5 (cancel/complete/inspect/generate) no aplican a MDE de recorrido

-- manifest_unload_signatures: firmas con imagen del MDE de recorrido (NUEVO spec 015, migración 2026_11_14_000003; aclaraciones 6 y 13)
-- Mismas columnas que manifest_load_signatures (013 + 014): tenant_organization_id, manifest_unload_id, signer_role (RECEIVER | CARRIER),
-- person_id, is_registered_contact, signer_name, signer_document_type, signer_document_number, signature_file_id, signature_sha256,
-- signed_content_hash, signed_at, recorded_by, recorded_by_organization_id, capture_mode (solo ON_SITE), signer_capacity (CONDUCTOR | AUXILIAR en CARRIER),
-- ip_address, user_agent, created_at. UNIQUE (manifest_unload_id, signer_role). Orden RECEIVER -> CARRIER; personas distintas (SAME_SIGNER).
-- TRIGGER manifest_unload_signatures_append_only: BEFORE UPDATE OR DELETE -> excepción.

-- unload_receptions: recepción de un punto de descargue del recorrido (NUEVO spec 015, migración 2026_11_14_000001; CU-073, RN-CNC-002/003)
CREATE TABLE unload_receptions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE,
  tenant_organization_id BIGINT NOT NULL,         -- transportador (= organización del recorrido)
  transport_route_id BIGINT NOT NULL,
  transport_route_stop_id BIGINT NOT NULL UNIQUE, -- parada UNLOAD
  unload_request_id BIGINT NOT NULL,              -- UR de esa planta en el recorrido (estado EXTERNAL si el gestor es de referencia)
  receiving_branch_id BIGINT NOT NULL,
  receiving_organization_id BIGINT NOT NULL,
  mode VARCHAR(10) NOT NULL,                      -- PLATFORM (pesa OPERACIONES de la receptora, genera MDE) | EXTERNAL (gestor de referencia: transportador + comprobante UNLOAD_RECEIPT)
  status VARCHAR(20) NOT NULL,                    -- OPEN -> DECLARED -> (WEIGHED, solo PLATFORM) -> CLOSED
  declared_by BIGINT NULL, declared_at TIMESTAMPTZ NULL,
  weighed_by BIGINT NULL, weighed_at TIMESTAMPTZ NULL,
  closed_at TIMESTAMPTZ NULL,
  requires_conciliation BOOLEAN NOT NULL DEFAULT false,
  manifest_unload_id BIGINT NULL UNIQUE,          -- solo PLATFORM
  observations TEXT NULL,
  version INTEGER NOT NULL DEFAULT 1,
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- CHECK mode/status en sus listas; status <> 'WEIGHED' OR mode = 'PLATFORM'; manifest_unload_id IS NULL OR mode = 'PLATFORM'
  -- TRIGGER (2026_11_14_000007): con status CLOSED la fila queda congelada; DELETE solo en OPEN
  -- FKs -> organizations, transport_routes, transport_route_stops, unload_requests, branches, users, manifest_unloads (RESTRICT)
  -- La salida del punto (spec 014) exige status CLOSED; la parada pasa a UNLOADED al cerrar

-- unload_reception_groups: grupo tratamiento + gestor de una recepción (NUEVO spec 015, migración 2026_11_14_000002)
CREATE TABLE unload_reception_groups (
  id BIGINT PK AUTOINCREMENT,
  unload_reception_id BIGINT NOT NULL,            -- FK unload_receptions ON DELETE CASCADE
  treatment_id BIGINT NOT NULL,                   -- branch_treatments.treatment_id del tratamiento aprobado
  gestor_organization_id BIGINT NOT NULL,         -- branch_treatments.organization_id (dueña de la sede del tratamiento)
  waste_count INTEGER NOT NULL, generator_count INTEGER NOT NULL,
  loaded_weight_kg DECIMAL(18,3) NOT NULL,        -- a bordo para este punto (incluye remanentes)
  missing_weight_count INTEGER NOT NULL DEFAULT 0,
  declared_unload_kg DECIMAL(18,3) NULL,          -- total por defecto o parcial con partial_reason
  partial_reason TEXT NULL,
  remaining_kg DECIMAL(18,3) NOT NULL DEFAULT 0,
  received_weight_kg DECIMAL(18,3) NULL,
  discrepancy_kg DECIMAL(18,3) NULL,              -- recibido - declarado
  discrepancy_percentage DECIMAL(8,2) NULL,       -- sobre lo declarado
  tolerance_percent DECIMAL(5,2) NULL,            -- copiada al evaluar (FR-012)
  tolerance_source_organization_id BIGINT NULL,
  requires_conciliation BOOLEAN NOT NULL DEFAULT false, -- |%| > tolerancia. Spec 019: abre a lo sumo una conciliations (unload_reception_group_id UNIQUE)
  pending_unload BOOLEAN NOT NULL DEFAULT false,  -- remanente sin descargar al finalizar el recorrido
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE (unload_reception_id, treatment_id, gestor_organization_id); CHECKs de rangos y motivo parcial
  -- CHECK declared_check (2026_11_14_000009): declared_unload_kg <= loaded_weight_kg OR missing_weight_count > 0 (con residuos sin peso se puede declarar más)
  -- CHECK remaining_check: remaining_kg = GREATEST(loaded_weight_kg - declared_unload_kg, 0)
  -- TRIGGER: con la recepción CLOSED solo cambia pending_unload

-- unload_reception_group_items: trazabilidad del grupo a los residuos (NUEVO spec 015; FR-017)
CREATE TABLE unload_reception_group_items (
  id BIGINT PK AUTOINCREMENT,
  unload_reception_group_id BIGINT NOT NULL,      -- FK ON DELETE CASCADE
  transport_schedule_item_id BIGINT NOT NULL,
  loaded_weight_kg DECIMAL(18,3) NULL,            -- NULL = sin peso
  unloaded_weight_kg DECIMAL(18,3) NULL,          -- ESTIMADO proporcional (mayor resto), solo para calcular el remanente; no es el reparto para certificados ("la macro")
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE (unload_reception_group_id, transport_schedule_item_id)

-- manifest_statuses: Estados de manifiesto (D-MAN-01, 2026-07-10) — cierra el gap RN-111/RCP-19 (manifest_loads/manifest_unloads sin estado propio)
CREATE TABLE manifest_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  code VARCHAR(50) NOT NULL,                      -- Draft/Generated/PartiallySigned/Signed/InTransit/Received/Closed/Cancelled (catálogo del Workflow, D-MAN-01)
  name VARCHAR(100) NOT NULL,
  description TEXT NULL,
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT FALSE,
  is_final BOOLEAN NOT NULL DEFAULT FALSE,
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- Mismo patrón que transport_statuses. manifest_loads.manifest_status_id y manifest_unloads.manifest_status_id -> manifest_statuses.id
  -- Seed confirmado (8 valores, D-MAN-01, issue MAN-17, 2026-07-10) — code/sort_order/is_initial/is_final:
  --   Draft(1,initial) · Generated(2) · PartiallySigned(3) · Signed(4) · InTransit(5) · Received(6) · Closed(7,final) · Cancelled(8,final, alcanzable desde Generated/PartiallySigned vía WF-MAN-009/010)
  -- Spec 013 (P2, RN-195): + VOIDED "Anulado" (9, final), ver punto 24.

-- notification_events: Catálogo de tipos de aviso (spec 022, migración 2026_11_26_000001; research R1, data-model §1). Reemplaza el diseño del punto 10: forma canónica sin tenant_organization_id, is_system, description, exposed_variables ni conditions; base de las plantillas de la spec 023
CREATE TABLE notification_events (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  code VARCHAR(80) NOT NULL UNIQUE,               -- p. ej. 'certificate.available'
  name VARCHAR(150) NOT NULL,
  category VARCHAR(40) NOT NULL,                  -- módulo: service_requests | logistics | wastes | relationships | conciliation | weight_distribution | certificates | reception (sin CHECK)
  criticality VARCHAR(10) NOT NULL DEFAULT 'NORMAL', -- todos NORMAL hasta la spec 024
  permission_code VARCHAR(100) NULL,              -- permiso sugerido del tipo; el que se revisa al leer es inbox_notifications.permission_code
  entity_type VARCHAR(60) NOT NULL,               -- para el enlace (SERVICE_REQUEST, TRANSPORT_ROUTE, UNLOAD_REQUEST, CERTIFICATE, ...)
  default_title VARCHAR(160) NOT NULL,            -- con {variables}
  default_body VARCHAR(400) NOT NULL,             -- con {variables}
  is_active BOOLEAN NOT NULL DEFAULT true,        -- inactivo = no se crea en la bandeja (el correo no lo consulta, spec 023); administrado por el staff
  exposed_variables JSONB NOT NULL DEFAULT '[]',  -- spec 023: [{name, description, example}], lista fija por aviso
  recipient_mode VARCHAR(30) NOT NULL DEFAULT 'FIXED', -- spec 023: ORGANIZATION_PERMISSION (admite roles) | FIXED
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- CHECK notification_events_criticality_check: criticality IN ('LOW','NORMAL','HIGH','CRITICAL')
  -- CHECK notification_events_recipient_mode_check: recipient_mode IN ('ORGANIZATION_PERMISSION','FIXED')
  -- CHECK notification_events_critical_active_check: NOT (criticality = 'CRITICAL' AND is_active = false)  -- spec 023
  -- Sin FK. Catálogo de sistema: NotificationEventSeeder (36 tipos) escribe nombre, categoría, permiso, entidad, defaults, variables y modo; desde la 023 fija is_active/criticality solo al crear un aviso (firstOrNew) y nunca toca plantillas existentes
  -- Referenciada por inbox_notifications.notification_event_id (ON DELETE RESTRICT) y por notification_templates.notification_event_id (ON DELETE RESTRICT)

-- notification_templates: Texto vigente de la bandeja por aviso (spec 023, migración 2026_11_27_000002). Forma reducida del diseño del punto 10 (ver punto 29)
CREATE TABLE notification_templates (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  notification_event_id BIGINT NOT NULL,
  channel VARCHAR(10) NOT NULL DEFAULT 'IN_APP',  -- CHECK = 'IN_APP' (el correo se configura por desarrollo)
  title VARCHAR(200) NOT NULL,                    -- con {variables}
  body VARCHAR(500) NOT NULL,                     -- con {variables}
  version INTEGER NOT NULL DEFAULT 1,             -- CHECK >= 1; concurrencia optimista (expected_version)
  updated_by BIGINT NULL,
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE (notification_event_id, channel)
  -- FK notification_event_id -> notification_events.id ON DELETE RESTRICT
  -- FK updated_by -> users.id ON DELETE SET NULL

-- notification_template_recipients: Roles que ven el aviso en la bandeja (spec 023, migración 2026_11_27_000003). Vacía = todos los del permiso
CREATE TABLE notification_template_recipients (
  notification_template_id BIGINT NOT NULL,
  role_id BIGINT NOT NULL,
  PRIMARY KEY (notification_template_id, role_id)
);
  -- FK notification_template_id -> notification_templates.id ON DELETE CASCADE
  -- FK role_id -> roles.id ON DELETE RESTRICT  (elegibles: is_system, tenant_organization_id NULL, is_active)

-- notification_template_versions: Historial solo inserción de la configuración de cada aviso (spec 023, migración 2026_11_27_000003)
CREATE TABLE notification_template_versions (
  id BIGINT PK AUTOINCREMENT,
  notification_template_id BIGINT NOT NULL,
  version INTEGER NOT NULL,
  title VARCHAR(200) NOT NULL,
  body VARCHAR(500) NOT NULL,
  is_active BOOLEAN NOT NULL,
  criticality VARCHAR(10) NOT NULL,
  role_ids JSONB NOT NULL DEFAULT '[]',
  reason VARCHAR(10) NOT NULL,                    -- MIGRATION | EDIT | RESTORE
  restored_from_version INTEGER NULL,
  created_by BIGINT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
  -- UNIQUE (notification_template_id, version)
  -- CHECK reason IN ('MIGRATION','EDIT','RESTORE'); CHECK criticality IN ('LOW','NORMAL','HIGH','CRITICAL'); CHECK (reason = 'RESTORE') = (restored_from_version IS NOT NULL)
  -- FK notification_template_id -> notification_templates.id ON DELETE RESTRICT
  -- FK created_by -> users.id ON DELETE SET NULL
  -- Triggers notification_template_versions_append_only (BEFORE UPDATE OR DELETE, excepción: SET NULL de created_by) y notification_template_versions_no_truncate (BEFORE TRUNCATE)

-- notifications: Historial de correos enviados, una fila por destinatario (spec 024, migración 2026_11_28_000001). Forma reducida del diseño del punto 10 (ver punto 30)
CREATE TABLE notifications (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  mail_key VARCHAR(80) NOT NULL UNIQUE,           -- id de la notificación + sha256(dirección)[0:16]; estable entre reintentos; nunca sale en el correo
  notification_send_id VARCHAR(80) NULL,          -- id del envío de Laravel (índice); NULL en reenvíos
  channel VARCHAR(10) NOT NULL DEFAULT 'EMAIL',   -- CHECK = 'EMAIL'
  mail_type VARCHAR(80) NOT NULL,                 -- p. ej. service_request.submitted, account.password_recovery_code
  category VARCHAR(10) NOT NULL,                  -- BUSINESS | ACCOUNT
  notification_event_id BIGINT NULL,
  recipient_user_id BIGINT NULL,
  recipient_email VARCHAR(255) NOT NULL,          -- dirección del momento del envío
  recipient_kind VARCHAR(20) NOT NULL DEFAULT 'ADDRESS', -- USER | ORGANIZATION_EMAIL | ADDRESS
  organization_id BIGINT NULL,
  subject VARCHAR(255) NOT NULL,
  text_body TEXT NOT NULL,                        -- ACCOUNT: enmascarado (MasksMailHistory + SecretMasker); sin contrato: "Cuerpo no guardado…"
  html_body TEXT NULL,                            -- solo BUSINESS (CHECK); se anula a los 90 días
  attachments JSONB NOT NULL DEFAULT '[]',        -- [{name, mime, size, sha256, file_id?}]
  status VARCHAR(10) NOT NULL,                    -- QUEUED | SENT | FAILED (caché del último evento)
  attempts SMALLINT NOT NULL DEFAULT 0,
  sent_at TIMESTAMPTZ NULL, failed_at TIMESTAMPTZ NULL,
  last_error VARCHAR(500) NULL,                   -- motivo saneado
  parent_notification_id BIGINT NULL,             -- reenvío
  triggered_by_user_id BIGINT NULL,
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- CHECKs: channel = 'EMAIL'; category IN (BUSINESS, ACCOUNT); status IN (QUEUED, SENT, FAILED); recipient_kind IN (USER, ORGANIZATION_EMAIL, ADDRESS); html_body IS NULL OR category = 'BUSINESS'; attempts >= 0; parent_notification_id <> id
  -- FK notification_event_id -> notification_events.id ON DELETE SET NULL; recipient_user_id, triggered_by_user_id -> users.id ON DELETE SET NULL; organization_id -> organizations.id ON DELETE SET NULL; parent_notification_id -> notifications.id ON DELETE SET NULL
  -- Índices: created_at, (status, created_at), (organization_id, created_at), recipient_email, mail_type, parent_notification_id, notification_send_id
  -- Triggers notifications_immutable (solo cambian status/attempts/sent_at/failed_at/last_error/updated_at; el contenido de una fila nacida sin contenido se completa una vez; html_body → NULL y DELETE solo con ecolink.mail_prune = on y antigüedad > 90 días / > 12 meses) y notifications_no_truncate

-- notification_deliveries: Evidencia de envío, solo inserción (spec 024, migración 2026_11_28_000002)
CREATE TABLE notification_deliveries (
  id BIGINT PK AUTOINCREMENT,
  notification_id BIGINT NOT NULL,
  event_type VARCHAR(10) NOT NULL,                -- QUEUED | ATTEMPT | ACCEPTED | FAILED
  attempt SMALLINT NOT NULL DEFAULT 0,
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
  external_message_id VARCHAR(255) NULL,          -- Message-ID del servidor de correo
  error_message VARCHAR(500) NULL
);
  -- FK notification_id -> notifications.id ON DELETE CASCADE; índice (notification_id, id)
  -- Triggers notification_deliveries_append_only (sin UPDATE; DELETE solo por la depuración) y notification_deliveries_no_truncate

-- organization_business_roles: Relación organización y roles negocio
CREATE TABLE organization_business_roles (
  -- L-14 (RN-003): invariante — toda organización debe tener AL MENOS UN business_role activo (relationship_status=ACTIVE / is_active=true).
  --   No expresable como constraint de tabla; enforcar por trigger o en la capa de aplicación. Base del gating por capacidades (RN-191/D-P12).
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  business_role_id BIGINT NOT NULL,
  internal_code VARCHAR(50) NULL UNIQUE,
  relationship_status VARCHAR(30) NOT NULL DEFAULT ACTIVE,
  is_primary_role BOOLEAN NOT NULL DEFAULT false,
  valid_from DATE NULL,
  valid_until DATE NULL,
  license_number VARCHAR(150) NULL,
  issuing_authority VARCHAR(255) NULL,
  issued_on DATE NULL, -- L-44: renombrado de issued_at (DATE no debe llevar sufijo _at, reservado para TIMESTAMPTZ)
  expires_on DATE NULL, -- L-44: renombrado de expires_at, mismo motivo
  requires_renewal BOOLEAN NOT NULL DEFAULT false,
  validated_by BIGINT NULL,
  validated_at TIMESTAMPTZ NULL,
  observations TEXT NULL,
  priority_order INTEGER NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- Spec 015 (migración 2026_11_14_000005, decisión 4, aclaración 10): unload_tolerance_percent DECIMAL(5,2) NULL, CHECK 0–100; NULL = 0 %.
  --   En la fila del rol que trata residuos (o SUBGESTOR). La edita el ADMINISTRADOR propio (permiso organizations.update_unload_tolerance) o el staff; la de un gestor de referencia, solo el staff.
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK business_role_id -> business_roles.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK validated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- organization_detailed_description_currents: Relación organización-corriente-descripción
CREATE TABLE organization_detailed_description_currents (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  organization_id BIGINT NOT NULL,
  detailed_description_id BIGINT NOT NULL,
  current_id BIGINT NOT NULL,
  preferred_treatment_id BIGINT NULL,
  is_accepted BOOLEAN NOT NULL DEFAULT TRUE,
  requires_technical_review BOOLEAN NOT NULL DEFAULT FALSE,
  valid_from DATE NULL,
  valid_until DATE NULL,
  max_quantity_per_service NUMERIC(18,3) NULL,
  unit_of_measure VARCHAR(20) NULL DEFAULT KG,
  technical_notes TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK detailed_description_id -> detailed_descriptions.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK current_id -> currents.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK preferred_treatment_id -> treatments.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- organization_statuses: Estados de organizaciones
CREATE TABLE organization_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL UNIQUE,
  description TEXT NULL,
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT FALSE,
  is_final BOOLEAN NOT NULL DEFAULT FALSE,
  allows_operation BOOLEAN NOT NULL DEFAULT FALSE,
  requires_document_validation BOOLEAN NOT NULL DEFAULT FALSE,
  requires_commercial_approval BOOLEAN NOT NULL DEFAULT FALSE,
  is_suspended BOOLEAN NOT NULL DEFAULT FALSE,
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);

-- organizations: Información corporativa de organizaciones
CREATE TABLE organizations (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  legal_name VARCHAR(255) NOT NULL,
  trade_name VARCHAR(255) NULL,
  tax_id VARCHAR(30) NOT NULL,             -- unicidad COMPUESTA con tax_id_type (RN-002 / T-04), no global
  tax_id_type VARCHAR(30) NOT NULL DEFAULT NIT,
  email VARCHAR(255) NULL,
  phone VARCHAR(30) NULL,
  website VARCHAR(255) NULL,
  logo_file_id BIGINT NULL,
  organization_status_id BIGINT NOT NULL,
  registration_date DATE NOT NULL DEFAULT CURRENT_DATE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  is_platform_tenant BOOLEAN NOT NULL DEFAULT FALSE,  -- D-CER-04: exactamente una fila TRUE (EcoLink) en todo el sistema; habilita el override global de ADMINISTRADOR sobre certificados de cualquier tenant (workflow_transition_roles.requires_platform_tenant)
  observations TEXT NULL,
  traceability_uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by BIGINT NULL,
  updated_at TIMESTAMPTZ NULL,
  updated_by BIGINT NULL,
  economic_activity_code VARCHAR(20) NULL,
  economic_activity_name VARCHAR(255) NULL,
  environmental_authority VARCHAR(255) NULL,
  environmental_registration VARCHAR(100) NULL,
  billing_email VARCHAR(255) NULL,
  support_email VARCHAR(255) NULL,
  timezone VARCHAR(50) NOT NULL DEFAULT America/Bogota,
  country_code VARCHAR(5) NOT NULL DEFAULT CO,
  currency_code VARCHAR(5) NOT NULL DEFAULT COP,
  company_size VARCHAR(30) NULL,
  employee_count INTEGER NULL,
  customer_since DATE NULL,
  risk_level VARCHAR(20) NULL DEFAULT BAJO,
  metadata_json JSONB NULL DEFAULT '{}',
  custom_fields_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  storage_quota_gb DECIMAL(10,2) NULL DEFAULT 10.00,
  storage_used_gb DECIMAL(10,2) NULL DEFAULT 0.00,
  last_activity_at TIMESTAMPTZ NULL,
  contract_expiration_date DATE NULL,
  parent_organization_id BIGINT NULL,
  deleted_at TIMESTAMPTZ NULL   -- soft-delete (decisión D-P05 / L-04); sin borrado físico desde la app (RN-ORG-019)
);
  -- FK logo_file_id -> files.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK organization_status_id -> organization_statuses.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK parent_organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE

-- ===== Remediación 2026-07-05: geografía en cascada (D-P01 / L-06) y pivote N:N de contactos (D-P02 / L-08) =====

-- countries: Catálogo de países (seed desde Catalogos/Paises.xlsx)
CREATE TABLE countries (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  iso_code VARCHAR(3) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- departments: Departamentos/estados (seed desde Catalogos/Departamentos.xlsx)
CREATE TABLE departments (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  country_id BIGINT NOT NULL,
  dane_code VARCHAR(5) NULL,
  name VARCHAR(150) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK country_id -> countries.id  ON DELETE RESTRICT  ON UPDATE CASCADE

-- municipalities: Municipios (seed desde Catalogos/Municipios.Json: CODIGO_MUNICIPIO + Departamento_id)
CREATE TABLE municipalities (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  department_id BIGINT NOT NULL,
  codigo_dane VARCHAR(10) NULL,
  name VARCHAR(150) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK department_id -> departments.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- UNIQUE (department_id, codigo_dane)

-- localities: Localidades (solo aplica a Bogotá; seed desde Catalogos/(Bogota) Localidades.xlsx)
CREATE TABLE localities (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  municipality_id BIGINT NOT NULL,
  name VARCHAR(150) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK municipality_id -> municipalities.id  ON DELETE RESTRICT  ON UPDATE CASCADE

-- addresses: Direcciones polimórficas (organización y sucursal) — reemplaza la FK huérfana `locations` (D-P01)
CREATE TABLE addresses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  addressable_type VARCHAR(30) NOT NULL,   -- ORGANIZATION | BRANCH
  addressable_id BIGINT NOT NULL,
  municipality_id BIGINT NOT NULL,
  locality_id BIGINT NULL,                 -- solo si el municipio es Bogotá
  street TEXT NOT NULL,                    -- texto libre de vía (RN-BRA-020: ciudad/depto/país vienen de la jerarquía)
  address_type VARCHAR(30) NULL,           -- principal, facturación, etc. (RN-BRA-023)
  is_primary BOOLEAN NOT NULL DEFAULT false,   -- RN-004 / RN-BRA-018/019: una principal activa por entidad
  latitude DECIMAL(10,7) NULL,             -- GPS opcional (RN-BRA-022)
  longitude DECIMAL(10,7) NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK municipality_id -> municipalities.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK locality_id -> localities.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- índice (addressable_type, addressable_id); UNIQUE parcial: una is_primary=true activa por (addressable_type, addressable_id)

-- organization_contacts: pivote N:N Contacto↔Organización con atributos (D-P02 / L-08)
CREATE TABLE organization_contacts (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  contact_id BIGINT NOT NULL,              -- -> people.id (registro en rol de contacto)
  organization_id BIGINT NOT NULL,
  branch_id BIGINT NULL,                   -- vínculo opcional a sucursal (RN-018)
  position_id BIGINT NULL,                 -- cargo por vínculo (RN-189)
  relationship_type VARCHAR(30) NULL,      -- Empleado | Consultor | Externo (visto en UI)
  is_primary BOOLEAN NOT NULL DEFAULT false,   -- organización/vínculo principal
  start_date DATE NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK contact_id -> people.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK position_id -> positions.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- UNIQUE (contact_id, organization_id, branch_id)
  -- Reemplaza people.organization_id como relación de pertenencia; ese campo queda como "organización principal" derivada (is_primary=true) o se retira.

-- people: Personas relacionadas al sistema
CREATE TABLE people (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NULL,
  branch_id BIGINT NULL,
  position_id BIGINT NULL,
  document_type VARCHAR(20) NOT NULL DEFAULT CC,
  document_number VARCHAR(50) NOT NULL UNIQUE,
  first_name VARCHAR(100) NOT NULL,
  middle_name VARCHAR(100) NULL,
  last_name VARCHAR(100) NOT NULL,
  second_last_name VARCHAR(100) NULL,
  full_name VARCHAR(255) NULL DEFAULT generated,
  birth_date DATE NULL,
  gender VARCHAR(20) NULL,
  email VARCHAR(255) NULL UNIQUE,
  phone VARCHAR(50) NULL,
  address VARCHAR(255) NULL,
  location_id BIGINT NULL,
  photo_file_id BIGINT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK position_id -> positions.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK location_id -> locations.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK photo_file_id -> files.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- permissions: Permisos funcionales del sistema
CREATE TABLE permissions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  code VARCHAR(150) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  module VARCHAR(100) NOT NULL,
  action VARCHAR(50) NOT NULL,
  scope VARCHAR(50) NOT NULL DEFAULT tenant,
  description TEXT NULL,
  is_system BOOLEAN NOT NULL DEFAULT true,
  is_critical BOOLEAN NOT NULL DEFAULT false,
  priority_level INTEGER NOT NULL DEFAULT 1,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- positions: Cargos organizacionales
CREATE TABLE positions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NULL,
  branch_id BIGINT NULL,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  description TEXT NULL,
  hierarchy_level INTEGER NOT NULL DEFAULT 1,
  parent_position_id BIGINT NULL,
  requires_signature BOOLEAN NOT NULL DEFAULT false,
  is_environmental_responsible BOOLEAN NOT NULL DEFAULT false,
  is_critical_position BOOLEAN NOT NULL DEFAULT false,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK parent_position_id -> positions.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE CASCADE  ON UPDATE CASCADE

-- respel_statuses: Estados del flujo de aprobación de residuos
CREATE TABLE respel_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  code VARCHAR(50) NOT NULL,
  name VARCHAR(100) NOT NULL,
  description TEXT NULL,
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT FALSE,
  is_final BOOLEAN NOT NULL DEFAULT FALSE,
  is_approved_status BOOLEAN NOT NULL DEFAULT FALSE,
  is_rejected_status BOOLEAN NOT NULL DEFAULT FALSE,
  requires_commercial_review BOOLEAN NOT NULL DEFAULT FALSE,
  requires_environmental_review BOOLEAN NOT NULL DEFAULT FALSE,
  allows_service_request BOOLEAN NOT NULL DEFAULT FALSE,
  requires_additional_information BOOLEAN NOT NULL DEFAULT FALSE,
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- role_permissions: Relación entre roles y permisos
CREATE TABLE role_permissions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  role_id BIGINT NOT NULL,
  permission_id BIGINT NOT NULL,
  assigned_by BIGINT NULL,
  assigned_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at TIMESTAMPTZ NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK role_id -> roles.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK permission_id -> permissions.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK assigned_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- roles: Roles funcionales del sistema
CREATE TABLE roles (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  code VARCHAR(100) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL UNIQUE,
  description TEXT NULL,
  is_system BOOLEAN NOT NULL DEFAULT false,
  is_editable BOOLEAN NOT NULL DEFAULT true,
  priority_level INTEGER NOT NULL DEFAULT 1,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- security_logs: Registro de eventos de seguridad
CREATE TABLE security_logs (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NULL,
  tenant_organization_id BIGINT NULL,
  user_id BIGINT NULL,
  person_id BIGINT NULL,
  event_type VARCHAR(50) NOT NULL,
  result VARCHAR(20) NOT NULL DEFAULT SUCCESS,
  description TEXT NULL,
  ip_address INET NULL,
  user_agent TEXT NULL,
  device_fingerprint VARCHAR(255) NULL,
  country VARCHAR(100) NULL,
  city VARCHAR(100) NULL,
  session_id UUID NULL,
  resource_url VARCHAR(1000) NULL,
  request_method VARCHAR(10) NULL,
  correlation_id UUID NULL,
  metadata JSONB NULL DEFAULT '{}',
  risk_level VARCHAR(20) NOT NULL DEFAULT LOW,
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK person_id -> persons.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- service_statuses: Catálogo configurable estados servicios
-- Migración 2026_07_20_000004 (commit 6946c30). Alineado a la base real el 2026-11-18 (spec 017):
-- Columnas reales code/name (el DDL anterior aquí, con system_code/display_name y 9 columnas más, nunca se implementó).
-- DISCREPANCIA DOCUMENTAL sin resolver: el comentario de la migración dice que D-S15 confirmó textualmente "code, name, ...";
-- la nota D-S15 de la sección Solicitudes de este archivo nombra la variante como system_code/display_name. Verificar en Notion (Decisiones de Reconciliación).
-- organization_id NULL = catálogo GLOBAL (D-S02); con valor = estado personalizado de ese Gestor (patrón D-R05).
-- is_system_status (D-S05) = fila sembrada del catálogo base, NO "no editable" (eso es blocks_editing, RN-SOL-006).
CREATE TABLE service_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  organization_id BIGINT NULL,                     -- NULL = global (D-S02)
  code VARCHAR(50) NOT NULL,                       -- DRAFT, SUBMITTED, UNDER_REVIEW, INTERMEDIARY_APPROVED, APPROVED, REJECTED, SCHEDULED, IN_EXECUTION, COMPLETED, CANCELLED (ServiceStatusSeeder)
  name VARCHAR(120) NOT NULL,
  description TEXT NULL,
  sequence_order INTEGER NOT NULL DEFAULT 0,
  is_initial_status BOOLEAN NOT NULL DEFAULT false,
  is_terminal_status BOOLEAN NOT NULL DEFAULT false,
  is_system_status BOOLEAN NOT NULL DEFAULT false,
  blocks_editing BOOLEAN NOT NULL DEFAULT false,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT '{}',
  created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at TIMESTAMPTZ NULL
);
  -- UNIQUE (code) WHERE organization_id IS NULL AND deleted_at IS NULL          -- service_statuses_code_unique_global
  -- UNIQUE (organization_id, code) WHERE organization_id IS NOT NULL AND deleted_at IS NULL
  -- FK organization_id -> organizations.id  ON DELETE CASCADE
  -- Referenciada por waste_service_requests.service_status_id (ON DELETE RESTRICT) y organization_service_statuses.service_status_id (ON DELETE CASCADE)

-- third_party_certificates: Certificado que entregó un gestor externo (recepción EXTERNAL, spec 015), subido por la transportadora (NUEVO spec 021, migración 2026_11_25_000007; FR-026, FR-027, research R3, Clarification 4)
CREATE TABLE third_party_certificates (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE,
  tenant_organization_id BIGINT NOT NULL,         -- transportadora que sube
  service_request_id BIGINT NOT NULL,
  external_gestor_organization_id BIGINT NOT NULL, -- gestor de referencia de la recepción EXTERNAL
  generator_organization_id BIGINT NOT NULL,      -- visibilidad
  generator_branch_id BIGINT NOT NULL,
  file_id BIGINT NOT NULL,                        -- files (entity_type y file_category THIRD_PARTY_CERTIFICATE); PDF <= 10 MB (servicio)
  external_certificate_number VARCHAR(100) NOT NULL,
  external_issued_on DATE NOT NULL,               -- <= hoy (servicio)
  external_gestor_name VARCHAR(255) NOT NULL,
  is_current BOOLEAN NOT NULL DEFAULT true,
  replaces_id BIGINT NULL,                        -- el que reemplaza
  replacement_reason TEXT NULL,                   -- obligatorio (1–2000) si replaces_id
  uploaded_by BIGINT NOT NULL,
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE INDEX third_party_certificates_current_unique (service_request_id, external_gestor_organization_id) WHERE is_current
  -- INDEX (tenant_organization_id); INDEX (generator_organization_id, is_current); INDEX (service_request_id)
  -- CHECK third_party_certificates_replacement_check: (replaces_id IS NULL AND replacement_reason IS NULL)
  --   OR (replaces_id IS NOT NULL AND replaces_id <> id AND replacement_reason IS NOT NULL AND char_length(btrim(replacement_reason)) > 0 AND char_length(replacement_reason) <= 2000)
  -- TRIGGER third_party_certificates_guard: BEFORE UPDATE OR DELETE -> sin DELETE; el único UPDATE permitido es is_current true -> false (con updated_at) al reemplazarse (FR-027)
  -- FK tenant_organization_id, external_gestor_organization_id, generator_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK service_request_id -> waste_service_requests.id  ON DELETE RESTRICT
  -- FK generator_branch_id -> branches.id  ON DELETE RESTRICT
  -- FK file_id -> files.id  ON DELETE RESTRICT
  -- FK replaces_id -> third_party_certificates.id  ON DELETE RESTRICT
  -- FK uploaded_by -> users.id  ON DELETE RESTRICT

-- transport_route_stops: Paradas de una agrupación (GROUP) o de un recorrido (TRIP)
-- Migraciones 2026_07_20_000017 (base), 2026_11_10_000002 (spec 012, R1/R6/R9/R12/R15) y 2026_11_11_000003 (spec 012b, tramos).
-- Filas anteriores a la spec 012: stop_type PICKUP, execution_status NULL.
CREATE TABLE transport_route_stops (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  transport_route_id BIGINT NOT NULL,
  transport_schedule_id BIGINT NULL UNIQUE,       -- spec 012: pasa a NULL-able (NULL en descargues); conserva el UNIQUE (una programación en una sola parada)
  stop_sequence INTEGER NOT NULL,
  observations TEXT NULL,
  stop_type VARCHAR(20) NOT NULL DEFAULT 'PICKUP', -- spec 012: PICKUP (recolección) | UNLOAD (descargue en planta)
  unload_branch_id BIGINT NULL,                   -- spec 012: planta del descargue (solo UNLOAD)
  unload_stop_id BIGINT NULL,                     -- spec 012 (FR-004): en PICKUP, descargue asignado (primer descargue posterior compatible); lo calcula el servidor
  unload_request_id BIGINT NULL,                  -- spec 012: en UNLOAD, la UR de esa planta (al confirmar)
  planned_arrival_at TIMESTAMPTZ NULL,            -- spec 012: llegada estimada a la planta (UNLOAD) -> unload_requests.estimated_arrival_at
  leg_km DECIMAL(10,2) NULL,                      -- spec 012: km del tramo desde la parada anterior (o la base)
  execution_status VARCHAR(20) NULL,              -- spec 012: NULL en GROUP. PICKUP: PENDING -> COLLECTED | NOT_COLLECTED | CANCELLED; UNLOAD: PENDING -> UNLOADED | SKIPPED
  not_collected_reason TEXT NULL,                 -- spec 012: obligatorio en NOT_COLLECTED
  executed_at TIMESTAMPTZ NULL,                   -- spec 012: ejecución web en nombre del conductor
  executed_by BIGINT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  leg_km_source VARCHAR(20) NULL,                 -- spec 012b (FR-008/FR-010): CALCULATED | MANUAL; NULL = sin km o cálculo pendiente. Backfill: MANUAL donde leg_km no es NULL
  leg_duration_seconds INTEGER NULL,              -- spec 012b: solo en CALCULATED
  leg_geometry TEXT NULL,                         -- spec 012b: polyline precisión 5 (SC-007), solo en CALCULATED
  leg_km_signature VARCHAR(64) NULL,              -- spec 012b (R4): sha256(proveedor|perfil|origen|destino); si cambia, el CALCULATED se vacía
  leg_km_provider VARCHAR(30) NULL,               -- spec 012b: ors, fake, ...
  leg_calculated_at TIMESTAMPTZ NULL
);
  -- CHECK transport_route_stops_leg_km_source_check: leg_km_source IS NULL OR IN ('CALCULATED','MANUAL')  -- spec 012b
  -- CHECK transport_route_stops_leg_km_calculated_check: leg_km_source IS DISTINCT FROM 'CALCULATED' OR leg_km IS NOT NULL  -- spec 012b
  -- CONSTRAINT transport_route_stops_route_sequence_unique UNIQUE (transport_route_id, stop_sequence) DEFERRABLE INITIALLY DEFERRED  -- spec 012 (R9): renumerar en una transacción sin colisiones
  -- CHECK transport_route_stops_type_check: (stop_type = 'PICKUP' AND transport_schedule_id IS NOT NULL AND unload_branch_id IS NULL) OR (stop_type = 'UNLOAD' AND transport_schedule_id IS NULL AND unload_branch_id IS NOT NULL)
  -- CHECK transport_route_stops_execution_status_check: execution_status IS NULL OR IN ('PENDING','COLLECTED','NOT_COLLECTED','CANCELLED','UNLOADED','SKIPPED')
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE
  -- FK transport_route_id -> transport_routes.id  ON DELETE CASCADE
  -- FK transport_schedule_id -> transport_schedules.id  ON DELETE RESTRICT
  -- FK unload_branch_id -> branches.id  ON DELETE RESTRICT
  -- FK unload_stop_id -> transport_route_stops.id  ON DELETE SET NULL
  -- FK unload_request_id -> unload_requests.id  ON DELETE SET NULL
  -- FK executed_by -> users.id  ON DELETE SET NULL

-- transport_route_checkpoints: Marcas de paso del recorrido (NUEVO spec 014, migraciones 2026_11_13_000001 y backfill 000004;
-- CU-035.5, CU-037.3, RN-184 a RN-187, RN-TRA-004 a RN-TRA-008). Llena el gap "no existe entidad de ejecución de transporte".
-- Llegada (ARRIVAL) y salida (DEPARTURE) de cada parada; la salida del punto de inicio es la fila con transport_route_stop_id NULL
-- y pone el recorrido En ruta (transport_routes.started_at = su recorded_at); la salida del último punto lo finaliza (finished_at).
-- Orden estricto (aplicación): llegada -> resultado (COLLECTED/NOT_COLLECTED/UNLOADED) -> salida; la salida de un PICKUP COLLECTED exige manifiesto firmado.
-- Solo inserción; la única modificación permitida es anular una vez (motivo obligatorio). Las columnas offline quedan para la app móvil.
CREATE TABLE transport_route_checkpoints (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,         -- = transport_routes.organization_id (transportador)
  transport_route_id BIGINT NOT NULL,
  transport_route_stop_id BIGINT NULL,            -- NULL = punto de inicio (solo DEPARTURE)
  checkpoint_type VARCHAR(20) NOT NULL,           -- ARRIVAL | DEPARTURE
  recorded_at TIMESTAMPTZ NOT NULL,               -- hora del servidor (RN-186); se muestra siempre en America/Bogota
  recorded_by BIGINT NULL,                        -- NULL solo con source = BACKFILL
  source VARCHAR(20) NOT NULL DEFAULT 'USER',     -- USER | BACKFILL ("completada al desplegar")
  sync_status VARCHAR(30) NOT NULL DEFAULT 'SYNCED', -- reservado para la app móvil (RN-184), patrón vehicle_checkins
  device_captured_at TIMESTAMPTZ NULL,            -- reservado para la app móvil
  offline_integrity_hash VARCHAR(128) NULL,       -- reservado para la app móvil (RN-185)
  voided_at TIMESTAMPTZ NULL,
  voided_by BIGINT NULL,
  void_reason TEXT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at ni deleted_at
);
  -- CHECK transport_route_checkpoints_type_check: checkpoint_type IN ('ARRIVAL','DEPARTURE')
  -- CHECK transport_route_checkpoints_source_check: source IN ('USER','BACKFILL')
  -- CHECK transport_route_checkpoints_start_departure_check: transport_route_stop_id IS NOT NULL OR checkpoint_type = 'DEPARTURE'
  -- CHECK transport_route_checkpoints_recorded_by_check: source = 'BACKFILL' OR recorded_by IS NOT NULL
  -- CHECK transport_route_checkpoints_void_check: voided_at, voided_by y void_reason todos o ninguno
  -- UNIQUE INDEX transport_route_checkpoints_active_unique (transport_route_id, COALESCE(transport_route_stop_id, 0), checkpoint_type) WHERE voided_at IS NULL
  -- INDEX (transport_route_id, recorded_at)
  -- TRIGGER transport_route_checkpoints_append_only: BEFORE UPDATE OR DELETE -> excepción salvo fijar voided_* una sola vez (RN-187)
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK transport_route_id -> transport_routes.id  ON DELETE RESTRICT
  -- FK transport_route_stop_id -> transport_route_stops.id  ON DELETE RESTRICT
  -- FK recorded_by, voided_by -> users.id  ON DELETE RESTRICT
  -- Spec 014 además: rol de sistema CONDUCTOR_AUXILIAR (roles, tenant NULL) y permisos transport_routes.execute,
  -- transport_routes.read_assigned y transport_routes.void_checkpoint (datos sembrados, no DDL).

-- transport_route_segments: Tramos del recorrido (NUEVO spec 016, migraciones 2026_11_15_000001, backfill 000002 y guard 000003;
-- research R1, FR-011, decisiones 2 y 3). Cada fila es un período con un vehículo y una tripulación: START al salir del inicio
-- (misma transacción que la salida de la spec 014), TRANSFER (transbordo: cambia el vehículo) o CREW_CHANGE (cambia conductor/auxiliar).
-- El tramo vigente es el de mayor sequence; las columnas de transport_routes siguen siendo los recursos vigentes.
-- Habilita la firma remota de Logística en manifiestos generados antes del tramo (aclaraciones 5 y 18) y la solo lectura de quien sale (R7).
-- El motivo solo lo ven Logística/Administrador del transportador y la auditoría (aclaraciones 10 y 19).
CREATE TABLE transport_route_segments (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,         -- = transport_routes.organization_id (transportador)
  transport_route_id BIGINT NOT NULL,
  sequence INTEGER NOT NULL,
  kind VARCHAR(20) NOT NULL,                      -- START | TRANSFER | CREW_CHANGE
  vehicle_id BIGINT NOT NULL,
  transport_personnel_id BIGINT NOT NULL,         -- conductor del tramo
  assistant_personnel_id BIGINT NULL,             -- auxiliar del tramo
  started_at TIMESTAMPTZ NOT NULL,                -- hora del servidor (en START, la salida del inicio)
  recorded_by BIGINT NULL,                        -- NULL solo con source = BACKFILL
  reason TEXT NULL,                               -- obligatorio salvo en START
  source VARCHAR(20) NOT NULL DEFAULT 'USER',     -- USER | BACKFILL (START de recorridos EJEC/FIN previos, recursos actuales)
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at ni deleted_at
);
  -- CHECK transport_route_segments_kind_check: kind IN ('START','TRANSFER','CREW_CHANGE')
  -- CHECK transport_route_segments_source_check: source IN ('USER','BACKFILL')
  -- CHECK transport_route_segments_reason_check: kind = 'START' OR reason IS NOT NULL
  -- CHECK transport_route_segments_recorded_by_check: source = 'BACKFILL' OR recorded_by IS NOT NULL
  -- CHECK transport_route_segments_assistant_differs_check: assistant_personnel_id IS NULL OR assistant_personnel_id <> transport_personnel_id
  -- UNIQUE (transport_route_id, sequence)
  -- TRIGGER transport_route_segments_append_only: BEFORE UPDATE OR DELETE (FOR EACH ROW) y BEFORE TRUNCATE (FOR EACH STATEMENT, 000003) -> excepción (sin anulación)
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK transport_route_id -> transport_routes.id  ON DELETE RESTRICT
  -- FK vehicle_id -> vehicles.id  ON DELETE RESTRICT
  -- FK transport_personnel_id, assistant_personnel_id -> transport_personnel.id  ON DELETE RESTRICT
  -- FK recorded_by -> users.id  ON DELETE RESTRICT
  -- Spec 016 además (datos sembrados, no DDL): TransportScheduleWorkflowSeeder agrega CONF->BOR, EJEC->BOR y EJEC->CONF automáticas
  -- en el workflow de programación; solo las aplica el traspaso de paradas (aclaración 11, guard TRANSFER_ONLY_TRANSITIONS).

-- user_invitations: Invitación de activación de un usuario PENDING_ACTIVATION (CU-006.1). Gap de este documento hasta la spec 001.
-- Migraciones 2026_07_14_120000 (base) y 2026_11_19_000003 (spec 001, R5/R10.5). Una fila por usuario (upsert por user_id).
CREATE TABLE user_invitations (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  user_id BIGINT NOT NULL UNIQUE,
  token_hash VARCHAR(255) NOT NULL,               -- bcrypt del token; el token nunca se guarda en claro
  token_lookup CHAR(64) NULL UNIQUE,              -- spec 001: HMAC-SHA256 del token con clave derivada de APP_KEY ('ecolink:invitation-lookup:v1'); NULL solo en invitaciones previas (fallback hasta despliegue + 7 días)
  invited_by BIGINT NULL,
  expires_at TIMESTAMPTZ NOT NULL,                -- 7 días por defecto; 30 desde la carga masiva y su corrección de correo (FR-011, FR-023)
  accepted_at TIMESTAMPTZ NULL,                   -- se fija con UPDATE condicional (uso único, FR-025)
  resend_count INTEGER NOT NULL DEFAULT 0,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK user_id -> users.id  ON DELETE CASCADE
  -- FK invited_by -> users.id  ON DELETE SET NULL
  -- Spec 001 FR-025: la fila pendiente se borra al desactivar al usuario o cambiarle el correo; solo se acepta si el usuario sigue PENDING_ACTIVATION.

-- generator_bulk_imports: Carga masiva de Generadores procesada en la cola bulk-import (spec 001)
-- Migración 2026_11_19_000001. Sin fila en files (files.file_hash_sha256 es UNIQUE): el archivo es transitorio, disco bulk_imports.
CREATE TABLE generator_bulk_imports (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(), -- única clave expuesta por la API
  tenant_organization_id BIGINT NULL,             -- tenant del actor; NULL para staff
  acting_organization_id BIGINT NOT NULL,         -- en cuyo nombre se ejecuta
  created_by BIGINT NOT NULL,
  link_as VARCHAR(20) NULL,                       -- gestor | subgestor (efectivo, resuelto al subir)
  status VARCHAR(20) NOT NULL,                    -- QUEUED -> PROCESSING -> COMPLETED | FAILED
  original_filename VARCHAR(255) NOT NULL,
  file_sha256 CHAR(64) NOT NULL,
  file_size_bytes BIGINT NOT NULL,
  storage_disk VARCHAR(50) NOT NULL,
  stored_path VARCHAR(500) NULL,                  -- NULL tras la limpieza de 30 días (FR-018)
  file_purged_at TIMESTAMPTZ NULL,
  total_rows INTEGER NULL,
  total_groups INTEGER NULL,
  next_group_index INTEGER NOT NULL DEFAULT 0,    -- cursor de reanudación, avanzado en la transacción de cada grupo
  processed_rows INTEGER NOT NULL DEFAULT 0,
  created_count INTEGER NOT NULL DEFAULT 0,
  linked_existing_count INTEGER NOT NULL DEFAULT 0,
  error_count INTEGER NOT NULL DEFAULT 0,
  parse_errors JSONB NOT NULL DEFAULT '[]',
  failure_reason VARCHAR(255) NULL,
  failed_at_row INTEGER NULL,
  request_ip VARCHAR(45) NULL,                    -- contexto de auditoría para el job (R6)
  request_user_agent VARCHAR(500) NULL,
  started_at TIMESTAMPTZ NULL,
  finished_at TIMESTAMPTZ NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- CHECK generator_bulk_imports_status_check: status IN ('QUEUED','PROCESSING','COMPLETED','FAILED')
  -- INDEX (created_by, created_at DESC), (acting_organization_id, created_at DESC), (created_at)
  -- FK tenant_organization_id, acting_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK created_by -> users.id  ON DELETE RESTRICT

-- generator_bulk_import_items: Resultado de cada Generador (grupo) de una carga; sin contraseñas (FR-012)
-- Migración 2026_11_19_000002.
CREATE TABLE generator_bulk_import_items (
  id BIGINT PK AUTOINCREMENT,
  generator_bulk_import_id BIGINT NOT NULL,
  group_index INTEGER NOT NULL,
  first_row INTEGER NOT NULL,                     -- fila de Excel del grupo
  outcome VARCHAR(20) NOT NULL,                   -- CREATED | LINKED_EXISTING | ERROR
  tax_id VARCHAR(50) NOT NULL,
  legal_name VARCHAR(255) NOT NULL,               -- del archivo, nunca de la base (FR-006)
  organization_id BIGINT NULL,                    -- solo CREATED
  branches_created INTEGER NOT NULL DEFAULT 0,
  invited_user_id BIGINT NULL,                    -- solo CREATED
  invited_username VARCHAR(100) NULL,
  invited_email VARCHAR(255) NULL,                -- normalizado; se actualiza al corregir el correo (FR-023)
  error_message VARCHAR(500) NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at
);
  -- CHECK generator_bulk_import_items_outcome_check: outcome IN ('CREATED','LINKED_EXISTING','ERROR')
  -- UNIQUE generator_bulk_import_items_import_group_unique (generator_bulk_import_id, group_index)
  -- FK generator_bulk_import_id -> generator_bulk_imports.id  ON DELETE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK invited_user_id -> users.id  ON DELETE RESTRICT

-- waste_bulk_imports: Carga masiva de Residuos procesada en la cola bulk-import (spec 018)
-- Migración 2026_11_21_000001. Mismo diseño que generator_bulk_imports; disco bulk_imports compartido.
CREATE TABLE waste_bulk_imports (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  uploader_organization_id BIGINT NULL,           -- tenant de quien subió; NULL para staff (visibilidad y revalidación, R3/R4)
  acting_organization_id BIGINT NOT NULL,         -- dueña de los residuos
  created_by BIGINT NOT NULL,
  status VARCHAR(20) NOT NULL,                    -- QUEUED -> PROCESSING -> COMPLETED | FAILED
  original_filename VARCHAR(255) NOT NULL,
  file_sha256 CHAR(64) NOT NULL,
  file_size_bytes BIGINT NOT NULL,
  storage_disk VARCHAR(50) NOT NULL,
  stored_path VARCHAR(500) NULL,                  -- NULL tras la limpieza de 30 días
  file_purged_at TIMESTAMPTZ NULL,
  total_rows INTEGER NULL,
  total_valid_rows INTEGER NULL,                  -- límite del cursor
  next_row_index INTEGER NOT NULL DEFAULT 0,      -- cursor, avanzado en la transacción de cada residuo (sin duplicados)
  processed_rows INTEGER NOT NULL DEFAULT 0,
  created_count INTEGER NOT NULL DEFAULT 0,
  error_count INTEGER NOT NULL DEFAULT 0,
  parse_errors JSONB NOT NULL DEFAULT '[]',
  failure_reason VARCHAR(255) NULL,
  failed_at_row INTEGER NULL,
  request_ip VARCHAR(45) NULL,
  request_user_agent VARCHAR(500) NULL,
  started_at TIMESTAMPTZ NULL,
  finished_at TIMESTAMPTZ NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- CHECK waste_bulk_imports_status_check: status IN ('QUEUED','PROCESSING','COMPLETED','FAILED')
  -- INDEX (created_by, created_at DESC), (uploader_organization_id, created_at DESC), (acting_organization_id, created_at DESC), (created_at)
  -- FK uploader_organization_id, acting_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK created_by -> users.id  ON DELETE RESTRICT

-- waste_bulk_import_items: Resultado de cada fila válida de una carga de Residuos (spec 018)
-- Migración 2026_11_21_000002.
CREATE TABLE waste_bulk_import_items (
  id BIGINT PK AUTOINCREMENT,
  waste_bulk_import_id BIGINT NOT NULL,
  row_index INTEGER NOT NULL,                     -- índice en la lista de filas válidas
  excel_row INTEGER NOT NULL,
  outcome VARCHAR(20) NOT NULL,                   -- CREATED | ERROR
  waste_id BIGINT NULL,                           -- solo CREATED
  waste_name VARCHAR(255) NULL,                   -- copia para el resultado
  waste_code VARCHAR(100) NULL,
  branch_name VARCHAR(255) NULL,                  -- NULL = todas las sedes
  waste_danger_name VARCHAR(255) NULL,
  error_message VARCHAR(500) NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at
);
  -- CHECK waste_bulk_import_items_outcome_check: outcome IN ('CREATED','ERROR')
  -- UNIQUE waste_bulk_import_items_import_row_unique (waste_bulk_import_id, row_index)
  -- FK waste_bulk_import_id -> waste_bulk_imports.id  ON DELETE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE SET NULL

-- transport_routes: Agrupación del Tablero de Despacho (GROUP) o recorrido de recolección del planificador (TRIP)
-- Migraciones 2026_07_20_000016 (base), 2026_11_10_000001 (spec 012, R1) y 2026_11_11_000004/000005 (spec 012b). Filas anteriores: GROUP.
-- Workflow TRANSPORT_ROUTE (binding transport_status_id -> transport_statuses), solo para TRIP.
CREATE TABLE transport_routes (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  route_code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  route_date DATE NULL,                           -- en TRIP: día de departure_at en America/Bogota
  observations TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL,
  route_kind VARCHAR(20) NOT NULL DEFAULT 'GROUP', -- spec 012: GROUP | TRIP
  transport_status_id BIGINT NULL,                -- spec 012: BOR, CONF, EJEC, FIN, CANC; NULL en GROUP
  vehicle_id BIGINT NULL,                         -- spec 012 (FR-001)
  transport_personnel_id BIGINT NULL,             -- spec 012: conductor
  assistant_personnel_id BIGINT NULL,             -- spec 012: auxiliar opcional, distinto del conductor
  start_branch_id BIGINT NULL,                    -- spec 012 (FR-002): punto de partida; default vehicles.branch_id
  departure_at TIMESTAMPTZ NULL,
  planned_end_at TIMESTAMPTZ NULL,                -- spec 012 (FR-005): para advertir cruces
  return_leg_km DECIMAL(10,2) NULL,               -- spec 012: tramo de regreso a la base, opcional
  total_km DECIMAL(10,2) NULL,                    -- spec 012: suma de tramos (precalculado)
  km_is_partial BOOLEAN NOT NULL DEFAULT true,    -- spec 012 (US8): algún tramo sin km
  pickup_count INTEGER NOT NULL DEFAULT 0,        -- spec 012: precalculado para el tablero
  unload_count INTEGER NOT NULL DEFAULT 0,
  planned_max_load_kg DECIMAL(18,3) NULL,         -- spec 012 (FR-012): máximo de carga a bordo; en ejecución usa lo real
  planned_max_load_m3 DECIMAL(18,3) NULL,
  has_missing_weight BOOLEAN NOT NULL DEFAULT false,
  has_missing_volume BOOLEAN NOT NULL DEFAULT false,
  version INTEGER NOT NULL DEFAULT 1,             -- spec 012 (FR-026): concurrencia optimista (expected_version, 409)
  confirmed_at TIMESTAMPTZ NULL,
  confirmed_by BIGINT NULL,
  started_at TIMESTAMPTZ NULL,
  started_by BIGINT NULL,
  finished_at TIMESTAMPTZ NULL,
  finished_by BIGINT NULL,
  cancelled_at TIMESTAMPTZ NULL,
  cancelled_by BIGINT NULL,
  cancellation_reason TEXT NULL,                  -- spec 012 (FR-024): obligatorio al cancelar
  return_leg_km_source VARCHAR(20) NULL,          -- spec 012b: CALCULATED | MANUAL. Backfill: MANUAL donde return_leg_km no es NULL
  return_leg_duration_seconds INTEGER NULL,       -- spec 012b
  return_leg_geometry TEXT NULL,                  -- spec 012b: polyline5
  return_leg_km_signature VARCHAR(64) NULL,       -- spec 012b
  return_leg_km_provider VARCHAR(30) NULL,        -- spec 012b
  return_leg_calculated_at TIMESTAMPTZ NULL,
  total_duration_seconds INTEGER NULL,            -- spec 012b: suma de duraciones calculadas (informativo, sin tiempos de atención)
  km_calc_status VARCHAR(20) NOT NULL DEFAULT 'IDLE', -- spec 012b: IDLE | PENDING | DONE | PARTIAL | UNAVAILABLE | QUOTA_EXCEEDED | NOT_CONFIGURED
  km_calc_version INTEGER NULL,                   -- spec 012b (R4): version para la que se pidió; el job no sube version
  km_calc_requested_at TIMESTAMPTZ NULL,
  km_calc_finished_at TIMESTAMPTZ NULL,
  km_calc_message TEXT NULL,
  branch_location_changed_at TIMESTAMPTZ NULL     -- spec 012b (000005, M3 seguridad 2026-11-10): otra organización cambió la ubicación de una sede del recorrido -> aviso BRANCH_LOCATION_CHANGED
);
  -- CHECK transport_routes_return_leg_km_source_check: return_leg_km_source IS NULL OR IN ('CALCULATED','MANUAL')  -- spec 012b
  -- CHECK transport_routes_return_leg_km_calculated_check: return_leg_km_source IS DISTINCT FROM 'CALCULATED' OR return_leg_km IS NOT NULL  -- spec 012b
  -- CHECK transport_routes_km_calc_status_check: km_calc_status IN ('IDLE','PENDING','DONE','PARTIAL','UNAVAILABLE','QUOTA_EXCEEDED','NOT_CONFIGURED')  -- spec 012b
  -- CHECK transport_routes_route_kind_check: route_kind IN ('GROUP','TRIP')
  -- CHECK transport_routes_trip_required_check: route_kind <> 'TRIP' OR (transport_status_id, vehicle_id, transport_personnel_id, start_branch_id, departure_at NOT NULL)  -- D-PRG-03: vehículo y conductor nunca NULL, también en Borrador
  -- CHECK transport_routes_assistant_differs_check: assistant_personnel_id IS NULL OR assistant_personnel_id <> transport_personnel_id
  -- INDEX (organization_id, route_kind, route_date), (vehicle_id, route_date), (transport_personnel_id, route_date)
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK transport_status_id -> transport_statuses.id  ON DELETE RESTRICT
  -- FK vehicle_id -> vehicles.id  ON DELETE RESTRICT
  -- FK transport_personnel_id -> transport_personnel.id  ON DELETE RESTRICT
  -- FK assistant_personnel_id -> transport_personnel.id  ON DELETE RESTRICT
  -- FK start_branch_id -> branches.id  ON DELETE RESTRICT
  -- FK created_by / updated_by / confirmed_by / started_by / finished_by / cancelled_by -> users.id  ON DELETE SET NULL

-- transport_schedule_items: Detalle de residuos programados para transporte
CREATE TABLE transport_schedule_items (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  transport_schedule_id BIGINT NOT NULL,
  waste_service_request_item_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  scheduled_quantity NUMERIC(18,3) NOT NULL DEFAULT 0,
  unit_of_measure VARCHAR(20) NOT NULL DEFAULT KG,
  estimated_weight_kg NUMERIC(18,3) NULL,
  estimated_volume_m3 NUMERIC(18,3) NULL,         -- spec 012 (R4): lo calcula el servidor (LoadMeasurementService); NULL = sin dato
  actual_quantity NUMERIC(18,3) NULL,             -- spec 012 (FR-028, migración 2026_11_10_000003): cantidad real al marcar Recogido, en la unidad del ítem
  actual_weight_kg NUMERIC(18,3) NULL,            -- spec 012: real convertido a kg (NULL = sin dato)
  actual_volume_m3 NUMERIC(18,3) NULL,            -- spec 012: real convertido a m³ (NULL = sin dato)
  container_quantity INTEGER NULL,
  packaging_type VARCHAR(100) NULL,
  length_cm NUMERIC(10,2) NULL,
  width_cm NUMERIC(10,2) NULL,
  height_cm NUMERIC(10,2) NULL,
  requires_special_handling BOOLEAN NOT NULL DEFAULT FALSE,
  observations TEXT NULL,
  route_sequence INTEGER NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,        -- spec 012: se apaga solo al pasar la programación a CANC (libera el índice transport_schedule_items_active_unique); en FIN sigue activo
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK transport_schedule_id -> transport_schedules.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_service_request_item_id -> waste_service_request_items.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_id -> wastes.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- transport_schedules: Programación logística de transporte de residuos
CREATE TABLE transport_schedules (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  waste_service_request_id BIGINT NOT NULL,
  transport_status_id BIGINT NOT NULL,
  schedule_number VARCHAR(50) NOT NULL UNIQUE,
  source_branch_id BIGINT NOT NULL,
  destination_branch_id BIGINT NULL,              -- spec 012 (migración 2026_11_10_000003): NULL-able; recolección en Borrador sin descargue aún. En recorridos = unload_branch_id del descargue asignado; el flujo viejo lo sigue exigiendo por validación
  vehicle_id BIGINT NULL,
  transport_personnel_id BIGINT NULL,
  assistant_personnel_id BIGINT NULL, -- auxiliar de transporte (decisión del usuario 2026-09-28; opcional, sin RN que lo exija)
  planned_pickup_date DATE NOT NULL,
  pickup_window_start TIMESTAMPTZ NULL,
  pickup_window_end TIMESTAMPTZ NULL,
  planned_departure_at TIMESTAMPTZ NULL,
  planned_arrival_at TIMESTAMPTZ NULL,
  priority VARCHAR(20) NOT NULL DEFAULT NORMAL,
  estimated_weight_kg NUMERIC(18,3) NOT NULL DEFAULT 0,
  estimated_volume_m3 NUMERIC(18,3) NULL,
  reserved_vehicle_capacity_percent NUMERIC(5,2) NULL,
  requires_platform_vehicle BOOLEAN NOT NULL DEFAULT FALSE,
  requires_special_handling BOOLEAN NOT NULL DEFAULT FALSE,
  planned_distance_km NUMERIC(10,2) NULL,
  planned_duration_minutes INTEGER NULL,
  route_notes TEXT NULL,
  logistics_observations TEXT NULL,
  version_number INTEGER NOT NULL DEFAULT 1,
  parent_schedule_id BIGINT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_service_request_id -> waste_service_requests.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK transport_status_id -> transport_service_statuses.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK source_branch_id -> branches.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK destination_branch_id -> branches.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK vehicle_id -> vehicles.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK transport_personnel_id -> transport_personnel.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK assistant_personnel_id -> transport_personnel.id  ON DELETE RESTRICT  ON UPDATE ??SIN DEFINIR??
  -- FK parent_schedule_id -> transport_schedules.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- transport_statuses: Estados del proceso de transporte
CREATE TABLE transport_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  code VARCHAR(50) NOT NULL,
  name VARCHAR(100) NOT NULL,
  description TEXT NULL,
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT FALSE,
  is_final BOOLEAN NOT NULL DEFAULT FALSE,
  requires_schedule BOOLEAN NOT NULL DEFAULT FALSE,
  requires_vehicle BOOLEAN NOT NULL DEFAULT FALSE,
  requires_load_manifest BOOLEAN NOT NULL DEFAULT FALSE,
  requires_unload_manifest BOOLEAN NOT NULL DEFAULT FALSE,
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- treatments: Catálogo de tratamientos ambientales
CREATE TABLE treatments (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  treatment_type VARCHAR(50) NOT NULL DEFAULT DISPOSAL,
  parent_treatment_id BIGINT NULL,
  requires_environmental_license BOOLEAN NOT NULL DEFAULT true,
  requires_special_transport BOOLEAN NOT NULL DEFAULT false,
  allows_recovery BOOLEAN NOT NULL DEFAULT false,
  requires_certificate BOOLEAN NOT NULL DEFAULT true,
  requires_weight_control BOOLEAN NOT NULL DEFAULT true,
  min_temperature DECIMAL(8,2) NULL,
  max_temperature DECIMAL(8,2) NULL,
  temperature_unit VARCHAR(10) NULL DEFAULT C,
  risk_level VARCHAR(20) NULL DEFAULT MEDIUM,
  estimated_processing_time_hours DECIMAL(8,2) NULL,
  is_system BOOLEAN NOT NULL DEFAULT false,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK parent_treatment_id -> treatments.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE CASCADE  ON UPDATE CASCADE

-- users: Usuarios del sistema
CREATE TABLE users (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NULL,
  branch_id BIGINT NULL,
  person_id BIGINT NULL UNIQUE,
  username VARCHAR(100) NOT NULL UNIQUE,
  email VARCHAR(255) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  status_usuario_id BIGINT NOT NULL,
  last_login_at TIMESTAMPTZ NULL,
  failed_login_attempts INTEGER NOT NULL DEFAULT 0,
  locked_until TIMESTAMPTZ NULL,
  must_change_password BOOLEAN NOT NULL DEFAULT false,  -- añadida 2026-08-11 (Cambio de contraseña obligatorio en el primer login), no estaba en el diccionario original; migración `2026_08_11_000002_add_must_change_password_to_users_table`
  mfa_enabled BOOLEAN NOT NULL DEFAULT false,
  mfa_secret VARCHAR(255) NULL,
  email_verified_at TIMESTAMPTZ NULL,
  avatar_file_id BIGINT NULL,
  metadata JSONB NULL DEFAULT {},
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK person_id -> people.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK status_usuario_id -> user_statuses.id  ON DELETE RESTRICT  ON UPDATE CASCADE   -- (T-05: catálogo renombrado status_usuario -> user_statuses; homologar la columna a user_status_id al implementar)
  -- FK avatar_file_id -> files.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- vehicles: Vehículos utilizados en operaciones de transporte
CREATE TABLE vehicles (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  branch_id BIGINT NULL,
  code VARCHAR(50) NULL UNIQUE,
  plate_number VARCHAR(20) NOT NULL UNIQUE,
  vin VARCHAR(100) NULL UNIQUE,
  vehicle_type VARCHAR(50) NOT NULL DEFAULT TRUCK,
  brand VARCHAR(100) NULL,
  model VARCHAR(100) NULL,
  manufacturing_year INTEGER NULL,
  max_load_capacity DECIMAL(12,2) NULL DEFAULT 0,
  capacity_unit VARCHAR(20) NOT NULL DEFAULT KG,
  max_volume_m3 DECIMAL(12,3) NULL,               -- spec 012 (FR-010, R4, migración 2026_11_10_000004): capacidad en m³, opcional. La capacidad en kg sale de max_load_capacity solo con capacity_unit KG/TON (S2)
  supports_hazmat BOOLEAN NOT NULL DEFAULT false,
  has_gps BOOLEAN NOT NULL DEFAULT false,
  operational_status VARCHAR(30) NOT NULL DEFAULT ACTIVE,
  soat_expiration_date DATE NULL,
  technical_inspection_expiration DATE NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE CASCADE  ON UPDATE CASCADE

-- waste_service_request_items: Detalle residuos solicitud servicio
CREATE TABLE waste_service_request_items (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  service_request_id BIGINT NOT NULL,
  item_sequence INTEGER NOT NULL DEFAULT 1,
  waste_id BIGINT NOT NULL,
  waste_treatment_approval_id BIGINT NULL,
  waste_name_snapshot VARCHAR(255) NOT NULL,
  waste_code_snapshot VARCHAR(100) NULL,
  treatment_snapshot VARCHAR(255) NULL,
  estimated_quantity DECIMAL(14,2) NULL,
  actual_quantity DECIMAL(14,2) NULL,
  estimated_weight DECIMAL(14,2) NULL,
  actual_weight DECIMAL(14,2) NULL,
  weight_unit VARCHAR(10) NOT NULL DEFAULT KG,
  packaging_type VARCHAR(100) NULL,
  physical_state VARCHAR(30) NULL,
  stackable BOOLEAN NOT NULL DEFAULT false,
  requires_forklift BOOLEAN NOT NULL DEFAULT false,
  requires_isolation BOOLEAN NOT NULL DEFAULT false,
  height DECIMAL(10,2) NULL,
  width DECIMAL(10,2) NULL,
  length DECIMAL(10,2) NULL,
  calculated_volume DECIMAL(14,3) NULL,
  item_status VARCHAR(30) NOT NULL DEFAULT PENDING,
  observations TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  -- spec 014 (migración 2026_11_13_000003, US5, aclaraciones 16–20): residuo adicional agregado en el punto por Logística
  added_on_site_at TIMESTAMPTZ NULL,              -- marca "Incluido en sitio a solicitud del Generador"
  added_on_site_by BIGINT NULL,
  added_on_site_stop_id BIGINT NULL,              -- parada de recolección donde se agregó
  on_site_plant_warning BOOLEAN NOT NULL DEFAULT false, -- la planta del tratamiento no era la del descargue
  withdrawn_at TIMESTAMPTZ NULL,                  -- retiro antes de Recogido (FR-035)
  withdrawn_by BIGINT NULL,
  withdrawal_reason TEXT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK service_request_id -> waste_service_requests.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK waste_treatment_approval_id -> waste_treatment_approvals.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK added_on_site_by, withdrawn_by -> users.id  ON DELETE RESTRICT  (spec 014; SET NULL rompería los CHECK de todo o nada)
  -- FK added_on_site_stop_id -> transport_route_stops.id  ON DELETE RESTRICT  (spec 014)
  -- CHECK waste_service_request_items_added_on_site_check: added_on_site_at, added_on_site_by y added_on_site_stop_id todos o ninguno  (spec 014)
  -- CHECK waste_service_request_items_withdrawn_check: withdrawn_at, withdrawn_by y withdrawal_reason todos o ninguno, y solo si added_on_site_at IS NOT NULL  (spec 014)

-- waste_service_requests: Solicitudes operativas de recolección/disposición ("Solicitudes de Cargue")
-- NOTA (2026-11-09): el DDL de abajo es el canon original y está desfasado;
-- mandan las migraciones. Ya implementado: workflow_status -> service_status_id
-- (FK service_statuses), counterparty_organization_id (destinatario),
-- gestor_organization_id. Spec 011 (migración 2026_11_08_100001) agrega:
--   is_exclusive_service BOOLEAN NOT NULL DEFAULT false   (editable solo en DRAFT)
--   intermediary_decided_by BIGINT NULL FK users.id ON DELETE SET NULL  (Subgestor, paso 1 de la cadena)
--   intermediary_decided_at TIMESTAMPTZ NULL              (abre la visibilidad al Gestor)
--   decided_by BIGINT NULL FK users.id ON DELETE SET NULL (decisión final o rechazo)
--   decided_at TIMESTAMPTZ NULL
--   rejection_reason TEXT NULL
-- reopen (REJECTED->DRAFT) limpia las 5 columnas de decisión.
-- service_statuses: nuevo código global INTERMEDIARY_APPROVED ("Aprobada por el Subgestor").
-- Cadena = counterparty <> gestor, salvo que todos los ítems estén delegados al
-- destinatario (waste_treatment_approvals.delegated_by_organization_id): un paso.
-- Spec 012 (migraciones 2026_11_10_000001 a 000008) agrega:
--   flow_type VARCHAR(20) NULL CHECK (NULL | DIRECT | CHAIN | DELEGATED)  (FR-014: lo fija submit(),
--     NULL en DRAFT, reopen() lo limpia; backfill 000007 con la regla de la spec 011). INDEX (flow_type, service_status_id).
--     Decide quién programa (DIRECT: Gestor; CHAIN/DELEGATED: Subgestor; o su transportador autorizado, D3) y dónde
--     se descarga (sedes propias de quien programa; en CHAIN también las del gestor_organization_id; en
--     DELEGATED solo plantas del Subgestor, D10).
--   Estado de programación (FR-007): derivado, no guardado (scheduling_status UNSCHEDULED/PARTIAL/SCHEDULED).
-- unload_request_statuses: nuevo código CANCELLED ("Cancelada", sort_order 6, final): planta que sale
--   del recorrido o recorrido cancelado (is_active = false).
-- Workflow nuevo TRANSPORT_ROUTE (transport_routes.transport_status_id, entity_type SCHEDULING):
--   BOR->CONF->EJEC->FIN, BOR->CANC, CONF->CANC; ADMINISTRADOR y LOGÍSTICA en todas (FR-013).
-- Aristas nuevas en TRANSPORT_SCHEDULE: BOR->CONF directo y EJEC->CANC (No recogido), más CONF->EJEC y
--   EJEC->FIN para LOGÍSTICA; ADMINISTRADOR también en BOR->CANC y CONF->CANC.
-- Aristas nuevas en UNLOAD_REQUEST (LOGÍSTICA y ADMINISTRADOR, D5): APPROVED|INTERMEDIARY_APPROVED->SUBMITTED
--   (reprogramación; limpia decisiones) y SUBMITTED|INTERMEDIARY_APPROVED|APPROVED->CANCELLED.
-- Liberación de ítems: FIN (Recogido) ya NO libera transport_schedule_items (siguen is_active); CANC sí.
-- UR de recorrido: unload_requests.transport_route_id; origin_branch_id siempre NULL en la cabecera
--   (D9; cada línea lleva origin_branch_id/generator_organization_id, D4). Ver punto 22.
CREATE TABLE waste_service_requests (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  branch_id BIGINT NOT NULL,
  request_code VARCHAR(50) NOT NULL UNIQUE,
  workflow_status VARCHAR(30) NOT NULL DEFAULT DRAFT,
  requested_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  requested_collection_date DATE NULL,
  estimated_ready_date DATE NULL,
  scheduled_collection_date TIMESTAMPTZ NULL,
  estimated_total_weight DECIMAL(14,2) NULL,
  estimated_total_volume DECIMAL(14,2) NULL,
  volume_unit VARCHAR(10) NOT NULL DEFAULT M3,
  packaging_type VARCHAR(100) NULL,
  requires_lift_platform BOOLEAN NOT NULL DEFAULT false,
  requires_audit BOOLEAN NOT NULL DEFAULT false,
  requires_photo_record BOOLEAN NOT NULL DEFAULT false,
  requires_container_return BOOLEAN NOT NULL DEFAULT false,
  estimated_height DECIMAL(10,2) NULL,
  estimated_width DECIMAL(10,2) NULL,
  estimated_length DECIMAL(10,2) NULL,
  observations TEXT NULL,
  request_source VARCHAR(30) NOT NULL DEFAULT PORTAL,
  priority VARCHAR(20) NOT NULL DEFAULT NORMAL,
  flow_type VARCHAR(20) NULL,                     -- spec 012 (FR-014, R2, migración 2026_11_10_000006): DIRECT | CHAIN | DELEGATED; decide quién programa
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK branch_id -> branches.id  ON DELETE RESTRICT  ON UPDATE CASCADE

-- waste_stream_assignments: Relación residuos y corrientes RESPEL
CREATE TABLE waste_stream_assignments (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  waste_stream_id BIGINT NOT NULL,
  is_primary BOOLEAN NOT NULL DEFAULT false,
  classification_source VARCHAR(30) NOT NULL DEFAULT MANUAL,
  ai_confidence DECIMAL(5,2) NULL,
  classified_at TIMESTAMPTZ NULL DEFAULT now(),
  classified_by BIGINT NULL,
  observations TEXT NULL,
  valid_from DATE NULL,
  valid_until DATE NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK waste_stream_id -> waste_streams.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK classified_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- waste_streams: Catálogo de corrientes de residuos
CREATE TABLE waste_streams (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  un_code VARCHAR(20) NULL,
  un_name VARCHAR(255) NULL,
  hazard_class VARCHAR(20) NULL,
  packing_group VARCHAR(10) NULL,
  basel_code VARCHAR(50) NULL,
  respel_code VARCHAR(50) NULL,
  physical_state VARCHAR(20) NULL,
  is_flammable BOOLEAN NOT NULL DEFAULT false,
  is_corrosive BOOLEAN NOT NULL DEFAULT false,
  is_reactive BOOLEAN NOT NULL DEFAULT false,
  is_toxic BOOLEAN NOT NULL DEFAULT false,
  is_biological BOOLEAN NOT NULL DEFAULT false,
  mixing_compatibility TEXT NULL,
  requires_manifest BOOLEAN NOT NULL DEFAULT true,
  requires_special_transport BOOLEAN NOT NULL DEFAULT false,
  is_system BOOLEAN NOT NULL DEFAULT false,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE CASCADE  ON UPDATE CASCADE

-- waste_treatment_approvals: Tratamientos cotizados y aprobados
CREATE TABLE waste_treatment_approvals (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  branch_treatment_id BIGINT NOT NULL,
  version INTEGER NOT NULL DEFAULT 1,
  -- ACTUALIZADO spec 006 (R9, 2026-11-05) contra la base real: los estados NO son VARCHAR, son FK
  -- a `respel_statuses` (item 17/D-WF-02); `technical_status`/`commercial_status` existen solo como
  -- atributos virtuales del modelo (WasteTreatmentApproval) que resuelven estas FK.
  technical_status_id BIGINT NOT NULL,      -- FK respel_statuses (PENDING/APPROVED/REJECTED/...)
  commercial_status_id BIGINT NOT NULL,     -- FK respel_statuses (DRAFT/QUOTED/NEGOTIATING/APPROVED/REJECTED/CANCELLED)
  forwarded_by_organization_id BIGINT NULL, -- Subgestor que reenvió (cadena Generador -> Subgestor -> Gestor, 2026-08-09)
  delegated_by_organization_id BIGINT NULL, -- quien registró la evaluación de un Gestor DE REFERENCIA (Fase 2, 2026-08-15)
  unit_price DECIMAL(14,2) NULL,
  currency VARCHAR(10) NOT NULL DEFAULT COP,
  billing_unit VARCHAR(20) NOT NULL DEFAULT KG,
  minimum_quantity DECIMAL(14,2) NULL,
  maximum_quantity DECIMAL(14,2) NULL,
  requires_lab_analysis BOOLEAN NOT NULL DEFAULT false,
  requires_sds BOOLEAN NOT NULL DEFAULT false,
  requires_special_transport BOOLEAN NOT NULL DEFAULT false, -- NUEVA 2026-08-13 (D-R08), ver nota abajo
  requires_special_ppe BOOLEAN NOT NULL DEFAULT false,       -- NUEVA 2026-08-13 (D-R08), ver nota abajo
  restrictions TEXT NULL,
  commercial_notes TEXT NULL,
  technical_notes TEXT NULL,
  technical_approved_at TIMESTAMPTZ NULL,
  technical_approved_by BIGINT NULL,
  commercial_approved_at TIMESTAMPTZ NULL,
  commercial_approved_by BIGINT NULL,
  valid_from DATE NULL,
  valid_until DATE NULL,
  detailed_notes TEXT NULL,                 -- ACTUALIZADO spec 006 (R9): existe en la base real
  -- NUEVAS spec 008 (R1, 2026-11-06): aprobación técnica y registro comercial del SUBGESTOR
  -- (intermediario = delegated_by ?? forwarded_by). Solo existen si hay intermediario (CHECK abajo).
  intermediary_technical_status_id BIGINT NULL,     -- FK respel_statuses (TECH_*); NULL sin intermediario
  intermediary_technical_approved_at TIMESTAMPTZ NULL,
  intermediary_technical_approved_by BIGINT NULL,
  intermediary_technical_notes TEXT NULL,           -- motivo obligatorio al rechazar
  intermediary_commercial_status_id BIGINT NULL,    -- FK respel_statuses (COM_*); nace COM_DRAFT con intermediario
  intermediary_commercial_approved_at TIMESTAMPTZ NULL,
  intermediary_commercial_approved_by BIGINT NULL,
  intermediary_unit_price DECIMAL(14,2) NULL,       -- opcional; precio del Subgestor frente al Generador
  intermediary_currency VARCHAR(10) NULL,
  intermediary_billing_unit VARCHAR(20) NULL,
  intermediary_commercial_notes TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- Invariantes (spec 006, R1): `organization_id` es SIEMPRE el Gestor evaluador y
  -- `branch_treatment_id` es NOT NULL -- toda evaluación nace con tratamiento. La solicitud sin
  -- tratamiento vive en `waste_evaluation_requests`.
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  (base real; el diccionario decía también ON UPDATE CASCADE)
  -- FK organization_id -> organizations.id  ON DELETE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE RESTRICT  (base real; el diccionario decía CASCADE)
  -- FK branch_treatment_id -> branch_treatments.id  ON DELETE RESTRICT
  -- FK technical_status_id, commercial_status_id -> respel_statuses.id  ON DELETE RESTRICT
  -- FK forwarded_by_organization_id, delegated_by_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK technical_approved_by -> users.id  ON DELETE SET NULL
  -- FK commercial_approved_by -> users.id  ON DELETE SET NULL
  -- FK intermediary_technical_status_id, intermediary_commercial_status_id -> respel_statuses.id  ON DELETE RESTRICT  (spec 008)
  -- FK intermediary_technical_approved_by, intermediary_commercial_approved_by -> users.id  ON DELETE SET NULL  (spec 008)
  -- CHECK waste_treatment_approvals_intermediary_technical_check:
  --   (intermediary_technical_status_id IS NOT NULL) = (forwarded_by_organization_id IS NOT NULL OR delegated_by_organization_id IS NOT NULL)
  -- CHECK waste_treatment_approvals_intermediary_commercial_check: la misma condición para intermediary_commercial_status_id
  -- CHECK waste_treatment_approvals_intermediary_terms_check (revisión T031 B4): sin intermediario, todas las
  --   demás columnas intermediary_* (approved_at/by, notas, precio, moneda, unidad) son NULL
  -- Backfill marcado con metadata.backfilled_by = 'spec008' (T031 M1); en reenviadas, la técnica
  --   intermediaria queda APPROVED solo si el residuo está APR Y esa fila tiene TECH_APPROVED y is_active
  --
  -- **Spec 008 — solo lo técnico decide el estado del residuo** (2026-11-06): directa -> técnica del
  -- Gestor deja APR; con Subgestor -> técnica del Gestor deja CLS y la del Subgestor deja APR;
  -- delegada -> ambas técnicas APPROVED al registrarla, APR. "Técnicamente completa" = is_active +
  -- técnica del Gestor APPROVED + técnica intermediaria NULL o APPROVED (scope `technicallyComplete`).
  -- Lo comercial (del Gestor y del Subgestor) no toca el residuo. Se eliminó approve-final.
  -- Backfill (R5): delegadas -> técnica intermediaria APPROVED; reenviadas con residuo APR -> APPROVED;
  -- reenviadas sin APR -> PENDING; comercial intermediaria -> COM_DRAFT.
  --
  -- **D-R08 — "Características especiales": las marca el GESTOR, no el Generador** (2026-08-13,
  -- confirmado por el usuario). Corrige el supuesto de L-32, que las trataba como atributos
  -- manuales por residuo declarados por el Generador en el wizard (Paso 2). Son exigencias del
  -- TRATAMIENTO que asigna el Gestor al evaluar, no propiedades intrínsecas del residuo: el mismo
  -- residuo puede requerir transporte especial para un gestor y no para otro.
  --   - `requires_lab_analysis` y `requires_sds` YA existían aquí (equivalen a
  --     `wastes.requires_characterization` y `wastes.requires_sds`) -- la duplicación era
  --     deliberada y está documentada en `PreapprovedWasteController::approvalValidationRules()`:
  --     "el residuo en sí requiere SDS" vs. "esta evaluación puntual la requiere".
  --   - `requires_special_transport`/`requires_special_ppe` se AGREGAN aquí para cerrar el bloque.
  --   - Las 4 columnas homónimas de `wastes` NO se eliminan: conservan lo declarado históricamente
  --     y las siguen usando los Residuos Preaprobados (que también crea el Gestor). Lo que cambia
  --     es que el endpoint de DECLARACIÓN dejó de aceptarlas (WasteController::validationRules())
  --     y que se retiraron del CSV de carga masiva, para no dejar una puerta trasera al mismo dato.
  --   - Efecto colateral resuelto: `wastes.requires_sds` gobernaba la zona de carga de la ficha SDS
  --     del Paso 4 del wizard. Como el Gestor evalúa DESPUÉS de declarar, condicionarla habría hecho
  --     desaparecer esa carga -- la ficha pasa a ser SIEMPRE visible y OPCIONAL para el Generador.

-- waste_evaluation_requests: Solicitudes de evaluación de un residuo a un Gestor o Subgestor (NUEVO spec 006, 2026-11-05)
--   El Generador pide la evaluación a una contraparte (Gestor directo o Subgestor) SIN escoger
--   tratamiento (FR-001/FR-002). Quien asigna el tratamiento es el Gestor destinatario; al asignar se
--   crea la `waste_treatment_approvals` existente y la solicitud queda enlazada (R1, R2).
--   Reenvío Subgestor -> Gestor = fila hija con `parent_request_id` (FR-010).
--   Estados: PENDING | FORWARDED | ASSIGNED | DECLINED (ASSIGNED y DECLINED son finales).
CREATE TABLE waste_evaluation_requests (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  waste_id BIGINT NOT NULL,
  requested_by_organization_id BIGINT NOT NULL,   -- Generador (raíz) o Subgestor (reenvío)
  recipient_organization_id BIGINT NOT NULL,      -- Gestor o Subgestor destinatario
  recipient_role VARCHAR(20) NOT NULL,            -- GESTOR | SUBGESTOR
  parent_request_id BIGINT NULL,                  -- reenvío S->G: apunta a la solicitud de S
  status VARCHAR(20) NOT NULL DEFAULT 'PENDING',  -- PENDING | FORWARDED | ASSIGNED | DECLINED
  waste_treatment_approval_id BIGINT NULL,        -- se llena al asignar (o al registrar la delegada)
  decline_reason TEXT NULL,
  declined_by BIGINT NULL,
  declined_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- UNIQUE (waste_id, recipient_organization_id) WHERE status IN ('PENDING','FORWARDED')   -- FR-004
  -- INDEX (recipient_organization_id, status), INDEX (requested_by_organization_id), INDEX (parent_request_id)
  -- FK waste_id -> wastes.id  ON DELETE CASCADE
  -- FK requested_by_organization_id, recipient_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK parent_request_id -> waste_evaluation_requests.id  ON DELETE CASCADE
  -- FK waste_treatment_approval_id -> waste_treatment_approvals.id  ON DELETE SET NULL
  -- FK declined_by, created_by -> users.id  ON DELETE SET NULL
  -- "Trabajo de evaluación activo" de un residuo (R4) = solicitudes PENDING/FORWARDED + evaluaciones
  -- `is_active` con estado técnico distinto de REJECTED: el residuo vuelve a Declarado solo sin
  -- trabajo activo ni tratamiento viable.

-- waste_treatment_executions: Ejecución real tratamientos ambientales
CREATE TABLE waste_treatment_executions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  waste_service_request_item_id BIGINT NULL,  -- D-TRT (2026-07-10): pasa a NULL-able, referencia comercial opcional — ya NO es fuente de cantidades (ver waste_treatment_execution_inputs)
  branch_treatment_id BIGINT NOT NULL,        -- D-TRT: nueva — ancla la ejecución a la habilitación concreta (licencia/vigencia/corrientes permitidas), mismo patrón que waste_treatment_approvals.branch_treatment_id
  treatment_id BIGINT NOT NULL,               -- snapshot denormalizado, derivado de branch_treatment_id
  branch_id BIGINT NULL,                      -- snapshot denormalizado, derivado de branch_treatment_id
  location_id BIGINT NULL,
  execution_code VARCHAR(50) NOT NULL UNIQUE,
  treated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  treated_quantity DECIMAL(14,2) NULL,
  treated_weight DECIMAL(14,2) NULL,
  weight_unit VARCHAR(10) NOT NULL DEFAULT KG,
  execution_status_id BIGINT NOT NULL,  -- D-TRT-04 (2026-07-10): FK a treatment_execution_statuses, reemplaza el VARCHAR libre — catálogo de 7 estados confirmado en vivo (Figma, "Estados de Ejecución de Tratamiento")
  treatment_snapshot VARCHAR(255) NULL,
  method_snapshot TEXT NULL,
  operator_user_id BIGINT NULL,
  treatment_temperature DECIMAL(10,2) NULL,
  treatment_duration_minutes INTEGER NULL,
  batch_number VARCHAR(100) NULL,
  storage_release_completed_at TIMESTAMPTZ NULL,  -- D-TRT: cache — se setea cuando TODAS las filas de waste_storage_placements de esta ejecución tienen final_treatment_completed=true. 4ª condición de elegibilidad de CU-040.11, junto a RN-123/124/RTX-002
  observations TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK waste_service_request_item_id -> waste_service_request_items.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK branch_treatment_id -> branch_treatments.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK treatment_id -> treatments.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK branch_id -> branches.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK location_id -> branch_locations.id  ON DELETE SET NULL  ON UPDATE CASCADE  -- corregido (era locations, inexistente; mismo patrón que persons->people)
  -- FK operator_user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK execution_status_id -> treatment_execution_statuses.id  ON DELETE RESTRICT  ON UPDATE CASCADE

-- treatment_execution_statuses: Estados del ciclo de ejecución de tratamiento (D-TRT-04, 2026-07-10)
-- Confirmado en vivo vía MCP Figma ("Estados de Ejecución de Tratamiento", accent TREATMENT_GREEN) — pipeline LINEAL de 7 estados
-- (sin ramas), con reproceso explícito VAL/FIN→PROC. Adoptado como catálogo oficial de execution_status (antes texto libre).
CREATE TABLE treatment_execution_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  code VARCHAR(20) NOT NULL,           -- PEND / PROG / PROC / FIN / VAL / CERT_A / CERT
  name VARCHAR(100) NOT NULL,          -- Pendiente / Programado / En Proceso / Finalizado / Validación / Certificable / Certificado
  status_type VARCHAR(20) NOT NULL,    -- Inicial / Operativo / Validación / Certificación / Final
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT false,
  is_final BOOLEAN NOT NULL DEFAULT false,
  allows_programming BOOLEAN NOT NULL DEFAULT false,    -- P.Prog. (Figma)
  allows_execution BOOLEAN NOT NULL DEFAULT false,      -- P.Ejec. (Figma)
  requires_validation BOOLEAN NOT NULL DEFAULT false,   -- R.Val. (Figma)
  allows_certification BOOLEAN NOT NULL DEFAULT false,  -- P.Cert. (Figma) — solo CERT_A permite emitir certificado
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- Seed confirmado (7 valores, D-TRT-04) — code/status_type/sort_order/flags (P.Prog,P.Ejec,R.Val,P.Cert):
  --   PEND(Inicial,1,N/N/N/N) · PROG(Operativo,2,S/S/N/N) · PROC(Operativo,3,N/S/S/N) · FIN(Final,4,N/N/S/N)
  --   VAL(Validación,5,N/N/N/S) · CERT_A(Certificación,6,N/N/N/S) · CERT(Final,7,N/N/N/N)
  -- Pipeline lineal sin ramas; reproceso explícito VAL/FIN→PROC (mismo patrón "↩ Restauración" ya visto en Estados de Manifiesto de Carga/Organización).
  -- waste_treatment_executions.execution_status_id -> treatment_execution_statuses.id

-- waste_treatment_execution_inputs: Residuos recibidos consumidos por una ejecución de tratamiento (N:M, D-TRT 2026-07-10)
-- Resuelve el enlace roto recepción↔ejecución (RN-067/RTX-004): antes solo existía waste_service_request_item_id (solicitud
-- comercial, no la recepción física real vía manifest_unload_items/CU-066-072), y era 1:1 pese a que CU-039.2 confirma flujo
-- multi-residuo por ejecución.
CREATE TABLE waste_treatment_execution_inputs (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  waste_treatment_execution_id BIGINT NOT NULL,
  manifest_unload_item_id BIGINT NOT NULL,
  allocated_quantity NUMERIC(18,3) NOT NULL,
  allocated_weight_kg NUMERIC(18,3) NULL,
  unit_of_measure VARCHAR(20) NOT NULL DEFAULT KG,
  observations TEXT NULL,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- UNIQUE(waste_treatment_execution_id, manifest_unload_item_id)
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK waste_treatment_execution_id -> waste_treatment_executions.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK manifest_unload_item_id -> manifest_unload_items.id  ON DELETE RESTRICT  ON UPDATE CASCADE

-- waste_storage_placements: Estancia de un residuo en un área de almacenamiento — ledger de movimientos (D-TRT 2026-07-10)
-- Cierra el gap ya señalado por CU-071.8 ("no hay tabla de stock"). Diseño event-log: cada estancia física es una fila; entrada
-- parcial a varias áreas = varias filas; traslado entre áreas = retirar fila actual (withdrawn_at, withdrawal_reason='TRANSFER')
-- + crear fila nueva en área destino. manifest_unload_items.storage_location_id sigue siendo el snapshot de "ubicación actual"
-- (lectura rápida); esta tabla es la fuente de verdad histórica.
CREATE TABLE waste_storage_placements (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  manifest_unload_item_id BIGINT NULL,       -- provenance: línea de recepción origen (NULL si es residuo resultante/subproducto)
  branch_location_id BIGINT NOT NULL,        -- área asignada (canvas de la sucursal, ver branch_locations)
  placed_quantity NUMERIC(18,3) NOT NULL,
  placed_weight_kg NUMERIC(18,3) NULL,
  unit_of_measure VARCHAR(20) NOT NULL DEFAULT KG,
  placement_status VARCHAR(30) NOT NULL DEFAULT STORED,   -- STORED / WITHDRAWN
  placed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  placed_by BIGINT NULL,
  withdrawn_at TIMESTAMPTZ NULL,
  withdrawn_by BIGINT NULL,
  withdrawal_reason VARCHAR(50) NULL,        -- TREATMENT / TRANSFER / EXTERNAL_DELIVERY / DISPOSAL
  waste_treatment_execution_id BIGINT NULL,  -- ejecución de tratamiento asociada al retiro (cuando aplica)
  final_treatment_completed BOOLEAN NOT NULL DEFAULT false,   -- flag pedido por el usuario: habilita CU-040.11 vía storage_release_completed_at
  final_treatment_completed_at TIMESTAMPTZ NULL,
  observations TEXT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK manifest_unload_item_id -> manifest_unload_items.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK branch_location_id -> branch_locations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK placed_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK withdrawn_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK waste_treatment_execution_id -> waste_treatment_executions.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- Validación de capacidad (aplicación, no constraint de columna, mismo criterio que RN-041):
  --   SUM(placed_quantity) WHERE branch_location_id=X AND placement_status='STORED' <= branch_locations.max_capacity

-- wastes: Residuos operativos y comerciales
CREATE TABLE wastes (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,
  organization_id BIGINT NOT NULL,
  -- ELIMINADA (ECO-416, 2026-11-06): branch_id. Obsoleta desde la spec 005 (FR-022); un residuo aplica en todas las sedes salvo exclusión en branch_waste_exclusions. Se borró sin conservar el valor viejo.
  waste_stream_id BIGINT NOT NULL,
  code VARCHAR(50) NULL UNIQUE,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  waste_danger VARCHAR(30) NOT NULL DEFAULT OPERATIONAL,
  waste_type VARCHAR(30) NOT NULL DEFAULT OPERATIONAL,
  is_template BOOLEAN NOT NULL DEFAULT false,
  is_preapproved BOOLEAN NOT NULL DEFAULT false,
  preapproved_by_organization_id BIGINT NULL,
  preapproved_source_approval_id BIGINT NULL, -- NUEVO spec 004 (2026-11-04): evaluación técnica del preaprobado de origen
  preapproved_source_mode VARCHAR(20) NULL, -- NUEVO spec 004: TEMPLATE (tarjeta, clasificación fija) | SUGGESTION (sugerencia pasiva); NULL si no hay origen
  requires_characterization BOOLEAN NOT NULL DEFAULT false,
  requires_sds BOOLEAN NOT NULL DEFAULT false,
  physical_state VARCHAR(20) NULL,
  measurement_unit VARCHAR(20) NOT NULL DEFAULT KG,
  average_weight DECIMAL(14,2) NULL,
  generation_frequency VARCHAR(30) NULL,
  requires_special_transport BOOLEAN NOT NULL DEFAULT false,
  requires_special_ppe BOOLEAN NOT NULL DEFAULT false, -- NUEVO, issue L-32
  operational_status VARCHAR(30) NOT NULL DEFAULT ACTIVE,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK waste_stream_id -> waste_streams.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK preapproved_by_organization_id -> organizations.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK preapproved_source_approval_id -> waste_treatment_approvals.id  ON DELETE SET NULL  (índice; spec 004)
  -- FK created_by -> users.id  ON DELETE RESTRICT  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- workflow_logs: Registro cronológico de eventos operativos
CREATE TABLE workflow_logs (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  traceability_uuid UUID NOT NULL,
  tenant_organization_id BIGINT NULL,
  user_id BIGINT NULL,
  branch_id BIGINT NULL,
  process_type VARCHAR(50) NOT NULL,
  process_id BIGINT NULL,
  event_code VARCHAR(100) NOT NULL,
  event_name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  previous_status VARCHAR(50) NULL,
  new_status VARCHAR(50) NULL,
  related_entity VARCHAR(100) NULL,
  related_entity_id BIGINT NULL,
  severity VARCHAR(20) NOT NULL DEFAULT INFO,
  source VARCHAR(50) NOT NULL DEFAULT APPLICATION,
  metadata JSONB NULL DEFAULT '{}',
  correlation_id UUID NULL,
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK user_id -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK branch_id -> branches.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- vehicle_checkins: Ingreso de vehículo a planta (CU-068, dominio 10 D-RCP-05)
CREATE TABLE vehicle_checkins (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  unload_request_id BIGINT NOT NULL,
  plant_reception_schedule_id BIGINT NULL,
  receiving_branch_id BIGINT NOT NULL,
  vehicle_id BIGINT NOT NULL,
  transport_personnel_id BIGINT NOT NULL,
  dock_location_id BIGINT NULL,
  arrived_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  documentation_status VARCHAR(30) NOT NULL DEFAULT PENDING,
  documentation_exception_reason TEXT NULL,
  documentation_exception_by BIGINT NULL,
  checkin_status VARCHAR(30) NOT NULL DEFAULT PENDING,
  confirmed_at TIMESTAMPTZ NULL,
  confirmed_by BIGINT NULL,
  observations TEXT NULL,
  sync_status VARCHAR(30) NOT NULL DEFAULT SYNCED,
  device_captured_at TIMESTAMPTZ NULL,
  offline_integrity_hash VARCHAR(128) NULL,
  synced_at TIMESTAMPTZ NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL,
  created_by BIGINT NULL,
  updated_by BIGINT NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK unload_request_id -> unload_requests.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK plant_reception_schedule_id -> plant_reception_schedules.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK receiving_branch_id -> branches.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK vehicle_id -> vehicles.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK transport_personnel_id -> transport_personnel.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR?? (gap heredado, no exclusivo de este módulo)
  -- FK dock_location_id -> branch_locations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK documentation_exception_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK confirmed_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK created_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE
  -- FK updated_by -> users.id  ON DELETE SET NULL  ON UPDATE CASCADE

-- vehicle_checkin_incidents: Novedades registradas durante el ingreso (CU-068.4, append-only)
CREATE TABLE vehicle_checkin_incidents (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  vehicle_checkin_id BIGINT NOT NULL,
  incident_type VARCHAR(50) NOT NULL,
  description TEXT NOT NULL,
  severity VARCHAR(20) NOT NULL DEFAULT LOW,
  is_critical BOOLEAN NOT NULL DEFAULT false,
  escalated_to BIGINT NULL,
  escalated_at TIMESTAMPTZ NULL,
  photo_file_id BIGINT NULL,
  reported_by BIGINT NULL,
  sync_status VARCHAR(30) NOT NULL DEFAULT SYNCED,
  device_captured_at TIMESTAMPTZ NULL,
  offline_integrity_hash VARCHAR(128) NULL,
  synced_at TIMESTAMPTZ NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK vehicle_checkin_id -> vehicle_checkins.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK escalated_to -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK photo_file_id -> files.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK reported_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- reception_inspections: Dictamen de inspección de recepción (CU-069, integrado al motor de Workflow genérico D-RCP-10)
CREATE TABLE reception_inspections (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  unload_request_id BIGINT NOT NULL,
  vehicle_checkin_id BIGINT NULL,
  inspector_person_id BIGINT NOT NULL,
  result VARCHAR(30) NOT NULL DEFAULT PENDING,
  packaging_conforming BOOLEAN NULL,
  labeling_conforming BOOLEAN NULL,
  compatibility_conforming BOOLEAN NULL,
  load_conditions_conforming BOOLEAN NULL,
  rejection_reason TEXT NULL,
  signer_person_id BIGINT NULL,
  signed_at TIMESTAMPTZ NULL,
  signature_hash VARCHAR(256) NULL,
  is_immutable BOOLEAN NOT NULL DEFAULT false,
  sync_status VARCHAR(30) NOT NULL DEFAULT SYNCED,
  device_captured_at TIMESTAMPTZ NULL,
  offline_integrity_hash VARCHAR(128) NULL,
  synced_at TIMESTAMPTZ NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK unload_request_id -> unload_requests.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK vehicle_checkin_id -> vehicle_checkins.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK inspector_person_id -> people.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK signer_person_id -> people.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- Nota: `result`/estados gobernados por el motor de Workflow genérico (entity_type=RECEPTION_INSPECTION, D-RCP-10) vía workflow_transitions, no por CHECK estático.

-- reception_inspection_items: Detalle por residuo de la inspección (CU-069.1-.4)
CREATE TABLE reception_inspection_items (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  reception_inspection_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  manifest_unload_item_id BIGINT NULL,
  compliant BOOLEAN NOT NULL DEFAULT true,
  observations TEXT NULL,
  photo_file_id BIGINT NULL,
  line_number INTEGER NOT NULL DEFAULT 1,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK reception_inspection_id -> reception_inspections.id  ON DELETE CASCADE  ON UPDATE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_unload_item_id -> manifest_unload_items.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK photo_file_id -> files.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??

-- weight_distribution_statuses: Estados de la distribución de pesos (NUEVO spec 020, migración 2026_11_23_000001; D-WF-06, research R2 y R13)
CREATE TABLE weight_distribution_statuses (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,         -- catálogo BASE bajo la organización plataforma
  code VARCHAR(50) NOT NULL,                      -- DRAFT | CONFIRMED | ANNULLED (catálogo del Workflow, entity_type WEIGHT_DISTRIBUTION)
  name VARCHAR(100) NOT NULL,
  description TEXT NULL,
  sort_order INTEGER NOT NULL DEFAULT 1,
  is_initial BOOLEAN NOT NULL DEFAULT FALSE,
  is_final BOOLEAN NOT NULL DEFAULT FALSE,
  color_hex VARCHAR(7) NULL,
  icon VARCHAR(100) NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- UNIQUE (tenant_organization_id, code)
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE
  -- Mismas columnas que conciliation_statuses. weight_distributions.weight_distribution_status_id -> weight_distribution_statuses.id
  -- Seed (WeightDistributionStatusSeeder, decisiones del usuario 2026-11-23 y 2026-11-24) — code/sort_order/is_initial/is_final:
  --   DRAFT "Borrador" (1, initial) · CONFIRMED "Confirmada" (2, NO final desde la anulación) · ANNULLED "Anulada" (3, final). Ver punto 26.

-- weight_distributions: Distribución de los pesos de un descargue cerrado entre los generadores (NUEVO spec 020, migraciones 2026_11_23_000002 y 2026_11_24_000001; CU-073.8, research R2, R3, R4, R6 y R13)
CREATE TABLE weight_distributions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE,
  tenant_organization_id BIGINT NOT NULL,         -- = la transportadora
  unload_reception_id BIGINT NOT NULL,            -- una VIGENTE por descargue (UNIQUE parcial, FR-004)
  carrier_organization_id BIGINT NOT NULL,        -- = unload_receptions.tenant_organization_id (R3)
  receiving_organization_id BIGINT NOT NULL,
  mode VARCHAR(12) NOT NULL,                      -- SUBGESTOR | AUTOMATIC (R3)
  weight_distribution_status_id BIGINT NOT NULL,  -- D-WF-06: gobernado por el motor de Workflow (entity_type WEIGHT_DISTRIBUTION)
  structure_hash CHAR(64) NOT NULL,               -- huella de la matriz (R6)
  version INTEGER NOT NULL DEFAULT 1,             -- concurrencia (expected_version)
  draft_saved_at TIMESTAMPTZ NULL,                -- NULL = "Por distribuir"; fijado = "En borrador"
  draft_saved_by BIGINT NULL,
  confirmed_at TIMESTAMPTZ NULL,
  confirmed_by_user_id BIGINT NULL,               -- NULL en AUTOMATIC
  created_by_trigger_user_id BIGINT NULL,         -- quién disparó la creación (cierre, acuerdo o --actor del backfill)
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ,
  annulled_at TIMESTAMPTZ NULL,                   -- migración 2026_11_24_000001 (FR-025)
  annulled_by_user_id BIGINT NULL,
  annulment_reason TEXT NULL,                     -- 1–2000 caracteres
  replaced_by_distribution_id BIGINT NULL         -- la que se preparó después para el mismo descargue
);
  -- UNIQUE INDEX weight_distributions_current_reception_unique (unload_reception_id) WHERE annulled_at IS NULL -- reemplaza el UNIQUE simple de 2026_11_23_000002
  -- INDEX (carrier_organization_id, weight_distribution_status_id); INDEX (receiving_organization_id); INDEX (unload_reception_id); INDEX (replaced_by_distribution_id)
  -- CHECK weight_distributions_mode_check: mode IN ('SUBGESTOR','AUTOMATIC')
  -- CHECK weight_distributions_confirmed_by_check: confirmed_by_user_id IS NULL OR mode = 'SUBGESTOR'
  -- CHECK weight_distributions_annulment_check: annulled_at, annulled_by_user_id y annulment_reason van todos o ninguno
  -- CHECK weight_distributions_annulment_reason_check: annulment_reason IS NULL OR (char_length(btrim(annulment_reason)) > 0 AND char_length(annulment_reason) <= 2000)
  -- CHECK weight_distributions_annulled_confirmed_check: annulled_at IS NULL OR confirmed_at IS NOT NULL
  -- CHECK weight_distributions_replaced_by_check: replaced_by_distribution_id IS NULL OR (annulled_at IS NOT NULL AND replaced_by_distribution_id <> id)
  -- (servicio, no CHECK: confirmed_at NOT NULL <=> estado CONFIRMED/ANNULLED; el CHECK no lee el código del catálogo)
  -- TRIGGER weight_distributions_frozen: BEFORE UPDATE, función weight_distributions_immutable() (versión de 2026_11_24_000001):
  --   OLD.confirmed_at IS NULL -> se permite, salvo que NEW quede anulada, enlazada (replaced_by) o en ANNULLED (T058 A1)
  --   confirmada -> solo (a) anularla una vez cambiando únicamente weight_distribution_status_id (a ANNULLED), annulled_*, annulment_reason, version, updated_at;
  --   (b) ya anulada, fijar una vez replaced_by_distribution_id (desde NULL) con una del mismo unload_reception_id, cambiando solo eso y updated_at; lo demás -> excepción (FR-010, FR-025)
  -- TRIGGER weight_distributions_no_delete: BEFORE DELETE -> excepción (FR-010)
  -- TRIGGER weight_distributions_not_certified (spec 021, migración 2026_11_25_000008; ECO-441): BEFORE UPDATE -> excepción si pasa a anulada (annulled_at NULL -> NOT NULL)
  --   y alguna de sus líneas está en certificate_item_sources de un certificado con issued_at y sin revoked_at. Ver punto 27.
  -- FK tenant_organization_id, carrier_organization_id, receiving_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK unload_reception_id -> unload_receptions.id  ON DELETE RESTRICT
  -- FK weight_distribution_status_id -> weight_distribution_statuses.id  ON DELETE RESTRICT
  -- FK draft_saved_by, confirmed_by_user_id, created_by_trigger_user_id, annulled_by_user_id -> users.id  ON DELETE RESTRICT
  -- FK replaced_by_distribution_id -> weight_distributions.id  ON DELETE RESTRICT

-- weight_distribution_groups: Base congelada de cada grupo tratamiento + gestor de la distribución (NUEVO spec 020, migraciones 2026_11_23_000003 y 2026_11_24_000001; FR-001, research R1 y R4)
CREATE TABLE weight_distribution_groups (
  id BIGINT PK AUTOINCREMENT,
  weight_distribution_id BIGINT NOT NULL,
  unload_reception_group_id BIGINT NOT NULL,      -- grupo de la spec 015
  base_kg DECIMAL(18,3) NOT NULL,                 -- Σ quantity_kg de sus líneas al confirmar
  base_source VARCHAR(10) NOT NULL,               -- AGREED (cantidad acordada, spec 019) | SCALE (báscula, spec 015)
  conciliation_id BIGINT NULL,                    -- obligatorio si AGREED
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE weight_distribution_groups_distribution_group_unique (weight_distribution_id, unload_reception_group_id) -- reemplaza el UNIQUE de unload_reception_group_id (2026_11_24_000001)
  -- INDEX (weight_distribution_id); INDEX (unload_reception_group_id)
  -- CHECK base_kg >= 0; CHECK base_source IN ('AGREED','SCALE')
  -- CHECK weight_distribution_groups_agreed_conciliation_check: base_source <> 'AGREED' OR conciliation_id IS NOT NULL
  -- TRIGGER weight_distribution_groups_frozen: BEFORE UPDATE OR DELETE -> excepción siempre (la base se escribe una vez al preparar, R4)
  -- FK weight_distribution_id -> weight_distributions.id  ON DELETE CASCADE
  -- FK unload_reception_group_id -> unload_reception_groups.id  ON DELETE RESTRICT
  -- FK conciliation_id -> conciliations.id  ON DELETE RESTRICT

-- weight_distribution_lines: Línea por servicio solicitado; base certificable (NUEVO spec 020, migraciones 2026_11_23_000004 y 2026_11_24_000001; FR-022, research R1, R5 y R6, Clarification 15)
CREATE TABLE weight_distribution_lines (
  id BIGINT PK AUTOINCREMENT,
  weight_distribution_id BIGINT NOT NULL,
  weight_distribution_group_id BIGINT NOT NULL,
  unload_reception_group_item_id BIGINT NOT NULL, -- línea de la 015 -> servicio solicitado
  generator_organization_id BIGINT NOT NULL,      -- denormalizado al crear (waste_service_requests.organization_id)
  generator_branch_id BIGINT NOT NULL,            -- denormalizado (waste_service_requests.branch_id)
  waste_id BIGINT NOT NULL,                       -- denormalizado (transport_schedule_items.waste_id)
  suggested_kg DECIMAL(18,3) NOT NULL,            -- reparto sugerido por mayor resto (R5)
  quantity_kg DECIMAL(18,3) NULL,                 -- borrador (NULL = celda vacía, FR-008); final al confirmar (NOT NULL exigido por el servicio, FR-009)
  created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ
);
  -- UNIQUE weight_distribution_lines_distribution_item_unique (weight_distribution_id, unload_reception_group_item_id) -- reemplaza el UNIQUE de unload_reception_group_item_id (2026_11_24_000001)
  -- INDEX (weight_distribution_id); INDEX (weight_distribution_group_id); INDEX (unload_reception_group_item_id)
  -- CHECK suggested_kg >= 0; CHECK quantity_kg IS NULL OR quantity_kg >= 0
  -- TRIGGER weight_distribution_lines_frozen: BEFORE UPDATE OR DELETE -> excepción si la distribución tiene confirmed_at (también la anulada, que lo conserva) (FR-010)
  -- (servicio, al confirmar: por grupo Σ quantity_kg = weight_distribution_groups.base_kg)
  -- FK weight_distribution_id -> weight_distributions.id  ON DELETE CASCADE
  -- FK weight_distribution_group_id -> weight_distribution_groups.id  ON DELETE RESTRICT
  -- FK unload_reception_group_item_id -> unload_reception_group_items.id  ON DELETE RESTRICT
  -- FK generator_organization_id -> organizations.id  ON DELETE RESTRICT
  -- FK generator_branch_id -> branches.id  ON DELETE RESTRICT
  -- FK waste_id -> wastes.id  ON DELETE RESTRICT

-- weight_distribution_imports: Registro de cada plantilla .xlsx cargada; el archivo no se guarda (NUEVO spec 020, migración 2026_11_23_000005; FR-014, FR-015, research R7)
CREATE TABLE weight_distribution_imports (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE,
  weight_distribution_id BIGINT NOT NULL,
  uploaded_by BIGINT NOT NULL,
  original_filename VARCHAR(255) NOT NULL,
  file_sha256 CHAR(64) NOT NULL,
  status VARCHAR(10) NOT NULL,                    -- ACCEPTED | REJECTED
  error_count INTEGER NOT NULL DEFAULT 0,
  errors JSONB NULL,                              -- los primeros 200: {row, column, header, code, message}
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- sin updated_at: solo inserción
);
  -- INDEX (weight_distribution_id)
  -- CHECK status IN ('ACCEPTED','REJECTED')
  -- TRIGGER weight_distribution_imports_append_only: BEFORE UPDATE OR DELETE -> excepción (R7)
  -- FK weight_distribution_id -> weight_distributions.id  ON DELETE RESTRICT
  -- FK uploaded_by -> users.id  ON DELETE RESTRICT

-- weight_tickets: Ticket de pesaje de entrada/salida (CU-070)
CREATE TABLE weight_tickets (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  ticket_number VARCHAR(50) NOT NULL UNIQUE,
  unload_request_id BIGINT NOT NULL,
  manifest_unload_id BIGINT NULL,
  entry_weight_kg NUMERIC(18,3) NOT NULL,
  entry_weighed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  exit_weight_kg NUMERIC(18,3) NULL,
  exit_weighed_at TIMESTAMPTZ NULL,
  net_weight_kg NUMERIC(18,3) NULL,
  stream_breakdown JSONB NULL DEFAULT {},
  scale_code VARCHAR(50) NULL,
  weighed_by BIGINT NULL,
  sync_status VARCHAR(30) NOT NULL DEFAULT SYNCED,
  device_captured_at TIMESTAMPTZ NULL,
  offline_integrity_hash VARCHAR(128) NULL,
  synced_at TIMESTAMPTZ NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  metadata JSONB NULL DEFAULT {},
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  deleted_at TIMESTAMPTZ NULL
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK unload_request_id -> unload_requests.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_unload_id -> manifest_unloads.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK weighed_by -> users.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- Nota: `stream_breakdown` es JSONB simplificado (desglose por corriente/residuo, RN-RCP-067) — si se necesita reportería relacional, normalizar a tabla `weight_ticket_breakdowns` en una iteración futura.

-- difference_tickets: Ticket de diferencias/rechazos de recepción (CU-071.4-.5)
CREATE TABLE difference_tickets (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NOT NULL,
  ticket_number VARCHAR(50) NOT NULL UNIQUE,
  manifest_unload_item_id BIGINT NOT NULL,
  weight_ticket_id BIGINT NULL,
  requested_quantity NUMERIC(18,3) NULL,
  received_quantity NUMERIC(18,3) NULL,
  rejected_quantity NUMERIC(18,3) NULL DEFAULT 0,
  difference_quantity NUMERIC(18,3) NULL,
  discrepancy_reason TEXT NOT NULL,
  conciliation_id BIGINT NULL,
  sync_status VARCHAR(30) NOT NULL DEFAULT SYNCED,
  device_captured_at TIMESTAMPTZ NULL,
  offline_integrity_hash VARCHAR(128) NULL,
  synced_at TIMESTAMPTZ NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
  -- FK tenant_organization_id -> organizations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK manifest_unload_item_id -> manifest_unload_items.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK weight_ticket_id -> weight_tickets.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- FK conciliation_id -> conciliations.id  ON DELETE ??SIN DEFINIR??  ON UPDATE ??SIN DEFINIR??
  -- Nota: `discrepancy_reason` es texto libre (D-RCP-03, sin catálogo `difference_reasons`).
