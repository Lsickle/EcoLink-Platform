# Data Model: Bandeja de notificaciones (spec 022)

Migraciones `2026_11_26_00000{1,2,3}` (la 000003 endurece el CHECK de `href`).

## 1. `notification_events` (catálogo de tipos de aviso; forma canónica, base de la spec 023)

| Columna | Tipo | Notas |
|---|---|---|
| id | bigint | |
| code | varchar(80) UNIQUE | p. ej. `certificate.available` |
| name | varchar(150) | nombre legible |
| category | varchar(40) | módulo: `service_requests`, `logistics`, `wastes`, `relationships`, `conciliation`, `weight_distribution`, `certificates`, `reception` |
| criticality | varchar(10) CHECK IN ('LOW','NORMAL','HIGH','CRITICAL') | lo usa la spec 024 |
| permission_code | varchar(100) NULL | permiso por defecto del aviso |
| entity_type | varchar(60) | para el enlace |
| default_title | varchar(160) | con `{variables}` |
| default_body | varchar(400) | con `{variables}` |
| is_active | boolean DEFAULT true | inactivo = no se crea en la bandeja |
| timestamps | | |

Seeder `NotificationEventSeeder` (idempotente) con los tipos de §3. Catálogo de sistema: escritura solo por seeder en esta spec (la administración es de la 023).

## 2. `inbox_notifications`

