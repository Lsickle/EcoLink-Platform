# Research: Spec 012b — Mapa, coordenadas de sedes, km reales y "Sugerir orden"

Verificado sobre el código, la configuración local y la documentación oficial el 2026-11-09. Las decisiones del usuario de `spec.md` (1 a 7 y FR-006 opción B) no se reabren. Los puntos que requieren una decisión del usuario están en `plan.md`, sección "Para el usuario".

## Línea base verificada

- **`branches` no tiene coordenadas.** La migración real (`2026_07_14_000009_create_branches_table.php`) y las posteriores (`2026_08_09_*`, `2026_11_02_000001`) no tienen `latitude`/`longitude`. `esquema-bd` sí documenta `branches.latitude DECIMAL(10,7)` y `longitude DECIMAL(10,7)` (y lo mismo en `addresses`, RN-BRA-022, tabla que no existe en las migraciones). Se adoptan esos nombres y ese tipo. Hallazgo 11 de `esquema-bd`: "Sin soporte de rutas/mapas (CU-060, post-MVP): solo `branches.latitude/longitude`".
- **`municipalities` no tiene coordenadas** (`2026_07_14_000005`: `department_id`, `codigo_dane`, `name`). FR-007 ("a más de 50 km del municipio") y US1-3 ("mapa centrado en el municipio") necesitan un punto de referencia del municipio (R6.4).
- **Km actuales** (spec 012, R12): `transport_route_stops.leg_km decimal(10,2)` y `transport_routes.return_leg_km`, `total_km` y `km_is_partial`, todos escritos a mano y enviados en el `PUT` (`CollectionRouteEditor::validateStructure()` `stops.*.leg_km`; `persistStops()` los guarda tal cual). `CollectionRouteLoadCalculator::calculate()` suma los tramos y marca `km_is_partial` si alguno es NULL. **No incluye el regreso en el criterio de "parcial"**: hoy un regreso vacío no hace parcial el total. FR-011 pide que sí cuente cuando la base tiene coordenada (R5).
- **`refreshTotals()` sube la versión** (`bumpVersion`) y fija `updated_by`. Toda escritura de la 012 pasa por `lockAndCheckVersion()` (`lockForUpdate` + `expected_version`, 409 con `CollectionRouteVersionConflict`).
- **Colas**: `QUEUE_CONNECTION=database` en `.env` y `.env.example`; `CACHE_STORE=database`. Hay un servicio `redis` en `compose.yaml`, pero no se usa como cache ni como cola. El contenedor `laravel.queue` corre `php artisan queue:work --tries=3 --backoff=3`; `retry_after` de la conexión `database` es 90 s. No existe `app/Jobs/`: hoy solo van en cola las notificaciones (`ShouldQueue`). `config/cache.php` no tiene clave `limiter`, así que el `RateLimiter` usa la cache por defecto (database).
- **HTTP saliente**: ningún código usa `Http::` todavía. `config/services.php` solo tiene `postmark`, `resend`, `ses` y `slack`.
- **Permisos**: LOGÍSTICA tiene `transport_schedules.read/create/update/cancel`, `branches.read` y `geography.read` (commit 98ebf8e), pero **no `branches.update`**. ADMINISTRADOR tiene `branches.read/create/update`. `BranchPolicy::update()` = `branches.update` + `Branch::isAccessibleBy()` (misma organización o staff).
- **Lo que llega hoy al navegador**:
  - en `CollectionRouteResource`: el nombre, la dirección y la localidad de la sede de cada recolección; el nombre y la organización de la planta, y el nombre de la base;
  - en `CollectionRouteReadOnlyView`: el nombre y la dirección de las recolecciones y plantas visibles para el Gestor de la cadena;
  - en `pending-items`: el nombre, la dirección, el municipio y la localidad de la sede, paginado de a 25.
- **Frontend**: Next `^16.1.0`, React `^19.1.0`, `@dnd-kit` exacto (spec 012). No hay ninguna biblioteca de mapas en `frontend/apps/next/package.json`. Sedes: `features/admin/CreateBranchForm.tsx`, `BranchFormSections.tsx` y `BranchDetailScreen.tsx` (no hay carpeta `branches/`). Editor: `features/admin/collection-routes/` (`useCollectionRouteEditor.ts` con `moveStop`, `computeKm`, `toStopPayloads`; `CollectionRouteStopList.tsx`; `PendingCollectionsPanel.tsx`; `CollectionRouteReadOnlyView.tsx`).

## Documentación externa consultada (2026-11-09)

| Servicio | Fuente | Datos usados |
|---|---|---|
| openrouteservice: límites | https://giscience.github.io/openrouteservice/hosted-api-restrictions (redirige desde https://openrouteservice.org/restrictions/) | Directions: 50 waypoints y 6.000 km por consulta. Matrix: 3.500 celdas por consulta (p. ej. 50×50). Optimization: "Routes 50" y "Vehicles 3". |
| openrouteservice: cuotas del plan Standard (gratuito) | https://openrouteservice.org/plans/ (redirige a `account.heigit.org`, que no se pudo abrir desde aquí); citado en resultados de búsqueda y en el FAQ https://giscience.github.io/openrouteservice/frequently-asked-questions | Directions 2.000 al día y 40 por minuto; Matrix 500 al día y 40 por minuto; Optimization 2.500 al día y 60 por minuto (la página tiene una fila duplicada confusa). La cuota diaria es una ventana móvil de 24 h. **No verificado en la fuente primaria**: confirmarlo en el panel de la cuenta al registrarla. |
| openrouteservice: Directions | https://giscience.github.io/openrouteservice/api-reference/endpoints/directions/requests-and-return-types | `POST /v2/directions/{profile}/json`; respuesta `routes[].summary` y `routes[].segments[]` (uno por par de waypoints) con `distance` en metros y `duration` en segundos; `geometry` en polyline de Google (precisión 5). |
| openrouteservice: Optimization | https://giscience.github.io/openrouteservice/api-reference/endpoints/optimization/ y el playground https://openrouteservice.org/dev/#/api-docs/optimization | Es una instancia de VROOM, solo en la API pública: **no está disponible en un openrouteservice autoalojado**. Cuerpo y respuesta = API de VROOM. |
| VROOM API | https://github.com/VROOM-Project/vroom/blob/master/docs/API.md | Detalle en R1.4. |
| Nominatim: política de uso | https://operations.osmfoundation.org/policies/nominatim/ | Máximo 1 consulta por segundo **sumando todos los usuarios** de la aplicación. User-Agent o Referer que identifique la aplicación (no el de la librería HTTP). Cachear los resultados. Geocodificación masiva desaconsejada; se admiten tareas puntuales pequeñas en un solo hilo y una sola máquina. Los scripts periódicos o de más de un día quedan en 4 por minuto. Prohibidos el autocompletado y las consultas sistemáticas (rejillas, listas completas). Atribución visible; datos bajo ODbL. |
| OpenFreeMap | https://openfreemap.org/quick_start/ | Estilos `https://tiles.openfreemap.org/styles/liberty`, `bright` y `positron`, sin clave. La atribución que muestra el ejemplo es "OpenFreeMap © OpenMapTiles Data from OpenStreetMap". |

## R1. Adaptadores intercambiables (FR-020, FR-021, SC-007)

### R1.1 Interfaces del backend (`app/Services/Geo/Contracts/`)

