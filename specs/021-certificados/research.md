# Research: Certificados de tratamiento y disposición (spec 021)

## R1. Ancla del certificado: solicitud de servicio + gestor (desvío del esquema documentado)

- **Decision**: tabla `certificates` propia de esta spec, **sin** `waste_treatment_execution_id` (el módulo Tratamientos no existe). Cada certificado cuelga de `waste_service_requests` (`service_request_id`) y del gestor emisor (`gestor_organization_id`). Sus residuos (`certificate_items`) se enlazan a las `weight_distribution_lines` que suman (`certificate_item_sources`).
- **Rationale**: Clarifications 1 y 5. La línea de distribución ya lleva generador, sede, residuo y el ítem de solicitud (vía `unload_reception_group_items.transport_schedule_item_id → transport_schedule_items.waste_service_request_item_id`).
- **Alternatives**: `waste_treatment_execution_id` nullable en el DDL documentado (deja una FK obligatoria del canon sin sentido); esperar Tratamientos (descartado por el usuario).
- **Esquema**: se registra el desvío en `esquema-bd` al cerrar; el DDL documentado de `certificates` (D-CER-05, `is_revoked`, `delivered_at`, `acknowledged_at`) se reemplaza por el de `data-model.md`.

## R2. ¿Cuándo está lista una solicitud para un gestor?

- **Gestor de cada ítem**: `waste_service_request_items.waste_treatment_approval_id → waste_treatment_approvals.branch_treatment_id → branch_treatments.organization_id`, la misma cadena que usa `UnloadReceptionBuilder` para formar `unload_reception_groups.gestor_organization_id`. No se usa `waste_service_requests.gestor_organization_id` (NULL en filas anteriores al 2026-08-18).
- **Ítems que cuentan**: estado `ACCEPTED`, `is_active`, sin `deleted_at`, sin `withdrawn_at` (retirado en sitio). Un ítem sin `transport_schedule_items` activo (programación cancelada o "No recogido") **no cuenta** (Assumptions).
- **Lista** si, para cada ítem que cuenta:
  1. su `transport_schedule_item` activo aparece en al menos un `unload_reception_group_item` de un grupo de ese gestor;
  2. todas esas recepciones están `CLOSED` y ningún grupo tiene `pending_unload`;
  3. en su última aparición (por `stop_sequence`) no queda remanente (`loaded_weight_kg` nulo o `unloaded_weight_kg ≥ loaded_weight_kg`, la regla de `UnloadReceptionBuilder::remainders()`);
  4. cada aparición tiene línea en una distribución `CONFIRMED` no anulada.
- **Implementación**: `CertificateReadiness::evaluate(serviceRequestId, gestorOrgId)` con una consulta (CTE) como la propuesta en la investigación del código; idempotente con `lockForUpdate` sobre la solicitud y UNIQUE parcial de certificado vigente (R6).
- **Enganches**: después del commit de `WeightDistributionService::confirm()` y de la confirmación automática en `WeightDistributionReadiness`, un job en cola `PrepareCertificates(distributionId)` evalúa los pares (solicitud, gestor) de esa distribución. Igual que la 020 (Clarification 20 de la 020), un fallo no revierte la confirmación; hay comando `certificates:backfill --actor=` y "Solicitar certificado" no es necesario (el backfill basta).
- **Cantidad por residuo**: suma de `weight_distribution_lines.quantity_kg` de todas las apariciones de los ítems de ese residuo (parcial + remanente). Residuos con suma 0 no se incluyen; si todos suman 0 no se crea certificado (Clarification 25).

## R3. Gestor en plataforma frente a gestor externo

- **Decision**: un grupo de una recepción `mode = EXTERNAL` (spec 015) **no** genera certificado EcoLink; sus solicitudes quedan "Por certificado del tercero" para la transportadora (`unload_receptions.tenant_organization_id`). Si una misma solicitud tiene residuos a un gestor en plataforma y a uno externo, cada parte sigue su camino (Edge case de la spec).
- **Certificado del tercero**: tabla `third_party_certificates` por (solicitud, gestor externo), con versiones; el archivo se guarda con `StoredFileWriter` (PDF, ≤ 10 MB), categoría `THIRD_PARTY_CERTIFICATE`.

## R4. Subgestor que intermedió (resuelve "varias transportadoras")

- **Decision**: el Subgestor se toma de la **solicitud**, no del recorrido: `waste_service_requests.counterparty_organization_id` cuando `flow_type ∈ (CHAIN, DELEGATED)` y esa organización tiene el rol de negocio SUBGESTOR activo. Para solicitudes antiguas sin contraparte, se usa la transportadora de la distribución en modo SUBGESTOR más reciente del par. Se guarda en `certificates.subgestor_organization_id` al crear el borrador.
- **Rationale**: la organización que programa es única por solicitud (`WasteServiceRequest::schedulingOrganizationId()`); el intermediario comercial está en la contraparte. Así no importa que haya varios recorridos o transportadoras.
- **Alternatives**: la transportadora del último descargue (frágil, dependía del orden); la de la primera (igual de arbitraria).

