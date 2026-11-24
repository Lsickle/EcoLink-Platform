# Research: Distribución de pesos de descargue (spec 020)

## R1. Modelo: tablas nuevas, no `conciliation_items`

- **Decision**: cinco tablas nuevas. Las líneas se cuelgan de `unload_reception_group_items` (UNIQUE por línea) y las bases de `unload_reception_groups`.
- **Rationale**:
  - El DDL de `conciliation_items` es por residuo y exige `conciliation_id`. Los grupos dentro de tolerancia no tienen conciliación.
  - `unload_reception_group_items.unloaded_weight_kg` es un estimado para el remanente ("no es la macro", spec 015) y no se toca.
  - La línea del grupo ya llega a la solicitud: `transport_schedule_item_id` → `waste_service_request_item_id` → `waste_service_requests.organization_id`/`branch_id`. Ese es el **servicio que solicitó** el generador (Clarification 15), la granularidad del certificado.
- **Alternatives**:
  - `conciliation_items` con `conciliation_id` nulo: descartado.
  - Escribir en `unload_reception_group_items`: mezcla el estimado con la base certificable y rompe la inmutabilidad de la 015.

## R2. Estado por el motor de workflow (D-WF-06)

- **Decision**:
  - catálogo `weight_distribution_statuses` con DRAFT "Borrador" (inicial) y CONFIRMED "Confirmada" (final);
  - workflow de sistema `WEIGHT_DISTRIBUTION`, con `entity_type` nuevo `WEIGHT_DISTRIBUTION` (`Workflow::ENTITY_TYPES` y `frontend/packages/app/features/admin/types.ts`; la BD no tiene CHECK);
  - transición DRAFT→CONFIRMED con los roles ADMINISTRADOR, LOGÍSTICA y OPERACIONES;
  - entity binding `weight_distributions.weight_distribution_status_id`.

  Igual que la 019:
  - **flujo único** con `resolveFor('WEIGHT_DISTRIBUTION', null)`;
  - el clon se bloquea en `WorkflowController::CLONE_UNSUPPORTED_ENTITY_TYPES`;
  - `actorMayConfirm()` es obligatorio en la policy.
- **Distribución automática**: `transitionAsSystem()` no verifica roles, porque no hay persona que confirme. Registra `workflow_logs` con `source = 'system'` y `user_id` = el usuario cuya acción la disparó (cierre o acuerdo), solo para trazar.
- **Rationale**: decisión del usuario del 2026-11-23. No se reutiliza `entity_type = CONCILIATION`, porque `ConciliationWorkflowService` resuelve por tipo sin tabla, y un segundo workflow del sistema de ese tipo volvería ambigua la resolución.
- **Alternatives**: columna con CHECK (descartada por el usuario).

## R3. Modo: con Subgestor o automático

- **Decision**: lo deducen los datos del descargue al crear la distribución, y se guarda en `mode`.
  - **Transportadora** = `unload_receptions.tenant_organization_id`, la dueña del recorrido (el mismo criterio que `ConciliationService` para `carrier_organization_id`).
  - **SUBGESTOR** si se cumplen las tres condiciones:
    - la transportadora tiene el rol de negocio **SUBGESTOR activo** (`in_array('SUBGESTOR', $org->activeBusinessRoleCodes())`, el mismo criterio que `Organization::canEvaluateTreatments`);
    - la transportadora ≠ `receiving_organization_id`;
    - alguna línea tiene un generador (`waste_service_requests.organization_id`) distinto de la transportadora.
  - **AUTOMATIC** en los demás casos: generador en autotransporte, gestor que recoge, o transportador sin rol Subgestor.
- **Rationale**: decisión del usuario del 2026-11-23 (Clarification 19). Solo el Subgestor distribuye a mano. Un transportador puro queda en reparto automático proporcional.
- **Alternatives**: deducir solo de los datos, sin exigir el rol. Lo descartó el usuario.

## R4. Cuándo se crea la distribución (Readiness)

