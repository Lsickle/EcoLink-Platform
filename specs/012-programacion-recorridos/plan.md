# Implementation Plan: Programación de recorridos de recolección (primera entrega)

**Branch**: `012-programacion-recorridos` (se trabaja sobre `main`, como en las specs 004–011) | **Date**: 2026-11-09 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/012-programacion-recorridos/spec.md`

## Summary

Un **recorrido** es un vehículo con conductor, auxiliar y base que hace recolecciones y descargues en orden; un vehículo puede hacer varios al día. Lo programa la organización a la que le toca: el Gestor en el flujo directo, el Subgestor en la cadena y en la delegada. El Gestor de la cadena lo ve en solo lectura, filtrado a lo suyo.

**Enfoque técnico** (detalle en [research.md](research.md)):
- **Modelo (R1)**: se amplía `transport_routes` (`route_kind = TRIP`) y `transport_route_stops` (recolección/descargue, ejecución, km). Cada recolección sigue siendo una `transport_schedule` con sus ítems. Así se reutilizan:
  - el índice de "residuo no programado dos veces";
  - `manifest_loads` por programación (spec 013);
  - las pantallas actuales, que conviven (las rutas `GROUP` no cambian).
- **Quién programa (R2)**: `waste_service_requests.flow_type`, que se fija al enviar y se rellena en las solicitudes existentes. Un servicio `SchedulingAuthorization` reemplaza la regla actual también en las pantallas viejas. La Modalidad 3 se conserva, pero solo la autoriza la organización a la que le toca programar.
- **Capacidad (R4)**: `vehicles.max_volume_m3`. La conversión de unidades se hace solo en el backend y se guarda por residuo programado. El exceso solo advierte.
- **Descargue (R5, R16, R17)**: al confirmar se crea una Solicitud de Descargue por planta, con líneas ligadas a cada residuo programado.
  - Cada Generador ve en ella solo lo suyo y recibe el correo de la cita.
  - Reprogramar devuelve la Solicitud de Descargue a "Enviada" y anula su cita.
  - Si la planta sale del recorrido, su Solicitud de Descargue y su cita se cancelan.
  - Hay un estado nuevo `CANCELLED`.
- **Ejecución web (R6)**: En ruta → Recogido (cantidad real) o No recogido (con motivo; libera los residuos) → Descargado → Finalizado.
- **Concurrencia (R8)**: `version` con `expected_version`; responde 409.
- **Escala (R9)**: totales precalculados en el recorrido, pendientes paginados y diff de paradas.
- **Frontend (R10)**:
  - tablero del día propio con un carril por vehículo, más el editor del recorrido;
  - arrastre con `@dnd-kit/core@6.3.1`, `@dnd-kit/sortable@10.0.0` y `@dnd-kit/utilities@3.2.2` (versiones exactas, aprobadas por el usuario tras la revisión de stack-advisor), con botones y número de posición como alternativa.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript / React 19 / Next.js 16 (Solito)

**Primary Dependencies**:
- **Backend**: Sanctum, motor de Workflow propio, Notifications en cola con la plantilla EcoLink 360.
- **Web**: shadcn/ui, Tailwind y `ConflictError`. Se agrega `@dnd-kit` (nuevo).

**Storage**: PostgreSQL 17, con migraciones aditivas:
- columnas nuevas en `transport_routes`, `transport_route_stops`, `transport_schedules`, `transport_schedule_items`, `vehicles`, `waste_service_requests`, `unload_requests` y `unload_request_items`;
- un índice único parcial por (recorrido, planta);
- un UNIQUE diferible de orden de parada;
- el backfill de `flow_type`;
- estados y transiciones nuevos en los seeders.

**Testing**: Pest (Feature), Vitest + Testing Library

**Target Platform**: web (panel admin)

**Project Type**: monorepo web

**Performance Goals**:
- SC-001: armar 20 recolecciones en menos de 10 min.
- SC-002: tablero de 10 vehículos y 200 recolecciones en menos de 3 s, con una consulta de vehículos y otra de recorridos.
- Hasta 150 paradas por recorrido.

**Constraints**:
- **Aislamiento entre organizaciones**:
  - el Gestor de la cadena ve solo sus recolecciones y plantas;
  - el Generador ve solo lo suyo en la Solicitud de Descargue agrupada;
  - en la delegada, el Gestor no ve nada;
  - se mantiene la máscara de las specs 006 y 011.
- Las pantallas viejas siguen funcionando (FR-033), con dos excepciones:
  - la regla de quién programa (SC-007 ajustado);
  - las recolecciones que pertenecen a un recorrido solo se gestionan desde el planificador.

**Scale/Scope**: unas 8 migraciones y 4 seeders; un controlador y 3 o 4 servicios nuevos; 2 notificaciones nuevas y 2 ajustadas; 4 controladores ajustados (TransportSchedule, TransportRoute, UnloadRequest, ServiceRequest); 2 pantallas web nuevas (tablero y editor) y 4 ajustadas (vehículo, detalle de la Solicitud de Cargue, Calendario y pendientes).

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se revisaron `esquema-bd` y las migraciones reales. Los gaps (columnas nuevas y el estado CANCELLED de la Solicitud de Descargue) están declarados en `data-model.md`. Al cerrar se actualiza la skill. |
| II. Trazabilidad | ✅ Se citan spec 012 FR-xxx, spec 011 (decisiones 9 y 10), spec 010 (decisión 16), spec 009, D-PRG-xx y RN-RCP-015. |
| III. No reinterpretación | ✅ Las decisiones 1 a 13 y D3, D4, D5 y D7 son del usuario. Los supuestos S1, S2, S6 y S8 se le señalan explícitamente. Una consecuencia se le señala antes de las tareas: en la cadena, la sede de la cita puede revelar al Gestor (ver más abajo). |
| IV. TDD | ✅ Cada tarea empieza con el test que falla. |
| V. Seguridad | ✅ Toca autorización por organización, vistas filtradas entre organizaciones y la máscara. `especialista-seguridad` revisa antes de cerrar. |
| Dependencia nueva | ✅ `@dnd-kit`: el usuario la aprobó y stack-advisor la verificó el 2026-11-09. |

**Resultado**: pasa. Se re-evaluó después del diseño y no hubo cambios.

## Project Structure

### Documentation (this feature)

```text
specs/012-programacion-recorridos/
├── spec.md
├── plan.md
├── research.md          # R1–R17, decisiones y supuestos
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── database/migrations/2026_11_09_*                         # recorrido, paradas, ítems reales, m³, flow_type (+backfill), UR por planta
├── database/seeders/{TransportRouteWorkflowSeeder (nuevo), TransportScheduleWorkflowSeeder, UnloadRequestStatusSeeder, UnloadRequestWorkflowSeeder}.php
├── app/Models/{TransportRoute, TransportRouteStop, TransportSchedule, TransportScheduleItem, Vehicle, WasteServiceRequest, UnloadRequest, UnloadRequestItem}.php
├── app/Services/SchedulingAuthorization.php                  # nuevo (quién programa + Modalidad 3)
├── app/Services/LoadMeasurementService.php                   # nuevo (conversión kg/m³)
├── app/Services/CollectionRouteService.php                   # nuevo (guardar/diff, confirmar, reprogramar, cancelar, ejecutar)
├── app/Services/UnloadRequestAutomationService.php           # + syncForRoute; corrige planned_arrival_at
├── app/Services/TransportScheduleWorkflowService.php         # FIN ya no libera ítems
├── app/Policies/CollectionRoutePolicy.php                    # nuevo
├── app/Http/Controllers/Api/Admin/CollectionRouteController.php   # nuevo
├── app/Http/Controllers/Api/Admin/{TransportScheduleController, TransportRouteController, UnloadRequestController, ServiceRequestController, VehicleController}.php
├── app/Notifications/{CollectionScheduleNotification, CollectionRemovedByGeneratorNotification}.php  # nuevas
└── tests/Feature/Admin/CollectionRoute*Test.php

