# Research: spec 017 — Inicio con resumen de pendientes por rol

Hechos del código verificados el 2026-11-17 (dos barridos, backend y frontend). Las decisiones citan las aclaraciones 1–7 de la spec. Rutas relativas a `backend/` y `frontend/apps/next/` según el caso.

## R1. Un endpoint de resumen, no 14 llamadas a los listados

**Hechos.** No existe ningún endpoint de conteos. Cada vista destino tiene su listado, pero:
- las formas de respuesta difieren: algunas devuelven `meta.total` (collection-routes, unload-receptions, location-review) y otras la paginación cruda de Laravel con `total` arriba (service-requests, unload-requests, treatment-approvals…);
- varias "esperas mi decisión" se calculan en PHP por fila (`pending_decider_organization_id`, `ServiceRequestController.php:385`; `UnloadRequestController.php:495`) y no hay filtro que las aísle;
- "Citas de hoy" exige `receiving_branch_id`: sería una llamada por planta;
- "Recorridos de hoy" desde el index necesitaría una llamada por estado.

**Decision.** `GET /api/admin/home-summary` devuelve todas las tarjetas que le aplican al usuario en una respuesta. Cada tarjeta se calcula por separado (`HomeSummaryCard` con `key`, `permission`, `module`, `count()`), y si una falla se devuelve `status: "unavailable"` para esa tarjeta sin tumbar las demás (FR-009). El frontend no decide qué tarjetas existen: muestra las que llegan.

**Rationale.** Una sola consulta (FR-014), la autorización se decide en el servidor (FR-003), el móvil podrá reutilizarlo (supuesto de la spec), y los conteos se hacen con `count()` en SQL en lugar de traer páginas.

**Alternatives considered.**
- Llamar desde el cliente a los 14 listados con `per_page=1`: 14+ peticiones, formas de respuesta distintas, y las "por aprobar" no se pueden filtrar.
- Un endpoint de conteo por tarjeta: más rutas y sin ventaja; el fallo aislado se logra igual dentro de un endpoint.

## R2. El conteo reutiliza el mismo alcance que la vista destino

**Decision.** Cada tarjeta reutiliza el scope ya vigente de su listado, extrayéndolo a un método del modelo o del servicio cuando hoy vive dentro del controlador, para que el número y el listado compartan código (SC-002). Un test por tarjeta compara el conteo con el `total` del listado destino con el mismo filtro y el mismo usuario.

| Tarjeta | Fuente del alcance | Qué cuenta |
|---|---|---|
| Recorridos de hoy | `CollectionRouteController@board` (`:300`): tenant propio, solo viajes, sin CANC | Recorridos con `route_date` = hoy en BOR/CONF/EJEC, desglose por estado |
| Por programar | `pendingQuery` (`CollectionRouteController.php:1367`) = `pending_count` del tablero | Solicitudes APPROVED, `schedulableBy(org)`, con ítems ACCEPTED sin programar |
| Descargues por resolver | `pendingUnload` (`UnloadReceptionController.php:187`) + `carrierIndex` con `requires_conciliation` | Grupos con `pending_unload` + recepciones fuera de tolerancia de los últimos 30 días (aclaración 3) |
| Mis recorridos de hoy | `crewVisibleRoutes` (Policy `:228`) | Recorridos de hoy CONF/EJEC donde la persona es conductor o auxiliar **vigente** (sin filas de tripulación pasada) |
| Sedes por confirmar | `BranchGeolocationController@review` (`:97`), que ya devuelve `counts` | NONE + PENDING; scope `own` con `branches.read`, `schedulable` con `transport_schedules.update` (si tiene ambos, la unión sin repetir) |
| Cargue por aprobar | `WasteServiceRequest::visibleTo` (`:511`) + la regla de `pending_decider_organization_id` llevada a SQL (R4) | Solicitudes cuyo decisor pendiente es el tenant |
| Descargue por aprobar | `UnloadRequest::accessibleBy` (`:299`) + decisor en SQL (R4) | SUBMITTED de dos pasos con target = tenant; SUBMITTED de un paso o INTERMEDIARY_APPROVED con planta del tenant |
| Solicitudes en curso | `organization_id` = tenant (solo las propias, no las de contraparte) | Cargue sin COMPLETED/CANCELLED/REJECTED y descargue sin estados finales; DRAFT aparte (aclaración 5) |
| Citas de hoy | `PlantReceptionSchedule::scopeVisibleTo` (`:332`), sin exigir una planta | Citas vigentes (DRAFT+SCHEDULED activas, UR APPROVED/RECEIVED) en plantas del tenant que se cruzan con el día de hoy en Bogotá |
| Evaluaciones por responder | `WasteTreatmentApprovalController@index` (`:98`) lado evaluador | Gestor: `technical_status` TECH_PENDING/TECH_UNDER_REVIEW; Subgestor: `intermediary_technical_status_id` pendiente (hoy sin filtro, R4) |
| Evaluaciones en espera | Mismo index lado dueño (`ownerTechnicalStatusCode`, `WasteTreatmentApproval.php:266`) | Evaluaciones propias con estado técnico de dueño pendiente |
| Recepciones por registrar | `UnloadReceptionController@index` lado planta | `status=DECLARED` ("Por pesar"), igual que el filtro por defecto de la vista |
| Solicitudes de invitación | `InvitationRequestController@index` (`:122`), solo staff con `users.create` | `status=PENDING` |
| Organizaciones por revisar | `OrganizationController@index` (`:116`), solo staff | Estado PRO con `is_active = false` (aclaración 4) |
| Manifiestos con conservación vencida | `ManifestLoadController@retentionExpired` (`:83`), staff + `manifest_loads.read` | Mismo criterio (`retention_until` < hoy en Bogotá, con PDF o anulado) |

