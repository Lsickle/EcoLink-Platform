import { ApiValidationError, apiFetch, apiUrl } from '../../lib/api-client'
import type {
  AddAdditionalWasteResult,
  AdditionalWasteOptions,
  CollectionRouteRejection,
  CollectionRouteAny,
  CollectionRouteBoard,
  CollectionRouteConfirmResult,
  CollectionRouteDetail,
  CollectionRouteListRow,
  CollectionRoutePage,
  CollectionRoutePayload,
  CollectionRoutePendingPage,
  CollectionRouteResources,
  CollectionRouteUnloadBranch,
  CollectionRouteUpdateResult,
  CollectionRouteReadOnly,
  CollectionRouteView,
  ReassignCollectionRouteParams,
  ReassignCollectionRouteResult,
  TransferCollectionRouteStopsParams,
  TransferCollectionRouteStopsResult,
  UpdateCollectionRoutePayload,
} from './collectionRouteTypes'
import type {
  DeclareUnloadGroupPayload,
  PendingUnloadGroup,
  PlantUnloadReception,
  ReceivedWeightGroupPayload,
  ReceptionMissingStep,
  RouteManifestUnload,
  RouteManifestUnloadSignatureRole,
  UnloadReception,
  UnloadReceptionPage,
  UnloadReceptionRejectionCode,
  MyUnloadTolerance,
  UnloadToleranceResult,
} from './unloadReceptionTypes'
import type {
  AdminBranch,
  AdminBranchDetail,
  AdminBranchTreatment,
  AdminBranchTreatmentDetail,
  AdminBranchWaste,
  WasteActivityEvent,
  EvaluationCounterparty,
  EvaluationRequestStatus,
  WasteEvaluationRequest,
  WasteEvaluationRequestDetail,
  EvaluationRequestAbilities,
  WasteBranchesResponse,
  BranchWastesResponse,
  AdminBranchType,
  AdminBusinessRole,
  AdminCancellationReason,
  AdminContact,
  AdminContactDetail,
  AdminCountry,
  AdminDepartment,
  AdminHazardCharacteristic,
  AdminInvitationRequest,
  AdminLocality,
  AdminBranchLocation,
  AdminBranchLocationDetail,
  AdminGeneratorGestorRelationship,
  AdminSubgestorGestorRelationship,
  LinkedOrganizationCounterparty,
  LinkedOrganizationRow,
  AdminGeneratorSubgestorRelationship,
  AdminGestorCarrierAuthorization,
  AdminManifestUnload,
  AdminManifestUnloadDetail,
  AdminMunicipality,
  AdminOrganization,
  AdminOrganizationalArea,
  AdminOrganizationContact,
  AdminOrganizationDetail,
  AdminOrganizationListItem,
  AdminOrganizationSidebarModule,
  AdminOrganizationStatusOption,
  LinkedGeneratorBranch,
  LinkedGeneratorContact,
  LinkedOrganizationSummary,
  AdminPackagingCondition,
  AdminPackagingType,
  AdminPermission,
  AdminPermissionDetail,
  AdminPhysicalState,
  AdminReceptionSchedule,
  ReceptionScheduleNotification,
  ReceptionScheduleNotifyResponse,
  ReceptionCalendarBranch,
  ReceptionScheduleSlotPayload,
  UpdateReceptionSchedulePayload,
  ReceptionScheduleStatus,
  AdminPreapprovedWaste,
  AdminPreapprovedWasteDetail,
  AdminRespelStatus,
  AdminRole,
  AdminRoleDetail,
  AdminTransportPersonnel,
  AdminTransportPersonnelDetail,
  AdminTransportRoute,
  AdminTransportRouteDetail,
  AdminTransportSchedule,
  AdminTransportScheduleDetail,
  AdminTransportScheduleLocalitySummary,
  AdminTreatment,
  AdminTreatmentApproval,
  AdminTreatmentApprovalDetail,
  AdminTreatmentApprovalForWaste,
  AdminTreatmentDetail,
  AdminUnCode,
  AdminUnCodeDetail,
  AdminUnloadRequest,
  AdminUnloadRequestDetail,
  AdminUnloadRequestGeneratorView,
  AdminUnloadRequestStatus,
  AdminServiceRequest,
  AdminServiceRequestDetail,
  AdminSidebarModule,
  AdminFile,
  AdminGenerationFrequency,
  AdminMeasurementUnit,
  AdminUser,
  AdminVehicle,
  AdminVehicleDetail,
  AdminVehicleType,
  AdminWaste,
  AdminWasteCategory,
  AdminWasteDetail,
  AdminWasteOperationalStatus,
  AdminWasteStream,
  AdminWasteStreamDetail,
  AdminWasteType,
  AdminWorkflow,
  AdminWorkflowDetail,
  AdminWorkflowTransition,
  AdminWorkflowVersion,
  ApproveInvitationRequestPayload,
  ApproveTreatmentApprovalTechnicalPayload,
  AssignPermissionPayload,
  AssignRolePayload,
  AssignTransportScheduleToRoutePayload,
  AvailableBranchTreatment,
  BranchKpis,
  BranchTreatmentKpis,
  CancelServiceRequestPayload,
  ContactSearchResult,
  CreateBranchLocationPayload,
  CreateBranchPayload,
  CreateBranchTreatmentPayload,
  CreateBranchTypePayload,
  CreateDelegatedTreatmentApprovalPayload,
  CreateGeneratorGestorRelationshipPayload,
  CreateSubgestorGestorRelationshipPayload,
  CreateGeneratorSubgestorRelationshipPayload,
  CreateGestorCarrierAuthorizationPayload,
  CreateServiceRequestPayload,
  EligibleWasteForCounterparty,
  ServiceRequestCounterparty,
  CreateHazardCharacteristicPayload,
  CreateManifestLoadPayload,
  CreateManifestUnloadPayload,
  CreateOrganizationalAreaPayload,
  CreateOrganizationContactPayload,
  CreateOrganizationPayload,
  CreatePackagingConditionPayload,
  CreatePackagingTypePayload,
  CreatePhysicalStatePayload,
  CreatePreapprovedWastePayload,
  CreateRolePayload,
  CreateTransportPersonnelPayload,
  CreateTransportRoutePayload,
  CreateTransportSchedulePayload,
  CreateTreatmentApprovalRequestPayload,
  CreateTreatmentPayload,
  CreateUnCodePayload,
  CreateUnloadRequestPayload,
  CreateUserPayload,
  CreateVehiclePayload,
  CreateVehicleTypePayload,
  CreateWastePayload,
  CreateWasteCategoryPayload,
  CreateWasteStreamPayload,
  CreateWorkflowTransitionPayload,
  GeneratorBulkImport,
  GeneratorBulkImportItem,
  GeneratorBulkImportList,
  ImportResult,
  InspectManifestUnloadItemsPayload,
  OrganizationBranch,
  OrganizationContactLink,
  OrganizationKpi,
  OrganizationSearchResult,
  Paginated,
  PermissionActivityEvent,
  PermissionMatrixByModule,
  PreapprovedTreatmentMatch,
  PreapprovedCatalogItem,
  AdminWasteWithPreapprovedSource,
  RejectInvitationRequestPayload,
  RejectTreatmentApprovalCommercialPayload,
  RejectTreatmentApprovalIntermediaryPayload,
  RejectTreatmentApprovalTechnicalPayload,
  RejectUnloadRequestPayload,
  UnloadRequestCounterparty,
  UnloadRequestEligibleWaste,
  UnloadRequestReceivingBranchGroup,
  UpdateUnloadRequestPayload,
  RejectWastePayload,
  RoleActivityEvent,
  CreateManifestLoadSignaturePayload,
  CorrectCollectionRouteStopQuantitiesResult,
  IssueCollectionRouteStopManifestResult,
  ManifestLoadDelivery,
  ManifestLoadDetail,
  ManifestLoadRow,
  MissingManifest,
  SignManifestUnloadPayload,
  TreatmentApprovalCommercialStatus,
  TreatmentApprovalTechnicalStatus,
  UpdateBranchLocationPayload,
  UpdateBranchPayload,
  UpdateBranchTreatmentPayload,
  UpdateBranchTypePayload,
  UpdateContactPayload,
  UpdateHazardCharacteristicPayload,
  UpdateOrganizationalAreaPayload,
  UpdateOrganizationContactPayload,
  UpdateOrganizationPayload,
  UpdatePackagingConditionPayload,
  UpdatePackagingTypePayload,
  UpdatePhysicalStatePayload,
  UpdatePreapprovedWastePayload,
  UpdateRolePayload,
  UpdateServiceRequestPayload,
  UpdateTransportPersonnelPayload,
  UpdateTransportSchedulePayload,
  UpdateTreatmentApprovalPayload,
  UpdateTreatmentPayload,
  UpdateUnCodePayload,
  UpdateUserPayload,
  UpdateVehiclePayload,
  UpdateVehicleTypePayload,
  UpdateWastePayload,
  UpdateWasteCategoryPayload,
  UpdateWasteStreamPayload,
  UpdateWorkflowTransitionPayload,
  UploadFilePayload,
  UserActivityEvent,
  VehicleKpis,
  WasteBulkImport,
  WasteBulkImportList,
  WasteFileCategory,
  WasteFilesByCategory,
  WasteKpis,
  WasteStatus,
  WorkflowEntityType,
} from './types'

export { apiUrl } from '../../lib/api-client'

export { ApiValidationError, ConflictError, ForbiddenError, GeoServiceError, NotFoundError, RateLimitError } from '../../lib/api-client'

export { MANIFEST_SIGNER_DOCUMENT_TYPES } from './types'

function buildQuery(params: Record<string, number | string | undefined>): string {
  const query = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined) {
      query.set(key, String(value))
    }
  }
  const qs = query.toString()
  return qs ? `?${qs}` : ''
}

// ---- Usuarios (/api/admin/users) ------------------------------------------
// El backend filtra automáticamente por tenant del actor -- nunca se manda
// ningún filtro de organización desde el cliente.

// Cierre de brecha con Figma (lote 2026-07-14): index() ahora acepta
// search (person.full_name/email/username), status (código de UserStatus),
// role (código de rol, solo asignaciones ACTIVAS) y sort/direction --
// mismo patrón EXACTO que fetchRoles() (ver UserManagementController::
// index()). `sort` whitelist real en el backend: created_at/last_login_at/
// email/username (columnas directas de `users`, nunca de `person`).
export async function fetchUsers(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: string
    role?: string
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminUser>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    role: params.role,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/users${query}`)
}

export async function createUser(payload: CreateUserPayload): Promise<{ user: AdminUser }> {
  return apiFetch('/api/admin/users', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchUser(id: number | string): Promise<{ user: AdminUser }> {
  return apiFetch(`/api/admin/users/${id}`)
}

export async function updateUser(id: number | string, payload: UpdateUserPayload): Promise<{ user: AdminUser }> {
  return apiFetch(`/api/admin/users/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateUser(id: number | string): Promise<{ user: AdminUser }> {
  return apiFetch(`/api/admin/users/${id}/activate`, { method: 'POST' })
}

// 422 con { message, errors: { user: [...] } } si desactivar dejaría a la
// organización sin ningún administrador activo -- es una guarda real de
// seguridad (no un bug), la UI la muestra tal cual llega.
export async function deactivateUser(id: number | string): Promise<{ user: AdminUser }> {
  return apiFetch(`/api/admin/users/${id}/deactivate`, { method: 'POST' })
}

// Mecanismo de invitación (CU-006.1 modificado): reenvía el correo de
// invitación a un usuario todavía PENDING_ACTIVATION. 422 si ya está ACTIVE
// (nada que reenviar) -- mismo tratamiento de ApiValidationError que el
// resto del cliente.
export async function resendInvitation(id: number | string): Promise<{ message: string }> {
  return apiFetch(`/api/admin/users/${id}/resend-invitation`, { method: 'POST' })
}

// Cierre de brecha con Figma (lote 2026-07-14) -- inverso de
// assignRoleToUser(): desactiva (nunca borra, RN-027 exige al menos un rol
// activo) una asignación user_roles. 422 (ApiValidationError, clave "role")
// si sería la última asignación activa del usuario o si el rol/usuario no
// pertenece al tenant del actor (ver UserManagementController::
// revokeRole()) -- la UI muestra el mensaje del backend tal cual.
export async function revokeRoleFromUser(
  userId: number | string,
  roleId: number | string
): Promise<{ message: string }> {
  return apiFetch(`/api/admin/users/${userId}/roles/${roleId}/revoke`, { method: 'POST' })
}

// CU-006.9 (sin spec fuente confirmada -- ver docblock de
// UserManagementController::resetPassword()): dispara el mismo mecanismo
// OTP del autoservicio de "Olvidé mi contraseña" pero dirigido SIEMPRE al
// correo del usuario objetivo, nunca al del admin que ejecuta la acción.
// Sin body -- mismo shape sin payload que activateUser/deactivateUser.
export async function resetUserPassword(id: number | string): Promise<{ message: string }> {
  return apiFetch(`/api/admin/users/${id}/reset-password`, { method: 'POST' })
}

// Figma "Detalle de Usuario" (lote 2026-07-14) -- tab "Actividad". Mismo
// patrón EXACTO que fetchRoleActivity() (paginado estándar, shape
// {event_type, description, actor, created_at}) -- gateado por
// `audit.read` en el backend, no por `users.read` (un 403 aquí es
// esperable para un actor sin ese permiso).
export async function fetchUserActivity(
  userId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<UserActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/users/${userId}/activity${query}`)
}

// ---- Roles (/api/admin/roles) ---------------------------------------------
// Figma "Roles Management" (lote 3): index() acepta search (name/
// description), status (active/inactive), type (system/custom) y sort/
// direction (whitelist en el backend -- ver RoleController::index()).

// `organizationId` (CU-021 "Configurar Workflow"): filtro OPCIONAL, mismo
// criterio EXACTO que `fetchWorkflows()`/`fetchOrganizationalAreas()` -- el
// backend solo lo respeta para un actor `isPlatformStaff()` (ver
// `RoleController::index()`); para cualquier otro actor lo ignora en
// silencio. Se usa cuando platform staff administra el workflow
// PERSONALIZADO de una organización Gestor ajena, para traer los roles
// reales de ESA organización (no los del propio actor) al selector de la
// transición.
export async function fetchRoles(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    type?: 'system' | 'custom'
    sort?: string
    direction?: 'asc' | 'desc'
    organizationId?: number | string
  } = {}
): Promise<Paginated<AdminRole>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    type: params.type,
    sort: params.sort,
    direction: params.direction,
    organization_id: params.organizationId,
  })
  return apiFetch(`/api/admin/roles${query}`)
}

export async function createRole(payload: CreateRolePayload): Promise<{ role: AdminRole }> {
  return apiFetch('/api/admin/roles', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchRole(id: number | string): Promise<{ role: AdminRoleDetail }> {
  return apiFetch(`/api/admin/roles/${id}`)
}

export async function updateRole(id: number | string, payload: UpdateRolePayload): Promise<{ role: AdminRole }> {
  return apiFetch(`/api/admin/roles/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function deleteRole(id: number | string): Promise<void> {
  await apiFetch(`/api/admin/roles/${id}`, { method: 'DELETE' })
}

// Bloqueados con 422 (ApiValidationError, clave "role") si el rol no es
// editable (is_editable=false, p. ej. ADMINISTRADOR) -- ver
// RoleController::activate()/deactivate(). La respuesta es el modelo base
// (role->fresh()), sin users_count/permissions_count/risk_level -- el
// caller debe mergear con el registro ya cargado en pantalla.
export async function activateRole(id: number | string): Promise<{ role: AdminRole }> {
  return apiFetch(`/api/admin/roles/${id}/activate`, { method: 'POST' })
}

export async function deactivateRole(id: number | string): Promise<{ role: AdminRole }> {
  return apiFetch(`/api/admin/roles/${id}/deactivate`, { method: 'POST' })
}

export async function assignRoleToUser(
  roleId: number | string,
  payload: AssignRolePayload
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/roles/${roleId}/assign`, { method: 'POST', body: JSON.stringify(payload) })
}

// Figma "Detalle de Rol" (lote 4) -- tab "Usuarios con este rol". Mismo
// shape de AdminUser que fetchUsers() (ver RoleController::users()), solo
// asignaciones activas.
export async function fetchRoleUsers(
  roleId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminUser>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/roles/${roleId}/users${query}`)
}

// Figma "Detalle de Rol" (lote 4) -- tab "Actividad". Gateado por
// `audit.read` en el backend (ver RoleController::activity()), no por
// `roles.read` -- un 403 aquí es esperable para un actor sin ese permiso.
export async function fetchRoleActivity(
  roleId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<RoleActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/roles/${roleId}/activity${query}`)
}

// ---- Permisos (/api/admin/permissions) -- catálogo de solo lectura --------
// Hoy son 16 permisos reales de exactamente 4 módulos (users/roles/
// permissions/audit) -- nunca hardcodear una lista de módulos más larga.

// Cierre de brecha con Figma (lote "Matriz de Permisos"/"Detalle de
// Permiso"): index() ahora acepta search/module/status/critical/sort/
// direction, mismo patrón EXACTO que fetchRoles()/fetchUsers() (ver
// PermissionController::index()).
export async function fetchPermissions(
  params: {
    page?: number
    perPage?: number
    search?: string
    module?: string
    status?: 'active' | 'inactive'
    critical?: boolean
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminPermission>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage ?? 50,
    search: params.search,
    module: params.module,
    status: params.status,
    critical: params.critical === undefined ? undefined : String(params.critical),
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/permissions${query}`)
}

// Figma "Detalle de Permiso" -- trae created_by/updated_by/roles_count/
// users_impacted_count además de todos los campos base (ver
// PermissionController::show()).
export async function fetchPermission(id: number | string): Promise<{ permission: AdminPermissionDetail }> {
  return apiFetch(`/api/admin/permissions/${id}`)
}

// Figma "Detalle de Permiso" -- tab "Roles". Mismo shape de AdminRole que
// fetchRoles(), tenant-scoped (ver PermissionController::roles()).
export async function fetchPermissionRoles(
  id: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminRole>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/permissions/${id}/roles${query}`)
}

// Figma "Detalle de Permiso" -- tab "Usuarios". Mismo shape de AdminUser
// que fetchUsers()/fetchRoleUsers(), tenant-scoped.
export async function fetchPermissionUsers(
  id: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminUser>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/permissions/${id}/users${query}`)
}

// Figma "Detalle de Permiso" -- tab "Auditoría". Gateado por `audit.read`
// además de `permissions.read` (ver PermissionController::activity()), no
// distinto del criterio ya usado por fetchRoleActivity()/fetchUserActivity().
export async function fetchPermissionActivity(
  id: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<PermissionActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/permissions/${id}/activity${query}`)
}

// Figma "Matriz de Permisos" -- sub-vista "Por Módulo".
export async function fetchPermissionMatrixByModule(module: string): Promise<PermissionMatrixByModule> {
  const query = buildQuery({ module })
  return apiFetch(`/api/admin/permissions/matrix-by-module${query}`)
}

// No hay endpoint de asignación masiva -- el caller hace un POST por cada
// permiso marcado (en paralelo con Promise.all, no secuencial).
export async function assignPermissionToRole(
  permissionId: number | string,
  payload: AssignPermissionPayload
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/permissions/${permissionId}/assign`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

// Inverso de assignPermissionToRole() -- Figma "Matriz de Permisos"
// (toggle inmediato al desmarcar una celda) y RoleDetailScreen (desasignar
// un permiso individual). Mismo estilo sin payload extra que
// revokeRoleFromUser().
export async function revokePermissionFromRole(
  permissionId: number | string,
  roleId: number
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/permissions/${permissionId}/revoke`, {
    method: 'POST',
    body: JSON.stringify({ role_id: roleId }),
  })
}

// ---- Solicitudes de invitación (/api/admin/invitation-requests) ----------
// Cola de solicitudes públicas (reemplaza el registro público eliminado,
// CU-006.1 modificado). index() está gateado por `users.read` (Gate::
// authorize('viewAny', User::class) en InvitationRequestController::
// index()) -- approve()/reject() exigen `users.create` (mismo permiso que
// Crear Usuario), el backend responde 403 si falta.

export async function fetchInvitationRequests(
  params: { status?: string; page?: number; perPage?: number } = {}
): Promise<Paginated<AdminInvitationRequest>> {
  const query = buildQuery({ status: params.status, page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/invitation-requests${query}`)
}

