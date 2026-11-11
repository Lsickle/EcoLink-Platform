# Research: Spec 013 — Manifiesto de cargue en PDF firmado por el Generador

Verificado sobre el código y el contenedor local el 2026-11-10. Las referencias `archivo:línea` son aproximadas. Las decisiones del usuario de `spec.md` (1 a 7 y FR-006) no se reabren. Lo que es negocio o se desvía de la spec está en `plan.md`, "Para el usuario" (P1–P12), con su propuesta por defecto.

## Línea base verificada

- **`manifest_loads`** (`2026_07_20_000020`):
  - uno activo por programación: `manifest_loads_active_unique (transport_schedule_id) WHERE is_active AND deleted_at IS NULL` (`2026_07_20_000022`);
  - `is_active` se apaga solo al pasar a `CANCELLED` (`ManifestLoadWorkflowService:76`);
  - `generator_signer_person_id` y `driver_signer_person_id` son NOT NULL y apuntan a `people` con restrict;
  - `generator_signed_at`/`driver_signed_at` son solo fechas;
  - `pdf_file_id` existe y no se usa;
  - `UNIQUE(tenant_organization_id, manifest_number)` (D-MAN-03), con número `MAN-{org}-{8 caracteres al azar}` (`ManifestLoadController:380`); con P5 pasa a consecutivo (R8);
  - columnas offline `sync_status`, `device_captured_at` y `offline_integrity_hash`, sin uso.
- **`manifest_load_items`**: `transport_schedule_item_id` (nullOnDelete), `declared_quantity`, `unit_of_measure` varchar (código de la unidad, no FK), `actual_weight_kg`/`actual_volume_m3` y `approved_treatment_id`. Hoy `store()` copia `scheduled_quantity` a `declared_quantity`.
- **Estados** (`ManifestStatusSeeder`): `DRAFT, GENERATED, PARTIALLY_SIGNED, SIGNED, IN_TRANSIT, RECEIVED, CLOSED (final), CANCELLED (final)`. No hay "Anulado".
- **Workflow `MANIFEST_LOAD`** (`ManifestLoadWorkflowSeeder`):
  - `DRAFT→GENERATED` y `SIGNED→IN_TRANSIT` con el rol **LOGÍSTICA**;
  - `GENERATED→PARTIALLY_SIGNED` y `PARTIALLY_SIGNED→SIGNED` automáticas y sin rol;
  - `GENERATED|PARTIALLY_SIGNED→CANCELLED` con LOGÍSTICA.

  `ManifestLoadWorkflowService::transition()` no tiene `authorizeActor`, a diferencia de `TransportScheduleWorkflowService::transition(..., bool $authorizeActor = true)`.
- **Firma hoy** (`ManifestLoadSignatureService`): `signer_type` GENERATOR o DRIVER y solo `forceFill(signed_at = now())`. Firmar como GENERATOR exige pertenecer a la **organización Generadora**; como DRIVER, a la transportadora. Con P9 se conserva la firma remota del Generador, ahora con trazo (R3.6).
- **Política** (`ManifestLoadPolicy`, `ManifestLoad::isAccessibleBy()`): ven el manifiesto `carrier_organization_id`, la organización dueña de `generator_branch_id` y el personal de EcoLink. **No** lo ven la planta ni el Gestor de la cadena.
- **`show()`** carga `items.approvedTreatment` completo. La aprobación tiene `organization_id` (el Gestor que evaluó) y `branch_treatment_id` (la sede de tratamiento): en la cadena revelaría al Gestor o a la planta al Generador (hallazgo 1 del plan).
- **`files`**:
  - polimórfico manual mediante `File::ENTITY_MODELS`, hoy con `WASTE` y `MANIFEST_UNLOAD`;
  - `FileController` delega la autorización en la política de la entidad dueña (`Gate::authorize('view'|'update')`);
  - `destroy()` hace soft delete;
  - el disco sale de `config('filesystems.default')` (`local`, raíz `storage/app/private`) y se guarda en `storage_provider`;
  - `file_hash_sha256` ya no es UNIQUE (`2026_09_28_000004`);
  - `expires_at` existe y no se usa;
  - `ManifestLoadPolicy` no tiene `update()`.
- **Ejecución** (`CollectionRouteExecution`):
  - `collect()` exige la cantidad real de **todos** los ítems activos (`min:0`), guarda `actual_quantity`/`actual_weight_kg`/`actual_volume_m3`, pasa la programación a `FIN` y marca la parada `COLLECTED`;
  - `unload()` solo exige que las recolecciones asignadas estén resueltas;
  - no hay forma de **corregir** una parada ya `COLLECTED`;
  - todo va en una transacción, con `lockForUpdate` y `expected_version`.
