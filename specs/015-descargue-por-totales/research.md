# Research: spec 015 — descargue por totales, peso recibido y tolerancia por gestor

Hechos del código verificados el 2026-11-14. Las decisiones citan las aclaraciones de la spec (1–8) y las decisiones de los stakeholders (1–5).

## R1. Entidad del descargue por punto

**Hechos.** "Descargado" (`CollectionRouteExecution::unload`, `:283`) no recibe cantidades: copia lo recogido a `unload_request_items.requested_quantity` (`UnloadRequestAutomationService::applyActualsForUnload`, `:288`). `manifest_unloads` (Fase 5) está acoplado a la Solicitud de Descargue (UR) con cita, tiene un índice único activo por UR y no se vincula a paradas. Con recorridos, `syncForRoute` crea **una UR por planta y recorrido** (`unload_requests_route_branch_active_unique`), así que dos descargues en la misma planta comparten UR.

**Decision.** Entidad nueva **`unload_receptions`**, una por parada de descargue del recorrido, que vale para gestores de la plataforma y externos.
- Guarda la parada, la UR, la planta, la organización receptora, el modo (`PLATFORM` / `EXTERNAL`), el estado, la marca de conciliación y el comprobante.
- Los grupos van en `unload_reception_groups` y su trazabilidad a residuos en `unload_reception_group_items`.
- En modo `PLATFORM`, la recepción enlaza el `manifest_unload` que genera.

**Rationale.** Un solo flujo para los dos modos. Los grupos no caben en `manifest_unload_items`, que va por residuo y no trae tratamiento ni gestor. El manifiesto de la Fase 5 se reutiliza como documento, no como registro de operación.

**Alternatives considered.**
- Colgar los grupos de `manifest_unloads`: el gestor externo no tiene manifiesto en EcoLink (decisión 3).
- Reutilizar `manifest_unload_items`: es por residuo.
- Las tablas canónicas `weight_tickets` y `difference_tickets`: son de báscula con entrada y salida y de diferencia por residuo, otro modelo. Se reutilizan sus nombres de cantidades (`loaded_*`, `received_*`, `discrepancy_*`).

**Gap de esquema (constitución I).** Las tablas nuevas no están en `esquema-bd`. Se declaran aquí y se reflejan al cerrar.

## R2. Qué se ofrece en cada punto y cómo se agrupa (decisiones 1 y 2, aclaración 7)

**Hechos.** Cada recolección tiene un único descargue asignado (`transport_route_stops.unload_stop_id`, que fija `CollectionRouteEditor::assignUnloads`, `:876`). La planta del descargue no siempre es la sede del tratamiento: hoy solo genera la advertencia `PLANT_NOT_TREATMENT_BRANCH`, y en la delegada se descarga en la sede del Subgestor. El tratamiento y el gestor de cada ítem salen de `transport_schedule_items → waste_service_request_items → waste_treatment_approvals → branch_treatments` (`treatment_id`, `organization_id`).

**Decision.**
- **A bordo para el punto U**: los ítems recogidos con peso pendiente cuya recolección tiene `unload_stop_id = U`, más los remanentes de descargues parciales anteriores del recorrido cuya planta original pertenece a la misma organización receptora que U. Todo lo demás se muestra como "sigue a bordo".
- **Clave del grupo**: `(treatment_id, gestor_organization_id)` del tratamiento aprobado del ítem. El gestor es la organización dueña de la sede del tratamiento (`branch_treatments.organization_id`).
- **Peso del grupo**: suma de `actual_weight_kg` (para remanentes, el peso pendiente). Los ítems sin peso se cuentan aparte y marcan el grupo como "comparación incompleta".

**Rationale.** Respeta la asignación de descargues que ya hace la planificación, sin rehacerla. Agrupa como pidieron los stakeholders.

**Alternatives considered.** Ofrecer en cada planta todo lo del mismo gestor sin mirar la asignación: rompe las Solicitudes de Descargue por planta ya creadas.

## R3. Descargue parcial y remanente (decisión 2, aclaración 7)

**Decision.**
- Parcial: el grupo guarda `declared_unload_kg` (menor que `loaded_weight_kg`, con motivo) y `remaining_kg`.
- Lo descargado se distribuye **solo para llevar la cuenta de lo que queda a bordo** entre los ítems del grupo, en proporción a su peso (`unload_reception_group_items.unloaded_weight_kg`). Este reparto no es "la macro" (decisión 5): se marca como estimado y no alimenta certificados.
- El remanente se ofrece en el siguiente descargue del recorrido con la misma organización receptora.
- Si el recorrido se finaliza con remanente, los grupos quedan `pending_unload = true` y salen en el listado "Pendientes de descargue" para Logística.

