import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import {
  ApiValidationError,
  activateBranchType,
  cloneWorkflow,
  destroyWorkflowTransition,
  fetchRespelStatuses,
  fetchWorkflow,
  fetchWorkflows,
  publishWorkflowVersion,
  storeWorkflowTransition,
  storeWorkflowVersion,
  updateWorkflowTransition,
  activateCountry,
  activateDepartment,
  activateLocality,
  activateMunicipality,
  activatePreapprovedWaste,
  activateRole,
  activateUser,
  approveInvitationRequest,
  assignPermissionToRole,
  assignRoleToUser,
  createBranchType,
  createPreapprovedWaste,
  createRole,
  createUser,
  deactivateBranchType,
  deactivateCountry,
  deactivateDepartment,
  deactivateLocality,
  deactivateMunicipality,
  deactivatePreapprovedWaste,
  deactivateRole,
  deactivateUser,
  deleteRole,
  downloadFile,
  fetchFileObjectUrl,
  fetchWastePreapprovedCatalog,
  listLinkedOrganizations,
  applyPreapprovedSource,
  clearPreapprovedSource,
  fetchBranchType,
  fetchBranchTypes,
  fetchCountries,
  fetchDepartments,
  fetchInvitationRequests,
  fetchLocalities,
  fetchMunicipalities,
  fetchTransportSchedules,
  fetchTransportScheduleLocalitySummary,
  fetchPermission,
  fetchPermissionActivity,
  fetchPermissionMatrixByModule,
  fetchPermissionRoles,
  fetchPermissionUsers,
  fetchPermissions,
  fetchPreapprovedWaste,
  fetchPreapprovedWastes,
  fetchRole,
  fetchRoleActivity,
  fetchRoleUsers,
  fetchRoles,
  fetchUser,
  fetchUserActivity,
  fetchUsers,
  rejectInvitationRequest,
  resendInvitation,
  resetUserPassword,
  revokePermissionFromRole,
  revokeRoleFromUser,
  setPrimaryBusinessRoleForOrganization,
  updateBranchType,
  updatePreapprovedWaste,
  updateRole,
  updateUser,
} from 'app/features/admin/api'

function jsonResponse(body: unknown, status = 200, headers: Record<string, string> = {}) {
  return new Response(body === null ? null : JSON.stringify(body), {
    status,
    headers: body === null ? headers : { 'Content-Type': 'application/json', ...headers },
  })
}

