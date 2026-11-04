# Research: Carga masiva de residuos con plantilla Excel

Todas las decisiones salen del código existente (carga masiva de Generadores, commits ce0d4bd, 0ddcb8a, 045e5bb) y de las decisiones del usuario del 2026-11-03. No hubo incógnitas que requirieran investigación externa: la librería `phpoffice/phpspreadsheet ^5.10` ya está incorporada y verificada por `stack-advisor` (2026-11-02).

## R1. Lectura segura del Excel: compartir, no duplicar

- **Decision**: extraer la lectura segura de `GeneratorBulkImportService` (`readCaptureSheet()`, `assertSafeArchive()`, `cellToString()`, tope de contenido descomprimido de 50 MB) a una clase compartida en `backend/app/Services/Spreadsheets/`, parametrizada por nombre de hoja, número de columnas y tope de filas. La usan las dos cargas.
- **Rationale**: son controles de seguridad (hallazgo #3 y zip bomb de especialista-seguridad, 2026-11-03). Duplicarlos invita a que una copia se corrija y la otra no. Los tests actuales de la carga de Generadores (fórmula como texto, zip bomb, celda en XFD) quedan como red de seguridad del refactor.
- **Alternatives considered**: copiar los métodos en `WasteBulkImportService` (más rápido, pero dos copias de un control de seguridad); un trait (comparte código pero no se puede probar aislado).

## R2. Encabezados con `*` rojo y notas

- **Decision**: extraer de `GeneratorBulkImportTemplate::writeHeader()` un ayudante compartido que escribe el encabezado (negrita, ` *` rojo en RichText si es obligatorio, nota de Excel con autor "EcoLink"). La lectura del encabezado reutiliza la misma normalización de la carga de Generadores (`preg_replace('/\s*\*$/', '', trim(...))`), movida al lector compartido de R1.
- **Rationale**: misma presentación en las dos plantillas y un solo lugar donde la carga sabe ignorar el `*`.
- **Alternatives considered**: duplicar `writeHeader()`; descartado por la misma razón que R1.

## R3. Plantilla por organización (sedes)

- **Decision**: `GET /api/admin/wastes/bulk-import/template` acepta `on_behalf_of_organization_id` con exactamente la misma resolución de organización y autorización que `WasteBulkImportController::store()` (staff: obligatorio; Subgestor/Gestor: relación activa con el Generador, si no 403 y evento de seguridad; resto: su propio tenant). La lógica se extrae a un método privado del controller que usan `store()` y `template()`.
- **Rationale**: FR-001 exige la misma autorización. Compartir la resolución evita que la plantilla filtre las sedes de una organización a la que no se puede cargar.
- **Ruta**: se registra junto a `POST wastes/bulk-import`, ANTES de cualquier `wastes/{waste}` (ver el comentario de colisión de route-model-binding en `routes/api.php`, cerca de la línea 416).
- **Alternatives considered**: plantilla genérica sin sedes (descartada por la decisión 4 del usuario).

## R4. Catálogos de un solo valor por nombre

- **Decision**: hojas de catálogo `VERY HIDDEN` con rangos con nombre para: sedes activas de la organización (`branches.is_active = true`, sin borrar), categorías de residuo, estados físicos, unidades de medida y frecuencias de generación activas y no borradas. Validación de lista sobre cada columna, filas 2 a `MAX_ROWS + 1`. La carga resuelve por nombre normalizado con `Str::ascii` + mayúsculas + `squish`, el mismo criterio que `normalizePlace()` de la carga de Generadores.
- **Ambigüedad**: si dos valores activos del mismo catálogo (o dos sedes de la organización) comparten nombre normalizado, la fila se rechaza indicando que el nombre es ambiguo. No se elige uno al azar (edge case de la spec).
- **Rationale**: decisión 3 del usuario; criterio de comparación ya probado en la carga de Generadores.
- **Alternatives considered**: resolver por código y mostrar nombres en la lista (Excel no permite lista con etiqueta distinta del valor sin columnas auxiliares).

## R5. Fecha de generación y números

> **Retirado 2026-11-03** (decisión del usuario, después de implementar): `fecha_generacion` y `peso_promedio` salieron de la plantilla y de la carga. Lo de abajo queda como registro; `cantidad` sigue aceptando número o texto numérico.

- **Decision**: la columna `fecha_generacion` se formatea como texto en la plantilla y la nota pide `AAAA-MM-DD`. Si igual llega un número (Excel convirtió lo tecleado a fecha), la carga lo convierte desde el número de serie de Excel con la utilidad de fechas de PhpSpreadsheet antes de validar. `cantidad` y `peso_promedio` aceptan número o texto numérico (`cellToString()` ya devuelve el texto que el usuario ve).
- **Rationale**: con `setReadDataOnly(true)`, una celda de fecha llega como número de serie. Sin esto, una fecha válida se rechazaría.
- **Alternatives considered**: exigir texto y rechazar números (mala experiencia: Excel convierte solo).

## R6. Obligatorios: mismos que la declaración

- **Decision**: la fila exige `nombre`, `sede`, `categoria_residuo`, `cantidad`, `unidad_medida`, `frecuencia_generacion` y al menos una de `codigos_corrientes` / `codigos_un`, con los mismos mensajes que `WasteController::submit()` adaptados a nombres de columna. Se deja de aplicar el valor por defecto `KG` de la unidad: ahora es obligatoria.
- **Rationale**: decisión 2 del usuario. Se toma la lista de `submit()` como fuente para no divergir.
- **Gap señalado**: `submit()` no exige sede; la exige la carga por decisión del usuario. No contradice ninguna regla: la carga es más estricta que la declaración.

## R7. Endurecimiento heredado de la revisión de seguridad de Generadores (0ddcb8a)

- **Decision**: aplicar a la carga de residuos los hallazgos que aplican:
  - **#3**: columnas limitadas a las de la plantilla (R1).
  - **#4**: tope de 1000 filas (`MAX_ROWS`; hoy 10.000) y el evento `WASTE_CREATED` de cada residuo se registra DENTRO de su transacción, no después del lote.
  - **#5**: el evento del lote (`WASTE_BULK_IMPORT_EXECUTED`) incluye sha256 y nombre original del archivo.
  - **#9**: límite de cargas también por organización (además de por usuario) y límite de descargas de plantilla.
- **No aplican**: #1, #2 y #8 (son de la deduplicación de Generadores por NIT y del vínculo comercial).
- **Rationale**: misma superficie de ataque (archivo subido por el usuario y procesado en el servidor).

## R8. Lo que no cambia

- Código de residuo opcional; si se omite, se mantiene el comportamiento actual del alta (RN-047). Si se repite en la organización, error de fila (comportamiento actual).
- Peligrosidad, corrientes Y/A y códigos UN por código separados por `;`, con las reglas de acceso actuales (`resolveWasteStreamIds()`, `resolveUnCodeIds()`).
- Tipo de residuo `OPERATIONAL` y estado operativo `ACTIVE` por defecto; una transacción por fila; el residuo queda en Borrador.
- Procesamiento síncrono (el segundo plano es la spec 001, solo para Generadores).
