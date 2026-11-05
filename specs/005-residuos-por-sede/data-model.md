# Data Model: Residuos por sede mediante exclusiones

## Tabla nueva: `branch_waste_exclusions`

Gap declarado (constitución, principio I): la tabla no existe en `esquema-bd`. Se agrega allí, y en la copia canónica del repo de documentación, en el mismo cambio que la migración.

```sql
CREATE TABLE branch_waste_exclusions (
  id BIGINT PK AUTOINCREMENT,
  uuid UUID NOT NULL UNIQUE DEFAULT gen_random_uuid(),
  tenant_organization_id BIGINT NULL,   -- = organization_id (convención de las tablas por tenant)
  organization_id BIGINT NOT NULL,      -- organización dueña de la sede y del residuo
  branch_id BIGINT NOT NULL,
  waste_id BIGINT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by BIGINT NULL
);
  -- UNIQUE (branch_id, waste_id)
  -- INDEX (waste_id)
  -- FK tenant_organization_id -> organizations.id  ON DELETE CASCADE
  -- FK organization_id -> organizations.id  ON DELETE CASCADE
  -- FK branch_id -> branches.id  ON DELETE CASCADE
  -- FK waste_id -> wastes.id  ON DELETE CASCADE
  -- FK created_by -> users.id  ON DELETE SET NULL
```

**Reglas de validación**

- La sede y el residuo deben tener el mismo `organization_id` (FR-004). Se valida en el controlador; la base no puede expresarlo con FKs simples.
- Solo residuos de Generador: excluye la referencia del catálogo del Gestor (`waste_type` = PREAPPROVED, criterio de `Waste::isPreapprovedReference()`) y las plantillas (`is_template = true`). No se filtra por `is_preapproved`, porque la spec 004 lo pone en `true` en residuos del Generador declarados desde un preaprobado, y esos sí deben aparecer (FR-016).
- No hay estados ni soft delete. Excluir inserta una fila (idempotente si ya existe) y volver a incluir la borra (idempotente si no existe). El historial queda en `security_logs` (R3).

**Relaciones (Eloquent)**

- `Branch::excludedWastes()` → `belongsToMany(Waste, 'branch_waste_exclusions')`
- `Waste::excludedBranches()` → `belongsToMany(Branch, 'branch_waste_exclusions')`
- Scope `Waste::scopeAppliesToBranch($query, $branchId)` → `whereDoesntHave('excludedBranches', fn ($q) => $q->whereKey($branchId))`

## Cambios en tablas existentes

| Tabla | Cambio |
|-------|--------|
| `wastes.branch_id` | Sin cambio de esquema. Queda **obsoleta para residuos de Generador**: no se escribe ni se muestra (R4, FR-022). |
| `security_logs` | Sin cambio de esquema. Eventos nuevos `BRANCH_WASTE_EXCLUDED` y `BRANCH_WASTE_INCLUDED` con `metadata.branch_id` y `metadata.waste_id`. |

## Derivados (no persistidos)

- **Residuo aplica en sede S** ⇔ no existe fila `(S, residuo)` en `branch_waste_exclusions`.
- **Residuo cargado por Excel con sede A**: al crearse, se inserta una exclusión por cada sede activa de la organización distinta de A. Las sedes creadas o reactivadas después no reciben exclusión (FR-003).
