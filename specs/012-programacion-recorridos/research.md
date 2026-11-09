# Research: Spec 012 — Programación de recorridos de recolección (primera entrega)

Verificado sobre el código y la base local el 2026-11-09. Referencias `archivo:línea` aproximadas. Las decisiones del usuario de `spec.md` no se reabren. Las respuestas del usuario del 2026-11-09 y los supuestos corregibles están al final, en "Decisiones del usuario (2026-11-09)".

## Línea base verificada

- `transport_schedules` (`2026_07_20_000014`): una solicitud (`waste_service_request_id` NOT NULL), `source_branch_id`/`destination_branch_id` NOT NULL, `vehicle_id`/`transport_personnel_id` NOT NULL (D-PRG-03), `assistant_personnel_id` (2026_09_30), franja `pickup_window_start/end`, `estimated_weight_kg`/`estimated_volume_m3`, `version_number`/`parent_schedule_id`. Estados `BOR, PEND, PROG, CONF, EJEC, FIN, CANC` (`TransportStatusSeeder`); `CONF→EJEC→FIN` sembradas solo con rol ADMINISTRADOR y sin endpoint.
- `transport_schedule_items`: ya trae `estimated_weight_kg`, `estimated_volume_m3`, `container_quantity`, `length_cm/width_cm/height_cm`. Índice parcial `transport_schedule_items_active_unique (waste_service_request_item_id) WHERE is_active AND deleted_at IS NULL` (`2026_07_20_000018`). `TransportScheduleWorkflowService:74-82` apaga `items.is_active` al llegar a **cualquier** estado final (CANC **y** FIN).
- `transport_routes`: solo `organization_id, route_code, name, route_date, observations, is_active`. `transport_route_stops`: `transport_schedule_id` NOT NULL **UNIQUE**, `stop_sequence`, `UNIQUE(transport_route_id, stop_sequence)`. Sin estado, vehículo ni tipo de parada. En la base local: 0 rutas, 0 paradas; 12 programaciones (2 por estado, del seeder demo).
- `vehicles`: `max_load_capacity decimal(12,2)` + `capacity_unit varchar(20)` libre (default `KG`; 16/16 filas en `KG`), `operational_status` (`ACTIVE`/`OUT_OF_SERVICE`), `is_active`, `branch_id` opcional. Sin m³.
- `manifest_loads`: uno activo por `transport_schedule_id` (`manifest_loads_active_unique`), con `generator_branch_id` = `source_branch_id` de la programación.
- `unload_requests`: `unload_requests_active_unique (transport_schedule_id) WHERE deleted_at IS NULL` → hoy una por programación. Estados `DRAFT, SUBMITTED, INTERMEDIARY_APPROVED, APPROVED (final), REJECTED (final)`: **no hay CANCELLED**. `manifest_unloads_active_unique (unload_request_id)` → un manifiesto de descargue por solicitud.
- `UnloadRequestAutomationService::createFromConfirmedSchedule()` (llamado desde `TransportScheduleController::confirm():532`) crea la UR en `SUBMITTED` con `origin_branch_id`, `vehicle_id`, `transport_personnel_id` y un `unload_request_item` por ítem. **Hallazgo**: lee `$transportSchedule->planned_arrival_at` (`:115`), columna que no existe → `estimated_arrival_at` queda siempre NULL.
- Titularidad hoy: `canScheduleFor()` (`:674`) por visibilidad de la solicitud y `resolveAndValidateItems()` (`:615`) por `wasteTreatmentApproval.organization_id` (el Gestor que evaluó) **o** `GestorCarrierAuthorization` vigente de ese Gestor ("Modalidad 3"). En la cadena la evaluación es del Gestor → el Subgestor no pasa; en la delegada el Gestor de referencia no ve la solicitud → nadie programa (deuda de la spec 011).
- Tipo de flujo hoy **calculado**: cadena = `counterparty ≠ gestor` y no `isFullyDelegatedToCounterparty()` (depende de `waste_treatment_approvals.delegated_by_organization_id`, que puede cambiar después del envío). Base local: 4 `APPROVED` directas (1 exclusiva), 2 `APPROVED` de cadena.
- Medidas: `waste_service_request_items` tiene `estimated_weight`, `height/width/length`, `calculated_volume` **sin unidad declarada** y el asistente **no los captura** (solo envía `estimated_quantity` + `measurement_unit_id`, `ServiceRequestWizard.tsx:607`). Las medidas en **cm** están en la **cabecera** (`waste_service_requests.estimated_height/width/length`, "Alto (cm)") y `estimated_total_volume` en m³ (alto×ancho×largo/1.000.000). Base local: 0 ítems con peso o medidas, 1 cabecera con medidas. `estimated_total_weight` de la cabecera suma cantidades sin importar la unidad (no se usa aquí).
- Unidades sembradas (`MeasurementUnitSeeder`): `KG, TON, LT, M3, LB`.
- Frontend: `@fullcalendar/react` (calendario actual). **`@dnd-kit/core` NO está en ningún `package.json` ni en `node_modules`** (contradecía la premisa del encargo; ver D7 y R10). El calendario arrastra con `Draggable` de FullCalendar; el Tablero de Despacho asigna con selector + botón.
- Permisos (`RolePermissionSeeder:60-62, 167-169`): ADMINISTRADOR y LOGÍSTICA tienen `transport_schedules.read/create/update/cancel` y `transport_routes.read/create`.

