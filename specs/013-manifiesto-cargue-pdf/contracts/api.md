# API Contract: Spec 013

Prefijo `/api/admin`. Auth Sanctum.
- Errores de validación: 422 `{message, errors}`.
- Conflicto de versión: 409 `{message, manifest_load}` en los manifiestos y `{message, collection_route}` en los recorridos.
- Sin permiso o sin acceso: 403.

Fechas en ISO 8601 UTC; `retention.until` en `Y-m-d` (America/Bogota).

**Quién es quién**:
- **Transportador**: la organización que programa (`carrier_organization_id`), con usuarios ADMINISTRADOR o LOGÍSTICA. Registra las dos firmas en sitio (FR-020), corrige y reenvía.
- **Generador**: el dueño de la sede de la recolección. Lee y descarga, y nunca ve la planta fuera del flujo directo (D9/D10, P1). Un usuario suyo con `manifest_loads.sign` puede firmar **solo como encargado**, de forma remota desde su cuenta (FR-020, P9). No reenvía (P7).
- **Planta**: la organización dueña de la sede de destino. Solo lee y descarga.
- **Gestor de la cadena**: solo lee, y solo si la 012 ya le muestra esa recolección.
- **Personal de EcoLink**: lee todo, descarga, reenvía, ve la IP y el user agent de las firmas, y es el único que lista los vencidos. **No firma en ningún rol** (cuarta ronda, M1: 403).

## Recorridos (ajustes)

### POST `/collection-routes/{route}/stops/{stop}/collect` (ajustado, FR-001)

El cuerpo no cambia: `{ expected_version, items: [{ transport_schedule_item_id, actual_quantity }] }`.
- Nuevo: 422 en `items` si todas las cantidades son 0: "Si no se recogió nada, márquela No recogido".
- La respuesta `collection_route` trae, en cada parada de recolección, un `manifest_load: { id, manifest_number, status: { code, name }, signatures_done: 0|1|2 } | null`. Después de `collect` es el manifiesto recién generado, en `GENERATED`.

### POST `/collection-routes/{route}/stops/{stop}/correct-quantities` (nuevo, FR-011, US4)

```json
{ "expected_version": 7, "reason": "Pesaje en báscula de la sede corrigió el valor",
  "confirm_void": true,
  "items": [{ "transport_schedule_item_id": 3001, "actual_quantity": 115 }] }
```

- Solo el transportador (`CollectionRoutePolicy::manage`), con el recorrido `EJEC`, la parada `COLLECTED` y su descargue `PENDING` (P4). Si no se cumple, 422 en `stop`.
- `reason` es obligatorio (de 3 a 2000 caracteres).
- Si el manifiesto vigente tiene al menos una firma y falta `confirm_void: true`, responde 422 con `errors.confirm_void: ["Se anulará el manifiesto MAN-2026-000123 (Firmado) y habrá que firmar uno nuevo."]` y `code: "CONFIRM_VOID_REQUIRED"`.
- Respuesta 200: `{ collection_route, voided_manifest_load: { id, manifest_number }, manifest_load: { id, manifest_number, status } }`. El anterior queda `VOIDED` con `replaced_by_manifest_load_id`.

### POST `/collection-routes/{route}/stops/{stop}/unload` (ajustado, FR-014)

Nuevo 422 de RN-193:

```json
{
  "message": "Falta el manifiesto firmado de 2 recolecciones de este descargue.",
  "errors": { "manifests": ["Falta el manifiesto firmado de: parada 2 (Clínica Norte · Sede Calle 80 · MAN-2026-000123, Parcialmente firmado); parada 5 (Hotel Sur · Principal · sin manifiesto)."] },
  "missing_manifests": [
    { "stop_id": 902, "stop_sequence": 2, "generator": "Clínica Norte", "branch": "Sede Calle 80",
      "manifest_load_id": 77, "manifest_number": "MAN-2026-000123", "status": { "code": "PARTIALLY_SIGNED", "name": "Parcialmente firmado" } },
    { "stop_id": 905, "stop_sequence": 5, "generator": "Hotel Sur", "branch": "Principal",
      "manifest_load_id": null, "manifest_number": null, "status": null }
  ]
}
```

