# Research: Solicitar la evaluación a un Gestor o Subgestor sin escoger tratamiento

Relevamiento del código del 2026-11-05 (agente de planificación, solo lectura). Las referencias son archivo:línea.

## R1. Modelado: tabla nueva de solicitudes (alternativa B)

- **Decision**: tabla nueva `waste_evaluation_requests`. Una fila es una solicitud dirigida a un destinatario (Gestor o Subgestor). Cuando el destinatario asigna tratamiento, se crea la evaluación existente (`waste_treatment_approvals`) y la solicitud queda enlazada a ella. Un reenvío S→G es una fila hija con `parent_request_id`.
- **Rationale**:
  - `waste_treatment_approvals` tiene `branch_treatment_id` NOT NULL (migración `2026_07_19_000001`, l.43) y la invariante "`organization_id` siempre es un Gestor" (l.8-14).
  - Unos 15 puntos del backend y 3 pantallas del frontend acceden a `branch_treatment` sin protección. Dos ejemplos: `WasteDetailScreen.tsx:1326` y `TreatmentApprovalDetailScreen.tsx:430,439,578`.
  - Con B, esa tabla, su factory, los preaprobados, las Solicitudes de Servicio y los manifiestos no cambian (FR-017 por construcción).
  - La declinación y el reenvío en cadena tienen estado y motivo propios.
  - FR-004 se garantiza con un UNIQUE parcial.
- **Alternatives considered**: (A) `branch_treatment_id` anulable con un estado "sin asignar" en `respel_statuses`. Descartada por riesgo:
  - rompe las dos invariantes;
  - obliga a proteger todos los accesos;
  - mezcla "declinar" con el rechazo técnico;
  - deja la cadena S→G torpe: mutar la fila pierde el historial, y una fila hija de S quedaría sin tratamiento para siempre.

## R2. Creación de la evaluación al asignar tratamiento

- **Decision**: se extrae de `WasteTreatmentApprovalController::storeForWaste()` (l.648-704) un servicio `TreatmentApprovalCreator`. Lo reutilizan "asignar tratamiento" (nuevo), "Ofrecer mi tratamiento" (existente) y la asignación delegada (`storeDelegatedForWaste`, l.1064-1130). Si la solicitud raíz fue a un Subgestor, la evaluación nace con `forwarded_by_organization_id` = ese Subgestor.
- **Rationale**: un solo lugar para las validaciones de capacidad de tratar, Gestor operativo y duplicado, la auditoría y la sincronización del estado del residuo. Con `forwarded_by` = S, la regla de contraparte existente (`CommercialCounterpartyService::resolveForApproval`, l.86-93, "gana el intermediario") ya atribuye la evaluación al Subgestor en las Solicitudes de Servicio.

## R3. Modo "dueño" y modo "Subgestor reenvía" de `storeForWaste`

- **Decision**:
  - El modo dueño (el Generador escoge tratamiento) se **retira**: el Generador usa el endpoint de solicitudes.
  - El modo `forward` (el Subgestor escoge tratamiento) se **retira**: el Subgestor reenvía la solicitud (FR-010).
  - Queda solo el modo `offer` del Gestor.
  - `treatment_approval_mode` en `WasteController::show` (l.177-195) cambia de forma: `request` para el dueño (abrir el modal de contrapartes), `offer` para el Gestor vinculado y `null` para los demás. El reenvío del Subgestor ocurre sobre su solicitud, no desde el residuo.
- **Hallazgo**: hoy el reenvío del Subgestor no valida su vínculo `subgestor_gestor_relationships` con el Gestor (solo la vía delegada lo exige, l.1143-1149). El reenvío nuevo lo exige.
- **Hallazgo**: [H] el dueño podría hoy solicitar sobre un residuo en Borrador y saltar a En Revisión. El endpoint nuevo exige estado Declarado o En Revisión.

## R4. Estado del residuo con dos tablas

- **Decision**: `WasteEvaluationStatusService` gana un cálculo de "trabajo de evaluación activo" = solicitudes PENDING o FORWARDED + evaluaciones activas no rechazadas técnicamente. Las reglas son:
  - crear una solicitud → REV (si el residuo está en DEC);
  - declinar o rechazar técnicamente → DEC **solo si** no queda trabajo activo ni tratamiento viable.