- **Cancelación**: un recorrido solo se cancela en `BOR` o `CONF` (`CollectionRouteLifecycle:190`), y una recolección quitada En ruta solo si no está resuelta (`:261`). Por eso en el flujo con recorrido **no hay manifiestos que anular al cancelar**: nacen en "Recogido". FR-012 aplica al flujo viejo (`TransportScheduleController::cancel()` de una programación con manifiesto) y como defensa si cambian esas reglas.
- **Correo**:
  - plantilla EcoLink 360 (`MailBlock::details/note/bullets`);
  - registro de entregas con patrón probado en la spec 010: `plant_reception_schedule_notifications` + `..._recipients` (`QUEUED/SENT/FAILED`, `error` con un código genérico), el listener `MarkReceptionScheduleRecipientSent` (`NotificationSent`) y `failed()` en la notificación;
  - el despacho va en `DB::afterCommit` con `AnonymousNotifiable::route('mail', ...)`.

  No hay ningún correo con adjunto. `notification_deliveries` figura en `esquema-bd` (punto 82) pero **no está construida**. En desarrollo, `MAIL_MAILER=smtp` apunta a `mailpit:1025` (`.env`); el `.env.example` dice `log`. El worker es `laravel.queue` con `--queue=geo-routing,geo-geocode,default --tries=3 --backoff=3`.
- **Contactos**: `GET organizations/contacts/search?transport_schedule_id=&q=` ya busca solo los contactos activos de la organización Generadora de esa programación (`OrganizationController:846`), y lo usa `ContactSearchSelect` en el flujo viejo. Se reutiliza.
- **Conductor**: `transport_personnel.person_id` es 1:1 con `people` (`document_type`, `document_number` UNIQUE NOT NULL, `full_name`, `email` NULL).
- **Contenedor**: PHP 8.4.23 con `gd` (soporte PNG), `imagick`, `dom`, `mbstring` y `zlib`. No hay dompdf instalado.
- **Frontend**:
  - `manifest-loads/` (listado y detalle con "Firmar como…" sin dibujo);
  - `StopExecutionDialog.tsx` (Recogido / No recogido), que termina con `onDone(route)`;
  - `TransportScheduleDetailScreen` crea el manifiesto a mano con `ContactSearchSelect`;
  - `signature_pad` no está instalado.

## R1. PDF: cuándo se genera, determinismo y huellas

**Decisión**:
1. **El PDF se genera una sola vez**: sincrónicamente, en la transacción que guarda la **segunda firma** (la del conductor). El manifiesto llega a `SIGNED` solo si el PDF quedó escrito en el disco y registrado en `files`. Se garantiza en el servicio, con un CHECK de apoyo `document_hash IS NULL OR pdf_file_id IS NOT NULL` (data-model). Si algo falla, la transacción se revierte y se borra el archivo escrito (mismo patrón que `FileController::store()`), así que la firma del conductor no queda a medias. Después, el PDF no se vuelve a generar nunca (FR-008, FR-010, RN-MAN-019).
2. **Antes de las firmas no hay PDF**. La pantalla de firma y el detalle muestran una **vista previa HTML** (`ManifestPreview`, React) armada con la misma instantánea (`content_snapshot`) que alimenta la plantilla. Así no quedan borradores en PDF guardados ni sirviendo como "el documento", y no se gasta tiempo de dompdf en cada apertura.
3. **Instantánea**: al generar el manifiesto se congela en `manifest_loads.content_snapshot` (JSONB) **exactamente lo que se imprimirá**:
   - número;
   - Generador (razón social, NIT) y sede (nombre, dirección, municipio);
   - transportador (razón social, NIT), placa, y nombre y documento del conductor;
   - planta (nombre y dirección) **solo en el flujo directo**; si no, `null` y `plant_masked: true` (R7);
   - líneas (número, residuo, código, corriente Y/A y peligrosidad cuando aplican, cantidad real con 3 decimales, unidad, kg y m³ reales);
   - fecha y hora de la recolección (`executed_at` de la parada o `load_date` en el flujo viejo) y zona horaria;
   - `template_version`.

   Lo que cambie después en los catálogos no altera el manifiesto (FR-010).
4. **Dos huellas** (un PDF no puede contener el hash de sus propios bytes):
   - **`content_hash`** = SHA-256 del JSON canónico de la instantánea. Se calcula al generar. Cada firma guarda el `signed_content_hash` que vio; al firmar se compara con el vigente, y si no coincide se responde 409, porque el contenido cambió.
   - **`document_hash`** = SHA-256 del JSON canónico de `{ content_hash, signatures: [ { role, signer_name, signer_document_type, signer_document_number, registered_contact, signed_at (UTC), image_sha256, capture_mode, remote_recorded_by (nombre del usuario si `REMOTE`, si no `null`) } ] }` (P9), ordenado por rol (encargado, conductor). **Es la huella impresa en el PDF** ("Huella del documento"), en grupos de 8 hexadecimales, al pie de cada página y en el bloque de firmas.
   - **`files.file_hash_sha256`** = SHA-256 de los bytes del PDF guardado. Se muestra en el detalle ("Huella del archivo") y en el correo. Las descargas sirven esos bytes, así que dos descargas dan el mismo hash (SC-003).
   - La firma "con una huella del PDF" de la decisión 1 se implementa como el `signed_content_hash` de cada firma, que es la huella del contenido firmado, más el `document_hash` final: no existe un PDF cuando firma el encargado.
