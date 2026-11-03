# Quickstart: validar la normalización de la identificación

## Prerrequisitos

- Contenedores arriba (`docker compose up -d` en `backend/`).
- Frontend en `frontend/apps/next` (`yarn dev`) solo para la verificación manual.

## Pruebas automáticas

```bash
# Backend: regla de normalización, alta de organizaciones, búsqueda, carga masiva y migración
cd backend
docker compose exec -T laravel.test php artisan test --compact --filter="TaxId|OrganizationController|GeneratorBulkImport|NormalizeOrganizationsTaxId"

# Frontend: helper compartido y formulario de creación
cd frontend/apps/next
yarn vitest run ../../packages/app/features/admin/taxId.test.ts features/admin/CreateOrganizationForm.test.tsx features/admin/OrganizationDetailScreen.test.tsx features/admin/OrganizationsListScreen.test.tsx
```

Resultados esperados:

- `900.123.456-8`, `900123456-8` y ` 900 123 456 ` se guardan como `900123456`. Una segunda organización NIT con cualquiera de esas variantes da 422 por RN-002.
- `900123456-1` da 422 "El dígito de verificación no corresponde a este NIT."
- `CC 1.127.607.127` se guarda como `1127607127`. `CC 1127607127` y `NIT 1127607127` pueden coexistir.
- La migración, con dos NIT activos que chocan, lanza una excepción con ambos y no cambia nada.

## Migración sobre la base local

```bash
cd backend
# 1. Previsualizar choques antes de migrar (el reporte de la excepción sale aquí si los hay)
docker compose exec -T laravel.test php artisan migrate --no-interaction
# 2. Verificar
docker compose exec -T pgsql psql -U sail -d laravel -tAc "select tax_id_type, tax_id from organizations order by id"
```

Esperado: ningún NIT con puntos, espacios ni guion; `ECOLINK-PLATFORM` intacto.

## Verificación manual en el navegador

1. Listado de organizaciones → marcar "Ver NIT": los NIT se ven como `900.123.456-8`.
2. Buscar `900.123.456`: aparece la organización.
3. Nueva organización con NIT `900123456-1`: el formulario muestra el error del dígito de verificación sin enviar.
