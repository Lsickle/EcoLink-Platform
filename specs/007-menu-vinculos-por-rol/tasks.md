# Tasks: Menú de vínculos comerciales por rol organizacional

**Input**: Design documents from `/specs/007-menu-vinculos-por-rol/`

**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/api.md, quickstart.md

**Tests**: obligatorios (constitución, principio IV). Cada tarea de implementación va después de su test, que primero debe fallar.

**Organization**: por historia de usuario. Antes de correr cualquier test, verificar que no haya un `artisan test` huérfano en el contenedor.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: se puede hacer en paralelo (archivos distintos, sin dependencias pendientes)
- **[Story]**: historia de usuario de spec.md

---

## Phase 1: Setup

- [x] T001 Confirmar línea base en verde para el área: `php artisan test --compact --filter="GeneratorGestorRelationship|GeneratorSubgestorRelationship|SubgestorGestorRelationship|AuthTest"` en backend y `npx vitest run components/app-sidebar features/admin/*Relationships*` en `frontend/apps/next`; anotar fallos previos si los hay.

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: contrato del endpoint, datos de sesión y armazón de la pantalla y del menú. Ninguna historia puede cerrarse sin esto.

### Backend

- [x] T002 [P] Test en `backend/tests/Feature/AuthTest.php`: `GET /api/user` devuelve `organization_primary_business_role_code` con el código del rol principal activo, o `null` sin organización o sin rol activo.
- [x] T003 Agregar `organization_primary_business_role_code` (`primaryBusinessRole()?->code`) en `backend/app/Http/Controllers/Api/AuthController.php`, junto a `organization_primary_business_role`.
- [x] T004 Tests base en `backend/tests/Feature/Admin/LinkedOrganizationsTest.php`:
  - 401 sin sesión;
  - 403 para el personal de EcoLink (research R7);
  - 422 sin `counterparty` o con un valor inválido;
  - 200 con lista vacía para una organización sin roles activos o solo Transportador;
  - forma de la fila según contracts/api.md, con `counterparty` limitado a `id`, `legal_name` y `is_reference_gestor`, sin NIT ni otros campos;
  - `per_page` con tope 100.
- [x] T005 Crear `backend/app/Services/LinkedOrganizationsQuery.php` con la tabla de fuentes de research R3:
  - por cada perspectiva: tabla, columna propia, columna de la contraparte, rol requerido, permiso `.read`, permiso `.revoke`, si la propia organización es el proveedor, y `link_type`;
  - un método que, dado el actor y la perspectiva, filtra las fuentes por rol activo (`activeBusinessRoleCodes()`) y permiso, y arma un `UNION ALL` con columnas uniformes: `source, relationship_id, link_type, counterparty_id, is_active, created_at, owner_is_provider`;
  - `active_only` opcional;
  - sin fuentes aplicables devuelve un paginador vacío.
- [x] T006 Crear `backend/app/Http/Controllers/Api/Admin/LinkedOrganizationController.php` (`index`):
  - valida `counterparty` y aplica 403 al staff;
  - pagina con `fromSub($union)->orderByDesc('created_at')->orderByDesc('source')->orderByDesc('relationship_id')`;
  - carga `legal_name` de las contrapartes en una consulta, y en la perspectiva gestores marca `is_reference_gestor` en otra, con el criterio de `SubgestorGestorRelationshipController::index`;
  - calcula `can_revoke` = `owner_is_provider` y el permiso `.revoke` de la fuente.
- [x] T007 Registrar la ruta `GET admin/linked-organizations` (`admin.linked-organizations.index`) en `backend/routes/api.php`, en el grupo de los vínculos existentes. Correr T002 y T004 en verde y Pint.

### Frontend

