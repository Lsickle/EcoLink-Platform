# Data Model: Certificados (spec 021)

Cantidades en kg, NUMERIC(18,3). Fechas de negocio en America/Bogota. Migraciones `2026_11_25_00000{1..8}`.

## 0. `certificate_statuses` (catálogo del motor, D-WF-06)

Misma forma que `weight_distribution_statuses` (tenant plataforma, UNIQUE (`tenant_organization_id`, `code`)).

| code | name | inicial | final |
|---|---|---|---|
| DRAFT | Borrador | sí | no |
| ISSUED | Emitido | no | no |
| REVOKED | Revocado | no | sí |

`CertificateWorkflowSeeder`: workflow de sistema `CERTIFICATE`, v1 PUBLISHED, transiciones DRAFT→ISSUED (ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL) e ISSUED→REVOKED (ADMINISTRADOR); binding `certificates.certificate_status_id`. `CERTIFICATE` en `CLONE_UNSUPPORTED_ENTITY_TYPES`.

## 1. `certificates`

| Columna | Tipo | Notas |
|---|---|---|
| id, uuid | bigint, uuid UNIQUE | |
| tenant_organization_id | FK organizations | = gestor emisor |
| gestor_organization_id | FK organizations | igual al tenant; explícito para consultas |
| service_request_id | FK waste_service_requests | R1 |
| generator_organization_id | FK organizations | `waste_service_requests.organization_id` |
| generator_branch_id | FK branches | `waste_service_requests.branch_id` |
| subgestor_organization_id | FK organizations NULL | R4 |
| certificate_status_id | FK certificate_statuses | motor |
| is_current | boolean NOT NULL DEFAULT true | false al revocar |
| version_number | integer NOT NULL DEFAULT 1 | |
| replaces_certificate_id | FK certificates NULL | versión anterior revocada |
| certificate_code | varchar(20) NULL UNIQUE | `CER-AAAA-NNNNNN`, al emitir |
| issued_at, expires_at, retain_until | timestamptz NULL | expires/retain = issued + 5 años |
| signed_by_user_id | FK users NULL | responsable técnico |
| signer_name, signer_document_type, signer_document_number | varchar NULL | |
| signature_file_id | FK files NULL | |
| signature_sha256, signed_content_hash, pdf_sha256 | char(64) NULL | |
| pdf_file_id | FK files NULL | PDF inmutable |
| signed_ip, signed_user_agent | varchar NULL | como en la 015 |
| verification_token_hash | char(64) NULL UNIQUE | R9 |
| verification_token_encrypted | text NULL | R9 |
| delivery_status | varchar(24) NULL CHECK IN (AVAILABLE, PENDING_ENABLEMENT, RETAINED, CORRECTION_REQUESTED) | NULL en borrador |
| made_available_at, made_available_by | timestamptz/FK users NULL | habilitación (o emisión sin Subgestor) |
| revoked_at, revoked_by_user_id, revocation_reason | NULL | motivo 1–2000 |
| version | integer NOT NULL DEFAULT 1 | concurrencia optimista |
| timestamps | | |

- **UNIQUE parcial** `certificates_current_unique` (`service_request_id`, `gestor_organization_id`) `WHERE is_current`.
- **CHECK**: emitido ⇔ `certificate_code`, `issued_at`, `pdf_file_id`, `verification_token_hash` no nulos (sobre `issued_at`); `revoked_*` todos o ninguno; `delivery_status` nulo ⇔ `issued_at` nulo.
- **Triggers**:
  - `certificates_immutable`: una vez `issued_at` no nulo, solo se permiten cambios de `delivery_status`, `made_available_*`, `is_current`, `revoked_*`, `certificate_status_id` (a REVOKED), `version`, `updated_at`;
  - `certificates_no_delete_issued`: DELETE solo si `issued_at IS NULL` (borrador descartable).
- **Índices**: (gestor_organization_id, certificate_status_id), (subgestor_organization_id, delivery_status), (generator_organization_id, delivery_status), (service_request_id).

## 2. `certificate_items` (residuos certificados)

