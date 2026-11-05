# Research — 004 Declarar un residuo a partir de un preaprobado

Hallazgos del código vigente (2026-11-04) y decisiones técnicas. Cada decisión cita el código que la sostiene.

## Hallazgos que corrigen la spec original

1. **`usePreapprovedMatch()` hereda la aprobación técnica.** No deja la solicitud pendiente (`WasteTreatmentApprovalController.php` ~788-870, commit `014a1b8`, Fase 3, 2026-08-18). La nueva evaluación nace `technical_status=APPROVED` y copia `technical_approved_by/_at` del origen. Además marca el residuo `is_preapproved=true` y `preapproved_by_organization_id`, y llama a `syncWasteStatus(..., CLS)`. El docblock de arriba del método todavía dice "nace PENDING": está desactualizado. El usuario confirmó el 2026-11-04 que se conserva la herencia.
2. **Defecto: la herencia ocurre en Borrador.** `syncWasteStatus()` solo excluye `APR/SUS`, así que un residuo en `BR` salta directo a `CLS`. En el asistente (`WasteWizard.tsx:476`) la sugerencia se usa con el residuo todavía en `BR`. Resultado: se saltan las validaciones de `submit()` (cantidad, sede, SDS) y luego `submit()` responde 422 "Solo se puede declarar un residuo en estado Borrador".
3. **Textos falsos.** `WasteWizard.tsx:483` ("el Gestor debe confirmarla") y `PreapprovedTreatmentInfo.tsx` ("Al usarlo… que el Gestor debe confirmar") contradicen el comportamiento real.
4. **`preapprovedMatches()` no filtra por relación comercial** (~732-774). Esta es la exposición entre organizaciones que se cierra.
5. **`WasteDetailScreen.tsx` también usa la sugerencia**, sobre residuos ya declarados (`DEC`/`REV`). Ahí la herencia inmediata es correcta, porque las validaciones de la declaración ya pasaron.

## Decisiones

### D1 — Dónde se guarda el origen del residuo
- **Decision**: dos columnas nuevas en `wastes`:
  - `preapproved_source_approval_id`: FK nullable a `waste_treatment_approvals`, `nullOnDelete`. Es la evaluación técnica del preaprobado y determina a la vez el preaprobado (`->waste`) y el tratamiento de sede.
  - `preapproved_source_mode`: `varchar(20)` nullable, con valores `TEMPLATE` (elegido con la tarjeta "Residuo Preaprobado": clasificación fija) o `SUGGESTION` (elegido con la sugerencia pasiva: clasificación editable).
- **Rationale**:
  - Una FK real da integridad y permite consultar el origen después de declarar (FR-014).
  - El modo distingue los dos caminos sin una tabla nueva.
  - `preapproved_by_organization_id`/`is_preapproved` ya existen y se siguen llenando al heredar. Solo dicen "de qué Gestor" y "si heredó", no "de qué preaprobado".
- **Alternatives considered**:
  - `wastes.metadata` jsonb: sin integridad referencial, y el bloqueo de clasificación dependería de leer JSON.
  - FK al residuo preaprobado: obliga a guardar aparte cuál de sus tratamientos se eligió, porque un preaprobado puede tener varios.
- **Gap de esquema (Principio I)**: `esquema-bd` no tiene estas columnas. Se declaran aquí y deben llevarse al skill `esquema-bd` del repo de documentación.

### D2 — Regla de visibilidad en un único servicio
- **Decision**: nuevo `App\Services\PreapprovedVisibilityService`.
  - `visibleGestorOrganizationIds(int $generatorOrganizationId): Collection` devuelve la unión de:
    - `generator_gestor_relationships` activas del Generador;
    - los `gestor_organization_id` de `subgestor_gestor_relationships` activas cuyo Subgestor tiene una `generator_subgestor_relationships` activa con el Generador.
  - Siempre excluye la propia organización del Generador.
  - `visibleApprovalsQuery(int $generatorOrganizationId)` devuelve evaluaciones `is_active` con técnico `APPROVED`, cuyo residuo es tipo `PREAPPROVED`, está activo y es de una organización visible.
- **Rationale**: FR-003 exige la misma regla en catálogo, sugerencia, aplicar y heredar. Un solo punto evita que diverjan. Se calcula sobre la organización dueña del residuo (FR-002), nunca sobre la del actor.
- **Alternatives considered**: reutilizar `User::hasActiveGeneratorRelationshipWith()`. Responde otra pregunta (si el actor está vinculado a un Generador) y no cubre la cadena a través del Subgestor.

### D3 — Herencia diferida a la declaración
- **Decision**: extraer de `usePreapprovedMatch()` la creación de la evaluación heredada y el paso a `CLS` a `App\Services\PreapprovedTreatmentInheritanceService::inherit(Waste, WasteTreatmentApproval $source, User $actor)`.
  - Lo invoca `WasteController::submit()`, dentro de la misma transacción y después de todas sus validaciones, cuando el residuo tiene `preapproved_source_approval_id`.
  - Lo invoca `usePreapprovedMatch()` solo si el residuo ya no está en `BR`, el caso del detalle.
  - Con el residuo en `BR`, `usePreapprovedMatch()` solo registra el origen con `mode=SUGGESTION` y responde 200 sin crear la evaluación.
