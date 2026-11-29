# Research: spec 028

Hechos verificados contra el código el 2026-11-28 (informe de exploración; rutas en `backend/`). Cada decisión cita el hecho que la condiciona.

## R1 — El residuo recibido es una entidad nueva: `received_lots` ("lote recibido")

**Hecho**: `unload_reception_groups` y `unload_reception_group_items` quedan congelados por trigger al cerrar la recepción (`2026_11_14_000007`: el grupo solo admite `pending_unload`/`updated_at`; los ítems nada fuera de OPEN). El modo Agrupado/Por residuo se elige **después** del cierre (spec FR-001), así que no puede ser una columna de esas tablas.

**Decisión**: dos tablas nuevas, no congeladas:
- `reception_group_handlings` (1 por grupo de una recepción PLATFORM cerrada): `mode` GROUPED | PER_WASTE, `grouped_name`, `version`, quién y cuándo eligió. Es además el **punto de serialización** del grupo (`FOR UPDATE`) para tratar, cerrar saldo, comprometer certificados y (spec 027) almacenar.
- `received_lots`: la unidad que se trata, se almacena y se certifica. GROUPED → 1 lote por grupo (`unload_reception_group_item_id` NULL). PER_WASTE → 1 lote por group_item. Cambiar de modo (FR-003, solo sin nada tratado, cerrado, comprometido ni almacenado) borra y recrea los lotes del grupo.

Se crean en `UnloadReceptionService::completeStop()` (mismo commit del cierre, solo PLATFORM) con el modo sugerido: GROUPED si `WeightDistributionReadiness::modeFor()` daría SUBGESTOR (transportador con rol SUBGESTOR activo, distinto del receptor, con líneas de otros generadores); si no, PER_WASTE. Se extrae `modeFor()` a un helper reutilizable para no duplicar el criterio.

**Alternativas**: columna en `unload_reception_groups` (choca con el trigger; relajarlo debilita la inmutabilidad de la spec 015); usar el grupo directamente como unidad (no cubre Por residuo); usar `weight_distribution_lines` (lo que se quiere eliminar: cambian de id al anular y no existen antes de distribuir).

## R2 — Tope del grupo

**Hecho**: `UnloadReceptionGroup::conciliatedWeightKg()` devuelve `received_weight_kg` si no requiere conciliación, lo acordado si está AGREED y `null` mientras está pendiente. La base de la distribución (`weight_distribution_groups.base_kg`) sale de ese mismo método.

**Decisión** (Clarification 8): `tope(grupo) = conciliatedWeightKg() ?? received_weight_kg`. Pendiente de conciliar → lo pesado; acordada → lo acordado. Se calcula, no se guarda.

## R3 — Tratamientos apuntan a lotes

**Hecho**: `waste_treatment_execution_inputs.weight_distribution_line_id` (FK restrict) y `waste_treatment_balance_closures.weight_distribution_line_id` (UNIQUE); triggers `waste_treatment_line_overflow`, `_line_is_confirmed`, `_inputs_confirmed_line`, `_line_of_gestor` (`2026_11_29_000004..6`); `TreatmentBalance` y `TreatmentPendingQuery` trabajan por línea confirmada.

**Decisión**:
- Inputs y cierres pasan a `received_lot_id` (NOT NULL tras backfill); se elimina `weight_distribution_line_id` de ambas tablas y se reemplazan los triggers por equivalentes por lote/grupo (overflow contra el tope del grupo; lote de una recepción PLATFORM cerrada del gestor; consistencia de sede/habilitación igual que hoy).
- Cierres de saldo: dejan de ser UNIQUE; un lote admite varios cierres (Clarification 16).
- **Saldo**:
  - GROUPED: `tope − tratado finalizado − cerrado`; disponible = saldo − comprometido en tratamientos en curso.
  - PER_WASTE: el control duro es por **grupo** (`Σ tratado+cerrado+en curso de los lotes del grupo ≤ tope`). Para mostrar y para "Pendientes", el saldo del lote es `distribuido − tratado − cerrado` si hay distribución confirmada; si no, el remanente del grupo.
  - Cierre de saldo en PER_WASTE exige distribución confirmada (Clarification 17); en GROUPED cierra `tope − tratado`.
- **Mezcla** (`assertMixing`): la clave de "residuo distinto" pasa a ser `waste_id` del group_item en PER_WASTE y `G:<lot_id>` en GROUPED.
- **Bloqueo**: `reception_group_handlings` `FOR UPDATE` en orden de id antes de la ejecución (reemplaza `lockLines`).
- **Distribución**: se elimina la regla `TREATMENT_EXISTS` (servicio `assertWithoutTreatments` y trigger `weight_distributions_with_treatments`); se mantiene `CERTIFIED`.