| Columna | Tipo | Notas |
|---|---|---|
| id, uuid | bigint, uuid UNIQUE | |
| user_id | FK users ON DELETE CASCADE | destinatario |
| tenant_organization_id | FK organizations | organización en que la recibió |
| notification_event_id | FK notification_events | |
| permission_code | varchar(100) NULL | se revisa al leer (R4) |
| event_key | varchar(200) | idempotencia |
| title | varchar(200) | renderizado, sin datos personales |
| body | varchar(500) | |
| entity_type | varchar(60) NULL | |
| entity_uuid | uuid NULL | |
| href | varchar(300) NULL | ruta relativa, CHECK `href LIKE '/%' AND href NOT LIKE '//%'` y, desde T022 H5 (migración `2026_11_26_000003`), sin `\` ni caracteres de control (`href !~ '[\\\x01-\x1f\x7f]'`) |
| created_at | timestamptz | |
| read_at, archived_at | timestamptz NULL | CHECK `archived_at IS NULL OR read_at IS NOT NULL` |

- **UNIQUE** (`event_key`, `user_id`).
- **Índices**: (`user_id`, `created_at` DESC); parcial (`user_id`) WHERE `read_at IS NULL AND archived_at IS NULL` para el contador; (`read_at`), (`archived_at`) para la depuración.
- Sin `updated_at` de negocio: solo cambian `read_at` y `archived_at`.

## 3. Tipos de aviso y su origen

Verificado contra el código el 2026-11-26 (T002). Cada clase de `app/Notifications/` y su punto de disparo. Convenciones:

- **Permiso**: el que pasa el punto de disparo a `OrganizationNotifier::notify()` o a `InboxNotifier::deliver()`; se guarda en `inbox_notifications.permission_code` y se revisa al leer. "—" = sin permiso (por usuario o dirección): no se revisa al leer. Desde T022 (H2a/H2b) los avisos por rol de la planta guardan `unload_requests.read` (el que exige `UnloadRequestPolicy::view`) y la conciliación acordada al proponente, `conciliations.manage`; `crew.*` y los de dirección siguen sin permiso.
- **Destinatarios**: por permiso = todos los usuarios activos de la organización con el permiso, también con correo placeholder; sin usuarios, sin fila (el correo de respaldo a la organización no tiene equivalente). Por rol, usuario y vínculo = los mismos usuarios que resuelve el envío actual, **sin** el filtro de correo placeholder (es un filtro del correo, plan "Complexity Tracking"). Por dirección (Clarification 19, T022 H1) = si el destinatario registrado trae `user_id`, esa cuenta; si solo hay dirección, los usuarios activos con ella, sin distinguir mayúsculas, **de las organizaciones que participan** (`UnloadRequest::participatingOrganizationIds()` / `ManifestLoad::participatingOrganizationIds()`, mismas partes que el acceso al elemento).
- **`event_key`**: con versión natural del elemento cuando existe. Donde no existe (marcados con †) la clave es `{código}:{elemento}:{sha1 del contenido}:{segundo del envío}`: fija para los reintentos del job (la clave viaja armada en el job) y para dos despachos iguales en el mismo segundo.
- **Texto**: códigos o números del elemento, nombres de organizaciones y, desde la Clarification 16, nombres de residuos ("Aceite usado (RES-0001)") y de tratamientos (FR-002). Nunca nombres de personas (conductor, auxiliar, firmante), motivos, notas, sedes ni placas.
- **Criticidad**: todos `NORMAL` hasta que la spec 024 decida cuáles son críticos (no es decisión de esta spec).

| code | Origen (clase · punto de disparo) | Destinatarios | Permiso | event_key | href |
|---|---|---|---|---|---|
| `service_request.submitted` | ServiceRequestSubmitted · `ServiceRequestController::submit` | org. destinataria (`counterparty`) | service_requests.evaluate | `…:{id}:{updated_at}` | `/admin/service-requests/{id}` |
| `service_request.intermediary_approved` | ServiceRequestIntermediaryApproved · `ServiceRequestDecisionService` | Gestor de la cadena | service_requests.evaluate | `…:{id}:{intermediary_decided_at}` | `/admin/service-requests/{id}` |
| `service_request.approved` | ServiceRequestDecided (aprobada) · `ServiceRequestDecisionService` | Generador; copia al Subgestor en la cadena | service_requests.read (Generador) / .evaluate (Subgestor) | `…:{id}:{decided_at}` | `/admin/service-requests/{id}` |
| `service_request.rejected` | ServiceRequestDecided (rechazada) · ídem | ídem | ídem | `…:{id}:{decided_at}` | `/admin/service-requests/{id}` |
| `collection.removed_by_generator` | CollectionRemovedByGenerator · `ServiceRequestController::cancel` | org. que programa | transport_schedules.update | `…:{route_id}:{request_code}` | `/admin/collection-routes/{route_id}` |
| `collection.scheduled` | CollectionSchedule CONFIRMED · `CollectionRouteLifecycle` | Generador | service_requests.read | † | `/admin/service-requests/{id}` |
| `collection.rescheduled` | CollectionSchedule UPDATED · ídem | Generador | service_requests.read | † | `/admin/service-requests/{id}` |
| `collection.removed` | CollectionSchedule REMOVED · ídem | Generador | service_requests.read | † | `/admin/service-requests/{id}` |
| `collection.cancelled` | CollectionSchedule CANCELLED · ídem | Generador | service_requests.read | † | `/admin/service-requests/{id}` |
| `collection.not_collected` | CollectionSchedule NOT_COLLECTED · `CollectionRouteExecution` | Generador | service_requests.read | † | `/admin/service-requests/{id}` |
| `collection.reassigned` | CollectionSchedule REASSIGNED · `CollectionRouteReassignmentNotifier` | Generador (un aviso con sus servicios) | service_requests.read | † | `/admin/service-requests/{id}` (uno) o `/admin/service-requests` (varios) |
| `crew.assigned` | CrewAssignmentChanged ENTERED · `CollectionRouteReassignmentNotifier` | cuenta ligada a la ficha (activa) | — | † | `/admin/collection-routes/{route_id}` |
| `crew.unassigned` | CrewAssignmentChanged LEFT · ídem | ídem | — | † | `/admin/my-routes` |
| `crew.changed` | CrewAssignmentChanged CHANGED · ídem | ídem | — | † | `/admin/collection-routes/{route_id}` |
| `unload_request.resources_changed` | UnloadRequestResourcesChanged RESOURCES_CHANGED · `CollectionRouteReassignmentNotifier` | roles LOGÍSTICA, ADMINISTRADOR, OPERACIONES de la planta | unload_requests.read | † | `/admin/unload-requests/{id}` |
| `unload_request.lines_added` | ídem LINES_ADDED | ídem | unload_requests.read | † | ídem |
| `unload_request.lines_removed` | ídem LINES_REMOVED | ídem | unload_requests.read | † | ídem |
| `unload_request.cancelled` | ídem CANCELLED | ídem | unload_requests.read | † | ídem |
| `collection.additional_waste` | AdditionalWasteAdded · `CollectionStopAdditionalWaste` | roles LOGÍSTICA, ADMINISTRADOR de la planta | unload_requests.read | `…:{unload_request_id}:{item_id}` | `/admin/unload-requests/{id}` |
| `waste_evaluation.requested` | WasteEvaluationRequested · `WasteEvaluationRequestController::store/forward` | destinatario (Gestor o Subgestor) | treatment_approvals.evaluate (Gestor) / .create (Subgestor) | `…:{evaluation_request_id}` | `/admin/evaluation-requests/{id}` |
| `waste_evaluation.assigned` | WasteEvaluationAssigned · `assignTreatment` (reenvío) | Subgestor que reenvió | treatment_approvals.create | `…:{evaluation_request_id}` | `/admin/evaluation-requests/{parent_id}` |
| `waste_evaluation.declined` | WasteEvaluationDeclined · `decline` | quien la pidió | wastes.update (Generador) / treatment_approvals.create (Subgestor) | `…:{evaluation_request_id}` | Generador `/admin/wastes/{waste_id}`; Subgestor `/admin/evaluation-requests/{parent_id}` |
| `waste.intermediary_technical_pending` | WasteIntermediaryTechnicalPending · `WasteTreatmentApprovalController`, `PreapprovedTreatmentInheritanceService` | Subgestor de la cadena | treatment_approvals.evaluate | `…:{approval_id}:{technical_approved_at}` | `/admin/treatment-approvals/{approval_id}` |
| `waste.rejected` | WasteRejected · `WasteController::reject` | Generador | wastes.update | `…:{waste_id}:{updated_at}` | `/admin/wastes/{id}` |
| `relationship.created` | GeneratorRelationshipCreated · `GeneratorGestor/SubgestorRelationshipController::createOrReactivate` | usuarios activos del Generador con el permiso | generator_gestor_relationships.read / generator_subgestor_relationships.read | `…:{gestor\|subgestor}:{relationship_id}:{authorized_at}` | `/admin/linked-organizations/gestores` o `/subgestores` |
| `conciliation.awaiting_response` | ConciliationAwaitingResponse · `ConciliationService` | org. a la que le toca | conciliations.manage | `…:{uuid}:proposal:{proposal_id}` | `/admin/conciliations/{uuid}` |
| `conciliation.agreed` | ConciliationAgreed · `ConciliationService` | quien propuso (usuario activo y aún en la organización que propuso); si no, esa organización por permiso | conciliations.manage | `…:{uuid}` | `/admin/conciliations/{uuid}` |
| `reception.scheduled` | ReceptionSchedule SCHEDULED · `PlantReceptionScheduleService` | cuenta del destinatario (`user_id`); si solo hay dirección, usuarios activos con ella de las organizaciones de la solicitud | — | `…:{recipient_id}` | `/admin/unload-requests/{unload_request_id}` |
| `reception.changed` | ReceptionSchedule CHANGED · ídem | ídem | — | `…:{recipient_id}` | ídem |
| `reception.cancelled` | ReceptionSchedule CANCELLED · ídem | ídem | — | `…:{recipient_id}` | ídem |
| `manifest_load.signed` | ManifestLoadSigned · `ManifestLoadDeliveryService` (INITIAL y RESEND) | cuenta del destinatario (`user_id`); si solo hay dirección, usuarios activos con ella de las organizaciones del manifiesto | — | `…:{manifest_load_id}` (el reenvío no repite) | `/admin/manifest-loads/{id}` |
| `weight_distribution.pending` | WeightDistributionPending · listener `NotifyWeightDistributionPending` | transportadora | weight_distributions.manage | `…:{uuid}` | `/admin/weight-distributions/{uuid}` |
| `certificate.pending_enablement` | CertificatePendingEnablement · listener | Subgestor | certificates.manage | `…:{uuid}:v{version_number}` | `/admin/certificates/{uuid}` |
| `certificate.available` | CertificateAvailable · listener | Generador | certificates.read | `…:{uuid}:v{version_number}` | `/admin/certificates/{uuid}` |
| `certificate.correction_requested` | CertificateCorrectionRequested · listener | gestor emisor | certificates.manage | `…:{uuid}:{delivery_event_id}` | `/admin/certificates/{uuid}` |
| `certificate.correction_answered` | CertificateCorrectionAnswered · listener | Subgestor | certificates.manage | `…:{uuid}:{delivery_event_id}` | `/admin/certificates/{uuid}` |

**Fuera de la bandeja (FR-006, verificado)**: `UserInvitationNotification` (`UserInvitation::send`), `InvitationRevokedNotification` (reenvío de invitación de la carga masiva, `GeneratorBulkImportInvitedEmailController`, que además reenvía `UserInvitation`), `PasswordRecoveryCodeNotification`, `PasswordResetConfirmationNotification`. `ManifestLoadIntegrityMismatch` es una excepción, no un aviso. `ConciliationMail`, `CertificateNotification` son base o soporte.

## Estados (por usuario)

```
creada ──► NO LEÍDA ──abrir / marcar──► LEÍDA ──marcar no leída──► NO LEÍDA
                └──archivar──► ARCHIVADA (también leída) ──desarchivar──► LEÍDA
LEÍDA o ARCHIVADA con más de 30 días ──depuración diaria──► (borrada)
NO LEÍDA con más de 180 días ──depuración diaria──► (borrada)   (Clarification 20)
cualquiera, si el usuario está desactivado o borrado ──depuración diaria──► (borrada)
```
