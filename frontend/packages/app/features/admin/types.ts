import type { CorrectableQuantityStage, WasteQuantities } from './receivedLotsTypes'

// Shapes espejo del contrato de /api/admin/* (backend RBAC ya cerrado,
// 151 tests Pest, 2 pasadas de revisión de seguridad -- ver resumen del
// lote RBAC). No inventar campos que la API no documenta.

export type Paginated<T> = {
  data: T[]
  current_page: number
  last_page: number
  total: number
  per_page: number
}

export type AdminPersonInfo = {
  first_name: string
  last_name: string
  middle_name: string | null
  second_last_name: string | null
  full_name: string
  document_type: string
  document_number: string
  email: string
  phone: string | null
}

export type AdminUserStatus = {
  code: string
  name: string
}

export type AdminUserRole = {
  id: number
  code: string
  name: string
  // Gap de tipado (2026-09-28, ya lo manda el backend hoy) -- necesario para
  // calcular el "rol principal" en el admin con el mismo criterio que el
  // sidebar (menor priority_level entre los roles ACTIVOS, ver `getPrimaryRole`
  // en `app/features/auth/roleLabel.ts`).
  priority_level: number
  // `is_active` tipado explícito (no `Record<string, unknown>`) para que este
  // tipo satisfaga `RoleWithPriority` (`roleLabel.ts`) sin castear.
  pivot?: { is_active: boolean }
}

// GET /api/admin/users/{id} (show() únicamente, ver AVISO de campos
// opcionales-solo-en-show() más abajo) -- subconjunto de AdminOrganization,
// espeja `organization.type` (nombres de business_roles ACTIVOS) tal como
// lo resuelve UserManagementController::show(), mismo criterio que
// OrganizationController::transformOrganization().
export type AdminUserOrganization = {
  id: number
  legal_name: string
  trade_name: string | null
  type: string[]
  // Pedido explícito del usuario, 2026-08-11: calculado server-side
  // (`UserManagementController::show()`, `User::
  // hasActiveGeneratorRelationshipWith()`) -- true si el actor es platform
  // staff O tiene una relación Subgestor/Gestor ACTIVA hacia esta
  // organización. El frontend solo LEE este flag para pintar el botón "Ver
  // organización", nunca reimplementa la regla de autorización.
  can_view_organization: boolean
  // Nombre legible del tipo de negocio PRIMARIO de la organización (mismo
  // dato/semántica que `AuthUser.organization_primary_business_role`, ver
  // `roleLabel.ts`) -- `null` si la organización no tiene ningún tipo de
  // negocio activo (2026-09-28).
  primary_business_role: string | null
}

// Subconjunto acotado que devuelve GET /api/admin/organizations/{id} para
// un Subgestor/Gestor con relación ACTIVA (ver
// OrganizationController::transformLinkedGeneratorOrganization()) --
// DISTINTO del `AdminOrganizationDetail` completo que recibe el staff de
// plataforma en el MISMO endpoint: deliberadamente sin billing_email/
// risk_level/storage_quota_gb/etc. Dos tipos para la misma URL porque el
// backend responde un shape distinto según quién pregunta.
export type LinkedOrganizationSummary = {
  id: number
  legal_name: string
  trade_name: string | null
  tax_id: string
  tax_id_type: string
  email: string | null
  phone: string | null
  website: string | null
  status: AdminOrganizationStatus
  type: string[]
  primary_branch: OrganizationPrimaryBranch
}

// Sedes y contactos del Generador vistos por su Subgestor/Gestor vinculado
// (2026-08-14). Shape REDUCIDO a propósito -- mismos endpoints que usa
// platform staff (`/organizations/{id}/branches` y `/contacts`), pero el
// backend recorta la respuesta según quién pregunta, igual que
// `LinkedOrganizationSummary` frente a `AdminOrganization`.
//
// De las sedes se omiten licencia ambiental, capacidades operativas y
// auditoría: información interna del Generador, no de la relación comercial.
export type LinkedGeneratorBranch = {
  id: number
  name: string
  code: string | null
  branch_type: { id: number; name: string } | null
  address: string | null
  municipality: { id: number; name: string } | null
  department: { id: number; name: string } | null
  status: string
  is_active: boolean
}

// De los contactos se omiten documento de identidad, fecha de nacimiento,
// género y dirección: son DATOS PERSONALES DE TERCEROS y la contraparte solo
// necesita poder contactarlos (confirmado con el usuario, 2026-08-14).
export type LinkedGeneratorContact = {
  id: number
  full_name: string
  position_title: string | null
  email: string | null
  phone: string | null
  is_primary: boolean
  link_is_active: boolean
}

// Cierre de brecha con Figma (lote 2026-07-14, paridad con AdminRole
// arriba): index()/show() de UserManagementController SIEMPRE devuelven
// last_login_at/created_at/updated_at -- son columnas nativas de `users`,
// no relaciones, y User no las oculta (#[Hidden] solo cubre password_hash/
// mfa_secret). created_by/updated_by en cambio solo vienen en show() (ver
// docblock del controller) -- igual que en AdminRole, quedan opcionales y
// NUNCA se asumen presentes en la respuesta de index()/activate()/
// deactivate() (esas dos últimas devuelven el modelo base vía
// user->fresh(['status']), sin roles ni person siquiera).
export type AdminUser = {
  id: number
  uuid: string
  username: string
  email: string
  tenant_organization_id: number | null
  organization_id: number | null
  /** Columna del modelo (no oculta): persona dueña de la cuenta. Spec 014 T072 filtra "Ligar cuenta" por ella. */
  person_id?: number | null
  person?: AdminPersonInfo
  status: AdminUserStatus
  roles: AdminUserRole[]
  last_login_at?: string | null
  created_at?: string
  updated_at?: string
  created_by?: AdminActorRef | null
  updated_by?: AdminActorRef | null
  // Solo en show() (igual que created_by/updated_by arriba) -- null si el
  // usuario no tiene organization_id asignado.
  organization?: AdminUserOrganization | null
}

// Mecanismo de invitación (CU-006.1 modificado): store() YA NO acepta
// password/password_confirmation ni is_active_initial -- todo usuario nace
// PENDING_ACTIVATION y activa su propia cuenta vía la invitación por correo
// que el backend dispara automáticamente (ver UserProvisioningService::
// createPendingUser()). `organization_id` (gap de staging, 2026-08-08):
// nullable, `exists:organizations,id` en el backend -- solo tiene efecto
// como `tenant_organization_id` del usuario nuevo cuando el actor es
// `isPlatformStaff()`; para cualquier otro actor es solo informativo, sin
// efecto en el aislamiento (ver UserProvisioningService::createPendingUser()).
export type CreateUserPayload = {
  first_name: string
  last_name: string
  middle_name?: string
  second_last_name?: string
  document_type: string
  document_number: string
  username: string
  email: string
  phone?: string
  role_ids: number[]
  organization_id?: number
}

export type UpdateUserPayload = {
  email?: string
  phone?: string
  first_name?: string
  last_name?: string
}

export type RiskLevel = 'bajo' | 'medio' | 'alto' | 'critico'

// {id, username} -- forma mínima devuelta por RoleController::show() para
// created_by/updated_by (Figma "Detalle de Rol", lote 4). NO trae
// person.full_name: Role no tiene relación directa a Person, ver docblock
// del controller.
export type AdminActorRef = {
  id: number
  username: string
}

// Figma "Roles Management" (lote 3): index() y show() ahora devuelven
// AMBOS users_count/permissions_count/risk_level (antes risk_level solo
// venía en show) -- ver contrato del lote en RoleController::index()/
// riskLevel(). activate()/deactivate()/update() devuelven el modelo base
// SIN estos 3 campos calculados (role->fresh()/role->toArray() plano) --
// el caller debe mergear con el registro ya cargado, nunca asumir que
// vienen en esas respuestas. created_by/updated_by (lote 4, solo show())
// también quedan fuera de esas respuestas del modelo base por el mismo
// motivo -- pueden ser `undefined` ahí, nunca asumidos.
export type AdminRole = {
  id: number
  uuid: string
  code: string
  name: string
  description: string | null
  is_system: boolean
  is_editable: boolean
  priority_level: number
  is_active: boolean
  tenant_organization_id: number | null
  created_at: string
  updated_at: string
  users_count: number
  permissions_count: number
  risk_level: RiskLevel
  created_by?: AdminActorRef | null
  updated_by?: AdminActorRef | null
}

// Cierre de brecha con Figma (lote "Matriz de Permisos"/"Detalle de
// Permiso"): index()/show() de PermissionController devuelven TODOS los
// campos del modelo (ver contrato del lote) -- priority_level/description/
// created_at/updated_at son columnas nativas de `permissions`, nunca
// ausentes. `roles_count` en cambio solo viene en index()/show() (mismo
// criterio ya documentado para AdminRole.users_count) -- opcional,
// NUNCA asumido en otras respuestas (assign()/revoke() devuelven solo
// {message}).
export type AdminPermission = {
  id: number
  code: string
  name: string
  module: string
  action: string
  scope: string | null
  description: string | null
  priority_level: number
  is_system: boolean
  is_critical: boolean
  is_active: boolean
  created_at: string
  updated_at: string
  roles_count?: number
}

// GET /api/admin/permissions/{id} -- ver PermissionController::show().
// created_by/updated_by mismo shape mínimo {id,username} que AdminRole/
// AdminUser (Permission tampoco tiene relación directa a Person).
// users_impacted_count es un conteo derivado en el backend (usuarios con
// al menos una asignación activa de este permiso vía algún rol), distinto
// de roles_count (roles con el permiso activo).
export type AdminPermissionDetail = AdminPermission & {
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
  roles_count: number
  users_impacted_count: number
}

// ---- Actividad de permiso (GET /api/admin/permissions/{id}/activity) ----
// Mismo shape que RoleActivityEvent/UserActivityEvent -- tipo separado (no
// alias) por el mismo criterio de trazabilidad por dominio ya aplicado a
// esos dos.
export type PermissionActivityEventType = 'PERMISSION_ASSIGNED' | 'PERMISSION_REVOKED'

export type PermissionActivityEvent = {
  event_type: PermissionActivityEventType
  description: string
  actor: AdminActorRef | null
  created_at: string
}

// GET /api/admin/permissions/matrix-by-module?module=<code> -- sub-vista
// "Por Módulo" de la Matriz de Permisos. `assignments` mapea
// permission_id (como string, llave de objeto JSON) -> role_ids con ese
// permiso activo.
export type PermissionMatrixByModule = {
  module: string
  permissions: AdminPermission[]
  roles: AdminRole[]
  assignments: Record<string, number[]>
}

// Solo GET /api/admin/roles/{id} (show) trae el árbol de `permissions` --
// index/store no lo incluyen (ver contrato del lote). risk_level ya no es
// exclusivo de show (ver AdminRole).
export type AdminRoleDetail = AdminRole & {
  permissions: AdminPermission[]
}

// El backend SIEMPRE fuerza is_system=false/is_editable=true/
// tenant_organization_id=<tenant del actor> en store() -- no hay forma de
// mandar esos campos, así que no aparecen en este payload.
export type CreateRolePayload = {
  code: string
  name: string
  description?: string
  priority_level?: number
}

export type UpdateRolePayload = {
  name?: string
  description?: string
  priority_level?: number
}

export type AssignRolePayload = {
  user_id: number
  expires_at?: string
}

export type AssignPermissionPayload = {
  role_id: number
  expires_at?: string
}

// ---- Solicitudes de invitación (/api/admin/invitation-requests) ----------
// Cola de solicitudes públicas (InvitationRequestController) revisadas por
// un ADMINISTRADOR con `users.create` -- reemplaza el registro público
// eliminado (CU-006.1 modificado). Shape espejo de InvitationRequest::
// $casts + columnas fillable (backend/app/Models/InvitationRequest.php) --
// no lleva tenant_organization_id, es una cola PRE-tenant.

export type InvitationRequestStatus = 'PENDING' | 'APPROVED' | 'REJECTED'

export type AdminInvitationRequest = {
  id: number
  uuid: string
  first_name: string
  middle_name: string | null
  last_name: string
  second_last_name: string | null
  document_type: string
  document_number: string
  email: string
  phone: string | null
  status: InvitationRequestStatus
  created_at: string
  reviewed_by: number | null
  reviewed_at: string | null
  rejection_reason: string | null
  resulting_user_id: number | null
}

export type ApproveInvitationRequestPayload = {
  role_ids: number[]
  organization_id?: number
}

export type RejectInvitationRequestPayload = {
  reason?: string
}

// ---- Actividad de rol (GET /api/admin/roles/{id}/activity) --------------
// Figma "Detalle de Rol", lote 4. Ver docblock de RoleController::
// activity() -- limitación conocida: el filtro por rol depende de que
// `metadata.role_id`/`metadata.target_role_id` estén presentes en el
// evento, no de una columna dedicada.
export type RoleActivityEventType =
  | 'ROLE_CREATED'
  | 'ROLE_UPDATED'
  | 'ROLE_DELETED'
  | 'ROLE_ACTIVATED'
  | 'ROLE_DEACTIVATED'
  | 'ROLE_ASSIGNED'
  | 'PERMISSION_ASSIGNED'

export type RoleActivityEvent = {
  event_type: RoleActivityEventType
  description: string
  actor: AdminActorRef | null
  created_at: string
}

// GET /api/admin/wastes/{waste}/activity -- spec 006, FR-013: del lado del
// Generador, un evento hecho por un Gestor que evalúa por intermediario llega
// con `actor: null` y `actor_organization` = el Subgestor (no se identifica
// al Gestor ni a su usuario).
export type WasteActivityEvent = RoleActivityEvent & {
  actor_organization?: { id: number; legal_name: string } | null
}

// ---- Actividad de usuario (GET /api/admin/users/{id}/activity) ----------
// Cierre de brecha con Figma (lote 2026-07-14). Mismo shape EXACTO que
// RoleActivityEvent (ver UserManagementController::activity()) -- se
// mantiene como un tipo separado (no un alias) porque el conjunto de
// `event_type` es semánticamente distinto (eventos de usuario, no de rol) y
// el proyecto ya prefiere tipos con trazabilidad propia por dominio.
export type UserActivityEventType =
  | 'USER_CREATED_BY_ADMIN'
  | 'USER_INVITED'
  | 'INVITATION_RESENT'
  | 'INVITATION_ACCEPTED'
  | 'USER_UPDATED_BY_ADMIN'
  | 'USER_ACTIVATED'
  | 'USER_DEACTIVATED'
  | 'ROLE_ASSIGNED'
  | 'ROLE_REVOKED'
  | 'PASSWORD_RESET_BY_ADMIN'

export type UserActivityEvent = {
  event_type: UserActivityEventType
  description: string
  actor: AdminActorRef | null
  created_at: string
}

// ---- Corrientes Y/A (/api/admin/waste-streams) --------------------------
// Primer módulo real del dominio Residuos (distinto de RBAC/Administración).
// Catálogo GLOBAL (tenant_organization_id NULL para lo sembrado, o el tenant
// del actor si lo creó vía API) editable por ADMINISTRADOR -- a diferencia
// de AdminPermission (solo lectura), aquí sí hay create/update/activate/
// deactivate/import reales (ver WasteStreamController).
//
// Excluido a propósito (investigación normativa, plan aprobado): sin
// peligrosidad/estado físico -- van en el futuro RESIDUO, no en la
// corriente. `name` es TEXT en BD (no VARCHAR(255)), 8 de las 179 filas
// reales del catálogo Basilea exceden 255 caracteres -- nunca validar
// maxLength en el form.
export type WasteStreamTipo = 'Y' | 'A'

// index()/show() devuelven `created_by`/`updated_by` (columnas nativas
// created_by/updated_by, ints) SIEMPRE -- pero solo show() los REEMPLAZA con
// la relación cargada {id, username} (ver WasteStreamController::show()).
// Mismo criterio ya aplicado a AdminRole/AdminPermission: quedan opcionales
// aquí y solo se leen como AdminActorRef en AdminWasteStreamDetail (show()).
export type AdminWasteStream = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  code: string
  name: string
  description: string | null
  tipo: WasteStreamTipo
  requires_manifest: boolean
  requires_special_transport: boolean
  is_system: boolean
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  created_by?: AdminActorRef | null
  updated_by?: AdminActorRef | null
}

// GET /api/admin/waste-streams/{id} -- created_by/updated_by SIEMPRE
// presentes como {id, username} | null (relación cargada explícitamente).
export type AdminWasteStreamDetail = AdminWasteStream & {
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
}

// POST /api/admin/waste-streams -- el backend SIEMPRE fija
// tenant_organization_id/is_system/is_active/created_by/updated_by
// server-side (nunca aceptados del cliente). `tipo` es INMUTABLE tras crear
// -- solo existe en el payload de creación, nunca en UpdateWasteStreamPayload.
export type CreateWasteStreamPayload = {
  code: string
  name: string
  tipo: WasteStreamTipo
  description?: string
  requires_manifest?: boolean
  requires_special_transport?: boolean
}

// PUT /api/admin/waste-streams/{id} -- sin `tipo` (inmutable, ver
// WasteStreamController::update()). `code` se acepta en el payload pero el
// backend rechaza (422) el cambio si is_system=true -- la UI deshabilita el
// campo en ese caso en vez de esperar el 422, pero el guard real vive en el
// backend.
export type UpdateWasteStreamPayload = {
  code?: string
  name?: string
  description?: string | null
  requires_manifest?: boolean
  requires_special_transport?: boolean
}

// ---- Códigos UN (/api/admin/un-codes) ------------------------------------
// Catálogo de transporte de mercancías peligrosas, independiente de
// waste_streams (sin FK ni relación 1:1 en este lote -- ver plan aprobado y
// UnCodeController). Mismo criterio de permisos/tenant-scoping que
// WasteStream.
export type AdminUnCode = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  code: string
  name: string
  hazard_class: string | null
  packing_group: string | null
  is_system: boolean
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  created_by?: AdminActorRef | null
  updated_by?: AdminActorRef | null
}

export type AdminUnCodeDetail = AdminUnCode & {
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
}

export type CreateUnCodePayload = {
  code: string
  name: string
  hazard_class?: string
  packing_group?: string
}

export type UpdateUnCodePayload = {
  code?: string
  name?: string
  hazard_class?: string | null
  packing_group?: string | null
}

// ---- Catálogos Maestros: geografía en cascada (D-P01) ---------------------
// Batch 1/3 de Catálogos Maestros (backend cerrado, 432 tests Pest en
// verde). Los 4 catálogos geográficos son de SOLO LECTURA desde la UI/API
// -- sin create/update, solo index/show/activate/deactivate (ver
// CountryController/DepartmentController/MunicipalityController/
// LocalityController). Gateados por `geography.read`/`geography.manage`.

export type AdminCountry = {
  id: number
  uuid: string
  iso_code: string
  name: string
  is_active: boolean
  created_at: string
  updated_at: string
}

// `dane_code` nullable -- ver migración create_departments_table (D-P01).
export type AdminDepartment = {
  id: number
  uuid: string
  country_id: number
  dane_code: string | null
  name: string
  is_active: boolean
  created_at: string
  updated_at: string
}

export type AdminMunicipality = {
  id: number
  uuid: string
  department_id: number
  codigo_dane: string | null
  name: string
  is_active: boolean
  created_at: string
  updated_at: string
}

// Solo Bogotá D.C. tiene localidades pobladas hoy (ver LocalitySeeder) --
// el catálogo/filtro sigue siendo genérico por `municipality_id`, no
// hardcodeado a Bogotá.
//
// `code` (columna real -- ver migración `2026_07_14_000006_create_localities_table`
// y `App\Models\Locality`, NO reflejada en el esquema-bd DRAFT, que quedó
// desactualizado en este punto): string sin cero a la izquierda ("1".."20",
// ver `LocalitySeeder`/`data_localities.json`), NULLABLE en la columna.
// Consumido por "Programación por Localidad" (mapa de Bogotá) para mapear
// contra `LocCodigo` del GeoJSON oficial ("01".."20", CON cero a la
// izquierda) -- comparar siempre por `Number(code) === Number(LocCodigo)`,
// nunca por string ni por nombre (tildes/mayúsculas inconsistentes entre
// fuentes).
export type AdminLocality = {
  id: number
  uuid: string
  municipality_id: number
  code: string | null
  name: string
  is_active: boolean
  created_at: string
  updated_at: string
}

// ---- Tipos de Sede (/api/admin/branch-types) -------------------------------
// Batch 1/3 de Catálogos Maestros -- a diferencia de los 4 catálogos
// geográficos hermanos de arriba, `branch_types` SÍ tiene CRUD completo
// (ver BranchTypeController). Catálogo 100% global -- sin
// tenant_organization_id/created_by/updated_by (branch_types no tiene esas
// columnas, ver migración create_branch_types_table). Gateado por
// `branch_types.read`/`branch_types.manage`.
export type AdminBranchType = {
  id: number
  uuid: string
  code: string
  name: string
  category: string
  is_logistics: boolean
  is_storage: boolean
  is_treatment: boolean
  is_dispatch: boolean
  sort_order: number
  is_active: boolean
  created_at: string
  updated_at: string
}

// POST /api/admin/branch-types -- ver BranchTypeController::store(). Los 4
// flags son `sometimes` en el backend (opcionales, default false vía
// columna DB) -- se mandan siempre desde el form de todos modos, mismo
// criterio que requiresManifest/requiresSpecialTransport en
// CreateWasteStreamPayload.
export type CreateBranchTypePayload = {
  code: string
  name: string
  category: string
  is_logistics?: boolean
  is_storage?: boolean
  is_treatment?: boolean
  is_dispatch?: boolean
  sort_order?: number
}

// PUT /api/admin/branch-types/{id} -- todos los campos son `sometimes` en
// el backend (ver BranchTypeController::update()), incluido `code` (a
// diferencia de WasteStream, branch_types no tiene noción de is_system que
// bloquee el cambio de código).
export type UpdateBranchTypePayload = Partial<CreateBranchTypePayload>

// ---- Áreas Organizacionales (/api/admin/organizational-areas) -------------
// Batch 1/3 de Catálogos Maestros -- a diferencia de los 5 catálogos
// hermanos de este lote, NO es un catálogo global: `organization_id` es
// NOT NULL, cada fila pertenece a UNA organización concreta (ver
// OrganizationalAreaController). Jerárquico (`parent_area_id`,
// auto-referencial) con `responsible_person_id` (validado contra la misma
// organización) y `level` (enum fijo del backend, NO un catálogo editable
// -- ver `OrganizationalAreaController::LEVELS`).
export const ORGANIZATIONAL_AREA_LEVELS = ['Dirección', 'Gerencia', 'Coordinación'] as const

export type OrganizationalAreaLevel = (typeof ORGANIZATIONAL_AREA_LEVELS)[number]

export type AdminOrganizationalArea = {
  id: number
  uuid: string
  organization_id: number
  code: string
  name: string
  parent_area_id: number | null
  level: OrganizationalAreaLevel
  responsible_person_id: number | null
  is_active: boolean
  created_at: string
  updated_at: string
  /**
   * Cierre de brecha de UX (2026-07-18): eager-cargada por
   * `OrganizationalAreaController::index()` SOLO cuando el actor es
   * `isPlatformStaff()` y consulta SIN `organization_id` (la respuesta
   * mezcla filas de varias organizaciones) -- ausente/`undefined` en
   * cualquier otro caso (organization_id ya conocido por el propio filtro,
   * o actor de tenant normal). Ver columna "Organización" de
   * OrganizationalAreasListScreen.tsx.
   */
  organization?: { id: number; legal_name: string; tax_id: string }
}

// POST /api/admin/organizational-areas -- ver
// OrganizationalAreaController::store(). `organization_id` solo es
// aceptado (y obligatorio) si el actor es `isPlatformStaff()`; para
// cualquier otro actor el backend lo IGNORA y fuerza su propio
// `tenant_organization_id` -- se manda igual desde el cliente cuando el
// actor es staff de plataforma (nunca para el resto, ver
// OrganizationalAreasListScreen/CreateOrganizationalAreaForm).
export type CreateOrganizationalAreaPayload = {
  organization_id?: number
  code: string
  name: string
  parent_area_id?: number
  level: OrganizationalAreaLevel
  responsible_person_id?: number
}

// PUT /api/admin/organizational-areas/{id} -- todos los campos son
// `sometimes` en el backend (ver OrganizationalAreaController::update()),
// sin `organization_id` (inmutable tras crear, el backend ni lo acepta).
export type UpdateOrganizationalAreaPayload = {
  code?: string
  name?: string
  parent_area_id?: number | null
  level?: OrganizationalAreaLevel
  responsible_person_id?: number | null
}