**Migración**: para cada grupo de recepción PLATFORM cerrada existente → handling PER_WASTE + un lote por group_item; cada input/cierre existente toma el lote de `line.unload_reception_group_item_id`. Determinista; falla la migración si alguna línea no mapea.

## R4 — Compromisos de certificado (asignación cronológica)

**Hecho**: `CertificateService::issue()` bloquea distribuciones `FOR SHARE`, el certificado `FOR UPDATE`, valida con `applyTreatments()` (`TREATMENT_PENDING`) y copia `treated_from/until/disposal_method` al ítem. `certificate_item_sources` = `(certificate_item_id, weight_distribution_line_id, waste_service_request_item_id, quantity_kg)`. La revocación no toca tratamientos.

**Decisión**: tabla `certificate_lot_commitments`: `certificate_id`, `certificate_item_id`, `waste_service_request_item_id`, `received_lot_id`, origen (`waste_treatment_execution_id` **o** `waste_treatment_balance_closure_id`), `quantity_kg > 0`, `released_at` (al revocar).
- **Necesidad** de un ítem por lote: Σ de sus fuentes cuyo `line.unload_reception_group_item_id` cae en ese lote (GROUPED: cualquier ítem del grupo; PER_WASTE: el propio).
- **Disponible** de un lote: `Σ inputs de tratamientos finalizados + Σ cierres − Σ compromisos vigentes`. En PER_WASTE además nunca más que lo distribuido del ítem (el excedente es **diferencia**, Clarification 9).
- **Asignación** (FR-009): por ítem del certificado (orden de id) y por lote, toma de los orígenes en orden `finished_on, finalized_at, id`, y los cierres al final; parte un origen si hace falta.
- **Emisión**: nuevo `CertificateLotAvailability::lockAndAllocate()` reemplaza `applyTreatments()`: bloquea los handlings de los grupos involucrados `FOR UPDATE` (orden de id) **después** del `FOR SHARE` de distribuciones y **antes** del certificado; si algún lote no alcanza → 422 `TREATMENT_PENDING` con `{lot, needed_kg, available_kg, missing_kg}` por lote.
- **Fechas y método** por ítem: `treated_from` = mínimo `started_on` de los tratamientos usados; `treated_until` = máximo `finished_on`; con cierres, el último tratamiento finalizado del lote (la 025 exige al menos uno). Método = métodos distintos de esos tratamientos (mismo `joinedMethods`).
- **Revocación**: marca `released_at` de sus compromisos en la misma transacción (FR-011).
- **Datos existentes**: para cada certificado emitido vigente se generan compromisos con la misma regla cronológica (sus lotes PER_WASTE tienen tratado ≥ distribuido por construcción de la 025).

`CertificateTreatmentSummary` pasa a calcular, para borradores, necesidad/disponible/faltante por lote (FR-012) y, para emitidos, lo comprometido.

## R5 — Resumen de cantidades: columnas + historial

**Hecho**: no existe resumen. `waste_service_request_items.actual_quantity/actual_weight` no los escribe ningún servicio. No hay `audit_logs`; el patrón es `security_logs` (+ `workflow_logs` para estados).

