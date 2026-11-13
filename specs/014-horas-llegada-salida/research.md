# Research: spec 014 — horas de llegada y salida, y residuo adicional en el punto

Hechos del código verificados el 2026-11-11 (lectura de `backend/` y `frontend/apps/next/`). Cada decisión cita la aclaración de la spec que la origina.

## R1. Dónde guardar las marcas de llegada y salida

- **Decision**: tabla nueva `transport_route_checkpoints`, solo inserción salvo la anulación. Una fila por marca: recorrido, parada (`NULL` = punto de inicio), tipo `ARRIVAL`/`DEPARTURE`, `recorded_at` (hora del servidor), `recorded_by`, `source` (`USER`/`BACKFILL`) y los campos de anulación. Índice único parcial: una marca vigente por (recorrido, parada, tipo).
- **Rationale**: el esquema canónico declara que "no existe entidad de ejecución de transporte" (`esquema-bd`, línea 97) y propone una tabla aparte. Columnas sueltas en `transport_route_stops` no guardan el historial de anuladas (FR-015). Lleva además las columnas de captura sin conexión que ya usa `vehicle_checkins` en el canon (`sync_status`, `device_captured_at`, `offline_integrity_hash`), en blanco por ahora, para la app Expo (RN-184, RN-185).
- **Alternatives considered**: `arrived_at`/`departed_at` en `transport_route_stops` (sin historial, la anulación pierde la hora original); reutilizar `workflow_logs` (no es consultable por punto ni tiene unicidad).
- **Gap de esquema (constitución I)**: la tabla no existe en `esquema-bd`. Se declara aquí y se debe reflejar en el repo de documentación.

## R2. Inmutabilidad (RN-187, FR-004)

- **Decision**: trigger plpgsql `BEFORE UPDATE OR DELETE`, con el patrón de `2026_11_12_000004/000006` (spec 013). Bloquea todo DELETE y cualquier UPDATE salvo pasar `voided_at`, `voided_by` y `void_reason` de `NULL` a un valor, una sola vez.
- **Rationale**: es el mismo patrón ya probado en los manifiestos; la garantía no depende del código de la aplicación.

## R3. Salida del punto de inicio = En ruta; salida del último punto = Finalizado (aclaraciones 3 y 8)

- **Decision**: `CollectionRouteExecution::start` (`CollectionRouteExecution.php:36`) crea en la misma transacción la marca `DEPARTURE` con parada `NULL`, y `started_at` toma la misma hora. Registrar la salida de un punto llama a la lógica de `finish` (`:282`) cuando ya no quedan puntos por salir. `POST …/finish` responde **410**, como `POST /manifest-loads/{id}/sign` en la 013.
- **Puntos que no exigen marcas**: los `SKIPPED` (descargue sin recolecciones tras un No recogido, `skipUnloadWithoutCollections`) y los `CANCELLED`. El recorrido se finaliza cuando todos los demás tienen salida vigente.
- **Alternatives considered**: mantener "Finalizar" (descartado por el usuario).

## R4. Orden estricto (aclaración 4)

- **Decision**: validaciones en el servicio, dentro del mismo `lockForUpdate` del recorrido y de la parada que ya usa `pendingStop` (`:446`):
  - llegada: recorrido EJEC (con salida del inicio vigente), parada PENDING, sin llegada vigente;
  - collect / not-collected / unload: llegada vigente en la parada;
  - salida: parada resuelta; en un PICKUP COLLECTED, manifiesto `SIGNED` (reutiliza la consulta de `assertManifestsSigned`).
- No se exige orden **entre** paradas (hoy no existe y la spec no lo pide): se puede llegar al punto 3 antes que al 2.
- **Errores**: 422 con un código por causa (`ARRIVAL_REQUIRED`, `OUTCOME_REQUIRED`, `MANIFEST_NOT_SIGNED` con número y estado, `ALREADY_RECORDED` con la hora existente). Los conflictos de versión siguen dando 409.

## R5. Anulación (aclaraciones 2, 6 y 10)

