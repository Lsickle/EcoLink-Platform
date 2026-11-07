# Data Model: Spec 009

Base: `esquema-bd` (D-PRG-02, D-PRG-05, D-RCP-02) y las migraciones reales (`2026_07_21_000003/4`). `esquema-bd` está desactualizado en `branches`; para esa tabla mandan las migraciones.

## `unload_requests` — columnas nuevas (migración aditiva)

| Columna | Tipo | Null | Nota |
|---|---|---|---|
| `target_organization_id` | BIGINT FK `organizations.id` | sí | Destinatario escogido (Gestor o Subgestor). NULL en las solicitudes que nacen de una programación (D-PRG-13). Índice. |
| `intermediary_decided_by` | BIGINT FK `users.id` | sí | Quién aprobó el primer paso (Subgestor) en la US3. |
| `intermediary_decided_at` | TIMESTAMP | sí | Cuándo se aprobó el primer paso. |

Sin cambios en las columnas existentes. `service_modality` = `SELF_TRANSPORT` en toda creación manual (R5).

**Derivados (no se guardan)**
- `receivingOrganizationId()`: ya existe (`receivingBranch->organization_id`).
- `requiresIntermediaryApproval()`: `target_organization_id !== null && target_organization_id !== receivingOrganizationId()` (R2).
- `pendingDeciderOrganizationId()`:
  - `SUBMITTED` + dos pasos → `target_organization_id`;
  - `SUBMITTED` sin dos pasos → la organización receptora;
  - `INTERMEDIARY_APPROVED` → la organización receptora;
  - otro estado → NULL.

## `unload_request_items` — sin cambios de esquema

Validaciones nuevas en la creación manual:
- `requested_quantity > 0`;
- `unit_of_measure` es un código existente de `measurement_units`;
- el residuo es de la organización del actor y es elegible (R6).

## `unload_request_statuses` — estado nuevo (seeder)

| code | name | is_initial | is_final |
|---|---|---|---|
| `INTERMEDIARY_APPROVED` | Pendiente del Gestor | no | no |

## Workflow `UNLOAD_REQUEST` (seeder idempotente)

| De | A | Quién (rol de sistema) | Regla de organización (Policy) |
|---|---|---|---|
| DRAFT | SUBMITTED | LOGÍSTICA (+ ADMINISTRADOR, R4) | transportador |
| SUBMITTED | APPROVED | OPERACIONES (+ ADMINISTRADOR, R4) | receptora, solo si no hay dos pasos |
| SUBMITTED | REJECTED | OPERACIONES (+ ADMINISTRADOR, R4) | `pendingDeciderOrganizationId()` |
| SUBMITTED | INTERMEDIARY_APPROVED | OPERACIONES (+ ADMINISTRADOR) | destinatario, solo en dos pasos — **nueva** |
| INTERMEDIARY_APPROVED | APPROVED | OPERACIONES (+ ADMINISTRADOR) | receptora — **nueva** |
| INTERMEDIARY_APPROVED | REJECTED | OPERACIONES (+ ADMINISTRADOR) | receptora — **nueva** |

```mermaid
stateDiagram-v2
  [*] --> DRAFT
  DRAFT --> SUBMITTED: enviar (vehículo + conductor + revalidación)
  SUBMITTED --> APPROVED: receptora (un paso)
  SUBMITTED --> INTERMEDIARY_APPROVED: Subgestor (dos pasos)
  SUBMITTED --> REJECTED: quien decide el paso actual
  INTERMEDIARY_APPROVED --> APPROVED: Gestor receptor
  INTERMEDIARY_APPROVED --> REJECTED: Gestor receptor
  APPROVED --> [*]
  REJECTED --> [*]
```

`UnloadRequestWorkflowService::transition()`:
- A `INTERMEDIARY_APPROVED` → `intermediary_decided_by/at`.
- A `APPROVED`/`REJECTED` → `decided_by/at`, como hoy.

## Reglas de validación (servidor)

| Momento | Regla | FR |
|---|---|---|
| guardar / editar | `target_organization_id` en `counterpartiesFor(actor)` | FR-003 |
| guardar / editar | sede receptora activa, de un grupo devuelto por `receiving-branches` para ese destinatario | FR-004–006, FR-011 |
| guardar / editar | sede de origen activa y propia | FR-008 |
| guardar / editar | cada residuo propio, `APR`, evaluación técnicamente completa atribuible al destinatario, no excluido de la sede de origen; en dos pasos además evaluado por el Gestor receptor en cadena con ese Subgestor | FR-009, FR-010 |
| guardar / editar | cantidad > 0; unidad válida; fecha estimada ≥ ahora | FR-012, FR-013 |
| guardar / editar | vehículo / conductor válidos si vienen | FR-014 |
| guardar / editar / enviar | cartera Generador↔destinatario no bloquea | FR-016a |
| enviar | todo lo anterior otra vez; vehículo y conductor obligatorios | FR-017 |
| aprobar (cualquier paso) | vínculo Generador↔destinatario activo; en dos pasos, también Subgestor↔Gestor | FR-023 |

## Visibilidad

`isAccessibleBy()` e `index`: transportador, **o** destinatario (`target_organization_id`, nuevo), **o** organización receptora.