- **Rationale**: cierra el defecto 2 y cumple FR-011, FR-017b y SC-003. El comportamiento del detalle (DEC/REV) no cambia.
- **Revalidación al declarar**: se comprueba de nuevo la visibilidad (D2) y, en el modo `SUGGESTION`, que el residuo siga compartiendo al menos una corriente Y/A o un código UN con el preaprobado. Si falla, se declara sin heredar (queda `DEC`), se limpia el origen y la respuesta trae `preapproved_warning` (FR-013).
- **Duplicado (FR-012)**: no se crea una evaluación si ya hay una activa del mismo `branch_treatment_id` para ese residuo.

### D4 — Aplicar un preaprobado a un Borrador
- **Decision**: `POST /admin/wastes/{waste}/preapproved-source` con `{treatment_approval_id}`.
  - Solo en `BR`, con `Gate::authorize('update')`.
  - Copia nombre, descripción, categoría, estado físico, unidad, frecuencia, corrientes, UN y peligrosidad. Al copiar, omite los catálogos inactivos y deja ese campo vacío.
  - Recalcula `waste_danger` y copia la SDS (D6). Fija `mode=TEMPLATE`.
  - Volver a aplicar reemplaza todo (FR-015).
- `DELETE /admin/wastes/{waste}/preapproved-source`, solo en `BR`, limpia el origen. Los datos quedan como están, pero editables (FR-015).
- **Rationale**: el asistente ya guarda el Borrador antes de pedir sugerencias, así que existe un `waste_id`. Hacer la copia en el servidor garantiza que la clasificación es exactamente la del preaprobado (SC-004) y que el cliente no puede alterarla.
- **Alternatives considered**: que el frontend copie los datos campo por campo. Rechazado porque deja la clasificación en manos del cliente.

### D5 — Bloqueo de la clasificación
- **Decision**: `syncWasteStreams/UnCodes/HazardCharacteristics` responden 422 cuando `preapproved_source_mode === 'TEMPLATE'`, en cualquier estado. El personal de EcoLink también queda bloqueado: la clasificación fija es del residuo, no del actor. `update()` no toca la clasificación, así que no necesita cambios.
- **Rationale**: FR-008, validado en el servidor y no solo en la pantalla.

### D6 — Ficha de seguridad
- **Copia al aplicar (FR-010b)**: `Storage::disk($src->storage_provider)->copy()` a la ruta del residuo destino (`files/waste/{id}/SDS/{uuid}.pdf`), más una fila `files` nueva con el mismo hash y metadatos. Pasa por `replacePreviousSds()` del residuo destino. Ya no hay UNIQUE global de hash (memoria `project_files_hash_unique_bug`).
- **SDS en el preaprobado (FR-016b)**: el preaprobado es una fila `wastes`, así que `entity_type=WASTE` ya admite `SDS`. Pero `FileController` autoriza con `Gate::authorize('update', $entity)`, que resuelve a `WastePolicy`, mientras que el preaprobado se rige por `PreapprovedWastePolicy`. Se agrega `FileController::authorizeEntity()`, que usa `PreapprovedWastePolicy` para `view`/`update` cuando la entidad es un residuo `PREAPPROVED`, y `Gate` para todo lo demás.
- **Ventana de reemplazo (FR-016c)**: ya la cumple `WastePolicy::update()`, que bloquea `APR`/`SUS` salvo para el personal de EcoLink, y `FileController` la usa. Solo se agregan tests.
- **No quitar sin reemplazo (FR-016d)**: `FileController::destroy()` rechaza (422) borrar la última SDS activa de un residuo no preaprobado, fuera de `BR` y peligroso (`Waste::isHazardous()`). En `BR` sigue permitido, porque `submit()` ya lo valida.

### D7 — Catálogo para la tarjeta "Residuo Preaprobado"
- **Decision**: `GET /admin/wastes/{waste}/preapproved-catalog?search=` devuelve una fila por evaluación visible (D2), con datos mínimos del preaprobado, la organización Gestor, la clasificación y el tratamiento con su sede. Va con alcance de residuo, como `preapproved-matches`, porque el asistente ya tiene un Borrador.
- **Rationale**: la visibilidad depende de la organización dueña del residuo. Usar el residuo evita aceptar un `organization_id` del cliente y así el riesgo de IDOR. Se pagina igual que el resto de los listados (`perPage` ≤ 50).
- **Consecuencia en la UI**: al elegir la tarjeta se guarda primero el Borrador (`persist()`), con nombre provisional si hace falta. Ver plan.

### D8 — Auditoría (FR-019)
Se usa `logSecurityEvent`, como en el resto del módulo:
- `WASTE_PREAPPROVED_SOURCE_SET`: incluye `mode`, `source_approval_id` y `source_waste_id`.
- `WASTE_PREAPPROVED_SOURCE_CLEARED`.
- `WASTE_TREATMENT_APPROVAL_PREAPPROVED_INHERITED`: se emite al declarar.
- `WASTE_PREAPPROVED_INHERITANCE_SKIPPED`: incluye el motivo.

`syncWasteStatus` ya emite `WASTE_CLASSIFIED`. La copia de la SDS emite `FILE_UPLOADED` con `copied_from_file_id`.

### D9 — Seguridad (FR-020)
Antes de cerrar, pasada de `especialista-seguridad` sobre:
- el servicio de visibilidad;
- las rutas nuevas (IDOR por `treatment_approval_id`, que debe responder 404 indistinguible, FR-005);
- la copia de archivos entre organizaciones;
- la autorización de archivos del preaprobado.