export async function approveInvitationRequest(
  id: number | string,
  payload: ApproveInvitationRequestPayload
): Promise<{ user: AdminUser; invitation_request: AdminInvitationRequest }> {
  return apiFetch(`/api/admin/invitation-requests/${id}/approve`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export async function rejectInvitationRequest(
  id: number | string,
  payload: RejectInvitationRequestPayload = {}
): Promise<{ invitation_request: AdminInvitationRequest }> {
  return apiFetch(`/api/admin/invitation-requests/${id}/reject`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

// ---- Corrientes Y/A (/api/admin/waste-streams) ---------------------------
// Primer módulo real del dominio Residuos. Mismo patrón EXACTO que
// fetchRoles()/createRole()/etc. -- ver WasteStreamController.

export async function fetchWasteStreams(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    tipo?: 'Y' | 'A'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminWasteStream>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    tipo: params.tipo,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/waste-streams${query}`)
}

export async function createWasteStream(
  payload: CreateWasteStreamPayload
): Promise<{ waste_stream: AdminWasteStream }> {
  return apiFetch('/api/admin/waste-streams', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchWasteStream(id: number | string): Promise<{ waste_stream: AdminWasteStreamDetail }> {
  return apiFetch(`/api/admin/waste-streams/${id}`)
}

export async function updateWasteStream(
  id: number | string,
  payload: UpdateWasteStreamPayload
): Promise<{ waste_stream: AdminWasteStream }> {
  return apiFetch(`/api/admin/waste-streams/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateWasteStream(id: number | string): Promise<{ waste_stream: AdminWasteStream }> {
  return apiFetch(`/api/admin/waste-streams/${id}/activate`, { method: 'POST' })
}

export async function deactivateWasteStream(id: number | string): Promise<{ waste_stream: AdminWasteStream }> {
  return apiFetch(`/api/admin/waste-streams/${id}/deactivate`, { method: 'POST' })
}

// Carga masiva CSV (encabezados `code,name,tipo` + columnas opcionales, ver
// WasteStreamController::import()) -- `apiFetch` detecta `FormData` y omite
// `Content-Type: application/json` para dejar que el navegador fije el
// boundary de multipart.
export async function importWasteStreams(file: File): Promise<ImportResult> {
  const formData = new FormData()
  formData.append('file', file)
  return apiFetch('/api/admin/waste-streams/import', { method: 'POST', body: formData })
}

// ---- Códigos UN (/api/admin/un-codes) ------------------------------------
// Mismo patrón EXACTO que WasteStream arriba -- ver UnCodeController.

export async function fetchUnCodes(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminUnCode>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/un-codes${query}`)
}

export async function createUnCode(payload: CreateUnCodePayload): Promise<{ un_code: AdminUnCode }> {
  return apiFetch('/api/admin/un-codes', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchUnCode(id: number | string): Promise<{ un_code: AdminUnCodeDetail }> {
  return apiFetch(`/api/admin/un-codes/${id}`)
}

export async function updateUnCode(
  id: number | string,
  payload: UpdateUnCodePayload
): Promise<{ un_code: AdminUnCode }> {
  return apiFetch(`/api/admin/un-codes/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateUnCode(id: number | string): Promise<{ un_code: AdminUnCode }> {
  return apiFetch(`/api/admin/un-codes/${id}/activate`, { method: 'POST' })
}

export async function deactivateUnCode(id: number | string): Promise<{ un_code: AdminUnCode }> {
  return apiFetch(`/api/admin/un-codes/${id}/deactivate`, { method: 'POST' })
}

// Carga masiva CSV (encabezados `code,name` + columnas opcionales, ver
// UnCodeController::import()).
export async function importUnCodes(file: File): Promise<ImportResult> {
  const formData = new FormData()
  formData.append('file', file)
  return apiFetch('/api/admin/un-codes/import', { method: 'POST', body: formData })
}

// ---- Catálogos Maestros: geografía en cascada (D-P01) ---------------------
// Batch 1/3 de Catálogos Maestros. Los 4 catálogos son de SOLO LECTURA --
// sin create/update, solo fetch + activate/deactivate (ver
// CountryController/DepartmentController/MunicipalityController/
// LocalityController). Cada `index` filtra en cascada por el id del padre
// inmediato en la jerarquía (D-P01): countries -> departments (country_id)
// -> municipalities (department_id) -> localities (municipality_id).

export async function fetchCountries(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminCountry>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/countries${query}`)
}

export async function activateCountry(id: number | string): Promise<{ country: AdminCountry }> {
  return apiFetch(`/api/admin/countries/${id}/activate`, { method: 'POST' })
}

export async function deactivateCountry(id: number | string): Promise<{ country: AdminCountry }> {
  return apiFetch(`/api/admin/countries/${id}/deactivate`, { method: 'POST' })
}

export async function fetchDepartments(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    countryId?: number | string
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminDepartment>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    country_id: params.countryId,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/departments${query}`)
}

export async function activateDepartment(id: number | string): Promise<{ department: AdminDepartment }> {
  return apiFetch(`/api/admin/departments/${id}/activate`, { method: 'POST' })
}

export async function deactivateDepartment(id: number | string): Promise<{ department: AdminDepartment }> {
  return apiFetch(`/api/admin/departments/${id}/deactivate`, { method: 'POST' })
}

export async function fetchMunicipalities(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    departmentId?: number | string
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminMunicipality>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    department_id: params.departmentId,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/municipalities${query}`)
}

export async function activateMunicipality(id: number | string): Promise<{ municipality: AdminMunicipality }> {
  return apiFetch(`/api/admin/municipalities/${id}/activate`, { method: 'POST' })
}

export async function deactivateMunicipality(id: number | string): Promise<{ municipality: AdminMunicipality }> {
  return apiFetch(`/api/admin/municipalities/${id}/deactivate`, { method: 'POST' })
}

export async function fetchLocalities(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    municipalityId?: number | string
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminLocality>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    municipality_id: params.municipalityId,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/localities${query}`)
}

export async function activateLocality(id: number | string): Promise<{ locality: AdminLocality }> {
  return apiFetch(`/api/admin/localities/${id}/activate`, { method: 'POST' })
}

export async function deactivateLocality(id: number | string): Promise<{ locality: AdminLocality }> {
  return apiFetch(`/api/admin/localities/${id}/deactivate`, { method: 'POST' })
}

// ---- Tipos de Sede (/api/admin/branch-types) -------------------------------
// A diferencia de los 4 catálogos geográficos de arriba, CRUD completo --
// mismo patrón EXACTO que fetchWasteStreams()/createWasteStream()/etc. (ver
// BranchTypeController). Sin `tipo`/`import` -- branch_types no tiene esos
// conceptos.

export async function fetchBranchTypes(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminBranchType>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/branch-types${query}`)
}

export async function createBranchType(payload: CreateBranchTypePayload): Promise<{ branch_type: AdminBranchType }> {
  return apiFetch('/api/admin/branch-types', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchBranchType(id: number | string): Promise<{ branch_type: AdminBranchType }> {
  return apiFetch(`/api/admin/branch-types/${id}`)
}

export async function updateBranchType(
  id: number | string,
  payload: UpdateBranchTypePayload
): Promise<{ branch_type: AdminBranchType }> {
  return apiFetch(`/api/admin/branch-types/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateBranchType(id: number | string): Promise<{ branch_type: AdminBranchType }> {
  return apiFetch(`/api/admin/branch-types/${id}/activate`, { method: 'POST' })
}

export async function deactivateBranchType(id: number | string): Promise<{ branch_type: AdminBranchType }> {
  return apiFetch(`/api/admin/branch-types/${id}/deactivate`, { method: 'POST' })
}

// ---- Áreas Organizacionales (/api/admin/organizational-areas) -------------
// Batch 1/3 de Catálogos Maestros -- a diferencia de los 5 catálogos
// hermanos, NO es global (ver docblock de OrganizationalAreaController y de
// AdminOrganizationalArea en types.ts). `organizationId`: obligatorio en el
// query SOLO para un actor `isPlatformStaff()` -- el backend lo exige con
// 422 si falta para ese actor, y lo IGNORA (fuerza tenant propio) para
// cualquier otro. El caller (OrganizationalAreasListScreen) decide si lo
// manda según `useAuth().user?.is_platform_staff`, nunca lo asume aquí.
export async function fetchOrganizationalAreas(
  params: {
    organizationId?: number | string
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    parentAreaId?: number | string
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminOrganizationalArea>> {
  const query = buildQuery({
    organization_id: params.organizationId,
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    parent_area_id: params.parentAreaId,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/organizational-areas${query}`)
}

export async function createOrganizationalArea(
  payload: CreateOrganizationalAreaPayload
): Promise<{ organizational_area: AdminOrganizationalArea }> {
  return apiFetch('/api/admin/organizational-areas', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchOrganizationalArea(
  id: number | string
): Promise<{ organizational_area: AdminOrganizationalArea }> {
  return apiFetch(`/api/admin/organizational-areas/${id}`)
}

export async function updateOrganizationalArea(
  id: number | string,
  payload: UpdateOrganizationalAreaPayload
): Promise<{ organizational_area: AdminOrganizationalArea }> {
  return apiFetch(`/api/admin/organizational-areas/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateOrganizationalArea(
  id: number | string
): Promise<{ organizational_area: AdminOrganizationalArea }> {
  return apiFetch(`/api/admin/organizational-areas/${id}/activate`, { method: 'POST' })
}

export async function deactivateOrganizationalArea(
  id: number | string
): Promise<{ organizational_area: AdminOrganizationalArea }> {
  return apiFetch(`/api/admin/organizational-areas/${id}/deactivate`, { method: 'POST' })
}

// ---- Características de Peligrosidad (/api/admin/hazard-characteristics) --
// Batch 2/3 de Catálogos Maestros (RESPEL) -- CRUD completo, mismo patrón
// EXACTO que fetchBranchTypes()/createBranchType()/etc. (ver
// HazardCharacteristicController). `sort=risk_level&direction=desc` es el
// orden por defecto que pide la UI (mayor riesgo primero) -- el backend
// whitelist ya lo soporta (ver docblock del controller).

export async function fetchHazardCharacteristics(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminHazardCharacteristic>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/hazard-characteristics${query}`)
}

export async function createHazardCharacteristic(
  payload: CreateHazardCharacteristicPayload
): Promise<{ hazard_characteristic: AdminHazardCharacteristic }> {
  return apiFetch('/api/admin/hazard-characteristics', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchHazardCharacteristic(
  id: number | string
): Promise<{ hazard_characteristic: AdminHazardCharacteristic }> {
  return apiFetch(`/api/admin/hazard-characteristics/${id}`)
}

export async function updateHazardCharacteristic(
  id: number | string,
  payload: UpdateHazardCharacteristicPayload
): Promise<{ hazard_characteristic: AdminHazardCharacteristic }> {
  return apiFetch(`/api/admin/hazard-characteristics/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateHazardCharacteristic(
  id: number | string
): Promise<{ hazard_characteristic: AdminHazardCharacteristic }> {
  return apiFetch(`/api/admin/hazard-characteristics/${id}/activate`, { method: 'POST' })
}

export async function deactivateHazardCharacteristic(
  id: number | string
): Promise<{ hazard_characteristic: AdminHazardCharacteristic }> {
  return apiFetch(`/api/admin/hazard-characteristics/${id}/deactivate`, { method: 'POST' })
}

// ---- Categoría de Residuo (/api/admin/waste-categories) -------------------
// Batch 2/3 de Catálogos Maestros (RESPEL) -- mismo patrón EXACTO que arriba
// (ver WasteCategoryController). Sin particularidades de orden/filtro.

export async function fetchWasteCategories(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminWasteCategory>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/waste-categories${query}`)
}

export async function createWasteCategory(
  payload: CreateWasteCategoryPayload
): Promise<{ waste_category: AdminWasteCategory }> {
  return apiFetch('/api/admin/waste-categories', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchWasteCategory(id: number | string): Promise<{ waste_category: AdminWasteCategory }> {
  return apiFetch(`/api/admin/waste-categories/${id}`)
}

export async function updateWasteCategory(
  id: number | string,
  payload: UpdateWasteCategoryPayload
): Promise<{ waste_category: AdminWasteCategory }> {
  return apiFetch(`/api/admin/waste-categories/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateWasteCategory(id: number | string): Promise<{ waste_category: AdminWasteCategory }> {
  return apiFetch(`/api/admin/waste-categories/${id}/activate`, { method: 'POST' })
}

export async function deactivateWasteCategory(id: number | string): Promise<{ waste_category: AdminWasteCategory }> {
  return apiFetch(`/api/admin/waste-categories/${id}/deactivate`, { method: 'POST' })
}

// ---- Estado Físico (/api/admin/physical-states) ----------------------------
// Batch 2/3 de Catálogos Maestros (RESPEL) -- mismo patrón EXACTO que arriba
// (ver PhysicalStateController). El más simple de los 3 (sin `description`).

export async function fetchPhysicalStates(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminPhysicalState>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/physical-states${query}`)
}

export async function createPhysicalState(
  payload: CreatePhysicalStatePayload
): Promise<{ physical_state: AdminPhysicalState }> {
  return apiFetch('/api/admin/physical-states', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchPhysicalState(id: number | string): Promise<{ physical_state: AdminPhysicalState }> {
  return apiFetch(`/api/admin/physical-states/${id}`)
}

export async function updatePhysicalState(
  id: number | string,
  payload: UpdatePhysicalStatePayload
): Promise<{ physical_state: AdminPhysicalState }> {
  return apiFetch(`/api/admin/physical-states/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activatePhysicalState(id: number | string): Promise<{ physical_state: AdminPhysicalState }> {
  return apiFetch(`/api/admin/physical-states/${id}/activate`, { method: 'POST' })
}

export async function deactivatePhysicalState(id: number | string): Promise<{ physical_state: AdminPhysicalState }> {
  return apiFetch(`/api/admin/physical-states/${id}/deactivate`, { method: 'POST' })
}

// ---- Tipos de Embalaje (/api/admin/packaging-types) -----------------------
// Batch 3/3 (último) de Catálogos Maestros -- mismo patrón EXACTO que
// fetchPhysicalStates()/createPhysicalState()/etc. (ver
// PackagingTypeController). El más simple de los 3 (solo code/name).

export async function fetchPackagingTypes(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminPackagingType>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/packaging-types${query}`)
}

export async function createPackagingType(
  payload: CreatePackagingTypePayload
): Promise<{ packaging_type: AdminPackagingType }> {
  return apiFetch('/api/admin/packaging-types', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchPackagingType(id: number | string): Promise<{ packaging_type: AdminPackagingType }> {
  return apiFetch(`/api/admin/packaging-types/${id}`)
}

export async function updatePackagingType(
  id: number | string,
  payload: UpdatePackagingTypePayload
): Promise<{ packaging_type: AdminPackagingType }> {
  return apiFetch(`/api/admin/packaging-types/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activatePackagingType(id: number | string): Promise<{ packaging_type: AdminPackagingType }> {
  return apiFetch(`/api/admin/packaging-types/${id}/activate`, { method: 'POST' })
}

export async function deactivatePackagingType(id: number | string): Promise<{ packaging_type: AdminPackagingType }> {
  return apiFetch(`/api/admin/packaging-types/${id}/deactivate`, { method: 'POST' })
}

// ---- Estados del Embalaje (/api/admin/packaging-conditions) ---------------
// Batch 3/3 (último) de Catálogos Maestros -- mismo patrón EXACTO que arriba
// (ver PackagingConditionController). AVISO -- PROVISIONAL, ver
// AdminPackagingCondition en types.ts. `sort=risk_level` soportado por el
// backend igual que hazard-characteristics, pero esta pantalla NO lo usa
// como orden por defecto (a diferencia de hazard-characteristics) -- el
// riesgo aquí es NULLABLE, un orden por defecto por ese campo dejaría filas
// con `null` en posiciones inconsistentes.

export async function fetchPackagingConditions(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminPackagingCondition>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/packaging-conditions${query}`)
}

export async function createPackagingCondition(
  payload: CreatePackagingConditionPayload
): Promise<{ packaging_condition: AdminPackagingCondition }> {
  return apiFetch('/api/admin/packaging-conditions', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchPackagingCondition(
  id: number | string
): Promise<{ packaging_condition: AdminPackagingCondition }> {
  return apiFetch(`/api/admin/packaging-conditions/${id}`)
}

export async function updatePackagingCondition(
  id: number | string,
  payload: UpdatePackagingConditionPayload
): Promise<{ packaging_condition: AdminPackagingCondition }> {
  return apiFetch(`/api/admin/packaging-conditions/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activatePackagingCondition(
  id: number | string
): Promise<{ packaging_condition: AdminPackagingCondition }> {
  return apiFetch(`/api/admin/packaging-conditions/${id}/activate`, { method: 'POST' })
}

export async function deactivatePackagingCondition(
  id: number | string
): Promise<{ packaging_condition: AdminPackagingCondition }> {
  return apiFetch(`/api/admin/packaging-conditions/${id}/deactivate`, { method: 'POST' })
}

// ---- Tipos de Vehículo (/api/admin/vehicle-types) --------------------------
// Batch 3/3 (último) de Catálogos Maestros -- mismo patrón EXACTO que arriba
// (ver VehicleTypeController). AVISO -- PROVISIONAL, ver AdminVehicleType en
// types.ts.

export async function fetchVehicleTypes(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminVehicleType>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/vehicle-types${query}`)
}

export async function createVehicleType(
  payload: CreateVehicleTypePayload
): Promise<{ vehicle_type: AdminVehicleType }> {
  return apiFetch('/api/admin/vehicle-types', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchVehicleType(id: number | string): Promise<{ vehicle_type: AdminVehicleType }> {
  return apiFetch(`/api/admin/vehicle-types/${id}`)
}

export async function updateVehicleType(
  id: number | string,
  payload: UpdateVehicleTypePayload
): Promise<{ vehicle_type: AdminVehicleType }> {
  return apiFetch(`/api/admin/vehicle-types/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateVehicleType(id: number | string): Promise<{ vehicle_type: AdminVehicleType }> {
  return apiFetch(`/api/admin/vehicle-types/${id}/activate`, { method: 'POST' })
}

export async function deactivateVehicleType(id: number | string): Promise<{ vehicle_type: AdminVehicleType }> {
  return apiFetch(`/api/admin/vehicle-types/${id}/deactivate`, { method: 'POST' })
}

// ---- Organizaciones (/api/admin/organizations) -----------------------------
// Plan "CRUD de Organizaciones vs. Figma (solo Organizaciones)" -- pantalla
// EXCLUSIVA de platform staff (ver OrganizationController::index()/etc.,
// gate `isPlatformStaff()`, no una Policy de modelo -- las pantallas usan
// `useRequireAuth(undefined, { requirePlatformStaff: true })`, sin permiso
// RBAC asociado). Mismo patrón `apiFetch`/`buildQuery` que el resto de este
// archivo.

export async function fetchOrganizations(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: string
    /** Spec 017 (T031): `false` -> `active=0` (sin activar, aclaración 4). */
    active?: boolean
    businessRole?: string
    department?: number | string
    municipality?: number | string
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminOrganizationListItem> & { kpis: OrganizationKpi[] }> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    active: params.active === undefined ? undefined : params.active ? 1 : 0,
    business_role: params.businessRole,
    department: params.department,
    municipality: params.municipality,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/organizations${query}`)
}

export async function fetchOrganization(id: number | string): Promise<{ organization: AdminOrganizationDetail }> {
  return apiFetch(`/api/admin/organizations/${id}`)
}

// MISMA URL que fetchOrganization() -- el backend responde un shape
// distinto según quién pregunta (OrganizationController::show()): platform
// staff recibe el detalle completo (fetchOrganization/
// AdminOrganizationDetail), un Subgestor/Gestor con relación ACTIVA recibe
// el subconjunto acotado `LinkedOrganizationSummary`. Usado por
// LinkedGeneratorDetailScreen.tsx, nunca por OrganizationDetailScreen.tsx
// (esa sigue siendo exclusiva de platform staff).
export async function fetchLinkedOrganizationSummary(id: number | string): Promise<{ organization: LinkedOrganizationSummary }> {
  return apiFetch(`/api/admin/organizations/${id}`)
}

// Sedes y contactos del Generador vistos por su Subgestor/Gestor vinculado
// (2026-08-14). MISMA URL que usa platform staff -- el backend decide el
// shape según quién pregunta (ver `OrganizationController::branches()`/
// `contacts()`), igual que `fetchLinkedOrganizationSummary()` arriba. Se
// tipan aparte para que el frontend no asuma campos que no van a llegar.
export async function fetchLinkedGeneratorBranches(
  organizationId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<LinkedGeneratorBranch>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/organizations/${organizationId}/branches${query}`)
}

export async function fetchLinkedGeneratorContacts(
  organizationId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<LinkedGeneratorContact>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/organizations/${organizationId}/contacts${query}`)
}

export async function createOrganization(
  payload: CreateOrganizationPayload
): Promise<{ organization: AdminOrganization }> {
  return apiFetch('/api/admin/organizations', { method: 'POST', body: JSON.stringify(payload) })
}

// `tax_id`/`tax_id_type` NUNCA viajan aquí -- inmutables tras crear, el
// backend ni siquiera los valida en update() (ver UpdateOrganizationPayload
// en types.ts).
export async function updateOrganization(
  id: number | string,
  payload: UpdateOrganizationPayload
): Promise<{ organization: AdminOrganization }> {
  return apiFetch(`/api/admin/organizations/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// `is_active` es independiente de `organization_status_id` (ver
// OrganizationController::activate()) -- NUNCA cambia el badge de Estado.
export async function activateOrganization(id: number | string): Promise<{ organization: AdminOrganization }> {
  return apiFetch(`/api/admin/organizations/${id}/activate`, { method: 'POST' })
}

export async function deactivateOrganization(id: number | string): Promise<{ organization: AdminOrganization }> {
  return apiFetch(`/api/admin/organizations/${id}/deactivate`, { method: 'POST' })
}

// Tab "Sedes" -- solo lectura, sin filtros adicionales (ver
// OrganizationController::branches()).
export async function fetchOrganizationBranches(
  organizationId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<OrganizationBranch>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/organizations/${organizationId}/branches${query}`)
}

// Tab "Contactos" -- plan "CRUD de Sedes + Contactos" (D-P02/L-08). Reemplaza
// `fetchOrganizationPeople()`/`.../people` (pivote N:N `organization_contacts`
// nuevo, antes 1:1 vía `people.organization_id`) -- ver
// `OrganizationController::contacts()`. Ahora con create/link/revoke reales,
// ya no es de solo lectura (ver funciones abajo).
export async function fetchOrganizationContacts(
  organizationId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminOrganizationContact>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/organizations/${organizationId}/contacts${query}`)
}

// Crea un contacto NUEVO (Person nueva) o vincula uno EXISTENTE
// (`existing_contact_id`, ver `searchContacts()`) a la organización -- ver
// `OrganizationController::storeContact()`.
export async function createOrganizationContact(
  organizationId: number | string,
  payload: CreateOrganizationContactPayload
): Promise<{ organization_contact: OrganizationContactLink }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/contacts`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

// Edita SOLO el vínculo (branch_id/position_title/relationship_type/
// is_primary), NUNCA los datos de la Person -- ver
// `OrganizationController::updateContact()`.
export async function updateOrganizationContact(
  organizationId: number | string,
  organizationContactId: number | string,
  payload: UpdateOrganizationContactPayload
): Promise<{ organization_contact: OrganizationContactLink }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/contacts/${organizationContactId}`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  })
}

// Revoca el vínculo (is_active=false) -- NUNCA borra la Person ni la
// organización, idempotente. Ver `OrganizationController::revokeContact()`.
export async function revokeOrganizationContact(
  organizationId: number | string,
  organizationContactId: number | string
): Promise<{ organization_contact: OrganizationContactLink }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/contacts/${organizationContactId}/revoke`, {
    method: 'POST',
  })
}

// Selector "Vincular Contacto Existente" -- SIEMPRE usar este endpoint para
// poblar el combo (acotado al tenant del actor, o global si platform staff),
// nunca dejar que el usuario escriba un id a mano (ver
// `OrganizationController::searchContacts()`).
//
// `transportScheduleId` (lote 2026-07-19, cierre del gap "0 resultados" para
// el firmante del Generador en "Generar Manifiesto de Cargue"): cuando se
// manda, el backend acota la búsqueda a la organización GENERADORA real de
// esa `transport_schedule` (en vez de la organización del actor) -- IMPORTANTE:
// `q` pasa a ser OBLIGATORIO en el backend en ese caso (422 en `errors.q` si
// viene vacío/ausente), a diferencia del uso normal donde `q` es opcional.
// El caller es responsable de no invocar esto con `q` vacío cuando manda
// `transportScheduleId` (ver `ContactSearchSelect.tsx`, que nunca busca sin
// al menos un carácter). Puede además rechazar con 404 (programación
// inexistente) o 403 (`'No tiene acceso a esta programación de transporte.'`,
// actor sin permiso para operarla).
export async function searchContacts(
  params: { q?: string; perPage?: number; transportScheduleId?: number | string } = {}
): Promise<Paginated<ContactSearchResult>> {
  const query = buildQuery({
    q: params.q,
    per_page: params.perPage,
    transport_schedule_id: params.transportScheduleId,
  })
  return apiFetch(`/api/admin/organizations/contacts/search${query}`)
}

// Tab "Usuarios" -- mismo shape que fetchUsers()/fetchRoleUsers() (ver
// OrganizationController::users()).
export async function fetchOrganizationUsers(
  organizationId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminUser>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/organizations/${organizationId}/users${query}`)
}

// Tab "Actividad" -- exige AMBOS `isPlatformStaff()` Y `audit.read` en el
// backend (dos chequeos distintos, ver OrganizationController::activity());
// un 403 aquí es esperable para un platform staff sin `audit.read`. Mismo
// shape {event_type, description, actor, created_at} que
// fetchRoleActivity()/fetchPermissionActivity() -- tipo `RoleActivityEvent`
// reutilizado tal cual (no se crea un tipo `OrganizationActivityEvent`
// separado porque el backend limita `event_type` a los mismos 6 valores de
// `OrganizationController::BUSINESS_ROLE_EVENTS`, ya cubiertos por ese
// shape genérico {event_type: string, ...}).
export async function fetchOrganizationActivity(
  organizationId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<RoleActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/organizations/${organizationId}/activity${query}`)
}

// Catálogo "Tipo de Organización" (business_roles) -- GET
// /api/admin/business-roles, mismo gate `isPlatformStaff()` que el resto de
// OrganizationController (sin Policy de modelo). Cierra el gap declarado en
// organizationCatalogs.ts (BUSINESS_ROLES_FALLBACK ya eliminado, 2026-07-15)
// -- ordenado por `sort_order` en el backend, sin paginación (`{ data: [...] }`
// plano, no `Paginated<T>`).
export async function fetchBusinessRoles(
  params: { activeOnly?: boolean } = {}
): Promise<{ data: AdminBusinessRole[] }> {
  const query = buildQuery({ active_only: params.activeOnly ? '1' : undefined })
  return apiFetch(`/api/admin/business-roles${query}`)
}

// Catálogo "Estado" (organization_statuses) -- GET
// /api/admin/organization-statuses, mismo criterio que fetchBusinessRoles()
// arriba (mismo gate, mismo shape sin paginación, mismo cierre de gap --
// ver AVISO ya eliminado en organizationCatalogs.ts). Devuelve
// AdminOrganizationStatusOption (subconjunto de columnas, ver types.ts), NO
// el AdminOrganizationStatus completo que ya viaja eager-cargado en
// `organization.status`.
export async function fetchOrganizationStatuses(
  params: { activeOnly?: boolean } = {}
): Promise<{ data: AdminOrganizationStatusOption[] }> {
  const query = buildQuery({ active_only: params.activeOnly ? '1' : undefined })
  return apiFetch(`/api/admin/organization-statuses${query}`)
}

// "Tipo de Organización" (business_roles) -- calca EXACTAMENTE
// assignPermissionToRole()/revokePermissionFromRole() (pivote idempotente,
// nunca borra la fila).
export async function assignBusinessRoleToOrganization(
  organizationId: number | string,
  businessRoleId: number
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/business-roles/${businessRoleId}/assign`, {
    method: 'POST',
  })
}

// Fase 2 (2026-08-15): Gestor OPERATIVO (evalúa dentro de EcoLink) vs. DE
// REFERENCIA. Gobierna las dos barreras del cruce -- a un Gestor de referencia
// no se le puede solicitar evaluación, y sobre uno operativo no se puede
// delegar. Solo platform staff.
export async function setOrganizationGestorOperatingMode(
  organizationId: number | string,
  businessRoleId: number,
  operatesInPlatform: boolean
): Promise<{ message?: string; operates_in_platform: boolean }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/business-roles/${businessRoleId}/operating-mode`, {
    method: 'POST',
    body: JSON.stringify({ operates_in_platform: operatesInPlatform }),
  })
}

export async function revokeBusinessRoleFromOrganization(
  organizationId: number | string,
  businessRoleId: number
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/business-roles/${businessRoleId}/revoke`, {
    method: 'POST',
  })
}

// Marca un tipo de negocio YA ACTIVO como el primario de la organización
// (2026-09-28) -- mismo patrón EXACTO que assign/revoke de arriba. El
// backend responde 422 (`errors.business_role_id`) si el tipo no está
// activo para esta organización; `apiFetch` ya lo traduce a
// `ApiValidationError` (ver `ApiValidationError.firstError()`), igual que el
// resto de este archivo -- la UI solo debería llamar esto sobre un tipo ya
// marcado, así que en la práctica ese 422 no debería ocurrir desde aquí.
export async function setPrimaryBusinessRoleForOrganization(
  organizationId: number | string,
  businessRoleId: number
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/business-roles/${businessRoleId}/set-primary`, {
    method: 'POST',
  })
}

// ---- Módulos del Sidebar por Organización (reorganización del sidebar en --
// 7 grupos temáticos, 2026-09-28) -- EXCLUSIVO de platform staff (gate
// `is_platform_staff`, no un permiso RBAC), los 4 endpoints devuelven 403
// si el actor no lo es. Mismo patrón EXACTO que assignBusinessRoleToOrganization/
// revokeBusinessRoleFromOrganization de arriba.

// GET /api/admin/sidebar-modules -- catálogo completo (7 filas), sin estado
// de organización. Usado, por ejemplo, para poblar un selector genérico si
// hiciera falta -- la pantalla de gestión usa fetchOrganizationSidebarModules
// (abajo), que ya trae el estado resuelto.
export async function fetchSidebarModules(): Promise<{ data: AdminSidebarModule[] }> {
  return apiFetch('/api/admin/sidebar-modules')
}

// GET /api/admin/organizations/{organization}/sidebar-modules -- mismo
// catálogo, con `is_enabled`/`enabled_at` resueltos para ESA organización.
export async function fetchOrganizationSidebarModules(
  organizationId: number | string
): Promise<{ data: AdminOrganizationSidebarModule[] }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/sidebar-modules`)
}

export async function enableOrganizationSidebarModule(
  organizationId: number | string,
  sidebarModuleId: number
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/sidebar-modules/${sidebarModuleId}/enable`, {
    method: 'POST',
  })
}

export async function disableOrganizationSidebarModule(
  organizationId: number | string,
  sidebarModuleId: number
): Promise<{ message?: string }> {
  return apiFetch(`/api/admin/organizations/${organizationId}/sidebar-modules/${sidebarModuleId}/disable`, {
    method: 'POST',
  })
}

// Selector "Organización Matriz" (`parent_organization_id`) -- ver
// OrganizationController::search(). `excludeId` evita que el formulario de
// edición se ofrezca a sí mismo como su propia matriz. `capability` filtra
// por business_role activo (ej. `can_treat_waste` para el selector de
// organizaciones Gestor de CreateBranchTreatmentForm.tsx) -- mismo mecanismo
// que `Organization::hasCapability()`, ver whitelist de valores aceptados en
// `OrganizationController::search()`.
export async function searchOrganizations(
  params: { q?: string; excludeId?: number | string; perPage?: number; capability?: string } = {}
): Promise<Paginated<OrganizationSearchResult>> {
  const query = buildQuery({
    q: params.q,
    exclude_id: params.excludeId,
    per_page: params.perPage,
    capability: params.capability,
  })
  return apiFetch(`/api/admin/organizations/search${query}`)
}

// ---- Módulo standalone "Contactos" (/api/admin/contacts) ------------------
// Distinto de fetchOrganizationContacts()/createOrganizationContact()/etc.
// (esos siguen gestionando vínculos DENTRO del contexto de una organización/
// sede, sin tocar) -- ver docblock de AdminContact en types.ts. Acceso DUAL
// (mismo criterio que fetchBranches()): platform staff ve todos los
// contactos, un admin de tenant (`contacts.read`) solo los suyos -- ya
// resuelto por el backend, sin filtros de organización desde el cliente.
export async function fetchContacts(
  params: {
    page?: number
    perPage?: number
    search?: string
    sort?: 'first_name' | 'last_name' | 'document_number' | 'email'
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminContact>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/contacts${query}`)
}

export async function fetchContact(id: number | string): Promise<{ person: AdminContactDetail }> {
  return apiFetch(`/api/admin/contacts/${id}`)
}

// Edita SOLO los campos de la Persona -- EXCLUSIVO de platform staff (el
// backend responde 403 para cualquier otro actor, ver docblock de
// UpdateContactPayload en types.ts). El caller (ContactDetailScreen) nunca
// debe renderizar el formulario que llama a esta función si
// `user.is_platform_staff` no es `true`. Respuesta SIN `organization_links`
// (mismo shape que el detalle, ver ContactController::update()) -- el
// caller preserva el array ya cargado desde fetchContact().
export async function updateContact(
  id: number | string,
  payload: UpdateContactPayload
): Promise<{ person: Omit<AdminContactDetail, 'organization_links'> }> {
  return apiFetch(`/api/admin/contacts/${id}`, { method: 'PATCH', body: JSON.stringify(payload) })
}

// ---- Sedes (/api/admin/branches) -------------------------------------------
// Plan "CRUD de Sedes (Branches) + Contactos" -- acceso DUAL, ver docblock de
// `AdminBranch` en types.ts. `organizationId` como filtro SOLO tiene efecto
// si el actor es platform staff (el backend lo ignora si lo manda un tenant
// admin, ya acotado a la suya) -- el caller decide si lo manda según
// `useAuth().user?.is_platform_staff`, mismo criterio que
// `fetchOrganizationalAreas()`.
export async function fetchBranches(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    departmentId?: number | string
    municipalityId?: number | string
    status?: string
    branchTypeId?: number | string
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminBranch> & { kpis: BranchKpis }> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    department_id: params.departmentId,
    municipality_id: params.municipalityId,
    status: params.status,
    branch_type_id: params.branchTypeId,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/branches${query}`)
}

export async function fetchBranch(id: number | string): Promise<{ branch: AdminBranchDetail }> {
  return apiFetch(`/api/admin/branches/${id}`)
}

export async function createBranch(payload: CreateBranchPayload): Promise<{ branch: AdminBranch }> {
  return apiFetch('/api/admin/branches', { method: 'POST', body: JSON.stringify(payload) })
}

// `organization_id` NUNCA viaja aquí -- inmutable tras crear (ver
// `UpdateBranchPayload` en types.ts).
export async function updateBranch(
  id: number | string,
  payload: UpdateBranchPayload
): Promise<{ branch: AdminBranch; location_reset?: boolean }> {
  return apiFetch(`/api/admin/branches/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// `status` (badge de 3 colores) e `is_active` (este botón) son columnas
// INDEPENDIENTES -- ver docblock de `BranchController::activate()`.
export async function activateBranch(id: number | string): Promise<{ branch: AdminBranch }> {
  return apiFetch(`/api/admin/branches/${id}/activate`, { method: 'POST' })
}

export async function deactivateBranch(id: number | string): Promise<{ branch: AdminBranch }> {
  return apiFetch(`/api/admin/branches/${id}/deactivate`, { method: 'POST' })
}

// Marca la sede como principal de su organización y desmarca la anterior --
// ver `BranchController::setPrimary()`.
export async function setBranchPrimary(id: number | string): Promise<{ branch: AdminBranch }> {
  return apiFetch(`/api/admin/branches/${id}/set-primary`, { method: 'POST' })
}

// Tab "Usuarios" -- mismo shape que fetchUsers()/fetchOrganizationUsers().
export async function fetchBranchUsers(
  branchId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminUser>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/branches/${branchId}/users${query}`)
}

// Tab "Contactos" -- mismo shape que fetchOrganizationContacts(), filtrado a
// esta sede (ver `BranchController::contacts()`).
export async function fetchBranchContacts(
  branchId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminOrganizationContact>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/branches/${branchId}/contacts${query}`)
}

// Tab "Actividad" -- exige `audit.read` además de acceso a la sede, mismo
// shape {event_type, description, actor, created_at} que
// fetchOrganizationActivity()/fetchRoleActivity().
export async function fetchBranchActivity(
  branchId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<RoleActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/branches/${branchId}/activity${query}`)
}

// Tab "Residuos" (spec 005, FR-006/FR-007). `excluded` filtra por estado en la
// sede (opcional). POST/DELETE son idempotentes en el backend.
export async function fetchBranchWastes(
  branchId: number | string,
  params: { page?: number; perPage?: number; search?: string; excluded?: boolean } = {}
): Promise<BranchWastesResponse> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    excluded: params.excluded === undefined ? undefined : String(params.excluded),
  })
  return apiFetch(`/api/admin/branches/${branchId}/wastes${query}`)
}

// Pestaña "Sucursales" del detalle del residuo (spec 005, US6): el espejo de
// fetchBranchWastes(). Excluir/incluir reutiliza excludeBranchWaste()/
// includeBranchWaste(). 422 si el residuo no es de Generador.
export async function fetchWasteBranches(wasteId: number | string): Promise<WasteBranchesResponse> {
  return apiFetch(`/api/admin/wastes/${wasteId}/branches`)
}

export async function excludeBranchWaste(
  branchId: number | string,
  wasteId: number | string
): Promise<{ is_excluded: boolean }> {
  return apiFetch(`/api/admin/branches/${branchId}/wastes/${wasteId}/exclusion`, { method: 'POST' })
}

export async function includeBranchWaste(
  branchId: number | string,
  wasteId: number | string
): Promise<{ is_excluded: boolean }> {
  return apiFetch(`/api/admin/branches/${branchId}/wastes/${wasteId}/exclusion`, { method: 'DELETE' })
}

// ---- Vehículos (/api/admin/vehicles) ---------------------------------------
// CRUD de Vehículos (RN-VEH-001 a RN-VEH-008, CU-051.1/.2/.3/.4) -- mismo
// patrón EXACTO que fetchBranches()/fetchBranch()/etc. (acceso DUAL, ver
// docblock de `AdminVehicle` en types.ts). `organizationId` como filtro SOLO
// tiene efecto para platform staff, mismo criterio que `fetchBranches()`.
export async function fetchVehicles(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    vehicleTypeId?: number | string
    operationalStatus?: string
    // Fichas Activos/Inactivos (2026-11-03): `is_active` en el backend.
    isActive?: boolean
    supportsHazmat?: boolean
    hasGps?: boolean
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminVehicle> & { kpis: VehicleKpis }> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    vehicle_type_id: params.vehicleTypeId,
    operational_status: params.operationalStatus,
    is_active: params.isActive === undefined ? undefined : params.isActive ? 1 : 0,
    supports_hazmat: params.supportsHazmat === undefined ? undefined : String(params.supportsHazmat),
    has_gps: params.hasGps === undefined ? undefined : String(params.hasGps),
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/vehicles${query}`)
}

export async function fetchVehicle(id: number | string): Promise<{ vehicle: AdminVehicleDetail }> {
  return apiFetch(`/api/admin/vehicles/${id}`)
}

export async function createVehicle(payload: CreateVehiclePayload): Promise<{ vehicle: AdminVehicle }> {
  return apiFetch('/api/admin/vehicles', { method: 'POST', body: JSON.stringify(payload) })
}

// `organization_id` NUNCA viaja aquí -- inmutable tras crear (ver
// `UpdateVehiclePayload` en types.ts).
export async function updateVehicle(
  id: number | string,
  payload: UpdateVehiclePayload
): Promise<{ vehicle: AdminVehicle }> {
  return apiFetch(`/api/admin/vehicles/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// `operational_status`/`is_active` se gestionan EXCLUSIVAMENTE aquí, nunca
// vía updateVehicle() -- permiso granular `vehicles.activate`/`.deactivate`,
// distinto de `vehicles.update` (ver VehicleController::activate()).
export async function activateVehicle(id: number | string): Promise<{ vehicle: AdminVehicle }> {
  return apiFetch(`/api/admin/vehicles/${id}/activate`, { method: 'POST' })
}

export async function deactivateVehicle(id: number | string): Promise<{ vehicle: AdminVehicle }> {
  return apiFetch(`/api/admin/vehicles/${id}/deactivate`, { method: 'POST' })
}

// Tab "Actividad" -- exige `audit.read` además de acceso al vehículo, mismo
// shape {event_type, description, actor, created_at} que
// fetchBranchActivity()/fetchOrganizationActivity().
export async function fetchVehicleActivity(
  vehicleId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<RoleActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/vehicles/${vehicleId}/activity${query}`)
}

// ---- Catálogo "Tratamientos" (/api/admin/treatments) ----------------------
// Módulo Tratamiento (RN-063/D-R02) -- mismo patrón EXACTO que
// fetchWasteCategories()/etc. (catálogo global, CRUD completo). Escritura
// (`create`/`update`/`activate`/`deactivate`) EXCLUSIVA de platform staff en
// el backend (`TreatmentPolicy`) -- el caller oculta esos controles si
// `!user.is_platform_staff`, ver TreatmentDetailScreen.tsx/
// TreatmentsListScreen.tsx.
export async function fetchTreatments(
  params: {
    page?: number
    perPage?: number
    search?: string
    treatmentType?: string
    riskLevel?: string
    status?: 'active' | 'inactive'
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminTreatment>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    treatment_type: params.treatmentType,
    risk_level: params.riskLevel,
    status: params.status,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/treatments${query}`)
}

export async function createTreatment(payload: CreateTreatmentPayload): Promise<{ treatment: AdminTreatment }> {
  return apiFetch('/api/admin/treatments', { method: 'POST', body: JSON.stringify(payload) })
}

export async function fetchTreatment(id: number | string): Promise<{ treatment: AdminTreatmentDetail }> {
  return apiFetch(`/api/admin/treatments/${id}`)
}

export async function updateTreatment(
  id: number | string,
  payload: UpdateTreatmentPayload
): Promise<{ treatment: AdminTreatment }> {
  return apiFetch(`/api/admin/treatments/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateTreatment(id: number | string): Promise<{ treatment: AdminTreatment }> {
  return apiFetch(`/api/admin/treatments/${id}/activate`, { method: 'POST' })
}

export async function deactivateTreatment(id: number | string): Promise<{ treatment: AdminTreatment }> {
  return apiFetch(`/api/admin/treatments/${id}/deactivate`, { method: 'POST' })
}

// ---- "Tratamientos de Sucursal" (/api/admin/branch-treatments) -----------
// Habilitación de Tratamientos por Sede (RN-063/D-R02) -- mismo patrón
// EXACTO que fetchVehicles()/fetchVehicle()/etc. (acceso DUAL, ver docblock
// de `AdminBranchTreatment` en types.ts). `organizationId` como filtro SOLO
// tiene efecto para platform staff, mismo criterio que `fetchVehicles()`.
export async function fetchBranchTreatments(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    branchId?: number | string
    treatmentId?: number | string
    operationalStatus?: string
    // Fichas Activos/Inactivos (2026-11-03): `is_active` en el backend.
    isActive?: boolean
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminBranchTreatment> & { kpis: BranchTreatmentKpis }> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    branch_id: params.branchId,
    treatment_id: params.treatmentId,
    operational_status: params.operationalStatus,
    is_active: params.isActive === undefined ? undefined : params.isActive ? 1 : 0,
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/branch-treatments${query}`)
}

export async function fetchBranchTreatment(
  id: number | string
): Promise<{ branch_treatment: AdminBranchTreatmentDetail }> {
  return apiFetch(`/api/admin/branch-treatments/${id}`)
}

export async function createBranchTreatment(
  payload: CreateBranchTreatmentPayload
): Promise<{ branch_treatment: AdminBranchTreatment }> {
  return apiFetch('/api/admin/branch-treatments', { method: 'POST', body: JSON.stringify(payload) })
}

// `organization_id` NUNCA viaja aquí -- inmutable tras crear (ver
// `UpdateBranchTreatmentPayload` en types.ts).
export async function updateBranchTreatment(
  id: number | string,
  payload: UpdateBranchTreatmentPayload
): Promise<{ branch_treatment: AdminBranchTreatment }> {
  return apiFetch(`/api/admin/branch-treatments/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateBranchTreatment(
  id: number | string
): Promise<{ branch_treatment: AdminBranchTreatment }> {
  return apiFetch(`/api/admin/branch-treatments/${id}/activate`, { method: 'POST' })
}

export async function deactivateBranchTreatment(
  id: number | string
): Promise<{ branch_treatment: AdminBranchTreatment }> {
  return apiFetch(`/api/admin/branch-treatments/${id}/deactivate`, { method: 'POST' })
}

// Tab "Actividad" -- exige `audit.read` además de acceso al tratamiento de
// sede, mismo shape {event_type, description, actor, created_at} que
// fetchVehicleActivity()/fetchBranchActivity().
export async function fetchBranchTreatmentActivity(
  branchTreatmentId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<RoleActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/branch-treatments/${branchTreatmentId}/activity${query}`)
}

// Tab "Corrientes" -- REEMPLAZA la lista COMPLETA de corrientes Y/A
// permitidas (selección múltiple tipo checklist, no assign/revoke
// individual) -- ver `BranchTreatmentController::syncAllowedWasteStreams()`.
export async function syncBranchTreatmentAllowedWasteStreams(
  branchTreatmentId: number | string,
  wasteStreamIds: number[]
): Promise<{ branch_treatment: AdminBranchTreatmentDetail }> {
  return apiFetch(`/api/admin/branch-treatments/${branchTreatmentId}/allowed-waste-streams`, {
    method: 'PUT',
    body: JSON.stringify({ waste_stream_ids: wasteStreamIds }),
  })
}

// Mismo patrón exacto que syncBranchTreatmentAllowedWasteStreams(), eje
// Códigos UN -- ver `BranchTreatmentController::syncAllowedUnCodes()`.
export async function syncBranchTreatmentAllowedUnCodes(
  branchTreatmentId: number | string,
  unCodeIds: number[]
): Promise<{ branch_treatment: AdminBranchTreatmentDetail }> {
  return apiFetch(`/api/admin/branch-treatments/${branchTreatmentId}/allowed-un-codes`, {
    method: 'PUT',
    body: JSON.stringify({ un_code_ids: unCodeIds }),
  })
}

// ---- Catálogos de solo lectura del wizard de Residuos ----------------------
// `waste-types`/`measurement-units`/`generation-frequencies`/
// `waste-operational-statuses` -- ya sembrados, SOLO lectura para este lote
// (sin create/update/activate -- esas pantallas de catálogo quedan fuera de
// alcance). Mismo patrón `buildQuery` que el resto de catálogos simples.

export async function fetchWasteTypes(
  params: { page?: number; perPage?: number; search?: string; status?: 'active' | 'inactive' } = {}
): Promise<Paginated<AdminWasteType>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
  })
  return apiFetch(`/api/admin/waste-types${query}`)
}

export async function fetchMeasurementUnits(
  params: { page?: number; perPage?: number; search?: string; status?: 'active' | 'inactive' } = {}
): Promise<Paginated<AdminMeasurementUnit>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
  })
  return apiFetch(`/api/admin/measurement-units${query}`)
}

export async function fetchGenerationFrequencies(
  params: { page?: number; perPage?: number; search?: string; status?: 'active' | 'inactive' } = {}
): Promise<Paginated<AdminGenerationFrequency>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
  })
  return apiFetch(`/api/admin/generation-frequencies${query}`)
}

export async function fetchWasteOperationalStatuses(
  params: { page?: number; perPage?: number; search?: string; status?: 'active' | 'inactive' } = {}
): Promise<Paginated<AdminWasteOperationalStatus>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
  })
  return apiFetch(`/api/admin/waste-operational-statuses${query}`)
}

// ---- Núcleo del Módulo Residuos (/api/admin/wastes) -----------------------
// Declaración + clasificación (wizard de 5 pasos) -- mismo patrón EXACTO que
// fetchVehicles()/fetchVehicle()/etc. (acceso DUAL, ver docblock de
// `AdminWaste` en types.ts). `organizationId` como filtro SOLO tiene efecto
// para platform staff, mismo criterio que `fetchVehicles()`.
//
// `withViableTreatment` (-> `with_viable_treatment=1`): cierre del gap de
// contrato señalado en el lote del wizard de Solicitudes de Servicio --
// reutiliza `Waste::scopeWithViableTreatment()` (ya existía en el modelo,
// nunca se exponía como filtro de `index()`). ADITIVO al resto de filtros
// (nunca reemplaza el scoping de organización de arriba). Ver
// `ServiceRequestWizard.tsx` (Paso 2, "Residuos Disponibles Para Solicitar")
// -- reemplaza el workaround N+1 que traía TODOS los residuos y filtraba en
// cliente contra `fetchWasteTreatmentApprovals()` por cada uno.
export async function fetchWastes(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    // Sin `branchId` (spec 005, R4): el backend quitó el filtro `branch_id`
    // de `GET /api/admin/wastes`; el residuo aplica en todas las sedes.
    wasteCategoryId?: number | string
    status?: WasteStatus
    operationalStatusId?: number | string
    withViableTreatment?: boolean
    pendingEvaluation?: boolean
    sort?: string
    direction?: 'asc' | 'desc'
  } = {}
): Promise<Paginated<AdminWaste> & { kpis: WasteKpis }> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    waste_category_id: params.wasteCategoryId,
    status: params.status,
    operational_status_id: params.operationalStatusId,
    with_viable_treatment: params.withViableTreatment === undefined ? undefined : String(params.withViableTreatment),
    pending_evaluation: params.pendingEvaluation === undefined ? undefined : String(params.pendingEvaluation),
    sort: params.sort,
    direction: params.direction,
  })
  return apiFetch(`/api/admin/wastes${query}`)
}

export async function fetchWaste(id: number | string): Promise<{ waste: AdminWasteDetail }> {
  return apiFetch(`/api/admin/wastes/${id}`)
}

// GET /api/admin/wastes/next-code -- código interno que el sistema propone
// (RN-047, `WasteController::nextCode()`). Un tenant siempre recibe el de su
// organización; platform staff debe indicar cuál.
export async function fetchNextWasteCode(organizationId?: number): Promise<{ code: string }> {
  return apiFetch(`/api/admin/wastes/next-code${buildQuery({ organization_id: organizationId })}`)
}

export async function createWaste(payload: CreateWastePayload): Promise<{ waste: AdminWaste }> {
  return apiFetch('/api/admin/wastes', { method: 'POST', body: JSON.stringify(payload) })
}

// `organization_id` NUNCA viaja aquí -- inmutable tras crear (ver
// `UpdateWastePayload` en types.ts).
export async function updateWaste(id: number | string, payload: UpdateWastePayload): Promise<{ waste: AdminWaste }> {
  return apiFetch(`/api/admin/wastes/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

export async function activateWaste(id: number | string): Promise<{ waste: AdminWaste }> {
  return apiFetch(`/api/admin/wastes/${id}/activate`, { method: 'POST' })
}

export async function deactivateWaste(id: number | string): Promise<{ waste: AdminWaste }> {
  return apiFetch(`/api/admin/wastes/${id}/deactivate`, { method: 'POST' })
}

// Workflow de declaración -- BR -> DEC. Ver `WasteController::submit()`
// (422 si falta algún campo obligatorio o ninguna corriente/UN asignado).
// Spec 004 (contracts/api.md): si el residuo tiene un preaprobado de origen
// válido, hereda la aprobación técnica y queda APR (spec 008: antes CLS)
// (`inherited_treatment_approval`); si el origen ya no es válido, queda DEC sin
// heredar y `preapproved_warning` trae el aviso para el usuario (FR-013).
export type SubmitWasteResponse = {
  waste: AdminWaste
  inherited_treatment_approval: AdminTreatmentApprovalForWaste | null
  preapproved_warning: string | null
}

export async function submitWaste(id: number | string): Promise<SubmitWasteResponse> {
  return apiFetch(`/api/admin/wastes/${id}/submit`, { method: 'POST' })
}

// Sin startReviewWaste()/classifyWaste() desde el 2026-11-05: el estado del
// residuo lo gobierna la evaluación del Gestor y el backend quitó esas rutas.

// DEC|REV -> BR (reversible).
export async function rejectWaste(id: number | string, payload: RejectWastePayload): Promise<{ waste: AdminWaste }> {
  return apiFetch(`/api/admin/wastes/${id}/reject`, { method: 'POST', body: JSON.stringify(payload) })
}

// APR <-> SUS. Exclusivo del staff de EcoLink (permiso `wastes.suspend` Y
// `isPlatformStaff()`): un residuo Aprobado ya arrastra solicitudes y
// certificados, así que retirarlo de circulación no es una acción del cliente.
// Nunca retrocede a Borrador -- se conserva toda su trazabilidad.
export async function suspendWaste(
  id: number | string,
  payload: { reason: string }
): Promise<{ waste: AdminWaste }> {
  return apiFetch(`/api/admin/wastes/${id}/suspend`, { method: 'POST', body: JSON.stringify(payload) })
}

export async function reactivateWaste(id: number | string): Promise<{ waste: AdminWaste }> {
  return apiFetch(`/api/admin/wastes/${id}/reactivate`, { method: 'POST' })
}

// Reemplaza la pivote COMPLETA de corrientes Y/A asignadas -- Paso 2 del
// wizard (Caracterización). Ver `WasteController::syncWasteStreams()`.
export async function syncWasteWasteStreams(
  wasteId: number | string,
  wasteStreamIds: number[]
): Promise<{ waste: AdminWasteDetail }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/waste-streams`, {
    method: 'PUT',
    body: JSON.stringify({ waste_stream_ids: wasteStreamIds }),
  })
}

// Mismo patrón exacto que syncWasteWasteStreams(), eje Códigos UN.
export async function syncWasteUnCodes(
  wasteId: number | string,
  unCodeIds: number[]
): Promise<{ waste: AdminWasteDetail }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/un-codes`, {
    method: 'PUT',
    body: JSON.stringify({ un_code_ids: unCodeIds }),
  })
}

// Reemplaza la pivote completa de Características de Peligrosidad -- el
// backend recalcula `waste_danger` automáticamente tras esto (ver
// `Waste::recalculateWasteDanger()`), NUNCA se envía `waste_danger` desde
// aquí.
export async function syncWasteHazardCharacteristics(
  wasteId: number | string,
  hazardCharacteristicIds: number[]
): Promise<{ waste: AdminWasteDetail }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/hazard-characteristics`, {
    method: 'PUT',
    body: JSON.stringify({ hazard_characteristic_ids: hazardCharacteristicIds }),
  })
}

// Tab "Actividad" -- mismo shape {event_type, description, actor, created_at}
// que fetchVehicleActivity()/fetchBranchTreatmentActivity().
export async function fetchWasteActivity(
  wasteId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<WasteActivityEvent>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/wastes/${wasteId}/activity${query}`)
}

// Tab "Evidencias" / Paso 4 del wizard -- archivos activos agrupados por
// `file_category`, ver `WasteController::files()`.
export async function fetchWasteFiles(
  wasteId: number | string,
  params: { fileCategory?: WasteFileCategory } = {}
): Promise<{ files: WasteFilesByCategory }> {
  const query = buildQuery({ file_category: params.fileCategory })
  return apiFetch(`/api/admin/wastes/${wasteId}/files${query}`)
}

// ---- "Residuos Preaprobados" (/api/admin/preapproved-wastes) --------------
// Catálogo de referencia auto-declarado/auto-aprobado por una organización
// Gestor (RN-191, ver docblock completo de `PreapprovedWasteController` y de
// los tipos en types.ts). `organizationId` como filtro SOLO tiene efecto para
// platform staff, mismo criterio EXACTO que `fetchOrganizationalAreas()`/
// `fetchWastes()`. SIN kpis en la respuesta (a diferencia de
// `fetchWastes()`/`fetchBranchTreatments()`) -- `index()` no los calcula.
export async function fetchPreapprovedWastes(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
  } = {}
): Promise<Paginated<AdminPreapprovedWaste>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
  })
  return apiFetch(`/api/admin/preapproved-wastes${query}`)
}

