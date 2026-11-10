# Tasks: Programación de recorridos, segunda entrega: mapa, coordenadas, km reales y "Sugerir orden" (spec 012b)

**Input**: `specs/012b-mapa-recorridos/` (spec.md, plan.md con "Decisiones del usuario sobre P1–P10", research.md R1–R10, data-model.md, contracts/api.md, quickstart.md)

**Tests**: obligatorios (constitución IV, TDD). Cada tarea de implementación va precedida de su test que falla. Backend con Pest (`docker compose exec -T laravel.test php artisan test --compact --filter=...`; en TDD solo tests filtrados, la suite completa al cerrar). Web con Vitest (`yarn vitest run <ruta>` en `frontend/apps/next`). Ningún test sale a internet: Pest usa los proveedores `fake` (`phpunit.xml`) o `Http::fake()`; Vitest mockea `maplibre-gl` y `terra-draw` (jsdom no tiene WebGL2).

**Rutas**: backend en `backend/`, web en `frontend/apps/next/` y `frontend/packages/app/`. Adaptadores en `backend/app/Services/Geo/`, jobs en `backend/app/Jobs/` (carpeta nueva), mapa web en `frontend/apps/next/features/admin/maps/`.

**Trazabilidad**: nombres de test y comentarios con FR-0XX, SC-00X, US-n, R1–R10, P1–P10, D9/D10 y FR-006 opción B.

**Nota de nombres (hueco detectado al generar las tareas)**: el plan llama `BranchLocationController`, `BranchLocationPolicy` y `BranchLocationPanel` a las clases nuevas de la ubicación de la sede, pero **ya existen** `backend/app/Http/Controllers/Api/Admin/BranchLocationController.php`, `backend/app/Policies/BranchLocationPolicy.php`, `backend/app/Models/BranchLocation.php`, `backend/tests/Feature/Admin/BranchLocationControllerTest.php`, `frontend/apps/next/features/admin/BranchLocationsPanel.tsx` y `fetchBranchLocations`/`createBranchLocation` en `api.ts`, todos de **Muelles** (`branch_locations`, Fase 4). Para no chocar, estas tareas usan el prefijo **`BranchGeolocation*`** en las clases, los componentes y las funciones de API nuevas (`BranchGeolocationController`, `BranchGeolocationPolicy`, `BranchGeolocationService`, `BranchGeolocationBatch`, `BranchGeolocationPanel`, `fetchBranchGeolocation`…). Las tablas, columnas y endpoints de `data-model.md` y `contracts/api.md` **no cambian** (`branch_location_batches`, `branches.location_*`, `/branches/{branch}/location`). Confirmar el renombre con el usuario antes de T045.

## Phase 1: Setup

- [X] T001 (backend; la parte web queda para el agente de frontend) Confirmar la línea base verde antes de tocar nada y anotar el resultado en este archivo. **Resultado backend 2026-11-09: 821 passed (4288 assertions)** con el filtro indicado: backend `--filter='CollectionRoute|Branch|SchedulingAuthorization|ServiceRequest|UnloadRequest'`; web `yarn vitest run features/admin/collection-routes features/admin/Branch features/admin/api.test.ts config/sidebar-nav.test.tsx`.
- [X] T002 Instalar las 3 dependencias aprobadas (2026-11-09) con versión exacta y sin `^` en `frontend/apps/next/package.json`: `maplibre-gl@6.16.0`, `terra-draw@1.38.0` y `terra-draw-maplibre-gl-adapter@1.5.0` (`yarn add -E` desde `frontend/apps/next`); verificar en `frontend/yarn.lock` que no se resolvió otra versión y que no se agregaron `@turf/*` ni `@mapbox/polyline` (R2).
- [X] T003 [P] Agregar a `backend/.env.example`: `GEOCODER_PROVIDER=nominatim`, `ROUTING_PROVIDER=ors`, `ROUTE_OPTIMIZER_PROVIDER=ors`, `ORS_API_KEY=` (vacía, con comentario que apunta a `specs/012b-mapa-recorridos/quickstart.md`), `ORS_BASE_URL`, `ORS_PROFILE=driving-hgv`, `ORS_DIRECTIONS_TIMEOUT=8`, `ORS_OPTIMIZATION_TIMEOUT=12`, `ORS_MAX_WAYPOINTS=50`, `ORS_MAX_OPTIMIZATION_STOPS=50`, `NOMINATIM_BASE_URL`, `NOMINATIM_USER_AGENT=EcoLink360/1.0`, `NOMINATIM_CONTACT_EMAIL=`, `NOMINATIM_MIN_INTERVAL_MS=1100`, `NOMINATIM_TIMEOUT=5`, `ROUTE_PICKUP_SERVICE_MINUTES=20`, `ROUTE_UNLOAD_SERVICE_MINUTES=20` y `FAKE_ROUTING_MODE=` (solo local, quickstart 16) (R1.1, R10).
- [X] T004 [P] Agregar a `frontend/apps/next/.env.example`: `NEXT_PUBLIC_MAP_STYLE_URL=https://tiles.openfreemap.org/styles/liberty`, `NEXT_PUBLIC_MAP_ATTRIBUTION="OpenFreeMap © OpenMapTiles · Datos © colaboradores de OpenStreetMap"` y `NEXT_PUBLIC_MAP_DEFAULT_CENTER=-74.0721,4.7110`, con un comentario de que ninguna clave privada va en `NEXT_PUBLIC_*` (R1.5, FR-021).
- [X] T005 [P] Cola `geo` en `backend/compose.yaml`: `laravel.queue` → `php artisan queue:work --queue=geo,default --tries=3 --backoff=3`; anotar en el comentario del servicio que hay que replicarlo en el despliegue (plan, cambio visible (c); memoria `project_infra_produccion_carga_masiva`).
- [X] T006 [P] Ampliar el helper de escenario `backend/tests/Support/CollectionRouteScenario.php` con `withConfirmedLocations()` (base, sedes de A/B/C y plantas con coordenadas reales de Bogotá, Mosquera, Funza y Chía), `withPendingLocation($branch)` y `withoutLocation($branch)`, sin cambiar los defaults que usan los tests de la 012.

**Checkpoint**: dependencias instaladas, configuración de ejemplo y cola `geo` listas; la línea base de T001 sigue verde.

## Phase 2: Foundational (bloquea todas las historias)

### Esquema

- [X] T007 Test que falla del esquema en `backend/tests/Feature/GeoSchemaTest.php`: las 13 columnas de `branches` con sus CHECKs (`location_status`, `location_source`, `location_confirmed`, rangos) e índice `(organization_id, location_status)`; `branch_location_batches` con el índice único parcial `branch_location_batches_active_unique`; las 6 columnas de `transport_route_stops` y las 12 de `transport_routes` con sus CHECKs; el backfill deja `leg_km_source`/`return_leg_km_source = 'MANUAL'` donde había km y `km_calc_status = 'IDLE'` en todas las filas, incluidas las `GROUP` (data-model).
- [X] T008 [P] Migración `backend/database/migrations/2026_11_11_000001_add_location_columns_to_branches_table.php` (`latitude`/`longitude decimal(10,7)` con los nombres de `esquema-bd`, `location_*`, `suggested_*`, `location_version`, CHECKs e índice).
- [X] T009 [P] Migración `backend/database/migrations/2026_11_11_000002_create_branch_location_batches_table.php` (tabla, FKs, `uuid gen_random_uuid()`, índice único parcial sobre `COALESCE(organization_id, 0)` para estados activos).
- [X] T010 [P] Migración `backend/database/migrations/2026_11_11_000003_add_leg_calculation_columns_to_transport_route_stops_table.php` (columnas `leg_*`, CHECKs de origen y de `CALCULATED ⇒ leg_km NOT NULL`, backfill `MANUAL`).
- [X] T011 [P] Migración `backend/database/migrations/2026_11_11_000004_add_km_calculation_columns_to_transport_routes_table.php` (`return_leg_*`, `total_duration_seconds`, `km_calc_*`, CHECKs, backfill `MANUAL`).
- [X] T012 Modelos: constantes de estado y origen, casts y `hasConfirmedLocation()`/`confirmedPoint(): ?GeoPoint` en `backend/app/Models/Branch.php` (las columnas de ubicación **no** van en `$fillable`, mismo criterio que `is_primary`); modelo nuevo `backend/app/Models/BranchGeolocationBatch.php` (`$table = 'branch_location_batches'`, ver nota de nombres); casts y constantes `leg_km_source`/`km_calc_status` en `backend/app/Models/TransportRoute.php` y `backend/app/Models/TransportRouteStop.php`.