- **Decision**: `POST …/checkpoints/{checkpoint}/void` con `reason` obligatorio. Se rechaza (422) si:
  - el recorrido está FIN o CANC;
  - existe una marca vigente posterior en el recorrido (por `recorded_at`, desempate por `id`);
  - es una llegada a un PICKUP con manifiesto (cualquier estado distinto de anulado);
  - es una llegada a un UNLOAD o a un PICKUP `NOT_COLLECTED` con resultado ya marcado.
- Anular la salida del inicio no revierte el estado (FR-018).
- **Permiso**: `transport_routes.void_checkpoint`, solo para ADMINISTRADOR y LOGÍSTICA.

## R6. Rol Conductor/Auxiliar y vínculo con la ficha (aclaraciones 1, 9 y 12)

Hechos: `roles.code` es único global y los roles de sistema llevan `tenant_organization_id = NULL` (`RoleSeeder`). `users.person_id` es único. La invitación (`UserProvisioningService::createPendingUser`, `:72`) siempre crea una persona nueva, y `people.document_number`/`email` son únicos globales. Un usuario existente ya tiene su propia persona.

- **Decision**: rol de sistema `CONDUCTOR_AUXILIAR` ("Conductor/Auxiliar") y columna nueva `transport_personnel.user_id` (nullable, única, FK `users`, `nullOnDelete`).
  - Ligar exige: el usuario es de la misma organización que la ficha (`tenant_organization_id = transport_personnel.organization_id`), tiene el rol, está activo o pendiente de activar, y la ficha no está ligada a otro usuario.
  - Sirve para un usuario nuevo (se invita con el rol y luego se liga) y para uno existente.
- **Rationale**: ligar por `users.person_id = transport_personnel.person_id` obligaría a re-apuntar la persona de un usuario existente o a invitar reutilizando una persona (choca con los únicos globales de `people`).
- **Alternatives considered**: re-apuntar `users.person_id` (deja personas huérfanas y mezcla identidades); tabla puente N:M (la spec pide 1 a 1).
- **Gap de esquema**: `transport_personnel.user_id` no está en `esquema-bd`; se declara.

## R7. Permisos y alcance del rol

Hechos: `CollectionRoutePolicy` usa `transport_schedules.read` para ver y `transport_schedules.update` para todo lo demás. `index`, `board`, `pendingItems` y `resources` filtran solo por organización. `TransportRoute::isAccessibleBy` no mira al conductor. `ManifestLoadPolicy::recordSignature` deja a cualquier usuario del transportador firmar los dos roles en sitio. Los workflows de recorrido (`TransportRouteWorkflowSeeder`), programación (`TransportScheduleWorkflowSeeder`) y manifiesto (`ManifestLoadWorkflowSeeder`) autorizan por `hasRole`.

- **Decision**: permisos nuevos (nomenclatura `<modulo>.<accion>` de `PermissionSeeder`):
  - `transport_routes.execute`: horas, Recogido, No recogido, Descargado, firmas en sitio. Lo tienen LOGÍSTICA, ADMINISTRADOR y CONDUCTOR_AUXILIAR.
  - `transport_routes.read_assigned`: ver solo los recorridos asignados. Solo CONDUCTOR_AUXILIAR.
  - `transport_routes.void_checkpoint`: anular marcas. LOGÍSTICA y ADMINISTRADOR.
- Las acciones de ejecución pasan de `manage(transport_schedules.update)` a un método nuevo `execute()` de la policy:
  - con `transport_schedules.update`, cualquier recorrido de la organización (como hoy);
  - con `transport_routes.execute`, sin `.update`, solo si la ficha ligada al usuario es el conductor o el auxiliar del recorrido.
