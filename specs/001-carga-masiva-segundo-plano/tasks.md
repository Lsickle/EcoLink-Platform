# Tasks: Carga masiva de Generadores en segundo plano con invitación por correo

**Input**: Design documents from `/specs/001-carga-masiva-segundo-plano/`

**Prerequisites**: plan.md, spec.md (aclaraciones 1–5, FR-001…FR-027), research.md (R1–R10), data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios (TDD, constitución IV). Cada test se escribe primero y debe fallar. Los nombres llevan la spec y el requisito, por ejemplo `spec 001 FR-024` o `R10.6`.

**Rutas**: `B=backend/`, `W=frontend/apps/next/`, `P=frontend/packages/app/`.

**Comandos**:
- Pest filtrado: `cd backend && docker compose exec -T laravel.test php artisan test --compact --filter=…`
- Suite completa: `composer test` (ya corre en paralelo). Antes, apagar `next dev`.
- Pint: `vendor/bin/pint --dirty --format agent`
- Vitest: `cd frontend/apps/next && npx vitest run <ruta>`. Tipos: `npx tsc --noEmit -p .`
- Después de tocar código del job, reiniciar el worker: `docker restart backend-laravel.queue-1`.

**Esquema**: consultar `esquema-bd` antes de cada migración (CLAUDE.md, regla 1). El gap de `user_invitations` y de las tablas de carga está declarado en R9.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup

- [X] T001 Línea base en verde, anotada al final de este archivo:
  - backend `--filter='GeneratorBulkImport|Invitation|UserManagement|SafeXlsxReader|SecurityLog'`;
  - Vitest de `W/features/admin/GeneratorBulkImportScreen.test.tsx`.
- [X] T002 En `B/compose.yaml`, el worker `laravel.queue` escucha `--queue=geo-routing,geo-geocode,default,bulk-import`, con `bulk-import` después de `default` (R10, pendientes). Recrear el contenedor y comprobar con `docker compose ps` que el worker arranca.

---

## Phase 2: Foundational (bloquea todas las historias)

- [X] T003 Migraciones en `B/database/migrations/`:
  - `2026_11_19_000001_create_generator_bulk_imports_table.php`: columnas, CHECK de `status`, índices y FKs de data-model.md;
  - `2026_11_19_000002_create_generator_bulk_import_items_table.php`: UNIQUE `(generator_bulk_import_id, group_index)`, CHECK de `outcome` y FK con cascade;
  - `2026_11_19_000003_add_token_lookup_to_user_invitations_table.php`: `CHAR(64) NULL UNIQUE`.

  Correr `migrate` y luego `migrate:rollback --step=3` y `migrate` otra vez, para probar que se revierten.
- [X] T004 [P] Modelos y factories:
  - `B/app/Models/GeneratorBulkImport.php`: casts, constantes de estado, `getRouteKeyName() = 'uuid'`, relaciones `items()`, `creator()`, `actingOrganization()`, scope `recent()` de 30 días;
  - `B/app/Models/GeneratorBulkImportItem.php`;
  - `B/database/factories/GeneratorBulkImportFactory.php` y `GeneratorBulkImportItemFactory.php`, con estados `queued`, `processing`, `completed` y `failed`.
- [X] T005 [P] Disco `bulk_imports` en `B/config/filesystems.php`:
  - `BULK_IMPORT_DISK`, local con raíz `storage/app/private/bulk-imports`;
  - `serve => false`, `visibility => private` (R10.8).

  Guarda de producción en `B/app/Providers/AppServiceProvider.php`, igual que la de `manifests`: en producción debe ser s3. Test en `B/tests/Unit/BulkImportDiskGuardTest.php`.
- [X] T006 Tests en `B/tests/Unit/Services/SecurityEventLoggerTest.php` (rojo): con un contexto `{ip, user_agent}`, `SecurityEventLogger::log()` produce los mismos atributos que hoy produce `LogsSecurityEvents` desde un `Request`.
- [X] T007 Implementar `B/app/Services/SecurityEventLogger.php` y refactorizar `B/app/Http/Controllers/Concerns/LogsSecurityEvents.php` para que lo use, sin cambio de comportamiento (R6). T006 en verde, y los tests de auditoría existentes de T001 también.

