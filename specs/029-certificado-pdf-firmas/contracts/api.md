# API Contracts: spec 029

Cambios sobre los contratos de la spec 021 (`/api/admin/certificates`) y de la verificación pública. Errores de negocio `{message, errors, code, ...}`.

## §1 Firmar una casilla (reemplaza la firma única de la 021, contracts §4)
`POST certificates/{uuid}/issue` con `{expected_version, slot, signature, content_hash}`.

- **`content_hash` (obligatorio; Clarification 14, N1)**: la huella que trae el detalle del borrador (`data.content_hash`, §2), es decir, lo que vio el firmante. Formato: sha256 en hexadecimal minúsculo (64 caracteres). Si falta o tiene otro formato → 422 de validación `content_hash`. Si no coincide con la huella vigente en el servidor, calculada bajo bloqueo, la respuesta es 409 `SIGNED_CONTENT_CHANGED` **sin guardar ni descartar nada**, en cualquier casilla (no solo la última). Sin transición: la web debe enviarlo siempre.

- **Clarification 15 (cambio de contrato para la web)**: el cuerpo ya no lleva `signer_name`, `signer_document_type` ni `signer_document_number`. Si llegan, **se ignoran** (no se validan ni se usan; así el cliente actual no se rompe mientras se actualiza). El nombre y el documento salen de la persona (`person_id`) del usuario que firma, en el servidor. La web debe quitar esos campos del formulario de firma y mostrar, en su lugar, el nombre y el documento del usuario (solo lectura).
- `slot`: `OPERATIONS` | `PLANT_DIRECTION` | `LOGISTICS` (obligatorio; otro valor → 422 de validación `slot`).
- Orden de respuestas:
  - sin ninguno de los permisos de firma (`certificates.sign_operations`, `.sign_plant_direction`, `.sign_logistics`) → 403 antes de validar;
  - no visible → 404;
  - emitido → 422 `NOT_DRAFT`;
  - sin el permiso de ESA casilla, o staff → 403 (Clarification 11: el motor no exige roles para emitir);
  - `expected_version` distinta → 409 `CERTIFICATE_CHANGED`;
  - fuentes anuladas o sin confirmar → 422 `SOURCES_NOT_CONFIRMED` (también en una firma parcial);
  - el usuario no tiene persona con nombre y documento → 422 `SIGNER_IDENTITY_REQUIRED` ("complete su ficha"; Clarification 15);
  - `content_hash` distinto de la huella vigente → 409 `SIGNED_CONTENT_CHANGED` (nada se guarda);
  - casilla ya firmada sobre el contenido vigente → 422 `SLOT_ALREADY_SIGNED`;
  - es la última casilla y hay firmas de otro contenido → 409 `SIGNED_CONTENT_CHANGED` (Clarification 14; ver abajo);
  - trazo inválido → 422 `INVALID_SIGNATURE`;
  - en la última casilla, los de la emisión (p. ej. 422 `TREATMENT_PENDING`); después de asignar lo tratado, si lo asignado difiere de lo firmado → 409 `SIGNED_CONTENT_CHANGED`; si el trazo guardado de una casilla se lee y no coincide con su `signature_sha256` → 422 `SIGNATURE_TRACE_INVALID` (con `slots`), y esa casilla queda libre para volver a firmarla; si no se puede leer (archivo ausente o error del disco) → 503 `SIGNATURE_STORAGE_UNAVAILABLE` (con `slots` y `Retry-After`), sin descartar nada: se reintenta la misma firma (N2).
- **Clarification 14**: la huella de cada firma incluye, además de residuos, cantidades, tratamientos, fuentes y partes, las fechas (`treated_from`, `treated_until`) y el método de cada ítem tal como los tomaría la asignación en ese momento. Si cambian (p. ej. se registra un tratamiento nuevo), las firmas anteriores dejan de valer: en una firma parcial se descartan y la nueva se guarda (FR-004); en la última, la petición responde 409 `SIGNED_CONTENT_CHANGED`, las firmas de otro contenido se descartan (auditoría `CERTIFICATE_SIGNATURES_DISCARDED`, `reason = SIGNED_CONTENT_CHANGED`) y hay que volver a firmar las casillas (también la de esa petición). La web debe recargar el detalle al recibir el 409.
- **Code-review 4**: una firma parcial **sube** `version` (antes no): quien guarde o firme con la versión anterior recibe 409 `CERTIFICATE_CHANGED`; la web debe tomar `version` de la respuesta de cada firma. Descartar firmas por un rechazo también sube `version`.
- Respuesta: el detalle (§2). Con la tercera casilla, el certificado ya viene `ISSUED` (número, PDF, QR). Si la emisión falla por otra causa (p. ej. `TREATMENT_PENDING`), la casilla de esa petición no queda firmada y las anteriores se conservan.
- La misma persona puede firmar varias casillas (una petición por casilla).
- Guardar el borrador (`PUT certificates/{uuid}`) descarta solo las firmas de un contenido distinto del vigente (B1; como el guardado ya no cambia fechas ni método, normalmente las conserva). Auditoría: `CERTIFICATE_SIGNED` (casilla, huella), `CERTIFICATE_SIGNATURES_DISCARDED` (`slots`, `signature_ids`, `reason`: `CONTENT_CHANGED` | `SIGNED_CONTENT_CHANGED` | `SIGNATURE_TRACE_INVALID`) y, fuera de la transacción revertida, `CERTIFICATE_SIGN_REJECTED` (`FAILURE`, con `slot` y `code`) para cada rechazo del servicio (B2).

