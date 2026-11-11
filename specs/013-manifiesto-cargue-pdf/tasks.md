# Tasks: Manifiesto de cargue en PDF firmado por el Generador (spec 013)

**Input**: `specs/013-manifiesto-cargue-pdf/`: spec.md, plan.md (con "Para el usuario" P1–P12 y "Decisiones del usuario sobre P1–P12 (2026-11-10)"), research.md (R1–R10), data-model.md, contracts/api.md y quickstart.md.

**Tests**: son obligatorios (constitución IV, TDD), y cada tarea de implementación va precedida de su test que falla.
- **Backend**: Pest, con `docker compose exec -T laravel.test php artisan test --compact --filter=...`. En TDD se corren solo los tests filtrados; la suite completa, al cerrar.
- **Web**: Vitest, con `yarn vitest run <ruta>` en `frontend/apps/next`. `signature_pad` siempre con `vi.mock('signature_pad')`, porque jsdom no tiene canvas real.
- Ningún test envía correo real (`Notification::fake()` / `Mail::fake()`) ni escribe en el disco real (`Storage::fake('manifests')`).

**Rutas**: backend en `backend/`; web en `frontend/apps/next/` y `frontend/packages/app/`. Los servicios nuevos van en `backend/app/Services/`, y la plantilla del PDF en `backend/resources/views/pdf/` con sus recursos en `backend/resources/pdf/`.

**Trazabilidad**: los nombres de test y los comentarios llevan FR-0XX, SC-00X, US-n, R1–R10, P1–P12, RN-180, RN-193, RN-195, RN-MAN-0XX y D9/D10.

**Decisiones del usuario (2026-11-10)**: el usuario respondió P1–P12 (`plan.md`, "Decisiones del usuario sobre P1–P12"). Se aceptan las propuestas por defecto salvo **P5** (número consecutivo `MAN-{año}-{000123}` por transportador y año, con `document_sequences`) y **P9** (se mantiene la firma remota del Generador como encargado). Las tareas ya reflejan esas respuestas.

**MVP** 🎯: Phase 1 + Phase 2 + US1 + US2 + US3, más las tareas web de US1–US3 (Phase 9) y la revisión de seguridad del MVP (T091–T092). Ver "Implementation Strategy".

## Phase 1: Setup

- [x] T001 Revisar con el usuario los puntos P1–P12 de `specs/013-manifiesto-cargue-pdf/plan.md`. **Hecho el 2026-11-10**: respuestas anotadas en "Decisiones del usuario sobre P1–P12 (2026-11-10)" del `plan.md`; P5 y P9 cambiaron y ya se reflejan en `spec.md`, `research.md`, `data-model.md`, `contracts/api.md`, `quickstart.md` y estas tareas. Quedan dos confirmaciones menores marcadas como *propuesta* en el plan (reinicio anual del contador y la marca "Firma remota" en el PDF); si el usuario las cambia, se ajustan T022, T039 y T026 antes de empezarlas.
- [X] T002 Confirmar que la línea base está verde antes de tocar nada y anotar el resultado en este archivo:
  - backend: `--filter='ManifestLoad|ManifestStatus|CollectionRouteExecution|FileController|TransportSchedule'`;
  - web: `yarn vitest run features/admin/manifest-loads features/admin/collection-routes features/admin/transport-schedules`.
- [X] T003 Instalar las dependencias aprobadas el 2026-11-10 con versión exacta: `docker compose exec -T laravel.test composer require barryvdh/laravel-dompdf:3.1.2 "dompdf/dompdf:^3.1.6"`. Verificar en `backend/composer.lock` que `dompdf/dompdf` resolvió ≥ 3.1.6 (con los parches de los CVE de julio de 2026) y que solo entraron sus dependencias transitivas (`php-font-lib`, `php-svg-lib`, `masterminds/html5`, `sabberworm/php-css-parser`).
- [X] T004 Test que falla en `backend/tests/Feature/Pdf/DompdfHardeningTest.php` (R1.4). Debe comprobar:
  - `config('dompdf.options')` tiene `enable_php = false`, `enable_remote = false`, `enable_javascript = false`, `chroot = [resource_path('pdf')]`, `allowed_protocols` con solo `data://` y `file://`, `default_font = 'DejaVu Sans'` y `enable_font_subsetting = true`;
  - al renderizar un HTML con `<img src="https://example.com/x.png">` no sale ninguna petición (`Http::preventStrayRequests()`) y no falla;
  - un `<?php echo 1; ?>` y un `<script>` no se ejecutan;
  - un `<img src="file:///etc/passwd">` o la ruta de `backend/.env` fuera del chroot no se incrusta;
  - DejaVu Sans renderiza "ñ á é € °" sin error dentro del chroot, que es el riesgo de R1.4;
  - la salida empieza con `%PDF-`.