5. **JSON canónico** (`ManifestLoadCanonical`): claves ordenadas de forma recursiva; `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`; números como cadenas con escala fija (cantidades `"120.000"`); fechas en UTC `Y-m-d\TH:i:s\Z`; `null` explícito. Un test unitario fija los vectores para que la huella no cambie entre versiones de PHP.
6. **El determinismo del PDF no hace falta**: dompdf mete `CreationDate` e IDs en cada salida, pero como se guarda una vez y no se regenera, eso no importa. Lo verificable es `document_hash`, que se puede recalcular desde la base de datos.

**Alternativas**:
- Borrador en PDF al generar y PDF final al firmar: duplica archivos y confunde cuál vale.
- Generar el PDF en un job: deja "Firmado sin PDF" durante segundos o, si falla, sin límite (incumple SC-003).
- Huella impresa del archivo: imposible.

### R1.4 Configuración endurecida de dompdf (aprobada 2026-11-10)

- `composer require barryvdh/laravel-dompdf:3.1.2 dompdf/dompdf:^3.1.6`. Hay que verificar en `composer.lock` que `dompdf/dompdf` resolvió una versión ≥ 3.1.6, la que trae los parches de los CVE de julio de 2026.
- Se publica `config/dompdf.php` con:
  - `enable_php = false`, `enable_remote = false`, `enable_javascript = false`;
  - `chroot = [resource_path('pdf')]`;
  - `allowed_protocols` solo con `data://` y `file://`;
  - `default_font = 'DejaVu Sans'` y `enable_font_subsetting = true`;
  - `font_dir`/`font_cache = storage_path('fonts')` (escribible);
  - `temp_dir = storage_path('app/dompdf-tmp')`;
  - `show_warnings = false`, `is_html5_parser_enabled = true`, `dpi = 96`, `default_paper_size = 'letter'`.
- **Plantilla** `resources/views/pdf/manifest-load.blade.php` (v1):
  - CSS 2.1 en línea, tablas con `<thead>` (se repite en cada página), sin flex ni grid;
  - el logo es un PNG en `resources/pdf/` cargado por `file://` dentro del chroot;
  - todo texto pasa por `{{ }}`; las únicas salidas sin escapar son los data-URI que arma el servidor desde bytes PNG recodificados (R3.2);
  - el pie de página va con `@page` y `position: fixed`.
- **Riesgo por verificar en Setup**: que dompdf cargue DejaVu Sans desde su `lib/fonts` con el chroot limitado a `resources/pdf`. Si las fuentes no pasan por la validación del chroot, se agrega `font_dir` al chroot o se copian las fuentes a `resources/pdf/fonts`. Se cubre con un test de humo (T004).

## R2. Generación automática al marcar "Recogido" (FR-001, FR-002, FR-003)

1. **Dónde**: `CollectionRouteExecution::collect()`, en la misma transacción y después de guardar las cantidades reales y pasar la programación a `FIN`, llama a `ManifestLoadIssuer::issueForCollection(TransportSchedule, TransportRouteStop, User)`. Esto:
   - valida que haya al menos una línea con `actual_quantity > 0`; si todas son 0, responde 422: "Si no se recogió nada, márquela No recogido" (edge case de la spec);
   - crea el `manifest_load` con el número y los datos derivados de la programación, como hoy, con `generator_signer_person_id = NULL` (data-model);
   - crea una `manifest_load_item` por ítem con cantidad real mayor que 0: `declared_quantity = actual_quantity`, `unit_of_measure` = código de la unidad, `actual_weight_kg` y `actual_volume_m3`, y `transport_schedule_item_id`;
   - arma `content_snapshot` y `content_hash`;
   - pasa `DRAFT → GENERATED` con `authorizeActor: false`. La 012 deja ejecutar a ADMINISTRADOR y LOGÍSTICA, y la arista sembrada exige LOGÍSTICA; el permiso ya lo validó la política del recorrido (hallazgo 2). Esto deja su `WorkflowLog`.

   La respuesta de `collect` incluye `manifest_load: { id, manifest_number, status }` en la parada para que la web abra la firma.
2. **`ManifestLoadWorkflowService::transition(..., bool $authorizeActor = true)`**: mismo contrato que `TransportScheduleWorkflowService`. Solo los servicios (emisor, firmas, anulación) lo usan con `false`.
3. **Flujo viejo (FR-003)**: `ManifestLoadController::store()` se conserva para programaciones **sin** recorrido.
   - Responde 422 si la programación está en una parada de un recorrido `TRIP`: "El manifiesto de esta recolección se genera al marcarla Recogido".
   - `generator_signer_person_id` deja de pedirse (el encargado se elige al firmar).
   - Usa las cantidades **programadas** (P12).
   - `generate()` arma la instantánea y el `content_hash` al pasar a `GENERATED`.
   - Firma, PDF, correo y conservación son los mismos que en el flujo con recorrido.