describe('admin api client', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
    document.cookie = 'XSRF-TOKEN=test-token'
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 UTC'
  })

  test('fetchUsers requests the paginated collection with per_page', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({})) // csrf
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchUsers({ perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users?per_page=15')
  })

  // Cierre de brecha con Figma (lote 2026-07-14): search/status/role/sort/
  // direction, paridad EXACTA con fetchRoles().
  test('fetchUsers forwards search/status/role/sort/direction as query params', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchUsers({
      page: 2,
      perPage: 10,
      search: 'ana',
      status: 'ACTIVE',
      role: 'ADMINISTRADOR',
      sort: 'created_at',
      direction: 'desc',
    })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe(
      'http://localhost/api/admin/users?page=2&per_page=10&search=ana&status=ACTIVE&role=ADMINISTRADOR&sort=created_at&direction=desc'
    )
  })

  // Mecanismo de invitación (CU-006.1 modificado): store() ya no acepta
  // password/password_confirmation -- dispara invitación por correo.
  test('createUser POSTs the payload as JSON without password fields', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ user: { id: 1 } }, 201))

    const payload = {
      first_name: 'Ana',
      last_name: 'Gomez',
      document_type: 'CC',
      document_number: '123',
      username: 'ana',
      email: 'ana@example.com',
      role_ids: [1, 2],
    }

    await createUser(payload)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users')
    expect(options.method).toBe('POST')
    expect(JSON.parse(options.body as string)).toEqual(payload)
  })

  // Reenvío de invitación (nuevo en este lote): sin body, 422 si el usuario
  // ya está ACTIVE.
  test('resendInvitation POSTs to the resend-invitation endpoint with no body', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ message: 'Invitación reenviada.' }))

    const result = await resendInvitation(7)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users/7/resend-invitation')
    expect(options.method).toBe('POST')
    expect(options.body).toBeUndefined()
    expect(result.message).toBe('Invitación reenviada.')
  })

  test('resendInvitation surfaces a 422 when the user is already ACTIVE', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse(
        { message: 'x', errors: { user: ['El usuario ya está activo -- no hay ninguna invitación pendiente que reenviar.'] } },
        422
      )
    )

    const error = await resendInvitation(7).catch((e) => e)

    expect(error).toBeInstanceOf(ApiValidationError)
  })

  test('fetchUser gets a single user by id', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ user: { id: 7 } }))

    await fetchUser(7)

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/users/7')
  })

  test('updateUser sends a partial PUT payload', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ user: { id: 7 } }))

    await updateUser(7, { email: 'nuevo@example.com' })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users/7')
    expect(options.method).toBe('PUT')
    expect(JSON.parse(options.body as string)).toEqual({ email: 'nuevo@example.com' })
  })

  test('activateUser POSTs to the activate endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ user: { id: 7 } }))

    await activateUser(7)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users/7/activate')
    expect(options.method).toBe('POST')
  })

  // Guarda real de seguridad (RBAC): no se puede desactivar al último admin
  // activo de la organización -- el mensaje del backend se propaga tal cual
  // vía ApiValidationError, la UI no debe reinterpretarlo.
  test('deactivateUser surfaces the "last active admin" guard as ApiValidationError', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse(
        {
          message: 'No se puede procesar la solicitud.',
          errors: {
            user: ['No se puede desactivar: dejaría a la organización sin ningún administrador activo.'],
          },
        },
        422
      )
    )

    const error = await deactivateUser(7).catch((e) => e)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect((error as ApiValidationError).firstError('user')).toBe(
      'No se puede desactivar: dejaría a la organización sin ningún administrador activo.'
    )
  })

  test('fetchRoles requests the paginated collection', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchRoles()

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/roles')
  })

  // Figma "Roles Management" (lote 3): search/status/type/sort/direction --
  // ver whitelist real en RoleController::index().
  test('fetchRoles forwards search/status/type/sort/direction as query params', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 10 }))

    await fetchRoles({
      page: 2,
      perPage: 10,
      search: 'coord',
      status: 'active',
      type: 'custom',
      sort: 'created_at',
      direction: 'desc',
    })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe(
      'http://localhost/api/admin/roles?page=2&per_page=10&search=coord&status=active&type=custom&sort=created_at&direction=desc'
    )
  })

  // CU-021 "Configurar Workflow": filtro OPCIONAL para platform staff
  // administrando el workflow personalizado de una organización ajena (ver
  // RoleController::index()).
  test('fetchRoles forwards organizationId as organization_id', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchRoles({ organizationId: 7 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/roles?organization_id=7')
  })

  test('activateRole POSTs to the activate endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ role: { id: 3 } }))

    await activateRole(3)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/roles/3/activate')
    expect(options.method).toBe('POST')
  })

  test('deactivateRole POSTs to the deactivate endpoint and surfaces the is_editable guard', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ message: 'x', errors: { role: ['Este rol es de sistema y no puede modificarse.'] } }, 422)
    )

    const error = await deactivateRole(3).catch((e) => e)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect((error as ApiValidationError).firstError('role')).toBe('Este rol es de sistema y no puede modificarse.')
  })

  test('createRole POSTs only code/name/description/priority_level', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ role: { id: 3 } }, 201))

    await createRole({ code: 'COORD_LOGISTICA', name: 'Coordinador de logística', priority_level: 3 })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/roles')
    expect(JSON.parse(options.body as string)).toEqual({
      code: 'COORD_LOGISTICA',
      name: 'Coordinador de logística',
      priority_level: 3,
    })
  })

  test('fetchRole returns risk_level and permissions from show', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ role: { id: 3, risk_level: 'alto', permissions: [{ id: 1 }] } })
    )

    const { role } = await fetchRole(3)

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/roles/3')
    expect(role.risk_level).toBe('alto')
    expect(role.permissions).toEqual([{ id: 1 }])
  })

  test('updateRole sends a partial PUT payload', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ role: { id: 3 } }))

    await updateRole(3, { name: 'Nuevo nombre' })

    const [, options] = fetchMock.mock.calls[1]!
    expect(options.method).toBe('PUT')
    expect(JSON.parse(options.body as string)).toEqual({ name: 'Nuevo nombre' })
  })

  test('deleteRole sends a DELETE request', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse(null, 204))

    await deleteRole(3)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/roles/3')
    expect(options.method).toBe('DELETE')
  })

  test('assignRoleToUser POSTs user_id to the assign endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ message: 'ok' }))

    await assignRoleToUser(3, { user_id: 9 })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/roles/3/assign')
    expect(JSON.parse(options.body as string)).toEqual({ user_id: 9 })
  })

  // Figma "Detalle de Rol" (lote 4) -- tab "Usuarios con este rol".
  test('fetchRoleUsers requests the paginated users-for-role endpoint', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchRoleUsers(3, { page: 2, perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/roles/3/users?page=2&per_page=15')
  })

  test('fetchRoleUsers omits query params when not provided', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchRoleUsers(3)

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/roles/3/users')
  })

  // Figma "Detalle de Rol" (lote 4) -- tab "Actividad".
  test('fetchRoleActivity requests the paginated activity endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({
        data: [
          {
            event_type: 'ROLE_UPDATED',
            description: "Rol 'COORDINADOR' modificado.",
            actor: { id: 1, username: 'admin' },
            created_at: '2026-07-14T00:00:00Z',
          },
        ],
        current_page: 1,
        last_page: 1,
        total: 1,
        per_page: 15,
      })
    )

    const result = await fetchRoleActivity(3, { page: 1, perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/roles/3/activity?page=1&per_page=15')
    expect(result.data[0]!.event_type).toBe('ROLE_UPDATED')
  })

  test('fetchPermissions defaults per_page to 50', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 50 }))

    await fetchPermissions()

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/permissions?per_page=50')
  })

  // Cierre de brecha con Figma (lote "Matriz de Permisos"/"Detalle de
  // Permiso"): search/module/status/critical/sort/direction, paridad con
  // fetchRoles()/fetchUsers().
  test('fetchPermissions forwards search/module/status/critical/sort/direction as query params', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 10 }))

    await fetchPermissions({
      page: 2,
      perPage: 10,
      search: 'crear',
      module: 'users',
      status: 'active',
      critical: true,
      sort: 'code',
      direction: 'asc',
    })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe(
      'http://localhost/api/admin/permissions?page=2&per_page=10&search=crear&module=users&status=active&critical=true&sort=code&direction=asc'
    )
  })

  test('assignPermissionToRole POSTs role_id to the assign endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ message: 'ok' }))

    await assignPermissionToRole(5, { role_id: 3 })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/permissions/5/assign')
    expect(JSON.parse(options.body as string)).toEqual({ role_id: 3 })
  })

  test('revokePermissionFromRole POSTs role_id to the revoke endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ message: 'ok' }))

    await revokePermissionFromRole(5, 3)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/permissions/5/revoke')
    expect(options.method).toBe('POST')
    expect(JSON.parse(options.body as string)).toEqual({ role_id: 3 })
  })

  test('fetchPermission gets a single permission by id', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ permission: { id: 5, roles_count: 2, users_impacted_count: 4 } }))

    const { permission } = await fetchPermission(5)

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/permissions/5')
    expect(permission.roles_count).toBe(2)
    expect(permission.users_impacted_count).toBe(4)
  })

  test('fetchPermissionRoles requests the paginated roles-for-permission endpoint', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchPermissionRoles(5, { page: 1, perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/permissions/5/roles?page=1&per_page=15')
  })

  test('fetchPermissionUsers requests the paginated users-for-permission endpoint', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchPermissionUsers(5, { page: 1, perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/permissions/5/users?page=1&per_page=15')
  })

  test('fetchPermissionActivity requests the paginated activity endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({
        data: [
          {
            event_type: 'PERMISSION_ASSIGNED',
            description: "Permiso 'Crear usuarios' asignado al rol 'Coordinador'.",
            actor: { id: 1, username: 'admin' },
            created_at: '2026-07-14T00:00:00Z',
          },
        ],
        current_page: 1,
        last_page: 1,
        total: 1,
        per_page: 15,
      })
    )

    const result = await fetchPermissionActivity(5, { page: 1, perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/permissions/5/activity?page=1&per_page=15')
    expect(result.data[0]!.event_type).toBe('PERMISSION_ASSIGNED')
  })

  test('fetchPermissionMatrixByModule requests the matrix-by-module endpoint with the module filter', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ module: 'users', permissions: [], roles: [], assignments: {} }))

    await fetchPermissionMatrixByModule('users')

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/permissions/matrix-by-module?module=users')
  })

  // Solicitudes de invitación (CU-006.1 modificado, reemplaza el registro
  // público): fetchInvitationRequests/approve/reject.
  test('fetchInvitationRequests requests the paginated collection filtered by status', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchInvitationRequests({ status: 'PENDING', page: 1 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/invitation-requests?status=PENDING&page=1')
  })

  test('fetchInvitationRequests omits the status param when not provided', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchInvitationRequests({})

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/invitation-requests')
  })

  test('approveInvitationRequest POSTs role_ids to the approve endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ user: { id: 9 }, invitation_request: { id: 3, status: 'APPROVED' } }, 201)
    )

    await approveInvitationRequest(3, { role_ids: [1, 2] })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/invitation-requests/3/approve')
    expect(JSON.parse(options.body as string)).toEqual({ role_ids: [1, 2] })
  })

  test('approveInvitationRequest surfaces validation errors (e.g. already reviewed)', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ message: 'x', errors: { invitation_request: ['Esta solicitud ya fue revisada.'] } }, 422)
    )

    const error = await approveInvitationRequest(3, { role_ids: [1] }).catch((e) => e)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect((error as ApiValidationError).firstError('invitation_request')).toBe('Esta solicitud ya fue revisada.')
  })

  test('rejectInvitationRequest POSTs the optional reason to the reject endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ invitation_request: { id: 3, status: 'REJECTED' } })
    )

    await rejectInvitationRequest(3, { reason: 'Documentación insuficiente.' })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/invitation-requests/3/reject')
    expect(JSON.parse(options.body as string)).toEqual({ reason: 'Documentación insuficiente.' })
  })

  test('rejectInvitationRequest defaults to an empty body when no reason is given', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ invitation_request: { id: 3, status: 'REJECTED' } })
    )

    await rejectInvitationRequest(3)

    const [, options] = fetchMock.mock.calls[1]!
    expect(JSON.parse(options.body as string)).toEqual({})
  })

  // Cierre de brecha con Figma (lote 2026-07-14) -- revokeRoleFromUser/
  // resetUserPassword/fetchUserActivity, nuevos endpoints del lote.
  test('revokeRoleFromUser POSTs to the revoke endpoint with no body', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ message: 'Rol revocado.' }))

    const result = await revokeRoleFromUser(7, 3)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users/7/roles/3/revoke')
    expect(options.method).toBe('POST')
    expect(options.body).toBeUndefined()
    expect(result.message).toBe('Rol revocado.')
  })

  // RN-027: no se puede revocar la última asignación activa -- el mensaje
  // del backend se propaga tal cual, sin reinterpretarlo.
  test('revokeRoleFromUser surfaces the "last active role" guard as ApiValidationError', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse(
        { message: 'x', errors: { role: ['No se puede revocar: el usuario debe conservar al menos un rol activo.'] } },
        422
      )
    )

    const error = await revokeRoleFromUser(7, 3).catch((e) => e)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect((error as ApiValidationError).firstError('role')).toBe(
      'No se puede revocar: el usuario debe conservar al menos un rol activo.'
    )
  })

  test('resetUserPassword POSTs to the reset-password endpoint with no body', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ message: 'Se envió un código de verificación al correo del usuario para restablecer su contraseña.' })
    )

    const result = await resetUserPassword(7)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users/7/reset-password')
    expect(options.method).toBe('POST')
    expect(options.body).toBeUndefined()
    expect(result.message).toBe('Se envió un código de verificación al correo del usuario para restablecer su contraseña.')
  })

  test('fetchUserActivity requests the paginated activity endpoint', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({
        data: [
          {
            event_type: 'USER_ACTIVATED',
            description: "Usuario 'ana.gomez' activado por administrador.",
            actor: { id: 1, username: 'admin' },
            created_at: '2026-07-14T00:00:00Z',
          },
        ],
        current_page: 1,
        last_page: 1,
        total: 1,
        per_page: 15,
      })
    )

    const result = await fetchUserActivity(7, { page: 1, perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/users/7/activity?page=1&per_page=15')
    expect(result.data[0]!.event_type).toBe('USER_ACTIVATED')
  })

  // ---- Catálogos Maestros: geografía en cascada (D-P01) -------------------

  test('fetchCountries requests the paginated collection with search/status', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchCountries({ search: 'colo', status: 'active' })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/countries?search=colo&status=active')
  })

  test('activateCountry/deactivateCountry POST to their respective endpoints', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ country: { id: 1, is_active: true } }))
    await activateCountry(1)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/countries/1/activate')
    expect(fetchMock.mock.calls[1]![1].method).toBe('POST')

    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ country: { id: 1, is_active: false } }))
    await deactivateCountry(1)
    expect(fetchMock.mock.calls[3]![0]).toBe('http://localhost/api/admin/countries/1/deactivate')
  })

  test('fetchDepartments forwards countryId as the country_id query param', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchDepartments({ countryId: 3 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/departments?country_id=3')
  })

  test('activateDepartment/deactivateDepartment POST to their respective endpoints', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ department: { id: 1, is_active: true } }))
    await activateDepartment(1)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/departments/1/activate')

    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ department: { id: 1, is_active: false } }))
    await deactivateDepartment(1)
    expect(fetchMock.mock.calls[3]![0]).toBe('http://localhost/api/admin/departments/1/deactivate')
  })

  test('fetchMunicipalities forwards departmentId as the department_id query param', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchMunicipalities({ departmentId: 5, page: 2, perPage: 25 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/municipalities?page=2&per_page=25&department_id=5')
  })

  test('activateMunicipality/deactivateMunicipality POST to their respective endpoints', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ municipality: { id: 1, is_active: true } }))
    await activateMunicipality(1)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/municipalities/1/activate')

    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ municipality: { id: 1, is_active: false } }))
    await deactivateMunicipality(1)
    expect(fetchMock.mock.calls[3]![0]).toBe('http://localhost/api/admin/municipalities/1/deactivate')
  })

  test('fetchLocalities forwards municipalityId as the municipality_id query param', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchLocalities({ municipalityId: 11001 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/localities?municipality_id=11001')
  })

  // Vista "Programación por Localidad" (mapa de Bogotá) -- extensión de
  // fetchTransportSchedules() con `date`/`locality_id` (mismo endpoint ya
  // existente) + el nuevo endpoint `locality-summary`.
  test('fetchTransportSchedules forwards date and localityId as date/locality_id query params', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchTransportSchedules({ date: '2026-09-30', localityId: 3 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/transport-schedules?date=2026-09-30&locality_id=3')
  })

  test('fetchTransportScheduleLocalitySummary requests the locality-summary endpoint with date and optional organizationId', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [{ locality_id: 2, count: 4 }] }))

    const result = await fetchTransportScheduleLocalitySummary({ date: '2026-09-30', organizationId: 7 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/transport-schedules/locality-summary?date=2026-09-30&organization_id=7')
    expect(result).toEqual({ data: [{ locality_id: 2, count: 4 }] })
  })

  test('activateLocality/deactivateLocality POST to their respective endpoints', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ locality: { id: 1, is_active: true } }))
    await activateLocality(1)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/localities/1/activate')

    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ locality: { id: 1, is_active: false } }))
    await deactivateLocality(1)
    expect(fetchMock.mock.calls[3]![0]).toBe('http://localhost/api/admin/localities/1/deactivate')
  })

  // ---- Tipos de Sede (/api/admin/branch-types) -----------------------------

  test('fetchBranchTypes requests the paginated collection', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchBranchTypes({ search: 'planta', status: 'active' })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/branch-types?search=planta&status=active')
  })

  test('createBranchType POSTs the payload as JSON', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ branch_type: { id: 1, code: 'PLT' } }, 201))

    const payload = {
      code: 'PLT',
      name: 'Planta',
      category: 'Productiva',
      is_logistics: false,
      is_storage: false,
      is_treatment: true,
      is_dispatch: false,
    }
    const result = await createBranchType(payload)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/branch-types')
    expect(options.method).toBe('POST')
    expect(JSON.parse(options.body as string)).toEqual(payload)
    expect(result.branch_type.id).toBe(1)
  })

  test('fetchBranchType gets a single branch type by id', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ branch_type: { id: 4, code: 'LAB' } }))

    const result = await fetchBranchType(4)

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/branch-types/4')
    expect(result.branch_type.code).toBe('LAB')
  })

  test('updateBranchType sends a partial PUT payload', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ branch_type: { id: 4, name: 'Laboratorio Central' } }))

    await updateBranchType(4, { name: 'Laboratorio Central' })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/branch-types/4')
    expect(options.method).toBe('PUT')
    expect(JSON.parse(options.body as string)).toEqual({ name: 'Laboratorio Central' })
  })

  test('activateBranchType/deactivateBranchType POST to their respective endpoints', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ branch_type: { id: 1, is_active: true } }))
    await activateBranchType(1)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/branch-types/1/activate')

    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ branch_type: { id: 1, is_active: false } }))
    await deactivateBranchType(1)
    expect(fetchMock.mock.calls[3]![0]).toBe('http://localhost/api/admin/branch-types/1/deactivate')
  })

  // "Residuos Preaprobados" (RN-191, ver PreapprovedWasteController) --
  // `organization_id` como filtro de `index()` SOLO tiene efecto real para
  // platform staff en el backend, pero el cliente lo manda igual si se lo
  // pasan explícitamente (la decisión de omitirlo vive en las pantallas, no
  // en el cliente -- mismo criterio que fetchOrganizationalAreas()).
  test('fetchPreapprovedWastes requests the paginated collection with organization_id/search', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchPreapprovedWastes({ organizationId: 9, search: 'aceite', perPage: 15 })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/preapproved-wastes?per_page=15&search=aceite&organization_id=9')
  })

  test('fetchPreapprovedWaste GETs the single resource', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ waste: { id: 30 } }))

    await fetchPreapprovedWaste(30)

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/preapproved-wastes/30')
  })

  // Confirma la forma EXACTA del payload contra el backend real (ver
  // `PreapprovedWasteController::approvalValidationRules()`): `approval.*`
  // ANIDADO, nunca aplanado junto a los campos del residuo.
  test('createPreapprovedWaste POSTs the payload with the nested approval object', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ waste: { id: 55 } }, 201))

    const payload = {
      organization_id: 9,
      name: 'Aceite Usado Preaprobado',
      waste_stream_ids: [119],
      un_code_ids: [],
      approval: {
        branch_treatment_id: 10,
        unit_price: 50000,
        currency: 'COP',
        billing_unit: 'KG',
      },
    }

    await createPreapprovedWaste(payload)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/preapproved-wastes')
    expect(options.method).toBe('POST')
    expect(JSON.parse(options.body as string)).toEqual(payload)
  })

  test('updatePreapprovedWaste PUTs the partial payload (organization_id never travels)', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ waste: { id: 30, name: 'Aceite Actualizado' } }))

    await updatePreapprovedWaste(30, { name: 'Aceite Actualizado', approval: { branch_treatment_id: 11 } })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/preapproved-wastes/30')
    expect(options.method).toBe('PUT')
    expect(JSON.parse(options.body as string)).toEqual({
      name: 'Aceite Actualizado',
      approval: { branch_treatment_id: 11 },
    })
  })

  test('activatePreapprovedWaste/deactivatePreapprovedWaste POST to their respective endpoints', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ waste: { id: 30, is_active: true } }))
    await activatePreapprovedWaste(30)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/preapproved-wastes/30/activate')

    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ waste: { id: 30, is_active: false } }))
    await deactivatePreapprovedWaste(30)
    expect(fetchMock.mock.calls[3]![0]).toBe('http://localhost/api/admin/preapproved-wastes/30/deactivate')
  })

  // ---- Motor de Workflow genérico (/api/admin/workflows, CU-021) ---------

  test('fetchWorkflows forwards organization_id/entity_type as query params', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchWorkflows({ organizationId: 7, entityType: 'TREATMENT' })

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows?organization_id=7&entity_type=TREATMENT')
  })

  test('fetchWorkflows omits query params when not provided', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

    await fetchWorkflows()

    const [url] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows')
  })

  test('fetchWorkflow gets a single workflow by id', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ workflow: { id: 1, code: 'RESPEL' } }))

    await fetchWorkflow(1)

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/workflows/1')
  })

  test('cloneWorkflow POSTs to the clone endpoint with no body', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ workflow: { id: 2 } }, 201))

    await cloneWorkflow(1)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows/1/clone')
    expect(options.method).toBe('POST')
  })

  test('storeWorkflowVersion POSTs to the versions endpoint with no body', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ workflow_version: { id: 5, version_number: 2, status: 'DRAFT' } }, 201))

    await storeWorkflowVersion(1)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows/1/versions')
    expect(options.method).toBe('POST')
  })

  test('publishWorkflowVersion POSTs to the versions/{version}/publish endpoint', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ workflow: { id: 1, current_version_id: 5 } }))

    await publishWorkflowVersion(1, 5)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows/1/versions/5/publish')
    expect(options.method).toBe('POST')
  })

  test('storeWorkflowTransition POSTs the payload as JSON', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ workflow_transition: { id: 10 } }, 201))

    const payload = {
      from_status_code: 'TECH_PENDING',
      to_status_code: 'TECH_UNDER_REVIEW',
      roles: [{ role_id: 1 }],
    }
    await storeWorkflowTransition(1, payload)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows/1/transitions')
    expect(options.method).toBe('POST')
    expect(JSON.parse(options.body as string)).toEqual(payload)
  })

  test('updateWorkflowTransition PUTs the partial payload', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ workflow_transition: { id: 10, requires_approval: true } }))

    await updateWorkflowTransition(1, 10, { requires_approval: true })

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows/1/transitions/10')
    expect(options.method).toBe('PUT')
    expect(JSON.parse(options.body as string)).toEqual({ requires_approval: true })
  })

  test('destroyWorkflowTransition sends a DELETE request', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse(null, 204))

    await destroyWorkflowTransition(1, 10)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/workflows/1/transitions/10')
    expect(options.method).toBe('DELETE')
  })

  // GET /api/admin/respel-statuses -- gap de contrato cerrado (ver
  // RespelStatusController::index()).
  test('fetchRespelStatuses requests the catalog with no query params by default', async () => {
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ data: [{ id: 1, code: 'TECH_PENDING', name: 'Pendiente Técnico' }] }))

    await fetchRespelStatuses()

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/respel-statuses')
  })

  test('fetchRespelStatuses forwards activeOnly as active_only=true', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse({ data: [] }))

    await fetchRespelStatuses({ activeOnly: true })

    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/respel-statuses?active_only=true')
  })

  // Tipo de Organización Primario (2026-09-28) -- POST .../business-roles/
  // {businessRoleId}/set-primary, mismo patrón EXACTO que assign/revoke de
  // business-roles (sin body).
  test('setPrimaryBusinessRoleForOrganization POSTs to the set-primary endpoint with no body', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse({ message: 'Tipo de organización primario actualizado.' })
    )

    const result = await setPrimaryBusinessRoleForOrganization(7, 2)

    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/organizations/7/business-roles/2/set-primary')
    expect(options.method).toBe('POST')
    expect(options.body).toBeUndefined()
    expect(result.message).toBe('Tipo de organización primario actualizado.')
  })

  // Si el business role no está activo para la organización, el backend
  // responde 422 -- se propaga tal cual como ApiValidationError, sin
  // reinterpretar el mensaje (en la práctica no debería ocurrir desde la UI,
  // ver OrganizationDetailScreen.tsx).
  test('setPrimaryBusinessRoleForOrganization surfaces the "not assigned" guard as ApiValidationError', async () => {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
      jsonResponse(
        { message: 'x', errors: { business_role_id: ['Esta organización no tiene ese tipo asignado.'] } },
        422
      )
    )

    const error = await setPrimaryBusinessRoleForOrganization(7, 2).catch((e) => e)

    expect(error).toBeInstanceOf(ApiValidationError)
    expect((error as ApiValidationError).firstError('business_role_id')).toBe(
      'Esta organización no tiene ese tipo asignado.'
    )
  })

  // Descarga de archivos (bug real, 2026-09-28): el binario NUNCA pasa por
  // `apiFetch()` (que siempre hace `response.json()`) ni por una navegación
  // plana `<a href>`/`window.open` -- fetch autenticado explícito + blob +
  // link sintético (mismo patrón mecánico que el CSV de
  // WasteBulkImportScreen.tsx). Es un GET que no muta estado: NO pasa por
  // `ensureCsrfCookie()`, de ahí que aquí `fetchMock.mock.calls[0]` sea
  // directamente la petición de descarga (no la de csrf-cookie).
  describe('downloadFile', () => {
    test('fetches the file with credentials + Accept: application/json, then triggers a synthetic download link', async () => {
      // Body de texto plano a propósito (no `new Blob(...)` de jsdom): el
      // `Response` real de `fetch` (undici) espera su propia implementación
      // de Blob al leer el body -- pasarle un Blob de jsdom rompe
      // `response.blob()` con "object.stream is not a function". El objeto
      // que SÍ le llega a `createObjectURL()` es el que construye undici
      // internamente, así que no lo comparamos contra el `Blob` global.
      fetchMock.mockResolvedValueOnce(
        new Response('contenido binario', { status: 200, headers: { 'Content-Type': 'application/pdf' } })
      )

      const createObjectURLMock = vi.fn().mockReturnValue('blob:mock-url')
      const revokeObjectURLMock = vi.fn()
      URL.createObjectURL = createObjectURLMock
      URL.revokeObjectURL = revokeObjectURLMock
      const createElementSpy = vi.spyOn(document, 'createElement')

      await downloadFile(100, 'ficha-seguridad.pdf')

      const [url, options] = fetchMock.mock.calls[0]!
      expect(url).toBe('http://localhost/api/admin/files/100/download')
      expect(options.credentials).toBe('include')
      expect((options.headers as Record<string, string>).Accept).toBe('application/json')

      expect(createObjectURLMock).toHaveBeenCalledTimes(1)

      const anchorCall = createElementSpy.mock.results.find(
        (result) => result.value instanceof HTMLAnchorElement
      )
      expect(anchorCall).toBeDefined()
      const anchor = anchorCall!.value as HTMLAnchorElement
      expect(anchor.download).toBe('ficha-seguridad.pdf')
      expect(anchor.href).toBe('blob:mock-url')

      // `revokeObjectURL` se difiere un tick (setTimeout) a propósito -- ver
      // comentario en `downloadFile()` -- así que hay que dejar correr la
      // cola de macrotasks antes de afirmarlo.
      await new Promise((resolve) => setTimeout(resolve, 0))
      expect(revokeObjectURLMock).toHaveBeenCalledWith('blob:mock-url')
      createElementSpy.mockRestore()
    })

    test('throws a friendly message on 401 instead of surfacing the raw backend JSON', async () => {
      fetchMock.mockResolvedValueOnce(
        jsonResponse({ message: 'Unauthenticated.' }, 401)
      )

      const error = await downloadFile(100, 'archivo.pdf').catch((e) => e)

      expect(error).toBeInstanceOf(Error)
      expect((error as Error).message).toBe('Tu sesión expiró. Vuelve a iniciar sesión.')
    })

    test('propagates the backend message on other errors (e.g. 404)', async () => {
      fetchMock.mockResolvedValueOnce(jsonResponse({ message: 'Archivo no encontrado.' }, 404))

      const error = await downloadFile(100, 'archivo.pdf').catch((e) => e)

      expect(error).toBeInstanceOf(Error)
      expect((error as Error).message).toBe('Archivo no encontrado.')
    })
  })

  describe('fetchFileObjectUrl', () => {
    test('fetches the file blob and returns an object URL, for image thumbnails/lightbox previews', async () => {
      fetchMock.mockResolvedValueOnce(
        new Response('imagen', { status: 200, headers: { 'Content-Type': 'image/jpeg' } })
      )
      URL.createObjectURL = vi.fn().mockReturnValue('blob:mock-image-url')

      const objectUrl = await fetchFileObjectUrl(100)

      expect(objectUrl).toBe('blob:mock-image-url')
      const [url, options] = fetchMock.mock.calls[0]!
      expect(url).toBe('http://localhost/api/admin/files/100/download')
      expect(options.credentials).toBe('include')
    })
  })
  // Spec 004, T025 (contracts/api.md): tarjeta "Residuo Preaprobado".
  describe('origen preaprobado del residuo (spec 004)', () => {
    test('fetchWastePreapprovedCatalog GETs the catalog scoped to the waste with search/page/per_page', async () => {
      fetchMock
        .mockResolvedValueOnce(jsonResponse({}))
        .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 2, last_page: 2, total: 11, per_page: 10 }))

      const result = await fetchWastePreapprovedCatalog(77, { search: 'aceite', page: 2, perPage: 10 })

      expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/wastes/77/preapproved-catalog?search=aceite&page=2&per_page=10')
      expect(result.total).toBe(11)
    })

    test('applyPreapprovedSource POSTs the treatment_approval_id', async () => {
      fetchMock
        .mockResolvedValueOnce(jsonResponse({}))
        .mockResolvedValueOnce(jsonResponse({ waste: { id: 77, preapproved_source_mode: 'TEMPLATE' } }))

      const result = await applyPreapprovedSource(77, 10)

      const [url, options] = fetchMock.mock.calls[1]!
      expect(url).toBe('http://localhost/api/admin/wastes/77/preapproved-source')
      expect(options.method).toBe('POST')
      expect(JSON.parse(options.body as string)).toEqual({ treatment_approval_id: 10 })
      expect(result.waste.preapproved_source_mode).toBe('TEMPLATE')
    })

    test('clearPreapprovedSource DELETEs the source', async () => {
      fetchMock
        .mockResolvedValueOnce(jsonResponse({}))
        .mockResolvedValueOnce(jsonResponse({ waste: { id: 77, preapproved_source_mode: null } }))

      await clearPreapprovedSource(77)

      const [url, options] = fetchMock.mock.calls[1]!
      expect(url).toBe('http://localhost/api/admin/wastes/77/preapproved-source')
      expect(options.method).toBe('DELETE')
    })
  })
  // Spec 007, T008 (contracts/api.md): lista de vínculos por perspectiva.
  describe('listLinkedOrganizations (spec 007)', () => {
    test('GETs the perspective with counterparty, active_only, page and per_page', async () => {
      fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(
        jsonResponse({
          data: [
            {
              source: 'generator_gestor',
              relationship_id: 42,
              link_type: 'CLIENT_AS_GESTOR',
              counterparty: { id: 11, legal_name: 'Uno S.A.S.' },
              is_active: true,
              created_at: '2026-10-01T15:00:00Z',
              can_revoke: true,
            },
          ],
          current_page: 2,
          last_page: 3,
          total: 31,
          per_page: 15,
        })
      )

      const result = await listLinkedOrganizations({ counterparty: 'generadores', active_only: true, page: 2, per_page: 15 })

      expect(fetchMock.mock.calls[1]![0]).toBe(
        'http://localhost/api/admin/linked-organizations?counterparty=generadores&active_only=1&page=2&per_page=15'
      )
      expect(result.data[0]!.link_type).toBe('CLIENT_AS_GESTOR')
      expect(result.total).toBe(31)
    })

    test('omits active_only when it is false', async () => {
      fetchMock
        .mockResolvedValueOnce(jsonResponse({}))
        .mockResolvedValueOnce(jsonResponse({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 }))

      await listLinkedOrganizations({ counterparty: 'gestores', active_only: false })

      expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/linked-organizations?counterparty=gestores')
    })
  })
})

