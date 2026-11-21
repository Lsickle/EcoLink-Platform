# Implementation Plan: Carga masiva de Generadores en segundo plano con invitación por correo

**Branch**: `main` (sin rama propia, como las specs 004–017) | **Date**: 2026-11-19 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `specs/001-carga-masiva-segundo-plano/spec.md` (escrita 2026-11-03, retomada 2026-11-19 solo para Generadores, aclaración 1).

## Summary

La carga masiva de Generadores deja de procesarse dentro de la petición. Al subir el archivo se valida lo global, se guarda en un disco privado y se crea una carga `QUEUED`, y la API responde 202. Un job en la cola `bulk-import` procesa bloques de hasta 100 Generadores. El avance se guarda en la transacción de cada Generador, así que un reintento sigue donde quedó sin duplicar nada (aclaración 1).

El administrador de cada Generador nuevo nace `PENDING_ACTIVATION` con el correo de la organización y recibe la invitación existente con vigencia de 30 días. Desaparecen las contraseñas temporales y los correos ficticios. La invitación pasa a buscarse por una huella HMAC indexada.

La pantalla muestra el avance con sondeo y un historial de 30 días. Los archivos se borran a los 30 días con una tarea diaria.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13 (backend); TypeScript, React 19, Next.js 16 + Solito (web)

**Primary Dependencies**: PhpSpreadsheet (vía `SafeXlsxReader`, sin cambios de versión), cola de Laravel, Notifications. Sin dependencias nuevas.

**Storage**: PostgreSQL 17 (2 tablas nuevas, 1 columna nueva); disco nuevo `bulk_imports` (local privado en dev, S3 privado en producción)

**Testing**: Pest (backend), Vitest + Testing Library (web)

**Target Platform**: Sail local; producción AWS (pendiente de decidir cómputo, ver Constitution Check)

**Project Type**: web-service + web app (monorepo)

**Performance Goals**: 202 en < 5 s para cualquier tamaño (SC-001); aceptación de invitación independiente del número de pendientes (SC-004)

**Constraints**: cada bloque por debajo del `retry_after` de 90 s, compartido con los jobs de km y ubicaciones (R1); sondeo muy por debajo de 300/min (R7); 1000 filas máximo, 5 MB

**Scale/Scope**: hasta 1000 Generadores por carga; 5 cargas/h por usuario y 10/h por organización

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | **Pasa con gap declarado** (R9): `esquema-bd` no tiene `user_invitations` ni tablas de carga. Se agregan al implementar, con permiso para copiar al repo de docs. |
| II. Trazabilidad | Pasa: FR-xxx, la aclaración 1 y los hallazgos #1–#9 de 2026-11-03 se citan en código y tests. RN-002 (NIT único) y RN-038 (auditoría) siguen vigentes. |
| III. Sin reinterpretación silenciosa | Pasa: el choque de la FR-005 con el tiempo del worker se llevó al usuario (aclaración 1). **No se fija ninguna decisión "recomendada"**: la cola corre en el worker local existente. Redis y Vapor siguen pendientes (Assumptions de la spec; `project_infra_produccion_carga_masiva`). |
| IV. TDD | Pasa: cada tarea empieza por un test que falla (Pest y Vitest). |
| V. Revisión de seguridad | **Diseño revisado 2026-11-20** (research R10: 1 crítico y 4 altos corregidos en el diseño; aclaraciones 2–5). **Falta la revisión de la implementación**: crea cuentas de tenants ajenos, cambia cómo se localizan los tokens de invitación (endpoint público), guarda archivos con datos personales, cambia la anti-enumeración y la auditoría fuera de la petición. `especialista-seguridad` revisa el diseño (este plan) y la implementación. |

Re-check post-diseño: sin violaciones nuevas. Complexity Tracking vacío.

## Project Structure

### Documentation (this feature)