**Decisión**:
- Columnas nuevas en `waste_service_request_items` (el usuario pidió "una columna por cantidad"): `initial_kg`, `loaded_kg`, `unloaded_kg`, `conciliated_kg`, `distributed_kg`, `treated_kg`, `certified_kg` (NUMERIC(18,3) NULL). En `received_lots`: `unloaded_kg`, `conciliated_kg`, `treated_kg`, `certified_kg`, `delivered_kg` (este lo llena la 027).
- Tabla `waste_quantity_events` (historial, solo inserción): `subject_type` (REQUEST_ITEM | RECEIVED_LOT), `subject_id`, `stage`, `old_kg`, `new_kg`, `source` (código del proceso: SERVICE_REQUEST, COLLECTION, RECEPTION_CLOSE, CONCILIATION, DISTRIBUTION_CONFIRM, DISTRIBUTION_ANNUL, TREATMENT, BALANCE_CLOSURE, CERTIFICATE_ISSUE, CERTIFICATE_REVOKE, MANUAL, BACKFILL), `source_ref` (jsonb: ids del documento), `reason`, `user_id`, `created_at`.
- **Un solo servicio** `WasteQuantityLedger` con métodos por etapa (`onCollected`, `onReceptionClosed`, `onConciliationAgreed`, `onDistributionChanged`, `onTreatmentChanged`, `onCertificateChanged`, `correct`). Cada uno **recalcula** desde las tablas de verdad la etapa afectada para los ítems/lotes involucrados, escribe solo si cambia y registra el evento. Se llama **dentro de la misma transacción** del proceso (no listeners ni jobs: el resumen nunca queda desfasado de lo que lo causó).
- **Reglas de cálculo** (FR-022, Clarifications 11–13):
  - initial: `estimated_weight` de la solicitud (al crear/editar el borrador).
  - loaded: `Σ transport_schedule_items.actual_weight_kg` activos; al cerrar la recepción, si sigue NULL → = initial (automático).
  - unloaded: al cerrar; con Subgestor (mismo criterio de R1) = `group_item.unloaded_weight_kg ?? group_item.loaded_weight_kg` por aparición (confirmado por el usuario el 2026-11-28: así un descargue parcial no cuenta dos veces el remanente; en un descargue total es igual a la cargada); sin Subgestor, `LargestRemainder::split(received_weight_kg, loaded)` del grupo (el mismo reparto que la distribución automática). Suma de todas las apariciones del ítem.
  - conciliated (por residuo): = unloaded (automática; la conciliación se ve **solo a nivel de grupo**, Clarification 15). En el lote GROUPED: tope del grupo (lo pesado o lo acordado). Corregible a mano.
  - distributed: `Σ l.quantity_kg` de líneas de distribuciones confirmadas no anuladas; al anular vuelve a NULL (o al valor de la nueva automática).
  - treated: PER_WASTE = `Σ inputs finalizados` de sus lotes; GROUPED = `Σ compromisos vigentes` del ítem (se llena al emitir su certificado).
  - certified: `Σ fuentes` de certificados emitidos vigentes.
  - Lote: unloaded = tope pesado del grupo (GROUPED) o unloaded del ítem; conciliated análogo; treated = Σ inputs finalizados; certified = Σ compromisos vigentes.
- **Corrección manual** (Clarification 14): solo initial/loaded/unloaded/conciliated; motivo obligatorio; responsable por etapa (generador → initial; transportador de la ruta → loaded; gestor receptor → unloaded/conciliated) con rol ADMINISTRADOR, o staff. Queda fijada (`*_corrected_at` no es necesario: el historial dice que fue MANUAL); un recálculo posterior del mismo proceso la sobrescribe y lo registra (el dato del proceso es posterior). No altera manifiestos, grupos ni distribuciones (FR edge case).
- **Backfill**: comando idempotente `quantities:backfill` que llena las columnas desde los datos existentes con evento `BACKFILL` (solo ítems con `initial_kg` NULL y sin eventos). Se invoca desde un seeder idempotente para que Render lo corra con `migrate --seed`.

**Alternativas**: tabla de resumen separada (el usuario pidió columnas en el residuo); recalcular al leer sin guardar (no da historial ni consulta barata); listeners en cola (riesgo de desfase y de perder eventos).

## R6 — Estado visible para generador y Subgestor

**Hecho**: `ServiceRequestTreatmentStatus::forItems()` da PENDING/IN_PROGRESS/TREATED por línea confirmada, y `ServiceRequestDetailScreen` lo pinta en `TreatmentStatusCell`.

**Decisión**: pasa a calcularse por `waste_service_request_item` desde sus lotes y el resumen: CERTIFIED si `certified_kg ≥ distributed_kg > 0`; TREATED (PER_WASTE) si tratado+cerrado ≥ distribuido; IN_PROGRESS si su lote (o el agrupado) tiene un tratamiento en curso o algo tratado; PENDING si no. Fechas: las del certificado si está certificado; si no, las de los tratamientos de su lote. Nunca se exponen cantidades ni nombres de otros generadores del agrupado (FR-015).

## R7 — Web

- **Recepción en planta** (`UnloadReceptionDetailScreen`): por grupo, selector Agrupado/Por residuo y nombre del agrupado (si el usuario puede), bloqueado con explicación cuando ya hay movimiento.
- **Tratamientos → Pendientes** (`TreatmentPendingScreen`): filas por lote (agrupado o residuo) en vez de `line_id`; columnas tope/tratado/saldo y "Sin distribución" cuando aplica.
- **Detalle de tratamiento**: inputs por lote.
- **Certificados**: en el borrador, por ítem, lote de origen, necesario, disponible, faltante; en la bandeja, pestaña/filtro "Listos para emitir".
- **Solicitud**: tabla de cantidades por etapa por residuo + historial en un diálogo; corrección manual (formulario con motivo) para quien puede.

## R8 — Lo que no cambia

Distribución (modos y cálculo), cantidades del certificado (lo distribuido), borradores que nacen al confirmar la distribución, gestor externo, serie de certificados, PDF (solo toma las fechas nuevas).