export async function fetchPreapprovedWaste(
  id: number | string
): Promise<{ waste: AdminPreapprovedWasteDetail }> {
  return apiFetch(`/api/admin/preapproved-wastes/${id}`)
}

// `waste->fresh([...])` en el backend NO incluye
// `treatmentApprovals.branchTreatment.branch` (solo `.treatment`) -- GAP de
// contrato documentado (no se corrige aquí, ver docblock del controller):
// tras crear/editar, las pantallas deben navegar/refrescar contra
// `fetchPreapprovedWaste()` (show(), SIEMPRE completo) en vez de confiar en
// esta respuesta para pintar el detalle completo.
export async function createPreapprovedWaste(
  payload: CreatePreapprovedWastePayload
): Promise<{ waste: AdminPreapprovedWaste }> {
  return apiFetch('/api/admin/preapproved-wastes', { method: 'POST', body: JSON.stringify(payload) })
}

// `organization_id`/`waste_type_id` NUNCA viajan aquí -- inmutables tras
// crear (ver `UpdatePreapprovedWastePayload` en types.ts). Mismo GAP de
// `branchTreatment.branch` que `createPreapprovedWaste()` -- ver comentario
// arriba.
export async function updatePreapprovedWaste(
  id: number | string,
  payload: UpdatePreapprovedWastePayload
): Promise<{ waste: AdminPreapprovedWaste }> {
  return apiFetch(`/api/admin/preapproved-wastes/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// Cascada: activa/desactiva TAMBIÉN la `WasteTreatmentApproval` asociada (ver
// docblock de `activate()`/`deactivate()` en el backend). Devuelve
// `waste->fresh()` SIN relaciones -- ver `AdminPreapprovedWaste.organization?`
// etc. arriba.
export async function activatePreapprovedWaste(
  id: number | string
): Promise<{ waste: AdminPreapprovedWaste }> {
  return apiFetch(`/api/admin/preapproved-wastes/${id}/activate`, { method: 'POST' })
}

export async function deactivatePreapprovedWaste(
  id: number | string
): Promise<{ waste: AdminPreapprovedWaste }> {
  return apiFetch(`/api/admin/preapproved-wastes/${id}/deactivate`, { method: 'POST' })
}

// ---- Archivos transversales (/api/admin/files) ----------------------------
// Subida REAL a disco (S3 en prod, `local` en dev vía Laravel Storage, ver
// docblock de `FileController`). `apiFetch` detecta `FormData` y omite
// `Content-Type: application/json` -- mismo mecanismo que
// importWasteStreams()/importUnCodes().
export async function uploadFile(payload: UploadFilePayload): Promise<{ file: AdminFile }> {
  const formData = new FormData()
  formData.append('file', payload.file)
  formData.append('entity_type', payload.entityType)
  formData.append('entity_id', String(payload.entityId))
  formData.append('file_category', payload.fileCategory)
  if (payload.description) formData.append('description', payload.description)
  return apiFetch('/api/admin/files', { method: 'POST', body: formData })
}

// Soft-delete únicamente -- ver `FileController::destroy()`.
export async function deleteFile(id: number | string): Promise<{ message: string }> {
  return apiFetch(`/api/admin/files/${id}`, { method: 'DELETE' })
}

// Descarga de archivos (`GET /admin/files/{id}/download`, FileController::
// download()) -- fix de un bug real (2026-09-28): reemplaza el antiguo
// `getFileDownloadUrl()` + `<a href>`/`window.open` directo a un endpoint
// `auth:sanctum`. Una navegación de navegador plana no manda
// `Accept: application/json` (dispara el manejo de "no autenticado" roto
// del backend) y no puede reaccionar a un error con un mensaje propio -- le
// muestra al usuario el JSON crudo del backend en vez de un mensaje legible.
//
// El binario NUNCA pasa por `apiFetch()` (que siempre hace `response.json()`,
// incompatible con un binario) -- fetch explícito + manejo de error propio.
// Es un GET que no muta estado: NO pasa por el ciclo CSRF de `apiFetch`
// (`ensureCsrfCookie()`), solo necesita la cookie de sesión (`credentials:
// 'include'`) + el header `Accept` que evita el manejo roto del backend.
async function fetchFileBlob(id: number | string): Promise<Blob> {
  return fetchAuthenticatedBlob(`/api/admin/files/${id}/download`)
}

async function fetchAuthenticatedBlob(path: string): Promise<Blob> {
  const response = await fetch(apiUrl(path), {
    credentials: 'include',
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    const body = await response.json().catch(() => null)
    if (response.status === 401) {
      throw new Error('Tu sesión expiró. Vuelve a iniciar sesión.')
    }
    throw new Error(body?.message ?? `Error inesperado (${response.status}).`)
  }

  return response.blob()
}

// Blob -> `URL.createObjectURL` -> `<a download>` sintético -> click ->
// `URL.revokeObjectURL` -- patrón que nació con el CSV generado en cliente de
// la carga de residuos (ya retirado, specs/003), aplicado aquí a un archivo
// remoto autenticado.
export async function downloadFile(id: number | string, filename: string): Promise<void> {
  saveBlob(await fetchFileBlob(id), filename)
}

function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  // Revocar en el siguiente tick, no de forma síncrona -- algunos navegadores
  // pueden cancelar una descarga grande en curso si el object URL se invalida
  // antes de que terminen de iniciarla (evidencias/manifiestos con valor legal).
  setTimeout(() => URL.revokeObjectURL(url), 0)
}

// Mismo fetch autenticado que `downloadFile()`, pero devuelve el object URL
// en vez de disparar la descarga -- para thumbnails/lightbox de imágenes
// (`WASTE_PHOTO`). El caller es responsable de revocar la URL cuando ya no
// la necesita (`URL.revokeObjectURL`), típicamente al desmontar/cerrar.
export async function fetchFileObjectUrl(id: number | string): Promise<string> {
  const blob = await fetchFileBlob(id)
  return URL.createObjectURL(blob)
}

// ---- "Evaluación del Gestor" (waste_treatment_approvals) -------------------
// Ver docblock de `WasteTreatmentApprovalController`/tipos en types.ts.

// GET /api/admin/branch-treatments/available -- exploración pública
// (cualquier usuario autenticado) de tratamientos de sede ACTIVOS de
// organizaciones Gestor, filtrada opcionalmente por corrientes/UN
// compatibles (arrays -- de ahí el `URLSearchParams.append` manual en vez de
// `buildQuery`, que solo soporta valores escalares).
export async function fetchAvailableBranchTreatments(
  // `delegatedOnly` (Fase 2, 2026-08-15): solo Gestores DE REFERENCIA sobre los
  // que el actor puede registrar una evaluación delegada. Para un Subgestor,
  // además, solo los que tenga vinculados. Sin él, el selector ofrecería
  // Gestores que el backend rechaza con 422.
  //
  // `ownOnly` (spec 006, FR-019): solo los tratamientos activos de la
  // organización del actor (Gestor que asigna u ofrece), con `compatibility`
  // calculada contra el residuo (`wasteId` o corrientes/UN) y sin excluir nada.
  params: {
    wasteStreamIds?: number[]
    unCodeIds?: number[]
    delegatedOnly?: boolean
    ownOnly?: boolean
    wasteId?: number | string
  } = {}
): Promise<{ branch_treatments: AvailableBranchTreatment[] }> {
  const query = new URLSearchParams()
  for (const id of params.wasteStreamIds ?? []) query.append('waste_stream_ids[]', String(id))
  for (const id of params.unCodeIds ?? []) query.append('un_code_ids[]', String(id))
  if (params.delegatedOnly) query.append('delegated_only', '1')
  if (params.ownOnly) query.append('own_only', '1')
  if (params.wasteId !== undefined) query.append('waste_id', String(params.wasteId))
  const qs = query.toString()
  return apiFetch(`/api/admin/branch-treatments/available${qs ? `?${qs}` : ''}`)
}

// GET /api/admin/wastes/{waste}/treatment-approvals -- visible para el
// dueño del residuo (ve TODAS) y para cada Gestor (solo la suya) -- ver
// `indexForWaste()`.
export async function fetchWasteTreatmentApprovals(
  wasteId: number | string,
  params: { page?: number; perPage?: number } = {}
): Promise<Paginated<AdminTreatmentApprovalForWaste>> {
  const query = buildQuery({ page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/wastes/${wasteId}/treatment-approvals${query}`)
}

// ---- Spec 006: solicitudes de evaluación (contracts/api.md) ---------------

// Modal "Solicitar Evaluación" del Generador (FR-001): Gestores y Subgestores
// con relación activa, sin tratamientos ni sedes.
export async function fetchEvaluationCounterparties(
  wasteId: number | string
): Promise<{ counterparties: EvaluationCounterparty[] }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/evaluation-counterparties`)
}

// FR-002 a FR-005: solo el destinatario; el residuo pasa a En Revisión.
export async function createEvaluationRequest(
  wasteId: number | string,
  recipientOrganizationId: number
): Promise<{ evaluation_request: WasteEvaluationRequest }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/evaluation-requests`, {
    method: 'POST',
    body: JSON.stringify({ recipient_organization_id: recipientOrganizationId }),
  })
}

// Recibidas (soy destinatario) o enviadas (las pedí yo; para el Generador va
// enmascarado). Paginado plano, `per_page` acotado a 100 en el backend.
// `wasteId` filtra dentro del alcance del actor.
export async function fetchEvaluationRequests(params: {
  scope: 'received' | 'sent'
  status?: EvaluationRequestStatus
  wasteId?: number | string
  page?: number
  perPage?: number
}): Promise<Paginated<WasteEvaluationRequest>> {
  const query = buildQuery({
    scope: params.scope,
    status: params.status,
    waste_id: params.wasteId,
    page: params.page,
    per_page: params.perPage,
  })
  return apiFetch(`/api/admin/evaluation-requests${query}`)
}

// `abilities` las calcula el backend para el actor (can_assign, ...).
export async function fetchEvaluationRequest(
  id: number | string
): Promise<{ evaluation_request: WasteEvaluationRequestDetail; abilities: EvaluationRequestAbilities }> {
  // `no-store`: tras una acción se vuelve a pedir y nunca debe salir de la
  // caché HTTP del navegador (prueba en navegador, 2026-11-06).
  return apiFetch(`/api/admin/evaluation-requests/${id}`, { cache: 'no-store' })
}

// FR-010: el Subgestor destinatario reenvía a un Gestor vinculado que opera en
// EcoLink (sin tratamiento). La raíz queda FORWARDED y nace una hija PENDING.
export async function forwardEvaluationRequest(
  id: number | string,
  gestorOrganizationId: number
): Promise<{ evaluation_request: WasteEvaluationRequest }> {
  return apiFetch(`/api/admin/evaluation-requests/${id}/forward`, {
    method: 'POST',
    body: JSON.stringify({ gestor_organization_id: gestorOrganizationId }),
  })
}

// FR-014: el destinatario declina con motivo obligatorio (máx. 1000).
export async function declineEvaluationRequest(
  id: number | string,
  reason: string
): Promise<{ evaluation_request: WasteEvaluationRequest }> {
  return apiFetch(`/api/admin/evaluation-requests/${id}/decline`, {
    method: 'POST',
    body: JSON.stringify({ reason }),
  })
}

// FR-007: el Gestor destinatario asigna un tratamiento propio; crea la
// evaluación y la solicitud pasa a ASSIGNED.
export async function assignEvaluationRequestTreatment(
  id: number | string,
  branchTreatmentId: number
): Promise<{ evaluation_request: WasteEvaluationRequest; treatment_approval: { id: number } }> {
  return apiFetch(`/api/admin/evaluation-requests/${id}/assign-treatment`, {
    method: 'POST',
    body: JSON.stringify({ branch_treatment_id: branchTreatmentId }),
  })
}

// POST /api/admin/wastes/{waste}/treatment-approvals -- el dueño del
// residuo elige un `branch_treatment_id` de un Gestor -- esa elección ES la
// invitación. Rate-limited (10/min) y rechaza duplicado activo con 422.
export async function createWasteTreatmentApprovalRequest(
  wasteId: number | string,
  payload: CreateTreatmentApprovalRequestPayload
): Promise<{ treatment_approval: AdminTreatmentApprovalForWaste }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/treatment-approvals`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

// GET /api/admin/wastes/{waste}/preapproved-matches -- "Tratamiento
// Preaprobado Detectado" (Paso 2 del wizard / tab Tratamientos). Requiere
// que el residuo ya tenga corrientes/UN asignados EN EL SERVIDOR (el
// backend consulta `waste_stream_assignments`/`waste_un_codes`, no el
// estado local del wizard) -- el caller debe sincronizar la clasificación
// antes de llamar esto. Puede devolver lista vacía.
export async function fetchWastePreapprovedMatches(
  wasteId: number | string
): Promise<{ matches: PreapprovedTreatmentMatch[] }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/preapproved-matches`)
}

// POST /api/admin/wastes/{waste}/preapproved-matches/{treatmentApproval}/use
// -- el Generador usa la sugerencia (spec 004, FR-017b, contracts/api.md):
// - residuo en BR: 200 `{ waste, inherited: false }`. Solo deja elegido el
//   tratamiento (`preapproved_source_mode = 'SUGGESTION'`); el estado no cambia
//   y la herencia ocurre al declarar (`submitWaste()`).
// - residuo fuera de BR: 201 `{ treatment_approval, inherited: true }`. Hereda
//   en el momento la aprobación técnica y el residuo pasa a APR (spec 008).
// 404 si el preaprobado no es visible; 422 si está duplicado o no coincide.
export type UsePreapprovedTreatmentMatchResponse =
  | { waste: AdminWaste; inherited: false }
  | { treatment_approval: AdminTreatmentApprovalForWaste; inherited: true }

export async function usePreapprovedTreatmentMatch(
  wasteId: number | string,
  treatmentApprovalId: number | string
): Promise<UsePreapprovedTreatmentMatchResponse> {
  return apiFetch(`/api/admin/wastes/${wasteId}/preapproved-matches/${treatmentApprovalId}/use`, { method: 'POST' })
}

// ---- Spec 004: tarjeta "Residuo Preaprobado" (contracts/api.md) ----------
// Catálogo de preaprobados visibles para el Generador dueño del residuo
// (research D2/D7). Va con alcance de residuo para no aceptar un
// `organization_id` del cliente. 422 `errors.status` fuera de Borrador.
export async function fetchWastePreapprovedCatalog(
  wasteId: number | string,
  params: { search?: string; page?: number; perPage?: number } = {}
): Promise<Paginated<PreapprovedCatalogItem>> {
  const query = buildQuery({ search: params.search, page: params.page, per_page: params.perPage })
  return apiFetch(`/api/admin/wastes/${wasteId}/preapproved-catalog${query}`)
}

// Aplica el preaprobado como origen TEMPLATE: el backend copia datos,
// clasificación y SDS (FR-007/FR-010b). 404 si no es visible; 422 fuera de BR.
export async function applyPreapprovedSource(
  wasteId: number | string,
  treatmentApprovalId: number
): Promise<{ waste: AdminWasteWithPreapprovedSource }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/preapproved-source`, {
    method: 'POST',
    body: JSON.stringify({ treatment_approval_id: treatmentApprovalId }),
  })
}

// Quita el origen (FR-015): los datos quedan, la clasificación vuelve a ser
// editable. 422 fuera de BR.
export async function clearPreapprovedSource(
  wasteId: number | string
): Promise<{ waste: AdminWasteWithPreapprovedSource }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/preapproved-source`, { method: 'DELETE' })
}

// GET /api/admin/treatment-approvals -- listado GENERAL desde la
// perspectiva del Gestor (acceso dual: platform staff ve todas, un Gestor
// solo las suyas). Sin KPIs -- `index()` no los calcula (a diferencia de
// fetchBranchTreatments()/fetchVehicles()).
export async function fetchTreatmentApprovals(
  params: {
    page?: number
    perPage?: number
    search?: string
    // Spec 017: también un código que mande el backend en un enlace de Inicio.
    technicalStatus?: TreatmentApprovalTechnicalStatus | (string & {})
    commercialStatus?: TreatmentApprovalCommercialStatus
    wasteId?: number | string
    /** Spec 017 (T022, contracts/api.md): solo lo que espera la respuesta técnica de la organización del actor. */
    awaiting?: 'me'
    /** Spec 017 (`evaluations_waiting`): solo las evaluaciones de los residuos propios. */
    perspective?: 'owner'
  } = {}
): Promise<Paginated<AdminTreatmentApproval>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    technical_status: params.technicalStatus,
    commercial_status: params.commercialStatus,
    waste_id: params.wasteId,
    awaiting: params.awaiting,
    perspective: params.perspective,
  })
  return apiFetch(`/api/admin/treatment-approvals${query}`)
}

export async function fetchTreatmentApproval(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApprovalDetail }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}`)
}

