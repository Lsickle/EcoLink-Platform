# Quickstart — validar 004

## Prerrequisitos
- Sail arriba (`cd backend && docker compose up -d`), migraciones aplicadas.
- Frontend en `http://localhost:3000` (`cd frontend/apps/next && yarn dev`).
- Datos de prueba:
  - **Gestor A** con relación activa directa con el Generador G.
  - **Gestor B** sin relación con G.
  - **Gestor C** vinculado a G a través del Subgestor S (las dos relaciones activas).
  - Cada Gestor tiene un preaprobado con la corriente `Y9`. El de A es peligroso y tiene SDS.

## Tests automatizados
```bash
cd backend
docker compose exec -T laravel.test php artisan test --compact \
  tests/Feature/Admin/PreapprovedVisibilityServiceTest.php \
  tests/Feature/Admin/WastePreapprovedSourceTest.php \
  tests/Feature/Admin/WasteTreatmentApprovalControllerTest.php \
  tests/Feature/Admin/WasteControllerTest.php \
  tests/Feature/Admin/FileControllerTest.php \
  tests/Feature/Admin/PreapprovedWasteControllerTest.php
cd ../frontend/apps/next
yarn vitest run features/admin/waste
yarn tsc --noEmit -p .
```
Suite completa del backend antes de cerrar: `composer test`.

## Escenarios manuales (navegador, usuario de G)
1. **Visibilidad**: Residuo Nuevo, corriente `Y9`. La sugerencia muestra A y C, nunca B.
2. **Tarjeta**: "Residuo Preaprobado" está habilitada y el catálogo muestra A y C. Al elegir el de A:
   - los datos se llenan y la clasificación queda bloqueada con su explicación;
   - la SDS aparece adjunta.
3. **Edición**: cambiar el nombre, completar sede, cantidad y fotos, y declarar. El residuo queda **Clasificado**: la pestaña Tratamientos muestra la evaluación técnica aprobada heredada y el origen se ve en el detalle.
4. **Cambiar de opción**: elegir el preaprobado y volver a "Residuo Nuevo". La clasificación se puede editar y, al declarar, queda en Declarado sin evaluación.
5. **Sugerencia en Borrador**: usarla deja el residuo en Borrador. Al declarar, el residuo queda Clasificado y el botón Declarar no falla.
6. **Ficha**: con el residuo Clasificado, reemplazar la SDS con el botón «Reemplazar ficha» del detalle funciona. Después de la aprobación final, el sistema lo rechaza con una explicación.
7. **Gestor A**: adjuntar, reemplazar y quitar la SDS en el formulario y el detalle del preaprobado. Un residuo ya declarado conserva su copia.
8. **Textos**: el tooltip del listado de preaprobados y el mensaje del asistente ya no dicen que el Gestor debe confirmar la solicitud.

## Línea base (T001, 2026-11-04)
- `yarn tsc --noEmit -p .`: 0 errores.
- `yarn eslint .`: 167 problemas (154 errores, 13 warnings). Ninguno nuevo debe aparecer.
