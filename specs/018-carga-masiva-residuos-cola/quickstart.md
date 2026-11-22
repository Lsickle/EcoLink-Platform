# Quickstart: spec 018 — carga masiva de Residuos en segundo plano

## Prerrequisitos

- `cd backend && vendor/bin/sail up -d` y `vendor/bin/sail artisan migrate`.
- El worker `laravel.queue` ya escucha `bulk-import` desde la spec 001. Reinícialo después de cambiar código: `docker restart backend-laravel.queue-1`.
- Usuarios:
  - un Generador con `wastes.create`, en autoservicio;
  - un Subgestor o Gestor con `wastes.create` y una relación activa con un Generador;
  - staff `soporte.ecolink`.
- Plantilla: descárgala desde la pantalla de Carga masiva de Residuos de la organización destino.
- Apaga `next dev` antes de la suite completa.

## Escenarios

1. **Respuesta inmediata (US1, SC-001).** Sube unas 500 filas. Debe responder 202 en menos de 5 s. La pantalla muestra "En cola", luego "Procesando N de M filas" y el resultado, con nombre, código, sede o "Todas las sedes" y peligrosidad.
2. **Salir y volver (US1-4).** Cierra la pestaña durante el proceso. La carga aparece en "Cargas recientes" y se abre completa.
3. **Archivo inválido (FR-001).** Un .xlsx sin la hoja de captura responde 422 de inmediato y no aparece en el historial.
4. **Errores de fila (Edge Cases).** Faltan obligatorios, el catálogo no existe o la fila es peligrosa sin corrientes: cada caso da su mensaje de hoy y el resto se crea.
5. **Reanudación (US2, SC-003).** Con 600 filas en proceso, ejecuta `docker restart backend-laravel.queue-1` a mitad. La carga sigue y termina. Comprueba:
   - `select count(*) from wastes` sube exactamente lo que dice `created`;
   - un solo `WASTE_CREATED` por `waste_id`;
   - ningún nombre de residuo de la carga repetido.
6. **A nombre de un Generador (aclaración 1).** El Subgestor carga a nombre del Generador. Ven la carga:
   - el Subgestor que la subió;
   - otro usuario del Subgestor con `wastes.create`;
   - un usuario del Generador con `wastes.create`;
   - el staff.

   Un usuario sin `wastes.create` o de un tercero recibe 404.
7. **Relación revocada en cola (US3).** Con el worker detenido, sube a nombre del Generador. Revoca la relación y arranca el worker. La carga debe quedar "Fallida" por autorización y sin residuos.
8. **Organización inactiva (FR-001).** El staff sube a nombre de una organización inactiva y recibe 422 "La organización seleccionada está inactiva.".
9. **Limpieza (US4).** Con una carga de hace 31 días (usa `travel`), ejecuta `vendor/bin/sail artisan bulk-imports:purge-files`. El archivo debe desaparecer y el resultado seguir consultable. El archivo de una carga de Residuos viva no se borra como huérfano.
10. **Generadores sin regresión.** La pantalla de Carga masiva de Generadores sigue funcionando después de extraer el hook compartido (R7).

## Pruebas automáticas

- Backend: `--filter='WasteBulkImport|PurgeBulkImportFiles|GeneratorBulkImport'`.
- Frontend: `npx vitest run features/admin/WasteBulkImportScreen.test.tsx features/admin/GeneratorBulkImportScreen.test.tsx features/admin/bulk-import`.
- Al cerrar: `composer test`, Vitest completo y `tsc`.
