# Research: spec 018 — carga masiva de Residuos en segundo plano

Hechos del código verificados el 2026-11-21, después del commit 4ac7f49 de la spec 001. Las decisiones citan las del usuario del 2026-11-21 (Input de la spec) y la aclaración 1.

## R1. Proceso por bloques: el mismo patrón de la spec 001

**Hechos.**
- `WasteBulkImportService::import()` hace `parse()` y luego, por cada fila válida, una `DB::transaction()` con `processRow()` y el callback `WASTE_CREATED` del controller. Un `ValidationException` o un `Throwable` de la fila se vuelve error de fila y la carga sigue.
- Medición del 2026-11-21: unos 18,6 ms y 16 consultas por fila.
- `ProcessGeneratorBulkImportJob` (spec 001) ya resuelve:
  - la cola `bulk-import`, con `timeout = 75`, `$tries = 0`, `$maxExceptions = 3` y `retryUntil()` de 6 horas desde el despacho (eran 30 minutos; ampliado el 2026-11-21 por la revisión de código: una carga que esperaba más de 30 minutos en la cola compartida fallaba sin empezar);
  - `WithoutOverlapping("bulk-import:{uuid}")->releaseAfter(60)->expireAfter(120)`;
  - la transición condicional `QUEUED|PROCESSING`, `isStillAuthorized()` al empezar cada bloque, la copia temporal en `tmp-bulk/{uuid}.xlsx`, `COMPLETED` con su evento en una sola transacción y `failed()`.

**Decision.** Nuevo `ProcessWasteBulkImportJob`, con la misma configuración y la misma estructura:

- **Bloques de hasta 200 filas.** Cada fila cuesta unos 19 ms en local y unos 35 ms en producción, así que un bloque de 200 tarda unos 7 s, muy por debajo de los 75 s. Las sedes multiplican el costo de las exclusiones, pero solo con un INSERT de varias filas.
- **Parseo determinista.** Cada bloque vuelve a leer el archivo con `parse()`. El orden es el de las filas de Excel, y el cursor `next_row_index` es el índice en la lista de filas válidas.
- **Cursor atómico.** Dentro de la transacción de cada fila se escriben el residuo, sus clasificaciones, exclusiones y auditoría (como hoy), el ítem de resultado (`waste_bulk_import_items`) y `next_row_index + 1` con los contadores. Mismo `insertOrIgnore` sobre el UNIQUE `(import, row_index)` que en la 001: si no inserta, se lanza `GroupAlreadyRecorded`, se revierte la fila y se avanza.
- **Errores de fila.** Una fila con `ValidationException` o error interno registra su ítem `ERROR` en su propia transacción y avanza el cursor, igual que la 001. Los errores de conexión con la base se relanzan para que el job reintente.
- **Errores de parseo.** Los errores previos a procesar (columnas faltantes, clasificación, tope de filas, archivo sin filas) van a `parse_errors` en el primer bloque, con un UPDATE condicional `WHERE total_rows IS NULL`.

**Rationale.** A diferencia de Generadores, un residuo no tiene una clave natural para detectar que "ya existe": reprocesar una fila confirmada la crearía dos veces. El cursor dentro de la misma transacción del residuo es lo único que garantiza FR-005 y SC-003.

**Alternatives considered.**
- Extraer una clase base común a los dos jobs. Se descarta por ahora: el usuario pidió tablas propias, y los dos jobs difieren en el servicio, la autorización y los ítems. Sí se extraen a un trait `ProcessesBulkImportFile` las piezas idénticas: copia temporal, rutas temporales, `retryUntil` y el middleware. El job de Generadores pasa a usarlo sin cambio de comportamiento.
- Bloques de 100 como en Generadores. No hace falta: el costo por fila es unas 13 veces menor.

## R2. Qué se valida al subir (FR-001, FR-002, FR-008)

**Hechos.**
- Hoy `store()` hace `Gate::authorize('create', Waste::class)`, que solo pide `wastes.create`.
- Luego `resolveActingOrganization()`:
  - staff: `on_behalf_of_organization_id` obligatorio;
  - no staff con `on_behalf_of_organization_id`: exige `hasActiveGeneratorRelationshipWith()` y audita el intento fallido;
  - no staff sin ese campo: la organización propia.
