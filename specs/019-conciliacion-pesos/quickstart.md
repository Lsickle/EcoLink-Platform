# Quickstart — validar la spec 019

## Requisitos previos

- Sail levantado (`backend-laravel.test-1`, pgsql, redis, mailpit, `laravel.queue`).
- Migraciones y seeders al día:
  - `vendor/bin/sail artisan migrate`
  - `vendor/bin/sail artisan db:seed --class=PermissionSeeder`
  - `vendor/bin/sail artisan db:seed --class=RolePermissionSeeder`
  - `vendor/bin/sail artisan db:seed --class=ConciliationStatusSeeder`
  - `vendor/bin/sail artisan db:seed --class=ConciliationWorkflowSeeder` (también al desplegar)
- Datos de la spec 015 en la base local (memoria del proyecto):
  - recorridos 12 y 13 finalizados;
  - tolerancia del Gestor G 5 % y de la organización 20 3 %;
  - usuarios `qa-operaciones-g` (49), `qa-conductor-s` (50) y `qa-admin-caribe` (51), con contraseña `Password1`;
  - `s12-s-admin` (Subgestor S12).
- Hay **1** recepción con un grupo fuera de tolerancia. Para los escenarios 3 y 4 hace falta otro grupo fuera de tolerancia en un descargue EXTERNAL; se crea con el escenario de la spec 015 (`tests/Support/UnloadReceptionScenario.php`) o en el navegador.

## Pruebas automáticas

```bash
cd backend
vendor/bin/sail artisan test --compact tests/Feature/Conciliation
vendor/bin/sail artisan test --compact --filter=UnloadsToResolveCard
cd ../frontend && npx vitest run apps/next/features/admin/conciliations packages/app/features/admin/conciliationApi.test.ts
```

## Escenarios (navegador)

1. **Bilateral, US1**:
   - Como Logística del transportador, en "Conciliación de pesos", pestaña "Por conciliar", abrir el grupo y proponer 480 kg con motivo y un PDF. Queda Abierta, esperando al gestor, y llega el correo a Mailpit.
   - Como Operaciones del gestor, en "Esperan mi respuesta", rechazar y contraproponer 470 kg. Proponer 480 kg debe dar el error "igual a la rechazada".
   - Como transportador, aceptar. Queda Acordada en 470 kg y llega el correo a quien propuso los 470.
   - El MDE (PDF y hash) y el peso de báscula de la recepción no cambian.
2. **Turno, US1 4**: mientras espera al gestor, el transportador no ve los botones Aceptar ni Contraproponer. Por API, responde 403.
3. **Una sola parte, US3**: en un descargue EXTERNAL fuera de tolerancia, el transportador registra 455 kg sin archivo: error de evidencia obligatoria. Con un PDF queda Acordada al instante, marcada "de una sola parte".
4. **Dentro de tolerancia o recepción abierta, US1 6**: el grupo no aparece en "Por conciliar". El POST directo responde 422.
5. **Aislamiento, US2 3**: un usuario de una tercera organización abre `/admin/conciliations/{uuid}` y la descarga de una evidencia: los dos dan el mismo 404 que un uuid inventado.
6. **Staff, US2 5**: ve las pestañas "Abiertas" y "Acordadas" de todas las organizaciones, sin botones de acción. El POST responde 403.
7. **Concurrencia, FR-019**: con dos pestañas del gestor, aceptar en una y contraproponer en la otra. La segunda muestra "la conciliación cambió, recarga".
8. **Inicio, FR-023**: la tarjeta "Conciliaciones de peso" cuenta lo que espera respuesta y lo que falta conciliar, y enlaza a la pestaña correcta. "Descargues por resolver" ya no muestra el contador de 30 días.
9. **Spec 015, FR-022**: en el detalle de la recepción y del recorrido, el grupo muestra "Por conciliar", luego "Conciliación abierta" y luego "Acordada: 470 kg", con enlace.
10. **Coma decimal**: proponer "470,5" guarda 470.500.