## R5. Fecha de recepción para validar la fecha de tratamiento

- **Decision**: por residuo del certificado, `first_received_on` = la fecha (America/Bogota) del `weighed_at` más temprano de sus recepciones (en EXTERNAL no aplica). La fecha de tratamiento "desde" debe ser ≥ esa fecha; "hasta" ≥ "desde" y ≤ el día de la firma.
- **Rationale**: `weighed_at` existe en los dos modos y es el momento en que la planta recibió el peso; `closed_at` puede ser posterior por la firma del MDE. Un remanente llega después, pero el tratamiento puede empezar con la primera entrega.

## R6. Unicidad, versiones y estados

- **Motor de workflow** (D-WF-06): catálogo `certificate_statuses` con `DRAFT` "Borrador" (inicial), `ISSUED` "Emitido", `REVOKED` "Revocado" (final). Workflow de sistema `CERTIFICATE` (ya está en `Workflow::ENTITY_TYPES`), flujo único y no clonable (`CLONE_UNSUPPORTED_ENTITY_TYPES`), transiciones DRAFT→ISSUED (ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL) e ISSUED→REVOKED (ADMINISTRADOR). El staff ADMINISTRADOR de la organización plataforma pasa la misma transición; la policy decide el alcance (D-CER-04 sin columna `requires_platform_tenant`).
- **Unicidad**: UNIQUE parcial (`service_request_id`, `gestor_organization_id`) `WHERE status_code <> 'REVOKED'` mediante una columna desnormalizada `is_current` (booleano) que pasa a false al revocar. Una nueva versión lleva `replaces_certificate_id` y `version_number + 1`.
- **Entrega** (no es estado del motor, Clarification 7): `delivery_status` ∈ `AVAILABLE`, `PENDING_ENABLEMENT`, `RETAINED`, `CORRECTION_REQUESTED`, NULL en borrador. Sin Subgestor, al emitir pasa a AVAILABLE; con Subgestor, a PENDING_ENABLEMENT. Eventos en `certificate_delivery_events` (ENABLED, RETAINED, CORRECTION_REQUESTED, CORRECTION_ANSWERED).
- **Vencido**: calculado (`expires_at < now()`), no es estado. `expires_at = issued_at + 5 años`; `retain_until = issued_at + 5 años` (FR-030).
- **Descartar un borrador**: al anular la distribución, el borrador se **borra** (no tiene número ni PDF) dentro de la transacción de la anulación; se audita `CERTIFICATE_DRAFT_DISCARDED`.

## R7. Numeración global

- **Decision**: `DocumentSequence::next($platformOrganizationId, 'CERTIFICATE', $year)` dentro de la transacción de emisión; formato `CER-%d-%06d`. Se amplía el CHECK de `document_sequences.sequence_code` con `'CERTIFICATE'`. Un fallo hace rollback y no consume número (la secuencia vive en la misma transacción). Año en America/Bogota.

## R8. Emisión: PDF, firma, huella y QR

- **Firma**: `SignatureImageValidator::validate()` (PNG data-URI), guardada como archivo como en `manifest_unload_signatures`; nombre y documento del firmante (precargados de la persona del usuario, editables), `signed_at` del servidor, IP y user agent.
- **PDF**: `CertificatePdfRenderer` sobre `PdfDocumentRenderer` (dompdf, carta, "Página X de Y", disco y fila `files`), vista `resources/views/pdf/certificate.blade.php`. Pie con la huella de contenido (`sha256` del JSON canónico, como `ManifestLoadCanonical`); `pdf_sha256` de los bytes se guarda en el certificado.
- **QR**: librería nueva (ver R12), imagen PNG en data-URI con la URL `{APP_FRONTEND_URL}/verificar/{token}`.
- **Orden en la transacción de emisión**: bloquear el certificado → validar fechas y versión → número → token → render del PDF → guardar archivos → transición DRAFT→ISSUED por el motor → `delivery_status` → commit → eventos y correos después del commit.

## R9. Verificación pública (primer endpoint público)

- **Token**: 32 bytes aleatorios en base64url (43 caracteres), generado al emitir e impreso en el QR; en la base se guarda `verification_token_hash = sha256(token)` (UNIQUE) para buscar, y `verification_token_encrypted` (cifrado con la clave de la aplicación) solo para armar el enlace "Ver la versión vigente" desde un certificado reemplazado.
- **Ruta**: `GET /api/public/certificates/verify/{token}` fuera de `auth:sanctum`, con limitador `certificate-verify` por IP (30/min y 300/h). Respuesta idéntica (404 con el mismo cuerpo) para token inexistente o mal formado. Cabeceras `Cache-Control: no-store`, `X-Robots-Tag: noindex`.
- **Datos**: los de FR-024. "Reemplazado" si está revocado y existe una versión emitida posterior, con enlace a la verificación de esa versión (Acceptance US4-3).
- **Registro**: `certificate_verifications` (certificate_id nullable, resultado, fecha), **sin IP** (Clarification 17, RN-CER-028). El limitador usa la IP solo en caché.
- **Frontend**: página pública `apps/next/app/verificar/[token]/page.tsx`, fuera de `(dashboard)`, con `AuthLayout` o un layout público simple; `robots: noindex`.

