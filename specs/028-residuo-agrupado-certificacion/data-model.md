# Data Model: spec 028

Verificado contra el código real (research.md). Migraciones previstas `backend/database/migrations/2026_12_01_00000N_*`. Todas las cantidades NUMERIC(18,3) en kg.

## Tablas nuevas

### `reception_group_handlings` — modo de manejo de un grupo cerrado
| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| unload_reception_group_id | BIGINT NOT NULL UNIQUE | FK `unload_reception_groups` RESTRICT |
| gestor_organization_id | BIGINT NOT NULL | = `group.gestor_organization_id` (alcance) |
| mode | VARCHAR(12) NOT NULL | CHECK IN ('GROUPED','PER_WASTE') |
| grouped_name | VARCHAR(150) NULL | obligatorio si GROUPED (CHECK) |
| suggested_mode | VARCHAR(12) NOT NULL | el sugerido al cerrar (Subgestor → GROUPED) |
| chosen_by | BIGINT NULL | FK users SET NULL; NULL = sugerido por el sistema |
| chosen_at | TIMESTAMPTZ NULL | |
| version | INTEGER NOT NULL DEFAULT 1 | concurrencia |
| created_at, updated_at | | |

Punto de bloqueo del grupo (`FOR UPDATE`) para tratar, cerrar saldo, comprometer y almacenar (027).

### `received_lots` — residuo recibido (agrupado o por residuo)
| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| uuid | UUID NOT NULL UNIQUE | para la web |
| reception_group_handling_id | BIGINT NOT NULL | FK CASCADE (se recrean al cambiar modo) |
| unload_reception_group_id | BIGINT NOT NULL | FK RESTRICT (lecturas) |
| unload_reception_group_item_id | BIGINT NULL | FK RESTRICT; NULL ⇔ GROUPED |
| kind | VARCHAR(12) NOT NULL | GROUPED / PER_WASTE; CHECK coherente con el ítem |
| gestor_organization_id, receiving_branch_id, treatment_id | BIGINT NOT NULL | copiados del grupo/recepción para filtrar |
| unloaded_kg, conciliated_kg, treated_kg, certified_kg, delivered_kg | NUMERIC NULL | resumen (FR-020); `delivered_kg` lo llena la 027 |
| created_at, updated_at | | |

UNIQUE parcial: `(unload_reception_group_id) WHERE kind='GROUPED'`; `(unload_reception_group_item_id) WHERE kind='PER_WASTE'`.
Borrar un lote: RESTRICT desde inputs, cierres y compromisos (por eso el cambio de modo exige que no tenga nada).

### `certificate_lot_commitments` — kilos tratados asignados a un certificado
| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| certificate_id | BIGINT NOT NULL | FK RESTRICT |
| certificate_item_id | BIGINT NOT NULL | FK RESTRICT |
| waste_service_request_item_id | BIGINT NOT NULL | FK RESTRICT (resumen por ítem) |
| received_lot_id | BIGINT NOT NULL | FK RESTRICT |
| waste_treatment_execution_id | BIGINT NULL | FK RESTRICT |
| waste_treatment_balance_closure_id | BIGINT NULL | FK RESTRICT |
| quantity_kg | NUMERIC NOT NULL | CHECK > 0 |
| released_at | TIMESTAMPTZ NULL | al revocar el certificado |
| created_at | | |

CHECK exactamente uno de execution/closure. INDEX `(received_lot_id) WHERE released_at IS NULL`. Solo inserción y `released_at` una vez (trigger).

### `waste_quantity_events` — historial de cantidades (solo inserción)
| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| subject_type | VARCHAR(20) NOT NULL | REQUEST_ITEM / RECEIVED_LOT |
| subject_id | BIGINT NOT NULL | |
| stage | VARCHAR(20) NOT NULL | INITIAL, LOADED, UNLOADED, CONCILIATED, DISTRIBUTED, TREATED, CERTIFIED, DELIVERED |
| old_kg, new_kg | NUMERIC NULL | |
| source | VARCHAR(30) NOT NULL | SERVICE_REQUEST, COLLECTION, RECEPTION_CLOSE, CONCILIATION, DISTRIBUTION_CONFIRM, DISTRIBUTION_ANNUL, TREATMENT, BALANCE_CLOSURE, CERTIFICATE_ISSUE, CERTIFICATE_REVOKE, MANUAL, BACKFILL, STORAGE (027) |
| source_ref | JSONB NULL | ids del documento origen |
| reason | TEXT NULL | obligatorio si MANUAL (CHECK, 1–1000) |
| user_id | BIGINT NULL | FK users SET NULL |
| created_at | TIMESTAMPTZ NOT NULL | |

INDEX `(subject_type, subject_id, created_at)`. Trigger: sin UPDATE ni DELETE.

## Columnas nuevas

- `waste_service_request_items`: `initial_kg`, `loaded_kg`, `unloaded_kg`, `conciliated_kg`, `distributed_kg`, `treated_kg`, `certified_kg` (NUMERIC NULL, CHECK ≥ 0).
- `waste_treatment_execution_inputs`: `received_lot_id` NOT NULL FK RESTRICT; se **elimina** `weight_distribution_line_id` (y su UNIQUE pasa a `(execution_id, received_lot_id)`).
- `waste_treatment_balance_closures`: `received_lot_id` NOT NULL FK RESTRICT; se **elimina** `weight_distribution_line_id` y su UNIQUE.

## Triggers que cambian

| Trigger (migración 2026_11_29_00000x) | Cambio |
|---|---|
| `waste_treatment_line_overflow()` | Reemplazado por `received_lot_group_overflow()`: Σ finalizado + cerrado (+ el nuevo) de los lotes del grupo ≤ tope del grupo |
| `waste_treatment_line_is_confirmed()` / `waste_treatment_execution_inputs_confirmed_line` | Eliminados (ya no se exige distribución) |
| `waste_treatment_line_of_gestor()` | Reescrito por lote: recepción PLATFORM **cerrada**, gestor = organización de la ejecución, misma consistencia de sede/habilitación |
| `waste_treatment_balance_closures_guard` (+ `…000005`) | Por lote; cierre exige un tratamiento finalizado del lote con cantidad > 0 |
| `weight_distributions_with_treatments` | Eliminado (FR-014) |

## Reglas derivadas (servicios)

- **Tope del grupo** = `conciliatedWeightKg() ?? received_weight_kg` (R2).
- **Disponible para certificar del lote** = Σ inputs finalizados + Σ cierres − Σ compromisos vigentes; en PER_WASTE además ≤ distribuido del ítem − compromisos (R4).
- **Orden de bloqueo global**: distribuciones `FOR SHARE` → `reception_group_handlings` `FOR UPDATE` (id asc) → ejecución o certificado `FOR UPDATE`.

## Migración de datos (en la migración, determinista)

1. Por cada `unload_reception_groups` de recepción PLATFORM CLOSED: handling `PER_WASTE` (sugerido según R1) y un lote PER_WASTE por group_item.
2. Inputs y cierres: `received_lot_id` = lote del `line.unload_reception_group_item_id`. Falla si alguno no mapea.
3. Certificados emitidos vigentes: compromisos con la asignación cronológica de R4.
4. Resumen de cantidades: lo llena el seeder idempotente `WasteQuantityBackfillSeeder` (comando `quantities:backfill`) con eventos BACKFILL.

## `esquema-bd`

Al cerrar se agrega el punto 33 con estas tablas, columnas y triggers.
