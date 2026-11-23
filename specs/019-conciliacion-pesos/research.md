# Research — Spec 019: Conciliación de pesos de descargue

Verificado contra el código del 2026-11-21 (commit b60862f; R2 actualizado el 2026-11-22) y contra `esquema-bd`, en las líneas 648–708 (`conciliations`, `conciliation_items`) y 1269–1325 (`unload_receptions`, `unload_reception_groups`).

## R1. Tablas: `conciliations` adaptada + `conciliation_proposals` nueva; no se crea `conciliation_items`

**Decisión**:
- Se crea `conciliations` con el nombre y la mayoría de las columnas del esquema, adaptada a la unidad "grupo" (Clarification 1):
  - `unload_reception_group_id` es UNIQUE: una conciliación por grupo (FR-001).
  - Se agregan referencias explícitas a la recepción, el recorrido y el MDE (opcional).
- Se crea `conciliation_proposals`, una fila por propuesta (FR-005 a FR-008).
- **No** se crea `conciliation_items`: es por residuo (`waste_service_request_item_id`, `waste_id` NOT NULL) y corresponde a la distribución de pesos, la spec siguiente.

**Desvíos del DDL documentado** (se registran en `esquema-bd` al cerrar):

| DDL | Spec 019 | Por qué |
|---|---|---|
| `requesting_organization_id` / `counterpart_organization_id` | `carrier_organization_id`, `receiving_organization_id`, `opened_by_organization_id`, `awaiting_organization_id` | Las partes son fijas (transportadora y receptora). Cualquiera abre y el turno alterna (Clarifications 2–3) |
| `reason VARCHAR(100) NOT NULL`, `description TEXT NOT NULL` | Pasan a cada propuesta (`reason TEXT NOT NULL`) | El motivo es por propuesta (FR-005, FR-007) |
| `disputed_quantity` | No existe | Sin estado de disputa |
| `status VARCHAR` | `conciliation_status_id` FK a `conciliation_statuses` | D-WF-06 (R2) |
| `agreed_quantity NOT NULL DEFAULT 0` | `agreed_quantity_kg NULL`, con CHECK de que no es NULL cuando `agreed_at` no es NULL | Distingue un 0 acordado de "sin acordar" (hallazgo 8 del análisis) |
| `allows_certificate_generation` | No existe | Lo decidirá la spec de certificados (CU-073.8 fuera de alcance) |
| `reference_number UNIQUE` global | UNIQUE (`tenant_organization_id`, `reference_number`) | Numeración por organización transportadora, igual que MAN y MDE (R6) |
| `transport_schedule_id`, `manifest_load_id` | No existen | El grupo cruza varias programaciones; la trazabilidad a residuos la tiene `unload_reception_group_items` |
| `is_active`, `deleted_at`, `metadata` | No existen | Una conciliación no se borra ni se desactiva (FR-009, FR-010) |
| `counterpart_user_id` | `agreed_by_user_id` + `agreed_by_organization_id` | Quién aceptó |

**Alternativas descartadas**:
- Reutilizar el DDL tal cual, con un único `conciliation_item` por grupo: obliga a inventar `waste_id` y `waste_service_request_item_id`, que no existen a nivel de grupo.
- Guardar las propuestas en JSON dentro de `conciliations`: pierde las restricciones, el orden y la auditoría por fila.

## R2. Estado: motor de workflow con catálogo `conciliation_statuses` (D-WF-06) — **decidido por el usuario el 2026-11-22**

**Decisión**: se cumple D-WF-06. `conciliations.conciliation_status_id` es una FK a un catálogo nuevo, `conciliation_statuses`, gobernado por el motor de workflow genérico (D-WF-01, `entity_type = CONCILIATION`, que ya existe en `Workflow::ENTITY_TYPES`). Sigue el patrón exacto de `manifest_unloads`: `ManifestStatusSeeder`, `ManifestUnloadWorkflowSeeder` y `ManifestUnloadWorkflowService`.

**Estados (decisión del usuario, 2026-11-22)**: solo dos.
- `OPEN` "Abierta" (`is_initial`).
- `AGREED` "Acordada" (`is_final`).