## R1. Modelo del recorrido: ampliar `transport_routes`/`transport_route_stops`; cada recolección sigue siendo una `transport_schedule`

- **Decisión**:
  - **Recorrido = fila de `transport_routes` con `route_kind = 'TRIP'`**. Las filas actuales y las que crea el Tablero de Despacho quedan `route_kind = 'GROUP'` (default) y no cambian. Se agregan vehículo, conductor, auxiliar, base (`start_branch_id`), `departure_at`, estado (`transport_status_id`), `version`, km y totales precalculados (ver data-model).
  - **Parada = fila de `transport_route_stops`** con `stop_type` `PICKUP` | `UNLOAD`. `transport_schedule_id` pasa a NULL-able (los descargues no tienen programación) y conserva su UNIQUE (una programación está en una sola parada). El descargue lleva `unload_branch_id`; la recolección lleva `unload_stop_id` (el descargue asignado, FR-004).
  - **Recolección = una `transport_schedule` por solicitud y recorrido**, con sus `transport_schedule_items` (los residuos incluidos). Vehículo, conductor, auxiliar y fecha se copian del recorrido; `destination_branch_id` = planta del descargue asignado; la franja de la recolección vive en `pickup_window_start/end` (FR de franja por parada). Una solicitud aparece como máximo en una recolección por recorrido; repartir (FR-007) = recolecciones en recorridos distintos.
- **Razón**:
  - Reutiliza tal cual el índice `transport_schedule_items_active_unique` (FR-006, "no programado dos veces" entre recorridos **y** entre recorridos y pantallas viejas, FR-033) y la red `UniqueConstraintViolationException` de `store()`.
  - `manifest_loads` (spec 013) sigue siendo uno por `transport_schedule_id` = uno por Generador/sede de recolección, que es exactamente lo que se firma en cada parada.
  - El Calendario, el mapa por localidad y el listado siguen viendo las recolecciones como programaciones (con su estado y sede de origen) sin cambios de consulta.
  - Una tabla `transport_route_stops` ya existe con orden y FK a programación; ampliarla evita un tercer concepto de "parada".
- **Encaje de estados** (catálogo `transport_statuses` compartido; workflow nuevo `TRANSPORT_ROUTE` ligado a `transport_routes.transport_status_id`):

  | Recorrido | Código | Recolecciones (`transport_schedules`) |
  |---|---|---|
  | Borrador | `BOR` | `BOR` |
  | Confirmado | `CONF` | `CONF` (transición nueva directa `BOR→CONF` del workflow `TRANSPORT_SCHEDULE`, solo la usa el servicio del recorrido) |
  | En ruta | `EJEC` | `EJEC` |
  | Finalizado | `FIN` | `FIN` (Recogido) o `CANC` (No recogido / cancelada) |
  | Cancelado | `CANC` | `CANC` |

  `PEND`/`PROG` no se usan en recorridos. Estado de ejecución por parada en `transport_route_stops.execution_status` (R6).
- **Guardas en pantallas viejas**: `update/submit/confirm/cancel/assignToRoute` de `TransportScheduleController` responden 422 (`transport_schedule`: "Esta recolección pertenece a un recorrido; gestiónela desde el planificador") si la programación está en una parada de un `TRIP`. `assignToRoute` rechaza rutas `TRIP`; `GET /transport-routes` filtra `route_kind = GROUP` por defecto (el Tablero de Despacho no ve recorridos). Así el `confirm()` viejo nunca crea una UR por programación para una recolección de recorrido.
- **Alternativas**:
  - Tablas nuevas `collection_routes`/`collection_route_stops`/`collection_route_items`: duplica la regla de unicidad (habría que sincronizar dos índices o una vista) y deja a `manifest_loads` sin FK natural. Rechazada.
  - Una `transport_schedule` por recorrido con ítems de varias solicitudes: rompe `waste_service_request_id`/`source_branch_id` NOT NULL, `manifest_loads` por sede y todas las pantallas viejas. Rechazada.

## R2. Quién programa: `flow_type` fijado al enviar

