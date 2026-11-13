# Quickstart: validar la spec 014

## Preparación

- Backend arriba (`docker compose up -d` en `backend/`), migraciones y seeders al día:
  `docker compose exec -T laravel.test php artisan migrate --seed --no-interaction`.
  - Los seeders de roles, permisos y workflows son idempotentes; deben dejar el rol `CONDUCTOR_AUXILIAR` y los permisos `transport_routes.execute`, `transport_routes.read_assigned` y `transport_routes.void_checkpoint` (data-model §5).
- Worker reiniciado (`docker compose restart laravel.queue`); correos en Mailpit (http://localhost:8025).
- Frontend: `yarn dev` en `frontend/apps/next`. Probar en escritorio y con la emulación de celular (390×844).
- Datos: escenario S12 (memoria `project_local_db_test_data`, contraseña `password`). Gestor G con `s12-g-log` (LOGÍSTICA) y `s12-g-admin`; Generador A (`s12-a-admin`).
  - Crear con `s12-g-admin` un usuario con el rol Conductor/Auxiliar y ligarlo a la ficha del conductor de un recorrido Confirmado de G.
  - Para el residuo adicional: un residuo aprobado del Generador A con el mismo Gestor que no esté en su solicitud.

## Pruebas automáticas

```bash
docker compose exec -T laravel.test php artisan test --compact --filter='RouteCheckpoint|CollectionRouteExecution|CollectionRouteManifest|AdditionalWaste|ConductorAuxiliar|TransportPersonnelUser|ManifestLoadPdf|ManifestCanonical|Backfill'
cd frontend/apps/next && yarn vitest run features/admin/collection-routes features/admin/transport-personnel features/admin/manifest-loads
```

La suite completa (`composer test`, en paralelo) solo al cerrar, con `next dev` apagado (memoria `project_spec013_manifiesto_cargue`).

## Escenarios manuales

1. **Salida del inicio (US1, FR-001)**: con `s12-g-log`, en un recorrido Confirmado, "Registrar salida" → En ruta con la hora. Ya no aparece "Poner en ruta".
2. **Orden estricto (US1, FR-006 a FR-009)**:
   - Recogido sin llegada → 422 "Registre la llegada…";
   - salida sin resultado → 422;
   - llegada → Recogido con cantidades → se genera el manifiesto → salida → 422 `MANIFEST_NOT_SIGNED` con el número y el enlace;
   - firmar los dos → la salida se acepta.
   - Un punto No recogido sale sin manifiesto.
3. **Doble pulsación (FR-005)**: dos pestañas, "Registrar llegada" en ambas → una gana; la otra ve "ya registrada a las HH:MM".
4. **Finalizar solo (FR-010)**: la salida del último punto deja el recorrido Finalizado; no hay botón "Finalizar". `POST …/finish` → 410.
5. **Horas en pantalla (FR-024, FR-027)**: cada punto muestra la hora programada, la llegada, la salida, quién marcó y el tiempo en el punto, en hora de Bogotá aunque el navegador esté en otra zona.
6. **Manifiesto v3 (US2)**: el PDF del punto del escenario 2 muestra "Hora de llegada al punto" y "Hora de generación del manifiesto" (llegada ≤ generación) y el pie "Plantilla v3". "Corregir" cantidades → el manifiesto nuevo trae la misma llegada. Un manifiesto anterior se ve como antes.
7. **Anular (US4)**:
   - con `s12-g-log`, anular una llegada sin resultado (pide motivo) → queda tachada en el historial y se vuelve a registrar;
   - anular la llegada de un punto con manifiesto → 422 "use Corregir";
   - anular una marca con otra posterior vigente → 422;
   - el usuario Conductor/Auxiliar no ve "Anular".
8. **Conductor/Auxiliar (US3)**:
   - entra y ve solo "Mis recorridos" con el recorrido asignado;
   - ejecuta llegada, Recogido con cantidades, firmas y salida;
   - abrir por URL otro recorrido de G → 403;
   - no ve el planificador, ni "Corregir", ni "Agregar residuo adicional";
   - cambiar el conductor del recorrido (en Confirmado) → ya no lo ve.
   - Sin ficha ligada → lista vacía con el aviso.
9. **Residuo adicional (US5)**:
   - con `s12-g-log`, antes de Recogido, "Agregar residuo adicional" → solo aparecen los residuos elegibles;
   - agregar uno → aparece en el punto y en la solicitud de servicio del Generador con "Incluido en sitio a solicitud del Generador";
   - Recogido exige su peso, y el manifiesto lo trae con la marca;
   - con la Solicitud de Descargue ya aprobada: sigue Aprobada con su cita y llega un correo a la planta en Mailpit;
   - planta distinta a la del tratamiento → advertencia;
   - retirar otro agregado con motivo → desaparece de la carga y queda en el historial;
   - Descargado registra su peso en la línea de descargue.
10. **Backfill (FR-026)**: un recorrido Finalizado antes de la migración muestra sus horas con "completada al desplegar". Sus manifiestos no cambian (mismo hash).
11. **Aislamiento (FR-023, SC-005)**: un usuario Conductor/Auxiliar de G no puede ligarse a una ficha de otro transportador, ni ver recorridos, fichas o manifiestos de otra organización (403/404).