**Rationale.** Hace falta saber qué queda a bordo de cada recolección para el siguiente punto sin marcar residuo por residuo. El reparto proporcional es interno y revisable.

**Implementación (T027).**
- El reparto se hace en gramos con el método del mayor resto: la suma da exactamente lo declarado y ningún ítem pasa de su peso. Se guarda también en las declaraciones totales (cada ítem descarga lo suyo), para que el cálculo del pendiente sea uniforme.
- Pendiente de un ítem = cargado − descargado en su **último** descargue declarado del recorrido. Así, un remanente que se volvió a descargar en parte en otro punto se cuenta desde ese punto.
- "Misma receptora" = la organización dueña de la planta del punto posterior es la `receiving_organization_id` del descargue que dejó el remanente. Un remanente para otra receptora sale en "sigue a bordo" con `reason = REMAINDER`.
- `pending_unload` se marca en `CollectionRouteExecution::completeRoute()` (auto-finalizar de la 014).

## R4. Registro del peso y modo del gestor (decisión 3, aclaración 8)

**Hechos.** "Opera en la plataforma" se guarda en `organization_business_roles.operates_in_platform` (`Organization::isOperationalGestor()` / `isReferenceGestor()`, `:340-395`). OPERACIONES ya es el lado de la planta, con `manifest_unloads.*` y `unload_requests.read/decide`.

**Decision.**
- **Modo**: `PLATFORM` si la organización receptora de la planta del punto opera en la plataforma; si no, `EXTERNAL`. Se fija al abrir la recepción y no cambia después.
- **Declaración**: la tripulación (Conductor/Auxiliar asignado, o Logística) confirma lo que descarga de cada grupo (total por defecto, o parcial con motivo). La recepción pasa a `DECLARED`.
- **Modo `PLATFORM`**: un usuario con OPERACIONES de la organización receptora, que accede por la UR de su planta, registra `received_weight_kg` de cada grupo. Al guardar los pesos se calcula la diferencia, se genera el manifiesto de descargue y la recepción pasa a `WEIGHED`. Firmado el manifiesto, pasa a `CLOSED`.
- **Modo `EXTERNAL`**: la tripulación registra `received_weight_kg` de cada grupo y sube el comprobante. Al cerrar, la recepción pasa a `CLOSED`.
- La parada pasa a `UNLOADED` solo con la recepción `CLOSED`. La salida del punto (spec 014) exige `CLOSED` en los dos modos (aclaración 8).

**Visibilidad de la planta.** No existe hoy una vista del recorrido para la planta. La planta entra por su UR: listado "Recepciones por registrar" y detalle de la recepción, autorizados con `UnloadRequest::isAccessibleBy` más el permiso `unload_receptions.weigh` (OPERACIONES). La planta no ve el resto del recorrido.

## R5. Tolerancia (decisión 4, FR-009–FR-012)

**Decision.**
- Columna `unload_tolerance_percent NUMERIC(5,2) NULL` en `organization_business_roles`, en la fila del rol que trata residuos, junto a `operates_in_platform`.
- La edita el ADMINISTRADOR de la organización si opera en la plataforma; si es de referencia, el personal de EcoLink (hoy el único que administra esos registros).
- Si el valor es NULL se aplica 0 %.
- La tolerancia aplicable es la del gestor del grupo. Si la receptora es otra organización (delegada o Subgestor), se aplica la de la organización receptora; se avisa y se documenta en el grupo con `tolerance_source`.
- `discrepancy_kg = received - declared_unload`, `discrepancy_percentage = discrepancy_kg / declared_unload × 100`.
- Requiere conciliación si `|discrepancy_percentage| > tolerance_percent`. Si es igual, se acepta.
- La tolerancia usada se copia en el grupo (FR-012).

**Alternatives considered.** Columna en `organizations` (el rol de gestor es una faceta del pivote, mismo criterio que `operates_in_platform`); un catálogo de tolerancias por tratamiento (los stakeholders pidieron por gestor).

## R6. Manifiesto de descargue firmado con PDF (aclaración 6)

**Hechos.** Las firmas de la Fase 5 son solo marcas de tiempo (`ManifestUnloadSignatureService`). El número es aleatorio (`MUN-…`). No hay PDF. De la 013 son genéricos `SignatureImageValidator`, `PdfWatermark` y el parcial `pdf.partials.watermark`, `ManifestLoadCanonical::canonicalJson/contentHash/utc/quantity`, el disco `manifests` y `SignaturePad.tsx`. El resto está atado a `ManifestLoad`.

