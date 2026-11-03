# Contratos afectados: Normalización de la identificación

No hay endpoints nuevos. Cambia el comportamiento de los siguientes.

## POST /api/admin/organizations (`OrganizationController::store()`)

- `tax_id` acepta cualquier formato válido para su `tax_id_type` (ver data-model) y se guarda normalizado.
- Respuesta 201: `tax_id` viene **normalizado** (p. ej. se envía `900.123.456-8` y se recibe `900123456`).
- 422 nuevos en `errors.tax_id`:
  - `"El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación."` (y equivalentes por tipo)
  - `"El dígito de verificación no corresponde a este NIT."`
  - `"Esta identificación está reservada."` (valor de la Plataforma)
- 422 de duplicado (RN-002) sin cambios (el mensaje de `Rule::unique`), ahora también para variantes de formato.

## GET /api/admin/organizations?search= (`index()`) y GET /api/admin/organizations/search?q= (`search()`)

- Una búsqueda como `900.123.456-8` o `900 123 456` también encuentra `tax_id = 900123456`. En `search()` solo para platform staff (hallazgo D de la revisión de seguridad, 2026-11-03: los tenants lo usan filtrando por capacidad y sería una consulta directa por NIT). Ambos parámetros admiten hasta 100 caracteres. Las búsquedas por razón social y nombre comercial no cambian.

## POST /api/admin/generators/bulk-import (`GeneratorBulkImportController::store()`)

- `identificacion` se normaliza según `tipo_identificacion` antes de agrupar las filas.
- Una identificación inválida es un error de fila con el mismo mensaje que el formulario.
- `generators[].tax_id` devuelve el valor normalizado.

## Frontend: `frontend/packages/app/features/admin/taxId.ts`

```ts
nitCheckDigit(base: string): number
normalizeTaxId(type: string, raw: string): { value: string } | { error: string }
formatTaxId(type: string | null | undefined, value: string): string
```

Mismas reglas y mensajes que el backend, con los mismos vectores de prueba.