// ---- Características de Peligrosidad (/api/admin/hazard-characteristics) --
// Batch 2/3 de Catálogos Maestros (RESPEL, backend cerrado -- 506 tests
// Pest en verde, ver HazardCharacteristicController). Catálogo 100% global
// -- SIN tenant_organization_id/created_by/updated_by (mismo criterio que
// AdminBranchType, `hazard_characteristics` no tiene esas columnas). `risk_level`
// es un entero 1-9 (mayor = más peligroso, ver esquema-bd item 14) -- la UI
// deriva una etiqueta cualitativa a partir de él (ver hazardRiskLevel.ts),
// NUNCA se persiste la etiqueta como texto.
export type AdminHazardCharacteristic = {
  id: number
  uuid: string
  code: string
  name: string
  risk_level: number
  description: string | null
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

// POST /api/admin/hazard-characteristics -- ver
// HazardCharacteristicController::store(). `risk_level` obligatorio
// (`required|integer|min:1|max:9` en el backend).
export type CreateHazardCharacteristicPayload = {
  code: string
  name: string
  risk_level: number
  description?: string
}

// PUT /api/admin/hazard-characteristics/{id} -- todos los campos
// `sometimes` en el backend (ver HazardCharacteristicController::update()).
export type UpdateHazardCharacteristicPayload = Partial<CreateHazardCharacteristicPayload>

// ---- Categoría de Residuo (/api/admin/waste-categories) -------------------
// Batch 2/3 de Catálogos Maestros (RESPEL, backend cerrado -- ver
// WasteCategoryController). Catálogo 100% global, mismo criterio SIN
// tenant_organization_id/created_by/updated_by que AdminHazardCharacteristic.
// Sin particularidades (D-R05: la activación por organización se difiere al
// futuro módulo Residuos, no se construye en este lote).
export type AdminWasteCategory = {
  id: number
  uuid: string
  code: string
  name: string
  description: string | null
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

export type CreateWasteCategoryPayload = {
  code: string
  name: string
  description?: string
}

export type UpdateWasteCategoryPayload = Partial<CreateWasteCategoryPayload>

// ---- Estado Físico (/api/admin/physical-states) ----------------------------
// Batch 2/3 de Catálogos Maestros (RESPEL, backend cerrado -- ver
// PhysicalStateController). Catálogo 100% global, el más simple de los 3
// (sin `description`, ver migración create_physical_states_table).
export type AdminPhysicalState = {
  id: number
  uuid: string
  code: string
  name: string
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

export type CreatePhysicalStatePayload = {
  code: string
  name: string
}

export type UpdatePhysicalStatePayload = Partial<CreatePhysicalStatePayload>

// ---- Tipos de Embalaje (/api/admin/packaging-types) -----------------------
// Batch 3/3 (último) de Catálogos Maestros (backend cerrado -- 581 tests
// Pest en verde, ver PackagingTypeController). Catálogo 100% global, mismo
// criterio SIN tenant_organization_id/created_by/updated_by que
// AdminHazardCharacteristic/AdminPhysicalState -- el más simple de los 3
// catálogos de este lote (solo code/name, sin description, ver migración
// create_packaging_types_table). Datos REALES confirmados (29 valores, ver
// PackagingTypeSeeder) -- a diferencia de los dos catálogos hermanos de
// abajo, que son PROVISIONALES.
export type AdminPackagingType = {
  id: number
  uuid: string
  code: string
  name: string
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

export type CreatePackagingTypePayload = {
  code: string
  name: string
}

export type UpdatePackagingTypePayload = Partial<CreatePackagingTypePayload>

// ---- Estados del Embalaje (/api/admin/packaging-conditions) ---------------
// Batch 3/3 (último) de Catálogos Maestros -- mismo patrón EXACTO que
// AdminPackagingType (catálogo 100% global, CRUD completo, ver
// PackagingConditionController). AVISO -- PROVISIONAL: los 3 valores
// sembrados (BUENO/REGULAR/DETERIORADO) NO tienen fuente de negocio
// (RN-XXX) confirmada, solo vienen del mockup de Figma (ver AVISO en
// PackagingConditionSeeder.php) -- la UI debe mostrar esto explícitamente
// (ver ProvisionalDataNotice). `risk_level` es un entero 1-9 NULLABLE
// (mayor = más peligroso, mismo criterio que
// AdminHazardCharacteristic.risk_level) -- a diferencia de ese catálogo,
// aquí SÍ puede venir `null` (validación backend `nullable`), la UI debe
// contemplar ese caso al derivar la etiqueta cualitativa (ver
// hazardRiskLevel.ts, reutilizado tal cual).
export type AdminPackagingCondition = {
  id: number
  uuid: string
  code: string
  name: string
  risk_level: number | null
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

export type CreatePackagingConditionPayload = {
  code: string
  name: string
  risk_level?: number | null
}

export type UpdatePackagingConditionPayload = Partial<CreatePackagingConditionPayload>

// ---- Tipos de Vehículo (/api/admin/vehicle-types) --------------------------
// Batch 3/3 (último) de Catálogos Maestros -- mismo patrón EXACTO que
// AdminPackagingType (catálogo 100% global, CRUD completo, ver
// VehicleTypeController). AVISO -- PROVISIONAL: los 4 valores sembrados
// (CAM/TRACTO/FURGON/CISTERNA) NO tienen fuente de negocio confirmada,
// solo vienen del mockup de Figma (ver AVISO en VehicleTypeSeeder.php) --
// la UI debe mostrar esto explícitamente (ver ProvisionalDataNotice).
// `category` es VARCHAR NULL de texto libre, sin valores sembrados hoy (ver
// docblock del seeder) -- NO es un catálogo editable ni un enum fijo, se
// edita como texto simple (mismo criterio que AdminBranchType.category, que
// sí es obligatorio -- aquí es opcional). Tabla de referencia AISLADA -- NO
// toca `vehicles.vehicle_type` (esquema-bd), el módulo Vehículos no está
// construido todavía.
export type AdminVehicleType = {
  id: number
  uuid: string
  code: string
  name: string
  category: string | null
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

export type CreateVehicleTypePayload = {
  code: string
  name: string
  category?: string
}

export type UpdateVehicleTypePayload = Partial<CreateVehicleTypePayload>

// ---- Organizaciones (/api/admin/organizations) -----------------------------
// Plan "CRUD de Organizaciones vs. Figma (solo Organizaciones)" -- pantalla
// EXCLUSIVA de platform staff (ver OrganizationController, gate
// `$request->user()->isPlatformStaff()`, NO una Policy de modelo). Shape
// espejo EXACTO de `organizations` + lo que `transformOrganization()`
// agrega/quita (ver docblock del controller) -- no inventar campos que la
// API no documenta.

// Filas de organization_statuses tal como vienen SIEMPRE eager-cargadas
// (relación `status`, ver `->with(['status', ...])` en index() Y show() --
// a diferencia de AdminRole/AdminPermission, aquí NO es exclusivo de
// show()). Shape completo de la tabla (columnas reales, ver esquema-bd).
export type AdminOrganizationStatus = {
  id: number
  code: string
  name: string
  description: string | null
  sort_order: number
  is_initial: boolean
  is_final: boolean
  allows_operation: boolean
  requires_document_validation: boolean
  requires_commercial_approval: boolean
  is_suspended: boolean
  color_hex: string | null
  icon: string | null
  is_active: boolean
}

// Catálogo "Tipo de Organización" -- GET /api/admin/business-roles. Cierre
// del gap declarado en BUSINESS_ROLES_FALLBACK (organizationCatalogs.ts,
// eliminado ahora que el endpoint real existe, 2026-07-15). Mismo gate
// `isPlatformStaff()` que el resto de OrganizationController, sin Policy de
// modelo -- ordenado por `sort_order` en el backend. `description` nullable
// (mismo criterio que el resto de catálogos de este archivo, p. ej.
// AdminHazardCharacteristic.description).
export type AdminBusinessRole = {
  id: number
  code: string
  name: string
  description: string | null
  sort_order: number
  is_active: boolean
  // Fase 2 (2026-08-15): identifica al tipo que trata residuos, para aplicarle
  // la marca operativo/referencia sin asumir un código concreto.
  can_treat_waste: boolean
}

// GET /api/admin/organization-statuses -- cierre del gap declarado en
// ORGANIZATION_STATUSES_FALLBACK (organizationCatalogs.ts, eliminado ahora
// que el endpoint real existe, 2026-07-15). Subconjunto DELIBERADO de
// AdminOrganizationStatus (arriba): ese tipo espeja la fila COMPLETA que
// SIEMPRE viaja eager-cargada en `organizations.status` (index()/show()) --
// este tipo espeja SOLO lo que el endpoint de catálogo realmente devuelve
// (sin description/is_initial/is_final/allows_operation/
// requires_document_validation/requires_commercial_approval/is_suspended/
// icon). No se reutiliza AdminOrganizationStatus tal cual para no declarar
// campos que esta respuesta nunca trae.
export type AdminOrganizationStatusOption = {
  id: number
  code: string
  name: string
  color_hex: string | null
  sort_order: number
  is_active: boolean
}

// KPIs del listado (`kpis` en la respuesta de index(), fuera del bloque de
// paginación) -- un conteo por cada una de las 5 filas REALES de
// organization_statuses, en su `sort_order`, ver
// OrganizationController::statusKpis().
export type OrganizationKpi = {
  code: string
  name: string
  color_hex: string | null
  count: number
}

// "Ciudad Principal" (Figma) -- derivada de la sede activa de MENOR id
// (`Organization::primaryBranch()`, un `hasOne::ofMany()`, NO una columna
// propia de `organizations`) -- `null` si la organización no tiene ninguna
// sede activa. Mostrar SIEMPRE marcado como dato de la sede principal, no
// como un campo propio de la organización (ver plan del lote).
export type OrganizationPrimaryBranch = {
  municipality: AdminMunicipality | null
  department: AdminDepartment | null
} | null

// Shape de una fila de index() Y de show() -- ambos pasan por
// `transformOrganization()` (ver controller), que siempre agrega
// `type`/`primary_branch` y siempre elimina el árbol `business_roles`
// crudo. `created_by`/`updated_by` son las columnas FK NATIVAS de
// `organizations` (enteras) en AMBAS respuestas -- `show()` es el único
// endpoint que las SOBREESCRIBE con `{id, username}` (ver
// AdminOrganizationDetail.created_by más abajo, y el docblock de
// `show()` sobre por qué solo created_by, nunca updated_by, se resuelve
// así hoy).
export type AdminOrganization = {
  id: number
  uuid: string
  legal_name: string
  trade_name: string | null
  tax_id: string
  tax_id_type: string
  email: string | null
  phone: string | null
  website: string | null
  organization_status_id: number
  registration_date: string
  is_active: boolean
  is_platform_tenant: boolean
  observations: string | null
  created_at: string
  created_by: number | null
  updated_at: string | null
  updated_by: number | null
  economic_activity_code: string | null
  economic_activity_name: string | null
  environmental_authority: string | null
  environmental_registration: string | null
  billing_email: string | null
  support_email: string | null
  timezone: string
  country_code: string
  currency_code: string
  company_size: string | null
  employee_count: number | null
  customer_since: string | null
  // Opcional (2026-11-02): NULL = sin especificar.
  risk_level: RiskLevel | null
  custom_fields_enabled: boolean
  storage_quota_gb: number | string | null
  contract_expiration_date: string | null
  parent_organization_id: number | null
  status: AdminOrganizationStatus
  // Nombres de business_roles ACTIVOS (`organization_business_roles.
  // is_active=true`), NO sus ids -- ver AVISO de gap en
  // organizationCatalogs.ts sobre por qué el frontend no puede resolver
  // estos nombres de vuelta a un id sin un endpoint de catálogo nuevo.
  type: string[]
  // `id` (business_roles.id) del tipo de negocio PRIMARIO activo, o `null`
  // si la organización no tiene ninguno activo (2026-09-28). A diferencia de
  // `type` (nombres), este SÍ es un id -- se matchea contra el catálogo de
  // `fetchBusinessRoles()` para saber cuál checkbox marcar como "Principal"
  // en OrganizationDetailScreen.tsx. Viaja en index() Y show() (ambos pasan
  // por `transformOrganization()`, mismo criterio que `type`/`primary_branch`
  // arriba).
  primary_business_role_id: number | null
  // `true` = Gestor OPERATIVO (evalúa dentro de EcoLink), `false` = DE
  // REFERENCIA (maneja todo en su propia plataforma, sin usuarios aquí),
  // `null` = no trata residuos, así que la marca no aplica y la UI no ofrece
  // el interruptor.
  //
  // Desde 2026-08-18 viaja también en `index()` (antes solo en el detalle),
  // para poder distinguir un Gestor de referencia desde el listado sin entrar.
  gestor_operates_in_platform: boolean | null
  // Spec 015 (US5, contracts §3): tolerancia de descargue (0-100, `null` = sin
  // configurar, se aplica 0 %) del rol que trata residuos y del rol SUBGESTOR.
  // Opcionales: respuestas anteriores a la 015.
  gestor_unload_tolerance_percent?: string | number | null
  subgestor_unload_tolerance_percent?: string | number | null
  primary_branch: OrganizationPrimaryBranch
}

// Fila de GET /api/admin/organizations -- `index()` trae los MISMOS 3
// conteos que `show()`, con el mismo criterio (ver
// `OrganizationController::summaryCounts()`).
export type AdminOrganizationListItem = AdminOrganization & {
  branches_count: number
  contacts_count: number
  users_count: number
}

// GET /api/admin/organizations/{id} -- ver OrganizationController::show().
// `branches_count`/`contacts_count`/`users_count` también viajan en el
// listado (`AdminOrganizationListItem`).
// `contacts_count` (antes `people_count`) -- renombrado junto con el pivote
// N:N `organization_contacts` (D-P02/L-08, plan "CRUD de Sedes + Contactos"):
// ahora cuenta vínculos ACTIVOS del pivote, no filas de `people` con
// `organization_id` directo (ver docblock de `OrganizationController::show()`).
export type AdminOrganizationDetail = Omit<AdminOrganization, 'created_by'> & {
  created_by: AdminActorRef | null
  branches_count: number
  contacts_count: number
  users_count: number
  // Los dos requisitos que le faltan al checklist de alta de un Gestor DE
  // REFERENCIA (2026-08-18), además de la sede que ya cubre `branches_count`:
  // sin tratamiento no hay qué asignarle a un residuo, y sin Subgestor
  // vinculado no hay quién registre la evaluación por delegación. Cuentan solo
  // lo ACTIVO -- un vínculo revocado deja el alta incompleta otra vez.
  branch_treatments_count: number
  linked_subgestores_count: number
}

// GET /api/admin/organizations/{id}/branches (tab "Sedes") -- modelo Branch
// real (ver backend/app/Models/Branch.php) + `branchType` eager-cargada
// (serializada como `branch_type` por Eloquent, snake_case de la relación).
// Solo lectura -- sin create/update en este lote (fuera de alcance).
export type OrganizationBranch = {
  id: number
  uuid: string
  organization_id: number
  branch_type_id: number | null
  code: string | null
  name: string
  status: string | null
  address: string | null
  phone: string | null
  email: string | null
  environmental_license: string | null
  license_expiration_date: string | null
  // Punto 11 del lote de correcciones (2026-08-09) -- `operational_capacity`
  // (columna única sin unidad) se reemplazó por 3 columnas reales
  // `DECIMAL(12,2) NULL`, una por unidad -- ver migración
  // `2026_08_09_000001_split_branches_operational_capacity_by_unit.php`.
  operational_capacity_kg: number | string | null
  operational_capacity_liters: number | string | null
  operational_capacity_m3: number | string | null
  is_active: boolean
  // Sucursal principal de la organización (decisión del usuario, 2026-11-02):
  // exactamente una por organización con sedes activas, ver
  // `BranchPrimaryService` en el backend.
  is_primary: boolean
  created_at: string
  branch_type: AdminBranchType | null
}

// GET /api/admin/organizations/{id}/contacts (tab "Contactos" de
// Organización) y GET /api/admin/branches/{id}/contacts (tab "Contactos" de
// Sede) -- plan "CRUD de Sedes + Contactos" (D-P02/L-08). Reemplaza el viejo
// `OrganizationContact` (solo lectura sobre `people.organization_id` 1:1,
// ruta `.../people`) -- ahora es un `Person` completo + `has_user_account`
// derivado + los atributos del VÍNCULO (`organization_contacts`) aplanados
// en la misma fila (ver `OrganizationController::contacts()`/
// `BranchController::contacts()`). Los dos endpoints devuelven un shape
// LIGERAMENTE distinto (`branch_id`/`start_date`/`link_is_active` solo en el
// de Organización; `organization_id` solo en el de Sede, ya redundante ahí
// porque la sede ya acota la organización) -- documentado campo por campo
// abajo, nunca asumido presente fuera de su endpoint de origen.
export type AdminOrganizationContact = {
  id: number
  uuid: string
  document_type: string
  document_number: string
  first_name: string
  middle_name: string | null
  last_name: string
  second_last_name: string | null
  full_name: string
  email: string | null
  phone: string | null
  is_active: boolean
  created_at: string
  has_user_account: boolean
  // Atributos del vínculo `organization_contacts` (pivote), aplanados en
  // AMBOS endpoints.
  organization_contact_id: number
  position_title: string | null
  relationship_type: string | null
  is_primary: boolean
  // Solo en `OrganizationController::contacts()` (tab Contactos de
  // Organización) -- el tab de Sede omite estos 3 porque la sede ya acota el
  // vínculo (branch_id es la sede misma, siempre activo por construcción del
  // query `wherePivot('is_active', true)`).
  branch_id?: number | null
  start_date?: string | null
  link_is_active?: boolean
  // Solo en `BranchController::contacts()` (tab Contactos de Sede) --
  // redundante en el tab de Organización (ya se sabe qué organización es).
  organization_id?: number
}

// Fila cruda de `organization_contacts` (el pivote CON IDENTIDAD PROPIA,
// mismo patrón que `OrganizationBusinessRole`) -- shape devuelto por
// `storeContact()`/`updateContact()`/`revokeContact()`, DISTINTO del `Person`
// aplanado de `AdminOrganizationContact` de arriba (esos endpoints no
// recargan la relación `contact`, devuelven el modelo del vínculo tal cual).
export type OrganizationContactLink = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  contact_id: number
  organization_id: number
  branch_id: number | null
  position_title: string | null
  relationship_type: string | null
  is_primary: boolean
  start_date: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  created_by: number | null
  updated_by: number | null
}

// POST /api/admin/organizations/{id}/contacts -- ver
// OrganizationController::storeContact(). O BIEN `existing_contact_id`
// (vincula una Person YA conocida por el tenant del actor, ver
// `searchContacts()`) O BIEN los campos de una persona nueva
// (`document_type`/`document_number`/`first_name`/`last_name` requeridos si
// no viene `existing_contact_id`, validación `required_without` en el
// backend -- no se puede expresar ambos casos con un solo tipo TS
// discriminado sin duplicar el shape, se deja como unión de opcionales y el
// formulario decide cuál rama llenar).
export type CreateOrganizationContactPayload = {
  existing_contact_id?: number
  document_type?: string
  document_number?: string
  first_name?: string
  last_name?: string
  email?: string
  phone?: string
  branch_id?: number
  position_title?: string
  relationship_type?: OrganizationContactRelationshipType
  is_primary?: boolean
}

export type OrganizationContactRelationshipType = 'Empleado' | 'Consultor' | 'Externo'

// PUT /api/admin/organizations/{id}/contacts/{organizationContactId} -- ver
// OrganizationController::updateContact(). Edita SOLO el vínculo, NUNCA los
// datos de la Person (esos viven en su propio CRUD, fuera de alcance de este
// lote).
export type UpdateOrganizationContactPayload = {
  branch_id?: number | null
  position_title?: string | null
  relationship_type?: OrganizationContactRelationshipType | null
  is_primary?: boolean
}

// GET /api/admin/organizations/contacts/search?q=...&per_page=... -- selector
// "Vincular Contacto Existente". Acotado al tenant del actor (o global si
// platform staff, ver OrganizationController::searchContacts()) -- SIEMPRE
// usar este endpoint para poblar el combo, nunca dejar que el usuario
// escriba un id a mano (el backend rechaza con 422 cualquier
// `existing_contact_id` fuera de este universo, salvo platform staff).
export type ContactSearchResult = {
  id: number
  first_name: string
  last_name: string
  document_number: string
  email: string | null
  // Cargo del contacto (texto libre, puede ser `null`) -- se muestra en el
  // combo de `ContactSearchSelect` para que el usuario pueda distinguir,
  // p.ej., quién tiene el cargo "Conductor" al registrar Personal de
  // Transporte (ver CreateTransportPersonnelForm.tsx). Gap de UX detectado
  // 2026-07-19, no una feature nueva de alcance abierto.
  position_title: string | null
}

// GET /api/admin/organizations/search?q=...&exclude_id=... -- selector
// "Organización Matriz" del form de creación/edición (`parent_organization_
// id`). Solo 3 columnas (ver OrganizationController::search()).
export type OrganizationSearchResult = {
  id: number
  legal_name: string
  tax_id: string
  // Roles de negocio ACTIVOS de la organización (2026-08-14) -- los necesita
  // quien elige una organización en un formulario para saber qué campos
  // aplican (ver `branchFieldVisibility.ts`). Opcional: solo lo devuelve
  // `OrganizationController::search()`, no otros endpoints que reusan
  // este shape.
  business_roles?: { id: number; code: string }[]
}

// POST/PUT /api/admin/organizations -- ver OrganizationController::
// validationRules(). `tax_id`/`tax_id_type` NO están aquí: solo existen en
// CreateOrganizationPayload (inmutables tras crear, el backend ni siquiera
// los valida en update(), ver docblock de `update()`).
export type OrganizationFormFields = {
  legal_name: string
  trade_name?: string
  company_size?: string
  employee_count?: number
  parent_organization_id?: number
  customer_since?: string
  economic_activity_code?: string
  economic_activity_name?: string
  email?: string
  billing_email?: string
  support_email?: string
  phone?: string
  website?: string
  environmental_authority?: string
  environmental_registration?: string
  // `null` lo vacía al editar; ausente al crear = sin especificar.
  risk_level?: RiskLevel | null
  contract_expiration_date?: string
  organization_status_id: number
  timezone: string
  country_code: string
  currency_code: string
  storage_quota_gb?: number
  is_active?: boolean
  custom_fields_enabled?: boolean
  observations?: string
  business_role_ids?: number[]
}

// `gestor_operates_in_platform` vive AQUÍ y no en `OrganizationFormFields`
// justamente porque `update()` no lo acepta: cambiar la marca sobre una
// organización ya existente es exclusivo del endpoint dedicado
// (`setOrganizationGestorOperatingMode`), que deja su propio evento de
// auditoría. Omitirlo deja el DEFAULT del backend (operativo).
export type CreateOrganizationPayload = OrganizationFormFields & {
  tax_id: string
  tax_id_type: string
  gestor_operates_in_platform?: boolean
}

// Al editar, los campos opcionales aceptan `null` para VACIARLOS (el backend
// los valida `nullable`); omitirlos deja el valor guardado como está.
type ClearableOrganizationField = Exclude<
  {
    [K in keyof OrganizationFormFields]-?: undefined extends OrganizationFormFields[K] ? K : never
  }[keyof OrganizationFormFields],
  'is_active' | 'custom_fields_enabled' | 'business_role_ids'
>

export type UpdateOrganizationPayload = Omit<OrganizationFormFields, ClearableOrganizationField> & {
  [K in ClearableOrganizationField]?: OrganizationFormFields[K] | null
}

// ---- Sedes (/api/admin/branches) -------------------------------------------
// Plan "CRUD de Sedes (Branches) + Contactos" -- acceso DUAL (a diferencia de
// Organizaciones, exclusiva de platform staff): platform staff gestiona
// TODAS las sedes de TODAS las organizaciones; un admin de tenant (permisos
// `branches.*`) solo las de la suya (ver `BranchController`/`BranchPolicy`).
// `status` (3 valores, ACTIVE/INACTIVE/SUSPENDED) es el badge de color de la
// UI -- INDEPENDIENTE de `is_active` (el botón Activar/Inactivar), no
// confundir los dos (ver docblock de `BranchController::activate()`).
export type BranchStatus = 'ACTIVE' | 'INACTIVE' | 'SUSPENDED'

// Shape base de `Branch` -- devuelto TAL CUAL (sin relaciones) por
// `index()`/`activate()`/`deactivate()`. `store()`/`update()` en cambio
// SIEMPRE recargan `organization:id,legal_name` y `branchType`
// (`$branch->fresh(['organization:id,legal_name', 'branchType'])`) -- esos 2
// campos quedan opcionales aquí, presentes SOLO en esas 2 respuestas (nunca
// asumidos en index()/activate()/deactivate(), mismo criterio ya
// documentado para `AdminRole.users_count`/`AdminPermission.roles_count`).
//
// AVISO -- gap declarado explícitamente (no reinterpretado en silencio):
// `index()` NO eager-carga `organization`/`branchType`/geografía por fila
// (solo `withCount('users')`, ver docblock de `BranchController::index()`) --
// las columnas "Organización"/"Ciudad" de `BranchesListScreen.tsx` muestran
// "—" a propósito, mismo criterio ya aplicado a
// `branches_count`/`contacts_count`/`users_count` en
// `OrganizationsListScreen.tsx`. Cerrar este gap requiere que el backend
// agregue esas relaciones a `index()` (fuera de alcance de este lote,
// señalado en el resumen entregado).
export type AdminBranch = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  organization_id: number
  branch_type_id: number
  code: string | null
  name: string
  status: BranchStatus
  country_id: number | null
  department_id: number | null
  municipality_id: number | null
  locality_id: number | null
  address: string | null
  phone: string | null
  email: string | null
  environmental_license: string | null
  license_expiration_date: string | null
  // Punto 11 del lote de correcciones (2026-08-09) -- ver mismo comentario
  // en `OrganizationBranch` arriba.
  operational_capacity_kg: number | string | null
  operational_capacity_liters: number | string | null
  operational_capacity_m3: number | string | null
  observations: string | null
  is_active: boolean
  // Ver mismo campo en `OrganizationBranch`.
  is_primary: boolean
  created_at: string
  updated_at: string
  created_by: number | null
  updated_by: number | null
  users_count?: number
  organization?: { id: number; legal_name: string }
  municipality?: { id: number; name: string }
  branch_type?: AdminBranchType | null
  // Spec 012b (contracts "GET /branches"): ubicación estándar, lat/lng solo
  // confirmadas. Las columnas crudas no se serializan (Branch::$hidden).
  location?: { status: 'NONE' | 'PENDING' | 'CONFIRMED'; latitude: number | null; longitude: number | null }
}

// GET /api/admin/branches/{id} -- ver BranchController::show(). A diferencia
// de `AdminBranch` (fila cruda de index()), aquí TODAS las relaciones vienen
// SIEMPRE eager-cargadas: `organization`/`branch_type`/geografía completa
// (país/departamento/municipio/localidad)/`created_by`/`updated_by`
// ({id, username})/`users_count`.
export type AdminBranchDetail = Omit<AdminBranch, 'organization' | 'branch_type' | 'created_by' | 'updated_by' | 'users_count'> & {
  // `business_role_codes`: tipos de negocio activos de la organización dueña,
  // para mostrar solo los campos que aplican (ver `branchFieldVisibility.ts`).
  organization: { id: number; legal_name: string; business_role_codes?: string[] }
  branch_type: AdminBranchType | null
  country: AdminCountry | null
  department: AdminDepartment | null
  municipality: AdminMunicipality | null
  locality: AdminLocality | null
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
  users_count: number
}

// KPIs del listado -- objeto PLANO (a diferencia de `OrganizationKpi[]`, que
// es un array por cada fila real de `organization_statuses`) -- 2 conteos
// fijos por `is_active` + total, ver `BranchController::statusKpis()`.
export type BranchKpis = {
  total: number
  active: number
  inactive: number
}

// POST /api/admin/branches -- ver BranchController::store()/
// validationRules(). `organization_id` SOLO se manda si el actor es
// `is_platform_staff` (REQUERIDO en ese caso, el backend lo exige con 422 si
// falta) -- para cualquier otro actor el backend lo IGNORA y fuerza su
// propia organización, el formulario ni siquiera muestra el campo (ver plan
// del lote).
export type CreateBranchPayload = {
  organization_id?: number
  branch_type_id: number
  code?: string
  name: string
  country_id?: number
  department_id?: number
  municipality_id?: number
  locality_id?: number
  address?: string
  phone?: string
  email?: string
  environmental_license?: string
  license_expiration_date?: string
  // Punto 11 del lote de correcciones (2026-08-09) -- ver mismo comentario
  // en `OrganizationBranch`/`AdminBranch` arriba.
  operational_capacity_kg?: number
  operational_capacity_liters?: number
  operational_capacity_m3?: number
  observations?: string
  is_active?: boolean
  // Spec 012b (contracts "POST /branches"): si viene, la sede nace CONFIRMED
  // con el creador; 422 `location.warnings` (FR-007) sin `acknowledge_warnings`.
  location?: { latitude: number; longitude: number; acknowledge_warnings?: boolean }
}

// PUT /api/admin/branches/{id} -- mismos campos que `CreateBranchPayload`
// MENOS `organization_id` (inmutable tras crear -- el backend ni siquiera lo
// valida en update(), lo descarta en silencio si viene en el payload).
// La cadena geográfica admite `null` para VACIAR un nivel: un campo ausente
// conserva el valor guardado (ver `BranchController::update()`).
// `is_primary` solo admite `true`: la principal no se desmarca, se marca otra
// (el backend responde 422 a un `false` sobre la principal).
export type UpdateBranchPayload = Omit<
  CreateBranchPayload,
  'organization_id' | 'location' | 'country_id' | 'department_id' | 'municipality_id' | 'locality_id'
> & {
  country_id?: number | null
  department_id?: number | null
  municipality_id?: number | null
  locality_id?: number | null
  is_primary?: true
}

// ---- Módulo standalone "Contactos" (/api/admin/contacts) ------------------
// Distinto de `AdminOrganizationContact`/`organization_contacts*` (esos
// siguen gestionando vínculos DENTRO del contexto de una organización/sede,
// sin tocar, ver `OrganizationContactsPanel.tsx`) -- este módulo es una
// vista propia de la `Person` con TODOS sus vínculos, y el ÚNICO lugar donde
// se editan los datos propios de `Person` (RN-189/D-P02, ver docblock de
// `ContactController` en el backend). Acceso DUAL: platform staff ve/
// gestiona TODOS los contactos; un admin de tenant (`contacts.read`) solo
// los que tengan al menos un vínculo ACTIVO con SU organización -- ya
// resuelto por el backend, el frontend solo refleja lo que la API devuelve.

// GET /api/admin/contacts -- fila de listado (`ContactController::index()`).
// Shape allowlist EXACTO (`Person::only([...])` + 2 campos derivados) -- sin
// uuid/created_at/full_name, esta fila NO los expone.
export type AdminContact = {
  id: number
  document_type: string
  document_number: string
  first_name: string
  last_name: string
  email: string | null
  phone: string | null
  has_user_account: boolean
  // Organizaciones de los vínculos ACTIVOS visibles para quien consulta (un
  // tenant admin solo ve la suya), sin repetir y por nombre -- ver
  // `ContactController::index()`.
  organizations: { id: number; legal_name: string }[]
  organizations_count: number
}

// Vínculo de la Persona con una organización (`organization_contacts`),
// aplanado con el nombre de la organización/sede -- ver
// `ContactController::show()`. `organization_links` YA viene acotado por el
// backend según quién pregunta (tenant admin: solo vínculos con su propia
// organización; platform staff: todos, activos e inactivos) -- el frontend
// nunca filtra este array de nuevo. De solo lectura -- editar cargo/sede/
// tipo de relación es exclusivo de `OrganizationContactsPanel.tsx`.
export type ContactOrganizationLink = {
  organization_contact_id: number
  organization_id: number
  organization_name: string | null
  branch_id: number | null
  branch_name: string | null
  position_title: string | null
  relationship_type: string | null
  is_primary: boolean
  is_active: boolean
  start_date: string | null
  created_at: string
}

// GET /api/admin/contacts/{id} -- ver `ContactController::show()`. Mismo
// allowlist de campos propios de `Person` que `AdminContact`, más
// `organization_links`.
export type AdminContactDetail = {
  id: number
  document_type: string
  document_number: string
  first_name: string
  last_name: string
  email: string | null
  phone: string | null
  has_user_account: boolean
  organization_links: ContactOrganizationLink[]
}

// PATCH /api/admin/contacts/{id} -- ver `ContactController::update()`. Todos
// `sometimes` en el backend. EXCLUSIVO de platform staff (403 si no --
// `hasPermission('contacts.update') && isPlatformStaff()`) -- la UI oculta
// el formulario editable por completo para cualquier otro actor, ver
// `ContactDetailScreen.tsx`.
export type UpdateContactPayload = {
  document_type?: string
  document_number?: string
  first_name?: string
  last_name?: string
  email?: string | null
  phone?: string | null
}

// ---- Import CSV (POST .../import, ambos recursos) ------------------------
// Shape idéntico devuelto por WasteStreamController::import()/
// UnCodeController::import() -- cada fila se procesa de forma independiente,
// nunca aborta el archivo completo por una fila inválida.
export type ImportRowError = {
  row: number
  message: string
}

export type ImportResult = {
  created: number
  updated: number
  errors: ImportRowError[]
}

// ---- Vehículos (/api/admin/vehicles) --------------------------------------
// CRUD de Vehículos (RN-VEH-001 a RN-VEH-008, CU-051.1/.2/.3/.4) -- mismo
// patrón EXACTO de acceso DUAL que `AdminBranch`: platform staff gestiona
// TODOS los vehículos de CUALQUIER organización; un admin de tenant (o un
// usuario con permiso `vehicles.read` sin ser platform staff) solo los de su
// propia organización (ver `VehicleController`/`VehiclePolicy`). SIN
// restricción de business_role para poseer vehículos -- desviación
// deliberada de RN-090 tal como está escrita hoy, ya confirmada por el
// usuario: cualquier organización puede registrar vehículos, el selector de
// Organización del formulario de creación NO filtra por tipo de
// organización.
//
// `operational_status` es una lista CERRADA de texto (no un catálogo FK) --
// 3 valores reales que el backend acepta como filtro
// (`VehicleController::OPERATIONAL_STATUSES`), aunque store()/activate()/
// deactivate() solo producen 'ACTIVE'/'OUT_OF_SERVICE' hoy (MAINTENANCE
// existe en el dominio de filtro pero ningún endpoint lo asigna todavía).
export type VehicleOperationalStatus = 'ACTIVE' | 'OUT_OF_SERVICE' | 'MAINTENANCE'

// Shape base de `Vehicle` -- devuelto por `index()` con
// `organization:id,legal_name`/`vehicleType:id,name` SIEMPRE eager-cargados
// (a diferencia de `AdminBranch.organization`/`.branch_type`, que index() de
// Sedes NO carga -- ver AVISO corregido en el docblock de
// `VehicleController::index()`, lección explícita de un bug reciente de
// Sedes). `activate()`/`deactivate()` en cambio devuelven el modelo base SIN
// esas 2 relaciones (`vehicle->fresh()` plano) -- quedan opcionales aquí,
// nunca asumidas presentes en esas 2 respuestas puntuales.
export type AdminVehicle = {
  id: number
  uuid: string
  organization_id: number
  branch_id: number | null
  code: string | null
  plate_number: string
  vin: string | null
  vehicle_type_id: number
  brand: string | null
  model: string | null
  manufacturing_year: number | null
  max_load_capacity: number | string | null
  capacity_unit: string
  // Spec 012 (FR-010, research R4): capacidad en m³, opcional.
  max_volume_m3?: number | string | null
  supports_hazmat: boolean
  has_gps: boolean
  operational_status: VehicleOperationalStatus
  soat_expiration_date: string | null
  technical_inspection_expiration: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  created_by: number | null
  updated_by: number | null
  organization?: { id: number; legal_name: string }
  vehicle_type?: { id: number; name: string }
}

// GET /api/admin/vehicles/{id} -- ver VehicleController::show(). A
// diferencia de `AdminVehicle` (fila de index()), aquí TODAS las relaciones
// vienen SIEMPRE eager-cargadas: `organization`/`branch`/`vehicleType`
// completo (no solo id/name)/`created_by`/`updated_by` ({id, username}).
export type AdminVehicleDetail = Omit<AdminVehicle, 'organization' | 'vehicle_type' | 'created_by' | 'updated_by'> & {
  organization: { id: number; legal_name: string }
  branch: { id: number; name: string } | null
  vehicle_type: AdminVehicleType
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
}

// KPIs del listado -- objeto PLANO por `is_active` (NO por
// `operational_status`), mismo criterio que `BranchKpis` pero con solo 3
// conteos (Sedes tiene 4, un estado más -- Vehículos no tiene equivalente a
// "Suspendida"), misma visibilidad que `index()` (ver
// `VehicleController::statusKpis()`).
export type VehicleKpis = {
  total: number
  active: number
  inactive: number
}

// POST /api/admin/vehicles -- ver VehicleController::store()/
// validationRules(). `organization_id` SOLO se manda si el actor es
// `is_platform_staff` (REQUERIDO en ese caso) -- para cualquier otro actor
// el backend lo IGNORA y fuerza su propia organización. `operational_status`/
// `is_active` NUNCA viajan aquí -- el backend los fuerza SIEMPRE a
// 'ACTIVE'/true en creación, sin importar lo que el cliente envíe (RN-VEH-005,
// hallazgo Medio ya corregido por especialista-seguridad 2026-07-16).
export type CreateVehiclePayload = {
  organization_id?: number
  branch_id?: number
  code?: string
  plate_number: string
  vin?: string
  vehicle_type_id: number
  brand?: string
  model?: string
  manufacturing_year?: number
  max_load_capacity?: number
  capacity_unit?: string
  // Spec 012 (FR-010): `numeric|min:0.001|nullable`; `null` la borra.
  max_volume_m3?: number | null
  supports_hazmat?: boolean
  has_gps?: boolean
  soat_expiration_date?: string
  technical_inspection_expiration?: string
}

// PUT /api/admin/vehicles/{id} -- mismos campos que `CreateVehiclePayload`
// MENOS `organization_id` (inmutable tras crear). `operational_status`/
// `is_active` tampoco viajan aquí -- se gestionan exclusivamente vía
// activate()/deactivate() (permiso granular `vehicles.activate`/
// `.deactivate`, distinto de `vehicles.update` -- hallazgo Medio ya
// corregido por especialista-seguridad 2026-07-16).
export type UpdateVehiclePayload = Omit<CreateVehiclePayload, 'organization_id'>

// ---- Catálogo "Tratamientos" (/api/admin/treatments) ----------------------
// Módulo Tratamiento (RN-063/D-R02). Catálogo GLOBAL (tenant_organization_id
// SIEMPRE null en store(), ver docblock de TreatmentController) gestionado
// EXCLUSIVAMENTE por platform staff -- `TreatmentPolicy::create()`/
// `update()` exigen `isPlatformStaff()` ADEMÁS del permiso RBAC, mismo gate
// binario que OrganizationController/BusinessRoleController. La LECTURA
// (`treatments.read`) está disponible para cualquier usuario autenticado con
// el permiso -- los Gestores lo necesitan para configurar sus
// `branch_treatments`. El frontend OCULTA (no solo deshabilita) los
// controles de escritura si `!user.is_platform_staff`, mismo criterio ya
// usado en ContactDetailScreen.tsx para el gate de edición de Persona.
export const TREATMENT_TYPES = [
  'THERMAL', 'PHYSICOCHEMICAL', 'BIOLOGICAL', 'STABILIZATION', 'DISPOSAL',
  'RECOVERY', 'CHEMICAL', 'LIQUID', 'SLUDGE', 'PHYSICAL',
] as const

export type TreatmentType = (typeof TREATMENT_TYPES)[number]

export const TREATMENT_RISK_LEVELS = ['LOW', 'MEDIUM', 'HIGH'] as const

export type TreatmentRiskLevel = (typeof TREATMENT_RISK_LEVELS)[number]

// `min_temperature`/`max_temperature`/`estimated_processing_time_hours` son
// `decimal:2` en el modelo -- Eloquent los serializa como STRING en JSON
// (nunca number), mismo criterio ya documentado para
// `AdminVehicle.max_load_capacity`/`AdminBranch.operational_capacity`.
export type AdminTreatment = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  code: string
  name: string
  description: string | null
  treatment_type: TreatmentType
  parent_treatment_id: number | null
  requires_environmental_license: boolean
  requires_special_transport: boolean
  allows_recovery: boolean
  requires_certificate: boolean
  requires_weight_control: boolean
  min_temperature: string | null
  max_temperature: string | null
  temperature_unit: string
  risk_level: TreatmentRiskLevel
  estimated_processing_time_hours: string | null
  is_system: boolean
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  created_by?: AdminActorRef | null
  updated_by?: AdminActorRef | null
}

// GET /api/admin/treatments/{id} -- ver TreatmentController::show().
// created_by/updated_by SIEMPRE presentes como {id, username} | null.
export type AdminTreatmentDetail = AdminTreatment & {
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
}

// POST /api/admin/treatments -- ver TreatmentController::store()/
// validationRules(). El backend SIEMPRE fija tenant_organization_id=null/
// parent_treatment_id=null/is_system=false/is_active=true/created_by/
// updated_by server-side (nunca aceptados del cliente).
export type CreateTreatmentPayload = {
  code: string
  name: string
  description?: string
  treatment_type?: TreatmentType
  requires_environmental_license?: boolean
  requires_special_transport?: boolean
  allows_recovery?: boolean
  requires_certificate?: boolean
  requires_weight_control?: boolean
  min_temperature?: number
  max_temperature?: number
  temperature_unit?: string
  risk_level?: TreatmentRiskLevel
  estimated_processing_time_hours?: number
}

// PUT /api/admin/treatments/{id} -- mismos campos, todos `sometimes` en el
// backend.
export type UpdateTreatmentPayload = Partial<CreateTreatmentPayload>

// ---- "Tratamientos de Sucursal" (/api/admin/branch-treatments) -----------
// Habilitación de un Treatment (catálogo global) en una SEDE concreta de un
// Gestor, con su propia capacidad/licencia (RN-063/D-R02). Acceso DUAL,
// mismo patrón EXACTO que AdminVehicle/AdminBranch: platform staff gestiona
// TODOS los `branch_treatments` de cualquier organización; un admin de
// tenant (o usuario con `branch_treatments.read` sin ser platform staff)
// solo los de su propia organización (ver BranchTreatment::isAccessibleBy()/
// BranchTreatmentPolicy). Restricción de negocio: SOLO organizaciones con
// business_role GESTOR (`can_treat_waste=true`) pueden tener
// `branch_treatments` -- el backend lo revalida siempre en store(), el
// frontend además filtra el selector de Organización del formulario de
// creación por esa capacidad (ver `capability` en `searchOrganizations()`).
//
// `operational_status` es una lista CERRADA de texto (no catálogo FK) --
// mismo criterio que `BranchStatus`/`VehicleOperationalStatus`. Solo
// ACTIVE/INACTIVE se producen hoy vía activate()/deactivate() (SUSPENDED
// existe en el dominio pero ningún endpoint lo asigna todavía, mismo aviso
// ya documentado para `VehicleOperationalStatus`).
export type BranchTreatmentOperationalStatus = 'ACTIVE' | 'INACTIVE' | 'SUSPENDED'

// Corriente Y/A permitida para un `branch_treatment` (RN-063/D-R02) -- shape
// allowlist EXACTO devuelto por `allowedWasteStreams:id,code,name,tipo`.
export type BranchTreatmentAllowedWasteStream = {
  id: number
  code: string
  name: string
  tipo: WasteStreamTipo
}

// Código UN permitido -- shape allowlist EXACTO devuelto por
// `allowedUnCodes:id,code,name`.
export type BranchTreatmentAllowedUnCode = {
  id: number
  code: string
  name: string
}

// Shape base de `BranchTreatment` -- devuelto por `index()` con
// `organization:id,legal_name`/`branch:id,name`/`treatment:id,code,name`
// SIEMPRE eager-cargados. `activate()`/`deactivate()` en cambio devuelven el
// modelo base SIN esas 3 relaciones (`branchTreatment->fresh()` plano) --
// quedan opcionales aquí, mismo criterio que `AdminVehicle`.
//
// `max_capacity`/`daily_capacity`/`monthly_capacity` son `decimal:2` --
// siempre STRING en JSON, nunca number.
export type AdminBranchTreatment = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  organization_id: number
  branch_id: number
  treatment_id: number
  internal_code: string | null
  operational_name: string | null
  max_capacity: string | null
  capacity_unit: string
  daily_capacity: string | null
  monthly_capacity: string | null
  environmental_license_number: string | null
  valid_from: string | null
  valid_until: string | null
  requires_manual_approval: boolean
  allows_mixed_waste: boolean
  requires_weight_validation: boolean
  operational_status: BranchTreatmentOperationalStatus
  observations: string | null
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  created_by: number | null
  updated_by: number | null
  organization?: { id: number; legal_name: string }
  branch?: { id: number; name: string }
  treatment?: { id: number; code: string; name: string }
}

// Spec 005 "Residuos por sede mediante exclusiones" (FR-006/FR-008):
// GET /api/admin/branches/{branch}/wastes -- residuos de Generador de la
// organización de la sede con su estado en ESA sede. Un residuo aplica en
// todas las sedes salvo exclusión explícita (FR-001). `can_manage` = el actor
// tiene `branches.update` sobre la sede (FR-007); OJO: la paginación viene en
// `meta`, no plana como `Paginated<T>` (ver contracts/api.md de la spec).
export type AdminBranchWaste = {
  id: number
  code: string | null
  name: string
  status: string
  waste_category: { id: number; name: string } | null
  is_excluded: boolean
  excluded_at: string | null
  excluded_by: { id: number; username: string } | null
}

export type BranchWastesResponse = {
  data: AdminBranchWaste[]
  can_manage: boolean
  meta: { current_page: number; last_page: number; total: number }
}

// Spec 005, US6 (FR-023/FR-024): GET /api/admin/wastes/{waste}/branches --
// todas las sedes (activas e inactivas, por nombre) de la organización de un
// residuo de Generador con el estado del residuo en cada una. SIN paginación.
// `can_manage` = branches.update sobre las sedes de esa organización.
export type AdminWasteBranch = {
  id: number
  name: string
  code: string | null
  is_active: boolean
  is_primary: boolean
  is_excluded: boolean
  excluded_at: string | null
  excluded_by: { id: number; username: string } | null
}

export type WasteBranchesResponse = {
  data: AdminWasteBranch[]
  can_manage: boolean
}

// GET /api/admin/branch-treatments/{id} -- ver
// BranchTreatmentController::show(). A diferencia de `AdminBranchTreatment`
// (fila de index()), aquí TODAS las relaciones vienen SIEMPRE
// eager-cargadas: `organization`/`branch`/`treatment` completo (no solo id/
// code/name)/`allowed_waste_streams`/`allowed_un_codes`/`created_by`/
// `updated_by` ({id, username}).
export type AdminBranchTreatmentDetail = Omit<
  AdminBranchTreatment,
  'organization' | 'branch' | 'treatment' | 'created_by' | 'updated_by'
> & {
  organization: { id: number; legal_name: string }
  branch: { id: number; name: string }
  treatment: AdminTreatment
  allowed_waste_streams: BranchTreatmentAllowedWasteStream[]
  allowed_un_codes: BranchTreatmentAllowedUnCode[]
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
}

// KPIs del listado -- objeto PLANO, mismo shape que `VehicleKpis` (ver
// `BranchTreatmentController::statusKpis()`).
export type BranchTreatmentKpis = {
  total: number
  active: number
  inactive: number
}

// POST /api/admin/branch-treatments -- ver
// BranchTreatmentController::store()/validationRules(). `organization_id`
// SOLO se manda si el actor es `is_platform_staff` (REQUERIDO en ese caso) --
// para cualquier otro actor el backend lo IGNORA y fuerza su propia
// organización, mismo criterio que `CreateVehiclePayload`.
// `operational_status`/`is_active` NUNCA viajan aquí -- el backend los fuerza
// SIEMPRE a 'ACTIVE'/true en creación.
export type CreateBranchTreatmentPayload = {
  organization_id?: number
  branch_id: number
  treatment_id: number
  internal_code?: string
  operational_name?: string
  max_capacity?: number
  capacity_unit?: string
  daily_capacity?: number
  monthly_capacity?: number
  environmental_license_number?: string
  valid_from?: string
  valid_until?: string
  requires_manual_approval?: boolean
  allows_mixed_waste?: boolean
  requires_weight_validation?: boolean
  observations?: string
}

// PUT /api/admin/branch-treatments/{id} -- mismos campos que
// `CreateBranchTreatmentPayload` MENOS `organization_id` (inmutable tras
// crear). `operational_status`/`is_active` tampoco viajan aquí -- se
// gestionan exclusivamente vía activate()/deactivate().
export type UpdateBranchTreatmentPayload = Omit<CreateBranchTreatmentPayload, 'organization_id'>

// ---- Núcleo del Módulo Residuos (/api/admin/wastes) ------------------------
// Declaración + clasificación de residuos (CU-XXX del wizard de 5 pasos,
// Figma fileKey pX6vqXxnJ66YSIYpE7v9pV nodeId 777:9186). Acceso DUAL, mismo
// patrón EXACTO que AdminVehicle/AdminBranch: platform staff gestiona TODOS
// los residuos, un tenant admin (o `wastes.read`) solo los de su propia
// organización -- ver `Waste::isAccessibleBy()`/`WastePolicy`. SIN
// restricción de business_role.

// Catálogos de solo lectura nuevos consumidos por el wizard -- mismo shape
// simple {id,uuid,code,name,is_system,is_active,created_at,updated_at} que
// AdminPhysicalState (ver WasteTypeController/MeasurementUnitController/
// GenerationFrequencyController, todos "mismo patrón EXACTO que
// PhysicalStateController").
export type AdminWasteType = {
  id: number
  uuid: string
  code: string
  name: string
  description: string | null
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

export type AdminMeasurementUnit = {
  id: number
  uuid: string
  code: string
  name: string
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

export type AdminGenerationFrequency = {
  id: number
  uuid: string
  code: string
  name: string
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

// Waste_operational_statuses -- DISTINTO del workflow de declaración
// (`WasteStatus` abajo), ver docblock de `WasteOperationalStatus` en el
// backend. Con `description` (a diferencia de MeasurementUnit/
// GenerationFrequency, que no la tienen -- ver migración real).
export type AdminWasteOperationalStatus = {
  id: number
  uuid: string
  code: string
  name: string
  description: string | null
  is_system: boolean
  is_active: boolean
  created_at: string
  updated_at: string
}

// Workflow de declaración (`wastes.status`, esquema-bd punto 14/L-22):
// BR (Borrador) -> DEC (Declarado) -> REV (En Revisión) -> CLS (Clasificado)
// -> APR (Aprobado); APR <-> SUS (Suspendido). DISTINTO de
// `operational_status_id` (catálogo `waste_operational_statuses`, eje
// independiente is_active/ACTIVE-SUSPENDED-etc).
// Ciclo de vida del residuo -- espejo de `Waste::STATUS_*` (backend).
// `RCH` se retiró (2026-08-14): figuraba aquí y en los filtros del listado,
// pero ninguna transición del backend lo producía. El rechazo técnico devuelve
// el residuo a `DEC`, porque rechaza ESA evaluación, no el residuo.
// `APR` es el único estado que habilita Solicitudes de Servicio; `SUS` lo
// retira de circulación conservando la trazabilidad, y solo lo aplica EcoLink.
export type WasteStatus = 'BR' | 'DEC' | 'REV' | 'CLS' | 'APR' | 'SUS'

// Pivote residuo<->corriente Y/A, tal como lo expone
// `wasteStreamAssignments.wasteStream` en show() -- mismo criterio de forma
// "pivote con relación anidada" que el resto del proyecto (ver
// AdminOrganizationContact).
export type AdminWasteStreamAssignment = {
  id: number
  waste_stream_id: number
  is_primary: boolean
  waste_stream: AdminWasteStream
}

export type AdminWasteUnCodeAssignment = {
  id: number
  un_code_id: number
  is_primary: boolean
  un_code: AdminUnCode
}

export type AdminWasteHazardCharacteristicAssignment = {
  id: number
  hazard_characteristic_id: number
  hazard_characteristic: AdminHazardCharacteristic
}

// Shape base de `Waste` -- devuelto por `index()` con
// `organization:id,legal_name`/`branch:id,name`/`wasteCategory:id,code,name`
// SIEMPRE eager-cargados (ver `WasteController::index()`), SIN las 3
// pivotes de clasificación (esas solo viajan en `show()`, ver
// `AdminWasteDetail` abajo).
export type AdminWaste = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  organization_id: number
  waste_category_id: number | null
  code: string | null
  name: string
  description: string | null
  status: WasteStatus
  waste_danger: string | null
  // Nombre completo de la característica de peligrosidad cacheada en
  // `waste_danger` (código corto) -- la UI debe leer siempre este campo
  // para mostrar la palabra completa (p. ej. "TOXICO", no "TOX"),
  // `waste_danger` queda solo como fallback si la relación no vino cargada.
  waste_danger_characteristic?: { code: string; name: string } | null
  waste_type_id: number
  is_template: boolean
  is_preapproved: boolean
  preapproved_by_organization_id: number | null
  // Spec 004 (research D1): origen preaprobado del residuo del Generador.
  // Ambos NULL o ambos con valor. `TEMPLATE` = tarjeta "Residuo Preaprobado"
  // (clasificación fija); `SUGGESTION` = sugerencia pasiva (FR-017b).
  // Opcionales porque no todos los endpoints los serializan todavía.
  preapproved_source_approval_id?: number | null
  preapproved_source_mode?: 'TEMPLATE' | 'SUGGESTION' | null
  requires_characterization: boolean
  requires_sds: boolean
  physical_state_id: number | null
  measurement_unit_id: number
  average_weight: number | string | null
  generation_frequency_id: number | null
  requires_special_transport: boolean
  requires_special_ppe: boolean
  operational_status_id: number
  quantity: number | string | null
  generation_date: string | null
  internal_reference: string | null
  operational_notes: string | null
  last_classification_review_at?: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  created_by: number | null
  updated_by: number | null
  organization?: { id: number; legal_name: string }
  waste_category?: { id: number; code: string; name: string } | null
  // Spec 008 (contracts/api.md): lo envían `GET /wastes` y `GET /wastes/{id}`.
  // Opcional porque otros endpoints que devuelven `AdminWaste` no lo serializan.
  evaluation_summary?: WasteEvaluationSummary | null
}

// GET /api/admin/wastes/{id} -- ver `WasteController::show()`. TODAS las
// relaciones vienen SIEMPRE eager-cargadas, incluidas las 3 pivotes de
// clasificación y `created_by`/`updated_by` ({id, username}).
export type AdminWasteDetail = Omit<
  AdminWaste,
  'organization' | 'waste_category' | 'created_by' | 'updated_by'
> & {
  organization: { id: number; legal_name: string }
  waste_category: AdminWasteCategory | null
  waste_type: AdminWasteType
  physical_state: AdminPhysicalState | null
  measurement_unit: AdminMeasurementUnit
  generation_frequency: AdminGenerationFrequency | null
  operational_status: AdminWasteOperationalStatus
  waste_stream_assignments: AdminWasteStreamAssignment[]
  waste_un_codes: AdminWasteUnCodeAssignment[]
  waste_hazard_characteristics: AdminWasteHazardCharacteristicAssignment[]
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
  has_viable_treatment: boolean
  // Spec 006 (contracts/api.md `GET /wastes/{waste}`): `request` = dueño o
  // personal de EcoLink, solicita la evaluación a un Gestor/Subgestor sin
  // escoger tratamiento; `offer` = Gestor vinculado ofrece su tratamiento;
  // `null` = solo lectura. El modo `forward` desaparece del residuo: el
  // Subgestor reenvía desde la solicitud de evaluación.
  treatment_approval_mode: 'request' | 'offer' | null
  // Spec 006, FR-018: quién sigue evaluando el residuo (solo dueño y personal
  // de EcoLink; para otros actores no se envía). Para el Generador, una cadena
  // S -> G aparece como S; EcoLink además recibe `forwarded_to`.
  evaluating_organizations?: EvaluatingOrganization[]
  // Prueba en navegador (2026-11-06): si el actor puede "Registrar Evaluación
  // Externa" (delegada) sobre este residuo. Lo calcula el backend; el
  // Generador nunca la ve. Ausente = false.
  can_register_delegated_evaluation?: boolean
  // 2026-11-05: si el actor puede rechazar el residuo (personal de EcoLink o
  // Gestor con relación activa con el Generador, con `wastes.reject`, residuo
  // en DEC o REV). Lo calcula `GET /api/admin/wastes/{id}`; ausente = false.
  can_reject?: boolean
  // Spec 004 (contracts/api.md `GET wastes/{waste}`): de qué preaprobado y
  // Gestor salió el residuo. Opcional porque solo `show()` lo serializa.
  preapproved_source?: PreapprovedSource | null
}

// ---- Spec 006: solicitudes de evaluación ----------------------------------
// Formas de specs/006-solicitar-evaluacion-gestor/contracts/api.md.

export type EvaluationCounterpartyRole = 'GESTOR' | 'SUBGESTOR'

// GET /wastes/{waste}/evaluation-counterparties (FR-001): sin tratamientos ni sedes.
export type EvaluationCounterparty = {
  id: number
  legal_name: string
  tax_id: string
  role: EvaluationCounterpartyRole
  has_active_request: boolean
}

export type EvaluationRequestStatus = 'PENDING' | 'FORWARDED' | 'ASSIGNED' | 'DECLINED'

// Solicitud serializada (contracts/api.md, "Formas de respuesta", fijadas el
// 2026-11-05). `requested_by_organization` es null cuando el backend le oculta
// el Generador al destinatario (R8).
export type WasteEvaluationRequest = {
  id: number
  uuid: string
  waste_id: number
  status: EvaluationRequestStatus
  recipient_role: EvaluationCounterpartyRole
  parent_request_id: number | null
  waste_treatment_approval_id: number | null
  decline_reason: string | null
  declined_at: string | null
  created_at: string
  waste: { id: number; code: string | null; name: string }
  requested_by_organization: { id: number; legal_name: string } | null
  recipient_organization: { id: number; legal_name: string }
}

// Lo calcula el backend para el actor; el cliente no deduce permisos.
export type EvaluationRequestAbilities = {
  can_assign: boolean
  can_forward: boolean
  can_decline: boolean
  can_register_delegated: boolean
}

// GET /evaluation-requests/{id}: con los datos técnicos del residuo
// (corrientes, códigos UN, características, cantidades, archivos). Revisión de
// código (B2): una solicitud DECLINED trae el residuo reducido a
// {id, code, name}, así que los datos técnicos son opcionales.
export type WasteEvaluationRequestDetail = Omit<WasteEvaluationRequest, 'waste'> & {
  waste: {
    id: number
    code: string | null
    name: string
    description?: string | null
    status?: WasteStatus
    quantity?: string | null
    organization?: { id: number; legal_name: string } | null
    waste_category?: { id: number; name: string } | null
    physical_state?: { id: number; name: string } | null
    measurement_unit?: { id: number; code: string; name: string } | null
    generation_frequency?: { id: number; name: string } | null
    waste_stream_assignments?: AdminWasteStreamAssignment[]
    waste_un_codes?: AdminWasteUnCodeAssignment[]
    waste_hazard_characteristics?: AdminWasteHazardCharacteristicAssignment[]
    files?: { id: number; original_filename: string; file_category: string }[]
  }
}

export type EvaluatingOrganizationStage = 'PENDING' | 'FORWARDED' | 'IN_EVALUATION'

export type EvaluatingOrganization = {
  organization: { id: number; legal_name: string }
  role: EvaluationCounterpartyRole
  stage: EvaluatingOrganizationStage
  since: string
  forwarded_to?: { id: number; legal_name: string }
}

// Spec 004: origen preaprobado resumido (`Waste::preapprovedSourceSummary()`).
// `TEMPLATE` = tarjeta "Residuo Preaprobado" del asistente (clasificación
// fija, FR-008); `SUGGESTION` = sugerencia pasiva (FR-017b).
export type PreapprovedSource = {
  mode: 'TEMPLATE' | 'SUGGESTION'
  treatment_approval_id: number
  preapproved_waste: { id: number; name: string } | null
  organization: { id: number; legal_name: string } | null
}

// Spec 004: resumen de la SDS activa (`Waste::activeSdsSummary()`), en
// `GET preapproved-wastes/{id}` y en la respuesta de `preapproved-source`.
export type SdsFileSummary = {
  id: number
  original_filename: string
  uploaded_at: string
}

// Spec 004, research D7: una fila por evaluación visible del catálogo de la
// tarjeta "Residuo Preaprobado" (`GET wastes/{waste}/preapproved-catalog`).
// No expone precios, notas internas ni archivos (solo `has_sds`).
export type PreapprovedCatalogItem = {
  treatment_approval_id: number
  preapproved_waste: {
    id: number
    name: string
    description: string | null
    waste_streams: { id: number; code: string; tipo: 'Y' | 'A' }[]
    un_codes: { id: number; code: string }[]
    hazard_characteristics: { id: number; code: string; name: string }[]
    has_sds: boolean
  }
  // Spec 006, US8: si el Gestor solo es alcanzable vía un Subgestor, el
  // backend enmascara para el Generador: `organization` es el Subgestor y
  // `branch_treatment.branch` llega `null` (el `treatment` se conserva).
  organization: { id: number; legal_name: string }
  branch_treatment: {
    id: number
    treatment: { id: number; name: string }
    branch: { id: number; name: string } | null
  }
}

// Spec 004 (contracts/api.md, POST/DELETE `wastes/{waste}/preapproved-source`):
// el residuo refrescado con su clasificación, origen y SDS. No trae
// `organization`/`branch` ni los demás campos de `show()`.
export type AdminWasteWithPreapprovedSource = AdminWaste & {
  physical_state: AdminPhysicalState | null
  measurement_unit: AdminMeasurementUnit | null
  generation_frequency: AdminGenerationFrequency | null
  waste_stream_assignments: AdminWasteStreamAssignment[]
  waste_un_codes: AdminWasteUnCodeAssignment[]
  waste_hazard_characteristics: AdminWasteHazardCharacteristicAssignment[]
  preapproved_source: PreapprovedSource | null
  sds_file: SdsFileSummary | null
}

// KPIs del listado -- objeto PLANO, mismo shape que `VehicleKpis` (ver
// `WasteController::statusKpis()`).
export type WasteKpis = {
  total: number
  active: number
  inactive: number
  // Fichas de un clic del listado (2026-11-03): un conteo por estado del flujo
  // y el de la bandeja "Pendientes de evaluación" -- ver
  // `WasteController::statusKpis()`.
  by_status: Record<WasteStatus, number>
  pending_evaluation: number
}

// POST /api/admin/wastes -- ver `WasteController::store()`/
// `validationRules()`. `organization_id` SOLO se manda si el actor es
// `is_platform_staff` (REQUERIDO en ese caso), mismo criterio que
// `CreateVehiclePayload`. `status`/`waste_danger`/
// `last_classification_review_at` NUNCA viajan aquí -- el backend los
// ignora/fuerza siempre (nace en 'BR', ver docblock del controller).
export type CreateWastePayload = {
  organization_id?: number
  waste_category_id?: number
  code?: string
  name: string
  description?: string
  waste_type_id?: number
  is_template?: boolean
  requires_characterization?: boolean
  requires_sds?: boolean
  physical_state_id?: number
  measurement_unit_id?: number
  average_weight?: number
  generation_frequency_id?: number
  requires_special_transport?: boolean
  requires_special_ppe?: boolean
  quantity?: number
  generation_date?: string
  internal_reference?: string
  operational_notes?: string
}

// PUT /api/admin/wastes/{id} -- mismos campos que `CreateWastePayload` MENOS
// `organization_id` (inmutable tras crear). Todos `sometimes` en el backend
// -- el wizard manda solo los campos del paso actual en cada "Guardar
// Borrador"/"Siguiente". Solo editable mientras `status` sea BR (el backend
// no bloquea explícitamente por status en update(), pero el flujo de negocio
// del wizard asume eso -- ver docblock de WasteDetailScreen). Una vez
// Aprobado la corrección va por soporte de EcoLink, normalmente creando un
// residuo nuevo.
export type UpdateWastePayload = Omit<CreateWastePayload, 'organization_id'>

// POST /api/admin/wastes/{id}/reject -- ver `WasteController::reject()`.
export type RejectWastePayload = {
  reason: string
}

// GET /api/admin/wastes/{waste}/files -- ver `WasteController::files()`.
// Agrupado por `file_category` en el backend (`->groupBy('file_category')`,
// Laravel serializa un Collection agrupado como objeto plano
// {CATEGORIA: [...]}), nunca un array plano.
export type WasteFileCategory = 'WASTE_PHOTO' | 'SDS' | 'ADDITIONAL_DOCUMENT'

// esquema-bd: `files` -- repositorio documental transversal (primer
// consumidor real: evidencias del wizard de Residuos, Paso 4). Ver
// `FileController`.
export type AdminFile = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  entity_type: string
  entity_id: number
  file_category: string
  original_filename: string
  stored_filename: string
  file_extension: string
  mime_type: string
  file_size_bytes: number
  file_hash_sha256: string | null
  storage_provider: string
  storage_path: string
  visibility_level: string
  description: string | null
  uploaded_by_user_id: number | null
  uploaded_at: string
  is_active: boolean
  created_at: string
  updated_at: string
}

export type WasteFilesByCategory = Partial<Record<WasteFileCategory, AdminFile[]>>

// Módulo Manifiesto de Descargue, Fase 5 -- categoría real única (evidencia
// fotográfica de la inspección/descargue en planta, CU-069), ver
// `FileController::ENTITY_FILE_CATEGORIES['MANIFEST_UNLOAD']`.
export type ManifestUnloadFileCategory = 'PHOTO_EVIDENCE'

// POST /api/admin/files -- multipart, ver `FileController::store()`. Unión
// discriminada por `entityType` -- 2 consumidores reales hoy: Residuos
// (`WASTE`, categorías `WasteFileCategory`) y Manifiesto de Descargue
// (`MANIFEST_UNLOAD`, única categoría `PHOTO_EVIDENCE`).
export type UploadFilePayload =
  | { file: File; entityType: 'WASTE'; entityId: number | string; fileCategory: WasteFileCategory; description?: string }
  | {
      file: File
      entityType: 'MANIFEST_UNLOAD'
      entityId: number | string
      fileCategory: ManifestUnloadFileCategory
      description?: string
    }
  // Spec 015 (US3, contracts §1 "Comprobante"): pdf o imagen, máx. 5 por recepción.
  | {
      file: File
      entityType: 'UNLOAD_RECEPTION'
      entityId: number | string
      fileCategory: 'UNLOAD_RECEIPT'
      description?: string
    }

// ---- "Evaluación del Gestor" (/api/admin/treatment-approvals, /api/admin/wastes/{waste}/treatment-approvals) ----
// waste_treatment_approvals -- acceso CRUZADO controlado (DISTINTO del resto
// del proyecto, que solo conoce acceso dual platform-staff-vs-tenant):
// `organization_id` de la fila es SIEMPRE el GESTOR evaluador (dueño de
// `branch_treatment_id`); `waste_id` puede pertenecer a CUALQUIER otra
// organización (el Generador, dueño del residuo). Ambos lados pueden VER la
// fila, solo el Gestor puede EDITARLA/EVALUARLA -- ver
// `WasteTreatmentApproval::isAccessibleBy()`/`isEditableBy()`.
export type TreatmentApprovalTechnicalStatus = 'PENDING' | 'APPROVED' | 'REJECTED' | 'RESTRICTED'
export type TreatmentApprovalCommercialStatus = 'DRAFT' | 'QUOTED' | 'NEGOTIATING' | 'APPROVED' | 'REJECTED' | 'CANCELLED'

// Spec 008 (contracts/api.md, research R6): para el Generador el estado técnico
// llega combinado; `technical_stage: 'INTERMEDIARY'` significa que la técnica
// del Gestor ya está y solo falta la del Subgestor ("En evaluación del
// Subgestor"). Cuenta como pendiente (FR-013).
export type TreatmentApprovalTechnicalStage = 'INTERMEDIARY'

// Spec 008, FR-014: qué aprobación técnica falta, en orden.
export type TreatmentApprovalPendingTechnical = 'GESTOR' | 'INTERMEDIARY'

// Spec 008 (contracts/api.md "Residuos"): estados técnico y comercial de la
// evaluación vigente más avanzada del residuo, calculados para el actor con
// las reglas de research R6/R7. `null` = sin evaluación vigente.
export type WasteEvaluationSummary = {
  technical_status: TreatmentApprovalTechnicalStatus
  technical_stage?: TreatmentApprovalTechnicalStage | null
  commercial_status: TreatmentApprovalCommercialStatus
}

// Ref recortado de `waste` tal como lo expone `index()`/`indexForWaste()`
// -- incluye `organization:id,legal_name` (fix de gap de contrato: antes
// `index()` general solo traía `organization_id` numérico, sin resolver a
// nombre, y la columna "Organización Generadora" de
// `TreatmentApprovalsListScreen` mostraba "—").
//
// Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
// reales, 2026-08-09): `organization` puede venir explícitamente `null`
// (NO ausente) cuando el actor es el Gestor evaluador Y la fila llegó vía
// reenvío de un Subgestor (`forwarded_by_organization_id` no NULL) -- ver
// `WasteTreatmentApprovalController::maskForwardedWasteOrganization()`. El
// dato NO se borra en base de datos, solo se omite de esta respuesta para
// ese actor específico.
export type TreatmentApprovalWasteRef = {
  id: number
  name: string
  code: string | null
  organization_id: number
  // `APR` = el residuo ya sirve para Solicitudes de Servicio (spec 008: se
  // llega solo por las aprobaciones técnicas, ya no hay aprobación final).
  status: WasteStatus
  organization?: { id: number; legal_name: string } | null
}

// Ref recortado de `branch_treatment` tal como lo expone `index()` GENERAL
// (`branchTreatment:id,operational_name,branch_id,treatment_id` -- SIN
// `treatment`/`branch` anidados). DISTINTO del ref completo que exponen
// `indexForWaste()`/`show()`/`preapprovedMatches()` (ver
// `TreatmentApprovalBranchTreatmentRef` abajo) -- GAP de contrato
// documentado en el resumen del lote: el listado general
// (`TreatmentApprovalsListScreen`) no puede mostrar el nombre del
// tratamiento base ni el de la sucursal, solo `operational_name` (el
// nombre que el propio Gestor le dio a esa habilitación).
export type TreatmentApprovalBranchTreatmentSummaryRef = {
  id: number
  operational_name: string | null
  branch_id: number
  treatment_id: number
}

// Ref completo de `branch_treatment` tal como lo exponen
// `indexForWaste()`/`show()`/`preapprovedMatches()` (TODOS con
// `branchTreatment.treatment` completo + `branchTreatment.branch:id,name`).
export type TreatmentApprovalBranchTreatmentRef = {
  id: number
  operational_name: string | null
  branch_id: number
  treatment_id: number
  max_capacity: string | null
  capacity_unit: string
  treatment: AdminTreatment
  branch: { id: number; name: string }
}

// Shape base de `WasteTreatmentApproval` -- devuelto por `index()` GENERAL
// (perspectiva del Gestor, acceso dual: platform staff ve todas, un Gestor
// solo las suyas por `organization_id`). `unit_price`/`minimum_quantity`/
// `maximum_quantity` son `decimal:2` -- siempre STRING en JSON.
export type AdminTreatmentApproval = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  // Ausentes en las filas enmascaradas para el dueño del residuo (OWNER).
  organization_id: number
  waste_id: number
  branch_treatment_id: number
  version: number
  commercial_status: TreatmentApprovalCommercialStatus
  technical_status: TreatmentApprovalTechnicalStatus
  unit_price: string | null
  currency: string
  billing_unit: string
  minimum_quantity: string | null
  maximum_quantity: string | null
  requires_lab_analysis: boolean
  requires_sds: boolean
  requires_special_transport: boolean
  requires_special_ppe: boolean
  restrictions: string | null
  commercial_notes: string | null
  technical_notes: string | null
  technical_approved_at: string | null
  technical_approved_by: number | null
  commercial_approved_at: string | null
  commercial_approved_by: number | null
  valid_from: string | null
  valid_until: string | null
  detailed_notes?: string | null
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  organization?: { id: number; legal_name: string }
  waste?: TreatmentApprovalWasteRef
  branch_treatment?: TreatmentApprovalBranchTreatmentSummaryRef
  // Cadena Generador -> Subgestor -> Gestor (2026-08-09): `null` = solicitud
  // directa del dueño del residuo (comportamiento anterior). No-`null` = el
  // Subgestor que reenvió -- ver `waste.organization` (arriba) para el
  // ocultamiento condicional que acompaña a este campo.
  forwarded_by_organization_id?: number | null
  forwarded_by_organization?: { id: number; legal_name: string } | null
  // ---- Spec 008 (contracts/api.md) ----
  // Solo para el Generador: técnica combinada (ver `TreatmentApprovalTechnicalStage`).
  technical_stage?: TreatmentApprovalTechnicalStage | null
  // Aprobación técnica y registro comercial del Subgestor. Solo los reciben el
  // propio Subgestor y EcoLink, y solo existen cuando la evaluación pasó por
  // un Subgestor (reenviada o delegada). El Gestor no recibe los términos
  // comerciales del Subgestor; el Generador no recibe ningún `intermediary_*`.
  intermediary_technical_status?: TreatmentApprovalTechnicalStatus | null
  intermediary_technical_notes?: string | null
  intermediary_technical_approved_at?: string | null
  intermediary_commercial_status?: TreatmentApprovalCommercialStatus | null
  intermediary_commercial_approved_at?: string | null
  intermediary_unit_price?: string | null
  intermediary_currency?: string | null
  intermediary_billing_unit?: string | null
  intermediary_commercial_notes?: string | null
  // Capacidades calculadas por el backend (políticas de research R4). La UI
  // muestra acciones y habilita términos SOLO con estas; nunca recalcula la
  // regla de contraparte. Para el Generador llegan todas en `false`.
  can_evaluate_technical?: boolean
  can_evaluate_intermediary_technical?: boolean
  can_evaluate_commercial?: boolean
  can_evaluate_intermediary_commercial?: boolean
  // FR-014: aprobaciones técnicas que faltan (aviso "Falta la aprobación técnica…").
  pending_technical?: TreatmentApprovalPendingTechnical[]
  // Decisión del usuario (2026-11-06): `GET /treatment-approvals` incluye
  // también las evaluaciones de los residuos propios (perspectiva `OWNER`),
  // enmascaradas como en el detalle: `organization` = contraparte que evalúa
  // (el Subgestor si lo hubo, nunca el Gestor), sin `branch_treatment` ni
  // `organization_id`, y con `treatment: {id, name}`. Opcional mientras el
  // backend no lo envíe.
  viewer_perspective?: TreatmentApprovalViewerPerspective
  treatment?: { id: number; name: string }
}

export type TreatmentApprovalViewerPerspective = 'OWNER' | 'GESTOR' | 'INTERMEDIARY' | 'STAFF'

// GET /api/admin/wastes/{waste}/treatment-approvals -- perspectiva del
// DUEÑO DEL RESIDUO (ve todas las evaluaciones que generó, de cualquier
// Gestor). A diferencia de `AdminTreatmentApproval` (index() general), aquí
// `branch_treatment` SIEMPRE viene con `treatment`/`branch` completos (ver
// `WasteTreatmentApprovalController::indexForWaste()`).
// Corrección de seguridad A2 (spec 006, FR-013): si el actor es del lado del
// Generador y la evaluación tiene intermediario (Subgestor), el backend NO
// envía `branch_treatment`, `branch_treatment_id`, `organization_id` ni
// `*_approved_by`; envía `organization` = el Subgestor y `treatment: {id, name}`.
// El nombre del tratamiento sale de `treatment?.name ?? branch_treatment?.treatment.name`.
export type AdminTreatmentApprovalForWaste = Omit<
  AdminTreatmentApproval,
  'organization' | 'branch_treatment' | 'branch_treatment_id' | 'organization_id'
> & {
  organization: { id: number; legal_name: string }
  organization_id?: number
  branch_treatment_id?: number
  branch_treatment?: TreatmentApprovalBranchTreatmentRef
  treatment?: { id: number; name: string }
}

// GET /api/admin/wastes/{waste}/preapproved-matches -- desde el ajuste de
// seguridad de spec 004 cada sugerencia tiene EXACTAMENTE la forma de un
// elemento del catálogo de preaprobados (sin precios, restricciones ni
// notas del Gestor). El actor que no puede editar el residuo (Gestor/
// Subgestor vinculado, o dueño en APR/SUS) recibe `matches: []`.
export type PreapprovedTreatmentMatch = PreapprovedCatalogItem

// GET /api/admin/treatment-approvals/{id} -- ambos lados de la relación
// cruzada pueden ver el detalle. `waste` agrega `waste.organization` (a
// diferencia de `index()`/`indexForWaste()`) -- pero SIGUE SIN incluir las
// corrientes/UN/características de peligrosidad del residuo (GAP
// documentado en el resumen del lote: el Gestor evaluador no tiene forma de
// consultarlas por otra vía, `WastePolicy::view()` bloquea el acceso
// cruzado a `GET /admin/wastes/{id}`).
// Ver la nota A2 de `AdminTreatmentApprovalForWaste`: la misma máscara aplica aquí.
export type AdminTreatmentApprovalDetail = Omit<
  AdminTreatmentApproval,
  | 'organization'
  | 'waste'
  | 'branch_treatment'
  | 'branch_treatment_id'
  | 'organization_id'
  | 'technical_approved_by'
  | 'commercial_approved_by'
> & {
  organization: { id: number; legal_name: string }
  organization_id?: number
  branch_treatment_id?: number
  treatment?: { id: number; name: string }
  waste: TreatmentApprovalWasteRef & {
    // Cadena Generador -> Subgestor -> Gestor (2026-08-09): `null` (NO
    // ausente) cuando el actor es el Gestor evaluador y la ruta fue
    // INDIRECTA -- ver `forwarded_by_organization` (abajo) para saber quién
    // reenvió. Antes era siempre requerido; ahora puede ser `null`.
    organization: { id: number; legal_name: string } | null
    // `WasteTreatmentApprovalController::show()` eager-carga estas 3
    // relaciones (fix de gap de contrato posterior al lote original) -- el
    // Gestor evaluador ve la clasificación real del residuo, unica via de
    // acceso autorizada ya que `WastePolicy::view()` bloquea su acceso
    // directo a `GET /admin/wastes/{id}`.
    waste_stream_assignments: AdminWasteStreamAssignment[]
    waste_un_codes: AdminWasteUnCodeAssignment[]
    waste_hazard_characteristics: AdminWasteHazardCharacteristicAssignment[]
  }
  branch_treatment?: TreatmentApprovalBranchTreatmentRef
  technical_approved_by?: AdminActorRef | null
  commercial_approved_by?: AdminActorRef | null
  // Cadena Generador -> Subgestor -> Gestor (2026-08-09): ver
  // `AdminTreatmentApproval.forwarded_by_organization` (heredado vía Omit,
  // no redeclarado aquí -- el tipo base ya lo cubre).
}

// GET /api/admin/branch-treatments/available -- exploración PÚBLICA (para
// cualquier usuario autenticado, no solo el Gestor) de tratamientos de sede
// ACTIVOS de organizaciones Gestor, campos LIMITADOS (sin licencia
// ambiental/observaciones/internal_code) -- ver
// `BranchTreatmentController::available()`.
// Corriente/código UN del residuo frente al catálogo declarado por el
// tratamiento. SUGIERE, no restringe (decisión del usuario, 2026-08-18):
// `available()` clasifica y ordena, pero ya no esconde -- ver
// `BranchTreatmentController::compatibilityWith()`.
//
// `unrestricted` = el tratamiento no declaró catálogo. No es lo mismo que
// `mismatch`: no haber declarado nada significa "sin restricción declarada",
// no "no sirve para nada".
export type TreatmentCompatibility = 'match' | 'unrestricted' | 'mismatch'

export type AvailableBranchTreatment = {
  id: number
  treatment_name: string
  organization_name: string
  branch_name: string
  max_capacity: string | null
  capacity_unit: string
  compatibility: TreatmentCompatibility
}

// POST /api/admin/wastes/{waste}/treatment-approvals -- el Generador elige
// un `branch_treatment_id` de un Gestor -- esa elección ES la invitación
// (sin paso de invitación aparte).
export type CreateTreatmentApprovalRequestPayload = {
  branch_treatment_id: number
}

// PUT /api/admin/treatment-approvals/{id} -- SOLO el Gestor evaluador edita
// términos comerciales/técnicos (ver `WasteTreatmentApprovalPolicy::update()`).
// `technical_status`/`commercial_status` NUNCA viajan aquí -- solo vía las
// transiciones dedicadas de abajo.
export type UpdateTreatmentApprovalPayload = {
  unit_price?: number
  currency?: string
  billing_unit?: string
  minimum_quantity?: number
  maximum_quantity?: number
  requires_lab_analysis?: boolean
  requires_sds?: boolean
  requires_special_transport?: boolean
  requires_special_ppe?: boolean
  restrictions?: string
  commercial_notes?: string
  technical_notes?: string
  valid_from?: string
  valid_until?: string
  detailed_notes?: string
  // Spec 008 (research R4): términos comerciales del Subgestor. El backend
  // autoriza cada grupo de campos por separado (técnicos / comerciales del
  // Gestor / comerciales del Subgestor); un pedido con varios grupos exige
  // todas las autorizaciones, así que la UI solo envía los grupos editables.
  intermediary_unit_price?: number
  intermediary_currency?: string
  intermediary_billing_unit?: string
  intermediary_commercial_notes?: string
}

// POST .../approve-technical -- si `restrictions` viene no vacío, el
// backend resuelve a RESTRICTED en vez de APPROVED.
export type ApproveTreatmentApprovalTechnicalPayload = {
  restrictions?: string
}

// POST .../reject-technical -- `technical_notes` REQUERIDO.
export type RejectTreatmentApprovalTechnicalPayload = {
  technical_notes: string
}

// POST .../reject-commercial -- `commercial_notes` opcional.
// `commercial_notes` es OBLIGATORIO desde 2026-08-14 (el backend responde 422
// sin él), por simetría con el rechazo técnico: un rechazo sin motivo deja a
// la contraparte sin saber qué corregir.
export type RejectTreatmentApprovalCommercialPayload = {
  commercial_notes: string
}

// Spec 008: POST .../intermediary/reject-technical (`notes` obligatorio) y
// .../intermediary/reject-commercial (mismo cuerpo, ver nota en api.ts).
export type RejectTreatmentApprovalIntermediaryPayload = {
  notes: string
}

// ---- "Residuos Preaprobados" (/api/admin/preapproved-wastes) --------------
// `wastes.waste_type_id` = catálogo `PREAPPROVED` -- residuos de referencia
// que una organización Gestor declara y AUTO-APRUEBA de una vez (RN-191, ver
// docblock completo de `PreapprovedWasteController`), sin pasar por el ciclo
// normal `waste_treatment_approvals` (solicitud/evaluación técnica/
// comercial). Acceso DUAL, mismo mecanismo EXACTO que AdminOrganizationalArea/
// AdminBranchTreatment: platform staff gestiona los de TODAS las
// organizaciones Gestor (filtro `organization_id` OPCIONAL); un admin de
// tenant solo ve/gestiona los de la SUYA -- si su organización no tiene la
// capacidad `can_treat_waste`, el listado vuelve VACÍO (200), NO un 403 (ver
// docblock de `index()` en el backend, criterio anti-oráculo deliberado).

// Fila de la `WasteTreatmentApproval` auto-aprobada asociada -- SIEMPRE
// exactamente una por residuo preaprobado (creada en la misma transacción de
// `store()`), nace con AMBOS ejes `APPROVED`. `technical_approved_by`/
// `commercial_approved_by` SOLO vienen en `show()` (no en `index()`).
export type PreapprovedWasteApproval = {
  id: number
  branch_treatment_id: number
  unit_price: string | null
  currency: string
  billing_unit: string
  minimum_quantity: string | null
  maximum_quantity: string | null
  requires_lab_analysis: boolean
  requires_sds: boolean
  requires_special_transport: boolean
  requires_special_ppe: boolean
  restrictions: string | null
  valid_from: string | null
  valid_until: string | null
  technical_status: TreatmentApprovalTechnicalStatus
  commercial_status: TreatmentApprovalCommercialStatus
  is_active: boolean
  branch_treatment: TreatmentApprovalBranchTreatmentRef
  technical_approved_by?: AdminActorRef | null
  commercial_approved_by?: AdminActorRef | null
}

// GET /api/admin/preapproved-wastes -- fila tal como la expone `index()`:
// SIEMPRE con `wasteStreamAssignments.wasteStream`/`wasteUnCodes.unCode`/
// `treatmentApprovals.branchTreatment.{treatment,branch}` eager-cargados.
// `organization` SOLO viaja cuando la respuesta mezcla organizaciones
// (platform staff sin filtro de `organization_id`) -- mismo criterio que
// `AdminWaste`/`AdminOrganizationalArea`. Los 3 campos de relación son
// OPCIONALES (`?`) porque `activate()`/`deactivate()` devuelven
// `waste->fresh()` SIN relaciones -- ver `activatePreapprovedWaste()`/
// `deactivatePreapprovedWaste()` en api.ts.
export type AdminPreapprovedWaste = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  organization_id: number
  branch_id: number | null
  waste_category_id: number | null
  code: string | null
  name: string
  description: string | null
  physical_state_id: number | null
  measurement_unit_id: number
  average_weight: number | string | null
  generation_frequency_id: number | null
  requires_special_transport: boolean
  requires_special_ppe: boolean
  requires_characterization: boolean
  requires_sds: boolean
  is_active: boolean
  created_at: string
  updated_at: string
  organization?: { id: number; legal_name: string; tax_id?: string }
  waste_stream_assignments?: AdminWasteStreamAssignment[]
  waste_un_codes?: AdminWasteUnCodeAssignment[]
  treatment_approvals?: PreapprovedWasteApproval[]
}

// GET /api/admin/preapproved-wastes/{waste} -- ver
// `PreapprovedWasteController::show()`. TODAS las relaciones vienen SIEMPRE
// eager-cargadas (a diferencia de `AdminPreapprovedWaste`, aquí no son
// opcionales), incluida la clasificación completa y `technical_approved_by`/
// `commercial_approved_by` de la aprobación.
export type AdminPreapprovedWasteDetail = Omit<
  AdminPreapprovedWaste,
  'organization' | 'waste_stream_assignments' | 'waste_un_codes' | 'treatment_approvals'
> & {
  organization: { id: number; legal_name: string; tax_id?: string }
  waste_category: AdminWasteCategory | null
  physical_state: AdminPhysicalState | null
  measurement_unit: AdminMeasurementUnit
  generation_frequency: AdminGenerationFrequency | null
  waste_stream_assignments: AdminWasteStreamAssignment[]
  waste_un_codes: AdminWasteUnCodeAssignment[]
  // Características de peligrosidad del preaprobado (decisión del usuario
  // 2026-11-03, editables igual que en el asistente de declaración).
  waste_hazard_characteristics: AdminWasteHazardCharacteristicAssignment[]
  treatment_approvals: PreapprovedWasteApproval[]
  // Spec 004 (FR-016b): ficha de seguridad opcional del preaprobado. Opcional
  // en el tipo por compatibilidad con respuestas anteriores al cambio.
  sds_file?: SdsFileSummary | null
}

// POST /api/admin/preapproved-wastes -- ver
// `PreapprovedWasteController::store()`/`wasteValidationRules()`/
// `approvalValidationRules()`. `organization_id` SOLO viaja si el actor es
// `is_platform_staff` (REQUERIDO en ese caso), mismo criterio que
// `CreateWastePayload`/`CreateBranchTreatmentPayload`. `approval.*` va
// ANIDADO (no aplanado), ver docblock de `approvalValidationRules()` en el
// backend. El backend exige al menos una corriente Y/A o un
// código UN (422 en `waste_stream_ids` si ambos arrays vienen vacíos).
//
// Decisión del usuario 2026-11-03: creación Y edición se alinean con el
// asistente de declaración (WasteWizard.tsx), porque los preaprobados son la
// base para que los Generadores declaren sus residuos. Se retiraron
// `average_weight`, las 4 casillas del residuo (`requires_special_transport`/
// `requires_special_ppe`/`requires_characterization`/`requires_sds`) y todos
// los términos comerciales de `approval` (queda solo `branch_treatment_id`).
// Se agregó `hazard_characteristic_ids` (opcional, catálogo
// `hazard_characteristics`).
export type CreatePreapprovedWastePayload = {
  organization_id?: number
  waste_category_id?: number
  code?: string
  name: string
  description?: string
  physical_state_id?: number
  measurement_unit_id?: number
  generation_frequency_id?: number
  waste_stream_ids?: number[]
  un_code_ids?: number[]
  hazard_characteristic_ids?: number[]
  approval: { branch_treatment_id: number }
}

// PUT /api/admin/preapproved-wastes/{waste} -- mismos campos MENOS
// `organization_id`/`waste_type_id` (inmutables tras crear); TODOS
// `sometimes` en el backend, incluido `approval.branch_treatment_id`.
// `hazard_characteristic_ids`, si viaja, REEMPLAZA el conjunto completo.
export type UpdatePreapprovedWastePayload = Partial<
  Omit<CreatePreapprovedWastePayload, 'organization_id' | 'approval'>
> & {
  approval?: Partial<CreatePreapprovedWastePayload['approval']>
}

// ---- Motor de Workflow genérico (workflows / CU-021 "Configurar Workflow") -
// Ver docblock completo de `WorkflowController`/`WorkflowPolicy` en el
// backend. Solo `entity_type=TREATMENT` tiene datos reales sembrados hoy
// (WorkflowSeeder, 11 `respel_statuses` / 17 `workflow_transitions` sobre el
// BASE "RESPEL") -- el resto de valores de `WorkflowEntityType` está
// reservado para módulos futuros, ninguno con pantalla propia todavía.
export type WorkflowEntityType =
  | 'WASTE'
  | 'SERVICE'
  | 'TRANSPORT'
  | 'MANIFEST'
  | 'CERTIFICATE'
  | 'CONCILIATION'
  | 'TREATMENT'
  | 'ORGANIZATION'
  | 'BRANCH'
  | 'CONTACT'
  | 'SCHEDULING'
  | 'DOCUMENT'
  // Spec 020 (research R2): distribución de pesos de descargue, flujo único.
  | 'WEIGHT_DISTRIBUTION'

export type WorkflowVersionStatus = 'DRAFT' | 'PUBLISHED'

// GET /api/admin/respel-statuses -- catálogo de solo lectura de
// `respel_statuses` (ver `RespelStatusController::index()`). Cierra el gap de
// contrato que existía en el lote anterior: antes `WorkflowTransition` solo
// exponía el código crudo (`from_status_code`/`to_status_code`), sin forma de
// resolver nombre/orden/flags -- ahora este catálogo existe y, además,
// `WorkflowTransition::fromStatus()`/`toStatus()` lo embeben directamente en
// cada transición (ver `AdminWorkflowTransition.from_status`/`to_status`
// abajo).
export type AdminRespelStatus = {
  id: number
  code: string
  name: string
  description: string | null
  sort_order: number
  is_initial: boolean
  is_final: boolean
  is_approved_status: boolean
  is_rejected_status: boolean
  color_hex: string | null
  icon: string | null
  is_active: boolean
}

export type AdminWorkflowTransitionRoleAssignment = {
  id: number
  role_id: number | null
  business_role_id: number | null
  role: { id: number; code: string; name: string } | null
  business_role: { id: number; code: string; name: string } | null
}

// `rule_type`/`rule_definition`/`error_message` -- `WorkflowController` los
// devuelve (eager-cargados en `show()`) pero NO tiene forma de crearlos ni
// editarlos (`storeTransition()`/`updateTransition()` no validan ningún
// campo `rules`, ver docblock del controller) -- de solo lectura en la UI,
// sin formulario asociado.
export type AdminWorkflowTransitionRule = {
  id: number
  rule_type: string
  rule_definition: Record<string, unknown> | null
  error_message: string | null
}

export type AdminWorkflowTransition = {
  id: number
  uuid: string
  workflow_version_id: number
  from_status_code: string
  to_status_code: string
  is_automatic: boolean
  requires_approval: boolean
  // Gap de contrato cerrado (backend, `WorkflowTransition::fromStatus()`/
  // `toStatus()`): la fila completa de `respel_statuses` viaja embebida en
  // CADA transición -- preferir esto sobre cruzar `from_status_code`/
  // `to_status_code` contra un catálogo cargado aparte, es más simple y
  // siempre consistente con la transición concreta que se está mostrando.
  from_status?: AdminRespelStatus | null
  to_status?: AdminRespelStatus | null
  roles?: AdminWorkflowTransitionRoleAssignment[]
  rules?: AdminWorkflowTransitionRule[]
}

// Gap de contrato cerrado (backend, `WorkflowController::show()`): ahora se
// eager-carga el mismo detalle completo (`roles`/`rules`/`fromStatus`/
// `toStatus`) para TODAS las versiones (`versions[]`), no solo
// `current_version` -- `transitions` ya no es opcional/"desconocido", viene
// SIEMPRE como array (posiblemente vacío) para cualquier versión de
// `AdminWorkflowDetail.versions`.
export type AdminWorkflowVersion = {
  id: number
  uuid: string
  workflow_id: number
  version_number: number
  status: WorkflowVersionStatus
  published_at: string | null
  published_by: number | null
  created_by: number | null
  created_at: string
  transitions: AdminWorkflowTransition[]
}

// `tenant_organization` (gap de contrato cerrado, `WorkflowController::
// index()`/`show()` ahora eager-cargan `tenantOrganization:id,legal_name`
// en AMBOS métodos) -- disponible tanto en el listado como en el detalle,
// por eso vive en el tipo base en vez de solo en `AdminWorkflowDetail`.
export type AdminWorkflow = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  code: string
  name: string
  description: string | null
  entity_type: WorkflowEntityType
  is_system: boolean
  is_active: boolean
  current_version_id: number | null
  created_at: string
  updated_at: string
  current_version?: AdminWorkflowVersion | null
  tenant_organization?: { id: number; legal_name: string } | null
}