**Checkpoint**: migraciones, modelos, disco y logger listos; la suite de la línea base sigue en verde.

---

## Phase 3: User Story 3 — Aceptar una invitación es rápido con miles pendientes (P2, va primero)

**Goal**: localizar la invitación por su huella, con vigencia configurable y aceptación segura (FR-016, FR-017, FR-025, FR-026; R5, R10.3–R10.5).

**Independent Test**: con 2000 invitaciones pendientes, aceptar una válida y rechazar un token falso hace como mucho un `Hash::check`. Una invitación vieja sin huella sigue aceptándose.

### Tests (rojo)

- [X] T008 [P] [US3] Tests en `B/tests/Unit/Models/UserInvitationTest.php`:
  - `issueFor()` escribe `token_lookup` y `token_hash`, y el TTL por defecto es 7 días; con `ttlDays: 30` vence a los 30;
  - **reenvío** (`issueFor` sobre la misma fila): el token viejo deja de servir y el nuevo sirve, y `token_lookup` cambia (R10.5, A2);
  - la huella usa la clave derivada `ecolink:invitation-lookup:v1`, no `app.key` directa;
  - con `APP_PREVIOUS_KEYS`, una invitación emitida con la clave anterior se encuentra tras rotar `app.key`.
- [X] T009 [P] [US3] Tests en `B/tests/Feature/InvitationControllerTest.php` (ampliar):
  - **spec 001 SC-004**: con 2000 pendientes, aceptar una válida y rechazar un token falso. `Hash::check` se espía con `Hash::spy()` o un contador: a lo sumo 1 para el válido y 0 para el falso. Si un token falso tiene una huella que existe pero no coincide, no hace el escaneo de las viejas;
  - **FR-017**: una invitación con `token_lookup = NULL` y vigente se acepta por el escaneo heredado;
  - **FR-025**: un usuario `INACTIVE` con invitación vigente recibe el error genérico y sigue `INACTIVE`;
  - aceptar dos veces el mismo token: la segunda recibe el error genérico (UPDATE condicional sobre `accepted_at IS NULL`);
  - el mensaje y el código de respuesta no cambian para ningún caso.
- [X] T010 [P] [US3] Tests en `B/tests/Feature/Admin/UserManagementControllerTest.php` (ampliar), FR-025:
  - desactivar a un usuario con invitación pendiente borra su invitación;
  - cambiarle el correo a un usuario pendiente borra la invitación vieja;
  - en ambos casos, el token viejo recibe el error genérico.
- [X] T011 [P] [US3] Test en `B/tests/Unit/Notifications/UserInvitationNotificationTest.php`: la notificación implementa `ShouldBeEncrypted` y `afterCommit`. Con la cola `database` real (sin `Queue::fake`), el payload guardado en `jobs` no contiene el token en claro (FR-026, R10.4).

### Implementación

- [X] T012 [US3] `B/app/Models/UserInvitation.php`:
  - `lookupFor(string $token, ?string $key = null)` con la clave derivada;
  - `issueFor(User $user, ?User $invitedBy = null, int $ttlDays = self::INVITATION_TTL_DAYS)` escribe `token_lookup`, también en la lista de columnas del upsert;
  - `findValidByPlainToken()`:
    - busca por la huella con la clave actual y luego con cada clave de `config('app.previous_keys')`;
    - confirma con `Hash::check`;
    - si no la encuentra, escanea solo las vigentes con `token_lookup IS NULL`;
    - dejar un comentario con la fecha de retiro del fallback (despliegue + 7 días).

  T008 y la parte de búsqueda de T009 en verde.
- [X] T013 [US3] `B/app/Http/Controllers/Api/InvitationController.php::accept()`:
  - rechaza con el error genérico si el usuario no está `PENDING_ACTIVATION`;
  - marca `accepted_at` con `UPDATE … WHERE id = ? AND accepted_at IS NULL` dentro de la transacción y, si no afecta una fila, responde con el error genérico.

  T009 en verde.