- **Decisión**: tres contratos, con tipos de valor propios (DTO `readonly`) y sin tipos del proveedor:

  ```php
  interface Geocoder {
      /** @return list<GeocodeCandidate> ordenados por relevancia; [] = sin resultado */
      public function search(GeocodeQuery $query): array;   // address, municipality, department, country = 'Colombia'
      public function providerKey(): string;                  // 'nominatim', 'fake', …
  }

  interface RoutingService {
      /** Tramos consecutivos de una ruta ordenada (n puntos → n-1 tramos). */
      public function legs(array $points): RouteLegsResult;   // list<GeoPoint>; RouteLeg{distance_m, duration_s, geometry_polyline5|null}
      /** Matriz de distancias y duraciones (para un optimizador que no calcule la suya). */
      public function matrix(array $points): DistanceMatrix;
      public function providerKey(): string;                  // 'ors', 'fake', …
      public function profileKey(): string;                   // 'driving-hgv'
  }

  interface RouteOptimizer {
      public function optimize(OptimizationProblem $problem): OptimizationResult;
      public function maxTasks(): int;                        // 50 en ORS gratuito
  }
  ```

  - Errores normalizados (`App\Services\Geo\Exceptions`): `GeoServiceUnavailable` (caída, timeout o 5xx), `GeoQuotaExceeded` (429, o 403 por cuota), `GeoNotConfigured` (falta la clave), `GeoRequestRejected` (4xx de entrada, p. ej. un punto que no se puede ubicar en la red vial). El controlador las traduce a 503 o 422 (R8). Ninguna pantalla ve un error del proveedor.
  - `GeoPoint` = `latitude` y `longitude` en decimal. El adaptador invierte a `[lng, lat]` para ORS y VROOM.
  - La geometría se guarda en un formato canónico, **polyline precisión 5**. Un proveedor que entregue otro formato (GeoJSON, polyline6) lo convierte en su adaptador, así los datos guardados no cambian al cambiar de proveedor (SC-007).
- **Implementaciones** (`app/Services/Geo/`):
  - `NominatimGeocoder` (R1.3);
  - `OpenRouteServiceRouting`: `legs()` usa Directions; `matrix()` usa Matrix;
  - `OpenRouteServiceOptimizer`: usa Optimization (VROOM);
  - `FakeGeocoder`, `FakeRoutingService` y `FakeRouteOptimizer`, deterministas y configurables desde el test. Por ejemplo, `FakeRoutingService` calcula la distancia haversine × 1,3 y una velocidad de 30 km/h, y puede simular `unavailable` o `quota`. Son el "proveedor de prueba simulado" de SC-007 y los usan todos los tests Pest: ningún test sale a internet;
  - `NullRoutingService` y `NullRouteOptimizer`: se usan cuando no hay clave y lanzan `GeoNotConfigured` (R10).
- **Selección por configuración** (`config/services.php` + `.env`), con *bindings* en `AppServiceProvider` (`$this->app->bind(Geocoder::class, fn () => match (config('services.geo.geocoder')) {...})`):

  ```php
  'geo' => [
      'geocoder' => env('GEOCODER_PROVIDER', 'nominatim'),   // nominatim | fake
      'routing'  => env('ROUTING_PROVIDER', 'ors'),          // ors | fake
      'optimizer'=> env('ROUTE_OPTIMIZER_PROVIDER', 'ors'),  // ors | fake
      'pickup_service_minutes' => (int) env('ROUTE_PICKUP_SERVICE_MINUTES', 20),
      'unload_service_minutes' => (int) env('ROUTE_UNLOAD_SERVICE_MINUTES', 20),
  ],
  'nominatim' => [
      'base_url' => env('NOMINATIM_BASE_URL', 'https://nominatim.openstreetmap.org'),
      'user_agent' => env('NOMINATIM_USER_AGENT', 'EcoLink360/1.0'),
      'email' => env('NOMINATIM_CONTACT_EMAIL'),               // parámetro `email` que pide la política
      'min_interval_ms' => (int) env('NOMINATIM_MIN_INTERVAL_MS', 1100),
      'timeout' => (int) env('NOMINATIM_TIMEOUT', 5),
  ],
  'ors' => [
      'base_url' => env('ORS_BASE_URL', 'https://api.heigit.org/openrouteservice'),      // M2 (a): api.openrouteservice.org deprecado
      'optimization_base_url' => env('ORS_OPTIMIZATION_BASE_URL', 'https://api.heigit.org/vroom/v0'), // VROOM; verificado 2026-11-10 (200)
      'api_key' => env('ORS_API_KEY'),
      'profile' => env('ORS_PROFILE', 'driving-hgv'),
      'directions_timeout' => (int) env('ORS_DIRECTIONS_TIMEOUT', 8),
      'optimization_timeout' => (int) env('ORS_OPTIMIZATION_TIMEOUT', 12),
      'max_waypoints' => (int) env('ORS_MAX_WAYPOINTS', 50),
      'max_optimization_stops' => (int) env('ORS_MAX_OPTIMIZATION_STOPS', 50),
  ],
  ```

  En `phpunit.xml`: `GEOCODER_PROVIDER=fake`, `ROUTING_PROVIDER=fake` y `ROUTE_OPTIMIZER_PROVIDER=fake`.
- **Por qué**: FR-020 y SC-007 piden cambiar de proveedor sin tocar pantallas ni datos. Con interfaces propias, los controladores, los jobs y el front no conocen el proveedor; los datos guardados (coordenadas confirmadas, km, duración, polyline5) son neutrales. El proveedor que generó cada dato queda en una columna `*_provider` solo para auditoría. Es el patrón *ports & adapters* que Laravel resuelve de forma natural con el contenedor.
- **Alternativas rechazadas**:
  - Llamar a ORS y Nominatim directo desde los servicios: cambiar de proveedor obligaría a tocar cada llamada.
  - Un SDK de terceros (p. ej. `geocoder-php`): agrega una dependencia de Composer para dos llamadas HTTP; además, `geocoder-php` no cubre ruteo ni optimización.
  - Guardar la respuesta cruda del proveedor: ataría los datos al formato del proveedor.

### R1.2 openrouteservice: endpoints y formato

- **Autenticación**: cabecera `Authorization: <ORS_API_KEY>`, siempre desde el servidor (FR-021). Lo confirma el playground; se vuelve a comprobar con la clave real (ver "No verificado").
- **`legs()`** usa `POST {base}/v2/directions/driving-hgv/json` con `{"coordinates": [[lng,lat], …], "units": "m", "geometry": true, "instructions": false}`. Toma `routes[0].segments[i].distance/duration` (un segmento por tramo) y `routes[0].geometry` (polyline5 de todo el recorrido). El adaptador **corta la geometría por tramo** con `routes[0].way_points` (índices de los waypoints en la línea) y la vuelve a codificar por tramo, para guardar la línea de cada tramo junto a su km (R5).
  - Hay un máximo de 50 waypoints por consulta. Con más puntos, el adaptador parte la lista en bloques de 50 que se solapan en un punto (`p0..p49`, `p49..p98`, …). Un recorrido de 150 paradas, más la base y el regreso, son 152 puntos, es decir, 4 consultas.
  - **No se usa `GET`**, porque no admite las opciones avanzadas.
- **`matrix()`** usa `POST {base}/v2/matrix/driving-hgv` con `{"locations": [[lng,lat],…], "metrics": ["distance","duration"], "units": "m"}`. Admite hasta 3.500 celdas (50×50). Se define e implementa porque el usuario la pidió y porque un optimizador de producción la necesitará: VROOM autoalojado no trae ruteo propio y el *optimization* de ORS no existe fuera de la API pública. **En esta entrega ninguna pantalla la consume**: ORS Optimization calcula su propia matriz. Ver "Para el usuario" en `plan.md` por si se prefiere no implementarla todavía.
- **`optimize()`** usa `POST {optimization_base_url}/optimization` (`https://api.heigit.org/vroom/v0/optimization`, verificado 2026-11-10) con un cuerpo VROOM: `vehicles[].profile = "driving-hgv"` y `options: {"g": true}`, para que la respuesta traiga `distance` por paso y por ruta (según la API de VROOM, la distancia solo viene con `-g` o con matrices propias).
- **Perfil de camión sin peso ni medidas** (supuesto de la spec): no se envían `options.profile_params.restrictions`.
- **Atribución (FR-023)**: el editor muestra junto a los km "Rutas: © openrouteservice.org by HeiGIT | datos © colaboradores de OpenStreetMap". La atribución la entrega el backend en `routing.attribution`, para que cambie con el proveedor sin tocar la pantalla.

