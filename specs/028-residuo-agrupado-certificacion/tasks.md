# Tasks: Residuo agrupado, resumen de cantidades por etapa y certificación desde lo tratado

**Input**: `/specs/028-residuo-agrupado-certificacion/` — spec.md (Clarifications 1–18, FR-001…FR-025), plan.md, research.md R1–R8, data-model.md, contracts/api.md, quickstart.md.

**Tests**: TDD, nombres `spec 028 FR-xxx`. **Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

## Phase 1: Setup
- [X] T001 Línea base: `--parallel --filter='UnloadReception|Conciliation|WeightDistribution|TreatmentExecution|Treatment|Certificate|ServiceRequest|Collection'`; Vitest de `W/features/admin/{treatments,certificates,unload-receptions,service-requests}`. Anotar conteos en este archivo.

## Phase 2: Foundational (esquema y migración de datos)
- [X] T002 Migraciones `B/database/migrations/2026_12_01_000001..` (data-model): `reception_group_handlings`, `received_lots`, `certificate_lot_commitments`, `waste_quantity_events` (+ triggers de solo inserción), columnas `*_kg` en `waste_service_request_items`. Test de esquema (CHECKs, UNIQUE parciales, triggers).
- [X] T003 Migración de datos: handlings PER_WASTE + lotes por group_item de toda recepción PLATFORM cerrada; `received_lot_id` en inputs y cierres desde `line.unload_reception_group_item_id`; quitar `weight_distribution_line_id` y reescribir triggers de tratamientos por lote/grupo; eliminar `weight_distributions_with_treatments`; compromisos de certificados emitidos vigentes (asignación cronológica R4). Test de migración con datos de la 025/021 existentes (falla si una línea no mapea).
- [X] T004 [P] Modelos `ReceptionGroupHandling`, `ReceivedLot`, `CertificateLotCommitment`, `WasteQuantityEvent` + factories; `GroupCap` (tope R2) con test unitario.
- [X] T005 [P] Permiso `waste_quantities.correct` (ADMINISTRADOR) + `RbacSeederTest`.

## Phase 3: US1 — Agrupado o por residuo (P1)
- [X] T006 [US1] Test `ReceptionGroupHandlingTest` (FR-001–FR-003, FR-016, contracts §1): lotes creados al cerrar (`completeStop`, solo PLATFORM) con modo sugerido (Subgestor → GROUPED, criterio de `WeightDistributionReadiness::modeFor` extraído a helper); cambio de modo y nombre; `HANDLING_LOCKED` con tratado/cerrado/comprometido; 404 a otra organización; permisos.
- [X] T007 [US1] `ReceivedLotFactory`, `ReceptionGroupHandlingService`, `ReceptionGroupHandlingController`, ruta; `UnloadReceptionResource::presentForPlant` agrega `handling`.

## Phase 4: US2 — Tratar por partes sin distribución (P1)
- [X] T008 [US2] Ajustar tests de `B/tests/Feature/Treatments/*` a lotes y agregar (FR-004–FR-006, FR-014): pendientes sin distribución; saldo GROUPED contra tope; tope sube al acordar conciliación; PER_WASTE controlado por grupo; mezcla con agrupado como un residuo; varios cierres; cierre PER_WASTE sin distribución → `DISTRIBUTION_REQUIRED`; anular distribución con tratamientos y sin certificados → permitido; concurrencia (dos tratamientos sobre el mismo grupo no superan el tope).
- [X] T009 [US2] `TreatmentBalance`, `TreatmentPendingQuery`, `TreatmentExecutionService`, `TreatmentExecutionController`, `TreatmentExecutionResource` a lotes (bloqueo por handling); quitar `assertWithoutTreatments`/`TREATMENT_EXISTS` de `WeightDistributionService`.

## Phase 5: US3–US5 — Certificación desde lo tratado (P1)
- [X] T010 [US3] Test `CertificateFromTreatedTest` (FR-007–FR-013, quickstart escenario 1 completo): disponible por lote; emitir B con 500 tratados; A y C con faltantes; asignación cronológica y fechas (lunes–martes, martes–jueves, jueves); cierre de 45 kg habilita C; revocar libera; emisiones simultáneas (una 200, una 422); certificado con dos lotes; diferencia en PER_WASTE no certificable; filtro "listos para emitir".
- [X] T011 [US3] `CertificateLotAvailability` (lockAndAllocate) reemplaza `applyTreatments()` en `CertificateService::issue()`; revocación libera; `CertificateTreatmentSummary` por lote; `CertificateInboxQuery` filtro `ready_to_issue`; recursos.

