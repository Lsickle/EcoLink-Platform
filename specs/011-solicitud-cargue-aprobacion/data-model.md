# Data Model: Spec 011

## waste_service_requests (columnas nuevas)

Migración aditiva `2026_11_08_100001_add_decision_and_exclusive_to_waste_service_requests_table`. Gap de `esquema-bd` declarado: la tabla en la skill no tiene ninguna de estas columnas (y aún usa `workflow_status` en vez de `service_status_id`); mandan las migraciones y se actualiza la skill al cerrar.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `is_exclusive_service` | boolean, default false | no | Servicio exclusivo (FR-029). Editable solo en Borrador. |
| `intermediary_decided_by` | FK users, nullOnDelete | sí | Usuario del Subgestor que aprobó el primer paso (cadena). |
| `intermediary_decided_at` | timestamptz | sí | Fecha de esa aprobación. Su presencia abre la visibilidad al Gestor (R3). |
| `decided_by` | FK users, nullOnDelete | sí | Quien tomó la decisión final (aprobación del último paso o rechazo en cualquier paso). |
| `decided_at` | timestamptz | sí | Fecha de la decisión final. |
| `rejection_reason` | text | sí | Motivo del rechazo (FR-002). |

**Reabrir** (`REJECTED → DRAFT`) limpia `intermediary_decided_*`, `decided_*` y `rejection_reason` (FR-009); el historial queda en `workflow_logs`.

**Paso en que se rechazó** (para mostrar, FR-024): si hay cadena y `intermediary_decided_at` es NULL → lo rechazó el Subgestor; si no → el Gestor. No se guarda aparte.

## service_statuses (seeder)

- Nuevo código `INTERMEDIARY_APPROVED`, nombre "Aprobada por el Subgestor", global (`organization_id` NULL), no final.

## Workflow `waste_service_requests` (seeder)

```text
DRAFT ──(GENERATOR)──> SUBMITTED ──(auto)──> UNDER_REVIEW
UNDER_REVIEW ──(GESTOR | SUBGESTOR)──> APPROVED | REJECTED      # sin cadena: Gestor; con cadena: el Subgestor solo rechaza aquí
UNDER_REVIEW ──(SUBGESTOR)──> INTERMEDIARY_APPROVED              # nuevo
INTERMEDIARY_APPROVED ──(GESTOR)──> APPROVED | REJECTED          # nuevo
REJECTED ──(GENERATOR)──> DRAFT
{DRAFT, SUBMITTED, UNDER_REVIEW, INTERMEDIARY_APPROVED, APPROVED} ──(GENERATOR)──> CANCELLED
```

Qué transición aplica la decide `ServiceRequestDecisionService` según `pendingDeciderOrganizationId()`; el workflow sigue validando el rol de negocio (staff omite, como hoy).

## Modelo `WasteServiceRequest` (métodos nuevos)

- `requiresIntermediaryApproval(): bool` — `counterparty_organization_id` y `gestor_organization_id` no nulos y distintos.
- `pendingDeciderOrganizationId(): ?int` — ver research R2.
- `isVisibleTo(User): bool` y scope `visibleTo(User)` — research R3.
- Accesores agregados solo en `index`/`show` (`append`): `pending_decider_organization_id`, `requires_intermediary_approval`, `rejected_step` (`INTERMEDIARY` | `FINAL` | null).

## waste_service_request_items

Sin columnas nuevas. Estado:
- al crear y al reabrir: `PENDING`;
- con la aprobación final: todos `ACCEPTED`;
- con el rechazo: siguen `PENDING` (el motivo está en la cabecera).

## Datos existentes (migración de datos, FR-028)

Solicitudes en `SUBMITTED` o `UNDER_REVIEW` → `UNDER_REVIEW` y sus ítems → `PENDING`. Sin `down()` destructivo (no se pueden recuperar las decisiones por ítem; se documenta).