- **Decision**: `WeightDistributionReadiness::evaluate(UnloadReception, User $trigger)` es idempotente (bloquea la recepción y es UNIQUE por recepción). Crea la distribución si:
  - la recepción está CLOSED;
  - ningún grupo con `requires_conciliation` deja de tener una conciliación AGREED;
  - no existe ya una distribución.

  Al crearla:
  - congela las bases en `weight_distribution_groups`;
  - llena las líneas con la sugerencia;
  - en modo AUTOMATIC, la confirma por el sistema en la misma transacción **de la preparación**;
  - en modo SUBGESTOR, la deja en DRAFT con `draft_saved_at = NULL` (pestaña "Por distribuir") y despacha `WeightDistributionPending` después del commit.

  **Desacoplada del cierre y del acuerdo** (Clarification 20, FR-024): los enganches **no** llaman a Readiness dentro de su transacción. Despachan el job en cola `PrepareWeightDistribution(receptionId, triggerUserId)` con `afterCommit`, 3 intentos y backoff. Si el job falla, el cierre o el acuerdo ya están hechos y no se revierten. El fallo se registra (`failed_jobs` y el evento `WEIGHT_DISTRIBUTION_PREPARE_FAILED`, sin datos personales) y se reintenta así:
  - **a mano**: `POST unload-receptions/{uuid}/weight-distribution` ("Solicitar distribución"), para usuarios de la transportadora con `weight_distributions.manage`. Llama a Readiness de forma síncrona. Es idempotente: si ya existe, devuelve la existente. Si el descargue todavía no tiene base, responde 422 `NOT_READY`;
  - **en lote**: el comando `weight-distributions:backfill`.

  **Enganches** (despachan el job):
  - `UnloadReceptionService::completeStop()` (el único punto que pasa a CLOSED);
  - `ConciliationService::accept()` y `registerSingleParty()` (los dos únicos caminos a AGREED);
  - el comando `weight-distributions:backfill` para los descargues cerrados antes del despliegue y para los que fallaron.

  En la bandeja, un descargue con base y sin distribución aparece en "Por distribuir" con `uuid` null y la acción **Solicitar distribución**.
- **Rationale**: la base de un grupo no cambia después de existir: la báscula queda fija al cerrar (el repesaje solo es posible antes, spec 015) y la conciliación acordada es inmutable (spec 019). Por eso FR-011 (descartar el borrador si cambia la base) se protege con una huella (R6) y no con un recálculo.
- **Alternatives**:
  - crear perezosamente al abrir: la automática no quedaría confirmada sin intervención (SC-004);
  - un job programado (cron): agrega latencia y no hace falta, porque el job en cola se despacha en cada cierre o acuerdo;
  - en la misma transacción del cierre: descartado por el usuario (Clarification 20), porque un fallo bloquearía el cierre.

## R5. Reparto en gramos (mayor resto)

- **Decision**: extraer `LargestRemainder::split(string $totalKg, array $weightsByKey): array` (en gramos con bcmath) desde `UnloadReceptionService::splitDeclared`, que pasa a usarlo con sus tests en verde. Reglas:
  - **Sugerencia de cada grupo**: reparte la base en proporción a `loaded_weight_kg`. Las líneas sin peso reciben 0. Si ninguna tiene peso, partes iguales (FR-006). Desempate estable por id de línea.
  - **Celda con varias líneas** (mismo generador, sede y residuo en el grupo, Clarification 14): al guardar, la cantidad de la celda se reparte entre esas líneas por el mismo método (proporcional al cargado, o en partes iguales si ninguna tiene peso).
- **Rationale**: una sola implementación del método que ya probó la spec 015.

## R6. Matriz, huella y concurrencia