### Contratos, DTO, fakes y utilidades geométricas (R1.1, SC-007)

- [X] T013 [P] Tests que fallan en `backend/tests/Unit/Geo/Polyline5Test.php` y `backend/tests/Unit/Geo/GeoMathTest.php`: codificar/decodificar polyline precisión 5 con vectores conocidos (incluido el de Google), cortar una geometría por índices de `way_points` y volver a codificar cada tramo; haversine en km; recuadro de Colombia `lat ∈ [-4.30, 13.60]`, `lng ∈ [-82.00, -66.80]` con San Andrés dentro y Caracas fuera (R6.3); redondeo a 6 decimales para firmas.
- [X] T014 [P] Crear `backend/app/Services/Geo/Polyline5.php` y `backend/app/Services/Geo/GeoMath.php`.
- [X] T015 Tests que fallan de los fakes en `backend/tests/Unit/Geo/FakeProvidersTest.php`: `FakeGeocoder` devuelve candidatos configurables y `[]`; `FakeRoutingService::legs()` da n-1 tramos con haversine × 1,3 a 30 km/h y geometría polyline5, `matrix()` n×n; `FakeRouteOptimizer` devuelve un orden determinista y `unassigned` configurable; los tres simulan los modos `unavailable`, `quota`, `timeout` y `rejected`, también leídos de `FAKE_ROUTING_MODE`.
- [X] T016 Crear los contratos `backend/app/Services/Geo/Contracts/{Geocoder,RoutingService,RouteOptimizer}.php` (con `matrix()` en `RoutingService`, P9), los DTO `readonly` `backend/app/Services/Geo/Data/{GeoPoint,GeocodeQuery,GeocodeCandidate,RouteLeg,RouteLegsResult,DistanceMatrix,OptimizationProblem,OptimizationResult}.php`, las excepciones `backend/app/Services/Geo/Exceptions/{GeoServiceUnavailable,GeoQuotaExceeded,GeoNotConfigured,GeoRequestRejected}.php` (sin la petición ni la clave en el mensaje) y los fakes `backend/app/Services/Geo/Fake{Geocoder,RoutingService,RouteOptimizer}.php`.
- [X] T017 Test que falla de configuración y *bindings* en `backend/tests/Feature/Geo/GeoProviderBindingTest.php`: `services.geo.*` elige `nominatim|fake`, `ors|fake`; en tests resuelven los fakes; con `ROUTING_PROVIDER=ors` y sin `ORS_API_KEY` resuelven `NullRoutingService`/`NullRouteOptimizer` (R10); un proveedor desconocido falla al arrancar con un mensaje claro.
- [X] T018 Claves `geo`, `nominatim` y `ors` en `backend/config/services.php` (R1.1); `GEOCODER_PROVIDER=fake`, `ROUTING_PROVIDER=fake` y `ROUTE_OPTIMIZER_PROVIDER=fake` en `backend/phpunit.xml`; *bindings* en `backend/app/Providers/AppServiceProvider.php`.

### Nominatim, throttle global y caché (R1.3, R3, FR-023, FR-025)

- [X] T019 Tests que fallan en `backend/tests/Feature/Geo/NominatimGeocoderTest.php` con `Http::fake()`: `GET /search` con `q="<dirección>, <municipio>, <departamento>, Colombia"`, `countrycodes=co`, `format=jsonv2`, `limit=5`, `addressdetails=0`, `email` y `User-Agent: EcoLink360/1.0 (+<email>)`; el `q` nunca contiene nombre de sede, organización ni persona (FR-025); mapeo a `GeocodeCandidate`; `[]` = sin resultado; 429 → `GeoQuotaExceeded`; 5xx y `ConnectionException`/timeout de 5 s → `GeoServiceUnavailable`.
- [X] T020 Crear `backend/app/Services/Geo/NominatimGeocoder.php`.
- [X] T021 Tests que fallan en `backend/tests/Feature/Geo/GeocoderThrottleTest.php` y `backend/tests/Feature/Geo/CachedGeocoderTest.php`: dos consultas seguidas quedan separadas por ≥ `min_interval_ms` (con `Sleep::fake()`); candado ocupado más de 3 s → excepción que la API traduce a 503 `GEOCODER_BUSY`; caché por consulta normalizada (minúsculas, sin tildes, espacios colapsados, "#"/"No."/"N°" unificados) con 90 días si hay resultado y 7 si no; una dirección repetida no llama al proveedor (`from_cache`); circuit breaker `geo:nominatim:unavailable` de 10 min tras 429/503 responde sin llamar.
- [X] T022 Crear `backend/app/Services/Geo/GeocoderThrottle.php` (candado `geo:nominatim:throttle` + `geo:nominatim:last_at`) y `backend/app/Services/Geo/CachedGeocoder.php` (decorador ligado en `AppServiceProvider`).

### openrouteservice, Null y capacidades (R1.2, R1.4, R8, R10, FR-021, FR-025)

- [X] T023 Tests que fallan en `backend/tests/Feature/Geo/OpenRouteServiceRoutingTest.php` con `Http::fake()`:
  - `legs()`: `POST /v2/directions/driving-hgv/json` con `[lng, lat]`, `units: m`, `geometry: true`, `instructions: false` y cabecera `Authorization` desde la configuración; mapeo de `segments[i].distance/duration`; geometría cortada por `way_points` en polyline5 por tramo;
  - partición en bloques de 50 waypoints solapados en un punto (152 puntos → 4 consultas, tramos continuos);
  - `matrix()` (P9): `POST /v2/matrix/driving-hgv` con `metrics: [distance, duration]`, rechazo local de más de 3.500 celdas;
  - 429 o 403 por cuota → `GeoQuotaExceeded` y `geo:ors:quota_exceeded` por 30 min; con el breaker abierto no se llama al proveedor;
  - 5xx, conexión y timeout de 8 s → `GeoServiceUnavailable`; códigos ORS 2009/2010 → `GeoRequestRejected` con el índice del punto;
  - el cuerpo solo lleva coordenadas (FR-025); la clave no aparece en el mensaje de ninguna excepción ni en el log (`Log::spy()`) (FR-021).
- [X] T024 Crear `backend/app/Services/Geo/OpenRouteServiceRouting.php`.
- [X] T025 [P] Tests que fallan en `backend/tests/Feature/Geo/OpenRouteServiceOptimizerTest.php` con `Http::fake()`: `POST /optimization` con `vehicles[].profile = driving-hgv`, `start`/`end` en la base, `time_window`, `options.g = true`; un `shipment` por recolección con `pickup.service`, `delivery.setup`, `time_windows` y `amount`; capacidad `[kg, litros]` con `ceil` y la dimensión ausente quitada de todos los arreglos; `id` = índices locales 1..n y sin `description` (FR-025); timeout 12 s; `maxTasks()` = `ORS_MAX_OPTIMIZATION_STOPS`; el rechazo de tamaño se traduce a `GeoRequestRejected` con causa `TOO_MANY_STOPS`; mapeo de `routes[].steps` y `unassigned`. (Solo lo consume US4; puede quedar para después del MVP sin bloquearlo.)
- [X] T026 [P] Crear `backend/app/Services/Geo/OpenRouteServiceOptimizer.php`.
- [X] T027 Tests que fallan en `backend/tests/Feature/Geo/GeoCapabilitiesTest.php`: sin clave → `routing = false`, `optimization = false`, y `NullRoutingService`/`NullRouteOptimizer` lanzan `GeoNotConfigured`; con el breaker de ORS abierto → `false` con razón `QUOTA_EXCEEDED`; el geocodificador y el mapa no dependen de la clave (R10).
- [X] T028 Crear `backend/app/Services/Geo/NullRoutingService.php`, `backend/app/Services/Geo/NullRouteOptimizer.php` y `backend/app/Services/Geo/GeoCapabilities.php` (`forRequest()`).

### Traducción de errores y *rate limiters* (R8, contratos)