## Phase 6: US7 — Resumen de cantidades (P1)
- [X] T012 [US7] Test `WasteQuantityLedgerTest` (FR-019–FR-025, quickstart escenario 2): inicial al crear/editar; cargada al recoger y = inicial si no hubo cargue; descargada (Subgestor = cargada; sin Subgestor proporcional 60/40 → 66/44); conciliada = descargada; distribuida al confirmar/anular; tratada (PER_WASTE por tratamientos; GROUPED al emitir); certificada al emitir/revocar; lote; historial con origen; todo en la misma transacción (rollback del proceso → sin cambios).
- [X] T013 [US7] `WasteQuantityLedger` y llamadas desde `ServiceRequest*` (inicial), `CollectionRouteExecution` (cargada), `UnloadReceptionService::completeStop` (descargada/conciliada), `ConciliationService` (lote), `WeightDistribution*` (distribuida), `TreatmentExecutionService` (tratada), `CertificateService` (tratada/certificada).
- [X] T014 [US7] Test + `WasteQuantityCorrection` y `WasteQuantityController` (contracts §5): corrección con motivo solo de INITIAL/LOADED/UNLOADED/CONCILIATED por el ADMINISTRADOR responsable de la etapa o staff; `STAGE_NOT_CORRECTABLE`; historiales con visibilidad por parte; `ServiceRequestController` expone `quantities`, `treatment_status` (R6) y `can_correct`.
- [X] T015 [US7] Comando `quantities:backfill` + `WasteQuantityBackfillSeeder` idempotente en `DatabaseSeeder` + test.

## Phase 7: US6 — Visibilidad (P2)
- [X] T016 [US6] `ServiceRequestTreatmentStatus` por ítem desde lotes y resumen (R6) + test: generador de un agrupado ve su estado sin datos de otros generadores (SC-005).

## Phase 8: Web
- [X] T017 [P] `P/features/admin/*` tipos y API: handling, pendientes y tratamientos por lote, certificados (`treatment_summary` por lote, `ready_to_issue`, `TREATMENT_PENDING.missing`), cantidades e historial, corrección + tests.
- [X] T018 `UnloadReceptionDetailScreen`: selector Agrupado/Por residuo y nombre por grupo, bloqueado con explicación + tests.
- [X] T019 `TreatmentPendingScreen` y `TreatmentExecutionScreen` por lote (agrupado con nº de generadores/residuos, "Sin distribución", cierres) + tests.
- [X] T020 `CertificateScreen`/`CertificateItemsForm` (lotes, necesario, disponible, faltante) y `CertificatesInboxScreen` (filtro "Listos para emitir") + tests.
- [X] T021 `ServiceRequestDetailScreen`: tabla de cantidades por etapa, historial en diálogo, corrección con motivo para quien puede; estado de tratamiento nuevo + tests.

## Phase 9: Cierre
- [X] T022 Suites completas (con `next dev` apagado) + Pint.
- [X] T023 Revisión de seguridad.
- [X] T024 `/code-review` y correcciones.
- [X] T025 Navegador (Playwright en WSL) con `quickstart.md`.
- [X] T026 `esquema-bd` punto 33, memoria, despliegue (migraciones, seeders, backfill).
- [X] T027 Commit (2026-11-28): `feat(tratamientos): residuo agrupado, resumen de cantidades y certificación desde lo tratado (spec 028)`.

## Dependencias
T002–T005 → US1 → US2 → US3 (necesita lotes y tratamientos) → US7 (engancha en todos los procesos) → US6 → Web (T017 tras el contrato final del backend) → Cierre.

## Línea base y resultados

### T001 — línea base (2026-11-28)
- Backend `--parallel --filter='UnloadReception|Conciliation|WeightDistribution|TreatmentExecution|Treatment|Certificate|ServiceRequest|Collection'`: **1775 pasan, 0 fallan** (13 585 aserciones, 339 s). Un primer intento dio 234 errores por permisos: directorios de discos fake de tests (`storage/framework/testing/disks/*`) creados por `root`; se les devolvió el dueño `sail` (sin borrar nada) y la corrida pasó completa.
- Vitest `features/admin/{treatments,certificates,unload-receptions,service-requests}`: **20 archivos, 299 pasan**.

### Fase 2 — esquema y migración de datos (T002–T005)
- Migraciones `2026_12_01_000001` (tablas, columnas y triggers nuevos) y `2026_12_01_000002` (lotes de los grupos cerrados, remapeo de entradas y cierres, triggers de tratamientos por lote/grupo, fin de `weight_distributions_with_treatments`, compromisos de los certificados vigentes). Tests: `Spec028SchemaTest` (7), `Spec028DataMigrationTest` (3: remapeo y compromisos cronológicos con datos en forma 025/021; falla nombrando el certificado si certificó más de lo tratado; falla si una entrada no mapea a un lote), `GroupCapTest` (3), `Spec028PermissionsSeedTest` (7) y `RbacSeederTest` actualizado (157 permisos).
- Regresión con el filtro de T001: 1628 de 1775 pasan; el rojo esperado estaba en tratamientos, certificados y distribución, que aún usaban líneas.

