# Research: Spec 011 — Condiciones y aprobación de la Solicitud de Cargue

Verificado sobre el código el 2026-11-08. Referencias `archivo:línea` aproximadas.

## R1. Cómo se decide hoy y qué se reemplaza

- **Hoy**: `POST service-requests/items/{item}/approve|reject` → `ServiceRequestApprovalService::approveItem/rejectItem` → `recalculateHeaderStatus()` (un ítem rechazado = cabecera REJECTED; todos aceptados = APPROVED). Autoriza `WasteServiceRequestItem::isEvaluableBy()` (staff, contraparte, Gestor detrás o dueño de la evaluación). No revisa el estado de la cabecera.
- **Decisión**: se reemplaza por `POST service-requests/{id}/approve` y `POST service-requests/{id}/reject` (motivo obligatorio), en un servicio nuevo `ServiceRequestDecisionService`. Las rutas por ítem **se eliminan** (no quedan como alias): dejarlas abiertas permitiría saltarse el paso del Subgestor.
- **Al aprobar en el último paso**: todos los ítems pasan a `ACCEPTED` en la misma transacción, porque Programación de Recolección exige ítems aceptados (`TransportScheduleController::resolveAndValidateItems`).
- **Al rechazar**: los ítems quedan en `PENDING`; el motivo va en la cabecera (`rejection_reason`). `item_status = REJECTED` deja de usarse para solicitudes nuevas (el catálogo no se toca).
- **Alternativa rechazada**: mantener los endpoints por ítem y "aprobar todo" iterando — conserva la ambigüedad del paso y el bug de decidir en Borrador.

## R2. Dos pasos: cómo saber si hay cadena y quién decide

- **Cadena** = `counterparty_organization_id` ≠ `gestor_organization_id` (el destinatario es un Subgestor y el Gestor que trata es otro). Mismo criterio que `UnloadRequest::requiresIntermediaryApproval()` (spec 009), sin bandera guardada para que no se desincronice.
- **Excepción, evaluación delegada (decisión del usuario 2026-11-09)**: si TODOS los ítems tienen una evaluación con `delegated_by_organization_id` = el Subgestor destinatario (`WasteServiceRequest::isFullyDelegatedToCounterparty()`), no hay cadena: un solo paso que decide el Subgestor y deja `APPROVED`. Motivo: el Gestor de referencia ya resolvió la evaluación fuera de EcoLink y puede no tener usuarios aquí, así que el segundo paso quedaría bloqueado. En ese caso no se avisa al Gestor, el Gestor no ve la solicitud y no se exige el vínculo Subgestor↔Gestor al enviar ni al aprobar. Con al menos un ítem no delegado (reenviado), dos pasos. Se calcula sobre los ítems (sin bandera guardada); los ítems no cambian después del Borrador.
- **Quién decide el paso actual** (`pendingDeciderOrganizationId()`):
  - `SUBMITTED`/`UNDER_REVIEW` con cadena → el Subgestor (`counterparty_organization_id`);
  - `SUBMITTED`/`UNDER_REVIEW` sin cadena (directo o delegada) → el destinatario (`counterparty_organization_id`; en directo coincide con el Gestor);
  - `INTERMEDIARY_APPROVED` → el Gestor;
  - cualquier otro estado → nadie.
- **Filas viejas sin destinatario** (`counterparty_organization_id` NULL, anteriores al 2026-08-18): decide la organización de la evaluación de sus ítems si es una sola; si no, nadie (se cancelan o se recrean). En la base local no hay ninguna pendiente.
- **Estado nuevo**: `INTERMEDIARY_APPROVED` ("Aprobada por el Subgestor") en `ServiceStatusSeeder` (catálogo global, `organization_id` NULL). Se mantiene `UNDER_REVIEW` como "pendiente del primer paso" (el envío ya hace `SUBMITTED → UNDER_REVIEW` automático).
- **Transiciones** (`ServiceRequestWorkflowSeeder`, idempotente):
  - `UNDER_REVIEW → INTERMEDIARY_APPROVED`: SUBGESTOR;
  - `UNDER_REVIEW → APPROVED|REJECTED`: se mantienen GESTOR y SUBGESTOR (el Subgestor rechaza en su paso; que no pueda saltar a APPROVED lo impide el servicio, no el workflow);
  - `INTERMEDIARY_APPROVED → APPROVED|REJECTED`: GESTOR;
  - `INTERMEDIARY_APPROVED → CANCELLED`: GENERATOR (se suma a `NON_FINAL_STATUSES`).
