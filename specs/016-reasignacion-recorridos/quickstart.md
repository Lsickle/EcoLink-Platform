# Quickstart: validar la spec 016

## Preparación

- Sail arriba; `php artisan migrate --no-interaction`. Mailpit en http://localhost:8025. `yarn dev` en `frontend/apps/next`.
- Datos: el escenario S12 (Gestor G con `s12-g-log`, las cuentas `qa-conductor1`/`qa-auxiliar1` con contraseña `Password1`, y otro conductor de G con cuenta), más dos recorridos de G: uno Confirmado y otro en Borrador o Confirmado.

## Pruebas automáticas

```bash
cd backend && docker compose exec -T laravel.test php artisan test --compact --filter='RouteReassign|RouteSegment|TransferStops|CollectionRoute|ManifestLoad|UnloadReception'
cd frontend/apps/next && yarn vitest run features/admin/collection-routes features/admin/manifest-loads
```

## Escenarios

1. **Antes de salir (US1).**
   - En un recorrido Confirmado, "Reasignar" el conductor por otro con cuenta.
   - Sigue Confirmado.
   - `qa-conductor1` ya no lo ve en "Mis recorridos" y el nuevo sí.
   - La Solicitud de Descargue muestra al conductor nuevo, sigue Aprobada y conserva su cita.
   - Llegan correos al Generador, a la planta y a los dos conductores.
2. **Sin cuenta (US1).** Elegir un conductor sin cuenta → 422 `CREW_ACCOUNT_REQUIRED`.
3. **Traspaso (US2).**
   - Pasar una recolección pendiente del recorrido A al B (Confirmado): sale de A y entra en B con su descargue.
   - Se recalculan los km y las Solicitudes de Descargue de los dos.
   - El Generador recibe el aviso, con la fecha nueva si cambió.
4. **Traspaso inválido.**
   - Una parada con llegada → 422 `STOP_NOT_TRANSFERABLE`.
   - Un destino Finalizado → 422.
5. **Traspaso a un recorrido En ruta (aclaración 6).** La parada queda antes del primer descargue pendiente y la nueva tripulación la ejecuta.
6. **Transbordo (US3).**
   - Un recorrido En ruta tiene una recolección recogida y firmada y otra pendiente. "Reasignar" con vehículo y conductor nuevos y un motivo.
   - El manifiesto firmado mantiene su huella y muestra el anexo del transbordo.
   - El conductor nuevo ejecuta lo pendiente y el descargue.
   - El MDE muestra el vehículo nuevo y el transbordo.
   - El recorrido muestra dos tramos.
7. **Pendiente sin firmar (aclaración 5).**
   - Un manifiesto en Generado cuando ocurre el transbordo: Logística lo firma de forma remota por el transportador.
   - El encargado firma remoto desde su cuenta.
8. **Cambio de tripulación en ruta (US4).**
   - Las marcas anteriores siguen a nombre de A.
   - B registra las siguientes.
   - A ve en solo lectura sus paradas y los manifiestos que firmó (aclaración 7), y no puede ejecutar.
9. **Aislamiento.** La tripulación no puede reasignar (403). Otra organización recibe 403.
