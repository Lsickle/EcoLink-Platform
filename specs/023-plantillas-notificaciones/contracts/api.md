# API Contract: Administración de la bandeja (spec 023)

Prefijo `/api/admin`, Sanctum. Solo staff con `notifications.templates.read` (lista, detalle, historial, vista previa) o `.manage` (`PUT`, `test`, `restore`); cualquier otro actor recibe **404** con el cuerpo estándar (`{"message": "No se encontró el aviso."}`), igual que un código inexistente y antes de validar el cuerpo.

## 1. `GET notification-events?category=&active=&criticality=`

`active` acepta `1`/`0`/`true`/`false`; `criticality` uno de `LOW|NORMAL|HIGH|CRITICAL`; `category` uno de `meta.categories` (si no, 422). Orden: módulo y nombre. `roles` y `role_count` son los roles elegidos para la bandeja; `updated_at`/`updated_by` son del último cambio administrado (`null` si nadie lo editó).

```json
{"data": [{"code": "certificate.available", "name": "Certificado disponible", "category": "certificates",
  "is_active": true, "criticality": "CRITICAL", "recipient_mode": "ORGANIZATION_PERMISSION",
  "permission_code": "certificates.read", "role_count": 1, "roles": [{"id": 2, "name": "Logística"}],
  "updated_at": "…"|null, "updated_by": {"name": "…"}|null}],
 "meta": {"categories": ["certificates", "…"]}}
```

## Reglas de texto (título y cuerpo; `PUT`, `preview`, `test` y `restore`)

Revisión de seguridad M2, B1, B2. 422 por campo (`errors.title` / `errors.body`):
- `No se permiten direcciones web, correos ni dominios en el texto.`: `http://`, `https://`, `www.`, `algo@dominio`, `palabra.tld` (TLD de 2+ letras, p. ej. `ejemplo.co`, `x.com`). No afecta códigos (`CER-2026-000001`, `SR-23-…`, `RES-0001`), números con puntos (`1.250`) ni abreviaturas (`S.A.S.`).
- `El texto no puede tener caracteres de control ni de dirección.`: `\p{Cc}` salvo tabulador y saltos de línea, U+202A–U+202E y U+2066–U+2069 (el ZWJ U+200D se permite).
- `El texto tiene caracteres que no son válidos.`: UTF-8 inválido.

## 2. `GET notification-events/{code}`

```json
{"data": {"code": "…", "name": "…", "category": "…", "permission_code": "…", "permission_codes": ["…"], "recipient_mode": "…",
  "is_active": true, "criticality": "NORMAL",
  "template": {"title": "…", "body": "…", "version": 3, "invalid_variables": []},
  "defaults": {"title": "…", "body": "…"},
  "variables": [{"name": "request_number", "description": "…", "example": "…"}],
  "roles": [{"id": 2, "code": "LOGÍSTICA", "name": "Logística", "is_available": true}],
  "available_roles": [{"id": 1, "code": "ADMINISTRADOR", "name": "Administrador"}],
  "limits": {"title": 200, "body": 500},
  "permissions": {"manage": true}}}
```

`template.invalid_variables`: variables (o llaves mal formadas) del texto vigente que el aviso ya no ofrece; si no está vacío, el aviso sale con el texto por defecto hasta corregirlo. `available_roles`: roles de sistema activos. `roles[].is_available` (revisión de código 1): `false` si un rol elegido dejó de ser elegible (inactivo o borrado); se muestra para poder quitarlo, la entrega ya lo ignora. En el `PUT` solo se validan los roles **agregados**: conservar o quitar uno no disponible se permite; agregarlo da `UNKNOWN_ROLE`. `permission_codes` (revisión de seguridad I2): todos los permisos con que puede salir el aviso, el principal (`permission_code`) primero; `relationship.created` trae `generator_gestor_relationships.read` y `generator_subgestor_relationships.read`; vacío si el aviso no va por permiso.