**Decision.**
- `manifest_unloads` gana columnas de la 013: `transport_route_stop_id`, `content_snapshot`, `content_hash`, `document_hash`, `pdf_sha256`, `template_version`, `signed_at`, `retention_until`, y el trigger de inmutabilidad (patrón `2026_11_12_000004/000006`). El índice único pasa a `(unload_request_id, transport_route_stop_id) WHERE is_active`.
- Firmas en la tabla nueva `manifest_unload_signatures`, solo inserción, con imagen: `RECEIVER` (OPERACIONES de la receptora, a su nombre) y `CARRIER` (conductor o auxiliar asignado, con `signer_capacity`). Primero firma quien recibe y luego el transportador.
- Número consecutivo `MDE-{año}-{000001}` por organización receptora con `DocumentSequence` (constante nueva `MANIFEST_UNLOAD`).
- PDF con la plantilla nueva `pdf.manifest-unload` (marca de agua en mosaico, "Página X de Y", totales, hora de Bogotá). Se extrae lo común del renderizador de la 013 a un servicio compartido (`PdfDocumentRenderer`: page_text, marca de agua, guardado en el disco `manifests` con huella).
- Retención de 5 años, igual que el manifiesto de cargue (supuesto a confirmar; RTX-003 solo se resolvió para el de cargue).
- El flujo viejo de la Fase 5 (crear a mano desde una UR con cita, por ejemplo para el autotransporte de la spec 009) no cambia.

## R7. Comprobante del gestor externo (decisión 3)

**Hechos.** `FileController`: tamaño máximo de 10 MB; la categoría `MANIFEST_UNLOAD` solo admite `PHOTO_EVIDENCE` (imágenes); la autorización va por entidad.

**Decision.** Entidad nueva `UNLOAD_RECEPTION` en `File::ENTITY_MODELS` con la categoría `UNLOAD_RECEIPT` (pdf, jpg, jpeg, png, webp; 10 MB; hasta 5 archivos). La autorización sigue la policy de la recepción: sube la tripulación o Logística mientras no esté `CLOSED`; descarga quien ve la recepción. El cierre externo exige al menos un archivo.

## R8. "Descargado" actual y Solicitud de Descargue

**Decision.**
- `POST …/stops/{stop}/unload` responde **410** y lo reemplazan los endpoints de recepción (FR-016).
- Al cerrar la recepción se sigue llamando a `applyActualsForUnload` (las líneas de la UR conservan su cantidad de la carga), y además se guardan los grupos.
- Las exigencias actuales se mantienen al abrir la recepción: llegada vigente, recolecciones del descargue resueltas y manifiestos de cargue firmados (RN-193).
- No se exige UR aprobada ni cita (supuesto de la spec).
- T047a de la 014 queda reemplazada: el residuo adicional entra a su grupo como cualquier otro.

**T025a (aclaración 9, 2026-11-14).** En la delegada, `CollectionRouteEditor::unloadScope()` admite también las sedes del tratamiento aprobado de los ítems cuando el gestor de la solicitud es de referencia, con el mismo criterio que `modeFor()` (`isReferenceGestor() && ! isOperationalGestor()`) y el mismo filtro de la cadena (`gestorTreatmentBranchIds()`: ítems Aceptados, evaluación técnicamente completa y vigente, tratamiento de sede activo). Si el gestor opera en EcoLink, la delegada sigue sin poder descargar en su sede.
- La Solicitud de Descargue de esa planta la crea `syncForRoute()` como cualquier otra y **queda `SUBMITTED`**: no se aprueba sola. Nadie la decide (el gestor no tiene usuarios) y no hace falta, porque la recepción no exige UR aprobada ni cita.
- La recepción en esa planta es `EXTERNAL`: la tripulación declara, sube el comprobante y cierra con `external-close`, con la tolerancia del gestor de referencia.
- El enmascarado D9/D10 del Generador no cambia: depende del tipo de flujo, no de la planta.

## R9. Permisos

- Permiso nuevo `unload_receptions.weigh` para OPERACIONES y ADMINISTRADOR: registrar pesos y firmar como receptor.
- La tripulación usa `transport_routes.execute` (spec 014). Logística, el mismo permiso más el alcance de la organización.
- Para la tolerancia: `organizations.update` del propio gestor; para los gestores de referencia, staff.
- Riesgos para `especialista-seguridad`:
  - la planta registrando datos sobre una parada de otra organización (solo por su UR, solo su planta);
  - el transportador sin poder registrar el peso de una planta de EcoLink;
  - el comprobante subido por otra organización;
  - el enmascarado de cadena y delegada en el PDF y en la vista de la planta.

