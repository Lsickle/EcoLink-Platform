# Data Model: spec 015

Convenciones: PostgreSQL 17, `timestamptz` en UTC (se muestran en America/Bogota), pesos `NUMERIC(18,3)`, porcentajes `NUMERIC(8,2)`. Las tablas y columnas nuevas **no están en `esquema-bd`** (gap declarado en research R1); se reflejan al cerrar.

## 1. `unload_receptions` (nueva): recepción de un punto de descargue

| Columna | Tipo | Notas |
|---|---|---|
| `id`, `uuid` | | |
| `tenant_organization_id` | bigint NOT NULL | transportador (= organización del recorrido) |
| `transport_route_id` | bigint NOT NULL FK | |
| `transport_route_stop_id` | bigint NOT NULL UNIQUE FK | parada UNLOAD |
| `unload_request_id` | bigint NOT NULL FK | UR de esa planta en el recorrido |
| `receiving_branch_id` | bigint NOT NULL FK branches | planta |
| `receiving_organization_id` | bigint NOT NULL FK organizations | dueña de la planta |
| `mode` | varchar(10) NOT NULL | `PLATFORM` \| `EXTERNAL` (R4), fijado al abrir |
| `status` | varchar(20) NOT NULL | `OPEN` → `DECLARED` → (`WEIGHED`, solo en PLATFORM) → `CLOSED` |
| `declared_by`, `declared_at` | | la tripulación confirma lo que descarga |
| `weighed_by`, `weighed_at` | | quién registró los pesos (OPERACIONES o el transportador en EXTERNAL) |
| `closed_at` | timestamptz NULL | |
| `requires_conciliation` | boolean NOT NULL DEFAULT false | true si algún grupo la requiere |
| `manifest_unload_id` | bigint NULL UNIQUE FK | solo en PLATFORM |
| `observations` | text NULL | |
| `version` | int NOT NULL DEFAULT 1 | versión optimista |
| `created_at`, `updated_at` | | |

CHECKs: `mode` y `status` en sus listas; `status <> 'WEIGHED' OR mode = 'PLATFORM'`; `manifest_unload_id IS NULL OR mode = 'PLATFORM'`.

## 2. `unload_reception_groups` (nueva): grupo tratamiento + gestor

| Columna | Tipo | Notas |
|---|---|---|
| `id` | | |
| `unload_reception_id` | bigint NOT NULL FK | |
| `treatment_id` | bigint NOT NULL FK treatments | |
| `gestor_organization_id` | bigint NOT NULL FK organizations | dueña de la sede del tratamiento |
| `waste_count`, `generator_count` | int NOT NULL | |
| `loaded_weight_kg` | numeric(18,3) NOT NULL | a bordo para este punto (incluye remanentes) |
| `missing_weight_count` | int NOT NULL DEFAULT 0 | ítems sin peso → comparación incompleta |
| `declared_unload_kg` | numeric(18,3) NULL | lo que se descarga (por defecto = `loaded_weight_kg`) |
| `partial_reason` | text NULL | obligatorio si `declared_unload_kg < loaded_weight_kg` |
| `remaining_kg` | numeric(18,3) NOT NULL DEFAULT 0 | queda a bordo |
| `received_weight_kg` | numeric(18,3) NULL | peso recibido |
| `discrepancy_kg` | numeric(18,3) NULL | recibido − declarado |
| `discrepancy_percentage` | numeric(8,2) NULL | sobre lo declarado |
| `tolerance_percent` | numeric(5,2) NULL | copiada al evaluar (FR-012) |
| `tolerance_source_organization_id` | bigint NULL FK | de quién se tomó la tolerancia |
| `requires_conciliation` | boolean NOT NULL DEFAULT false | |
| `pending_unload` | boolean NOT NULL DEFAULT false | remanente sin descargar al finalizar el recorrido (aclaración 7) |

UNIQUE `(unload_reception_id, treatment_id, gestor_organization_id)`. CHECKs: `declared_unload_kg` entre 0 y `loaded_weight_kg`; `partial_reason` exigido si es parcial; `remaining_kg = loaded_weight_kg − declared_unload_kg` (cuando hay declarado).

## 3. `unload_reception_group_items` (nueva): trazabilidad a residuos (FR-017)