- [X] T014 [US3] `B/app/Http/Controllers/Api/Admin/UserManagementController.php`: `deactivate()` y el cambio de correo de un usuario (en `update()` o donde se edite `email`) borran su `UserInvitation` pendiente. T010 en verde.
- [X] T015 [US3] `B/app/Notifications/UserInvitationNotification.php`: implementa `ShouldBeEncrypted` y llama `afterCommit()`. En `B/routes/console.php`: `Schedule::command('queue:prune-failed --hours=168')->daily()`. T011 en verde.

**Checkpoint**: US3 funciona sola. Las invitaciones del alta normal (7 días) siguen igual, con búsqueda directa.

---

## Phase 4: User Story 2 — Administradores invitados (P1)

**Goal**: cada Generador nuevo crea su administrador pendiente, dentro de su propio tenant, y le envía la invitación de 30 días con contexto. Ya no hay contraseñas temporales. El correo se puede corregir mientras siga pendiente (FR-010…FR-015, FR-022…FR-024; R4, R10.1–R10.3, R10.10).

**Independent Test**: un Subgestor carga un Generador nuevo. El administrador queda `PENDING_ACTIVATION`, con el tenant del Generador y el correo normalizado, recibe una invitación de 30 días que nombra la empresa, el NIT y quién la registró, y el resultado no tiene contraseñas.

Las tareas de esta fase prueban el servicio directamente (`GeneratorBulkImportService::import()` todavía síncrono). La Phase 5 lo mueve al job.

### Tests (rojo)

- [X] T016 [P] [US2] Tests en `B/tests/Unit/Services/UserProvisioningServiceInvitedAdminTest.php`:
  - **FR-024 / R10.1**: con un actor no staff, `createInvitedAdminForOrganization()` crea un usuario con `tenant_organization_id === organization_id === id del Generador`. El usuario no aparece en el listado de usuarios del tenant del actor;
  - estado `PENDING_ACTIVATION`, rol `ADMINISTRADOR`, `must_change_password = false`;
  - el correo se guarda con `lower(trim)` en `users.email` y `people.email`;
  - se emite una invitación con TTL de 30 días.
- [X] T017 [P] [US2] Tests en `B/tests/Feature/Admin/GeneratorBulkImportControllerTest.php` (adaptar los existentes que leen `temporary_password`):
  - **FR-012**: ninguna salida contiene `temporary_password`, `@sin-correo.invalid` ni `must_change_password = true`;
  - **FR-013**: correo en uso en `users`, en `people` o repetido en el archivo (con distinta capitalización), es error de fila sin organización, sedes ni vínculo creados;
  - **FR-014 / aclaración 2**: correo en uso, NIT de una organización que no es Generador y NIT no vinculable devuelven exactamente "No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.";
  - **FR-006 / US2-6**: un Generador existente no recibe invitación;
  - `USER_CREATED_BY_ADMIN` con la nueva descripción y `invited_email` enmascarado.
- [X] T018 [P] [US2] Test en `B/tests/Unit/Notifications/GeneratorAdminInvitationMailTest.php` (FR-022): el correo de una invitación de carga masiva contiene la razón social, el NIT, el nombre de la organización que lo registró y el texto "si no reconoces esta empresa, no aceptes y avisa a soporte". La invitación normal mantiene su texto.
- [X] T019 [P] [US2] Tests en `B/tests/Feature/Admin/GeneratorBulkImportInvitedEmailTest.php` (FR-023, contrato `PUT …/items/{row}/invited-email`):
  - staff → 200;
  - usuario de la organización actora con permiso de gestión de usuarios → 200;
  - usuario de la organización actora sin ese permiso → 403;
  - usuario de otra organización → 404 con el mismo cuerpo del show;
  - administrador ya `ACTIVE` → 422 "Este administrador ya activó su cuenta…";
  - correo en uso → 422 con el mensaje único;
  - tras corregir:
    - el token viejo falla y llega una invitación nueva de 30 días;
    - `users.email`, `people.email` e `invited_email` del ítem cambian;
    - se registra `USER_INVITATION_EMAIL_CORRECTED` con los dos correos enmascarados;
  - el throttle propio responde 429.

### Implementación