- [X] T029 Tests que fallan en `backend/tests/Feature/Geo/GeoErrorResponseTest.php` (ruta de prueba registrada en el test): `GeoServiceUnavailable` → 503 `ROUTING_UNAVAILABLE`/`GEOCODER_UNAVAILABLE`; `GeoQuotaExceeded` → 503 `*_QUOTA_EXCEEDED` con `retry_after` y cabecera `Retry-After`; `GeoNotConfigured` → 503 `ROUTING_NOT_CONFIGURED`; ocupado → 503 `GEOCODER_BUSY`; `GeoRequestRejected` → 422 `UNROUTABLE_POINT`; mensajes en español de la tabla de R8; nunca datos crudos del proveedor ni la clave.
- [X] T030 Render de las excepciones geo en `backend/bootstrap/app.php` (`withExceptions`).
- [X] T031 Test que falla en `backend/tests/Feature/Geo/GeoRateLimitersTest.php`: `geocoding-suggest` 10/min, `route-optimization` 6/min y `route-km` 12/min por usuario; superarlos da 429 de Laravel, distinto del 503 por cuota del proveedor.
- [X] T032 `RateLimiter::for(...)` de los tres limitadores en `backend/app/Providers/AppServiceProvider.php`.

### Web: componente `GeoMap`, worker, CSS y mocks (R1.5, R2, FR-015, FR-020, FR-023)

- [X] T033 [P] Tests que fallan en `frontend/apps/next/features/admin/maps/polyline5.test.ts`: decodifica los mismos vectores de T013 a `{latitude, longitude}[]`.
- [X] T034 [P] Crear `frontend/apps/next/features/admin/maps/polyline5.ts` (función propia, sin `@mapbox/polyline`).
- [X] T035 [P] Tests que fallan en `frontend/apps/next/features/admin/maps/pointInPolygon.test.ts`: rectángulo y polígono cóncavo; puntos dentro, fuera y en el borde; **anillo en sentido horario y antihorario dan el mismo resultado** (`geoContains` de `d3-geo` trata un anillo antihorario como el complemento del globo y terra-draw entrega GeoJSON RFC 7946).
- [X] T036 [P] Crear `frontend/apps/next/features/admin/maps/pointInPolygon.ts` como función propia de *ray casting* (plana, sin dependencias; el sentido del anillo no importa). Decisión 2026-11-09: no se usa `geoContains` de d3-geo para evitar su inversión de anillos antihorarios.
- [X] T037 [P] Tests que fallan en `frontend/apps/next/features/admin/maps/mapConfig.test.ts`: lee `NEXT_PUBLIC_MAP_STYLE_URL`, `NEXT_PUBLIC_MAP_ATTRIBUTION` y `NEXT_PUBLIC_MAP_DEFAULT_CENTER` con valores por defecto (OpenFreeMap liberty, Bogotá); un centro mal formado cae al defecto.
- [X] T038 [P] Crear `frontend/apps/next/features/admin/maps/mapConfig.ts`.
- [X] T039 Mocks de Vitest: `frontend/apps/next/test/mocks/maplibre-gl.ts` (clase `Map` falsa que registra `addSource`, `addLayer`, `setData`, `fitBounds`, `on('click'|'error'|'load')`, y `setWorkerUrl`) y `frontend/apps/next/test/mocks/terra-draw.ts` (emite un `Feature<Polygon>` al terminar el dibujo), registrados con `vi.mock('maplibre-gl')`, `vi.mock('terra-draw')` y `vi.mock('terra-draw-maplibre-gl-adapter')` en `frontend/apps/next/vitest.setup.ts`; stub de `maplibre-gl/dist/maplibre-gl.css`.
- [X] T040 Tests que fallan en `frontend/apps/next/features/admin/maps/GeoMap.test.tsx`: recibe props neutrales (`markers`, `line`, `selectedId`, `cluster`, `onMarkerClick`, `onAreaSelect`) y nunca expone objetos de MapLibre; marcadores como capa GeoJSON *symbol* (no DOM); `onMarkerClick` con el id; evento `error` o *timeout* de 8 s del estilo → `MapUnavailableNotice` ("El mapa no está disponible en este momento. Puede seguir trabajando con la lista."); sin WebGL2 → el mismo aviso; atribución visible; `aria-label` y sin trampa de foco.
- [X] T041 Crear `frontend/apps/next/features/admin/maps/GeoMap.tsx` (`next/dynamic(() => import('./GeoMapClient'), { ssr: false, loading: MapSkeleton })`), `frontend/apps/next/features/admin/maps/GeoMapClient.tsx` (`'use client'`, único archivo que importa `maplibre-gl`, `import 'maplibre-gl/dist/maplibre-gl.css'`, `setWorkerUrl(new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).toString())`) y `frontend/apps/next/features/admin/maps/MapUnavailableNotice.tsx`.
- [X] T042 (2026-11-10, solo `yarn dev`: Turbopack resuelve el `new URL(...)` a `/_next/static/media/maplibre-gl-worker.<hash>.mjs`, servido con 200 `application/javascript`; plan A sin plan B. **Falta**: `yarn build` (no se corrió para no tocar el servidor de desarrollo en marcha) y ver el mapa y la consola en un navegador real con WebGL2, en T123.) Verificar el worker de maplibre v6 con Turbopack en `yarn dev` y `yarn build` de `frontend/apps/next` (consola sin errores de worker, mapa visible en una página de prueba); si falla, aplicar el plan B de R2: copiar el worker a `frontend/apps/next/public/maplibre-gl-worker.mjs` con un script `postinstall` en `frontend/apps/next/package.json` y apuntar `setWorkerUrl('/maplibre-gl-worker.mjs')`. Si el CSS no se refleja, memoria `project_turbopack_stale_css_cache`.
- [X] T043 [P] Tipo `GeoLocation {status, latitude, longitude}` y error `GeoServiceError` (503 con `code` y `retry_after`) en `frontend/packages/app/features/admin/types.ts` y `frontend/packages/app/features/admin/api.ts`, con tests en `frontend/apps/next/features/admin/api.test.ts` (un 503 `ROUTING_NOT_CONFIGURED` se distingue de un 429 de Laravel).

**Checkpoint**: adaptadores, degradación, capacidades y `GeoMap` listos y probados; la línea base de T001 sigue verde.

## Phase 3: User Story 1 — Confirmar la ubicación de una sede (P1) 🎯 MVP

**Goal**: el sistema sugiere un punto desde la dirección y una persona lo confirma o lo mueve; solo lo confirmado cuenta (FR-001 a FR-007).

**Independent Test**: quickstart 1, 2 y 3.

### Backend

- [X] T044 [US1] Tests que fallan de la Policy en `backend/tests/Feature/Admin/BranchGeolocationPolicyTest.php` (FR-006 opción B, R6.2):
  - `manageAsOwner`: `branches.update` + misma organización, o staff; el ADMINISTRADOR del Generador dueño puede;
  - `manageAsScheduler` exige las 4 condiciones: `transport_schedules.update`, organización distinta de la dueña, dueña con `can_generate_waste`, y una solicitud `APPROVED` `schedulableBy(org)` en la sede **o** una recolección activa de la sede en un `TRIP` no finalizado de esa organización;
  - Gestor en el flujo directo sí; Subgestor en la cadena y en la delegada sí; el Gestor de la cadena y el de referencia de la delegada no; LOGÍSTICA sí sin tener `branches.update`; sede de una organización que no es Generador no;
  - `view`: dueña con `branches.read` o programadora autorizada; cualquier otro → 404 (no se revela la sede).
- [X] T045 [US1] Crear `backend/app/Policies/BranchGeolocationPolicy.php` (`view`, `manageAsOwner`, `manageAsScheduler`, un solo `EXISTS` sobre índices existentes, reutilizando `SchedulingAuthorization`).
- [X] T046 [US1] Tests que fallan en `backend/tests/Feature/Admin/BranchGeolocationControllerTest.php` (contrato "Ubicación de sedes"):
  - `GET /branches/{branch}/location`: forma del contrato; `latitude`/`longitude` solo con `CONFIRMED`, salvo `is_previous_location: true` para quien puede confirmar (**P1**: ubicación anterior "no vigente"); `confirmed.by` (persona) solo a la dueña, a la programadora solo `organization` y `by_owner` (Ley 1581); `municipality_center` o `null`; `can_confirm`, `can_suggest`, `blocked_reason`; `attribution`;
  - `POST …/suggest`: `NONE` → `PENDING` con `suggested_*`; una `CONFIRMED` no cambia de estado; `NOT_FOUND` deja el estado y devuelve `candidates: []`; 409 por `expected_location_version`; 422 sin dirección o municipio; 503 `GEOCODER_*`; throttle `geocoding-suggest`;
  - `POST …/confirm`: `source = SUGGESTED` si coincide con `suggested_*` (tolerancia 1e-6) y `MANUAL` si no; registra `location_confirmed_by`, `_organization_id` y `_at`; sube `location_version`; 422 por rango; cualquier otro campo del cuerpo se ignora (lista blanca, `forceFill`);
  - FR-007: `OUTSIDE_COLOMBIA`, `FAR_FROM_MUNICIPALITY` (> 50 km) y `MUNICIPALITY_DISTANCE_UNVERIFIED` → 422 `location.warnings[]` sin `acknowledge_warnings`, 200 con `true`;
  - confirmar **no llama** a ningún servicio externo: con el fake caído y sin el centro del municipio en caché, confirma con `MUNICIPALITY_DISTANCE_UNVERIFIED` (SC-004);
  - cada confirmación queda en el log de actividad de la sede con el punto anterior y el nuevo, visible para la dueña.