### R1.3 Nominatim: endpoint y política

- Usa `GET {base}/search` con `q="<dirección>, <municipio>, <departamento>, Colombia"`, `countrycodes=co`, `format=jsonv2`, `limit=5`, `addressdetails=0` y `email=<NOMINATIM_CONTACT_EMAIL>`, y la cabecera `User-Agent: EcoLink360/1.0 (+<email>)`.
- Se piden **5 candidatos** para el edge case de dirección ambigua: se muestra el mejor y el usuario puede elegir otro.
- **Solo se envían dirección, municipio y departamento** (FR-025, supuesto de privacidad): nunca el nombre de la sede ni de la organización.
- **Sin autocompletado**: la sugerencia se pide con un botón o al guardar, nunca mientras se escribe, porque la política lo prohíbe.
- **Caché obligatoria**: `Cache::remember("geo:nominatim:".sha256(normalizada), …)` en el store por defecto. Un resultado encontrado se guarda 90 días; "sin resultado", 7 días. La normalización pasa a minúsculas, quita tildes, colapsa espacios y unifica "#", "No." y "N°".
- **Límite**: 1 consulta por segundo para toda la aplicación (R3).
- **Riesgo conocido**: Nominatim resuelve mal la nomenclatura colombiana ("Cra 7 # 72-41"). Se espera una tasa alta de "sin resultado" o de resultados a nivel de calle o barrio. Por eso US1-3 (centrar en el municipio y marcar a mano) es el camino normal, no la excepción. El proveedor de producción (Google o Mapbox) mejora este punto sin cambiar pantallas.
- **Atribución**: el panel de ubicación muestra "Búsqueda: © colaboradores de OpenStreetMap (Nominatim)".

### R1.4 Modelo de "Sugerir orden" en VROOM: `shipments`, no `jobs` con `pickup`/`delivery`

- **Decisión**: cada recolección es un **`shipment`**:
  - `pickup` en la sede del Generador, con `service` igual a la duración de atención (20 min por defecto, R9) y las `time_windows` de la franja;
  - `delivery` en la **planta del descargue asignado hoy** (`unload_stop_id → unload_branch_id`), con `setup` igual a la duración de descargue y `service = 0`;
  - `amount` = carga de esa recolección.
- **Por qué**:
  - En VROOM, un `job` con `pickup` lleva la carga **hasta el final del vehículo** (`end`, la base), no a una planta. Con `jobs` no se puede expresar que cada recolección se descargue en su planta después de recogerse (FR-016).
  - Un `shipment` impone justo eso: precedencia pickup → delivery, en el mismo vehículo, y la carga baja al entregarse. Así se respeta la capacidad a bordo en cada paso, como `CollectionRouteLoadCalculator`.
  - Según la API de VROOM, `setup` se cobra solo al llegar a una ubicación distinta de la anterior. Varias entregas seguidas en la misma planta cuentan **un solo** tiempo de descargue, que es el comportamiento real.
- **Descargues en la propuesta**:
  - Las entregas consecutivas en la misma planta se agrupan en una sola parada `UNLOAD`.
  - Si VROOM visita una planta dos veces (p. ej. para vaciar el camión a mitad de camino por capacidad), la propuesta trae dos descargues en esa planta. La 012 ya lo permite (una UR por planta, SC-006).
  - La propuesta puede tener **más o menos visitas de descargue** que el orden actual, y se informa en `proposal.unload_changes`. Ver "Para el usuario" en `plan.md`.
- **Capacidad multidimensional** (`capacity` del vehículo y `amount` del shipment son enteros):
  - Dimensión 0 = kg redondeado hacia arriba (`ceil`). Dimensión 1 = **litros** (m³ × 1000, `ceil`), para no perder precisión al pasar a enteros.
  - Se usan los valores ya convertidos por `LoadMeasurementService` (`transport_schedule_items.estimated_weight_kg/volume_m3`), sumados por recolección.
  - **Una dimensión que el vehículo no tiene** (sin capacidad en kg o en m³, supuesto S2 de la 012) se quita de **todos** los arreglos. Si el vehículo no tiene ninguna de las dos, no se envían `capacity` ni `amount`.
  - **Una recolección sin dato** en una dimensión (`has_missing_*`) entra con 0 en esa dimensión. La propuesta la marca `CAPACITY_NOT_VERIFIED_KG|M3`: no se pudo verificar, que no es lo mismo que cumplir.
- **Tiempos**:
  - Timestamps UNIX absolutos (VROOM admite valores absolutos).
  - Vehículo: `start` y `end` = coordenadas confirmadas de la base; `time_window` = `[departure_at, planned_end_at]`. Sin `planned_end_at`, el fin es `departure_at + 24 h`.
  - Ventanas de recogida = `transport_schedules.pickup_window_start/end` (FR de franja de la 012). Sin franja, no hay restricción horaria (supuesto de la spec).
- **Lo que no cumple** (US4-4):
  - En modo optimización, VROOM **no reporta violaciones**: los `violations` vienen vacíos y solo se llenan en modo plan. Lo que no puede cumplir lo deja en `unassigned`, sin decir por qué.
  - Para mostrar "qué paradas no cumplen y por qué", el servidor arma el orden final: el de VROOM, más las no asignadas al final, cada una seguida del descargue en su planta. Luego lo **evalúa por su cuenta**:
    - ETA por parada: `legs()` sobre el orden propuesto + `service`/`setup` + espera hasta el inicio de la ventana;
    - carga a bordo: la misma lógica de `CollectionRouteLoadCalculator`.
  - Con eso marca `WINDOW_LATE` (llega después del fin de la franja), `CAPACITY_EXCEEDED_KG|M3` y `UNASSIGNED_BY_OPTIMIZER`.
- **Alternativas rechazadas**:
  - `jobs` con `pickup` (la carga iría hasta la base) o con `delivery` (la carga saldría de la base).
  - Modo plan de VROOM: no lo expone el endpoint de ORS.
  - Una heurística propia (vecino más cercano + 2-opt): reinventa VROOM sin ventanas ni capacidad.
- **Límite**: `maxTasks()` = `ORS_MAX_OPTIMIZATION_STOPS` (50) **recolecciones** por consulta, igual que la spec ("más de 50 paradas"). No se pudo verificar si ORS cuenta cada `shipment` como 1 o como 2 tareas ("Routes 50" en la página de restricciones). Si ORS rechaza el tamaño, la respuesta se traduce a 422 `TOO_MANY_STOPS` con el mismo mensaje. Ver "No verificado".

### R1.5 Estilo del mapa en el frontend (FR-020, FR-015)

- **Decisión**: un único componente cliente `GeoMap` en `frontend/apps/next/features/admin/maps/`, que es el único que importa `maplibre-gl`. Las pantallas le pasan datos neutrales (`markers`, `line`, `selectable`, `onMarkerClick`, `onAreaSelect`), nunca objetos de MapLibre.
- La configuración de estilo vive en `frontend/apps/next/features/admin/maps/mapConfig.ts`, leída de variables públicas:

  ```text
  NEXT_PUBLIC_MAP_STYLE_URL=https://tiles.openfreemap.org/styles/liberty
  NEXT_PUBLIC_MAP_ATTRIBUTION="OpenFreeMap © OpenMapTiles · Datos © colaboradores de OpenStreetMap"
  NEXT_PUBLIC_MAP_DEFAULT_CENTER=-74.0721,4.7110   # Bogotá
  ```

  La URL de estilo no es un secreto: OpenFreeMap no usa clave. Un proveedor con clave pública restringida por dominio, como Mapbox, se configura igual. Una clave privada nunca va en `NEXT_PUBLIC_*` (FR-021).