Los otros estados que lista Notion (En revisión, Contrapropuesta, En negociación, Rechazada, Cerrada) no se cargan. Las contrapropuestas no cambian el estado: cambian el turno (`awaiting_organization_id`). Si la distribución o el certificado necesitan otro estado (por ejemplo "Cerrada"), se agrega con configuración del motor y una fila en el catálogo, sin cambiar la estructura de `conciliations`.

**Piezas**:
- **Migración** `conciliation_statuses`: mismas columnas que `unload_request_statuses`. Es un catálogo base bajo la organización plataforma, con UNIQUE (tenant_organization_id, code).
- **`ConciliationStatusSeeder`**: las 2 filas.
- **`ConciliationWorkflowSeeder`** (workflow de sistema `code = CONCILIATION`, versión 1 PUBLISHED):
  - una transición `OPEN → AGREED`, con roles ADMINISTRADOR, LOGÍSTICA y OPERACIONES;
  - el `WorkflowEntityBinding` (`conciliations`, `conciliation_status_id`, `conciliation_statuses`).
  - Se agrega a `DatabaseSeeder` y **se debe correr al desplegar**, como `TransportScheduleWorkflowSeeder`.
- **`ConciliationWorkflowService::transition()`**:
  - copia de `ManifestUnloadWorkflowService`;
  - resuelve con `Workflow::resolveFor('CONCILIATION', $conciliation->carrier_organization_id, 'conciliations')`;
  - escribe el estado y los atributos (`agreed_*`, `awaiting_organization_id = NULL`) en la misma escritura;
  - registra un `WorkflowLog` con `process_type = CONCILIATION` y el tenant de la transportadora.

**Flujo único (decisión del usuario, 2026-11-22, por el hallazgo H1 de seguridad)**: la conciliación usa siempre el workflow de sistema (`resolveFor('CONCILIATION', null)`), y `CONCILIATION` entra en `CLONE_UNSUPPORTED_ENTITY_TYPES`. Así una parte no puede definir qué roles de la otra aceptan. Los estados futuros se agregan en el flujo base.

**Doble control de quién actúa**:
1. **El motor** valida el rol con `assertActorAuthorizedForTransition`.
2. **`ConciliationPolicy`** valida la parte, el turno, que la organización esté activa y que no sea staff.

El motor deja pasar al staff, pero la policy lo bloquea antes. El servicio llama al motor con `authorizeActor = true`: si una organización personaliza su workflow y quita un rol, ese rol deja de poder aceptar.

**Una sola parte**: en la misma transacción se inserta en `OPEN`, con turno = la organización del actor, y se transiciona a `AGREED` por el motor. Así el historial del motor tiene la misma transición en los dos modos.

**Consecuencias en el modelo**:
- Los CHECK sobre `status` se reemplazan por CHECK sobre `agreed_at` y `awaiting_organization_id`, porque un CHECK no puede leer el código del catálogo. Ver data-model §1.
- El trigger de inmutabilidad se activa con `OLD.agreed_at IS NOT NULL`.
- La API sigue exponiendo `status` como código (`OPEN` | `AGREED`) más `status_name`, leído del catálogo.

**Alternativa descartada**: columna `status` VARCHAR con CHECK, como `unload_receptions`. Era menos trabajo, pero se apartaba de D-WF-06, y cada estado nuevo requería una migración.

## R3. Partes, turno y modo

- **Transportadora** = `unload_receptions.tenant_organization_id`, la organización del recorrido: el Subgestor, o el Generador que se transporta a sí mismo.
- **Receptora** = `unload_receptions.receiving_organization_id`, la que pesó o, en EXTERNAL, el gestor de referencia (Assumption 2).
- `mode = SINGLE_PARTY` si la recepción está en modo EXTERNAL, o si transportadora = receptora (aclaración 13 de la spec 015). En los demás casos, `BILATERAL`. El modo se calcula al abrir y queda fijo.
- En SINGLE_PARTY actúa la **transportadora**, que es la organización única cuando las dos coinciden.

