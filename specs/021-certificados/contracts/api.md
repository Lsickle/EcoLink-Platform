# API Contract: Certificados (spec 021)

Prefijo `/api/admin` con Sanctum, salvo §9 (público). Lo invisible responde **404** con el cuerpo estándar. Errores con código: 422 `{code, message, errors}` y 409 `{code, message}`.

## 1. `GET certificates?tab=&page=&generator_id=&branch_id=&service_request_id=&waste_id=&from=&to=`

- **Pestañas por perspectiva**:
  - gestor: `drafts | issued | correction | revoked`;
  - Subgestor: `to_enable | retained | enabled | correction | revoked` (todo certificado visible del Subgestor cae en alguna);
  - generador (y matriz): `available | revoked | third_party` (`third_party` en solo lectura: sus solicitudes con certificado del tercero vigente, `can_upload=false`);
  - transportador con descargues externos (rol TRANSPORTER o dueña de alguna recepción EXTERNAL): `third_party` (solicitudes por certificado del tercero y ya subidos); `TRANSPORTER`;
  - staff: `drafts | issued | revoked`.

  Una organización con varias perspectivas (p. ej. gestor y Subgestor a la vez) ve la **unión** de sus pestañas, en el orden de sus perspectivas (GESTOR, SUBGESTOR, PARENT o GENERATOR, TRANSPORTER; el staff solo STAFF). Una pestaña homónima de dos perspectivas (`correction`, `revoked`, `third_party`) muestra la unión de ambos conjuntos.

  `tab` es opcional: sin él se usa la primera pestaña de la unión. Pestaña desconocida → 422; pestaña válida pero de otra perspectiva → vacía. `meta.perspective` (`GESTOR|SUBGESTOR|GENERATOR|PARENT|TRANSPORTER|STAFF`, la principal del actor: la primera de `meta.perspectives`), `meta.perspectives` (todas, la principal primero) y `meta.counts` por pestaña visible (la unión); paginación ≤ 50.
- **Fechas**: `from`/`to` filtran por `issued_at`; en `drafts`, por `created_at`.
- **Solicitud**: además de `service_request_id`, acepta `service_request_code` (texto exacto).
- **Fila de `third_party`**: `{service_request{id,uuid,code}, generator{id,name}, branch{id,name}, external_gestors: [{id, name, has_current_certificate}], last_uploaded_at|null, can_upload}`. Una fila por solicitud; aplican los filtros `generator_id`, `branch_id`, `service_request_id`, `service_request_code` (no `waste_id` ni fechas). El generador solo ve la fila cuando ya hay un certificado del tercero vigente.

## 1b. `GET certificates/filters`

Opciones de los filtros salidas solo de lo visible para el actor: `{"generators": [{id,name}], "branches": [{id,name,generator_id}], "wastes": [{id,name}]}` (precedente: `conciliations/filters`).
- **Fila**: `{uuid, certificate_code|null, status{code,name}, delivery_status|null, is_expired, version_number, service_request{id, uuid, code}, generator{id,name}, branch{id,name}, gestor{id,name}, subgestor{id,name}|null, waste_count, total_kg, issued_at, expires_at, perspective: "GESTOR|SUBGESTOR|GENERATOR|PARENT|STAFF"}`.

## 2. `GET certificates/{uuid}`

