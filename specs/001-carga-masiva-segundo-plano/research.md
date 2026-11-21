# Research: spec 001 — carga masiva de Generadores en segundo plano

Hechos del código verificados el 2026-11-19, después de las specs 002–017. Las decisiones citan las decisiones del usuario del 2026-11-03 (en el Input de la spec) y la aclaración 1 (2026-11-19).

## R1. Procesamiento por bloques con reanudación segura (aclaración 1)

**Hechos.**
- `GeneratorBulkImportService::import()` lee el archivo, agrupa las filas por `(tax_id, tax_id_type)` y procesa cada grupo en su propia `DB::transaction()`. El callback del controller escribe la auditoría dentro de esa transacción (hallazgo #4).
- El worker `laravel.queue` (`backend/compose.yaml`) corre `queue:work --queue=geo-routing,geo-geocode,default --tries=3 --backoff=3`, sin `--timeout` (60 s por defecto). `retry_after` es 90 s (`config/queue.php`, `QUEUE_CONNECTION=database`).
- La medición del 2026-11-03 da unos 240 ms por Generador nuevo, así que 1000 tardan unos 4 min.
- Precedente: `SuggestBranchLocationsJob` (spec 012b) procesa por bloques de 40 con cursor (`last_branch_id`). Cada bloque despacha el siguiente y usa `ShouldBeUniqueUntilProcessing`.

**Decision.** `ProcessGeneratorBulkImportJob`, en una cola nueva `bulk-import`, procesa **bloques de hasta 100 grupos** (unos 25 s, por debajo del `retry_after` de 90 s) con `timeout = 75`, `tries = 3` y `backoff = [10, 30]`.

- El orden de los grupos es el del archivo (primera fila de cada grupo), así que es determinista: cada bloque vuelve a leer y agrupar el archivo (unos 1–2 s con 1000 filas) y sigue desde `next_group_index`.
- **Cursor atómico:** dentro de la transacción de cada grupo se escriben, además de lo de hoy, el resultado del grupo (`generator_bulk_import_items`) y `next_group_index + 1` con `processed_rows`. Si el proceso muere después del commit, el reintento salta ese grupo. Si muere antes, nada del grupo quedó escrito y se reprocesa entero. No hay duplicados ni invitaciones repetidas.
- Un grupo que falla por validación o por error interno se registra como error en su propia transacción y avanza el cursor, igual que hoy: el error de una fila no detiene la carga.
- Exclusión entre bloques: ver R10.6 (reemplaza el `lockForUpdate()` del primer borrador).
- Los errores de parseo previos a agrupar (columnas faltantes, tipo de identificación, NIT inválido, tope de filas) se guardan una sola vez en el primer bloque, en una transacción junto con `total_rows`.
- `failed()` del job (reintentos agotados) pasa la carga a `FAILED` con `failure_reason` genérico y `report()` del error. Lo procesado se conserva.

**Rationale.** Es lo que pidió la aclaración 1. No cambia el `retry_after` de la conexión, que comparten los jobs de km y ubicaciones. Funciona igual en Vapor (jobs de hasta 15 min) si algún día se adopta.

**Alternatives considered.**
- Un solo job de 10 min con un intento: rechazado por el usuario. Obliga a subir `retry_after` para toda la cola.
- Guardar los grupos ya parseados en la base al subir el archivo: evita releer el archivo, pero duplica en la base datos personales que ya están en el archivo, y la FR-019 dice que solo el proceso lee el archivo.

## R2. Qué se valida al subir y qué en el proceso (FR-001, FR-002)

**Hechos.** Hoy el controller valida la autorización, `extensions:xlsx`, `max:5120` y `link_as`. `SafeXlsxReader::read()` rechaza el archivo completo (zip bomb, no es XLSX, falta la hoja) con una `ValidationException` sobre `file`.

**Decision.**
- Al subir, en la petición: todo lo de hoy y además `SafeXlsxReader::assertReadable($path, CAPTURE_SHEET)`. Es un método nuevo que extrae lo que `read()` ya hace antes de cargar celdas: `assertSafeArchive()` y `listWorksheetInfo()` con la hoja de captura. Es barato, porque no lee celdas. Si falla, se responde 422 con el mismo mensaje de hoy y no se crea ninguna carga.
- Si pasa, se guarda el archivo, se crea la carga en `QUEUED`, se despacha el job **después del commit** y se responde **202** con la carga.
- `total_rows` lo calcula el primer bloque. Mientras tanto la pantalla muestra "en cola".

**Rationale.** Cumple la FR-001 (mismo mensaje, sin carga en cola) sin leer las 1000 filas dentro de la petición.

## R3. Archivo subido: dónde se guarda y cuándo se borra (FR-018, FR-019)

**Hechos.**
- Disco `local` → `storage/app/private`. El disco `manifests` (spec 013) usa `MANIFEST_DISK`: en producción es `s3` privado y la app no arranca si no.
- La tabla `files` tiene `file_hash_sha256` UNIQUE. Ya causó un bug con documentos repetidos, y subir dos veces el mismo Excel es un caso normal aquí.

**Decision.**
- Disco nuevo `bulk_imports` en `config/filesystems.php` (`BULK_IMPORT_DISK`, por defecto `local` con raíz `storage/app/private/bulk-imports`; en producción `s3` privado). La guarda de arranque es la misma que la de `manifests`.
- La ruta se guarda en `generator_bulk_imports.stored_path`, **sin fila en `files`**: es un archivo transitorio, no un documento de la entidad. El nombre lo genera el servidor (`{uuid}.xlsx`); el nombre original solo se guarda como dato.
- El job copia el archivo a un temporal en un directorio propio para PhpSpreadsheet y lo borra en `finally` (ver R10.8).
- Comando `bulk-imports:purge-files`, programado a diario en `routes/console.php` como `invitations:purge-rejected`. Borra los archivos de las cargas con `created_at` de más de 30 días y pone `stored_path = null` y `file_purged_at`. No borra la carga ni sus ítems.
- Si se sube el archivo pero falla la transacción de la carga, se borra el archivo (mismo criterio que `deleteWritten` de la 013).

## R4. Administrador invitado en lugar de contraseña temporal (FR-010 a FR-015)

**Hechos.**
- `UserProvisioningService::createActiveAdminForOrganization()` crea una `Person` (`document_number` `GEN-…`, correo ficticio `{username}@sin-correo.invalid`) y un usuario `ACTIVE` con `must_change_password = true`, y devuelve la contraseña en claro.
- `createPendingUserRecord()` crea el usuario `PENDING_ACTIVATION` con un `password_hash` aleatorio que nunca se comunica, su historial y sus roles, y llama a `UserInvitation::issueFor()`.
- `users.email` y `people.email` son UNIQUE (esquema-bd).
- `OrganizationNotifier` descarta los correos ficticios y cae al correo de la organización. Con un correo real, el aviso de vínculo llega al administrador si está activo; si está pendiente, llega al respaldo (correo de la organización, que es el mismo). Sin cambio.

**Decision.**
- Nuevo `UserProvisioningService::createInvitedAdminForOrganization(int $organizationId, string $legalName, string $email, ?string $username, User $actor, int $invitationTtlDays): User`, que reemplaza a `createActiveAdminForOrganization()`. Crea la persona con el correo de la organización (nombre "Administrador" + razón social y `document_number` `GEN-…`, como hoy) y reutiliza `createPendingUserRecord()` con el rol `ADMINISTRADOR`, **con el tenant fijado al Generador nuevo** (ver R10.1). Sin `must_change_password`. `createActiveAdminForOrganization()` se elimina si no tiene otros llamadores; hoy solo lo usa la carga masiva.
- **Correo en uso (FR-013):** `assertOrganizationEmailAvailable()` compara en minúsculas contra `users.email` y `people.email`, y contra los correos ya usados por Generadores nuevos del mismo archivo. El conjunto vive en memoria del bloque y se reconstruye desde `generator_bulk_import_items.invited_email` al reanudar. Mensaje: el mismo del NIT no vinculable (ver R10.2). Las UNIQUE de la base son la defensa de último recurso ante una carrera.
- **Anti-enumeración (FR-014):** la misma validación se agrega a `assertRowsValidForNewGenerator()` y queda antes del mensaje genérico de `rejectWithoutRevealingExistence()`, en el mismo orden que para un NIT nuevo.
- **Invitación y transacción:** `UserInvitationNotification` implementa `ShouldQueue`. Con la cola `database` el envío se encolaría dentro de la transacción del grupo y se revertiría con ella, pero en producción con Redis no. Se marca `afterCommit()` en la notificación, para que un grupo revertido nunca deje un correo enviado. Además va cifrada en la cola (R10.4).
- Para un Generador que ya existía, no se envía ninguna invitación (FR-006 y escenario 6 de la US2). No cambia.

**Rationale.** Reutiliza el único camino de "usuario pendiente + invitación" del sistema en lugar de crear un segundo.

## R5. Vigencia de 30 días y búsqueda directa del token (FR-011, FR-016, FR-017)

**Hechos.**
- `UserInvitation::issueFor()` fija `INVITATION_TTL_DAYS = 7`, guarda `Hash::make($token)` (bcrypt) y hace upsert por `user_id`.
- `findValidByPlainToken()` trae **todas** las invitaciones vigentes y hace `Hash::check` una por una, unos 50–100 ms por invitación con bcrypt. Con 1000 pendientes, cada intento (válido o falso) cuesta más de un minuto de CPU, y `invitation-accept` es un endpoint público.

**Decision.**
- Columna nueva `user_invitations.token_lookup` (`CHAR(64) NULL UNIQUE`) = HMAC-SHA256 del token con una clave derivada de la de la app (ver R10.5). Es determinista y no reversible sin la clave de la app, así que no es un token en claro.
- `issueFor(User $user, ?User $invitedBy = null, int $ttlDays = self::INVITATION_TTL_DAYS)` escribe `token_lookup` y `token_hash`. La carga masiva pasa `GeneratorBulkImportService::INVITATION_TTL_DAYS = 30`. El reenvío (`resendInvitation`) no pasa el parámetro y vuelve a 7 días, como dice la spec.
- `findValidByPlainToken()`: primero busca por `token_lookup` (una fila) y confirma con `hash_equals` y `Hash::check`. Si no la encuentra, busca solo entre las vigentes con `token_lookup IS NULL`, que son las emitidas antes del cambio (FR-017). Ese universo deja de crecer y se vacía en 7 días.
- Sin backfill: el token en claro de las invitaciones viejas no se conoce.

**Alternatives considered.** Guardar el lookup como SHA-256 sin clave: cualquiera con acceso de lectura a la base podría verificar tokens adivinados. Con HMAC hace falta además la clave de la app.

## R6. Auditoría sin petición HTTP (FR-007)

**Hechos.** `LogsSecurityEvents::securityLogAttributes()` toma `ip_address` y `user_agent` del `Request`. En el job no hay petición.

**Decision.**
- La carga guarda `request_ip` y `request_user_agent` (truncado a 500) al subir el archivo.
- Se extrae un servicio `SecurityEventLogger::log(array $context, ...)` que arma los mismos atributos desde un contexto `{ip, user_agent}`. El trait lo usa pasando el contexto de la petición, así que su comportamiento no cambia. El job pasa el contexto guardado.
- Eventos y claves de metadata idénticos a los de hoy (`ORGANIZATION_CREATED`, `BRANCH_CREATED`, `USER_CREATED_BY_ADMIN`, `GENERATOR_*_RELATIONSHIP_CREATED`, `source = BULK_IMPORT`), más `bulk_import_id`. Siguen dentro de la transacción de cada grupo.
- `GENERATOR_BULK_IMPORT_EXECUTED` se emite al terminar (`COMPLETED`), con los totales, `file_sha256`, `file_name` y `bulk_import_id`. Una carga `FAILED` emite `GENERATOR_BULK_IMPORT_FAILED`, con la misma metadata más la fila alcanzada.
- `USER_CREATED_BY_ADMIN` cambia la descripción a "Usuario administrador '…' invitado por carga masiva de Generadores." y agrega `invited_email` enmascarado (como M2 de la 014).

## R7. Consulta del estado, historial y sondeo (FR-008, FR-009, FR-020)

**Hechos.**
- Spec 017: tope `api-authenticated` de 300/min por usuario en toda la API autenticada.
- Precedente de sondeo: `geoApi.ts` y `BranchGeolocationBatchController::show/active` (spec 012b).

**Decision.**
- `GET /api/admin/generators/bulk-imports`: cargas de los últimos 30 días. Las del actor si no es staff; todas si es staff, con filtro opcional `on_behalf_of_organization_id`. Paginado, `per_page` ≤ 50.
- `GET /api/admin/generators/bulk-imports/{uuid}`: estado, avance y, si terminó, el resultado (ítems).
- Ruteo por `uuid`, nunca por `id`. Si no es de quien la ejecutó ni es staff → **404**, igual que si no existiera (FR-008).
- Sondeo cada 3 s mientras esté `QUEUED` o `PROCESSING` y la pestaña esté visible (mismo criterio de visibilidad que el Inicio de la 017). Son 20 peticiones por minuto, lejos de las 300. Sin limiter propio.
- La autorización del listado y del detalle no exige los permisos de vínculo: se puede consultar una carga propia aunque después se pierda el permiso, porque son datos que el mismo usuario subió. Sí exige usuario activo (middleware vigente).

## R8. Sin cambios en otras piezas revisadas

- **Inicio (spec 017):** `InvitationRequestsCard` cuenta `invitation_requests` (solicitudes públicas), no `user_invitations`. Las invitaciones de la carga no la afectan. No se agrega tarjeta.
- **ECO-419:** está cerrada (Done, 2026-11-07) y era de la carga de **Residuos**. No aplica.
- **Límites de frecuencia** `generator-bulk-import` (5/h por usuario, 10/h por organización): se mantienen al subir, como dice la spec.
- **Plantilla** (`GeneratorBulkImportTemplate`): sin cambios. El texto de la columna `correo_organizacion` pasa a decir que ahí llega la invitación del administrador.

## R9. Gap de esquema (principio I)

`esquema-bd` no tiene `user_invitations` (existe en la migración `2026_07_14_120000`) ni una tabla de cargas masivas. Se declara el gap: las dos tablas nuevas o cambiadas (data-model.md) se agregan a `esquema-bd` al implementarlas, igual que en las specs 012b–016, y se copian al repo de docs con permiso del usuario.

## R10. Cambios por la revisión de seguridad del diseño (2026-11-20)

`especialista-seguridad` revisó plan, research, data-model y contrato contra el código. Decisiones del usuario: aclaraciones 2–5 de la spec. El resto son correcciones técnicas.

1. **Tenant del administrador invitado (C1, crítico, FR-024).** `createPendingUserRecord()` toma el tenant de `resolveTenantOrganizationId()`, que para un actor no staff devuelve **el tenant del actor** (`UserProvisioningService.php:303`, verificado). `createInvitedAdminForOrganization()` fija `tenant_organization_id = organization_id = id del Generador nuevo` sin pasar por ese método (parámetro interno de tenant forzado, solo desde la carga). Test con actor no staff: el admin tiene el tenant del Generador y no aparece en los usuarios del tenant del actor.
2. **Mensaje único (M1, aclaración 2, FR-014).** Correo en uso (en `users`, `people` o repetido en el archivo) y NIT no vinculable devuelven "No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización." El correo se guarda normalizado `lower(trim)` en `users.email` y `people.email` en este camino (B5).
3. **Aceptación y revocación (A1, B2, FR-025, FR-023).**
   - `InvitationController::accept()` acepta solo si el usuario está `PENDING_ACTIVATION`. Dentro de la transacción marca la invitación con `UPDATE … SET accepted_at = now() WHERE id = ? AND accepted_at IS NULL`; si no afecta una fila, error genérico.
   - `deactivate()` y cualquier cambio de correo de un usuario anulan su invitación pendiente (se borra la fila, que es transitoria).
   - Corrección de correo (aclaración 4): endpoint nuevo sobre el ítem de la carga (contrato). Requisitos: ítem `CREATED`, usuario todavía `PENDING_ACTIVATION`, actor staff o de la organización actora de esa carga con permiso de gestión de usuarios. Valida FR-013 con el mismo mensaje único, actualiza `users.email`, `people.email` e `invited_email` del ítem, reemite la invitación a 30 días y audita `USER_INVITATION_EMAIL_CORRECTED` con ambos correos enmascarados. No pasa por la guarda de "último administrador", porque no desactiva a nadie.
4. **Token en la cola (A3, FR-026).** `UserInvitationNotification` implementa `ShouldBeEncrypted` (soportado por `SendQueuedNotifications`, verificado en vendor). Se programa `queue:prune-failed --hours=168` a diario.
5. **Huella del token (A2, M6, B1).**
   - Clave derivada: `hash_hmac('sha256', $token, hash_hmac('sha256', 'ecolink:invitation-lookup:v1', app.key))`. La búsqueda prueba la clave actual y luego las de `APP_PREVIOUS_KEYS`, para que rotar la clave no invalide las invitaciones vigentes.
   - El upsert de `issueFor()` incluye `token_lookup` en las columnas que actualiza. Tests: tras un reenvío el token viejo falla y el nuevo sirve; ninguna invitación nueva queda con `token_lookup` NULL.
   - Una huella encontrada que no pasa el `Hash::check` no cae al escaneo de las viejas. El fallback se retira 7 días después del despliegue (issue en Linear) y luego `token_lookup` pasa a NOT NULL.
6. **Exclusión del job y evento único (M5).** Middleware `WithoutOverlapping("bulk-import:{uuid}")` con `expireAfter` mayor que el timeout. Sin transacción externa al bloque: cada grupo conserva su propia transacción. La transición de estado es condicional (`UPDATE … WHERE status IN ('QUEUED','PROCESSING')`). Una violación del UNIQUE `(import, group_index)` se trata como "grupo ya procesado" y se salta. `GENERATOR_BULK_IMPORT_EXECUTED` se emite en la misma transacción que el paso a `COMPLETED` y solo si ese UPDATE afectó una fila.
7. **Revalidación por bloque (A4, FR-027).** Al empezar cada bloque: actor `ACTIVE`, permiso del `link_as` efectivo (o `isPlatformStaff()`), organización actora activa y con la capacidad. Si falla: `FAILED`, `failure_reason = "La autorización de quien ejecutó la carga cambió"`, evento `GENERATOR_BULK_IMPORT_FAILED`.
8. **Disco y temporales (M3 a y d; b y c antes de datos reales).** `bulk_imports` con `serve => false` y `visibility => private`. En producción, bucket o prefijo propio **sin versionado ni Object Lock**, con regla de ciclo de vida de 30 días como respaldo de la purga; se anota para el despliegue. El temporal va en `storage/app/private/tmp-bulk/{uuid}.xlsx`, se sobrescribe en cada reintento y la purga diaria borra los de más de 1 día. La purga también borra archivos del disco de más de 31 días sin carga asociada.
9. **Auditoría (B4).** Evento `GENERATOR_BULK_IMPORT_QUEUED` en la propia petición de subida, con `file_sha256` y la IP real. Los eventos del job llevan `origin = QUEUE` y `requested_at`.
10. **Correo con contexto (A5, aclaración 3, FR-022).** Variante de `UserInvitationNotification` para la carga: razón social y NIT del Generador, organización que lo registró y "si no reconoces esta empresa, no aceptes y avisa a soporte". El riesgo de que quien carga ponga un correo propio para un NIT ajeno queda **aceptado y anotado**: es el mismo de hoy, y cerrarlo exige verificar la identidad del Generador (fuera de alcance).
11. **Admins antiguos (M8, aclaración 5).** Solo hay datos de prueba: no se migran, y se elimina `createActiveAdminForOrganization()`.

**Pendientes antes de datos reales (no bloquean las tareas):**
- Orden de colas: `bulk-import` después de `default`, para no frenar OTP e invitaciones. Se hace ya en compose; en producción, un worker aparte.
- Tope de cargas sin terminar por organización (M2).
- A los 30 días, anular `request_ip` y `request_user_agent` y redactar los ítems en ERROR (M4.1).
- Declaración de autorización de datos al subir y enlace a la política de tratamiento en el correo (M4.2–3). La política de tratamiento no está publicada todavía; el usuario la tendrá para el lanzamiento (2026-11-21). El enlace queda como configuración vacía hasta entonces.
- Tope diario de Generadores creados y monitoreo de rebotes (M7).
- `invitation_dispatched_at` (B3). `Referrer-Policy: no-referrer` y quitar el token de la URL en la página de aceptación (B7).
