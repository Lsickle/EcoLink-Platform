# Quickstart: validar la spec 024

```bash
cd backend
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed --class=PermissionSeeder && ./vendor/bin/sail artisan db:seed --class=RolePermissionSeeder
./vendor/bin/sail artisan queue:restart
docker compose exec -T laravel.test php artisan test --compact --filter='MailHistory'
```

Escenarios (staff `qa019-staff`, Mailpit en http://localhost:8025):

1. Enviar una solicitud de servicio → aparece una entrada por destinatario, Enviado, con línea de tiempo.
2. Pedir recuperación de contraseña → la entrada muestra el código como "••••"; no hay botón de reenviar.
3. Detener Mailpit y disparar un aviso → intentos y Fallido con motivo; levantar Mailpit y reenviar → entrada nueva enlazada.
4. Firmar un manifiesto → el adjunto aparece con nombre, tamaño y huella; reenviar lo vuelve a adjuntar.
5. Exportar con filtros → CSV con esas filas, sin cuerpo; auditoría registrada.
6. ADMINISTRADOR de cliente → sin menú; API 404.
