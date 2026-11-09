# Quickstart: validar la spec 011

## Preparación

- Backend arriba (`docker compose up -d` en `backend/`), migraciones y seeders al día:
  `docker compose exec -T laravel.test php artisan migrate --seed --no-interaction` (los seeders de estados y workflow son idempotentes).
- Worker de colas reiniciado tras el cambio (`docker compose restart laravel.queue`) para que los correos usen el código nuevo; Mailpit en http://localhost:8025.
- Frontend: `yarn dev` en `frontend/apps/next`.
- Usuarios de prueba (contraseña en `DemoUsersSeeder`): un Generador vinculado a un Gestor directo y a un Subgestor en cadena con ese Gestor; usuarios Administrador/Operaciones en cada organización.

## Pruebas automáticas

```bash
docker compose exec -T laravel.test php artisan test --compact --filter='ServiceRequest'
cd frontend/apps/next && yarn vitest run features/admin/service-requests
```

## Escenarios manuales

1. **Directo (US1)**: el Generador crea y envía una solicitud al Gestor → el Gestor la ve, la aprueba → queda Aprobada, ítems aceptados, correo al Generador; aparece en Programación de Recolección.
2. **Rechazo y reapertura (US1)**: el Gestor rechaza con motivo → el Generador ve el motivo, reabre, corrige y reenvía → vuelve a estar pendiente del Gestor.
3. **Cadena (US2)**: el Generador envía al Subgestor → el Gestor NO la ve (lista y URL directa: 403) → el Subgestor aprueba → el Gestor la ve, recibe correo y aprueba → Aprobada; correo al Generador y al Subgestor.
4. **Rechazo del Subgestor (US2)**: el Gestor nunca la ve ni recibe correo.
5. **Cartera (US3)**: bloquear cartera Generador↔Subgestor → aparece marcado en la lista de destinatarios, no se puede crear ni enviar.
6. **Revalidación (US4)**: Borrador con fecha pasada o cantidad 0 → el envío falla con el mensaje del ítem; inactivar un vínculo con una solicitud pendiente → aprobar falla, rechazar funciona.
7. **Concurrencia (US4)**: dos pestañas del Gestor con la misma solicitud; aprobar en una y luego en la otra → aviso de que cambió.
8. **Servicio exclusivo (US6)**: marcarlo al crear → se ve en lista, detalle y correos; no se puede cambiar después de enviar.
