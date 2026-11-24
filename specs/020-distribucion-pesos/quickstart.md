# Quickstart: validar la spec 020

## Preparación

```bash
cd backend
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed --class=PermissionSeeder
./vendor/bin/sail artisan db:seed --class=RolePermissionSeeder
./vendor/bin/sail artisan db:seed --class=WeightDistributionStatusSeeder
./vendor/bin/sail artisan db:seed --class=WeightDistributionWorkflowSeeder
./vendor/bin/sail artisan weight-distributions:backfill --actor=<id de usuario staff>
./vendor/bin/sail artisan queue:restart
```

## Tests

```bash
./vendor/bin/sail artisan test --filter=WeightDistribution
./vendor/bin/sail artisan test --filter=UnloadReception   # regresión: LargestRemainder extraído
cd ../frontend && npx vitest run weight-distribution && npx tsc --noEmit -p apps/next
```

Un solo agente de backend corre Pest a la vez.

## Escenarios en navegador

1. **US1, Subgestor**: recorrido de un Subgestor con 3 generadores y 2 grupos dentro de tolerancia → cerrar el descargue.
   - Llega un correo al Subgestor y la bandeja muestra el descargue en "Por distribuir".
   - Abrir la matriz: celdas sin carga en gris y la sugerencia sumando la base.
   - Cambiar una celda y guardar → "En borrador", con la diferencia del grupo.
   - Confirmar descuadrado → error por grupo. Cuadrar y confirmar → "Confirmada", sin edición.
2. **US1, esperando conciliación**: un grupo fuera de tolerancia → el descargue aparece en "Esperando conciliación".
   - Acordar la conciliación (spec 019) → pasa a "Por distribuir" con la base acordada.
3. **US2**: descargar la plantilla, cambiar valores y cargarla → el borrador toma los valores.
   - Cargar una con un negativo, un texto y un valor en una celda gris → rechazo con los 3 errores ubicados.
   - Cargar una con una fórmula guardada por Excel → se toma su valor.
   - Cargar la plantilla de otro descargue → `TEMPLATE_OTHER_DISTRIBUTION`.
4. **US3**: generador en autotransporte, descargue cerrado dentro de tolerancia → "Confirmada · Automática" al instante.
   - Una línea sin peso queda en 0 kg.
5. **US4, visibilidad**:
   - el gestor receptor (PLATFORM) ve la distribución solo para consultar;
   - en EXTERNAL, la receptora no la ve;
   - una organización ajena recibe 404 por URL directa;
   - el staff consulta sin acciones;
   - en la recepción (spec 015) y en la conciliación (spec 019) aparece el badge de estado.