- **Quién de cada organización**: el permiso `service_requests.evaluate`, que ya tienen ADMINISTRADOR, OPERACIONES y TÉCNICO AMBIENTAL (`RolePermissionSeeder`). Decisión 6 del usuario: se mantienen los tres. No hay cambios de permisos.
- **Personal de EcoLink**: hoy puede decidir (`isEvaluableBy` devuelve `true`). Se conserva; la spec se corrigió (señalado al usuario).

## R3. Visibilidad del Gestor en la cadena (FR-011/FR-012)

- **Hoy** `index()` incluye `gestor_organization_id = actor` y, para filas viejas, `items.wasteTreatmentApproval.organization_id = actor`. En la cadena **la evaluación es del Gestor**, así que esa segunda condición también filtraría la solicitud: hay que acotarla a `counterparty_organization_id IS NULL`.
- **Regla nueva** (scope `visibleTo(User)` en el modelo, usado por `index`, `show` y la policy):
  - el Generador dueño ve todo lo suyo;
  - el destinatario ve la solicitud desde que se envía (no ve Borradores);
  - el Gestor, si no hay cadena, igual que el destinatario; si hay cadena, solo cuando `intermediary_decided_at` no es NULL (la aprobó el Subgestor). Lo conserva después (rechazo o cancelación posteriores);
  - filas viejas: el criterio actual por evaluación, sin Borradores.
- **Borradores**: hoy el destinatario ve los Borradores (`counterparty = actor` sin filtro de estado). Se oculta, como en descargue (`UnloadRequest.php:220`). Cubre US1 escenario 6.
- La máscara de la spec 006 (`maskEvaluatorsForGenerator`, `maskGestorIdForGenerator`) no cambia.

## R4. Cartera contra el destinatario (FR-014/FR-015)

- **Hoy** `assertCarteraNotBlocked($generador, $approval->organization_id)` por ítem (el Gestor que evaluó).
- **Cambio**: una sola comprobación contra `counterparty_organization_id` con `WasteEligibilityService::carteraBlocks()`, en `store` y en `submit`. Mensaje en `counterparty_organization_id`.
- **Lista de destinatarios** (`counterparties()`): cada fila suma `cartera_blocked: bool`, igual que `UnloadRequestController::counterparties()` (spec 009 FR-016a). El asistente la muestra marcada y deshabilitada.

## R5. Revalidación al enviar y al decidir (FR-016, FR-017, FR-019)

- **Al enviar** (`submit`) se reúnen todos los errores en un solo 422, por ítem:
  - vínculo Generador↔destinatario activo (`CommercialCounterpartyService::counterpartiesFor`), y en la cadena Subgestor↔Gestor activo (`SubgestorGestorRelationship`, mismo criterio que `UnloadRequestController:1010`);
  - cartera con el destinatario;
  - sede de origen del Generador;
  - por ítem: residuo no borrado, `APR`, no excluido de la sede (ya existe), evaluación activa, `technical_status = APPROVED`, `isTechnicallyComplete()`, atribuible al mismo destinatario y Gestor (`resolveSingleDestination`);
  - cantidad > 0, unidad activa;
  - fecha deseada ≥ hoy (en la zona de la organización del Generador).
- **Se extrae** la validación por ítem de `resolveAndValidateItems()` a métodos reutilizables para que `store`, `update` y `submit` usen la misma regla (hoy solo `store` la aplica completa).
- **Al aprobar** (cualquier paso): vínculos activos; si no, 422 con mensaje. Rechazar no se bloquea.
- **Cantidad > 0** también en `store`/`update` (`gt:0` en lugar de `min:0`).

## R6. Concurrencia (FR-010)

