# Data model — Spec 019

Desvíos respecto del DDL documentado: research R1. El estado va por el motor de workflow (R2, D-WF-06).

## 0. `conciliation_statuses` (nueva, migración `2026_11_22_000001`)

Es el catálogo del motor de workflow (D-WF-06, R2). Tiene las mismas columnas que `unload_request_statuses`:
- `id`, `uuid`;
- `tenant_organization_id`: la organización plataforma;
- `code`, `name`, `description`, `sort_order`, `is_initial`, `is_final`, `color_hex`, `icon`, `is_active`, `metadata`;
- `created_at`, `updated_at`, `deleted_at`;
- UNIQUE (tenant_organization_id, code).

| code | name | is_initial | is_final |
|---|---|---|---|
| OPEN | Abierta | ✓ | |
| AGREED | Acordada | | ✓ |

**Siembra**: `ConciliationStatusSeeder` carga las filas. `ConciliationWorkflowSeeder` crea el workflow de sistema `CONCILIATION` con:
- la versión 1 PUBLISHED;
- la transición `OPEN → AGREED`, con roles ADMINISTRADOR, LOGÍSTICA y OPERACIONES;
- el binding `conciliations.conciliation_status_id`.

Los dos van en `DatabaseSeeder`, y se deben correr al desplegar.

## 1. `conciliations` (nueva, migración `2026_11_22_000002`)

| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| uuid | UUID NOT NULL UNIQUE | Usado en las URL y en la API |
| tenant_organization_id | BIGINT NOT NULL FK organizations | = carrier_organization_id; ancla del tenant |
| reference_number | VARCHAR(30) NOT NULL | `CNC-{año}-{000001}` (R6); UNIQUE (tenant_organization_id, reference_number) |
| unload_reception_group_id | BIGINT NOT NULL **UNIQUE** FK unload_reception_groups RESTRICT | Una por grupo (FR-001) |
| unload_reception_id | BIGINT NOT NULL FK unload_receptions RESTRICT | |
| transport_route_id | BIGINT NOT NULL FK transport_routes RESTRICT | |
| manifest_unload_id | BIGINT NULL FK manifest_unloads RESTRICT | NULL en EXTERNAL |
| carrier_organization_id | BIGINT NOT NULL FK organizations | `unload_receptions.tenant_organization_id` |
| receiving_organization_id | BIGINT NOT NULL FK organizations | `unload_receptions.receiving_organization_id` |
| mode | VARCHAR(15) NOT NULL | `BILATERAL` \| `SINGLE_PARTY` (R3) |
| conciliation_status_id | BIGINT NOT NULL FK conciliation_statuses RESTRICT | Lo gobierna el motor (R2) |
| awaiting_organization_id | BIGINT NULL FK organizations | Turno; NULL si AGREED |
| opened_by_user_id | BIGINT NOT NULL FK users | |
| opened_by_organization_id | BIGINT NOT NULL FK organizations | |
| loaded_weight_kg | NUMERIC(18,3) NOT NULL | Copia fija del grupo (FR-013) |
| declared_unload_kg | NUMERIC(18,3) NULL | |
| received_weight_kg | NUMERIC(18,3) NULL | |
| discrepancy_kg | NUMERIC(18,3) NULL | |
| discrepancy_percentage | NUMERIC(8,2) NULL | |
| tolerance_percent | NUMERIC(5,2) NULL | |
| agreed_quantity_kg | NUMERIC(18,3) NULL | |
| agreed_at | TIMESTAMPTZ NULL | |
| agreed_by_user_id | BIGINT NULL FK users | |
| agreed_by_organization_id | BIGINT NULL FK organizations | |
| version | INTEGER NOT NULL DEFAULT 1 | |
| created_at / updated_at | TIMESTAMPTZ | |

**CHECK**:
Un CHECK no puede leer el código del catálogo, así que el par turno/acuerdo funciona como invariante. El servicio lo mantiene sincronizado con el estado en una sola escritura, a través del motor.
- `mode IN (...)`.
- `agreed_at IS NULL` ⇔ `awaiting_organization_id IS NOT NULL`.
- `agreed_quantity_kg`, `agreed_at`, `agreed_by_user_id` y `agreed_by_organization_id`: los cuatro NULL o los cuatro NOT NULL.
- `mode = 'SINGLE_PARTY'` nace acordada: se inserta OPEN y se transiciona a AGREED en la misma transacción (R2). Lo cubre un test; no hay CHECK.
- `awaiting_organization_id IN (carrier_organization_id, receiving_organization_id)`.
- `agreed_quantity_kg >= 0`.

