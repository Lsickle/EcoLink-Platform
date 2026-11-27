# Quickstart: spec 025

```bash
cd backend && ./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed --class=PermissionSeeder && ./vendor/bin/sail artisan db:seed --class=RolePermissionSeeder && ./vendor/bin/sail artisan db:seed --class=TreatmentExecutionWorkflowSeeder
docker compose exec -T laravel.test php artisan test --compact --filter='TreatmentExecution'
```

Escenarios (Operaciones del gestor G, `qa-operaciones-g` / Password1, con una distribución confirmada):
1. Pendientes muestra los residuos con saldo.
2. Crear un tratamiento con 2 residuos, registrar 800 de 1.000 kg y todo el otro, agregar un subproducto, finalizar → saldos 200 y 0.
3. Tratamiento que exige evidencia sin evidencia → rechazo.
4. Cerrar el saldo de 200 kg con justificación.
5. Emitir el certificado de la solicitud: antes de tratar → rechazo con la lista; después → fechas y método del tratamiento.
6. Generador ve "Tratado" con fechas en su solicitud.
7. Intentar anular la distribución → rechazo.