- **Decisión**:
  - Columna `waste_service_requests.flow_type` (`DIRECT` | `CHAIN` | `DELEGATED`, NULL en Borrador). La fija `ServiceRequestController::submit()` con la regla actual (`counterparty = gestor` → `DIRECT`; `isFullyDelegatedToCounterparty()` → `DELEGATED`; si no, `CHAIN`). `reopen()` la limpia y el siguiente `submit()` la recalcula. `requiresIntermediaryApproval()` de la spec 011 se mantiene calculado (no se toca su comportamiento).
  - Método nuevo `WasteServiceRequest::schedulingOrganizationId()`: `DIRECT` → `gestor_organization_id`; `CHAIN`/`DELEGATED` → `counterparty_organization_id`; fila vieja sin destinatario → `legacyEvaluatorOrganizationId()`. Scope `schedulableBy(int $orgId)` equivalente en SQL (CASE sobre columnas indexadas) para el listado de pendientes.
  - Servicio nuevo `SchedulingAuthorization` que reemplaza `canScheduleFor()` + el chequeo de titularidad de `resolveAndValidateItems()` **en ambos flujos** (planificador y `store()` viejo): la organización actora puede programar la solicitud si (a) es `schedulingOrganizationId()`, o (b) **Modalidad 3, conservada**: tiene un `GestorCarrierAuthorization` vigente cuyo `gestor_organization_id` es `schedulingOrganizationId()` (el que autoriza es quien le toca programar, también si es un Subgestor; **decisión del usuario D3**: uno autorizado solo por el Gestor deja de poder programar solicitudes de cadena). Se mantienen los demás chequeos por ítem (`ACCEPTED`, cabecera `APPROVED`, no programado, mismo `service_request_id`) y el 422 genérico `UNAVAILABLE_SERVICE_REQUEST_MESSAGE` (T033).
  - **Backfill** (migración de datos): toda solicitud no Borrador recibe `flow_type` con la regla actual; las filas sin destinatario (basura de factories) → `DIRECT`. Base local: 4 `DIRECT`, 2 `CHAIN` aprobadas.
- **Razón**: FR-014 exige que el flujo no cambie a mitad de camino (hoy `isFullyDelegatedToCounterparty()` depende de evaluaciones editables). Un único servicio evita que la pantalla vieja siga dejando programar al Gestor en la cadena (SC-003).
- **Alternativas**: guardar `scheduling_organization_id` además del flujo (redundante: se deriva de columnas que no cambian tras el Borrador); seguir calculando el flujo (incumple FR-014).

## R3. Gestor de la cadena en solo lectura (FR-016/FR-017) y vista del Generador (FR-018)

- **Gestor de la cadena** (`CollectionRoutePolicy::viewAsChainGestor`): ve un recorrido si tiene al menos una recolección de una solicitud con `flow_type = CHAIN` y `gestor_organization_id` = su organización, o un descargue en una sede suya. La respuesta se arma con un *presenter* propio (`CollectionRouteReadOnlyView`), no filtrando la respuesta completa:
  - cabecera: fecha, salida, estado, vehículo (`id, plate_number, vehicle_type_id`), conductor y auxiliar (`full_name, document_type, document_number`, mismas columnas que `UnloadRequestController::PERSON_COLUMNS`, spec 009);
  - solo sus recolecciones (cadena + su `gestor_organization_id`) y sus descargues; sin `stop_sequence` real (se renumera 1..n), sin carga a bordo, km ni conteos totales (revelarían lo de otros);
  - `DELEGATED` nunca entra al filtro → el Gestor de referencia no ve nada (FR-017). Todas las acciones devuelven 403.
- **Generador** (`GET /service-requests/{id}`, solo dueño): bloque `collections[]` con, por recolección, fecha, franja, estado de la parada y del recorrido, placa y nombre del conductor, y sus residuos con cantidad programada y real. Suma la fecha, el horario y el estado de la recepción (cita vigente de su planta); la planta (nombre y dirección) solo en el flujo directo, **nunca en la cadena** (D9). Sin `route_code`, sin otras paradas y sin `flow_type` (máscara de la spec 011/006 intacta; `generatorChainView()` no cambia). Cubre también programaciones viejas de la solicitud.
- **Alternativa rechazada**: reutilizar `show` completo con `makeHidden`: frágil ante campos nuevos (el riesgo es de aislamiento, SC-004).

## R4. Capacidad en kg y m³

- **Vehículo**: columna nueva `vehicles.max_volume_m3 decimal(12,3) NULL`, en el formulario del vehículo (FR-010). La capacidad en kg se lee de `max_load_capacity` convertida por `capacity_unit` (`KG` ×1, `TON` ×1000); otra unidad, NULL o 0 → "sin capacidad registrada" (el default de la columna es 0) — **supuesto S2**.
- **Conversión: vive una sola vez en el backend** (`LoadMeasurementService`): al agregar un residuo a una recolección se calculan y **guardan** `transport_schedule_items.estimated_weight_kg`/`estimated_volume_m3` (columnas ya existentes); NULL = sin dato en esa dimensión. Reglas (supuesto de la spec): `KG` ×1, `TON` ×1000, `LB` ×0,4536 → kg; `M3` ×1, `LT` ×0,001 → m³; `estimated_weight` del ítem → kg para la dimensión que falte; `height×width×length` del ítem (cm) /1.000.000 → m³ para la que falte, por `container_quantity` si existe; sin densidades. El listado de pendientes devuelve esos dos valores ya calculados por ítem.
- **Frontend**: solo suma (sube en recolección, baja en descargue) sobre valores ya convertidos, así reordenar no requiere ir al servidor; el backend recalcula igual al guardar y persiste los totales del recorrido (R9). En ejecución se usan `actual_weight_kg`/`actual_volume_m3` (misma conversión sobre `actual_quantity`).
- **Exceso**: solo advertencia (`warnings[]` en la respuesta), nunca 422 (decisión 5).
- **Hallazgo**: las medidas reales en cm que captura el asistente están en la **cabecera** de la solicitud, no por ítem, y no hay `container_quantity` por ítem de solicitud. **Supuesto S1**: orden de fuentes para m³ = cantidad en M3/LT → medidas del ítem → volumen de la cabecera (`estimated_total_volume`, o alto×ancho×largo de la cabecera /1.000.000) **solo si la solicitud tiene un único residuo**; si no, "sin dato de volumen". `estimated_weight` del ítem se asume en kg.
- **Alternativa**: conversión duplicada en TS y PHP (riesgo de divergencia), o solo en servidor con ida y vuelta por cada arrastre (lento con decenas de paradas).