## R4. Quién actúa: permisos nuevos y policy

- **Permisos nuevos**:
  - `conciliations.read` (prioridad 1)
  - `conciliations.manage` (prioridad 2)

  Módulo `conciliations`. Se asignan a ADMINISTRADOR, LOGÍSTICA y OPERACIONES en `RolePermissionSeeder` (Clarification 8). Siguen la convención `<tabla>.<acción>` del repo, como `unload_receptions.weigh`. Los permisos de CU-073 (`conciliation.update`, `conciliation.dispute`, `conciliation.agree`) nunca se catalogaron; se reemplazan por uno solo, porque las tres acciones las hace el mismo conjunto de roles.
- **`ConciliationPolicy`**:
  - `view`: el actor tiene `conciliations.read` y es de la transportadora o de la receptora del grupo, **o** es staff con `conciliations.read`.
  - `act`: el actor tiene `conciliations.manage`, no es staff (`isPlatformStaff()`, aunque tenga el permiso por su rol) y su organización está activa (patrón `AssertsBulkImportOrganizationsActive` de la spec 018). Además es de la organización a la que le toca responder (bilateral) o de la transportadora (una sola parte).
- **El lado transportador lo hacen los usuarios de la organización con el permiso**, no la tripulación. A diferencia de la spec 015, no se usa `CollectionRoutePolicy::execute()`: conciliar es una tarea administrativa posterior al recorrido.
- **Gestor de referencia (decisión del usuario, 2026-11-22, H2)**: en un descargue EXTERNAL, el lado receptor no ve la conciliación. Solo la ven la transportadora y el staff, igual que en `UnloadReception::scopeVisibleToPlant`. El lado receptor de los scopes y de `view` exige `mode = PLATFORM`.
- **No visible = 404 idéntico**: `Conciliation::findVisibleOrFail()`, como `WasteBulkImport::findVisibleOrFail()`. Los grupos se resuelven con un scope `visibleTo($actor)`, y los listados filtran en SQL.

## R5. Concurrencia e invariantes

- **Al abrir**:
  - transacción con `lockForUpdate` sobre el `unload_reception_group`;
  - se verifican `requires_conciliation = true` y la recepción CLOSED;
  - el UNIQUE `unload_reception_group_id` es la última defensa: la violación se traduce a 409 `CONCILIATION_EXISTS` con el uuid de la existente.
- **Al aceptar o contraproponer**:
  - `lockForUpdate` sobre la conciliación;
  - se verifican el estado OPEN, el turno de la organización del actor y que el `proposal_uuid` enviado sea la última propuesta pendiente;
  - si no coincide, 409 `CONCILIATION_CHANGED` (FR-019).
- **Inmutabilidad (FR-010)**: triggers PostgreSQL, como los de la spec 015.
  - En `conciliations`, con `agreed_at` no NULL (estado AGREED) la fila queda congelada.
  - En `conciliation_proposals` las filas son de solo inserción, salvo el paso PENDING → ACCEPTED o REJECTED (con `responded_*`).
  - DELETE prohibido en las dos tablas.
- **Contrapropuesta distinta (FR-007)**: el servicio lo valida con 422 `SAME_AS_REJECTED`.
- **Cantidades**:
  - `NUMERIC(18,3)`, ≥ 0. La API recibe un número; el frontend convierte la coma con `parseDecimalInput` (spec 015).
  - Si la cantidad es mayor que `loaded_weight_kg` y el grupo no tiene `missing_weight_count > 0`, se acepta y la respuesta devuelve `warnings: ["ABOVE_LOADED"]`. No bloquea (Edge Case).

## R6. Número de referencia

- `CNC-{año}-{000001}` con `DocumentSequence::next($carrierOrganizationId, DocumentSequence::CONCILIATION, $year)`, dentro de la transacción de apertura.
- La secuencia es **por organización transportadora**, igual que `MAN-` (spec 013).
- Se agrega la constante `CONCILIATION` a `app/Services/DocumentSequence.php`.

