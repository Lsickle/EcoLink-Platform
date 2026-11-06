# Research: Aprobación técnica del Subgestor y estados técnico y comercial independientes

Fecha: 2026-11-06. Reemplaza la versión anterior del mismo día (modelo de dos ejes obligatorios, descartado por el usuario tras hablar con el equipo comercial).

## R1. Dónde se guardan la aprobación técnica y el registro comercial del Subgestor

**Decision**: columnas nuevas en `waste_treatment_approvals`, con prefijo `intermediary_`. Solo se usan cuando la evaluación tiene intermediario (`forwarded_by_organization_id` o `delegated_by_organization_id`).

- **Técnico del Subgestor**: `intermediary_technical_status_id` (FK `respel_statuses`, códigos `TECH_*`), `intermediary_technical_approved_at`, `intermediary_technical_approved_by`, `intermediary_technical_notes`.
- **Comercial del Subgestor**: `intermediary_commercial_status_id` (FK `respel_statuses`, códigos `COM_*`), `intermediary_commercial_approved_at`, `intermediary_commercial_approved_by`, `intermediary_unit_price`, `intermediary_currency`, `intermediary_billing_unit`, `intermediary_commercial_notes`.
- **CHECK**: las columnas `intermediary_*_status_id` son NULL si y solo si no hay intermediario.

**Rationale**:
- Las preguntas que hace el sistema ("¿tiene todas sus aprobaciones técnicas?", "¿sigue viva?") se responden con una sola fila, sin JOIN. Así los scopes de viabilidad, la bandeja compartida y la validación de solicitudes siguen siendo una consulta.
- La relación es 1:1 y no hay más de un intermediario por cadena (spec 006: Generador → Subgestor → Gestor, sin más niveles).
- Se reusan el catálogo `respel_statuses` y los atributos virtuales que ya existen para `technical_status` y `commercial_status`.

**Alternatives considered**: una tabla aparte 1:1 (`waste_treatment_approval_intermediary_reviews`). Es más normalizada, pero obliga a un JOIN en cada scope de viabilidad y a otro modelo con su propia política, sin ninguna ganancia real mientras la cadena sea de un solo nivel.

**Esquema**: se documenta en `esquema-bd` en la misma tarea que la migración (principio I).

## R2. Regla del estado del residuo (solo lo técnico)

**Decision**: `WasteEvaluationStatusService::syncAfterTechnicalChange(approval)` se llama después de cualquier cambio técnico, del Gestor o del Subgestor:

| Técnico del Gestor | Técnico del Subgestor | Residuo (si estaba en REV o CLS) |
|---|---|---|
| APPROVED | no aplica (directa) | **APR** |
| APPROVED | PENDING | **CLS** |
| APPROVED | APPROVED | **APR** |
| REJECTED, o cualquiera con Subgestor REJECTED | — | `returnToDeclaredIfIdle()` |

- **`approveFinal()`** y su ruta se eliminan.
- **Guarda**: APR solo se alcanza desde REV o CLS. `transitionWaste()` hoy deja entrar a APR desde Suspendido, y la regla nueva lo impide.
- **Lo comercial no llama a esta función** (FR-010). Se mantiene la decisión del 2026-08-14.

## R3. "Viable" y "trabajo activo"

- **Técnicamente completa**: `is_active`, técnico del Gestor APPROVED y técnico del Subgestor NULL o APPROVED.
  - La usan `Waste::hasViableTreatment()`, `scopeWithViableTreatment()`, `scopeWithoutViableTreatment()` (bandeja compartida), la Solicitud de Servicio y el asistente.
  - Hoy esos métodos miran solo el técnico del Gestor; se les agrega la condición del Subgestor.
- **Trabajo activo** (`hasActiveEvaluationWork()`): además de las solicitudes activas, cuenta las evaluaciones `is_active` en las que ningún técnico está REJECTED. Una cadena con el técnico del Subgestor pendiente cuenta como trabajo activo, así que el residuo no vuelve a Declarado mientras el Subgestor decide.
- **`PreapprovedVisibilityService`** (catálogo de preaprobados, spec 004) no cambia: es del preaprobado, no de una cadena.

