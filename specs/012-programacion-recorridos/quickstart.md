# Quickstart: validar la spec 012

## Preparación

- Backend arriba (`docker compose up -d` en `backend/`) y migraciones + seeders al día:
  `docker compose exec -T laravel.test php artisan migrate --seed --no-interaction` (seeders de estados y workflows idempotentes: `TransportScheduleWorkflowSeeder`, workflow nuevo `TRANSPORT_ROUTE`, `UnloadRequestStatusSeeder` con `CANCELLED`). La migración de datos fija `flow_type` en las solicitudes no Borrador.
- Worker reiniciado tras el cambio (`docker compose restart laravel.queue`); correos en Mailpit, http://localhost:8025.
- Frontend: `yarn dev` en `frontend/apps/next`; planificador en `/admin/collection-routes` (menú Programación Logística).
- Datos (usuarios de `DemoUsersSeeder`; la base local tiene basura de factories, memoria `project_local_db_test_data`):
  - **Gestor G** con dos plantas (P1, P2), dos vehículos (V1 de 1000 kg / 10 m³; V2 sin m³), un vehículo fuera de servicio, dos conductores y un auxiliar; usuarios ADMINISTRADOR y LOGÍSTICA.
  - **Subgestor S** en cadena con G (vínculo activo), con su vehículo, conductor y su propia planta.
  - Generadores A y B vinculados a G (directo) y C vinculado a S.
  - Solicitudes aprobadas (spec 011): 3 directas de A/B (una con 2 residuos, una exclusiva), 1 de cadena de C (S→G), 1 delegada de C (S, Gestor de referencia G). Unidades variadas (KG, TON, LB, LT, M3).

## Pruebas automáticas

```bash
docker compose exec -T laravel.test php artisan test --compact --filter='CollectionRoute|SchedulingAuthorization|LoadMeasurement'
docker compose exec -T laravel.test php artisan test --compact --filter='TransportSchedule|TransportRoute|UnloadRequest|ManifestUnload|ServiceRequest'   # regresión SC-007
cd frontend/apps/next && yarn vitest run features/admin/collection-routes features/admin/transport-schedules features/admin/service-requests
```

La suite completa (`composer test`, en paralelo) solo al cerrar.

## Escenarios manuales

