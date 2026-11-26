# API Contract: Bandeja de notificaciones (spec 022)

Prefijo `/api/admin`, Sanctum, limitador `inbox` (60/min por usuario). Todo es del usuario autenticado: una notificación ajena, de otra organización o cuyo permiso ya no tiene responde **404** con el cuerpo estándar.

## 1. `GET me/notifications/summary`

La consulta periódica de la campana.

```json
{"data": {"unread_count": 12, "latest": [
  {"uuid": "…", "event": "certificate.available", "category": "certificates", "title": "Certificado disponible", "body": "CER-2026-000004 de Gestor Planta Norte", "href": "/admin/certificates/…", "created_at": "…", "read_at": null, "archived_at": null}
]}}
```

`latest`: hasta 10, no archivadas, más recientes primero. La web muestra "9+" si `unread_count > 9`.

## 2. `GET me/notifications?status=&category=&from=&to=&page=`

- `status`: `active` (por defecto: no archivadas), `unread`, `archived`.
- `category`: módulo (ver data-model §1); `from`/`to`: fechas de creación (America/Bogota).
- Paginación estándar (`per_page` ≤ 50); `meta.categories` con los módulos presentes para el filtro.

## 3. `PATCH me/notifications/{uuid}`

- **Body**: `{"read": true|false}` y/o `{"archived": true|false}`. Archivar marca también leída; desarchivar la deja leída.
- **200**: la notificación actualizada. **422**: cuerpo vacío o valores no booleanos.

## 4. `POST me/notifications/read-all`

Marca como leídas todas las visibles no leídas del usuario. **200** `{"data": {"updated": 12}}`.

## 5. Errores y límites

- **401**: sesión expirada (la web deja de consultar).
- **429**: límite `inbox`, con `Retry-After`.
