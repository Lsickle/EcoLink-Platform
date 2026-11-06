# Data Model: Aprobación técnica del Subgestor y estados técnico y comercial independientes

## Migración: columnas nuevas en `waste_treatment_approvals` (research R1)

| Columna | Tipo | Notas |
|---|---|---|
| `intermediary_technical_status_id` | BIGINT NULL, FK `respel_statuses.id` ON DELETE RESTRICT | Códigos `TECH_*`. NULL si no hay intermediario. |
| `intermediary_technical_approved_at` | TIMESTAMPTZ NULL | |
| `intermediary_technical_approved_by` | BIGINT NULL, FK `users.id` ON DELETE SET NULL | |
| `intermediary_technical_notes` | TEXT NULL | Motivo obligatorio al rechazar. |
| `intermediary_commercial_status_id` | BIGINT NULL, FK `respel_statuses.id` ON DELETE RESTRICT | Códigos `COM_*`. Nace en `COM_DRAFT` si hay intermediario. |
| `intermediary_commercial_approved_at` | TIMESTAMPTZ NULL | |
| `intermediary_commercial_approved_by` | BIGINT NULL, FK `users.id` ON DELETE SET NULL | |
| `intermediary_unit_price` | NUMERIC(14,2) NULL | Opcional. |
| `intermediary_currency` | VARCHAR(10) NULL | |
| `intermediary_billing_unit` | VARCHAR(20) NULL | |
| `intermediary_commercial_notes` | TEXT NULL | |

**CHECK**:
- `(intermediary_technical_status_id IS NULL) = (forwarded_by_organization_id IS NULL AND delegated_by_organization_id IS NULL)`;
- la misma condición para `intermediary_commercial_status_id`.

Los tipos de precio, moneda y unidad deben coincidir con las columnas equivalentes del Gestor (`unit_price`, `currency`, `billing_unit`), así que se confirman contra `esquema-bd` al escribir la migración.

**Backfill**: el de research R5, en la misma migración o en un comando de datos.

## Quién es dueño de qué

| Bloque | Dueño | Permiso |
|---|---|---|
| `technical_*` y términos técnicos | `organization_id` (Gestor) | evaluar |
| `commercial_*` y términos comerciales del Gestor | `organization_id` (Gestor) | aprobar |
| `intermediary_technical_*` | intermediario (`forwarded_by`). En las delegadas se fija al registrarlas | evaluar |
| `intermediary_commercial_*` e `intermediary_unit_price/currency/billing_unit/commercial_notes` | intermediario (`delegated_by ?? forwarded_by`) | aprobar |

## Estado del residuo (solo lo técnico, research R2)

| Gestor técnico | Subgestor técnico | Residuo |
|---|---|---|
| PENDING | NULL o PENDING | REV |
| APPROVED | NULL | **APR** |
| APPROVED | PENDING | CLS |
| APPROVED | APPROVED | **APR** |
| REJECTED, o Subgestor REJECTED | | DEC si no hay otro trabajo activo |

Los estados comerciales, del Gestor y del Subgestor, no afectan esta tabla.

**Técnicamente completa** (viable para solicitudes): `is_active`, Gestor técnico APPROVED y Subgestor técnico NULL o APPROVED.