```json
{
  "data": {
    "uuid": "…", "certificate_code": "CER-2026-000001|null", "status": {"code": "DRAFT", "name": "Borrador"},
    "delivery_status": null, "is_expired": false, "version": 2, "version_number": 1,
    "service_request": {"uuid": "…", "code": "…"}, "generator": {…}, "branch": {…}, "gestor": {…}, "subgestor": {…}|null,
    "items": [{"id": 1, "waste": {"id": 5, "name": "…", "streams": "Y12", "hazard": "Tóxico"}, "quantity_kg": "120.500",
               "treatment": {"id": 3, "name": "Incineración"}, "disposal_method": "…",
               "first_received_on": "2026-11-20", "treated_from": null, "treated_until": null,
               "sources": [{"reception_uuid": "…", "route_code": "…", "quantity_kg": "100.000"}]}],
    "issued_at": null, "expires_at": null, "signer": null,  // emitido: {"name", "document_type", "document_number", "signed_at"}
    "replaces": {"uuid": "…", "certificate_code": "…"}|null, "replaced_by": {"uuid": "…"}|null,
    "timeline": [{"type": "DRAFT_CREATED|DRAFT_SAVED|ISSUED|ENABLED|RETAINED|CORRECTION_REQUESTED|CORRECTION_ANSWERED|REVOKED|NEW_VERSION|DOWNLOADED", "at": "…", "user": {"name": "…"}|null, "organization": {"name": "…"}, "detail": {"note": "…"}}],
    "permissions": {"edit": true, "sign": true, "enable": false, "retain": false, "request_correction": false, "answer_correction": false, "revoke": false, "download": false}
  }
}
```

Las notas de retención y corrección, y el motivo de revocación (evento `REVOKED`, `detail.reason`), solo se incluyen para el gestor, el Subgestor y el staff (Clarification 28); el generador ve el evento `REVOKED` sin motivo. El generador ve la línea de tiempo desde que el certificado le quedó disponible.

## 3. `PUT certificates/{uuid}` (guardar borrador)

- **Body**: `{"expected_version": 2, "items": [{"id": 1, "disposal_method": "…", "treated_from": "2026-11-21", "treated_until": "2026-11-22"}]}`.
- **200** detalle; **409** `CERTIFICATE_CHANGED`; **422** `NOT_DRAFT`, `UNKNOWN_ITEM`, validación por ítem (`errors["items.0.treated_from"]`: antes de la recepción, futura, desde > hasta).

## 4. `POST certificates/{uuid}/issue` (firmar y emitir)

- **Body**: `{"expected_version": 3, "signature": "data:image/png;base64,…", "signer_name": "…", "signer_document_type": "CC"  /* uno de MANIFEST_SIGNER_DOCUMENT_TYPES */, "signer_document_number": "…"}`.
- **200** detalle en ISSUED, con `certificate_code`, `issued_at`, `expires_at`, `delivery_status`.
- **422** `INCOMPLETE_DATES` con `items: [id, …]` (ítems sin fechas completas o sin método de disposición), `NOT_DRAFT`, `INVALID_SIGNATURE`, `SOURCES_NOT_CONFIRMED` (T042 H1, ECO-441: alguna fuente pertenece a una distribución anulada o no confirmada; no consume número ni deja archivos); **409** `CERTIFICATE_CHANGED`; **403** rol fuera de la transición o actor sin rol ADMINISTRADOR, OPERACIONES o TECNICO_AMBIENTAL aunque el motor tenga otros (T042 H9).
- Orden: distribuciones de las fuentes bloqueadas `FOR SHARE` → certificado `FOR UPDATE` → `NOT_DRAFT` → `CERTIFICATE_CHANGED` → `SOURCES_NOT_CONFIRMED` → fechas → firma. Defensa en profundidad: trigger `certificates_issue_requires_confirmed_sources`.

## 5. `GET certificates/{uuid}/pdf`

Descarga del PDF emitido (`Content-Disposition: attachment; filename="CER-2026-000001.pdf"`), `nosniff`; registra la descarga. 404 si no es visible o el actor generador no lo tiene disponible.

## 6. Entrega por el Subgestor

- `POST certificates/{uuid}/enable` `{expected_version}` → AVAILABLE.
- `POST certificates/{uuid}/retain` `{expected_version, note}` → RETAINED.
- `POST certificates/{uuid}/request-correction` `{expected_version, note}` → CORRECTION_REQUESTED.
- `POST certificates/{uuid}/answer-correction` `{expected_version, note}` (gestor) → PENDING_ENABLEMENT.
- **422** `INVALID_DELIVERY_STATE`, `NOT_ISSUED`, nota vacía; **409** `CERTIFICATE_CHANGED`; **403** si no es el Subgestor (o el gestor en `answer-correction`).