- `view()` acepta `transport_routes.read_assigned` con la misma condición. `index` se acota a "asignados" cuando el usuario no tiene `transport_schedules.read`. `board`, `pendingItems`, `resources`, `correct-quantities`, `issue-manifest`, `km`, `update`, `confirm` y `cancel` no cambian: el rol nuevo no tiene sus permisos.
- `ManifestLoadPolicy::recordSignature` y `view`/`pdf`: el rol nuevo solo firma o ve manifiestos de recorridos donde está asignado. La firma `DRIVER` sigue tomando la persona de la ficha del manifiesto (`ManifestLoadSignatureService.php:261`).
- Los tres seeders de workflow suman `CONDUCTOR_AUXILIAR` solo a las transiciones de ejecución: recorrido CONF→EJEC y EJEC→FIN; programación CONF→EJEC, EJEC→FIN y EJEC→CANC; manifiesto, las de firma.
- **Riesgo a revisar por `especialista-seguridad`**: IDOR entre recorridos del mismo transportador, firmas como encargado fuera de los recorridos asignados y personas compartidas entre organizaciones.

## R8. Hora de llegada en el manifiesto y zona horaria (aclaraciones 5, 11 y 15)

Hechos: `content_hash = sha256(canonicalJson(snapshot))` con todas las claves (`ManifestLoadCanonical.php:36`); solo se calcula al generar y el trigger congela el snapshot. Agregar una clave solo afecta a los manifiestos nuevos. `collected_at = stop.executed_at` (`ManifestLoadIssuer.php:66`). La zona viene de `carrierOrganization.timezone`.

- **Decision**:
  - `buildSnapshot` agrega `arrived_at` (UTC, desde la llegada vigente de la parada; `null` si no hay) y `timezone` fijo `America/Bogota`. `TEMPLATE_VERSION = 'v3'`.
  - `voidAndReplace` reconstruye el snapshot desde la parada, así que el reemplazo hereda la misma llegada sin código extra.
  - El PDF muestra "Hora de llegada al punto" y "Hora de generación del manifiesto" con `America/Bogota` fija, sin importar el `timezone` del snapshot (los manifiestos viejos de otra zona también se ven en hora de Bogotá).
  - `ManifestLoadPresenter` expone `arrived_at`.
- En el frontend ya se usa `America/Bogota` fija (`collectionRouteFormat.ts`), así que no cambia nada allí.
- **Alternatives considered**: zona de la organización (el usuario la descartó).

## R9. Backfill de recorridos ejecutados (aclaración 14)

- **Decision**: migración de datos con el patrón de `2026_11_10_000007_backfill_flow_type_on_waste_service_requests.php` (SQL en una constante y `down()` vacío). Inserta con `source = 'BACKFILL'` y `recorded_by = NULL`:
  - la salida del inicio con `started_at`, en recorridos EJEC o FIN;
  - la llegada y la salida con `executed_at`, en paradas COLLECTED, NOT_COLLECTED o UNLOADED.
- Es idempotente: no inserta si ya hay una marca vigente. Los manifiestos existentes no se tocan.

## R10. Residuo adicional: elegibilidad y alta (aclaraciones 16–20)

Hechos: no hay forma de agregar ítems a una solicitud APPROVED (`update` solo en DRAFT) ni de editar el recorrido en EJEC. `transport_schedule_items.waste_service_request_item_id` es NOT NULL con un único activo. `collect` exige cantidades de todos los ítems activos. `applyActualsForUnload` ignora en silencio los ítems sin línea de descargue. `WasteEligibilityService::eligibleApprovals($generator, $counterparty, $branchId, $evaluatorGestorId)` (`:46`) ya aplica APR, completitud técnica, contraparte y exclusión por sede.