frontend/
├── apps/next/package.json                                    # + @dnd-kit (exactas)
├── packages/app/features/admin/{api.ts, types.ts}
└── apps/next/features/admin/
    ├── collection-routes/   # nuevo: RoutesBoardScreen, RouteEditorScreen, PendingItemsPanel, StopList (dnd), CapacityBar
    ├── service-requests/ServiceRequestDetailScreen.tsx   # bloque de recolecciones del Generador
    ├── vehicles/            # capacidad m³
    ├── unload-requests/     # vista filtrada del Generador
    └── transport-schedules/ # Calendario y pendientes sin residuos ya programados; guardas
```

**Structure Decision**: el monorepo existente. La única carpeta nueva es `collection-routes/`.

## Orden de implementación sugerido

1. **Fundación**:
   - migraciones;
   - `flow_type` y su backfill;
   - `SchedulingAuthorization` aplicada también al `store()` viejo: arregla la deuda de la spec 011 (en la delegada no podía programar nadie);
   - `LoadMeasurementService`;
   - m³ del vehículo.
2. **US1, US3, US4 en backend**: crear y editar recorridos (diff, orden, descargue asignado, exclusivo, capacidad, advertencias) y la vista de solo lectura del Gestor.
3. **US2 en backend**: el tablero y las pendientes paginadas.
4. **US5 en backend**:
   - confirmar, reprogramar y cancelar;
   - `syncForRoute` (Solicitud de Descargue por planta, vuelta a Enviada, anulación de la cita, CANCELLED);
   - los correos;
   - las guardas en las pantallas viejas.
5. **Vista del Generador**: sus recolecciones en la Solicitud de Cargue y lo suyo en la Solicitud de Descargue agrupada (R16).
6. **US6 y US8 en backend**: ejecución y km.
7. **Web**:
   - api y tipos;
   - tablero, editor (con dnd) y pendientes;
   - vehículo, detalle de la Solicitud de Cargue y vista de la Solicitud de Descargue;
   - ajustes del Calendario.
8. **Cierre**:
   - `especialista-seguridad`;
   - `qa-test-runner`;
   - `/code-review`;
   - quickstart en el navegador;
   - actualizar `esquema-bd` y la memoria.

## Decisión adicional del usuario (2026-11-09)

- **D9, cadena y cita en planta**: en la cadena, el Generador ve la fecha y el estado de la recepción de sus residuos, **sin el nombre ni la dirección de la planta**, para conservar la máscara de la spec 011. En el flujo directo la ve completa. Aplica a la Solicitud de Descargue agrupada (R16), al correo de la cita y al bloque de recolecciones de la Solicitud de Cargue.
- **D10 (confirmadas durante la implementación)**:
  - El Gestor de la cadena ve los recorridos solo desde Confirmado; los Borradores no los ve.
  - En la delegada se descarga solo en plantas del Subgestor.
  - La máscara de la planta de D9 aplica también a la delegada: se oculta en todo flujo que no sea directo.
  - La sede de descargue no se filtra por tipo de sede: se aceptan todas las sedes activas propias. Queda como deuda hasta confirmar qué tipos de sede reciben residuos.
  - Las sedes del Gestor (cadena) se limitan a las que reciben residuos de esas solicitudes según su evaluación o tratamiento aprobado. Esto sale de un hallazgo de seguridad: el transportista de la Modalidad 3 no debe ver oficinas del Gestor.

## Complexity Tracking

| Elemento | Por qué hace falta | Alternativa más simple rechazada |
|---|---|---|
| Ampliar `transport_routes`/`stops` en vez de tablas nuevas | Reutiliza la unicidad de residuos, `manifest_loads` y las pantallas viejas | Tablas nuevas: duplicarían la regla y romperían FR-033 |
| `flow_type` persistido | FR-014: el flujo no puede cambiar tras enviar | Calcularlo: depende de evaluaciones editables |
| Solicitud de Descargue por planta con líneas por residuo | Decisión 8 y D4 (cada Generador ve lo suyo) | Una por recolección: incumple la decisión 8 |
| Dependencia `@dnd-kit` | D7: arrastrar decenas de paradas | Solo botones: lo descartó el usuario |
