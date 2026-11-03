# Research: Normalización de la identificación de organizaciones

## 1. Dígito de verificación del NIT

- **Decision**: Algoritmo oficial de la DIAN (módulo 11). Pesos aplicados de derecha a izquierda sobre el número base: 3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71. Se calcula `r = suma mod 11`; el dígito de verificación es `r` si `r ∈ {0, 1}`, y `11 − r` en otro caso.
- **Rationale**: Es el estándar de la DIAN y no depende de ningún servicio externo. Sirve tanto para NIT de empresa (9 dígitos) como de persona natural (cédula de hasta 10 dígitos).
- **Vectores de prueba** (los usan los tests de backend y de frontend para que ambas implementaciones no diverjan, FR-008):
  - `900123456` → 8 (verificado a mano: suma 586, 586 mod 11 = 3, 11 − 3 = 8).
  - NIT públicos conocidos con los que el algoritmo coincide (T001, 2026-11-03): Bancolombia `890903938-8`, Ecopetrol `899999068-1`, DIAN `800197268-4`. No se consultaron en el RUT en línea, que exige captcha; son los NIT que publican las propias entidades.
  - Calculados con el algoritmo, no confirmados con la DIAN: `900000009 → 0` (caso del dígito 0) y `1127607127 → 5` (persona natural de 10 dígitos).
- **Alternatives considered**: Validar contra el RUT en línea de la DIAN (descartado: dependencia externa, sin API pública estable).

## 2. Dónde se aplica la regla en el backend

- **Decision**: Una clase de servicio `App\Services\TaxIdNormalizer` (el proyecto no tiene `app/Support` ni `app/Rules`; los helpers de dominio viven en `app/Services`, p. ej. `BranchPrimaryService`) con:
  - `normalize(string $type, string $raw, bool $verifyCheckDigit = true): ?string`: devuelve `null` si el valor no es válido para su tipo.
  - `errorFor(string $type, string $raw): ?string`: el mensaje de por qué no es válido (formato, o dígito de verificación que no corresponde).
  - `checkDigit(string $nitBase): int`.
  - `searchKey(string $search): ?string`: convierte una búsqueda tipo NIT al valor guardado.
- **Rationale**: Hay tres puntos de entrada (`OrganizationController::store()`, `GeneratorBulkImportService` y la migración) y deben usar la misma regla.
- **Alternatives considered**: Un mutator en el modelo `Organization` (descartado: normalizaría en silencio también los valores que llegan por seeders o por código interno, y no puede devolver errores de validación al usuario). Un `FormRequest` (descartado: la carga masiva no pasa por un request por fila).

## 3. Cómo se integra con la validación existente de `store()`

- **Decision**: Antes de `validate()`, si el tipo es válido y `TaxIdNormalizer::normalize()` devuelve un valor, se reemplaza `tax_id` en el request por el normalizado. La regla `tax_id` agrega un closure que falla con `errorFor()`. Así `Rule::unique(...)` (RN-002) compara contra el valor normalizado sin cambiar su forma actual. La organización Plataforma no pasa por `store()` (solo por su seeder), así que la exclusión de FR-004 se cubre:
  - en la migración, saltándola;
  - con un rechazo explícito de `PLATFORM_TAX_ID` para cualquier tipo, porque como Pasaporte o Tax ID sí sería un valor válido.
- **Rationale**: Es el cambio mínimo sobre la validación que ya existe; el mensaje de duplicado de RN-002 no cambia.

## 4. Carga masiva

- **Decision**: En `parseAndGroup()` la identificación se normaliza **antes** de agrupar, así `900.111.222` y `900111222` caen en el mismo grupo (las mismas sedes del mismo Generador). Una identificación inválida es un error de fila, con el mismo mensaje del formulario.
- **Riesgo de enumeración** (hallazgo #2, 2026-11-03): la validación de formato no depende de si el NIT existe, así que no abre un oráculo nuevo.

## 5. Búsqueda

- **Decision**: En el listado (`index()`) y en el buscador de selects (`search()`), además del `ILIKE` actual sobre el texto, se agrega `orWhere tax_id ILIKE %searchKey%` cuando `searchKey()` devuelve algo. `searchKey()` quita puntos y espacios y, si el texto termina en `-d`, quita el dígito de verificación.
- **Alternatives considered**: Una columna generada con la clave de búsqueda (descartado: innecesaria, porque tras la migración `tax_id` ya es la clave).

## 6. Presentación en el frontend

- **Decision**: Una función compartida `formatTaxId(type, value)` en `frontend/packages/app/features/admin/taxId.ts`, junto a los otros helpers del dominio (`formatDate.ts`, `riskLevel.ts`). Formatea NIT con puntos y dígito calculado, y CC con puntos; el resto lo deja igual. Se usa donde la respuesta trae `tax_id_type`:
  - detalle de organización;
  - listado de organizaciones ("Ver NIT");
  - detalle de Generador vinculado.

  Los selectores que hoy reciben solo `id, legal_name, tax_id` muestran el valor guardado tal cual; agregarles el tipo queda fuera de alcance.
- El formulario de creación usa la misma función para validar en el cliente (formato y dígito de verificación) antes de enviar. El backend sigue siendo la autoridad.
- **Rationale**: PHP y TypeScript no pueden compartir código. Se comparten los vectores de prueba (§1).

## 7. Migración de datos

- **Decision**: Una migración de datos (`normalize_organizations_tax_id`) que:
  1. Calcula el valor normalizado de cada organización no eliminada, sin la Plataforma, con `verifyCheckDigit = false` (decisión del usuario: no se valida el dígito de verificación ya guardado).
  2. Si algún valor no se puede normalizar (p. ej. una CC con letras), o si dos organizaciones activas del mismo tipo quedan con el mismo valor, lanza una excepción con el listado (id, razón social, valor actual, valor propuesto) y no aplica nada (decisión del usuario: reportar y detener).
  3. Si no hay problemas, actualiza todo dentro de una transacción.
  - Las organizaciones eliminadas (soft delete) también se normalizan, pero no participan del chequeo de choques, igual que el índice único parcial (`WHERE deleted_at IS NULL`). Si su valor no se puede normalizar, se dejan intactas.
  - `down()` no deshace nada: no se puede reconstruir el formato original. Mismo criterio que `backfill_wastes_code`.
- **Seeders demo**: los valores `900123456-1`, `900234567-2`, `900345678-3` (con dígitos de verificación que no corresponden) pasan a `900123456`, `900234567`, `900345678`, en todos los seeders que buscan por ellos.

## 8. Esquema

- Sin columnas nuevas. `organizations.tax_id VARCHAR(30)` y el índice único parcial `(tax_id, tax_id_type) WHERE deleted_at IS NULL` (migración `2026_07_15_232305`) se conservan. Consultado `esquema-bd`: `tax_id VARCHAR(30) NOT NULL`, unicidad compuesta con `tax_id_type` (RN-002 / T-04).