- [X] T020 [US2] `B/app/Services/UserProvisioningService.php`:
  - nuevo `createInvitedAdminForOrganization(int $organizationId, string $legalName, string $email, ?string $username, User $actor, int $invitationTtlDays, array $invitationContext): User`;
  - el tenant se fija al Generador sin pasar por `resolveTenantOrganizationId()` (parámetro interno, solo para este camino);
  - el correo se normaliza;
  - se eliminan `createActiveAdminForOrganization()` y su generación de correo ficticio (aclaración 5).

  T016 en verde.
- [X] T021 [US2] Correo con contexto: `B/app/Notifications/UserInvitationNotification.php` acepta un contexto opcional `{generator_legal_name, generator_tax_id, registered_by}` y, si viene, agrega las líneas de FR-022. `UserInvitation::issueFor()` lo propaga. T018 en verde.
- [X] T022 [US2] `B/app/Services/GeneratorBulkImportService.php`:
  - `assertOrganizationEmailAvailable()`: contra `users`, `people` y los correos del archivo, en minúsculas;
  - el mensaje único se aplica a correo en uso y a NIT no vinculable (`rejectWithoutRevealingExistence`);
  - `provisionAdminIfMissing()` usa `createInvitedAdminForOrganization()` con TTL 30 y el contexto del correo;
  - el resultado por grupo lleva `invited_username` e `invited_email`, sin contraseñas.

  Actualizar el texto de la columna `correo_organizacion` en `B/app/Services/GeneratorBulkImportTemplate.php`, y ajustar `GeneratorBulkImportTemplateTest.php`. T017 en verde.
- [X] T023 [US2] Endpoint de corrección:
  - `B/app/Http/Controllers/Api/Admin/GeneratorBulkImportInvitedEmailController.php`;
  - `B/app/Http/Requests/Admin/CorrectInvitedEmailRequest.php`;
  - una regla en `B/app/Policies/GeneratorBulkImportPolicy.php` (`correctInvitedEmail`);
  - ruta en `B/routes/api.php`;
  - limiter `bulk-import-invited-email` (20/h por usuario) en `AppServiceProvider`;
  - auditoría `USER_INVITATION_EMAIL_CORRECTED`.

  Depende del modelo de ítems (T004). T019 en verde.

**Checkpoint**: la carga (todavía síncrona) crea administradores invitados correctos, y su correo se puede corregir.

---

## Phase 5: User Story 1 — Subir y ver el resultado sin esperar (P1)

**Goal**: 202 inmediato, procesamiento por bloques reanudable y revalidado, y consulta del estado y del historial (FR-001…FR-009, FR-020, FR-021, FR-027; R1, R2, R6, R7, R10.6, R10.7, R10.9).

**Independent Test**: subir un archivo de 250 filas recibe un 202 con `QUEUED`. Con `Queue::fake()` se ejecutan los bloques a mano: el resultado final es igual al de la carga síncrona, y un reintento a mitad no duplica nada.

### Tests backend (rojo)

- [X] T024 [P] [US1] Test en `B/tests/Unit/Spreadsheets/SafeXlsxReaderTest.php` (ampliar): `assertReadable()` rechaza un zip bomb, un archivo que no es XLSX y la falta de la hoja "Generadores", con los mismos mensajes que `read()`, y no carga celdas.
- [X] T025 [P] [US1] Tests en `B/tests/Feature/Admin/GeneratorBulkImportControllerTest.php` (POST):
  - **FR-001/FR-002**: archivo válido → 202 con el recurso en `QUEUED`; el archivo está en el disco `bulk_imports` como `{uuid}.xlsx`; el job se despacha después del commit en la cola `bulk-import`; evento `GENERATOR_BULK_IMPORT_QUEUED` con `file_sha256` y la IP (R10.9);
  - archivo inválido → 422 con el mensaje de hoy, sin carga ni archivo;
  - si falla la transacción, el archivo escrito se borra;
  - los 403 y 429 de hoy se mantienen.
