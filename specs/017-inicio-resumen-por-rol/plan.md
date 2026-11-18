# Implementation Plan: Pantalla de Inicio con resumen de pendientes por rol

**Branch**: `017-inicio-resumen-por-rol` (se trabaja sobre `main`) | **Date**: 2026-11-17 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `/specs/017-inicio-resumen-por-rol/spec.md`

## Summary

Inicio deja de ser una tarjeta de bienvenida y muestra las tarjetas de pendientes que le aplican a cada usuario, agrupadas por módulo y con enlace a la vista donde se resuelven. Un endpoint nuevo, `GET /api/admin/home-summary`, decide en el servidor qué tarjetas aplican (permiso, módulo habilitado, audiencia staff/tenant y perspectiva de negocio) y las cuenta reutilizando el mismo alcance de cada listado destino, con fallo aislado por tarjeta. Para que el número coincida con lo que se ve al hacer clic, se agrega el filtro "Esperando mi decisión" (`awaiting=me`) a tres listados y las vistas destino aprenden a leer su filtro o fecha desde la URL. Sin cambios de esquema.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19, Next.js 16 + Solito (frontend web)

**Primary Dependencies**: Sanctum, Eloquent; Tailwind + shadcn/ui (ya en uso), `CatalogStatCard`, `findPageModule` (commit 3796bf0)

**Storage**: PostgreSQL 17, solo lectura; sin migraciones

**Testing**: Pest (backend, `--parallel` en la suite completa), Vitest + Testing Library (frontend)

**Target Platform**: web (navegador de escritorio y celular); la lógica de datos queda sin JSX para reutilizarla en Expo

**Project Type**: aplicación web (monorepo `backend/` + `frontend/`)

**Performance Goals**: Inicio con sus tarjetas en < 2 s con los datos locales (SC-004); una sola petición al servidor (FR-014)

**Constraints**: conteos idénticos al `total` de la vista destino (SC-002); aislamiento multi-tenant (SC-003); sin datos personales en la respuesta (FR-013, Ley 1581); vistas antiguas de programación suelta sin cambios (decisión del usuario)

**Scale/Scope**: 15 tarjetas (12 de cliente + 3 de plataforma), 1 endpoint nuevo, 4 parámetros nuevos en listados, 7 vistas que leen la URL, 1 pantalla nueva

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principio | Estado | Cómo se cumple |
|---|---|---|
| I. Esquema como fuente de verdad | ✅ | No hay cambios de esquema. Los estados y columnas usados (`transport_statuses`, `service_statuses`, `unload_request_statuses`, `intermediary_technical_status_id`, `organization_statuses`) se verificaron en seeders y modelos; se contrastan con `esquema-bd` al implementar los scopes. |
| II. Trazabilidad | ✅ | Tests y commits citan la spec 017, sus FR/aclaraciones y las specs de origen de cada regla de alcance (007–016, spec 008/009 para la cadena). No hay CU-XXX formal para Inicio en el repo de docs; se señala en el cierre para que el usuario decida si se registra. |
| III. No reinterpretación silenciosa | ✅ | Las cuatro discrepancias del código con la spec se consultaron (aclaraciones 3–6) y la 7 se registró como consecuencia. Los dos puntos que quedaron abiertos en el diseño se resolvieron en las aclaraciones 8 y 9. |
| IV. TDD | ✅ | Cada tarjeta y cada scope nuevo empieza con su test que falla; el invariante conteo = `total` del listado es un test por tarjeta. |
| V. Revisión de seguridad | ⚠️ obligatoria | Toca aislamiento multi-tenant (conteos entre organizaciones) y la audiencia staff/tenant. Revisión con `especialista-seguridad` antes de cerrar. |

**Puntos abiertos resueltos (aclaraciones 8 y 9, 2026-11-17)**: el enlace de "Descargues por resolver" pasa `?since=30d` y la vista lo respeta e indica el filtro, sin cambiar su comportamiento por defecto; un descargue APPROVED cuenta como en curso para el Generador hasta que se reciba.

**Re-check post-diseño**: sin violaciones nuevas. El endpoint de resumen no amplía el alcance de ningún listado; los scopes `awaiting*` se aplican encima de `visibleTo`/`accessibleBy`.

## Project Structure

### Documentation (this feature)

```text
specs/017-inicio-resumen-por-rol/
├── spec.md              # aclaraciones 1–9
├── plan.md              # este archivo
├── research.md          # R1–R9
├── data-model.md        # catálogo de tarjetas y scopes nuevos (sin esquema)
├── quickstart.md
├── contracts/api.md     # GET /api/admin/home-summary + parámetros awaiting=me / active=0
├── checklists/requirements.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── app/Http/Controllers/Api/Admin/HomeSummaryController.php      # nuevo
├── app/Services/HomeSummary/                                     # nuevo
│   ├── HomeSummaryService.php        # visibilidad + fallo aislado por tarjeta
│   ├── HomeSummaryCard.php           # contrato de tarjeta (key, módulo, permiso, audiencia, perspectiva)
│   └── Cards/*.php                   # una clase por tarjeta
├── app/Models/{WasteServiceRequest,UnloadRequest,WasteTreatmentApproval}.php   # scopes awaiting*
├── app/Http/Controllers/Api/Admin/{ServiceRequest,UnloadRequest,WasteTreatmentApproval,Organization}Controller.php  # parámetros nuevos
├── app/Http/Controllers/Api/Admin/{CollectionRoute,UnloadReception}Controller.php  # extraer alcances a métodos reutilizables
├── routes/api.php                                                # GET admin/home-summary
└── tests/Feature/HomeSummary/*.php, tests/Feature/AwaitingDecision/*.php

frontend/
├── packages/app/features/home/{api.ts,types.ts}                  # fetchHomeSummary, sin JSX
├── apps/next/features/home/{HomeScreen,HomeSummaryCard,HomeShortcuts}.tsx  # reemplaza WelcomeScreen
├── apps/next/components/catalog/CatalogStatCard.tsx              # modo href
├── apps/next/config/sidebar-visibility.ts                        # getVisibleSidebarGroups extraído de app-sidebar.tsx
├── apps/next/app/(dashboard)/page.tsx
└── apps/next/app/(dashboard)/admin/{collection-routes,service-requests,unload-requests,unload-requests/agenda,treatment-approvals,unload-receptions,organizations}/page.tsx + sus screens  # leer filtro/fecha de la URL
```

**Structure Decision**: monorepo existente. Backend: controlador delgado y un servicio con una clase por tarjeta, para probar cada una por separado y aislar fallos. Frontend: pantalla nueva en `apps/next/features/home/`, datos en `packages/app/features/home/` (reutilizable en Expo).

## Complexity Tracking

Sin violaciones de la constitución que justificar.
