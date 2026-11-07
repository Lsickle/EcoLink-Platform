# Research: Spec 009 — Solicitud de descargue creada por el Generador

Verificado contra el código el 2026-11-06. Rutas relativas a `backend/` o `frontend/`.

## Línea base (lo que hay hoy)

- `unload_requests` (`2026_07_21_000003`): `receiving_branch_id` NOT NULL; `origin_branch_id`, `carrier_organization_id`, `vehicle_id`, `transport_personnel_id`, `estimated_arrival_at` NULL; `service_modality` default `COLLECTION`; `decided_by`/`decided_at`/`rejection_reason`. **No hay columna de destinatario ni de segundo paso de aprobación.**
- Estados (`UnloadRequestStatusSeeder`): `DRAFT`, `SUBMITTED`, `APPROVED`, `REJECTED`. Workflow `UNLOAD_REQUEST` (`UnloadRequestWorkflowSeeder`, idempotente con `updateOrCreate`):
  - DRAFT→SUBMITTED solo con rol LOGÍSTICA;
  - SUBMITTED→APPROVED/REJECTED solo con rol OPERACIONES.
- `UnloadRequestController`: `index`, `store`, `show`, `submit`, `approve`, `reject`. **No hay `update` ni `destroy`.**
  - `store()` no valida que la sede receptora sea de un vinculado, que la sede de origen sea propia, que el residuo sea propio o elegible, ni la cartera. Acepta cantidad 0.
  - `submit()` no exige vehículo ni conductor ni revalida nada.
- `assertVehicleBelongsToOrganization` solo mira la organización (incluye eliminados, no mira si está activo). `AssertsTransportPersonnelIsAssignable` sí exige activo y vínculo activo.
- `index`/`isAccessibleBy()`: transportador u organización de la sede receptora.
- No hay endpoint para que un Generador liste sedes de otra organización (`organizations/{org}/branches` solo sirve en la dirección Gestor→Generador).
- La lógica de elegibilidad, la cartera y las exclusiones por sede viven como métodos **privados** de `ServiceRequestController` (`eligibleWastes` 335-411, `assertCarteraNotBlocked` 959-973, `branchExclusionErrors` 1009-1035, `assertBranchBelongsToOrganization` 1059-1068).
- `CommercialCounterpartyService::counterpartiesFor()` da los Gestores y Subgestores vinculados (`role` GESTOR/SUBGESTOR). Si una organización está en ambos, se reporta como GESTOR. `resolveForApproval()` da `counterparty_organization_id` = `delegated_by ?? forwarded_by ?? organization_id`.

## Decisiones

### R1 — Destinatario como columna propia
- **Decision**: nueva columna `unload_requests.target_organization_id` (FK `organizations`, NULL).
  - Se llena solo en la creación manual (spec 009).
  - Queda NULL en las que nacen de una programación (FR-026).
- **Rationale**: el destinatario escogido no siempre es el dueño de la sede receptora (US3). Sin la columna no se puede saber quién decide el primer paso, ni a quién se le muestra la solicitud.
- **Alternatives**:
  - `metadata` jsonb: rechazada, porque no se puede indexar ni usar para la visibilidad con integridad referencial.
  - Inferirlo de las evaluaciones: rechazada, porque es ambiguo cuando hay varias.

### R2 — Cuándo hay dos pasos
- **Decision**: hay dos pasos si `target_organization_id` no es NULL y es distinto de la organización de la sede receptora. No se guarda una bandera aparte.
- **Rationale**: es la regla de la decisión 7, sin estado redundante que pueda desincronizarse.