// GET /api/admin/workflows/{workflow} -- ver `WorkflowController::show()`.
// Todas las entradas de `versions` (no solo `current_version`) traen el
// detalle completo de sus transiciones (ver AVISO en `AdminWorkflowVersion`
// arriba).
export type AdminWorkflowDetail = AdminWorkflow & {
  versions: AdminWorkflowVersion[]
}

export type CreateWorkflowTransitionRolePayload = {
  role_id?: number | null
  business_role_id?: number | null
}

// POST /api/admin/workflows/{workflow}/transitions -- ver
// `WorkflowController::validateTransitionPayload()`. `from_status_code`/
// `to_status_code` deben existir en `respel_statuses` (código EXACTO,
// prefijado -- `TECH_*`/`COM_*`, ver `RespelStatusSeeder`).
export type CreateWorkflowTransitionPayload = {
  from_status_code: string
  to_status_code: string
  is_automatic?: boolean
  requires_approval?: boolean
  roles?: CreateWorkflowTransitionRolePayload[]
}

// PUT /api/admin/workflows/{workflow}/transitions/{transition} --
// `from_status_code`/`to_status_code` NUNCA viajan aquí (inmutables tras
// crear, ver `WorkflowController::updateTransition()` -- solo
// is_automatic/requires_approval/roles).
export type UpdateWorkflowTransitionPayload = {
  is_automatic?: boolean
  requires_approval?: boolean
  roles?: CreateWorkflowTransitionRolePayload[]
}