**Gotchas registrados.**
- "Hoy" se calcula en el servidor con la zona de la organización (`todayFor`, `ServiceRequestController.php:1280`; `Organization::DEFAULT_TIMEZONE`) y se devuelve en la respuesta, para que el enlace use la misma fecha.
- El tablero y el index de recorridos tienen alcances distintos (el index incluye recorridos de cadena del Gestor en solo lectura). La tarjeta usa el alcance del **tablero**, porque es a donde lleva.
- "Mis recorridos" incluye FIN de los últimos 30 días y filas de tripulación pasada; la tarjeta de "hoy" las excluye.

## R3. Visibilidad: permiso, módulo, audiencia y perspectiva

**Hechos.** El sidebar filtra en `components/app-sidebar.tsx:61-113`: permiso (OR), módulo habilitado (`organization_enabled_sidebar_modules`, salvo staff), `audience` staff/tenant e `isItemVisibleForOrganization` (`config/sidebar-visibility.ts:25-37`, roles de negocio). El backend expone los módulos con `Organization::enabledSidebarModuleCodes` (`app/Models/Organization.php:217`).

**Decision.** El servidor decide qué tarjetas aplican con las mismas cuatro condiciones: permiso del ítem destino, módulo habilitado (`enabledSidebarModuleCodes`), audiencia (staff → solo tarjetas de plataforma, aclaración 1; tenant → nunca de plataforma) y perspectiva de negocio (las tarjetas "del Generador" solo si la organización tiene el rol de negocio GENERATOR; las de aprobar solo si es GESTOR o SUBGESTOR). Cada tarjeta declara su `permission` igual al del ítem del menú al que lleva, con un test que lo verifica contra `config/sidebar-nav.tsx` para que no se desalineen.

**Mapa tarjeta → módulo** (del barrido): ORGANIZACION (sedes por confirmar), RESIDUOS (evaluaciones), SERVICIOS (cargue/descargue por aprobar, en curso, citas de hoy), LOGISTICA (recorridos de hoy, por programar, mis recorridos de hoy, descargues por resolver), OPERACIONES (recepciones por registrar). Las de plataforma no dependen de módulo.

**Alternatives considered.** Decidir la visibilidad en el cliente reutilizando el filtro del sidebar: el cliente no puede calcular los conteos sin el servidor, así que decidir en ambos lados duplicaría reglas.

## R4. "Esperando mi decisión" en SQL y como filtro de los listados (aclaración 6)

**Hechos.** El decisor pendiente se calcula en PHP por fila:
- Cargue (`ServiceRequestController.php:385`): SUBMITTED/UNDER_REVIEW → contraparte; INTERMEDIARY_APPROVED → Gestor (si hay cadena). `requiresIntermediaryApproval` depende de `isFullyDelegatedToCounterparty()` (`:334`), que no es SQL.
- Descargue (`UnloadRequestController.php:483,495`): SUBMITTED → target si es de dos pasos (`target_organization_id ≠ receivingBranch.organization_id`, expresable en SQL), si no la planta; INTERMEDIARY_APPROVED → organización de la planta.
- Evaluaciones: el filtro del evaluador solo mira `technical_status_id` del Gestor; la respuesta del Subgestor (`intermediary_technical_status_id`) no tiene filtro.

**Decision.** Un scope `awaitingDecisionBy(Organization)` en `WasteServiceRequest`, `UnloadRequest` y `WasteTreatmentApproval` que traduce esas reglas a SQL. Los listados aceptan `awaiting=me`, y la tarjeta usa el mismo scope. Un test de equivalencia recorre los escenarios de cadena y compara el scope con la regla PHP actual (`pending_decider_organization_id`), para que no diverjan.

**Riesgo.** `isFullyDelegatedToCounterparty()` puede no tener equivalente directo en SQL. Si al implementar no se puede expresar, se señala al usuario antes de aproximarlo (principio III); la alternativa es filtrar en PHP sobre el subconjunto ya acotado por estado y tenant.

## R5. Enlaces con filtro: las vistas destino leen la URL (aclaración 6)

