# Research: Registro de tratamientos (spec 025)

## R1. Unidad y saldo

- **Decision**: la entrada es la **línea de distribución de pesos** (`weight_distribution_lines`, una por ítem de grupo de recepción = residuo de un generador) de una distribución **CONFIRMED** de una recepción en modo PLATFORM cuyo gestor es la organización del actor. Saldo = `quantity_kg` − Σ cantidades en tratamientos FINALIZED − saldo cerrado. Lo En proceso se muestra como "comprometido" pero no descuenta; al registrar o finalizar se valida contra el saldo **menos lo comprometido por otros tratamientos en proceso**, con bloqueo `FOR UPDATE` de las líneas (SC-002).
- **Rationale**: es la unidad que ya alimenta `certificate_items` (spec 021) y la única con kg por residuo.
- **Alternatives**: `manifest_unload_items` del diseño canónico (no se llena en el flujo de recorridos); grupos de recepción (sin kg por generador).

## R2. Tablas

- **Decision**: nombres canónicos donde existen (`esquema-bd` `waste_treatment_executions`, `waste_treatment_execution_inputs`), con forma ajustada:
  - `waste_treatment_executions`: organización gestora, sede (`branch_id`), `treatment_id`, `branch_treatment_id`, `status` (PENDING|IN_PROGRESS|FINALIZED|CANCELLED), `started_on`, `finished_on` (fechas), `method_applied`, `observations`, `responsible_user_id`, `cancellation_reason`, `version`, código `TRT-año-consecutivo` (`DocumentSequence`).
  - `waste_treatment_execution_inputs`: `weight_distribution_line_id`, `quantity_kg` (> 0 al finalizar), UNIQUE (ejecución, línea).
  - `waste_treatment_outputs` (nueva): tipo SUBPRODUCT|RESULTING_WASTE, descripción, cantidad, unidad (FK `measurement_units`), destino.
  - `waste_treatment_execution_files` (evidencias): FK `files` (patrón de evidencias existente, sin UNIQUE de hash).
  - `waste_treatment_balance_closures` (nueva): línea UNIQUE, `quantity_kg`, `justification`, usuario, fecha (solo inserción).
  - `treatments.requires_evidence` boolean DEFAULT false (catálogo global, staff-only).
- Trigger: ejecución FINALIZED/CANCELLED inmutable (salvo `updated_at`); inputs, outputs y evidencias no cambian si la ejecución no está IN_PROGRESS/PENDING.

## R3. Estados por el motor de workflow

- **Decision**: `entity_type` nuevo **`TREATMENT_EXECUTION`** (TREATMENT ya lo usa la aprobación RESPEL). Flujo de sistema no clonable con PENDING → IN_PROGRESS → FINALIZED y PENDING/IN_PROGRESS → CANCELLED (motivo, RN-199); roles OPERACIONES, TECNICO_AMBIENTAL, ADMINISTRADOR con business role gestor. Seeder `TreatmentExecutionWorkflowSeeder`; agregar a `CLONE_UNSUPPORTED_ENTITY_TYPES`.
- Crear deja IN_PROGRESS directamente (PENDING solo si se guarda sin fecha de inicio).

## R4. Certificado

- **Decision**: `CertificateReadiness`/`CertificateService::issue` exige que cada `certificate_item` con cantidad > 0 tenga sus líneas de distribución con saldo 0 (tratadas o cerradas): 422 `TREATMENT_PENDING` con la lista. `certificate_items.treated_from/treated_until` y `disposal_method` se calculan al emitir desde los tratamientos finalizados (mín. inicio, máx. fin, métodos distintos unidos con " · ") y la edición manual se deshabilita para borradores (los emitidos no cambian). La spec 021 validaba la fecha manual; esa validación se reemplaza.
- Distribución (spec 020): `annul` rechaza 422 `TREATMENT_EXISTS` si alguna línea tiene inputs en ejecuciones IN_PROGRESS/FINALIZED o cierre de saldo.

## R5. Acceso

- **Decision**: permisos `treatments.executions.read`, `.manage` (crear, editar, finalizar, anular), `.close_balance`; OPERACIONES, TECNICO_AMBIENTAL, ADMINISTRADOR. Policy: permiso + organización del actor = gestor de la recepción + business role gestor; 404 para el resto. Generador/Subgestor: estado de tratamiento por ítem en el detalle de la solicitud (endpoint existente ampliado), sin evidencias ni observaciones.

## R6. Concurrencia

- `version` en la ejecución (`expected_version`, 409). Al finalizar o editar cantidades: `lockForUpdate` sobre las líneas afectadas en orden de id.