## Revisión de seguridad (T028, 2026-11-14, `especialista-seguridad`)

Sin fugas entre organizaciones ni rupturas de D9/D10. Doble llave de la planta (receptora + UR), transportador fuera del pesaje en PLATFORM, grupos ajenos con 422, PDF endurecido.

**Técnicos (se corrigen en T029):**
- **T1 (Alta):** `cancel`, `complete`, `inspectItems` y `generate` de la Fase 5 aceptaban un MDE de recorrido. Lo dejaban CANCELLED, la recepción quedaba atascada y la salida bloqueada para siempre.
- **T2:** la misma persona podía firmar RECEIVER y CARRIER.
- **T3:** sin trigger en recepciones y grupos cerrados.
- **T4:** `externalClose` no verifica el modo en el servicio.
- **T5:** el listado viejo de MDE expone `content_snapshot`.
- **T6:** la descarga de comprobantes no lleva `nosniff` ni `CSP: sandbox`.
- **T7:** `weigh` no mira el estado del recorrido ni de la parada.
- **T8:** tolerancia no determinista si hay varios roles que tratan residuos.
- **T9:** el nombre `organizations.update` es demasiado genérico.
- **T10:** el GET de la recepción crea un registro. Se acepta.

**Negocio:**
- N1 → aclaración 13;
- N2 → aclaración 14 (sin cambio);
- N5 → aclaración 15;
- N4 → aclaración 16;
- N3 (en EXTERNAL el peso lo declara el transportador): se marca "declarado por el transportador" en listados y recursos;
- N6 (Ley 1581 y retención del MDE): se mantiene el supuesto de 5 años y queda pendiente RTX-003 para el MDE.

## Cierre de T028a y T029 (2026-11-14)

**T028a.**
- Aclaración 11: estados `EXTERNAL` ("Gestor externo, sin aprobación en EcoLink") y `EXTERNAL_CLOSED` (final, "Cerrada con el comprobante del gestor externo") en `UnloadRequestStatusSeeder`, con sus transiciones en `UnloadRequestWorkflowSeeder`. `syncForRoute()` crea la UR de la planta externa en `EXTERNAL` y mueve `SUBMITTED ↔ EXTERNAL` si cambia el modo de la receptora. Sin decisor, fuera de "Enviadas", sin `approve`/`reject`. `UnloadReceptionService::completeStop()` la pasa a `EXTERNAL_CLOSED` en el cierre externo, cuando no le queda otro descargue pendiente del recorrido (la UR es por planta y recorrido). Estado final elegido: uno propio (`EXTERNAL_CLOSED`) en vez de `APPROVED`, para no mezclar "aprobada por la planta" con "cerrada sin aprobación".
- Aclaración 12: `CollectionRouteExecution::skipUnloadWithoutCollections()` no salta un descargue con remanente ofrecible (`UnloadReceptionBuilder::hasOfferableRemainder()`: remanente de un parcial anterior con la misma receptora).
- Límite de comprobantes: "Este descargue ya tiene el máximo de 5 comprobantes del gestor."

**T029 (técnicos).**
- T1: `ManifestUnloadPolicy::manage()` y `cancel()` → false para un MDE con `transport_route_stop_id` (403 en `cancel`, `complete`, `inspect-items`, `generate`).
- T2: `ManifestUnloadSignatureService::record()` → 422 `SAME_SIGNER` si CARRIER tiene la misma `person_id` que RECEIVER.
- T3: migración `2026_11_14_000007`: triggers en `unload_receptions` (CLOSED: fila congelada salvo `updated_at`; DELETE solo en OPEN), `unload_reception_groups` (CLOSED: todo congelado salvo `pending_unload`/`updated_at`; DELETE solo en OPEN) y `unload_reception_group_items` (UPDATE/DELETE solo en OPEN).
- T4: el servicio `externalClose()` verifica el modo (403 en PLATFORM); el controlador autoriza con `UnloadReceptionPolicy::closeExternal()` (quién y modo; el estado lo valida el servicio con 422).
- T5: `GET /manifest-unloads` oculta `content_snapshot`.
- T6: `FileController::download()` con `nosniff` y `CSP: sandbox`.
- T7: `weigh()` (y `reweigh()`) exigen recorrido `EJEC` y parada `PENDING`.
- T8: `UnloadTolerance::treatingRoleQuery()` y `Organization::gestorUnloadTolerancePercent()` ordenan por `is_primary_role` desc y `business_role_id`.
- T9: `organizations.update` → `organizations.update_unload_tolerance`. El anterior se desactiva en una base ya sembrada: `PermissionSeeder::RETIRED_PERMISSION_CODES` (fila `permissions.is_active = false`) y `RolePermissionSeeder::ADMINISTRADOR_RETIRED_PERMISSION_CODES` (asignación inactiva). Test de regresión: `PUT /organizations/{id}` sigue siendo solo del staff.
- T10: aceptado sin cambio.

