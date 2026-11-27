# Data Model: Historial de correos (spec 024)

Migraciones `2026_11_28_00000{1..2}`.

## 1. `notifications` (nueva, nombre canónico, forma reducida)

| Columna | Tipo | Notas |
|---|---|---|
| id, uuid | | |
| mail_key | varchar(80) UNIQUE | `{notification_send_id}:{16 hex del sha256 de la dirección}`: estable entre reintentos del mismo envío y destinatario; `resend:{uuid}` en reenvíos. No sale en el correo |
| notification_send_id | varchar(80) NULL, INDEX | id de la notificación de Laravel (todas las entradas de un envío); NULL en reenvíos (code review 6) |
| channel | varchar(10) CHECK = 'EMAIL' | |
| mail_type | varchar(80) | clave de la clase (p. ej. `service_request.submitted`, `account.password_recovery_code`) |
| category | varchar(10) CHECK IN ('BUSINESS','ACCOUNT') | |
| notification_event_id | FK NULL SET NULL | para avisos de negocio |
| recipient_user_id | FK users NULL SET NULL | |
| recipient_email | varchar(255) | dirección del momento del envío |
| recipient_kind | varchar(20) DEFAULT 'ADDRESS' CHECK IN ('USER','ORGANIZATION_EMAIL','ADDRESS') | cómo se resolvió el destinatario, para revalidarlo al reenviar (revisión de seguridad M1) |
| organization_id | FK organizations NULL SET NULL | organización del destinatario o del punto de envío |
| subject | varchar(255) | |
| text_body | text | enmascarado en ACCOUNT |
| html_body | text NULL | solo BUSINESS (CHECK); se anula a los 90 días (M3) |
| attachments | jsonb DEFAULT '[]' | `[{name, mime, size, sha256, file_id?}]` |
| status | varchar(10) CHECK IN ('QUEUED','SENT','FAILED') | caché del último evento |
| attempts | smallint DEFAULT 0 | |
| sent_at, failed_at | timestamptz NULL | |
| last_error | varchar(500) NULL | |
| parent_notification_id | FK notifications NULL SET NULL | reenvío; queda NULL cuando el original vence (M3) |
| triggered_by_user_id | FK users NULL SET NULL | quien reenvió |
| created_at, updated_at | | |

Índices: (`created_at` DESC), (`status`, `created_at`), (`recipient_email`), (`organization_id`, `created_at`), (`mail_type`). Trigger `notifications_immutable`: solo `status`, `attempts`, `sent_at`, `failed_at`, `last_error`, `updated_at` pueden cambiar, más las FK SET NULL al borrarse su fila. Con `ecolink.mail_prune = on`: DELETE solo de filas con más de 12 meses (B5) y anular `html_body` solo en filas con más de 90 días (M3). Excepción: una entrada creada por un fallo antes de armar el correo (`subject = ''` y `text_body = ''`) recibe su contenido una vez. TRUNCATE bloqueado. Un correo de cuenta que no implementa `MasksMailHistory` guarda `text_body` = "Cuerpo no guardado: este tipo de correo no declara sus datos sensibles." (M2).

## 2. `notification_deliveries` (nueva, solo inserción)

| Columna | Tipo |
|---|---|
| id | |
| notification_id | FK CASCADE |
| event_type | varchar(10) CHECK IN ('QUEUED','ATTEMPT','ACCEPTED','FAILED') |
| attempt | smallint |
| occurred_at | timestamptz |
| external_message_id | varchar(255) NULL |
| error_message | varchar(500) NULL |

Trigger sin UPDATE; DELETE solo con `ecolink.mail_prune = on` y si la entrada ya no existe o tiene más de 12 meses (cascada de la depuración). TRUNCATE bloqueado.

## Flujo

```
NotificationSending(mail) → contexto (clase, notificable, org, categoría)
MessageSending → notifications (por destinatario, upsert por mail_key) + ATTEMPT
MessageSent    → ACCEPTED, status SENT
JobExceptionOccurred/JobFailed → FAILED (motivo)      cierre diario → FAILED "sin confirmación"
```

