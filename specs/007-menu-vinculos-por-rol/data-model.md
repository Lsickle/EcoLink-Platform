# Data Model: Menú de vínculos comerciales por rol organizacional

**Sin cambios de esquema.** No hay migraciones; `esquema-bd` no cambia.

Tablas que se leen (definición en `.claude/skills/esquema-bd/SKILL.md`):

| Tabla | Columnas usadas |
|---|---|
| `generator_gestor_relationships` | `id, generator_organization_id, gestor_organization_id, is_active, created_at` |
| `generator_subgestor_relationships` | `id, generator_organization_id, subgestor_organization_id, is_active, created_at` |
| `subgestor_gestor_relationships` | `id, subgestor_organization_id, gestor_organization_id, is_active, created_at` |
| `organizations` | `id, legal_name` |
| `organization_business_roles` + `business_roles` | roles activos de la organización del usuario; `operates_in_platform` y `can_treat_waste` para marcar Gestores externos |

## Fila de perspectiva (proyección, no tabla)

Resultado de unir las fuentes de [research R3](./research.md#r3-fuentes-por-perspectiva-y-su-condición):

| Campo | Tipo | Origen |
|---|---|---|
| `source` | `'generator_gestor' \| 'generator_subgestor' \| 'subgestor_gestor'` | fuente de la fila |
| `relationship_id` | int | `id` en la tabla fuente; con `source` identifica el vínculo para revocar |
| `link_type` | enum de R3 | depende de la fuente y de qué lado está la organización |
| `counterparty` | `{ id, legal_name, is_reference_gestor? }` | la otra organización; `is_reference_gestor` solo en la perspectiva gestores |
| `is_active` | bool | tabla fuente |
| `created_at` | timestamp | tabla fuente; orden descendente, desempate por `source` y `relationship_id` |
| `can_revoke` | bool | la propia organización es el proveedor y el usuario tiene `<tipo>.revoke` |

## Reglas

- Para un usuario no-EcoLink, una fila solo existe si su organización es una de las dos partes del vínculo y tiene activo el rol que habilita esa fuente (FR-012, FR-015).
- Un mismo par de organizaciones puede aparecer en dos filas si están vinculadas en dos direcciones o por dos tipos de vínculo (spec, US4-4).