```text
specs/001-carga-masiva-segundo-plano/
├── spec.md          # aclaración 1 agregada 2026-11-19
├── plan.md
├── research.md      # R1–R9
├── data-model.md
├── contracts/api.md
├── quickstart.md
├── checklists/requirements.md
└── tasks.md         # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── app/Http/Controllers/Api/Admin/GeneratorBulkImportController.php   # store → 202; index/show nuevos
├── app/Http/Controllers/Api/InvitationController.php                  # sin cambio de contrato
├── app/Http/Controllers/Concerns/LogsSecurityEvents.php               # usa SecurityEventLogger
├── app/Http/Resources/GeneratorBulkImportResource.php                 # nuevo
├── app/Jobs/ProcessGeneratorBulkImportJob.php                         # nuevo, cola bulk-import (R1)
├── app/Models/GeneratorBulkImport.php, GeneratorBulkImportItem.php    # nuevos
├── app/Models/UserInvitation.php                                      # token_lookup, ttl (R5)
├── app/Notifications/UserInvitationNotification.php                   # afterCommit (R4)
├── app/Services/GeneratorBulkImportService.php                        # por bloques, cursor, correo en uso
├── app/Services/GeneratorBulkImportStarter.php                        # nuevo: valida, guarda y encola (R2, R3)
├── app/Services/SecurityEventLogger.php                               # nuevo (R6)
├── app/Services/Spreadsheets/SafeXlsxReader.php                       # assertReadable()
├── app/Services/UserProvisioningService.php                           # createInvitedAdminForOrganization()
├── app/Console/Commands/PurgeBulkImportFilesCommand.php               # nuevo (R3)
├── config/filesystems.php, app/Providers/AppServiceProvider.php        # disco bulk_imports + guarda de producción
├── compose.yaml                                                       # worker con cola bulk-import
├── database/migrations/2026_11_19_00000{1..3}_*.php
├── routes/api.php, routes/console.php
└── tests/Feature/Admin/GeneratorBulkImport*Test.php, tests/Feature/InvitationControllerTest.php,
    tests/Feature/PurgeBulkImportFilesCommandTest.php, tests/Unit/...

frontend/
├── packages/app/features/admin/api.ts, types.ts                       # importGeneratorsBulk → 202; fetch list/detail
└── apps/next/features/admin/GeneratorBulkImportScreen.tsx (+ .test.tsx)   # avance, historial, sin contraseñas
```

**Structure Decision**: monorepo existente (`backend/` Laravel, `frontend/` Next + `packages/app`). No hay carpetas base nuevas. El job y los comandos siguen los precedentes de la 012b (`SuggestBranchLocationsJob`) y de `invitations:purge-rejected`.

## Fases de implementación (para /speckit-tasks)

1. **Base:** migraciones (2 tablas y `token_lookup`), modelos y factories, disco `bulk_imports`, cola `bulk-import` en compose, `SecurityEventLogger` y el trait refactorizado (sin cambio de comportamiento, tests de auditoría existentes en verde).
2. **US3 primero** (es independiente y la US2 la necesita para no crear 1000 invitaciones lentas): `token_lookup` con clave derivada y claves anteriores, upsert que la actualiza, ttl parametrizable, búsqueda directa y compatibilidad con las invitaciones viejas (R5, R10.5).
3. **US2:** `createInvitedAdminForOrganization` con tenant del Generador (R10.1), correo normalizado en uso o repetido con mensaje único (R10.2), notificación cifrada y `afterCommit` (R10.4), correo con contexto (R10.10), aceptación solo de pendientes y anulación al desactivar o cambiar el correo (R10.3), corrección de correo con reenvío (FR-023).
4. **US1 backend:** starter (202, evento `QUEUED`), job por bloques con cursor atómico, `WithoutOverlapping` y transición condicional (R10.6), revalidación de autorización por bloque (R10.7), `failed()`, evento del lote una sola vez, index/show con 404 para lo ajeno.
5. **US1 web:** cliente API, pantalla con avance y sondeo, historial, quitar contraseñas, acción "Corregir correo" en los administradores pendientes.
6. **US4:** comando de limpieza (archivos, huérfanos y temporales) y su programación, más `queue:prune-failed`.
7. **Cierre:** `esquema-bd`, `especialista-seguridad`, `/code-review`, prueba en navegador (quickstart 1–7), suites completas.

## Riesgos y notas de despliegue

- **El worker de producción debe escuchar `bulk-import`** (igual que `geo-*`). Si no, las cargas se quedan en `QUEUED` para siempre. La pantalla muestra "En cola" sin error. Se anota en el quickstart y en la memoria de despliegue.
- Los administradores creados antes de este cambio, con correo ficticio y `must_change_password`, no se migran: solo hay datos de prueba (aclaración 5).
- **Bucket de producción** de `bulk_imports`: propio o prefijo sin versionado ni Object Lock, con regla de ciclo de vida de 30 días (R10.8).
- **Antes de datos reales:** worker aparte para `bulk-import`, tope de cargas sin terminar, redacción a los 30 días, declaración de autorización de datos, tope diario y monitoreo de rebotes (lista al final de R10).
- **Riesgo aceptado:** quien carga puede poner un correo propio para un NIT ajeno (R10.10). Igual que hoy; el correo con contexto ayuda a detectarlo.
- Las respuestas del POST pasan de 200 con el resultado a 202 con la carga. Solo las consume esta pantalla (verificado: `importGeneratorsBulk` tiene un solo uso).