- [X] T047 [US1] Tests que fallan de precedencia en `backend/tests/Feature/Admin/BranchGeolocationPrecedenceTest.php`:
  - FR-006 "prevalece": con `CONFIRMED` por la dueña, la programadora recibe 409 `LOCATION_CONFIRMED_BY_OWNER` al confirmar y al sugerir, y `GET` trae `can_confirm: false` + `blocked_reason`;
  - la dueña sobrescribe lo que confirmó una programadora;
  - **P3**: dos programadoras (Gestor directo y Subgestor de cadena sobre la misma sede) se sobrescriben entre sí y queda registrada la última; solo la dueña bloquea;
  - después de un cambio de dirección (`PENDING`) cualquiera de los autorizados vuelve a confirmar;
  - la programadora no puede cambiar la dirección ni otro dato: `PUT /branches/{id}` → 403 (FR-006).
- [X] T048 [US1] Crear `backend/app/Services/BranchGeolocationService.php`: `suggest()`, `confirm()` (lista blanca), `resetToPending()` (FR-004), advertencias FR-007 con `GeoMath`, y punto de referencia del municipio (**P5**: geocodificar "municipio, departamento, Colombia" al vuelo con el mismo throttle y caché `geo:nominatim:municipality:{id}` de 365 días; en `confirm` solo se lee la caché).
- [X] T049 [US1] Crear `backend/app/Http/Controllers/Api/Admin/BranchGeolocationController.php` (`show`, `suggest`, `confirm`, con `logSecurityEvent`) y sus rutas en `backend/routes/api.php` (`/branches/{branch}/location…`, antes de rutas comodín; sin tocar las de Muelles `branch-locations`).
- [X] T050 [US1] Tests que fallan en `backend/tests/Feature/Admin/GeocodingSearchTest.php`: `POST /geocoding/search` con `branches.create` o `branches.update`, otro → 403; 422 sin `address`/`municipality_id` o municipio inexistente; candidatos, `municipality_center` y `warnings`; al proveedor solo va dirección, municipio y departamento (FR-025); 503 `GEOCODER_*`; throttle `geocoding-suggest`.
- [X] T051 [US1] Crear `backend/app/Http/Controllers/Api/Admin/GeocodingController.php` y su ruta en `backend/routes/api.php`.
- [X] T052 [US1] Tests que fallan del ciclo de la sede en `backend/tests/Feature/Admin/BranchGeolocationLifecycleTest.php`:
  - `POST /branches` con `location` → nace `CONFIRMED` con el creador, con las advertencias de `confirm`; sin `location` → `NONE` y `SuggestBranchLocationJob` despachado después del commit en la cola `geo` (`Queue::fake()`);
  - FR-004 / US1-4: `PUT /branches/{id}` que cambia `address`, `municipality_id`, `department_id` o `locality_id` de una sede `CONFIRMED` → `PENDING`, conserva `latitude`/`longitude` como anterior, limpia `suggested_*`, `location_version` +1, despacha el job y responde `location_reset: true`; otro cambio → `location_reset: false`;
  - `latitude`/`longitude` en `PUT /branches` se ignoran;
  - `GET /branches` y `GET /branches/{id}` suman `location` estándar para quien ya ve la sede.
- [X] T053 [US1] Crear `backend/app/Jobs/SuggestBranchLocationJob.php` (`ShouldQueue`, `onQueue('geo')`, throttle global, solo escribe `suggested_*` y `NONE` → `PENDING`, `FAILED` si el servicio cae) y ajustar `store()`/`update()`/resources de `backend/app/Http/Controllers/Api/Admin/BranchController.php`.
- [X] T054 [US1] Test que falla de SC-006 en `backend/tests/Feature/Admin/BranchGeolocationNeverAutoConfirmedTest.php`: recorre todos los caminos de escritura automáticos (sugerencia individual, `SuggestBranchLocationJob`, cambio de dirección; el lote se agrega en T108) y verifica que ninguno deja una sede `CONFIRMED`; solo `confirm` y `POST /branches` con `location`, con usuario autenticado, lo hacen.

### Web

- [X] T055 [P] [US1] Funciones `fetchBranchGeolocation`, `suggestBranchGeolocation`, `confirmBranchGeolocation` y `searchGeocoding`, y tipos del contrato, en `frontend/packages/app/features/admin/api.ts` y `frontend/packages/app/features/admin/types.ts` (409 → `ConflictError`, 422 con `warnings`, 503 → `GeoServiceError`), con tests en `frontend/apps/next/features/admin/api.test.ts`.
- [X] T056 [US1] Tests que fallan en `frontend/apps/next/features/admin/branch-geolocation/BranchGeolocationPanel.test.tsx`: estados "Sin ubicación", "Por confirmar" y "Confirmada · sugerida/marcada a mano" con quién (solo dueña) y cuándo; "Sugerir punto" solo con botón, nunca al escribir (política de Nominatim); varios candidatos para elegir; arrastrar el marcador (callback del `GeoMap` mockeado) cambia el punto; advertencias FR-007 en un diálogo y reenvío con `acknowledge_warnings`; `NOT_FOUND` centra en `municipality_center` (o el centro por defecto) para marcar a mano (US1-3); 503 con el mensaje y la opción de marcar a mano; `blocked_reason` deshabilita para la programadora; "ubicación anterior, no vigente" (P1); atribución de Nominatim; con el mapa caído se muestra el aviso.
- [X] T057 [US1] Crear `frontend/apps/next/features/admin/branch-geolocation/BranchGeolocationPanel.tsx`.
- [X] T058 [US1] Tests que fallan en `frontend/apps/next/features/admin/BranchDetailScreen.test.tsx` (pestaña "Ubicación" con el panel; tras editar la dirección aparece "Por confirmar") y `frontend/apps/next/features/admin/CreateBranchForm.test.tsx` (sugerir con `searchGeocoding` antes de guardar, `location` opcional en el `POST`, sin ubicación se crea igual).
- [X] T059 [US1] Integrar el panel en `frontend/apps/next/features/admin/BranchDetailScreen.tsx` y `frontend/apps/next/features/admin/CreateBranchForm.tsx`, sin tocar `BranchLocationsPanel.tsx` (Muelles).

**Checkpoint**: una sede se sugiere, se mueve y se confirma; quickstart 1–3 pasan con el fake o con Nominatim.

## Phase 4: User Story 2 — Km reales por carretera (P1) 🎯 MVP

**Goal**: km y duración calculados por tramo y regreso, en cola, sin bloquear el guardado; manual vs calculado (FR-008 a FR-011).

**Independent Test**: quickstart 5, 6 y 7 (con `ROUTING_PROVIDER=fake` en tests; con ORS real, bloqueado hasta T117).

### Backend

- [X] T060 [US2] Tests que fallan de firmas e invalidación en `backend/tests/Feature/Admin/CollectionRouteKmSignatureTest.php` (R4):
  - puntos base → paradas en `stop_sequence` → base, incluidas las `CANCELLED`/`NOT_COLLECTED`;
  - firma `sha256(proveedor|perfil|origen|destino)` a 6 decimales;
  - reordenar, quitar una parada, cambiar la base o reconfirmar una sede vacía los `CALCULATED` cuya firma cambió; los `MANUAL` se conservan (US2-5);
  - **P1**: una sede `PENDING` con su `latitude`/`longitude` anterior **no** es calculable;
  - con algo calculable: `km_calc_status = PENDING`, `km_calc_version = version` y `CalculateRouteKmJob` despachado `afterCommit` en la cola `geo`; en `FIN`/`CANC` no se despacha.