// Spec 012 (T069): cliente del planificador de recorridos. 409 -> ConflictError (FR-026).
describe('collection routes api client (spec 012)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
    document.cookie = 'XSRF-TOKEN=test-token'
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 UTC'
  })

  function ok(body: unknown) {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse(body))
  }

  test('fetchCollectionRouteBoard pide el tablero del día', async () => {
    const api = await import('app/features/admin/api')
    ok({ date: '2026-11-12', vehicles: [], pending_count: 0 })
    await api.fetchCollectionRouteBoard({ date: '2026-11-12', organizationId: 7 })
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/collection-routes/board?date=2026-11-12&organization_id=7')
  })

  test('fetchCollectionRoutePendingItems envía filtros de zona, búsqueda y página', async () => {
    const api = await import('app/features/admin/api')
    ok({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } })
    await api.fetchCollectionRoutePendingItems({ municipalityId: 1, localityId: 11, search: 'SOL', page: 2, perPage: 25 })
    expect(fetchMock.mock.calls[1]![0]).toBe(
      'http://localhost/api/admin/collection-routes/pending-items?municipality_id=1&locality_id=11&search=SOL&page=2&per_page=25'
    )
  })

  test('fetchCollectionRoutes y fetchCollectionRoute', async () => {
    const api = await import('app/features/admin/api')
    ok({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } })
    await api.fetchCollectionRoutes({ dateFrom: '2026-11-12', dateTo: '2026-11-12', status: 'CONF', vehicleId: 4 })
    expect(fetchMock.mock.calls[1]![0]).toBe(
      'http://localhost/api/admin/collection-routes?date_from=2026-11-12&date_to=2026-11-12&status=CONF&vehicle_id=4'
    )
    ok({ collection_route: { id: 51 } })
    await api.fetchCollectionRoute(51)
    expect(fetchMock.mock.calls[3]![0]).toBe('http://localhost/api/admin/collection-routes/51')
  })

  test('createCollectionRoute y updateCollectionRoute mandan el cuerpo como JSON', async () => {
    const api = await import('app/features/admin/api')
    ok({ collection_route: { id: 51 } })
    await api.createCollectionRoute({ vehicle_id: 4, transport_personnel_id: 8, departure_at: '2026-11-12T12:00:00Z', stops: [] })
    const [createUrl, createOptions] = fetchMock.mock.calls[1]!
    expect(createUrl).toBe('http://localhost/api/admin/collection-routes')
    expect(createOptions.method).toBe('POST')
    expect(JSON.parse(createOptions.body)).toMatchObject({ vehicle_id: 4, stops: [] })

    ok({ collection_route: { id: 51 }, notified_generators: [] })
    await api.updateCollectionRoute(51, {
      expected_version: 3,
      vehicle_id: 4,
      transport_personnel_id: 8,
      departure_at: '2026-11-12T12:00:00Z',
    })
    const [updateUrl, updateOptions] = fetchMock.mock.calls[3]!
    expect(updateUrl).toBe('http://localhost/api/admin/collection-routes/51')
    expect(updateOptions.method).toBe('PUT')
    expect(JSON.parse(updateOptions.body).expected_version).toBe(3)
  })

  test('acciones de ciclo de vida y ejecución llevan expected_version', async () => {
    const api = await import('app/features/admin/api')
    const cases: Array<[() => Promise<unknown>, string, Record<string, unknown>]> = [
      [() => api.confirmCollectionRoute(51, { expectedVersion: 4 }), '/51/confirm', { expected_version: 4 }],
      [() => api.cancelCollectionRoute(51, { expectedVersion: 4, reason: 'Vehículo varado.' }), '/51/cancel', { expected_version: 4, reason: 'Vehículo varado.' }],
      [() => api.startCollectionRoute(51, { expectedVersion: 5 }), '/51/start', { expected_version: 5 }],
      [
        () => api.collectCollectionRouteStop(51, 901, { expectedVersion: 6, items: [{ transport_schedule_item_id: 7001, actual_quantity: 115 }] }),
        '/51/stops/901/collect',
        { expected_version: 6, items: [{ transport_schedule_item_id: 7001, actual_quantity: 115 }] },
      ],
      [() => api.notCollectedCollectionRouteStop(51, 901, { expectedVersion: 6, reason: 'No estaba.' }), '/51/stops/901/not-collected', { expected_version: 6, reason: 'No estaba.' }],
      // Spec 015: el descargue va por la recepción del punto ("Descargado" se retiró, 410).
      [() => api.declareUnloadReception(51, 905, { expectedVersion: 7, groups: [{ id: 11, declared_unload_kg: 340 }] }), '/51/stops/905/reception/declare', { expected_version: 7, groups: [{ id: 11, declared_unload_kg: 340 }] }],
      // Spec 014 (T050): marcas de paso, anulación y residuo adicional.
      [() => api.arriveCollectionRouteStop(51, 901, { expectedVersion: 8 }), '/51/stops/901/arrive', { expected_version: 8 }],
      [() => api.departCollectionRouteStop(51, 901, { expectedVersion: 9 }), '/51/stops/901/depart', { expected_version: 9 }],
      [() => api.voidCollectionRouteCheckpoint(51, 92, { expectedVersion: 9, reason: 'Pulsé por error.' }), '/51/checkpoints/92/void', { expected_version: 9, reason: 'Pulsé por error.' }],
      [
        () => api.addAdditionalWaste(51, 901, { expectedVersion: 10, wasteTreatmentApprovalId: 55, unloadStopId: 905 }),
        '/51/stops/901/additional-wastes',
        { expected_version: 10, waste_treatment_approval_id: 55, unload_stop_id: 905 },
      ],
      [() => api.withdrawAdditionalWaste(51, 901, 3005, { expectedVersion: 11, reason: 'Agregado por error.' }), '/51/stops/901/additional-wastes/3005/withdraw', { expected_version: 11, reason: 'Agregado por error.' }],
    ]

    for (let index = 0; index < cases.length; index += 1) {
      const [call, path, body] = cases[index]!
      ok({ collection_route: { id: 51 } })
      await call()
      const [url, options] = fetchMock.mock.calls[index * 2 + 1]!
      expect(url).toBe(`http://localhost/api/admin/collection-routes${path}`)
      expect(options.method).toBe('POST')
      expect(JSON.parse(options.body)).toEqual(body)
    }
  })

  // Spec 014 (T050, contracts §3, §4).
  test('residuos adicionales elegibles y cuenta de la ficha de personal', async () => {
    const api = await import('app/features/admin/api')
    ok({ eligible: [], unload_stops: [] })
    await api.listAdditionalWastes(51, 901)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/collection-routes/51/stops/901/additional-wastes')

    ok({ transport_personnel: { id: 8 } })
    await api.linkTransportPersonnelUser(8, 70)
    const [linkUrl, linkOptions] = fetchMock.mock.calls[3]!
    expect(linkUrl).toBe('http://localhost/api/admin/transport-personnel/8/user')
    expect(linkOptions.method).toBe('POST')
    expect(JSON.parse(linkOptions.body)).toEqual({ user_id: 70 })

    ok({ transport_personnel: { id: 8 } })
    await api.unlinkTransportPersonnelUser(8)
    const [unlinkUrl, unlinkOptions] = fetchMock.mock.calls[5]!
    expect(unlinkUrl).toBe('http://localhost/api/admin/transport-personnel/8/user')
    expect(unlinkOptions.method).toBe('DELETE')
  })

  test('rejectionOf: code, mensaje y datos para enlazar del 422 (spec 014)', async () => {
    const api = await import('app/features/admin/api')
    const error = new api.ApiValidationError('Datos inválidos.', { manifest: ['El manifiesto MAN-1 está Generado; fírmelo antes de registrar la salida.'] }, {
      code: 'MANIFEST_NOT_SIGNED',
      manifest_load: { id: 77, manifest_number: 'MAN-1', status: { code: 'GENERATED', name: 'Generado' } },
    })
    expect(api.rejectionOf(error)).toMatchObject({
      code: 'MANIFEST_NOT_SIGNED',
      message: 'El manifiesto MAN-1 está Generado; fírmelo antes de registrar la salida.',
      manifest_load: { id: 77, manifest_number: 'MAN-1' },
    })
    expect(api.rejectionOf(new api.ApiValidationError('x', { a: ['b'] }))).toBeNull()
    expect(api.rejectionOf(new Error('x'))).toBeNull()
  })

  test('un 409 de versión se convierte en ConflictError (FR-026)', async () => {
    const api = await import('app/features/admin/api')
    fetchMock
      .mockResolvedValueOnce(jsonResponse({}))
      .mockResolvedValueOnce(jsonResponse({ message: 'El recorrido cambió.', collection_route: { id: 51, version: 4 } }, 409))
    await expect(api.confirmCollectionRoute(51, { expectedVersion: 3 })).rejects.toBeInstanceOf(api.ConflictError)
  })
})