No se exige manifiesto a las recolecciones `NOT_COLLECTED` ni `CANCELLED`. `SIGNED` e `IN_TRANSIT` cuentan como firmado (P11).

## Manifiestos

### GET `/manifest-loads` (ajustado, US5)

- Parámetros: `search`, `status` (incluye `VOIDED`), `retention` (`active` | `expired`), `organization_id` (solo para el personal de EcoLink), `page` y `per_page` (como máximo 50).
- La lista se filtra por acceso (research R7). Un Generador solo ve los manifiestos de sus sedes.
- Cada fila trae `id, manifest_number, status, generator: {id, legal_name}, branch: {id, name}, carrier: {id, legal_name}, vehicle: {plate_number}, collected_at, signed_at, retention: {until, expired}, is_voided, replaced_by: {id, manifest_number}|null`. **No trae planta.**

### GET `/manifest-loads/retention-expired` (nuevo, FR-022, US6)

Solo el personal de EcoLink; para cualquier otro, 403. Parámetros: `organization_id`, `year` (año de `retention_until`), `page` y `per_page`. Ordena por `retention_until` ascendente. Usa las mismas filas que el listado e incluye los anulados (RN-MAN-022).

### GET `/manifest-loads/{id}` (ajustado, US5)

Usa `ManifestLoadPresenter` y nunca serializa el modelo completo.

```json
{
  "manifest_load": {
    "id": 77, "manifest_number": "MAN-2026-000123", "version": 3,
    "status": { "code": "SIGNED", "name": "Firmado" },
    "flow": { "plant_masked": true },
    "generator": { "id": 77, "legal_name": "Clínica Norte", "tax_id": "900…" },
    "branch": { "id": 140, "name": "Sede Calle 80", "address": "Cl 80 # 20-10", "municipality": "Bogotá" },
    "carrier": { "id": 31, "legal_name": "Subgestor S", "tax_id": "901…" },
    "vehicle": { "plate_number": "TSX123" },
    "driver": { "full_name": "Pedro Gómez", "document_type": "CC", "document_number": "1012…" },
    "destination_plant": null,
    "collected_at": "2026-11-12T15:20:00Z",
    "items": [
      { "line_number": 1, "waste": { "name": "Biosanitarios", "code": "A4020" },
        "classification": { "stream": "Y1", "hazard": ["Infeccioso"] },
        "quantity": "120.000", "unit": "KG", "actual_weight_kg": "120.000", "actual_volume_m3": null }
    ],
    "signatures": [
      { "role": "GENERATOR_REPRESENTATIVE", "signer_name": "Ana Ruiz", "signer_document_type": "CC", "signer_document_number": "52…",
        "is_registered_contact": false, "signed_at": "2026-11-12T15:24:10Z",
        "capture_mode": "ON_SITE", "recorded_by": { "id": 12, "name": "Logística S" } },
      { "role": "DRIVER", "signer_name": "Pedro Gómez", "signer_document_type": "CC", "signer_document_number": "1012…",
        "is_registered_contact": true, "signed_at": "2026-11-12T15:25:02Z",
        "capture_mode": "ON_SITE", "recorded_by": { "id": 12, "name": "Logística S" } }
    ],
    "next_signer": null,
    "document": { "document_hash": "3f9a…", "file_sha256": "b71c…", "file_size_bytes": 184233, "template_version": "v1", "pdf_available": true },
    "retention": { "until": "2031-11-12", "expired": false },
    "void": null,
    "replaced_by": null,
    "replaces": null,
    "deliveries": [
      { "id": 5, "kind": "INITIAL", "requested_at": "2026-11-12T15:25:03Z", "requested_by": null,
        "recipients": [
          { "id": 41, "display_name": "Ana Ruiz (encargado)", "email": null, "source": "SIGNER", "status": "NO_EMAIL", "sent_at": null },
          { "id": 42, "display_name": "María López", "email": "mlopez@clinica.co", "source": "GENERATOR_LOGISTICA", "status": "SENT", "sent_at": "2026-11-12T15:25:40Z" }
        ] }
    ],
    "signer_defaults": null,
    "permissions": { "can_sign": false, "signable_roles": [], "can_resend": true, "can_download": true }
  }
}
```

