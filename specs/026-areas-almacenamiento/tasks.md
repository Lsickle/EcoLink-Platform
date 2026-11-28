# Tasks: Diseño de áreas de almacenamiento por sede

**Input**: `/specs/026-areas-almacenamiento/` — spec.md (Clarifications 1–10, FR-001…FR-013), plan.md, research.md R1–R6, data-model.md, contracts/api.md, quickstart.md. Prototipo aprobado: `.prototipos/editor-almacenamiento.html` (referencia de UX y de la geometría).

**Tests**: TDD, nombres `spec 026 FR-xxx`. **Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

## Phase 1: Setup
- [X] T001 Línea base: `--parallel --filter='BranchLocation|Branch|PlantReception|Rbac|Permission'`; Vitest de `W/features/admin/branches`.
- [X] T002 Revisar todos los usos de `branch_locations` (muelles: `BranchLocationController`, `plant_reception_schedules.dock_location_id`, `manifest_unload_items.storage_location_id`, selects de la web) y anotar en `data-model.md` cómo quedan filtrados por `location_type = DOCK`. Si algo contradice R1, detenerse y reportar.

## Phase 2: Foundational
- [X] T003 Migraciones `B/database/migrations/2026_11_30_000001..3` (data-model) + test de esquema (CHECKs por forma y por tipo, filas existentes = DOCK).
- [X] T004 [P] Modelos `StorageFloor`, `StorageArea` + factories; `BranchLocation` con `location_type`, scopes `docks()`/`storageSpaces()`; muelles filtrados (test de regresión de muelles y citas).
- [X] T005 [P] Permisos `storage_areas.read` (ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL) y `.manage` (ADMINISTRADOR) + `RbacSeederTest`; policies (organización dueña con rol gestor/subgestor o staff; 404).
- [X] T006 [P] `StorageGeometry` (layout del árbol, validación de cortes, polígono sin cruces, superficie, volumen) + test unitario.
- [X] T007 [P] `StorageSpaceUsage` (interfaz `hasStock`/`storedQuantity`, hoy siempre vacía) + test de contrato.

## Phase 3: US1–US3 — Diseño (P1) 🎯 MVP
- [X] T008 [P] [US1] Test `StorageLayoutApiTest` (contracts §1–§5, FR-001–FR-011): leer layout; CRUD de pisos; crear áreas de las 3 formas; PUT con árbol (dividir, mover línea, unir) que sincroniza espacios; geometría inválida → 422; versión → 409; umbrales; auditoría; 404 a otra organización; solo lectura para OPERACIONES.
- [X] T009 [US1] `StorageLayoutService`, controladores, requests, resources, rutas.
- [X] T010 [P] [US1] Cliente `P/features/admin/storageLayout{Api,Types}.ts` + test.
- [X] T011 [P] [US1] `W/features/admin/storage/storageGeometry.ts` (mismo cálculo que el prototipo: layout, dividers, linesIn, límites de arrastre, cotas, superficie, cruces) + tests unitarios.
- [X] T012 [US1] `StorageDesignerScreen` + página `W/app/(dashboard)/admin/branches/[id]/storage/page.tsx`: tres columnas, `FloorsPanel`, `StorageCanvas` (cuadrícula 1 m, zoom con ajuste al ancho, cotas), `RectAreaShape` (dividir con clic, arrastrar líneas, quitar línea), `SpacePropertiesPanel`, `NewAreaDialog` (nombre, medidas, alto, capacidad, unidad, umbrales con leyenda), guardar con `expected_version` (409 → aviso y recarga). Botón "Áreas de almacenamiento" en el detalle de la sede. Tests.
- [X] T013 [US2] `PolygonAreaShape` (vértices arrastrables, "+" en lados, quitar vértice, medida por lado) y `EllipseAreaShape` (asas de radios, cotas de diámetros) + tests.
- [X] T014 [US3] Capacidad, unidad y umbrales por espacio en el panel (validación amarillo < rojo ≤ 100), reparto proporcional al dividir; tests.

## Phase 4: US4 — Bloqueo y acceso (P2)
- [X] T015 [P] [US4] Test `StorageLayoutStockGuardTest` (FR-009) con un `StorageSpaceUsage` falso que reporta stock: dividir, unir, achicar, cambiar unidad, bajar capacidad, borrar área o piso → 422 `SPACE_HAS_STOCK`.
- [X] T016 [US4] Reglas en el servicio; web: solo lectura sin `permissions.manage`, mensajes de `SPACE_HAS_STOCK` con los espacios afectados.

## Phase 5: Cierre
- [X] T017 Suites completas (con `next dev` apagado) + Pint.
- [X] T018 Revisión de seguridad.
- [X] T019 `/code-review` y correcciones.
- [X] T020 Navegador (Playwright en WSL) con `quickstart.md`.
- [X] T021 `esquema-bd`, memoria, despliegue (migraciones, seeders de permisos).
- [X] T022 Commit (2026-11-28): `feat(almacenamiento): diseño de áreas de almacenamiento por sede (spec 026)`.

## Línea base y resultados
- T001 (2026-11-28, backend): `--parallel --filter='BranchLocation|Branch|PlantReception|Rbac|Permission'` → 628/628 (4 fallas iniciales de entorno: discos de prueba de root en `storage/framework/testing`, corregidos con `chown`). Vitest `features/admin/Branch*` → 8 archivos, 119/119.
- Backend T003–T009, T015, T016 (servicio) (2026-11-28): `tests/Feature/Storage` + `tests/Unit/Storage` 119 tests (+ `BranchLocationControllerTest` = 129/129). Regresión `--parallel --filter='Storage|BranchLocation|Branch|PlantReception|ManifestUnload|Rbac|Permission'` → 832/832. T016: reglas del servicio hechas; falta la parte web. Migraciones y `PermissionSeeder`/`RolePermissionSeeder` aplicados en desarrollo. Detalles del contrato: `contracts/api.md` §Detalles.
- Revisión de seguridad 026, puntos R1–R7 aplicados en el backend (2026-11-28): `tests/Feature/Storage` + `tests/Unit/Storage` + `ManifestUnloadControllerTest` = 175/175; regresión `--parallel` con el mismo filtro → 851/851.
- /code-review 026, hallazgos 1–4 del backend (2026-11-28): 145/145 en Storage; regresión `--parallel` → 859/859.

### Cierre (2026-11-28)
- T017: backend 6161 passed; Vitest 3579/3580 (1 inestable de TransportPersonnelDetailScreen, anterior, pasa solo); tsc 0; Pint aplicado a AppServiceProvider y routes/api.php.
- T018: seguridad sin críticos/altos; R1–R7 aplicados (storage_location_id prohibido, forma fija con residuos, topes, limitador, auditoría antes/después, DELETE con versión).
- T019: /code-review: 7 hallazgos corregidos (origin de cortes, capacidad es-CO, centro de elipse, integer:strict, colisión de código, down() sin binding, auditoría de borrado).
- T020: navegador contra backend real (sede 34): crear, dividir, arrastrar, persistir; Operaciones solo lectura; generador 404; etiquetas recortadas.
- T021: esquema-bd punto 32, memoria.