4. **Anulación y reemplazo (FR-011, RN-195; P2, P3, P4)**:
   - Hay un endpoint nuevo, `POST /collection-routes/{route}/stops/{stop}/correct-quantities`, con `expected_version`, `items[]`, `reason` (obligatorio) y `confirm_void: true` (obligatorio si el manifiesto vigente tiene al menos una firma; si falta, responde 422 `CONFIRM_VOID_REQUIRED` y la web muestra la confirmación).
   - Solo se puede con el recorrido `EJEC`, la parada `COLLECTED` y su descargue todavía `PENDING` (P4).
   - En una transacción:
     1. actualiza las cantidades reales (con la misma conversión que `collect`) y los totales;
     2. `ManifestLoadIssuer::voidAndReplace()` pasa el manifiesto vigente a `VOIDED` con `void_reason`, `voided_at` y `voided_by`, y con `is_active = false`, lo que **libera** `manifest_loads_active_unique`;
     3. genera el nuevo con `issueForCollection()`;
     4. llena `replaced_by_manifest_load_id` en el anterior.
   - El anulado conserva su PDF, sus firmas y sus envíos, y no se vuelve a enviar.
5. **Índice** `manifest_loads_active_unique`: no cambia. `VOIDED` y `CANCELLED` apagan `is_active`. La carrera "dos `collect` o dos `correct` a la vez" ya la cubre el `lockForUpdate` del recorrido, y el índice queda como red, traducida a 409.
6. **Cancelación con manifiesto (FR-012)**: `TransportScheduleWorkflowService`, al llegar a `CANC`, anula el manifiesto activo de esa programación, si existe: `VOIDED` con el motivo "Recolección cancelada". Cubre el flujo viejo y cualquier ruta futura.

## R3. Firmas (FR-004 a FR-007, FR-020; RN-MAN-013, RN-MAN-016, RN-MAN-017)

1. **Tabla `manifest_load_signatures`** (data-model): una fila por rol (`GENERATOR_REPRESENTATIVE` | `DRIVER`), con UNIQUE `(manifest_load_id, signer_role)` y solo inserción (trigger). Guarda:
   - `person_id`, o nombre y documento libres con `is_registered_contact = false` (FR-006, "no registrado como contacto"; no se crea un contacto);
   - `signature_file_id` y `signature_sha256`;
   - `signed_content_hash`;
   - `signed_at`, la hora del **servidor** (`now()`), sin aceptar ninguna hora del cliente (RN-MAN-016);
   - `recorded_by` y `recorded_by_organization_id`;
   - `capture_mode` (`ON_SITE` | `REMOTE`, P9);
   - `ip_address` y `user_agent` (P10).

   Las columnas `generator_signed_at`/`driver_signed_at` y `generator_signer_person_id` se siguen llenando como caché para el listado y la compatibilidad.
2. **Validación del PNG** (`SignatureImageValidator`):
   - llega como `data:image/png;base64,...` y la cadena no pasa de 400.000 caracteres;
   - el decodificado no pasa de 256 KB;
   - la firma `\x89PNG\r\n\x1a\n` y `getimagesizefromstring()` dan `IMAGETYPE_PNG`;
   - mide entre 300×100 y 3000×1200 px (el lienzo es de unos 600×200 CSS por un `devicePixelRatio` de hasta 3);
   - se **recodifica** con GD (`imagecreatefromstring` → `imagepng` sobre un lienzo nuevo con alfa). Eso descarta *chunks* y metadatos, y neutraliza archivos políglotas: los bytes guardados y los del PDF son los recodificados;
   - **no está vacía**: los píxeles con alfa menor que 100 y no blancos suman al menos el 0,2 % del área y como mínimo 150 px, y el rectángulo que los contiene mide al menos 40×15 px. Rechaza el lienzo vacío o un punto aislado (FR-007).

   Los errores son 422 en `signature_png`, con un mensaje en español que dice qué falta. **Nunca** se acepta SVG ni HTML.
3. **Encargado (FR-006)**:
   - con `person_id`: debe ser un contacto activo de la organización Generadora de la sede, con el mismo chequeo que `assertPersonBelongsToOrganization()`. El nombre y el documento se copian de `people` en ese momento;
   - sin `person_id`: `signer_name` (de 3 a 200 caracteres), `signer_document_type` (la lista que ya usa `people.document_type`) y `signer_document_number` (de 3 a 20, alfanumérico, sin espacios), y queda `is_registered_contact = false`.

   Faltan datos → 422 con el campo (FR-007).