- [x] T008 [P] Tipos y cliente:
  - en `frontend/packages/app/features/admin/types.ts`, los tipos `LinkedOrganizationCounterparty` (`'gestores' | 'generadores' | 'subgestores'`), `LinkedOrganizationSource`, `LinkedOrganizationLinkType` y `LinkedOrganizationRow`;
  - en `frontend/packages/app/features/admin/api.ts`, `listLinkedOrganizations({ counterparty, active_only, page, per_page })`;
  - en `frontend/packages/app/features/auth/api.ts`, `organization_primary_business_role_code?: string | null`;
  - test del cliente en `frontend/apps/next/features/admin/api.test.ts`.
- [x] T009 [P] Test y lógica pura del menú en `frontend/apps/next/config/sidebar-visibility.ts` (+ `.test.ts`):
  - `isItemVisibleForOrganization(item, { isPlatformStaff, businessRoles })`, que respeta `audience` (`'staff' | 'tenant'`) y `businessRoles`;
  - `orderOrganizationItems(items, primaryRoleCode)`, que ordena las tres entradas de vínculos según FR-006 sin mover las demás.
- [x] T010 Extender `SidebarNavItem` con `audience?` y `businessRoles?` en `frontend/apps/next/config/sidebar-nav.tsx`:
  - marcar las tres entradas actuales con `audience: 'staff'` y renombrar la tercera a "Gestores/Subgestores Vinculados" (FR-019);
  - agregar las tres entradas `audience: 'tenant'` (Gestores, Generadores, Subgestores) con `url: /admin/linked-organizations/<counterparty>`, sus `businessRoles` (FR-002/003/004) y `permission` como arreglo de los `.read` de sus fuentes (FR-005);
  - "Carga Masiva de Generadores" con `businessRoles: ['GESTOR','SUBGESTOR']` (FR-008).
- [x] T011 Aplicar `isItemVisibleForOrganization` y `orderOrganizationItems` en `frontend/apps/next/components/app-sidebar.tsx`, después del filtro por permiso. Ampliar `frontend/apps/next/components/app-sidebar.test.tsx` con: staff ve las tres viejas y no las nuevas; tenant al revés; entrada oculta sin el rol; orden por rol principal; "Carga Masiva de Generadores" oculta para un Generador puro aunque tenga el permiso `.create` (FR-008).
- [x] T012 [P] Exportar, sin cambiar su lógica, los `CreateRelationshipDialog` de:
  - `frontend/apps/next/features/admin/GeneratorGestorRelationshipsListScreen.tsx`;
  - `GeneratorSubgestorRelationshipsListScreen.tsx`;
  - `SubgestorGestorRelationshipsListScreen.tsx`.

  Exportarlos con nombres distintos (`CreateGeneratorGestorRelationshipDialog`, etc.), sin dejar alias. Sus tests actuales deben seguir en verde.
- [x] T013 Test y armazón de `frontend/apps/next/features/admin/linked-organizations/LinkedOrganizationsScreen.tsx` (+ `.test.tsx`):
  - columnas Organización, Tipo de vínculo, Fecha de Registro, Estado, Acciones;
  - textos de `link_type` según FR-013 en un mapa exportado;
  - paginación y filtro "solo activos" como en las listas actuales;
  - estado vacío;
- si la API responde 403 u otro error, mensaje de error en vez de quedarse cargando;
  - botón "Revocar" solo si `can_revoke`, que llama al revoke del `source` con confirmación;
  - recarga tras revocar.
- [x] T014 Ruta `frontend/apps/next/app/(dashboard)/admin/linked-organizations/[counterparty]/page.tsx`, con `notFound()` si el valor no es válido, título por contraparte ("Gestores", "Generadores", "Subgestores") y `SetPageTitle`.

**Checkpoint**: el endpoint responde con las fuentes de research R3, el menú filtra por rol y la pantalla lista y revoca.

---

## Phase 3: User Story 1 - Un Generador ve a sus Gestores y Subgestores (Priority: P1) 🎯 MVP

**Goal**: el Generador ve "Gestores" y "Subgestores" con sus contrapartes y nunca ve con quién trabaja su Subgestor.