- **Cambiar de estilo** = cambiar la variable. Cambiar de *motor*, por ejemplo a Google Maps, = otra implementación de `GeoMap` con la misma interfaz de props. Las pantallas no cambian.
- **Degradación**: `GeoMap` escucha el evento `error` del mapa y un *timeout* de carga del estilo (8 s). Si falla, se reemplaza por `MapUnavailableNotice` ("El mapa no está disponible en este momento. Puede seguir trabajando con la lista.") y la lista sigue funcionando (FR-015, US3-4).

## R2. Biblioteca de mapa web

- **Decisión**: **`maplibre-gl@6.16.0` directo**, con un envoltorio propio y delgado (`GeoMap`), cargado solo en el cliente. Selección por área con **`terra-draw@1.38.0`** + **`terra-draw-maplibre-gl-adapter@1.5.0`** (modos rectángulo y polígono).
- **Versiones verificadas en npm el 2026-11-09** (exactas, sin `^`, como `@dnd-kit` en la 012):

  | Paquete | Versión | Publicada | Peer deps | Nota |
  |---|---|---|---|---|
  | `maplibre-gl` | **6.16.0** | 2026-10-25 (15 días) | sin peers de React | 6.17.0 (2026-11-07) tiene menos de 2 semanas. 6.15.0 (2026-10-18) queda de respaldo. La rama 6.x salió el 2026-07-22. |
  | `terra-draw` | **1.38.0** | 2026-10-18 (22 días) | — | 1.39.0 (2026-10-28) tiene menos de 2 semanas. |
  | `terra-draw-maplibre-gl-adapter` | **1.5.0** | 2026-10-06 (34 días) | `terra-draw ^1.0.0`, `maplibre-gl >=4` | Compatible con 6.x según el peer. |