- [X] T026 [P] [US1] Tests en `B/tests/Feature/Jobs/ProcessGeneratorBulkImportJobTest.php`:
  - **bloques**: 250 grupos se procesan en 3 bloques de 100 o menos; el primero fija `started_at`, `total_rows`, `total_groups` y `parse_errors`; cada bloque despacha el siguiente; el último pasa a `COMPLETED`;
  - **equivalencia (FR-003)**: los totales, los errores y los ítems coinciden con el resultado de la Phase 4 para el mismo archivo;
  - **reanudación (aclaración 1, FR-005)**: con una excepción simulada en el grupo 150, el reintento sigue desde 150, sin duplicar organizaciones ni invitaciones (`Notification::fake`, una por administrador);
  - **ítem ya registrado (R10.6)**: si existe el ítem del grupo N con su cursor desfasado, se salta sin error;
  - **evento del lote único**: dos ejecuciones del último bloque emiten un solo `GENERATOR_BULK_IMPORT_EXECUTED`, con `bulk_import_id`, `file_sha256` y totales;
  - **final es no-op**: una carga `COMPLETED` o `FAILED` no se toca;
  - **failed()**: pasa a `FAILED` con `failure_reason` genérico y `failed_at_row`, emite `GENERATOR_BULK_IMPORT_FAILED` y conserva los ítems;
  - **FR-027 / R10.7**: si desactivan al actor, le quitan el permiso de vínculo, la organización actora pierde la capacidad o se desactiva entre bloques, la carga pasa a `FAILED` con "La autorización de quien ejecutó la carga cambió" y el bloque no crea nada;
  - **auditoría**: los eventos por grupo llevan `bulk_import_id`, `origin = QUEUE`, `requested_at` y la IP y el user agent guardados;
  - **temporales**: tras cada bloque no queda la copia en `tmp-bulk/`.
- [X] T027 [P] [US1] Tests en `B/tests/Feature/Admin/GeneratorBulkImportQueryTest.php` (index y show):
  - **FR-008 / aclaración 6**: el dueño → 200; un usuario de la organización actora con `users.update` → 200; uno de la misma organización sin `users.update` y uno de otro tenant → 404 con un cuerpo idéntico; staff → 200. La regla vive en `GeneratorBulkImportPolicy::view`, y la usa también la corrección de correo;
  - **FR-009**: el listado trae solo los últimos 30 días, del más reciente al más antiguo, con el mismo alcance que `view` (staff: todas, con el filtro `on_behalf_of_organization_id`); `per_page` máximo 50;
  - el show en `QUEUED` o `PROCESSING` tiene `items: null` y los contadores; terminado trae `items` y `errors` ordenados por fila;
  - `invited_email` enmascarado, `invitation_status` y `can_correct_email` correctos;
  - `LINKED_EXISTING` sin `organization_id`; ninguna clave de contraseña.

### Implementación backend

- [X] T028 [US1] `B/app/Services/Spreadsheets/SafeXlsxReader.php`: extraer `assertReadable($path, $sheet)` de `read()`, sin duplicar lógica. T024 en verde.
- [X] T029 [US1] Refactor por bloques de `B/app/Services/GeneratorBulkImportService.php`:
  - `parseAndGroup()` determinista;
  - `processRange(GeneratorBulkImport $import, int $from, int $limit, array $context)`: cada grupo, en su transacción, escribe sus registros, su ítem, `next_group_index + 1` y `processed_rows`, y los contadores;
  - el conjunto de correos del archivo se reconstruye desde los ítems;
  - la violación del UNIQUE de ítems se trata como "ya procesado".

  Se elimina el camino síncrono `import()` cuando ya no lo use nadie.
- [X] T030 [US1] `B/app/Jobs/ProcessGeneratorBulkImportJob.php`:
  - cola `bulk-import`, `timeout = 75`, `tries = 3`, `backoff = [10, 30]`;
  - middleware `WithoutOverlapping("bulk-import:{uuid}")->expireAfter(120)`;
  - al empezar, la transición condicional `QUEUED|PROCESSING` y la revalidación de FR-027;
  - copia temporal en `storage/app/private/tmp-bulk/{uuid}.xlsx`, borrada en `finally`;
  - despacha el siguiente bloque o cierra en `COMPLETED` con el evento único;
  - `failed()`.

  Auditoría con `SecurityEventLogger` y el contexto guardado. T026 en verde.
