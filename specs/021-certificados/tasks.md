# Tasks: Certificados de tratamiento y disposición

**Input**: Design documents from `/specs/021-certificados/`

**Prerequisites**:
- `plan.md`;
- `spec.md`: Clarifications 1–27, FR-001…FR-030;
- `research.md`: R1–R14 (R12: `chillerlan/php-qrcode` 6.0.1, confirmada por el usuario);
- `data-model.md`, `contracts/api.md`, `quickstart.md`.

**Tests**: obligatorios (TDD, constitución IV). Cada test se escribe primero y se ve en rojo. Los nombres llevan la spec y el requisito, por ejemplo `spec 021 FR-008`.

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`. Un solo agente corre Pest a la vez; `--parallel` en regresiones largas.
- Suite completa: `composer test`, con `next dev` apagado.
- Pint: `vendor/bin/sail bin pint --dirty --format agent`.
- Vitest: `cd frontend/apps/next && npx vitest run <ruta>`; tipos: `npx tsc --noEmit -p .`.
- Después de tocar jobs, eventos o notificaciones: `docker restart backend-laravel.queue-1`.

**Precedentes** (leer el equivalente antes de cada tarea):

| Pieza | Precedente |
|---|---|
| Motor de workflow, flujo único | `WeightDistributionStatusSeeder`, `WeightDistributionWorkflowSeeder`, `WeightDistributionWorkflowService` (spec 020) |
| Triggers de inmutabilidad | Migraciones `2026_11_23_00000{2..5}` y `2026_11_24_000001` |
| Visibilidad y 404 idéntico | `WeightDistributionPolicy::applyVisibility`, `WeightDistribution::findVisibleOrFail` |
| Job después del commit | `B/app/Jobs/PrepareWeightDistribution.php` |
| Evento por permiso + correo | `WeightDistributionPending`, `NotifyWeightDistributionPending`, `WeightDistributionPendingNotification` |
| Bandeja con pestañas | `WeightDistributionInboxQuery`, `W/features/admin/weight-distributions/WeightDistributionsInboxScreen.tsx` |
| PDF y huella | `B/app/Services/PdfDocumentRenderer.php`, `ManifestUnloadPdfRenderer`, `resources/views/pdf/manifest-unload.blade.php`, `ManifestLoadCanonical::contentHash` |
| Firma en pantalla | `SignatureImageValidator`, `manifest_unload_signatures`, el panel de firma del MDE en `W/features/admin/` (buscar `SignaturePad`) |
| Consecutivo | `B/app/Services/DocumentSequence.php` y su uso en `ConciliationService` |
| Subida de archivos | `B/app/Services/StoredFileWriter.php` |
| Limitadores | `AppServiceProvider::configureRateLimiting()` (`invitation-accept`, `weight-distribution-import`) |
| Página pública Next | `W/app/login/`, `W/features/auth/AuthLayout` |
| Escenario de test | `B/tests/Support/WeightDistributionScenario.php` |

**Esquema**: consultar `esquema-bd` antes de las migraciones (`certificates`, `certificate_statuses`, `document_sequences`, `waste_service_requests`, `waste_service_request_items`, `branch_treatments`).

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo: backend `--parallel --filter='WeightDistribution|UnloadReception|Conciliation|ManifestUnload|DocumentSequence|RbacSeeder'`; Vitest de `W/features/admin/weight-distributions/` y `W/config/sidebar-nav.test.tsx`.
- [X] T002 Agregar `"chillerlan/php-qrcode": "6.0.1"` a `B/composer.json` (`sail composer require chillerlan/php-qrcode:6.0.1`), confirmar GD en el contenedor, y un test unitario `B/tests/Unit/Certificates/CertificateQrCodeTest.php` sobre `B/app/Services/Certificates/CertificateQrCode.php` (`dataUri(string $url): string` PNG por GD, corrección M, escala 8): devuelve `data:image/png;base64,…` decodificable con firma PNG.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T003 Migraciones según `data-model.md` §0–§7:
  - `2026_11_25_000001_create_certificate_statuses_table.php`;
  - `…000002_create_certificates_table.php`: columnas, CHECK (emitido ⇔ código/fechas/PDF/token; `revoked_*` todos o ninguno; `delivery_status` nulo ⇔ `issued_at` nulo; valores de `delivery_status`; motivo 1–2000), UNIQUE `certificate_code`, UNIQUE `verification_token_hash`, UNIQUE parcial `certificates_current_unique (service_request_id, gestor_organization_id) WHERE is_current`, índices, triggers `certificates_immutable` y `certificates_no_delete_issued`;
  - `…000003_create_certificate_items_table.php` y `…000004_create_certificate_item_sources_table.php`, con trigger que congela ítems y fuentes de un emitido;
  - `…000005_create_certificate_delivery_events_table.php`, `…000006_create_certificate_downloads_and_verifications_tables.php` (solo inserción);
  - `…000007_create_third_party_certificates_table.php` (UNIQUE parcial vigente, sin DELETE);
  - `…000008_certificates_document_sequence_and_distribution_guard.php`: CHECK de `document_sequences.sequence_code` con `'CERTIFICATE'` (DROP/ADD como en la 019) y trigger `weight_distributions_not_certified` (R13).

  Test `B/tests/Feature/Certificates/CertificateSchemaTest.php`: CHECK, UNIQUE parcial, inmutabilidad de un emitido (solo cambian los campos de entrega/revocación), borrador borrable y emitido no, tablas de solo inserción, trigger ECO-441. `migrate`, `migrate:rollback --step=8`, `migrate`.
- [X] T004 [P] Catálogo y workflow (R6): `B/app/Models/CertificateStatus.php`, `CertificateStatusSeeder` (DRAFT, ISSUED, REVOKED), `CertificateWorkflowSeeder` (workflow de sistema `CERTIFICATE`, DRAFT→ISSUED con ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL; ISSUED→REVOKED con ADMINISTRADOR; binding), registrados en `DatabaseSeeder`; `CERTIFICATE` en `WorkflowController::CLONE_UNSUPPORTED_ENTITY_TYPES`. Tests `CertificateStatusSeederTest` y `CertificateWorkflowSeederTest` (idempotencia, `resolveFor('CERTIFICATE', null)`, roles, clonar → 422).
- [X] T005 [P] Permisos (R10): `certificates.read` (1), `certificates.manage` (2), `certificates.revoke` (3) en `PermissionSeeder`; `read` y `manage` a ADMINISTRADOR, OPERACIONES, `LOGÍSTICA`, TECNICO_AMBIENTAL; `revoke` a ADMINISTRADOR en `RolePermissionSeeder`; actualizar conteos de `B/tests/Feature/RbacSeederTest.php`. Test `Spec021PermissionsSeedTest` (CONDUCTOR_AUXILIAR sin permisos).
- [X] T006 Modelos y factories (data-model §1–§6): `Certificate` (relaciones, `isIssued()`, `isRevoked()`, `isExpired()`, `statusCode()`, `NOT_FOUND_MESSAGE`, `findVisibleOrFail`, `scopeVisibleTo`; campos de estado, número, firma, token y entrega fuera de `$fillable`), `CertificateItem`, `CertificateItemSource`, `CertificateDeliveryEvent`, `CertificateDownload`, `CertificateVerification`, `ThirdPartyCertificate`; factories con estados `draft`, `issued`, `pendingEnablement`, `available`, `revoked`. Test `CertificateModelTest`.
- [X] T007 [P] Escenario `B/tests/Support/CertificateScenario.php` sobre `WeightDistributionScenario`: solicitud sin Subgestor con 2 residuos para un gestor en 2 descargues (uno parcial con remanente y su segundo descargue); solicitud CHAIN/DELEGATED con Subgestor (contraparte con rol SUBGESTOR); solicitud con residuos para dos gestores; residuo con 0 kg; ítem retirado en sitio; descargue EXTERNAL; generador con organización matriz; organización ajena; transportador sin rol Subgestor; staff (ADMINISTRADOR de la plataforma); usuarios por rol.
- [X] T008 `B/app/Services/Certificates/CertificateWorkflowService.php`, copia de `WeightDistributionWorkflowService` (sin `transitionAsSystem`): `transition(Certificate, User, code, attributes)` con `assertActorAuthorizedForTransition`, `WorkflowLog` con tenant = gestor emisor; `actorMayIssue`, `actorMayRevoke`. Test `CertificateWorkflowServiceTest`.
- [X] T009 `B/app/Policies/CertificatePolicy.php` (R10): `applyVisibility` (gestor emisor con borradores; staff; Subgestor emitidos/revocados; generador con `made_available_at` no nulo; **matriz** de hijas directas por `organizations.parent_organization_id`, solo lectura), espejo `isVisibleTo`, y `edit`, `issue`, `enable`, `retain`, `requestCorrection`, `answerCorrection`, `revoke` (Administrador del emisor, o staff ADMINISTRADOR; no vencido), `download`; `denyAsNotFound` para lo invisible. Test `CertificatePolicyTest` con la matriz por perspectiva y rol (incluye transportador sin rol Subgestor → 404, matriz no actúa, organización inactiva no actúa).

**Checkpoint**: tablas, motor, permisos, policy y escenario listos; la spec 020 sin regresión.

---

## Phase 3: User Story 1 — Emitir el certificado de una solicitud (P1) 🎯 MVP

**Goal**: borrador automático por solicitud y gestor, edición de fechas y método, firma y emisión con número, PDF y QR.

**Independent Test**: con la solicitud sin Subgestor del escenario, al confirmar la última distribución aparece el borrador con cantidades sumadas; firmar sin fechas da 422; completo, queda ISSUED con `CER-AAAA-000001` y PDF.

### Tests (rojo primero)

- [X] T010 [P] [US1] `B/tests/Feature/Certificates/CertificateReadinessTest.php` (R2, FR-001–FR-004): crea el borrador solo cuando todos los ítems ACCEPTED del gestor están recibidos, CLOSED, sin remanente y con distribución confirmada vigente; no con remanente pendiente ni con una distribución en borrador; ignora ítems retirados en sitio y programaciones canceladas; dos gestores → dos borradores; residuo en 0 kg no aparece; todo en 0 → sin borrador; cantidades = suma de líneas de todos los descargues; `certificate_item_sources` correctas; método precargado del tratamiento; `first_received_on` = primer `weighed_at`; `subgestor_organization_id` por R4 (contraparte CHAIN/DELEGATED con rol SUBGESTOR; fallback a la transportadora en modo SUBGESTOR); EXTERNAL no crea certificado; idempotente; no modifica distribución, recepción ni conciliación; evento `CERTIFICATE_DRAFT_CREATED`.
- [X] T011 [P] [US1] `B/tests/Feature/Certificates/CertificateHooksTest.php`: `WeightDistributionService::confirm()` y la confirmación automática de `WeightDistributionReadiness` despachan `PrepareCertificates` después del commit; un fallo del job no revierte la confirmación (`CERTIFICATE_PREPARE_FAILED`); `certificates:backfill --actor=` crea los faltantes, es idempotente y sin `--actor` falla.
- [X] T012 [P] [US1] `B/tests/Feature/Certificates/CertificateDraftTest.php` (contracts §3, FR-005, FR-006, FR-011): guardar fechas y método; 422 por fecha antes de `first_received_on`, futura, desde > hasta; `UNKNOWN_ITEM`; `NOT_DRAFT`; 409 `CERTIFICATE_CHANGED`; 404 ajena; 403 staff, Subgestor y generador; auditoría `CERTIFICATE_DRAFT_SAVED`.
- [X] T013 [P] [US1] `B/tests/Feature/Certificates/CertificateIssueTest.php` (contracts §4, FR-007–FR-010): 422 `INCOMPLETE_DATES` con la lista; `INVALID_SIGNATURE`; emisión con número `CER-{año}-000001` y siguiente consecutivo; dos emisiones concurrentes sin duplicado ni hueco; un fallo (PDF lanzando excepción) no consume número; `issued_at`, `expires_at`/`retain_until` = +5 años; PDF guardado con `pdf_sha256`; firma guardada; token de 43 caracteres cuyo sha256 queda en `verification_token_hash` y el QR del PDF contiene la URL; `WorkflowLog` DRAFT→ISSUED; rol fuera de la transición (LOGÍSTICA) → 403; emitido inmutable (PUT → `NOT_DRAFT`); `delivery_status` AVAILABLE sin Subgestor y PENDING_ENABLEMENT con Subgestor; auditoría `CERTIFICATE_ISSUED`.
- [X] T014 [P] [US1] `B/tests/Feature/Certificates/CertificateShowTest.php` (contracts §2): forma del detalle, `permissions` por perspectiva, borrador invisible para Subgestor y generador (404), consultas acotadas.

### Implementación

- [X] T015 [US1] `B/app/Services/Certificates/CertificateDraftBuilder.php` y `CertificateReadiness.php` (R2, R4, R5): consulta de "lista" con CTE, armado de ítems y fuentes, `lockForUpdate` sobre la solicitud, UNIQUE parcial como "ya existe"; `B/app/Jobs/PrepareCertificates.php` (afterCommit, tries 3, `failed()` audita) despachado desde `WeightDistributionService::confirm` y `WeightDistributionReadiness` (confirmación automática); `B/app/Console/Commands/BackfillCertificates.php`.
- [X] T016 [US1] `B/app/Services/Certificates/CertificatePdfRenderer.php` + `B/resources/views/pdf/certificate.blade.php` (FR-010: número, fechas, gestor, generador y sede, solicitud, residuos con corriente RESPEL y peligrosidad como en `ManifestLoadIssuer`, cantidades, fechas de tratamiento, tratamiento, método de disposición, responsable técnico con firma, QR, huella de contenido en el pie, marca "Página X de Y").
- [X] T017 [US1] `B/app/Services/Certificates/CertificateService.php`: `saveDraft()` y `issue()` (orden de R8 en una transacción: lock, versión, fechas completas, firma, `DocumentSequence::next(plataforma, 'CERTIFICATE', año)`, token, PDF, archivos, transición, entrega); errores con `CodedUnprocessable`/`CodedConflict`.
- [X] T018 [US1] Requests `SaveCertificateRequest`, `IssueCertificateRequest`; `B/app/Http/Controllers/Api/Admin/CertificateController.php` (`show`, `update`, `issue`) y rutas; `B/app/Http/Resources/CertificateResource.php` (§2, timeline incluida).
- [X] T019 [P] [US1] Cliente y tipos `P/features/admin/certificateTypes.ts`, `P/features/admin/certificateApi.ts` (`getCertificate`, `saveCertificateDraft`, `issueCertificate`, `certificateRejectionOf`) + test.
- [X] T020 [US1] `W/features/admin/certificates/CertificateItemsForm.tsx` (tabla de residuos con cantidad, método editable, fechas desde–hasta con validación local contra `first_received_on`) y `CertificateSignDialog.tsx` (firma en pantalla reutilizando el pad de firma del MDE, nombre y documento precargados, aviso de que queda inmutable), con tests.
- [X] T021 [US1] `W/features/admin/certificates/CertificateScreen.tsx` + `W/app/(dashboard)/admin/certificates/[uuid]/page.tsx`, con test: borrador editable con "Guardar" y "Firmar y emitir" según `permissions`; emitido en solo lectura con número, fechas, firmante y botón "Descargar PDF"; 409 → aviso y recarga; 422 por ítem.

**Checkpoint**: escenario 1 de `quickstart.md`.

---

## Phase 4: User Story 2 — Entrega al generador, directa o por el Subgestor (P1)

**Goal**: habilitar, retener y corrección por el Subgestor; disponibilidad para el generador y su matriz; correos; bandejas; descargas registradas.

**Independent Test**: sin Subgestor, el generador lo ve y descarga; con Subgestor, no lo ve hasta que se habilita; retener mantiene oculto; corrección y respuesta vuelven a "por habilitar".

- [X] T022 [P] [US2] `B/tests/Feature/Certificates/CertificateDeliveryTest.php` (contracts §6, FR-012–FR-015): habilitar (AVAILABLE, `made_available_at/by`), retener con nota, pedir corrección con nota, responder corrección (gestor) → PENDING_ENABLEMENT; transiciones inválidas → `INVALID_DELIVERY_STATE`; nota obligatoria; 409; solo el Subgestor (o el gestor en `answer-correction`); el generador no ve el certificado antes de habilitar (404) y sí después; eventos en `certificate_delivery_events` y auditoría sin la nota en metadata.
- [X] T023 [P] [US2] `B/tests/Feature/Certificates/CertificateNotificationsTest.php` (FR-016, R11): `CertificatePendingEnablement` al Subgestor (`manage`) al emitir con Subgestor; `CertificateAvailable` al generador (`read`) al emitir sin Subgestor o al habilitar; `CertificateCorrectionRequested` al gestor; `CertificateCorrectionAnswered` al Subgestor; después del commit; sin adjunto; Markdown escapado; un fallo del correo no revierte.
- [X] T024 [P] [US2] `B/tests/Feature/Certificates/CertificateInboxTest.php` (contracts §1): pestañas por perspectiva con `meta.counts`, filtros (generador, sede, solicitud, residuo, fechas), pestaña inválida → 422, matriz ve las de sus hijas en solo lectura, transportador sin rol Subgestor y ajena no ven nada, paginación ≤ 50, consultas acotadas.
- [X] T025 [P] [US2] `B/tests/Feature/Certificates/CertificateDownloadTest.php` (contracts §5, FR-019): descarga del PDF por cada perspectiva autorizada (200, `nosniff`, nombre `CER-…pdf`), registro en `certificate_downloads` y timeline, generador sin habilitar → 404, borrador → 404.
- [X] T026 [US2] `B/app/Services/Certificates/CertificateDeliveryService.php`; eventos, listeners y notificaciones (`B/app/Events/Certificate*`, `B/app/Listeners/Notify*`, `B/app/Notifications/Certificate*Notification.php`); controlador `enable`, `retain`, `requestCorrection`, `answerCorrection`, `pdf`; `CertificateNoteRequest`.
- [X] T027 [US2] `B/app/Services/Certificates/CertificateInboxQuery.php`, `CertificateRowResource`, `CertificateController::index`.
- [X] T028 [P] [US2] Cliente: `listCertificates`, `enableCertificate`, `retainCertificate`, `requestCertificateCorrection`, `answerCertificateCorrection`, `downloadCertificatePdf` + tests. *(Cliente adelantado con T019 en `P/features/admin/certificateApi.ts`, incluidos `revokeCertificate` y los del tercero de §8; falta marcar al cerrar el backend T026–T027.)*
- [X] T029 [US2] `W/features/admin/certificates/DeliveryActions.tsx` (Habilitar; Retener y Pedir corrección con diálogo de nota obligatoria y aviso de no incluir datos personales; Responder corrección para el gestor) integrado en `CertificateScreen`, con tests; aviso del estado de entrega ("Por habilitar", "Retenido", "Corrección pedida", "Disponible para el generador").
- [X] T030 [US2] `W/features/admin/certificates/CertificatesInboxScreen.tsx` + `W/app/(dashboard)/admin/certificates/page.tsx` (pestañas por perspectiva en `?tab=`, conteos, filtros, estado vacío) y el ítem "Certificados" en el grupo Certificados de `W/config/sidebar-nav.tsx` con `certificates.read`, con tests.

**Checkpoint**: escenarios 2 y 3 de `quickstart.md`.

---

## Phase 5: User Story 3 — Revocar y nueva versión; ECO-441 (P2)

**Goal**: revocación con motivo y regeneración; bloqueo de anular distribuciones certificadas; descarte de borradores.

**Independent Test**: revocar un emitido → Revocado + nuevo borrador enlazado; anular su distribución antes de revocar → 422 `CERTIFIED`; después, se puede y el borrador se descarta y regenera.

- [X] T031 [P] [US3] `B/tests/Feature/Certificates/CertificateRevokeTest.php` (contracts §7, FR-020, FR-021): Administrador del emisor revoca con motivo; Administrador de EcoLink revoca cualquiera; OPERACIONES/TECNICO del emisor, Subgestor, generador → 403; ajena → 404; motivo obligatorio; vencido → `EXPIRED`; borrador → `NOT_ISSUED`; `is_current=false`, nuevo borrador con `replaces_certificate_id`, `version_number+1`, fechas y método precargados y cantidades de la distribución vigente; al emitirlo recibe número nuevo; el revocado sigue consultable y descargable; el generador ve el revocado marcado; auditoría `CERTIFICATE_REVOKED` y `CERTIFICATE_NEW_VERSION` sin el motivo en metadata.
- [X] T032 [P] [US3] `B/tests/Feature/Certificates/CertificateDistributionGuardTest.php` (FR-022, ECO-441, R13): anular una distribución con certificado ISSUED vigente → 422 `CERTIFIED` y `permissions.annul=false` en el recurso; con solo un borrador → la anulación pasa, el borrador se borra (auditoría `CERTIFICATE_DRAFT_DISCARDED`) y al confirmarse la nueva distribución se regenera; tras revocar, anular pasa; el trigger impide la anulación por SQL directo con un emitido vigente.
- [X] T033 [US3] `CertificateService::revoke()` (transición ISSUED→REVOKED por el motor + nuevo borrador en la misma transacción), `RevokeCertificateRequest`, `CertificateController::revoke`; `WeightDistributionService::assertNotCertified()` con 422 `CERTIFIED` y descarte de borradores ligados en `annul()`; `WeightDistributionResource.permissions.annul`.
- [X] T034 [US3] Web: `W/features/admin/certificates/RevokeDialog.tsx` (motivo obligatorio con contador, aviso de que se generará un borrador nuevo) en `CertificateScreen`; vista de revocado con motivo y enlace a la nueva versión; en la nueva, aviso "reemplaza a …"; en `W/features/admin/weight-distributions/WeightDistributionScreen.tsx`, mensaje claro para 422 `CERTIFIED` ("primero revoque el certificado"). Tests. *(Web hecha 2026-11-25 contra el contrato con mocks; la parte de backend, T033, sigue pendiente. El motivo del revocado se lee de `timeline[REVOKED].detail.reason`.)*

**Checkpoint**: escenario 4 de `quickstart.md`.

---

## Phase 6: User Story 4 — Verificación pública (P2)

**Goal**: QR → página pública con estado y datos mínimos, con límite y respuesta idéntica para lo no encontrado.

**Independent Test**: el token de un emitido devuelve "Vigente"; uno inventado, 404 idéntico; un revocado con nueva versión, "Reemplazado" con enlace; superar el límite, 429.

- [X] T035 [P] [US4] `B/tests/Feature/Certificates/CertificateVerificationTest.php` (contracts §9, FR-023–FR-025): sin sesión; VALID, REVOKED, REPLACED (con `replaced_by_url` de la versión emitida vigente), EXPIRED; borrador y token inexistente o mal formado → 404 con cuerpo idéntico; no expone NIT, direcciones, contactos ni nombres de personas; cabeceras `no-store` y `noindex`; 429 al superar el limitador `certificate-verify`; registro en `certificate_verifications` sin IP.
- [X] T036 [US4] `CertificateVerificationService`, `B/app/Http/Controllers/Api/Public/CertificateVerificationController.php`, `PublicCertificateResource`, ruta `GET /api/public/certificates/verify/{token}` fuera de `auth:sanctum` y limitador `certificate-verify` (30/min y 300/h por IP) en `AppServiceProvider`; URL pública del QR desde la configuración del frontend (`config/app.php` o la existente de URL web).
- [X] T037 [P] [US4] `P/features/public/certificateVerificationApi.ts` (+ test; *cliente adelantado con T019, falta la pantalla y la página*) y `W/features/public/CertificateVerificationScreen.tsx` + `W/app/verificar/[token]/page.tsx` (pública, `robots: noindex`, estados Vigente/Revocado/Reemplazado/Vencido/No encontrado, 429 con mensaje), con test. *(Web hecha 2026-11-25 con mocks; depende de T035/T036 en backend.)*

**Checkpoint**: escenario 5 de `quickstart.md`.

---

## Phase 7: User Story 5 — Certificado del tercero (P3)

**Goal**: subir, reemplazar y consultar el certificado de un gestor externo.

**Independent Test**: en un descargue EXTERNAL confirmado, la transportadora sube el PDF; el generador lo ve marcado; reemplazar exige motivo.

- [X] T038 [P] [US5] `B/tests/Feature/Certificates/ThirdPartyCertificateTest.php` (contracts §8, FR-026, FR-027): subida por ADMINISTRADOR/OPERACIONES/LOGÍSTICA de la transportadora con `manage`; 422 `NOT_EXTERNAL`, `NOT_READY`, `REASON_REQUIRED`, archivo no PDF o > 10 MB, fecha futura; reemplazo con motivo conserva el anterior; visible para el generador (y la matriz) y el Subgestor; ajena → 404; descarga registrada; auditoría.
- [X] T039 [US5] `ThirdPartyCertificateService`, `ThirdPartyCertificatePolicy`, `StoreThirdPartyCertificateRequest`, `ThirdPartyCertificateController` y rutas; pestaña `third_party` en `CertificateInboxQuery`; `ThirdPartyCertificateResource`.
- [X] T040 [P] [US5] Web: cliente + `W/features/admin/certificates/ThirdPartyCertificatePanel.tsx` (subir y reemplazar con motivo; lista de versiones) y la pestaña en la bandeja; el generador lo ve con la etiqueta "Certificado del tercero". Tests. *(Web hecha 2026-11-25 con mocks; depende de T038/T039. La fila `third_party` de §1 necesita `service_request{id,uuid,code}`, `generator`, `branch`, `external_gestors[{id,name,has_current_certificate}]`, `last_uploaded_at`, `can_upload` — ver `ThirdPartyInboxRow`.)*

**Checkpoint**: escenario 6 de `quickstart.md`.

---

## Phase 8: Polish & cierre

- [X] T041 Pint, `npx tsc --noEmit -p .`, Vitest de `W/features/` y `composer test` completo en verde (con `next dev` apagado). Anotar los resultados al final de este archivo.
- [X] T042 Revisión de seguridad con `especialista-seguridad` (obligatoria): endpoint público (enumeración, token, limitador, datos expuestos, cabeceras, registro sin IP), aislamiento multi-tenant y 404 idéntico, matriz-hija (RN-188, primera implementación), entrega por Subgestor (que el generador no vea nada antes), firma y PDF (contenido, huella, inyección en Blade), subida del certificado del tercero, numeración concurrente, ECO-441. Aplicar los hallazgos con su test; lo diferido va a Linear.
- [X] T043 `/code-review` sobre el diff y aplicar las correcciones.
- [X] T044 Prueba en navegador de los escenarios 1–7 de `quickstart.md`, incluido escanear el QR del PDF con un celular (o decodificarlo) y abrir la página pública. Consola sin errores; Selects que cargan opciones.
- [X] T045 Documentación: `esquema-bd` (tablas nuevas y desvío de `waste_treatment_execution_id`, R1) y, con permiso, su copia en OneDrive; con permiso, Notion "Catálogos y Estados" (3 estados del certificado) y el Catálogo de Permisos (CER-28); cerrar ECO-441 y ECO-364 en Linear con permiso; memoria; pasos de despliegue (migraciones, `composer install`, seeders, `certificates:backfill --actor=`, reinicio de la cola, GD en producción).
- [X] T046 Commit solo cuando el usuario lo pida: `feat(certificados): certificados de tratamiento por solicitud con entrega por Subgestor y verificación pública (spec 021, CU-042–045)`, sin `.specify/feature.json`.

---

## Dependencies & Execution Order

- **Setup (T001–T002)**, luego **Foundational (T003–T009)**: T003 primero; T004, T005 y T007 en paralelo después de T003; T006 después de T003; T008 después de T004 y T006; T009 después de T005, T006 y T008.
- **US1 (T010–T021)** depende de Foundational. Tests T010–T014 en paralelo; luego T015 → T016 → T017 → T018. T019 en paralelo con el backend; T020–T021 después de T019.
- **US2 (T022–T030)** depende de T017–T018. El backend de US2 puede avanzar en paralelo con el frontend de US1.
- **US3 (T031–T034)** depende de T017 y T015.
- **US4 (T035–T037)** depende de T017 (token y PDF); independiente de US2/US3.
- **US5 (T038–T040)** depende solo de Foundational y de la spec 020; puede ir en paralelo con US2–US4.
- **Cierre (T041–T046)** al final, en orden.

### Parallel Example: User Story 1

```text
T010 ReadinessTest | T011 HooksTest | T012 DraftTest | T013 IssueTest | T014 ShowTest
→ T015 Readiness/Builder/job → T016 PDF → T017 servicio → T018 controlador + resource
   en paralelo: T019 cliente → T020 formulario y firma → T021 pantalla
