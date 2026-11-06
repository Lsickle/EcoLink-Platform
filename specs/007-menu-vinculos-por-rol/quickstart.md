# Quickstart: validar el menú de vínculos por rol

## Prerrequisitos

- Contenedores arriba (`backend-laravel.test-1`, `pgsql`) y frontend en `yarn dev` (`frontend/apps/next`).
- Antes de correr tests, ningún `artisan test` huérfano en el contenedor.

## Tests automatizados

```bash
docker exec backend-laravel.test-1 php artisan test --compact --filter=LinkedOrganizations
docker exec backend-laravel.test-1 php artisan test --compact --filter=AuthController   # me() con el código del rol principal
cd frontend/apps/next && npx vitest run features/admin/linked-organizations components/app-sidebar config
cd frontend/apps/next && npx tsc --noEmit -p .
```

Al cerrar: suite backend completa con `php artisan test --parallel` y Vitest completo, uno después del otro.

## Verificación en el navegador

El usuario inicia sesión. No se piden ni se escriben contraseñas.

| Usuario (organización) | Qué comprobar |
|---|---|
| Admin del Generador (org 11, Distribuidora Ejemplo Uno) | Menú: Gestores, Subgestores; sin "Generadores" ni "Gestores Externos Vinculados". En Subgestores aparece Transportes y Logística Verde; el Gestor con el que trabaja ese Subgestor no aparece en ninguna lista. Sin botón de registrar. |
| Admin del Gestor (org 3, EcoTrata) | Menú: Generadores, Subgestores. Generadores: sus clientes, con "Su Generador cliente (como Gestor)". Registrar un Generador cliente y revocarlo. Subgestores: sin botón de registrar. |
| Admin del Subgestor (org 4, ricardo.pena) | Menú: Generadores, Gestores. Gestores: EcoTrata y el Gestor externo marcado. Registrar un Gestor. Reenviar una solicitud de evaluación (spec 006) sigue ofreciendo los mismos Gestores. |
| Organización Gestor + Generador | Agregar el rol Generador a una organización Gestor de prueba: menú con tres entradas en el orden de FR-006; tipo de vínculo distinto en cada fila. |
| Personal de EcoLink | "Generadores por Gestor", "Generadores por Subgestor", "Gestores/Subgestores Vinculados", con todas las organizaciones. Sin entradas por perspectiva. |

Comprobar también que `GET /api/admin/linked-organizations?counterparty=gestores` para el Generador no trae vínculos Subgestor↔Gestor (pestaña Red del navegador).