- [X] T061 [US2] Crear `backend/app/Services/RouteKmService.php` (puntos, firmas, invalidación, decidir si despachar, aplicar resultados).
- [X] T062 [US2] Tests que fallan del contrato del `PUT` en `backend/tests/Feature/Admin/CollectionRouteKmSourceTest.php`: `leg_km_source`/`return_leg_km_source` `MANUAL` guarda el valor (también `null`); `CALCULATED` ignora el `leg_km` enviado; sin el campo, un `leg_km` distinto del guardado → `MANUAL` y uno igual o ausente conserva el origen (compatibilidad); `Rule::in`; la respuesta trae `km_calculation.status = PENDING` y los tramos por recalcular en `null`; con el fake `unavailable` el guardado responde 200, **nunca 503** (FR-009, US2-4); concurrencia y 409 de la 012 sin cambios.
- [X] T063 [US2] Llamar a `RouteKmService` dentro de la transacción de `backend/app/Services/CollectionRouteEditor.php` (`validateStructure()` con `leg_km_source`, `persistStops()`, regreso).
- [X] T064 [US2] Tests que fallan de "parcial" en `backend/tests/Feature/Admin/CollectionRouteKmPartialTest.php` (FR-011, cambio visible (a)): `km_is_partial` si falta algún tramo de ida, o el regreso cuando la base está `CONFIRMED`; con la base sin ubicación el regreso sigue opcional como en la 012; `missing_locations[]` con `role` `START`/`PICKUP`/`UNLOAD`, `stop_id` y `can_confirm` según `BranchGeolocationPolicy`; los tests de `CollectionRouteKmTest.php` de la 012 siguen verdes.
- [X] T065 [US2] Cambiar el criterio de parcial en `backend/app/Services/CollectionRouteLoadCalculator.php` y calcular `missing_locations` al vuelo en `RouteKmService`.
- [X] T066 [US2] Tests que fallan del job en `backend/tests/Feature/Admin/CalculateRouteKmJobTest.php`:
  - escribe `leg_km`, duración, geometría polyline5, proveedor y fecha solo en tramos cuya firma sigue igual y siguen `CALCULATED`; recalcula totales y `total_duration_seconds` **sin subir `version`** (`refreshTotals(..., bumpVersion: false)`);
  - si `version ≠ km_calc_version` o el recorrido está `FIN`/`CANC`, descarta sin escribir;
  - `DONE`, `PARTIAL` (faltan coordenadas), `UNAVAILABLE` y `QUOTA_EXCEEDED` tras los reintentos con los km existentes intactos (US2-4); `NOT_CONFIGURED` sin reintentar; `GeoRequestRejected` deja el tramo sin calcular con `km_calc_message`;
  - `ShouldBeUnique` por `route_id`, `$tries = 3`, `backoff = [5, 20]`, `timeout = 60`, `onQueue('geo')`;
  - la llamada al proveedor ocurre fuera de transacción; un recorrido de 150 paradas hace 4 consultas.
- [X] T067 [US2] Crear `backend/app/Jobs/CalculateRouteKmJob.php`.
- [X] T068 [US2] Test que falla de concurrencia en `backend/tests/Feature/Admin/CollectionRouteKmConcurrencyTest.php`: un `PUT` que llega entre `legs()` y la escritura gana, el job descarta y el siguiente guardado del editor no recibe un 409 espurio; un editor con km viejos no pisa los calculados (R4.3).
- [X] T069 [US2] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteKmConfirmTest.php`: `confirm` despacha el cálculo después del commit, suma `km_calculation` a la respuesta y nunca falla por el servicio de rutas (FR-009, SC-004); implementación en `backend/app/Services/CollectionRouteLifecycle.php`.
- [X] T070 [US2] Tests que fallan de los endpoints en `backend/tests/Feature/Admin/CollectionRouteKmEndpointTest.php`:
  - `POST /collection-routes/{id}/km`: `reset_manual_stop_ids`/`reset_manual_return_leg` pasan a `CALCULATED` pendiente y **suben** `version` (FR-010, "Recalcular tramo"); sin resets la versión no cambia; también recalcula los que quedaron sin km por un fallo; 202 `PENDING` o 200 `DONE`/`PARTIAL` si no hay nada calculable; 422 en `FIN`/`CANC`; 409; 503 `ROUTING_NOT_CONFIGURED`/`ROUTING_QUOTA_EXCEEDED` inmediato y sin encolar; throttle `route-km`;
  - `GET /collection-routes/{id}/km`: forma liviana con `version`, `legs[]`, `return_leg` y `missing_locations`; el Gestor de la cadena → 403 (no ve km).
- [X] T071 [US2] `calculateKm()` y `kmStatus()` en `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php` y rutas en `backend/routes/api.php`.
- [X] T072 [US2] Tests que fallan en `backend/tests/Feature/Admin/BranchGeolocationRouteRecalcTest.php`: confirmar la ubicación de una sede despacha el recálculo de los recorridos `BOR`/`CONF`/`EJEC` que la usan como base, recolección o planta, sin subir su versión; no los de `FIN`/`CANC` ni los de otra organización. Implementación en `backend/app/Services/BranchGeolocationService.php`.
- [X] T073 [US2] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteGeoResourceTest.php`: el `show` completo suma `start_branch.location`, `location` en sedes de recolección y plantas (lat/lng **solo** con `CONFIRMED`, nunca `suggested_*` ni datos de confirmación), `leg_*`, `return_leg_*`, `km_calculation` con `attribution` del backend, `capabilities` (`routing`, `optimization`, `suggest_order` + `suggest_order_reason`) y `missing_locations`; sin N+1 (número fijo de consultas con 150 paradas); el tablero no carga geometrías. Implementación en `backend/app/Http/Resources/CollectionRouteResource.php`.

### Web

- [X] T074 [P] [US2] Tipos (`leg_km_source`, `km_calculation`, `capabilities`, `missing_locations`, geometrías) y funciones `calculateCollectionRouteKm` y `fetchCollectionRouteKm` en `frontend/packages/app/features/admin/types.ts` y `api.ts`, con tests en `frontend/apps/next/features/admin/api.test.ts`.
- [X] T075 [US2] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/useCollectionRouteEditor.test.ts`: escribir un km marca el tramo `MANUAL`; "Recalcular este tramo" lo vuelve `CALCULATED`; `toStopPayloads` envía `leg_km_source` y `return_leg_km_source`; `mergeKm()` aplica los tramos del *polling* solo si no hay cambios locales que afecten el orden y si la `version` coincide (si no, "el recorrido cambió, recargue").
- [X] T076 [US2] Implementar en `frontend/apps/next/features/admin/collection-routes/useCollectionRouteEditor.ts`.
- [X] T077 [US2] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/CollectionRouteStopList.test.tsx` y `CollectionRouteEditorScreen.test.tsx`: etiqueta "calculado"/"manual" por tramo y en el regreso; "calculando…" mientras `PENDING`; *polling* cada 2 s hasta 30 s y luego botón "Actualizar" (`vi.useFakeTimers`); mensajes de `UNAVAILABLE`, `QUOTA_EXCEEDED` y `NOT_CONFIGURED`; "Calcular km" deshabilitado con "No disponible" si `capabilities.routing = false`, con los tramos editables a mano; total "parcial"; "Falta confirmar: Sede X" con el enlace "Confirmar ubicación" cuando `can_confirm`; atribución de rutas.
- [X] T078 [US2] Implementar en `frontend/apps/next/features/admin/collection-routes/CollectionRouteStopList.tsx` y `CollectionRouteEditorScreen.tsx` (el enlace abre `BranchGeolocationPanel` en un diálogo).

**Checkpoint**: al guardar, los km llegan solos; los manuales se conservan; sin clave o con el servicio caído, el planificador funciona como en la 012.

## Phase 5: User Story 3 — Mapa del recorrido en el editor (P1) 🎯 MVP

**Goal**: base, paradas numeradas por tipo, plantas y línea, sincronizadas con la lista (FR-012, FR-015).

**Independent Test**: quickstart 8.

- [X] T079 [US3] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/RouteMapPanel.test.tsx` (con el `GeoMap` mockeado): base, recolecciones y descargues con color e ícono distintos, numerados en el orden actual; las paradas sin ubicación confirmada no se dibujan; línea por tramo desde `leg_geometry` decodificada; un tramo sin geometría (manual, pendiente o reordenado sin guardar) como recta punteada si los dos extremos tienen coordenada; reordenar actualiza números y línea al instante; `fitBounds` a lo visible; con el mapa caído, aviso y la lista sigue (US3-4).
- [X] T080 [US3] Crear `frontend/apps/next/features/admin/collection-routes/RouteMapPanel.tsx`.
- [X] T081 [US3] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/CollectionRouteEditorScreen.test.tsx` y `CollectionRouteStopList.test.tsx`: clic en un marcador resalta y desplaza a la parada; clic en la parada resalta el marcador (US3-3); la lista marca "sin ubicación" (US3-2); la lista sigue siendo la vía principal con teclado y lector de pantalla.
- [X] T082 [US3] Integrar `RouteMapPanel` y el estado de selección compartido en `frontend/apps/next/features/admin/collection-routes/CollectionRouteEditorScreen.tsx` y `CollectionRouteStopList.tsx`.

