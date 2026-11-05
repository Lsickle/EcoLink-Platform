# Data Model — 004

## `wastes` (columnas nuevas)

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `preapproved_source_approval_id` | `bigint` FK → `waste_treatment_approvals.id`, `nullOnDelete` | sí | Evaluación técnica del preaprobado elegido. De ella salen el preaprobado de origen (`->waste`) y el tratamiento de sede (`->branch_treatment_id`). |
| `preapproved_source_mode` | `varchar(20)` | sí | `TEMPLATE` (tarjeta "Residuo Preaprobado": clasificación fija) o `SUGGESTION` (sugerencia pasiva: clasificación editable). Siempre `NULL` si la columna anterior es `NULL`. |

- **Índice**: `preapproved_source_approval_id`.
- **Invariante de aplicación**: ambas columnas son `NULL` o ambas tienen valor.
- **Gap de `esquema-bd`**: las columnas no están en el DDL canónico; hay que agregarlas allá.
- Se conservan `is_preapproved` y `preapproved_by_organization_id`. Se llenan al **heredar** (D3), no al elegir.

### Relaciones (modelo `Waste`)
- `preapprovedSourceApproval(): BelongsTo<WasteTreatmentApproval>`
- `isClassificationLocked(): bool` → `preapproved_source_mode === 'TEMPLATE'`
- Constantes `PREAPPROVED_SOURCE_TEMPLATE = 'TEMPLATE'` y `PREAPPROVED_SOURCE_SUGGESTION = 'SUGGESTION'`.
- `preapproved_source_*` quedan fuera de `$fillable` y de `validationRules()`. Solo los escriben los endpoints dedicados, con `forceFill`.

## Transiciones

```text
BR (sin origen)
  ── POST preapproved-source ─────────▶ BR + TEMPLATE  (clasificación copiada, fija)
  ── usar sugerencia (BR) ────────────▶ BR + SUGGESTION
BR + TEMPLATE|SUGGESTION
  ── DELETE preapproved-source ───────▶ BR (sin origen)
  ── submit, validaciones OK, origen válido ──▶ DEC ──▶ CLS
       (evaluación heredada creada, is_preapproved=true, preapproved_by_organization_id)
  ── submit, validaciones OK, origen inválido ─▶ DEC  (+ preapproved_warning; origen limpiado)
  ── submit, validaciones fallan ─────▶ BR  (nada cambia)
DEC|REV (sugerencia desde el detalle) ──▶ CLS  (herencia inmediata, como hoy)
```

Después de declarar, el origen se conserva para trazabilidad (FR-014). En modo `TEMPLATE` el bloqueo de la clasificación sigue vigente en todos los estados.

## `files` (sin cambios de esquema)
- **SDS del preaprobado**: `entity_type='WASTE'`, `entity_id=<id del preaprobado>`, `file_category='SDS'`.
- **Copia al residuo del Generador**: fila nueva con su propio `storage_path` bajo `files/waste/{destino}/SDS/`, el mismo `file_hash_sha256`, `uploaded_by_user_id = actor` y `description` vacía. La trazabilidad de la copia queda en el evento de auditoría (`copied_from_file_id`), no en una columna.

## Relaciones comerciales (sin cambios)
`generator_gestor_relationships(generator_organization_id, gestor_organization_id, is_active)`, `generator_subgestor_relationships(generator_organization_id, subgestor_organization_id, is_active)` y `subgestor_gestor_relationships(subgestor_organization_id, gestor_organization_id, is_active)`.
