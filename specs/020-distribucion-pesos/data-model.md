# Data Model: Distribución de pesos de descargue (spec 020)

Todas las cantidades van en kg, NUMERIC(18,3), y se calculan en gramos enteros con bcmath. Migraciones `2026_11_23_000001`–`000005`.

## 0. `weight_distribution_statuses` (catálogo del motor, D-WF-06)

Tiene la misma forma que `conciliation_statuses` (spec 019): `id, code UNIQUE, name, description, is_initial, is_final, sort_order, is_active, timestamps`.

Seeder `WeightDistributionStatusSeeder`:

| code | name | inicial | final |
|---|---|---|---|
| DRAFT | Borrador | sí | no |
| CONFIRMED | Confirmada | no | sí |

`WeightDistributionWorkflowSeeder` crea el workflow de sistema `WEIGHT_DISTRIBUTION`:
- `entity_type = WEIGHT_DISTRIBUTION`;
- v1 PUBLISHED;
- transición DRAFT→CONFIRMED con los roles ADMINISTRADOR, LOGÍSTICA y OPERACIONES;
- entity binding `weight_distributions.weight_distribution_status_id` contra `weight_distribution_statuses`.

## 1. `weight_distributions` (una por descargue)

| Columna | Tipo | Notas |
|---|---|---|
| id, uuid | bigint, uuid UNIQUE | |
| tenant_organization_id | FK organizations | = carrier |
| unload_reception_id | FK unload_receptions UNIQUE | FR-004 |
| carrier_organization_id | FK organizations | `unload_receptions.tenant_organization_id` (R3) |
| receiving_organization_id | FK organizations | |
| mode | varchar(12) CHECK IN ('SUBGESTOR','AUTOMATIC') | R3 |
| weight_distribution_status_id | FK weight_distribution_statuses | motor |
| structure_hash | char(64) | R6 |
| version | integer NOT NULL DEFAULT 1 | concurrencia |
| draft_saved_at | timestamptz NULL | NULL = "Por distribuir" |
| draft_saved_by | FK users NULL | |
| confirmed_at | timestamptz NULL | |
| confirmed_by_user_id | FK users NULL | NULL en AUTOMATIC |
| created_by_trigger_user_id | FK users NULL | quién disparó la creación (cierre o acuerdo) |
| timestamps | | |

- **CHECK**: `confirmed_at` no es NULL si y solo si el estado es CONFIRMED. Se verifica en el servicio, porque el estado es una FK; en la BD, `confirmed_by_user_id` NULL o `mode = 'SUBGESTOR'`.
- **Triggers**:
  - `weight_distributions_frozen`: un UPDATE con `OLD.confirmed_at IS NOT NULL` lanza un error;
  - `weight_distributions_no_delete`.
- **Índices**: (carrier_organization_id, weight_distribution_status_id) y (receiving_organization_id).

## 2. `weight_distribution_groups` (base congelada por grupo)

| Columna | Tipo | Notas |
|---|---|---|
| id | | |
| weight_distribution_id | FK CASCADE | |
| unload_reception_group_id | FK UNIQUE | |
| base_kg | numeric(18,3) CHECK ≥ 0 | FR-001 |
| base_source | varchar(10) CHECK IN ('AGREED','SCALE') | |
| conciliation_id | FK conciliations NULL | si AGREED, NOT NULL (CHECK) |
| timestamps | | |

Trigger: congelado (sin UPDATE ni DELETE) una vez creado.

## 3. `weight_distribution_lines` (base certificable)

| Columna | Tipo | Notas |
|---|---|---|
| id | | |
| weight_distribution_id | FK CASCADE | |
| weight_distribution_group_id | FK | |
| unload_reception_group_item_id | FK UNIQUE | la línea de la 015 → servicio solicitado |
| generator_organization_id | FK organizations | denormalizado para la matriz y el certificado |
| generator_branch_id | FK branches | |
| waste_id | FK wastes | |
| suggested_kg | numeric(18,3) CHECK ≥ 0 | R5 |
| quantity_kg | numeric(18,3) NULL, CHECK NULL o ≥ 0 | borrador (NULL = celda vacía), y final al confirmar (NOT NULL exigido por el servicio) |
| timestamps | | |

