# Tasks: Certificado en PDF — tres firmas, sin vigencia, transportador y logo

**Input**: spec.md (Clarifications 1–8, FR-001…FR-011). Plan breve abajo. **Tests**: TDD, nombres `spec 029 FR-xxx`.

## Plan (resumen)
- Tabla nueva `certificate_signatures` (certificate_id, slot OPERATIONS|PLANT_DIRECTION|LOGISTICS, user, trazo (file), nombre, documento, ip, user-agent, signed_content_hash, signed_at; UNIQUE (certificate_id, slot)); las columnas de firma única de `certificates` quedan para los emitidos antes (no se borran).
- Permisos `certificates.sign_operations`, `certificates.sign_plant_direction`, `certificates.sign_logistics`; rol de sistema `DIRECCION_PLANTA`; `RolePermissionSeeder`.
- `CertificateService::sign(slot)`: firma parcial (bloqueos de la 021/028), la última emite (número, PDF, QR, compromisos). Guardar el borrador o rehacerlo descarta firmas parciales (huella del contenido).
- Vigencia: quitar `expires_at` de nuevos (columna se deja NULL), `isExpired()` siempre falso, verificación sin EXPIRED, revocación sin regla de vencido; `retain_until` = emisión + 5 años.
- PDF: logo del gestor (fallback razón social), EcoLink pequeño, bloque Transportador (organizaciones de los recorridos de los descargues de las fuentes del certificado + placas), tabla sin corriente/peligrosidad/método, tres firmas.
- Web: borrador con tres casillas (estado, firmante, botón firmar según permiso), bandeja/detalle/verificación sin vencimiento.

## Backend
- [X] T001 Línea base `--parallel --filter='Certificate|Rbac|Permission'`.
- [X] T002 Migración `certificate_signatures` + permisos + rol `DIRECCION_PLANTA` + test de esquema y RbacSeederTest.
- [X] T003 Test + firmas parciales y emisión en la última (US1 1–7), auditoría.
- [X] T004 Test + sin vigencia (US3) en servicio, recursos, verificación.
- [X] T005 Test + PDF (US2): snapshot con transportador, logo, sin columnas quitadas, tres firmas; grilla compacta en horizontal y emisión con hora (Clarifications 9 y 10).
## Web
- [X] T006 Borrador con tres casillas y firma por casilla; bandeja, detalle y verificación sin vencimiento; tests.
## Cierre
- [X] T007 Suites, seguridad, /code-review, navegador (emitir con tres firmas y ver PDF), esquema-bd, memoria.
- [X] T008 Commit (2026-11-30): `feat(certificados): tres firmas, sin vigencia, transportador y logo del gestor (spec 029)`.

## Resultados