- `ServiceRequestDecisionService` abre transacción, `lockForUpdate()` sobre la solicitud y vuelve a calcular el paso. El cliente envía `expected_status` (código del estado que estaba viendo); si no coincide con el actual, **409** con la versión vigente. Mismo patrón que `UnloadRequestController` (spec 009 `:599-608`) y el 409 de la spec 010.
- El frontend reutiliza `ConflictError` de `api-client.ts` (spec 010).

## R7. Correos (FR-020 a FR-023)

| Momento | Destinatarios | Clase |
|---|---|---|
| Envío | destinatario (`service_requests.evaluate`) | `ServiceRequestSubmittedNotification` (sin cambios de destinatario; suma servicio exclusivo) |
| Aprueba el Subgestor (primer paso de la cadena) | solo el Gestor (`service_requests.evaluate`) | **nueva** `ServiceRequestIntermediaryApprovedNotification` |
| Decisión final o rechazo | Generador, a nombre de su contraparte; en la cadena también el Subgestor si decidió el Gestor | `ServiceRequestDecidedNotification` (suma motivo y servicio exclusivo) |

- Si el Subgestor rechaza, el Gestor no recibe nada (confirmado).
- Decisión del usuario 2026-11-09: el Generador NO recibe correo en el primer paso; recibe un único correo, el de la decisión final, a nombre del Subgestor, para no percibir dos aprobaciones de la misma organización. En la delegada de un paso, el Gestor no recibe ningún correo.

## R7b. Vista del Generador en la cadena (decisión del usuario 2026-11-09)

Solo cambia la respuesta (`ServiceRequestController::generatorChainView()`), y solo para el Generador dueño de una solicitud con dos pasos:
- `INTERMEDIARY_APPROVED` → `service_status`/`service_status_id` de `UNDER_REVIEW`;
- se quitan `intermediary_decided_at`, `intermediary_decided_by` e `intermediary_decided_by_user`;
- `requires_intermediary_approval: false`; `rejected_step: FINAL` si está Rechazada; `pending_decider_organization_id` = la contraparte;
- `decided_by`/`decided_by_user` en NULL si decidió el Gestor (máscara de la spec 006);
- filtro: `status=UNDER_REVIEW` incluye sus solicitudes en `INTERMEDIARY_APPROVED`; `status=INTERMEDIARY_APPROVED` no devuelve las suyas.
El Subgestor, el Gestor y EcoLink ven el estado real. Cancelar no cambia.
- Plantilla EcoLink 360 y `MailBlock` (commit 4af7c20). Sin detalle de residuos (criterio actual).
- Se dispara después del commit (`DB::afterCommit` o al final del servicio), para no avisar de algo que se revirtió.

## R8. Servicio exclusivo (FR-029/FR-030)

- `esquema-bd` no tiene columna para esto (gap declarado). Columna nueva `is_exclusive_service boolean not null default false` en `waste_service_requests`. Editable solo en Borrador (`store`/`update`); `submit` la deja fija por el estado.
- Va en el paso 1 del asistente ("Datos de la solicitud"), en la lista, el detalle y los correos.

## R9. Programación de Recolección (FR-027)

- Con R1, un ítem solo queda `ACCEPTED` con la aprobación final, así que la regla actual ya basta. Se suma una defensa explícita: la cabecera debe estar `APPROVED` en `TransportScheduleController::resolveAndValidateItems`.
- Quién programa (Subgestor en la cadena) es de la spec 012; aquí no cambia.

## R10. Transición de datos (FR-028)

- Migración de datos: solicitudes `SUBMITTED`/`UNDER_REVIEW` → `UNDER_REVIEW` con todos sus ítems en `PENDING`. Las demás no cambian.
- Base local verificada el 2026-11-08: 1 en `UNDER_REVIEW` sin ítems decididos; 3 `APPROVED`, 1 `DRAFT`; 12 con estados basura de factories (memoria `project_local_db_test_data`), que no se tocan.

## R11. Fuera de alcance confirmado

- Quién programa y las reglas del servicio exclusivo en la programación (spec 012), manifiesto de cargue en PDF (spec 013), estados `SCHEDULED`/`IN_EXECUTION`/`COMPLETED`, renombre global.