1. **Armar recorrido (US1)**: Logística de G abre el tablero en una fecha, crea un recorrido en V1 (conductor, auxiliar, base por defecto = sede del vehículo), agrega las 3 solicitudes directas como recolecciones y un descargue en P1 → Borrador; las solicitudes salen de pendientes. Agregar solo 1 de los 2 residuos de una → queda "programada parcialmente" y el otro residuo sigue en pendientes. Intentar el mismo residuo en otro recorrido → 422. Quitar el descargue y confirmar → 422 con las recolecciones sin descargue.
2. **Reordenar (US1-2, edge "muchas paradas", D7)**: con 20+ recolecciones, mover paradas arrastrando, con subir/bajar y con el número de posición; con teclado y lector de pantalla los anuncios del arrastre salen en español; guardar y recargar: el orden y la carga a bordo por parada se conservan. Poner un descargue en P1 a mitad y otro en P2 al final → cada recolección queda asignada al primer descargue posterior y la carga baja en cada uno.
3. **Tablero (US2)**: dos recorridos en V1 el mismo día y uno en V2 → cada carril muestra sus bloques en orden de salida con estado, paradas, km y barras kg/m³; V2 muestra "sin capacidad registrada" en m³; el vehículo fuera de servicio no admite recorridos nuevos. Filtrar pendientes por municipio/localidad, seleccionar varias y agregarlas en lote a un recorrido nuevo y a uno existente.
4. **Capacidad (US3)**: en V1, recolecciones que suman 1200 kg (una en TON, otra en LB) y 0,5 m³ en LT → barra kg en rojo con aviso, m³ correcta; un residuo en KG sin medidas → "sin dato de volumen", salvo si su solicitud tiene un único residuo y volumen en la cabecera (S1). Un vehículo con `capacity_unit` distinta de KG/TON → "sin capacidad registrada" (S2). Descargar en una planta que no es la del tratamiento aprobado → solo advertencia (S6). Confirmar igual → se permite.
5. **Quién programa (US4)**: Logística de S ve la solicitud de cadena y la delegada en pendientes y las programa con su vehículo y descargue en una planta de G (cadena) o propia (delegada). Logística de G no ve esas dos en pendientes y un `POST /collection-routes` o `POST /transport-schedules` con ellas → 422 genérico. Un transportador autorizado solo por G tampoco puede programar la de cadena; uno autorizado por S sí (D3). G abre la lista de recorridos: ve el de S en solo lectura (fecha, franja, estado, vehículo, conductor, la recolección de cadena y el descargue en su planta), sin la recolección delegada ni km/carga; botones deshabilitados y `PUT` → 403. Intentar usar un vehículo o conductor de otra organización → 422.
6. **Confirmar y avisos (US5)**: confirmar un recorrido con A y B y descargues en P1 y P2 → Confirmado, dos correos (A y B) con fecha, franja y residuos, y dos Solicitudes de Descargue (una en P1, una en P2) visibles en el Calendario de Recepciones de cada planta con lo que se baja allí.
6b. **UR agrupada: cada Generador ve lo suyo (D4)**: con A y B descargando en P1, la planta aprueba y notifica la cita → A y B reciben cada uno su correo (con su razón social, sin el otro); A abre la UR → ve la cita y solo sus residuos y su sede, sin B, sin código de recorrido; un Generador no incluido → 403; C (cadena) no ve la organización de G en la UR ni en el correo.
7. **Reprogramar y cancelar (US5)**: cambiar la franja de A → solo A recibe correo; cambiar el vehículo → A y B reciben correo y las UR muestran el vehículo nuevo; si P1 ya había aprobado y notificado la cita, su UR vuelve a Enviada, la cita queda cancelada (A y B reciben el correo de cita cancelada) y P1 reaprueba y crea una cita nueva; con la cita aún en Borrador, se anula sin correo (D5); quitar la recolección de B → B recibe aviso, sus residuos vuelven a pendientes y su UR se actualiza (o se cancela con su cita si era la única de esa planta). Cancelar con motivo → residuos a pendientes, correos, UR canceladas. Inactivar el conductor de un Confirmado → `start` falla; reasignarlo con `PUT` sin cancelar → funciona.
8. **Concurrencia (FR-026)**: dos pestañas del mismo recorrido; guardar en una y luego en la otra → aviso "cambió, recargue" (409).
9. **Ejecución web (US6)**: En ruta → ya no se puede cambiar fecha ni vehículo. Marcar A Recogido con cantidad real distinta → la carga a bordo usa la real; marcar B No recogido sin motivo → 422, con motivo → B recibe aviso y sus residuos vuelven a pendientes. Marcar el descargue antes de resolver todas → 422; después → Descargado y la UR de la planta trae las cantidades reales. Finalizar con paradas pendientes → 422; con todas resueltas → Finalizado, solo lectura.
10. **Servicio exclusivo (US7)**: agregar la solicitud exclusiva a un recorrido con otras recolecciones → 422; agregar otra recolección a un recorrido exclusivo → 422; poner un descargue intermedio → 422; recorrido solo con ella y su descargue → se confirma.
11. **Kilómetros (US8)**: ingresar km en tres tramos y dejar uno vacío → acumulado por parada y total marcado "parcial" en el editor y en el bloque del tablero; completar el último → deja de ser parcial.
12. **Generador (FR-018)**: A abre su solicitud → ve fecha, franja, estado de su recolección, placa y conductor; no ve otras paradas ni la planta. C (cadena) no ve a G en ningún campo ni correo.
13. **Convivencia (FR-033, SC-007)**: el Calendario, el Tablero de Despacho, el mapa por localidad y el listado siguen funcionando con las programaciones viejas; los residuos programados en recorridos no aparecen como disponibles en el Calendario; intentar confirmar o mover a una ruta una recolección de recorrido desde la pantalla vieja → 422; el Tablero de Despacho no lista recorridos.
14. **Edge cases**: el Generador cancela una solicitud ya en un recorrido Confirmado → la recolección se quita y Logística recibe aviso; en un recorrido En ruta → la parada queda Cancelada. Bloquear la cartera de A tras programar → confirmar falla indicando la recolección; quitarla y confirmar → funciona. Conductor en dos recorridos que se cruzan → advertencia.