// PUT /api/admin/treatment-approvals/{id} -- SOLO el Gestor evaluador (ver
// `WasteTreatmentApprovalPolicy::update()`).
export async function updateTreatmentApproval(
  id: number | string,
  payload: UpdateTreatmentApprovalPayload
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// Transiciones -- SOLO el Gestor evaluador, permiso `treatment_approvals.evaluate`
// (ver `WasteTreatmentApprovalPolicy::evaluate()`).
export async function approveTreatmentApprovalTechnical(
  id: number | string,
  payload: ApproveTreatmentApprovalTechnicalPayload = {}
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/approve-technical`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export async function rejectTreatmentApprovalTechnical(
  id: number | string,
  payload: RejectTreatmentApprovalTechnicalPayload
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/reject-technical`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

// Spec 008: se eliminó la aprobación FINAL (`approve-final`). Solo lo técnico
// decide el Aprobado: la técnica del Gestor en una evaluación directa, o la
// del Gestor y luego la del Subgestor en una cadena (FR-001/FR-002/FR-006).
//
// Lo comercial ya no exige precio (FR-009) y lo autoriza el permiso de
// aprobar (`evaluateCommercial`).
export async function approveTreatmentApprovalCommercial(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/approve-commercial`, { method: 'POST' })
}

export async function rejectTreatmentApprovalCommercial(
  id: number | string,
  payload: RejectTreatmentApprovalCommercialPayload
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/reject-commercial`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export async function quoteTreatmentApproval(id: number | string): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/quote`, { method: 'POST' })
}

export async function negotiateTreatmentApproval(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/negotiate`, { method: 'POST' })
}

export async function cancelTreatmentApproval(id: number | string): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/cancel`, { method: 'POST' })
}

// ---- Spec 008: acciones del Subgestor (intermediario) ----------------------
// `…/intermediary/*` (contracts/api.md). La técnica del Subgestor solo se
// habilita después de la del Gestor (422 si no); su rechazo exige `notes`.
// Lo comercial del Subgestor es independiente del del Gestor y no cambia el
// estado del residuo. Autorización: `evaluateIntermediaryTechnical` /
// `evaluateIntermediaryCommercial` (research R4); la UI decide con los `can_*`.
function intermediaryTransition(
  id: number | string,
  action: string,
  payload?: unknown
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/treatment-approvals/${id}/intermediary/${action}`, {
    method: 'POST',
    ...(payload === undefined ? {} : { body: JSON.stringify(payload) }),
  })
}

export async function approveTreatmentApprovalIntermediaryTechnical(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return intermediaryTransition(id, 'approve-technical')
}

export async function rejectTreatmentApprovalIntermediaryTechnical(
  id: number | string,
  payload: RejectTreatmentApprovalIntermediaryPayload
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return intermediaryTransition(id, 'reject-technical', payload)
}

export async function quoteTreatmentApprovalIntermediary(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return intermediaryTransition(id, 'quote')
}

export async function negotiateTreatmentApprovalIntermediary(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return intermediaryTransition(id, 'negotiate')
}

export async function approveTreatmentApprovalIntermediaryCommercial(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return intermediaryTransition(id, 'approve-commercial')
}

// El contrato no fija el cuerpo de este rechazo; se usa `notes`, igual que el
// rechazo técnico del Subgestor (confirmado con el backend).
export async function rejectTreatmentApprovalIntermediaryCommercial(
  id: number | string,
  payload: RejectTreatmentApprovalIntermediaryPayload
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return intermediaryTransition(id, 'reject-commercial', payload)
}

export async function cancelTreatmentApprovalIntermediary(
  id: number | string
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return intermediaryTransition(id, 'cancel')
}

// ---- Motor de Workflow genérico (/api/admin/workflows, CU-021) -----------
// Ver docblock completo de `WorkflowController`/`WorkflowPolicy` en el
// backend. Los 2 gaps de contrato documentados en el lote anterior ya se
// cerraron: `show()` ahora eager-carga `versions[].transitions` completo
// (no solo `current_version`), y existe `GET /admin/respel-statuses`
// (`fetchRespelStatuses()` abajo) para el catálogo de estados.

// GET /api/admin/respel-statuses -- catálogo de solo lectura (ver
// `RespelStatusController::index()`), gateado por `workflows.manage` (no
// `isPlatformStaff()`) -- lo consume cualquier actor autorizado a
// administrar un workflow, incluido un admin de organización Gestor sobre
// su propio clon. `activeOnly` mapea a `active_only=true` en el backend.
export async function fetchRespelStatuses(
  params: { activeOnly?: boolean } = {}
): Promise<{ data: AdminRespelStatus[] }> {
  const query = buildQuery({ active_only: params.activeOnly ? 'true' : undefined })
  return apiFetch(`/api/admin/respel-statuses${query}`)
}

// `organizationId`: filtro OPCIONAL, SOLO tiene efecto para platform staff
// (el backend lo exige si lo manda, y lo ignora -- fuerza BASE + tenant
// propio -- para cualquier otro actor), mismo criterio EXACTO que
// `fetchOrganizationalAreas()`/`fetchBranches()`. `entityType` acota a un
// valor de `Workflow::ENTITY_TYPES` -- hoy solo `TREATMENT` tiene datos
// reales.
export async function fetchWorkflows(
  params: {
    page?: number
    perPage?: number
    organizationId?: number | string
    entityType?: WorkflowEntityType
  } = {}
): Promise<Paginated<AdminWorkflow>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    organization_id: params.organizationId,
    entity_type: params.entityType,
  })
  return apiFetch(`/api/admin/workflows${query}`)
}

export async function fetchWorkflow(id: number | string): Promise<{ workflow: AdminWorkflowDetail }> {
  return apiFetch(`/api/admin/workflows/${id}`)
}

// POST /api/admin/workflows/{workflow}/clone (CU-021_13) -- SOLO sobre el
// workflow BASE, SOLO un admin de organización Gestor sin workflow propio de
// ese `entity_type` todavía (ver `WorkflowPolicy::clone()`, el backend
// responde 403/422 fuera de ese caso). El caller (WorkflowsListScreen/
// WorkflowDetailScreen) navega al workflow recién clonado y deja que
// `WorkflowDetailScreen` lo cargue con `fetchWorkflow()` (show() ya trae el
// detalle completo de todas las versiones, ver types.ts) -- ya NO hace falta
// aprovechar/cachear la respuesta de este endpoint (gap de contrato cerrado,
// se retiró el workaround de `sessionStorage`).
export async function cloneWorkflow(id: number | string): Promise<{ workflow: AdminWorkflowDetail }> {
  return apiFetch(`/api/admin/workflows/${id}/clone`, { method: 'POST' })
}

// POST /api/admin/workflows/{workflow}/versions (CU-021_12) -- rechaza con
// 422 (clave "workflow") si ya existe una versión DRAFT sin publicar.
export async function storeWorkflowVersion(
  workflowId: number | string
): Promise<{ workflow_version: AdminWorkflowVersion }> {
  return apiFetch(`/api/admin/workflows/${workflowId}/versions`, { method: 'POST' })
}

// POST /api/admin/workflows/{workflow}/versions/{version}/publish (CU-021_15)
// -- atómico, fija `version.status=PUBLISHED` Y `workflow.current_version_id`
// en el mismo paso (ver requisito 4, docblock del backend). Rechaza con 422
// si la versión no está en DRAFT.
export async function publishWorkflowVersion(
  workflowId: number | string,
  versionId: number | string
): Promise<{ workflow: AdminWorkflowDetail }> {
  return apiFetch(`/api/admin/workflows/${workflowId}/versions/${versionId}/publish`, { method: 'POST' })
}

// POST /api/admin/workflows/{workflow}/transitions -- crea SOLO sobre la
// versión DRAFT más reciente (resuelta en el backend, `resolveDraftVersion()`
// -- el caller nunca manda un `workflow_version_id`). 422 (clave
// "workflow_version") si no hay ninguna DRAFT -- cree una versión primero
// con `storeWorkflowVersion()`.
export async function storeWorkflowTransition(
  workflowId: number | string,
  payload: CreateWorkflowTransitionPayload
): Promise<{ workflow_transition: AdminWorkflowTransition }> {
  return apiFetch(`/api/admin/workflows/${workflowId}/transitions`, { method: 'POST', body: JSON.stringify(payload) })
}

// PUT /api/admin/workflows/{workflow}/transitions/{transition} -- 422 (clave
// "workflow_transition") si la transición pertenece a una versión PUBLISHED
// (inmutable, ver `assertTransitionBelongsToDraftOf()`).
export async function updateWorkflowTransition(
  workflowId: number | string,
  transitionId: number | string,
  payload: UpdateWorkflowTransitionPayload
): Promise<{ workflow_transition: AdminWorkflowTransition }> {
  return apiFetch(`/api/admin/workflows/${workflowId}/transitions/${transitionId}`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  })
}

// DELETE /api/admin/workflows/{workflow}/transitions/{transition} -- mismo
// guard DRAFT-only que `updateWorkflowTransition()`. 204 sin body.
export async function destroyWorkflowTransition(
  workflowId: number | string,
  transitionId: number | string
): Promise<void> {
  await apiFetch(`/api/admin/workflows/${workflowId}/transitions/${transitionId}`, { method: 'DELETE' })
}

// ---- Solicitudes de Servicio (/api/admin/service-requests) ---------------
// Fase 1b -- ver docblock completo de tipos en types.ts. Acceso NO simétrico
// (ver `ServiceRequestPolicy`): `organizationId` como filtro de `index()`
// SOLO tiene efecto para platform staff, mismo criterio que
// `fetchWastes()`/`fetchVehicles()` -- para cualquier otro actor el backend
// devuelve la UNIÓN de "mis solicitudes como Generador" + "solicitudes donde
// tengo al menos un ítem asignado como Gestor", sin que el cliente pueda
// elegir cuál de las dos ver.
export async function fetchServiceRequests(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    status?: string
    /**
     * Spec 012 (hallazgo 2026-11-09): solo las que el actor puede programar
     * (`schedulableBy()`). Con él, para EcoLink `organizationId` es la
     * organización que programa (sin ella, lista vacía).
     */
    schedulable?: boolean
    /** Spec 017 (T022, contracts/api.md): solo lo que espera la decisión de la organización del actor. */
    awaiting?: 'me'
    /** Spec 017 (aclaraciones 14–15): solo las propias del Generador (`own=1`). */
    own?: boolean
  } = {}
): Promise<Paginated<AdminServiceRequest>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    status: params.status,
    schedulable: params.schedulable ? 1 : undefined,
    awaiting: params.awaiting,
    own: params.own ? 1 : undefined,
  })
  return apiFetch(`/api/admin/service-requests${query}`)
}

