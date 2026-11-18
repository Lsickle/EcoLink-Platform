# Tasks: Pantalla de Inicio con resumen de pendientes por rol

**Input**: Design documents from `/specs/017-inicio-resumen-por-rol/`

**Prerequisites**: plan.md, spec.md (aclaraciones 1–9), research.md (R1–R9), data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios (TDD, constitución IV). Primero el test, en rojo. Los nombres de test llevan la spec y el requisito (`spec 017 FR-004`, `aclaración 3`).

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`
- Suite completa: `composer test` (ya va `--parallel`); apagar antes `next dev`.
- Pint: `vendor/bin/pint --dirty --format agent`
- Vitest: `cd frontend/apps/next && npx vitest run <ruta>`
- Tipos: `npx tsc --noEmit -p .`

**Invariante de toda tarjeta (SC-002)**: su test crea datos para el usuario, pide `GET /api/admin/home-summary` y el listado del `href` con el mismo usuario, y compara `count` con el `total`. Incluye datos de otra organización que no deben contar (SC-003).

**Vistas que NO se tocan**: Programación de Recolección, Rutas de Transporte, Calendario de Programación, Programación por Localidad (decisión del usuario).

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo:
  - backend `--filter='CollectionRoute|ServiceRequest|UnloadRequest|UnloadReception|TreatmentApproval|BranchGeolocation|InvitationRequest|ManifestLoad|Organization'`;
  - Vitest de `W/features/home`, `W/components` y `W/features/admin/{collection-routes,service-requests,unload-requests,unload-receptions,waste}`.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T002 Tests en `B/tests/Feature/HomeSummary/HomeSummaryEndpointTest.php` (rojo):
  - 401 sin sesión; 200 con `generated_at`, `today` y `timezone` (zona de la organización, Bogotá por defecto y para el staff);
  - un usuario sin tarjetas aplicables recibe `cards: []`;
  - visibilidad (research R3) con dos tarjetas de prueba registradas en el test: sin el permiso no aparece; con el módulo deshabilitado para la organización no aparece; una tarjeta `tenant` no aparece al staff y una `staff` no aparece al tenant; una tarjeta con perspectiva GENERATOR no aparece a un Gestor puro;
  - una tarjeta que lanza excepción devuelve `status: unavailable`, `count: null`, y las demás siguen `ok` (FR-009); se registra en el log con la `key`;
  - orden por módulo según el menú (data-model, Orden).
- [X] T003 Implementación base hasta poner T002 en verde:
  - contrato `B/app/Services/HomeSummary/HomeSummaryCard.php` (key, module, label, permission(s), audience, perspectiva, `count(User): int`, `breakdown(User): array`, `href(User, string $today): string`);
  - `B/app/Services/HomeSummary/HomeSummaryService.php` (filtro de visibilidad con `User::hasPermission`, `Organization::enabledSidebarModuleCodes`, `isPlatformStaff()`, roles de negocio de la organización; `try/catch` por tarjeta; cálculo de `today` con la zona de la organización como `ServiceRequestController::todayFor`);
  - `B/app/Http/Controllers/Api/Admin/HomeSummaryController.php` y `GET admin/home-summary` en `B/routes/api.php` dentro del grupo autenticado;
  - registro de tarjetas en un solo lugar (lista en el servicio o en un provider).
- [X] T004 [P] Cliente sin JSX en `P/features/home/api.ts` y `P/features/home/types.ts`: `fetchHomeSummary()` y tipos de la respuesta (contracts/api.md). Test en `P/features/home/api.test.ts` con `fetch` simulado.
- [X] T005 [P] `CatalogStatCard` con modo `href` (renderiza un `Link` de Next con el mismo estilo; sin `onSelect`). Tests en `W/components/catalog/CatalogStatCard.test.tsx`: es un enlace con su `href`, conserva barra, tinte e ícono.
- [X] T006 [P] Extraer el filtro de visibilidad del menú de `W/components/app-sidebar.tsx:61-113` a `getVisibleSidebarGroups(user)` en `W/config/sidebar-visibility.ts`, sin cambiar el comportamiento. Los tests existentes de `app-sidebar.test.tsx` deben seguir en verde; agregar un test unitario de la función.
- [X] T007 Pantalla `W/features/home/HomeScreen.tsx` (reemplaza `WelcomeScreen` en `W/app/(dashboard)/page.tsx`) con `W/features/home/HomeSummaryCard.tsx` y `W/features/home/HomeShortcuts.tsx`. Tests primero en `W/features/home/HomeScreen.test.tsx`:
  - saludo con nombre y organización; sin el texto "panel provisional" ni los botones del menú de usuario (FR-001);
  - grupos por módulo con su encabezado, color e ícono vía `findPageModule(card.href)` (FR-002, FR-005);
  - desglose bajo el número (FR-007);
  - tarjeta en cero atenuada con "Al día" (FR-008);
  - tarjeta `unavailable` con "No disponible" y "Reintentar", que vuelve a pedir el resumen (FR-009);
  - botón "Actualizar" (FR-011);
  - sin tarjetas: accesos directos a los grupos de `getVisibleSidebarGroups` (FR-010);
  - rejilla de 1 columna en celular, 2 en `sm`, 3–4 en pantallas anchas (FR-012).
- [X] T008 [P] Test de alineación en `W/features/home/cardCatalog.test.ts`: para cada `key` del catálogo (data-model) con su `href` de ejemplo, el ítem del menú que encuentra `findActiveItem` tiene el permiso que declara el catálogo del backend (copiado como constante en `P/features/home/cardCatalog.ts`, con un comentario que apunta a la clase de cada tarjeta).

**Checkpoint**: Inicio carga, pide el resumen y muestra "sin tarjetas" con accesos directos. Las historias agregan tarjetas.

---

## Phase 3: User Story 1 — Logística (P1) 🎯 MVP

**Goal**: quien programa ve recorridos de hoy, por programar, descargues por resolver y sedes por confirmar.

**Independent Test**: `s12-g-log` con recorridos de hoy, solicitudes aprobadas sin recorrido, un remanente y una sede sin ubicación (quickstart escenario 1).

- [X] T009 [P] [US1] Extraer el alcance del tablero (`CollectionRouteController@board`, `:300-317`) y `pendingQuery` (`:1367`) a métodos reutilizables (modelo o `B/app/Services/CollectionRouteBoardQuery.php`), sin cambio de comportamiento; los tests de `CollectionRoute*` siguen verdes.
- [X] T010 [US1] Tarjeta `routes_today` en `B/app/Services/HomeSummary/Cards/RoutesTodayCard.php`: test primero en `B/tests/Feature/HomeSummary/RoutesTodayCardTest.php` (recorridos de hoy en BOR/CONF/EJEC con desglose; sin CANC ni FIN; sin recorridos de otra organización; `href` `/admin/collection-routes?date={today}`; invariante con el tablero agrupado).
- [X] T011 [US1] Tarjeta `to_schedule` en `Cards/ToScheduleCard.php`: test primero (`count` = `pending_count` del tablero; `href` `/admin/collection-routes?date={today}&panel=pending`).
- [X] T012 [US1] Parámetro `since=30d` en `GET admin/unload-receptions` lado carrier con `requires_conciliation=1` (contracts/api.md, aclaración 8): test primero en el test del listado existente (acepta solo `30d`, otro valor → 422; limita a los últimos 30 días; sin el parámetro, igual que hoy).
- [X] T013 [US1] Tarjeta `unloads_to_resolve` en `Cards/UnloadsToResolveCard.php`: test primero (remanentes `pending_unload` + conciliación de 30 días, desglose en dos; 403 de esos listados para el staff no aplica porque la tarjeta es `tenant`; invariante con la suma de ambos listados; `href` `/admin/unload-receptions/carrier?since=30d`).
- [X] T014 [US1] Tarjeta `branches_to_confirm` en `Cards/BranchesToConfirmCard.php`: test primero (NONE + PENDING desde los `counts` de `BranchGeolocationController@review`; scope `own` con `branches.read`, `schedulable` con `transport_schedules.update`, unión sin repetir si tiene ambos; no aparece al staff; desglose sin ubicación / por confirmar).
- [X] T015 [P] [US1] Web: el Planificador abre el panel de pendientes con `?panel=pending` (`W/app/(dashboard)/admin/collection-routes/page.tsx` → prop → `CollectionRouteBoardScreen.tsx`). Test en el test de la pantalla.
- [X] T016 [P] [US1] Web: `CarrierUnloadFollowUpScreen.tsx` respeta `?since=30d` (page → prop), lo pasa al listado y muestra "Últimos 30 días · Ver todos" (aclaración 8). Desde el menú, sin cambios. Test primero.

**Checkpoint**: MVP. Logística ve sus cuatro tarjetas y cada clic coincide.

**Notas del MVP (2026-11-17)**:
- Aclaraciones 10–13 registradas en spec.md. El menú de Solicitudes de Invitación se corrigió (aclaración 11) en `W/config/sidebar-nav.tsx`, con sus tests.
- "Por programar" se mantiene con `transport_schedules.read`: quien solo lee llega al Planificador sin panel de pendientes, pero el contador "N pendientes" del encabezado coincide con la tarjeta.
- `?panel=pending` lleva la vista al panel y le da el foco (el panel nunca está cerrado).
- Las tarjetas de Plataforma toman el color del grupo Plataforma; el ícono sale del ítem del menú de destino.

---

## Phase 4: User Story 2 — Gestor y Subgestor aprueban y evalúan (P2)

**Goal**: cargue por aprobar, descargue por aprobar y evaluaciones por responder, con el filtro "Esperando mi decisión".

**Independent Test**: `s12-g-admin` y `s12-s-admin` con solicitudes de cadena en distintos pasos (quickstart escenarios 2 y 3).

- [X] T017 [P] [US2] Scope `WasteServiceRequest::awaitingDecisionBy(Organization)`: test de equivalencia primero en `B/tests/Feature/AwaitingDecision/ServiceRequestAwaitingTest.php` contra `pending_decider_organization_id` (`ServiceRequestController.php:385`) en: sin cadena, cadena antes y después de la decisión intermedia, totalmente delegada a la contraparte, organización con doble perspectiva. **Si `isFullyDelegatedToCounterparty()` no se puede expresar en SQL, parar y señalarlo al usuario** (research R4).
- [X] T018 [P] [US2] Scope `UnloadRequest::awaitingDecisionBy(Organization)`: test de equivalencia primero en `B/tests/Feature/AwaitingDecision/UnloadRequestAwaitingTest.php` contra `UnloadRequestController.php:495` (un paso, dos pasos antes y después del Subgestor, EXTERNAL no cuenta).
- [X] T019 [P] [US2] Scope `WasteTreatmentApproval::awaitingTechnicalResponseBy(Organization)`: test primero en `B/tests/Feature/AwaitingDecision/TreatmentApprovalAwaitingTest.php` (Gestor por `technical_status` TECH_PENDING/TECH_UNDER_REVIEW; Subgestor por `intermediary_technical_status_id`; consultar `esquema-bd` para las columnas).
- [X] T020 [US2] Parámetro `awaiting=me` en `ServiceRequestController@index`, `UnloadRequestController@index` y `WasteTreatmentApprovalController@index`: tests primero en los tests de cada listado (aplica el scope sobre `visibleTo`/`accessibleBy`; otro valor → 422; el staff lo ignora; no amplía el alcance).
- [X] T021 [US2] Tarjetas `load_requests_awaiting`, `unload_requests_awaiting` y `evaluations_awaiting` en `Cards/`: tests primero (perspectiva GESTOR o SUBGESTOR; invariante con el listado `?awaiting=me`; en cadena, la de descargue le cuenta al Subgestor antes que al Gestor — spec 009).
- [X] T022 [P] [US2] Web: opción "Esperando mi decisión" en el filtro y lectura de `?awaiting=me` (y `?status=`) desde la URL en `ServiceRequestsListScreen.tsx`, `UnloadRequestsListScreen.tsx` y `TreatmentApprovalsListScreen.tsx`, con sus `page.tsx`. Tests primero en cada pantalla; agregar `awaiting` a los clientes de `P/features/admin/api.ts`.

**Checkpoint**: cada número "por aprobar" abre la lista filtrada con el mismo total.

---

## Phase 5: User Story 3 — Planta (P2)

**Goal**: recepciones por registrar y citas de recepción de hoy.

**Independent Test**: `qa-operaciones-g` con una recepción declarada y una cita de hoy (quickstart escenario 5).

- [X] T023 [US3] Tarjeta `receptions_to_register` en `Cards/ReceptionsToRegisterCard.php`: test primero (DECLARED en plantas del tenant, modo PLATFORM; invariante con `GET admin/unload-receptions?status=DECLARED`; `href` `/admin/unload-receptions?status=DECLARED`).
- [X] T024 [US3] Tarjeta `receptions_today` en `Cards/ReceptionsTodayCard.php`: test primero (citas vigentes de hoy en Bogotá en todas las plantas del tenant, reutilizando `PlantReceptionSchedule::scopeVisibleTo`; invariante con la suma por planta del listado; `href` `/admin/unload-requests/agenda?date={today}`).
- [X] T024a [US3] Aclaraciones 16–17: `receptions_today` cuenta solo citas SCHEDULED, desglose por planta, `href` `/admin/unload-requests/agenda?date={today}&branch={id}`; el calendario lee `?branch=`.
- [X] T025 [P] [US3] Web: `ReceptionCalendarScreen`/`ReceptionCalendarWorkspace` abren en `?date=` y `UnloadReceptionsListScreen` acepta `?status=` desde la URL (page → prop). Tests primero.

---

## Phase 6: User Story 4 — Generador (P3)

**Goal**: solicitudes en curso (con borradores aparte) y evaluaciones en espera.

**Independent Test**: `s12-a-admin` con solicitudes en varios estados (quickstart escenario 4).

- [X] T026 [US4] (Redefinida por las aclaraciones 14–15: dos tarjetas `load_requests_in_progress` y `unload_requests_in_progress`, parámetros `status=in_progress` y `own=1` en ambos listados) Tarjeta `requests_in_progress` en `Cards/RequestsInProgressCard.php`: test primero (solo las propias, `organization_id` = tenant; cargue sin COMPLETED/CANCELLED/REJECTED; descargue sin RECEIVED/EXTERNAL_CLOSED/REJECTED/CANCELLED, APPROVED sí cuenta — aclaración 9; DRAFT en el desglose "borradores" — aclaración 5; perspectiva GENERATOR). Definir el `href` y, si el listado no puede reproducir "en curso" con un solo `status`, agregar `status=in_progress` al listado con su test, o enlazar sin filtro y documentar la excepción al invariante en este archivo.
- [X] T027 [US4] Tarjeta `evaluations_waiting` en `Cards/EvaluationsWaitingCard.php`: test primero (lado dueño con `ownerTechnicalStatusCode` pendiente; invariante con el listado filtrado).

---

## Phase 7: User Story 5 — Conductor (P3)

**Goal**: mis recorridos de hoy.

**Independent Test**: `qa-conductor1` con un recorrido En ruta hoy (quickstart escenario 6).

- [X] T028 [US5] Tarjeta `my_routes_today` en `Cards/MyRoutesTodayCard.php`: test primero (CONF/EJEC de hoy donde la persona es conductor o auxiliar **vigente**; sin filas de tripulación pasada ni FIN; usuario sin ficha ligada → 0; `href` al recorrido En ruta si hay exactamente uno, si no `/admin/my-routes`; en cero muestra "Sin recorridos hoy" — aclaración 12). La redirección de `homePathFor` no cambia (research R8).

---

## Phase 8: User Story 6 — Personal de EcoLink (P4)

**Goal**: solicitudes de invitación, organizaciones por revisar y manifiestos con conservación vencida.

**Independent Test**: una cuenta del staff (quickstart escenario 7).

- [X] T029 [US6] Parámetro `active=0` en `OrganizationController@index` (combinable con `status=PRO`): test primero.
- [X] T030 [US6] Tarjetas `invitation_requests`, `organizations_to_review` (PRO sin activar, aclaración 4) y `retention_expired` en `Cards/`: tests primero (solo staff; un Administrador de cliente no las ve; invariante con cada listado).
- [X] T031 [P] [US6] Web: la lista de organizaciones lee `?status=` y `?active=` desde la URL. Test primero.
- [X] T032 [P] [US6] (ECO-421, 2026-11-17) Issue en Linear (team EcoLink): "Activar una organización no cambia su estado de Prospecto" (`OrganizationController::activate`, `:419`), con la referencia a la aclaración 4 de la spec 017. Revisar antes que no exista uno igual.

---

## Phase 9: Seguridad

- [X] T033 (2026-11-17: sin hallazgos críticos ni altos; 9 técnicos; decisiones en aclaraciones 19–22) Revisión con `especialista-seguridad` del aislamiento multi-tenant de los conteos, la audiencia staff/tenant, los parámetros nuevos (`awaiting`, `since`, `active`) y la minimización de datos de la respuesta (FR-013). Llevar los hallazgos al usuario antes de corregir los que cambien una regla.
- [X] T034 Corregir los hallazgos aceptados, con test por cada uno:
  - backend: caché de 5 min por usuario con `refresh=1` (aclaración 19); límite 10/min a `refresh=1` y 300/min por usuario en la API autenticada (aclaración 21); etiquetas de estado por id en `LoadRequestsInProgressCard` (#2); `href` dentro del savepoint y sin consultas duplicadas (#3, #6); guardas de tenant NULL dentro de los alcances reutilizables (#4); validar `status` en organizations y service-requests (#5); tope de `per_page` en treatment-approvals (#7);
  - web: actualización cada 2 min con la pestaña visible (aclaración 20); "Actualizar" con `refresh=1` y manejo del 429 con cuenta regresiva; solo `href` internos (#9).

---

## Phase 10: Cierre

- [X] T036a Hallazgos del `/code-review` (2026-11-17): web — un sondeo exitoso limpia el error previo (HomeScreen); quitar "Solo mis residuos" conserva `awaiting=me` usando `listFilterUrl` (TreatmentApprovalsListScreen); el estado de la URL en Organizaciones no deja el Select sin opción (`withUrlOption`). Backend — `receptions_today` según la aclaración 23; guarda de id nulo en `awaitingTechnicalResponseBy` (rama Subgestor); PHPDoc de `scopeAccessibleBy` en su lugar; `cacheKey()` sin consultas repetidas (resolver el contexto una vez); `since` prohibido en el lado planta. Aceptados como deuda: tope general 300/min (aclaración 21, decisión del usuario) y la regla de decisor duplicada PHP/SQL protegida por el test de equivalencia.
- [X] T035 (2026-11-18: backend 4547/4547; Vitest 2762/2762; tsc 0) Suites completas de backend y frontend y chequeo de tipos (apagar `next dev` antes del backend).
- [X] T036 (2026-11-17, medium: 10 hallazgos, 8 corregidos en T036a, 2 aceptados como deuda) `/code-review` y cierre de los hallazgos.
- [X] T037a Hallazgos de la prueba en navegador (2026-11-18): aclaraciones 25 y 27; desglose como "Etiqueta: N" para no romper la concordancia (M1).
- [X] T037 (2026-11-18: 37/39 tarjetas cuadran; < 0,52 s; claro/oscuro/390 px OK) Prueba en el navegador con los escenarios de quickstart, incluidos claro/oscuro, 390 px y el tiempo de carga (SC-004, SC-005).
- [X] T038 Confirmar que `esquema-bd` no cambia (sin migraciones). Commit y memoria `project_spec017_inicio_resumen`.

---

## Dependencies

- **Base**: T001 → T002–T003 (backend) y T004–T008 (web, en paralelo con el backend) → historias.
- **Historias**: independientes entre sí una vez lista la base.
  - US1 (T009–T016) primero: es el MVP.
  - US2 depende de sus scopes (T017–T019 → T020 → T021); T022 puede ir en paralelo con T021.
  - US3, US4, US5 y US6 solo dependen de la base.
- **Al final**: seguridad (T033–T034), luego cierre (T035–T038).

## Parallel Example

```text
# Base: backend y web a la vez
T002–T003 (endpoint)  ||  T004 (cliente)  ||  T005 (tarjeta enlace)  ||  T006 (filtro del menú)

# US2: los tres scopes a la vez
T017 (cargue)  ||  T018 (descargue)  ||  T019 (evaluaciones)
```

## Implementation Strategy

1. **MVP**: base + US1. Logística ya ve su día al entrar.
2. **Después**: US2 (lo que bloquea al resto), US3, US4, US5, US6.
3. **Al final**: seguridad y cierre.

## Conteo de tareas

- Total: 41 (38 + T024a, T036a, T037a). Setup 1 · Base 7 · US1 8 · US2 6 · US3 3 · US4 2 · US5 1 · US6 4 · Seguridad 2 · Cierre 4.
- Línea base (T001, 2026-11-17): backend filtrado 1792 passed; Vitest de las carpetas indicadas 1095 passed (78 archivos).