## R5. Una Solicitud de Descargue por planta al confirmar

- **Decisión**:
  - `unload_requests.transport_route_id` (FK NULL) + índice único parcial `(transport_route_id, receiving_branch_id) WHERE deleted_at IS NULL AND is_active AND transport_route_id IS NOT NULL` → una UR activa por planta y recorrido, aunque el recorrido pase dos veces por la misma planta (SC-006). `transport_schedule_id` queda NULL en estas UR (el índice viejo no las afecta).
  - `unload_request_items.transport_schedule_item_id` (FK NULL): cada línea apunta al residuo programado (trazabilidad por Generador y actualización de cantidades reales).
  - `UnloadRequestAutomationService::syncForRoute(TransportRoute, User)` (nuevo; `createFromConfirmedSchedule()` queda solo para el flujo viejo, y se corrige la lectura de `planned_arrival_at` → `pickup_window_end ?? scheduled_pickup_at`):
    - al **confirmar**: agrupa los ítems de las recolecciones por planta del descargue asignado y crea una UR `SUBMITTED` por planta, `carrier_organization_id` = organización que programa, `service_modality = COLLECTION`, vehículo/conductor/auxiliar del recorrido, `estimated_arrival_at` = `planned_arrival_at` del primer descargue en esa planta, `origin_branch_id` de cabecera = NULL siempre (corrección de seguridad 2026-11-09: el acceso del Generador va solo por sus líneas activas, nunca por la sede de origen). Cada línea guarda `transport_schedule_item_id`, `origin_branch_id` y `generator_organization_id` (R16). Cada UR queda ligada al descargue (`transport_route_stops.unload_request_id`);
    - al **reprogramar** un recorrido Confirmado: misma agrupación; planta nueva → crea; planta que sale → cancela la UR (estado nuevo `CANCELLED`, `is_active = false`) y anula su cita (R17); planta que sigue → actualiza ítems, vehículo, personal y ETA en sitio y, si la UR ya estaba `INTERMEDIARY_APPROVED` o `APPROVED` y el cambio la afecta, **vuelve a `SUBMITTED`** (decisión del usuario D5, R17). Si sigue `SUBMITTED`, solo se actualiza. Una UR `REJECTED` no se toca (fuera de la decisión: Logística quita o cambia esa planta);
    - al **cancelar** el recorrido: cancela todas sus UR activas;
    - al marcar **Descargado**: copia `actual_quantity` a `requested_quantity` de las líneas de esa planta (FR-029); líneas de recolecciones No recogidas se desactivan.
  - Estado nuevo `CANCELLED` ("Cancelada", final) en `UnloadRequestStatusSeeder`, con transiciones automáticas `SUBMITTED|INTERMEDIARY_APPROVED|APPROVED → CANCELLED`. Verificado: `UnloadRequestWorkflowService::transition()` (`:45-75`) solo exige una `workflow_transition` sembrada `from→to` y el rol del actor; **no** mira `is_final`, así que salir de `APPROVED` es posible sembrando la arista (ningún código de UR consulta `unload_request_statuses.is_final`). Roles: ADMINISTRADOR y LOGÍSTICA (lado transportador, quien reprograma o cancela).
- **Manifiesto de descargue**: sin cambios de esquema. `manifest_unloads_active_unique (unload_request_id)` ya da "un manifiesto por planta". `manifest_load_id` queda NULL (varias cargas por planta; la constraint `load_or_request_check` lo permite) y la trazabilidad va por `unload_request_items.transport_schedule_item_id → manifest_load_items`.
- **Alternativa**: una UR por recolección (incumple decisión 8) o por descargue (dos URs si se visita dos veces la misma planta, incumple SC-006).

## R6. Ejecución web

