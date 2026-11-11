# Data Model: Spec 013

Incluye las decisiones del usuario sobre P1–P12 del 2026-11-10 (`plan.md`): consecutivo `document_sequences` (P5) y `capture_mode` de la firma remota (P9).

Todas las migraciones son aditivas: columnas NULL-able o con default y tablas nuevas. Una sola columna cambia de NOT NULL a NULL. Mandan las migraciones reales sobre `esquema-bd`; los gaps están al final. Fechas de migración `2026_11_12_*`, después de las de la 012b (`2026_11_11_*`).

## manifest_loads

Migración `2026_11_12_000001_add_signature_pdf_and_retention_columns_to_manifest_loads_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `generator_signer_person_id` | **pasa a NULL-able** (FK `people`, restrict, sin cambios) | sí | Contacto registrado que firmó como encargado (caché de la firma). NULL hasta la firma o si quien firmó no está registrado (FR-006). |
| `transport_route_stop_id` | FK `transport_route_stops`, restrict | sí | La parada que lo generó (flujo con recorrido). NULL en el flujo viejo. |
| `version` | integer, default 1 | no | Concurrencia optimista de la firma y del reenvío (409). |
| `content_snapshot` | jsonb | sí | Instantánea de lo que se imprime (research R1.3). Se fija al pasar a `GENERATED`. |
| `content_hash` | char(64) | sí | SHA-256 del JSON canónico de la instantánea. |
| `document_hash` | char(64) | sí | SHA-256 de la instantánea más las firmas: la **huella impresa** en el PDF. Se fija al quedar `SIGNED`. |
| `template_version` | varchar(20) | sí | Versión de la plantilla del PDF (`v1`) (FR-010). |
| `collected_at` | timestamptz | sí | Fecha y hora de la recolección que se imprime (`executed_at` de la parada o `load_date` en el flujo viejo). |
| `signed_at` | timestamptz | sí | Hora del servidor de la segunda firma. |
| `retention_until` | date | sí | `signed_at` (America/Bogota) + 5 años; en un anulado sin firma completa, `voided_at` + 5 años (P6). |
| `voided_at` | timestamptz | sí | Anulación (RN-195). |
| `voided_by` | FK `users`, nullOnDelete | sí | Quién anuló: quien corrigió o canceló. |
| `void_reason` | text | sí | Obligatorio al anular. |
| `replaced_by_manifest_load_id` | FK `manifest_loads`, restrict | sí | El manifiesto que lo reemplazó (FR-013). |
| `pdf_sha256` | char(64) | sí | Cuarta ronda (M2, migración `2026_11_12_000006`): SHA-256 de los bytes del PDF guardado, fijado al firmar. La descarga y el correo verifican los bytes contra este valor (además de `files.file_hash_sha256`). CHECK `document_hash IS NULL OR pdf_sha256 IS NOT NULL`. |

- **CHECKs**:
  - `manifest_loads_document_requires_pdf_check`: `document_hash IS NULL OR pdf_file_id IS NOT NULL`. Como el estado es una FK y no se puede comparar en un CHECK, "`SIGNED` ⇒ PDF" se garantiza en `ManifestLoadSignatureService` (una sola transacción) y se prueba (T036).
  - `manifest_loads_void_check`: `voided_at IS NULL OR (void_reason IS NOT NULL AND is_active = false)`.
  - `manifest_loads_replaced_check`: `replaced_by_manifest_load_id IS NULL OR replaced_by_manifest_load_id <> id`.
- **Índices**:
  - `(retention_until) WHERE pdf_file_id IS NOT NULL OR voided_at IS NOT NULL` (FR-022);
  - `(transport_route_stop_id)`;
  - `manifest_loads_active_unique` **sin cambios**.
- **Trigger** `manifest_loads_immutable_documents` (BEFORE UPDATE, plpgsql): si `OLD.pdf_file_id`, `OLD.document_hash`, `OLD.content_hash` o `OLD.content_snapshot` no son NULL y el valor nuevo es distinto, lanza `RAISE EXCEPTION 'manifest_loads: documento inmutable (RN-MAN-019)'`. También impide `DELETE` y `deleted_at` en un manifiesto con firmas (RN-MAN-019/022). Cuarta ronda (migración `2026_11_12_000006`, reemplaza la función): también protege `pdf_sha256` una vez fijado y, con `signed_at` fijado, `signed_at` y `retention_until`.
- Las columnas offline (`sync_status`, `device_captured_at` y `offline_integrity_hash`) no cambian: fuera de alcance.

## manifest_load_items

Sin columnas nuevas. En el flujo con recorrido:
- `declared_quantity` = `transport_schedule_items.actual_quantity` (cantidad real, FR-001);
- `unit_of_measure` = el código de `measurement_units`;
- `actual_weight_kg` y `actual_volume_m3` = los reales convertidos (012, R4).

Solo hay filas de ítems con cantidad real mayor que 0 (edge case). En el flujo viejo siguen las cantidades programadas (P12). Una corrección no toca estas filas: crea un manifiesto nuevo con las suyas.

## manifest_load_signatures (nueva)

Migración `2026_11_12_000002_create_manifest_load_signatures_table`.

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `id`, `uuid` | bigint PK, uuid `gen_random_uuid()` UNIQUE | no | |
| `tenant_organization_id` | FK `organizations`, restrict | no | = `carrier_organization_id` del manifiesto. |
| `manifest_load_id` | FK `manifest_loads`, restrict | no | |
| `signer_role` | varchar(30) | no | `GENERATOR_REPRESENTATIVE` \| `DRIVER`. |
| `person_id` | FK `people`, restrict | sí | Contacto registrado o persona del conductor. |
| `is_registered_contact` | boolean | no | `false` = "no registrado como contacto" (FR-006). |
| `signer_name` | varchar(200) | no | Copia en el momento de firmar. |
| `signer_document_type` | varchar(20) | no | |
| `signer_document_number` | varchar(50) | no | |
| `signature_file_id` | FK `files`, restrict | no | PNG recodificado (`MANIFEST_LOAD` / `SIGNATURE`). |
| `signature_sha256` | char(64) | no | Hash de los bytes del PNG guardado. |
| `signed_content_hash` | char(64) | no | `content_hash` del manifiesto que vio el firmante. |
| `signed_at` | timestamptz, default `now()` | no | Hora del servidor (RN-MAN-016). |
| `recorded_by` | FK `users`, restrict | no | Usuario que registró la firma (FR-006). |
| `recorded_by_organization_id` | FK `organizations`, restrict | no | Organización de ese usuario en ese momento. |
| `capture_mode` | varchar(10) | no | `ON_SITE` (la registra el transportador o el personal de EcoLink) \| `REMOTE` (la registra un usuario del Generador desde su cuenta, P9). Lo fija el servidor según la organización del actor. |
| `ip_address` | varchar(45) | sí | P10. Solo la ve el personal de EcoLink. |
| `user_agent` | varchar(500) | sí | P10, truncado. |
| `created_at` | timestamptz | no | Sin `updated_at` ni `deleted_at`: solo inserción (RN-MAN-017). |

- `UNIQUE (manifest_load_id, signer_role)`.
- **CHECKs**:
  - `signer_role IN ('GENERATOR_REPRESENTATIVE','DRIVER')`;
  - `signer_role <> 'DRIVER' OR (person_id IS NOT NULL AND is_registered_contact)`;
  - `is_registered_contact = (person_id IS NOT NULL)`;
  - `capture_mode IN ('ON_SITE','REMOTE')`;
  - `capture_mode <> 'REMOTE' OR signer_role = 'GENERATOR_REPRESENTATIVE'` (el conductor firma solo en sitio, P9).
- **Trigger** `manifest_load_signatures_append_only`: BEFORE UPDATE OR DELETE → `RAISE EXCEPTION`.
- En una firma remota, `person_id` puede ser la persona del propio usuario (`users.person_id`) aunque no sea un contacto del Generador; el servicio lo valida (research R3.6). `is_registered_contact` sigue significando "tiene `person_id`".

## document_sequences (nueva, P5)

Migración `2026_11_12_000005_create_document_sequences_table`. Contador consecutivo por organización, tipo de documento y año (research R8).

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `organization_id` | FK `organizations`, restrict | no | La organización dueña del contador: para manifiestos, la transportadora (`tenant_organization_id`). |
| `sequence_code` | varchar(30) | no | Tipo de documento. Hoy solo `MANIFEST_LOAD`. |
| `year` | smallint | no | Año de la generación en la zona de la organización (`organizations.timezone`). |
| `last_value` | integer, default 0 | no | Último número entregado. |
| `created_at`, `updated_at` | timestamptz | no | |

- **PK** `(organization_id, sequence_code, year)`: es el destino del `ON CONFLICT`.
- **CHECKs**: `last_value >= 0`; `year BETWEEN 2000 AND 9999`; `sequence_code IN ('MANIFEST_LOAD')` (se amplía si otro documento la usa).
- **Uso**: solo `DocumentSequence::next()`, con `INSERT … ON CONFLICT DO UPDATE SET last_value = last_value + 1 RETURNING last_value` dentro de la transacción que crea el manifiesto. Sin modelo Eloquent con `$fillable`; nadie la edita a mano.
- **Sin *backfill***: los manifiestos existentes conservan su número aleatorio y no cuentan para el contador.
- `manifest_loads.manifest_number` no cambia de tipo (varchar(50)) y `UNIQUE (tenant_organization_id, manifest_number)` (D-MAN-03) sigue igual.

## manifest_load_deliveries y manifest_load_delivery_recipients (nuevas)

Migración `2026_11_12_000003_create_manifest_load_deliveries_tables`, con el mismo patrón que la spec 010.

`manifest_load_deliveries`:

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `id`, `uuid` | | no | |
| `tenant_organization_id` | FK `organizations`, restrict | no | = transportador. |
| `manifest_load_id` | FK `manifest_loads`, restrict | no | |
| `kind` | varchar(20) | no | `INITIAL` \| `RESEND`. |
| `requested_by` | FK `users`, nullOnDelete | sí | NULL en `INITIAL` automático; quien reenvió en `RESEND`. |
| `requested_at` | timestamptz, default `now()` | no | |
| `created_at`, `updated_at` | | no | |

Índice: `(manifest_load_id, requested_at)`.

`manifest_load_delivery_recipients`:

| Columna | Tipo | Nulo | Uso |
|---|---|---|---|
| `id` | | no | |
| `delivery_id` | FK `manifest_load_deliveries`, restrict (cuarta ronda; antes cascade) | no | |
| `email` | varchar(255) | sí | NULL si `NO_EMAIL`. |
| `display_name` | varchar(200) | no | Para mostrar en el detalle ("Encargado: Ana Ruiz"). |
| `user_id` | FK `users`, nullOnDelete | sí | |
| `person_id` | FK `people`, nullOnDelete | sí | |
| `source` | varchar(30) | no | `SIGNER` \| `GENERATOR_LOGISTICA` \| `GENERATOR_ADMIN` \| `MANUAL`. |
| `status` | varchar(20), default `QUEUED` | no | `QUEUED` \| `SENT` \| `FAILED` \| `NO_EMAIL`. |
| `sent_at` / `failed_at` | timestamptz | sí | |
| `error` | varchar(50) | sí | Solo un código genérico: `QUEUE_UNAVAILABLE`, `MAIL_TRANSPORT`, `INTEGRITY_MISMATCH` o `UNKNOWN`. Nunca el mensaje de la excepción (criterio T033a de la 010). |
| `created_at`, `updated_at` | | no | |

- Índice único parcial `(delivery_id, lower(email)) WHERE email IS NOT NULL`.
- Cuarta ronda (B3, migración `2026_11_12_000007`): `delivery_id` pasa de CASCADE a **RESTRICT** y un trigger (`manifest_load_deliveries_no_delete`) rechaza DELETE en `manifest_load_deliveries` y `manifest_load_delivery_recipients`: el registro de envíos no se borra (RN-180, RN-MAN-021).
- CHECK `status <> 'NO_EMAIL' OR email IS NULL`.

## files

Sin cambios de esquema. Uso nuevo:
- `entity_type = 'MANIFEST_LOAD'`, que se agrega a `File::ENTITY_MODELS`;
- `file_category`: `MANIFEST_PDF` | `SIGNATURE`;
- `storage_provider` = el disco `manifests`;
- `file_hash_sha256` = hash de los bytes guardados;
- `metadata` = `{template_version, document_hash, content_hash}` en el PDF y `{signer_role}` en la firma.

`FileController`: `ENTITY_FILE_CATEGORIES['MANIFEST_LOAD'] = []` (nada se sube por el endpoint genérico), `destroy()` responde 422 y `download()` solo sirve `MANIFEST_PDF`. **`expires_at` no se usa** (research R6).

## manifest_statuses (seeder)

`ManifestStatusSeeder` agrega `VOIDED` ("Anulado", `sort_order 9`, `is_final = true`) (P2). Los demás estados no cambian.

## workflow MANIFEST_LOAD (seeder)

`ManifestLoadWorkflowSeeder` agrega estas transiciones **automáticas** y sin rol (solo las dispara `ManifestLoadIssuer` con `authorizeActor: false`):
- `GENERATED → VOIDED`;
- `PARTIALLY_SIGNED → VOIDED`;
- `SIGNED → VOIDED`;
- `IN_TRANSIT → VOIDED`.

Las demás no cambian. `ManifestLoadWorkflowService::transition()` apaga `is_active` en `CANCELLED` **y** en `VOIDED`.

## Permisos

No hay códigos nuevos. Se usan los que ya existen:
- `manifest_loads.read`: ver;
- `manifest_loads.sign`: registrar firmas. En el transportador, los dos roles en sitio; en el Generador, solo la firma remota del encargado (P9);
- `manifest_loads.update`: reenviar;
- `manifest_loads.create`: creación manual del flujo viejo.

La corrección de cantidades usa la misma regla que `collect` (`CollectionRoutePolicy::manage`, `transport_schedules.update`). El listado de vencidos exige `isPlatformStaff()` y `manifest_loads.read`.

## Configuración

- `config/dompdf.php`, endurecido (research R1.4).
- `config/filesystems.php`: el disco `manifests` (`MANIFEST_DISK`, por defecto `local`). Cuarta ronda (H1): en producción la app no arranca si el driver no es `s3` (`AppServiceProvider::assertManifestDiskIsSafe()`). El versionado y Object Lock del bucket quedan como tarea de despliegue.
- `.env.example`: `MANIFEST_DISK=local`, Mailpit documentado.
- `AppServiceProvider`: los *rate limiters* `manifest-signatures` (20 por minuto) y `manifest-resend` (6 por minuto).

## Gaps frente a `esquema-bd` (se actualiza al cerrar)

1. `manifest_loads`: las 13 columnas nuevas de arriba; `generator_signer_person_id` NULL-able; el trigger de inmutabilidad.
2. Tablas nuevas `manifest_load_signatures` (con `capture_mode`), `manifest_load_deliveries`, `manifest_load_delivery_recipients` y `document_sequences`.
3. `manifest_loads.manifest_number`: el formato nuevo es `MAN-{año}-{NNNNNN}` (P5). D-MAN-03 no cambia, pero se anota que el número ya no lleva la organización y no es único globalmente.
4. `manifest_statuses`: valor `VOIDED` (amplía D-MAN-01 de 8 a 9 valores; P2).
5. `notification_deliveries` (punto 82 del skill) sigue **sin construir**. Esta spec no la crea, para no abrir el módulo de Notificaciones (CU-055/057); se anota que los envíos del manifiesto viven en sus propias tablas, como la spec 010.
6. `files`: nuevos `entity_type` `MANIFEST_LOAD` y categorías `MANIFEST_PDF`/`SIGNATURE`.