// ---- Solicitudes de Servicio (/api/admin/service-requests) ---------------
// Fase 1b (D-S01/D-S02/D-S04/D-S06/D-S09/D-S12/D-S25/D-S27, backend cerrado
// -- 1111 tests Pest, revisión de seguridad -- ver docblock completo de
// `ServiceRequestController`/`ServiceRequestPolicy`). Acceso NO simétrico
// (distinto de todo lo demás en este archivo): el Generador dueño
// (`organization_id`) ve/edita/cancela su propia solicitud completa; un
// Gestor con AL MENOS UN ítem asignado (vía
// `waste_treatment_approval.organization_id`) puede VER la solicitud
// completa pero solo EVALUAR (aprobar/rechazar) sus propios ítems -- nunca
// los de otro Gestor en la misma solicitud.
//
// `priority`/`request_source` -- AVISO: columnas VARCHAR libres
// (`priority varchar(20)`, `request_source varchar(30)`), SIN catálogo FK
// ni whitelist server-side (`ServiceRequestController::headerValidationRules()`
// solo valida `string|max:N`). Los 4 valores de prioridad (LOW/MEDIUM/HIGH/
// CRITICAL) y el default de origen (PORTAL) se tomaron LITERALMENTE del
// Figma "Solicitud de Servicio" (fileKey pX6vqXxnJ66YSIYpE7v9pV, node
// 635:5846 en adelante) -- no están confirmados como catálogo canónico en
// Notion/esquema-bd, señalado como flag explícito en el resumen del lote.
export type ServiceRequestPriority = 'LOW' | 'MEDIUM' | 'HIGH' | 'CRITICAL'