// GET /api/admin/service-requests/{id} -- ver `ServiceRequestController::show()`.
// La forma de `items` es POLIMÓRFICA según quién pregunta -- ver AVISO
// completo en `AdminServiceRequestDetail` (types.ts).
export async function fetchServiceRequest(id: number | string): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch(`/api/admin/service-requests/${id}`)
}

// GET /api/admin/service-requests/counterparties -- alimenta el PASO 1 del
// asistente. Solo devuelve contrapartes con relación comercial ACTIVA Y con al
// menos un residuo listo: una con relación pero sin residuos llevaría al
// Generador a un paso 2 vacío sin explicación.
export async function fetchServiceRequestCounterparties(
  params: { organizationId?: number | string } = {}
): Promise<{ counterparties: ServiceRequestCounterparty[] }> {
  return apiFetch(`/api/admin/service-requests/counterparties${buildQuery({ organization_id: params.organizationId })}`)
}

// GET /api/admin/service-requests/eligible-wastes -- alimenta el PASO 2, ya
// acotado a la contraparte elegida en el paso 1. Una sola petición: antes el
// asistente pedía las evaluaciones RESIDUO POR RESIDUO.
export async function fetchEligibleWastesForCounterparty(
  counterpartyOrganizationId: number,
  // `branchId` (spec 005, FR-011): con sede, el backend omite los residuos
  // excluidos de esa sede. Sin sede, comportamiento anterior.
  params: { organizationId?: number | string; branchId?: number | string } = {}
): Promise<{ wastes: EligibleWasteForCounterparty[] }> {
  const query = buildQuery({
    counterparty_organization_id: counterpartyOrganizationId,
    organization_id: params.organizationId,
    branch_id: params.branchId,
  })

  return apiFetch(`/api/admin/service-requests/eligible-wastes${query}`)
}

// POST /api/admin/service-requests -- `items` es OBLIGATORIO desde la
// creación (ver AVISO en `CreateServiceRequestPayload`, types.ts) -- nunca
// llamar esto con un array vacío, el backend responde 422.
export async function createServiceRequest(
  payload: CreateServiceRequestPayload
): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch('/api/admin/service-requests', { method: 'POST', body: JSON.stringify(payload) })
}