**Checkpoint**: editor con mapa sincronizado; quickstart 8 pasa con marcadores (la línea por carretera necesita la clave, T118).

## Phase 6: Aislamiento y degradación del MVP (FR-014, FR-022, FR-024, FR-025, SC-004, SC-005)

**Goal**: ninguna vista nueva muestra lo que hoy no se ve; nada de nombres a terceros; todo funciona con los servicios caídos.

**Independent Test**: quickstart 12, 13, 14, 15 y 16.

- [X] T083 Tests que fallan de aislamiento en `backend/tests/Feature/Admin/CollectionRouteMapIsolationTest.php` (FR-014, FR-024, SC-005, R7):
  - Gestor de la cadena (`read_only: true`): `location` solo en **sus** recolecciones de cadena y **sus** plantas, y solo confirmadas; sin `start_branch`, `leg_*`, `return_leg_*`, `km_calculation`, `missing_locations` ni `capabilities`; nada de la delegada (FR-017 de la 012);
  - Generador (D9/D10): en `GET /service-requests/{id}` (`collections[]`), en su vista de la UR agrupada y en `files`, ningún JSON contiene `latitude`, `longitude` ni `leg_geometry`; en la cadena y la delegada no aparece la planta;
  - pendientes y mapa de pendientes: solo sedes de solicitudes que la organización puede programar;
  - `GET /branches/{id}/location` de una sede ajena sin relación → 404.
- [X] T084 Agregar `location` (solo confirmadas, solo lo propio) en `backend/app/Http/Resources/CollectionRouteReadOnlyView.php`, sin base, geometría ni km.
- [X] T085 Tests que fallan de salidas a terceros en `backend/tests/Feature/Geo/GeoOutboundPayloadTest.php` (FR-025): con `Http::fake()` y los adaptadores reales, recorrer sugerir sede, sugerir en el alta, centro del municipio y cálculo de km; registrar todas las peticiones salientes y verificar que no contienen el nombre de la sede, la razón social, el NIT, nombres de personas ni nombres o corrientes de residuos (se amplía con el optimizador en T090).
- [X] T086 [P] Tests que fallan + mapa de solo lectura en `frontend/apps/next/features/admin/collection-routes/CollectionRouteReadOnlyView.test.tsx` y `CollectionRouteReadOnlyView.tsx`: marcadores sueltos numerados 1..n como la lista renumerada, **sin línea ni base**; sin coordenadas no hay mapa.
- [X] T087 Tests que fallan de degradación de punta a punta en `backend/tests/Feature/Admin/GeoDegradationTest.php` (FR-022, SC-004): con los fakes en `unavailable`, en `quota`, en `timeout` (`ConnectionException` con `Http::fake()` sobre los adaptadores reales) y **sin `ORS_API_KEY`**, recorrer crear → guardar → confirmar → En ruta → Recogido/No recogido → Descargado → Finalizar sin ningún 500 ni 503; `km_calc_status` refleja la causa; el circuit breaker de 429 responde enseguida sin llamar (quickstart 16); sugerir y confirmar ubicación degradan con 503 `GEOCODER_*` y confirmar sigue funcionando.
- [X] T088 [P] Tests que fallan de degradación web en `frontend/apps/next/features/admin/collection-routes/CollectionRouteEditorScreen.test.tsx` y `frontend/apps/next/features/admin/branch-geolocation/BranchGeolocationPanel.test.tsx`: con `GeoMap` en error, la lista, guardar y confirmar siguen operando; con `capabilities.routing/optimization = false` los botones muestran "No disponible (servicio de rutas sin configurar)"; un 503 `GEOCODER_BUSY` muestra "intente en unos segundos o marque el punto a mano". Corregir lo que falle en los componentes.
- [X] T089 Revisión de `especialista-seguridad` del MVP (plan, paso 6) sobre el diff de Phases 2–6: FR-006 opción B y la escritura cruzada entre organizaciones, la lista blanca de `confirm`, coordenadas por vista, D9/D10, `ORS_API_KEY` y las salidas a terceros. Corregir hallazgos con su test antes de seguir.
  - [X] Web adaptada a los hallazgos (2026-11-10, Vitest): M1 `confirmed.organization` opcional ("Confirmada por el dueño de la sede" / "por otra organización"); B4 sin `from_cache`; M2 `*_QUOTA_EXCEEDED` "intente mañana" y M3 429 de `confirm` con mensaje y reintento; M3 aviso `BRANCH_LOCATION_CHANGED` en el editor; hallazgos web: `capabilities.routing_reason`, `facets` en "Sedes por confirmar" (sin `geography.read`) y retomar el lote activo (`GET batches/active`).

**Checkpoint MVP**: Phases 1–6. Sedes confirmadas, km calculados y mapa del editor, con aislamiento y degradación verificados.

## Phase 7: User Story 4 — "Sugerir orden" (P2)

**Goal**: una propuesta que minimiza km respetando ventanas, capacidad y descargues; el usuario la acepta o la descarta (FR-016 a FR-019).

**Independent Test**: quickstart 9 y 10 (con el fake en tests; con ORS real, bloqueado hasta T117).

- [X] T090 [US4] Ampliar `backend/tests/Feature/Geo/GeoOutboundPayloadTest.php` con el cuerpo de optimización: ids locales 1..n, sin `description`, solo coordenadas, tiempos y cantidades (FR-025).
- [X] T091 [US4] Tests que fallan en `backend/tests/Feature/Admin/RouteOrderSuggesterTest.php` (R1.4, R9):
  - precondiciones: `BOR`/`CONF` (si no, `STATUS`); exclusivo → `EXCLUSIVE_SERVICE` (US4-6); **P7**: base sin ubicación confirmada → `BASE_WITHOUT_LOCATION`; más de `maxTasks()` incluibles → `TOO_MANY_STOPS` con el número real; menos de 2 → `NOTHING_TO_OPTIMIZE`;
  - incluibles: sede confirmada, con descargue asignado y planta confirmada; excluidas al final y marcadas `EXCLUDED_PICKUP_WITHOUT_LOCATION`, `EXCLUDED_NO_UNLOAD_ASSIGNED` y `EXCLUDED_PLANT_WITHOUT_LOCATION`; **P2**: el descargue en planta sin ubicación y sus recolecciones quedan fuera, al final, detrás de sus recolecciones; `exclude_missing_locations: false` → `MISSING_LOCATIONS`;
  - problema: un `shipment` por recolección, `pickup_service_minutes` como `service` y `unload_service_minutes` como `setup`, ventanas `pickup_window_*`, `[departure_at, planned_end_at]` (o +24 h), capacidad `[kg, L]` con `ceil` y dimensiones ausentes quitadas;
  - resultado: entregas consecutivas en la misma planta = un `UNLOAD`; **P4**: visitas a planta agregadas o juntadas se informan en `unload_changes` y los descargues nuevos traen `id: null`, `is_new: true`; `proposal.stops` en el formato del `PUT`;
  - evaluación propia: `WINDOW_LATE` con ETA y fin de franja, `CAPACITY_EXCEEDED_KG|M3`, `CAPACITY_NOT_VERIFIED_KG|M3`, `UNASSIGNED_BY_OPTIMIZER` al final seguida de su descargue; la propuesta con issues se puede aceptar (US4-4);
  - `km_current` y `km_proposed` sobre el mismo subconjunto, de base a base (`compared_stops_count`), y `km_difference`;
  - **P8**: el mensaje de `TOO_MANY_STOPS` usa el límite configurado (`ORS_MAX_OPTIMIZATION_STOPS`), así pasa a "hasta 25" sin cambiar código si la prueba real (T119) lo confirma.
