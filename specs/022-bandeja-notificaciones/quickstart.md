# Quickstart: validar la spec 022

## Preparación

```bash
cd backend
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed --class=NotificationEventSeeder
./vendor/bin/sail artisan queue:restart
```

## Tests

```bash
docker compose exec -T laravel.test php artisan test --compact --filter='Inbox|Notification'
cd ../frontend/apps/next && npx vitest run notifications && npx tsc --noEmit -p .
```

## Escenarios en navegador

1. **US2 + US1**: enviar una solicitud de servicio como generador → el usuario del gestor con permiso de evaluar recibe el correo y, en menos de 60 s, la campana muestra 1; abrirla lleva a la solicitud y el contador baja a 0. Un usuario del gestor sin ese permiso y uno de otra organización no ven nada.
2. **Certificados**: emitir un certificado con Subgestor → el Subgestor recibe "Certificado por habilitar"; al habilitarlo, el generador recibe "Certificado disponible".
3. **US3**: en `/admin/notifications`, filtrar no leídas, por módulo y fechas; archivar y desarchivar; "Marcar todas como leídas".
4. **Permiso retirado**: quitar el permiso al usuario → la notificación deja de verse y de contar; devolverlo → vuelve.
5. **US4**: con la pestaña oculta no hay consultas; al volver, se consulta enseguida.
6. **Depuración**: `php artisan notifications:prune-inbox` borra las leídas o archivadas de más de 30 días, las no leídas de más de 180 y las de usuarios desactivados o borrados (Clarification 20).