- **Planta**: `destination_plant: { name, address } | null`. Es `null` para el Generador cuando el flujo no es directo, o cuando no se puede probar que lo sea (falla cerrado). Los demás roles la ven (R7). `flow.plant_masked` indica si el PDF la omite (P1).
- `next_signer`: `"GENERATOR_REPRESENTATIVE" | "DRIVER" | null`. En `GENERATED`/`PARTIALLY_SIGNED` también trae `preview` (la instantánea) para la vista previa HTML.
- Solo para el personal de EcoLink, cada firma suma `ip_address` y `user_agent` (P10).
- `capture_mode`: `"ON_SITE" | "REMOTE"` (P9). Lo ven todos los que ven el manifiesto, con `recorded_by`; la web muestra "Firma remota · registrada por {nombre}".
- `permissions.can_sign` es true si el actor puede firmar el `next_signer` actual. `permissions.signable_roles` lista los roles que el actor podría firmar: `["GENERATOR_REPRESENTATIVE","DRIVER"]` para el transportador y el personal de EcoLink; `["GENERATOR_REPRESENTATIVE"]` para un usuario del Generador con `manifest_loads.sign`; `[]` para el resto. Así, un usuario del Generador ve `can_sign: false` cuando el siguiente es el conductor.
- `signer_defaults`: solo para un usuario del Generador que puede firmar como encargado; `{ person_id, signer_name, signer_document_type, signer_document_number }` de su persona (`users.person_id`), para precargar el pad. `null` para los demás.
- `preview` también llega al usuario del Generador que puede firmar (ya enmascarada fuera del flujo directo).
- **No hay URL ni id de la imagen de firma** (R7.4).
- `void`: `{ reason, voided_at, voided_by: {id, name} }`. `replaced_by` y `replaces`: `{ id, manifest_number, status }`. Se muestran si el actor tiene acceso al otro manifiesto, y siempre lo tiene, porque es de la misma recolección.
- `deliveries` y `recipients`: el Generador ve los destinatarios de su organización y el del encargado; el transportador y el personal de EcoLink los ven todos. El correo de un usuario de otra organización se enmascara: `m***@clinica.co`.

### POST `/manifest-loads/{id}/signatures` (nuevo, reemplaza `/sign`; FR-004 a FR-007, FR-020)

`throttle:manifest-signatures`. Quién firma (FR-020, P9):
- **En sitio**: el transportador con `manifest_loads.sign`, los dos roles. El personal de EcoLink no firma (M1, 403); `permissions.signable_roles` es `[]` para él.
- **Remota**: un usuario de la organización Generadora con `manifest_loads.sign`, solo `role = GENERATOR_REPRESENTATIVE` y **solo a nombre propio** (cuarta ronda): `person_id`, si llega, debe ser la persona del usuario (`signer_defaults.person_id`); otro contacto -> 422 en `person_id` ("En la firma remota solo puede firmar a su propio nombre."). Los datos ajustados a mano siguen aceptándose (quedan "no registrado como contacto"). **`content_hash` es obligatorio** en la remota (el `content_hash` del detalle que vio): si falta -> 422 en `content_hash`; si difiere -> 409 (B2). En sitio sigue opcional.

**Cómo se indica que es remota**: el cliente **no** lo indica; el cuerpo es el mismo. El servidor fija `capture_mode` por la organización del actor: `REMOTE` si es de la Generadora y no de la transportadora; `ON_SITE` en los demás casos (incluido el autotransporte, donde son la misma organización). Si el cliente manda `capture_mode`, se ignora. La respuesta trae `capture_mode` en la firma.

