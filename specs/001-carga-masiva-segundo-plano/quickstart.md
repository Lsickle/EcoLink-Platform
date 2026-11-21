# Quickstart: spec 001 — carga masiva de Generadores en segundo plano

## Prerrequisitos

- `cd backend && vendor/bin/sail up -d`. El worker `laravel.queue` debe escuchar la cola nueva: `--queue=geo-routing,geo-geocode,default,bulk-import` (research R1, R10: después de `default` para no frenar los OTP). **Reiniciar el worker** tras los cambios de código: si lleva mucho tiempo arriba, corre código viejo.
- `vendor/bin/sail artisan migrate`.
- Correo: `MAIL_MAILER=log` o el SMTP local, para ver las invitaciones.
- Un usuario Subgestor o Gestor con `generator_*_relationships.create`, y la cuenta de staff `soporte.ecolink`.
- Apagar `next dev` antes de correr la suite completa del backend (memoria del equipo).

## Escenarios

1. **Respuesta inmediata (US1, SC-001).** Subir una plantilla con 1000 filas válidas → 202 en menos de 5 s con `status = QUEUED`. La pantalla muestra "En cola" y luego "Procesando N de 1000 filas", y se actualiza sola.
2. **Salir y volver (US1-4, SC-002).** Durante el proceso, cerrar la pestaña. Volver a Carga Masiva de Generadores → aparece en "Cargas recientes" con su estado, y al abrirla muestra el resultado completo.
3. **Archivo inválido (US1-5, FR-001).** Subir un .xlsx sin la hoja "Generadores", o un .csv → 422 inmediato con el mensaje de hoy. No aparece en el historial.
4. **Invitación (US2, SC-003).** Un Generador nuevo con `correo_organizacion` válido → el resultado dice "Invitado a a***@dominio" y no muestra ninguna contraseña. En el log de correo hay una invitación con vencimiento a 30 días. Al aceptarla se fija la contraseña y se puede iniciar sesión.
5. **Correo en uso o repetido (US2-3, US2-4).** Dos Generadores nuevos con el mismo correo en el archivo → el primero se crea y el segundo da error de fila. Un correo de un usuario existente → error de fila, y no se crea la organización. En ambos casos el mensaje es el mismo que para un NIT no vinculable (FR-014).
6. **Reanudación (aclaración 1, FR-005).** Con una carga de 300 filas en proceso, matar el worker (`docker restart backend-laravel.queue-1`) a mitad. Al volver, la carga sigue desde donde iba. Ningún Generador queda duplicado y cada administrador tiene una sola invitación (`select user_id, count(*) from user_invitations group by 1 having count(*) > 1` vacío; revisar el log de correo).
7. **Acceso ajeno (FR-008).** Otro usuario de la misma organización consulta el `uuid` de la carga → 404. Staff → 200.
8. **Aceptación con muchas pendientes (US3, SC-004).** Test de Pest con miles de invitaciones pendientes: aceptar una válida y rechazar un token falso hacen un solo `Hash::check` (o ninguno, para el falso con lookup). Una invitación vieja sin `token_lookup` sigue aceptándose.
9. **Limpieza (US4, SC-005).** Con una carga de hace 31 días (`travel`), `vendor/bin/sail artisan bulk-imports:purge-files` → el archivo ya no existe, `file_available = false` y el resultado sigue consultable.
10. **Tenant del invitado (R10.1).** Un Subgestor carga un Generador nuevo → el administrador invitado tiene el tenant del Generador y no aparece en Usuarios del Subgestor.
11. **Corregir correo (FR-023).** En el resultado, "Corregir correo" sobre un administrador pendiente → el enlace viejo da error genérico y llega uno nuevo al correo corregido. Tras activar la cuenta, la acción ya no aparece.
12. **Desactivado no se reactiva (FR-025).** Desactivar un usuario con invitación pendiente → su enlace da error genérico.
13. **Permiso perdido en cola (FR-027).** Con una carga en cola, quitarle el permiso de vínculo a quien la subió → la carga queda "Fallida" con el motivo de autorización.

## Pruebas automáticas

- Backend (filtradas durante TDD): `vendor/bin/sail artisan test --compact --filter=GeneratorBulkImport`, `--filter=Invitation`, `--filter=PurgeBulkImportFiles`.
- Frontend: `npx vitest run apps/next/features/admin/GeneratorBulkImportScreen.test.tsx` desde `frontend/`.
- Al cerrar: `composer test` (en paralelo) y la suite completa de Vitest con `tsc`.
