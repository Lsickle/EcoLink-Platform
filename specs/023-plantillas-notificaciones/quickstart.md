# Quickstart: validar la spec 023

## Preparación

```bash
cd backend
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed --class=NotificationEventSeeder
./vendor/bin/sail artisan db:seed --class=PermissionSeeder
./vendor/bin/sail artisan db:seed --class=RolePermissionSeeder
./vendor/bin/sail artisan queue:restart
```

## Tests

```bash
docker compose exec -T laravel.test php artisan test --compact --filter='NotificationTemplate|NotificationEvent|Inbox'
cd ../frontend/apps/next && npx vitest run notification && npx tsc --noEmit -p .
```

## Escenarios en navegador (como staff ADMINISTRADOR)

1. **Migración sin cambio**: tras migrar, una solicitud de servicio deja la misma notificación de antes; el correo igual.
2. **US1**: en Administración → Notificaciones, editar el título de "Solicitud de servicio enviada" con una variable; vista previa; "Probar en mi bandeja" → aparece con etiqueta "Prueba"; guardar → la siguiente solicitud usa el texto nuevo. Variable inventada → no se guarda.
3. **US2**: desactivar "Residuo adicional agregado" → al ocurrir no aparece en la campana pero el correo llega; intentar desactivar "Certificado disponible" (crítico) → rechazo.
4. **US3**: limitar "Distribución por distribuir" a Logística → un Administrador con el permiso deja de verlo en la campana pero recibe el correo.
5. **US4**: editar dos veces, restaurar la primera → historial con 3 versiones y la siguiente notificación con ese texto.
6. **Acceso**: un ADMINISTRADOR de una organización cliente y un usuario sin permiso no ven el menú; por URL o API → 404.