### Fase 3 — US1 (T006–T007)
- `ReceptionGroupHandlingTest`: 10 pasan.

### Fase 4 — US2 (T008–T009)
- `TreatmentFromReceivedLotsTest` (12) y los tests de la 025 adaptados a lotes.
- Regresión: 1780 de 1788 pasan. La corrida quedó contaminada porque la Fase 5 se editó mientras corría.

### Fase 5 — US3 a US5 (T010–T011)
- `CertificateFromTreatedTest` (6): el escenario 1 del quickstart completo, emisión concurrente, dos lotes y diferencia Por residuo.
- Regresión (filtro de T001 + tests nuevos): 1815 de 1823 pasan. Los 8 restantes (N+1 de los listados de recepción, estado en la solicitud de la T016 y 3 tests heredados de certificados) se corrigieron después.

### Fase 6 — US7 (T012–T015)
- `WasteQuantityLedgerTest` (7), `WasteQuantityCorrectionTest` (6) y `WasteQuantityBackfillTest` (2).

### Fase 7 — US6 (T016)
- `ServiceRequestTreatmentStatusTest` (2).
- Regresión final (filtro de T001 + `ReceivedLots|Spec028|GroupCap|ReceptionGroupHandling|Quantities|Quantity|RbacSeeder`): **1857 pasan, 0 fallan** (14 285 aserciones, 354 s). Pint sin cambios pendientes.

- Suite backend completa (`--parallel`, adelanto de T022): 6226 tests. 6128 pasan y 98 dan `Deadlock detected`, todos porque una corrida anterior cortada por `timeout` seguía viva en el contenedor. Las 27 clases afectadas, corridas de nuevo sin solapamiento: **417 pasan, 0 fallan**. No queda ningún proceso `artisan test` en el contenedor.

### Decisiones del usuario del 2026-11-28 (Clarifications 19 a 21)
- **Origen heredado.** Columna `certificate_lot_commitments.is_legacy`; el CHECK exige uno entre tratamiento, cierre o heredado, y el trigger impide crearlo fuera de la migración. La migración ya no falla: corrida en la base local de desarrollo (respaldo previo con `pg_dump` en `/home/david/.claude/jobs/72791d2f/tmp/laravel_pre_028.dump`), `CER-2026-000003` queda con 61,2 kg heredados y CER-000004/000005 con sus tratamientos y cierres. El resto de los resultados: 13 manejos Por residuo, 18 lotes y ninguna entrada sin lote. No se corrió `quantities:backfill` en esa base.
- **Cierre de saldo fuera del tope.** El trigger nuevo `received_lot_closable()` limita el cierre al saldo del lote y `received_lot_group_overflow()` cuenta solo lo tratado. Test del escenario tope 1.500 / tratado 1.050 + 450 / distribuido 900 + 600: Y cierra 150 y se certifica con las fechas de sus tratamientos.
- **Cargada desde la parada.** `CollectionStopQuantityController` con sus dos rutas. `CollectionStopLoadedCorrectionTest` (3).
- Regresión con el filtro de T001 + tests nuevos: 1860 de 1861 pasan. El que falló (`TreatmentBalanceTest`, `available_kg` ya no resta lo cerrado) se ajustó y pasa (4 de 4). Pint limpio.

### Fase 8 — Web (T017–T021, 2026-11-28)
- Vitest completo (`apps/next`): **296 archivos, 3631 pasan, 0 fallan**. Una corrida intermedia dio 3 timeouts en pantallas no tocadas (Roles, UnCodes, PackagingConditions) que pasan solas: carga de la máquina.
- `npx tsc --noEmit -p .`: sin errores.
- Navegador (Playwright en WSL, `s12-g-admin` y `s12-b-admin`): Selects con opciones visibles en Manejo (Agrupado / Por residuo), filtro Tratamiento de Pendientes, Etapa de la corrección y Residuo de "Corregir cargada". Recepción 8 bloqueada con el motivo del backend.
- Localmente se corrieron `PermissionSeeder`, `RolePermissionSeeder` y `WasteQuantityBackfillSeeder` (faltaban `waste_quantities.correct` y el resumen de cantidades).
- Incluye la acción "Corregir cargada" con historial en la parada de recolección (Clarification 21).