// Spec 013 (T066, contracts/api.md): manifiesto de cargue firmado en PDF.
describe('manifest loads api client (spec 013)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
    document.cookie = 'XSRF-TOKEN=test-token'
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 UTC'
  })

  function ok(body: unknown, status = 200) {
    fetchMock.mockResolvedValueOnce(jsonResponse({})).mockResolvedValueOnce(jsonResponse(body, status))
  }

  test('fetchManifestLoads manda estado, conservación y organización', async () => {
    const api = await import('app/features/admin/api')
    ok({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 })
    await api.fetchManifestLoads({ page: 2, perPage: 15, search: 'MAN', status: 'VOIDED', retention: 'expired', organizationId: 31 })
    expect(fetchMock.mock.calls[1]![0]).toBe(
      'http://localhost/api/admin/manifest-loads?page=2&per_page=15&search=MAN&organization_id=31&status=VOIDED&retention=expired'
    )
  })

  test('fetchRetentionExpiredManifestLoads pide los vencidos con año y organización (FR-022)', async () => {
    const api = await import('app/features/admin/api')
    ok({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 15 })
    await api.fetchRetentionExpiredManifestLoads({ organizationId: 31, year: 2031, page: 1, perPage: 15 })
    expect(fetchMock.mock.calls[1]![0]).toBe(
      'http://localhost/api/admin/manifest-loads/retention-expired?organization_id=31&year=2031&page=1&per_page=15'
    )
  })

  test('createManifestLoad ya no pide el firmante (FR-003)', async () => {
    const api = await import('app/features/admin/api')
    ok({ manifest_load: { id: 55, manifest_number: 'MAN-2026-000001' } }, 201)
    await api.createManifestLoad({ transport_schedule_id: 9 })
    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/manifest-loads')
    expect(JSON.parse(options.body)).toEqual({ transport_schedule_id: 9 })
  })

  test('createManifestLoadSignature envía la firma a /signatures, sin capture_mode (P9)', async () => {
    const api = await import('app/features/admin/api')
    ok({ manifest_load: { id: 77 } })
    await api.createManifestLoadSignature(77, {
      role: 'GENERATOR_REPRESENTATIVE',
      expected_version: 1,
      content_hash: 'a'.repeat(64),
      person_id: 3301,
      signature_png: 'data:image/png;base64,iVBOR',
    })
    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/manifest-loads/77/signatures')
    expect(options.method).toBe('POST')
    const body = JSON.parse(options.body)
    expect(body).toMatchObject({ role: 'GENERATOR_REPRESENTATIVE', expected_version: 1, person_id: 3301 })
    expect(body).not.toHaveProperty('capture_mode')
  })

  test('signManifestLoad se retiró (el backend responde 410)', async () => {
    const api = await import('app/features/admin/api')
    expect((api as Record<string, unknown>).signManifestLoad).toBeUndefined()
  })

  test('un 409 de la firma es ConflictError con el manifiesto vigente', async () => {
    const api = await import('app/features/admin/api')
    ok({ message: 'El manifiesto cambió.', manifest_load: { id: 77, version: 2 } }, 409)
    const error = await api
      .createManifestLoadSignature(77, { role: 'DRIVER', expected_version: 1, signature_png: 'data:image/png;base64,x' })
      .catch((caught) => caught)
    expect(error).toBeInstanceOf(api.ConflictError)
    expect((error as InstanceType<typeof api.ConflictError>).body?.manifest_load).toEqual({ id: 77, version: 2 })
  })

  test('un 403 es ForbiddenError con el mensaje del servidor', async () => {
    const api = await import('app/features/admin/api')
    ok({ message: 'No autorizado.' }, 403)
    const error = await api
      .createManifestLoadSignature(77, { role: 'DRIVER', expected_version: 1, signature_png: 'data:image/png;base64,x' })
      .catch((caught) => caught)
    expect(error).toBeInstanceOf(api.ForbiddenError)
    expect(error).toBeInstanceOf(Error)
    expect((error as Error).message).toBe('No autorizado.')
  })

  test('manifestLoadPdfUrl y downloadManifestLoadPdf descargan el PDF guardado (CU-034.12)', async () => {
    const api = await import('app/features/admin/api')
    expect(api.manifestLoadPdfUrl(77)).toBe('http://localhost/api/admin/manifest-loads/77/pdf')

    fetchMock.mockResolvedValueOnce(new Response('%PDF-1.7', { status: 200, headers: { 'Content-Type': 'application/pdf' } }))
    URL.createObjectURL = vi.fn().mockReturnValue('blob:pdf')
    URL.revokeObjectURL = vi.fn()
    const createElementSpy = vi.spyOn(document, 'createElement')

    await api.downloadManifestLoadPdf(77, 'MAN-2026-000123')

    const [url, options] = fetchMock.mock.calls[0]!
    expect(url).toBe('http://localhost/api/admin/manifest-loads/77/pdf')
    expect(options.credentials).toBe('include')
    const anchor = createElementSpy.mock.results.find((result) => result.value instanceof HTMLAnchorElement)!.value as HTMLAnchorElement
    expect(anchor.download).toBe('MAN-2026-000123.pdf')
    createElementSpy.mockRestore()
  })

  test('downloadManifestLoadPdf con 409 avisa la falla de integridad', async () => {
    const api = await import('app/features/admin/api')
    fetchMock.mockResolvedValueOnce(jsonResponse({ message: 'El archivo no coincide con su huella.' }, 409))
    await expect(api.downloadManifestLoadPdf(77, 'MAN-2026-000123')).rejects.toThrow('El archivo no coincide con su huella.')
  })

  test('resendManifestLoadDelivery reenvía a todos o a un destinatario (FR-017)', async () => {
    const api = await import('app/features/admin/api')
    ok({ delivery: { id: 6 } }, 201)
    await api.resendManifestLoadDelivery(77)
    expect(fetchMock.mock.calls[1]![0]).toBe('http://localhost/api/admin/manifest-loads/77/deliveries')
    expect(JSON.parse(fetchMock.mock.calls[1]![1].body)).toEqual({})

    ok({ delivery: { id: 7 } }, 201)
    await api.resendManifestLoadDelivery(77, 42)
    expect(JSON.parse(fetchMock.mock.calls[3]![1].body)).toEqual({ recipient_id: 42 })
  })

  test('un 429 del reenvío es RateLimitError', async () => {
    const api = await import('app/features/admin/api')
    ok({ message: 'Too Many Attempts.' }, 429)
    await expect(api.resendManifestLoadDelivery(77)).rejects.toBeInstanceOf(api.RateLimitError)
  })

  test('correctCollectionRouteStopQuantities manda motivo, confirmación y cantidades (FR-011)', async () => {
    const api = await import('app/features/admin/api')
    ok({ collection_route: { id: 51 }, voided_manifest_load: { id: 77, manifest_number: 'MAN-2026-000123' }, manifest_load: { id: 78 } })
    await api.correctCollectionRouteStopQuantities(51, 901, {
      expectedVersion: 7,
      reason: 'Pesaje en báscula',
      confirmVoid: true,
      items: [{ transport_schedule_item_id: 3001, actual_quantity: 115 }],
    })
    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/collection-routes/51/stops/901/correct-quantities')
    expect(JSON.parse(options.body)).toEqual({
      expected_version: 7,
      reason: 'Pesaje en báscula',
      confirm_void: true,
      items: [{ transport_schedule_item_id: 3001, actual_quantity: 115 }],
    })
  })

  // Quinta ronda (contracts): manifiesto de una recolección recogida antes de la spec 013.
  test('issueCollectionRouteStopManifest manda expected_version a /issue-manifest', async () => {
    const api = await import('app/features/admin/api')
    ok({ collection_route: { id: 51 }, manifest_load: { id: 79, manifest_number: 'MAN-2026-000125', status: { code: 'GENERATED', name: 'Generado' } } }, 201)
    const result = await api.issueCollectionRouteStopManifest(51, 901, { expectedVersion: 7 })
    const [url, options] = fetchMock.mock.calls[1]!
    expect(url).toBe('http://localhost/api/admin/collection-routes/51/stops/901/issue-manifest')
    expect(options.method).toBe('POST')
    expect(JSON.parse(options.body)).toEqual({ expected_version: 7 })
    expect(result.manifest_load.id).toBe(79)
  })

  test('el 422 de RN-193 conserva missing_manifests en el cuerpo del error', async () => {
    const api = await import('app/features/admin/api')
    const missing = [
      {
        stop_id: 902,
        stop_sequence: 2,
        generator: 'Clínica Norte',
        branch: 'Sede Calle 80',
        manifest_load_id: 77,
        manifest_number: 'MAN-2026-000123',
        status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
      },
    ]
    ok({ message: 'Falta el manifiesto firmado.', errors: { manifests: ['Falta…'] }, missing_manifests: missing }, 422)
    const error = await api.fetchStopUnloadReception(51, 905).catch((caught) => caught)
    expect(error).toBeInstanceOf(api.ApiValidationError)
    expect(api.missingManifestsOf(error)).toEqual(missing)
    expect(api.missingManifestsOf(new Error('x'))).toEqual([])
  })
})