- Después se valida `mimes:xlsx` y `max:5120`.
- **No se comprueba que la organización destino esté activa.** El mismo hallazgo que la revisión de código encontró en la 001.

**Decision.**
- Al subir, en la petición: todo lo de hoy, más dos comprobaciones nuevas:
  - `SafeXlsxReader::assertReadable($path, WasteBulkImportTemplate::CAPTURE_SHEET)`;
  - organización destino activa. Si no lo está, responde 422 con el mismo mensaje y el mismo campo que la 001:
    - staff: `on_behalf_of_organization_id`, "La organización seleccionada está inactiva.";
    - no staff: `organization`, "Tu organización está inactiva." o "La organización seleccionada está inactiva.", según sea la propia o la del Generador.
- Si pasa, `WasteBulkImportStarter` (copia de `GeneratorBulkImportStarter`):
  - guarda `{uuid}.xlsx` en el disco `bulk_imports`;
  - en una transacción crea la carga `QUEUED` con IP y user agent y emite `WASTE_BULK_IMPORT_QUEUED`;
  - despacha fuera de la transacción. Si el despacho falla, la carga pasa a `FAILED` con "No se pudo poner la carga en cola. Vuelve a subir el archivo.", se emite `WASTE_BULK_IMPORT_FAILED` y se responde 503.
- La respuesta es **202** con la carga.

## R3. Autorización en cada bloque (FR-009)

**Decision.** `ProcessWasteBulkImportJob::isStillAuthorized()` exige:

1. El actor existe, está en `ACTIVE`, tiene `wastes.create` y su `tenant_organization_id` sigue siendo el `uploader_organization_id` guardado. El staff solo necesita seguir siendo staff.
2. La organización destino (`acting_organization_id`) existe y `is_active`.
3. Si `acting_organization_id ≠ uploader_organization_id` y el actor no es staff: `hasActiveGeneratorRelationshipWith(acting_organization_id)`.

Si alguna falla, la carga pasa a `FAILED` con `AUTHORIZATION_CHANGED_REASON` (la misma constante de la 001) y emite `WASTE_BULK_IMPORT_FAILED`.

**Rationale.** Es el hueco que la spec 001 cerró tras su revisión de seguridad (A4 y H5), aplicado desde el diseño. Revocar la relación comercial es un control de negocio y debe detener lo que ya está en cola.

## R4. Visibilidad (FR-010, aclaración 1)

**Decision.** `WasteBulkImportPolicy::view(User $actor, WasteBulkImport $import)` concede acceso si se cumple cualquiera de estas condiciones:
- `isPlatformStaff()`;
- `created_by === actor.id`;
- el actor tiene `wastes.create` y su tenant es `uploader_organization_id` o `acting_organization_id`.

Para todo lo demás, un 404 idéntico al de un uuid inexistente o mal formado (`WasteBulkImport::findVisibleOrFail()`, como la 001).

El índice aplica la misma regla en SQL:
- `created_by = actor`;
- o, con `wastes.create`, `uploader_organization_id = tenant` o `acting_organization_id = tenant`;
- el staff ve todas, con un filtro opcional `on_behalf_of_organization_id`.

**Rationale.** La aclaración 1 incluye a la organización dueña de los residuos: el Generador ve las cargas hechas a su nombre por un Subgestor o un Gestor. El permiso que define esa visibilidad es `wastes.create`, la capacidad equivalente a la de declarar residuos. En la 001 era `users.update`, porque allí la acción derivada era corregir correos; aquí no hay acción derivada.

**Riesgo anotado.** Un Generador ve el nombre del archivo y los mensajes de error de filas que subió otra organización. Son datos de sus propios residuos, así que se acepta.

## R5. Auditoría sin petición (FR-007)

**Hechos.**
- El controller emite `WASTE_CREATED` por residuo en el callback, y `WASTE_BULK_IMPORT_EXECUTED` al final con `created`, `errors_count`, `file_sha256` y `file_name`.
- `excludeFromOtherActiveBranches()` emite `BRANCH_WASTE_EXCLUDED` en lote con `logSecurityEventsInBatch(request(), …)`, que en el job no tiene una petición.

