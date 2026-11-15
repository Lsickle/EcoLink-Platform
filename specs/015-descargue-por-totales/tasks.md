# Tasks: Descargue por totales con peso recibido y tolerancia por gestor

**Input**: Design documents from `/specs/015-descargue-por-totales/`

**Prerequisites**: plan.md, spec.md (decisiones 1–5, aclaraciones 6–8), research.md (R1–R9), data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios (constitución IV, TDD). Primero el test, en rojo. Los nombres llevan IDs (FR-xxx, RN-xxx, CU-073).

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`
- Suite completa: `… --parallel`
- Pint: `vendor/bin/pint --dirty --format agent`
- Vitest: `cd frontend/apps/next && yarn vitest run <ruta>`
- Tipos: `npx tsc --noEmit -p .`

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo:
  - `--filter='CollectionRoute|ManifestUnload|ManifestLoad|UnloadRequest|RouteCheckpoint|AdditionalWaste|Organization'` en `B`;
  - Vitest de `features/admin/collection-routes`, `features/admin/manifest-unloads`, `features/admin/manifest-loads` y `features/admin/unload-requests`.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T002 Test de esquema en `B/tests/Feature/Spec015SchemaTest.php`:
  - `unload_receptions`, `unload_reception_groups` y `unload_reception_group_items`, con sus CHECK y UNIQUE (data-model §1–3);
  - las columnas nuevas de `manifest_unloads` y su índice único nuevo (§4);
  - `manifest_unload_signatures`, con el trigger de solo inserción (§5);
  - `organization_business_roles.unload_tolerance_percent` con su CHECK 0–100 (§6).
- [X] T003 Migraciones `B/database/migrations/2026_11_14_00000{1..5}_*.php` según data-model §1–6, incluido el trigger de inmutabilidad de `manifest_unloads`, con el patrón de `2026_11_12_000004`/`000006`. No romper el flujo viejo de la Fase 5: el CHECK `unload_request_id` o `manifest_load_id` sigue.
- [X] T004 [P] Modelos `B/app/Models/{UnloadReception,UnloadReceptionGroup,UnloadReceptionGroupItem,ManifestUnloadSignature}.php` con sus factories y relaciones:
  - `TransportRouteStop::unloadReception()`;
  - `ManifestUnload::signatures()`;
  - `ManifestUnload::reception()`.

  Las columnas sensibles van fuera de `$fillable`.
- [X] T005 [P] Permiso `unload_receptions.weigh` (OPERACIONES y ADMINISTRADOR) en `B/database/seeders/PermissionSeeder.php` y `RolePermissionSeeder.php`. Constante `DocumentSequence::MANIFEST_UNLOAD` en `B/app/Services/DocumentSequence.php`. Test de seeders.
- [X] T006 Extraer de `B/app/Services/ManifestLoadPdfRenderer.php` un `B/app/Services/PdfDocumentRenderer.php` común:
  - el "Página X de Y" con `page_text`;
  - la marca de agua;
  - el guardado en el disco `manifests` con huella y la fila `files` parametrizada por `entity_type`.

  `ManifestLoadPdfRenderer` lo usa sin cambiar su salida. La red de seguridad es `--filter='ManifestLoad|Pdf'`, que debe seguir en verde.
- [X] T007 Ayudantes de test:
  - en `B/tests/Support/` (`CollectionRouteScenario`, `ManifestLoadScenario` o uno nuevo `UnloadReceptionScenario`): crear una planta que opera en EcoLink con usuario OPERACIONES y un gestor de referencia; abrir, declarar, pesar y firmar una recepción; y cerrar una externa con comprobante;
  - un ayudante `unloadStop()` que reemplace las llamadas actuales a `POST …/unload` en los tests de 012–014.

**Checkpoint**: esquema, permisos y PDF común listos; la suite de la 013 y la 014 sigue en verde.

---

## Phase 3: User Story 1 — Carga a bordo por totales (P1) 🎯 MVP

**Independent Test**: quickstart escenario 1.

- [X] T008 [P] [US1] `B/tests/Feature/Admin/UnloadReceptionBuilderTest.php` (FR-001 a FR-004, decisión 1):
  - grupos tratamiento + gestor con kg, residuos y generadores;
  - nombres distintos con el mismo tratamiento y gestor van en un solo grupo;
  - los ítems con `unload_stop_id` de otra parada salen en "sigue a bordo";
  - un ítem sin peso suma `missing_weight_count`;
  - las recolecciones no recogidas quedan fuera;
  - el residuo adicional de la 014 entra en su grupo;
  - en cadena y delegada el gestor es la organización dueña de la sede del tratamiento.
- [X] T009 [P] [US1] `B/tests/Feature/Admin/UnloadReceptionOpenTest.php` (FR-016):
  - `GET …/stops/{stop}/reception` crea la recepción en `OPEN` con el modo correcto (PLATFORM o EXTERNAL) y la devuelve idempotente;
  - exige llegada vigente (`ARRIVAL_REQUIRED`), recolecciones resueltas y manifiestos de cargue firmados (`MANIFEST_NOT_SIGNED`);
  - solo tripulación asignada o Logística;
  - `POST …/unload` → 410.
- [X] T010 [US1] `B/app/Services/UnloadReceptionBuilder.php` (R2): armado de grupos, a bordo y "sigue a bordo".
- [X] T011 [US1] `B/app/Http/Controllers/Api/Admin/UnloadReceptionController.php` (vista del transportador) y ruta en `B/routes/api.php` (scopeBindings). `CollectionRouteController::unload` → 410. `B/app/Policies/UnloadReceptionPolicy.php`: tripulación por asignación (014), Logística por organización. Resource con `permissions`.
- [X] T012 [US1] Actualizar los tests existentes que marcan "Descargado" (`grep -rl "/unload'" B/tests`) para usar el ayudante de T007. Suite de recorridos en verde.
  - Hecho con un PUENTE: `UnloadReceptionScenario::closeViaService()` abre la recepción por API (exigencias reales) y la cierra con `UnloadReceptionService::completeStop()` escribiendo los grupos directo (declarado = recibido = cargado). Cuando existan declare/weigh/firmas/external-close (US2/US3), esos 13 archivos deben pasar a `unloadStop()`.

---

## Phase 4: User Story 5 — Tolerancia por gestor (P2, la necesitan US2 y US3)

**Independent Test**: quickstart escenario 8.

- [X] T013 [P] [US5] `B/tests/Feature/Admin/UnloadToleranceTest.php` (FR-009, FR-012):
  - `PUT /organizations/{org}/business-roles/{role}/unload-tolerance`: ADMINISTRADOR de una organización que opera en la plataforma puede; un gestor de referencia solo con staff; otra organización → 403;
  - valores fuera de 0–100 → 422;
  - solo el rol que trata residuos;
  - el detalle de la organización expone el valor.
- [X] T014 [US5] Endpoint en `B/app/Http/Controllers/Api/Admin/OrganizationController.php` (hermano de `setBusinessRoleOperatingMode`), con su ruta, y el servicio de tolerancia aplicable `B/app/Services/UnloadTolerance.php` (R5): la del gestor del grupo, o la de la receptora si es otra organización, con `tolerance_source`; NULL vale 0.

- [X] T014a [US5] Aclaración 10: el endpoint de tolerancia acepta también el rol de Subgestor (organización que recibe en la delegada) y `UnloadTolerance::forGroup` usa su valor cuando la receptora es el Subgestor. Tests primero en `B/tests/Feature/Admin/UnloadToleranceTest.php`.

---

## Phase 5: User Story 2 — Planta de EcoLink (P1) 🎯 MVP

**Independent Test**: quickstart escenarios 2–5.

- [X] T015 [P] [US2] `B/tests/Feature/Admin/UnloadReceptionDeclareTest.php` (FR-002, decisión 2): declarar el total; declarar más que lo cargado → 422 `DECLARED_EXCEEDS_LOADED`; falta un grupo → 422; recepción ≠ OPEN → 422; 409 si la versión no coincide.
- [X] T016 [P] [US2] `B/tests/Feature/Admin/UnloadReceptionWeighTest.php` (FR-005, FR-007, FR-010 a FR-014):
  - `GET /unload-receptions` y `/{id}` para OPERACIONES de la receptora (solo sus plantas, sin otras paradas);
  - `POST /unload-receptions/{id}/weigh` registra pesos, diferencia y tolerancia copiada;
  - 102 sobre 100 al 2 % queda sin conciliación; 103 queda con ella; 102 exacto se acepta;
  - genera `MDE-{año}-000001` (secuencia por receptora) con su snapshot;
  - recepción en WEIGHED;
  - el transportador → 403; otra organización → 403.
- [X] T017 [P] [US2] `B/tests/Feature/Admin/ManifestUnloadSignatureTest.php` (aclaración 6):
  - firma RECEIVER (OPERACIONES de la receptora, a su nombre) y luego CARRIER (conductor o auxiliar asignado, con `signer_capacity`);
  - orden obligatorio; imagen validada;
  - con las dos firmas: SIGNED, PDF inmutable con huella, recepción CLOSED y parada UNLOADED;
  - el trigger impide alterar firmas y snapshot;
  - Logística no firma en sitio; el staff no firma.
- [X] T018 [P] [US2] `B/tests/Feature/Pdf/ManifestUnloadPdfRendererTest.php`:
  - grupos con cargado, declarado, recibido, diferencia y marca de conciliación;
  - marca de agua, "Página X de Y", hora de Bogotá, enmascarado D9/D10.
- [X] T019 [P] [US2] `B/tests/Feature/Admin/RouteCheckpointUnloadDepartTest.php` (aclaración 8, FR-014a): `depart` de una parada UNLOAD sin recepción CLOSED → 422 `RECEPTION_NOT_CLOSED`, indicando lo que falta; con CLOSED, se acepta.
- [X] T020 [US2] `B/app/Services/UnloadReceptionService.php`: declarar y pesar, con el cálculo de diferencia y tolerancia (R4, R5) y `requires_conciliation`.
- [X] T021 [US2] `B/app/Services/ManifestUnloadIssuer.php`:
  - snapshot, `content_hash` y número MDE;
  - PDF con la plantilla nueva `B/resources/views/pdf/manifest-unload.blade.php` vía `PdfDocumentRenderer`;
  - retención de 5 años.
- [X] T022 [US2] Reescribir `B/app/Services/ManifestUnloadSignatureService.php` (firmas con imagen en `manifest_unload_signatures`, orden, cierre) y `B/app/Policies/ManifestUnloadPolicy.php` para la recepción por recorrido, sin romper el flujo viejo de la Fase 5 (UR con cita). Endpoints `/manifest-unloads/{id}/signatures` y `/pdf`.
- [X] T023 [US2] Vista de la planta en `UnloadReceptionController` (listado y detalle por UR, `weigh`) y `depart` UNLOAD en `B/app/Services/CollectionRouteCheckpoints.php`. Al cerrar, se sigue llamando a `applyActualsForUnload` (R8).
  - Los tests del puente de T012 pasan al flujo real con `UnloadReceptionScenario::unload()` (declarar, pesar, firmar). Quedan en el puente `closeViaService()` solo los casos EXTERNAL (hasta US3) y `AdditionalWasteFlowTest` (prueba el 422 del cierre común con la recepción OPEN).

---

## Phase 6: User Story 3 — Gestor externo (P1)

**Independent Test**: quickstart escenario 6.

- [X] T024 [P] [US3] `B/tests/Feature/Admin/UnloadReceptionExternalTest.php` (FR-006, FR-008, FR-015):
  - el transportador registra los pesos;
  - sin comprobante → 422 `RECEIPT_REQUIRED`;
  - con un PDF o una imagen → CLOSED, parada UNLOADED y sin manifiesto de EcoLink;
  - tolerancia del gestor de referencia;
  - descarga del comprobante para quien ve la recepción; otra organización → 403;
  - `.exe` o más de 10 MB → 422.
- [X] T025 [US3] Entidad `UNLOAD_RECEPTION` y categoría `UNLOAD_RECEIPT` en `B/app/Models/File.php` y `B/app/Http/Controllers/Api/Admin/FileController.php` (pdf o imagen, 10 MB, hasta 5), autorizadas por `UnloadReceptionPolicy`. `external-close` en el servicio y en el controlador.

- [X] T025a [US3] Aclaración 9: en la delegada, `CollectionRouteEditor::unloadScope`/`isUnloadableBranch` admite también la sede del tratamiento aprobado cuando su gestor es de referencia (además de las plantas del Subgestor). La Solicitud de Descargue de esa planta se crea como hoy, pero no espera decisión de nadie (el gestor externo no usa EcoLink): definir en el plan si queda APPROVED automáticamente o simplemente no se exige (hoy el descargue no exige UR aprobada). Enmascarado D9/D10 sin cambios para el Generador. Tests primero (editor, confirmación y recepción EXTERNAL de punta a punta).

---

## Phase 7: User Story 4 — Parcial y remanente (P2)

**Independent Test**: quickstart escenario 7.

- [X] T026 [P] [US4] `B/tests/Feature/Admin/UnloadReceptionPartialTest.php` (FR-002, FR-014b, aclaración 7):
  - parcial sin motivo → 422 `PARTIAL_REASON_REQUIRED`;
  - con motivo, la comparación se hace contra lo declarado, y `remaining_kg` y `unloaded_weight_kg` quedan proporcionales y marcados como estimados;
  - el remanente se ofrece en el siguiente descargue de la misma receptora;
  - si el recorrido finaliza con remanente, el grupo queda `pending_unload`, y `GET /unload-receptions/pending-unload` lo lista para Logística.
- [X] T027 [US4] Remanente en `UnloadReceptionBuilder` y `UnloadReceptionService`; marcar `pending_unload` en la auto-finalización (`CollectionRouteExecution::completeRoute`); endpoint de pendientes y filtro `requires_conciliation` (FR-013).

---

## Phase 8: Revisión de seguridad

- [X] T028 `especialista-seguridad` sobre el backend de la 015 (research R9):
  - la planta escribe sobre la parada de otra organización solo a través de su UR;
  - el transportador no registra pesos en una planta de EcoLink;
  - comprobantes de otra organización;
  - firmas e inmutabilidad;
  - enmascarado de cadena y delegada en la vista de la planta, el PDF y los listados;
  - IDOR de `{reception}`, `{group}` y `{manifest}`.

  Registrar los hallazgos en `research.md`.
- [X] T028a Ajustes antes de la web: aclaración 11 (estado "Externa" de la Solicitud de Descargue de un gestor externo: catálogo de estados, `syncForRoute`, excluir de pendientes de aprobar, cierre al cerrar la recepción); aclaración 12 (`skipUnloadWithoutCollections` no salta un descargue con remanente ofrecible); mensaje propio del límite de comprobantes de la recepción. Tests primero.
- [X] T029 Cerrar los hallazgos aceptados con TDD y llevar al usuario los que sean de negocio. (T1–T9, N3 y aclaraciones 13, 15 y 16; ver research "Cierre de T028a y T029".)

---

## Phase 9: Web

- [X] T030 [P] Cliente y tipos en `P/features/admin/api.ts` y en `P/features/admin/` (tipos nuevos de recepción, grupos, manifiesto de descargue con firmas y tolerancia).
- [X] T031 [P] [US1] [US2] [US3] [US4] `W/features/admin/collection-routes/UnloadReceptionPanel.tsx` (+ test):
  - al llegar a un descargue, sustituye "Descargado" y muestra grupos, kg, residuos y generadores, con la advertencia de peso faltante y "sigue a bordo";
  - declarar total o parcial con motivo (`<Label required>`);
  - en modo externo: pesos y subida del comprobante;
  - estado de la recepción y aviso de que la salida exige el cierre.

  Debe funcionar a 390 px.
- [X] T032 [P] [US2] `W/features/admin/unload-receptions/` (listado "Recepciones por registrar" y detalle con pesaje, + tests), ruta `W/app/(dashboard)/admin/unload-receptions/…` y elemento de menú con `unload_receptions.weigh`. Diferencia y marca de conciliación visibles.
- [X] T033 [P] [US2] `W/features/admin/manifest-unloads/` (detalle del manifiesto MDE con grupos, firmas RECEIVER y CARRIER usando `SignaturePad` de la 013, y PDF; + tests).
- [X] T034 [P] [US5] Tolerancia en `W/features/admin/OrganizationDetailScreen.tsx`, junto al modo operativo (+ test), visible y editable según quién puede editarla.
- [X] T035 [P] [US4] "Pendientes de descargue" y filtro de "Pendiente de conciliación" para Logística (pantalla o sección, + test).

---

## Phase 10: Cierre

- [X] T036 Suites completas de backend y frontend, más el chequeo de tipos.
- [X] T037 `/code-review` y cierre de los hallazgos.
- [X] T038 Prueba en el navegador con los escenarios 1–10 de quickstart (Chromium del scratchpad si el MCP de Playwright no arranca).
- [X] T039 Reflejar las tablas y columnas nuevas en `esquema-bd` (este repo y el repo de documentación, con permiso del usuario).
- [X] T038a Hallazgos del navegador, backend: B1 (aclaración 18: crear la UR de la planta al abrir una recepción que solo recibe remanente); aclaración 17 (UR de planta de EcoLink → estado final "Recibida" al cerrar todas sus recepciones del recorrido); M1 (nombre del atributo de tolerancia en español en el 422). Tests primero.
- [X] T038b Hallazgos del navegador, web: I1 (campos de kg y tolerancia como `type="text" inputMode="decimal"` con `parseDecimalInput`); M2 (filtro de conciliación de la planta pasa el estado a "Todas"); M3 ("Corregir peso" con el peso vigente precargado); M4 (enlace a la recepción y al MDE desde el punto de descargue en un recorrido finalizado); estado "Recibida" de la UR. Tests primero.
- [X] T040 Commit y memoria `project_spec015_descargue_totalizado`. Cerrar T047a de la 014 como reemplazada.

---

## Dependencies

- **Base**: T001 → T002–T007 → historias.
- **Historias**: US1 → US5 → US2 → US3 → US4.
  - US3 y US4 dependen de US1 y US5, y comparten servicio con US2.
- **Seguridad**: después del backend.
- **Web**: después de la revisión de seguridad; T030 primero.
- **Cierre**: al final.

## Parallel opportunities

- **Base**: T004 ∥ T005.
- **Tests por historia**: los marcados [P] (T008–T009, T015–T019, T024, T026).
- **Web**: T031–T035 en paralelo después de T030.

## Implementation Strategy

1. **MVP**: base + US1 + US5 + US2. Cubre el descargue en una planta de EcoLink con pesaje, tolerancia, manifiesto firmado y PDF.
2. **Después**: US3 (gestor externo) y US4 (parcial).
3. **Al final**: seguridad, web y cierre.

## Conteo de tareas

- Total: 40. Setup 1 · Base 6 · US1 5 · US5 2 · US2 9 · US3 2 · US4 2 · Seguridad 2 · Web 6 · Cierre 5.
- Línea base (T001, 2026-11-14): backend `--filter='CollectionRoute|ManifestUnload|ManifestLoad|UnloadRequest|RouteCheckpoint|AdditionalWaste|Organization'` 1299 passed; Vitest collection-routes + manifest-unloads + manifest-loads + unload-requests 40 archivos / 518 passed.