- `transport_route_stops.execution_status` (texto, lista cerrada): `PENDING`, `COLLECTED`, `NOT_COLLECTED`, `CANCELLED` (recolección quitada estando En ruta: solicitud cancelada por el Generador) para recolecciones; `PENDING`, `UNLOADED`, `SKIPPED` (todas sus recolecciones quedaron no recogidas: no hay nada que bajar y su UR se cancela) para descargues. `executed_at`, `executed_by`, `not_collected_reason`.
- **En ruta** (`CONF → EJEC`): revalida recursos (R7 de FR-020) y pasa las recolecciones a `EJEC`.
- **Recogido**: payload con `actual_quantity` por residuo (el frontend propone la estimada); guarda `transport_schedule_items.actual_quantity` (columna nueva) y los kg/m³ reales convertidos; programación `EJEC → FIN`.
- **No recogido**: motivo obligatorio; programación `EJEC → CANC` (transición nueva) → `TransportScheduleWorkflowService` apaga `items.is_active` → **libera el índice parcial** y los residuos vuelven a pendientes; aviso al Generador.
- **Cambio en el servicio de workflow**: en `FIN` los ítems **ya no** se apagan (solo en `CANC`). Hoy liberar en `FIN` haría que un residuo ya recogido volviera a "pendiente". Ninguna pantalla vieja llega a `FIN` (no hay acción), así que no cambia comportamiento observable. `itemAlreadyScheduled()` pasa a mirar solo el índice (activo y no borrado).
- **Descargado**: solo si todas las recolecciones asignadas a ese descargue están resueltas; actualiza la UR (R5).
- **Finalizar** (`EJEC → FIN`): exige todas las paradas resueltas (422 con la lista); después nada es editable.
- Workflow: `CONF→EJEC`, `EJEC→FIN` de `TRANSPORT_SCHEDULE` suman LOGÍSTICA (hoy solo ADMINISTRADOR); `EJEC→CANC` nueva. Workflow `TRANSPORT_ROUTE` con ADMINISTRADOR y LOGÍSTICA en todas sus aristas (FR-013).

## R7. Validaciones al guardar, confirmar y poner En ruta

- **Guardar** (Borrador o Confirmado): recursos de la organización (vehículo con `is_active` y `operational_status = ACTIVE` para recorridos nuevos o al cambiarlo; personal con `AssertsTransportPersonnelIsAssignable`; auxiliar ≠ conductor); base = sede de la organización (default `vehicles.branch_id`); solicitudes programables (R2); planta compatible (sede propia o, si `flow_type = CHAIN`, del `gestor_organization_id` de esa solicitud; si no es la sede del tratamiento aprobado del residuo, `waste_treatment_approvals.branch_treatment_id → branch_treatments.branch_id`, solo **advertencia** `PLANT_NOT_TREATMENT_BRANCH`, supuesto S6); servicio exclusivo (R11); máx. 150 paradas.
- **Confirmar** (FR-020): además, al menos una recolección, todas con descargue, y revalidación de vigencia: solicitud `APPROVED`, vínculo Generador↔organización que programa activo (`CommercialCounterpartyService`), en la cadena Subgestor↔Gestor activo, cartera no bloqueada (`WasteEligibilityService::carteraBlocks()`), recursos activos. Todo en un 422 por parada (`stops.N.*`), para que Logística quite lo inválido (edge case de vínculo/cartera).
- **Cruces** (FR-005): advertencia (no bloqueo) si otro recorrido no cancelado del mismo día comparte vehículo, conductor o auxiliar y sus intervalos `[departure_at, planned_end_at]` se solapan; sin `planned_end_at` se compara solo la hora de salida.
- **Recurso inválido en Confirmado** (FR-025): el mismo `PUT` permite reasignar vehículo y personal sin cancelar; confirmar ya no aplica (ya está Confirmado), pero `start` bloquea hasta reemplazarlo.

## R8. Concurrencia

- `transport_routes.version integer default 1`; toda escritura (`PUT`, `confirm`, `cancel`, `start`, paradas, `finish`) recibe `expected_version`, abre transacción con `lockForUpdate()` sobre el recorrido, compara y responde **409** `{ message, collection_route }` con la versión vigente si no coincide; si coincide, incrementa. Mismo patrón que spec 009/010/011; el frontend reutiliza `ConflictError` de `packages/app/lib/api-client.ts`.
- La carrera entre recorridos distintos por el mismo residuo la sigue cubriendo el índice parcial → 422 en `stops.N.items`.

## R9. Escala

- **Totales precalculados en `transport_routes`** al guardar/ejecutar: `pickup_count`, `unload_count`, `planned_max_load_kg/m3`, `has_missing_weight/volume`, `total_km`, `km_is_partial`. El tablero del día es **una consulta de vehículos + una de recorridos** (índice `(organization_id, route_kind, route_date)`), sin cargar paradas (SC-002: 10 vehículos, 200 recolecciones).
- **Pendientes**: consulta paginada (25 por página) sobre `waste_service_requests` `APPROVED` + `schedulableBy(org)` + `EXISTS` de ítems `ACCEPTED` sin fila activa en `transport_schedule_items` (usa el índice parcial), con filtros por `branches.municipality_id`/`locality_id` y búsqueda por código; ítems pendientes en la misma respuesta (eager load acotado).
- **Editor**: `show` carga paradas → programaciones → ítems → residuo/unidad con columnas acotadas (sin N+1); `PUT` hace *diff* por `transport_schedule_id` (no borra y recrea lo que no cambió) y renumera en una sola sentencia gracias a la UNIQUE diferible (data-model).

## R10. Frontend: dos niveles sin FullCalendar resource-timeline