- **Por qué `maplibre-gl` directo y no `react-map-gl`**:
  - **Corrección de stack-advisor (2026-11-09)**: `react-map-gl` SÍ soporta maplibre-gl 6 desde la v8.1.2 (2026-07-29, "Support MapLibre GL JS v6", #2598). Se usa `maplibre-gl` directo con un envoltorio propio `GeoMap` para tener control de la API imperativa y menos dependencias, no por incompatibilidad.
  - Lo que se necesita es poco: marcadores numerados, una línea GeoJSON, `fitBounds`, clic en marcador y dibujo de un área. Un envoltorio propio de unas 150 líneas con `useEffect` y `useRef` lo cubre.
  - El envoltorio hace falta igual, como frontera del adaptador (R1.5).
  - Hay una dependencia menos que mantener.
- **Alternativa válida, si `stack-advisor` la prefiere**: `react-map-gl@8.1.3` + `maplibre-gl@5.24.0`, una pareja con más uso. Se puede cambiar dentro de `GeoMap` sin tocar pantallas.
- **Worker de maplibre v6 (stack-advisor, 2026-11-09)**: la v6 solo se distribuye como ESM y exige configurar el worker en el componente cliente: `setWorkerUrl(new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).toString())`. Plan B si Turbopack falla: copiar el worker a `public/`. Requiere WebGL2. CSS: `import 'maplibre-gl/dist/maplibre-gl.css'` en `GeoMapClient`. Tests: `vi.mock('maplibre-gl')` (jsdom no tiene WebGL2). Para filtrar los puntos dentro del área se usa la función propia de punto en polígono (ver abajo), no `geoContains` de d3-geo, que invierte los anillos antihorarios.
- **Por qué `terra-draw`**:
  - Está mantenida (release cada 1 o 2 semanas en 2026).
  - Tiene adaptador oficial para MapLibre, con modos `rectangle` y `polygon`, y soporta táctil y teclado.
  - `@mapbox/mapbox-gl-draw` está pensada para Mapbox. `maplibre-gl-draw` lleva sin publicar desde 2023-07.
  - **Alternativa sin dependencia**: un rectángulo propio con eventos de mouse (shift + arrastre). Cubre US5 solo con rectángulos y no funciona bien en táctil. Queda como plan B si el usuario no aprueba `terra-draw`.
- **Punto en polígono**: función propia (*ray casting*, unas 15 líneas, con test en Vitest), sin `@turf/*`.
- **Decodificar polyline5**: función propia (unas 20 líneas, con test), sin `@mapbox/polyline`, que no publica desde 2023.
- **SSR en Next 16**:
  - `maplibre-gl` toca `window` y WebGL al importarse. `GeoMap` se declara con `'use client'` y se carga con `next/dynamic(() => import('./GeoMapClient'), { ssr: false, loading: MapSkeleton })` desde los componentes cliente que lo usan.
  - El CSS (`maplibre-gl/dist/maplibre-gl.css`) se importa dentro de `GeoMapClient`.
  - Los tests de Vitest y jsdom (sin WebGL) mockean `GeoMapClient` con `vi.mock`. Lo que se prueba es la sincronización lista ↔ mapa vía props y callbacks, no el render del mapa.
- **Constitución**: son **tres dependencias nuevas**. Antes de agregarlas a `frontend/apps/next/package.json`, `stack-advisor` verifica vigencia, mantenimiento, compatibilidad con React 19 y Next 16 y licencias (`maplibre-gl` BSD-3; `terra-draw` y su adaptador MIT), y **el usuario las aprueba** (ver `plan.md`).

## R3. Límite de 1 consulta por segundo de Nominatim

- **Decisión**: un **throttle global con candado en cache** (`GeocoderThrottle`) que envuelve **toda** llamada a `NominatimGeocoder::search()`: la sugerencia individual, la de lote y la del municipio. El lote corre en **un job secuencial por bloques**, no en un job por sede.
  - `GeocoderThrottle::run(Closure)`:
    1. toma `Cache::lock('geo:nominatim:throttle', 10)->block(3)`;
    2. lee `geo:nominatim:last_at`; si pasaron menos de `min_interval_ms` (1.100 ms), hace `usleep` por la diferencia;
    3. ejecuta la consulta y guarda `last_at`;
    4. libera el candado.

    El candado del store por defecto (database, tabla `cache_locks`; o Redis si se cambia `CACHE_STORE`) es atómico entre procesos. Así el límite vale **para toda la aplicación** (contenedores web y worker), que es lo que pide la política.
  - Con la caché de resultados (R1.3), una dirección repetida no consume consulta.
  - **Sugerencia individual** (sincrónica, el usuario espera): si no obtiene el candado en 3 s, por ejemplo porque hay un lote corriendo, responde 503 `GEOCODER_BUSY` ("El buscador de direcciones está ocupado; intente en unos segundos"). El punto se puede marcar a mano igual.
  - **Lote** (`SuggestBranchLocationsJob`):
    - procesa hasta 40 sedes por ejecución (unos 45 s, por debajo de `retry_after = 90` y del `timeout = 75` del job) y vuelve a despachar el siguiente bloque al terminar;
    - un único hilo: `ShouldBeUnique` por lote, y como la cola es una sola, no hay dos bloques en paralelo;
    - `$tries = 3` con `backoff`;
    - si Nominatim responde 429 o 503, el bloque se libera con `release(60)` y el lote pasa a `PAUSED_RATE_LIMITED`, que se ve en el progreso.
  - **Volumen**: la política admite tareas puntuales pequeñas en un hilo. El lote es **una sola vez** para las sedes existentes, no periódico. Unas pocas centenas de sedes a 1 por segundo son minutos. Para miles de sedes, o para repetirlo con frecuencia, hay que pasar a otro proveedor (Para el usuario).
- **Por qué no `RateLimited` / `Redis::throttle` como middleware del job**:
  - Al estar limitado, el middleware hace `release()` del job y **cada release cuenta como intento**. Con `--tries=3` del worker, los jobs fallarían a la tercera espera, salvo que se configure `retryUntil()`.
  - Un job por sede llena la cola (tabla `jobs`) y hace competir a cientos de jobs por el mismo segundo.
  - `Redis::throttle` exige Redis, y hoy `CACHE_STORE` y la cola son `database`.
  - El candado y el intervalo mínimo sirven igual para la llamada sincrónica de la pantalla, que no pasa por la cola.
- **Por qué no un `RateLimiter::attempt` simple**: cuenta intentos por ventana (1 por segundo), pero no espera. Dos consultas en el borde de una ventana pueden salir con milisegundos de diferencia, y la política habla de intervalo, no de ventana.
- **Throttle por usuario** (protección del endpoint, aparte del límite global): `RateLimiter::for('geocoding-suggest')` con 10 por minuto por usuario, en `POST …/location/suggest` y `POST /geocoding/search`.

## R4. Km al guardar sin bloquear (FR-009, SC-002)

- **Decisión**: **job en cola despachado después del commit** (`CalculateRouteKmJob`), con estado visible en el recorrido. El front se entera **por polling** de un endpoint liviano. El guardado nunca llama al servicio externo.
  1. **Guardar, confirmar o "Calcular km"** (dentro de la transacción de la 012, sin cambios en `lockAndCheckVersion`):
     - para cada tramo (base → parada 1 → … → parada n → base) se calcula una **firma** = `sha256(proveedor|perfil|lat,lng origen|lat,lng destino)`, con las coordenadas **confirmadas** redondeadas a 6 decimales;
     - un tramo `CALCULATED` cuya firma cambió (reordenar, quitar una parada, cambiar la base, reconfirmar una sede) se **vacía** (`leg_km`, duración y geometría a NULL);
     - un tramo `MANUAL` no se toca (FR-010, US2-5);
     - si queda algún tramo calculable (los dos extremos confirmados, no manual y sin km vigente), `km_calc_status = PENDING`, `km_calc_version = version` (la nueva) y se despacha `CalculateRouteKmJob::dispatch($routeId, $version, $actorId)->afterCommit()`.
     - La respuesta del guardado ya trae `km_calculation.status = "PENDING"` y los tramos vacíos marcados "calculando…".
  2. **Job** (`ShouldQueue`, `ShouldBeUnique` por `route_id`, `uniqueFor = 120`, `$tries = 3`, `backoff = [5, 20]`, `timeout = 60`):
     1. lee el recorrido **sin bloquearlo**; si `version ≠ $version` o el estado es `FIN` o `CANC`, termina, porque un guardado más nuevo ya despachó su propio job;
     2. arma los puntos y llama a `RoutingService::legs()` **fuera de toda transacción**, con un timeout de 8 s por consulta;
     3. abre una transacción, toma `lockForUpdate()` sobre el recorrido y vuelve a comparar `version`. Si cambió, **descarta** el resultado. Si no:
        - escribe solo los tramos cuya firma sigue igual y siguen `CALCULATED`;
        - recalcula los totales con `refreshTotals($route, $actor, bumpVersion: false)`;
        - fija `km_calc_status` = `DONE`, o `PARTIAL` si faltan coordenadas.
     4. ante `GeoServiceUnavailable` o `GeoQuotaExceeded` tras los reintentos, `km_calc_status` pasa a `UNAVAILABLE` o `QUOTA_EXCEEDED`, con su mensaje; los km existentes no cambian (US2-4). Ante `GeoNotConfigured`, `NOT_CONFIGURED` (R10).
  3. **El job no sube `version`.** Escribir km calculados no es una edición del usuario. Si subiera la versión, el editor abierto recibiría un 409 en el siguiente guardado sin que nadie hubiera tocado nada. Es seguro por tres razones:
     - el job escribe solo bajo `lockForUpdate` y con la versión intacta;
     - el `PUT` **ignora** el `leg_km` que manda el cliente para los tramos `CALCULATED` (R5), así que un editor con km viejos no pisa los nuevos;
     - si el usuario cambió un tramo a `MANUAL`, eso subió la versión y el job descarta.
  4. **Front**: mientras `km_calculation.status = PENDING`, el editor consulta `GET /collection-routes/{id}/km` cada 2 s, hasta 30 s. Al llegar `DONE`, `PARTIAL`, `UNAVAILABLE`, `QUOTA_EXCEEDED` o `NOT_CONFIGURED`:
     - sin cambios locales sin guardar, aplica los tramos devueltos;
     - con cambios locales que afectan el orden, no los aplica, porque el próximo guardado recalcula.

     Pasados 30 s sigue en "calculando…" con un botón "Actualizar". Un recálculo en vuelo no impide guardar ni confirmar.
- **SC-002** (20 paradas en menos de 10 s): son 22 puntos y una sola consulta de Directions, de 1 a 3 s más la espera en cola. Con el worker libre, el job empieza enseguida; con la cola `database`, en menos de 3 s de *polling* del worker. **Riesgo**: si el worker está ocupado con correos, el km espera. Mitigación: cola dedicada `geo` (`->onQueue('geo')`) y `queue:work --queue=geo,default` en `compose.yaml`.
- **Alternativas**:
  - **Sincrónico con timeout corto** (p. ej. 3 s) dentro del `PUT`: alarga cada guardado; un timeout deja el recorrido sin km y obliga a reintentar; y hacer la llamada HTTP dentro de la transacción mantiene el `lockForUpdate` durante segundos, bloqueando a la cancelación del Generador (MEDIO 2 de la 012). Rechazada.
  - **Sincrónico después del commit, en la misma petición**: no bloquea la transacción, pero sí la respuesta, y SC-002 se cumpliría a costa de la latencia del guardado. Rechazada.
  - **Tiempo real (Pusher/Ably)**: es una decisión "recomendada" sin ratificar (CLAUDE.md, constitución III). El *polling* alcanza.
- **Confirmar**: `CollectionRouteLifecycle::confirm()` despacha el mismo job después del commit. La confirmación no espera los km (FR-009, SC-004).

## R5. Origen, duración y geometría del tramo (FR-010, FR-011)

- **Decisión**: columnas en `transport_route_stops` (tramo que **llega** a la parada) y su par en `transport_routes` (tramo de regreso), ver `data-model.md`:
  - `leg_km_source` (`CALCULATED` | `MANUAL` | NULL = sin km);
  - `leg_duration_seconds`, `leg_geometry` (polyline5), `leg_km_signature`, `leg_km_provider` y `leg_calculated_at`;
  - en el recorrido, además: `km_calc_status`, `km_calc_version`, `km_calc_requested_at`, `km_calc_finished_at`, `km_calc_message` y `total_duration_seconds`.
- **La geometría se guarda** (no se pide al mostrar):
  - abrir el editor no gasta cuota (Directions: 2.000 al día);
  - el mapa sigue dibujando la línea aunque el servicio esté caído (FR-022);
  - la línea queda alineada con los km guardados: si se pidiera al mostrar, podría no coincidir con el km del tramo;
  - tamaño: un tramo urbano en polyline5 ocupa del orden de cientos de caracteres; 150 tramos son unos pocos cientos de KB como máximo, en `text`. El `show` lo devuelve, pero el tablero no (no carga paradas, R9 de la 012).

  Un tramo `MANUAL` o sin calcular no tiene geometría: el mapa lo dibuja como **recta punteada** entre los dos puntos, si ambos tienen coordenada.
- **Contrato del `PUT`**:
  - cada parada lleva `leg_km_source`, y el recorrido lleva `return_leg_km_source`;
  - con `MANUAL`, se guarda `leg_km` (puede ser NULL para vaciar a propósito);
  - con `CALCULATED`, **se ignora** `leg_km` y se conserva lo que tiene el servidor si la firma coincide, o se vacía y se recalcula (R4);
  - **compatibilidad** con clientes que no lo envíen: sin `leg_km_source`, un `leg_km` distinto del guardado se trata como `MANUAL`, y uno igual o ausente conserva el origen actual.
  - "Recalcular este tramo" (FR-010) = el usuario cambia el tramo de `MANUAL` a `CALCULATED` en el editor y guarda, o usa `POST /km` con `reset_manual_stop_ids`.
- **Migración de datos**: las paradas y regresos con km de la 012 (escritos a mano) quedan `leg_km_source = MANUAL`.
- **Total y "parcial"** (FR-011): `km_is_partial = true` si algún tramo de ida no tiene km, **o** si el regreso no tiene km y la base tiene coordenada confirmada. Esto cambia el criterio de `CollectionRouteLoadCalculator`, que hoy ignora el regreso. Con base sin coordenada, el regreso sigue opcional, como en la 012.
  - La respuesta lista `missing_locations` (qué sede falta confirmar, con su papel: base, recolección o planta), calculado al vuelo, no guardado.
- **Alternativas**:
  - Una tabla `transport_route_legs`: el tramo es 1:1 con la parada y con el regreso. Una tabla aparte duplicaría el orden y complicaría el diff de la 012. Rechazada.
  - Pedir la geometría al mostrar: gasta cuota en cada apertura y depende del servicio para ver el mapa. Rechazada.

## R6. Ubicación de la sede

### R6.1 Columnas y estados (FR-001 a FR-004, SC-006)

- **Decisión**: columnas nuevas en `branches` (los nombres `latitude`/`longitude` vienen de `esquema-bd`; las demás llevan el prefijo `location_` para no chocar con la auditoría general de la sede):
  - `latitude`, `longitude` `decimal(10,7)`: **último punto confirmado**;
  - `location_status`: `NONE` (sin ubicación) | `PENDING` (por confirmar) | `CONFIRMED`;
  - `location_source` (`SUGGESTED` | `MANUAL`): si el punto confirmado es la sugerencia tal cual o se movió o marcó a mano;
  - `location_confirmed_by`, `location_confirmed_by_organization_id` y `location_confirmed_at`;
  - `suggested_latitude`, `suggested_longitude`, `location_suggested_at`, `location_suggestion_status` (`FOUND` | `NOT_FOUND` | `FAILED`) y `location_suggestion_provider`;
  - `location_version` (concurrencia).
- **Reglas**:
  - **Solo cuenta un punto con `location_status = CONFIRMED`** (FR-003). Un `latitude`/`longitude` con estado `PENDING` es "la ubicación anterior" de US1-4: se conserva y se muestra como referencia, pero **no se usa** en km ni en optimización (ver "Para el usuario", P1).
  - **Nadie confirma sin una persona** (FR-005, SC-006): solo `POST …/location/confirm`, con un usuario autenticado, pasa a `CONFIRMED`. El lote y la sugerencia escriben solo `suggested_*` y `location_status` `NONE` → `PENDING`, nunca `CONFIRMED`. Lo garantiza un test que recorre todos los caminos de escritura.
  - **Cambio de dirección** (FR-004): `BranchController::update()` detecta un cambio en `address`, `municipality_id`, `department_id` o `locality_id`. Si cambió:
    - una sede `CONFIRMED` pasa a `PENDING`, conserva `latitude`/`longitude` y limpia `suggested_*`;
    - despacha `SuggestBranchLocationJob` después del commit (misma cola y mismo throttle), para generar la nueva sugerencia;
    - sube `location_version`.
  - **Crear sede**: la sugerencia se pide desde el formulario con `POST /geocoding/search` (sin sede todavía), y la ubicación elegida se confirma al guardar (`location` opcional en `POST /branches`). Si no se elige, la sede nace `NONE` y se despacha la sugerencia.

### R6.2 Quién confirma: FR-006, opción B

- **Decisión**: Policy nueva `BranchLocationPolicy` y controlador nuevo `BranchLocationController`, que **solo escribe columnas `location_*`, `latitude`, `longitude` y `suggested_*`** con `forceFill` sobre una lista blanca. Nunca pasa por `BranchController::update()` ni por el `Fillable` de `Branch`.
  - **Dueño** (`manageAsOwner`): `branches.update` + `Branch::isAccessibleBy()` (misma organización o staff). Lo tiene el ADMINISTRADOR de la organización dueña, también del Generador ("el Generador MUST poder ver y corregir después").
  - **Organización que programa** (`manageAsScheduler`): todas estas condiciones a la vez:
    1. el actor tiene `transport_schedules.update` (ADMINISTRADOR y LOGÍSTICA, R14 de la 012; no se crean permisos nuevos);
    2. tiene una `tenant_organization_id` **distinta** de la dueña;
    3. la sede es de una organización con `can_generate_waste` (un Generador; FR-006 solo habla de sedes de Generadores);
    4. existe **alguna solicitud que esa organización pueda programar en esa sede**: una `waste_service_requests` con `branch_id = sede`, `APPROVED` y `schedulableBy(org)` (la misma regla de `SchedulingAuthorization`), **o** una recolección activa de esa sede en un recorrido `TRIP` no finalizado de la organización (para poder corregir la ubicación de una parada ya programada).

    Se resuelve con un `EXISTS` sobre índices existentes.
  - **Ver** la ubicación (`GET …/location`): el dueño con `branches.read`, o quien cumple `manageAsScheduler`. Los demás reciben 404 (no se revela que la sede existe).
- **"Prevalece" la corrección del Generador**:
  - Cuando la sede está `CONFIRMED` y `location_confirmed_by_organization_id = branches.organization_id` (la confirmó el dueño), la organización que programa **no puede volver a confirmarla ni moverla**: recibe 409 `LOCATION_CONFIRMED_BY_OWNER` ("La ubicación la confirmó la organización dueña de la sede; solo ella puede cambiarla"). Tampoco puede pedir una sugerencia nueva, que quedaría sin efecto.
  - El dueño siempre puede sobrescribir lo que confirmó otra organización.
  - El bloqueo dura mientras siga `CONFIRMED` por el dueño. Si cambia la dirección y vuelve a `PENDING`, cualquiera de los autorizados puede confirmar de nuevo.
  - Dos organizaciones que programan para la misma sede (p. ej. un Gestor en el flujo directo y un Subgestor en una cadena) **pueden sobrescribirse entre sí**: no hay prioridad entre ellas, y queda registrado quién confirmó. Ver "Para el usuario", P3.
- **Auditoría**: cada confirmación queda en `location_confirmed_by/_organization_id/_at`, y además en el log de actividad de la sede (`logSecurityEvent` / activity log existente de `BranchController::activity`), con el punto anterior y el nuevo. Así una confirmación de la organización que programa queda visible para el dueño.
- **Alternativa rechazada**: dar `branches.update` a LOGÍSTICA o reutilizar `BranchPolicy::update()`. Abriría la edición de todos los datos de la sede, y FR-006 dice que "nadie de la organización que programa puede cambiar la dirección ni ningún otro dato".

### R6.3 Advertencias antes de confirmar (FR-007)

- **Fuera de Colombia**: el punto está fuera del recuadro `lat ∈ [-4.30, 13.60]`, `lng ∈ [-82.00, -66.80]` (incluye San Andrés y Providencia). Es una aproximación: deja pasar puntos de países vecinos cerca de la frontera, cosa aceptable para una advertencia. La geocodificación ya va restringida con `countrycodes=co`.
- **A más de 50 km del municipio**: distancia haversine al punto de referencia del municipio (R6.4). Sin punto de referencia, se omite esta verificación y se avisa "no se pudo verificar la distancia al municipio".
- **Comportamiento**: `POST …/confirm` sin `acknowledge_warnings: true` y con advertencias → 422 `location` con `warnings[]`. Con `acknowledge_warnings: true` se guarda. Advierte, no bloquea.

### R6.4 Punto de referencia del municipio

- **Decisión**: se geocodifica `"<municipio>, <departamento>, Colombia"` con el mismo `Geocoder`, el mismo throttle y caché de **365 días**, y solo cuando se necesita (abrir la ubicación o confirmar). **Sin columnas nuevas en `municipalities`**: es un catálogo global staff-only (memoria `project_system_catalogs_staff_only`), y una caché es suficiente para centrar el mapa y advertir.
- **Alternativa**: cargar los centroides oficiales del DANE (o del Marco Geoestadístico) como columnas `municipalities.latitude/longitude` desde un archivo. Es más preciso y no gasta consultas, pero requiere conseguir y versionar ese dato. Ver "Para el usuario", P5.

### R6.5 Lote y listado de sedes por confirmar (FR-005, US6)

- **Lote**: tabla `branch_location_batches` (progreso persistente; ver `data-model.md`).
  - Lo lanza el staff de EcoLink (todas las organizaciones o una) o el ADMINISTRADOR de una organización (solo las suyas, `branches.update`).
  - Toma las sedes activas con `location_status = NONE` y sin `location_suggestion_status = NOT_FOUND` reciente, o todas las `NONE` si se pide `include_not_found`.
  - Hay un solo lote activo por organización (o uno global): un índice único parcial sobre `status IN ('QUEUED','RUNNING','PAUSED_RATE_LIMITED')` responde 409 si ya hay uno.
- **Listado**: `GET /branches/location-review`.
  - `scope=own`: sedes de la organización con `PENDING` o `NONE`.
  - `scope=schedulable`: sedes de Generadores clientes que el actor puede confirmar según R6.2; es el listado de LOGÍSTICA.
  - Paginado, con filtros de departamento, municipio y estado.

## R7. Aislamiento (FR-014, FR-024, FR-025, SC-005)

- **Principio**: las coordenadas viajan **solo dentro de objetos que el endpoint ya devuelve hoy** (la misma sede, a la misma persona). Ninguna respuesta agrega una sede que hoy no se ve. Las coordenadas son un atributo más de la sede, como su dirección, y se agregan en el mismo presenter que ya decide qué sedes ve cada uno.
- **Qué llega al navegador**:

  | Vista | Coordenadas que se envían | Lo que nunca se envía |
  |---|---|---|
  | Editor (organización que programa; `CollectionRouteResource`) | base, sede de cada recolección y planta de cada descargue: `location {status, latitude, longitude}`, con lat/lng **solo si `CONFIRMED`**; `leg_geometry` de cada tramo y del regreso | `suggested_*`, los datos de confirmación |
  | Pendientes, lista y mapa (organización que programa) | sede de cada solicitud pendiente que **ya** le toca programar (`schedulableBy`): confirmada con lat/lng; "por confirmar" con `suggested_*` marcado `is_suggested: true` (FR-003: "una sugerida se muestra como tal"), ver P6; sin ubicación, en `without_location` | sedes de solicitudes que no le toca programar |
  | Solo lectura del Gestor de la cadena (`CollectionRouteReadOnlyView`) | solo las sedes de **sus** recolecciones (CHAIN + su Gestor) y **sus** plantas, que ya ve hoy; confirmadas | **la base**, **la geometría de los tramos** (la línea pasa por las sedes de otros Generadores y las delataría) y la posición de las paradas ajenas. Su mapa muestra marcadores sueltos numerados 1..n, como la lista renumerada, **sin línea** |
  | Generador | **ningún mapa ni coordenada nueva**: `GET /service-requests/{id}` (`collections[]`) y la vista de UR del Generador no cambian | coordenadas de la planta (D9/D10), de otras sedes y de la base |
  | Ubicación de la sede (`GET /branches/{id}/location`) | la de esa sede, al dueño o a la organización que programa autorizada (R6.2) | — |
  | Sugerir orden | la propuesta se devuelve en el mismo formato y con el mismo filtro del editor (solo la organización que programa) | — |

- **Planta enmascarada (D9/D10)**: solo el Generador tiene la máscara, y el Generador no ve mapa. La organización que programa ya ve la planta (es quien descarga), y el Gestor de la cadena ve solo sus plantas. Por eso ninguna coordenada de planta llega a quien no la ve hoy. Un test de aislamiento lo fija: en la vista del Generador, en ningún JSON aparece `latitude`, `longitude` ni `leg_geometry`.
- **Servicios externos (FR-025)**:
  - **Nominatim**: solo `q = dirección, municipio, departamento, Colombia` y el `email` de contacto de EcoLink; nunca nombres.
  - **ORS**: solo coordenadas, tiempos (ventanas, servicio) y cantidades numéricas (kg y litros). Los `id` de VROOM son índices locales de la consulta (1..n), **no** ids de la base, y no se usa `description`.
  - Un test sobre el *payload* que arma cada adaptador lo verifica con `Http::fake()` y aserciones sobre el cuerpo.
- **Revisión**: el aislamiento en mapas, la Policy de FR-006 y la integración externa pasan por `especialista-seguridad` antes de cerrar (supuesto de la spec, constitución V).

## R8. Degradación (FR-015, FR-022, SC-004)

- **Timeouts** (cliente HTTP de Laravel `Http::timeout()->connectTimeout(3)`):

  | Llamada | Timeout | Dónde corre |
  |---|---|---|
  | Nominatim | 5 s | sugerencia individual (petición) y lote (job) |
  | ORS Directions | 8 s por consulta | job de km; sugerir orden |
  | ORS Optimization | 12 s | sugerir orden (SC-003: menos de 15 s en total) |

- **Mapa de errores**:

  | Situación | Excepción | API | Mensaje (es) |
  |---|---|---|---|
  | Timeout, conexión o 5xx | `GeoServiceUnavailable` | 503 `{code: "ROUTING_UNAVAILABLE" \| "GEOCODER_UNAVAILABLE"}` | "El servicio de rutas no responde. Intente más tarde; puede seguir trabajando." |
  | 429, o 403 por cuota | `GeoQuotaExceeded` | 503 `{code: "*_QUOTA_EXCEEDED", retry_after}` | "Se agotó la cuota diaria del servicio gratuito. Intente más tarde." (edge case) |
  | Sin `ORS_API_KEY` | `GeoNotConfigured` | 503 `{code: "ROUTING_NOT_CONFIGURED"}` | "El cálculo de km y Sugerir orden no están disponibles (servicio sin configurar)." |
  | Candado del buscador ocupado | — | 503 `{code: "GEOCODER_BUSY"}` | "El buscador está ocupado; intente en unos segundos o marque el punto a mano." |
  | Punto fuera de la red vial (ORS 2010/2009) | `GeoRequestRejected` | km: el tramo queda sin calcular con `km_calc_message`; sugerir: 422 `UNROUTABLE_POINT` con la sede | "No se encontró una vía cerca de la sede X; revise su ubicación." |

  El 503 lleva `Retry-After` cuando el proveedor lo informa.
- **Garantías (SC-004)**:
  - guardar, confirmar, poner En ruta, marcar paradas y finalizar **no llaman** a ningún servicio externo; el km va en un job después del commit (R4);
  - un fallo del job deja `km_calc_status` en `UNAVAILABLE` o `QUOTA_EXCEEDED`, nunca un 500 en el guardado;
  - **circuit breaker simple**: tras un 429 de ORS, `Cache::put('geo:ors:quota_exceeded', true, 30 min)`. Mientras dure, los jobs y "Sugerir orden" responden enseguida `QUOTA_EXCEEDED` sin llamar al proveedor, para no seguir gastando ni esperando. Lo mismo para Nominatim, con 10 min.
- **Pruebas**: un escenario Pest con `FakeRoutingService` y `FakeGeocoder` en modo `unavailable` y `quota` recorre crear → guardar → confirmar → En ruta → recoger → descargar → finalizar (SC-004). En Vitest, `GeoMap` con error de estilo muestra el aviso y la lista sigue operando.

## R9. "Sugerir orden" (FR-016 a FR-019, US4)

- **Endpoint**: `POST /collection-routes/{id}/suggest-order` con `{expected_version, exclude_missing_locations?: true}`. **No guarda nada.**
  - Trabaja sobre el **estado guardado** del recorrido: 409 si `expected_version` no coincide.
  - Si el editor tiene cambios sin guardar, el front pide guardar antes ("Guarde los cambios para sugerir un orden"). Así la propuesta corresponde exactamente a lo que hay en la base y el PUT de aceptación se valida igual.
  - Es sincrónico: la persona espera la propuesta, hasta 15 s (SC-003). Throttle `route-optimization` de 6 por minuto por usuario, para proteger la cuota.
- **Precondiciones** (se verifican antes de llamar al proveedor):
  - estado `BOR` o `CONF`; en `EJEC`, `FIN` o `CANC`, 422 `status`;
  - no exclusivo: 422 `EXCLUSIVE_SERVICE` ("Un servicio exclusivo tiene orden fijo", US4-6);
  - la base tiene coordenada confirmada: si no, 422 `BASE_WITHOUT_LOCATION`. Hace falta como inicio y fin del vehículo; ver P7;
  - recolecciones incluibles ≤ 50: si no, 422 `TOO_MANY_STOPS` (FR-018);
  - al menos 2 recolecciones incluibles: si no, 422 `NOTHING_TO_OPTIMIZE`.
- **Recolecciones incluibles**: sede confirmada, con descargue asignado y planta confirmada. Las demás se excluyen y quedan **al final, marcadas** (FR-018), con su causa:
  - `PICKUP_WITHOUT_LOCATION`;
  - `NO_UNLOAD_ASSIGNED` (Borrador sin descargue posterior);
  - `PLANT_WITHOUT_LOCATION`: en ese caso, el descargue sin coordenada **también** se excluye y va al final, detrás de sus recolecciones; ver P2, que contrasta con el edge case "Sugerir orden la deja en su posición".

  Con `exclude_missing_locations: false` y alguna excluida, responde 422 `MISSING_LOCATIONS` con la lista, sin proponer. Por defecto es `true`, como dice la spec ("se pueden excluir").
- **Duración de atención**: `services.geo.pickup_service_minutes` (20 por defecto, `ROUTE_PICKUP_SERVICE_MINUTES`) va como `service` del pickup. `unload_service_minutes` (20, `ROUTE_UNLOAD_SERVICE_MINUTES`) va como `setup` del delivery (R1.4). Es una configuración del servidor, no de cada recorrido (supuesto de la spec: "ajustable en la configuración").
- **Ventanas, base y capacidad**: R1.4.
- **Respuesta** (detalle en `contracts/api.md`):
  - `proposal.stops`: el orden propuesto en **el mismo formato del `PUT`**: `transport_schedule_id` o `id` de las paradas existentes, y paradas `UNLOAD` nuevas (sin `id`) si cambia el número de visitas a planta. El front lo aplica tal cual;
  - `km_current` y `km_proposed`: los dos calculados con `RoutingService::legs()` sobre **el mismo subconjunto** de paradas incluidas, de la base a la base, para que la comparación sea justa aunque el recorrido actual tenga km manuales o parciales; además `km_difference` y `duration_*`;
  - `issues[]` por parada: `WINDOW_LATE` (con la ETA y la ventana), `CAPACITY_EXCEEDED_KG|M3`, `CAPACITY_NOT_VERIFIED_KG|M3`, `UNASSIGNED_BY_OPTIMIZER`, `EXCLUDED_*`;
  - `unload_changes`: visitas a planta agregadas o quitadas;
  - `provider_attribution`.

  Son de 3 a 5 consultas: 1 de optimización y de 2 a 4 de Directions.
- **Aceptar** (FR-017, FR-019): el front reemplaza el orden local por `proposal.stops`, marca todos los tramos no manuales como `CALCULATED` (los `MANUAL` se conservan, US2-5) y queda "listo para guardar" con el `PUT` existente.
  - En `CONF`, ese `PUT` es una **reprogramación** con los efectos de la 012 (FR-023, correos, UR que vuelve a Enviada, R17). La UI muestra antes el aviso de reprogramación de la 012.
  - Después se puede seguir reordenando a mano.
  - **Descartar** no llama al servidor.
- **Alternativas**:
  - Optimizar el estado no guardado del editor (mandar las paradas en el cuerpo): duplicaría la validación del `PUT` y abriría la puerta a optimizar con residuos que no se pueden programar. Rechazada.
  - Guardar la propuesta: la spec dice que no se guarda. Rechazada.

## R10. Clave de ORS (FR-021)

- **Decisión**: `ORS_API_KEY` en `backend/.env`. Se lee solo con `config('services.ors.api_key')`, solo en `OpenRouteServiceRouting` y `OpenRouteServiceOptimizer`.
  - Nunca va en respuestas, logs ni mensajes de error: el adaptador redacta la cabecera `Authorization` en los logs y las excepciones no incluyen la petición.
  - Nunca va en variables `NEXT_PUBLIC_*`.
  - Se agrega a `.env.example` vacía, con un comentario que apunta a `quickstart.md`.
- **Sin clave**:
  - el *binding* resuelve `NullRoutingService` y `NullRouteOptimizer` (`GeoNotConfigured`);
  - el job de km fija `km_calc_status = NOT_CONFIGURED` sin reintentar;
  - "Sugerir orden" responde 503 `ROUTING_NOT_CONFIGURED`;
  - el front recibe `capabilities.routing = false` y `capabilities.optimization = false` en el `show` del recorrido, deshabilita "Calcular km" y "Sugerir orden" con el texto "No disponible", y los tramos siguen editables a mano;
  - el mapa (OpenFreeMap, sin clave) y la sugerencia de ubicación (Nominatim, sin clave) **siguen funcionando**. El planificador completo funciona como en la 012.
- `capabilities` se arma en el backend (`GeoCapabilities::forRequest()`): clave presente y circuit breaker cerrado. El front no adivina.

## Decisiones del usuario aplicadas (no se reabren)

- 1. Servicios gratuitos detrás de adaptadores: R1.
- 2. Coordenadas sugeridas y confirmadas por una persona, lote en segundo plano, sin bloqueo al programar: R3, R6.
- 3. "Sugerir orden" como propuesta: R1.4, R9.
- 4. Km reales con origen calculado o manual: R4, R5.
- 5. Mapa en el editor, en pendientes y en solo lectura: R2, R7.
- 6. Degradación: R8.
- 7. Se conserva todo lo de la 012: el `PUT`, la concurrencia, las Policies, la máscara y las pantallas viejas no cambian de comportamiento, salvo el criterio de "parcial" con el regreso que pide FR-011 (R5).
- FR-006 opción B: R6.2.

## No verificado (pendiente)

- **Cuotas exactas del plan Standard de ORS** (2.000/40 Directions, 500/40 Matrix, 2.500/60 Optimization): `account.heigit.org` no se pudo abrir desde aquí; los valores vienen de resultados de búsqueda. Confirmarlas en el panel al registrar la cuenta.
- **Si el límite "Routes 50" de Optimization cuenta los `shipments` como 1 o como 2 tareas.** Se prueba con la clave real enviando 26 y 50 shipments. Si cuenta 2, el máximo real es 25 recolecciones por consulta y hay que decidir qué hacer (P8).
- **Formato exacto de la cabecera `Authorization` de ORS** (clave sola o `Bearer`): el playground usa la clave sola; se confirma con la primera llamada real.
- **Compatibilidad de `react-map-gl` con `maplibre-gl@6.x`**: la confirmó stack-advisor (v8.1.2+). Se prefiere maplibre directo por simplicidad (R2).
- **Tasa de acierto de Nominatim con direcciones colombianas**: se espera baja. Se mide en el lote de la base local.