4. **Conductor**: el nombre y el documento salen de `transport_personnel.person` del manifiesto (supuesto de la spec). Solo se envía el trazo.
5. **Orden (FR-005)**: si llega la firma `DRIVER` sin la del encargado, responde 422: "Primero firma el encargado del Generador". Un rol ya firmado → 422. `GENERATED → PARTIALLY_SIGNED` en la primera firma; en la segunda, `PARTIALLY_SIGNED → SIGNED` y, en la misma transacción, `document_hash`, el PDF (R1), `signed_at`, `retention_until` (R6) y luego el envío (R5, después del commit).
6. **Quién registra (FR-020, P9; decisión del usuario 2026-11-10: se mantiene la firma remota)**. El chequeo vive en `ManifestLoadPolicy::recordSignature(User, ManifestLoad, string $role)`, que recibe el rol que se quiere firmar:
   - **En sitio** (`capture_mode = ON_SITE`): usuarios con `manifest_loads.sign` de la organización que programa (`carrier_organization_id`) y el personal de EcoLink. Registran los dos roles. Se registra `recorded_by` (edge case "el conductor no es usuario").
   - **Remota** (`capture_mode = REMOTE`): usuarios con `manifest_loads.sign` de la organización dueña de `generator_branch_id`, **solo** para `GENERATOR_REPRESENTATIVE`. Para `DRIVER` → 403. Cualquier otra organización (otro Generador, la planta, el Gestor de la cadena) → 403.
   - **El modo lo deduce el servidor** por la organización del actor; el cliente no lo envía. Si el actor es de la organización transportadora, la firma es `ON_SITE` aunque esa organización también sea la Generadora (autotransporte, spec 009). Así, un usuario del Generador no puede presentarse como firma en sitio.
   - **Datos del encargado remoto**: la web precarga el nombre y el documento de `users.person_id`. Si no los cambia, envía `person_id` = la persona del usuario; el servidor la acepta si es la persona del propio actor **o** un contacto activo del Generador (amplía el chequeo de R3.3). Si los ajusta, se envían como texto libre y queda `is_registered_contact = false`. Un `person_id` ajeno (de otro usuario no contacto, o de otra organización) → 422.
   - **Vista previa**: el Generador recibe `preview` (la instantánea, ya enmascarada fuera del flujo directo, R7.3) cuando `next_signer = GENERATOR_REPRESENTATIVE` y puede firmar, y firma contra su `content_hash` igual que en sitio.
   - **Evidencia**: la firma remota guarda IP y user agent del dispositivo del usuario (P10). `capture_mode` entra en el JSON canónico y, por tanto, en `document_hash`; el PDF muestra "Firma remota" y el usuario que la registró junto a la firma del encargado.
   - El permiso `manifest_loads.sign` ya existe; hay que confirmar en el seeder de roles qué roles del Generador lo tienen (`tasks.md`, T030).
7. **Concurrencia**: `manifest_loads.version` (data-model). La firma envía `expected_version`; con `lockForUpdate` se compara y, si no coincide, responde **409** `{ message, manifest_load }`, con el mismo patrón y la misma clase `ConflictError` en la web que en las specs 009 a 012. Una firma interrumpida deja `PARTIALLY_SIGNED` y se retoma (edge case). Una firma remota del encargado y una en sitio que llegan a la vez se resuelven igual: la primera gana y la segunda recibe 409, o 422 "Este rol ya firmó" si ya traía la versión nueva; el UNIQUE `(manifest_load_id, signer_role)` es la última defensa.
8. **Límite de peticiones**: `throttle:manifest-signatures`, 20 por minuto por usuario.

## R4. Bloqueo de RN-193 en el descargue (FR-014, FR-015)

- En `CollectionRouteExecution::unload()`, después del chequeo de recolecciones sin resolver, se buscan las recolecciones `COLLECTED` con `unload_stop_id = $stop->id` cuya programación no tiene un manifiesto activo en `SIGNED` o `IN_TRANSIT` (P11). Si hay alguna, responde 422 con:
  - `errors.manifests`: un mensaje legible, "Falta el manifiesto firmado de: parada 2 (Clínica Norte, Sede Calle 80, MAN-2026-000123, Parcialmente firmado); parada 5 (…, sin manifiesto)";
  - `missing_manifests: [{ stop_id, stop_sequence, generator, branch, manifest_load_id|null, manifest_number|null, status|null }]` para que la web enlace cada una.
- `NOT_COLLECTED` y `CANCELLED` no se exigen (US2-3). "Recogido" sigue siendo posible sin firma (FR-015).
- Logística ve los nombres: es la organización que programa.

## R5. Correo con el PDF adjunto (FR-016, FR-017; RN-180, RN-MAN-021)

1. **Tablas** `manifest_load_deliveries` (un envío: `kind` `INITIAL` | `RESEND`, `requested_by`, `requested_at`) y `manifest_load_delivery_recipients` (`email`, `user_id`, `person_id`, `source` `SIGNER` | `GENERATOR_LOGISTICA` | `GENERATOR_ADMIN` | `MANUAL`, `status` `QUEUED` | `SENT` | `FAILED` | `NO_EMAIL`, `sent_at`, `failed_at`, `error` con un código genérico). Es el mismo patrón que la spec 010: UNIQUE `(delivery_id, lower(email))` cuando hay correo y FK restrict a `manifest_loads`.
2. **Destinatarios** (`ManifestLoadDeliveryService::recipientsFor()`):
   - el encargado que firmó: `people.email` si es contacto registrado y tiene correo; si no, una fila `NO_EMAIL` con su nombre (US3-2, P8);
   - los usuarios **activos** de la organización Generadora con rol `LOGÍSTICA` o `ADMINISTRADOR`;
   - sin repetidos (en minúsculas) y sin correos de relleno (`sin-correo.invalid`, como en la spec 012).