## R7. Evidencias: archivos de la propuesta, enviados en la misma petición

- Las evidencias se suben **en la misma petición multipart** que crea la propuesta (`evidence[]`, hasta 5).
  - En SINGLE_PARTY, mínimo 1 (FR-011).
  - Es necesario porque la evidencia de una sola parte debe existir antes de quedar AGREED, y porque una conciliación acordada no admite archivos nuevos.
- Se guardan en `files` con:
  - `entity_type = CONCILIATION_PROPOSAL`;
  - `file_category = CONCILIATION_EVIDENCE`;
  - PDF, JPG, PNG o WEBP de hasta 10 MB, el mismo límite y la misma lista que `UNLOAD_RECEIPT` (FR-017);
  - sin chequeo de hash duplicado.
- El guardado del binario que hoy está dentro de `FileController::store()` (nombre en el servidor, disco por defecto, `storage_provider`, hash y metadatos) se **extrae** a un servicio reutilizable (`StoredFileWriter`), que usan el controlador y la conciliación. `FileController::store` mantiene su comportamiento, cubierto por sus tests actuales.
- **Subida y descarga**:
  - `ENTITY_FILE_CATEGORIES['CONCILIATION_PROPOSAL'] = []`: nada se sube por `POST /files`, igual que `MANIFEST_LOAD`.
  - La descarga usa el `GET files/{file}/download` existente, autorizado por `ConciliationProposalPolicy::view`, que delega en `ConciliationPolicy::view`.
  - Se aplican los encabezados `nosniff` y CSP sandbox de la spec 015.
- **Alternativa descartada**: primero crear la propuesta y luego subir los archivos con `POST /files`. Deja una ventana en la que la conciliación de una sola parte quedaría AGREED sin evidencia, o una propuesta en un estado intermedio que no existe en la spec.

## R8. Avisos: correos en cola

Dos notificaciones nuevas, siguiendo el patrón de `UnloadRequestResourcesChangedNotification`: `ShouldQueue`, `afterCommit()`, `EscapesMarkdown`, `MailBlock`, y datos ya resueltos.

- **`ConciliationAwaitingResponseNotification`**:
  - Cuándo: al abrir una conciliación bilateral o al contraproponer.
  - A quién: `OrganizationNotifier::notify($awaitingOrganizationId, 'conciliations.manage', …)`, con el respaldo del correo de la organización.
  - Contenido: número, recorrido, tratamiento · gestor, cantidad propuesta, organización que propone y enlace a `/admin/conciliations/{uuid}`. Nunca el motivo completo ni los archivos (FR-024).
- **`ConciliationAgreedNotification`**:
  - Cuándo: al aceptar.
  - A quién: al **usuario** que hizo la propuesta aceptada, si sigue activo. Si no, a su organización con `OrganizationNotifier`.
- Que el correo falle no revierte la acción (FR-025): se encola después del commit.
- La conciliación de una sola parte no envía correo, porque no hay otra parte.

## R9. Inicio (spec 017)

- **Tarjeta nueva `ConciliationsPendingCard`**:
  - Etiqueta "Conciliaciones de peso", permiso `conciliations.read`, audiencia `tenant`.
  - Desglose: `awaiting_me` ("Esperan tu respuesta") y `to_conciliate` ("Por conciliar").
  - El enlace va a `/admin/conciliations?tab=awaiting_me`, o a `?tab=to_conciliate` si no hay ninguna esperando.
  - Cada contador del desglose trae su propio `href` a su pestaña (`?tab=awaiting_me` / `?tab=to_conciliate`) y la web lo pinta como enlace aparte, fuera del enlace de la tarjeta, que se conserva (FR-023; la clave de la caché pasa a `home_summary:v2`).
  - Módulo `CERTIFICADOS` (R11).