| Columna | Tipo | Notas |
|---|---|---|
| id | | |
| certificate_id | FK CASCADE | (solo borradores se borran) |
| waste_id | FK wastes | UNIQUE (certificate_id, waste_id) |
| quantity_kg | numeric(18,3) CHECK > 0 | suma de las líneas (Clarification 25) |
| treatment_id | FK treatments | del ítem de solicitud |
| treatment_name_snapshot | varchar(255) | |
| disposal_method | varchar(500) | precargado del tratamiento (nombre + tipo), editable en borrador |
| first_received_on | date NULL | R5 (NULL en EXTERNAL, no aplica) |
| treated_from, treated_until | date NULL | obligatorias para emitir; `treated_from ≤ treated_until`, `treated_from ≥ first_received_on` (servicio) |
| timestamps | | |

Trigger: sin UPDATE ni DELETE cuando el certificado tiene `issued_at`.

## 3. `certificate_item_sources`

| Columna | Tipo | Notas |
|---|---|---|
| certificate_item_id | FK CASCADE | |
| weight_distribution_line_id | FK weight_distribution_lines | |
| waste_service_request_item_id | FK | trazabilidad al servicio |
| quantity_kg | numeric(18,3) | copia de la línea |

PK (certificate_item_id, weight_distribution_line_id). Base de ECO-441 (R13).

## 4. `certificate_delivery_events`

`id, certificate_id FK, event_type CHECK IN (ENABLED, RETAINED, CORRECTION_REQUESTED, CORRECTION_ANSWERED), note text NULL (obligatoria salvo ENABLED, 1–2000), user_id FK, organization_id FK, created_at`. Solo inserción (trigger).

## 5. `certificate_downloads` y `certificate_verifications`

- `certificate_downloads`: `id, certificate_id, user_id, organization_id, created_at`. Solo inserción.
- `certificate_verifications`: `id, certificate_id NULL, result CHECK IN (VALID, REVOKED, REPLACED, EXPIRED, NOT_FOUND), created_at`. Sin IP ni user agent. Solo inserción.

## 6. `third_party_certificates`

| Columna | Tipo | Notas |
|---|---|---|
| id, uuid | | |
| tenant_organization_id | FK | transportadora que sube |
| service_request_id | FK | |
| external_gestor_organization_id | FK organizations | gestor de referencia de la recepción EXTERNAL |
| generator_organization_id, generator_branch_id | FK | visibilidad |
| file_id | FK files | PDF ≤ 10 MB |
| external_certificate_number | varchar(100) | |
| external_issued_on | date | ≤ hoy |
| external_gestor_name | varchar(255) | |
| is_current | boolean | UNIQUE parcial (service_request_id, external_gestor_organization_id) WHERE is_current |
| replaces_id | FK self NULL | |
| replacement_reason | text NULL | obligatorio si replaces_id |
| uploaded_by, timestamps | | |

Sin DELETE; solo `is_current` cambia al reemplazar.

## 7. Cambios en tablas existentes

- `document_sequences`: CHECK de `sequence_code` amplía a `'CERTIFICATE'` (serie global con la organización plataforma).
- `weight_distributions`: trigger adicional `weight_distributions_not_certified` (R13).
- Permisos `certificates.read/manage/revoke`; `CERTIFICATE` en `CLONE_UNSUPPORTED_ENTITY_TYPES`.

## Estados

```
(Readiness) ──► DRAFT ──guardar──► DRAFT
DRAFT ──firmar (ADMIN/OPS/TECNICO)──► ISSUED
   sin Subgestor: delivery AVAILABLE
   con Subgestor: delivery PENDING_ENABLEMENT ──habilitar──► AVAILABLE
                                             ──retener──► RETAINED ──habilitar──► AVAILABLE
                                             ──pedir corrección──► CORRECTION_REQUESTED
                                                  ──gestor responde──► PENDING_ENABLEMENT
ISSUED ──revocar (ADMIN emisor / ADMIN EcoLink; no vencido)──► REVOKED (is_current=false)
   └─► nuevo DRAFT (replaces_certificate_id, version_number+1)
DRAFT ──anulación de la distribución──► (borrado) ──► se regenera con la nueva distribución
```