- **Hallazgo (corrige un defecto existente)**: `rejectTechnical` (l.339-386) devuelve el residuo a DEC si no hay tratamiento viable, aunque otra evaluación siga pendiente. Con la regla nueva, el residuo se queda en REV. **Confirmado por el usuario (2026-11-05)**: aplica al rechazo técnico y a la declinación.
- **Hallazgo**: una evaluación con rechazo técnico conserva `is_active=true` y bloquea volver a pedir el mismo par (residuo, sede de tratamiento). El duplicado de solicitudes se controla por destinatario y excluye las declinadas; el de evaluaciones no se toca en esta spec.

## R5. Quién atiende y quién recibe avisos

- **Hallazgo**: `treatment_approvals.evaluate` está en `Permission::GESTOR_ONLY_CODES` (`Permission.php:95-101`). En un Subgestor no lo tiene ningún rol salvo su ADMINISTRADOR.
- **Decision**:
  - **Gestor destinatario**: atiende (asignar o declinar) con `treatment_approvals.evaluate` (ADMINISTRADOR y TÉCNICO AMBIENTAL), y recibe avisos con ese mismo permiso.
  - **Subgestor destinatario**: atiende (reenviar, asignación delegada o declinar) con `treatment_approvals.create`, el permiso que hoy usa para reenviar (ADMINISTRADOR y OPERACIONES, `RolePermissionSeeder`), y recibe avisos con ese mismo permiso.
  - **Generador**: los avisos de declinación se envían con `wastes.update`, igual que `WasteRejectedNotification`.
- **Confirmado por el usuario (2026-11-05)**: en el Subgestor atienden y reciben avisos ADMINISTRADOR y OPERACIONES (`treatment_approvals.create`).

## R6. Ocultar el Gestor al Generador

- **Decision**: se hace en el servidor, con una sola regla basada en `CommercialCounterpartyService` (gana el intermediario). Se aplica en:
  - `indexForWaste` (l.573-616) y `show` (l.136-169), cuando el actor está del lado del dueño: `organization` se reemplaza por la contraparte y no se envían `branchTreatment.branch` ni datos que identifiquen al Gestor;
  - la lista de solicitudes del Generador;
  - los correos al Generador (`WasteRejectedNotification` hoy nombra la organización del actor, `WasteController.php:550-558`: en una cadena S→G nombraría a G).
- **Hallazgo**: el Gestor real también se ve en otros dos lugares:
  - Solicitudes de Servicio: `eligibleWastes` devuelve `gestor_name` (l.318-320) y el detalle carga `wasteTreatmentApproval.organization` (l.137);
  - la pestaña Actividad: `actor.username` de usuarios del Gestor.
  **Decisión del usuario (2026-11-05)**: entran en el alcance. En Solicitudes de Servicio, el Generador ve al Subgestor en vez del Gestor (`gestor_name` y el detalle). En la pestaña Actividad, los eventos de una evaluación con intermediario muestran la organización del Subgestor, sin el usuario del Gestor.
- Ya existe el enmascaramiento inverso (`maskForwardedWasteOrganization`, l.180-185, que oculta el Generador al Gestor) y se conserva.

## R7. Listados

- **Hallazgo**: `GET /admin/treatment-approvals` (`index`, l.92-127) filtra `organization_id = actor`, así que el Subgestor y el Generador no ven allí sus solicitudes.
- **Decision**: endpoint nuevo `GET /admin/evaluation-requests` con dos alcances:
  - recibidas: soy destinatario;
  - enviadas: las pedí yo; para el Generador va enmascarado.
  El frontend agrega una sección "Solicitudes de evaluación" a la pantalla de evaluaciones. La pestaña Tratamientos del residuo muestra solicitudes pendientes junto a las evaluaciones.

## R8. Visibilidad del residuo para el Gestor destinatario de un reenvío

- **Hallazgo**: un Gestor G que recibe un reenvío de S puede no tener relación con el Generador, y entonces `WastePolicy::view` no le deja ver el residuo.
- **Decision**: el detalle de la solicitud (`GET /admin/evaluation-requests/{id}`) expone los datos técnicos del residuo, igual que hoy `show` de evaluación (l.145-153), ocultando al Generador cuando hay intermediario (mismo criterio que `maskForwardedWasteOrganization`).

## R9. Esquema canónico

- **Hallazgo**: `esquema-bd` (l.1853-1891) está desactualizado para `waste_treatment_approvals`: no tiene `*_status_id`, `forwarded_by`, `delegated_by` ni `detailed_notes`.
- **Decision**: se agrega `waste_evaluation_requests` y se actualiza la definición de `waste_treatment_approvals` en el mismo cambio.