| Columna | Tipo | Notas |
|---|---|---|
| `id` | | |
| `unload_reception_group_id` | bigint NOT NULL FK | |
| `transport_schedule_item_id` | bigint NOT NULL FK | |
| `loaded_weight_kg` | numeric(18,3) NULL | peso a bordo de este ítem en este punto (NULL = sin peso) |
| `unloaded_weight_kg` | numeric(18,3) NULL | **estimado** proporcional, solo para el remanente (R3); no es "la macro" |

UNIQUE `(unload_reception_group_id, transport_schedule_item_id)`.

## 4. `manifest_unloads` (existente): columnas nuevas (R6)

`transport_route_stop_id` (FK NULL), `content_snapshot` jsonb, `content_hash` char(64), `document_hash` char(64), `pdf_sha256` char(64), `template_version` varchar(20), `signed_at` timestamptz, `retention_until` date. El índice único activo pasa a `(unload_request_id, COALESCE(transport_route_stop_id, 0)) WHERE is_active`. Trigger de inmutabilidad de hashes, snapshot y PDF (patrón 013). Número `MDE-{año}-{000001}` con `document_sequences` (`MANIFEST_UNLOAD`, por organización receptora) para los nuevos; los anteriores conservan su número.

**Snapshot** (`template_version = 'v1'`): planta, receptora, transportador, vehículo, conductor, hora de llegada (marca de la 014), grupos (tratamiento, gestor, residuos, generadores, cargado, declarado, recibido, diferencia, tolerancia, conciliación), `timezone = America/Bogota`. Respeta el enmascarado de la planta y los datos de cadena y delegada (D9/D10).

T029 (aclaración 15): `voided_at` timestamptz, `voided_by` FK users, `void_reason` text, `replaced_by_manifest_unload_id` FK manifest_unloads (migración `2026_11_14_000008`). VOIDED apaga `is_active`. La instantánea lleva además `receiver_is_carrier` (aclaración 13).

T029 (T3): triggers de inmutabilidad en `unload_receptions`, `unload_reception_groups` y `unload_reception_group_items` (migración `2026_11_14_000007`, ver research).

## 5. `manifest_unload_signatures` (nueva, solo inserción)

Igual que `manifest_load_signatures` (013 + 014), con `signer_role IN ('RECEIVER','CARRIER')` y `signer_capacity` (`CONDUCTOR` \| `AUXILIAR` solo en CARRIER). Firman primero RECEIVER y luego CARRIER; ambas en sitio. Trigger `BEFORE UPDATE OR DELETE` → excepción.

## 6. `organization_business_roles` (existente)

`unload_tolerance_percent NUMERIC(5,2) NULL` con CHECK entre 0 y 100. NULL se aplica como 0.

## 7. Archivos

`File::ENTITY_MODELS['UNLOAD_RECEPTION']`, categoría `UNLOAD_RECEIPT` (pdf/jpg/jpeg/png/webp, 10 MB, hasta 5). Los PDF y las firmas del manifiesto de descargue van en el disco `manifests`, con `entity_type = 'MANIFEST_UNLOAD'`.

## 8. Permisos y datos sembrados

- `unload_receptions.weigh` → OPERACIONES y ADMINISTRADOR.
- Workflow `MANIFEST_UNLOAD`: las transiciones GENERATED → PARTIALLY_SIGNED → SIGNED las dispara el servicio de firmas (automáticas, como en la 013).

## 9. Estados

```text
Recepción PLATFORM: OPEN --declarar--> DECLARED --pesos (OPERACIONES) + genera MDE--> WEIGHED --firmas RECEIVER y CARRIER--> CLOSED
Recepción EXTERNAL: OPEN --declarar--> DECLARED --pesos + comprobante (transportador)--> CLOSED
Parada UNLOAD: PENDING --(recepción CLOSED)--> UNLOADED; la salida (spec 014) exige CLOSED
MDE (aclaración 15): GENERATED | PARTIALLY_SIGNED --reweigh--> VOIDED (+ MDE nuevo en GENERATED)
UR de planta externa (aclaración 11): EXTERNAL --(recepción externa CLOSED)--> EXTERNAL_CLOSED
UR de planta de EcoLink (T038a, aclaración 17): SUBMITTED | INTERMEDIARY_APPROVED | APPROVED --(última recepción PLATFORM CLOSED)--> RECEIVED
UR de un descargue que solo recibe remanente (T038a, aclaración 18): se crea al abrir la recepción (SUBMITTED o EXTERNAL), con líneas del remanente en kg
```