- **Trigger** `weight_distribution_lines_frozen`: un UPDATE o DELETE cuando la distribución tiene `confirmed_at` lanza un error.
- **Invariante al confirmar** (en el servicio): para cada grupo, Σ `quantity_kg` = `base_kg`.

## 4. `weight_distribution_imports`

| Columna | Tipo | Notas |
|---|---|---|
| id, uuid | | |
| weight_distribution_id | FK | |
| uploaded_by | FK users | |
| original_filename | varchar(255) | |
| file_sha256 | char(64) | el archivo no se guarda |
| status | varchar(10) CHECK IN ('ACCEPTED','REJECTED') | |
| error_count | integer | |
| errors | jsonb NULL | los primeros 200: {row, column, header, code, message} |
| created_at | | |

Trigger: sin UPDATE ni DELETE.

## 5. Cambios en tablas existentes

- **Ninguna columna nueva.**
- Se agrega `WEIGHT_DISTRIBUTION` a `Workflow::ENTITY_TYPES` (app) y a `WorkflowController::CLONE_UNSUPPORTED_ENTITY_TYPES`.
- Permisos nuevos `weight_distributions.read` y `weight_distributions.manage` (seeders).

## 6. Anulación (Clarification 21, FR-025; migración `2026_11_24_000001`)

- `weight_distribution_statuses`: estado nuevo **ANNULLED** "Anulada" (final). CONFIRMED deja de ser final. Transición del workflow CONFIRMED → ANNULLED con ADMINISTRADOR, LOGÍSTICA y OPERACIONES.
- `weight_distributions`, columnas nuevas: `annulled_at timestamptz NULL`, `annulled_by_user_id FK users NULL`, `annulment_reason text NULL` (1–2000), `replaced_by_distribution_id FK weight_distributions NULL`. CHECK: las tres primeras todas NULL o todas NOT NULL; `annulled_at` solo si `confirmed_at` NOT NULL.
- **UNIQUE**: `unload_reception_id` pasa a UNIQUE parcial `WHERE annulled_at IS NULL` (una vigente por descargue). En `weight_distribution_lines` y `weight_distribution_groups`, el UNIQUE por línea o grupo de la 015 pasa a (`weight_distribution_id`, `unload_reception_group_item_id`) y (`weight_distribution_id`, `unload_reception_group_id`).
- **Triggers**: `weight_distributions_frozen` permite, solo una vez, el UPDATE que pasa de confirmada a anulada (cambian únicamente el estado, `annulled_*`, `annulment_reason`, `version`, `updated_at`) y luego el que fija `replaced_by_distribution_id` desde NULL. Las líneas y grupos siguen congelados.
- Permiso nuevo `weight_distributions.annul` (prioridad 3) para ADMINISTRADOR, LOGÍSTICA y OPERACIONES.
- **Base certificable** (FR-022): las líneas de la distribución CONFIRMED no anulada del descargue.

## Derivación de las líneas

```
unload_reception_group_items gi
  → transport_schedule_items tsi (gi.transport_schedule_item_id)
  → waste_service_request_items wsri (tsi.waste_service_request_item_id)
  → waste_service_requests wsr (wsri.service_request_id)
      generator_organization_id = wsr.organization_id
      generator_branch_id       = wsr.branch_id
  waste_id = tsi.waste_id
```

## Estados

```
(Readiness, SUBGESTOR) ──► DRAFT [draft_saved_at NULL = "Por distribuir"]
DRAFT ──guardar / importar──► DRAFT [draft_saved_at set = "En borrador"]
DRAFT ──confirmar (roles de la transición)──► CONFIRMED
(Readiness, AUTOMATIC) ──► DRAFT ──transitionAsSystem──► CONFIRMED (en la misma transacción)
CONFIRMED ──anular (motivo; roles de la transición)──► ANNULLED ──► job PrepareWeightDistribution: nueva distribución con el modo vigente
```