**Decision.**
- **Contexto de auditoría.** La carga guarda `request_ip` y `request_user_agent` al subir. El servicio recibe un `$auditContext` y usa `SecurityEventLogger::log()` y `logBatch()` para `WASTE_CREATED` y `BRANCH_WASTE_EXCLUDED`, con los mismos textos y claves de hoy, más `bulk_import_id`, `origin = QUEUE` y `requested_at`.
- **Eventos del lote:**
  - `WASTE_BULK_IMPORT_QUEUED` en la petición;
  - `WASTE_BULK_IMPORT_EXECUTED` una sola vez, junto con `COMPLETED`, con la metadata de hoy más `bulk_import_id`;
  - `WASTE_BULK_IMPORT_FAILED` en `failed()`, en una falla de autorización y en un despacho fallido.
- **El intento sin relación activa** sigue registrándose como hoy en la petición: `WASTE_BULK_IMPORT_EXECUTED FAILURE`.

## R6. Almacenamiento y limpieza (FR-012, FR-013)

**Hechos.** El disco `bulk_imports` (`{uuid}.xlsx` en la raíz y prefijo obligatorio en producción) y `bulk-imports:purge-files` son de la 001. La purga hace tres cosas:
- borra el archivo de las cargas de Generadores con más de 30 días, salvo las `QUEUED` o `PROCESSING`;
- borra los huérfanos del disco con más de 31 días que no estén en `generator_bulk_imports.stored_path`;
- borra los temporales de `tmp-bulk/` con más de 24 horas.

**Decision.**
- Las cargas de Residuos usan el mismo disco y el mismo nombre `{uuid}.xlsx`. El uuid lo asigna cada Starter con `Str::uuid()` (v4 aleatorio) antes de guardar el archivo; el `DEFAULT gen_random_uuid()` de la columna no se usa. Ninguna restricción impide que se repita entre las dos tablas, pero con 122 bits aleatorios la probabilidad es despreciable. (Corregido el 2026-11-21: antes decía que el uuid venía de `gen_random_uuid()`.)
- La purga se extiende:
  - el paso 1 recorre también `waste_bulk_imports`;
  - **el paso 2 cuenta como referenciado un archivo que aparezca en cualquiera de las dos tablas.** Sin esto, el archivo de una carga de Residuos viva de más de 31 días se tomaría por huérfano.
- Un test cubre que un archivo de carga de Residuos viva no se borra.

## R7. Consulta, historial y sondeo (FR-011, FR-014, FR-015)

**Decision.**
- `GET /api/admin/wastes/bulk-imports` (historial de 30 días, sin `errors` ni `items`, `per_page` máximo 50) y `GET /api/admin/wastes/bulk-imports/{uuid}` (`errors` e `items` al terminar), con los mismos recursos y criterios que la 001.
- Pantalla: `WasteBulkImportScreen`
  - toma de `GeneratorBulkImportScreen` el avance, el sondeo cada 3 s con la pestaña visible, la detención por estado final o por `NotFoundError`, el historial con deduplicación por uuid y "Ver más cargas";
  - el resultado conserva las columnas actuales: nombre, código, sede o "Todas las sedes" y peligrosidad.
- El estado de la carga, el sondeo y el historial salen a un hook compartido `useBulkImportPolling` en `frontend/apps/next/features/admin/bulk-import/`. Las dos pantallas lo usan, así se evita una segunda copia de la lógica de sondeo que ya tuvo dos bugs en la 001. Los tests existentes de Generadores deben seguir en verde tras el refactor.

## R8. Sin cambios

- **Límites de frecuencia.** `waste-bulk-import` (5 por hora por usuario y 10 por hora por organización) y `waste-bulk-import-template` no cambian. El sondeo cae bajo el límite general de 300 por minuto.
- **Plantilla.** `WasteBulkImportTemplate` y la descarga con su autorización no cambian (FR-016).
- **Reglas por fila.** Las de `parse()`, `classificationErrors()`, `processRow()` y `resolveAttributes()` no cambian. Solo cambian el lugar del callback de auditoría y el uso de `request()`.

## R9. Gap de esquema (principio I)

`esquema-bd` ya tiene `generator_bulk_imports` y `generator_bulk_import_items` desde la 001. Las dos tablas nuevas (data-model.md) se agregan al implementarlas, igual que en la 001.
