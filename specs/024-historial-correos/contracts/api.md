# API Contract: Historial de correos (spec 024)

Prefijo `/api/admin/mail-history`, Sanctum. Solo staff con `notifications.history.read` (`.resend`, `.export` donde se indica); el resto recibe **404** idéntico (`{"message": "No se encontró el correo."}`), antes de validar filtros o aplicar limitadores (nunca un 422 o 429 a quien no tiene acceso).

**422 con código** (acuerdo con la web, 2026-11-26): todos responden como en la 023 (`CodedUnprocessable`): `{"message", "code", "errors": {"<campo>": ["<message>"]}}`. Campo `mail` en el reenvío y `from` en `EXPORT_TOO_LARGE`. Los 422 de validación de filtros son los normales de Laravel (`message`, `errors`).

## 1. `GET /?status=&category=&mail_type=&organization_id=&recipient=&from=&to=&q=&page=`

`{"data": [{"uuid", "created_at", "status", "category", "mail_type", "mail_type_label", "recipient_email", "recipient_user": {"name"}|null, "organization": {"id","name"}|null, "subject", "attempts", "is_resend": bool}], "meta": {"current_page", "last_page", "per_page", "total", "mail_types": [{"key","label","category"}], "organizations": [{"id","name"}], "permissions": {"resend": bool, "export": bool}}}`.

- 25 por página, `created_at` DESC (desempate por `id` DESC).
- Filtros: `status` ∈ `QUEUED|SENT|FAILED`; `category` ∈ `BUSINESS|ACCOUNT`; `mail_type` (texto ≤ 80); `organization_id` (entero); `recipient` busca (sin mayúsculas) en el correo, el usuario y el nombre de la persona; `q` en el asunto; `from`/`to` = `AAAA-MM-DD`, días completos en hora de Bogotá, `to >= from`.
- `meta.mail_types`: los 36 avisos del catálogo (`BUSINESS`) y los de cuenta (`ACCOUNT`: `account.user_invitation`, `account.invitation_revoked`, `account.password_recovery_code`, `account.password_reset_confirmation`, `other`).
- `meta.organizations`: solo las organizaciones que tienen correos en el historial, por nombre.
- `meta.permissions`: los del actor (`resend` y `export` exigen además `.read`).

## 2. `GET /{uuid}`

Fila §1 + `text_body`, `html_available`, `attachments: [{name, mime, size, sha256}]` (siempre presentes y no nulos; el `file_id` es interno y no se expone), `deliveries: [{event_type, attempt, occurred_at, external_message_id, error_message, unconfirmed: bool}]` (orden de inserción; `event_type` ∈ `QUEUED|ATTEMPT|ACCEPTED|FAILED`; `unconfirmed = true` solo en el FAILED que puso el cierre de intentos, con `error_message` = "Sin confirmación del servidor de correo"; un envío que no salió de la cola en 60 minutos queda FAILED con "El envío no salió de la cola en 60 minutos", sin intento y con `unconfirmed = false`; `error_message`/`last_error` tienen a lo sumo 500 caracteres), `parent: {uuid, created_at}|null` (NULL también si el original ya se depuró), `resends: [{uuid, created_at, status}]`, `last_error`, `permissions: {resend, export}`, `can_resend` (= permiso de reenviar y sin bloqueo), `resend_blocked_reason` (`NOT_RESENDABLE|RECIPIENT_UNAVAILABLE|ATTACHMENT_UNAVAILABLE`|null, se calcula aunque el actor no pueda reenviar), `resend_blocked_message` (string|null, el motivo en español; ver §4) y `resend_address` (string|null: la dirección a la que iría el reenvío; NULL en cuenta y seguridad o si el destinatario no está disponible). En el detalle los adjuntos se revisan sin descargarlos (fila de `files`, huella guardada y archivo en el disco); el reenvío sí verifica los bytes, así que `can_resend = true` aún puede terminar en 422 `ATTACHMENT_UNAVAILABLE`.