- **`UnloadsToResolveCard`** pierde el desglose "Fuera de tolerancia (30 días)" y queda solo con remanentes (FR-023). Su `href` pasa a `/admin/unload-receptions/carrier` sin `since=30d`, igual que en `cardCatalog.ts`. Se ajustan sus tests. `CarrierUnloadFollowUpQuery::conciliationInWindow` se retira si queda sin uso. El filtro `since=30d` de la lista del transportador se conserva: lo usa la pantalla "Descargues por resolver".
- La caché del Inicio (5 minutos, aclaración 19 de la spec 017) no se invalida al conciliar.
  - La clave de la caché incluye la huella de los permisos de cada usuario, así que borrarla para toda una organización exigiría recalcular el contexto de cada usuario.
  - Se acepta el mismo margen que tienen las demás tarjetas, y "Actualizar" fuerza el recálculo. SC-006 quedó redactado con ese margen.

## R10. Integración con la spec 015

- `UnloadReceptionResource`: en las variantes del transportador y de la planta, cada grupo con `requires_conciliation` agrega `conciliation: { status: NONE|OPEN|AGREED, uuid, reference_number, agreed_quantity_kg }`. Se carga en una consulta, sin N+1.
- Nada en `unload_receptions` ni en sus grupos se escribe al conciliar (FR-012). Los triggers de la 015 lo impedirían de todos modos.
- **Cantidad conciliada del grupo para las specs siguientes**: `UnloadReceptionGroup::conciliatedWeightKg()` devuelve:
  - `agreed_quantity_kg` si hay una conciliación AGREED;
  - `received_weight_kg` si el grupo no requiere conciliación;
  - `null` si está pendiente.

  Es el único punto que la distribución leerá.
- **Pantalla del MDE** (`RouteManifestUnloadDetail`): se arma desde la copia congelada del manifiesto (`ManifestUnloadIssuer`), que no guarda el id del grupo. Por eso conserva la marca general sin enlace. El estado por grupo con enlace se ve en el detalle de la recepción y en el panel del recorrido.

## R11. Frontend

- **Rutas**:
  - `/admin/conciliations`: bandeja con pestañas `to_conciliate | awaiting_me | awaiting_other | agreed`; para el staff, `to_conciliate | open | agreed` (contracts §1). Las opciones de los filtros salen de `GET conciliations/filters` (§1b).
  - `/admin/conciliations/[uuid]`: detalle.
  - `/admin/conciliations/groups/[groupId]`: comparativo con el formulario de apertura, para un grupo sin conciliación. Si ya existe una conciliación, redirige a su detalle.
- **Menú lateral**: ítem "Conciliación de pesos" en el grupo **Certificados**, hoy vacío y oculto. La conciliación es el primer paso de la cadena conciliación → distribución → certificado. El permiso es `conciliations.read`, para tenant y staff.
- **Dónde va el código**:
  - API y tipos en `frontend/packages/app/features/admin/conciliationApi.ts` y `conciliationTypes.ts`;
  - pantallas en `frontend/apps/next/features/admin/conciliations/`;
  - se reutilizan `receptionFormat.ts` (formato de kg y `parseDecimalInput`), los badges y la tabla de la spec 015, y la descarga de archivos ya existente.
- **Spec 015**: el detalle de la recepción (`UnloadReceptionDetailScreen`) y el detalle del recorrido (`RouteManifestUnloadDetail`) muestran un badge por grupo ("Por conciliar", "Conciliación abierta" o "Acordada: X kg") con enlace (FR-022).

## R12. Auditoría

`SecurityEventLogger::log` con los eventos `CONCILIATION_OPENED`, `CONCILIATION_COUNTERED`, `CONCILIATION_AGREED` y `CONCILIATION_SINGLE_PARTY_AGREED`, en la misma transacción.
- Metadata: `conciliation_id`, `reference_number`, `unload_reception_group_id`, `proposal_id`, `quantity_kg`, `acting_organization_id` y `evidence_file_ids`.
- El motivo **no** va en metadata, porque puede contener datos personales; queda en la propuesta.
- La línea de tiempo del detalle (FR-018) se arma con las propuestas, sus respuestas y el acuerdo. La transición OPEN → AGREED también queda en `workflow_logs` (R2), pero las contrapropuestas no son transiciones del motor, así que la línea de tiempo no se arma desde ahí.
