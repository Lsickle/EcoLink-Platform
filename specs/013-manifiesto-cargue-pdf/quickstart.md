# Quickstart: validar la spec 013

## Preparación

- **Backend arriba** (`docker compose up -d` en `backend/`).
  - Dependencias instaladas: `docker compose exec -T laravel.test composer install`. Hay que verificar `barryvdh/laravel-dompdf` 3.1.2 y `dompdf/dompdf` ≥ 3.1.6 en `composer.lock`.
  - Migraciones y seeders al día: `docker compose exec -T laravel.test php artisan migrate --seed --no-interaction`. `ManifestStatusSeeder` (con `VOIDED`) y `ManifestLoadWorkflowSeeder` son idempotentes.
  - Directorios escribibles: `storage/fonts` y `storage/app/dompdf-tmp`.
- **Worker** reiniciado después del cambio: `docker compose restart laravel.queue`. Los correos llegan a Mailpit, en http://localhost:8025 (`MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`).
- **Frontend**: `yarn install` y `yarn dev` en `frontend/apps/next` (con `signature_pad` 5.1.4 exacta en `package.json`). Probar en el navegador de escritorio y con la emulación de celular (390×844, táctil) de las DevTools.
- **Datos**, con los usuarios de `DemoUsersSeeder`. La base local tiene basura de factories (memoria `project_local_db_test_data`). Se reutiliza el escenario de la 012:
  - **Gestor G**, con su planta P1, vehículo V1, conductor D1 (con documento) y usuarios ADMINISTRADOR y LOGÍSTICA;
  - **Subgestor S**, en cadena con G;
  - **Generadores**: A (directo con G), con dos contactos registrados, uno con correo y otro sin correo, y usuarios LOGÍSTICA y ADMINISTRADOR con correo; B (directo con G), en la misma ruta que A; C (cadena S→G);
  - un recorrido de G en `CONF` con A y B y un descargue en P1; uno de S con C y un descargue en P1 (G).

## Pruebas automáticas

```bash
docker compose exec -T laravel.test php artisan test --compact --filter='ManifestLoad|SignatureImage|ManifestCanonical|ManifestPdf|DocumentSequence'
docker compose exec -T laravel.test php artisan test --compact --filter='CollectionRouteExecution|CollectionRouteManifest|FileController|TransportSchedule'   # regresión 012 y flujo viejo
cd frontend/apps/next && yarn vitest run features/admin/manifest-loads features/admin/collection-routes features/admin/transport-schedules
```

La suite completa (`composer test`, en paralelo) solo se corre al cerrar.

## Escenarios manuales

1. **Generar al recoger (US1-1, FR-001)**: Logística de G pone el recorrido En ruta y marca A "Recogido" con 120 kg (programados 100), en el celular emulado. Se abre "Firmar manifiesto" con la vista previa: número consecutivo `MAN-2026-NNNNNN` (P5; el siguiente de G en el año), A y su sede, G, V1, D1, la planta P1 (flujo directo) y 120 kg. El estado es "Generado".
2. **Recolección parcial (edge case)**: B tiene 2 residuos; marcar uno con 30 kg y el otro con 0 → el manifiesto trae una sola línea. Marcar todos en 0 → error: "márquela No recogido".
3. **Firma del encargado (US1-2, US1-4, FR-006, FR-007)**:
   - "Guardar firma" sin trazo → deshabilitado; forzar con la API un PNG transparente → 422 "Dibuje la firma…";
   - elegir el contacto registrado de A, firmar con el dedo (mouse en escritorio) → "Parcialmente firmado", con nombre, documento, hora del servidor y "registrado por Logística G";
   - en otro manifiesto, marcar "No está registrado como contacto" sin documento → 422; con nombre y documento → la firma queda con la marca "no registrado como contacto" y **no** aparece un contacto nuevo en A;
   - firmar primero como conductor → 422 "Primero firma el encargado".
4. **Firma del conductor y PDF (US1-3, US1-5, SC-003)**: firma D1 (nombre y documento de su ficha, de solo lectura) → "Firmado". Descargar el PDF dos veces:
   - los dos archivos tienen el mismo SHA-256 (`certutil -hashfile x.pdf SHA256` o `sha256sum`), igual a "Huella del archivo" del detalle;
   - el PDF muestra el encabezado EcoLink 360, el número, el Generador y la sede, el transportador, la placa, el conductor, P1, los residuos con su clasificación, la cantidad real y la unidad, la fecha y hora, las dos firmas con nombre, documento y hora, y la "Huella del documento" al pie de cada página;
   - abrir el PDF en un lector: no hay JavaScript ni enlaces remotos.