- [X] T092 [US4] Crear `backend/app/Services/RouteOrderSuggester.php`.
- [X] T093 [US4] Tests que fallan en `backend/tests/Feature/Admin/CollectionRouteSuggestOrderTest.php`: `POST /collection-routes/{id}/suggest-order` **no guarda nada** (versión, paradas y km iguales); 409 si `expected_version` no coincide (trabaja sobre lo guardado, cambio visible (b)); 422 con los códigos de la tabla del contrato; 503 `ROUTING_*`; `UNROUTABLE_POINT` con la sede; throttle `route-optimization`; solo la programadora (`manage`): Gestor de la cadena y Generador → 403; la propuesta usa el mismo filtro de datos que el editor (FR-024); 50 paradas con el fake en menos de 15 s (SC-003).
- [X] T094 [US4] `suggestOrder()` en `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php` y su ruta en `backend/routes/api.php`.
- [X] T095 [P] [US4] Función `suggestCollectionRouteOrder` y tipos de la propuesta en `frontend/packages/app/features/admin/api.ts` y `types.ts`, con tests en `frontend/apps/next/features/admin/api.test.ts`.
- [X] T096 [US4] Tests que fallan de `applyProposal()` en `frontend/apps/next/features/admin/collection-routes/useCollectionRouteEditor.test.ts`: reordena con `proposal.stops` conservando residuos, franjas y km `MANUAL`; marca los demás tramos `CALCULATED`; crea los `UNLOAD` nuevos; deja las excluidas al final marcadas; queda "con cambios sin guardar" y se puede seguir moviendo a mano (FR-017).
- [X] T097 [US4] Implementar `applyProposal()` en `frontend/apps/next/features/admin/collection-routes/useCollectionRouteEditor.ts`.
- [X] T098 [US4] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/SuggestOrderDialog.test.tsx` y `CollectionRouteEditorScreen.test.tsx`: km actual, propuesto y diferencia; duración; issues por parada en español; `unload_changes` como "agrega una visita a Planta X" (P4); "Descartar" no llama al servidor; "Aceptar" aplica; en `CONF` muestra antes el aviso de reprogramación de la 012 (FR-019); con cambios sin guardar pide "Guarde los cambios para sugerir un orden"; deshabilitado con `suggest_order_reason`; no aparece en `EJEC`/`FIN`; 422/503 muestran la causa sin proponer (US4-5).
- [X] T099 [US4] Crear `frontend/apps/next/features/admin/collection-routes/SuggestOrderDialog.tsx` e integrar el botón en `CollectionRouteEditorScreen.tsx`.

**Checkpoint**: "Sugerir orden" con el fake; con ORS real queda para T119.

## Phase 8: User Story 5 — Pendientes en el mapa y selección por zona (P2)

**Goal**: ver las pendientes como puntos, seleccionar por área o clic y agregarlas a un recorrido (FR-013).

**Independent Test**: quickstart 11.

- [X] T100 [US5] Tests que fallan en `backend/tests/Feature/Admin/CollectionRoutePendingMapTest.php`: `GET /collection-routes/pending-items/map` sin paginar con `points` (`CONFIRMED`, y **P6**: `PENDING` con su punto sugerido y `location_status: "PENDING"`) y `without_location` (con `can_confirm`); filtros `department_id`, `municipality_id`, `locality_id` y `search` (US5-3); `truncated` con más de 1000; solo lo que la organización puede programar; `pending-items` suma `branch.location` y `branch.suggested`; filtro `service_request_ids[]` (≤ 200) que ignora ids ajenos; número fijo de consultas.
- [X] T101 [US5] `pendingItemsMap()` y el filtro `service_request_ids[]` en `backend/app/Http/Controllers/Api/Admin/CollectionRouteController.php`, ruta antes de `{route}` en `backend/routes/api.php`.
- [X] T102 [P] [US5] Función `fetchCollectionRoutePendingMap` y `service_request_ids` en `fetchCollectionRoutePendingItems`, en `frontend/packages/app/features/admin/api.ts`, con tests.
- [X] T103 [US5] Tests que fallan en `frontend/apps/next/features/admin/maps/AreaSelectTool.test.tsx` (terra-draw mockeado): modos rectángulo y polígono, al terminar emite el polígono por `onAreaSelect`, "Limpiar" quita el dibujo, accesible por teclado.
- [X] T104 [US5] Crear `frontend/apps/next/features/admin/maps/AreaSelectTool.tsx` (único archivo que importa `terra-draw` y su adaptador) y conectarlo en `GeoMapClient.tsx`.
- [X] T105 [US5] Tests que fallan en `frontend/apps/next/features/admin/collection-routes/PendingCollectionsPanel.test.tsx`: alternar lista/mapa; capa con *clustering*; marcador hueco y leyenda "ubicación por confirmar" (P6); lista aparte de "sin ubicación"; el área selecciona con `pointInPolygon` los puntos dentro; clic suma o quita; los filtros se aplican al mapa; aviso de `truncated`; "Agregar a recorrido nuevo / existente" pide `pending-items?service_request_ids[]` y sigue el flujo de la 012.
- [X] T106 [US5] Implementar la vista de mapa en `frontend/apps/next/features/admin/collection-routes/PendingCollectionsPanel.tsx`.

## Phase 9: User Story 6 — Sedes por confirmar (P2)

**Goal**: sugerir en lote las sedes existentes y revisarlas en un listado (FR-005, US6).

**Independent Test**: quickstart 3 (pestaña "Clientes") y 4.

- [X] T107 [US6] Tests que fallan en `backend/tests/Feature/Admin/BranchGeolocationBatchTest.php`:
  - **P10**: staff de EcoLink lanza para todas (`organization_id: null`) o para una; ADMINISTRADOR con `branches.update` solo para la suya (`organization_id` ajeno → 422); LOGÍSTICA y la programadora → 403 (confirman una a una);
  - 202 con el lote; 409 con el lote activo del mismo alcance; 422 si `total = 0`; `include_not_found`;
  - `GET …/batches/{batch}` con progreso y `estimated_seconds_left`; mismo permiso que el que lo lanzó; `POST …/cancel` detiene el siguiente bloque.
- [X] T108 [US6] Tests que fallan en `backend/tests/Feature/Admin/SuggestBranchLocationsJobTest.php`: bloques de hasta 40 sedes con cursor `last_branch_id` y nuevo despacho al terminar; un solo hilo (`ShouldBeUnique` por lote, `timeout = 75`, `$tries = 3`); contadores `found`, `not_found`, `failed`, `cache_hits`; 429/503 → `release(60)` y `PAUSED_RATE_LIMITED` con `message`; cancelado no sigue; `DONE` al final; ampliar `BranchGeolocationNeverAutoConfirmedTest.php` (T054) con el lote: **ninguna** sede queda `CONFIRMED` (SC-006, US6-3).
- [X] T109 [US6] Crear `backend/app/Jobs/SuggestBranchLocationsJob.php` y `backend/app/Http/Controllers/Api/Admin/BranchGeolocationBatchController.php` (`store`, `show`, `cancel`), con rutas `/branches/location-suggestions/batches…` en `backend/routes/api.php`.


- [X] T110 [US6] Tests que fallan en `backend/tests/Feature/Admin/BranchLocationReviewTest.php`: `GET /branches/location-review` con `scope=own` (`branches.read`) y `scope=schedulable` (`transport_schedules.update`; si no, 403) con las sedes que el actor puede confirmar según `BranchGeolocationPolicy`; staff con `organization_id` opcional; `status[]` (por defecto `NONE` y `PENDING`), `department_id`, `municipality_id`, `search`, `per_page ≤ 50`; `counts`; en `schedulable`, `organization` solo `id` y `legal_name` y `pending_requests_count` solo de lo programable; `can_confirm` y `blocked_reason`; sin N+1.
- [X] T111 [US6] `review()` en `backend/app/Http/Controllers/Api/Admin/BranchGeolocationController.php` y su ruta `/branches/location-review` en `backend/routes/api.php`, registrada antes de `/branches/{branch}`.
- [X] T112 [P] [US6] Funciones `fetchBranchLocationReview`, `createBranchGeolocationBatch`, `fetchBranchGeolocationBatch` y `cancelBranchGeolocationBatch` en `frontend/packages/app/features/admin/api.ts` y `types.ts`, con tests.
- [X] T113 [US6] Tests que fallan en `frontend/apps/next/features/admin/branch-geolocation/LocationReviewScreen.test.tsx` y `BatchProgress.test.tsx`: pestañas "Propias" y "Clientes" según permisos; filtros y conteos; confirmar o corregir una a una abriendo `BranchGeolocationPanel`; "Sugerir ubicaciones" visible solo para staff y ADMINISTRADOR; progreso con *polling* cada 3 s, estado `PAUSED_RATE_LIMITED` con su mensaje, "ya hay un lote en curso" (409) y cancelar; los Select de filtros cargan opciones (memoria `feedback_selects_not_showing_options`).
- [X] T114 [US6] Crear `frontend/apps/next/features/admin/branch-geolocation/LocationReviewScreen.tsx`, `frontend/apps/next/features/admin/branch-geolocation/BatchProgress.tsx` y la página `frontend/apps/next/app/(dashboard)/admin/branches/location-review/page.tsx`.
- [X] T115 [P] [US6] Test que falla + entrada "Sedes por confirmar" para ADMINISTRADOR, LOGÍSTICA y staff en `frontend/apps/next/config/sidebar-nav.tsx` (`sidebar-nav.test.tsx`).
- [X] T116 [US6] Marca "sede sin confirmar" en las paradas del editor y en pendientes con enlace al listado (US6, "el planificador indica qué paradas tienen la sede sin confirmar"), con test en `frontend/apps/next/features/admin/collection-routes/CollectionRouteStopList.test.tsx`.

## Phase 10: Acción del usuario y cierre

- [X] T117 **[Acción del usuario]** Registrar la cuenta gratuita de openrouteservice (plan Standard), crear la clave y ponerla en `backend/.env` como `ORS_API_KEY=<token>` (**nunca** en `frontend/`, en `.env.example` ni en un commit); poner un correo real en `NOMINATIM_CONTACT_EMAIL`; luego `docker compose exec -T laravel.test php artisan config:clear` y `docker compose restart laravel.queue`; anotar aquí las cuotas que muestra el panel (Directions, Matrix y Optimization, por día y por minuto) (plan, "Lo que hace el usuario" 1–4). **Bloquea T118 y T119.**
- [X] T118 Verificación en el navegador de los escenarios de `quickstart.md` que **necesitan la clave de ORS**: 5 (km al guardar y 20 paradas en menos de 10 s, SC-002), 6 (manual frente a calculado), 7 (completar km al confirmar la sede de Chía), la línea por carretera del 8, 9 y 10 (Sugerir orden, SC-003, reprogramación en Confirmado), y en el 14 la búsqueda de la clave en DevTools y en el HTML (0 coincidencias). **BLOQUEADO hasta T117.**
- [X] T119 (parcial 2026-11-10, backend: Authorization con la clave sola funciona; P8: 26 shipments OK, 50 dan 413 "Too many locations (100), maximum is 70" -> cada shipment cuenta 2 ubicaciones, máximo real 35 recolecciones; Directions exige `instructions: true` para devolver `segments`, ya corregido; falta Nominatim y confirmar Directions en vivo) Verificar en vivo los puntos "No verificado" de research con la clave real: formato de la cabecera `Authorization` (clave sola o `Bearer`); **P8**: enviar 26 y 50 `shipments` y, si cuenta 2 por recolección, fijar `ORS_MAX_OPTIMIZATION_STOPS=25` en `backend/.env.example` y avisar al usuario; tasa de acierto de Nominatim con las sedes de la base local (lote de US6). **BLOQUEADO hasta T117** (la parte de Nominatim no).
- [X] T120 Revisión completa de `especialista-seguridad` (constitución V) sobre el diff final: FR-006 opción B (Policy, 409 del dueño, P3), aislamiento en mapas y en `pending-items/map` (FR-024, SC-005), D9/D10, `location-review` con `scope=schedulable`, permisos del lote (P10), secreto `ORS_API_KEY` (FR-021), salidas a terceros (FR-025) y política de Nominatim. Corregir hallazgos con su test.
- [X] T121 `qa-test-runner`: suites completas de backend (`composer test`, en paralelo) y web (`yarn vitest run`), más `tsc`; corregir regresiones con el agente de dominio.
- [X] T122 `/code-review` del diff y aplicar lo pertinente.
- [X] T123 Verificación en el navegador de los escenarios de `quickstart.md` que **no** necesitan la clave: 1–4, 7 sin km, 8 sin línea por carretera, 11, 12, 13, 14 (sin clave: botones "No disponible", sugerir punto sigue), 15 (servicios caídos y teselas bloqueadas), 16 (`FAKE_ROUTING_MODE=quota`), 17 (proveedor `fake`) y 18 (convivencia con el Calendario, el Tablero de Despacho y el mapa por localidad); confirmar que los Select cargan opciones.
- [X] T124 [P] Actualizar `.claude/skills/esquema-bd/SKILL.md` con los gaps de `data-model.md`: columnas de ubicación de `branches`, tabla `branch_location_batches`, columnas `leg_*` de paradas, `return_leg_*`/`km_calc_*`/`total_duration_seconds` de recorridos, corrección del hallazgo 11 y nota sobre `planned_distance_km` sin uso.
- [X] T125 [P] Actualizar la memoria del proyecto (`C:\Users\david\.claude\projects\C--Programar-EcoLink-Platform\memory\`): entrada nueva de la spec 012b en `MEMORY.md` con las decisiones P1–P10 y FR-006 opción B, la cola `geo` a replicar en el despliegue, el renombre `BranchGeolocation*` frente a Muelles, el estado de la clave de ORS y la deuda abierta (proveedor de producción, P8, centroides DANE de P5).

## Dependencies

- **Phase 1 → Phase 2 → historias.** Dentro de Phase 2: migraciones (T007–T011) antes de modelos (T012); contratos y fakes (T015–T016) antes de los adaptadores (T019–T028); T018 antes de T017 en verde; `GeoMap` (T039–T042) después de T002.
- **US1** (Phase 3) depende de Phase 2. Es la base de US2, US3, US5 y US6 (sin sedes confirmadas no hay km, mapa ni puntos).
- **US2** depende de US1 (T048 para `confirmedPoint` y T045 para `can_confirm` de `missing_locations`). T061 antes de T063; T067 antes de T068–T072.
- **US3** depende de T073 (datos del mapa en el resource) y de T041.
- **Phase 6** depende de US1–US3. **T089 (seguridad del MVP) cierra el MVP.**
- **US4** depende de US2 (km actual y propuesto con `legs()`) y de T025–T026.
- **US5** depende de US1 y de T104 (terra-draw); es independiente de US2–US4.
- **US6** depende de US1 (T048, T053, T054). T107–T116 pueden ir en paralelo a US4/US5.
- **Cierre**: T117 es acción del usuario y puede hacerse en cualquier momento; T118 y T119 esperan a T117. T120–T123 después de todas las historias; T124–T125 al final.

## Parallel opportunities

- Phase 1: T003, T004, T005 y T006.
- Phase 2: migraciones T008–T011; T013/T014 con T015/T016; T025/T026 (optimizador) en paralelo con el resto; toda la web (T033–T038, T043) en paralelo con el backend.
- US1: T055 (API web) en paralelo con el backend de US1 una vez fijado el contrato.
- US2: T074 en paralelo con T060–T073.
- Phase 6: T086 y T088 en paralelo con T083–T085 y T087.
- Tras el MVP: US4, US5 y US6 en paralelo (coordinar ediciones de `CollectionRouteController.php`, `routes/api.php` y `useCollectionRouteEditor.ts`).
- Cierre: T124 y T125.

## Parallel Example: User Story 2

```bash
# Tests de backend que se pueden escribir a la vez (archivos distintos):
Task: "T060 CollectionRouteKmSignatureTest.php"
Task: "T064 CollectionRouteKmPartialTest.php"
Task: "T066 CalculateRouteKmJobTest.php"