// PUT /api/admin/service-requests/{id} -- SOLO campos de cabecera, y SOLO
// mientras `service_status.code === 'DRAFT'` (ver
// `ServiceRequestController::update()`, 422 clave "service_status" en
// cualquier otro estado).
export async function updateServiceRequest(
  id: number | string,
  payload: UpdateServiceRequestPayload
): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch(`/api/admin/service-requests/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// POST /api/admin/service-requests/{id}/submit -- DRAFT -> SUBMITTED ->
// UNDER_REVIEW (D-S13, la segunda transición es automática en el mismo
// request). Exige al menos un ítem y que TODOS tengan
// `waste_treatment_approval_id`/`estimated_quantity`/`measurement_unit_id`
// completos -- 422 con esas claves si falta alguno.
export async function submitServiceRequest(id: number | string): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch(`/api/admin/service-requests/${id}/submit`, { method: 'POST' })
}

// POST /api/admin/service-requests/{id}/cancel -- SOLO el Generador dueño (o
// platform staff), alcanzable desde cualquier estado no-final (RN-SOL-009).
// `cancellation_reason_id` se puebla desde `fetchCancellationReasons()`
// (gap de contrato ya cerrado, 2026-07-19).
// POST /api/admin/service-requests/{id}/reopen -- Rechazada -> Borrador
// (D-S23). Solo el Generador dueño: el destinatario rechazó, y la decisión de
// reintentar es de quien pide el servicio. Los ítems rechazados vuelven a
// Pendiente para que la solicitud reenviada pueda volver a resolverse.
export async function reopenServiceRequest(
  id: number | string
): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch(`/api/admin/service-requests/${id}/reopen`, { method: 'POST' })
}

export async function cancelServiceRequest(
  id: number | string,
  payload: CancelServiceRequestPayload
): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch(`/api/admin/service-requests/${id}/cancel`, { method: 'POST', body: JSON.stringify(payload) })
}

// GET /api/admin/cancellation-reasons -- ver
// `CancellationReasonController::index()`. Catálogo de solo lectura,
// gateado por `service_requests.read` (NO `isPlatformStaff()`) -- cierre del
// GAP DE CONTRATO señalado en el resumen del lote anterior (2026-07-19). Se
// usa para poblar el selector "Motivo de Cancelación" de
// `ServiceRequestDetailScreen.tsx`, siempre con `activeOnly: true` (nunca se
// ofrece un motivo inactivo en el selector, aunque el backend no lo impida
// por sí solo -- el filtro es responsabilidad del caller).
export async function fetchCancellationReasons(
  params: { activeOnly?: boolean } = {}
): Promise<{ data: AdminCancellationReason[] }> {
  const query = buildQuery({
    active_only: params.activeOnly === undefined ? undefined : String(params.activeOnly),
  })
  return apiFetch(`/api/admin/cancellation-reasons${query}`)
}

// Spec 011 (FR-001, contracts/api.md): la decisión es sobre la solicitud
// COMPLETA -- se retiraron `POST /items/{item}/approve|reject`.
// `expectedStatus` es el estado que el usuario vio (FR-010): si otra persona
// decidió primero, el backend responde 409 -> `ConflictError` (api-client.ts).
// 403 si el actor no es de la organización a la que le toca el paso
// (`pending_decider_organization_id`) o no tiene `service_requests.evaluate`.
export async function approveServiceRequest(
  id: number | string,
  params: { expectedStatus: string }
): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch(`/api/admin/service-requests/${id}/approve`, {
    method: 'POST',
    body: JSON.stringify({ expected_status: params.expectedStatus }),
  })
}

// Spec 011 (FR-002): `reason` obligatorio, 3–2000 caracteres.
export async function rejectServiceRequest(
  id: number | string,
  params: { expectedStatus: string; reason: string }
): Promise<{ service_request: AdminServiceRequestDetail }> {
  return apiFetch(`/api/admin/service-requests/${id}/reject`, {
    method: 'POST',
    body: JSON.stringify({ expected_status: params.expectedStatus, reason: params.reason }),
  })
}

// ---- Programación de Recolección (/api/admin/transport-schedules) --------
// Módulo Programación Logística, Fase 2a (backend cerrado -- 1177 tests
// Pest, revisión de seguridad -- ver docblock completo de
// `TransportScheduleController`/`TransportSchedulePolicy` en types.ts, junto
// con el GAP DE CONTRATO explícito de `TransportPersonnelController`/
// `TransportRouteController`, ninguno de los dos existe todavía).

// `date`/`localityId` (vista "Programación por Localidad", mapa de Bogotá):
// extensión del endpoint ya existente, mismo shape paginado -- `date`
// acota `scheduled_pickup_at` por el día de calendario en America/Bogota
// (el backend resuelve el rango UTC explícito, ver docblock de
// `TransportScheduleController::index()`), `localityId` filtra por la
// localidad de la sede de origen (`source_branch.locality_id`).
export async function fetchTransportSchedules(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    status?: string
    date?: string
    localityId?: number | string
    // Spec 012: `true` = solo las que están en un recorrido del planificador,
    // `false` = solo las que no.
    inCollectionRoute?: boolean
  } = {}
): Promise<Paginated<AdminTransportSchedule>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    status: params.status,
    date: params.date,
    locality_id: params.localityId,
    in_collection_route: params.inCollectionRoute === undefined ? undefined : params.inCollectionRoute ? 1 : 0,
  })
  return apiFetch(`/api/admin/transport-schedules${query}`)
}

// GET /api/admin/transport-schedules/locality-summary -- endpoint nuevo de
// la vista "Programación por Localidad" (mapa de Bogotá). Devuelve el
// conteo de programaciones por localidad para una fecha dada, usado para
// el relleno (choropleth) del mapa -- ver
// `TransportScheduleController::localitySummary()`. `organizationId`
// opcional, mismo criterio que el resto de filtros de plataforma (solo
// platform staff lo usa).
export async function fetchTransportScheduleLocalitySummary(params: {
  date: string
  organizationId?: number | string
}): Promise<{ data: AdminTransportScheduleLocalitySummary[] }> {
  const query = buildQuery({ date: params.date, organization_id: params.organizationId })
  return apiFetch(`/api/admin/transport-schedules/locality-summary${query}`)
}

export async function fetchTransportSchedule(
  id: number | string
): Promise<{ transport_schedule: AdminTransportScheduleDetail }> {
  return apiFetch(`/api/admin/transport-schedules/${id}`)
}

// POST /api/admin/transport-schedules -- ver
// `TransportScheduleController::store()`. La respuesta real del backend es
// `schedule->fresh(['items', 'transportStatus', 'organization:id,legal_name',
// 'vehicle', 'transportPersonnel'])` -- NO el shape completo de
// `AdminTransportScheduleDetail` (sin `waste_service_request`/`source_branch`/
// `destination_branch`/`transport_personnel.person`/`route_stop` cargados).
// El caller (`CreateTransportScheduleForm.tsx`) solo necesita `id` para
// redirigir al detalle (que sí hace un `show()` completo) -- se tipa acorde
// a lo que la API realmente devuelve, sin inventar campos.
export async function createTransportSchedule(
  payload: CreateTransportSchedulePayload
): Promise<{ transport_schedule: { id: number; schedule_number: string } }> {
  return apiFetch('/api/admin/transport-schedules', { method: 'POST', body: JSON.stringify(payload) })
}

// PUT /api/admin/transport-schedules/{id} -- ver
// `TransportScheduleController::update()`. NO hay UI de edición de cabecera
// en este lote (prioridad puesta en listado/detalle/transiciones, ver
// resumen del lote) -- se deja el cliente listo para cuando se construya.
export async function updateTransportSchedule(
  id: number | string,
  payload: UpdateTransportSchedulePayload
): Promise<{ transport_schedule: { id: number } }> {
  return apiFetch(`/api/admin/transport-schedules/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// POST .../submit -- BOR -> PEND. Mismo patrón que `submitServiceRequest()`:
// el caller SIEMPRE recarga el detalle completo después (`fetchTransportSchedule()`),
// nunca confía en el shape parcial de esta respuesta.
export async function submitTransportSchedule(
  id: number | string
): Promise<{ transport_schedule: { id: number } }> {
  return apiFetch(`/api/admin/transport-schedules/${id}/submit`, { method: 'POST' })
}

// POST .../confirm -- PEND/PROG -> CONF (encadena hasta 2 transiciones en una
// sola llamada, ver docblock de `TransportScheduleController::confirm()`).
export async function confirmTransportSchedule(
  id: number | string
): Promise<{ transport_schedule: { id: number } }> {
  return apiFetch(`/api/admin/transport-schedules/${id}/confirm`, { method: 'POST' })
}

// POST .../cancel -- -> CANC, alcanzable desde cualquier estado NO operativo
// (BOR/PEND/PROG/CONF).
export async function cancelTransportSchedule(
  id: number | string
): Promise<{ transport_schedule: { id: number } }> {
  return apiFetch(`/api/admin/transport-schedules/${id}/cancel`, { method: 'POST' })
}

// POST .../route -- ver `TransportScheduleController::assignToRoute()`. NO
// SE USA en este lote -- GAP DE CONTRATO de `TransportRouteController` (ver
// AVISO en `AssignTransportScheduleToRoutePayload`, types.ts). Se deja el
// cliente listo (el endpoint YA existe en el backend) para cuando el CRUD de
// rutas quede disponible y se construya el "dispatch board" (CU-059).
export async function assignTransportScheduleToRoute(
  id: number | string,
  payload: AssignTransportScheduleToRoutePayload
): Promise<{ route_stop: { id: number; stop_sequence: number; transport_route: { id: number; route_code: string } } }> {
  return apiFetch(`/api/admin/transport-schedules/${id}/route`, { method: 'POST', body: JSON.stringify(payload) })
}

// ---- Planificador de recorridos (/api/admin/collection-routes, spec 012) ---
// Tipos en `collectionRouteTypes.ts`, tomados del backend real
// (`CollectionRouteController`). Toda escritura lleva `expected_version`; si
// otra persona guardó antes, el backend responde 409 -> `ConflictError`
// (FR-026, research R8) y el caller avisa que debe recargar.

// GET /collection-routes/board (US2). `organizationId` solo para el personal
// de EcoLink (el backend lo exige a staff y lo prohíbe a un tenant).
export async function fetchCollectionRouteBoard(params: {
  date: string
  organizationId?: number | string
}): Promise<CollectionRouteBoard> {
  return apiFetch(
    `/api/admin/collection-routes/board${buildQuery({ date: params.date, organization_id: params.organizationId })}`
  )
}

// GET /collection-routes/pending-items (FR-008, FR-009): `per_page` <= 50.
export async function fetchCollectionRoutePendingItems(
  params: {
    departmentId?: number | string
    municipalityId?: number | string
    localityId?: number | string
    search?: string
    page?: number
    perPage?: number
    organizationId?: number | string
    // Spec 012b (US5): detalle de lo seleccionado en el mapa (<= 200).
    serviceRequestIds?: number[]
  } = {}
): Promise<CollectionRoutePendingPage> {
  const base = buildQuery({
    department_id: params.departmentId,
    municipality_id: params.municipalityId,
    locality_id: params.localityId,
    search: params.search || undefined,
    page: params.page,
    per_page: params.perPage,
    organization_id: params.organizationId,
  })
  const ids = (params.serviceRequestIds ?? []).map((id) => `service_request_ids[]=${encodeURIComponent(String(id))}`).join('&')
  const qs = ids === '' ? base : base === '' ? `?${ids}` : `${base}&${ids}`
  return apiFetch(`/api/admin/collection-routes/pending-items${qs}`)
}

// GET /collection-routes/resources (spec 012, hallazgo 2026-11-09):
// vehículos, conductores, auxiliares y sedes de partida de la organización
// que programa, en una sola llamada (LOGÍSTICA no tiene `branches.read`).
// `organizationId` solo para el personal de EcoLink (obligatorio para él,
// prohibido al tenant -> 422).
export async function fetchCollectionRouteResources(
  params: { organizationId?: number | string } = {}
): Promise<{ data: CollectionRouteResources }> {
  return apiFetch(`/api/admin/collection-routes/resources${buildQuery({ organization_id: params.organizationId })}`)
}

// GET /collection-routes/unload-branches (spec 012): sedes de descargue
// válidas para las recolecciones del editor (mismo criterio que el 422
// `stops.N.unload_branch_id`). Sin ids: solo las propias. `organizationId`
// solo para el personal de EcoLink (obligatorio para él, prohibido al tenant).
export async function fetchCollectionRouteUnloadBranches(params: {
  serviceRequestIds: number[]
  organizationId?: number | string
}): Promise<{ data: CollectionRouteUnloadBranch[] }> {
  const query = new URLSearchParams()
  for (const id of params.serviceRequestIds) query.append('service_request_ids[]', String(id))
  if (params.organizationId !== undefined) query.set('organization_id', String(params.organizationId))
  const qs = query.toString()
  return apiFetch(`/api/admin/collection-routes/unload-branches${qs ? `?${qs}` : ''}`)
}

// GET /collection-routes: propios (resumen) y, para el Gestor de la cadena,
// los del Subgestor con `read_only: true` (FR-016).
export async function fetchCollectionRoutes(
  params: {
    dateFrom?: string
    dateTo?: string
    status?: string
    vehicleId?: number | string
    organizationId?: number | string
    page?: number
    perPage?: number
    /** Spec 014 (revisión de código, hallazgos 3 y 5): `assigned` = solo los recorridos de la ficha del usuario, ordenados en el servidor (EJEC, CONF, FIN). */
    scope?: 'assigned'
  } = {}
): Promise<CollectionRoutePage<CollectionRouteListRow>> {
  return apiFetch(
    `/api/admin/collection-routes${buildQuery({
      scope: params.scope,
      date_from: params.dateFrom,
      date_to: params.dateTo,
      status: params.status,
      vehicle_id: params.vehicleId,
      organization_id: params.organizationId,
      page: params.page,
      per_page: params.perPage,
    })}`
  )
}

export async function fetchCollectionRoute(id: number | string): Promise<{ collection_route: CollectionRouteAny }> {
  return apiFetch(`/api/admin/collection-routes/${id}`)
}

export async function createCollectionRoute(
  payload: CollectionRoutePayload
): Promise<{ collection_route: CollectionRouteDetail }> {
  return apiFetch('/api/admin/collection-routes', { method: 'POST', body: JSON.stringify(payload) })
}

// PUT: reemplaza cabecera y paradas en orden (editar Borrador, reprogramar
// Confirmado, FR-023/FR-025).
export async function updateCollectionRoute(
  id: number | string,
  payload: UpdateCollectionRoutePayload
): Promise<CollectionRouteUpdateResult> {
  return apiFetch(`/api/admin/collection-routes/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

function postRouteAction<T>(path: string, body: Record<string, unknown>): Promise<T> {
  return apiFetch(`/api/admin/collection-routes/${path}`, { method: 'POST', body: JSON.stringify(body) })
}

export async function confirmCollectionRoute(
  id: number | string,
  params: { expectedVersion: number }
): Promise<CollectionRouteConfirmResult> {
  return postRouteAction(`${id}/confirm`, { expected_version: params.expectedVersion })
}

// FR-024: motivo obligatorio (3-2000).
export async function cancelCollectionRoute(
  id: number | string,
  params: { expectedVersion: number; reason: string }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/cancel`, { expected_version: params.expectedVersion, reason: params.reason })
}

export async function startCollectionRoute(
  id: number | string,
  params: { expectedVersion: number }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/start`, { expected_version: params.expectedVersion })
}

// FR-028: todos los ítems de la recolección con su cantidad real (>= 0).
export async function collectCollectionRouteStop(
  id: number | string,
  stopId: number | string,
  params: { expectedVersion: number; items: Array<{ transport_schedule_item_id: number; actual_quantity: number }> }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/stops/${stopId}/collect`, { expected_version: params.expectedVersion, items: params.items })
}

export async function notCollectedCollectionRouteStop(
  id: number | string,
  stopId: number | string,
  params: { expectedVersion: number; reason: string }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/stops/${stopId}/not-collected`, {
    expected_version: params.expectedVersion,
    reason: params.reason,
  })
}

// ---- Spec 016 (contracts/api.md): reasignación rápida y traspaso -----------

// POST /collection-routes/{id}/reassign (US1, US3, US4). Solo se envían los
// recursos que cambian; `assistantPersonnelId: null` quita el auxiliar. En
// ruta el motivo es obligatorio (422 en `reason`); en Confirmado, opcional.
// 422 con `code`: `NOTHING_TO_CHANGE`, `ROUTE_NOT_REASSIGNABLE`,
// `CREW_ACCOUNT_REQUIRED` (con `missing_crew`); 409 por versión.
export async function reassignCollectionRoute(
  id: number | string,
  params: ReassignCollectionRouteParams
): Promise<ReassignCollectionRouteResult> {
  const body: Record<string, unknown> = { expected_version: params.expectedVersion }
  if (params.vehicleId !== undefined) body.vehicle_id = params.vehicleId
  if (params.transportPersonnelId !== undefined) body.transport_personnel_id = params.transportPersonnelId
  if (params.assistantPersonnelId !== undefined) body.assistant_personnel_id = params.assistantPersonnelId
  const reason = params.reason?.trim()
  if (reason) body.reason = reason
  return postRouteAction(`${id}/reassign`, body)
}

// POST /collection-routes/{id}/transfer-stops (US2). 422 con `code`
// (`STOP_NOT_TRANSFERABLE`, `TARGET_NOT_AVAILABLE`, `NO_PENDING_COMPATIBLE_UNLOAD`,
// `PICKUP_WINDOW_DATE_MISMATCH`, `PLANT_NOT_TREATMENT_BRANCH`, con `stop_ids`)
// o de validación en `stop_ids` (servicio exclusivo); 409 si cualquiera de
// las dos versiones no coincide.
export async function transferCollectionRouteStops(
  id: number | string,
  params: TransferCollectionRouteStopsParams
): Promise<TransferCollectionRouteStopsResult> {
  return postRouteAction(`${id}/transfer-stops`, {
    expected_version: params.expectedVersion,
    target_route_id: params.targetRouteId,
    target_expected_version: params.targetExpectedVersion,
    stop_ids: params.stopIds,
    reason: params.reason.trim(),
  })
}

/**
 * Spec 016 (aclaraciones 7 y 20, contracts/api.md): el backend marca cada
 * recorrido (detalle y filas del listado) con `view`:
 * - `full`: quien programa, el staff y la tripulación vigente;
 * - `chain`: el Gestor de la cadena (`CollectionRouteReadOnlyView`);
 * - `past_crew`: quien salió del recorrido (solo lectura, sin acciones).
 */
export function collectionRouteView(route: { view?: CollectionRouteView; read_only?: boolean }): CollectionRouteView {
  if (route.view === 'full' || route.view === 'chain' || route.view === 'past_crew') return route.view
  // Respaldo de compatibilidad para respuestas o mocks anteriores a `view`:
  // `read_only: true` sin `version` era la vista de la cadena; todo lo demás
  // se trata como `full`.
  return route.read_only === true && !('version' in route) ? 'chain' : 'full'
}

export function isChainReadOnlyView(route: CollectionRouteAny): route is CollectionRouteReadOnly {
  return collectionRouteView(route) === 'chain'
}

// Spec 015 (FR-016): `unloadCollectionRouteStop` ("Descargado") se retiró;
// el backend responde 410 y el descargue va por la recepción del punto
// (`fetchStopUnloadReception` / `declareUnloadReception`).

// Spec 013 (FR-011, US4, P2–P4): solo con el recorrido En ruta, la parada
// Recogida y su descargue pendiente. Si el manifiesto vigente tiene alguna
// firma y falta `confirmVoid`, 422 con `code: CONFIRM_VOID_REQUIRED`.
export async function correctCollectionRouteStopQuantities(
  id: number | string,
  stopId: number | string,
  params: {
    expectedVersion: number
    reason: string
    confirmVoid?: boolean
    items: Array<{ transport_schedule_item_id: number; actual_quantity: number }>
  }
): Promise<CorrectCollectionRouteStopQuantitiesResult> {
  return postRouteAction(`${id}/stops/${stopId}/correct-quantities`, {
    expected_version: params.expectedVersion,
    reason: params.reason,
    ...(params.confirmVoid ? { confirm_void: true } : {}),
    items: params.items,
  })
}

// Quinta ronda (contracts): manifiesto de una recolección marcada Recogido
// antes de la spec 013. 409 con `manifest_load` = ya existía; 409 sin él =
// versión vieja; 422 en `stop` si el recorrido o la parada no lo permiten.
export async function issueCollectionRouteStopManifest(
  id: number | string,
  stopId: number | string,
  params: { expectedVersion: number }
): Promise<IssueCollectionRouteStopManifestResult> {
  return postRouteAction(`${id}/stops/${stopId}/issue-manifest`, { expected_version: params.expectedVersion })
}

// Spec 014 (FR-010, aclaración 8): `finishCollectionRoute` se retiró; el
// backend responde 410 y el recorrido se finaliza con la salida del último
// punto (`departCollectionRouteStop`).

// Spec 014 (FR-002, FR-009, CU-037.3): "Registrar llegada". 422 con `code`
// (`ROUTE_NOT_EXECUTING`, `STOP_NOT_PENDING`, `ALREADY_RECORDED`) -> `rejectionOf()`.
export async function arriveCollectionRouteStop(
  id: number | string,
  stopId: number | string,
  params: { expectedVersion: number }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/stops/${stopId}/arrive`, { expected_version: params.expectedVersion })
}

// Spec 014 (FR-002, FR-007, FR-008, FR-010, CU-035.5): "Registrar salida" de
// un punto. La del último pendiente deja el recorrido Finalizado. 422 con
// `ARRIVAL_REQUIRED`, `OUTCOME_REQUIRED`, `MANIFEST_NOT_SIGNED`, `ALREADY_RECORDED`.
export async function departCollectionRouteStop(
  id: number | string,
  stopId: number | string,
  params: { expectedVersion: number }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/stops/${stopId}/depart`, { expected_version: params.expectedVersion })
}

// Spec 014 (US4, FR-014 a FR-018): anular una marca con motivo (3-1000).
export async function voidCollectionRouteCheckpoint(
  id: number | string,
  checkpointId: number | string,
  params: { expectedVersion: number; reason: string }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/checkpoints/${checkpointId}/void`, { expected_version: params.expectedVersion, reason: params.reason })
}

// Spec 014 (US5, FR-028, FR-029): residuos que Logística puede agregar en el
// punto y descargues donde pueden ir.
export async function listAdditionalWastes(id: number | string, stopId: number | string): Promise<AdditionalWasteOptions> {
  return apiFetch(`/api/admin/collection-routes/${id}/stops/${stopId}/additional-wastes`)
}

// Spec 014 (US5, FR-030 a FR-032): 201 con `warnings` (planta y capacidad).
export async function addAdditionalWaste(
  id: number | string,
  stopId: number | string,
  params: { expectedVersion: number; wasteTreatmentApprovalId: number; unloadStopId: number }
): Promise<AddAdditionalWasteResult> {
  return postRouteAction(`${id}/stops/${stopId}/additional-wastes`, {
    expected_version: params.expectedVersion,
    waste_treatment_approval_id: params.wasteTreatmentApprovalId,
    unload_stop_id: params.unloadStopId,
  })
}

// Spec 014 (US5, FR-035): `itemId` = `waste_service_request_item_id`.
export async function withdrawAdditionalWaste(
  id: number | string,
  stopId: number | string,
  itemId: number | string,
  params: { expectedVersion: number; reason: string }
): Promise<{ collection_route: CollectionRouteDetail }> {
  return postRouteAction(`${id}/stops/${stopId}/additional-wastes/${itemId}/withdraw`, {
    expected_version: params.expectedVersion,
    reason: params.reason,
  })
}

// Spec 014 (contracts §1, §3): `code` y datos para enlazar de un 422 de las
// marcas, la anulación o el residuo adicional. Sin `code`, null.
export function rejectionOf(error: unknown): CollectionRouteRejection | null {
  if (!(error instanceof ApiValidationError) || typeof error.body?.code !== 'string') return null
  const body = error.body as Record<string, unknown>
  const firstError = Object.values(error.errors)[0]?.[0]
  return {
    ...(body as Partial<CollectionRouteRejection>),
    code: body.code as string,
    message: firstError ?? error.message,
  }
}

// ---- Conductores (/api/admin/transport-personnel) --------------------------
// Cierre del GAP DE CONTRATO señalado en el lote anterior (2026-07-19) -- ver
// docblock completo de `TransportPersonnelController`/AVISO en
// `AdminTransportPersonnel` (types.ts). Mismo patrón EXACTO que
// `fetchVehicles()`/`createVehicle()`/`updateVehicle()`.

export async function fetchTransportPersonnel(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    isActive?: boolean
  } = {}
): Promise<Paginated<AdminTransportPersonnel>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    is_active: params.isActive === undefined ? undefined : String(params.isActive),
  })
  return apiFetch(`/api/admin/transport-personnel${query}`)
}

export async function fetchTransportPersonnelById(
  id: number | string
): Promise<{ transport_personnel: AdminTransportPersonnelDetail }> {
  return apiFetch(`/api/admin/transport-personnel/${id}`)
}

export async function createTransportPersonnel(
  payload: CreateTransportPersonnelPayload
): Promise<{ transport_personnel: AdminTransportPersonnel }> {
  return apiFetch('/api/admin/transport-personnel', { method: 'POST', body: JSON.stringify(payload) })
}

export async function updateTransportPersonnel(
  id: number | string,
  payload: UpdateTransportPersonnelPayload
): Promise<{ transport_personnel: AdminTransportPersonnel }> {
  return apiFetch(`/api/admin/transport-personnel/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// Spec 014 (US3, FR-022a, contracts §4): liga una cuenta con el rol
// Conductor/Auxiliar de la misma organización a la ficha. 422 en `user_id`
// (otra organización, sin el rol, ficha ya ligada, usuario ligado a otra
// ficha) o en `transport_personnel` (ficha inactiva). T064 (aclaración 29):
// la cuenta de otra persona es 422 `code: PERSON_MISMATCH` en `user_id`.
export async function linkTransportPersonnelUser(
  id: number | string,
  userId: number
): Promise<{ transport_personnel: AdminTransportPersonnelDetail }> {
  return apiFetch(`/api/admin/transport-personnel/${id}/user`, { method: 'POST', body: JSON.stringify({ user_id: userId }) })
}

// Spec 014 (US6, T065, aclaración 29, contracts §4): "Crear cuenta desde la
// ficha". Invita un usuario PENDING_ACTIVATION de la MISMA persona de la ficha,
// con el rol CONDUCTOR_AUXILIAR y ya ligado. `email` solo si la persona no
// tiene correo; `username` opcional (se genera del correo). 201; 422 en
// `transport_personnel` (ficha inactiva, ya con cuenta o persona con usuario),
// `email` o `username`.
export async function inviteTransportPersonnelUser(
  id: number | string,
  payload: { username?: string; email?: string }
): Promise<{ transport_personnel: AdminTransportPersonnelDetail }> {
  return apiFetch(`/api/admin/transport-personnel/${id}/user-invitation`, { method: 'POST', body: JSON.stringify(payload) })
}

export async function unlinkTransportPersonnelUser(id: number | string): Promise<{ transport_personnel: AdminTransportPersonnelDetail }> {
  return apiFetch(`/api/admin/transport-personnel/${id}/user`, { method: 'DELETE' })
}

// ---- Rutas de Transporte (/api/admin/transport-routes) ---------------------
// Cierre del GAP DE CONTRATO señalado en el lote anterior (CU-059,
// 2026-07-19) -- ver docblock completo de `TransportRouteController`/AVISO en
// `AdminTransportRoute` (types.ts). CRUD MÍNIMO a propósito -- sin
// `updateTransportRoute()`/`cancelTransportRoute()`, el backend no expone
// esos endpoints en este lote.

export async function fetchTransportRoutes(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    isActive?: boolean
  } = {}
): Promise<Paginated<AdminTransportRoute>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    is_active: params.isActive === undefined ? undefined : String(params.isActive),
  })
  return apiFetch(`/api/admin/transport-routes${query}`)
}

