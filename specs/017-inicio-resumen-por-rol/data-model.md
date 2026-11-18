# Data Model: spec 017 — Inicio con resumen de pendientes por rol

**Sin cambios de esquema.** No hay tablas, columnas ni migraciones nuevas: el resumen se calcula al pedirlo, a partir de tablas que ya existen (`esquema-bd` no cambia). Lo que sigue son las estructuras en memoria y los scopes nuevos sobre modelos existentes.

## Tarjeta de resumen (calculada, no persistida)

| Campo | Tipo | Regla |
|---|---|---|
| `key` | string | Identificador estable (ver catálogo). Único en la respuesta. |
| `module` | string | Código del módulo del menú (`LOGISTICA`, `SERVICIOS`, …) o `PLATAFORMA`. Define el grupo y el orden. |
| `label` | string | Texto de la tarjeta, en español. |
| `status` | `ok` \| `unavailable` | `unavailable` si el cálculo de esa tarjeta lanzó una excepción (FR-009). |
| `count` | integer \| null | `null` solo si `status = unavailable`. Nunca negativo. |
| `breakdown` | lista de `{ key, label, count }` | Opcional (FR-007). La suma de `count` del desglose es igual a `count`. |
| `href` | string | Ruta de la vista destino con su filtro (R5). Siempre una ruta interna que empieza por `/admin/`. |

**Validación**: una tarjeta solo aparece si el usuario cumple su permiso, el módulo está habilitado para su organización, la audiencia coincide (staff/tenant) y, si aplica, la perspectiva de negocio (R3). Ninguna tarjeta lleva nombres, documentos ni datos de terceros (FR-013).

## Catálogo de tarjetas

| `key` | Módulo | Permiso (= ítem del menú destino) | Audiencia | Perspectiva | Desglose |
|---|---|---|---|---|---|
| `routes_today` | LOGISTICA | `transport_schedules.read` | tenant | — | BOR / CONF / EJEC |
| `to_schedule` | LOGISTICA | `transport_schedules.read` | tenant | — | — |
| `unloads_to_resolve` | LOGISTICA | `transport_schedules.read` | tenant | — | remanentes / conciliación (30 días) |
| `my_routes_today` ("Mis recorridos") | LOGISTICA | `transport_routes.read_assigned` | tenant | — | de hoy / en ruta de días anteriores (aclaración 27) |
| `own_branches_to_confirm` | ORGANIZACION | `branches.read` + `branches.update` (aclaraciones 18 y 25) | tenant | — | sin ubicación / por confirmar |
| `client_branches_to_confirm` | ORGANIZACION | `transport_schedules.update` (aclaración 25) | tenant | — | sin ubicación / por confirmar |
| `load_requests_awaiting` | SERVICIOS | `service_requests.read` + `service_requests.evaluate` (aclaración 18) | tenant | GESTOR o SUBGESTOR | — |
| `unload_requests_awaiting` | SERVICIOS | `unload_requests.read` + `unload_requests.decide` (aclaración 18) | tenant | GESTOR o SUBGESTOR | — |
| `load_requests_in_progress` | SERVICIOS | `service_requests.read` | tenant | GENERATOR | por estado, borradores al final (aclaraciones 5 y 15) |
| `unload_requests_in_progress` | SERVICIOS | `unload_requests.read` | tenant | GENERATOR | por estado, borradores al final (aclaraciones 9, 14 y 15) |
| `receptions_today` | SERVICIOS | `plant_reception_schedules.read` | tenant | GESTOR o SUBGESTOR | — |
| `evaluations_awaiting` | RESIDUOS | `treatment_approvals.read` + `treatment_approvals.evaluate` (aclaración 18) | tenant | GESTOR o SUBGESTOR | — |
| `evaluations_waiting` | RESIDUOS | `treatment_approvals.read` | tenant | GENERATOR | — |
| `receptions_to_register` | OPERACIONES | `unload_receptions.weigh` | tenant | — | — |
| `invitation_requests` | PLATAFORMA | `users.create` | staff | — | — |
| `organizations_to_review` | PLATAFORMA | (solo staff) | staff | — | — |
| `retention_expired` | PLATAFORMA | `manifest_loads.read` | staff | — | — |

El personal de EcoLink no ve tarjetas de cliente (aclaración 1: solo pendientes de plataforma).

**Orden**: por módulo en el orden del menú (ORGANIZACION, RESIDUOS, SERVICIOS, LOGISTICA, OPERACIONES; PLATAFORMA para el staff), y dentro del módulo en el orden de la tabla.

## Scopes nuevos sobre modelos existentes

| Modelo | Scope | Regla | Usado por |
|---|---|---|---|
| `WasteServiceRequest` | `awaitingDecisionBy(Organization $org)` | Decisor pendiente = `$org` (R4), equivalente a `pending_decider_organization_id` | `load_requests_awaiting`, listado con `awaiting=me` |
| `UnloadRequest` | `awaitingDecisionBy(Organization $org)` | SUBMITTED de dos pasos con target = `$org`; SUBMITTED de un paso o INTERMEDIARY_APPROVED con planta de `$org` | `unload_requests_awaiting`, listado con `awaiting=me` |
| `WasteTreatmentApproval` | `awaitingTechnicalResponseBy(Organization $org)` | Gestor: técnico TECH_PENDING/TECH_UNDER_REVIEW; Subgestor: `intermediary_technical_status_id` pendiente | `evaluations_awaiting`, listado con `awaiting=me` |

Los alcances que hoy viven dentro de un controlador (`pendingQuery`, el del tablero, `carrierIndex`, `pendingUnload`) se extraen a un método reutilizable sin cambiar su comportamiento; los tests existentes de esos listados son la red de seguridad.

## Estados que cuentan (de los seeders)

- `transport_statuses`: BOR, CONF, EJEC (recorridos de hoy); CONF, EJEC (mis recorridos de hoy).
- `service_statuses` "en curso": todo salvo COMPLETED, CANCELLED, REJECTED; DRAFT va como desglose aparte (aclaración 5).
- `unload_request_statuses` "en curso": todo salvo RECEIVED, EXTERNAL_CLOSED, REJECTED, CANCELLED; DRAFT aparte. APPROVED sí cuenta como en curso hasta que se reciba (aclaración 9).
- `unload_receptions`: DECLARED (por registrar).
- `organization_statuses`: PRO con `is_active = false` (aclaración 4).