3. **Envío**: `ManifestLoadSignedNotification implements ShouldQueue`, uno por destinatario, despachado con `DB::afterCommit()`.
   - Si falla al encolar, el destinatario queda `FAILED` con `QUEUE_UNAVAILABLE`.
   - Con `tries = 3` y `backoff = [60, 300]`, al agotar los reintentos `failed()` lo marca `FAILED`.
   - El listener `MarkManifestLoadRecipientSent` (`NotificationSent`) lo marca `SENT` (US3-3).
4. **Adjunto**: `->attach(Attachment::fromStorageDisk($file->storage_provider, $file->storage_path)->as("{$number}.pdf")->withMime('application/pdf'))`. Los bytes se leen **al enviar** y no viajan serializados en la cola, que es la tabla `jobs`. Antes de adjuntar, el job verifica `hash('sha256', bytes) === files.file_hash_sha256`; si no coincide, marca `FAILED` con `INTEGRITY_MISMATCH`, llama a `report()` y no envía.
5. **Contenido** (plantilla EcoLink 360): asunto "Manifiesto de cargue firmado — {número}"; `MailBlock::details` con número, Generador, sede, fecha de la recolección y huella del archivo; una nota que explica que el PDF adjunto es el documento firmado; y el botón "Ver el manifiesto". Lo que escribe otra organización pasa por `MailBlock`/`escapeMarkdown`. En la cadena y la delegada no aparece la planta (R7).
6. **Reenvío (FR-017, P7)**: `POST /manifest-loads/{id}/deliveries` con `recipient_id` opcional.
   - Sin `recipient_id`, recalcula los destinatarios actuales y crea un envío `RESEND`.
   - Con él, reenvía solo a esa dirección.
   - Solo se puede con `SIGNED` (o `IN_TRANSIT`/`VOIDED`, que conservan su PDF). Si no, responde 422.
   - Política `resend`: el transportador con `manifest_loads.update` y el personal de EcoLink. Límite: `throttle:manifest-resend`, 6 por minuto.
7. **Desarrollo**: `MAIL_MAILER=smtp` a `mailpit:1025` (ya en `.env`). El `.env.example` se corrige para documentar Mailpit con Sail. Hay que reiniciar `laravel.queue` después del cambio.

## R6. Conservación (FR-021, FR-022; RN-MAN-019, RN-MAN-022; SC-006)

- La columna `manifest_loads.retention_until date` se fija al firmar: la fecha de firma en America/Bogota más 5 años. Para los anulados sin firma completa, la anulación más 5 años (P6).
- El estado es **derivado**: `retention_expired = retention_until < hoy` (America/Bogota). No hay estado de workflow ni job.
- La API devuelve `retention: { until, expired }` y la web muestra el distintivo "Conservación vencida". El PDF sigue descargable.
- **No se usa `files.expires_at`**: en un repositorio documental "expira" suele leerse como "se puede purgar", y un proceso futuro de limpieza sobre `files` borraría evidencia legal. La conservación es una regla del manifiesto, no del archivo.
- **Nunca se borra**:
  - no hay endpoint de borrado de manifiestos;
  - `FileController::store()` y `destroy()` rechazan `MANIFEST_LOAD`: no hay categorías subibles y se responde 422 "Los archivos del manifiesto no se pueden borrar";
  - triggers en la base de datos impiden `UPDATE` y `DELETE` en `manifest_load_signatures`, y cambiar `pdf_file_id`, `document_hash`, `content_hash` o `content_snapshot` una vez fijados (data-model).
- **Listado** `GET /manifest-loads/retention-expired`, solo para el personal de EcoLink (403 para el resto), paginado y ordenado por `retention_until`, con filtros por organización y año (FR-022). Usa el índice parcial `(retention_until) WHERE pdf_file_id IS NOT NULL`.
- **S3 a futuro**: bucket con versionado y *Object Lock* en modo *compliance*, de 5 años desde la carga. Se anota como deuda de infraestructura, no se hace aquí.

## R7. Acceso y máscara D9/D10 (FR-018, FR-019; SC-005)

1. **`ManifestLoad::isAccessibleBy()`** se amplía. Puede ver:
   - el personal de EcoLink;
   - `carrier_organization_id` (la organización que programa);
   - la organización dueña de `generator_branch_id` (el Generador);
   - la **planta receptora**, es decir, la organización dueña de `transport_schedule.destination_branch_id` (en recorridos, la planta del descargue asignado; research R1 de la 012);
   - el **Gestor de la cadena**, solo si `wasteServiceRequest.flow_type = CHAIN` y `gestor_organization_id` es su organización. Es el mismo criterio que `CollectionRoutePolicy::viewAsChainGestor`, y en la delegada nunca lo ve.

   Ningún otro Generador entra, aunque sea del mismo recorrido. `index()` aplica la misma regla en SQL con `whereExists` por organización.
