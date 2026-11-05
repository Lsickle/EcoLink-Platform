# Research: Residuos por sede mediante exclusiones

## R1. Cómo modelar "aplica en todas las sedes salvo…"

- **Decision**: tabla nueva `branch_waste_exclusions` (una fila por par sede–residuo excluido). La ausencia de fila = el residuo aplica en esa sede.
- **Rationale**: cumple FR-003 sin código adicional, porque una sede nueva no tiene filas y por tanto recibe todos los residuos. Una tabla de inclusiones obligaría a insertar filas para cada residuo al crear una sede, y a cada sede al declarar un residuo. Ese es justo el acoplamiento que el usuario descartó.
- **Alternatives considered**: tabla de inclusiones `branch_wastes` (descartada por lo anterior); columna JSON de sedes excluidas en `wastes` (sin integridad referencial ni índice por sede, y la pestaña consulta por sede).

## R2. Qué permiso gobierna las exclusiones

- **Decision**: reutilizar `branches.update` para excluir e incluir, y `branches.read` para ver la pestaña. Sin permiso nuevo.
- **Rationale**: el usuario fijó que lo hace "el administrador de la organización". En `RolePermissionSeeder`, `branches.update` es del rol ADMINISTRADOR y está en la misma política (`BranchPolicy::update`) que ya acota a la organización propia con `Branch::isAccessibleBy()`, que deja pasar al personal de EcoLink (FR-007, FR-009). Excluir un residuo es configurar la sede. Un permiso nuevo exigiría pasar por el Catálogo de Permisos y su gap de nomenclatura sin ganar nada.
- **Alternatives considered**: permiso nuevo `branch_wastes.manage` (más granular, pero sin un caso de uso que lo pida hoy; se puede separar después sin migrar datos).

## R3. Auditoría de exclusiones (FR-002, FR-010)

- **Decision**: la fila guarda `created_by` y `created_at`. Cada exclusión o inclusión registra un `SecurityLog` con eventos nuevos `BRANCH_WASTE_EXCLUDED` y `BRANCH_WASTE_INCLUDED`, con `metadata.branch_id` y `metadata.waste_id`, y ambos se agregan a `BranchController::BRANCH_EVENTS`, así salen en la pestaña Auditoría de la sede sin cambios en el frontend.
- **Rationale**: es el mecanismo que ya usa la auditoría de sedes. Volver a incluir borra la fila (hard delete): el historial queda en el log, no en la tabla.
- **Alternatives considered**: soft delete en la tabla de exclusiones (duplica el historial que ya da el log y complica la unicidad sede–residuo).

## R4. Qué hacer con `wastes.branch_id`

- **Decision**: la columna se conserva en la base, pero la aplicación deja de escribirla y de mostrarla para residuos de Generador: sale de la validación de `WasteController` (store/update), del filtro `branch_id` del listado, del detalle del residuo y del asistente. La carga masiva deja de llenarla. No se borra ni se limpia el dato existente (FR-022, opción B: "se ignora"). En `esquema-bd` se marca como **obsoleta para residuos de Generador**. Su eliminación queda como deuda en Linear.
- **Rationale**: quitar la columna toca la factory, los seeders de demo, más de 10 archivos de test y el formulario de preaprobados (`PreapprovedWasteController` también la valida). Es un cambio de alto riesgo y sin valor para el usuario en esta spec. Dejarla sin uso cumple "se ignora" y es reversible.
- **Alternatives considered**: eliminar la columna ahora (riesgo y alcance desproporcionados); ponerla en NULL con una migración (borra información sin necesidad, ya que nada la lee).
- **Fuera de alcance**: `PreapprovedWasteController` (catálogo del Gestor) no cambia.

## R5. Filtrado en solicitudes de servicio (FR-011 a FR-014)

- **Decision**:
  - `GET /service-requests/eligible-wastes` acepta un `branch_id` opcional. Si viene, excluye los residuos con exclusión en esa sede, y la sede debe pertenecer a la organización generadora.
  - `store()` y `update()` de `ServiceRequestController`, en el bucle que ya valida cada ítem (anti-IDOR, D-S06), rechazan con 422 el ítem cuyo residuo está excluido de la sede de la solicitud (`items.{i}.waste_id`).
  - Esa validación aplica solo mientras la solicitud está en DRAFT, que es el único estado editable.
  - El asistente pide los residuos elegibles con la Sede Solicitante y los vuelve a pedir si cambia. Los ítems ya agregados que no aplican en la nueva sede se marcan, y el envío queda bloqueado.
- **Rationale**: la regla vive en el backend (misma postura que el comentario de `eligibleWastes()`: duplicarla en el cliente garantiza que se separen). El cliente solo refleja.
- **Alternatives considered**: filtrar solo en el frontend (deja un hueco de autorización); que `branch_id` sea obligatorio en `eligible-wastes` (rompería llamadas existentes sin sede todavía elegida).

## R6. Carga masiva (FR-017 a FR-020)

- **Decision**: `sede` sale de `REQUIRED_COLUMNS` en `WasteBulkImportService` y pierde el `*` rojo en `WasteBulkImportTemplate`, con la nota nueva. Si una fila trae sede, se resuelve igual que hoy, y dentro de la misma transacción de la fila se crean exclusiones para todas las demás sedes **activas** de la organización.
- **Rationale**: conserva las salvaguardas de la spec 003 y su transacción por fila.

## R7. Pestaña Residuos en el detalle de la sede

- **Decision**: endpoint `GET /branches/{branch}/wastes`, paginado, con búsqueda por nombre o código. Lista los residuos de Generador (todo lo que no sea la referencia del catálogo del Gestor, `waste_type` PREAPPROVED, ni una plantilla; corregido en la implementación porque `is_preapproved` también marca residuos del Generador declarados desde un preaprobado) de la organización de la sede, con `is_excluded`. `POST /branches/{branch}/wastes/{waste}/exclusion` excluye y `DELETE` sobre la misma ruta vuelve a incluir. Ambas operaciones son idempotentes.
- **Rationale**: sigue el patrón de las pestañas existentes (`/branches/{branch}/users`, `/contacts`, `/activity`), con carga perezosa al abrir la pestaña en `BranchDetailScreen`.