Encargado:

```json
{ "expected_version": 1, "role": "GENERATOR_REPRESENTATIVE",
  "person_id": 3301,
  "signature_png": "data:image/png;base64,iVBORw0KGgo..." }
```

Si el encargado no está registrado, en vez de `person_id`: `"signer_name": "Ana Ruiz", "signer_document_type": "CC", "signer_document_number": "52123456"`. `signer_document_type` es una lista cerrada (decisión del usuario 2026-11-10, sin tabla de catálogo): `CC`, `CE`, `TI`, `PA`, `PEP`, `PPT` o `NIT`.

En una firma remota, la web precarga `signer_defaults`. Si el usuario no los cambia, envía `person_id` = su propia persona (se acepta aunque no sea contacto del Generador). Si los ajusta, envía `signer_name`/`signer_document_type`/`signer_document_number` y la firma queda `is_registered_contact: false`.

Conductor: `{ "expected_version": 2, "role": "DRIVER", "signature_png": "data:image/png;base64,..." }`. El nombre y el documento salen de su ficha.

- **422**:
  - `signature_png`: "Dibuje la firma dentro del recuadro" (vacía), "La firma debe ser una imagen PNG", "La imagen de la firma es demasiado grande" o "Tamaño de imagen no válido";
  - `person_id`: "La persona indicada no es un contacto activo del Generador" (en la remota, tampoco es la persona del usuario);
  - `signer_name`, `signer_document_type` o `signer_document_number`: si faltan;
  - `signer_document_type`: "El tipo de documento debe ser CC, CE, TI, PA, PEP, PPT o NIT." con cualquier otro valor;
  - `role`: "Primero firma el encargado del Generador" o "Este rol ya firmó";
  - `manifest_status`: si no está en `GENERATED`/`PARTIALLY_SIGNED`.
- **403**:
  - un usuario del Generador que intenta `role = DRIVER` (el conductor firma solo en sitio);
  - un usuario del Generador sin `manifest_loads.sign`, o del transportador sin ese permiso;
  - un usuario de otro Generador (aunque sea del mismo recorrido), de la planta, del Gestor de la cadena o de cualquier otra organización.
- **409**: `expected_version` distinto, o el `content_hash` enviado no coincide con el vigente. También cuando una firma remota y una en sitio del encargado llegan a la vez y gana la otra.
- **200** `{ manifest_load }` (presenter). Con la segunda firma ya trae `status SIGNED`, `document` con `pdf_available: true` y `retention`. Los correos salen después del commit.
- `POST /manifest-loads/{id}/sign` (sin imagen) se **retira**: responde 410 `{ message: "Use /signatures." }` durante esta versión y se borra al cerrar. El frontend deja de usarlo.

### GET `/manifest-loads/{id}/pdf` (nuevo, US1-5, SC-003)

`ManifestLoadPolicy::view`. Sirve los bytes guardados (nunca regenera) con:
- `Content-Type: application/pdf`;
- `Content-Disposition: attachment; filename="MAN-2026-000123.pdf"`;
- `X-Content-Type-Options: nosniff`;
- `Cache-Control: private, no-store`;
- `X-Document-Hash: <document_hash>`.

Responde 404 si aún no hay PDF y 409 si los bytes no coinciden con `manifest_loads.pdf_sha256` (protegida por el trigger) o con `file_sha256` (falla de integridad, con `report()`). El correo aplica la misma verificación antes de adjuntar. Deja un `SecurityLog` `MANIFEST_LOAD_PDF_DOWNLOADED`. Los anulados también se descargan.

### POST `/manifest-loads/{id}/deliveries` (nuevo, FR-017, US3-4)

`throttle:manifest-resend`. Solo el transportador con `manifest_loads.update` y el personal de EcoLink (P7).
- Cuerpo `{ "recipient_id": 42 }` opcional. Sin él, reenvía a todos los destinatarios actuales, recalculados.
- Solo si `document.pdf_available`; si no, 422.
- **201** `{ delivery }`, con sus destinatarios en `QUEUED` (o `NO_EMAIL`).