## R4. Quién ejecuta cada acción

Políticas nuevas en `WasteTreatmentApprovalPolicy`:

| Política | Permiso | Organización del actor | Condición extra |
|---|---|---|---|
| `evaluateTechnical` (Gestor) | `treatment_approvals.evaluate` | `organization_id` | — |
| `evaluateIntermediaryTechnical` | `treatment_approvals.evaluate` | intermediario (`forwarded_by`) | técnico del Gestor APPROVED; el propio en PENDING |
| `evaluateCommercial` (Gestor) | `treatment_approvals.approve` | `organization_id` | — |
| `evaluateIntermediaryCommercial` | `treatment_approvals.approve` | intermediario (`delegated_by ?? forwarded_by`) | — |

- El personal de EcoLink pasa todas las políticas.
- **Acciones del Gestor**: las técnicas pasan a `evaluateTechnical` y las comerciales (`quote`, `negotiate`, `approveCommercial`, `rejectCommercial`, `cancel`) a `evaluateCommercial`, ya no a `evaluate`. Es la decisión 6 del usuario: lo comercial lo ejecuta quien tiene el permiso de aprobar. Además `approveCommercial` deja de exigir precio.
- **`update()`** se divide por campo:
  - técnicos (`requires_*`, `restrictions`, `technical_notes`, `detailed_notes`) → `evaluateTechnical`;
  - comerciales del Gestor (`unit_price`, `currency`, `billing_unit`, `minimum_quantity`, `maximum_quantity`, `commercial_notes`, `valid_from`, `valid_until`) → `evaluateCommercial`;
  - comerciales del Subgestor (`intermediary_unit_price`, `intermediary_currency`, `intermediary_billing_unit`, `intermediary_commercial_notes`) → `evaluateIntermediaryCommercial`;
  - cada grupo queda bloqueado cuando su eje está en un estado final.
- **Workflow**: las transiciones del Subgestor se resuelven con `Workflow::resolveFor('TREATMENT', intermediaryId)`, con los mismos códigos `TECH_*`/`COM_*`.
- **Evaluación delegada** (`storeDelegatedForWaste`): técnico del Gestor e intermediario en APPROVED al crearla (decisión 4), comercial del intermediario en `COM_DRAFT`, y el residuo pasa a APR por R2.

## R5. Datos existentes (FR-015, FR-016)

- **Evaluaciones con `forwarded_by` o `delegated_by`**: la migración llena `intermediary_technical_status_id` y `intermediary_commercial_status_id`:
  - **delegadas**: técnico intermediario APPROVED, porque el registro ya contaba como su aprobación;
  - **reenviadas con residuo APR**: técnico intermediario APPROVED, para no dejar inconsistente un residuo que ya está Aprobado (FR-015);
  - **reenviadas sin residuo APR**: técnico intermediario PENDING;
  - **en todos los casos**: comercial intermediario `COM_DRAFT`.
- **Residuos CLS de una evaluación vigente directa con técnico APPROVED**: un comando de datos los pasa a APR y registra el evento `WASTE_APPROVED` con el motivo "paso final retirado (spec 008)" (FR-016, confirmado por el usuario).
- **Base local hoy**: 3 residuos APR; los CLS se cuentan al implementar.

## R6. Lo que ve el Generador

`CommercialCounterpartyService::maskApprovalForGenerator()` amplía el ocultamiento:

- **Técnico**: el Generador recibe un solo `technical_status`:
  - `APPROVED` si la evaluación está técnicamente completa;
  - `REJECTED` si cualquiera de las dos aprobaciones técnicas se rechazó;
  - `PENDING` en otro caso, con `technical_stage: 'INTERMEDIARY'` cuando falta solo la del Subgestor, para mostrar "En evaluación del Subgestor".
- **Comercial**: si hay intermediario, el Generador recibe en `commercial_status` y en los términos los valores del Subgestor (`intermediary_*`), nunca los del Gestor. Sin intermediario recibe los del Gestor, como hoy.
- **Se ocultan** las columnas `intermediary_*` crudas y las del Gestor.

