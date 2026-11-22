# Data model: spec 018 — carga masiva de Residuos en segundo plano

Las migraciones son aditivas. Las tablas copian el diseño de `generator_bulk_imports` y `generator_bulk_import_items` (spec 001). Son propias de Residuos por decisión del usuario.

## `waste_bulk_imports` (nueva)

| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| uuid | UUID UNIQUE DEFAULT gen_random_uuid() | Única clave expuesta. |
| uploader_organization_id | BIGINT NULL FK organizations | Tenant de quien subió. NULL si es staff. Sirve para la visibilidad (R4) y para revalidar (R3). |
| acting_organization_id | BIGINT FK organizations | Dueña de los residuos. |
| created_by | BIGINT FK users | |
| status | VARCHAR(20) | `QUEUED` → `PROCESSING` → `COMPLETED` \| `FAILED`. CHECK. |
| original_filename | VARCHAR(255) | |
| file_sha256 | CHAR(64) | |
| file_size_bytes | BIGINT | |
| storage_disk | VARCHAR(50) | |
| stored_path | VARCHAR(500) NULL | NULL tras la limpieza. |
| file_purged_at | TIMESTAMPTZ NULL | |
| total_rows | INTEGER NULL | Filas de datos, sin las vacías. Lo fija el primer bloque. |
| total_valid_rows | INTEGER NULL | Filas que pasaron el parseo. Es el límite del cursor. |
| next_row_index | INTEGER DEFAULT 0 | Cursor de reanudación (R1). |
| processed_rows | INTEGER DEFAULT 0 | Para el avance "N de M". Incluye los errores de parseo. |
| created_count | INTEGER DEFAULT 0 | |
| error_count | INTEGER DEFAULT 0 | Incluye los errores de parseo. |
| parse_errors | JSONB DEFAULT '[]' | `[{row, message}]` |
| failure_reason | VARCHAR(255) NULL | |
| failed_at_row | INTEGER NULL | |
| request_ip | VARCHAR(45) NULL | |
| request_user_agent | VARCHAR(500) NULL | |
| started_at / finished_at | TIMESTAMPTZ NULL | |
| created_at / updated_at | TIMESTAMPTZ | |

**Índices:** `(created_by, created_at DESC)`, `(uploader_organization_id, created_at DESC)`, `(acting_organization_id, created_at DESC)` y `(created_at)`.

**FKs:** todas `ON DELETE RESTRICT`.

**Transiciones:** las mismas de la 001. `COMPLETED` cuando `next_row_index = total_valid_rows`. `COMPLETED` y `FAILED` son finales.

## `waste_bulk_import_items` (nueva)

| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| waste_bulk_import_id | BIGINT FK, cascade | |
| row_index | INTEGER | UNIQUE junto con la carga: una fila nunca se registra dos veces (R1). |
| excel_row | INTEGER | Fila de Excel. |
| outcome | VARCHAR(20) | `CREATED` \| `ERROR`. CHECK. |
| waste_id | BIGINT NULL FK wastes | Solo si es `CREATED`. |
| waste_name | VARCHAR(255) NULL | Copia, para el resultado aunque el residuo cambie después. |
| waste_code | VARCHAR(100) NULL | |
| branch_name | VARCHAR(255) NULL | NULL significa "Todas las sedes". |
| waste_danger_name | VARCHAR(255) NULL | |
| error_message | VARCHAR(500) NULL | Solo si es `ERROR`. |
| created_at | TIMESTAMPTZ | |

**Restricciones:** UNIQUE `waste_bulk_import_items_import_row_unique (waste_bulk_import_id, row_index)`. `waste_id` es `ON DELETE SET NULL`: un residuo borrado después no rompe el historial.

Comprobar en `esquema-bd` las longitudes reales de `wastes.name` y `wastes.code` antes de fijar las de la tabla.

## Sin cambio de esquema

- `wastes`, `branch_waste_exclusions` y los pivotes de clasificación siguen como hoy.
- `security_logs` tiene eventos nuevos, `WASTE_BULK_IMPORT_QUEUED` y `WASTE_BULK_IMPORT_FAILED`, y metadata nueva: `bulk_import_id`, `origin` y `requested_at`.
