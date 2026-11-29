# Tasks: Inventario de almacenamiento por sede

**Input**: `/specs/027-inventario-almacenamiento/` — spec.md (Clarifications 1–19, FR-001…FR-023), plan.md, research.md R1–R8, data-model.md, contracts/api.md, quickstart.md.

**Tests**: TDD, nombres `spec 027 FR-xxx`. **Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

## Phase 1: Setup
- [X] T001 Línea base: `--parallel --filter='Storage|ReceivedLot|TreatmentExecution|Notification|Certificate'`; Vitest de `W/features/admin/{storage,treatments}`.

## Phase 2: Foundational
- [X] T002 Migraciones (data-model): `storage_placements`, `storage_movements` (triggers de solo inserción, CHECKs por tipo, espacio STORAGE de la misma sede, litros según unidad, capacidad diferida), `branch_locations.storage_alert_level`; trigger B1 de la 028 suma almacenamiento; `down()` de la 026 000003 apunta a `storage_placements`. Test de esquema.
- [X] T003 [P] Modelos + factories; `PlacementStorageSpaceUsage` reemplaza a `EmptyStorageSpaceUsage` (tests de la 026 con stock real: forma, alto, capacidad, borrar).
- [X] T004 [P] Permiso `storage_inventory.operate` + `RbacSeederTest`; evento `storage.space_level_reached` + plantilla (023) + test del seeder.
- [X] T005 `UnplacedQuantity` (R2) con test unitario (tope, ingresos, regresos, tratado directo; agrupado y por residuo).

## Phase 3: US1–US3 — Mapa, ubicar, buscar (P1)
- [X] T006 [US1] Test `StorageInventoryReadTest` (contracts §1): mapa con ocupación y nivel, contenido, por ubicar, búsqueda (generador encuentra agrupados), 404 a otra organización, solo lectura para Técnico y staff.
- [X] T007 [US2] Test `StoragePlaceTest` (FR-002–FR-005): ubicar kg/L, cupo, por ubicar, sede, concurrencia (dos ingresos no exceden).
- [X] T008 [US1-3] `StorageInventoryService::place`, `StorageInventoryQuery`, controlador, requests, rutas, limitador.

## Phase 4: US4, US7 — Traslados y salidas (P1/P2)
- [X] T009 [US4] Test `StorageTransferTest` (FR-009, FR-013, FR-015): traslado kg↔L, cupo, mismo espacio, vaciado de litros, dos áreas (orden de bloqueo) y carrera con el rediseño de la 026.
- [X] T010 [US7] Test `StorageWithdrawTest` (FR-012): merma con justificación, entrega con destino/referencia y `delivered_kg` del lote (ledger, origen STORAGE).
- [X] T011 `transfer`, `withdraw` + historial (`movements`).

## Phase 5: US5–US6 — Tratamiento (P1/P2)
- [X] T012 [US5] Test `StorageTreatTest` (FR-010, FR-012a): desde el mapa nueva ejecución o en proceso, sin distribución, misma sede, tope y mezcla; anulación y quitar lote devuelven al espacio o a Por ubicar; bajar cantidad devuelve.
- [X] T013 [US6] Test `TreatmentStorageSourcesTest` (FR-011): `STORAGE_SOURCES_REQUIRED`, fuentes ≤ aumento; Pendientes con `stored_kg`.
- [X] T014 `treat` + cambios en `TreatmentExecutionService` (fuentes, regresos) + recursos.

## Phase 6: US8–US9 — Avisos e historial (P2/P3)
- [X] T015 [US8] Test `StorageAlertTest` (FR-021): amarillo, rojo, sin repetir, re-cruce tras bajar, evento desactivado, destinatarios (Operaciones y Administrador de la dueña), sin datos de generadores.
- [X] T016 `StorageAlertLevel` + notificación después del commit.

## Phase 7: Web
- [X] T017 [P] `P/features/admin/storageInventory{Api,Types}.ts` + tests; tipos de tratamientos con `storage_sources`.
- [X] T018 `StorageInventoryScreen` (pisos, plano con ocupación, por ubicar, buscador, contenido con columna dividida) + página + botón en la sede y entrada de menú.
- [X] T019 Arrastre (por ubicar → espacio, espacio → espacio/columna, → "Tratar") con modales de cantidad (kg/L) y alternativas con botón/teclado.
- [X] T020 Modales de salida (merma, entrega) e historial.
- [X] T021 `TreatmentPendingScreen`/`TreatmentExecutionScreen`: paso "¿De qué espacio sale?" y regresos al anular.

## Phase 8: Cierre
- [X] T022 Suites completas (con `next dev` apagado) + Pint.
- [X] T023 Revisión de seguridad.
- [X] T024 `/code-review` y correcciones.
- [X] T025 Navegador (Playwright en WSL) con `quickstart.md`.
- [X] T026 `esquema-bd` punto 34, memoria, despliegue.
- [X] T027 Commit (2026-11-29): `feat(almacenamiento): inventario de almacenamiento por sede (spec 027)`.

## Línea base y resultados

**Backend T001–T016 (2026-11-28)**