- **Tablero** (`/admin/collection-routes?date=`): grilla propia con Tailwind (un carril por vehículo, bloques ordenados por salida, barras kg/m³ en rojo si exceden, "sin capacidad registrada"), navegador de fecha (`ScheduleDateNavigator` existente) y panel de pendientes con filtros de municipio/localidad, selección en lote y "Agregar a recorrido nuevo / existente". FullCalendar resource-timeline es de pago (Premium); no hace falta.
- **Editor** (`/admin/collection-routes/[id]`): cabecera (vehículo, conductor, auxiliar, base, salida, fin estimado), lista de paradas con carga a bordo por parada, km por tramo y acumulado, advertencias, y acciones según estado (Guardar, Confirmar, Cancelar, En ruta, marcar paradas, Finalizar).
- **Reordenar** (decisión del usuario D7): **arrastrar y soltar** en la lista de paradas, **además** de los botones subir/bajar y el campo "posición", que se mantienen como alternativa (teclado y accesibilidad).
  - **Librería** (confirmada por `stack-advisor`, 2026-11-09): `@dnd-kit/core@6.3.1`, `@dnd-kit/sortable@10.0.0` y `@dnd-kit/utilities@3.2.2`, **versión exacta, sin `^`**, en `frontend/apps/next/package.json`. Compatible con React 19 (peer deps `>=16.8`).
  - **Por qué no `@dnd-kit/react`**: sigue en 0.x y tiene issues abiertos con React 19. La 6.x es estable aunque lleva casi 2 años sin releases (riesgo de mantenimiento aceptado).
  - **Riesgo de accesibilidad**: los anuncios para lector de pantalla vienen en inglés; se traducen al español con `accessibility.announcements` y `screenReaderInstructions` del `DndContext`.
  - El estado del editor no depende de la librería (lista ordenada + `moveStop(from, to)`): botones y arrastre usan la misma operación y se prueban igual en Vitest.
- Código en `frontend/apps/next/features/admin/collection-routes/`, cliente en `packages/app/features/admin/api.ts`, menú "Planificador de recorridos" en `config/sidebar-nav.tsx` (FR-034). Las pantallas actuales quedan; el Calendario y el panel de pendientes dejan de ofrecer residuos ya programados usando `is_scheduled` por ítem (FR-033).

## R11. Servicio exclusivo

- Validado en el servidor al guardar: si alguna recolección es de una solicitud `is_exclusive_service`, el recorrido tiene exactamente **[recolección, descargue]** (y ninguna otra parada); agregar otra solicitud o un descargue intermedio → 422 en `stops`. Repartir sus residuos crea otro recorrido igual de exclusivo (FR-031, US7).

## R12. Kilómetros

- `transport_route_stops.leg_km` (tramo desde la parada anterior o la base) y `transport_routes.return_leg_km` (regreso opcional). `total_km` = suma; `km_is_partial = true` si algún tramo está vacío. Acumulado por parada calculado en la respuesta (US8).

## R13. Correos (plantilla EcoLink 360, `MailBlock`, en cola, después del commit)

| Evento | Destinatarios | Contenido |
|---|---|---|
| Confirmar recorrido / agregar recolección a un Confirmado | Generador de cada recolección (`OrganizationNotifier`, `service_requests.read`) | fecha, franja, residuos y cantidades, placa y conductor; remitente = organización que programa (en la cadena, el Subgestor; nunca el Gestor) |
| Reprogramar con cambio de fecha, franja, vehículo, conductor, auxiliar o residuos de esa recolección | solo los Generadores afectados | qué cambió (antes/después) |
| Quitar recolección de un Confirmado / cancelar recorrido | Generadores afectados | aviso + motivo (al cancelar) |
| No recogido | Generador de esa recolección | motivo |
| Solicitud cancelada por el Generador ya programada | Logística/Administrador de la organización que programa (`transport_schedules.update`) | qué recolección se quitó o marcó cancelada |
| Cita de recepción notificada, cambiada o cancelada (spec 010) en una UR de recorrido | **cada Generador incluido** (R16) + conductor, como hoy | correo de la spec 010, personalizado por Generador (R16) |
| UR que vuelve a Enviada por reprogramación, con cita ya Programada | cada Generador incluido | correo de cita **cancelada** de la spec 010 (R17) |

- Reordenar sin cambio de franja, km o capacidad no envía correo. La planta no recibe correo (su aviso es la UR que vuelve a su bandeja de pendientes, supuesto de la spec). El Gestor de la cadena no recibe correos del Generador. Clase única `CollectionScheduleNotification` con un `event` (CONFIRMED, UPDATED, REMOVED, CANCELLED, NOT_COLLECTED) + `CollectionRemovedByGeneratorNotification`.

## R14. Permisos

- Se reutilizan, sin códigos nuevos (supuesto de la spec): `transport_schedules.read` (tablero, editor, vista de solo lectura del Gestor), `.create` (crear recorrido), `.update` (editar, confirmar, ejecutar, finalizar), `.cancel` (cancelar). `transport_routes.*` se queda para el Tablero de Despacho (`GROUP`). La autorización fina es por organización: escribe solo la organización dueña (`transport_routes.organization_id`) y staff; el Gestor de la cadena solo lee por R3. El Generador ve sus recolecciones por `service_requests.read` en su solicitud.