## 7. `POST certificates/{uuid}/revoke`

- **Body**: `{expected_version, reason}` (1–2000).
- **200** detalle REVOKED con `replaced_by` (el nuevo borrador, creado en la misma transacción).
- **422** `NOT_ISSUED`, `EXPIRED`, motivo; **409**; **403** si no es Administrador del emisor ni Administrador de EcoLink.

## 8. Certificado del tercero

- `GET service-requests/{uuid}/third-party-certificates` → `{"data": [{"uuid", "external_gestor": {"id","name"}, "external_certificate_number", "external_issued_on", "external_gestor_name", "is_current", "replacement_reason", "uploaded_by": {"name"}, "created_at", "permissions": {"replace", "download"}}]}` (versiones por gestor externo, la vigente primero).
- `POST service-requests/{uuid}/third-party-certificates` (multipart) `{external_gestor_organization_id, file, external_certificate_number, external_issued_on, external_gestor_name, replacement_reason?}` → 201. **422** `NOT_EXTERNAL`, `NOT_READY` (sin distribución confirmada), `REASON_REQUIRED`, archivo.
- `GET third-party-certificates/{uuid}/file` → descarga como adjunto (`nosniff`), registrada en la auditoría (`THIRD_PARTY_CERTIFICATE_DOWNLOADED`; no hay tabla de descargas del tercero).
- `replacement_reason` (T042 H10, decisión del usuario 2026-11-25): solo con valor para la organización que subió esa versión (la transportadora), el Subgestor de la solicitud y el staff; el generador y la matriz ven el certificado de inmediato pero reciben `replacement_reason: null`.
- Lo ven el staff, la transportadora (los que ella subió), el generador, su matriz y el Subgestor de la solicitud; otro → 404. `permissions.replace` solo en el vigente y para la transportadora que puede subir. La validación del cuerpo (archivo, fechas) corre antes del 404 de la solicitud.

## 9. Verificación pública (sin sesión)

- `GET /api/public/certificates/verify/{token}` (limitador `certificate-verify`).
- **200** (objeto plano, sin envoltorio `data`): `{"certificate_code", "status": "VALID|REVOKED|REPLACED|EXPIRED", "issued_at", "expires_at", "generator_name", "gestor_name", "items": [{"waste_name", "quantity_kg", "treated_from", "treated_until"}], "replaced_by_url": "…|null"}`.
- `replaced_by_url` (T042 H2, decisión del usuario 2026-11-25): con `status = REPLACED`, el enlace a la verificación de la versión nueva solo si esa versión ya está disponible al generador (`made_available_at` no nulo); si sigue por habilitar o retenida por el Subgestor, `REPLACED` con `replaced_by_url: null`. Si el token de la versión nueva no se puede descifrar (APP_KEY rotada; T042 H4), también `null` (se reporta, no 500).
- **404**: cuerpo idéntico para token inexistente, mal formado o borrador; la ruta acepta cualquier token (`where('token', '.*')`, T042 H11), así que uno con barras o puntos da el mismo 404. **429** al superar el límite, también con `Cache-Control: no-store` y `X-Robots-Tag: noindex` (T042 H11) y `Retry-After`.
- Cabeceras `Cache-Control: no-store`, `X-Robots-Tag: noindex` (también en el 404). Sin cookies de sesión ni XSRF (la ruta no pasa por el middleware stateful de Sanctum).
- 404: `{"message": "No se encontró el certificado."}`.

## 10. Integración

- `UnloadReceptionResource` y `WeightDistributionResource` no cambian de forma; `POST weight-distributions/{uuid}/annul` puede responder **422 `CERTIFIED`** (ECO-441).
- `WeightDistributionResource.permissions.annul` es false si la distribución respalda un certificado emitido vigente.
