# Data model: spec 001 — carga masiva de Generadores en segundo plano

Todas las migraciones son aditivas. Gap de `esquema-bd` declarado en research R9.

## `generator_bulk_imports` (nueva)

Una fila por archivo aceptado.

| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| uuid | UUID UNIQUE | Única clave expuesta por la API (R7). |
| tenant_organization_id | BIGINT NULL FK organizations | Tenant del actor; NULL para staff. |
| acting_organization_id | BIGINT FK organizations | En cuyo nombre se ejecuta. |
| created_by | BIGINT FK users | Quien subió el archivo; dueño de la consulta (FR-008). |
| link_as | VARCHAR(20) NULL | `gestor` \| `subgestor` \| NULL (inferido como hoy). |
| status | VARCHAR(20) | `QUEUED` → `PROCESSING` → `COMPLETED` \| `FAILED`. CHECK. |
| original_filename | VARCHAR(255) | Truncado como hoy (hallazgo B2). |
| file_sha256 | CHAR(64) | Huella del archivo; sigue en la auditoría tras la limpieza. |
| file_size_bytes | BIGINT | |
| storage_disk | VARCHAR(50) | Disco `bulk_imports` (R3). |
| stored_path | VARCHAR(500) NULL | NULL tras la limpieza. |
| file_purged_at | TIMESTAMPTZ NULL | |
| total_rows | INTEGER NULL | Filas de datos (sin vacías); lo fija el primer bloque. |
| total_groups | INTEGER NULL | Generadores distintos del archivo. |
| next_group_index | INTEGER DEFAULT 0 | Cursor de reanudación (R1). |
| processed_rows | INTEGER DEFAULT 0 | Para el avance "N de M filas". |
| created_count | INTEGER DEFAULT 0 | |
| linked_existing_count | INTEGER DEFAULT 0 | |
| error_count | INTEGER DEFAULT 0 | Incluye los errores de parseo. |
| parse_errors | JSONB DEFAULT '[]' | `[{row, message}]` previos a agrupar (R1). |
| failure_reason | VARCHAR(255) NULL | Genérico, sin detalles internos. |
| failed_at_row | INTEGER NULL | Primera fila del grupo donde quedó. |
| request_ip | VARCHAR(45) NULL | Para la auditoría desde el job (R6). |
| request_user_agent | VARCHAR(500) NULL | |
| started_at / finished_at | TIMESTAMPTZ NULL | |
| created_at / updated_at | TIMESTAMPTZ | |

Índices: `(created_by, created_at DESC)`, `(acting_organization_id, created_at DESC)`, `(created_at)` para la limpieza.

**Transiciones.**
- `QUEUED → PROCESSING`: primer bloque (fija `started_at`, `total_rows`, `total_groups`, `parse_errors`).
- `PROCESSING → COMPLETED`: `next_group_index = total_groups` (fija `finished_at`, emite `GENERATOR_BULK_IMPORT_EXECUTED`).
- `QUEUED | PROCESSING → FAILED`: `failed()` del job tras agotar los reintentos.
- `COMPLETED` y `FAILED` son finales. Un bloque que encuentra una carga final termina sin hacer nada.

## `generator_bulk_import_items` (nueva)

Resultado de cada grupo (Generador) procesado. Se escribe en la misma transacción que el grupo, o sola si el grupo falló.

| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| generator_bulk_import_id | BIGINT FK, cascade | |
| group_index | INTEGER | UNIQUE con la carga: un grupo nunca se registra dos veces (R1). |
| first_row | INTEGER | Fila de Excel del grupo. |
| outcome | VARCHAR(20) | `CREATED` \| `LINKED_EXISTING` \| `ERROR`. CHECK. |
| tax_id | VARCHAR(50) | Del archivo, normalizado. |
| legal_name | VARCHAR(255) | **Del archivo**, nunca de la base (FR-006, hallazgo #1). |
| organization_id | BIGINT NULL FK | Solo si `CREATED`. |
| branches_created | INTEGER DEFAULT 0 | |
| invited_user_id | BIGINT NULL FK users | Solo si `CREATED`. |
| invited_username | VARCHAR(100) NULL | |
| invited_email | VARCHAR(255) NULL | Normalizado (minúsculas, sin espacios); sirve para reconstruir la regla "correo repetido en el archivo" al reanudar (R4). Se actualiza al corregir el correo (FR-023); el anterior solo queda enmascarado en la auditoría. |
| error_message | VARCHAR(500) NULL | Solo si `ERROR`. |
| created_at | TIMESTAMPTZ | |

Sin columna de contraseña (FR-012, SC-003).

## `user_invitations` (cambio)

| Columna | Tipo | Notas |
|---|---|---|
| token_lookup | CHAR(64) NULL UNIQUE | HMAC-SHA256 del token con la clave de la app (R5). NULL en las invitaciones anteriores al cambio. |

`expires_at` no cambia de tipo: la vigencia ahora la decide quien emite (7 días por defecto, 30 desde la carga masiva).

Ciclo de vida (R10.3, FR-025): al aceptar se marca `accepted_at` con UPDATE condicional; se **borra** cuando el usuario se desactiva o cambia de correo. La huella usa una clave derivada (R10.5) y el upsert de `issueFor()` la actualiza.

## Sin cambio de esquema

- `users`: el administrador nace `PENDING_ACTIVATION` con el correo de la organización. `must_change_password` queda en `false` para estos usuarios; la columna sigue existiendo para los administradores creados antes, que todavía la tengan en `true`.
- `security_logs`: eventos nuevos `GENERATOR_BULK_IMPORT_QUEUED`, `GENERATOR_BULK_IMPORT_FAILED` y `USER_INVITATION_EMAIL_CORRECTED`; metadata `bulk_import_id`, `origin = QUEUE` y `requested_at` (R6, R10).
- `users` / `people`: en este camino el correo se guarda normalizado (R10.2).