## R15. Migración de datos y compatibilidad

- Migraciones aditivas; las filas actuales de `transport_routes` → `route_kind = GROUP`, paradas → `stop_type = PICKUP`, `execution_status` NULL. Ninguna programación, UR ni manifiesto existente cambia.
- `transport_schedules.destination_branch_id` pasa a NULL-able (una recolección en Borrador aún sin descargue); el `store()`/`update()` viejos lo siguen exigiendo por validación.
- `TransportScheduleController::store()` (pantallas viejas) adopta `SchedulingAuthorization` (R2): el Gestor de una cadena deja de poder programarla desde el Calendario y el Subgestor sí puede (SC-003; supuesto S8, SC-007 ajustado en `spec.md`).
- Backfill de `flow_type` (R2). `vehicles.max_volume_m3` NULL para todos.
- `esquema-bd` se actualiza al cerrar (gaps en data-model).

## R16. UR agrupada: cada Generador ve solo lo suyo (decisión del usuario D4) — **aislamiento entre organizaciones, revisión de seguridad obligatoria**

- **Relación UR ↔ Generadores**: por línea. `unload_request_items.transport_schedule_item_id → transport_schedule_items → transport_schedules.source_branch_id → branches.organization_id`. Para no resolver tres saltos en cada chequeo de visibilidad, el servidor **denormaliza** en cada línea `origin_branch_id` y `generator_organization_id` al crearla (inmutables; índices `(unload_request_id, generator_organization_id)` y `(generator_organization_id)`). `UnloadRequest::includedGeneratorOrganizationIds()` = distintos `generator_organization_id` de las líneas activas.
- **Quién ve** (`isAccessibleBy` y el `whereHas` de `UnloadRequestController::index()`): a lo de hoy (transportador, destinatario, receptora y dueño de `origin_branch_id`) se suma "es `generator_organization_id` de alguna línea activa", solo desde `SUBMITTED` (las UR de recorrido nunca están en Borrador). Es una generalización compatible de la decisión 16 de la spec 010: en las UR viejas el resultado es el mismo que hoy; en las de recorrido el acceso del Generador es solo por línea activa (sin línea activa → 403; corrección de seguridad 2026-11-09).
- **Lado del actor**: `UnloadRequest::generatorViewerOrganizationId(User)` devuelve la organización si el actor es **solo** Generador incluido (no transportador, receptora, destinatario ni staff). `receptionScheduleSideOf()` no cambia: el Generador sigue sin lado ni acciones sobre la cita.
- **Máscara para el Generador** (presenter `UnloadRequestGeneratorView` en `index`, `show` y `files`, siempre que el actor sea Generador viewer; se arma la respuesta desde cero, nunca filtrando la completa con `makeHidden`):
  - `items`: solo las líneas con su `generator_organization_id`;
  - `origin_branch`/`origin_organization`: su propia sede, nunca la de otro;
  - se quitan: totales y conteos de líneas, `transport_route`, `transport_discrepancy_notes`, `metadata`, `created_by`/`updated_by`, `decided_by`/`intermediary_decided_by`;
  - se conservan: número de UR, estado, sede receptora (nombre y dirección; **en la cadena no, D9**: solo fecha, horario y estado de la recepción), ETA, transportador, vehículo (placa) y conductor/auxiliar (columnas de la spec 009), cita vigente (fecha y horario);
  - **en la cadena** (`flow_type = CHAIN` de su solicitud), máscara de las specs 006/011 (FR-018): no se devuelve la organización de la sede receptora ni `target`/Gestor.
- **Correo de la cita** (spec 010, `ReceptionScheduleRecipientResolver`): en una UR con líneas de varios Generadores, en lugar del único "Generador = dueño de `origin_branch_id`", se agregan por **cada** `generator_organization_id` sus usuarios activos LOGÍSTICA y ADMINISTRADOR (el criterio "quien creó la solicitud" no aplica: la creó el transportador); el conductor sigue igual. Columna nueva `plant_reception_schedule_notification_recipients.recipient_organization_id` (FK NULL) para que `ReceptionScheduleNotification` arme el correo **por destinatario**: "Generador" = su propia razón social, sin los demás, y en la cadena sin la organización receptora; el enlace lleva a la UR, que ya sale filtrada. La deduplicación por correo se hace **por organización** (un mismo correo en dos Generadores recibe dos correos, cada uno con lo suyo). Al conductor: "Generador" = "Varios".
- **Pruebas de aislamiento** (SC-004 extendido): el Generador A no ve líneas, sede ni nombre de B en `index`, `show`, `files` ni en el correo; un Generador no incluido recibe 403; el Generador de cadena no ve la organización del Gestor; la receptora y el transportador ven todas las líneas.
- **Nota para la revisión de seguridad**: en la cadena el Generador ve la **sede** receptora de su cita (nombre y dirección, necesarios para la cita), que pertenece al Gestor. La máscara oculta la organización, pero el nombre de la sede puede delatarla.

