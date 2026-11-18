# API contract: spec 017

Convención del repo: rutas bajo `/api/admin/` sin versión (ver el aviso en `routes/api.php`), autenticación Sanctum (cookie en web, Bearer en móvil).

## GET /api/admin/home-summary

Resumen de pendientes del usuario autenticado.

**Parámetros**: `refresh=1` (opcional) recalcula sin usar la caché. Sin él, la respuesta puede venir de la caché de 5 minutos por usuario (aclaración 19); `generated_at` dice cuándo se calculó.

**Autorización**: cualquier usuario autenticado. La respuesta solo trae las tarjetas que le aplican (data-model, catálogo); un usuario sin ninguna recibe `cards: []`.

**200**

```json
{
  "generated_at": "2026-11-17T15:04:05-05:00",
  "today": "2026-11-17",
  "timezone": "America/Bogota",
  "cards": [
    {
      "key": "routes_today",
      "module": "LOGISTICA",
      "label": "Recorridos de hoy",
      "status": "ok",
      "count": 3,
      "breakdown": [
        { "key": "CONF", "label": "Confirmados", "count": 2 },
        { "key": "EJEC", "label": "En ruta", "count": 1 }
      ],
      "href": "/admin/collection-routes?date=2026-11-17"
    },
    {
      "key": "receptions_to_register",
      "module": "OPERACIONES",
      "label": "Recepciones por registrar",
      "status": "unavailable",
      "count": null,
      "breakdown": [],
      "href": "/admin/unload-receptions?status=DECLARED"
    }
  ]
}
```

- `today` es la fecha calendario en la zona de la organización del usuario (Bogotá si no tiene, o para el staff). Los `href` con fecha usan ese valor.
- El desglose omite los estados en cero.
- `unavailable` se registra en el log con la `key` de la tarjeta y sin datos del usuario.

**401**: sin sesión. **422**: `refresh` que no es booleano.

**Caché** (aclaración 19): 5 minutos en el store por defecto de la app. La clave incluye el usuario, su tenant y un hash de sus permisos efectivos, los módulos habilitados, los roles de negocio activos, si es staff y la zona horaria de la organización: un cambio de cualquiera de ellos recalcula. `refresh=1` recalcula y reescribe la caché.

**Rate limiting** (aclaración 21): `refresh=1` limitado a 10 por minuto por usuario (`home-summary-refresh`) → 429 con `Retry-After` y `{"message": "Ya actualizó el resumen varias veces. Espere un momento e intente de nuevo."}`; las llamadas sin `refresh` no gastan ese balde. Toda la API autenticada: 300 por minuto por usuario (`api-authenticated`, por IP si no hay sesión) → 429 con `Retry-After`.

## Parámetros nuevos en listados existentes (aclaración 6)

| Endpoint | Parámetro | Efecto |
|---|---|---|
| `GET /api/admin/service-requests` | `awaiting=me` | Aplica `WasteServiceRequest::awaitingDecisionBy(tenant)`. Para el staff se ignora (sin tenant). |
| `GET /api/admin/unload-requests` | `awaiting=me` | Aplica `UnloadRequest::awaitingDecisionBy(tenant)`. Igual para el staff. |
| `GET /api/admin/treatment-approvals` | `awaiting=me` | Aplica `WasteTreatmentApproval::awaitingTechnicalResponseBy(tenant)`. Igual para el staff. |
| `GET /api/admin/unload-receptions` (`side=carrier`) | `since=30d` | Limita a recepciones pesadas en los últimos 30 días (aclaraciones 8 y 10); el enlace de la tarjeta lo usa junto con `requires_conciliation=1`. Solo acepta `30d`; en el lado planta → 422. |
| `GET /api/admin/organizations` | `active=0` | Filtra `is_active = false` (combinable con `status=PRO`). Solo staff, como hoy. Booleano; otro valor → 422. |
| `GET /api/admin/service-requests` | `status=in_progress` | Estado sintético "no final": excluye COMPLETED, CANCELLED, REJECTED (Borradores incluidos). |
| `GET /api/admin/service-requests` | `own=1` | Solo las propias del Generador (`organization_id` = tenant). Booleano; el staff lo ignora. |
| `GET /api/admin/unload-requests` | `status=in_progress` | Excluye RECEIVED, EXTERNAL_CLOSED, REJECTED, CANCELLED (APPROVED y EXTERNAL cuentan, aclaración 9). |
| `GET /api/admin/unload-requests` | `own=1` | Solo las propias del Generador: transportador = tenant y `service_modality = SELF_TRANSPORT` (aclaración 14). Booleano; el staff lo ignora. |
| `GET /api/admin/treatment-approvals` | `perspective=owner` | Solo las filas que el usuario ve como dueño del residuo (organización con dos perspectivas). Solo acepta `owner`; el staff lo ignora. |

**Validación de la revisión T033**: `status` en `organizations` y `service-requests` es texto de hasta 30 caracteres (`status[]=…` → 422); `per_page` en `treatment-approvals` va de 1 a 100.

`awaiting` acepta solo `me`; otro valor → 422. Los parámetros nuevos no amplían el alcance del listado: se aplican sobre el `visibleTo`/`accessibleBy` vigente.

**Invariante (SC-002)**: para todo usuario y tarjeta con `href` de listado, `count` = `total` del listado destino pedido con los parámetros del `href`. Cada tarjeta tiene un test que lo verifica.