2. **Presenter** (`ManifestLoadPresenter::for(ManifestLoad, User)`): arma la respuesta campo por campo; no usa `makeHidden`. Mismo criterio que `CollectionRouteReadOnlyView` (012, R3).
   - **Generador fuera del flujo directo** (`flow_type <> DIRECT`, o desconocido: falla cerrado): sin `destination_plant`, sin `approved_treatment` y sin `transport_schedule.destination_branch_id`.
   - **Generador en el flujo directo**: con la planta.
   - **Transportador, planta, Gestor de la cadena y personal de EcoLink**: con la planta.
   - IP y user agent de las firmas: solo el personal de EcoLink (P10). Las imágenes de firma no se exponen nunca por la API; solo van dentro del PDF.
   - Se retira `items.approvedTreatment` de la respuesta (hallazgo 1).
3. **PDF único (P1)**: hay **un solo PDF**. Cuando el flujo no es directo, la instantánea guarda `destination_plant = null` y `plant_masked = true`, y el PDF dice "Planta de destino: asignada por el transportador".
   - **Razón**: es un documento legal único con una sola huella. Dos PDF con contenidos distintos harían dudar de cuál es el original. En la cadena y la delegada el Generador contrata con el Subgestor, que es el transportador que aparece en el documento, y la trazabilidad hacia la planta queda en la Solicitud de Descargue y el manifiesto de descargue.
   - Que el documento no lleve el destino es una **decisión de negocio** con posible efecto regulatorio (RESPEL). Por eso va a "Para el usuario", con esta propuesta por defecto.
4. **Archivos**: `File::ENTITY_MODELS['MANIFEST_LOAD'] = ManifestLoad::class`.
   - `GET /files/{id}` y `/download` resuelven la entidad y aplican `ManifestLoadPolicy::view`.
   - Solo la categoría `MANIFEST_PDF` es descargable. `SIGNATURE` responde 403 (la imagen de una firma es un dato personal sensible y solo vive dentro del PDF).
   - La descarga del manifiesto tiene su propio endpoint, `GET /manifest-loads/{id}/pdf`, con `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff` y `Cache-Control: private, no-store`, y deja un `SecurityLog` `MANIFEST_LOAD_PDF_DOWNLOADED`.

## R8. Numeración (P5)

**Decisión del usuario (2026-11-10, P5)**: el número pasa a ser **consecutivo** `MAN-{año}-{000123}` por organización transportadora y por año. Detalle completo en `plan.md`, "Decisiones del usuario sobre P1–P12".

1. **Mecanismo**: tabla `document_sequences (organization_id, sequence_code, year, last_value)` (data-model) y un servicio `DocumentSequence::next(int $organizationId, string $code, int $year): int` que ejecuta, **dentro de la transacción que crea el manifiesto**:
   ```sql
   INSERT INTO document_sequences (organization_id, sequence_code, year, last_value, created_at, updated_at)
   VALUES (:org, 'MANIFEST_LOAD', :year, 1, now(), now())
   ON CONFLICT (organization_id, sequence_code, year)
   DO UPDATE SET last_value = document_sequences.last_value + 1, updated_at = now()
   RETURNING last_value;
   ```
   - El `UPSERT` toma el bloqueo de la fila hasta el commit: dos transacciones concurrentes de la misma organización y año se serializan y reciben valores distintos. El primer manifiesto del año crea la fila sin carrera, porque `ON CONFLICT` resuelve la inserción simultánea.
   - Si la transacción se revierte (por ejemplo, falla `collect`), el incremento también: la secuencia no deja huecos por errores.
   - Se descartan `MAX(manifest_number) + 1` (dos lecturas iguales chocan con el UNIQUE) y una `SEQUENCE` de PostgreSQL por organización (no se reinicia por año sin DDL y deja huecos al revertir).
   - Contención: el bloqueo dura lo que la transacción de `collect` o de `store`, que no incluye dompdf (el PDF se genera en la segunda firma). Es aceptable para el volumen de una organización.
2. **Formato**: `sprintf('MAN-%d-%06d', $year, $value)`. Más de 999.999 en un año crece a 7 dígitos.
3. **Año**: el de la creación del registro del manifiesto (`ManifestLoadIssuer`, al marcar "Recogido" o al crear el borrador del flujo viejo), calculado con `now()->setTimezone($carrier->timezone)` (`organizations.timezone`, por defecto America/Bogota). Se prueba en el borde del 31-12/1-1.
4. **Reinicio**: cada año empieza en `000001` (una fila por año). *Propuesta; confirmar con el usuario.*
5. **Reemplazo**: el manifiesto nuevo de una corrección toma el siguiente número de la secuencia (del año en que se genera el reemplazo) y se enlaza con `replaced_by_manifest_load_id`, sin sufijos `-v2`.
6. **Existentes y D-MAN-03**: los manifiestos que ya existen conservan su número aleatorio `MAN-{org}-{8}` y no se tocan. `UNIQUE (tenant_organization_id, manifest_number)` (D-MAN-03) no cambia y sigue siendo la última defensa. El número nuevo **no es único globalmente**: dos transportadores pueden tener `MAN-2026-000001`, así que el listado del personal de EcoLink, el correo y el PDF lo muestran junto al transportador. No hay choque con los aleatorios viejos (segmentos de distinta forma).
7. La generación se mueve a `ManifestLoadIssuer::generateManifestNumber()` para que el flujo viejo y el automático usen la misma. `generateManifestNumber()` del controlador se elimina. Los demás códigos (`PRG-`, `RUTA-`, `SOL-`, `SR-`) no cambian.

