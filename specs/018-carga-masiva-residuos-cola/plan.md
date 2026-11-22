# Implementation Plan: Carga masiva de Residuos en segundo plano

**Branch**: `main` (sin rama propia, como la 001 y las 004–017) | **Date**: 2026-11-21 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `specs/018-carga-masiva-residuos-cola/spec.md` (aclaración 1).

## Summary

La carga masiva de Residuos deja de procesarse dentro de la petición, igual que la de Generadores en la spec 001 (commit 4ac7f49).

**Al subir:**
- se valida lo global, incluida la organización destino activa;
- el archivo se guarda en el disco privado `bulk_imports`;
- se crea una carga en estado `QUEUED` y la petición responde 202.

**En la cola:**
- `ProcessWasteBulkImportJob`, en la cola `bulk-import`, procesa bloques de hasta 200 filas;
- el cursor avanza dentro de la transacción de cada residuo, así que un reintento nunca crea un residuo dos veces;
- antes de cada bloque se revalidan el usuario, su permiso, su organización, la organización destino y la relación comercial con el Generador.

**Para consultar:**
- historial y detalle, visibles para quien subió la carga, para los usuarios con `wastes.create` de su organización y de la dueña de los residuos, y para el staff (aclaración 1);
- la pantalla comparte con la de Generadores un hook de sondeo e historial.

La limpieza diaria de la 001 se extiende a las cargas de Residuos.

## Technical Context

- **Language/Version:** PHP 8.4 / Laravel 13; TypeScript, React 19 y Next.js 16 + Solito.
- **Primary Dependencies:** las de la 001. Sin dependencias nuevas.
- **Storage:** PostgreSQL 17, con 2 tablas nuevas; disco `bulk_imports`, ya existente.
- **Testing:** Pest y Vitest + Testing Library.
- **Target Platform:** Sail local. En producción el cómputo sigue pendiente de decidir (Vapor sin confirmar).
- **Project Type:** monorepo web-service + web app.
- **Performance Goals:**
  - respuesta 202 en menos de 5 s (SC-001);
  - cada bloque de 200 filas tarda unos 7 s en producción, muy por debajo del `timeout` de 75 s (R1).
- **Constraints:** 1000 filas y 5 MB; `retry_after` de 90 s compartido con las demás colas; sondeo muy por debajo de 300 peticiones por minuto.
- **Scale/Scope:** hasta 1000 residuos por carga, con 5 cargas por hora por usuario y 10 por hora por organización.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | Pasa con un gap declarado (R9): las 2 tablas nuevas se agregan a `esquema-bd` al implementarlas. Hay que comprobar ahí las longitudes de `wastes.name` y `wastes.code`. |
| II. Trazabilidad | Pasa. Se citan FR-xxx, la aclaración 1 y R1–R9. Se conservan RN-041, RN-044, D-R01 R1/R2 y la spec 005 FR-019 (exclusiones por sede). |
| III. Sin reinterpretación silenciosa | Pasa. La visibilidad del Generador se llevó al usuario (aclaración 1). No se fija ninguna decisión "recomendada". |
| IV. TDD | Pasa. Cada tarea empieza por un test que falla. |
| V. Revisión de seguridad | **Obligatoria** sobre la implementación: escritura entre tenants en nombre de un Generador desde la cola, visibilidad compartida entre dos organizaciones, y almacenamiento y limpieza en un disco compartido. Como el diseño aplica desde el inicio los hallazgos de la 001, la revisión del diseño se hace junto con la de la implementación. |

Re-check post-diseño: sin violaciones. Complexity Tracking vacío.

## Project Structure

### Documentation

```text
specs/018-carga-masiva-residuos-cola/
├── spec.md · plan.md · research.md · data-model.md · quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md        # /speckit-tasks
```

### Source Code

```text
backend/
├── app/Http/Controllers/Api/Admin/WasteBulkImportController.php   # store → 202, organización activa, index y show
├── app/Http/Resources/WasteBulkImportResource.php, WasteBulkImportItemResource.php   # nuevos
├── app/Jobs/ProcessWasteBulkImportJob.php                         # nuevo (R1, R3)
├── app/Jobs/Concerns/ProcessesBulkImportFile.php                  # nuevo: copia temporal, rutas, retryUntil, middleware
├── app/Jobs/ProcessGeneratorBulkImportJob.php                     # usa el trait, sin cambio de comportamiento
├── app/Models/WasteBulkImport.php, WasteBulkImportItem.php        # nuevos, con findVisibleOrFail
├── app/Policies/WasteBulkImportPolicy.php                         # view (aclaración 1)
├── app/Services/WasteBulkImportService.php                        # parse público, processRange, auditoría con contexto
├── app/Services/WasteBulkImportStarter.php                        # nuevo (R2)
├── app/Console/Commands/PurgeBulkImportFilesCommand.php           # recorre las dos tablas (R6)
├── database/migrations/2026_11_21_00000{1,2}_*.php
├── database/factories/WasteBulkImport*Factory.php
├── routes/api.php
└── tests/Feature/Admin/WasteBulkImport*Test.php, tests/Feature/Jobs/ProcessWasteBulkImportJobTest.php, …

frontend/
├── packages/app/features/admin/api.ts, types.ts                   # importWastesBulk → 202; fetchWasteBulkImports y fetchWasteBulkImport
├── apps/next/features/admin/bulk-import/useBulkImportPolling.ts (+ test)   # nuevo, compartido (R7)
├── apps/next/features/admin/WasteBulkImportScreen.tsx (+ test)
└── apps/next/features/admin/GeneratorBulkImportScreen.tsx         # pasa a usar el hook
```

**Structure Decision:** el monorepo existente. La única carpeta nueva es `features/admin/bulk-import/`, para el hook compartido.

## Fases de implementación (para /speckit-tasks)

1. **Base:**
   - migraciones, modelos y factories;
   - el trait de job, extraído del de Generadores con su suite en verde;
   - la purga sobre las dos tablas.
2. **US1 + US2 backend:**
   - el starter (202 y fallo al despachar), con la organización activa validada al subir;
   - el servicio por rangos con auditoría por contexto;
   - el job con cursor atómico y su prueba de equivalencia con la carga síncrona (antes de eliminarla);
   - index y show con la policy.
3. **US3:** revalidación por bloque (usuario, permiso, tenant, organización destino y relación).
4. **Web:**
   - el hook compartido, extraído de Generadores con sus tests en verde;
   - la pantalla de Residuos con avance, historial y resultado.
5. **US4:** la purga de cargas de Residuos y la protección de las vivas contra el barrido de huérfanos.
6. **Cierre:**
   - `esquema-bd`;
   - `especialista-seguridad` sobre la implementación;
   - `/code-review`;
   - suites completas;
   - prueba en navegador con los escenarios 1–10 del quickstart.

## Riesgos y notas de despliegue

- **El POST pasa de 200 con el resultado a 202 con la carga.** Solo lo consume esta pantalla; comprobar al implementar que `importWastesBulk` tiene un solo uso.
- **El refactor compartido** (trait del job y hook de la pantalla) toca código de la 001 recién hecho. Las suites de Generadores tienen que seguir en verde en cada paso.
- **Mismo despliegue que la 001.** No hacen falta colas ni discos nuevos.