### POST `/manifest-loads` (ajustado, flujo viejo, FR-003)

- `generator_signer_person_id` deja de pedirse; si llega, se ignora.
- 422 en `transport_schedule_id` si la programación pertenece a un recorrido: "El manifiesto de esta recolección se genera al marcarla Recogido en el recorrido".
- `POST /manifest-loads/{id}/generate` arma la instantánea y el `content_hash`.
- Firmar, descargar y reenviar usan los endpoints de arriba.
- `start-transit` y `cancel` no cambian. `cancel` sigue solo desde `GENERATED`/`PARTIALLY_SIGNED`.

## Archivos (ajustes)

- `POST /files` con `entity_type=MANIFEST_LOAD` → 422 (no hay categorías subibles).
- `DELETE /files/{id}` de un archivo `MANIFEST_LOAD` → 422: "Los archivos del manifiesto no se pueden borrar (RN-MAN-019)".
- `GET /files/{id}/download` de una `SIGNATURE` → 403. De un `MANIFEST_PDF`, igual que `/manifest-loads/{id}/pdf`.

## Correo `ManifestLoadSignedNotification`

- **Asunto**: "Manifiesto de cargue firmado — MAN-2026-000123".
- **Cuerpo** (EcoLink 360): "Se firmó el manifiesto de cargue de su recolección."
- **`MailBlock::details`**:
  - Manifiesto, Generador, Sede, Fecha de la recolección (hora local de la organización que programa);
  - Transportador y Placa;
  - Huella del archivo (primeros 16 caracteres + "…");
  - sin planta fuera del flujo directo.
- **Nota**: "El PDF adjunto es el documento firmado. Consérvelo como soporte."
- **Botón**: "Ver el manifiesto" → `/admin/manifest-loads/{id}`.
- **Adjunto**: `MAN-2026-000123.pdf` (`application/pdf`).

## Cuarta ronda (2026-11-10): resumen de cambios para el frontend

- El personal de EcoLink no ve acciones de firma (`can_sign: false`, `signable_roles: []`); sí descarga y reenvía.
- Firma remota: enviar siempre `content_hash` (el del detalle) y, si no se ajustan los datos, `person_id = signer_defaults.person_id`. No ofrecer `ContactSearchSelect` en la remota.
- El PDF lleva de fondo el logo de EcoLink como marca de agua (sin cambio de API).

## Quinta ronda (2026-11-10)

- **Firma remota sin edición manual**: en `POST /manifest-loads/{id}/signatures` desde la cuenta del Generador, nombre, tipo y número de documento salen de la persona del usuario (`users.person_id`). `signer_name`, `signer_document_type` y `signer_document_number` se **ignoran** si llegan; `person_id` es opcional y, si llega, debe ser la del usuario (422 en `person_id`). Sin persona asociada -> 422 en `person_id`. La firma queda `is_registered_contact: true`. `content_hash` sigue obligatorio en la remota.
- **`signing_mode`** en `GET /manifest-loads/{id}`: `"ON_SITE" | "REMOTE" | null` para el usuario actual (null si no puede firmar ningún rol).
- **`POST /collection-routes/{route}/stops/{stop}/issue-manifest`** `{ expected_version }`: genera el manifiesto (GENERATED, cantidades reales ya guardadas) de una recolección marcada "Recogido" antes de la spec 013. Permisos de "Recogido" (`CollectionRoutePolicy::manage`). Recorrido `EJEC` y parada `COLLECTED`; si no, 422 en `stop`. Versión vieja -> 409 `{ message, collection_route }`. Si ya hay manifiesto vigente -> 409 `{ message, manifest_load: { id, manifest_number, status } }`. Éxito: 201 `{ collection_route, manifest_load: { id, manifest_number, status } }`.
- Cada parada de recolección en la respuesta del recorrido suma **`can_generate_manifest`** (boolean): recorrido En ruta, parada Recogida y sin manifiesto vigente.
