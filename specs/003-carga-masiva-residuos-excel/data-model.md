# Data Model: Carga masiva de residuos con plantilla Excel

Sin cambios de esquema: la carga crea filas en las tablas que ya usa (`wastes`, `waste_waste_streams`, `waste_un_codes`, `waste_hazard_characteristics`) y solo lee los catálogos y `branches`. Consultar `esquema-bd` si en implementación surge la necesidad de una columna nueva (no se prevé).

## Plantilla de carga de residuos (archivo .xlsx)

### Hoja de captura `Residuos`

Una fila = un residuo. Encabezados en este orden (nombre de columna = clave que lee la carga):

| # | Columna | Obligatoria | Origen del valor | Se guarda en |
|---|---|---|---|---|
| 1 | `nombre` | Sí | Texto, máx. 255 | `wastes.name` |
| 2 | `sede` | Sí | Lista: sedes activas de la organización (por nombre) | `wastes.branch_id` |
| 3 | `categoria_residuo` | Sí | Lista: categorías activas (por nombre) | `wastes.waste_category_id` |
| 4 | `cantidad` | Sí | Número ≥ 0 | `wastes.quantity` |
| 5 | `unidad_medida` | Sí | Lista: unidades activas (por nombre) | `wastes.measurement_unit_id` |
| 6 | `frecuencia_generacion` | Sí | Lista: frecuencias activas (por nombre) | `wastes.generation_frequency_id` |
| 7 | `codigos_corrientes` | Sí* | Códigos Y/A separados por `;` | pivote `waste_waste_streams` |
| 8 | `codigos_un` | Sí* | Códigos UN separados por `;` | pivote `waste_un_codes` |
| 9 | `estado_fisico` | No | Lista: estados físicos activos (por nombre) | `wastes.physical_state_id` |
| 10 | `codigos_caracteristicas_peligrosidad` | No | Códigos separados por `;` | pivote `waste_hazard_characteristics` (+ recálculo de `waste_danger`) |
| 11 | `codigo_residuo` | No | Texto; único en la organización | `wastes.code` |
| 12 | `peso_promedio` | No | Número ≥ 0 | `wastes.average_weight` |
| 13 | `fecha_generacion` | No | Fecha `AAAA-MM-DD` (columna en formato texto) | `wastes.generation_date` |
| 14 | `descripcion` | No | Texto libre | `wastes.description` |
| 15 | `referencia_interna` | No | Texto, máx. 100 | `wastes.internal_reference` |
| 16 | `observaciones_operativas` | No | Texto libre | `wastes.operational_notes` |

\* Al menos una de las dos. Las dos llevan `*` rojo y la nota lo aclara.

Los nombres de columna cambian respecto del CSV (`codigo_sede` → `sede`, `codigo_categoria_residuo` → `categoria_residuo`, etc.) porque ahora llevan nombres, no códigos. Corte limpio, como el que se hizo con el CSV en 2026-08-13: el CSV anterior deja de aceptarse.

Columnas en formato texto: `codigo_residuo`, `codigos_corrientes`, `codigos_un`, `codigos_caracteristicas_peligrosidad`, `fecha_generacion`, `referencia_interna` (evita que Excel convierta códigos con ceros o guiones, y fechas a número).

### Hojas de catálogo (VERY HIDDEN)

`Sedes`, `Categorias`, `EstadosFisicos`, `Unidades`, `Frecuencias`: una columna con los nombres activos, ordenados alfabéticamente, cada una con un rango con nombre usado por la validación de lista de su columna. Validación en las filas 2 a `MAX_ROWS + 1` (1001).

## Reglas de validación por fila

1. Fila completamente vacía → se ignora.
2. Falta cualquiera de las 6 obligatorias simples → error de fila listando las que faltan.
3. Faltan las dos de corrientes/UN → error "se requiere al menos una corriente Y/A o un código UN".
4. Valor de lista no reconocido entre los activos (comparación sin mayúsculas ni tildes) → error con el valor.
5. Nombre ambiguo (dos activos con el mismo nombre normalizado) → error indicando la ambigüedad.
6. Sede que no es de la organización elegida → error "no existe una sede … en esta organización".
7. `cantidad`/`peso_promedio` no numérico o negativo → error con el valor.
8. `fecha_generacion` inválida → error con el valor.
9. Código de corriente/UN/peligrosidad inexistente o no accesible → error (comportamiento actual).
10. `codigo_residuo` repetido en la organización → error (comportamiento actual).

Una fila con error no deja datos: todo se hace en una transacción por fila, incluido el evento `WASTE_CREATED`.

## Resultado de la carga

Sin cambio de forma respecto de hoy: `{ created, errors: [{ row, message }], wastes: [{ id, name, code, branch_name, waste_danger, waste_danger_name }] }`. Nuevo: un error de fila adicional cuando se supera el tope de 1000 filas.
