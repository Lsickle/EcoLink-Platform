# Data Model: spec 027

Migraciones previstas `backend/database/migrations/2026_12_02_00000N_*`. Cantidades NUMERIC(18,3).

## `storage_placements` — saldo de un residuo recibido en un espacio
| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| uuid | UUID NOT NULL UNIQUE | |
| received_lot_id | BIGINT NOT NULL | FK `received_lots` RESTRICT |
| branch_location_id | BIGINT NOT NULL | FK `branch_locations` RESTRICT; trigger: `location_type = 'STORAGE'` y misma sede que la recepción del lote |
| storage_area_id | BIGINT NOT NULL | copia del área del espacio (bloqueo y consultas) |
| organization_id | BIGINT NOT NULL | gestor dueño (= lote) |
| quantity_kg | NUMERIC NOT NULL DEFAULT 0 | CHECK ≥ 0 |
| quantity_l | NUMERIC NULL | obligatorio (≥ 0) si el espacio es en L; NULL si es en kg (trigger) |
| first_placed_at, last_moved_at | TIMESTAMPTZ | |
| first_placed_by | BIGINT NULL | FK users SET NULL |
| created_at, updated_at | | |

UNIQUE `(received_lot_id, branch_location_id)`. INDEX `(branch_location_id) WHERE quantity_kg > 0`. Sin DELETE ni TRUNCATE. Capacidad: Σ por espacio (kg o L según unidad) ≤ `max_capacity` (servicio + trigger diferido por espacio).

## `storage_movements` — libro (solo inserción)
| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| uuid | UUID NOT NULL UNIQUE | |
| organization_id | BIGINT NOT NULL | |
| received_lot_id | BIGINT NOT NULL | FK RESTRICT |
| type | VARCHAR(12) NOT NULL | PLACE, TRANSFER, TREATMENT, RETURN, DELIVERY, SHRINKAGE |
| from_location_id | BIGINT NULL | NULL en PLACE |
| to_location_id | BIGINT NULL | NULL en TREATMENT, DELIVERY, SHRINKAGE y RETURN a Por ubicar |
| quantity_kg | NUMERIC NOT NULL | CHECK > 0 |
| quantity_l | NUMERIC NULL | |
| waste_treatment_execution_id | BIGINT NULL | FK RESTRICT; obligatorio en TREATMENT y RETURN |
| destination | VARCHAR(200) NULL | obligatorio en DELIVERY |
| reference | VARCHAR(100) NULL | obligatorio en DELIVERY |
| reason | TEXT NULL | obligatorio en SHRINKAGE (1–1000) |
| balances | JSONB NOT NULL | saldos antes/después de los espacios afectados |
| user_id | BIGINT NULL | FK users RESTRICT |
| created_at | TIMESTAMPTZ NOT NULL | |

CHECKs por tipo (origen/destino/campos obligatorios). Trigger: sin UPDATE, DELETE ni TRUNCATE. INDEX `(received_lot_id, created_at)`, `(from_location_id)`, `(to_location_id)`, `(waste_treatment_execution_id)`.

## Columnas nuevas
- `branch_locations.storage_alert_level` VARCHAR(6) NULL (GREEN/YELLOW/RED; solo STORAGE).

## Cambios a triggers de la 028
- `reception_group_handlings`: el cambio de `mode` también se niega si hay `storage_placements` con cantidad o `storage_movements` en lotes del manejo.

## Catálogos
- Permiso `storage_inventory.operate` (ADMINISTRADOR, OPERACIONES).
- Evento `storage.space_level_reached` en `notification_events` + plantilla de bandeja (spec 023).

## `esquema-bd`
Punto 34 al cerrar (desvío del canon D-TRT `waste_storage_placements`: saldo + libro).