- [X] T005 Publicar y endurecer `backend/config/dompdf.php` (R1.4). Crear `backend/resources/pdf/` con `ecolink-360-logo.png` (copiado del logo de `MailLogo`) y `manifest.css` (CSS 2.1), y los directorios `backend/storage/fonts/` y `backend/storage/app/dompdf-tmp/` con su `.gitignore`. Si T004 muestra que las fuentes no cargan con el chroot, agregar el directorio de fuentes al chroot o copiar DejaVu Sans a `backend/resources/pdf/fonts/` y documentarlo en el comentario del config.
- [X] T006 [P] Disco `manifests` en `backend/config/filesystems.php` (`MANIFEST_DISK`, por defecto `local` con raíz `storage/app/private`) y clave `filesystems.manifests_disk`. En `backend/.env.example`: `MANIFEST_DISK=local` y el bloque de Mailpit con Sail (`MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, `MAIL_PORT=1025`), comentado (R5.7, R9).
- [X] T007 [P] Instalar `signature_pad@5.1.4` con versión exacta y sin `^` (`yarn add -E signature_pad@5.1.4` en `frontend/apps/next`). Verificar en `frontend/yarn.lock` que se resolvió 5.1.4.
- [X] T008 [P] Ayudas de prueba:
  - `backend/tests/Support/ManifestLoadScenario.php` amplía `CollectionRouteScenario` con `withRouteInExecution()`, `collect($stop, $quantities)`, `signAsRepresentative($manifest, ...)`, `signAsDriver($manifest)`, `withChainFlow()` y `withDelegatedFlow()`;
  - fixtures en `backend/tests/Fixtures/signatures/`: `valid.png` (900×300 con trazo), `empty.png` (transparente), `dot.png` (un punto), `tiny.png` (100×40), `huge.png` (> 256 KB), `fake.png` (un JPEG renombrado), `polyglot.png` (PNG con un chunk `tEXt` que trae `<script>`) y `signature.svg`.

**Checkpoint**: decisiones confirmadas, dependencias instaladas, dompdf endurecido y probado, y la línea base de T002 sigue verde.

## Phase 2: Foundational (bloquea todas las historias)

### Esquema y catálogo

- [X] T009 Test que falla en `backend/tests/Feature/ManifestLoadSignatureSchemaTest.php` (data-model):
  - las 13 columnas nuevas de `manifest_loads`, `generator_signer_person_id` NULL-able, sus CHECKs e índices, y `manifest_loads_active_unique` sin cambios;
  - `manifest_load_signatures` con su UNIQUE `(manifest_load_id, signer_role)`, sus CHECKs (`DRIVER` ⇒ `person_id`; `is_registered_contact = (person_id IS NOT NULL)`; `capture_mode IN ('ON_SITE','REMOTE')`; `REMOTE` ⇒ `GENERATOR_REPRESENTATIVE`, P9) y el trigger de solo inserción (`UPDATE` y `DELETE` lanzan excepción);
  - `document_sequences` con su PK `(organization_id, sequence_code, year)` y sus CHECKs (`last_value >= 0`, `sequence_code IN ('MANIFEST_LOAD')`) (P5);
  - `manifest_load_deliveries` y `manifest_load_delivery_recipients` con el índice único parcial `(delivery_id, lower(email))` y el CHECK de `NO_EMAIL`;
  - el trigger `manifest_loads_immutable_documents`: cambiar `pdf_file_id`, `document_hash`, `content_hash` o `content_snapshot` ya fijados lanza excepción, y borrar un manifiesto con firmas también.
- [X] T010 [P] Migración `backend/database/migrations/2026_11_12_000001_add_signature_pdf_and_retention_columns_to_manifest_loads_table.php`: columnas, CHECKs, índices y `generator_signer_person_id` → NULL.
- [X] T011 [P] Migración `backend/database/migrations/2026_11_12_000002_create_manifest_load_signatures_table.php`: tabla (con `capture_mode`, P9), FKs restrict, CHECKs y trigger plpgsql `manifest_load_signatures_append_only`.
- [X] T012 [P] Migración `backend/database/migrations/2026_11_12_000003_create_manifest_load_deliveries_tables.php`, con el mismo patrón que `2026_11_08_000005_create_plant_reception_schedule_notifications_tables.php`.
- [X] T013 Migración `backend/database/migrations/2026_11_12_000004_add_immutability_triggers_to_manifest_loads_table.php` (trigger `manifest_loads_immutable_documents`, después de T010).
- [X] T014 [P] Migración `backend/database/migrations/2026_11_12_000005_create_document_sequences_table.php` (P5, data-model `document_sequences`): PK compuesta, FK restrict a `organizations` y CHECKs. Sin *backfill*: los manifiestos existentes conservan su número aleatorio.
- [X] T015 Tests que fallan en `backend/tests/Feature/ManifestStatusSeederTest.php` y `backend/tests/Feature/ManifestLoadWorkflowSeederTest.php`: `VOIDED` "Anulado" (`sort_order` 9, final); transiciones automáticas y sin rol `GENERATED|PARTIALLY_SIGNED|SIGNED|IN_TRANSIT → VOIDED`; las demás aristas no cambian; idempotencia (P2).
- [X] T016 Agregar `VOIDED` en `backend/database/seeders/ManifestStatusSeeder.php` y sus transiciones en `backend/database/seeders/ManifestLoadWorkflowSeeder.php`.
- [X] T017 Modelos:
  - `backend/app/Models/ManifestLoad.php`: casts, constantes de estado, relaciones `signatures()`, `deliveries()`, `replacedBy()`, `replaces()` y `transportRouteStop()`, y los métodos `statusCode()`, `isSignedForTransport()` (`SIGNED`|`IN_TRANSIT`) y `retentionExpired()`. Las columnas nuevas **no** van en `$fillable`: solo cambian por `forceFill` en los servicios;
  - modelos nuevos `backend/app/Models/ManifestLoadSignature.php` (sin `updated_at` ni `deleted_at`), `backend/app/Models/ManifestLoadDelivery.php` y `backend/app/Models/ManifestLoadDeliveryRecipient.php`;
  - factories en `backend/database/factories/` (la de `ManifestLoadSignature` con estados `onSite()` y `remote()`, P9);
  - `document_sequences` no tiene modelo Eloquent: solo la usa `DocumentSequence` (T023).

### Workflow, huellas, firma y PDF

- [X] T018 Test que falla en `backend/tests/Feature/ManifestLoadWorkflowServiceTest.php` (research R2.2, hallazgo 2):
  - con `authorizeActor: false`, un ADMINISTRADOR sin LOGÍSTICA pasa `DRAFT → GENERATED`;
  - con `true`, sigue el 403 actual;
  - `VOIDED` y `CANCELLED` apagan `is_active` y liberan `manifest_loads_active_unique`;
  - cada transición deja su `WorkflowLog` con `process_type = MANIFEST_LOAD`.
- [X] T019 Agregar `bool $authorizeActor = true` y el apagado de `is_active` en `VOIDED` en `backend/app/Services/ManifestLoadWorkflowService.php`.
- [X] T020 [P] Test unitario que falla en `backend/tests/Unit/ManifestCanonicalTest.php` (R1.5):
  - claves ordenadas de forma recursiva, cantidades `"120.000"`, fechas UTC `Y-m-d\TH:i:s\Z`, tildes sin escapar y `null` explícito;
  - vectores fijos de `content_hash` y `document_hash`;
  - `document_hash` ordena las firmas por rol (encargado, conductor) sin importar el orden de inserción;
  - cambiar una cantidad cambia `content_hash`;
  - `capture_mode` y `remote_recorded_by` entran en `document_hash`: la misma firma `ON_SITE` y `REMOTE` da huellas distintas (P9).
- [X] T021 [P] Crear `backend/app/Services/ManifestLoadCanonical.php` (`canonicalJson()`, `contentHash()`, `documentHash()`).
- [X] T022 [P] Test que falla en `backend/tests/Feature/DocumentSequenceTest.php` (P5, research R8):
  - el primer `next(org, 'MANIFEST_LOAD', 2026)` devuelve 1 y crea la fila; los siguientes, 2 y 3, sin saltos;
  - contadores independientes por organización, por `sequence_code` y por año; el año nuevo empieza en 1 (reinicio anual);
  - `ManifestLoadIssuer::generateManifestNumber()` da `MAN-2026-000001`; con `last_value = 999999`, el siguiente es `MAN-2026-1000000`;
  - el año sale de la zona de la organización transportadora: con `Carbon::setTestNow('2027-01-01 04:30 UTC')`, una organización en America/Bogota obtiene 2026 y una en UTC, 2027;
  - si la transacción que llama a `next()` se revierte, el valor no se consume (el siguiente vuelve a ser el mismo);
  - **concurrencia**, en un test con `DatabaseTruncation` (no `RefreshDatabase`, porque necesita commits reales) y una segunda conexión `pgsql` clonada en `config('database.connections')`: la conexión B abre una transacción y toma el 1 sin hacer commit; la conexión A, con `SET LOCAL lock_timeout = '300ms'`, intenta `next()` de la misma organización y año y recibe el error de *lock timeout* (prueba que se serializa); B hace commit y A obtiene 2. Con otra organización, A no espera;
  - un número aleatorio viejo `MAN-31-AB12CD34` en la misma organización no choca con los nuevos ni con el UNIQUE de D-MAN-03.
- [X] T023 [P] Crear `backend/app/Services/DocumentSequence.php` (`next(int $organizationId, string $code, int $year): int`) con el `INSERT … ON CONFLICT DO UPDATE … RETURNING` de research R8, que exige estar dentro de una transacción (`DB::transactionLevel() > 0`, si no lanza `LogicException`).
- [X] T024 [P] Test que falla en `backend/tests/Unit/SignatureImageValidatorTest.php` con los fixtures de T008 (R3.2):
  - `valid.png` → bytes PNG **recodificados** y su SHA-256;
  - `empty.png` y `dot.png` → "Dibuje la firma dentro del recuadro";
  - `tiny.png` → dimensiones no válidas;
  - `huge.png` → demasiado grande;
  - `fake.png` y `signature.svg` → "debe ser una imagen PNG";
  - un prefijo distinto de `data:image/png;base64,` → error;
  - `polyglot.png` → se acepta, pero los bytes devueltos no contienen el chunk `tEXt` ni `<script>`.
- [X] T025 [P] Crear `backend/app/Services/SignatureImageValidator.php` (GD: `getimagesizefromstring`, conteo de píxeles con tinta, recuadro mínimo y recodificado con `imagepng`).
- [X] T026 Test que falla en `backend/tests/Feature/Pdf/ManifestLoadPdfRendererTest.php` (R1, FR-009, FR-010):
  - con una instantánea de prueba, `renderHtml()` contiene el encabezado EcoLink 360, el número, el Generador y la sede, el transportador, la placa, el conductor, la planta (solo si `plant_masked = false`; si no, "asignada por el transportador"), cada línea con corriente, peligrosidad, cantidad y unidad, la fecha y hora en la zona de la organización, las dos firmas con nombre, documento y hora (como `<img src="data:image/png;base64,…">`) y el `document_hash` en grupos de 8;
  - una firma del encargado con `capture_mode = REMOTE` muestra "Firma remota" y el nombre del usuario que la registró (P9; *propuesta*, ver T001);
  - un nombre de Generador `<img src=x onerror=alert(1)>` sale escapado;
  - `store()` escribe en `Storage::fake('manifests')` en la ruta `manifests/{org}/{yyyy}/{uuid}/manifiesto-{uuid}.pdf` y crea una fila `files` (`MANIFEST_LOAD`/`MANIFEST_PDF`, `storage_provider = manifests`, `file_hash_sha256 = hash de los bytes guardados`, `metadata` con `template_version`, `document_hash` y `content_hash`);
  - si falla la creación de la fila, el archivo escrito se borra.
- [X] T027 Crear `backend/resources/views/pdf/manifest-load.blade.php` (plantilla `v1`: tablas con `<thead>`, pie de página fijo y solo `{{ }}` salvo los data-URI) y `backend/app/Services/ManifestLoadPdfRenderer.php` (`renderHtml(array $snapshot, array $signatures, string $documentHash)`, `store(ManifestLoad, string $bytes): File`).

### Archivos, acceso y presentación

- [X] T028 Tests que fallan en `backend/tests/Feature/Admin/FileControllerTest.php` (R6, R7.4, hallazgo 4):
  *Hecho* en `backend/tests/Feature/Admin/FileControllerManifestLoadTest.php` (archivo propio); los casos de `WASTE` y `MANIFEST_UNLOAD` siguen en `FileControllerTest`.
  - `POST /files` con `entity_type = MANIFEST_LOAD` → 422;
  - `DELETE /files/{id}` de un `MANIFEST_PDF` o de una `SIGNATURE` → 422 "no se pueden borrar";
  - `GET /files/{id}/download` de una `SIGNATURE` → 403, incluso para el transportador;
  - de un `MANIFEST_PDF` → 200 para quien ve el manifiesto y 403 para otro Generador;
  - los casos de `WASTE` y `MANIFEST_UNLOAD` no cambian.
- [X] T029 `File::ENTITY_MODELS['MANIFEST_LOAD']` en `backend/app/Models/File.php`. En `backend/app/Http/Controllers/Api/Admin/FileController.php`: `ENTITY_FILE_CATEGORIES['MANIFEST_LOAD'] = []`, rechazo en `destroy()` y bloqueo de `SIGNATURE` en `show()`/`download()`.
- [X] T030 Test que falla en `backend/tests/Feature/Admin/ManifestLoadAccessTest.php` (FR-018, FR-019, SC-005, R7.1), con la matriz de `ManifestLoad::isAccessibleBy()` y `ManifestLoadPolicy`:
  - pueden ver el transportador, el Generador dueño, la planta de `destination_branch_id`, el Gestor de la cadena (`flow_type = CHAIN` y su `gestor_organization_id`) y el personal de EcoLink;
  - no pueden ver otro Generador **del mismo recorrido**, el Gestor de referencia en la delegada, ni una organización cualquiera;
  - `recordSignature($user, $manifest, $role)` (P9): el transportador con `manifest_loads.sign` y el personal de EcoLink → true para los dos roles; un usuario del Generador dueño con `manifest_loads.sign` → true solo para `GENERATOR_REPRESENTATIVE` y false para `DRIVER`; sin ese permiso → false; otro Generador del mismo recorrido, la planta y el Gestor de la cadena → false. Antes de escribirlo, confirmar en el seeder de roles qué roles del Generador tienen `manifest_loads.sign` (research R3.6); si ninguno lo tiene, preguntarle al usuario a cuáles dárselo antes de tocar el seeder;
  - `resend`: el transportador con `manifest_loads.update` y el personal de EcoLink (P7);
  - `viewRetentionExpired`: solo el personal de EcoLink.
- [X] T031 Ampliar `isAccessibleBy()` y agregar el *scope* `accessibleBy(User)` (SQL equivalente con `whereExists`) en `backend/app/Models/ManifestLoad.php`. En `backend/app/Policies/ManifestLoadPolicy.php`: `recordSignature(User, ManifestLoad, string $role)` (en sitio y remota, P9), `resend()` y `viewRetentionExpired()`, y `sign()` retirado.
- [X] T032 Test que falla en `backend/tests/Feature/Admin/ManifestLoadPresenterTest.php` (R7.2, D9/D10, P1, P10, hallazgo 1):
  - para el Generador con `flow_type` `CHAIN` o `DELEGATED`, o NULL (falla cerrado): `destination_plant = null`, sin `approved_treatment` ni `destination_branch_id`;
  - en el flujo directo, la planta aparece;
  - el transportador, la planta y el personal de EcoLink la ven;
  - `ip_address` y `user_agent` solo para el personal de EcoLink;
  - ningún campo trae id, ruta ni URL de la imagen de una firma;
  - los correos de otra organización salen enmascarados en `deliveries`;
  - `permissions.can_sign`, `signable_roles`, `can_resend` y `can_download` según la política: el usuario del Generador con permiso tiene `signable_roles = ["GENERATOR_REPRESENTATIVE"]` y `can_sign = false` cuando el siguiente es el conductor (P9);
  - cada firma trae `capture_mode` y `recorded_by` para todos los que ven el manifiesto (P9);
  - `signer_defaults` (persona del usuario) y `preview` solo para el usuario del Generador que puede firmar como encargado; `preview` va enmascarada fuera del flujo directo.
- [X] T033 Crear `backend/app/Services/ManifestLoadPresenter.php` (`for(ManifestLoad, User): array` y `row(ManifestLoad, User): array`). Los campos se arman uno por uno, sin `makeHidden`.
- [X] T034 [P] *Rate limiters* `manifest-signatures` (20 por minuto por usuario) y `manifest-resend` (6 por minuto por usuario) en `backend/app/Providers/AppServiceProvider.php`, con su test en `backend/tests/Feature/Admin/ManifestLoadRateLimitTest.php` (429 de Laravel).
  *Hecho*: los 429 se prueban en `ManifestLoadSignatureTest` (firma 21) y `ManifestLoadResendTest` (reenvío 7), no en un archivo aparte.

**Checkpoint**: esquema, catálogo, huellas, validador, renderizador, archivos, acceso y presenter listos y probados. Las historias pueden empezar.

## Phase 3: User Story 1 — Firmar el manifiesto al recoger (Priority: P1) 🎯 MVP

**Goal**: al marcar "Recogido" se genera el manifiesto con las cantidades reales, se firma en pantalla (encargado y después conductor), y el PDF final queda guardado con su huella y no vuelve a cambiar.

**Independent Test**: quickstart, escenarios 1 a 5 y 12.

- [X] T035 [US1] Test que falla en `backend/tests/Feature/Admin/CollectionRouteManifestIssueTest.php` (FR-001, FR-002, R2.1):
  - `collect` con 120 kg crea un `manifest_load` en `GENERATED`, con `declared_quantity = 120`, la unidad, los kg y m³ reales, `transport_route_stop_id`, `collected_at = executed_at`, `content_snapshot` y `content_hash`, y `generator_signer_person_id = NULL`;
  - con dos residuos, uno en 0 → una sola línea; todos en 0 → 422 "márquela No recogido" (edge case);
  - un ADMINISTRADOR sin LOGÍSTICA también lo genera;
  - la respuesta trae `manifest_load` en la parada;
  - si el emisor lanza una excepción, `collect` se revierte por completo;
  - en la cadena, la instantánea tiene `destination_plant = null` y `plant_masked = true`; en el flujo directo, la planta (P1);
  - el número es consecutivo por transportador y año: dos `collect` seguidos de G dan `MAN-2026-000001` y `MAN-2026-000002`, y el primero de S, `MAN-2026-000001` (P5); si `collect` se revierte, el número no se consume.
- [X] T036 [US1] Crear `backend/app/Services/ManifestLoadIssuer.php`: `issueForCollection(TransportSchedule, TransportRouteStop, User)`, `buildSnapshot()` (máscara por `flow_type`, falla cerrado) y `generateManifestNumber(Organization $carrier)`, que se mueve desde `ManifestLoadController` y pasa a usar `DocumentSequence` con el año en la zona del transportador: `MAN-{año}-{NNNNNN}` (P5, R8). Se borra el generador aleatorio del controlador.
- [X] T037 [US1] Llamar al emisor dentro de la transacción de `collect()` en `backend/app/Services/CollectionRouteExecution.php`, con la validación de "al menos una cantidad mayor que 0", y exponer `manifest_load: { id, manifest_number, status, signatures_done }` por parada de recolección en la respuesta del recorrido. Agregar el *eager load* en `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php`, sin N+1.
- [X] T038 [US1] Test que falla en `backend/tests/Feature/Admin/ManifestLoadSignatureTest.php` (FR-004 a FR-007, FR-020, R3; US1-2, US1-4):
  - el encargado con `person_id` de un contacto activo del Generador → `PARTIALLY_SIGNED`, con nombre y documento copiados de `people` y `is_registered_contact = true`;
  - con `person_id` de otra organización → 422;
  - encargado no registrado: nombre, tipo y documento → `is_registered_contact = false` y **no** se crea ningún contacto en `organization_contacts`; si falta cualquiera de los tres → 422 con su campo;
  - PNG vacío o falso → 422 en `signature_png`;
  - el conductor antes que el encargado → 422 "Primero firma el encargado"; un rol repetido → 422;
  - la firma del conductor toma el nombre y el documento de `transport_personnel.person` e ignora los que mande el cliente;
  - `signed_at` es la hora del servidor (`Carbon::setTestNow`) aunque el cliente mande otra; se guardan `recorded_by`, `recorded_by_organization_id`, `ip_address` y `user_agent` (P10);
  - el transportador sin `manifest_loads.sign` → 403; otra organización → 403; el personal de EcoLink → 200; las firmas en sitio quedan `capture_mode = ON_SITE` (la firma remota del Generador se prueba en T039, P9);
  - `expected_version` viejo → 409 con `manifest_load`; `signed_content_hash` distinto del vigente → 409;
  - fuera de `GENERATED`/`PARTIALLY_SIGNED` → 422.
- [X] T039 [US1] Test que falla en `backend/tests/Feature/Admin/ManifestLoadRemoteSignatureTest.php` (FR-020, P9, research R3.6):
  - un usuario LOGÍSTICA del Generador dueño, con `manifest_loads.sign`, firma `GENERATOR_REPRESENTATIVE` con su propio `person_id` (que no es contacto del Generador) → 200, `PARTIALLY_SIGNED`, `capture_mode = REMOTE`, `recorded_by` = ese usuario, `recorded_by_organization_id` = el Generador, `is_registered_contact = true`, e IP y user agent guardados (P10);
  - con nombre o documento ajustados (texto libre) → `is_registered_contact = false` y no se crea ningún contacto;
  - `person_id` de otra persona que no es el usuario ni un contacto activo del Generador → 422;
  - el cliente manda `capture_mode = ON_SITE` desde el Generador, o `REMOTE` desde el transportador → se ignora; manda el servidor;
  - autotransporte (Generador = transportador, spec 009): la firma queda `ON_SITE`;
  - el usuario del Generador intenta `DRIVER` → 403, también si el encargado ya firmó;
  - usuario del Generador sin `manifest_loads.sign`, de otro Generador del mismo recorrido, de la planta o del Gestor de la cadena → 403;
  - concurrencia: con la misma `expected_version`, la firma remota y una en sitio del encargado → una 200 y la otra 409; si la segunda llega con la versión nueva → 422 "Este rol ya firmó";
  - después de la remota, el conductor firma en sitio → `SIGNED`; el `document_hash` incluye `capture_mode` y el HTML del PDF muestra "Firma remota";
  - el correo inicial trata al encargado remoto igual que al de sitio (`SIGNER` con el correo de su persona, si lo tiene).
- [X] T040 [US1] Test que falla en `backend/tests/Feature/Admin/ManifestLoadFinalPdfTest.php` (FR-008, SC-003, R1.1):
  - la segunda firma deja `SIGNED` con `document_hash`, `signed_at`, `retention_until`, `pdf_file_id` y la fila `files` cuyo `file_hash_sha256` coincide con el hash de los bytes en `Storage::fake('manifests')`;
  - el `document_hash` impreso en el HTML coincide con `ManifestLoadCanonical::documentHash()`;
  - si `ManifestLoadPdfRenderer::store()` lanza una excepción, el manifiesto sigue `PARTIALLY_SIGNED`, sin firma del conductor y sin archivo huérfano;
  - después de firmado, intentar cambiar `pdf_file_id` lanza la excepción del trigger.
- [X] T041 [US1] Reescribir `backend/app/Services/ManifestLoadSignatureService.php`:
  - `record(ManifestLoad, User, array $data, Request)`: con `lockForUpdate`, versión y huella del contenido; valida con `SignatureImageValidator`; guarda la imagen en `files` (`SIGNATURE`) e inserta en `manifest_load_signatures`;
  - las transiciones automáticas;
  - en la segunda firma, `document_hash`, render, `store` y `retention_until` en la misma transacción, borrando los archivos escritos si se revierte;
  - el despacho del correo queda como gancho `DB::afterCommit`, que se completa en US3.

  `assertActorCanSign()` por organización se reemplaza por `ManifestLoadPolicy::recordSignature($user, $manifest, $role)`, y el servicio fija `capture_mode` según la organización del actor: `ON_SITE` si es el transportador o el personal de EcoLink, `REMOTE` si es el Generador (P9). En la remota, `person_id` acepta también la persona del propio usuario.
- [X] T042 [US1] En `backend/app/Http/Controllers/Api/Admin/ManifestLoadController.php`:
  - `storeSignature()`, con un FormRequest nuevo `backend/app/Http/Requests/StoreManifestLoadSignatureRequest.php` (`role`, `expected_version`, `signature_png` de hasta 400.000 caracteres, `person_id` **o** `signer_name`/`signer_document_type`/`signer_document_number`; sin `capture_mode`, que fija el servidor);
  - `sign()` responde 410 `{ message: "Use /signatures." }`;
  - `SecurityLog` `MANIFEST_LOAD_SIGNED` sin la imagen ni el documento completo.

  Rutas en `backend/routes/api.php`: `POST manifest-loads/{manifestLoad}/signatures` con `throttle:manifest-signatures`.
- [X] T043 [US1] Test que falla en `backend/tests/Feature/Admin/ManifestLoadPdfDownloadTest.php` (US1-5, SC-003, R7.4):
  - dos `GET /manifest-loads/{id}/pdf` devuelven bytes idénticos, con SHA-256 igual a `file_sha256`;
  - cabeceras `Content-Type`, `Content-Disposition: attachment; filename="MAN-….pdf"`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store` y `X-Document-Hash`;
  - 404 antes de firmar;
  - si se alteran los bytes en el disco falso → 409 y `report()`;
  - `SecurityLog` `MANIFEST_LOAD_PDF_DOWNLOADED`;
  - otro Generador → 403.
- [X] T044 [US1] Endpoint `pdf()` en `backend/app/Http/Controllers/Api/Admin/ManifestLoadController.php`, con su ruta `GET manifest-loads/{manifestLoad}/pdf` en `backend/routes/api.php`.
- [X] T045 [US1] Test que falla en `backend/tests/Feature/Admin/ManifestLoadLegacyFlowTest.php` (FR-003, P12), y ajustar `backend/tests/Feature/Admin/ManifestLoadControllerTest.php`:
  - `POST /manifest-loads` sin `generator_signer_person_id` → 201 en `DRAFT`, con el siguiente número consecutivo del transportador (P5);
  - con una programación que está en una parada de un `TRIP` → 422 "se genera al marcarla Recogido";
  - `generate` arma la instantánea con las cantidades **programadas** y el `content_hash`;
  - la firma, el PDF y la descarga funcionan igual que en T038–T043;
  - `start-transit` y `cancel` siguen funcionando.
- [X] T046 [US1] Ajustar `store()` y `generate()` en `backend/app/Http/Controllers/Api/Admin/ManifestLoadController.php` para que usen `ManifestLoadIssuer` (instantánea y número) y apliquen la guarda de `TRIP`.

**Checkpoint**: US1 funciona por API. Un manifiesto pasa de "Recogido" a "Firmado" con su PDF inmutable y su huella.

## Phase 4: User Story 2 — Descargar en planta solo con manifiesto firmado (Priority: P1) 🎯 MVP

**Goal**: "Descargado" se rechaza mientras alguna recolección Recogida de ese descargue no tenga su manifiesto firmado (RN-193), y el aviso dice cuáles faltan.

**Independent Test**: quickstart, escenario 6.

- [X] T047 [US2] Test que falla en `backend/tests/Feature/Admin/CollectionRouteUnloadManifestGuardTest.php` (FR-014, FR-015, SC-002, R4):
  - con dos recolecciones en un descargue, una `SIGNED` y otra `GENERATED` → 422 con `errors.manifests`, que nombra la parada, el Generador, la sede, el número y el estado, y `missing_manifests[]` con `manifest_load_id`;
  - una recolección Recogida sin ningún manifiesto activo (por ejemplo, con el último `VOIDED`) aparece con `manifest_load_id = null`;
  - si todas están `SIGNED` o `IN_TRANSIT` → 200 (P11);
  - las `NOT_COLLECTED` y `CANCELLED` no se exigen (US2-3);
  - "Recogido" sigue siendo posible sin firma;
  - un descargue rechazado no cambia ni la versión del recorrido ni su estado.
- [X] T048 [US2] Implementar la guarda y la respuesta con `missing_manifests` en `unload()` de `backend/app/Services/CollectionRouteExecution.php`. La excepción de validación lleva el arreglo extra y se renderiza en `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php`.

**Checkpoint**: no hay descargue sin manifiesto firmado (SC-002).

## Phase 5: User Story 3 — Correo con el PDF firmado (Priority: P1) 🎯 MVP

**Goal**: al quedar firmado, el encargado (si tiene correo) y Logística y Administrador del Generador reciben el PDF adjunto. Cada envío queda registrado y se puede reenviar.

**Independent Test**: quickstart, escenario 7.

- [X] T049 [P] [US3] Test que falla en `backend/tests/Feature/Admin/ManifestLoadDeliveryRecipientsTest.php` (FR-016, R5.2, P8). Comprueba que `ManifestLoadDeliveryService::recipientsFor()` devuelve:
  - el encargado registrado con correo (`SIGNER`);
  - el encargado no registrado o sin correo → una fila `NO_EMAIL` con `display_name`;
  - los usuarios **activos** del Generador con LOGÍSTICA (`GENERATOR_LOGISTICA`) o ADMINISTRADOR (`GENERATOR_ADMIN`); los inactivos y los de otras organizaciones, no;
  - sin repetidos en minúsculas y sin `sin-correo.invalid`.
- [X] T050 [US3] Test que falla en `backend/tests/Feature/Admin/ManifestLoadSignedNotificationTest.php` (FR-016, FR-017, SC-004, RN-180, R5.3–R5.5):
  - con `Notification::fake()`, sale una notificación por destinatario con correo **después del commit**; si la transacción se revierte, ninguna;
  - se registra un `manifest_load_deliveries` `INITIAL` con sus destinatarios en `QUEUED` o `NO_EMAIL`;
  - `toMail()`: asunto "Manifiesto de cargue firmado — MAN-…", detalles (número, Generador, sede, fecha, transportador, placa y huella), sin planta en la cadena, texto de otra organización escapado, y adjunto `Attachment::fromStorageDisk('manifests', …)` como `MAN-….pdf` `application/pdf`;
  - bytes alterados → `FAILED` `INTEGRITY_MISMATCH` y no se envía;
  - `failed()` → `FAILED` con un código genérico y sin el mensaje de la excepción;
  - el listener `NotificationSent` → `SENT` con `sent_at`;
  - si falla al encolar → `FAILED` `QUEUE_UNAVAILABLE` y el manifiesto sigue `SIGNED`;
  - `tries = 3` y `backoff = [60, 300]`.
- [X] T051 [US3] Crear `backend/app/Services/ManifestLoadDeliveryService.php` (`recipientsFor()`, `createDelivery()`, `dispatch()`), `backend/app/Notifications/ManifestLoadSignedNotification.php` (`ShouldQueue`, plantilla EcoLink 360 con `MailBlock`, adjunto que se lee al enviar y se verifica contra el hash) y `backend/app/Listeners/MarkManifestLoadRecipientSent.php`, registrado igual que `MarkReceptionScheduleRecipientSent`. Conectar el gancho `DB::afterCommit` de T041.
- [X] T052 [US3] Test que falla en `backend/tests/Feature/Admin/ManifestLoadResendTest.php` (FR-017, US3-3, US3-4, P7):
  - `POST /manifest-loads/{id}/deliveries` del transportador → 201, `RESEND` con `requested_by` y destinatarios recalculados;
  - con `recipient_id` → solo esa dirección;
  - un `recipient_id` de otro manifiesto → 422;
  - antes de tener PDF → 422;
  - el Generador → 403; el personal de EcoLink → 201;
  - un manifiesto `VOIDED` también se puede reenviar;
  - el séptimo intento en un minuto → 429.
- [X] T053 [US3] Endpoint `resend()` en `backend/app/Http/Controllers/Api/Admin/ManifestLoadController.php`, con su ruta `POST manifest-loads/{manifestLoad}/deliveries` y `throttle:manifest-resend` en `backend/routes/api.php`, y los `deliveries` en el presenter.

**Checkpoint**: backend del MVP completo. Faltan la web de US1–US3 (Phase 9) y la revisión de seguridad del MVP (T091–T092).

## Phase 6: User Story 4 — Corregir cantidades después de firmar (Priority: P2)

**Goal**: corregir una cantidad real anula el manifiesto vigente, que se conserva con su PDF, su motivo y el enlace a su reemplazo, y genera uno nuevo para firmar (RN-195).

**Independent Test**: quickstart, escenario 8.

- [X] T054 [US4] Test que falla en `backend/tests/Feature/Admin/CollectionRouteCorrectQuantitiesTest.php` (FR-011, FR-013, US4-1 a US4-3, R2.4, P2–P4):
  - con un manifiesto `SIGNED` y sin `confirm_void` → 422 `CONFIRM_VOID_REQUIRED` con el número;
  - con la confirmación:
    - el anterior queda `VOIDED`, con `is_active = false`, `void_reason`, `voided_at`, `voided_by` y `replaced_by_manifest_load_id`, y su PDF y su `file_sha256` intactos;
    - el nuevo queda `GENERATED` con 115 kg y el **siguiente número de la secuencia** del transportador (P5), enlazado con `replaced_by_manifest_load_id`;
    - las cantidades reales de `transport_schedule_items` y los totales del recorrido se actualizan;
  - `GENERATED` sin firmas → se anula y se reemplaza sin pedir confirmación (P3); `PARTIALLY_SIGNED` → la pide;
  - el motivo es obligatorio;
  - parada `PENDING` o `NOT_COLLECTED`, recorrido fuera de `EJEC` o descargue asignado ya `UNLOADED` → 422 (P4);
  - `expected_version` viejo → 409;
  - después de corregir, `unload` vuelve a bloquearse (US4-3);
  - el anulado no se reenvía.
- [X] T055 [US4] `ManifestLoadIssuer::voidAndReplace(ManifestLoad, string $reason, User)` en `backend/app/Services/ManifestLoadIssuer.php` y `CollectionRouteExecution::correctQuantities()` en `backend/app/Services/CollectionRouteExecution.php`, con la misma conversión que `collect`. Endpoint `correctQuantities()` en `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php` y su ruta `POST collection-routes/{route}/stops/{stop}/correct-quantities` dentro del grupo `scopeBindings` de `backend/routes/api.php`.
- [X] T056 [US4] Test que falla en `backend/tests/Feature/Admin/TransportScheduleCancelVoidsManifestTest.php` (FR-012, RN-MAN-022, RN-196): cancelar una programación del flujo viejo con un manifiesto activo (en `GENERATED`, `PARTIALLY_SIGNED` o `SIGNED`) lo deja `VOIDED` con el motivo "Recolección cancelada", y conserva su PDF si lo tenía; sin manifiesto, nada cambia; un manifiesto ya `CANCELLED` no se toca.
- [X] T057 [US4] Anular el manifiesto activo al llegar a `CANC` en `backend/app/Services/TransportScheduleWorkflowService.php`, usando `ManifestLoadIssuer::void()`.
- [X] T058 [US4] Test que falla en `backend/tests/Feature/Admin/ManifestLoadVoidedViewTest.php` (US4-4, FR-013): `GET /manifest-loads/{id}` de un anulado trae `status VOIDED`, `void`, `replaced_by` con número y estado y el PDF disponible; el nuevo trae `replaces`; el listado filtra por `status = VOIDED`. Implementarlo en `backend/app/Services/ManifestLoadPresenter.php`.

## Phase 7: User Story 5 — Consultar y descargar el manifiesto (Priority: P2)

**Goal**: cada parte autorizada consulta el manifiesto, sus firmas, sus envíos y su PDF. Ningún Generador ve lo de otro, y fuera del flujo directo el Generador no ve la planta.

**Independent Test**: quickstart, escenario 9.

- [X] T059 [US5] Test que falla en `backend/tests/Feature/Admin/ManifestLoadIndexIsolationTest.php` (FR-018, FR-019, SC-005):
  - `GET /manifest-loads`: el Generador A ve solo los suyos; B, del mismo recorrido, no ve los de A; la planta ve los de su descargue; el Gestor de la cadena ve los de la cadena y no los de la delegada; el personal de EcoLink lo ve todo y filtra por `organization_id`;
  - filtros `status` y `retention`;
  - ninguna fila trae campos de planta;
  - `per_page` como máximo 50;
  - un número fijo de consultas para 30 filas (sin N+1).
- [X] T060 [US5] Reescribir `index()` en `backend/app/Http/Controllers/Api/Admin/ManifestLoadController.php` con el *scope* `accessibleBy()`, `ManifestLoadPresenter::row()` y *eager loads* acotados.
- [X] T061 [US5] Test que falla en `backend/tests/Feature/Admin/ManifestLoadShowMaskTest.php` (US5-1, US5-3, US5-4, D9/D10, P1, hallazgo 1):
  - en la cadena y en la delegada, `GET /manifest-loads/{id}` del Generador no trae `destination_plant`, `approved_treatment` ni `destination_branch_id`, y el HTML del PDF guardado no contiene ni el nombre ni la dirección de la planta;
  - el correo al Generador de la cadena tampoco;
  - en el flujo directo, sí;
  - otro Generador → 403 en `show` y en `pdf`.
- [X] T062 [US5] `show()` a través del presenter en `backend/app/Http/Controllers/Api/Admin/ManifestLoadController.php`, sin cargar `items.approvedTreatment`.
- [X] T063 [US5] Test que falla en `backend/tests/Feature/Admin/ServiceRequestCollectionsManifestTest.php`: el bloque `collections[]` de `GET /service-requests/{id}`, que solo ve el Generador dueño (012, R3), suma `manifest_load: { id, manifest_number, status, pdf_available, can_sign } | null` por recolección (`can_sign` = firma remota del encargado disponible, P9), sin datos de la planta en la cadena. Implementarlo en `backend/app/Http/Controllers/Api/Admin/ServiceRequestController.php`.

## Phase 8: User Story 6 — Vencimiento de la conservación (Priority: P3)

**Goal**: cada manifiesto firmado tiene su fin de conservación (firma + 5 años); al pasar, se muestra "Conservación vencida", nada se borra, y el personal de EcoLink lista los vencidos.

**Independent Test**: quickstart, escenarios 10 y 11.

- [X] T064 [US6] Test que falla en `backend/tests/Feature/Admin/ManifestLoadRetentionTest.php` (FR-021, FR-022, SC-006, R6, P6):
  - una firma a las 23:30 del 12-11-2026 en America/Bogota (04:30 UTC del día siguiente) da `retention_until = 2031-11-12`;
  - un anulado sin firma completa da la anulación + 5 años;
  - `retention.expired` es true cuando la fecha ya pasó, y el PDF sigue descargable;
  - `GET /manifest-loads/retention-expired` del personal de EcoLink lista los vencidos, incluidos los anulados, ordenados y con filtros `organization_id` y `year`; para cualquier otro usuario → 403;
  - no hay ruta de borrado; `ManifestLoad::delete()` de uno con firmas lanza la excepción del trigger;
  - ningún job ni comando borra manifiestos ni sus archivos.
- [X] T065 [US6] Fijar `retention_until` en `ManifestLoadSignatureService` y en `ManifestLoadIssuer::void()`, y `retention` en el presenter. Endpoint `retentionExpired()` en `backend/app/Http/Controllers/Api/Admin/ManifestLoadController.php` y su ruta `GET manifest-loads/retention-expired`, **antes** de `manifest-loads/{manifestLoad}`, en `backend/routes/api.php`.

## Phase 9: Web

- [X] T066 Tipos y API en `frontend/packages/app/features/admin/types.ts` y `frontend/packages/app/features/admin/api.ts`, con tests en `frontend/apps/next/features/admin/api.test.ts` (contracts/api.md):
  - `ManifestLoadDetail` (presenter) y `ManifestLoadRow`;
  - `createManifestLoadSignature()`, `manifestLoadPdfUrl()`/`downloadManifestLoadPdf()`, `resendManifestLoadDelivery()`, `correctCollectionRouteStopQuantities()` y `fetchRetentionExpiredManifestLoads()`;
  - `manifest_load` en la parada de recolección y `missing_manifests` en el error de `unload`;
  - `capture_mode` en las firmas, `permissions.signable_roles` y `signer_defaults` (P9);
  - se retira `signManifestLoad()` y `createManifestLoad` deja de pedir el firmante;
  - el 409 se traduce en `ConflictError`.
- [X] T067 [P] [US1] Test que falla en `frontend/apps/next/features/admin/manifest-loads/SignaturePad.test.tsx`, con `vi.mock('signature_pad')` (R10):
  - escala el lienzo por `devicePixelRatio` al montar y al cambiar de tamaño;
  - `isEmpty()` deshabilita "Guardar firma";
  - "Limpiar" llama a `clear()`;
  - `role="img"` y `aria-label="Área de firma de …"`;
  - la instrucción visible;
  - `touch-action: none`;
  - `toDataURL('image/png')` llega a `onSave`.
- [X] T068 [US1] Crear `frontend/apps/next/features/admin/manifest-loads/SignaturePad.tsx` (`"use client"`, `forwardRef` con `{ isEmpty, toDataURL, clear }`).
- [X] T069 [P] [US1] Test que falla en `frontend/apps/next/features/admin/manifest-loads/ManifestPreview.test.tsx`: renderiza la instantánea (Generador, sede, transportador, placa, conductor, residuos con clasificación, cantidad y unidad); con `destination_plant = null` muestra "Planta de destino: asignada por el transportador" (P1).
- [X] T070 [US1] Crear `frontend/apps/next/features/admin/manifest-loads/ManifestPreview.tsx`.
- [X] T071 [US1] Test que falla en `frontend/apps/next/features/admin/manifest-loads/ManifestSigningPanel.test.tsx` (FR-005 a FR-007):
  - **paso encargado**: `ContactSearchSelect` con `transportScheduleId`, o la casilla "No está registrado como contacto" con nombre, tipo y documento; mensajes si faltan; el *payload* correcto con `expected_version`;
  - **paso conductor**: nombre y documento de solo lectura;
  - 422 de `signature_png` mostrado junto al lienzo;
  - 409 → "El manifiesto cambió, recargue";
  - al final, "Firmado", la huella y "Descargar PDF";
  - se retoma en el paso del conductor si `next_signer = DRIVER`.
- [X] T072 [US1] Crear `frontend/apps/next/features/admin/manifest-loads/ManifestSigningPanel.tsx`.
- [X] T073 [US1] Test que falla, modo remoto, en `frontend/apps/next/features/admin/manifest-loads/ManifestSigningPanel.test.tsx` (FR-020, P9):
  - con `signable_roles = ["GENERATOR_REPRESENTATIVE"]` solo aparece el paso del encargado, sin `ContactSearchSelect` ni paso del conductor;
  - nombre, tipo y documento precargados con `signer_defaults` y editables; el aviso "Está firmando de forma remota como encargado del Generador";
  - sin cambios, el *payload* lleva `person_id` y no los campos libres; si ajusta un campo, lleva los campos libres y no `person_id`; nunca lleva `capture_mode`;
  - al terminar, "Pendiente de la firma del conductor"; 403 → "No tiene permiso para firmar este manifiesto"; 409 → aviso de recarga.
- [X] T074 [US1] Implementar el modo remoto en `frontend/apps/next/features/admin/manifest-loads/ManifestSigningPanel.tsx`.
- [X] T075 [US1] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/StopExecutionDialog.test.tsx` y `frontend/apps/next/features/admin/collection-routes/CollectionRouteEditorScreen.test.tsx`:
  - después de "Recogido" se abre el panel de firma, a pantalla completa en un ancho de 390 px;
  - la parada recogida muestra el estado del manifiesto y "Firmar manifiesto" para retomar;
  - todas las cantidades en 0 → el mensaje del servidor.
- [X] T076 [US1] Integrar en `frontend/apps/next/features/admin/collection-routes/StopExecutionDialog.tsx`, `CollectionRouteEditorScreen.tsx` y `CollectionRouteStopList.tsx`.
- [X] T077 [US2] Test que falla en `frontend/apps/next/features/admin/collection-routes/CollectionRouteEditorScreen.test.tsx` y luego la implementación en `frontend/apps/next/features/admin/collection-routes/routeErrors.ts` y en la acción de descargue: el 422 de RN-193 muestra la lista `missing_manifests` (parada, Generador, sede, número y estado) con un enlace a cada manifiesto o "sin manifiesto".
- [X] T078 [P] [US3] Test que falla en `frontend/apps/next/features/admin/manifest-loads/ManifestDeliveriesCard.test.tsx`:
  - etiquetas "En cola", "Enviado", "Fallido" y "Sin correo", con fecha;
  - "Reenviar" a todos o a uno, solo si `permissions.can_resend`;
  - 429 → "Espere un momento antes de reenviar".
- [X] T079 [US3] Crear `frontend/apps/next/features/admin/manifest-loads/ManifestDeliveriesCard.tsx`.
- [X] T080 [US1] Reescribir el test de `frontend/apps/next/features/admin/manifest-loads/ManifestLoadDetailScreen.test.tsx` (que falla):
  - la tarjeta de firmas, con nombre, documento, "no registrado como contacto", hora del servidor, "registrado por" y "Firma remota" si `capture_mode = REMOTE` (P9);
  - para un usuario del Generador con `can_sign`, el botón "Firmar como encargado" abre el panel en modo remoto; sin `can_sign` (por ejemplo, cuando falta el conductor) no aparece;
  - el panel de firma solo si `permissions.can_sign`;
  - "Descargar PDF" si `pdf_available`;
  - el distintivo de conservación;
  - el aviso de "Anulado" con motivo y enlaces a `replaced_by` y `replaces`;
  - desaparecen los botones viejos "Firmar como…".
- [X] T081 [US1] Reescribir `frontend/apps/next/features/admin/manifest-loads/ManifestLoadDetailScreen.tsx` y crear `ManifestSignaturesCard.tsx` y `ManifestRetentionBadge.tsx` en la misma carpeta.
- [X] T082 [US1] Tests que fallan, y luego el ajuste, en `frontend/apps/next/features/admin/transport-schedules/TransportScheduleDetailScreen.tsx` y su test: "Generar manifiesto" ya no pide el firmante (FR-003); el schema `createManifestLoadSchema` de `frontend/packages/app/features/admin/schemas.ts` se actualiza.
- [X] T083 [US4] Test que falla en `frontend/apps/next/features/admin/collection-routes/CorrectQuantitiesDialog.test.tsx` (FR-011):
  - el motivo es obligatorio;
  - un 422 `CONFIRM_VOID_REQUIRED` muestra la confirmación con el número a anular y reenvía con `confirm_void: true`;
  - al terminar, abre el panel de firma del nuevo;
  - 409 → aviso de recarga;
  - el botón "Corregir cantidades" solo aparece en paradas Recogidas cuyo descargue está pendiente (P4).
- [X] T084 [US4] Crear `frontend/apps/next/features/admin/collection-routes/CorrectQuantitiesDialog.tsx` y su botón en `CollectionRouteStopList.tsx`.
- [X] T085 [US5] Test que falla, y luego el ajuste, en `frontend/apps/next/features/admin/manifest-loads/ManifestLoadsListScreen.tsx` y su test: filtro de estado con "Anulado", columna y distintivo de conservación, sin columna de planta; el Select de estado carga sus opciones.
- [X] T086 [US5] Test que falla, y luego el ajuste, en `frontend/apps/next/features/admin/service-requests/ServiceRequestDetailScreen.tsx` y su test: en el bloque de recolecciones del Generador, el estado del manifiesto y los enlaces "Ver manifiesto", "Descargar PDF" y, si `can_sign`, "Firmar manifiesto" (firma remota, P9).
- [X] T087 [US6] Test que falla en `frontend/apps/next/features/admin/manifest-loads/RetentionExpiredListScreen.test.tsx` y en `frontend/apps/next/config/sidebar-nav.test.tsx`: la pantalla lista los vencidos con filtros; la entrada del menú solo aparece al personal de EcoLink (`requirePlatformStaff`).
- [X] T088 [US6] Crear `frontend/apps/next/features/admin/manifest-loads/RetentionExpiredListScreen.tsx`, la página `frontend/apps/next/app/(dashboard)/admin/manifest-loads/retention-expired/page.tsx` y la entrada en `frontend/apps/next/config/sidebar-nav.tsx`.
- [X] T089 Correr el chequeo de tipos de `frontend/apps/next` (`yarn tsc --noEmit`) y `frontend/packages/app`, y corregir lo que falte de T066–T088.

## Phase 10: Cierre

- [X] T090 Correr las suites filtradas de `quickstart.md` ("Pruebas automáticas") y anotar el resultado en este archivo.
  *Resultado*: Pasaron los tests filtrados de `quickstart.md`.
- [X] T091 `especialista-seguridad` revisa el MVP antes de seguir con US4–US6. Foco:
  *Resultado*: Hubo una sola revisión de seguridad, que cubrió todo el backend. Aplicados: el personal de EcoLink no firma, firma remota solo a nombre propio, `content_hash` obligatorio en la remota, PDF en S3 obligatorio en producción, `pdf_sha256` inmutable y envíos imborrables. No aplicados por decisión del usuario: M3/B1 (tope de reenvíos y revalidar el destinatario) y B4 (enmascarar el documento). Deuda de despliegue: Object Lock o versionado del bucket.
  - el aislamiento entre Generadores del mismo recorrido y la máscara de la planta en la pantalla, el PDF y el correo;
  - la validación y el recodificado del PNG y los archivos políglotas;
  - la configuración de dompdf (SSRF, LFI y la ejecución de código);
  - la escritura atómica del PDF y la inmutabilidad (triggers);
  - la exposición de la imagen de firma, la IP y el documento;
  - la firma en sitio y la **firma remota del Generador** (P9): que el servidor deduzca `capture_mode`, que el Generador no pueda firmar como conductor ni suplantar a otra persona con `person_id`, y la evidencia de la remota (IP, user agent y usuario);
  - el contador consecutivo (P5): sin choques bajo concurrencia, y si el número consecutivo deja inferir al Generador el volumen del transportador;
  - los límites de peticiones;
  - el correo con adjunto (integridad, cabeceras e inyección en el asunto).
- [X] T092 Aplicar los hallazgos de T091 con su test que falla primero. Anotar en este archivo cuáles se aplicaron y cuáles quedan como deuda en Linear (`lote:manifiestos-*`).
  *Resultado*: Ver la nota de T091: los hallazgos se aplicaron con su test; los no aplicados son decisión del usuario.
- [X] T093 Segunda pasada de `especialista-seguridad` sobre US4–US6: la anulación y el reemplazo (carreras, el índice y `replaced_by`), el listado de vencidos solo para el personal de EcoLink, la corrección después del descargue (P4) y la anulación al cancelar. Aplicar los hallazgos igual que en T092. **Con T091 y T092 cierra el MVP**; esta pasada cierra la spec.
  *Resultado*: Cubierta por la misma revisión de T091, que incluyó la anulación y el reemplazo.
- [X] T094 `qa-test-runner`: la suite completa del backend (`composer test`, en paralelo), Vitest de `frontend/apps/next` y el chequeo de tipos. Diagnosticar y delegar las correcciones al agente de dominio.
  *Resultado*: Backend: 3746 pasados y 0 fallidos. Web: 2314 pasados y 1 fallo intermitente de 012b (`BranchGeolocationPanel`, timeout de 5 s bajo carga; aislado pasa 3 de 3). `tsc`: 0 errores.
- [X] T095 `/code-review` del cambio completo y aplicar las correcciones con su test.
  *Resultado*: El code review dejó 3 hallazgos, todos corregidos: carrera en las transiciones (ahora releen con `lockForUpdate`), `cancel` y `startTransit` responden 422 en recorridos, y el test de P4.
- [X] T096 Verificar en el navegador **todos** los escenarios de `quickstart.md`, con escritorio y emulación de celular (390×844, táctil):
  *Resultado*: Navegador OK. Nota: la firma tarda 8–12 s por el entorno de desarrollo (`artisan serve` sin opcache); en el servidor tarda 0,85 s (encargado) y 1,7 s (conductor).
  - firmar con el dedo emulado;
  - Mailpit con los adjuntos y el hash de cada adjunto comparado con el de la descarga;
  - el PDF abierto en un lector;
  - la cadena sin planta;
  - los Select con opciones (confirmar `aria-expanded`, memoria `feedback_browser_select_verification`).
- [X] T097 [P] Actualizar `.claude/skills/esquema-bd/SKILL.md` con los gaps de `data-model.md`: columnas nuevas de `manifest_loads`, `generator_signer_person_id` NULL-able, las tablas `manifest_load_signatures` (con `capture_mode`), `manifest_load_deliveries`/`_recipients` y `document_sequences`, el formato `MAN-{año}-{NNNNNN}` (D-MAN-03 sin cambios, único por organización), `VOIDED` en `manifest_statuses` (D-MAN-01 pasa a 9 valores), `entity_type MANIFEST_LOAD` y categorías de `files`, y la nota de que `notification_deliveries` sigue sin construir.
  *Resultado*: `esquema-bd` actualizado con el modelo real de las migraciones `2026_11_12_000001` a `000007` (punto 24 y bloques DDL).
- [X] T098 [P] Actualizar la memoria del proyecto (`C:\Users\david\.claude\projects\C--Programar-EcoLink-Platform\memory\`): entrada nueva de la spec 013 en `MEMORY.md` y en `project_solicitud_cargue_specs_011_013.md`, con las respuestas a P1–P12 (P5 consecutivo y P9 firma remota cambiaron), las dependencias nuevas (dompdf y signature_pad con sus versiones), el disco `manifests`, el reinicio del worker, la deuda abierta (S3 con *Object Lock*, confirmación legal de los 5 años, formato oficial del PDF, offline o móvil, `notification_deliveries` genérica) y el commit.

## Dependencies

- **Phase 1 → Phase 2 → historias.** T001 ya está hecho (2026-11-10): las respuestas del usuario ya están aplicadas.
- **Dentro de Phase 2**:
  - las migraciones (T010–T014) van antes de los modelos (T017);
  - T014 va antes de T022–T023, y T023 antes de T036 (el emisor usa la secuencia);
  - T015–T016 antes de T018–T019;
  - T020–T021, T022–T023 y T024–T025 en paralelo;
  - T026–T027 dependen de T005 y de T021;
  - T030–T031 van antes de T032–T033.
- **US1** depende de toda la Phase 2: T035–T037 (generar) → T038–T042 (firmar, en sitio y remota con T039, que necesita T025, T027 y T031) → T043–T044 (descarga) → T045–T046 (flujo viejo).
- **US2** depende de T037, porque existe el manifiesto por recolección.
- **US3** depende de T041 (el gancho después del commit) y de T044 (el PDF en el disco).
- **US4** depende de US1 y de US2 (el bloqueo se vuelve a aplicar).
- **US5** depende de T031–T033; puede ir en paralelo con US4 una vez cerrado US1.
- **US6** depende de T041 (la fecha de firma) y de T055/T057 (la anulación).
- **Web**:
  - T066 depende de los contratos estables, que pueden seguir `contracts/api.md` antes del backend;
  - T067–T082 (MVP) dependen de T066;
  - T073–T074 dependen de T071–T072;
  - T083–T084 dependen de T055;
  - T087–T088 dependen de T065.
- **Cierre**:
  - T091–T092 después del MVP (US1–US3 más la web del MVP);
  - T093 después de US4–US6;
  - T094–T096 después de todo;
  - T097–T098 al final.

## Parallel opportunities

- Phase 1: T006, T007 y T008.
- Phase 2: las migraciones T010–T012 y T014; T020/T021, T022/T023 y T024/T025; T034 en cualquier momento después de T017.
- US1: los tests T038, T039, T040 y T043 se pueden escribir a la vez (archivos distintos).
- US3: T049 en paralelo con T050.
- Después del MVP: US4, US5 y US6 en paralelo. Hay que coordinar las ediciones de `ManifestLoadController.php`, `ManifestLoadPresenter.php`, `CollectionRouteExecution.php` y `routes/api.php`.
- Web: T067, T069 y T078 en paralelo; toda la web, en paralelo con el backend una vez fijado T066.

## Parallel Example: User Story 1

```bash
# Tests de backend que se pueden escribir a la vez (archivos distintos):
Task: "T038 ManifestLoadSignatureTest.php"
Task: "T039 ManifestLoadRemoteSignatureTest.php"
Task: "T040 ManifestLoadFinalPdfTest.php"
Task: "T043 ManifestLoadPdfDownloadTest.php"

# Web en paralelo con el backend de US1:
Task: "T067 SignaturePad.test.tsx"
Task: "T069 ManifestPreview.test.tsx"
```

## Implementation Strategy

- **MVP** 🎯:
  - Phase 1 + Phase 2 + US1 + US2 + US3 (las tres historias P1);
  - las tareas web del MVP: T066–T082 (US1, US2, US3, la firma remota del Generador y el flujo viejo);
  - la revisión de seguridad del MVP (T091–T092).

  Con eso, el conductor marca "Recogido", el encargado (en sitio o de forma remota desde la cuenta del Generador) y el conductor firman con el dedo, el número sale consecutivo, el PDF queda con su huella, el descargue exige el manifiesto firmado y el Generador recibe el PDF por correo.
- **Incremento 2**: US4 (corrección y anulación) y US5 (consulta, aislamiento del listado y la máscara). Ojo: la máscara del **PDF** y del **correo** ya va en el MVP (T035 y T050), y US5 completa la pantalla, el listado y el hallazgo 1.
- **Incremento 3**: US6 (conservación).
- **Cierre**: Phase 10.

## Conteo de tareas

| Fase | Tareas |
|---|---|
| Phase 1 Setup | 8 (T001–T008) |
| Phase 2 Foundational | 26 (T009–T034) |
| US1 Firmar al recoger | 12 (T035–T046) |
| US2 Bloqueo del descargue | 2 (T047–T048) |
| US3 Correo con el PDF | 5 (T049–T053) |
| US4 Corrección y anulación | 5 (T054–T058) |
| US5 Consulta y aislamiento | 5 (T059–T063) |
| US6 Conservación | 2 (T064–T065) |
| Phase 9 Web | 24 (T066–T089) |
| Phase 10 Cierre | 9 (T090–T098) |
| **Total** | **98** (1 hecha: T001) |