## §2 Detalle (`GET certificates/{uuid}`)
- Nuevo `content_hash`: huella vigente del borrador (residuos, cantidades, fuentes, partes y el resumen de tratamiento: fechas y métodos que tomaría hoy la asignación); `null` en un emitido. La web la reenvía al firmar (§1) y debe recargar el detalle al recibir un 409.
- Nuevo `signatures: [{slot, label, signed, signer: {name, document} | null, signed_at, can_sign}]`, siempre en el orden Operaciones, Dirección de planta, Logística. `document` = tipo y número ("CC 1020304050"). `can_sign` = el actor puede firmar esa casilla ahora. En un certificado emitido antes de la 029, `signatures: []` y la firma única sigue en `signer`.
- `signer` solo trae datos en los emitidos antes de la 029 (en los nuevos, `null`).
- `permissions.sign` = puede firmar alguna casilla.
- Se quitan `expires_at` e `is_expired`.

## §3 Bandeja (`GET certificates`)
- Se quitan `expires_at` e `is_expired` de cada fila.
- Nuevo `signed_slots: [slot]` (casillas de un borrador firmadas sobre el contenido vigente, con el mismo filtro de huella que el detalle, code-review 7; `[]` en emitidos).

## §4 Revocación
- Ya no existe el 422 `EXPIRED`: un emitido no revocado se revoca aunque tenga años.

## §5 Verificación pública (`GET /api/public/certificates/verify/{token}`)
- `status`: `VALID` | `REVOKED` | `REPLACED` (ya no `EXPIRED`).
- Se quita `expires_at`; nuevo `issued_at_label` = emisión `dd/mm/aaaa hh:mm` en hora de Bogotá (Clarification 10).

## §6 Permisos y roles
- Permisos `certificates.sign_operations`, `certificates.sign_plant_direction`, `certificates.sign_logistics` (módulo `certificates`, prioridad 2).
- Rol de sistema `DIRECCION_PLANTA` ("Dirección de planta"): `certificates.read`, `certificates.sign_plant_direction` y, solo lectura (Clarification 13), `treatments.executions.read`, `storage_areas.read`, `branches.read` (lista de sedes del inventario) y `unload_receptions.read`.
- Nuevo permiso `unload_receptions.read` (prioridad 1; ADMINISTRADOR, OPERACIONES y DIRECCION_PLANTA): `GET unload-receptions` del lado planta (sin `side`, la planta si tiene `read` o `weigh`) y `GET unload-receptions/{id}` aceptan `read` o `weigh`; pesar, repesar y lo demás siguen exigiendo `unload_receptions.weigh`.
- **Web**: el ítem de menú "Recepciones por registrar" pasa a pedir `unload_receptions.read` (lo cambia el agente web).
- `unload_receptions.read` también deja ver el MDE del recorrido de la planta propia (`ManifestUnloadPolicy::viewRouteManifest`, misma restricción de organización receptora; code-review 6).
- El aviso de "corrección pedida" del Subgestor llega a quienes tienen `certificates.manage` **o** alguno de los permisos de firma del gestor emisor (I2), una sola vez por usuario: un correo y una entrada de bandeja (con el primer permiso que tenga, en ese orden).
- Por defecto: OPERACIONES → Operaciones; LOGÍSTICA → Logística; DIRECCION_PLANTA → Dirección de planta; ADMINISTRADOR → las tres; TECNICO_AMBIENTAL ninguna.
- Responder una corrección del Subgestor (`answer-correction`): alguno de los tres permisos de firma (sin `certificates.manage`; 403 antes de validar si no tiene ninguno), del gestor emisor activo y con la corrección pedida (Clarification 12). Dirección de planta también responde.
- Motor: DRAFT -> ISSUED sin roles (Clarification 11); el seeder los quita si alguien los agregó.

## §7 PDF (certificados nuevos; los ya emitidos no cambian)
Carta horizontal, con la marca de agua de EcoLink generada apaisada (279,4 × 215,9 mm; code-review 3). Encabezado: logo del gestor (`organizations.logo_file_id`, PNG o JPEG recodificado) o su razón social (también si el logo pesa más de 2 MB o pasa de 2000 px por lado, B7); "Emitido a través de EcoLink" pequeño. Grilla: gestor; generador y sede; número, emisión (con hora) y QR; solicitud; transportador (razón social, NIT y placas de cada recorrido; "Sin placa" si no tiene). Residuos: nombre, cantidad, tratado desde/hasta y tratamiento. Tres firmas lado a lado. Sin vigencia, corriente, peligrosidad ni método.

## §8 Base de datos (defensa en profundidad)
- Trigger `certificates_issue_requires_three_signatures` (B5, N4): al pasar `issued_at` de NULL a no nulo, exige las tres casillas en `certificate_signatures`, también si la fila trae un firmante único.
- `demo:full-cycle` corre solo en `local`/`testing`, sin `DB_URL` y con la conexión real a la base local (host `pgsql`, `127.0.0.1` o `localhost`; B8, N3).