### R3 — Estado intermedio
- **Decision**: nuevo estado `INTERMEDIARY_APPROVED` ("Pendiente del Gestor"), más dos columnas nuevas: `intermediary_decided_by` (FK `users`, NULL) e `intermediary_decided_at` (NULL). Transiciones nuevas en el seeder:
  - `SUBMITTED → INTERMEDIARY_APPROVED` (el Subgestor aprueba su paso);
  - `INTERMEDIARY_APPROVED → APPROVED` (el Gestor confirma);
  - `INTERMEDIARY_APPROVED → REJECTED` (el Gestor rechaza).

  El rechazo del Subgestor usa la transición `SUBMITTED → REJECTED` que ya existe.
- **Rationale**:
  - Precedente: los cambios al workflow se hacen en el seeder idempotente (reparto del 2026-10-12, commit 60173c9). No hay migraciones que inserten transiciones.
  - Con las columnas propias, `decided_by`/`decided_at` siguen siendo la decisión final, y la cita de recepción y el manifiesto no cambian.
- **Alternatives**: reutilizar `decided_by` para el primer paso. Rechazada, porque perdería quién aprobó cada paso (Key Entities de la spec).

### R4 — Roles en las transiciones (hallazgo, confirmado)
- **Hallazgo**: el workflow solo deja enviar a LOGÍSTICA y decidir a OPERACIONES. Un usuario que solo tiene ADMINISTRADOR pasa la Policy (tiene los permisos), pero el motor le responde 403. La spec asume que el Administrador puede crear, enviar y decidir.
- **Decision**: agregar ADMINISTRADOR a todas las transiciones del workflow `UNLOAD_REQUEST`, tanto a las existentes como a las nuevas. **Confirmado por el usuario (2026-11-06)**, también para las solicitudes automáticas.

### R5 — Alcance de la creación manual (hallazgo, confirmado)
- **Hallazgo**: `store()` hoy es la creación "anticipada" (D-RCP) de cualquier transportador, con `service_modality` enviada por el cliente (podía ser COLLECTION). Ninguna pantalla la usa.
- **Decision**: la creación manual pasa a ser **solo autotransporte**:
  - `service_modality` = `SELF_TRANSPORT`, fijada por el servidor;
  - transportador = organización del actor;
  - `target_organization_id` obligatorio y dentro de `counterpartiesFor()` del actor.

  Una solicitud COLLECTION manual deja de ser posible; las de recolección siguen naciendo desde la programación. **Confirmado por el usuario (2026-11-06).**
- **Alternatives**: mantener dos caminos (con o sin destinatario). Rechazada: el camino viejo no valida nada (riesgo IDOR/cross-tenant) y no tiene consumidor.

### R6 — Elegibilidad compartida
- **Decision**: extraer de `ServiceRequestController` a `App\Services\WasteEligibilityService`:
  - `eligibleApprovals(int $generatorOrgId, int $counterpartyId, ?int $branchId, ?int $evaluatorGestorId = null)`;
  - `branchExclusionErrors(...)`;
  - `cartera(...)`.

  Los dos controladores usan el servicio, y `ServiceRequestController` conserva su comportamiento: sus tests deben seguir verdes sin tocarlos.
- **FR-010**: con `$evaluatorGestorId` se filtra `organization_id = X` y `(forwarded_by = S OR delegated_by = S)` (las dos, igual que `resolveForApproval`).
- **Rationale**: es la misma regla de elegibilidad de la solicitud de cargue, sin duplicarla (FR-009).

### R7 — Cartera (FR-016a)
- **Decision**: se verifica el par (organización del Generador, `target_organization_id`) en `organization_cartera_statuses` con `blocksNewRequests()`, al guardar y al enviar.
  - En la US3 es el par Generador↔Subgestor.
  - Error sobre `target_organization_id`: «No es posible crear solicitudes de descargue para esta organización: el estado de cartera actual las bloquea.»
- **Nota**: la solicitud de cargue verifica la cartera por ítem contra el Gestor que evaluó (`approval->organization_id`), no contra la contraparte. En la spec 009 cuenta el destinatario escogido. No está documentado si hoy se guardan pares Generador↔Subgestor en esa tabla (la columna se llama `gestor_organization_id`). Si no existen filas así, la verificación simplemente no bloquea; no hace falta migración.