## 3. Inventario de correos (T002, 2026-11-26)

`app/Notifications` tiene 30 archivos: **27 notificaciones concretas**, todas `ShouldQueue` y con `via() = ['mail']`, más `CertificateNotification` (abstracta, base de las 4 de certificados), `ConciliationMail` (helper de formato) y `ManifestLoadIntegrityMismatch` (excepción). **Ningún correo sale por fuera de notificaciones**: no hay `Mailable`, `Mail::` ni `Password::sendResetLink` en `app/`. Envíos a ruta anónima (`Notification::route('mail', …)` o `AnonymousNotifiable`): `OrganizationNotifier` (correo de la organización), relaciones Generador–Gestor/Subgestor (correo del Generador), `GeneratorBulkImportInvitedEmailController` (correo anterior, `InvitationRevoked`), `ManifestLoadDeliveryService` y `PlantReceptionScheduleService` (destinatario por dirección).

**BUSINESS** (implementan `InboxNotification`; `mail_type` = `toInbox()->eventCode`, que es un `notification_events.code`; HTML y texto; sin secretos):

| Clase | mail_type | Adjuntos |
|---|---|---|
| AdditionalWasteAddedNotification | collection.additional_waste | — |
| CertificateAvailableNotification | certificate.available | — |
| CertificateCorrectionAnsweredNotification | certificate.correction_answered | — |
| CertificateCorrectionRequestedNotification | certificate.correction_requested | — |
| CertificatePendingEnablementNotification | certificate.pending_enablement | — |
| CollectionRemovedByGeneratorNotification | collection.removed_by_generator | — |
| CollectionScheduleNotification | collection.scheduled / rescheduled / removed / cancelled / not_collected / reassigned | — |
| ConciliationAgreedNotification | conciliation.agreed | — |
| ConciliationAwaitingResponseNotification | conciliation.awaiting_response | — |
| CrewAssignmentChangedNotification | crew.assigned / unassigned / changed | — |
| GeneratorRelationshipCreatedNotification | relationship.created | — |
| ManifestLoadSignedNotification | manifest_load.signed | PDF firmado (metadatos + `file_id` = `manifest_loads.pdf_file_id`) |
| ReceptionScheduleNotification | reception.scheduled / changed / cancelled | — |
| ServiceRequestDecidedNotification | service_request.approved / rejected | — |
| ServiceRequestIntermediaryApprovedNotification | service_request.intermediary_approved | — |
| ServiceRequestSubmittedNotification | service_request.submitted | — |
| UnloadRequestResourcesChangedNotification | unload_request.resources_changed / lines_added / lines_removed / cancelled | — |
| WasteEvaluationAssignedNotification | waste_evaluation.assigned | — |
| WasteEvaluationDeclinedNotification | waste_evaluation.declined | — |
| WasteEvaluationRequestedNotification | waste_evaluation.requested | — |
| WasteIntermediaryTechnicalPendingNotification | waste.intermediary_technical_pending | — |
| WasteRejectedNotification | waste.rejected | — |
| WeightDistributionPendingNotification | weight_distribution.pending | — |

Los 36 `notification_events` quedan cubiertos por estas 23 clases.

**ACCOUNT** (cuenta y seguridad; solo texto enmascarado, sin HTML; no se reenvían):

| Clase | mail_type | Secretos (`MasksMailHistory::mailSecrets()`) | Adjuntos |
|---|---|---|---|
| UserInvitationNotification (`ShouldBeEncrypted`) | account.user_invitation | token de activación (va en la URL `/accept-invitation?token=`) | — |
| InvitationRevokedNotification (`ShouldBeEncrypted`) | account.invitation_revoked | ninguno | — |
| PasswordRecoveryCodeNotification | account.password_recovery_code | código OTP de 6 dígitos | — |
| PasswordResetConfirmationNotification | account.password_reset_confirmation | ninguno | — |

No hay correos con contraseña temporal. Un correo que no venga de una notificación (hoy no existe) se registraría como ACCOUNT, `mail_type = other`, con el filtro genérico.