**Hechos.** Solo `/admin/collection-routes` lee la URL hoy (`?date=`): `page.tsx:8-18` lee `searchParams` en el servidor y pasa `initialDate`, y `CollectionRouteBoardScreen.tsx:122-125` la escribe con `router.replace`. Las demás inicializan filtros con `useState` fijo.

**Decision.** Mismo patrón (`searchParams` en `page.tsx` → prop `initial…` → `useState(initial)`) en las vistas que lo necesitan:

| Vista | Parámetro |
|---|---|
| `/admin/collection-routes` | `?date=` (ya existe) y `?panel=pending` para abrir el panel de pendientes |
| `/admin/service-requests` | `?awaiting=me`, `?status=` |
| `/admin/unload-requests` | `?awaiting=me`, `?status=` |
| `/admin/treatment-approvals` | `?awaiting=me` |
| `/admin/unload-requests/agenda` | `?date=` |
| `/admin/unload-receptions` | `?status=DECLARED` (ya es el valor por defecto; se admite explícito) |
| `/admin/organizations` | `?status=PRO&active=0` |
| `/admin/unload-receptions/carrier` | `?since=30d` (aclaración 8) |

Las vistas sin filtro (Mis recorridos, Sedes por confirmar, Solicitudes de invitación, Conservación vencida) se enlazan tal cual: su estado inicial ya coincide con la tarjeta. Las vistas antiguas de programación suelta no se tocan (decisión del usuario).

**Riesgo de coincidencia.** "Descargues por resolver" (aclaración 3) cuenta la conciliación de 30 días, pero la vista muestra todas. Resuelto (aclaración 8): el enlace pasa `?since=30d`; la vista lo respeta y muestra que está filtrada. Desde el menú sigue mostrando todo.

## R6. Personal de EcoLink

**Hechos.** Para el staff, varios listados exigen `organization_id` o devuelven 403 (recepciones, pending-unload); otros no filtran. Las solicitudes de invitación y los manifiestos vencidos son solo de staff; la tabla de invitaciones no tiene columna de tenant.

**Decision.** Con `isPlatformStaff()` el resumen devuelve solo las tres tarjetas de plataforma (aclaraciones 1, 4 y 7), con sus permisos (`users.create` para invitaciones; organizaciones solo exige ser staff, `OrganizationController.php:118`, igual que el ítem del menú; `manifest_loads.read` para conservación vencida). Nunca calcula tarjetas operativas para el staff.

## R7. Frontend: tarjetas, color del módulo y estados

**Hechos.** `CatalogStatCard` es solo presentación; con `onSelect` se pinta como botón, sin modo enlace. `findPageModule(href)` (commit 3796bf0) devuelve `colorVar`, etiqueta e ícono de cualquier URL con el mismo criterio que el sidebar. No hay un componente compartido de "No disponible / Reintentar"; el patrón repetido es `isLoading + error + reloadKey`.

**Decision.**
- `HomeScreen` reemplaza `WelcomeScreen`: saludo con nombre y organización, botón "Actualizar" y grupos por módulo en el orden del menú.
- `HomeSummaryCard` envuelve la presentación de `CatalogStatCard` con un `Link` de Next (no `router.push`, para que funcione abrir en pestaña nueva y la accesibilidad de enlace). El color y el ícono salen de `findPageModule(card.href)`. Se agrega a `CatalogStatCard` un modo `href` en vez de duplicar estilos.
- Tarjeta en cero: atenuada con "Al día" (FR-008). Tarjeta `unavailable`: "No disponible" con botón "Reintentar" que vuelve a pedir el resumen (el reintento es del resumen completo; R1 ya aísla el fallo en el servidor).
- Sin tarjetas: saludo y accesos directos a los grupos visibles del menú (FR-010), reutilizando el filtro del sidebar extraído a una función compartida (`getVisibleSidebarGroups(user)`), que hoy vive dentro de `app-sidebar.tsx:61-113`.
- Rejilla: 1 columna en celular, 2 en `sm`, 3–4 en pantallas anchas (FR-012).
- Lógica de datos (`fetchHomeSummary`, tipos) en `frontend/packages/app/features/home/` sin JSX, para reutilizar en Expo.

## R8. Redirección del conductor

**Hechos.** `homePathFor` (`packages/app/features/auth/homePath.ts:22-26`) manda a los usuarios que solo son tripulación a `/admin/my-routes` en lugar de `/`.

**Decision.** Se mantiene. La tarjeta "Mis recorridos de hoy" la ven quienes además tienen otros permisos y llegan a Inicio. No cambia el flujo de login del conductor.

## R9. Costo y caché

**Decision.** Sin caché en esta versión: son unas 14 consultas `count()` indexadas por tenant. Se mide en el quickstart con los datos de prueba (SC-004: menos de 2 s). Si alguna tarjeta resulta lenta, se agrega caché corta por usuario en Redis, decidido con datos y no por adelantado.