## R7. Visibilidad de los dos estados (FR-012)

- **Detalle del residuo** (`WasteController::show`) y **listado de residuos**: se agrega `evaluation_summary: { technical_status, technical_stage?, commercial_status }`, tomado de la evaluación vigente más avanzada y calculado para el actor con las mismas reglas de R6. Se hace con eager loading, sin N+1.
- **Evaluaciones de Tratamiento** (lista y detalle):
  - el Subgestor ve las dos columnas técnicas y las dos comerciales;
  - el Gestor ve las suyas;
  - el Generador ve las de R6.

## R8. Aviso al Subgestor

Correo nuevo `WasteIntermediaryTechnicalPendingNotification` vía `OrganizationNotifier::notify(intermediaryId, 'treatment_approvals.evaluate', …)` cuando el Gestor aprueba lo técnico en una cadena. Los nombres van escapados con `EscapesMarkdown` (lección de la spec 006).

## R9. Solicitud de Servicio

- **Validación** del ítem: residuo APR (ya existe) y evaluación técnicamente completa (R3). Hoy solo mira el técnico del Gestor.
- **Listados del asistente**: aplican el mismo criterio.
- **Lo comercial no se exige.**

## R11. Decisiones tras la revisión de seguridad (2026-11-06)

- **A3 (herencia vía Subgestor)**: `PreapprovedVisibilityService::intermediarySubgestorIdFor()` devuelve el Subgestor por el que el Generador alcanza al Gestor, o `null` si hay vínculo directo activo. Criterio determinista: el vínculo Generador↔Subgestor activo más antiguo (menor id). `PreapprovedTreatmentInheritanceService::inherit()` crea la evaluación con ese `forwarded_by` y avisa al Subgestor después del commit.
- **M4 (lo que ve el Generador de la técnica del Gestor)**: la máscara pone en `null` `technical_notes` (salvo rechazo del Subgestor, que muestra el suyo), `restrictions` y `detailed_notes`. Para la Actividad se eligió neutralizar **al leer** la descripción de `WASTE_RETURNED_TO_DECLARED`, en vez de escribirla neutral: cubre también los logs ya escritos sin modificarlos (RN-158) y conserva el motivo para el Subgestor, el Gestor y EcoLink. El evento lleva ahora `metadata.rejected_by` (`GESTOR`/`INTERMEDIARY`).
- **B2 (congelamiento)**: `CommercialCounterpartyService::chainLinksActive(approval, side)`. Una delegada registrada por EcoLink (`delegated_by` = organización plataforma) no se congela: no tiene vínculos. Se refleja en los `can_*`.
- **Permisos**: `Permission::TREATMENT_EVALUATION_CODES` (evaluar, aprobar) se admite en organizaciones con `can_treat_waste` o con rol de negocio SUBGESTOR activo (`Organization::canEvaluateTreatments()`). `GESTOR_ONLY_CODES` conserva el resto (`treatment_approvals.update`, preaprobados).

## R10. Pruebas y seguridad

- **Pest**:
  - directa: técnica → APR;
  - cadena: Gestor → CLS, Subgestor → APR;
  - el Subgestor no puede aprobar antes que el Gestor;
  - el Gestor no puede ejecutar acciones del Subgestor, ni el Subgestor las del Gestor;
  - rechazo del Subgestor con y sin otro trabajo activo;
  - delegada → APR;
  - herencia de preaprobado;
  - comercial del Gestor y del Subgestor independientes y sin efecto en el residuo;
  - precio opcional;
  - `update()` por grupo;
  - máscara del Generador (sin datos del Gestor);
  - solicitud de servicio con un residuo CLS de cadena → 422;
  - ruta `approve-final` → 404;
  - migración de datos;
  - correo al Subgestor.
- **Vitest**: botones por capacidad (`can_*`), aviso "Falta la aprobación técnica del Subgestor", columnas técnica y comercial por perspectiva, sin "Aprobar Residuo".
- **Seguridad**: el Subgestor pasa a escribir sobre evaluaciones del Gestor y cambia la máscara del Generador. Revisión de `especialista-seguridad` antes de cerrar.