Consultar el detalle deja auditoría `MAIL_HISTORY_VIEWED` (`metadata: {mail_uuid, view: "detail"}`), sin contenido.

## 3. `GET /{uuid}/html`

HTML guardado (solo BUSINESS, solo los primeros 90 días) como `text/html; charset=UTF-8` con `Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'; sandbox`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer` y `Cache-Control: no-store, private`. La web lo pide con `fetch` y lo muestra en un `<iframe sandbox srcDoc>` (web y API son de distinto origen). 404 si no hay HTML o no hay acceso; con `Accept: application/json` el 404 es JSON (`{"message"}`). Las imágenes en línea del correo original (`cid:`, el logo) y las remotas no se ven en esta vista. Auditoría `MAIL_HISTORY_VIEWED` (`view: "html"`).

## 4. `POST /{uuid}/resend` (`.resend`)

**202** `{"data": {"uuid": "<nuevo>"}}`; limitador 10/min por usuario (429 con `Retry-After`). Se envía por la cola a `resend_address`; el resultado aparece en la línea de tiempo de la entrada nueva. El job vuelve a validar el destinatario antes de enviar: si ya no está disponible, no envía y la entrada nueva queda FAILED con el motivo.

**422** (`message` = motivo, igual a `resend_blocked_message`):

| code | message |
|---|---|
| `NOT_RESENDABLE` | "Solo se reenvían los avisos de negocio. Los correos de cuenta y seguridad se piden de nuevo por su flujo normal." |
| `NOT_RESENDABLE` | "El correo no llegó a armarse; no hay contenido para reenviar." (falló antes de armarse) |
| `NOT_RESENDABLE` | "Solo se pueden reenviar correos de los últimos 90 días." (sin HTML guardado) |
| `NOT_RESENDABLE` | "El correo quedó recortado en el historial y no se puede reenviar igual." |
| `RECIPIENT_UNAVAILABLE` | "El destinatario ya no tiene un correo válido o su usuario está desactivado." |
| `RECIPIENT_UNAVAILABLE` | "El destinatario ya no pertenece a la organización del envío original." (el usuario cambió de organización, o el correo de la organización destinataria cambió) |
| `ATTACHMENT_UNAVAILABLE` | "Un adjunto ya no está disponible o no coincide con su huella; no se puede reenviar igual." |

Destinatario efectivo: usuario → su correo vigente si sigue activo y en la organización del envío original (`tenant_organization_id` u `organization_id` = `organization_id` de la entrada); correo de una organización → solo si sigue siendo el correo de esa organización; otra dirección → la guardada, si es válida.

## 5. `GET /export?<filtros §1>` (`.export`)

CSV UTF-8 con BOM, `Content-Type: text/csv; charset=UTF-8`, `Content-Disposition: attachment; filename="historial-correos-AAAAMMDD-HHMM.csv"` (hora de Bogotá). Columnas: `Fecha` (Bogotá, `AAAA-MM-DD HH:MM:SS`), `Estado` (En cola/Enviado/Fallido), `Tipo`, `Categoría` (Aviso de negocio/Cuenta y seguridad), `Organización`, `Usuario destinatario`, `Correo destinatario`, `Asunto`, `Intentos`, `Último error`, `Reenvío de` (uuid del original). Sin cuerpo; celdas que empiezan por `= + - @`, tabulador o retorno van con `'` delante. **422** `EXPORT_TOO_LARGE` (> 50 000 filas, campo `from`); limitador 5/min por usuario; auditoría `MAIL_HISTORY_EXPORTED` con `filters` y `rows`. Las filas son las que existían al empezar (tope de `id`), paginadas por clave en el orden de la lista: lo que se inserte durante la descarga no entra ni duplica filas.

## Cabecera del correo

Cada mensaje sale con `X-EcoLink-Mail-Id: <uuid aleatorio del mensaje>`. No deriva de las direcciones (code review 8); la correspondencia con las entradas del historial queda solo en el servidor.