## R9. Almacenamiento

- El disco nuevo `manifests` en `config/filesystems.php` se toma de `MANIFEST_DISK` (por defecto `local`, raíz `storage/app/private`). En producción será `s3` con un bucket privado. Todo pasa por `Storage::disk(config('filesystems.manifests_disk'))` y se guarda en `files.storage_provider`, como hoy (cambiar a S3 es solo configuración).
- Las rutas las genera siempre el servidor:
  - `manifests/{carrier_org}/{yyyy}/{manifest_uuid}/manifiesto-{uuid}.pdf`;
  - `manifests/{carrier_org}/{yyyy}/{manifest_uuid}/firma-{role}-{uuid}.png`.

  `original_filename = "{manifest_number}.pdf"` y `visibility_level = INTERNAL`.
- `files.entity_type = 'MANIFEST_LOAD'`; `file_category`: `MANIFEST_PDF` | `SIGNATURE`; `metadata`: `{ template_version, document_hash, content_hash }` en el PDF y `{ signer_role }` en las firmas.
- `version_number`: 1. La versión de RN-MAN-012 se lleva por el manifiesto (anulado → reemplazo), no por el archivo.

## R10. Web

- **`signature_pad@5.1.4` exacta** (`yarn add -E` en `frontend/apps/next`). Se envuelve en `SignaturePad.tsx` (`"use client"`) con `forwardRef` y la API `{ isEmpty(), toDataURL(), clear() }`:
  - ajusta el lienzo por `devicePixelRatio` al montar y al cambiar de tamaño, y limpia al redimensionar (limitación conocida de la librería);
  - `role="img"` y `aria-label="Área de firma de {rol}"`;
  - instrucción visible: "Firme con el dedo o el mouse dentro del recuadro";
  - botón "Limpiar";
  - `touch-action: none` para que el dedo no desplace la página en el celular;
  - el botón "Guardar firma" queda deshabilitado mientras `isEmpty()`; el servidor revalida.

  En los tests, `vi.mock('signature_pad')`.
- **`ManifestSigningPanel`**, en dos pasos:
  1. **Encargado**: un selector de contacto (`ContactSearchSelect` con `transportScheduleId`) o la casilla "No está registrado como contacto" con nombre, tipo y número de documento; luego el lienzo y "Guardar firma".
  2. **Conductor**: nombre y documento de solo lectura, el lienzo y "Guardar firma".

  Arriba va `ManifestPreview` con los residuos y las cantidades. Al terminar muestra "Firmado", la huella y el botón para descargar el PDF. Con un 409 avisa "El manifiesto cambió, recargue".

  **Modo remoto (P9)**: para un usuario del Generador (`permissions.signable_roles = ["GENERATOR_REPRESENTATIVE"]`), el panel muestra solo el paso del encargado, sin `ContactSearchSelect`: nombre, tipo y documento precargados con `signer_defaults` y editables, el aviso "Está firmando de forma remota como encargado del Generador", el lienzo y "Guardar firma". Si no cambia los datos envía `person_id`; si los cambia, el texto libre. Al terminar muestra "Pendiente de la firma del conductor". Se abre desde el detalle del manifiesto ("Firmar como encargado", solo si `permissions.can_sign`) y desde el enlace del bloque de recolecciones de la Solicitud de Servicio.
- **Editor del recorrido**: después de "Recogido", `StopExecutionDialog` llama a `onDone` y el editor abre `ManifestSigningPanel` en un diálogo a pantalla completa en el celular. Cada parada recogida muestra el estado del manifiesto y un botón "Firmar manifiesto" para retomar. "Corregir cantidades" abre `CorrectQuantitiesDialog`, que pide el motivo y, si el servidor responde `CONFIRM_VOID_REQUIRED`, la confirmación: "Se anulará el manifiesto MAN-… y habrá que firmar uno nuevo". Al descargar, un 422 de RN-193 muestra la lista `missing_manifests` con enlaces.
- **Detalle del manifiesto**: estado, conservación, residuos, `ManifestSignaturesCard` (nombre, documento, "no registrado como contacto", fecha del servidor, quién la registró y "Firma remota" si `capture_mode = REMOTE`), `ManifestDeliveriesCard` (destinatario, estado, fecha y "Reenviar"), "Anulado" con motivo y enlace al reemplazo, y "Descargar PDF".
- **Listado**: filtro por estado, incluido "Anulado", y el distintivo de conservación. `RetentionExpiredListScreen` para el personal de EcoLink, en el menú de Programación Logística, visible solo si `isPlatformStaff`.
- **Flujo viejo**: `TransportScheduleDetailScreen` crea el manifiesto sin pedir el firmante. Firmar se hace desde el detalle con el mismo panel.
