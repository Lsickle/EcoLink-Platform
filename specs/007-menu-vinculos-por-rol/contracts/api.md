# API Contract: Menú de vínculos comerciales por rol organizacional

## GET `/api/admin/linked-organizations` (nuevo)

Lista de vínculos de la organización del usuario desde una perspectiva. Requiere sesión (Sanctum).

**Query**

| Parámetro | Tipo | Requerido | Notas |
|---|---|---|---|
| `counterparty` | `gestores` \| `generadores` \| `subgestores` | sí | 422 si falta o no es válido |
| `active_only` | bool | no | igual que las listas actuales |
| `page` | int | no | |
| `per_page` | int | no | 15 por defecto, tope 100 |

**Autorización**

- **403** si el usuario es personal de EcoLink (ellos usan las tres listas existentes; research R7).
- Las fuentes se filtran según research R3. El rol organizacional y el permiso `.read` se evalúan por fuente.
- Si ninguna fuente aplica (sin rol o sin permiso), responde **200** con la lista vacía. No hay 403, porque el menú ya oculta la entrada y una lista vacía no filtra nada.

**200**: paginador estándar de Laravel (`data`, `current_page`, `last_page`, `total`, `per_page`…):

```json
{
  "data": [
    {
      "source": "generator_gestor",
      "relationship_id": 42,
      "link_type": "CLIENT_AS_GESTOR",
      "counterparty": { "id": 11, "legal_name": "Distribuidora Ejemplo Uno S.A.S." },
      "is_active": true,
      "created_at": "2026-10-01T15:00:00Z",
      "can_revoke": true
    },
    {
      "source": "subgestor_gestor",
      "relationship_id": 7,
      "link_type": "SUBGESTOR_OF_GESTOR",
      "counterparty": { "id": 20, "legal_name": "Tratamientos del Caribe S.A.S.", "is_reference_gestor": true },
      "is_active": true,
      "created_at": "2026-09-20T12:00:00Z",
      "can_revoke": true
    }
  ],
  "current_page": 1,
  "last_page": 1,
  "per_page": 15,
  "total": 2
}
```

- `counterparty` lleva solo `id` y `legal_name`, más `is_reference_gestor` en la perspectiva `gestores`. No incluye NIT, sedes ni contactos.
- Orden: `created_at` descendente; desempate por `source` y luego `relationship_id`, ambos descendentes.

## GET `/api/user` (`AuthController::me`, modificado)

Agrega `organization_primary_business_role_code: string | null`, el código del rol principal (`GENERATOR`, `GESTOR`, `SUBGESTOR`…) junto al nombre que ya viaja en `organization_primary_business_role`.

## Sin cambios

- `GET/POST /api/admin/generator-gestor-relationships`, `POST …/{id}/revoke`.
- `GET/POST /api/admin/generator-subgestor-relationships`, `POST …/{id}/revoke`.
- `GET/POST /api/admin/subgestor-gestor-relationships`, `POST …/{id}/revoke`.

La pantalla nueva registra y revoca con estos mismos endpoints, según `source` y `relationship_id`.
