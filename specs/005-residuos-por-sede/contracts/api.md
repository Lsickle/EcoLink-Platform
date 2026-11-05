# API Contracts: Residuos por sede

Prefijo real del proyecto: `/api/admin`. Autenticación por Sanctum, como el resto.

## Nuevos

### `GET /api/admin/branches/{branch}/wastes`

Pestaña Residuos (FR-006, FR-008).

- **Auth**: `branches.read` + `wastes.read` (decisión del usuario 2026-11-05) + `Branch::isAccessibleBy()` (personal de EcoLink: cualquier sede).
- **Query**: `search?` (nombre o código), `excluded?` (`true`/`false`, filtro opcional), `page?`, `per_page?` (por defecto 15).
- **200**:
  ```json
  {
    "data": [
      { "id": 12, "code": "RES-0012", "name": "Aceite usado", "status": "APR",
        "waste_category": { "id": 1, "name": "Industrial" },
        "is_excluded": true,
        "excluded_at": "2026-11-05T15:00:00Z", "excluded_by": { "id": 3, "username": "admin" } }
    ],
    "can_manage": true,
    "meta": { "current_page": 1, "last_page": 1, "total": 1 }
  }
  ```
  `can_manage` = el actor tiene `branches.update` sobre esa sede (el frontend lo usa para mostrar u ocultar los controles).
- **403**: sin permiso o sede ajena.

### `POST /api/admin/branches/{branch}/wastes/{waste}/exclusion`

Excluye el residuo de la sede (FR-007). Idempotente.

- **Auth**: `branches.update` + `isAccessibleBy()`.
- **201** (creada) o **200** (ya existía): `{ "is_excluded": true }`.
- **422** `waste`: el residuo no es de la organización de la sede, o es un preaprobado o una plantilla.
- **403**: sin permiso o sede ajena (FR-009).
- **Efecto**: registra `BRANCH_WASTE_EXCLUDED` en `security_logs` (solo cuando crea la fila).

### `DELETE /api/admin/branches/{branch}/wastes/{waste}/exclusion`

Vuelve a incluir el residuo. Idempotente.

- **Auth**: igual que POST.
- **200**: `{ "is_excluded": false }`.
- **Efecto**: registra `BRANCH_WASTE_INCLUDED` (solo cuando borra una fila).

### `GET /api/admin/wastes/{waste}/branches` (US6, 2026-11-05)

Pestaña Sucursales del detalle del residuo (FR-023, FR-024).

- **Auth**: ver el residuo (`WastePolicy::view`) + `branches.read` + ser de la organización del residuo o personal de EcoLink. Un Gestor o Subgestor que ve el residuo por su relación comercial recibe 403: las sedes del Generador son configuración interna (decisión 2026-11-05, hallazgo del backend en US6).
- **422** si el residuo no es de Generador (referencia del catálogo del Gestor o plantilla).
- **Sin paginación** (una organización tiene decenas de sedes, no miles). Lista todas las sedes no borradas de la organización del residuo, activas e inactivas, ordenadas por nombre.
- **200**:
  ```json
  {
    "data": [
      { "id": 1, "name": "Sede Bogotá", "code": "IMMETAL_BOGOTA", "is_active": true, "is_primary": true,
        "is_excluded": false, "excluded_at": null, "excluded_by": null }
    ],
    "can_manage": true
  }
  ```
  `can_manage` = el actor puede actualizar las sedes de esa organización (`branches.update` + `isAccessibleBy`, misma regla que `exclude`/`include`).
- Excluir e incluir reutilizan `POST`/`DELETE /api/admin/branches/{branch}/wastes/{waste}/exclusion`, sin cambios.

## Modificados

### `GET /api/admin/service-requests/eligible-wastes`

- **Nuevo query opcional**: `branch_id`. Si viene, la respuesta omite los residuos excluidos de esa sede (FR-011). Si la sede no es de la organización generadora: **422** `branch_id`.
- Sin `branch_id`: comportamiento actual.

### `POST /api/admin/service-requests` y `PUT /api/admin/service-requests/{id}`

- **Nueva validación por ítem** (FR-012): si el residuo está excluido de la sede de la solicitud (la que viene en el payload, o la guardada si no viene), responde **422** `items.{i}.waste_id`: "El residuo «{nombre}» está excluido de la sede «{sede}»."
- En `PUT`, si cambia `branch_id`, se valida contra la sede nueva todo el conjunto de ítems resultante (FR-013).
- `POST /api/admin/service-requests/{id}/submit`: revalida los ítems guardados contra la sede; un residuo excluido después del guardado → **422** `items.{i}.waste_id` (FR-012).
- Solicitudes fuera de DRAFT: sin cambios (ya no son editables, FR-014).

### `POST /api/admin/wastes` y `PUT /api/admin/wastes/{id}`

- `branch_id` deja de aceptarse. Se quita de las reglas, así que si llega se ignora (R4).

### `GET /api/admin/wastes`

- Se quita el filtro `branch_id` (no tiene consumidor en el frontend).

### Carga masiva de residuos (plantilla y subida, spec 003)

- Columna `sede` opcional (FR-017). Fila sin sede: residuo sin exclusiones. Fila con sede: exclusiones para las demás sedes activas (FR-019). El resultado por fila sigue informando `branch_name` (`null` cuando la fila no trae sede; el frontend lo muestra como "Todas las sedes").