export type AdminServiceStatus = {
  id: number
  code: string
  name: string
  sequence_order: number
  is_initial_status: boolean
  is_terminal_status: boolean
  is_system_status: boolean
  blocks_editing: boolean
}

// `service_item_statuses` (D-S10) -- catálogo SEPARADO de `service_statuses`,
// viabilidad de recolección de UN ítem individual.
export type AdminServiceItemStatus = {
  id: number
  code: string
  name: string
}

// GET /api/admin/cancellation-reasons -- ver
// `CancellationReasonController::index()`. Catálogo de solo lectura (D-S09),
// gateado por `service_requests.read` (NO `isPlatformStaff()`, ver docblock
// del controller) -- accesible a CUALQUIER actor ya autorizado a operar
// sobre Solicitudes de Servicio (p. ej. el Generador dueño que va a cancelar
// su propia solicitud), no solo platform staff. Cierre del GAP DE CONTRATO
// señalado en el resumen del lote anterior de wizard/detalle de Solicitudes
// de Servicio (2026-07-19) -- ver `fetchCancellationReasons()` y el selector
// ya habilitado en `ServiceRequestDetailScreen.tsx`. `is_other=true` exige
// `cancellation_details` no vacío (RN-SOL-009, ver
// `ServiceRequestController::cancel()`) -- la UI lo refleja como campo
// obligatorio solo cuando el motivo seleccionado tiene esta bandera.
export type AdminCancellationReason = {
  id: number
  code: string
  name: string
  is_other: boolean
  is_system: boolean
  is_active: boolean
}

// Ítem COMPLETO -- lo que ve el Generador dueño/platform staff siempre, y
// lo que ve un Gestor SOLO para sus propios ítems (`isEvaluableBy()`). Los
// snapshots (`waste_name_snapshot`/`waste_code_snapshot`/`treatment_snapshot`)
// son la copia congelada al crear el ítem -- las relaciones `waste`/
// `waste_treatment_approval` reflejan el estado ACTUAL (pueden divergir del
// snapshot si el residuo o la aprobación cambiaron después).
export type AdminServiceRequestItem = {
  id: number
  uuid: string
  service_request_id: number
  item_sequence: number
  waste_id: number
  waste_treatment_approval_id: number | null
  waste_name_snapshot: string
  waste_code_snapshot: string | null
  treatment_snapshot: string | null
  estimated_quantity: number | string | null
  actual_quantity: number | string | null
  estimated_weight: number | string | null
  actual_weight: number | string | null
  measurement_unit_id: number | null
  packaging_type: string | null
  physical_state_id: number | null
  is_stackable: boolean
  requires_forklift: boolean
  requires_isolation: boolean
  height: number | string | null
  width: number | string | null
  length: number | string | null
  calculated_volume: number | string | null
  item_status_id: number
  observations: string | null
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  waste?: { id: number; name: string; code: string | null; organization_id: number }
  // A2 (spec 006, FR-013): para el Generador con intermediario no viene
  // `branch_treatment`; viene `treatment` y `organization` = el Subgestor.
  waste_treatment_approval?: {
    id: number
    organization: { id: number; legal_name: string }
    branch_treatment?: { id: number; treatment: { id: number; name: string } | null } | null
    treatment?: { id: number; name: string }
  } | null
  item_status?: AdminServiceItemStatus
  measurement_unit?: AdminMeasurementUnit | null
  physical_state?: AdminPhysicalState | null
  // Spec 014 (US5, FR-035, FR-036, contracts §3): "Incluido en sitio a
  // solicitud del Generador" y su retiro antes de Recogido.
  added_on_site?: { at: string; by: { name: string | null } } | null
  withdrawn?: { at: string; reason: string | null } | null
  // Spec 025 (FR-016, contracts §12): estado de tratamiento del residuo para
  // el generador y el Subgestor (sin evidencias ni observaciones del gestor).
  // Null si aún no hay distribución confirmada o si lo trata otro gestor
  // (Clarification 15); la pantalla muestra "—".
  // Spec 028 (FR-015, R6): suma `CERTIFIED`.
  treatment_status?: 'PENDING' | 'IN_PROGRESS' | 'TREATED' | 'CERTIFIED' | null
  treated_from?: string | null
  treated_until?: string | null
  // Spec 028 (FR-019, FR-024, FR-025, contracts §5): resumen de cantidades
  // por etapa (solo las claves que ve el actor; `null` = aún no ocurre) y
  // las etapas que el actor puede corregir a mano.
  quantities?: WasteQuantities
  can_correct?: CorrectableQuantityStage[]
  // Spec 028 (Clarification 13): GROUPED si alguna parte está en un agrupado; null sin lote.
  lot_kind?: 'GROUPED' | 'PER_WASTE' | null
}