**T029 (negocio).**
- N1 / aclaración 13: T2 aplica siempre; la instantánea lleva `receiver_is_carrier` y el PDF dice "(Receptora = transportador)".
- N3: `received_weight_declared_by` (`CARRIER` en EXTERNAL, `PLANT` en PLATFORM) en todas las vistas y listados de la recepción.
- N5 / aclaración 15: `POST /unload-receptions/{reception}/reweigh` (contracts §2). Migración `2026_11_14_000008` (`voided_at`, `voided_by`, `void_reason`, `replaced_by_manifest_unload_id`); transiciones automáticas `GENERATED|PARTIALLY_SIGNED → VOIDED`; VOIDED apaga `is_active`.
- N4 / aclaración 16: `CollectionRouteEditor::isPlantOfOtherGestor()` en `assignUnloads()` (prefiere la planta que corresponde; si solo queda la de otro gestor, 422 `PLANT_NOT_TREATMENT_BRANCH`) y en `CollectionRouteLifecycle::confirmStopErrors()`. **Interpretación**: "otro gestor" = la organización de la planta trata residuos (rol con `can_treat_waste`) y no es la dueña de la sede del tratamiento. La sede propia de un transportador autorizado (Modalidad 3) o del Subgestor en la cadena sigue como advertencia; con la lectura literal ("planta ≠ dueña del tratamiento") el transportador autorizado no tendría dónde descargar, porque su alcance de plantas son solo sus sedes. A confirmar con el usuario.
- Pendientes que no cubre T029: el residuo adicional en el punto (`CollectionStopAdditionalWaste`) sigue con advertencia `PLANT_NOT_TREATMENT_BRANCH` (la aclaración 16 habla de planificar) y `GET /collection-routes/unload-branches` sigue listando las plantas por alcance, sin filtrar por gestor del tratamiento.
- Cerrados (2026-11-14): el residuo adicional aplica la misma regla (422 `PLANT_NOT_TREATMENT_BRANCH`; el GET marca por residuo `unload_stop_ids`) y `unload-branches` oculta la planta que es de otro gestor para todas las solicitudes dadas (contracts §8).

## Revisión de seguridad corta: control de acceso en SQL (2026-11-14)

Sin hallazgos críticos, altos ni medios. `UnloadRequest::scopeAccessibleBy` es equivalente a `isAccessibleBy` para todos los actores (staff, transportador, receptora, destinatario de la cadena, Generadores por sede o por líneas, DRAFT, delegada, gestor de referencia). La única divergencia teórica (una UR sin estado) no puede ocurrir: `unload_requests.unload_request_status_id` es NOT NULL (verificado en la base). El memo de permisos es por instancia de `User` y por petición. La carga por lote no mezcla filas. Decisión de producto confirmada por diseño: el Conductor/Auxiliar y el Gestor de cadena no tienen el listado `side=carrier`; ven sus descargues desde el recorrido.

## Revisión de la creación de UR por remanente (T038a)

- La UR por remanente (aclaración 18, `UnloadRequestAutomationService` al abrir la recepción) solo se crea dentro del recorrido del propio transportador (`transport_route_id` del recorrido de la parada, tenant y `carrier_organization_id` = organización del recorrido), para la planta de la parada (`receiving_branch_id = unload_branch_id`), con las líneas del remanente que ya iba a esa misma organización receptora. No admite datos del cliente: ni planta, ni líneas, ni cantidades.
- Las transiciones automáticas hacia `RECEIVED` (aclaración 17) y `EXTERNAL_CLOSED` (aclaración 11) solo las dispara el servidor (cierre de la recepción, o descargue que queda `SKIPPED` cuando ya no le queda otro pendiente); son `is_automatic` sin rol en el catálogo de transiciones y ningún endpoint las expone.
- Caso borde (2026-11-14): si el último descargue pendiente de la UR queda `SKIPPED` después de cerrarse los demás, la UR pasa a `RECEIVED` en ese momento (`receiveWhenSettled()`). Si ninguno se cerró (todos saltados), no pasa a `RECEIVED`: se cancela al quedarse sin líneas activas (R6), o se queda en su estado si aún tuviera líneas.
- Riesgo bajo aceptado.