```

### Parallel Example: User Story 2

```text
T022 DeliveryTest | T023 NotificationsTest | T024 InboxTest | T025 DownloadTest
→ T026 entrega + eventos → T027 bandeja
   en paralelo: T028 cliente → T029 acciones → T030 bandeja web y menú
```

## Implementation Strategy

1. **MVP = US1 + US2**: con eso el gestor emite y el generador recibe, con o sin Subgestor. Validar escenarios 1–3.
2. **Incremento**: US3 (revocación y ECO-441), US4 (verificación pública), US5 (tercero).
3. **Cierre**: seguridad → `/code-review` → navegador → documentación → commit cuando el usuario lo pida.

Agentes: backend con `backend-laravel`, frontend con `frontend-web`, suites con `qa-test-runner`.

---

## Línea base y resultados

(T001 se completa al empezar.)

**T001, línea base (2026-11-25, antes de tocar código)**:
- Backend `--parallel --filter='WeightDistribution|UnloadReception|Conciliation|ManifestUnload|DocumentSequence|RbacSeeder'`: **647 passed** (6093 assertions), 147.9 s.
- Vitest `features/admin/weight-distributions/` + `config/sidebar-nav.test.tsx`: **5 archivos, 83 passed**.

**Fases 1 y 2 (T002–T009), backend**:
- Tests nuevos: **102 passed** (676 assertions) en `tests/Feature/Certificates/` y `tests/Unit/Certificates/`:
  `CertificateQrCodeTest` (3), `CertificateSchemaTest` (18), `CertificateStatusSeederTest` (3), `CertificateWorkflowSeederTest` (8), `Spec021PermissionsSeedTest` (10), `CertificateModelTest` (12), `CertificateScenarioTest` (12), `CertificateWorkflowServiceTest` (12), `CertificatePolicyTest` (24).
- `RbacSeederTest` actualizado: 146 permisos; ADMINISTRADOR 145, LOGÍSTICA 36 (40 filas), OPERACIONES 38 (40 filas), TECNICO_AMBIENTAL 10, CONDUCTOR_AUXILIAR 4.
- Regresión `--parallel --filter='Certificate|WeightDistribution|UnloadReception|Conciliation|ManifestUnload|DocumentSequence|Rbac|Workflow|Permission|Seeder|Role'`: **1484 passed** (9548 assertions).
- Base de desarrollo: `migrate`, `migrate:rollback --step=8`, `migrate` sin errores; sembrados `PermissionSeeder`, `RolePermissionSeeder`, `CertificateStatusSeeder`, `CertificateWorkflowSeeder`.
- Suite completa (`composer test`) no corrida: `next dev` estaba encendido (del agente de frontend); queda para T041.

**US1 y US2, backend (T010–T018, T022–T027), 2026-11-25**:
- Tests nuevos (rojo primero): `CertificateReadinessTest` (18), `CertificateHooksTest` (8), `CertificateDraftTest` (12), `CertificateIssueTest` (17), `CertificateShowTest` (8), `CertificateDeliveryTest` (13), `CertificateNotificationsTest` (11), `CertificateInboxTest` (13), `CertificateDownloadTest` (5). `CertificatePolicyTest` ajustado a la Clarification 29 (LOGÍSTICA edita, no firma; responder corrección = roles de firma): 25.
- `--parallel --filter='Certificate'`: **209 passed** (1247 assertions).
- Regresión `--parallel --filter='Certificate|WeightDistribution|UnloadReception|Conciliation|ManifestUnload|ManifestLoad|DocumentSequence'`: **1089 passed** (9476 assertions), 316 s.
- Pint `--dirty` sin cambios pendientes; cola reiniciada (`backend-laravel.queue-1`).
- Pendiente de marcar: T028 (cliente ya hecho con T019; el backend que consume quedó en T026–T027). La pestaña `third_party` responde vacía (fila y datos en T039, US5).

**US3, US4, US5 backend (T031–T033, T035, T036, T038, T039) y correcciones de la bandeja, 2026-11-25**:
- Bandeja: unión de pestañas de todas las perspectivas del actor (`meta.perspectives`, `meta.perspective` = la principal); Subgestor con `correction` y `revoked`; generador/matriz con `third_party` (solo lectura). Pestañas homónimas = unión de conjuntos. `CertificateInboxTest`: 16 (3 nuevos, 2 ajustados a las pestañas nuevas).
- Tests nuevos (rojo primero): `CertificateRevokeTest` (9), `CertificateDistributionGuardTest` (4), `CertificateVerificationTest` (11), `ThirdPartyCertificateTest` (9).
- Regresión `--parallel --filter='Certificate|WeightDistribution|UnloadReception|Conciliation|ManifestUnload|DocumentSequence|Rbac'`: **915 passed** (8042 assertions), 207 s. Pint `--dirty` sin cambios pendientes. Sin procesos huérfanos.
- Contrato actualizado: §1 (pestañas, unión, `meta.perspectives`, fila `third_party`), §8 (visibilidad, descarga registrada en auditoría), §9 (404 y cabeceras, sin cookies).

**T042: correcciones (revisión de seguridad 2026-11-25, decisiones del usuario del mismo día)**:
- **H1 (Alto, ECO-441)**: `CertificateService::issue()` bloquea `FOR SHARE OF d` las distribuciones de las fuentes ANTES del certificado (orden distribución → certificado, como `annul`); tras `NOT_DRAFT` y `CERTIFICATE_CHANGED`, alguna anulada o no CONFIRMED → 422 `SOURCES_NOT_CONFIRMED`, sin consumir número ni escribir archivos. `revoke()` también toma esas distribuciones `FOR SHARE` antes del certificado (evita el interbloqueo con una anulación concurrente). `WeightDistributionService::annul()` bloquea `FOR UPDATE` TODOS los certificados que usan la distribución (sin filtrar por `issued_at`) y luego revalida `assertNotCertified`; `discardCertificateDrafts` usa ese bloqueo. `CertificateDraftBuilder::confirmedLines()` lee `FOR SHARE OF d`. Migración `2026_11_25_000009_certificates_issue_requires_confirmed_sources` (trigger `BEFORE UPDATE`: `issued_at` NULL → no nulo con alguna fuente en una distribución anulada o no confirmada → excepción); `migrate`, `migrate:rollback --step=1`, `migrate` sin errores.
- **H2**: `replaced_by_url` solo si la versión nueva tiene `made_available_at`; si no, `REPLACED` con `null`.
- **H3**: `AppServiceProvider::assertFrontendUrlIsSafe()` en `boot()`: en producción `FRONTEND_URL` debe ser `https://` y no localhost/*.localhost/127.x/::1/0.0.0.0.
- **H4**: `DecryptException` del token de la versión nueva → `report()` y `REPLACED` con `replaced_by_url = null` (no 500). El test rota la APP_KEY (el trigger `certificates_immutable` no deja corromper la columna de un emitido).
- **H9**: `CertificatePolicy::SIGNER_ROLE_CODES` (ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL): `mayIssueIgnoringState` (y por tanto `answerCorrection`) exige uno de ellos aunque el motor sume otros roles. El test del seeder que fija exactamente esos tres roles en DRAFT -> ISSUED (sin LOGÍSTICA ni roles de negocio) ya existía en `CertificateWorkflowSeederTest`.
- **H9b (Clarification 29)**: `CertificatePolicy::EDITOR_ROLE_CODES` = `SIGNER_ROLE_CODES` + LOGÍSTICA; `mayEditIgnoringState` ya no consulta el motor (antes "rol de DRAFT -> ISSUED o LOGÍSTICA"): un rol que se sume a esa transición no edita el borrador. Test nuevo en `CertificateSecurityReviewT042Test` (rol X en el motor con `certificates.manage` → 403 al guardar; LOGÍSTICA y los tres de firma siguen editando). `--filter=Certificate`: **269 passed** (2044 assertions), 369 s; Pint `--dirty` sin cambios; sin huérfanos.
- **H10**: `replacement_reason` del certificado del tercero solo para quien subió esa versión, el Subgestor y el staff (`ThirdPartyCertificatePolicy::seesReplacementReason`); `null` para el generador y la matriz.
- **H11**: la ruta pública acepta `->where('token', '.*')` (mismo 404 con barras o puntos); el 429 de `certificate-verify` lleva `Cache-Control: no-store` y `X-Robots-Tag: noindex`.
- **Matriz que también es generadora**: verificado con un test; ya veía en `available` sus propios certificados además de los de sus hijas (el alcance PARENT incluye `generator_organization_id = propia`). Sin cambio de código.
- Tests nuevos (rojo primero): `CertificateSecurityReviewT042Test` (10) y `tests/Unit/Certificates/FrontendUrlGuardTest` (11 con el dataset): **21 passed**. `CertificateSchemaTest` ajustado (la fuente del emitido por SQL ahora va en una distribución confirmada).
- Regresión `--parallel --filter='Certificate|WeightDistribution|UnloadReception|Conciliation|DocumentSequence|Rbac|T042|FrontendUrlGuard'`: **853 passed** (7323 assertions), 190 s. Pint `--dirty` sin cambios pendientes. Sin procesos huérfanos.
- Contrato actualizado: §4 (`SOURCES_NOT_CONFIRMED`, orden, 403 por roles de firma), §8 (motivo), §9 (`replaced_by_url`, 404 con cualquier token, cabeceras del 429).

**T041 (2026-11-25, QA)**: `composer test` 5507 passed (34394 assertions); Vitest 3181/3181; tsc 0 errores; Pint aplicado a los 12 archivos de la 021. `CertificateQrCodeTest` usaba una URL aleatoria y fallaba ~0,5 % por el lector de chillerlan (los mismos PNG se leen bien con jsQR 1.4.0): ahora usa una URL fija.

**T044 (2026-11-25, navegador, Chromium headless con sesiones reales)**: pasan emitir (CER-2026-000001…000004, PDF leído y QR decodificado con jsQR que abre la verificación), entrega con y sin Subgestor, matriz en solo lectura, revocación y nueva versión, ECO-441 (`CERTIFIED`), verificación pública (Vigente/Revocado/Reemplazado con y sin enlace, 404 idéntico, 429), certificado del tercero y visibilidad. No verificados por falta de datos: suma de descargues parciales con dos gestores, "Vencido" y transportador sin rol Subgestor (cubiertos por tests). Bugs bajos corregidos después: texto de nueva versión pendiente, panel del tercero con 404 en consola, "Guardar" sin cambios, "Retener" en retenido, aviso de reemplazo, cookies de sesión en `/verificar`, 403 en inglés.