// Hallazgo Media (especialista-seguridad, revisión de
// `ServiceRequestController::show()`, 2026-07-19): un Gestor ajeno a un
// ítem lo ve REDUCIDO a esto (existencia sin identidad/cantidad/tratamiento)
// -- distinguir de `AdminServiceRequestItem` con `'waste_id' in item`
// (ver `isFullServiceRequestItem()` en ServiceRequestDetailScreen.tsx).
export type AdminServiceRequestItemReduced = {
  id: number
  item_sequence: number
}

// Destinatario único de la solicitud (2026-08-18). Reemplaza a `D-S01`, que
// permitía dirigir una misma solicitud a VARIOS Gestores: sin un destinatario
// no había a quién notificar ni quién fuera dueño del siguiente paso.
//
// `role` distingue por dónde entra la contraparte: GESTOR es la vía directa,
// SUBGESTOR es cuando intermedió y el Gestor queda detrás.
export type ServiceRequestCounterparty = {
  id: number
  legal_name: string
  tax_id: string
  role: 'GESTOR' | 'SUBGESTOR'
  ready_wastes_count: number
  // Spec 011 (FR-015): bloqueo de cartera con el Generador. Se muestra
  // marcado y no se puede escoger; el backend responde 422 en
  // `counterparty_organization_id` si se intenta igual.
  cartera_blocked: boolean
}

// Residuos que pueden entrar a una solicitud dirigida a una contraparte
// concreta. La atribución la resuelve el backend (misma regla que valida
// `store()`), no el cliente.
export type EligibleWasteForCounterparty = {
  waste: { id: number; name: string; code: string | null; waste_category: { id: number; name: string } | null }
  approvals: {
    id: number
    gestor_organization_id: number
    gestor_name: string | null
    treatment_name: string | null
  }[]
}

export type AdminServiceRequest = {
  // Spec 012 (FR-007): estado de programación, solo en una solicitud Aprobada.
  scheduling_status?: ServiceRequestSchedulingStatus | null
  unscheduled_items_count?: number | null
  id: number
  uuid: string
  organization_id: number
  // `null` solo en solicitudes ANTERIORES al destinatario único: la columna es
  // nullable en base de datos por las filas existentes, pero obligatoria al
  // crear.
  counterparty_organization_id: number | null
  gestor_organization_id: number | null
  counterparty_organization?: { id: number; legal_name: string } | null
  branch_id: number
  request_code: string
  service_status_id: number
  requested_at: string
  requested_collection_date: string | null
  estimated_ready_date: string | null
  scheduled_collection_date: string | null
  estimated_total_weight: number | string | null
  estimated_total_volume: number | string | null
  measurement_unit_id: number | null
  packaging_type: string | null
  requires_lift_platform: boolean
  requires_audit: boolean
  requires_photo_record: boolean
  requires_container_return: boolean
  estimated_height: number | string | null
  estimated_width: number | string | null
  estimated_length: number | string | null
  observations: string | null
  request_source: string
  priority: string
  requested_by: number | null
  cancellation_reason_id: number | null
  cancellation_details: string | null
  cancelled_by: number | null
  cancelled_at: string | null
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  organization?: { id: number; legal_name: string }
  branch?: { id: number; name: string }
  service_status?: AdminServiceStatus
  // ---- Spec 011 (data-model.md, contracts/api.md) ----
  // Servicio exclusivo (FR-029/FR-030). Editable solo en Borrador.
  is_exclusive_service: boolean
  // Motivo del rechazo (FR-002), en cualquier paso.
  rejection_reason: string | null
  // Aprobación del Subgestor (primer paso de la cadena).
  intermediary_decided_at: string | null
  intermediary_decided_by_user?: ServiceRequestDecider | null
  // Decisión final (aprobación del último paso o rechazo en cualquiera). Para
  // el Generador en la cadena, `decided_by_user` llega `null` cuando decidió
  // el Gestor (máscara de la spec 006, FR-013); la fecha sí llega.
  decided_at: string | null
  decided_by_user?: ServiceRequestDecider | null
  // Organización a la que le toca decidir el paso actual; `null` si no hay
  // paso pendiente. Para el Generador en el paso del Gestor llega el id del
  // Subgestor (máscara).
  pending_decider_organization_id: number | null
  requires_intermediary_approval: boolean
  // Paso en que se rechazó (FR-024): `INTERMEDIARY` = el Subgestor,
  // `FINAL` = el Gestor (o el único paso de la vía directa).
  rejected_step: ServiceRequestRejectedStep | null
}

// Spec 011: quien decidió un paso (`{id, username}`, no `name`).
export type ServiceRequestDecider = { id: number; username: string }

export type ServiceRequestRejectedStep = 'INTERMEDIARY' | 'FINAL'

// GET /api/admin/service-requests/{id} -- ver docblock de
// `ServiceRequestController::show()`. `items` es POLIMÓRFICO según quién
// pregunta (ver `AdminServiceRequestItem`/`AdminServiceRequestItemReduced`
// arriba) -- `other_items_count` SOLO viene presente cuando la respuesta
// está reducida (un Gestor con ítems ajenos en la misma solicitud), nunca
// para el Generador dueño ni platform staff.
export type AdminServiceRequestDetail = Omit<AdminServiceRequest, 'organization' | 'branch' | 'service_status'> & {
  organization: { id: number; legal_name: string }
  // Destinatario (2026-08-18). `null` solo en solicitudes anteriores al cambio.
  counterparty_organization?: { id: number; legal_name: string } | null
  gestor_organization?: { id: number; legal_name: string } | null
  branch: { id: number; name: string }
  service_status: AdminServiceStatus
  cancellation_reason: AdminCancellationReason | null
  measurement_unit: AdminMeasurementUnit | null
  requested_by_user?: { id: number; username: string } | null
  items: Array<(AdminServiceRequestItem | AdminServiceRequestItemReduced) & { is_scheduled?: boolean }>
  other_items_count?: number
  // Spec 012 (FR-007): solo en una solicitud Aprobada.
  scheduling_status?: ServiceRequestSchedulingStatus | null
  unscheduled_items_count?: number | null
  // Spec 012 (FR-018, D9): solo para el Generador dueño.
  collections?: ServiceRequestCollection[]
}

export type ServiceRequestSchedulingStatus = 'UNSCHEDULED' | 'PARTIAL' | 'SCHEDULED'

// `GeneratorCollectionsView.php`: sin código de recorrido ni otras paradas;
// `plant` SOLO en el flujo directo (en la cadena no viene, D9).
export type ServiceRequestCollection = {
  transport_schedule_id: number
  date: string | null
  pickup_window_start: string | null
  pickup_window_end: string | null
  status: 'CONFIRMED' | 'IN_ROUTE' | 'COLLECTED' | 'NOT_COLLECTED' | 'CANCELLED'
  vehicle: { plate_number: string } | null
  driver: { full_name: string } | null
  items: Array<{ waste_service_request_item_id: number; scheduled_quantity: number | null; actual_quantity: number | null }>
  not_collected_reason: string | null
  reception: { status: string; date: string | null; start_at: string | null; end_at: string | null } | null
  plant?: { name: string; address: string | null } | null
  // Spec 013 (T063, P9): `can_sign` = firma remota del encargado disponible.
  manifest_load?: {
    id: number
    manifest_number: string
    status: { code: string; name: string } | null
    pdf_available: boolean
    can_sign: boolean
  } | null
}

export type ServiceRequestItemPayload = {
  waste_id: number
  waste_treatment_approval_id?: number
  estimated_quantity?: number
  measurement_unit_id?: number
  packaging_type?: string
  physical_state_id?: number
  is_stackable?: boolean
  requires_forklift?: boolean
  requires_isolation?: boolean
  height?: number
  width?: number
  length?: number
  calculated_volume?: number
  observations?: string
  metadata?: Record<string, unknown>
}

// POST /api/admin/service-requests -- ver `ServiceRequestController::store()`.
// `organization_id` SOLO se manda si el actor es platform staff (REQUERIDO
// en ese caso), mismo criterio que `CreateWastePayload`. `items` es
// OBLIGATORIO desde la creación (`required|array|min:1` en el backend) --
// a diferencia del wizard de Residuos, NO existe un Borrador de cabecera
// sin ítems: `ServiceRequestWizard.tsx` por eso solo llama a este endpoint
// al final del asistente (Paso 6), nunca progresivamente por paso.
export type CreateServiceRequestPayload = {
  organization_id?: number
  // OBLIGATORIO desde 2026-08-18. NO existe en `UpdateServiceRequestPayload` a
  // propósito: cambiar el destinatario de una solicitud ya creada invalidaría
  // sus ítems, atados a las evaluaciones de ESA contraparte -- el backend lo
  // rechaza explícitamente en `update()`.
  counterparty_organization_id: number
  branch_id: number
  requested_collection_date?: string
  estimated_ready_date?: string
  estimated_total_weight?: number
  estimated_total_volume?: number
  measurement_unit_id?: number
  packaging_type?: string
  requires_lift_platform?: boolean
  requires_audit?: boolean
  requires_photo_record?: boolean
  requires_container_return?: boolean
  estimated_height?: number
  estimated_width?: number
  estimated_length?: number
  observations?: string
  request_source?: string
  priority?: string
  metadata?: Record<string, unknown>
  // Spec 011 (FR-029): servicio exclusivo, solo editable en Borrador.
  is_exclusive_service?: boolean
  items: ServiceRequestItemPayload[]
}

// PUT /api/admin/service-requests/{id} -- ver `ServiceRequestController::update()`.
// SOLO campos de cabecera, y SOLO mientras `service_status.code === 'DRAFT'`
// -- el backend NO expone sync de ítems aquí (AVISO ya documentado en el
// docblock del controller), `items` no existe en este payload a propósito.
export type UpdateServiceRequestPayload = Partial<Omit<CreateServiceRequestPayload, 'organization_id' | 'items'>>

// POST /api/admin/service-requests/{id}/cancel -- ver
// `ServiceRequestController::cancel()`. `cancellation_reason_id` debe
// existir en `cancellation_reasons` (activo) -- poblado desde
// `fetchCancellationReasons({ activeOnly: true })` (gap de contrato ya
// cerrado, 2026-07-19, ver docblock de `AdminCancellationReason`).
export type CancelServiceRequestPayload = {
  cancellation_reason_id: number
  cancellation_details?: string
}

// ---- Programación de Recolección (/api/admin/transport-schedules) --------
// Módulo Programación Logística, Fase 2a (D-PRG-01 a D-PRG-14, backend
// cerrado -- 1177 tests Pest, revisión de seguridad -- ver docblock completo
// de `TransportScheduleController`/`TransportSchedulePolicy`). Acceso DUAL
// SIMPLE (a diferencia de `AdminServiceRequest`, sin acceso cruzado):
// `organization_id` es SIEMPRE la organización que PROGRAMA (Gestor/
// Subgestor, o el Generador con doble rol GENERATOR+TRANSPORTER en
// autotransporte) -- mismo criterio tenant-vs-platform-staff que
// `AdminVehicle`/`AdminBranch`.
//
// GAP DE CONTRATO explícito (2026-07-19, ver resumen del lote): NO existe
// todavía un `TransportPersonnelController` (sin rutas `/api/admin/
// transport-personnel`, sin permiso `transport_personnel.*` sembrado en
// `PermissionSeeder`) NI un `TransportRouteController` (sin rutas `/api/
// admin/transport-routes`, `assignToRoute()` exige un `transport_route_id`
// que hoy no hay forma de listar ni crear desde el frontend). Ambos
// controllers quedan delegados al backend -- no se inventa un contrato de
// CRUD para ninguno de los dos. Efecto práctico: `transport_personnel_id`
// se captura como un campo numérico temporal en
// `CreateTransportScheduleForm.tsx` (sin selector real), y la agrupación en
// rutas (CU-059, "dispatch board") NO se construye en este lote.
export type AdminTransportStatus = {
  id: number
  code: string
  name: string
  description: string | null
  sort_order: number
  is_initial: boolean
  is_final: boolean
  requires_schedule: boolean
  requires_vehicle: boolean
  requires_load_manifest: boolean
  requires_unload_manifest: boolean
  color_hex: string | null
  icon: string | null
  is_active: boolean
}

// Fila de `GET /api/admin/transport-schedules` -- ver
// `TransportScheduleController::index()`, que eager-carga exactamente estas
// 5 relaciones (columnas mínimas cada una).
export type AdminTransportSchedule = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  organization_id: number
  waste_service_request_id: number
  schedule_number: string
  source_branch_id: number
  destination_branch_id: number
  vehicle_id: number
  transport_personnel_id: number
  responsible_user_id: number | null
  scheduled_pickup_at: string
  pickup_window_start: string | null
  pickup_window_end: string | null
  priority: string
  estimated_weight_kg: number | string | null
  estimated_volume_m3: number | string | null
  planned_distance_km: number | string | null
  planned_duration_minutes: number | null
  requires_special_handling: boolean
  observations: string | null
  version_number: number
  parent_schedule_id: number | null
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  organization?: { id: number; legal_name: string }
  waste_service_request?: { id: number; request_code: string }
  transport_status?: AdminTransportStatus
  vehicle?: { id: number; plate_number: string }
  source_branch?: { id: number; name: string }
  destination_branch?: { id: number; name: string }
  // Spec 012: recorrido del planificador al que pertenece la recolección
  // (`null` si no está en ninguno). Las que tienen recorrido no se asignan
  // desde el Tablero de Despacho viejo (el backend responde 422).
  collection_route?: { id: number; route_code: string } | null
}

// Fila de `GET /api/admin/transport-schedules/locality-summary` -- vista
// "Programación por Localidad" (mapa de Bogotá). Incluye TODAS las
// programaciones del día (canceladas incluidas, ver docblock del
// controller) -- el panel derecho las distingue con badge de estado, no
// las oculta del conteo.
export type AdminTransportScheduleLocalitySummary = {
  locality_id: number
  count: number
}

// Ítem de la programación (`transport_schedule_items`) -- ver migración
// `create_transport_schedule_items_table` (esquema-bd).
export type AdminTransportScheduleItem = {
  id: number
  uuid: string
  transport_schedule_id: number
  waste_service_request_item_id: number
  waste_id: number
  scheduled_quantity: number | string
  measurement_unit_id: number | null
  estimated_weight_kg: number | string | null
  estimated_volume_m3: number | string | null
  container_quantity: number | null
  packaging_type: string | null
  length_cm: number | string | null
  width_cm: number | string | null
  height_cm: number | string | null
  requires_special_handling: boolean
  observations: string | null
  is_active: boolean
  metadata: Record<string, unknown> | null
  waste?: { id: number; name: string; code: string | null }
  measurement_unit?: AdminMeasurementUnit | null
}

// GET /api/admin/transport-schedules/{id} -- ver
// `TransportScheduleController::show()`. A diferencia de la fila de
// index(), TODAS las relaciones vienen SIEMPRE eager-cargadas.
// `transport_personnel.person` es la relación 1:1 real (ver docblock de
// `TransportPersonnel`) -- se tipa con el subconjunto mínimo de columnas de
// `Person` que la UI necesita, sin asumir un accessor `full_name` (Person no
// lo expone como atributo propio en esta relación, a diferencia de
// `AdminPersonInfo`).
export type AdminTransportScheduleDetail = Omit<
  AdminTransportSchedule,
  'organization' | 'waste_service_request' | 'transport_status' | 'vehicle' | 'source_branch' | 'destination_branch'
> & {
  organization: { id: number; legal_name: string }
  waste_service_request: { id: number; request_code: string; organization_id: number }
  transport_status: AdminTransportStatus
  source_branch: { id: number; name: string }
  // Spec 012 (R15): NULL-able -- una recolección de recorrido en Borrador aún
  // sin descargue asignado.
  destination_branch: { id: number; name: string } | null
  vehicle: AdminVehicle
  transport_personnel: {
    id: number
    license_number: string
    license_category: string | null
    has_hazmat_permit: boolean
    person: { id: number; first_name: string; last_name: string; document_number?: string }
  }
  responsible_user: { id: number; username: string } | null
  items: AdminTransportScheduleItem[]
  route_stop: { id: number; stop_sequence: number; transport_route: { id: number; route_code: string } } | null
  // Spec 012 (FR-033): el recorrido al que pertenece; solo se gestiona allí.
  collection_route?: { id: number; route_code: string } | null
}

export type TransportScheduleItemPayload = {
  waste_service_request_item_id: number
  scheduled_quantity: number
  measurement_unit_id?: number
  estimated_weight_kg?: number
  estimated_volume_m3?: number
  container_quantity?: number
  packaging_type?: string
  length_cm?: number
  width_cm?: number
  height_cm?: number
  requires_special_handling?: boolean
  observations?: string
  metadata?: Record<string, unknown>
}

// POST /api/admin/transport-schedules -- ver
// `TransportScheduleController::store()`/`headerValidationRules()`.
// `vehicle_id`/`transport_personnel_id` son OBLIGATORIOS desde la creación
// (D-PRG-03) -- a diferencia de `CreateServiceRequestPayload`, aquí NO existe
// un Borrador de "solo cabecera sin recursos". `organization_id` sigue el
// mismo criterio que `CreateVehiclePayload`: solo se manda si el actor es
// platform staff (REQUERIDO en ese caso), cualquier otro actor lo IGNORA
// server-side.
export type CreateTransportSchedulePayload = {
  organization_id?: number
  waste_service_request_id: number
  vehicle_id: number
  transport_personnel_id: number
  // Auxiliar -- columna `assistant_personnel_id` agregada en paralelo por el
  // agente de backend (2026-09-30, ver `TransportScheduleCalendarScreen`);
  // nullable/opcional en el backend, mismo catálogo `transport_personnel`
  // que `transport_personnel_id` (sin distinción de rol a nivel de tabla).
  assistant_personnel_id?: number | null
  source_branch_id: number
  destination_branch_id: number
  scheduled_pickup_at: string
  pickup_window_start?: string
  pickup_window_end?: string
  priority?: string
  estimated_weight_kg?: number
  estimated_volume_m3?: number
  planned_distance_km?: number
  planned_duration_minutes?: number
  requires_special_handling?: boolean
  observations?: string
  responsible_user_id?: number
  metadata?: Record<string, unknown>
  items: TransportScheduleItemPayload[]
}

// PUT /api/admin/transport-schedules/{id} -- ver
// `TransportScheduleController::update()`. Editable SOLO mientras
// `transport_status.code` sea `BOR`/`PEND` (D-PRG-11, el backend responde
// 422 clave "transport_status" en cualquier otro estado) -- sin `items`
// (sync de ítems fuera de alcance, mismo AVISO que
// `UpdateServiceRequestPayload`) ni `waste_service_request_id` (inmutable
// tras crear).
export type UpdateTransportSchedulePayload = Partial<
  Omit<CreateTransportSchedulePayload, 'organization_id' | 'waste_service_request_id' | 'items'>
>

// POST /api/admin/transport-schedules/{id}/route -- ver
// `TransportScheduleController::assignToRoute()`. Ver
// `TransportRouteQuickAssign.tsx`/`TransportDispatchBoardScreen.tsx` para el
// consumidor real (cierre del gap de `TransportRouteController`, 2026-07-19).
export type AssignTransportScheduleToRoutePayload = {
  transport_route_id: number
  stop_sequence?: number
}

// ---- Conductores (/api/admin/transport-personnel) -------------------------
// Cierre del GAP DE CONTRATO señalado en el lote anterior (Módulo
// Programación Logística, Fase 2a, 2026-07-19) -- ver docblock completo de
// `TransportPersonnelController`/`TransportPersonnelPolicy`. Acceso DUAL,
// mismo patrón EXACTO que `AdminVehicle`: platform staff gestiona TODOS los
// conductores de cualquier organización; un admin de tenant (o LOGÍSTICA,
// solo lectura vía `transport_personnel.read`) gestiona solo los de su
// propia organización.
export type AdminTransportPersonnel = {
  id: number
  uuid: string
  organization_id: number
  person_id: number
  license_number: string | null
  license_category: string | null
  license_expiration_date: string | null
  has_hazmat_permit: boolean
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  organization?: { id: number; legal_name: string }
  person?: { id: number; full_name: string; document_number: string }
}

// GET /api/admin/transport-personnel/{id} -- ver
// `TransportPersonnelController::show()`. A diferencia de la fila de
// index(), `person` viene SIEMPRE eager-cargada COMPLETA (sin allowlist de
// columnas) y se agregan `created_by`/`updated_by` ({id, username}).
export type AdminTransportPersonnelDetail = Omit<AdminTransportPersonnel, 'organization' | 'person'> & {
  organization: { id: number; legal_name: string }
  person: { id: number; first_name: string; last_name: string; full_name: string; document_number: string; email: string | null; phone: string | null }
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
  /**
   * Spec 014 (US3, FR-022a, contracts §4): cuenta Conductor/Auxiliar ligada a
   * la ficha (`TransportPersonnelController::withLinkedUser()`), o null.
   * T071: `status` (código del estado del usuario) e `is_operational` (cuenta
   * activa que permite confirmar y poner en ruta, misma regla que
   * `CREW_ACCOUNT_REQUIRED`, aclaraciones 30 y 36).
   */
  user?: { id: number; username: string; name: string | null; status?: string | null; is_operational?: boolean } | null
}

// POST /api/admin/transport-personnel -- ver
// `TransportPersonnelController::store()`/`validationRules()`. `person_id`
// debe pertenecer a la MISMA organización que registra al conductor
// (`people.organization_id`, columna DIRECTA -- distinta del pivote N:N
// `organization_contacts` que usa `ContactSearchResult`/`searchContacts()`,
// ver AVISO en `TransportPersonnelQuickSelect`/formulario de creación).
// `organization_id` solo se manda si el actor es platform staff (REQUERIDO
// en ese caso), mismo criterio que `CreateVehiclePayload`. `is_active`
// NUNCA viaja aquí -- el backend lo fuerza siempre a `true` en creación.
export type CreateTransportPersonnelPayload = {
  organization_id?: number
  person_id: number
  license_number?: string
  license_category?: string
  license_expiration_date?: string
  has_hazmat_permit?: boolean
  metadata?: Record<string, unknown>
}

// PUT /api/admin/transport-personnel/{id} -- mismos campos que
// `CreateTransportPersonnelPayload` MENOS `organization_id`/`person_id`
// (inmutables tras crear, el backend los ignora si vienen en el payload).
// `is_active` SÍ es editable aquí (a diferencia de `Vehicle`, que lo separa
// en `activate()`/`deactivate()` -- `transport_personnel` no tiene ese par
// de endpoints, ver docblock del controller).
export type UpdateTransportPersonnelPayload = Partial<
  Omit<CreateTransportPersonnelPayload, 'organization_id' | 'person_id'>
> & {
  is_active?: boolean
}

// ---- Rutas de Transporte (/api/admin/transport-routes) --------------------
// Cierre del GAP DE CONTRATO señalado en el lote anterior (CU-059
// "Agrupar por Zona/Ruta", 2026-07-19) -- ver docblock completo de
// `TransportRouteController`/`TransportRoutePolicy`. CRUD MÍNIMO a propósito
// (decisión de alcance del backend): solo index/show/store, SIN update()/
// cancel() -- `transport_routes` es hoy un contenedor simple sin workflow
// propio, editar/archivar una ruta queda diferido a un lote futuro.
export type AdminTransportRoute = {
  id: number
  uuid: string
  organization_id: number
  route_code: string
  name: string
  route_date: string | null
  observations: string | null
  is_active: boolean
  metadata: Record<string, unknown> | null
  created_at: string
  updated_at: string
  stops_count?: number
  organization?: { id: number; legal_name: string }
}

export type AdminTransportRouteStop = {
  id: number
  uuid: string
  transport_route_id: number
  transport_schedule_id: number
  stop_sequence: number
  observations: string | null
  transport_schedule?: { id: number; schedule_number: string; organization_id: number }
}

// GET /api/admin/transport-routes/{id} -- ver
// `TransportRouteController::show()`. `stops` viene SIEMPRE eager-cargada
// con `transportSchedule:id,schedule_number,organization_id` anidado -- es
// la ÚNICA forma de saber qué `transport_schedules` ya están agrupados en
// esta ruta (no existe un conteo/lista separada).
export type AdminTransportRouteDetail = Omit<AdminTransportRoute, 'organization'> & {
  organization: { id: number; legal_name: string }
  stops: AdminTransportRouteStop[]
}

// POST /api/admin/transport-routes -- ver
// `TransportRouteController::store()`. `route_code` se genera SIEMPRE
// server-side (`RUTA-{org}-{random8}`), nunca se acepta del cliente --
// mismo criterio que `schedule_number` de `CreateTransportSchedulePayload`.
export type CreateTransportRoutePayload = {
  organization_id?: number
  name: string
  route_date?: string
  observations?: string
  metadata?: Record<string, unknown>
}