5. **Firma interrumpida y concurrencia**: después de la firma del encargado, cerrar el diálogo; desde el editor, "Firmar manifiesto" retoma en el conductor. Con dos pestañas en el mismo manifiesto, firmar en una y luego en la otra → aviso "El manifiesto cambió, recargue" (409).
6. **Bloqueo en el descargue (US2, FR-014, SC-002)**: A firmado y B "Recogido" sin firmar → "Descargado" en P1 se rechaza y lista "parada 2 (B · sede · MAN-…, Generado)" con enlace; firmar B → se permite. Con B marcado "No recogido" en vez de recogido → no se le exige manifiesto (US2-3).
7. **Correo (US3, FR-016, FR-017, SC-004)**: al quedar firmado el de A:
   - en Mailpit llegan, en menos de 1 minuto, un correo al contacto con correo y uno a cada usuario LOGÍSTICA y ADMINISTRADOR de A, con `MAN-….pdf` adjunto, el mismo hash que la descarga, y número, Generador, sede y fecha;
   - con el encargado sin correo, el detalle dice "sin correo" para él y el resto se envía;
   - detener Mailpit (`docker compose stop mailpit`) y firmar otro → después de los reintentos queda "Fallido"; levantar Mailpit, pulsar "Reenviar" → "Enviado" y un envío `RESEND` registrado con quién lo pidió.
8. **Corregir (US4, FR-011, FR-013)**: corregir A de 120 a 115 kg → la confirmación explica que se anulará MAN-… → aceptar:
   - el anterior queda "Anulado", con motivo, fecha, usuario, su PDF intacto (mismo hash) y el enlace "Reemplazado por MAN-…";
   - el nuevo, "Generado", tiene 115 kg;
   - "Descargado" vuelve a bloquearse hasta firmarlo.
   - Después de "Descargado" P1, "Corregir" ya no está disponible (P4).
9. **Consulta y aislamiento (US5, FR-018, FR-019, SC-005)**:
   - el usuario de A ve en "Manifiestos" solo los suyos y descarga el PDF;
   - el usuario de B no puede abrir el de A (`GET /manifest-loads/{id}` y `/pdf` → 403), aunque están en el mismo recorrido;
   - la planta P1 (G) ve los dos;
   - **cadena**: S ejecuta y firma el de C. El usuario de C abre el detalle y el PDF: **sin nombre ni dirección de P1** ("asignada por el transportador") y sin la aprobación del tratamiento. En el correo de C tampoco aparece la planta. G (Gestor de la cadena) lo ve. Con la delegada pasa lo mismo, y G no lo ve.
10. **Conservación (US6, FR-021, FR-022, SC-006)**: el detalle de un firmado muestra "Conservación hasta" con la fecha de firma + 5 años. En tinker, poner `retention_until` en el pasado en una copia de prueba → "Conservación vencida" y el PDF sigue descargable. El personal de EcoLink abre "Manifiestos con conservación vencida" y lo ve, también los anulados. Un usuario que no es de EcoLink → 403.
11. **Inmutabilidad**: `DELETE /files/{id}` del PDF o de una firma → 422. En tinker, `ManifestLoadSignature::first()->update([...])` y `$manifest->update(['pdf_file_id' => …])` → excepción de la base de datos. `GET /files/{id}/download` de una firma → 403.
12. **Flujo viejo (FR-003)**: en una programación sin recorrido, "Generar manifiesto" ya no pide el firmante → Borrador → Generar → firmar los dos en pantalla → PDF y correo. Con una recolección de recorrido, `POST /manifest-loads` → 422. `POST /manifest-loads/{id}/sign` → 410.
13. **Firma remota del Generador (FR-020, P9)**: G marca B "Recogido" y no firma en sitio. El usuario LOGÍSTICA de B entra con su cuenta, abre el manifiesto (desde el listado o desde su Solicitud de Servicio) y ve "Firmar como encargado" con su nombre y documento precargados:
   - firma sin cambiarlos → "Parcialmente firmado", con "Firma remota · registrada por {usuario de B}";
   - en otro manifiesto, ajustar el documento → la firma queda "no registrado como contacto";
   - el usuario de B no ve la acción de firmar al conductor; forzar con la API `role = DRIVER` → 403;
   - un usuario de A (otro Generador del mismo recorrido) → 403;
   - D1 firma después en sitio → "Firmado"; el PDF muestra "Firma remota" junto a la firma del encargado;
   - con el encargado firmando en sitio y el usuario de B a la vez (dos pestañas) → una gana y la otra ve "El manifiesto cambió, recargue" (409).
14. **Número consecutivo (P5)**: los manifiestos nuevos de G salen `MAN-2026-000001`, `-000002`, … sin saltos; los de S llevan su propio contador (pueden repetir el mismo número que G). Una corrección (escenario 8) toma el siguiente número. Los manifiestos anteriores a la spec conservan su número aleatorio.
15. **Selects y teclado**: el selector de contacto del encargado carga opciones (confirmar `aria-expanded` y la lista, memoria `feedback_browser_select_verification`). "Limpiar" vacía el lienzo; el lienzo tiene `aria-label` y la instrucción visible; en el celular emulado, firmar no desplaza la página.