**Independent Test**: Generador G vinculado al Gestor G1 y al Subgestor S1, con S1 vinculado al Gestor G2: el menú muestra dos entradas; G1 en Gestores y S1 en Subgestores; G2 no aparece en ninguna respuesta.

- [x] T015 [US1] Tests en `backend/tests/Feature/Admin/LinkedOrganizationsTest.php`:
  - `gestores` para un Generador puro trae solo `GENERATOR_OF_GESTOR` con G1, con `can_revoke=false`;
  - `subgestores` trae solo `GENERATOR_OF_SUBGESTOR` con S1;
  - `generadores` vacío;
  - G2 no aparece en ninguna de las tres (FR-015, SC-003);
  - un vínculo de otra organización no aparece;
  - sin `generator_gestor_relationships.read`, `gestores` no trae esa fuente (FR-005).
- [x] T016 [US1] Ajustar `LinkedOrganizationsQuery` si T015 falla. La fuente se habilita solo con el rol GENERATOR (FR-012).
- [x] T017 [P] [US1] Test de pantalla en `LinkedOrganizationsScreen.test.tsx`: para un Generador, sin botón de registrar en Gestores ni Subgestores (spec US1-5) y texto "Usted es su Generador cliente".

---

## Phase 4: User Story 2 - Un Gestor ve a sus Generadores y Subgestores (Priority: P1)

**Goal**: el Gestor ve "Generadores" (clientes, con registrar y revocar) y "Subgestores" (solo lectura).

**Independent Test**: Gestor con dos clientes y un Subgestor: listas correctas; registrar un cliente lo agrega; revocarlo lo deja inactivo.

- [x] T018 [US2] Tests backend:
  - `generadores` para un Gestor puro trae `CLIENT_AS_GESTOR` con `can_revoke=true` si tiene `.revoke` y `false` sin él;
  - `subgestores` trae `SUBGESTOR_FOR_GESTOR` con `can_revoke=false`;
  - `gestores` vacío.
- [x] T019 [US2] Botón "Registrar Generador cliente" en `LinkedOrganizationsScreen.tsx`, en la perspectiva generadores, si la organización es GESTOR y el usuario tiene `generator_gestor_relationships.create`. Abre `CreateGeneratorGestorRelationshipDialog` y recarga al crear. Sin botón en Subgestores (US2-6). Tests en `LinkedOrganizationsScreen.test.tsx`.

---

## Phase 5: User Story 3 - Un Subgestor ve a sus Generadores y Gestores (Priority: P1)

**Goal**: el Subgestor ve "Generadores" y "Gestores" (con los externos marcados), registra en ambas, y el reenvío de la spec 006 no cambia.

**Independent Test**: Subgestor con un cliente, un Gestor en la plataforma y uno externo: listas correctas, externo marcado, registro de Gestor, reenvío intacto.

- [x] T020 [US3] Tests backend:
  - `generadores` para un Subgestor trae `CLIENT_AS_SUBGESTOR`;
  - `gestores` trae `SUBGESTOR_OF_GESTOR`, con `is_reference_gestor=true` para el externo, `false` para el que opera y `can_revoke=true`;
  - `subgestores` vacío.
- [x] T021 [US3] Pantalla:
  - en generadores, si la organización es SUBGESTOR, "Registrar Generador cliente" con `CreateGeneratorSubgestorRelationshipDialog`;
  - en gestores, si es SUBGESTOR y tiene `subgestor_gestor_relationships.create`, "Vincular Gestor" con `CreateSubgestorGestorRelationshipDialog`;
  - marca "Externo" en las filas con `is_reference_gestor`;
  - tests.
- [x] T022 [P] [US3] Regresión (FR-020): correr los tests de reenvío de la spec 006 (`--filter=WasteEvaluationRequest`) y los de `EvaluationRequestDetailScreen.test.tsx` y `OrganizationDetailScreen.test.tsx`. Deben seguir en verde sin cambios.

---

## Phase 6: User Story 4 - Organización con varios roles (Priority: P2)

