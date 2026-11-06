# Implementation Plan: Menú de vínculos comerciales por rol organizacional

**Branch**: `007-menu-vinculos-por-rol` | **Date**: 2026-11-06 | **Spec**: [spec.md](./spec.md)

**Input**: Feature specification from `/specs/007-menu-vinculos-por-rol/spec.md`

## Summary

Las organizaciones (no EcoLink) dejan de ver las tres listas por tipo de vínculo y pasan a ver una entrada por tipo de contraparte: Gestores, Generadores y Subgestores. Cada entrada aparece según los roles organizacionales activos de la organización.

- Un endpoint nuevo une en el servidor las fuentes de cada perspectiva y pagina el resultado ([research R1](./research.md)).
- Cada fila trae el tipo de vínculo, la contraparte y si el usuario puede revocarla (R3).
- Una sola pantalla parametrizada muestra las tres perspectivas y reusa los diálogos de registro actuales (R5, R6).
- El sidebar filtra por rol organizacional y ordena según el rol principal (R4).
- Para EcoLink solo cambia un título.
- No hay cambios de esquema ni de permisos.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19 / Next.js 16 + Solito

**Primary Dependencies**: Sanctum; políticas existentes de los tres tipos de vínculo

**Storage**: PostgreSQL 17. Solo lectura de tablas existentes ([data-model.md](./data-model.md)).

**Testing**: Pest con tests filtrados; Vitest; `tsc --noEmit`. Suites completas al cerrar, una después de la otra (memoria limitada).

**Target Platform**: web

**Project Type**: monorepo web

**Performance Goals**: una consulta `UNION ALL` paginada por página, más una para marcar Gestores externos. Sin N+1.

**Constraints**:
- aislamiento entre organizaciones: solo vínculos donde la organización es parte y con el rol que habilita la fuente;
- el Generador nunca recibe vínculos Subgestor↔Gestor ajenos;
- no tocar los endpoints existentes ni su uso en la spec 006.

**Scale/Scope**:
- backend: 1 endpoint nuevo y 1 campo en `me()`;
- frontend: 1 ruta y 1 pantalla, cambios en el sidebar y exportar 3 diálogos existentes.

## Constitution Check

| Principio | Estado | Cómo se cumple |
|---|---|---|
| I. Esquema | ✅ | Sin migraciones; se leen columnas ya documentadas en `esquema-bd`. |
| II. Trazabilidad | ✅ | Comentarios y tests citan FR-0XX de la spec 007 y la decisión del usuario del 2026-11-06. |
| III. No reinterpretación | ✅ | Los tres supuestos (orden por rol principal, textos del tipo de vínculo, elegir rol al registrar) los aceptó el usuario al pedir el plan el 2026-11-06. Registrar y revocar no cambian de regla. |
| IV. TDD | ✅ | Cada tarea empieza por el test que falla. |
| V. Seguridad | ⚠️ requerida | Endpoint nuevo que cruza organizaciones. `especialista-seguridad` revisa antes de cerrar. |

## Project Structure

### Documentation

```text
specs/007-menu-vinculos-por-rol/
├── plan.md, research.md, data-model.md, quickstart.md
├── contracts/api.md
└── tasks.md   # /speckit-tasks
```

### Source Code

```text
backend/
├── app/Services/LinkedOrganizationsQuery.php                      # fuentes por perspectiva (R3), UNION ALL, can_revoke
├── app/Http/Controllers/Api/Admin/LinkedOrganizationController.php
├── app/Http/Controllers/Api/AuthController.php                    # + organization_primary_business_role_code
├── routes/api.php
└── tests/Feature/Admin/LinkedOrganizationsTest.php (+ caso en el test de me())

frontend/
├── packages/app/features/admin/{api.ts,types.ts}                  # listLinkedOrganizations, tipos de fila
├── packages/app/features/auth/api.ts                              # tipo del campo nuevo de me()
├── apps/next/config/sidebar-nav.tsx                                # businessRoles/audience, 3 entradas nuevas, título EcoLink
├── apps/next/components/app-sidebar.tsx                            # filtro por rol y audiencia, orden por rol principal
├── apps/next/features/admin/linked-organizations/LinkedOrganizationsScreen.tsx (+ test)
├── apps/next/features/admin/{GeneratorGestor,GeneratorSubgestor,SubgestorGestor}RelationshipsListScreen.tsx  # exportar diálogo
└── apps/next/app/(dashboard)/admin/linked-organizations/[counterparty]/page.tsx
```

**Structure Decision**: misma organización que las specs 005 y 006: lógica de consulta en un servicio, controlador delgado, cliente en `packages/app` y pantalla en `apps/next/features/admin`.

## Fases de implementación

1. **Backend**: `me()` con el código del rol principal, y endpoint `linked-organizations` con sus tests de aislamiento, permisos, combinaciones de roles, paginación y `can_revoke`. Lo hace el agente `backend-laravel`.
2. **Frontend**: cliente y tipos; sidebar con filtro y orden; pantalla y ruta; exportar los diálogos y elegir el rol al registrar. Lo hace el agente `frontend-web` una vez que el contrato del backend esté listo.
3. **Cierre**:
   - revisión de seguridad;
   - suites completas;
   - verificación en el navegador según [quickstart.md](./quickstart.md);
   - actualizar la memoria del proyecto.

## Complexity Tracking

Sin violaciones de la constitución que justificar.