## R17. UR que vuelve a Enviada y su cita (decisión del usuario D5)

- **Cuándo**: al guardar un recorrido Confirmado, si cambia algo de lo que lleva la UR de esa planta (líneas o cantidades, ETA, fecha, vehículo, conductor o auxiliar) y la UR está `INTERMEDIARY_APPROVED` o `APPROVED`. Reordenar sin cambiar la ETA no la toca.
- **Transiciones nuevas** en `UnloadRequestWorkflowSeeder`: `APPROVED → SUBMITTED`, `INTERMEDIARY_APPROVED → SUBMITTED` y `SUBMITTED | INTERMEDIARY_APPROVED | APPROVED → CANCELLED`, con roles ADMINISTRADOR y LOGÍSTICA. **Hoy no existen** (solo `DRAFT→SUBMITTED`, `SUBMITTED→APPROVED|REJECTED|INTERMEDIARY_APPROVED`, `INTERMEDIARY_APPROVED→APPROVED|REJECTED`); el motor las acepta en cuanto se siembran (R5). Al volver a `SUBMITTED` se limpian `decided_by/at`, `intermediary_decided_by/at` y `rejection_reason`, y se renueva `submitted_at` (ya lo hace el servicio). La decisión vuelve a empezar por el paso que corresponda (`pendingDeciderOrganizationId()`).
- **La cita existente se anula; no vuelve a Borrador**:
  - En la spec 010 una cita solo puede existir sobre una UR `APPROVED` (`PlantReceptionScheduleService::assertUnloadRequestApproved`). Dejar una cita en Borrador colgando de una UR `SUBMITTED` rompe ese invariante: la planta podría "Notificar" una cita sobre algo no aprobado. Por eso **se anula** y la planta crea una nueva después de reaprobar. El historial queda en la fila anulada y en `plant_reception_schedule_notifications`.
  - Cita en `DRAFT` (nunca notificada): se anula sin correo (equivalente a `removeDraft()`), `is_active = false`.
  - Cita en `SCHEDULED` (ya notificada): `CANCELLED` + `is_active = false` y correo de cita cancelada a los destinatarios de R16, por el mismo camino que `PlantReceptionScheduleService::cancel()` (decisión 13 de la spec 010: cancelar y notificar en un paso), con la nota "el transportador reprogramó el recorrido; la planta volverá a agendar". `has_unnotified_changes` no aplica, porque la cita deja de estar vigente.
  - Lo hace un método interno nuevo `PlantReceptionScheduleService::voidForUnloadRequestReset(UnloadRequest, User, string $reason)`, llamado desde `syncForRoute()` en la misma transacción (correos después del commit). No pasa por `PlantReceptionSchedulePolicy` porque el actor es el transportador, no la planta; se registra con `logSecurityEvent`.
- **Planta que sale del recorrido**: la UR pasa a `CANCELLED` y su cita se anula igual (D5).

## Decisiones del usuario (2026-11-09)

Respondidas por el usuario:
- **D3 — Modalidad 3**: solo programa el transportador autorizado (`GestorCarrierAuthorization` vigente) por la organización a la que le toca programar (`schedulingOrganizationId()`). Uno autorizado solo por el Gestor deja de poder programar solicitudes de cadena (R2).
- **D4 — "Ve solo lo suyo"**: cada Generador de una Solicitud de Descargue agrupada ve la cita en planta y **solo sus residuos** dentro de esa solicitud, y recibe el correo de la cita (R16). Ajustados FR-018a y FR-022 en `spec.md`.
- **D5 — "Vuelve a revisión"**: si se reprograma y la planta ya aprobó o agendó, la UR vuelve a `SUBMITTED`, su cita se anula y la planta reagenda tras reaprobar. Si la planta sale del recorrido, se cancelan la UR y la cita (R17). Ajustado FR-023 en `spec.md`.
- **D7 — Arrastrar y soltar aprobado**, además de los botones y el número de posición. Librería confirmada por `stack-advisor`: `@dnd-kit/core@6.3.1`, `@dnd-kit/sortable@10.0.0` y `@dnd-kit/utilities@3.2.2` (R10).

Supuestos que tomó el coordinador con las propuestas (el usuario puede corregirlos; anotados en los supuestos de `spec.md`):
- **S1**: el volumen de la cabecera se usa solo si la solicitud tiene un único residuo; `estimated_weight` del residuo en kg (R4).
- **S2**: solo `KG` y `TON` cuentan como capacidad en kg del vehículo (R4).
- **S6**: la planta no se restringe a la sede del tratamiento aprobado; si no coincide, solo se advierte (R7).
- **S8**: la regla nueva de quién programa se aplica también a las pantallas viejas (decisión 1). SC-007 ajustado en `spec.md` (R15).
- **D9 (cadena y cita en planta)**: en la cadena, el Generador ve la fecha y el estado de la recepción de sus residuos sin el nombre ni la dirección de la planta (en la Solicitud de Descargue agrupada, en el correo de la cita y en el bloque de recolecciones). En el flujo directo la ve completa.