**Backend T001–T005 (2026-11-29)**
- **T001**: `--parallel --filter='Certificate|Rbac|Permission|Treatment|ReceivedLot'` 987/987 (la primera corrida tuvo 65 errores por permisos de `storage/framework/testing`; se corrigió con `chown` y se repitió). Base local respaldada (`laravel_pre_029.dump`).
- **T002**: migración `2026_12_03_000001_create_certificate_signatures_table` (UNIQUE por casilla, casillas cerradas, firmas de un emitido inmutables, `certificates_issued_check` sin `expires_at`); `CertificateSignature`; permisos `certificates.sign_*` (161 permisos; ADMINISTRADOR 160, OPERACIONES 44, LOGÍSTICA 37); rol `DIRECCION_PLANTA` (6 roles); motor DRAFT -> ISSUED + DIRECCION_PLANTA y LOGÍSTICA (aditivo). `Spec029SchemaTest` (3), `Spec029PermissionsSeedTest` (3), `RbacSeederTest` y `CertificateWorkflowSeederTest` ajustados. Base local migrada y sembrada.
- **T003**: `CertificateService::sign()` (firma parcial con bloqueos de la emisión, `SLOT_ALREADY_SIGNED`, huella del contenido, la última emite), `issue()` (firma las casillas que el actor puede; procesos internos y pruebas), descarte de firmas al guardar o si cambia el contenido; policy por casilla (`signSlot`). `Spec029SigningTest` (7).
- **T004**: sin vigencia (sin `isExpired()`, `EXPIRED`, `expires_at` en recursos y verificación; revocación sin la regla de vencido; `retain_until` = emisión + 5 años). `Spec029NoExpiryTest` (4).
- **T005**: PDF en carta horizontal con logo del gestor (o razón social), EcoLink pequeño, grilla de cabecera, transportador con placas, residuos sin corriente/peligrosidad/método, tres firmas lado a lado y emisión con hora; revisado en PNG (Ghostscript del contenedor). `Spec029PdfTest` (5).
- Tests de la 021/025/028 ajustados al nuevo modelo de firma (el ADMINISTRADOR firma las tres casillas; LOGÍSTICA firma la suya; el Técnico ya no firma; sin vencimiento).
- Regresión final `--parallel --filter='Certificate|Rbac|Permission|Treatment|ReceivedLot'`: 1008/1008. Contrato: `contracts/api.md`.
- Regresión adicional `--filter='Role|Demo|Notification|Inbox|Workflow|Seeder|Pdf|Manifest'`: 1614/1615; el único fallo era la lista de roles disponibles de `NotificationEventUpdateTest` (+ `DIRECCION_PLANTA`), ajustada y en verde.
- **Clarifications 11–13** (2026-11-29): DRAFT -> ISSUED sin roles (seeder y `CertificateWorkflowService`), la casilla la decide el permiso; responder una corrección sin roles del motor; `DIRECCION_PLANTA` + `treatments.executions.read`, `storage_areas.read`, `branches.read`. Recepciones en planta: sin permiso de lectura (pendiente de decisión). Tests: `Spec029PermissionsSeedTest`, `Spec029SigningTest` (+1, rol propio con el permiso), `CertificateWorkflowServiceTest` y `CertificateWorkflowSeederTest` ajustados.
- **Cierre de Clarifications 12–13** (2026-11-29): `unload_receptions.read` (162 permisos; ADMINISTRADOR 161, OPERACIONES 45, DIRECCION_PLANTA 6) y lectura del lado planta con `read` o `weigh` (spec 015); responder la corrección con un permiso de firma, sin `certificates.manage`. `UnloadReceptionReadPermissionTest` (2) y `Spec029SigningTest` (+1).