### R8 — Sedes receptoras (FR-004 a FR-007)
- **Decision**: endpoint nuevo `GET unload-requests/receiving-branches?target_organization_id=`. Devuelve grupos por organización:
  - si el destinatario es un Gestor: solo ese Gestor;
  - si es un Subgestor: el Subgestor más sus Gestores con `subgestor_gestor_relationships` activo, con nombre.

  Solo sedes activas (`is_active` y `status = 'ACTIVE'`). Cada sede trae nombre, dirección, municipio y departamento. Es el único lugar que expone los Gestores del Subgestor al Generador (FR-007).
- **Alternatives**: ampliar `organizations/{org}/branches`. Rechazada, porque abriría la excepción a la spec 006 a cualquier consumidor de ese endpoint.

### R9 — Destinatarios (FR-003)
- **Decision**: endpoint nuevo `GET unload-requests/counterparties`. Usa `counterpartiesFor()` del actor y marca los destinatarios con cartera bloqueada (`cartera_blocked: true`) para que la pantalla lo explique. No filtra por residuos listos: el formulario indica si no hay residuos elegibles.
- **Rationale**: reutilizar `service-requests/counterparties` ataría la pantalla al permiso `service_requests.read`. Este endpoint se gatea con `unload_requests.create`.

### R10 — Vehículo y conductor (FR-014, FR-017)
- **Decision**:
  - **Vehículo**: de la organización, no eliminado, `is_active` y `operational_status = 'ACTIVE'`.
  - **Conductor**: el trait existente.
  - **Cuándo**: se valida al guardar si viene, y es obligatorio al enviar.
- `assertVehicleBelongsToOrganization` queda más estricto para todos los usos del controlador. Las solicitudes automáticas no pasan por él.

### R11 — Edición y eliminación del Borrador (FR-018)
- **Decision**: `PUT unload-requests/{id}` (reemplaza cabecera e ítems, con las mismas validaciones de `store`) y `DELETE unload-requests/{id}` (soft delete), solo en DRAFT, con Policy `manage`.

### R12 — Validaciones de cabecera nuevas
- **Cantidad**: `gt:0` (FR-012).
- **Fecha estimada de llegada**: `after_or_equal:now` si viene (FR-013).
- **Sede de origen**: obligatoria, propia y activa (FR-008).
- **Unidad**: `unit_of_measure` es el **código** de `measurement_units`; se valida que exista.

### R13 — Revalidación al decidir (FR-023)
- **Decision**: antes de cualquier aprobación se verifica:
  - que el vínculo Generador↔destinatario siga activo (`counterpartiesFor` del transportador);
  - en dos pasos, que también siga activo `subgestor_gestor_relationships` (destinatario, organización receptora).

  Rechazar siempre se permite. Solo aplica cuando `target_organization_id` no es NULL.

### R14 — Visibilidad (FR-024)
- **Decision**: `index`, `show` e `isAccessibleBy()` suman la condición `target_organization_id = tenant del actor`. El Gestor de la US3 ya la ve como receptor.

### R15 — Frontend
- **Decision**:
  - **Nuevas páginas**: `/admin/unload-requests/new` y `/admin/unload-requests/[id]/edit`, con un formulario de una sola página (`UnloadRequestForm`, no asistente) dividido en secciones: Destinatario y sedes → Residuos → Transporte.
  - **Detalle**: se suman destinatario, sede de origen, conductor, el estado "Pendiente del Gestor" y los botones por paso.
  - **Listado**: se suman el botón "Nueva solicitud de descargue" y la columna Destinatario.
- No se extrae nada del asistente de la solicitud de cargue: su tarjeta de ítem usa `measurement_unit_id` y `waste_treatment_approval_id`, que aquí no aplican. Se reutilizan solo `fetchBranches`, `fetchVehicles`, `fetchTransportPersonnel` y el catálogo de unidades.
