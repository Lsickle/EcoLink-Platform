import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import { NotificationEventScreen } from './NotificationEventScreen'
import { ROLES, eventDetail, version } from './notificationEventTestFixtures'

const getMock = vi.fn()
const updateMock = vi.fn()
const previewMock = vi.fn()
const testMock = vi.fn()
const versionsMock = vi.fn()
const restoreMock = vi.fn()
vi.mock('app/features/admin/notificationEventsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/notificationEventsApi')>()
  return {
    ...actual,
    getNotificationEvent: (...args: unknown[]) => getMock(...args),
    updateNotificationEvent: (...args: unknown[]) => updateMock(...args),
    previewNotificationEvent: (...args: unknown[]) => previewMock(...args),
    sendNotificationEventTest: (...args: unknown[]) => testMock(...args),
    listNotificationEventVersions: (...args: unknown[]) => versionsMock(...args),
    restoreNotificationEventVersion: (...args: unknown[]) => restoreMock(...args),
  }
})

const useRequireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({
  useRequireAuth: (...args: unknown[]) => useRequireAuthMock(...args),
}))

const refreshMock = vi.fn()
vi.mock('@/features/notifications/useNotificationSummary', () => ({
  useNotificationSummary: () => ({ enabled: true, refresh: refreshMock, unreadCount: 0, latest: [], summary: null }),
}))

async function renderScreen(code = 'service_request.submitted') {
  render(<NotificationEventScreen code={code} />)
  await waitFor(() => expect(getMock).toHaveBeenCalled())
  await act(async () => {})
}

async function click(element: HTMLElement) {
  await act(async () => {
    fireEvent.click(element)
  })
}

