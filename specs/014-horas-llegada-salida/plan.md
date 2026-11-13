# Implementation Plan: Horas de llegada y salida por punto del recorrido, y residuo adicional en el punto

**Branch**: `014-horas-llegada-salida` (se trabaja sobre `main`) | **Date**: 2026-11-11 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/014-horas-llegada-salida/spec.md`

## Summary

- **Marcas de paso**: cada llegada y cada salida de un punto del recorrido queda como una marca inmutable con la hora del servidor (tabla nueva `transport_route_checkpoints`, solo inserción salvo la anulación con motivo).
- **Inicio y fin**: la salida del punto de inicio pone el recorrido En ruta, y la salida del último punto lo finaliza.
- **Orden estricto**: la llegada va antes del resultado del punto, y el resultado antes de la salida. La salida de un punto con manifiesto exige el manifiesto firmado.
- **Manifiesto de cargue (plantilla v3)**: congela la hora de llegada y muestra todas las horas en hora de Bogotá.
- **Rol Conductor/Auxiliar**: rol de sistema nuevo ligado a una ficha de personal. Ve y ejecuta solo sus recorridos asignados.
- **Residuo adicional**: Logística agrega en el punto un residuo aprobado del Generador. Queda en la solicitud, la carga, el manifiesto y la Solicitud de Descargue, con su marca de inclusión.
- **Recorridos anteriores**: una migración completa sus horas con los datos que ya existen.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19, Next.js 16 + Solito (frontend web)

**Primary Dependencies**: las existentes. Sanctum, barryvdh/laravel-dompdf 3.1.2 (spec 013) y el sistema de notificaciones de Laravel con cola Redis. **Sin dependencias nuevas.**

**Storage**: PostgreSQL 17. Una tabla nueva, columnas nuevas en `transport_personnel` y `waste_service_request_items`, un trigger, una migración de datos y datos sembrados (rol, permisos, workflows).

**Testing**: Pest 4 (Feature y Unit) y Vitest + Testing Library. TDD obligatorio (constitución IV).

**Target Platform**: web (escritorio y celular del conductor). La app Expo queda fuera.

**Project Type**: web application (monorepo `backend/` + `frontend/apps/next` + `frontend/packages/app`)

**Performance Goals**: marcar llegada o salida en < 2 s en un celular con datos (SC-001). Una marca es una inserción más el recálculo del recorrido que ya existe.

**Constraints**:
- hora oficial del servidor (RN-186);
- marcas inmutables (RN-187);
- aislamiento multi-tenant;
- horas siempre en `America/Bogota`;
- manifiestos anteriores intactos (hash congelado).

**Scale/Scope**: recorridos con decenas de puntos; 5 historias, 36 FR; ~10 endpoints nuevos o ajustados; 4 pantallas tocadas (editor/ejecución, listado "Mis recorridos", ficha de personal, detalle del manifiesto) más el PDF.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ⚠️ con gap declarado. `esquema-bd` no tiene entidad de ejecución (lo dice su línea 97). `transport_route_checkpoints`, `transport_personnel.user_id` y las columnas de residuo adicional son nuevas; se declaran en research R1/R6 y data-model, y quedan como tarea de reflejo en el repo de documentación. Se reutiliza el patrón canónico de `vehicle_checkins` para la captura sin conexión. |
| II. Trazabilidad | ✅ CU-035.5, CU-037.3, RN-184 a RN-187, RN-TRA-004 a RN-TRA-008, RN-100, RN-193, RN-195; IDs en tests y comentarios. |
| III. No reinterpretación | ✅ 20 decisiones del usuario registradas en la spec. Desviaciones señaladas: la salida exige manifiesto firmado (endurece la 013) y el backfill identifica sus marcas como "completada al desplegar". |
| IV. TDD | ✅ cada tarea empieza por el test que falla (Pest y Vitest). |
| V. Seguridad | ⚠️ obligatorio: el rol nuevo, el alcance por asignación, las firmas y el vínculo usuario↔ficha tocan autorización y aislamiento. Revisión de `especialista-seguridad` después del backend y antes del frontend, como en la 013. |

**Gate**: pasa, con el gap de esquema declarado y la revisión de seguridad programada.

**Re-check después del diseño**: sin cambios. El diseño no agrega dependencias. Los riesgos de autorización quedan listados en research R7 para la revisión.

## Project Structure

### Documentation (this feature)

```text
specs/014-horas-llegada-salida/
├── plan.md              # este archivo
├── research.md          # R1–R12
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md             # lo genera /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── app/Models/TransportRouteCheckpoint.php                         # nuevo
├── app/Services/CollectionRouteCheckpoints.php                     # nuevo: llegar, salir, anular, auto-finalizar
├── app/Services/CollectionStopAdditionalWaste.php                  # nuevo: elegibles, agregar, retirar
├── app/Services/CollectionRouteExecution.php                       # start crea la salida del inicio; collect/notCollected/unload exigen llegada
├── app/Services/ManifestLoadIssuer.php, ManifestLoadPdfRenderer.php # arrived_at, Bogotá, v3, added_on_site
├── app/Services/TransportPersonnelUserLink.php                     # nuevo: ligar/desligar cuenta
├── app/Policies/CollectionRoutePolicy.php, ManifestLoadPolicy.php  # execute(), alcance por asignación
├── app/Http/Controllers/Api/Admin/CollectionRouteController.php    # arrive, depart, void, additional-wastes; finish → 410
├── app/Http/Controllers/Api/Admin/TransportPersonnelController.php # user link
├── app/Notifications/AdditionalWasteAddedNotification.php          # nuevo: aviso a la planta
├── database/migrations/2026_11_13_00000x_*.php                     # tabla + trigger, columnas, backfill
├── database/seeders/{Role,Permission,RolePermission,TransportRouteWorkflow,TransportScheduleWorkflow,ManifestLoadWorkflow}Seeder.php
├── resources/views/pdf/manifest-load.blade.php                     # v3
└── tests/Feature/{Admin,Pdf}/…, tests/Unit/…