- [X] T031 [US1] `B/app/Services/GeneratorBulkImportStarter.php` y `B/app/Http/Controllers/Api/Admin/GeneratorBulkImportController.php::store()`:
  - autorización y validación de hoy, más `assertReadable`;
  - guardar el archivo, crear la carga en `QUEUED` con IP y user agent;
  - evento `QUEUED`, despacho `afterCommit` y respuesta 202;
  - si algo falla, borrar el archivo.

  T025 en verde.
- [X] T032 [US1] `B/app/Http/Resources/GeneratorBulkImportResource.php` (y el de ítem), los métodos `index()` y `show()` del controller con ruteo por `uuid` y `GeneratorBulkImportPolicy::view` (dueño o staff, 404 si no), y las rutas en `B/routes/api.php`. T027 en verde.
- [X] T033 [US1] Pint y los tests filtrados de toda la Phase 3–5 en verde: `--filter='GeneratorBulkImport|Invitation|UserManagement|SafeXlsxReader|UserProvisioning'`.

### Web (rojo y verde)

- [X] T034 [P] [US1] Tipos y cliente en `P/features/admin/types.ts` y `P/features/admin/api.ts`:
  - `GeneratorBulkImport` e item;
  - `importGeneratorsBulk` devuelve la carga (202);
  - nuevas `fetchGeneratorBulkImports(params)`, `fetchGeneratorBulkImport(uuid)` y `correctGeneratorBulkImportInvitedEmail(uuid, row, email)`.

  Tests en `P/features/admin/api.test.ts`.
- [X] T035 [US1] Tests en `W/features/admin/GeneratorBulkImportScreen.test.tsx` (rojo):
  - al subir, muestra "En cola" y luego "Procesando N de M filas" con sondeo cada 3 s (timers falsos), y se detiene al terminar y con la pestaña oculta;
  - resultado completo al terminar;
  - "Cargas recientes" lista el historial y abre el resultado;
  - **FR-021**: no hay aviso de "copia las credenciales" ni contraseñas, sí "Invitado a a***@dominio";
  - "Fallida" muestra el motivo y la fila;
  - "Corregir correo" aparece solo con `can_correct_email`, valida el correo, muestra el error 422 del servidor y actualiza la fila al guardar.
- [X] T036 [US1] Implementar `W/features/admin/GeneratorBulkImportScreen.tsx`:
  - quitar la tabla de contraseñas;
  - estado de la carga con avance y sondeo;
  - sección "Cargas recientes";
  - diálogo "Corregir correo", con `<Label required>` según la convención de formularios.

  T035 en verde, `tsc` limpio.

**Checkpoint**: MVP completo (US1 + US2 + US3): la carga va en cola de punta a punta.

---

## Phase 6: User Story 4 — Limpieza automática (P3)

**Goal**: borrar los archivos a los 30 días, junto con los huérfanos y los temporales (FR-018, SC-005, R3, R10.8).

**Independent Test**: con `travel(31)->days()`, `bulk-imports:purge-files` borra el archivo, marca `file_purged_at` y deja el resultado consultable.

- [X] T037 [P] [US4] Tests en `B/tests/Feature/PurgeBulkImportFilesCommandTest.php` (rojo):
  - carga de hace 31 días: archivo borrado, `stored_path = null`, `file_purged_at` fijado, ítems intactos y `file_available = false` en el show;
  - una de hace 29 días se conserva;
  - un archivo del disco de más de 31 días sin carga asociada se borra;
  - un temporal de `tmp-bulk/` de más de 1 día se borra;
  - correr el comando dos veces no da error.
- [X] T038 [US4] `B/app/Console/Commands/PurgeBulkImportFilesCommand.php` y `Schedule::command('bulk-imports:purge-files')->daily()` en `B/routes/console.php`. T037 en verde.

---

## Phase 7: Polish & cierre