### Revisión de seguridad (2026-11-28): M1, M2 (Clarification 22), B1 a B7, integridad del resumen y ajustes para la web
- Migración nueva `2026_12_01_000003_spec028_security_review_guards`:
  - `waste_treatment_balance_closure_files` y el constraint trigger diferido de evidencia para cierres sobre el 5 % de un agrupado;
  - triggers de modo bloqueado (B1), de compromisos por lote (B2) y sin TRUNCATE (B3);
  - auditoría `CERTIFICATE_LEGACY_COMMITMENTS` (B7).
- Los `down()` de 000001 a 000003 lanzan una excepción en producción. El rollback restaura el guard de cierres de la 000006.
- Base local de desarrollo migrada a 000003 (respaldo previo en `/home/david/.claude/jobs/72791d2f/tmp/laravel_pre_028_000003.dump`). Queda una entrada de auditoría para CER-2026-000003.
- `Spec028SecurityReviewTest` (18) y un test nuevo en `CollectionStopLoadedCorrectionTest`.
- Regresión con el filtro de T001, más `AdditionalWaste` y los tests nuevos: 1912 de 1913 pasan. El que falló (la clave nueva `user_hidden` en el historial) se ajustó y pasa (6 de 6). Pint limpio.
- Integridad del resumen: hoy no existe edición de ítems del borrador (el `PUT` de la solicitud solo edita la cabecera), así que no hay dónde recalcular la inicial al editar el peso. El residuo adicional en sitio ya llama al resumen, pero nace sin peso estimado: la inicial queda vacía y sin evento.
- Evidencias de los cierres: listado por lote y descarga (`BalanceClosureEvidenceTest`, 2 de 2).
- Ajustes tras la revisión de seguridad (2026-11-28):
  - Cierre de saldo en multipart con `evidences[]`, aviso del 5 % del tope en agrupados y mensajes para `CLOSURE_REQUIRES_ADMIN` y `EVIDENCE_REQUIRED`.
  - Cierres del lote con evidencias descargables, desde Pendientes y desde el detalle del tratamiento.
  - Renombrar un agrupado con `can_rename`.
  - La tratada se muestra en 0 cuando `lot_kind` es GROUPED.
  - Historiales con `user_hidden` ("Otra organización") y "Sistema".
  - En la parada, "Corregir cargada" con `can_correct_loaded` y `STOP_NOT_COLLECTED`.
  - Aviso de `ready_to_issue_truncated` en la bandeja.
  - Resultado: Vitest **297 archivos, 3645 tests**; cada corrida completa da 1 timeout en una pantalla de catálogos no tocada que pasa sola. `tsc` sin errores.

### /code-review (2026-11-28)
- Hallazgos 1 a 5 y 7 aplicados (`Spec028CodeReviewTest`, 6 de 6). Migración nueva `2026_12_01_000004` (`user_id` del historial con RESTRICT), también aplicada en la base local; respaldo previo en `/home/david/.claude/jobs/72791d2f/tmp/laravel_pre_028_000004.dump`.
- Hallazgo 6: `pint --dirty` no veía los cambios porque en el contenedor no hay repositorio git. Pint se corrió con rutas explícitas sobre todos los PHP tocados o nuevos; `--test` pasa.
- N+1 previo a la 028 fuera de alcance: el detalle de la solicitud consulta `respel_statuses` 2 veces por ítem.
- Regresión con el filtro de T001, más `AdditionalWaste`, `BalanceClosure` y los tests nuevos: **1921 pasan, 0 fallan**.
- Ajuste final (2026-11-28):
  - El aviso del cierre usa `free_closure_limit_kg` del servidor.
  - `TREATMENT_PENDING` por método faltante (`missing` vacío, saldo 0) muestra el mensaje del servidor y lista los residuos sin "saldo 0 kg" ni el enlace a Pendientes.
  - Suites tocadas: 211 tests en verde; `tsc` sin errores.

### Cierre (2026-11-28)
- T022: backend 6257/6257; Vitest 3647/3647; tsc 0; Pint pasa (87 archivos).
- T023: seguridad sin críticos/altos; M1, M2 (Clarification 22: cierre de agrupado >5% solo ADMINISTRADOR con evidencia), B1–B7 aplicados; evidencias de cierres con listado y descarga.
- T024: /code-review: 6 hallazgos corregidos (método vacío al emitir, corrección al mismo valor, user_id RESTRICT en historial, cargada visible al transportador, N+1 del detalle 244→72 consultas, Pint).
- T025: navegador (s12-g-admin): panel de manejo en recepciones 5/7/8 (bloqueado con motivo donde hay tratamientos), cambio a Agrupado con nombre propuesto → una fila "Agrupado Incineración" en Pendientes con 3 generadores/2 residuos y "Sin distribución"; revertido a Por residuo. Solicitud SOL-XMLTES: cantidades por etapa e historial ("Carga inicial", "Sistema") para generador y gestor-transportador.
- T026: esquema-bd punto 33, memoria.