**Goal**: una organización con varios roles ve las entradas de todos sin duplicados, en el orden del rol principal, y elige el rol al registrar.

**Independent Test**: organización Gestor (principal) + Generador con vínculos en ambas direcciones: tres entradas en orden; filas de dos fuentes en Subgestores con su tipo de vínculo; selector de rol si además es Subgestor.

- [x] T023 [US4] Tests backend:
  - Gestor+Generador: `gestores` trae `GENERATOR_OF_GESTOR`, y `subgestores` trae filas de las dos fuentes con su `link_type`;
  - vínculo en dos direcciones con la misma organización: dos filas, cada una en su perspectiva (US4-4);
  - paginación combinada: 20 filas de dos fuentes con `per_page=15` dan `total=20`, `last_page=2` y ninguna fila repetida o perdida entre las páginas 1 y 2;
  - rol inactivo en el pivote: su fuente no entra.
- [x] T024 [US4] Selector "Registrar como: Gestor / Subgestor" en `LinkedOrganizationsScreen.tsx` cuando la organización tiene los dos roles y los dos permisos `.create` (FR-018). Abre el diálogo del rol elegido. Tests.
- [x] T025 [P] [US4] Test en `app-sidebar.test.tsx`: Gestor principal con Generador ve Generadores, Subgestores y Gestores en ese orden; con Generador principal y Gestor, Gestores va primero (US4-1, US4-6).

---

## Phase 7: User Story 5 - Personal de EcoLink (Priority: P3)

**Goal**: el personal de EcoLink ve las tres listas completas con el título nuevo.

**Independent Test**: sesión de staff: tres títulos, sin entradas por perspectiva, listas con todas las organizaciones.

- [x] T026 [US5] Cubierto por T004 (403 del endpoint) y T011 (menú). Verificar que el título de la página de `frontend/apps/next/app/(dashboard)/admin/subgestor-gestor-relationships/page.tsx` y de la pantalla también dicen "Gestores/Subgestores Vinculados", y actualizar sus tests.

---

## Phase 8: Polish & Cross-Cutting

- [x] T027 Revisión de seguridad con `especialista-seguridad` sobre `LinkedOrganizationsQuery`, `LinkedOrganizationController` y la ruta: aislamiento, exposición de datos de la contraparte, permisos por fuente y staff. Corregir los hallazgos con test.
- [x] T028 Suite backend completa (`php artisan test --parallel`) y después Vitest completo y `npx tsc --noEmit -p .`, uno a la vez.
- [x] T029 Verificación en el navegador según `quickstart.md`. El usuario inicia sesión con cada perfil.
- [x] T030 Actualizar la memoria del proyecto (spec 007 y su commit) y marcar las tareas.

---

## Dependencies & Execution Order

- Phase 2 bloquea todo. Dentro de ella:
  - backend: T002→T003, T004→T005→T006→T007;
  - frontend: T008 y T009 en paralelo, T009→T010→T011, T012 en paralelo, T008→T013→T014.
- US1, US2 y US3 dependen solo de la fase 2 y son independientes entre sí. En la pantalla tocan el mismo archivo, así que se hacen en secuencia.
- US4 depende de US2 y US3 (reusa sus botones de registro).
- US5 depende de T010 y T011.
- La fase 8 va al final.

### Parallel Opportunities

- Backend (T002–T007) y frontend (T008–T014) avanzan en paralelo una vez fijado el contrato de `contracts/api.md`.
- T017, T022 y T025 no tocan los archivos de sus tareas vecinas.

## Implementation Strategy

### MVP

Fase 2 y US1: el Generador, el caso más común, ve su menú correcto y deja de ver la entrada vacía.

### Incremental

US2 y luego US3 (las otras dos perspectivas con registro), después US4 (varios roles) y US5 (título).

### Subagentes

- `backend-laravel`: T002–T007 y las tareas backend de cada historia.
- `frontend-web`: T008–T014 y las tareas de pantalla y menú.
- `especialista-seguridad`: T027.
- `qa-test-runner`: T028.