- **Decision**: servicio nuevo `CollectionStopAdditionalWaste`, en una transacción con lock del recorrido y de la parada:
  - Elegibles: `eligibleApprovals` con el Generador, la contraparte y la sede del punto, menos los residuos ya activos en la programación y las aprobaciones vencidas (`valid_until`).
  - Alta:
    - crea un `waste_service_request_items` (estado ACCEPTED, snapshots de nombre, código y tratamiento como en `store`, `item_sequence` siguiente) con `added_on_site_at`/`added_on_site_by`;
    - crea su `transport_schedule_items` con cantidades estimadas en cero;
    - crea su línea en la `unload_request` del punto de descargue elegido con `transport_schedule_item_id`;
    - fija `unload_stop_id` si la parada no lo tenía.
  - Si la planta del tratamiento no es la del descargue elegido, guarda `on_site_plant_warning` y responde la advertencia (`PLANT_NOT_TREATMENT_BRANCH`, ya usada en la automatización). En cadena, solo se ofrecen las plantas de `unloadScope` (`UnloadRequestAutomationService.php:489`).
  - Una Solicitud de Descargue APPROVED se mantiene APPROVED con su cita: la línea se inserta directo, sin pasar por la re-sincronización que la devuelve a SUBMITTED (D5), y se encola un correo a la planta.
  - Retiro (FR-035): `withdrawn_at/by/reason` en el ítem de la solicitud; desactiva el ítem de la programación y la línea de descargue.
- **Permiso**: `transport_schedules.update` (solo LOGÍSTICA y ADMINISTRADOR).
- **Manifiesto**: `buildSnapshot` agrega `added_on_site: true` en las líneas que vienen de un ítem agregado. El PDF muestra la marca debajo del nombre del residuo.

## R11. Aviso a la planta (FR-032)

- **Decision**: notificación por correo en cola (`ShouldQueue`, canal `mail`, `EscapesMarkdown`), con el mismo patrón que `ReceptionScheduleNotification`, a los usuarios LOGÍSTICA y ADMINISTRADOR activos de la organización de la planta. Lleva el número de la Solicitud de Descargue, el residuo y el Generador. En cadena o delegada no menciona datos que la planta no deba ver.

## R12. Frontend

- **Editor** (`CollectionRouteEditorScreen.tsx`, `CollectionRouteStopList.tsx`):
  - "Poner en ruta" pasa a "Registrar salida" del punto de inicio, y desaparece "Finalizar recorrido".
  - Cada parada muestra "Registrar llegada" / "Registrar salida", la hora programada y la real, quién marcó, el tiempo en el punto y el historial de anuladas.
  - "Anular", con un diálogo de motivo, aparece si el usuario tiene `transport_routes.void_checkpoint`.
  - Los botones Recogido, No recogido y Descargado se habilitan según la llegada.
  - "Agregar residuo adicional" lleva un diálogo con la lista de elegibles y el punto de descargue.
- **Rol nuevo**: ítem de menú "Mis recorridos" (`transport_routes.read_assigned`), con un listado de los recorridos asignados que abre el editor en modo ejecución (sin acciones de planificación).
- **Fichas de personal**: sección "Cuenta de usuario" en el detalle de la ficha para ligar o desligar un usuario con el rol (ADMINISTRADOR).
- **Formato de horas**: `formatDateTime`/`formatTime` existentes (`America/Bogota`).

## Revisión de seguridad (T048, 2026-11-13, `especialista-seguridad`)

Sin hallazgos críticos ni fugas entre organizaciones. Bien resueltos: `scopeBindings` más la revalidación de `{stop}`, `{checkpoint}` e `{item}` en los servicios; el alcance del Conductor/Auxiliar (ficha activa, misma organización, estados CONF/EJEC/FIN, revalidado en cada petición); los 403 del rol en la planificación; manifiestos y archivos por la policy; el vínculo 1 a 1 con bloqueo y captura del único; la lista cerrada de elegibles; el correo escapado; el trigger solo-inserción.

**Técnicos (se corrigen, T049):**
- **H2 (Medio):** `CollectionStopAdditionalWaste::add`/`eligible` no revalidan la autorización del transportador (Modalidad 3), como sí hace `collect` (`assertStillAuthorized`). Un transportador al que el Gestor revocó la autorización puede ver los aprobados y escribir ítems en la solicitud del Generador.
- **H3 parte técnica (Medio):** al ligar, si `users.person_id` ≠ `transport_personnel.person_id`, avisar y registrar `person_mismatch` en el evento.
- **H7 (Bajo):** 500 posible por `$status['name']` nulo en `CollectionRouteCheckpoints`.
- **H8 (Informativo):** falta el evento `COLLECTION_ROUTE_FINISHED` cuando la salida del último punto finaliza el recorrido.