frontend/apps/next/
├── features/admin/collection-routes/  # StopList, EditorScreen, CheckpointVoidDialog, AdditionalWasteDialog, MyRoutesScreen
├── features/admin/transport-personnel/ # sección "Cuenta de usuario"
├── features/admin/manifest-loads/      # arrived_at y marca de inclusión
├── config/sidebar-nav.tsx              # "Mis recorridos"
└── app/(dashboard)/admin/my-routes/page.tsx
frontend/packages/app/features/admin/{api.ts,collectionRouteTypes.ts}
```

**Structure Decision**: monorepo existente; las pantallas web van en `frontend/apps/next/features/admin/` (ubicación real ya usada, memoria `project_programacion_logistica_calendario`). El cliente API y los tipos van en `frontend/packages/app`.

## Orden de construcción

1. **Base de datos**: tabla de marcas con trigger, columnas nuevas, seeders de rol, permisos y workflows, y backfill (tests de esquema, trigger e idempotencia).
2. **Marcas y orden estricto** (US1): servicio y endpoints, `start` ajustado, auto-finalizar, `finish` → 410.
3. **Manifiesto v3** (US2): snapshot, presenter, PDF.
4. **Anulación** (US4).
5. **Rol Conductor/Auxiliar** (US3): policies, alcance del listado, vínculo con la ficha, firmas.
6. **Residuo adicional** (US5): elegibles, agregar, retirar, descargue, aviso a la planta, manifiesto.
7. **Revisión de `especialista-seguridad`** sobre el backend; se cierran los hallazgos antes de seguir.
8. **Frontend**: ejecución en el editor, diálogos, "Mis recorridos", ficha, manifiesto.
9. **Cierre**: suite completa, `/code-review`, quickstart en el navegador, reflejo de la tabla y las columnas nuevas en `esquema-bd` del repo de documentación.

## Complexity Tracking

| Riesgo o complejidad | Por qué es necesario | Alternativa más simple descartada porque |
|---|---|---|
| Tabla nueva solo inserción con trigger | RN-187 y el historial de anuladas (FR-015) | Columnas en `transport_route_stops`: pierden la hora original al anular |
| Permisos nuevos y método `execute()` en la policy | El rol no debe heredar `transport_schedules.update` (editar, confirmar, km) ni ver todo el transportador | Reusar `.update`: abre la planificación al conductor (riesgo R7) |
| `transport_personnel.user_id` | Ligar usuarios nuevos y existentes sin re-apuntar personas | `users.person_id`: choca con los únicos globales de `people` |
| Línea de descargue insertada sin re-sincronizar | Decisión 20: no anular la aprobación ni la cita | `syncForRoute`: devuelve la solicitud a Enviada (D5) |
