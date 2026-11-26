# Quickstart: validar la spec 021

## Preparación

```bash
cd backend
./vendor/bin/sail composer install          # librería de QR (R12)
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed --class=PermissionSeeder
./vendor/bin/sail artisan db:seed --class=RolePermissionSeeder
./vendor/bin/sail artisan db:seed --class=CertificateStatusSeeder
./vendor/bin/sail artisan db:seed --class=CertificateWorkflowSeeder
./vendor/bin/sail artisan certificates:backfill --actor=<id de usuario staff>
./vendor/bin/sail artisan queue:restart
```

## Tests

```bash
docker compose exec -T laravel.test php artisan test --compact --filter=Certificate
docker compose exec -T laravel.test php artisan test --compact --filter='WeightDistribution|UnloadReception'   # regresión ECO-441
cd ../frontend/apps/next && npx vitest run certificate && npx tsc --noEmit -p .
```

Un solo agente de backend corre Pest a la vez.

## Escenarios en navegador

1. **US1, emitir**: una solicitud sin Subgestor con dos residuos para un gestor, recibidos en dos descargues (uno parcial) → al confirmar la última distribución aparece el borrador con las cantidades sumadas. Firmar sin fechas → error por residuo; fecha anterior a la recepción → error. Completar y firmar → `CER-AAAA-000001`, PDF con QR, vence en 5 años.
2. **US2, sin Subgestor**: el generador recibe correo, ve el certificado en "Disponibles" y lo descarga; la descarga aparece en la línea de tiempo.
3. **US2, con Subgestor**: al emitir, correo al Subgestor; el generador no lo ve. Retener con nota → sigue oculto. Pedir corrección → el gestor lo ve en "Corrección"; responde con nota → vuelve a "Por habilitar". Habilitar → el generador recibe correo y lo ve. La matriz del generador lo ve en solo lectura.
4. **US3, revocar**: el Administrador del gestor revoca con motivo → "Revocado" y aparece un borrador nuevo enlazado; al emitirlo, nuevo número. Intentar anular la distribución con un emitido vigente → 422 `CERTIFIED`; tras revocar, se puede.
5. **US4, verificación**: abrir el QR sin sesión → "Vigente" con datos mínimos; token inventado → no encontrado; certificado revocado con nueva versión → "Reemplazado" con enlace; superar el límite → 429.
6. **US5, tercero**: en un descargue EXTERNAL con distribución confirmada, la transportadora sube el PDF del gestor externo → el generador lo ve como "Certificado del tercero"; reemplazarlo exige motivo.
7. **Visibilidad**: un transportador sin rol Subgestor y una organización ajena reciben 404 por URL directa; el staff consulta sin acciones.
