# Research: Historial de correos con evidencia (spec 024)

## R1. Dónde capturar: eventos del framework, no cada punto de envío

- **Decision**: todos los correos salen por notificaciones de Laravel (`app/Notifications`, canal `mail`; 30 clases, la mayoría `ShouldQueue`). Se capturan con eventos globales, sin tocar los ~17 puntos de envío:
  - `NotificationSending` (canal `mail`): deja en un **contexto por proceso** la clase de la notificación, el notificable (usuario o ruta anónima), su organización y si es aviso de negocio.
  - `Illuminate\Mail\Events\MessageSending`: crea una entrada `notifications` **por destinatario** (`To`, `Cc`) con asunto, cuerpo y adjuntos, y un evento `ATTEMPT`; añade la cabecera `X-EcoLink-Mail-Id`.
  - `Illuminate\Mail\Events\MessageSent`: evento `ACCEPTED` con el `Message-ID` del servidor; estado `SENT`.
  - Fallo en cola: `JobExceptionOccurred` / `JobFailed` marcan `FAILED` los intentos abiertos de ese job, con el mensaje de la excepción (recortado, sin traza). Los reintentos del job crean nuevos `ATTEMPT` sobre la **misma entrada** (se reconoce por `X-EcoLink-Mail-Id`, estable entre intentos porque se calcula del id del job + destinatario).
  - Envíos síncronos que lanzan excepción y cualquier intento que no reciba `MessageSent`: el comando diario `notifications:close-stale-mail` marca `FAILED` ("sin confirmación del servidor de correo") los intentos abiertos de más de 15 minutos.
- **Rationale**: cubre el 100 % de los correos (FR-001) sin modificar la lógica de negocio; los eventos son los puntos oficiales del framework.
- **Alternatives**: llamar a un logger en cada punto de envío (frágil, se olvida); un transporte de correo decorado (más invasivo, se pierde el contexto de la notificación).

## R2. Registro que nunca rompe el envío

- **Decision**: cada listener corre dentro de `rescue()` y de un savepoint propio (patrón `InboxNotifier::safely()` de la 022); si falla, registra `MAIL_HISTORY_WRITE_FAILED` en el log y el correo sigue. El registro se escribe en la misma conexión pero fuera de la transacción del negocio cuando la hay (el envío en cola ya ocurre fuera).
- **Rationale**: FR-005 / SC-003.

## R3. Contenido y enmascarado

- **Decision**:
  - **Avisos de negocio** (clase que implementa `InboxNotification`): se guarda el asunto, el **HTML** y el **texto** tal como salieron (no llevan secretos), para poder reenviar idéntico.
  - **Cuenta y seguridad** (resto: invitación, revocación, código de recuperación, confirmación de cambio): solo asunto y **texto**, enmascarado. Cada clase implementa `MasksMailHistory::mailSecrets(): array` con los valores exactos a ocultar (token, código, contraseña temporal); además un filtro genérico reemplaza cualquier URL con parámetros `token`, `signature`, `code` o `expires` y cualquier secuencia de 6 dígitos aislada en correos de esta categoría. El HTML no se guarda.
  - **Adjuntos**: nombre, tipo, tamaño y SHA-256 (no el archivo). En el manifiesto de cargue se guarda además el `files.id` del PDF firmado, para el reenvío.
  - Límite: cuerpo de texto 64 KB y HTML 256 KB; si se excede se recorta con marca.
- **Rationale**: Clarification 6 y 7; RN-NOT-157.

## R4. Reenvío

- **Decision**: solo entradas `category = BUSINESS` con HTML guardado. Se arma un mensaje nuevo con el mismo asunto, HTML, texto y destinatario; el PDF del manifiesto se vuelve a adjuntar desde `files` por su id, verificando que la huella coincida (si no coincide o ya no existe, 422 `ATTACHMENT_UNAVAILABLE`). Se envía por la cola `default` con el job `ResendLoggedMail`; crea una entrada nueva con `parent_notification_id` y `triggered_by_user_id`. Rechazos: `NOT_RESENDABLE` (cuenta y seguridad), `RECIPIENT_UNAVAILABLE` (usuario desactivado o sin correo; para direcciones sin usuario basta que la dirección sea válida). Confirmación en la web; auditoría `MAIL_RESENT`; limitador 10/min.
- **Rationale**: FR-009–FR-011, RN-NOT-159–165.

## R5. Exportación CSV

- **Decision**: `GET …/export` con los mismos filtros que la lista, en streaming (`StreamedResponse`, cursor por lotes), máximo 50 000 filas (si se pasa, 422 `EXPORT_TOO_LARGE` pidiendo acotar fechas). Columnas: fecha, estado, tipo, categoría, organización, destinatario (usuario y dirección), asunto, intentos, último error, reenvío de. Sin cuerpo. Protección contra inyección de fórmulas (prefijo `'` si empieza por `= + - @`). Auditoría `MAIL_HISTORY_EXPORTED` con filtros y filas; limitador 5/min.

## R6. Retención

- **Decision** (Clarification 9; revisión de seguridad M3 y B5, decisión del usuario 2026-11-26):
  - **Finalidad**: evidencia de que un correo salió o falló (RN-178, RN-180), consulta y reenvío por el staff de EcoLink, y exportación para auditoría. No es un archivo de los documentos regulatorios (RTX-003 sigue abierta para ellos).
  - **HTML: 90 días.** Solo sirve para ver el correo tal como salió y para reenviarlo idéntico; es lo más voluminoso y puede traer datos personales de negocio. A los 90 días la depuración pone `html_body = NULL`; desde entonces el correo ya no se reenvía (`NOT_RESENDABLE`, "Solo se pueden reenviar correos de los últimos 90 días").
  - **Resto de la entrada y su evidencia: 12 meses.** Asunto, texto (enmascarado en cuenta y seguridad), metadatos de adjuntos y línea de tiempo se borran a los 12 meses. Cada fila vence a sus 12 meses: un reenvío reciente no retiene a su original, que se borra y deja al reenvío sin enlace (`parent_notification_id` `ON DELETE SET NULL`).
  - **Mecanismo**: `notifications:prune-mail-history` diario, por lotes. Es la única vía: los triggers solo lo permiten con la variable de sesión `ecolink.mail_prune = on` (que pone solo el comando) **y** solo sobre filas con esa antigüedad (DELETE con `created_at` de más de 12 meses; anular `html_body` con más de 90 días; ninguna otra columna cambia).
  - **Consultas auditadas**: ver el detalle o el HTML deja `MAIL_HISTORY_VIEWED` (usuario, uuid del correo y vista, sin contenido); reenviar, `MAIL_RESENT`; exportar, `MAIL_HISTORY_EXPORTED`.

## R7. Acceso

- **Decision**: permisos `notifications.history.read`, `.resend`, `.export`, solo ADMINISTRADOR, y la policy exige `isPlatformStaff()`; 404 idéntico para el resto (patrón de la 023). Menú "Historial de correos" en el grupo Administración, `staffOnly`.

## R8. Nombres de tablas

- **Decision**: se usan los nombres canónicos `notifications` y `notification_deliveries` (punto 10 de `esquema-bd`) con forma reducida: `channel` CHECK = `EMAIL`, sin `notification_template_id` (el correo no tiene plantillas administrables, spec 023 Clarification 14) y con columnas propias (`mail_type`, `category`, `html_body`, `attachments`, `organization_id`, `mail_key`). El canal `database` de Laravel no se usa en el proyecto, así que no hay choque con su tabla por defecto.