- [X] T039 [P] `esquema-bd`: agregar `generator_bulk_imports`, `generator_bulk_import_items` y `user_invitations` (con `token_lookup`) a `.claude/skills/esquema-bd/SKILL.md`. Pedir permiso antes de copiarlo al repo de docs (R9).
- [X] T040 [P] Issue en Linear (team ECO) para retirar el fallback bcrypt y dejar `token_lookup` NOT NULL a los 7 días del despliegue (R10.5, B1). Otro issue con los "pendientes antes de datos reales" de R10, incluida la política de tratamiento de datos, que se publicará para el lanzamiento. Creados ECO-422 (retiro del fallback) y ECO-423 (pendientes antes de datos reales).
- [X] T041 Revisión de la implementación con `especialista-seguridad` (constitución V), contra R10. Corregir los hallazgos con su test.
- [X] T042 `/code-review` del diff y corregir lo confirmado.
- [X] T043 Suites completas: `composer test`, Vitest completo y `tsc`, con `next dev` apagado. Reiniciar el worker. 2026-11-21: backend 4703 passed; Vitest 2786+ (fallos solo por carga, aislados en verde; prueba intermitente del historial corregida); tsc limpio.
- [X] T044 Prueba en navegador con Playwright de los escenarios 1–7 y 10–13 de `quickstart.md`, incluida la reanudación (6) matando el worker. Revisar en el log de correo una invitación con contexto y 30 días.
- [X] T045 Actualizar la memoria (`project_infra_produccion_carga_masiva.md` y MEMORY.md): estado, despliegue (worker con `bulk-import`, bucket sin versionado, ciclo de vida) y riesgo aceptado de R10.10.

---

## Dependencies & Execution Order

- **Setup (T001–T002)** → **Foundational (T003–T007)** → historias.
- **US3 (T008–T015)** va antes de US2, porque las 1000 invitaciones de la carga necesitan la búsqueda directa y el cifrado en la cola.
- **US2 (T016–T023)** depende de US3 (TTL configurable en `issueFor`, contexto del correo). T023 necesita T004.
- **US1 (T024–T036)** depende de US2: el job procesa con el administrador invitado. Lo web (T034–T036) depende de T032.
- **US4 (T037–T038)** depende de T031 (archivos guardados). Puede ir en paralelo con lo web de US1.
- **Polish (T039–T045)** al final. T041 antes de T042, y los dos antes de T044.

### Parallel Opportunities

- Foundational: T004 y T005 en paralelo tras T003. T006 y T007 son independientes del resto.
- US3: los tests T008–T011 en paralelo (archivos distintos).
- US2: los tests T016–T019 en paralelo.
- US1: los tests T024–T027 en paralelo; T034 (cliente) en paralelo con T028–T032 una vez fijado el contrato.
- US4 en paralelo con T034–T036.
- T039 y T040 en paralelo.

```text
# Ejemplo US1
Task: T024 SafeXlsxReaderTest (assertReadable)
Task: T025 GeneratorBulkImportControllerTest (202)
Task: T026 ProcessGeneratorBulkImportJobTest
Task: T027 GeneratorBulkImportQueryTest
```

## Implementation Strategy

- **MVP** = US3 + US2 + US1 (Phases 1–5). Las dos P1 no se pueden separar: procesar en cola sin invitaciones dejaría las contraseñas en algún lado, y la US3 evita que 1000 invitaciones degraden la aceptación.
- Entrega incremental: después de la Phase 3 ya se puede desplegar (mejora las invitaciones actuales). La Phase 4 deja la carga síncrona sin contraseñas. La Phase 5 la pasa a la cola.
- US4 después del MVP. No bloquea el uso, pero sí el cumplimiento de FR-018 antes de datos reales.

## Prueba en navegador (T044)

2026-11-21: 9 de 10 escenarios OK. El 9 falló (no se podía desactivar a un administrador pendiente); corregido con la aclaración 8 (guarda de último administrador solo para ACTIVE y menú sin "Activar" para pendientes), con tests backend y web. Datos QA: cargas `51a76cb7…`, `899882f1…`, `ad0c153b…`; NITs 9710000001–248, 9720000001–300; usuario `qa-ops-s12` (`Password1`).

## Línea base (T001)

2026-11-21: backend filtrado 204 passed (902 assertions); Vitest `GeneratorBulkImportScreen.test.tsx` 13 passed.