- **T001**: Vitest `features/admin/storage` + `features/admin/treatments`: 11 archivos, 145 tests verdes. Backend `--parallel --filter='Storage|ReceivedLot|TreatmentExecution|Notification|Certificate'`: 1007/1007 (la primera corrida tuvo 70 errores por permisos de `storage/framework/testing` creados como root; se corrigió con `chown` y se repitió).
- **T002**: migración `2026_12_02_000001_create_storage_inventory_tables` (tablas, CHECKs por tipo, triggers de solo inserción, sin DELETE/TRUNCATE, coherencia lote/espacio/sede/organización, litros según unidad, capacidad diferida, `storage_alert_level`, trigger B1 de la 028 con almacenamiento; `down()` negado en producción). `down()` de la 026 000003 apunta a `storage_placements`. `Spec027SchemaTest` 9 tests. Base local respaldada (`laravel_pre_027.dump`) y migrada.
- **T003**: `StoragePlacement`, `StorageMovement`, `PlacementStorageSpaceUsage` registrado; `RealStockGuardTest` (2) y tests de la 026 ajustados al inventario real (`StorageSpaceUsageContractTest`, `StorageSecurityReviewTest` R7(d)). Sin factories nuevas: las estancias y movimientos solo se crean por el servicio (o directo en el libro en los tests de cálculo).
- **T004**: permiso `storage_inventory.operate` (158 permisos; ADMINISTRADOR 157, OPERACIONES 43); evento `storage.space_level_reached` (37 avisos, 36 activos; categoría `storage`; 24 notificaciones de bandeja). Sembrado en la base local.
- **T005**: `UnplacedQuantity` (`forGroups`, `forLots`, `rawForGroups`) + `UnplacedQuantityTest` (2).
- **T006–T008**: `StorageInventoryPolicy`, `StorageInventoryQuery`, `StorageInventoryController`, rutas y limitador `storage-inventory-write`. `StorageInventoryReadTest` (6), `StoragePlaceTest` (8).
- **T009–T011**: `transfer`, `withdraw`, historial; `WasteQuantityLedger::onStorageDelivered` (origen STORAGE). `StorageTransferTest` (5), `StorageWithdrawTest` (5).
- **T012–T014**: `StorageTreatFromMap`, `StorageTreatmentSources` y cambios en `TreatmentExecutionService` (create/update/cancel: manejos → áreas → tratamiento; `storage_sources`; regresos) y en el controlador (`storage_returns`, `stored_kg`, `placements_count`). `StorageTreatTest` (7), `TreatmentStorageSourcesTest` (6).
- **T015–T016**: `StorageAlertLevel` + `StorageSpaceLevelReachedNotification` (después del commit). `StorageAlertTest` (6).
- Regresiones por fase (`--parallel`, filtro de T001 ampliado): fase 2 1060/1060 (+`Rbac`); fase 3 1074/1074; fase 4 1099/1099 (+`WasteQuantit`); fases 5–6 1432/1432 (+`Treatment`). Sin procesos huérfanos. Pint con rutas explícitas.
- Diferencias de contrato: `contracts/api.md`, "Detalles de la implementación".
- **Clarifications 20–22** (2026-11-28): `BRANCH_INACTIVE` en ubicar y trasladar; regresos a Por ubicar si la sede está inactiva; `quantities` por HTTP al crear. `StorageInactiveBranchTest` (3) y 2 tests más en `TreatmentStorageSourcesTest`.
- **Revisión de seguridad y Clarifications 23–25** (2026-11-29): M1 (a: la 026 no cambia la unidad con residuo salido hacia un tratamiento sin finalizar —`StorageSpaceUsage::withPendingReturns`—; b: `lockedPlacement` normaliza; c: `giveBack` a Por ubicar), B1 (policy de tratamientos; organización inactiva 404), B2 (filtro SQL `UnplacedQuantity::rawSql`, topes 500/50, limitador de búsqueda), B3 (enfriamiento 1 h), B4 (migración `2026_12_02_000002`), B5, B6, B7; pedidos de la web (estancias del lote, `lots` en `STORAGE_SOURCES_REQUIRED`, `treatment` en el lote). `Spec027SecurityReviewTest` (13), `OverPlacedTest` (1) y tests nuevos en `StorageInactiveBranchTest` y `TreatmentStorageSourcesTest`.
- **/code-review** (2026-11-29): Clarification 26 (tope por residuo en Por residuo, `UnplacedQuantity::rawForPerWasteLots`); `lot_uuids` anidados → 422; `StoragePlacementFactory` y `StorageMovementFactory` (usadas en `StorageInventoryScenario`). Tests: `UnplacedQuantityTest` (Por residuo reescrito), `StoragePlaceTest` (+1), `TreatmentStorageSourcesTest` (+1), `StorageFactoriesTest` (1).


### Cierre (2026-11-29)
- T022: backend 6341/6341; Vitest 3703/3704 (1 inestable conocido de TransportPersonnelDetailScreen, anterior, pasa solo); tsc 0; Pint pasa (55 archivos).
- T023: seguridad sin críticos/altos; M1 (cambio de unidad), M2 (Cl. 24), B1–B7 aplicados; Cl. 23 y 25.
- T024: /code-review: tope por residuo (Cl. 26), error del reintento visible en el diálogo, error al cargar ubicaciones, valores viejos, 500 con lot_uuids anidados, factories.
- T025: navegador (qa-operaciones-g, sede 34): mapa con 3 espacios coloreados, Por ubicar con residuos reales, búsqueda "S12" → 13 residuos con su ubicación (Piso 1 · Bodega RESPEL oeste oeste — 1 kg); arrastre y modales probados por el agente web.
- T026: esquema-bd punto 34, memoria.
