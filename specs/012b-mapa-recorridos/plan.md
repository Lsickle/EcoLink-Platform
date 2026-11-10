# Implementation Plan: Programación de recorridos, segunda entrega (mapa, coordenadas, km reales y "Sugerir orden")

**Branch**: `012b-mapa-recorridos` (se trabaja sobre `main`, como en las specs 004–012) | **Date**: 2026-11-09 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/012b-mapa-recorridos/spec.md`

## Summary

Las sedes reciben una **ubicación confirmada por una persona**, que el sistema sugiere a partir de la dirección. Con ella:
- el planificador de la 012 calcula **km y duración por carretera** (perfil de camión) de cada tramo y del regreso;
- muestra el **recorrido en un mapa**, sincronizado con la lista;
- permite seleccionar **pendientes por zona** en un mapa;
- ofrece **"Sugerir orden"** como propuesta que el usuario acepta o descarta.

Todo detrás de adaptadores intercambiables sobre servicios gratuitos, y con degradación: si un servicio externo cae, el planificador sigue funcionando como en la 012.

**Enfoque técnico** (detalle en [research.md](research.md)):
- **Adaptadores (R1)**:
  - contratos `Geocoder`, `RoutingService` (`legs` y `matrix`) y `RouteOptimizer`, con implementaciones Nominatim y openrouteservice y una falsa para los tests;
  - el proveedor se elige en `config/services.php` y `.env`, y los datos se guardan en formato neutral (polyline5);
  - en el front, un único componente `GeoMap` que encapsula MapLibre; el estilo va por variable de entorno.
- **Ubicación de la sede (R6)**: columnas `latitude`/`longitude` (nombres de `esquema-bd`) más `location_*` y `suggested_*` en `branches`.
  - Solo cuenta lo `CONFIRMED`, y solo `POST …/location/confirm` lleva a ese estado.
  - Cambiar la dirección vuelve la sede a "por confirmar".
  - FR-006 opción B: `BranchLocationPolicy` + `BranchLocationController`, que solo escribe la ubicación. La confirmación de la organización dueña bloquea a la que programa (409).
- **Límite de Nominatim (R3)**: throttle global con candado en cache (1,1 s entre consultas, para toda la aplicación), compartido por la sugerencia individual y el lote. Caché de resultados de 90 días. El lote va en un job secuencial por bloques, con progreso en `branch_location_batches`.
- **Km (R4, R5)**:
  - al guardar o confirmar se vacían los tramos calculados cuyo recorrido cambió (firma por tramo);
  - un job después del commit (`CalculateRouteKmJob`, cola `geo-routing`) los calcula con Directions;
  - el job **no sube la versión** y descarta si el recorrido cambió;
  - el editor consulta el estado por *polling*;
  - los tramos `MANUAL` se conservan;
  - la geometría se guarda.
- **Sugerir orden (R1.4, R9)**: VROOM vía ORS, con **`shipments`** (recolección → descargue en su planta) y capacidad en [kg, litros]. Las ventanas y la atención de 20 min son configurables. El servidor evalúa la propuesta (ETA y carga) para explicar lo que no cumple. No guarda nada; aceptar usa el `PUT` de la 012.
- **Aislamiento (R7)**: las coordenadas viajan solo con las sedes que cada vista ya muestra. El Gestor de la cadena no recibe base, línea ni km. El Generador no recibe nada nuevo. A los servicios externos solo van direcciones y coordenadas.
- **Degradación y clave (R8, R10)**:
  - timeouts cortos y un circuit breaker ante 429;
  - errores 503 con código;
  - el guardado y la confirmación nunca dependen del servicio externo;
  - sin `ORS_API_KEY`, "Calcular km" y "Sugerir orden" quedan "no disponible", y el mapa y la sugerencia de ubicación siguen.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript 5.9 / React 19 / Next.js 16 (Solito)

**Primary Dependencies**:
- **Backend**: Sanctum, cliente HTTP de Laravel (`Http::`), colas `database` (worker `laravel.queue`), cache `database` (candados atómicos en `cache_locks`) y el motor de la 012 (`CollectionRouteEditor`, `CollectionRouteLifecycle`, `CollectionRouteLoadCalculator`, `SchedulingAuthorization`). **Sin dependencias nuevas de Composer.**
- **Web**: shadcn/ui, Tailwind y `ConflictError`. **Nuevas, aprobadas por el usuario el 2026-11-09**: `maplibre-gl@6.16.0`, `terra-draw@1.38.0` y `terra-draw-maplibre-gl-adapter@1.5.0` (ver "Dependencias nuevas").
- **Servicios externos** (gratuitos):
  - OpenFreeMap (teselas, sin clave);
  - Nominatim (OSMF, sin clave, 1 consulta por segundo);
  - openrouteservice (clave gratuita, perfil `driving-hgv`): Directions con 50 waypoints por consulta, Matrix con 3.500 celdas, y Optimization con "Routes 50" y 3 vehículos.

**Storage**: PostgreSQL 17, con migraciones aditivas:
- en `branches`, 13 columnas de ubicación;
- la tabla nueva `branch_location_batches`;
- en `transport_route_stops`, 6 columnas de tramo;
- en `transport_routes`, 12 columnas de regreso y de estado del cálculo;
- backfill de `leg_km_source = MANUAL` para los km de la 012.

Caché de geocodificación en el store de cache (sin tabla propia).

**Testing**: Pest (Feature; adaptadores con `Http::fake()`; proveedores `fake` en `phpunit.xml`) y Vitest + Testing Library (`GeoMapClient` mockeado; utilidades de polyline y de punto en polígono con tests unitarios).

**Target Platform**: web (panel admin). Solo navegadores con WebGL; sin WebGL aparece el aviso de mapa no disponible y la lista sigue.

**Project Type**: monorepo web

**Performance Goals**:
- SC-001: confirmar una sede en menos de 30 s.
- SC-002: km de 20 paradas en menos de 10 s después de guardar (1 consulta de Directions; cola `geo-routing` dedicada).
- SC-003: "Sugerir orden" para 50 paradas en menos de 15 s (1 consulta de optimización con timeout de 12 s, más 2 a 4 de Directions).
- Mapa del editor con 150 paradas sin trabas: marcadores como capa GeoJSON *symbol*, no DOM.
- Mapa de pendientes con hasta 1000 puntos (capa con *clustering* de MapLibre).

**Constraints**:
- **Aislamiento entre organizaciones (FR-024, SC-005)**: rigen las reglas de la 012 y D9/D10.
- **Política de Nominatim**: 1 consulta por segundo global, User-Agent propio, caché, sin autocompletado y lote solo puntual.
- Atribución visible de OSM, OpenFreeMap y ORS (FR-023).
- **Cuotas gratuitas de ORS**: unas 2.000 Directions y 2.500 Optimization al día; confirmarlas en el panel.
- **Sin cambios de comportamiento de la 012**, salvo el criterio de "parcial" con el regreso que pide FR-011.

**Scale/Scope**:
- **Backend**: 4 migraciones; unos 12 servicios o clases nuevos (contratos, adaptadores, fakes, throttle, `BranchLocationService`, `RouteKmService`, `RouteOrderSuggester`, `GeoCapabilities`); 3 jobs (`CalculateRouteKmJob`, `SuggestBranchLocationJob` y `SuggestBranchLocationsJob`); 1 Policy nueva (`BranchLocationPolicy`); 3 controladores nuevos (`BranchLocationController`, `BranchLocationBatchController` y un `GeocodingController` mínimo) y 2 ajustados (`BranchController` y `CollectionRouteController`); 2 resources ajustados (`CollectionRouteResource` y `CollectionRouteReadOnlyView`).
- **Web**: 1 componente de mapa con su configuración; el panel de ubicación de la sede (en `BranchDetailScreen` y `CreateBranchForm`); la pantalla "Sedes por confirmar"; y los ajustes al editor (mapa, km calculado/manual, Sugerir orden), al panel de pendientes (vista de mapa) y a la vista de solo lectura.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se revisaron `esquema-bd` y las migraciones reales. `branches.latitude/longitude decimal(10,7)` se toma de la skill, porque no existe en las migraciones. Las demás columnas y tablas nuevas, y los desajustes (`planned_distance_km` sin uso, `addresses` inexistente), están en `data-model.md` → "Gaps". Al cerrar se actualiza la skill. |
| II. Trazabilidad | ✅ Se citan spec 012b FR-001 a FR-025 y SC-001 a SC-007, spec 012 (R4, R8, R9, R12, R14, FR-023, D9/D10) y RN-BRA-022 (GPS de sede en `esquema-bd`). Los tests llevan el FR o US en el nombre. |
| III. No reinterpretación | ✅ Las decisiones 1 a 7 y FR-006 opción B son del usuario y no se reabren. Las desviaciones y los huecos (P1 a P10) se le señalan en "Para el usuario" y no se deciden en silencio. Pusher/Ably (recomendado, sin ratificar) **no** se usa: el estado del km va por *polling*. |
| IV. TDD | ✅ Cada tarea empieza con el test que falla. Los proveedores falsos hacen deterministas los tests de km, sugerencia y degradación. |
| V. Seguridad | ✅ Toca autorización entre organizaciones (FR-006: la organización que programa escribe en la sede de otra), coordenadas en vistas filtradas, la máscara D9/D10, un secreto (`ORS_API_KEY`) y llamadas salientes a terceros. `especialista-seguridad` revisa antes de cerrar (supuesto de la spec). |
| Dependencias nuevas | ✅ **Aprobadas por el usuario (2026-11-09)** tras la verificación de stack-advisor: `maplibre-gl`, `terra-draw` y `terra-draw-maplibre-gl-adapter`. Antes de instalarlas, `stack-advisor` las verifica y el usuario las aprueba (ver abajo). No hay dependencias nuevas de Composer. |

**Resultado**: pasa; dependencias aprobadas el 2026-11-09. Se re-evaluó después del diseño (data-model y contratos) y no hubo cambios.

## Project Structure

### Documentation (this feature)

```text
specs/012b-mapa-recorridos/
├── spec.md
├── plan.md              # este archivo
├── research.md          # R1–R10, fuentes externas y lo no verificado
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/
└── tasks.md             # /speckit-tasks (no lo crea /speckit-plan)
```

### Source Code (repository root)

```text
backend/
├── config/services.php                                        # + geo, nominatim, ors (R1.1)
├── .env.example                                               # + GEOCODER_PROVIDER, ROUTING_PROVIDER, ROUTE_OPTIMIZER_PROVIDER, ORS_API_KEY (vacía), NOMINATIM_*, ROUTE_*_SERVICE_MINUTES
├── phpunit.xml                                                # proveedores fake
├── compose.yaml                                               # laravel.queue: --queue=geo-routing,geo-geocode,default
├── database/migrations/2026_11_11_00000{1..4}_*.php           # branches (ubicación), branch_location_batches, stops (tramo), routes (regreso + km_calc_*) + backfill MANUAL
├── app/Services/Geo/
│   ├── Contracts/{Geocoder, RoutingService, RouteOptimizer}.php
│   ├── Data/{GeoPoint, GeocodeQuery, GeocodeCandidate, RouteLeg, RouteLegsResult, DistanceMatrix, OptimizationProblem, OptimizationResult}.php
│   ├── Exceptions/{GeoServiceUnavailable, GeoQuotaExceeded, GeoNotConfigured, GeoRequestRejected}.php
│   ├── NominatimGeocoder.php, GeocoderThrottle.php, CachedGeocoder.php
│   ├── OpenRouteServiceRouting.php, OpenRouteServiceOptimizer.php
│   ├── NullRoutingService.php, NullRouteOptimizer.php
│   ├── Fake{Geocoder, RoutingService, RouteOptimizer}.php
│   ├── Polyline5.php, GeoMath.php                             # codificar/cortar polyline; haversine y recuadro de Colombia
│   └── GeoCapabilities.php                                    # routing/optimization disponibles (clave + circuit breaker)
├── app/Services/BranchLocationService.php                     # sugerir, confirmar, volver a PENDING, advertencias (FR-001..FR-007)
├── app/Services/RouteKmService.php                            # firmas de tramo, invalidación al guardar, aplicar resultados (R4/R5)
├── app/Services/RouteOrderSuggester.php                       # armar el problema VROOM, evaluar la propuesta (R9)
├── app/Services/CollectionRouteEditor.php                     # leg_km_source; llama a RouteKmService al persistir
├── app/Services/CollectionRouteLifecycle.php                  # confirm(): despacha el cálculo
├── app/Services/CollectionRouteLoadCalculator.php             # "parcial" incluye el regreso si la base tiene ubicación (FR-011)
├── app/Jobs/{CalculateRouteKmJob, SuggestBranchLocationJob, SuggestBranchLocationsJob}.php   # carpeta nueva app/Jobs
├── app/Models/{Branch, BranchLocationBatch, TransportRoute, TransportRouteStop}.php
├── app/Policies/BranchLocationPolicy.php                      # nuevo: manageAsOwner / manageAsScheduler (FR-006 B)
├── app/Http/Controllers/Api/Admin/{BranchLocationController, BranchLocationBatchController, GeocodingController}.php   # nuevos
├── app/Http/Controllers/Api/Admin/{BranchController, CollectionRouteController}.php       # ajustados (FR-004; km, suggest-order, pending map)
├── app/Http/Resources/{CollectionRouteResource, CollectionRouteReadOnlyView}.php          # location, leg_*, capabilities, missing_locations
├── app/Providers/AppServiceProvider.php                       # bindings de proveedores + rate limiters
├── routes/api.php
└── tests/Feature/{Geo/*, Admin/BranchLocation*Test, Admin/CollectionRouteKm*Test, Admin/CollectionRouteSuggestOrderTest, Admin/CollectionRouteMapIsolationTest, Admin/GeoDegradationTest}.php

frontend/
├── apps/next/package.json                                     # + maplibre-gl, terra-draw, terra-draw-maplibre-gl-adapter (exactas, tras aprobación)
├── apps/next/.env.example                                     # + NEXT_PUBLIC_MAP_STYLE_URL, NEXT_PUBLIC_MAP_ATTRIBUTION, NEXT_PUBLIC_MAP_DEFAULT_CENTER
├── packages/app/features/admin/{api.ts, types.ts}             # location, km, suggest-order, pending map, lote
└── apps/next/features/admin/
    ├── maps/                      # nuevo: GeoMap (dynamic, ssr:false), GeoMapClient, MapUnavailableNotice, mapConfig, polyline5, pointInPolygon, AreaSelectTool
    ├── branch-location/           # nuevo: BranchLocationPanel, LocationReviewScreen ("Sedes por confirmar"), BatchProgress
    ├── BranchDetailScreen.tsx, CreateBranchForm.tsx           # panel de ubicación
    └── collection-routes/
        ├── CollectionRouteEditorScreen.tsx                    # mapa + "Calcular km" + "Sugerir orden" + polling
        ├── RouteMapPanel.tsx                                  # nuevo: marcadores numerados, línea, sincronía con la lista
        ├── SuggestOrderDialog.tsx                             # nuevo: propuesta, km antes/después, issues, aceptar/descartar
        ├── CollectionRouteStopList.tsx                        # km calculado/manual, "sin ubicación", resaltado
        ├── useCollectionRouteEditor.ts                        # leg_km_source, applyProposal(), mergeKm()
        ├── PendingCollectionsPanel.tsx                        # vista lista/mapa + selección por área
        └── CollectionRouteReadOnlyView.tsx                    # mapa de marcadores sin línea
```

**Structure Decision**: el monorepo existente. Carpetas nuevas:
- `backend/app/Jobs/`, porque hoy no existe; es la convención de Laravel y la piden los jobs de km y de lote;
- `backend/app/Services/Geo/`, para agrupar el puerto y sus adaptadores;
- `frontend/apps/next/features/admin/maps/` y `branch-location/`.

## Orden de implementación sugerido

**MVP = US1 a US3** (pasos 1 a 6). US4 a US6 son incrementales.

1. **Fundación de adaptadores** (sin UI):
   - contratos, DTO, excepciones, fakes, `Polyline5` y `GeoMath`;
   - configuración y bindings;
   - `NominatimGeocoder` con `GeocoderThrottle` y `CachedGeocoder`;
   - `OpenRouteServiceRouting` (`legs` con partición de 50 waypoints; `matrix`), con tests `Http::fake()` de 200, 429, 5xx, timeout y payload sin nombres (FR-025);
   - `GeoCapabilities` y `NullRoutingService` (R10).
2. **US1, backend**:
   - migración de `branches`;
   - `BranchLocationService`, `BranchLocationPolicy` (dueño y FR-006 B) y `BranchLocationController` (`GET`/`suggest`/`confirm`);
   - `POST /geocoding/search`;
   - FR-004 en `BranchController::update()` + `SuggestBranchLocationJob`;
   - advertencias de FR-007;
   - tests de "nadie confirma sin persona" (SC-006) y de "prevalece el dueño".
3. **US1, web**:
   - instalar las dependencias aprobadas;
   - `GeoMap` (dynamic, `ssr: false`, aviso de caída);
   - `BranchLocationPanel` en el detalle y en el alta de sede, con marcador arrastrable, candidatos, advertencias y atribución.
4. **US2, backend**:
   - migraciones de paradas y recorridos con el backfill;
   - `RouteKmService` (firmas e invalidación) dentro de `CollectionRouteEditor::save()` y de `confirm()`;
   - `CalculateRouteKmJob` (afterCommit, cola `geo-routing`, descarte por versión sin subirla);
   - `leg_km_source` en el `PUT`;
   - "parcial" con el regreso;
   - `POST`/`GET /collection-routes/{id}/km`;
   - `missing_locations` y `capabilities` en el resource;
   - test de concurrencia: job contra `PUT` simultáneo, con el `PUT` ganando y sin 409 espurio.
5. **US3, web**:
   - `RouteMapPanel` en el editor (base, paradas numeradas por tipo, plantas, línea calculada o punteada, sincronía con la lista en ambos sentidos);
   - km calculado/manual en `CollectionRouteStopList` con "Recalcular tramo";
   - *polling* del cálculo;
   - "Falta confirmar" con enlace al panel de ubicación.
6. **Aislamiento del MVP**:
   - `CollectionRouteReadOnlyView` con `location` solo en lo suyo, sin base, línea ni km, y su mapa;
   - tests SC-005: Gestor de la cadena, Generador, D9/D10;
   - test de degradación SC-004 (todo caído, ciclo completo);
   - **revisión de `especialista-seguridad` del MVP**.
7. **US4, Sugerir orden**:
   - `OpenRouteServiceOptimizer` (`shipments`, capacidad [kg, L], ventanas, `options.g`);
   - `RouteOrderSuggester` (incluibles y excluidas, evaluación de ETA y carga, km antes y después);
   - endpoint con throttle;
   - `SuggestOrderDialog` y `applyProposal()` en el editor, con el aviso de reprogramación en Confirmado (FR-019).
8. **US5, pendientes en el mapa**:
   - `GET pending-items/map` y el filtro `service_request_ids[]`;
   - vista de mapa con *clustering*;
   - `AreaSelectTool` (terra-draw, rectángulo y polígono) y clic;
   - "Agregar a recorrido" con el flujo de la 012.
9. **US6, sedes por confirmar**:
   - `branch_location_batches`, `SuggestBranchLocationsJob` (bloques de 40, uno a la vez, pausa por 429) y `BranchLocationBatchController`;
   - `GET /branches/location-review` (`own` y `schedulable`);
   - `LocationReviewScreen` con el progreso del lote;
   - menú.
10. **Cierre**:
    - `especialista-seguridad` (completo: FR-006, aislamiento, secretos, salidas a terceros);
    - `qa-test-runner`;
    - `/code-review`;
    - quickstart en el navegador, con la clave real de ORS y sin ella;
    - verificar en vivo los puntos "No verificado" de research;
    - actualizar `esquema-bd` y la memoria.

## Dependencias nuevas (requieren aprobación del usuario)

Según la constitución y CLAUDE.md (memoria "verificar antes de afirmar"), **no se instalan hasta que `stack-advisor` las verifique y el usuario las apruebe**. Van con versión exacta, sin `^`, en `frontend/apps/next/package.json`. Las tres tienen al menos 2 semanas de publicadas, según npm el 2026-11-09.

| Paquete | Versión | Publicada | Para qué | Licencia | Alternativa si no se aprueba |
|---|---|---|---|---|---|
| `maplibre-gl` | 6.16.0 | 2026-10-25 | Motor del mapa web (US1, US3, US5; FR-012 a FR-015) | BSD-3-Clause | `maplibre-gl@5.24.0` + `react-map-gl@8.1.3` (pareja más probada; R2). Sin mapa, la entrega se reduce a coordenadas sin marcar en mapa, que no cumple US1. |
| `terra-draw` | 1.38.0 | 2026-10-18 | Dibujar el rectángulo o el polígono de selección en pendientes (US5, FR-013) | MIT | Rectángulo propio con eventos de mouse (sin polígono, poco táctil; R2) |
| `terra-draw-maplibre-gl-adapter` | 1.5.0 | 2026-10-06 | Adaptador de terra-draw para MapLibre (peer `maplibre-gl >=4`) | MIT | Ídem |

- No se agregan `@turf/*` ni `@mapbox/polyline`: el punto en polígono y la decodificación de polyline son funciones propias con tests (R2).
- **Riesgo anotado**: maplibre-gl 6.x es una rama mayor reciente (2026-07-22). Si `stack-advisor` encuentra problemas con Next 16 o Turbopack (WebGL, workers), se baja a 5.24.0 sin cambiar las pantallas, porque está encapsulada en `GeoMap`.

## Lo que hace el usuario

1. **Registrar la cuenta gratuita de openrouteservice** desde https://openrouteservice.org ("Sign up", plan Standard gratuito; la URL exacta del registro no se verificó) y crear una clave (token).
2. **Poner la clave en `backend/.env`**, como `ORS_API_KEY=<token>`. **Nunca** en `frontend/`, en `.env.example` ni en un commit. Después:
   `docker compose exec -T laravel.test php artisan config:clear` y `docker compose restart laravel.queue`.
3. **Anotar las cuotas reales** que muestra el panel de la cuenta (Directions, Matrix y Optimization, al día y por minuto) y avisarlas, porque no se pudieron verificar en la fuente primaria (research, "No verificado").
4. **Poner un correo de contacto real** en `NOMINATIM_CONTACT_EMAIL`. La política de Nominatim pide identificar la aplicación y su responsable.
5. **Aprobar o no las dependencias nuevas** (tabla anterior), después del informe de `stack-advisor`.
6. **Responder los puntos de "Para el usuario"** (abajo) antes de `/speckit-tasks`, o aceptar los valores por defecto propuestos.

## Para el usuario

Puntos donde el plan tuvo que desviarse de la spec, o donde hace falta una decisión de negocio. **No se decidieron**: cada uno trae una propuesta por defecto que se aplica solo si el usuario la acepta.

- **P1. ¿La ubicación "anterior" cuenta mientras está por confirmar?** (US1-4 frente a FR-003)
  - US1-4 dice que la coordenada anterior "se conserva hasta que se confirme otra"; FR-003 dice que solo cuenta la confirmada.
  - **Propuesta**: se conserva y se muestra como "anterior, no vigente", pero **no** cuenta para km ni para optimización, porque la dirección cambió y el punto viejo puede estar mal.
  - **Alternativa**: sigue contando hasta que se confirme otra, y los km no se rompen al corregir una errata en la dirección.
- **P2. Descargue en una planta sin coordenada, en "Sugerir orden"** (edge case frente a FR-018)
  - El edge case dice "Sugerir orden la deja en su posición"; FR-018 dice que lo que no tiene coordenada "queda al final, marcado". Además, sus recolecciones tienen que ir antes que ella.
  - **Propuesta**: ese descargue y sus recolecciones quedan **fuera** de la optimización y al final, marcados.
  - **Alternativa**: el descargue conserva su índice y sus recolecciones quedan justo antes, fuera de la optimización. Es más complejo y el resultado es menos predecible.
- **P3. Dos organizaciones que programan para la misma sede**
  - Caso: un Gestor en el flujo directo y un Subgestor en una cadena, para la misma sede de un Generador. FR-006 no dice cuál prevalece entre ellas.
  - **Propuesta**: cualquiera puede sobrescribir la confirmación de la otra; queda registrado quién lo hizo, y solo la dueña bloquea.
  - **Alternativa**: la primera confirmación de una organización que programa también bloquea a las demás.
- **P4. "Sugerir orden" puede cambiar el número de visitas a una planta**
  - El optimizador puede proponer dos pasadas por la misma planta, por ejemplo para vaciar el camión cuando no alcanza la capacidad, o juntar dos descargues en uno.
  - **Propuesta**: permitirlo y mostrarlo claramente en la propuesta ("agrega una visita a Planta Mosquera"). Así se respeta la capacidad (FR-016).
  - **Alternativa**: prohibir cambios en los descargues. Las recolecciones que no quepan quedan "no cumple capacidad".
- **P5. Punto de referencia del municipio** (FR-007, US1-3)
  - El catálogo de municipios no tiene coordenadas.
  - **Propuesta**: geocodificar "municipio, departamento, Colombia" la primera vez que se necesita y guardarlo en caché por un año.
  - **Alternativa**: cargar los centroides oficiales del DANE como columnas de `municipalities`. Es más preciso y no consume consultas, pero alguien tiene que conseguir y aprobar ese archivo de datos.
- **P6. Sedes "por confirmar" en el mapa de pendientes** (US5-1 frente a FR-003)
  - US5-1 muestra en el mapa las pendientes "con sede confirmada" y lista aparte las "sin ubicación".
  - **Propuesta**: mostrar también las sedes "por confirmar" en su punto sugerido, con marcador hueco y la leyenda "por confirmar", y que se puedan seleccionar por área. Seleccionar no usa km, y FR-003 permite mostrar la sugerida "como tal".
  - **Alternativa**: solo confirmadas en el mapa, y las demás en la lista aparte.
- **P7. Base sin ubicación confirmada**
  - La spec no lo dice. Sin la base, el optimizador no sabe de dónde sale ni a dónde vuelve el vehículo.
  - **Propuesta**: "Sugerir orden" responde "confirme la ubicación de la base", y los km de los tramos entre paradas sí se calculan.
  - **Alternativa**: optimizar como recorrido abierto, sin base.
- **P8. Tamaño real del límite gratuito de optimización**
  - No se pudo verificar si ORS cuenta cada recolección (`shipment`, recogida más entrega) como 1 o como 2 de sus "50".
  - Si cuenta 2, el gratuito admite **25** recolecciones por consulta, no 50.
  - **Propuesta**: probarlo con la clave real. Si resulta 25, el aviso diría "admite hasta 25" (la causa la informa el sistema, como pide FR-018), hasta tener el proveedor de producción.
  - **Alternativa**: partir los recorridos grandes en bloques, con un resultado peor y más consultas.
- **P9. Matriz de distancias** (pedida en el encargo)
  - En esta entrega ninguna pantalla la usa: la optimización de ORS calcula la suya.
  - **Propuesta**: definirla en el contrato `RoutingService` e implementarla para ORS con tests, porque es poco código y la necesitará un optimizador autoalojado.
  - **Alternativa**: dejar solo la firma y no implementarla hasta que haga falta.
- **P10. Quién lanza el lote de sugerencias y cuántas sedes** (US6)
  - La spec no dice quién lo lanza.
  - **Propuesta**: el staff de EcoLink (todas las organizaciones o una) y el ADMINISTRADOR de cada organización (solo las suyas). La organización que programa no lanza lotes sobre sedes de sus clientes; las confirma una a una desde "Sedes por confirmar".
  - **Límite de la política de Nominatim**: el lote se admite como tarea puntual. Si hay miles de sedes, o hay que repetirlo seguido, hará falta otro proveedor de geocodificación antes de producción.
- **Cambios visibles respecto a la 012**, ya implícitos en la spec, para que el usuario los tenga presentes:
  - **(a)** El total de km pasa a marcarse "parcial" también cuando falta el regreso y la base tiene ubicación (FR-011). Hoy un regreso vacío no lo hace parcial.
  - **(b)** "Sugerir orden" trabaja sobre lo guardado: con cambios sin guardar, pide guardar primero (R9).
  - **(c)** El worker de colas pasa a escuchar también las colas `geo-routing` y `geo-geocode`. Es un cambio de `compose.yaml` que hay que replicar en el despliegue (memoria `project_infra_produccion_carga_masiva`).

### Decisiones del usuario sobre P1–P10 (2026-11-09)

- **P1**: la ubicación anterior se conserva como "anterior, no vigente" y **no** cuenta para km ni optimización.
- **P2** (técnico, se adopta la propuesta): un descargue en planta sin ubicación y sus recolecciones quedan fuera de la optimización, al final y marcados.
- **P3**: cualquier organización que programa puede sobrescribir la confirmación de otra. Queda registrado quién lo hizo, y solo la confirmación del dueño de la sede bloquea.
- **P4**: "Sugerir orden" puede agregar o juntar visitas a una planta para respetar la capacidad, y lo muestra claramente.
- **P5**: el centro del municipio se geocodifica al vuelo y se guarda en caché un año.
- **P6**: las sedes "por confirmar" aparecen en el mapa de pendientes con marcador hueco, y se pueden seleccionar por área.
- **P7**: sin la base confirmada, "Sugerir orden" pide confirmar la base. Los km entre paradas sí se calculan.
- **P8** (técnico, se adopta la propuesta): se prueba con la clave real. Si el límite resulta de 25 recolecciones, el aviso lo dice.
- **P9** (técnico, se adopta la propuesta): la matriz se define en el contrato y se implementa para ORS con tests.
- **P10**: pueden lanzar lotes el staff de EcoLink (todas las organizaciones o una) y el ADMINISTRADOR de cada organización (solo las suyas). La organización que programa confirma una a una.

## Complexity Tracking

| Elemento | Por qué hace falta | Alternativa más simple rechazada |
|---|---|---|
| Contratos y adaptadores en `app/Services/Geo` | FR-020 y SC-007: cambiar de proveedor sin tocar pantallas ni datos | Llamar a ORS y Nominatim directo: cada cambio de proveedor toca todo |
| Job de km con firma por tramo y descarte por versión, sin subir la versión | FR-009 (guardar nunca espera al servicio), FR-010 (manual se conserva), SC-002 y la concurrencia de la 012 | Sincrónico en el `PUT`: bloquea el guardado y mantiene el `lockForUpdate` durante una llamada HTTP |
| Throttle global con candado en lugar del middleware `RateLimited` | Política de Nominatim (1 por segundo para toda la aplicación), compartido con la llamada sincrónica | `RateLimited`: cada `release` cuenta como intento con `--tries=3`; un job por sede satura la cola |
| `shipments` de VROOM con evaluación propia de la propuesta | FR-016 (descarga en su planta) y US4-4 (explicar lo que no cumple); VROOM no da motivos en modo optimización | `jobs` con `pickup`: la carga iría a la base; sin evaluación propia no hay "por qué" |
| Geometría guardada por tramo | Mapa sin gastar cuota ni depender del servicio, alineado con el km | Pedirla al mostrar: gasta cuota en cada apertura y falla con el servicio caído |
| 3 dependencias de frontend | Mapa (US1, US3, US5) y selección por área (US5) | Sin biblioteca de mapa no hay mapa; el rectángulo propio queda como plan B |