**Aceptados o documentados:**
- **H5 (Bajo):** el INSERT de marcas no se restringe en la base; el único camino que escribe es `CollectionRouteCheckpoints::record()`. Mismo modelo que la 013. Se revisa al llegar la captura sin conexión.
- **H8 (riesgo latente):** `seesOnlyAssigned` depende de que el rol no tenga `transport_schedules.read`. Un rol personalizado mal armado podría ver todos los manifiestos. Gobernanza de permisos.

**Decisiones de negocio (al usuario):**
- **H1:** quién puede registrar la firma del conductor (hoy, cualquiera del transportador, incluido el Auxiliar).
- **N2:** si el personal de EcoLink puede registrar horas, anular marcas y agregar residuos en recorridos ajenos (la 013 decidió que EcoLink no firma).
- **H6:** cuánto tiempo ve el Conductor/Auxiliar sus recorridos finalizados, y si ve el documento de su compañero.
- **H3:** si al reasignar una ficha a otra cuenta, la cuenta nueva ve el historial anterior de la ficha.
- **N3/N4 y H4:** qué protege el enmascarado de planta en cadena o delegada frente al transportador; hoy `plant_in_route` y la advertencia de planta pueden revelarla.

**Decisiones del usuario sobre la revisión (2026-11-13):** H1 → aclaración 25 (T049a); N2 → el staff de EcoLink puede actuar (aclaración 26, sin cambio); H6 → 30 días y sin documento del compañero (aclaración 27, T049b); H3 → hereda todo el historial (aclaración 28, sin cambio más allá del aviso ya implementado). H4/N3 (enmascarado de planta frente al transportador) quedan aceptados como riesgo bajo, pendientes de revisar con D9/D10 en la spec 015.

**Revisión US6 (2026-11-13, `especialista-seguridad`):**
- **M1 (corregido):** el alcance por asignación (`CollectionRoutePolicy::assignablePersonnel`) solo considera la ficha ligada si `users.person_id = transport_personnel.person_id`; la firma del transportador en sitio rechaza el desajuste con 422 `PERSON_MISMATCH` (defensa en profundidad), y la migración de datos `2026_11_13_000006` desliga los vínculos heredados de otra persona o de cuentas sin persona.
- **M2 (corregido):** "Crear cuenta desde la ficha" exige que la persona siga con vínculo activo en `organization_contacts` con la organización de la ficha (422 si no); la respuesta 201 trae `invited_email_masked` y el evento `TRANSPORT_PERSONNEL_USER_INVITED` guarda `invited_email` y `person_email_set`.
- **Aceptados como bajos/postergables:** B1, B2, B3, M3 e I1 (resumen de una línea pendiente: el detalle de estos hallazgos no se entregó al implementador; completarlo desde el informe de la revisión).

**Revisión US6, hallazgos bajos aceptados (resumen):**
- **B1:** los mensajes de error al invitar distinguen "correo de otra persona", "correo en uso" y "usuario en uso" en toda la plataforma (necesita `transport_personnel.update`). Se unificará con el alta normal de usuarios más adelante.
- **B2:** los manifiestos sueltos sin firmar no tienen ventana de 30 días (se cuenta desde `signed_at`); siguen visibles y firmables para su conductor.
- **B3:** la regla "firma remota del transportador solo en reemplazos" la impone la aplicación, no la base (se quitó `remote_role_check`).
- **M3:** al invitar a una persona sin correo se fija `people.email`, compartido entre organizaciones; mitigado por el vínculo activo de M2.
- **I1:** `captureModeFor` y la policy difieren en un reemplazo sin recorrido, que hoy no existe; falla de forma segura.
- **Pendiente menor:** `invited_email` completo en `security_logs` (dato personal en bitácora).
- **Decisiones del usuario:** aclaraciones 37–40 de la spec.