## 3. `PUT notification-events/{code}`

- **Body**: `{"expected_version": 3, "title": "…", "body": "…", "is_active": true, "criticality": "NORMAL|CRITICAL", "role_ids": [2]}` (todas las claves salvo `expected_version` son opcionales; se envía lo que cambia).
- **200**: detalle §2 con la versión nueva.
- **409** `TEMPLATE_CHANGED` (+ `current_version`). **422**: `UNKNOWN_VARIABLE` (`variables: ["x"]` = nombres que el aviso no ofrece; `malformed: true|false` = hay llaves sueltas, vacías o con nombre mal formado, que no se listan en `variables`), `CRITICAL_CANNOT_BE_DISABLED` (también si se marca crítico un aviso inactivo sin activarlo), `RECIPIENTS_FIXED`, `UNKNOWN_ROLE` (+ `role_ids` rechazados), largo, vacío o con caracteres de control (`errors.title`, `errors.body`); `criticality` solo `NORMAL|CRITICAL`.
- Las variables y los roles se validan solo si cambian (un texto vigente inválido no impide desactivar). Un guardado sin cambios responde 200 sin versión nueva (`is_active` como `1`, `"1"` o `true` frente a un aviso activo no es cambio).

## 4. `POST notification-events/{code}/preview`

- **Body**: `{"title": "…", "body": "…"}` (ambos obligatorios) → **200** `{"data": {"title": "…", "body": "…", "length": {"title": 27, "body": 28}, "near_limit": false}}` renderizado con los ejemplos y **sin recortar** (revisión de seguridad B4): `length` es el largo armado y `near_limit` es `true` si a título o cuerpo les queda menos del 20 % del límite (o lo pasan); se comparan con `limits` del §2. **422** `UNKNOWN_VARIABLE` o reglas de texto (ver abajo). Basta `notifications.templates.read` (no muta nada).

## 5. `POST notification-events/{code}/test`

- **Body** opcional `{"title", "body"}` sin guardar (si no, la plantilla vigente). Crea una notificación de prueba en la bandeja del actor (`is_test = true`, sin `href`). **201** `{"data": {"uuid": "…"}}`; **422** `UNKNOWN_VARIABLE`, reglas de texto, o `RENDERED_TOO_LONG` (+ `length`, en `errors.title`/`errors.body`) si con los ejemplos pasa el límite: la prueba no recorta. Exige `.manage`. Limitador 10/min por usuario, aplicado **después** de autorizar y validar (revisión de código 3): quien no tiene acceso recibe siempre 404; el staff que lo pasa recibe 429 con `Retry-After`.

## 6. `GET notification-events/{code}/versions`

`{"data": [{"version": 3, "reason": "EDIT", "title", "body", "is_active", "criticality", "roles": [{"id", "code", "name"}], "changed_fields": ["title", "role_ids"], "restored_from_version": null, "created_by": {"name"}|null, "created_at"}]}` (más reciente primero). `changed_fields` compara con la versión anterior (`title|body|is_active|criticality|role_ids`; vacío en la primera).

## 7. `POST notification-events/{code}/versions/{version}/restore`

- **Body**: `{"expected_version": 4}` → **200** detalle §2 con versión nueva (`reason = RESTORE`); restaura **solo el título y el cuerpo** de la versión elegida; la activación, la criticidad y los roles actuales se mantienen y la versión nueva guarda la configuración resultante (`changed_fields` de esa versión: solo `title`/`body`). **404** si la versión no existe; **409** `TEMPLATE_CHANGED`; **422** `UNKNOWN_VARIABLE` si el texto usa variables que el aviso ya no ofrece, o reglas de texto (una versión anterior con una dirección web, por ejemplo).

## 8. Bandeja (spec 022)

`InboxNotificationResource` agrega `is_test` (la campana y la página muestran la etiqueta "Prueba").
