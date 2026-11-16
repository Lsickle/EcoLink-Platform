# Implementation Plan: Reasignación rápida de recorridos y servicios

**Branch**: `016-reasignacion-recorridos` (sobre `main`) | **Date**: 2026-11-14 | **Spec**: [spec.md](spec.md)

## Summary

Una sola acción, "Reasignar", cambia vehículo, conductor o auxiliar:
- **en un recorrido Confirmado**: sin pasar por el editor completo;
- **en plena ruta**: con motivo, abriendo un tramo nuevo (transbordo o cambio de tripulación) que queda en una historia inmutable.

Una segunda acción **traspasa recolecciones pendientes** a otro recorrido, que puede estar en Borrador, Confirmado o En ruta.

Los manifiestos firmados no cambian y muestran el transbordo como anexo. Los pendientes de firma se firman de forma remota por Logística. Quien sale conserva solo lectura de lo suyo. Generadores, plantas y tripulación reciben avisos.

## Technical Context

- **Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16.
- **Primary Dependencies**: las existentes; sin dependencias nuevas.
- **Storage**: PostgreSQL 17. Una tabla nueva (`transport_route_segments`) con trigger y backfill; sin columnas nuevas en tablas existentes.
- **Testing**: Pest 4 y Vitest, con TDD obligatorio.
- **Target Platform**: web, en escritorio y celular.
- **Project Type**: monorepo web.
- **Performance Goals**: reasignar en menos de 1 s; el traspaso de 10 paradas en menos de 2 s, con el recálculo de km en segundo plano como en la 012b.
- **Constraints**:
  - aislamiento entre organizaciones;
  - inmutabilidad de manifiestos y marcas;
  - D9/D10 en los avisos;
  - concurrencia: los dos recorridos de un traspaso se bloquean en orden de id.
- **Scale/Scope**: 5 historias, 2 endpoints nuevos, cambios en policies, presentadores y notificaciones, y 2 diálogos web.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ⚠️ Gap declarado: `transport_route_segments` no está en `esquema-bd`; se refleja al cerrar. |
| II. Trazabilidad | ✅ Decisiones 1–4 y aclaraciones 5–7; RN-100. |
| III. No reinterpretación | ✅ R3 cambia D5 para cambios de recursos y traspasos: confirmado por el usuario (aclaración 8). R6 amplía la aclaración 32 de la 014 por la aclaración 5 (ya decidida). |
| IV. TDD | ✅ |
| V. Seguridad | ⚠️ Revisión obligatoria: cambia la autorización de la tripulación (solo lectura histórica), la regla de firma remota y los traspasos entre recorridos. |

## Project Structure

```text
specs/016-reasignacion-recorridos/  plan.md · research.md (R1–R9) · data-model.md · contracts/api.md · quickstart.md · tasks.md

backend/
├── app/Models/TransportRouteSegment.php
├── app/Services/CollectionRouteReassignment.php   # reassign (CONF/EJEC), tramos (R1, R2)
├── app/Services/CollectionRouteStopTransfer.php   # traspaso (R4)
├── app/Services/{CollectionRouteEditor,CollectionRouteExecution,UnloadRequestAutomationService,ManifestLoadPresenter,ManifestUnloadIssuer}.php
├── app/Models/ManifestLoad.php (allowsRemoteCarrierSignature), app/Policies/{CollectionRoutePolicy,ManifestLoadPolicy}.php
├── app/Notifications/{UnloadRequestResourcesChangedNotification,CrewAssignmentChangedNotification}.php, CollectionScheduleNotification (REASSIGNED)
├── app/Http/Controllers/Api/Admin/CollectionRouteController.php, routes/api.php
└── database/migrations/2026_11_15_*  (tabla de tramos + trigger + backfill)

frontend/apps/next/features/admin/collection-routes/
├── ReassignResourcesDialog.tsx   # vehículo y tripulación, motivo en ruta
├── TransferStopsDialog.tsx       # elegir paradas y recorrido destino
└── RouteSegmentsCard.tsx         # historia de tramos; anexo de transbordo en el manifiesto
```

## Orden de construcción

1. Base: tabla de tramos con trigger y backfill; el tramo `START` en `start`.
2. US1 y US4: `reassign` en CONF y EJEC; Solicitudes de Descargue sin reset (R3); acceso de la tripulación nueva.
3. US3: transbordo (anexo en manifiestos y MDE, R5) y firma remota de pendientes (R6).
4. US2: traspaso (R4).
5. Solo lectura del que sale (R7).
6. US5: avisos (R8).
7. Revisión de seguridad.
8. Web.
9. Cierre: suites, `/code-review`, navegador, `esquema-bd` y commit.

## Complexity Tracking

| Riesgo | Por qué | Alternativa descartada |
|---|---|---|
| Tabla de tramos | Historia inmutable, permisos de solo lectura y firma remota de pendientes | Eventos de auditoría (no se pueden consultar para permisos) |
| Mover la parada entre recorridos | Conservar la programación, sus ítems y su historial | Cancelar y recrear (pierde trazabilidad y cambia el estado de la solicitud) |
| No resetear la UR aprobada (R3) | No dejar sin cita a un vehículo que va en camino | La D5 actual: anula la cita en plena ruta |