// ---- Manifiesto de Cargue (/api/admin/manifest-loads) ----------------------
// Módulo Manifiesto de Cargue, Fase 3 (backend cerrado -- 1247 tests Pest,
// hallazgo de seguridad ya cerrado -- ver docblock completo de
// `ManifestLoadController`/`ManifestLoadPolicy`/`ManifestLoadWorkflowService`/
// `ManifestLoadSignatureService`). Acceso DUAL NO SIMÉTRICO (a diferencia de
// `AdminTransportSchedule`, mismo criterio que `AdminServiceRequest`): AMBOS
// lados (`carrier_organization_id` -- el Gestor/transportador que programó el
// transporte -- y la organización Generadora dueña de `generator_branch_id`)
// pueden VER el manifiesto, pero SOLO el lado transportador puede
// generar/cancelar/iniciar tránsito; el Generador tiene solo lectura + firmar
// como GENERATOR (ver `ManifestLoadPolicy::manage()`/`::sign()`).
//
// Grafo cubierto por este controller (ver docblock de `ManifestLoadController`):
// Draft->(generate)->Generated->(sign, automático)->PartiallySigned/Signed
// ->(startTransit)->InTransit. Cancelled alcanzable SOLO desde
// Generated/PartiallySigned. `Received`/`Closed` pertenecen al ciclo del
// futuro `manifest_unloads` (Fase 5) -- el catálogo `manifest_statuses` los
// incluye (8 valores compartidos), pero nunca aparecen en un `manifest_load`.
export type AdminManifestStatus = {
  id: number
  code: string
  name: string
  description: string | null
  sort_order: number
  is_initial: boolean
  is_final: boolean
  color_hex: string | null
  icon: string | null
  is_active: boolean
}

// ---- Spec 013: manifiesto de cargue firmado en PDF (contracts/api.md) -------
// `GET /manifest-loads` y `GET /manifest-loads/{id}` ya NO serializan el
// modelo: los arma `ManifestLoadPresenter` campo por campo (research R7.2).
// Así, fuera del flujo directo el Generador nunca recibe la planta (D9/D10,
// P1) y nadie recibe la imagen de una firma (R7.4). La web muestra lo que
// llega y no reconstruye lo que el presenter oculta.

export type ManifestLoadStatusCode =
  | 'DRAFT'
  | 'GENERATED'
  | 'PARTIALLY_SIGNED'
  | 'SIGNED'
  | 'IN_TRANSIT'
  | 'CANCELLED'
  | 'VOIDED'

export type ManifestLoadStatusRef = { code: ManifestLoadStatusCode | string; name: string }

export type ManifestLoadSignerRole = 'GENERATOR_REPRESENTATIVE' | 'DRIVER'

// P9: lo fija el servidor por la organización del actor; el cliente nunca lo manda.
export type ManifestLoadCaptureMode = 'ON_SITE' | 'REMOTE'

// Decisión del usuario 2026-11-10: lista cerrada, sin tabla de catálogo
// (`StoreManifestLoadSignatureRequest::DOCUMENT_TYPES`). Otro valor -> 422.
export const MANIFEST_SIGNER_DOCUMENT_TYPES = ['CC', 'CE', 'TI', 'PA', 'PEP', 'PPT', 'NIT'] as const
export type ManifestSignerDocumentType = (typeof MANIFEST_SIGNER_DOCUMENT_TYPES)[number]

// RN-MAN (P6, FR-021): `until` en `Y-m-d` (America/Bogota); `null` mientras
// el manifiesto no está firmado ni anulado.
export type ManifestLoadRetention = { until: string | null; expired: boolean }

export type ManifestLoadLink = { id: number; manifest_number: string; status?: ManifestLoadStatusRef | null }

// Fila de `GET /manifest-loads` y de `GET /manifest-loads/retention-expired`
// (`ManifestLoadPresenter::row()`). No trae planta.
export type ManifestLoadRow = {
  id: number
  manifest_number: string
  status: ManifestLoadStatusRef | null
  transport_schedule: { id: number; schedule_number: string } | null
  generator: { id: number; legal_name: string } | null
  branch: { id: number; name: string } | null
  carrier: { id: number; legal_name: string } | null
  vehicle: { plate_number: string | null }
  collected_at: string | null
  signed_at: string | null
  created_at: string | null
  retention: ManifestLoadRetention
  is_voided: boolean
  replaced_by: { id: number; manifest_number: string } | null
}

// Línea de la instantánea (`content_snapshot.lines`): cantidades como texto
// canónico ("120.000"), tal como las firma el Generador (R1.5).
export type ManifestLoadLine = {
  line_number: number | null
  waste: { name: string | null; code: string | null } | null
  classification: { stream: string | null; hazard: string[] } | null
  quantity: string | null
  unit: string | null
  actual_weight_kg: string | null
  actual_volume_m3: string | null
  /** Spec 014 (US5, FR-033): "Incluido en sitio a solicitud del Generador". */
  added_on_site?: boolean
}

// `content_snapshot` (`ManifestLoadIssuer::buildSnapshot()`), que llega en
// `preview` para la vista previa del panel de firma. Fuera del flujo directo
// ya viene enmascarada (`destination_plant = null`, `plant_masked = true`).
export type ManifestLoadSnapshot = {
  template_version?: string
  manifest_number: string
  generator: { legal_name: string | null; tax_id: string | null }
  branch: { name: string | null; address: string | null; municipality: string | null; address_line: string | null }
  carrier: { legal_name: string | null; tax_id: string | null }
  vehicle: { plate_number: string | null }
  driver: { full_name: string | null; document_type: string | null; document_number: string | null }
  destination_plant: { name: string; address: string | null } | null
  plant_masked: boolean
  lines: ManifestLoadLine[]
  // Spec 014 (FR-011, plantilla v3): llegada vigente al punto; no existe en v1/v2.
  arrived_at?: string | null
  collected_at: string | null
  timezone?: string
}

export type ManifestLoadSignature = {
  role: ManifestLoadSignerRole
  signer_name: string
  signer_document_type: string | null
  signer_document_number: string | null
  is_registered_contact: boolean
  signed_at: string | null
  capture_mode: ManifestLoadCaptureMode
  /**
   * Spec 014 (US6, T067, data-model §7): calidad del firmante del
   * transportador en sitio. `null` en el encargado, en la firma remota del
   * transportador y en las firmas anteriores a la spec (se rotulan "Conductor").
   */
  signer_capacity?: ManifestLoadSignerCapacity | null
  recorded_by: { id: number; name: string } | null
  // P10: solo para el personal de EcoLink; para el resto la clave no llega.
  ip_address?: string | null
  user_agent?: string | null
}

export type ManifestLoadDeliveryRecipientStatus = 'QUEUED' | 'SENT' | 'FAILED' | 'NO_EMAIL'

export type ManifestLoadDeliveryRecipient = {
  id: number
  display_name: string
  // Enmascarado (`m***@clinica.co`) para quien no es del Generador: se
  // muestra tal cual, la web no lo desenmascara.
  email: string | null
  source: string
  status: ManifestLoadDeliveryRecipientStatus | string
  sent_at: string | null
  failed_at?: string | null
  error?: string | null
}

export type ManifestLoadDelivery = {
  id: number
  kind: 'INITIAL' | 'RESEND' | string
  requested_at: string | null
  requested_by: { id: number; name: string } | null
  recipients: ManifestLoadDeliveryRecipient[]
}

export type ManifestLoadSignerCapacity = 'CONDUCTOR' | 'AUXILIAR'

/**
 * Spec 014 (US6, T067/T068, contracts §5): quién quedaría como firmante del
 * transportador si firma el usuario actual, con SUS datos (el Conductor/Auxiliar
 * en sitio, o Logística de forma remota en un reemplazo). Nunca los del otro
 * miembro de la tripulación.
 */
export type ManifestLoadCarrierSigner = {
  capture_mode: ManifestLoadCaptureMode
  signer_capacity: ManifestLoadSignerCapacity | null
  signer_name: string | null
  signer_document_type: string | null
  signer_document_number: string | null
}

export type ManifestLoadSignerDefaults = {
  person_id: number | null
  signer_name: string | null
  signer_document_type: string | null
  signer_document_number: string | null
}

/** Spec 016 (`ManifestLoadPresenter::transfersAfterGeneration()`). */
export type ManifestLoadTransfer = {
  from_plate: string | null
  to_plate: string | null
  at: string | null
  new_driver_name: string | null
}

// `GET /manifest-loads/{id}` (`ManifestLoadPresenter::for()`).
export type ManifestLoadDetail = {
  id: number
  manifest_number: string
  version: number
  status: ManifestLoadStatusRef | null
  flow: { plant_masked: boolean }
  transport_schedule: { id: number; schedule_number: string } | null
  transport_route_stop_id: number | null
  generator: { id: number; legal_name: string; tax_id: string | null } | null
  branch: { id: number; name: string; address: string | null; municipality: string | null } | null
  carrier: { id: number; legal_name: string; tax_id: string | null } | null
  vehicle: { plate_number: string | null }
  driver: { full_name: string | null; document_type: string | null; document_number: string | null }
  destination_plant: { name: string; address: string | null } | null
  // Spec 014 (FR-013): de la instantánea; null en los anteriores a la v3.
  arrived_at: string | null
  collected_at: string | null
  load_date?: string | null
  items: ManifestLoadLine[]
  signatures: ManifestLoadSignature[]
  next_signer: ManifestLoadSignerRole | null
  preview: ManifestLoadSnapshot | null
  content_hash: string | null
  document: {
    document_hash: string | null
    file_sha256: string | null
    // Cuarta ronda (M2): huella de los bytes del PDF en manifest_loads (bajo el trigger).
    // Opcional: puede no llegar todavía.
    pdf_sha256?: string | null
    file_size_bytes: number | null
    template_version: string | null
    pdf_available: boolean
  }
  retention: ManifestLoadRetention
  void: { reason: string | null; voided_at: string; voided_by: { id: number; name: string } | null } | null
  replaced_by: ManifestLoadLink | null
  replaces: ManifestLoadLink | null
  // Spec 014 (aclaración 41, T061a M5): el manifiesto es un reemplazo por
  // corrección. Opcional: puede no llegar todavía (se cae a `replaces`).
  is_replacement?: boolean
  /**
   * Spec 016 (decisión 2, FR-007, aclaración 10): transbordos del recorrido
   * posteriores a la generación, como anexo fuera del contenido firmado
   * (la huella y el PDF no cambian). Nunca trae el motivo. Opcional:
   * respuestas anteriores a la 016.
   */
  transfers?: ManifestLoadTransfer[]
  deliveries: ManifestLoadDelivery[]
  signer_defaults: ManifestLoadSignerDefaults | null
  // Quinta ronda: modo de firma del usuario actual; null = no puede firmar.
  signing_mode: ManifestLoadCaptureMode | null
  // Spec 014 (US6): null si el usuario no puede firmar como transportador.
  // Opcional: los fixtures de la 013 no lo traen.
  carrier_signer?: ManifestLoadCarrierSigner | null
  permissions: {
    can_sign: boolean
    signable_roles: ManifestLoadSignerRole[]
    can_resend: boolean
    can_download: boolean
  }
}

// POST /api/admin/manifest-loads (flujo viejo, FR-003): ya no pide el
// firmante; si llegara `generator_signer_person_id`, el backend lo ignora.
export type CreateManifestLoadPayload = {
  transport_schedule_id: number
  load_date?: string
  observations?: string
}

// POST /manifest-loads/{id}/signatures (FR-004 a FR-007, FR-020). El
// encargado va con `person_id` (contacto registrado o, en la remota, la
// persona del propio usuario) o con nombre/tipo/número libres. El conductor
// solo manda el trazo. Nunca `capture_mode` (P9).
export type CreateManifestLoadSignaturePayload = {
  role: ManifestLoadSignerRole
  expected_version: number
  signature_png: string
  content_hash?: string | null
  person_id?: number
  signer_name?: string
  signer_document_type?: ManifestSignerDocumentType
  signer_document_number?: string
}

// Quinta ronda: POST /collection-routes/{route}/stops/{stop}/issue-manifest.
export type IssueCollectionRouteStopManifestResult = {
  collection_route: import('./collectionRouteTypes').CollectionRouteDetail
  manifest_load: { id: number; manifest_number: string; status: ManifestLoadStatusRef | null }
}

// 422 de RN-193 al marcar "Descargado" (contracts "unload").
export type MissingManifest = {
  stop_id: number
  stop_sequence: number | null
  generator: string | null
  branch: string | null
  manifest_load_id: number | null
  manifest_number: string | null
  status: ManifestLoadStatusRef | null
}

// POST /collection-routes/{route}/stops/{stop}/correct-quantities (FR-011).
export type CorrectCollectionRouteStopQuantitiesResult = {
  collection_route: import('./collectionRouteTypes').CollectionRouteDetail
  voided_manifest_load: { id: number; manifest_number: string } | null
  manifest_load: { id: number; manifest_number: string; status: ManifestLoadStatusRef | null }
}

// ---- Muelles (/api/admin/branch-locations) --------------------------------
// Fase 4 "Cita de Recepción en Planta (bilateral)" -- CRUD MÍNIMO de
// "muelles" de una sede (ver docblock de la migración
// create_branch_locations_table: acotado a este subconjunto, el resto del
// DDL de canvas 2D de `esquema-bd` -- coordenadas/capacidad/riesgo/EPP -- se
// difiere a una feature futura con react-konva, NO se construye aquí).
export type AdminBranchLocation = {
  id: number
  uuid: string
  tenant_organization_id: number | null
  branch_id: number
  code: string
  name: string
  is_active: boolean
  created_at: string
  updated_at: string
  branch?: { id: number; name: string; organization_id: number }
}

// GET /api/admin/branch-locations/{id} -- ver `BranchLocationController::show()`.
export type AdminBranchLocationDetail = Omit<AdminBranchLocation, 'branch'> & {
  branch: { id: number; name: string; organization_id: number }
  created_by: AdminActorRef | null
  updated_by: AdminActorRef | null
}

export type CreateBranchLocationPayload = {
  branch_id: number
  code: string
  name: string
}

// `branch_id` deliberadamente ausente -- NO editable tras creación (ver
// docblock de `BranchLocationController::update()`).
export type UpdateBranchLocationPayload = {
  code?: string
  name?: string
  is_active?: boolean
}

// ---- Solicitudes de Descargue (/api/admin/unload-requests) ----------------
// Fase 4 "Cita de Recepción en Planta (bilateral)" -- ver docblock completo
// de `UnloadRequestController`. Acceso DUAL NO SIMÉTRICO: el lado
// TRANSPORTADOR (`carrier_organization_id`) crea/envía; el lado RECEPTOR
// (dueño de `receiving_branch_id`) aprueba/rechaza. Grafo de 4 estados
// (`unload_request_statuses`, sin agregado por ítems): Draft->(submit)->
// Submitted->(approve)->Approved / ->(reject)->Rejected.
// Spec 009: estado nuevo `INTERMEDIARY_APPROVED` ("Pendiente del Gestor") en
// la aprobación de dos pasos (destinatario Subgestor, receptora de su Gestor):
// Submitted->(approve Subgestor)->IntermediaryApproved->(approve Gestor)->Approved.
export type AdminUnloadRequestStatus = {
  id: number
  // Spec 012: CANCELLED. Spec 015 (T028a, aclaración 11): EXTERNAL y EXTERNAL_CLOSED.
  // Spec 015 (T038a/T038b, aclaración 17): RECEIVED, final de la UR de una planta de EcoLink.
  code: 'DRAFT' | 'SUBMITTED' | 'INTERMEDIARY_APPROVED' | 'APPROVED' | 'REJECTED' | 'CANCELLED' | 'EXTERNAL' | 'EXTERNAL_CLOSED' | 'RECEIVED'
  name: string
  sort_order: number
  is_initial: boolean
  is_final: boolean
  is_active: boolean
}

// Fila de `GET /api/admin/unload-requests` -- ver `UnloadRequestController::index()`,
// que eager-carga exactamente estas 4 relaciones (columnas mínimas cada una).
export type AdminUnloadRequest = {
  id: number
  uuid: string
  tenant_organization_id: number
  request_number: string
  receiving_branch_id: number
  manifest_load_id: number | null
  transport_schedule_id: number | null
  // Spec 012: NULL en las UR agrupadas de un recorrido (`transport_route_id`
  // no nulo); ahí cada línea trae su sede y su Generador.
  origin_branch_id: number | null
  transport_route_id?: number | null
  carrier_organization_id: number | null
  vehicle_id: number | null
  transport_personnel_id: number | null
  // Spec 009, T054 (decisión 13, FR-014a): auxiliar opcional, mismo catálogo
  // `transport_personnel` que el conductor y distinto de él.
  assistant_personnel_id?: number | null
  service_modality: 'COLLECTION' | 'SELF_TRANSPORT'
  estimated_arrival_at: string | null
  priority: string
  rejection_reason: string | null
  transport_discrepancy_notes: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  // Spec 009 (data-model.md): destinatario escogido por el Generador (Gestor o
  // Subgestor). NULL en las solicitudes que nacen de una programación (D-PRG-13).
  target_organization_id?: number | null
  intermediary_decided_at?: string | null
  // Campo calculado por el backend (`pendingDeciderOrganizationId()`): la
  // organización que decide el paso actual; NULL fuera de SUBMITTED /
  // INTERMEDIARY_APPROVED. El frontend lo usa para mostrar aprobar/rechazar.
  pending_decider_organization_id?: number | null
  unload_request_status?: AdminUnloadRequestStatus
  receiving_branch?: { id: number; name: string; organization_id: number }
  carrier_organization?: { id: number; legal_name: string } | null
  target_organization?: { id: number; legal_name: string } | null
  transport_schedule?: { id: number; schedule_number: string } | null
  // Spec 010 (contracts/api.md, panel de pendientes del calendario): la fila
  // agrega la cantidad total con su unidad, la placa y la organización de
  // origen (el Generador). La unidad viaja en `unit_of_measure`, como en los
  // ítems (acordado con el backend, 2026-11-07).
  total_quantity?: number | string | null
  unit_of_measure?: string | null
  vehicle?: { id?: number; plate_number: string } | null
  origin_organization?: { id: number; legal_name: string } | null
}

// Ítem de descargue (`unload_request_items`) -- ver migración
// create_unload_request_items_table (esquema-bd).
export type AdminUnloadRequestItem = {
  id: number
  uuid: string
  unload_request_id: number
  manifest_load_item_id: number | null
  waste_id: number
  requested_quantity: number | string
  unit_of_measure: string
  packaging_type: string | null
  line_number: number
  is_active: boolean
  waste?: { id: number; name: string; code: string | null }
  // Spec 012: en las UR de un recorrido, la sede y el Generador de cada línea.
  origin_branch_id?: number | null
  generator_organization_id?: number | null
  origin_branch?: { id: number; name: string; organization_id?: number } | null
  generator_organization?: { id: number; legal_name: string } | null
}

// ---- Spec 010: cita de recepción programada por la planta -----------------
// Ver specs/010-calendario-recepcion-planta/contracts/api.md. La cita la
// programa solo la planta receptora (decisión 1): nace en DRAFT (solo la ve
// la receptora), pasa a SCHEDULED al notificar por correo y, al quitarla
// estando Programada, queda CANCELLED (decisión 13). Las horas vuelven en UTC.
export type ReceptionScheduleStatus = 'DRAFT' | 'SCHEDULED' | 'CANCELLED'

// `present()` del backend, común a todas las respuestas. Para quien no es
// personal de EcoLink no viajan ids de usuario.
export type AdminReceptionSchedule = {
  id: number
  unload_request_id: number
  // Revisión de seguridad 2026-11-09 (BAJO 5, D9/D10): no viaja para el
  // Generador de una UR de recorrido que no es del flujo directo.
  receiving_branch_id?: number
  status: ReceptionScheduleStatus
  scheduled_date: string
  scheduled_start_at: string
  scheduled_end_at: string
  // Decisión 7: se movió una cita Programada y el Generador todavía no lo sabe.
  has_unnotified_changes: boolean
  last_notified_at: string | null
  last_notified_start_at: string | null
  last_notified_end_at: string | null
  is_active: boolean
  // Concurrencia optimista (/code-review): se devuelve como
  // `expected_updated_at` en PATCH, notify y DELETE; si no coincide, 409.
  updated_at: string
  unload_request: {
    id: number
    request_number: string
    service_modality: 'COLLECTION' | 'SELF_TRANSPORT'
    estimated_arrival_at: string | null
    // NULL en una UR de recorrido (varios Generadores).
    generator_organization: { id: number; legal_name: string } | null
    // Spec 012: hoy el presentador no lo envía; si llega, marca la UR de recorrido.
    transport_route_id?: number | null
  }
}

// `CHANGED` lleva el horario anterior (`previous_*`); `SCHEDULED` es el primer
// envío o un reenvío sin cambios; `CANCELLED`, la cancelación (R3, data-model).
export type ReceptionScheduleNotificationKind = 'SCHEDULED' | 'CHANGED' | 'CANCELLED' | 'MIGRATED'

export type ReceptionScheduleRecipientSource = 'CREATOR' | 'LOGISTICS' | 'ADMIN' | 'DRIVER' | 'INTERMEDIARY'

export type ReceptionScheduleRecipientStatus = 'QUEUED' | 'SENT' | 'FAILED'

// El correo llega enmascarado (primera letra, `***` y el dominio), salvo para
// el personal de EcoLink en el historial. `sent_at`/`failed_at`/`error` solo
// vienen en `GET …/notifications`.
export type ReceptionScheduleNotificationRecipient = {
  email: string
  source: ReceptionScheduleRecipientSource
  status: ReceptionScheduleRecipientStatus
  sent_at?: string | null
  failed_at?: string | null
  error?: string | null
}

export type ReceptionScheduleNotification = {
  id: number
  kind: ReceptionScheduleNotificationKind
  slot_start_at: string
  slot_end_at?: string
  previous_start_at: string | null
  previous_end_at?: string | null
  notified_at: string
  // Solo para el personal de EcoLink; NULL en la entrada migrada (decisión 17).
  notified_by?: number | null
  // Decisión 17: entrada de una cita Confirmada migrada desde el flujo
  // anterior, sin destinatarios ni autor. El presentador todavía no fija el
  // campo: se acepta `is_migrated` o `kind: 'MIGRATED'` (por confirmar).
  is_migrated?: boolean
  recipients: ReceptionScheduleNotificationRecipient[]
}

// Cuerpo de `POST unload-requests/{id}/reception-schedule`. `scheduled_date`
// es el día LOCAL de inicio (FR-019); las horas van en ISO con el offset local
// (`toLocalIsoWithOffset`, /code-review).
export type ReceptionScheduleSlotPayload = {
  scheduled_date: string
  scheduled_start_at: string
  scheduled_end_at: string
}

// `PATCH plant-reception-schedules/{id}`: la franja más el `updated_at` de la
// cita que el usuario está viendo (concurrencia optimista, 409 si cambió).
export type UpdateReceptionSchedulePayload = ReceptionScheduleSlotPayload & {
  expected_updated_at: string
}

// GET plant-reception-schedules/branches (/code-review): sedes receptoras que
// el actor puede ver en el calendario. `own`: la sede es de su organización
// (programa ahí); si no, es del lado que pide (solo lectura, decisiones 6 y 16).
export type ReceptionCalendarBranch = {
  id: number
  name: string
  organization: { id: number; legal_name: string }
  own: boolean
}

// Respuesta de `POST …/notify` y de `DELETE` sobre una cita Programada.
export type ReceptionScheduleNotifyResponse = {
  plant_reception_schedule: AdminReceptionSchedule
  notification: ReceptionScheduleNotification
}

// Formas reducidas que `UnloadRequestController::show()` devuelve para el
// vehículo y el personal de transporte (spec 009, decisión 15).
export type UnloadRequestVehicle = {
  id: number
  plate_number: string
  vehicle_type_id: number | null
  operational_status: string | null
  vehicle_type: { id: number; name: string } | null
}

export type UnloadRequestPersonnel = {
  id: number
  person_id: number
  license_number: string | null
  license_category: string | null
  license_expiration_date: string | null
  has_hazmat_permit: boolean
  person: { id: number; full_name: string; document_type: string | null; document_number: string | null }
}

// GET /api/admin/unload-requests/{id} -- ver `UnloadRequestController::show()`.
// A diferencia de la fila de `index()`, TODAS las relaciones vienen SIEMPRE
// eager-cargadas.
export type AdminUnloadRequestDetail = Omit<
  AdminUnloadRequest,
  'unload_request_status' | 'receiving_branch' | 'carrier_organization' | 'transport_schedule'
> & {
  unload_request_status: AdminUnloadRequestStatus
  receiving_branch: { id: number; name: string; organization_id: number }
  manifest_load: { id: number; manifest_number: string } | null
  transport_schedule: { id: number; schedule_number: string; organization_id: number } | null
  origin_branch: { id: number; name: string; organization_id: number } | null
  // Spec 012 (contracts/api.md): recorrido del que sale; solo para el
  // transportador, la receptora y EcoLink.
  transport_route?: { id: number; route_code: string; departure_at: string | null } | null
  carrier_organization: { id: number; legal_name: string } | null
  // Spec 009 (decisión 15, T044b, Ley 1581): forma reducida -- del vehículo
  // solo placa, tipo y estado; del personal solo licencia y nombre/documento.
  vehicle: UnloadRequestVehicle | null
  transport_personnel: UnloadRequestPersonnel | null
  // Spec 009, T054 (FR-014a).
  assistant_personnel?: UnloadRequestPersonnel | null
  items: AdminUnloadRequestItem[]
  // Spec 009 (T044e): ya no viaja quién aprobó el primer paso, solo
  // `intermediary_decided_at` (en `AdminUnloadRequest`).
  // Spec 010: cita vigente (DRAFT o SCHEDULED) con el presentador común. NULL
  // si no hay; el lado que pide nunca recibe un DRAFT (FR-003).
  active_reception_schedule: AdminReceptionSchedule | null
}