export async function fetchTransportRoute(id: number | string): Promise<{ transport_route: AdminTransportRouteDetail }> {
  return apiFetch(`/api/admin/transport-routes/${id}`)
}

export async function createTransportRoute(
  payload: CreateTransportRoutePayload
): Promise<{ transport_route: AdminTransportRoute }> {
  return apiFetch('/api/admin/transport-routes', { method: 'POST', body: JSON.stringify(payload) })
}

// ---- Manifiesto de Cargue (/api/admin/manifest-loads) ----------------------
// Módulo Manifiesto de Cargue, Fase 3 (backend cerrado -- 1247 tests Pest,
// hallazgo de seguridad ya cerrado -- ver docblock completo de
// `ManifestLoadController`/AVISO en `AdminManifestLoad` (types.ts)).

// Spec 013 (US5, contracts "GET /manifest-loads"): filas del presenter, ya
// filtradas por acceso; `retention` = `active` | `expired`.
export async function fetchManifestLoads(
  params: {
    page?: number
    perPage?: number
    search?: string
    organizationId?: number | string
    status?: string
    retention?: 'active' | 'expired'
  } = {}
): Promise<Paginated<ManifestLoadRow>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    status: params.status,
    retention: params.retention,
  })
  return apiFetch(`/api/admin/manifest-loads${query}`)
}

// Spec 013 (FR-022, US6): solo el personal de EcoLink; ordenado por
// `retention_until` ascendente, incluye los anulados. Nada se borra.
export async function fetchRetentionExpiredManifestLoads(
  params: { organizationId?: number | string; year?: number; page?: number; perPage?: number } = {}
): Promise<Paginated<ManifestLoadRow>> {
  const query = buildQuery({
    organization_id: params.organizationId,
    year: params.year,
    page: params.page,
    per_page: params.perPage,
  })
  return apiFetch(`/api/admin/manifest-loads/retention-expired${query}`)
}

export async function fetchManifestLoad(id: number | string): Promise<{ manifest_load: ManifestLoadDetail }> {
  return apiFetch(`/api/admin/manifest-loads/${id}`)
}

// Spec 013 (FR-004 a FR-007, FR-020, P9): reemplaza al viejo `/sign`, que
// responde 410. 409 (`ConflictError`): versión o huella del contenido
// distintas; 403 (`ForbiddenError`): el actor no puede firmar ese rol.
export async function createManifestLoadSignature(
  id: number | string,
  payload: CreateManifestLoadSignaturePayload
): Promise<{ manifest_load: ManifestLoadDetail }> {
  return apiFetch(`/api/admin/manifest-loads/${id}/signatures`, { method: 'POST', body: JSON.stringify(payload) })
}

// Spec 013 (US1-5, CU-034.12): bytes guardados, nunca regenerados.
export function manifestLoadPdfUrl(id: number | string): string {
  return apiUrl(`/api/admin/manifest-loads/${id}/pdf`)
}

// Misma descarga autenticada que `downloadFile()` (RN-181): un `<a href>`
// plano no manda `Accept: application/json` ni deja mostrar el 409 de
// integridad o el 404 de "aún sin PDF".
export async function downloadManifestLoadPdf(id: number | string, manifestNumber: string): Promise<void> {
  saveBlob(await fetchAuthenticatedBlob(`/api/admin/manifest-loads/${id}/pdf`), `${manifestNumber}.pdf`)
}

// Spec 013 (FR-017, P7): transportador y personal de EcoLink. Sin
// `recipientId`, a todos los destinatarios actuales. 429 -> `RateLimitError`.
export async function resendManifestLoadDelivery(
  id: number | string,
  recipientId?: number
): Promise<{ delivery: ManifestLoadDelivery }> {
  return apiFetch(`/api/admin/manifest-loads/${id}/deliveries`, {
    method: 'POST',
    body: JSON.stringify(recipientId ? { recipient_id: recipientId } : {}),
  })
}

// RN-193 (contracts "unload"): recolecciones del descargue sin manifiesto
// firmado, tal como las manda el 422. Cualquier otro error -> [].
export function missingManifestsOf(error: unknown): MissingManifest[] {
  if (!(error instanceof ApiValidationError)) return []
  const list = error.body?.missing_manifests
  return Array.isArray(list) ? (list as MissingManifest[]) : []
}

// POST /api/admin/manifest-loads -- flujo viejo (FR-003): sin firmante. El
// caller solo necesita `id` para redirigir al detalle.
export async function createManifestLoad(
  payload: CreateManifestLoadPayload
): Promise<{ manifest_load: { id: number; manifest_number: string } }> {
  return apiFetch('/api/admin/manifest-loads', { method: 'POST', body: JSON.stringify(payload) })
}

// POST .../generate -- Draft -> Generated (rol LOGÍSTICA, lado transportador).
export async function generateManifestLoad(id: number | string): Promise<{ manifest_load: { id: number } }> {
  return apiFetch(`/api/admin/manifest-loads/${id}/generate`, { method: 'POST' })
}

// POST .../start-transit -- Signed -> InTransit. RN-193 (ya gateada
// server-side): rechaza con 422 si falta alguna firma.
export async function startManifestLoadTransit(id: number | string): Promise<{ manifest_load: { id: number } }> {
  return apiFetch(`/api/admin/manifest-loads/${id}/start-transit`, { method: 'POST' })
}

// POST .../cancel -- -> Cancelled, alcanzable SOLO desde Generated/
// PartiallySigned (ver docblock de `ManifestLoadController::cancel()`).
export async function cancelManifestLoad(id: number | string): Promise<{ manifest_load: { id: number } }> {
  return apiFetch(`/api/admin/manifest-loads/${id}/cancel`, { method: 'POST' })
}

// ---- Muelles (/api/admin/branch-locations) --------------------------------
// Fase 4 "Cita de Recepción en Planta (bilateral)" -- ver AVISO en
// `AdminBranchLocation` (types.ts).
export async function fetchBranchLocations(
  params: {
    page?: number
    perPage?: number
    search?: string
    branchId?: number | string
    isActive?: boolean
  } = {}
): Promise<Paginated<AdminBranchLocation>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    branch_id: params.branchId,
    is_active: params.isActive === undefined ? undefined : params.isActive ? 1 : 0,
  })
  return apiFetch(`/api/admin/branch-locations${query}`)
}

export async function fetchBranchLocation(id: number | string): Promise<{ branch_location: AdminBranchLocationDetail }> {
  return apiFetch(`/api/admin/branch-locations/${id}`)
}

export async function createBranchLocation(
  payload: CreateBranchLocationPayload
): Promise<{ branch_location: AdminBranchLocation }> {
  return apiFetch('/api/admin/branch-locations', { method: 'POST', body: JSON.stringify(payload) })
}

export async function updateBranchLocation(
  id: number | string,
  payload: UpdateBranchLocationPayload
): Promise<{ branch_location: AdminBranchLocation }> {
  return apiFetch(`/api/admin/branch-locations/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// ---- Solicitudes de Descargue (/api/admin/unload-requests) ----------------
// Ver `AdminUnloadRequest`/`AdminUnloadRequestDetail` (types.ts); la cita de
// recepción la programa la planta (spec 010). `index()` acepta
// `search`/`status`/`receiving_branch_id` (sin `organization_id` -- el
// backend ya resuelve el acceso DUAL por `carrier_organization_id`/
// `receivingBranch.organization_id` del propio actor, ver
// `UnloadRequestController::index()`). `receivingBranchId` (2026-07-20): el backend lo ignora
// en silencio si no se manda (sin filtro por sede), mismo criterio que el
// resto de filtros opcionales de este archivo. Spec 009: `status` acepta
// además `INTERMEDIARY_APPROVED`, y el destinatario también ve sus filas.
export async function fetchUnloadRequests(
  params: {
    page?: number
    perPage?: number
    search?: string
    status?: AdminUnloadRequestStatus['code'] | (string & {})
    receivingBranchId?: number | string
    // Spec 010 (panel de pendientes del calendario): solo autotransporte y
    // sin cita vigente. `withoutReceptionSchedule` se manda como `1`.
    serviceModality?: AdminUnloadRequest['service_modality']
    withoutReceptionSchedule?: boolean
    /** Spec 017 (T022, contracts/api.md): solo lo que espera la decisión de la organización del actor. */
    awaiting?: 'me'
    /** Spec 017 (aclaraciones 14–15): solo las propias del Generador (`own=1`). */
    own?: boolean
  } = {}
): Promise<Paginated<AdminUnloadRequest>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    status: params.status,
    receiving_branch_id: params.receivingBranchId,
    service_modality: params.serviceModality,
    without_reception_schedule: params.withoutReceptionSchedule ? 1 : undefined,
    awaiting: params.awaiting,
    own: params.own ? 1 : undefined,
  })
  return apiFetch(`/api/admin/unload-requests${query}`)
}

// Spec 012 (D4): al Generador incluido en una UR agrupada le llega su vista
// reducida (`is_generator_view: true`); distinguir con `isUnloadRequestGeneratorView()`.
export async function fetchUnloadRequest(
  id: number | string
): Promise<{ unload_request: AdminUnloadRequestDetail | AdminUnloadRequestGeneratorView }> {
  return apiFetch(`/api/admin/unload-requests/${id}`)
}

// GET /api/admin/unload-requests/counterparties (spec 009, FR-003) --
// destinatarios del Generador. `organizationId` solo para personal de EcoLink.
export async function fetchUnloadRequestCounterparties(
  params: { organizationId?: number | string } = {}
): Promise<{ counterparties: UnloadRequestCounterparty[] }> {
  return apiFetch(`/api/admin/unload-requests/counterparties${buildQuery({ organization_id: params.organizationId })}`)
}

// GET /api/admin/unload-requests/receiving-branches (spec 009, FR-004–006) --
// 422 si el destinatario no está entre los `counterparties`.
// `organizationId` solo cuenta para el personal de EcoLink (la organización
// generadora por la que actúa); para un tenant el backend usa la suya.
export async function fetchUnloadRequestReceivingBranches(
  targetOrganizationId: number | string,
  options: { organizationId?: number | string } = {}
): Promise<{ groups: UnloadRequestReceivingBranchGroup[] }> {
  return apiFetch(
    `/api/admin/unload-requests/receiving-branches${buildQuery({
      target_organization_id: targetOrganizationId,
      organization_id: options.organizationId,
    })}`
  )
}

// GET /api/admin/unload-requests/eligible-wastes (spec 009, FR-009/FR-010) --
// `receivingBranchId` opcional: si la sede es de otra organización que el
// destinatario (dos pasos), el backend aplica además el filtro de cadena.
export async function fetchUnloadRequestEligibleWastes(params: {
  targetOrganizationId: number | string
  originBranchId: number | string
  receivingBranchId?: number | string
  // Solo para el personal de EcoLink (ver fetchUnloadRequestReceivingBranches).
  organizationId?: number | string
}): Promise<{ wastes: UnloadRequestEligibleWaste[] }> {
  const query = buildQuery({
    target_organization_id: params.targetOrganizationId,
    origin_branch_id: params.originBranchId,
    receiving_branch_id: params.receivingBranchId,
    organization_id: params.organizationId,
  })
  return apiFetch(`/api/admin/unload-requests/eligible-wastes${query}`)
}

// POST /api/admin/unload-requests -- creación MANUAL, caso "anticipada"
// (D-RCP). Nace en Draft y SELF_TRANSPORT (spec 009, R5); requiere
// `submitUnloadRequest()` explícito.
export async function createUnloadRequest(
  payload: CreateUnloadRequestPayload
): Promise<{ unload_request: AdminUnloadRequest }> {
  return apiFetch('/api/admin/unload-requests', { method: 'POST', body: JSON.stringify(payload) })
}

// PUT /api/admin/unload-requests/{id} (spec 009) -- solo en Draft; mismo
// cuerpo y reglas que `store`, reemplaza los ítems. 422 fuera de Borrador.
export async function updateUnloadRequest(
  id: number | string,
  payload: UpdateUnloadRequestPayload
): Promise<{ unload_request: AdminUnloadRequest }> {
  return apiFetch(`/api/admin/unload-requests/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
}

// DELETE /api/admin/unload-requests/{id} (spec 009) -- solo en Draft, soft
// delete, 204.
export async function deleteUnloadRequest(id: number | string): Promise<void> {
  await apiFetch(`/api/admin/unload-requests/${id}`, { method: 'DELETE' })
}

// POST .../submit -- Draft -> Submitted (lado transportador).
export async function submitUnloadRequest(id: number | string): Promise<{ unload_request: { id: number } }> {
  return apiFetch(`/api/admin/unload-requests/${id}/submit`, { method: 'POST' })
}

// POST .../approve -- Submitted -> Approved (lado receptor). Spec 009, dos
// pasos: Submitted -> IntermediaryApproved (Subgestor destinatario) ->
// Approved (Gestor receptor). Decide `pending_decider_organization_id`.
export async function approveUnloadRequest(id: number | string): Promise<{ unload_request: { id: number } }> {
  return apiFetch(`/api/admin/unload-requests/${id}/approve`, { method: 'POST' })
}

// POST .../reject -- Submitted -> Rejected (lado receptor).
export async function rejectUnloadRequest(
  id: number | string,
  payload: RejectUnloadRequestPayload
): Promise<{ unload_request: { id: number } }> {
  return apiFetch(`/api/admin/unload-requests/${id}/reject`, { method: 'POST', body: JSON.stringify(payload) })
}

// ---- Cita de Recepción en Planta (/api/admin/unload-requests/{id}/reception-schedule,
// /api/admin/plant-reception-schedules) -------------------------------------
// Ver docblock completo de `PlantReceptionScheduleService`.

// GET /api/admin/plant-reception-schedules -- índice GENERAL por sede
// receptora (`PlantReceptionScheduleController::index()`), consumido por el
// Calendario de Recepciones (spec 010). `receivingBranchId` es OBLIGATORIO -- el backend responde 422
// sin él (ver AVISO en el controller sobre por qué: sin ese filtro la
// consulta recorrería la tabla completa de todas las sedes).
export async function fetchPlantReceptionSchedules(
  params: {
    receivingBranchId: number | string
    dateFrom?: string
    dateTo?: string
    // Spec 009: ISO con zona, comparados contra `scheduled_start_at`. Van
    // codificados (`URLSearchParams` escapa el `+` de los offsets positivos).
    startFrom?: string
    startTo?: string
    // Spec 010: sin `status` solo vuelven las citas vigentes (DRAFT y
    // SCHEDULED); el lado que pide nunca recibe DRAFT.
    status?: ReceptionScheduleStatus
    page?: number
    perPage?: number
  }
): Promise<Paginated<AdminReceptionSchedule>> {
  const query = buildQuery({
    receiving_branch_id: params.receivingBranchId,
    date_from: params.dateFrom,
    date_to: params.dateTo,
    start_from: params.startFrom,
    start_to: params.startTo,
    status: params.status,
    page: params.page,
    per_page: params.perPage,
  })
  return apiFetch(`/api/admin/plant-reception-schedules${query}`)
}

export async function fetchPlantReceptionSchedule(
  unloadRequestId: number | string
): Promise<{ plant_reception_schedule: AdminReceptionSchedule | null }> {
  return apiFetch(`/api/admin/unload-requests/${unloadRequestId}/reception-schedule`)
}

// ---- Spec 010 (contracts/api.md): la planta programa y notifica ----------

// POST unload-requests/{id}/reception-schedule -- crea la cita en DRAFT (201).
// 403 si quien llama no es la receptora; 409 si ya hay una cita vigente; 422
// por reglas de horario (pasado, duración de 15 min a 24 h, múltiplos de 15
// min, día local).
export async function createReceptionSchedule(
  unloadRequestId: number | string,
  payload: ReceptionScheduleSlotPayload
): Promise<{ plant_reception_schedule: AdminReceptionSchedule }> {
  return apiFetch(`/api/admin/unload-requests/${unloadRequestId}/reception-schedule`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

// PATCH plant-reception-schedules/{id} -- mover o redimensionar. Si estaba en
// SCHEDULED, `has_unnotified_changes` pasa a true. 409 si hubo un cambio
// concurrente o `expected_updated_at` no coincide; 422 si está CANCELLED o por
// reglas de horario.
export async function updateReceptionSchedule(
  scheduleId: number | string,
  payload: UpdateReceptionSchedulePayload
): Promise<{ plant_reception_schedule: AdminReceptionSchedule }> {
  return apiFetch(`/api/admin/plant-reception-schedules/${scheduleId}`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })
}

// POST plant-reception-schedules/{id}/notify -- "Notificar agendamiento"
// (FR-014). 422 con `errors.recipients` si no hay a quién enviarlo; en ese
// caso el estado no cambia (FR-016). `expectedUpdatedAt`: concurrencia
// optimista (/code-review), 409 si la cita cambió.
export async function notifyReceptionSchedule(
  scheduleId: number | string,
  options: { expectedUpdatedAt: string }
): Promise<ReceptionScheduleNotifyResponse> {
  return apiFetch(`/api/admin/plant-reception-schedules/${scheduleId}/notify`, {
    method: 'POST',
    body: JSON.stringify({ expected_updated_at: options.expectedUpdatedAt }),
  })
}

// DELETE plant-reception-schedules/{id} -- en DRAFT responde 204 (`null`); en
// SCHEDULED cancela y notifica en un paso (decisión 13, FR-018) y responde
// 200 con la cita CANCELLED y la notificación. 422 si no hay destinatarios
// para la cancelación: en ese caso no se cancela.
export async function removeReceptionSchedule(
  scheduleId: number | string,
  options: { expectedUpdatedAt: string }
): Promise<ReceptionScheduleNotifyResponse | null> {
  // `expected_updated_at` va en el cuerpo JSON también en el DELETE.
  return apiFetch(`/api/admin/plant-reception-schedules/${scheduleId}`, {
    method: 'DELETE',
    body: JSON.stringify({ expected_updated_at: options.expectedUpdatedAt }),
  })
}

// GET plant-reception-schedules/branches (/code-review) -- sedes receptoras
// visibles para el actor en el calendario (propias y, del lado que pide, las
// de sus solicitudes). `organizationId` solo para el personal de EcoLink. Se
// asume la respuesta `{ branches: [...] }` (por confirmar con el backend).
export async function fetchReceptionBranches(
  params: { organizationId?: number | string } = {}
): Promise<{ branches: ReceptionCalendarBranch[] }> {
  return apiFetch(
    `/api/admin/plant-reception-schedules/branches${buildQuery({ organization_id: params.organizationId })}`
  )
}

// GET plant-reception-schedules/{id}/notifications -- historial de envíos,
// en orden descendente, solo para la receptora y el personal de EcoLink, bajo
// la clave `notifications` (acordado con el backend, 2026-11-07).
export async function fetchReceptionScheduleNotifications(
  scheduleId: number | string
): Promise<{ notifications: ReceptionScheduleNotification[] }> {
  return apiFetch(`/api/admin/plant-reception-schedules/${scheduleId}/notifications`)
}

// ---- Manifiesto de Descargue (/api/admin/manifest-unloads) -----------------
// Módulo Manifiesto de Descargue, Fase 5 -- ÚLTIMA fase del plan. Ver AVISO
// completo en `AdminManifestUnload` (types.ts). `index()` acepta
// `organization_id` (SOLO platform staff, filtra por
// `receiving_organization_id`) / `search` (por `manifest_number`) / `status`
// (código de `manifest_statuses`) -- mismo criterio que `fetchManifestLoads()`.
export async function fetchManifestUnloads(
  params: { page?: number; perPage?: number; search?: string; organizationId?: number | string; status?: string } = {}
): Promise<Paginated<AdminManifestUnload>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    search: params.search,
    organization_id: params.organizationId,
    status: params.status,
  })
  return apiFetch(`/api/admin/manifest-unloads${query}`)
}

export async function fetchManifestUnload(id: number | string): Promise<{ manifest_unload: AdminManifestUnloadDetail }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}`)
}

// POST /api/admin/manifest-unloads -- ver `ManifestUnloadController::store()`.
// Solo alcanzable sobre una `unload_request` YA Approved con una franja de
// recepción en planta ya Confirmed -- ver docblock de
// `assertUnloadRequestReadyForUnload()`.
export async function createManifestUnload(
  payload: CreateManifestUnloadPayload
): Promise<{ manifest_unload: { id: number; manifest_number: string } }> {
  return apiFetch('/api/admin/manifest-unloads', { method: 'POST', body: JSON.stringify(payload) })
}

// POST .../inspect-items -- ver `ManifestUnloadController::inspectItems()`.
// SOLO en Draft, exclusivo del lado RECEPTOR (`ManifestUnloadPolicy::manage()`).
export async function inspectManifestUnloadItems(
  id: number | string,
  payload: InspectManifestUnloadItemsPayload
): Promise<{ manifest_unload: AdminManifestUnloadDetail }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}/inspect-items`, { method: 'POST', body: JSON.stringify(payload) })
}

// POST .../generate -- Draft -> Generated. RN-107/108: el backend rechaza
// (422, `received_total_weight_kg`) si la inspección todavía no registró los
// pesos agregados de cabecera.
export async function generateManifestUnload(id: number | string): Promise<{ manifest_unload: { id: number } }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}/generate`, { method: 'POST' })
}

// POST .../sign -- firma bilateral (RECEIVER/DRIVER), recalcula el estado
// automáticamente (Generated->PartiallySigned->Signed).
export async function signManifestUnload(
  id: number | string,
  payload: SignManifestUnloadPayload
): Promise<{ manifest_unload: { id: number } }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}/sign`, { method: 'POST', body: JSON.stringify(payload) })
}

// POST .../complete -- Signed -> Closed, cierre del ciclo COMPLETO (último
// eslabón del plan) -- exige ambas firmas ya registradas.
export async function completeManifestUnload(id: number | string): Promise<{ manifest_unload: { id: number } }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}/complete`, { method: 'POST' })
}

// POST .../cancel -- solo alcanzable desde Generated/PartiallySigned.
export async function cancelManifestUnload(id: number | string): Promise<{ manifest_unload: { id: number } }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}/cancel`, { method: 'POST' })
}