- **Decision**: `WeightDistributionMatrix` arma la matriz:
  - **filas**: (generator_organization_id, branch_id), ordenadas por nombre de organización y de sede;
  - **columnas**: (group_id, waste_id), ordenadas por tratamiento, gestor y nombre de residuo;
  - **celdas**: habilitadas si existe al menos una línea con esa combinación;
  - **llave de celda**: `"{group_id}:{waste_id}:{branch_id}"`.

  La `structure_hash` es un SHA-256 de las llaves de celda ordenadas más las bases, y se guarda al crear la distribución. **Concurrencia**: `version` entera. Guardar y confirmar exigen `expected_version`; si no coincide, responden 409 `DISTRIBUTION_CHANGED`. La plantilla lleva `uuid`, `version` y `structure_hash`: si otro guardado cambió la `version`, la plantilla se acepta igual (reemplaza el borrador entero, FR-015), pero si la `structure_hash` difiere se rechaza con `TEMPLATE_OUTDATED`.
- **Rationale**: las filas por generador/sede y las columnas por residuo dentro del grupo son la forma que pidió el usuario. La huella detecta plantillas de otro descargue o de una estructura vieja (FR-014).

## R7. Plantilla .xlsx

- **Decision**: `WeightDistributionTemplate` genera dos hojas:
  - **"Distribucion"**:
    - fila 1: identificación (referencia del descargue);
    - filas 2 a 4: encabezados de columna (tratamiento · gestor / residuo / base del grupo);
    - columnas A–B: generador / sede, más una columna oculta con la llave de la fila.
    - Las celdas sin carga van bloqueadas (protección de hoja sin contraseña significativa, como ayuda) y con relleno gris.
    - Al pie, una fila de suma por grupo con fórmulas, solo como ayuda visual.
  - **"_meta"**: oculta, con `uuid`, `structure_hash`, llaves de columna y versión de la plantilla.

  `WeightDistributionImporter`:
  - lee con `SafeXlsxReader` (lector XLSX explícito, tope de descompresión, filtro de filas y columnas al tamaño de la matriz);
  - valida la hoja `_meta` contra la distribución;
  - recorre las celdas y reporta **todos** los errores con fila, columna (letra y encabezado) y código: `NOT_NUMERIC`, `NEGATIVE`, `TOO_MANY_DECIMALS`, `EMPTY_REQUIRED`, `LOCKED_CELL_FILLED`, `STRUCTURE_CHANGED`, `FORMULA_WITHOUT_VALUE`;
  - si todo es válido, reemplaza el borrador entero.

  La protección de hoja **no** es un control: el servidor valida igual las celdas bloqueadas.
- **Fórmulas** (decisión del usuario del 2026-11-23): `SafeXlsxReader` gana una opción `cachedFormulaValues`. Toma `getOldCalculatedValue()` (el valor que guardó la aplicación de hojas de cálculo) y **nunca** calcula. Si una celda con fórmula no trae valor guardado, da error `FORMULA_WITHOUT_VALUE`. Las cargas masivas de las specs 001 y 018 siguen como están: rechazan las fórmulas.
- **Límites**: 2 MB por archivo, 500 filas y 300 columnas. Cada carga se registra en `weight_distribution_imports` con usuario, fecha, sha256, resultado, número de errores y los primeros 200 errores en jsonb. El archivo no se guarda.

## R8. Visibilidad y permisos

- **Decision**:
  - **Permisos nuevos**: `weight_distributions.read` (nivel 1) y `weight_distributions.manage` (nivel 2), para ADMINISTRADOR, LOGÍSTICA y OPERACIONES de todas las organizaciones (decisión del usuario).
  - **`WeightDistributionPolicy`**:
    - `view`: la transportadora con `read`; la receptora con `read` solo si la recepción es PLATFORM (H2 de la 019, con `partiesClause` reutilizado); el staff con `read`.
    - `manage`: la transportadora, con modo SUBGESTOR, `manage`, `actorMayConfirm` y estado DRAFT.
    - Todo lo invisible responde 404 idéntico (`denyAsNotFound`). Quien ve pero no puede actuar recibe 403.
  - **En la 015 y la 019**: sin `weight_distributions.read` se muestra solo el estado, sin enlace (H7 de la 019).
  - **Generadores**: no ven la distribución en modo SUBGESTOR (Clarification 8). En modo AUTOMATIC, el generador en autotransporte es la transportadora y la ve.