async function chooseOption(comboboxName: string, optionName: string) {
  fireEvent.click(screen.getByRole('combobox', { name: comboboxName }))
  const listbox = await screen.findByRole('listbox')
  const option = within(listbox).getByRole('option', { name: optionName })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const titleInput = () => screen.getByLabelText(/^Título/)
const saveButton = () => screen.getByRole('button', { name: 'Guardar cambios' })

// Spec 023 (T011, US1 + US2, FR-002–FR-007, FR-015; T015 en pantalla, FR-010–FR-012).
describe('NotificationEventScreen', () => {
  beforeEach(() => {
    getMock.mockReset().mockResolvedValue(eventDetail())
    updateMock.mockReset().mockImplementation(async (_code: string, params: { title?: string }) =>
      eventDetail({ template: { title: params.title ?? 'Solicitud enviada', body: '{request_number} de {generator_name}', version: 4 } })
    )
    previewMock.mockReset().mockResolvedValue({
      title: 'Solicitud enviada',
      body: 'SR-23-ABC123 de Generador Andes',
      length: { title: 17, body: 31 },
      near_limit: false,
    })
    testMock.mockReset().mockResolvedValue({ uuid: 'test-1' })
    versionsMock.mockReset().mockResolvedValue([version({ version: 3, reason: 'EDIT' }), version({ version: 2, reason: 'EDIT' }), version()])
    restoreMock.mockReset()
    refreshMock.mockReset().mockResolvedValue(undefined)
    useRequireAuthMock.mockReset().mockReturnValue({ isAuthorized: true, user: { id: 1, is_platform_staff: true, permissions: [] }, isLoading: false })
  })

  test('spec 023 FR-016 exige notifications.templates.read y ser staff', async () => {
    await renderScreen()
    expect(useRequireAuthMock).toHaveBeenCalledWith('notifications.templates.read', { requirePlatformStaff: true })
  })

  test('muestra el aviso, el módulo, el aviso de que el correo no cambia y el texto vigente', async () => {
    await renderScreen()

    expect(getMock).toHaveBeenCalledWith('service_request.submitted')
    expect(screen.getByRole('heading', { name: 'Solicitud de servicio enviada' })).toBeInTheDocument()
    expect(screen.getByText('Solicitudes de servicio')).toBeInTheDocument()
    expect(screen.getByRole('note')).toHaveTextContent(/los correos no cambian/i)
    expect(titleInput()).toHaveValue('Solicitud enviada')
    expect(screen.getByRole('link', { name: /Volver a Notificaciones/ })).toHaveAttribute('href', '/admin/notification-events')
  })

  test('404 (no staff o inexistente) responde como inexistente', async () => {
    getMock.mockRejectedValue(new NotFoundError('No encontrado.'))
    await renderScreen('x')

    expect(screen.getByRole('alert')).toHaveTextContent('Este aviso no existe.')
  })

  test('spec 023 FR-015 guardar manda expected_version y solo lo que cambió', async () => {
    await renderScreen()

    expect(saveButton()).toBeDisabled()
    fireEvent.change(titleInput(), { target: { value: 'Nueva solicitud {request_number}' } })
    await click(saveButton())

    expect(updateMock).toHaveBeenCalledWith('service_request.submitted', { expected_version: 3, title: 'Nueva solicitud {request_number}' })
    expect(await screen.findByText(/cambios guardados/i)).toHaveTextContent('versión 4')
    expect(titleInput()).toHaveValue('Nueva solicitud {request_number}')
    expect(saveButton()).toBeDisabled()
  })

  test('spec 023 FR-006 con una variable desconocida no se puede guardar ni probar', async () => {
    await renderScreen()

    fireEvent.change(titleInput(), { target: { value: 'Placa {placa}' } })

    expect(screen.getByText('Variables que este aviso no ofrece: {placa}.')).toBeInTheDocument()
    expect(saveButton()).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Probar en mi bandeja' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Vista previa' })).toBeDisabled()
  })

  test('spec 023 FR-015 409 TEMPLATE_CHANGED avisa y recarga el aviso', async () => {
    updateMock.mockRejectedValue(new ConflictError('El aviso cambió.', { code: 'TEMPLATE_CHANGED' }))
    getMock.mockResolvedValueOnce(eventDetail()).mockResolvedValueOnce(eventDetail({ template: { title: 'Texto de otro', body: 'B', version: 5 } }))
    await renderScreen()

    fireEvent.change(titleInput(), { target: { value: 'Mío' } })
    await click(saveButton())

    expect(await screen.findByRole('alert')).toHaveTextContent(/otro administrador cambió este aviso/i)
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
    await waitFor(() => expect(titleInput()).toHaveValue('Texto de otro'))
  })

  test('spec 023 FR-006 422 UNKNOWN_VARIABLE muestra las variables', async () => {
    updateMock.mockRejectedValue(
      new ApiValidationError('Inválido.', { title: ['El texto usa variables que el aviso no ofrece.'] }, { code: 'UNKNOWN_VARIABLE', variables: ['sede'], malformed: true })
    )
    await renderScreen()

    fireEvent.change(titleInput(), { target: { value: 'Otro título' } })
    await click(saveButton())

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Variables que este aviso no ofrece: {sede}.')
    expect(alert).toHaveTextContent(/llaves sueltas/i)
  })

  test('spec 023 FR-005 422 por campo (largo o vacío) se muestra junto al campo', async () => {
    updateMock.mockRejectedValue(new ApiValidationError('Inválido.', { body: ['El cuerpo no puede superar 500 caracteres.'] }))
    await renderScreen()

    fireEvent.change(titleInput(), { target: { value: 'Otro título' } })
    await click(saveButton())

    expect(await screen.findByText('El cuerpo no puede superar 500 caracteres.')).toBeInTheDocument()
    expect(screen.getByLabelText(/^Cuerpo/)).toHaveAttribute('aria-invalid', 'true')
  })

  test('spec 023 FR-007 vista previa con el texto sin guardar', async () => {
    await renderScreen()

    fireEvent.change(titleInput(), { target: { value: 'Llegó {request_number}' } })
    await click(screen.getByRole('button', { name: 'Vista previa' }))

    expect(previewMock).toHaveBeenCalledWith('service_request.submitted', { title: 'Llegó {request_number}', body: '{request_number} de {generator_name}' })
    const preview = screen.getByRole('region', { name: 'Vista previa en la campana' })
    expect(preview).toHaveTextContent('SR-23-ABC123 de Generador Andes')
  })

  test('spec 023 FR-007 "Probar en mi bandeja" crea la prueba, avisa y refresca la campana', async () => {
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Probar en mi bandeja' }))

    expect(testMock).toHaveBeenCalledWith('service_request.submitted', { title: 'Solicitud enviada', body: '{request_number} de {generator_name}' })
    expect(await screen.findByText(/se envió una notificación de prueba a tu bandeja/i)).toBeInTheDocument()
    expect(refreshMock).toHaveBeenCalled()
  })

  test('"Probar en mi bandeja" con 429 explica el límite', async () => {
    testMock.mockRejectedValue(new RateLimitError(30))
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Probar en mi bandeja' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/30 segundos/)
  })

  test('spec 023 FR-002 desactivar en la bandeja manda is_active=false', async () => {
    await renderScreen()

    const toggle = screen.getByRole('switch', { name: 'Activo en la bandeja' })
    expect(toggle).toBeChecked()
    await click(toggle)
    await click(saveButton())

    expect(updateMock).toHaveBeenCalledWith('service_request.submitted', { expected_version: 3, is_active: false })
  })

  test('spec 023 FR-003 un aviso crítico no se puede desactivar y se explica por qué', async () => {
    getMock.mockResolvedValue(eventDetail({ criticality: 'CRITICAL' }))
    await renderScreen()

    expect(screen.getByRole('switch', { name: 'Activo en la bandeja' })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByText(/los avisos críticos no se pueden desactivar/i)).toBeInTheDocument()
  })

  test('spec 023 FR-003 marcar como crítico un aviso inactivo lo deja activo', async () => {
    getMock.mockResolvedValue(eventDetail({ is_active: false }))
    await renderScreen()

    expect(screen.getByRole('switch', { name: 'Activo en la bandeja' })).not.toBeChecked()
    await chooseOption('Criticidad', 'Crítico')

    expect(screen.getByRole('switch', { name: 'Activo en la bandeja' })).toBeChecked()
    await click(saveButton())
    expect(updateMock).toHaveBeenCalledWith('service_request.submitted', { expected_version: 3, is_active: true, criticality: 'CRITICAL' })
  })

  test('"Restablecer texto por defecto" rellena con defaults sin guardar', async () => {
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Restablecer texto por defecto' }))

    expect(titleInput()).toHaveValue('Solicitud de servicio enviada')
    expect(screen.getByLabelText(/^Cuerpo/)).toHaveValue('Nueva solicitud {request_number}')
    expect(updateMock).not.toHaveBeenCalled()
    expect(saveButton()).toBeEnabled()
  })

  test('spec 023 FR-010 elegir roles manda role_ids', async () => {
    await renderScreen()

    await click(screen.getByRole('checkbox', { name: 'Logística' }))
    await click(saveButton())

    expect(updateMock).toHaveBeenCalledWith('service_request.submitted', { expected_version: 3, role_ids: [ROLES.logistics.id] })
  })

  test('spec 023 FR-012 un aviso FIXED muestra destinatarios fijos, sin roles', async () => {
    getMock.mockResolvedValue(eventDetail({ recipient_mode: 'FIXED', available_roles: [] }))
    await renderScreen()

    expect(screen.queryAllByRole('checkbox')).toHaveLength(0)
    expect(screen.getByText(/destinatarios fijos/i)).toBeInTheDocument()
  })

  test('sin permiso de gestionar: solo lectura', async () => {
    getMock.mockResolvedValue(eventDetail({ permissions: { manage: false } }))
    await renderScreen()

    expect(titleInput()).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Probar en mi bandeja' })).toBeNull()
    expect(screen.getByRole('switch', { name: 'Activo en la bandeja' })).toHaveAttribute('aria-disabled', 'true')
  })

  test('spec 023 FR-013 muestra el historial con la versión vigente', async () => {
    await renderScreen()

    expect(await screen.findByRole('heading', { name: 'Historial de versiones' })).toBeInTheDocument()
    expect(versionsMock).toHaveBeenCalledWith('service_request.submitted')
    await waitFor(() => expect(screen.getByText('Vigente')).toBeInTheDocument())
  })
  test('spec 023 FR-008 si el texto vigente usa variables que ya no existen, avisa que la bandeja usa el texto por defecto', async () => {
    getMock.mockResolvedValue(
      eventDetail({ template: { title: 'Placa {placa}', body: 'B', version: 3, invalid_variables: ['placa'] } })
    )
    await renderScreen()

    const warning = screen.getByRole('alert')
    expect(warning).toHaveTextContent(/usa variables que ya no existen/i)
    expect(warning).toHaveTextContent(/la bandeja está usando el texto por defecto/i)
    expect(warning).toHaveTextContent('{placa}')
  })

  test('sin invalid_variables no hay aviso de texto por defecto', async () => {
    await renderScreen()
    expect(screen.queryByText(/usa variables que ya no existen/i)).toBeNull()
  })

  test('spec 023 (revisión B4) la vista previa muestra el largo armado frente al límite', async () => {
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Vista previa' }))

    const preview = screen.getByRole('region', { name: 'Vista previa en la campana' })
    expect(preview).toHaveTextContent('Título armado: 17 / 200')
    expect(preview).toHaveTextContent('Cuerpo armado: 31 / 500')
    expect(within(preview).queryByText(/podría pasar el límite/i)).toBeNull()
  })

  test('spec 023 (revisión B4) near_limit: aviso ámbar de datos reales más largos', async () => {
    previewMock.mockResolvedValue({ title: 'T', body: 'x'.repeat(450), length: { title: 1, body: 450 }, near_limit: true })
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Vista previa' }))

    expect(screen.getByRole('region', { name: 'Vista previa en la campana' })).toHaveTextContent(
      'Con datos reales más largos (por ejemplo, razones sociales) el texto podría pasar el límite; en ese caso la bandeja usará el texto por defecto'
    )
  })

  test('spec 023 (revisión B4) si el texto armado pasa el límite, aviso rojo', async () => {
    previewMock.mockResolvedValue({ title: 'T', body: 'x'.repeat(520), length: { title: 1, body: 520 }, near_limit: true })
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Vista previa' }))

    expect(screen.getByRole('region', { name: 'Vista previa en la campana' })).toHaveTextContent(
      /con los datos de ejemplo el cuerpo pasa el límite de 500 caracteres/i
    )
  })

  test('spec 023 (revisión B4) "Probar" con 422 RENDERED_TOO_LONG lo muestra en el campo', async () => {
    testMock.mockRejectedValue(
      new ApiValidationError('Largo.', { body: ['Con los datos de ejemplo el cuerpo queda de 612 caracteres (máximo 500).'] }, { code: 'RENDERED_TOO_LONG', length: { title: 10, body: 612 } })
    )
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Probar en mi bandeja' }))

    expect(await screen.findByText('Con los datos de ejemplo el cuerpo queda de 612 caracteres (máximo 500).')).toBeInTheDocument()
    expect(screen.getByLabelText(/^Cuerpo/)).toHaveAttribute('aria-invalid', 'true')
  })

  test('spec 023 reglas de texto del servidor en la vista previa se muestran en el campo', async () => {
    previewMock.mockRejectedValue(new ApiValidationError('Inválido.', { title: ['El título no puede incluir direcciones web, correos ni dominios.'] }))
    await renderScreen()

    await click(screen.getByRole('button', { name: 'Vista previa' }))

    expect(await screen.findByText('El título no puede incluir direcciones web, correos ni dominios.')).toBeInTheDocument()
    expect(titleInput()).toHaveAttribute('aria-invalid', 'true')
  })

  test('spec 023 (revisión I2) nombra todos los permisos del aviso', async () => {
    getMock.mockResolvedValue(
      eventDetail({ permission_code: 'a.read', permission_codes: ['a.read', 'b.read'] })
    )
    await renderScreen()

    expect(screen.getByText(/solo quienes además tienen el permiso/i)).toHaveTextContent('a.read o b.read, según el caso')
  })

  // Revisión de código 023: el valor enviado nunca incluye un rol que el usuario no ve.
  test('un rol elegido ya no disponible se ve marcado; al quitarlo no viaja en role_ids', async () => {
    getMock.mockResolvedValue(
      eventDetail({ roles: [{ ...ROLES.logistics, is_available: true }, { id: 9, code: 'AUDITOR', name: 'Auditor', is_available: false }] })
    )
    await renderScreen()

    expect(screen.getByRole('checkbox', { name: /Auditor/ })).toBeChecked()
    await click(screen.getByRole('checkbox', { name: /Auditor/ }))
    await click(saveButton())

    expect(updateMock).toHaveBeenCalledWith('service_request.submitted', { expected_version: 3, role_ids: [ROLES.logistics.id] })
  })
})