// Spec 012 (FR-018a, D4, D9, research R16): la Solicitud de Descargue
// agrupada tal como la ve UNO de sus Generadores (`UnloadRequestGeneratorView`,
// armada desde cero en el backend): solo sus líneas y su sede, sin totales,
// recorrido, notas ni auditoría. `receiving_branch` solo en el flujo directo;
// en la cadena no viene (D9). Sin acciones sobre la UR ni la cita.
export type AdminUnloadRequestGeneratorView = {
  id: number
  request_number: string
  is_generator_view: true
  unload_request_status: { code: string; name: string } | null
  service_modality: string | null
  estimated_arrival_at: string | null
  submitted_at: string | null
  carrier_organization: { id: number; legal_name: string } | null
  vehicle: { plate_number: string; vehicle_type: { id: number; name: string } | null } | null
  transport_personnel: { id: number; person: { full_name: string | null } | null } | null
  assistant_personnel: { id: number; person: { full_name: string | null } | null } | null
  origin_branch: { id: number; name: string } | null
  origin_organization: { id: number; legal_name: string } | null
  items: Array<{
    id: number
    line_number: number
    waste: { id: number; name: string; code: string | null } | null
    requested_quantity: number | null
    unit_of_measure: string | null
    packaging_type: string | null
    // Sede de origen de la línea (un Generador puede tener residuos en varias
    // sedes). Opcional: el presentador del backend aún no la manda por línea.
    origin_branch?: { id: number; name: string } | null
  }>
  active_reception_schedule: {
    status: string
    scheduled_date: string | null
    scheduled_start_at: string | null
    scheduled_end_at: string | null
  } | null
  receiving_branch?: { id: number; name: string; address: string | null; organization: { id: number; legal_name: string } | null }
}

// POST /api/admin/unload-requests -- creación MANUAL, caso "anticipada"
// (D-RCP: `manifest_load_id`/`transport_schedule_id` NUNCA se aceptan del
// payload, ver docblock de `UnloadRequestController::store()`). La INMENSA
// mayoría de las filas nacen automáticamente al confirmar una
// `transport_schedule` (D-PRG-13) -- este payload cubre solo el caso
// excepcional.
//
// Spec 009 (contracts/api.md): el Generador escoge el destinatario
// (`target_organization_id`). `service_modality` ya no se manda: toda
// creación manual nace `SELF_TRANSPORT` (R5). `carrier_organization_id` solo
// lo respeta el backend para personal de EcoLink. Vehículo y conductor pueden
// ir en NULL en el Borrador; el envío los exige (FR-017). Mismo cuerpo para
// `PUT unload-requests/{id}` (`updateUnloadRequest`).
export type CreateUnloadRequestPayload = {
  target_organization_id: number
  receiving_branch_id: number
  origin_branch_id: number
  vehicle_id?: number | null
  transport_personnel_id?: number | null
  // Spec 009, T054 (FR-014a): opcional también para enviar.
  assistant_personnel_id?: number | null
  estimated_arrival_at?: string | null
  priority?: string
  carrier_organization_id?: number
  items: Array<{
    waste_id: number
    requested_quantity: number
    unit_of_measure?: string
    packaging_type?: string | null
  }>
}

export type UpdateUnloadRequestPayload = CreateUnloadRequestPayload

export type RejectUnloadRequestPayload = {
  rejection_reason: string
}

// GET /api/admin/unload-requests/counterparties (spec 009) -- destinatarios
// posibles del Generador. `cartera_blocked` (FR-016a): el formulario lo
// muestra y explica, el backend rechaza guardar/enviar.
export type UnloadRequestCounterparty = {
  id: number
  legal_name: string
  tax_id: string
  role: 'GESTOR' | 'SUBGESTOR'
  cartera_blocked: boolean
}

export type UnloadRequestReceivingBranch = {
  id: number
  name: string
  address: string | null
  municipality: { id: number; name: string } | null
  department: { id: number; name: string } | null
}

// GET /api/admin/unload-requests/receiving-branches?target_organization_id=
// (spec 009) -- sedes receptoras agrupadas por organización. Con un Subgestor
// destinatario viene su propio grupo (`is_target: true`) y uno por cada Gestor
// con vínculo activo (excepción a la spec 006, solo aquí).
export type UnloadRequestReceivingBranchGroup = {
  organization: { id: number; legal_name: string; role: 'GESTOR' | 'SUBGESTOR'; is_target: boolean }
  branches: UnloadRequestReceivingBranch[]
}

// GET /api/admin/unload-requests/eligible-wastes (spec 009) -- misma forma
// que `service-requests/eligible-wastes` pero sin el id de la evaluación (el
// ítem de descargue no lo guarda): solo los nombres de tratamiento.
export type UnloadRequestEligibleWaste = {
  waste: { id: number; name: string; code: string | null; waste_category: { id: number; name: string } | null }
  treatments: string[]
}

// ---- Manifiesto de Descargue (/api/admin/manifest-unloads) -----------------
// Módulo Manifiesto de Descargue, Fase 5 -- ÚLTIMA fase del plan (backend
// cerrado, ver docblock completo de `ManifestUnloadController`/
// `ManifestUnloadPolicy`/`ManifestUnloadWorkflowService`/
// `ManifestUnloadSignatureService`). Acceso DUAL NO SIMÉTRICO INVERTIDO
// respecto a `AdminManifestLoad` (Fase 3): aquí la organización RECEPTORA
// (`receiving_organization_id`, dueña de la planta) gestiona/inspecciona/
// genera/completa/cancela; el lado transportador (derivado de la
// `unload_request` asociada, `carrier_organization_id` -- cubre
// autotransporte) solo lee + firma como DRIVER.
//
// Grafo (reutiliza el MISMO catálogo `manifest_statuses` de Fase 3, sin
// catálogo nuevo -- ver `AdminManifestStatus`): Draft->(generate)->Generated
// ->(sign, automático)->PartiallySigned->(sign, automático)->Signed
// ->(complete)->Closed. Cancelled alcanzable SOLO desde
// Generated/PartiallySigned. A diferencia de `manifest_loads` (que se
// detiene en InTransit): este SÍ cierra el ciclo completo hasta Closed --
// es el último eslabón (`IN_TRANSIT`/`RECEIVED` del catálogo compartido
// nunca aparecen en un `manifest_unload`).
//
// GAP DE DISEÑO ORIGINAL (declarado explícitamente, ver resumen del agente
// frontend-web): las specs/Figma originales de este dominio (`VehicleCheckInPage`/
// `WeightTicketPage`/`ReceptionInspectionPage`/`PartialReceptionPage`/
// `ReceptionTimelinePage`) asumían entidades separadas
// (`vehicle_checkins`/`weight_tickets`/`reception_inspections`/
// `difference_tickets`) que NO se construyeron -- el backend real de esta
// fase colapsa todo eso en una sola tabla `manifest_unloads` +
// `manifest_unload_items` (decisión de alcance ya aprobada). El lenguaje
// visual de este módulo se adapta al contrato real (inspección por ítem +
// totales agregados de cabecera, sin checkin/ticket de peso/timeline como
// entidades independientes), en vez de forzar un layout que asuma tablas
// inexistentes.
export type AdminManifestUnloadStatus = AdminManifestStatus

// Fila de `GET /api/admin/manifest-unloads` -- ver
// `ManifestUnloadController::index()`, que eager-carga exactamente estas 5
// relaciones (columnas mínimas cada una).
export type AdminManifestUnload = {
  id: number
  uuid: string
  tenant_organization_id: number
  manifest_number: string
  manifest_load_id: number | null
  unload_request_id: number
  receiving_branch_id: number
  receiving_organization_id: number
  vehicle_id: number
  transport_personnel_id: number
  unload_date: string
  unload_started_at: string | null
  unload_completed_at: string | null
  received_total_weight_kg: number | string | null
  rejected_total_weight_kg: number | string | null
  received_total_volume_m3: number | string | null
  received_as_expected: boolean | null
  receiver_person_id: number
  receiver_signed_at: string | null
  driver_signer_person_id: number
  driver_signed_at: string | null
  pdf_file_id: number | null
  incidents: string | null
  observations: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  manifest_status?: AdminManifestUnloadStatus
  unload_request?: { id: number; request_number: string }
  receiving_organization?: { id: number; legal_name: string }
  receiving_branch?: { id: number; name: string; organization_id: number }
  vehicle?: { id: number; plate_number: string }
}

// Ítem de descargue (`manifest_unload_items`) -- ver migración
// `create_manifest_unload_items_table` (esquema-bd). Derivado automáticamente
// de un `unload_request_item` al crear el manifiesto, con cantidades
// declaradas en CERO -- editado por `inspectManifestUnloadItems()` (inspección
// física del receptor, SOLO en Draft, ver docblock de
// `ManifestUnloadController::inspectItems()`).
export type AdminManifestUnloadItem = {
  id: number
  uuid: string
  manifest_unload_id: number
  manifest_load_item_id: number | null
  unload_request_item_id: number
  waste_id: number
  received_quantity: number | string
  rejected_quantity: number | string
  unit_of_measure: string
  received_weight_kg: number | string | null
  rejected_weight_kg: number | string | null
  received_volume_m3: number | string | null
  received_container_quantity: number | null
  reception_condition: string | null
  rejection_reason: string | null
  inspection_approved: boolean
  storage_location_id: number | null
  received_at: string | null
  observations: string | null
  line_number: number
  is_active: boolean
  waste?: { id: number; name: string; code: string | null }
  storage_location?: { id: number; name: string } | null
}

// GET /api/admin/manifest-unloads/{id} -- ver `ManifestUnloadController::show()`.
// A diferencia de la fila de `index()`, TODAS las relaciones vienen SIEMPRE
// eager-cargadas, incluyendo el receptor/conductor firmantes.
export type AdminManifestUnloadDetail = Omit<
  AdminManifestUnload,
  'manifest_status' | 'unload_request' | 'receiving_organization' | 'receiving_branch' | 'vehicle'
> & {
  manifest_status: AdminManifestUnloadStatus
  manifest_load: { id: number; manifest_number: string } | null
  unload_request: { id: number; request_number: string; carrier_organization_id: number | null }
  receiving_branch: { id: number; name: string; organization_id: number }
  receiving_organization: { id: number; legal_name: string }
  vehicle: AdminVehicle
  transport_personnel: {
    id: number
    license_number: string | null
    license_category: string | null
    has_hazmat_permit: boolean
    person: { id: number; first_name: string; last_name: string }
  }
  receiver_person: { id: number; first_name: string; last_name: string; document_number?: string }
  driver_signer_person: { id: number; first_name: string; last_name: string; document_number?: string }
  items: AdminManifestUnloadItem[]
}

// POST /api/admin/manifest-unloads -- ver `ManifestUnloadController::store()`.
// El resto de los campos (branch/organización/vehículo/personal/conductor/
// manifest_load_id) se derivan AUTOMÁTICAMENTE server-side de la
// `unload_request_id` (que debe estar Approved con una franja de recepción ya
// Confirmed) -- NO se aceptan independientes en este payload.
// `receiver_person_id` es la ÚNICA persona que se elige a mano -- debe
// pertenecer a la organización RECEPTORA (la MISMA organización del actor
// que crea el manifiesto, a diferencia de `CreateManifestLoadPayload` en
// Fase 3, que exigía un contacto CRUZADO de la organización Generadora).
export type CreateManifestUnloadPayload = {
  unload_request_id: number
  receiver_person_id: number
  unload_date?: string
  observations?: string
}

// POST .../inspect-items -- ver `ManifestUnloadController::inspectItems()`.
// SOLO alcanzable en Draft (el receptor registra la inspección física ANTES
// de poder `generate()`). `received_total_weight_kg` es el único campo de
// cabecera obligatorio -- RN-107/108 (interpretación de este lote, ver AVISO
// completo en el docblock de `ManifestUnloadController`: `generate()` exige
// que este campo ya no sea NULL).
export type InspectManifestUnloadItemsPayload = {
  received_total_weight_kg: number
  rejected_total_weight_kg?: number
  received_total_volume_m3?: number
  received_as_expected?: boolean
  unload_started_at?: string
  unload_completed_at?: string
  incidents?: string
  observations?: string
  items: Array<{
    id: number
    received_quantity: number
    rejected_quantity?: number
    received_weight_kg?: number
    rejected_weight_kg?: number
    received_volume_m3?: number
    received_container_quantity?: number
    reception_condition?: string
    rejection_reason?: string
    inspection_approved?: boolean
    storage_location_id?: number
    observations?: string
  }>
}

// POST .../sign -- ver `ManifestUnloadController::sign()`/
// `ManifestUnloadSignatureService`. Anti-IDOR fino por tipo de firmante ya
// resuelto server-side (`assertActorCanSign()`) -- el frontend solo oculta el
// botón cuyo lado no le corresponde al actor, sin duplicar esa validación.
export type SignManifestUnloadPayload = {
  signer_type: 'RECEIVER' | 'DRIVER'
}

// ---- Autorizaciones de Transportador / "Modalidad 3" -----------------------
// (/api/admin/gestor-carrier-authorizations) -- ver docblock completo de
// `GestorCarrierAuthorizationController`. Relación BILATERAL (gestor,
// transportador), un solo registro VIGENTE por par, sin borrado físico
// (`revoke()` solo marca `is_active=false`).
export type AdminGestorCarrierAuthorization = {
  id: number
  uuid: string
  gestor_organization_id: number
  carrier_organization_id: number
  authorized_by: number | null
  authorized_at: string | null
  revoked_by: number | null
  revoked_at: string | null
  observations: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  gestor_organization?: { id: number; legal_name: string }
  carrier_organization?: { id: number; legal_name: string }
}

export type CreateGestorCarrierAuthorizationPayload = {
  carrier_organization_id: number
  observations?: string
  // Solo platform staff -- un tenant admin SIEMPRE autoriza desde SU PROPIA
  // organización (anti-role-smuggling, ver docblock del controller).
  gestor_organization_id?: number
}

// ---- Cadena Generador -> Subgestor -> Gestor en Declaración de Residuos ----
// (confirmado por stakeholders reales, 2026-08-09;
// /api/admin/generator-subgestor-relationships) -- ver docblock completo de
// `GeneratorSubgestorRelationshipController`. MISMO PATRÓN exacto que
// `AdminGestorCarrierAuthorization` (relación BILATERAL, un solo registro
// VIGENTE por par, sin borrado físico), roles invertidos: aquí el
// SUBGESTOR es quien registra/revoca Generadores clientes.
export type AdminGeneratorSubgestorRelationship = {
  id: number
  uuid: string
  generator_organization_id: number
  subgestor_organization_id: number
  authorized_by: number | null
  authorized_at: string | null
  revoked_by: number | null
  revoked_at: string | null
  observations: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  generator_organization?: { id: number; legal_name: string }
  subgestor_organization?: { id: number; legal_name: string }
}

export type CreateGeneratorSubgestorRelationshipPayload = {
  generator_organization_id: number
  observations?: string
  // Solo platform staff -- un tenant admin SIEMPRE registra desde SU PROPIA
  // organización (anti-role-smuggling, ver docblock del controller).
  subgestor_organization_id?: number
}

// Vínculo comercial DIRECTO Generador -> Gestor (Carga Masiva de
// Generadores, confirmado por el usuario 2026-08-11;
// /api/admin/generator-gestor-relationships) -- MISMO PATRÓN exacto que
// `AdminGeneratorSubgestorRelationship`, roles invertidos: aquí el GESTOR
// es quien registra/revoca Generadores clientes directos.
export type AdminGeneratorGestorRelationship = {
  id: number
  uuid: string
  generator_organization_id: number
  gestor_organization_id: number
  authorized_by: number | null
  authorized_at: string | null
  revoked_by: number | null
  revoked_at: string | null
  observations: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  generator_organization?: { id: number; legal_name: string }
  gestor_organization?: { id: number; legal_name: string }
}

export type CreateGeneratorGestorRelationshipPayload = {
  generator_organization_id: number
  observations?: string
  // Solo platform staff -- un tenant admin SIEMPRE registra desde SU PROPIA
  // organización (anti-role-smuggling, ver docblock del controller).
  gestor_organization_id?: number
}

// Vínculo comercial Subgestor -> Gestor (Fase 2 del ciclo de vida del residuo,
// 2026-08-15). Primera relación comercial SIN Generador en ninguno de sus
// lados. Acota a qué Gestores puede delegarle una asignación de tratamiento
// cada Subgestor.
//
// Aquí gestiona el SUBGESTOR, al revés que en la relación Generador-Gestor: un
// Gestor DE REFERENCIA no tiene usuarios en la plataforma.
export type AdminSubgestorGestorRelationship = {
  id: number
  uuid: string
  subgestor_organization_id: number
  gestor_organization_id: number
  authorized_by: number | null
  authorized_at: string | null
  revoked_by: number | null
  revoked_at: string | null
  observations: string | null
  is_active: boolean
  created_at: string
  updated_at: string
  subgestor_organization?: { id: number; legal_name: string }
  // `is_reference_gestor` (spec 006, PENDIENTE en el backend): el Gestor no
  // opera en EcoLink y solo admite la evaluación externa (delegada). Hoy el
  // listado solo carga `id,legal_name`.
  gestor_organization?: { id: number; legal_name: string; is_reference_gestor?: boolean }
}

export type CreateSubgestorGestorRelationshipPayload = {
  gestor_organization_id: number
  observations?: string
  // Solo platform staff -- un tenant admin SIEMPRE vincula desde SU PROPIA
  // organización (anti-role-smuggling, ver docblock del controller).
  subgestor_organization_id?: number
}

// ---- Spec 007: vínculos por perspectiva del rol organizacional ----------
// GET /api/admin/linked-organizations?counterparty=... (contracts/api.md,
// research R1/R3). Une en el servidor las fuentes de cada perspectiva.
export type LinkedOrganizationCounterparty = 'gestores' | 'generadores' | 'subgestores'

export type LinkedOrganizationSource = 'generator_gestor' | 'generator_subgestor' | 'subgestor_gestor'

export type LinkedOrganizationLinkType =
  | 'GENERATOR_OF_GESTOR'
  | 'SUBGESTOR_OF_GESTOR'
  | 'CLIENT_AS_GESTOR'
  | 'CLIENT_AS_SUBGESTOR'
  | 'GENERATOR_OF_SUBGESTOR'
  | 'SUBGESTOR_FOR_GESTOR'

export type LinkedOrganizationRow = {
  source: LinkedOrganizationSource
  relationship_id: number
  link_type: LinkedOrganizationLinkType
  // Solo `id` y `legal_name`; `is_reference_gestor` únicamente en la
  // perspectiva `gestores` (FR-014).
  counterparty: { id: number; legal_name: string; is_reference_gestor?: boolean }
  is_active: boolean
  created_at: string
  can_revoke: boolean
}

// Registrar la evaluación de un Gestor DE REFERENCIA, resuelta en su propia
// plataforma. `technical_notes` es obligatorio: es la constancia de qué se
// evaluó y con qué resultado.
export type CreateDelegatedTreatmentApprovalPayload = {
  branch_treatment_id: number
  technical_notes: string
  // Spec 006 (contracts/api.md): si viene, enlaza la solicitud de evaluación
  // del Subgestor y la deja ASSIGNED.
  evaluation_request_id?: number
}

// Carga Masiva de Generadores por Subgestor/Gestor -- autoservicio confirmado
// por el usuario 2026-08-11. Desde la spec 001 (contracts/api.md) la carga va
// en cola: POST /api/admin/generators/bulk-import responde 202 con la carga y
// el avance/resultado se consulta en GET /api/admin/generators/bulk-imports/{uuid}.
// Sin contraseñas en ninguna respuesta (FR-012, FR-021): cada administrador
// nuevo recibe una invitación por correo de 30 días.
export type GeneratorBulkImportRowError = { row: number; message: string }

export type GeneratorBulkImportStatus = 'QUEUED' | 'PROCESSING' | 'COMPLETED' | 'FAILED'

export type GeneratorBulkImportItem = {
  row: number
  // ERROR existe en el modelo del backend, pero los errores se leen de
  // `errors`; la pantalla no lista esos ítems en el detalle.
  outcome: 'CREATED' | 'LINKED_EXISTING' | 'ERROR'
  // FR-006: para LINKED_EXISTING es null y `legal_name` viene del archivo.
  organization_id: number | null
  legal_name: string
  tax_id: string
  branches_created: number
  invited_username: string | null
  // Enmascarado por el backend (dos caracteres y dominio).
  invited_email: string | null
  // Solo para CREATED (contracts/api.md).
  invitation_status?: 'PENDING' | 'ACCEPTED' | 'INACTIVE'
  // FR-023: administrador pendiente y el actor puede corregirlo.
  can_correct_email?: boolean
}

export type GeneratorBulkImport = {
  uuid: string
  status: GeneratorBulkImportStatus
  acting_organization: { id: number; legal_name: string } | null
  link_as: 'gestor' | 'subgestor' | null
  original_filename: string
  file_available: boolean
  // null hasta que el primer bloque lee el archivo (cargas en cola y el 202).
  total_rows: number | null
  processed_rows: number
  created: number
  linked_existing: number
  error_count: number
  failed_at_row: number | null
  failure_reason: string | null
  created_at: string
  started_at: string | null
  finished_at: string | null
  // Ausente en el listado (usa `error_count`); presente en el detalle.
  errors?: GeneratorBulkImportRowError[]
  // null mientras QUEUED/PROCESSING y en el listado (sin `items`).
  items?: GeneratorBulkImportItem[] | null
}

export type GeneratorBulkImportList = {
  data: GeneratorBulkImport[]
  meta: { current_page: number; per_page: number; total: number; last_page: number }
}

// Carga Masiva de Residuos -- pedido explícito del usuario, 2026-08-11.
// Desde la spec 018 (contracts/api.md) la carga va en cola, como la de
// Generadores (spec 001): POST /api/admin/wastes/bulk-import responde 202 con
// la carga y el avance/resultado se consulta en
// GET /api/admin/wastes/bulk-imports/{uuid}. Cada fila es un residuo nuevo
// (sin `linked_existing`).
export type WasteBulkImportRowError = { row: number; message: string }

export type WasteBulkImportStatus = 'QUEUED' | 'PROCESSING' | 'COMPLETED' | 'FAILED'

// Solo los CREATED, con los campos del `wastes[]` del resultado síncrono
// anterior (`id` pasa a ser `waste_id`).
export type WasteBulkImportItem = {
  row: number
  // null si el residuo se borró después (ON DELETE SET NULL, data-model.md).
  waste_id: number | null
  name: string
  code: string | null
  // null = "Todas las sedes" (spec 005).
  branch_name: string | null
  // Nombre completo de la característica de peligrosidad (no el código corto).
  waste_danger_name: string | null
}

export type WasteBulkImport = {
  uuid: string
  status: WasteBulkImportStatus
  // Organización destino: dueña de los residuos.
  acting_organization: { id: number; legal_name: string } | null
  original_filename: string
  file_available: boolean
  // null hasta que el primer bloque lee el archivo (cargas en cola y el 202).
  total_rows: number | null
  processed_rows: number
  created: number
  error_count: number
  failed_at_row: number | null
  failure_reason: string | null
  created_at: string
  started_at: string | null
  finished_at: string | null
  // Ausente en el listado (usa `error_count`); presente en el detalle.
  errors?: WasteBulkImportRowError[]
  // null mientras QUEUED/PROCESSING; ausente en el listado.
  items?: WasteBulkImportItem[] | null
}

export type WasteBulkImportList = {
  data: WasteBulkImport[]
  meta: { current_page: number; per_page: number; total: number; last_page: number }
}

// ---- Módulos del Sidebar por Organización (/api/admin/sidebar-modules, ---
// /api/admin/organizations/{organization}/sidebar-modules) ----------------
// Reorganización del sidebar en 7 grupos temáticos (2026-09-28). Pantalla
// EXCLUSIVA de platform staff (gate `is_platform_staff`, NO un permiso RBAC
// normal -- mismo criterio que AdminOrganization/AdminBusinessRole de este
// archivo). Catálogo fijo de 7 filas (ORGANIZACION/RESIDUOS/SERVICIOS/
// LOGISTICA/OPERACIONES/CERTIFICADOS/ADMINISTRACION), ver
// config/sidebar-nav.tsx (apps/next) para los códigos exactos.
export type AdminSidebarModule = {
  id: number
  code: string
  name: string
  sort_order: number
  is_active: boolean
}

// GET /api/admin/organizations/{organization}/sidebar-modules -- mismo
// catálogo de arriba, con el estado RESUELTO para esa organización
// concreta (`is_enabled`/`enabled_at`, ver tabla pivote de habilitación).
export type AdminOrganizationSidebarModule = AdminSidebarModule & {
  is_enabled: boolean
  enabled_at: string | null
}
