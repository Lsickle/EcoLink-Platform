# Data Model: Normalización de la identificación de organizaciones

## Organization (existente, sin columnas nuevas)

| Campo | Cambio |
|---|---|
| `tax_id` VARCHAR(30) NOT NULL | Guarda el valor **normalizado** según `tax_id_type` (reglas abajo). Inmutable tras crear (sin cambio). |
| `tax_id_type` VARCHAR(30) | Sin cambio. Catálogo `NIT`, `CC`, `CE`, `Pasaporte`, `Tax ID`. |
| Índice único parcial `(tax_id, tax_id_type) WHERE deleted_at IS NULL` | Sin cambio; ahora opera sobre el valor normalizado (RN-002). |

### Reglas de normalización por tipo

| Tipo | Entrada aceptada | Valor guardado | Rechazo |
|---|---|---|---|
| NIT | Dígitos con puntos/espacios opcionales, y opcionalmente `-d` al final | Solo el número base (dígitos) | Otros caracteres; base de menos de 2 o más de 15 dígitos; `-d` que no coincide con el cálculo DIAN |
| CC | Dígitos con puntos/espacios opcionales | Solo dígitos | Otros caracteres; más de 10 dígitos |
| CE | Dígitos con puntos/espacios opcionales | Solo dígitos | Otros caracteres; más de 10 dígitos |
| Pasaporte, Tax ID | Letras, dígitos, guiones, espacios | Mayúsculas, sin espacios | Otros caracteres; vacío; más de 30 caracteres |
| Cualquiera | El valor `ECOLINK-PLATFORM` | — | Siempre (reservado a la organización Plataforma) |

La organización Plataforma (`is_platform_tenant = true`) no se normaliza.

### Presentación (derivada, no almacenada)

| Tipo | Ejemplo guardado | Se muestra |
|---|---|---|
| NIT | `900123456` | `900.123.456-8` |
| CC | `1127607127` | `1.127.607.127` |
| Otros | `AB-123` | `AB-123` |