## R9. Aviso como evento por permiso

- **Decision**: `WeightDistributionPending` (evento de dominio, despachado después del commit) lleva `distribution_id`, `organization_id` (la transportadora) y `permission` (`weight_distributions.manage`). El listener `NotifyWeightDistributionPending` usa `OrganizationNotifier::notify()` para enviar `WeightDistributionPendingNotification` (en cola, después del commit).
- **Rationale**: el futuro sistema de notificaciones con bandeja agrega su propio listener sobre el mismo evento, sin tocar esta spec.

## R10. Bandeja

- **Decision**: `GET weight-distributions?tab=`.
  - **Pestañas**: `pending` (DRAFT con `draft_saved_at` NULL), `draft` (DRAFT con `draft_saved_at` no nulo), `confirmed` y `awaiting_conciliation`.
  - `awaiting_conciliation` se calcula: recepciones CLOSED de la transportadora, sin distribución, con algún grupo que requiere conciliación sin AGREED.
  - El staff ve todas las pestañas de todas las organizaciones.
  - La receptora ve solo `confirmed` y `draft` de las de modo PLATFORM, para consultar.

  Una consulta por pestaña, con conteos por pestaña para las etiquetas.

## R11. Auditoría

- **Decision**: `SecurityEventLogger` registra:
  - `WEIGHT_DISTRIBUTION_CREATED` (con modo);
  - `WEIGHT_DISTRIBUTION_DRAFT_SAVED`;
  - `WEIGHT_DISTRIBUTION_IMPORT_ACCEPTED` y `WEIGHT_DISTRIBUTION_IMPORT_REJECTED` (con número de errores);
  - `WEIGHT_DISTRIBUTION_CONFIRMED`;
  - `WEIGHT_DISTRIBUTION_AUTO_CONFIRMED`;
  - `WEIGHT_DISTRIBUTION_REQUESTED` ("Solicitar distribución", con `outcome` CREATED/EXISTING/NOT_READY) y `WEIGHT_DISTRIBUTION_PREPARE_FAILED` (clase de la excepción, sin mensaje).

  La línea de tiempo se arma con `workflow_logs`, `weight_distribution_imports` y los eventos de guardado.

## R13. Anulación (Clarification 21) y endurecimiento (revisión T047)

- **Decision**: la anulación es una transición del motor CONFIRMED → ANNULLED (`WeightDistributionWorkflowService::transition`, con revisión de rol), con permiso `weight_distributions.annul`, motivo obligatorio y `expected_version`. La fila conserva sus valores; solo se permiten los campos de anulación (trigger). El UNIQUE por descargue pasa a parcial sobre las vigentes. Después del commit se despacha `PrepareWeightDistribution`; Readiness crea la nueva con el **modo vigente** y fija `replaced_by_distribution_id` en la anulada. Auditoría `WEIGHT_DISTRIBUTION_ANNULLED` (sin el motivo en la metadata, como en la 019). La spec de certificados bloqueará la anulación si hay certificado (`CERTIFIED`).
- **Endurecimiento**:
  - H1: limitadores propios para importar, plantilla, solicitar y anular (patrón de las cargas masivas);
  - H3: `transitionAsSystem` rechaza una distribución que no sea AUTOMATIC;
  - H11 / FR-026: el resumen de estado solo va a las partes y al staff;
  - H2: la receptora sigue viendo nombres completos (decisión del usuario, Clarification 23);
  - H4–H10 y H12: deuda en Linear.
- **Alternatives**: borrar y recrear (rompe la inmutabilidad y la trazabilidad); reabrir la misma fila a DRAFT (pierde lo confirmado).

## R12. Backfill

- **Decision**: el comando `php artisan weight-distributions:backfill` recorre las recepciones CLOSED sin distribución y llama a Readiness con un usuario de sistema (`--actor=<user id>` obligatorio). Es idempotente, y se corre al desplegar después de los seeders.