**Arreglos de seguridad y code-review + Clarifications 14 y 15 (2026-11-29)**
- Cl. 14 (M1): la huella firmada incluye fechas y métodos de la vista previa de la asignación; la última firma con firmas de otro contenido, o con lo asignado distinto de lo firmado, responde 409 `SIGNED_CONTENT_CHANGED` y descarta esas firmas.
- Cl. 15 (M2): nombre y documento del firmante desde la persona del usuario; el cuerpo ya no los lleva (si llegan, se ignoran); sin persona con documento, 422 `SIGNER_IDENTITY_REQUIRED`.
- Code-review: marca de agua apaisada (`PdfWatermark::render($w, $h)`, parcial con `pageWidth`/`pageHeight`); la firma parcial sube `version` y `saveDraft` usa `discardStaleSignatures` (B1); trazo faltante o alterado → 422 `SIGNATURE_TRACE_INVALID` con `hash_equals` (B4); `ManifestUnloadPolicy::viewRouteManifest` acepta `unload_receptions.read`; `signed_slots` con filtro de huella; `down()` con CHECK `NOT VALID`; docblocks; `CertificateSignatureFactory`.
- Seguridad: rechazos en `CERTIFICATE_SIGN_REJECTED` fuera de la transacción (B2); `slots` y `signature_ids` en los descartes (B3); trigger `certificates_issue_requires_three_signatures` (B5, migración `2026_12_04_000001`); límites del logo 2 MB / 2000 px (B7); `demo:full-cycle` solo con base local (B8); corrección pedida también a quienes firman (I2, `OrganizationNotifier::notifyAny`).
- Tests: `Spec029FixesTest` (14), `UnloadReceptionReadPermissionTest` (+1), `DemoFullCycleCommandTest` (+2 y firmantes = personas); ajustados `Spec029SigningTest`, `Spec029PdfTest`, `CertificateIssueTest`, `CertificateWorkflowServiceTest`, `CertificateSecurityReviewT042Test` y el helper `certificateSignAllHttp` (salta solo casillas con la huella vigente).
- Regresión `--parallel --filter='Certificate|Spec029|UnloadReception|ManifestUnload|Watermark|Notif|Inbox|Treatment|ReceivedLot|Rbac|Permission|DemoFullCycle|Pdf|Workflow|Seeder|Role'`: 2358/2358. Base local respaldada (`laravel_pre_029_fixes.dump`) y migrada; `demo:full-cycle` repetido sin cambios (idempotente); PNG regenerados con una emisión revertida de los borradores GEN3 de G1 y G3.
- **Cl. 14, ajuste (2026-11-29)**: el detalle del borrador expone `content_hash`; cada firma lo envía y, si no es la huella vigente bajo bloqueo, 409 `SIGNED_CONTENT_CHANGED` sin guardar nada (cualquier casilla). Obligatorio en el contrato; en transición, si falta, se usa la vigente. `demo:full-cycle` firma con la huella del detalle. `Spec029FixesTest` (+3).
- **Segunda pasada de seguridad (2026-11-30)**: N1 `content_hash` obligatorio (`required`, sha256; `issue()` lo calcula por dentro); N2 trazo ilegible → 503 `SIGNATURE_STORAGE_UNAVAILABLE` sin descartar, trazo leído y distinto → 422 `SIGNATURE_TRACE_INVALID` y libera la casilla; N3 `demo:full-cycle` con `DB::connection()->getConfig('host')` y se niega con `DB_URL`; N4 el trigger de tres firmas ya no exime `signer_name` (ajuste de la `2026_12_04_000001`, rehecha en la base local tras respaldo `laravel_pre_029_n4.dump`); factories y tests que emiten por UPDATE completan las casillas (`CertificateSignatureFactory::completeSlots`); `notifyAny` entrega una vez por usuario (`InboxNotifier::deliverToOrganizationAny`). Regresión 2554/2554.

### Cierre (2026-11-30)
- Suites: backend 6392/6392; Vitest 3729/3730 tras corregir page-module.test.tsx (expectativa del permiso de Recepciones por registrar) + 2 timeouts de carga en pantallas ajenas que pasan solas; tsc 0; Pint limpio (66 archivos).
- Seguridad: dos pasadas sin críticos/altos/medios pendientes (M1/M2 → Cl. 14/15; B1–B8 y N1–N4 aplicados). /code-review: 9 hallazgos corregidos.
- Navegador: CER-2026-000012 emitido con tres usuarios D029 G1; PDF revisado (PNG en .prototipos/shots/029-*). Demo `demo:full-cycle --prefix=D029`.
- esquema-bd punto 35; memoria.
- **Variante vertical para comparar (2026-11-30)**: `CertificatePdfRenderer::ORIENTATION = 'landscape'` (por defecto, sin cambio) y parámetro `orientation` (`landscape` | `portrait`) en `html()`/`render()`; la plantilla ajusta columnas, tamaños y marca de agua en vertical. PNG de CER-2026-000006 y 000010 rearmados con sus datos reales (huella igual a la emitida, sin escribir en la base): vertical 1 y 1 páginas; horizontal emitido 1 y 2. Test en `Spec029PdfTest`. Si se elige vertical, basta cambiar la constante.