## R10. Visibilidad y permisos

- **Permisos** (Clarification 20): `certificates.read` (nivel 1), `certificates.manage` (2), `certificates.revoke` (3).
  - `read`: ADMINISTRADOR, OPERACIONES, LOGÍSTICA, TECNICO_AMBIENTAL.
  - `manage`: ADMINISTRADOR, OPERACIONES, LOGÍSTICA, TECNICO_AMBIENTAL (firmar lo restringe el motor a ADMINISTRADOR, OPERACIONES y TECNICO_AMBIENTAL; habilitar/retener/corrección y subir el del tercero lo hacen ADMINISTRADOR, OPERACIONES y LOGÍSTICA del Subgestor o transportador).
  - `revoke`: ADMINISTRADOR.
- **`CertificatePolicy::applyVisibility`** (una sola definición SQL, con espejo en memoria):
  - gestor emisor: todos sus certificados, incluidos borradores;
  - staff: todos;
  - Subgestor (`subgestor_organization_id`): emitidos y revocados;
  - generador (`generator_organization_id`): emitidos/revocados con `delivery_status = AVAILABLE` o que alguna vez lo estuvieron (`made_available_at` no nulo);
  - **matriz** (RN-188): lo mismo que el generador para sus hijas directas (`organizations.parent_organization_id = actor org`), solo lectura. Es la primera implementación de RN-188; se limita a certificados.
  - todo lo demás: 404 idéntico.

## R11. Avisos, auditoría, descargas

- **Eventos** (`ShouldDispatchAfterCommit`), modelados por permiso para la futura bandeja (spec de notificaciones):
  - `CertificatePendingEnablement` → Subgestor, `certificates.manage`;
  - `CertificateAvailable` → generador, `certificates.read`;
  - `CertificateCorrectionRequested` → gestor, `certificates.manage`;
  - `CertificateCorrectionAnswered` → Subgestor, `certificates.manage`.

  Listeners con `OrganizationNotifier`; correos en cola, `EscapesMarkdown`, sin adjunto.
- **Auditoría** (`SecurityEventLogger`): `CERTIFICATE_DRAFT_CREATED`, `_DRAFT_SAVED`, `_DRAFT_DISCARDED`, `_ISSUED`, `_ENABLED`, `_RETAINED`, `_CORRECTION_REQUESTED`, `_CORRECTION_ANSWERED`, `_REVOKED`, `_NEW_VERSION`, `_DOWNLOADED`, `THIRD_PARTY_CERTIFICATE_UPLOADED/_REPLACED`. Notas y motivos no van en la metadata (texto libre con posibles datos personales).
- **Descargas** (RN-136): `certificate_downloads` (certificado, usuario, organización, fecha) además del evento.

## R12. Librería de QR

- **Decision** (informe de `stack-advisor`, 2026-11-25; **confirmada por el usuario el 2026-11-25**): `chillerlan/php-qrcode` **6.0.1** (`^6.0`), PHP `^8.2`, licencia MIT/Apache-2.0, sin advisories, solo agrega `chillerlan/php-settings-container`. Salida **PNG por GD** (`QRGdImagePNG`, escala 8–10, corrección M) en data-URI dentro del `<img>` del PDF; probado con el dompdf 3.1.6 instalado.
- **Alternatives**: `endroid/qr-code` (su 6.2.0 exige PHP 8.5; 6.1.x se quedaría fija sin avisar); `bacon/bacon-qr-code` (bajo nivel, PNG solo con Imagick); SVG (vectorial, sin GD, pero pasa por php-svg-lib, origen de CVE históricos de dompdf).
- **Riesgo**: GD debe estar en producción (lo está en Sail); si no, cambiar a SVG. Escanear con un celular el QR del primer certificado real.

## R13. ECO-441

- `WeightDistributionService::assertNotCertified()` lanza 422 `CERTIFIED` si alguna línea de la distribución está en `certificate_item_sources` de un certificado `ISSUED` vigente. Los borradores ligados se borran en la misma transacción de la anulación.
- Defensa en profundidad: trigger en `weight_distributions` que impide pasar a ANNULLED si existe un certificado emitido vigente que use sus líneas.

## R14. Backfill y despliegue

- `php artisan certificates:backfill --actor=<staff>` evalúa todos los pares (solicitud, gestor) con distribuciones confirmadas; idempotente. Se corre después de los seeders al desplegar.