// GET .../files -- listado de evidencias fotográficas (subsistema
// transversal `files`, `entity_type=MANIFEST_UNLOAD`/`PHOTO_EVIDENCE`).
// Endpoint agregado en este lote (agente frontend-web) -- mismo patrón que
// `WasteController::files()`, ver docblock de
// `ManifestUnloadController::files()`. A diferencia de
// `fetchPreapprovedWaste()`-style helpers que devuelven agrupado por
// categoría, aquí SIEMPRE hay una sola categoría real (`PHOTO_EVIDENCE`) --
// se devuelve el array plano tal cual el backend lo serializa.
export async function fetchManifestUnloadFiles(id: number | string): Promise<{ files: AdminFile[] }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}/files`)
}

// ---- Autorizaciones de Transportador / "Modalidad 3" -----------------------
// (/api/admin/gestor-carrier-authorizations) -- ver AVISO en
// `AdminGestorCarrierAuthorization` (types.ts). `index()` NO acepta un filtro
// `organization_id` (a diferencia de `fetchBranchLocations()`) -- el backend
// ya resuelve el acceso DUAL por `gestor_organization_id`/
// `carrier_organization_id` del propio actor; platform staff ve TODAS sin
// filtro adicional. Por eso esta pantalla vive como ruta propia en el
// sidebar (gateada por `gestor_carrier_authorizations.read`) y no embebida
// en `OrganizationDetailScreen` -- ver resumen del agente frontend-web.
export async function fetchGestorCarrierAuthorizations(
  params: {
    page?: number
    perPage?: number
    activeOnly?: boolean
  } = {}
): Promise<Paginated<AdminGestorCarrierAuthorization>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    active_only: params.activeOnly ? 1 : undefined,
  })
  return apiFetch(`/api/admin/gestor-carrier-authorizations${query}`)
}

export async function createGestorCarrierAuthorization(
  payload: CreateGestorCarrierAuthorizationPayload
): Promise<{ gestor_carrier_authorization: AdminGestorCarrierAuthorization }> {
  return apiFetch('/api/admin/gestor-carrier-authorizations', { method: 'POST', body: JSON.stringify(payload) })
}

// POST .../revoke -- NO borra el registro, solo `is_active=false` (ver
// docblock del controller).
export async function revokeGestorCarrierAuthorization(
  id: number | string
): Promise<{ gestor_carrier_authorization: AdminGestorCarrierAuthorization }> {
  return apiFetch(`/api/admin/gestor-carrier-authorizations/${id}/revoke`, { method: 'POST' })
}

// ---- Cadena Generador -> Subgestor -> Gestor en Declaración de Residuos ----
// (confirmado por stakeholders reales, 2026-08-09;
// /api/admin/generator-subgestor-relationships) -- ver AVISO en
// `AdminGeneratorSubgestorRelationship` (types.ts). MISMO PATRÓN exacto que
// `fetchGestorCarrierAuthorizations()` (sin filtro `organization_id`, el
// backend ya resuelve el acceso DUAL por `generator_organization_id`/
// `subgestor_organization_id` del propio actor).
export async function fetchGeneratorSubgestorRelationships(
  params: {
    page?: number
    perPage?: number
    activeOnly?: boolean
  } = {}
): Promise<Paginated<AdminGeneratorSubgestorRelationship>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    active_only: params.activeOnly ? 1 : undefined,
  })
  return apiFetch(`/api/admin/generator-subgestor-relationships${query}`)
}

export async function createGeneratorSubgestorRelationship(
  payload: CreateGeneratorSubgestorRelationshipPayload
): Promise<{ generator_subgestor_relationship: AdminGeneratorSubgestorRelationship }> {
  return apiFetch('/api/admin/generator-subgestor-relationships', { method: 'POST', body: JSON.stringify(payload) })
}

// POST .../revoke -- NO borra el registro, solo `is_active=false` (ver
// docblock del controller).
export async function revokeGeneratorSubgestorRelationship(
  id: number | string
): Promise<{ generator_subgestor_relationship: AdminGeneratorSubgestorRelationship }> {
  return apiFetch(`/api/admin/generator-subgestor-relationships/${id}/revoke`, { method: 'POST' })
}

// ---- Vínculo comercial DIRECTO Generador -> Gestor (Carga Masiva de
// Generadores, confirmado por el usuario 2026-08-11;
// /api/admin/generator-gestor-relationships) -- MISMO PATRÓN exacto que
// generator-subgestor-relationships arriba, roles invertidos.

export async function fetchGeneratorGestorRelationships(
  params: {
    page?: number
    perPage?: number
    activeOnly?: boolean
  } = {}
): Promise<Paginated<AdminGeneratorGestorRelationship>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    active_only: params.activeOnly ? 1 : undefined,
  })
  return apiFetch(`/api/admin/generator-gestor-relationships${query}`)
}

export async function createGeneratorGestorRelationship(
  payload: CreateGeneratorGestorRelationshipPayload
): Promise<{ generator_gestor_relationship: AdminGeneratorGestorRelationship }> {
  return apiFetch('/api/admin/generator-gestor-relationships', { method: 'POST', body: JSON.stringify(payload) })
}

// POST .../revoke -- NO borra el registro, solo `is_active=false` (ver
// docblock del controller).
export async function revokeGeneratorGestorRelationship(
  id: number | string
): Promise<{ generator_gestor_relationship: AdminGeneratorGestorRelationship }> {
  return apiFetch(`/api/admin/generator-gestor-relationships/${id}/revoke`, { method: 'POST' })
}

// ---- Vínculo Subgestor -> Gestor (Fase 2, 2026-08-15) ---------------------
// Acota a qué Gestores puede delegarle una asignación de tratamiento cada
// Subgestor. Mismo contrato que la relación Generador-Gestor, pero aquí el
// lado que gestiona es el SUBGESTOR.
export async function fetchSubgestorGestorRelationships(
  params: {
    page?: number
    perPage?: number
    activeOnly?: boolean
  } = {}
): Promise<Paginated<AdminSubgestorGestorRelationship>> {
  const query = buildQuery({
    page: params.page,
    per_page: params.perPage,
    active_only: params.activeOnly ? 1 : undefined,
  })
  return apiFetch(`/api/admin/subgestor-gestor-relationships${query}`)
}

export async function createSubgestorGestorRelationship(
  payload: CreateSubgestorGestorRelationshipPayload
): Promise<{ subgestor_gestor_relationship: AdminSubgestorGestorRelationship }> {
  return apiFetch('/api/admin/subgestor-gestor-relationships', { method: 'POST', body: JSON.stringify(payload) })
}

export async function revokeSubgestorGestorRelationship(
  id: number | string
): Promise<{ subgestor_gestor_relationship: AdminSubgestorGestorRelationship }> {
  return apiFetch(`/api/admin/subgestor-gestor-relationships/${id}/revoke`, { method: 'POST' })
}

// ---- Spec 007: vínculos por perspectiva (contracts/api.md) ---------------
// Une en el servidor las fuentes de la perspectiva y pagina el resultado
// combinado (research R1). Registrar/revocar siguen usando los endpoints de
// cada tipo de vínculo, según `source`.
export async function listLinkedOrganizations(params: {
  counterparty: LinkedOrganizationCounterparty
  active_only?: boolean
  page?: number
  per_page?: number
}): Promise<Paginated<LinkedOrganizationRow>> {
  const query = buildQuery({
    counterparty: params.counterparty,
    active_only: params.active_only ? 1 : undefined,
    page: params.page,
    per_page: params.per_page,
  })
  return apiFetch(`/api/admin/linked-organizations${query}`)
}

// POST /api/admin/wastes/{waste}/delegated-treatment-approvals -- registra la
// evaluación de un Gestor DE REFERENCIA, resuelta fuera de la plataforma.
// Nace con el eje técnico APROBADO y deja el residuo en Clasificado.
export async function createDelegatedTreatmentApproval(
  wasteId: number | string,
  payload: CreateDelegatedTreatmentApprovalPayload
): Promise<{ treatment_approval: AdminTreatmentApproval }> {
  return apiFetch(`/api/admin/wastes/${wasteId}/delegated-treatment-approvals`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

// Plantilla .xlsx de la carga (GET /api/admin/generators/bulk-import/template,
// decisión del usuario 2026-11-02): la arma el backend desde los catálogos
// vigentes, con listas desplegables de departamento/municipio/localidad.
export async function downloadGeneratorBulkImportTemplate(): Promise<void> {
  saveBlob(
    await fetchAuthenticatedBlob('/api/admin/generators/bulk-import/template'),
    'plantilla-carga-masiva-generadores.xlsx'
  )
}

// ---- Carga Masiva de Generadores (Excel .xlsx desde 2026-11-02, antes CSV)
// por Subgestor/Gestor -- autoservicio confirmado por el usuario 2026-08-11
// (POST /api/admin/generators/bulk-import). `linkAs` solo aplica cuando la
// organización actora tiene AMBAS capacidades (can_transport_waste Y
// can_treat_waste) -- caso raro, ver docblock de GeneratorBulkImportController.
// Spec 001 (contracts/api.md): responde 202 `{ data: GeneratorBulkImport }`
// con status QUEUED; el resultado se consulta después.
export async function importGeneratorsBulk(
  file: File,
  options: { onBehalfOfOrganizationId?: number; linkAs?: 'gestor' | 'subgestor' } = {}
): Promise<GeneratorBulkImport> {
  const formData = new FormData()
  formData.append('file', file)
  if (options.onBehalfOfOrganizationId) {
    formData.append('on_behalf_of_organization_id', String(options.onBehalfOfOrganizationId))
  }
  if (options.linkAs) formData.append('link_as', options.linkAs)
  const response: { data: GeneratorBulkImport } = await apiFetch('/api/admin/generators/bulk-import', {
    method: 'POST',
    body: formData,
  })
  return response.data
}

// Spec 001 FR-009 (aclaración 6): cargas de los últimos 30 días, de la más
// reciente a la más antigua, sin `items`. `on_behalf_of_organization_id`
// solo lo usa el staff.
export async function fetchGeneratorBulkImports(params: {
  page?: number
  per_page?: number
  on_behalf_of_organization_id?: number
}): Promise<GeneratorBulkImportList> {
  const query = buildQuery({
    page: params.page,
    per_page: params.per_page,
    on_behalf_of_organization_id: params.on_behalf_of_organization_id,
  })
  return apiFetch(`/api/admin/generators/bulk-imports${query}`)
}

// Spec 001 FR-008/FR-020: estado, avance y, al terminar, `items`. 404 si no
// existe o no es visible para el actor (mismo cuerpo).
export async function fetchGeneratorBulkImport(uuid: string): Promise<GeneratorBulkImport> {
  const response: { data: GeneratorBulkImport } = await apiFetch(
    `/api/admin/generators/bulk-imports/${encodeURIComponent(uuid)}`
  )
  return response.data
}

// Spec 001 FR-023 (aclaración 4): corrige el correo de un administrador
// todavía pendiente y reenvía la invitación (30 días). 422 con la clave
// `email` (correo inválido o en uso -- mensaje único de FR-014 -- o cuenta
// ya activada).
export async function correctGeneratorBulkImportInvitedEmail(
  uuid: string,
  row: number,
  email: string
): Promise<GeneratorBulkImportItem> {
  const response: { data: GeneratorBulkImportItem } = await apiFetch(
    `/api/admin/generators/bulk-imports/${encodeURIComponent(uuid)}/items/${row}/invited-email`,
    { method: 'PUT', body: JSON.stringify({ email }) }
  )
  return response.data
}

// Plantilla .xlsx de la carga de residuos (GET
// /api/admin/wastes/bulk-import/template, specs/003 FR-019): la arma el
// backend con las sedes activas de la organización resuelta y listas de los
// catálogos vigentes. `onBehalfOfOrganizationId` sigue la misma regla que
// `importWastesBulk()` (obligatorio para staff; Generador vinculado para
// Subgestor/Gestor; sin él, el propio tenant) -- la resuelve el backend.
export async function downloadWasteBulkImportTemplate(
  options: { onBehalfOfOrganizationId?: number } = {}
): Promise<void> {
  const query = options.onBehalfOfOrganizationId
    ? `?on_behalf_of_organization_id=${encodeURIComponent(String(options.onBehalfOfOrganizationId))}`
    : ''
  saveBlob(
    await fetchAuthenticatedBlob(`/api/admin/wastes/bulk-import/template${query}`),
    'plantilla-carga-masiva-residuos.xlsx'
  )
}

// Carga Masiva de Residuos (Excel .xlsx desde specs/003, antes CSV) -- pedido
// explícito del usuario, 2026-08-11; el backend rechaza CSV con 422
// (`file|mimes:xlsx|max:5120`). `onBehalfOfOrganizationId` solo tiene efecto si el actor es
// platform staff o tiene una relación Subgestor/Gestor ACTIVA hacia esa
// organización Generador -- la autorización real la resuelve el backend
// (WasteBulkImportController::store()).
// Spec 018 (contracts/api.md): responde 202 `{ data: WasteBulkImport }` con
// status QUEUED; el resultado se consulta después. 503 si no se pudo encolar.
export async function importWastesBulk(
  file: File,
  options: { onBehalfOfOrganizationId?: number } = {}
): Promise<WasteBulkImport> {
  const formData = new FormData()
  formData.append('file', file)
  if (options.onBehalfOfOrganizationId) {
    formData.append('on_behalf_of_organization_id', String(options.onBehalfOfOrganizationId))
  }
  const response: { data: WasteBulkImport } = await apiFetch('/api/admin/wastes/bulk-import', {
    method: 'POST',
    body: formData,
  })
  return response.data
}

// Spec 018 FR-011/FR-015: cargas de los últimos 30 días, de la más reciente a
// la más antigua, sin `items` ni `errors`. `on_behalf_of_organization_id`
// solo lo usa el staff.
export async function fetchWasteBulkImports(params: {
  page?: number
  per_page?: number
  on_behalf_of_organization_id?: number
}): Promise<WasteBulkImportList> {
  const query = buildQuery({
    page: params.page,
    per_page: params.per_page,
    on_behalf_of_organization_id: params.on_behalf_of_organization_id,
  })
  return apiFetch(`/api/admin/wastes/bulk-imports${query}`)
}

// Spec 018 FR-014: estado, avance y, al terminar, `items` y `errors`. 404 si
// no existe, el uuid es inválido o no es visible para el actor (mismo cuerpo).
export async function fetchWasteBulkImport(uuid: string): Promise<WasteBulkImport> {
  const response: { data: WasteBulkImport } = await apiFetch(`/api/admin/wastes/bulk-imports/${encodeURIComponent(uuid)}`)
  return response.data
}

// ---- Spec 015: descargue por totales (contracts/api.md §1–§4) --------------
// Recepción del punto de descargue (transportador), pesaje de la planta,
// manifiesto de descargue de recorrido (firmas y PDF), tolerancia y
// pendientes de Logística. 422 con `code` -> `receptionRejectionOf()`;
// 409 (`ConflictError`) con `current_version` si cambió la versión.

// GET: la primera llamada crea la recepción OPEN (idempotente). 422
// `MANIFEST_NOT_SIGNED` con `missing_manifests` (RN-193) -> `missingManifestsOf()`.
export async function fetchStopUnloadReception(
  routeId: number | string,
  stopId: number | string
): Promise<{ reception: UnloadReception }> {
  return apiFetch(`/api/admin/collection-routes/${routeId}/stops/${stopId}/reception`)
}

// FR-002: total por defecto; parcial con `partial_reason` (nunca mayor).
export async function declareUnloadReception(
  routeId: number | string,
  stopId: number | string,
  params: { expectedVersion: number; groups: DeclareUnloadGroupPayload[] }
): Promise<{ reception: UnloadReception }> {
  return postRouteAction(`${routeId}/stops/${stopId}/reception/declare`, {
    expected_version: params.expectedVersion,
    groups: params.groups,
  })
}

// US3 (FR-006): EXTERNAL y DECLARED; exige al menos un comprobante (`RECEIPT_REQUIRED`).
export async function externalCloseUnloadReception(
  routeId: number | string,
  stopId: number | string,
  params: { expectedVersion: number; groups: ReceivedWeightGroupPayload[] }
): Promise<{ reception: UnloadReception }> {
  return postRouteAction(`${routeId}/stops/${stopId}/reception/external-close`, {
    expected_version: params.expectedVersion,
    groups: params.groups,
  })
}

// Comprobante del gestor externo: pdf o imagen, máx. 10 MB y 5 por recepción.
export async function uploadUnloadReceptionReceipt(receptionId: number, file: File): Promise<{ file: AdminFile }> {
  return uploadFile({ file, entityType: 'UNLOAD_RECEPTION', entityId: receptionId, fileCategory: 'UNLOAD_RECEIPT' })
}

// Contracts §2 y §4: `side=plant` (planta, con `unload_receptions.weigh`) o
// `side=carrier` (Logística del transportador). Sin `side`, lo decide el backend.
export async function fetchUnloadReceptions(
  params: {
    side?: 'plant' | 'carrier'
    status?: 'DECLARED' | 'WEIGHED' | 'CLOSED'
    requiresConciliation?: boolean
    /** Spec 017 (aclaración 8): con `requiresConciliation`, solo los últimos 30 días. */
    since?: '30d'
    page?: number
    perPage?: number
  } = {}
): Promise<UnloadReceptionPage<PlantUnloadReception>> {
  const query = buildQuery({
    side: params.side,
    status: params.status,
    requires_conciliation: params.requiresConciliation === undefined ? undefined : params.requiresConciliation ? 1 : 0,
    since: params.since,
    page: params.page,
    per_page: params.perPage,
  })
  return apiFetch(`/api/admin/unload-receptions${query}`)
}

// US4 (FR-014b, aclaración 7): remanentes al finalizar el recorrido (Logística).
export async function fetchPendingUnloadGroups(
  params: { page?: number; perPage?: number } = {}
): Promise<UnloadReceptionPage<PendingUnloadGroup>> {
  return apiFetch(`/api/admin/unload-receptions/pending-unload${buildQuery({ page: params.page, per_page: params.perPage })}`)
}

// Vista de la planta (OPEN -> 404; fuera de su planta -> 403).
export async function fetchPlantUnloadReception(id: number | string): Promise<{ reception: PlantUnloadReception }> {
  return apiFetch(`/api/admin/unload-receptions/${id}`)
}

// FR-005, FR-010, FR-011: la planta registra lo recibido; genera el MDE.
export async function weighUnloadReception(
  id: number | string,
  params: { expectedVersion: number; groups: ReceivedWeightGroupPayload[] }
): Promise<{ reception: PlantUnloadReception }> {
  return apiFetch(`/api/admin/unload-receptions/${id}/weigh`, {
    method: 'POST',
    body: JSON.stringify({ expected_version: params.expectedVersion, groups: params.groups }),
  })
}

// Aclaración 15: corrige antes de las dos firmas; anula el MDE y genera otro.
export async function reweighUnloadReception(
  id: number | string,
  params: { expectedVersion: number; reason: string; groups: ReceivedWeightGroupPayload[] }
): Promise<{ reception: PlantUnloadReception }> {
  return apiFetch(`/api/admin/unload-receptions/${id}/reweigh`, {
    method: 'POST',
    body: JSON.stringify({ expected_version: params.expectedVersion, reason: params.reason, groups: params.groups }),
  })
}

// MDE de recorrido (aclaración 6): RECEIVER y luego CARRIER, en sitio. 422
// `SAME_SIGNER` en `role` si la misma persona intenta las dos (aclaración 13).
export async function signRouteManifestUnload(
  id: number | string,
  params: { role: RouteManifestUnloadSignatureRole; signaturePng: string; expectedVersion: number }
): Promise<{ manifest_unload: RouteManifestUnload }> {
  return apiFetch(`/api/admin/manifest-unloads/${id}/signatures`, {
    method: 'POST',
    body: JSON.stringify({ role: params.role, signature_png: params.signaturePng, expected_version: params.expectedVersion }),
  })
}

// PDF inmutable (404 sin PDF todavía; 409 si no coincide con su huella).
export async function downloadManifestUnloadPdf(id: number | string, manifestNumber: string): Promise<void> {
  saveBlob(await fetchAuthenticatedBlob(`/api/admin/manifest-unloads/${id}/pdf`), `${manifestNumber}.pdf`)
}

// US5 (FR-009): 0-100 con 2 decimales; `null` = sin configurar (se aplica 0 %).
export async function setOrganizationUnloadTolerance(
  organizationId: number | string,
  businessRoleId: number,
  percent: number | null
): Promise<UnloadToleranceResult> {
  return apiFetch(`/api/admin/organizations/${organizationId}/business-roles/${businessRoleId}/unload-tolerance`, {
    method: 'PUT',
    body: JSON.stringify({ unload_tolerance_percent: percent }),
  })
}

// Contracts §3: tolerancia de la organización PROPIA (ADMINISTRADOR con
// `organizations.update_unload_tolerance`; el staff recibe 403).
export async function fetchMyUnloadTolerances(): Promise<MyUnloadTolerance[]> {
  const response = await apiFetch<{ data: MyUnloadTolerance[] }>('/api/admin/my-organization/unload-tolerances')
  return response.data
}

export type UnloadReceptionRejection = {
  code: UnloadReceptionRejectionCode | (string & {})
  message: string
  /** `RECEPTION_NOT_CLOSED` / `RECEPTION_EXISTS`. */
  reception_status?: string | null
  /** `RECEPTION_NOT_CLOSED`: qué falta para salir. */
  missing?: ReceptionMissingStep[]
  /** `GROUPS_MISSING`. */
  missing_group_ids?: number[]
}

export function receptionRejectionOf(error: unknown): UnloadReceptionRejection | null {
  if (!(error instanceof ApiValidationError) || typeof error.body?.code !== 'string') return null
  const body = error.body as Record<string, unknown>
  return {
    code: body.code as string,
    message: Object.values(error.errors)[0]?.[0] ?? error.message,
    ...(body.reception_status !== undefined ? { reception_status: body.reception_status as string | null } : {}),
    ...(Array.isArray(body.missing) ? { missing: body.missing as ReceptionMissingStep[] } : {}),
    missing_group_ids: Array.isArray(body.missing_group_ids) ? (body.missing_group_ids as number[]) : undefined,
  }
}

export type * from './types'
export type * from './unloadReceptionTypes'

export function isUnloadRequestGeneratorView(
  detail: AdminUnloadRequestDetail | AdminUnloadRequestGeneratorView
): detail is AdminUnloadRequestGeneratorView {
  return 'is_generator_view' in detail && detail.is_generator_view === true
}
export type * from './collectionRouteTypes'

// Spec 012b: ubicación de sedes, km, "Sugerir orden", pendientes en el mapa y lote.
export type * from './geoTypes'
export * from './geoApi'