**Índices**:
- (carrier_organization_id, conciliation_status_id);
- (receiving_organization_id, conciliation_status_id);
- (awaiting_organization_id) WHERE agreed_at IS NULL.

**Triggers**:
- `conciliations_frozen_when_agreed`: BEFORE UPDATE con `OLD.agreed_at IS NOT NULL` → excepción.
- BEFORE DELETE → excepción.

## 2. `conciliation_proposals` (nueva, migración `2026_11_22_000003`)

| Columna | Tipo | Notas |
|---|---|---|
| id | BIGINT PK | |
| uuid | UUID NOT NULL UNIQUE | Lo envía el cliente al aceptar o contraproponer (R5) |
| conciliation_id | BIGINT NOT NULL FK conciliations RESTRICT | |
| sequence | SMALLINT NOT NULL | 1, 2, 3…; UNIQUE (conciliation_id, sequence) |
| proposed_by_user_id | BIGINT NOT NULL FK users | |
| proposed_by_organization_id | BIGINT NOT NULL FK organizations | |
| quantity_kg | NUMERIC(18,3) NOT NULL | ≥ 0 |
| reason | TEXT NOT NULL | Texto libre (D-RCP-03), de 1 a 2000 caracteres |
| status | VARCHAR(10) NOT NULL | `PENDING` \| `ACCEPTED` \| `REJECTED` |
| responded_by_user_id | BIGINT NULL FK users | |
| responded_by_organization_id | BIGINT NULL FK organizations | |
| responded_at | TIMESTAMPTZ NULL | |
| created_at / updated_at | TIMESTAMPTZ | |

**CHECK**:
- `status = 'PENDING'` ⇔ `responded_* IS NULL`.
- `quantity_kg >= 0`.
- `char_length(btrim(reason)) > 0`.

**Índice parcial UNIQUE**: (conciliation_id) WHERE status = 'PENDING'. Hay a lo sumo una propuesta pendiente.

**Triggers**:
- Solo se permite UPDATE de PENDING → ACCEPTED o REJECTED, cambiando únicamente `status`, `responded_*` y `updated_at`.
- DELETE prohibido.

En SINGLE_PARTY, la única propuesta nace con `status = 'ACCEPTED'`, y en `responded_*` el mismo usuario y la misma organización que la proponen.

## 3. Evidencias (`files`, existente)

| Campo | Valor |
|---|---|
| `entity_type` | `CONCILIATION_PROPOSAL` (nuevo en `File::ENTITY_MODELS`) |
| `entity_id` | `conciliation_proposals.id` |
| `file_category` | `CONCILIATION_EVIDENCE` |
| Formatos | pdf, jpg, jpeg, png, webp |
| Tamaño | 10 MB cada uno |
| Cantidad por propuesta | De 0 a 5; en SINGLE_PARTY, de 1 a 5 |
| `tenant_organization_id` | Organización de quien sube |

## 4. Transiciones

```
(grupo requires_conciliation, recepción CLOSED, sin conciliación)
   ── abrir [BILATERAL]: proposal#1 PENDING ──▶ OPEN (awaiting = la otra parte)
   ── registrar [SINGLE_PARTY]: proposal#1 ACCEPTED; inserta OPEN y el motor
                                transiciona a AGREED en la misma transacción

OPEN (awaiting = X)
   ── X acepta la última PENDING ──▶ AGREED por el motor (OPEN → AGREED, WorkflowLog),
                                     agreed_quantity_kg = proposal.quantity_kg
   ── X rechaza + contrapropone (cantidad ≠ rechazada) ──▶ proposal anterior REJECTED,
                                                            nueva PENDING, awaiting = la otra parte
                                                            (sin transición del motor: sigue OPEN)
```

No hay transición de cancelación ni de vencimiento (FR-009).

## 5. Cambios en modelos existentes

- **`UnloadReceptionGroup`**:
  - `conciliation(): HasOne`;
  - `conciliatedWeightKg(): ?string` (R10);
  - scope `awaitingConciliationFor(User)` (FR-020, pestaña "Por conciliar") = `requires_conciliation` + recepción CLOSED + `doesntHave('conciliation')` + el actor es de la transportadora o de la receptora (o es staff).
- **`DocumentSequence`**: constante `CONCILIATION`.
- **Modelos nuevos de catálogo**: `ConciliationStatus`, y `Conciliation::conciliationStatus(): BelongsTo`.
- **`File::ENTITY_MODELS`**: `CONCILIATION_PROPOSAL => ConciliationProposal::class`.
- **Permisos** (`PermissionSeeder` y `RolePermissionSeeder`): `conciliations.read` y `conciliations.manage` → ADMINISTRADOR, LOGÍSTICA y OPERACIONES.