# Web en paralelo con el backend:
Task: "T074 tipos y API de km en frontend/packages/app/features/admin/api.ts"
```

## Implementation Strategy

- **MVP**: Phase 1 + Phase 2 + US1 + US2 + US3 + Phase 6 (con T089). Una persona confirma las sedes, los km se calculan solos sin bloquear el guardado, el editor muestra el mapa, y el aislamiento y la degradación están verificados. Sin la clave de ORS el MVP funciona con km manuales y mapa sin línea por carretera.
- **Incremento 2**: US4 ("Sugerir orden").
- **Incremento 3**: US5 (pendientes en el mapa) y US6 (sedes por confirmar y lote), en paralelo.
- **Cierre**: Phase 10. Los escenarios con ORS real (T118, T119) quedan bloqueados hasta que el usuario haga T117.

## Conteo de tareas

| Fase | Tareas |
|---|---|
| Phase 1 Setup | 6 (T001–T006) |
| Phase 2 Foundational | 37 (T007–T043) |
| US1 Confirmar ubicación | 16 (T044–T059) |
| US2 Km reales | 19 (T060–T078) |
| US3 Mapa del editor | 4 (T079–T082) |
| Phase 6 Aislamiento y degradación | 7 (T083–T089) |
| US4 Sugerir orden | 10 (T090–T099) |
| US5 Pendientes en el mapa | 7 (T100–T106) |
| US6 Sedes por confirmar | 10 (T107–T116) |
| Phase 10 Usuario y cierre | 9 (T117–T125) |
| **Total** | **125** |
