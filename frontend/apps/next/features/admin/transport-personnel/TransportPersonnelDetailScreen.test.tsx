import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { TransportPersonnelDetailScreen } from './TransportPersonnelDetailScreen'

const fetchTransportPersonnelByIdMock = vi.fn()
const updateTransportPersonnelMock = vi.fn()
const fetchUsersMock = vi.fn()
const linkUserMock = vi.fn()
const unlinkUserMock = vi.fn()
const inviteUserMock = vi.fn()
const fetchUserMock = vi.fn()
let currentUser: { id: number; is_platform_staff: boolean; permissions?: string[] } = { id: 1, is_platform_staff: false }

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchTransportPersonnelById: (...args: unknown[]) => fetchTransportPersonnelByIdMock(...args),
    updateTransportPersonnel: (...args: unknown[]) => updateTransportPersonnelMock(...args),
    fetchUsers: (...args: unknown[]) => fetchUsersMock(...args),
    linkTransportPersonnelUser: (...args: unknown[]) => linkUserMock(...args),
    unlinkTransportPersonnelUser: (...args: unknown[]) => unlinkUserMock(...args),
    inviteTransportPersonnelUser: (...args: unknown[]) => inviteUserMock(...args),
    fetchUser: (...args: unknown[]) => fetchUserMock(...args),
  }
})

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

function driverDetail(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 10,
    uuid: 'tp-10',
    organization_id: 1,
    person_id: 5,
    license_number: 'LIC-001',
    license_category: 'C2',
    license_expiration_date: '2027-01-01',
    has_hazmat_permit: true,
    is_active: true,
    metadata: null,
    created_at: '2026-07-01T00:00:00Z',
    updated_at: '2026-07-01T00:00:00Z',
    organization: { id: 1, legal_name: 'EcoFleet SAS' },
    person: {
      id: 5,
      first_name: 'Juan',
      last_name: 'Pérez',
      full_name: 'Juan Pérez',
      document_number: '123456',
      email: 'juan@ecolink.test',
      phone: null,
    },
    created_by: { id: 1, username: 'admin' },
    updated_by: null,
    ...overrides,
  }
}

describe('TransportPersonnelDetailScreen', () => {
  beforeEach(() => {
    fetchTransportPersonnelByIdMock.mockResolvedValue({ transport_personnel: driverDetail() })
  })

  afterEach(() => {
    fetchTransportPersonnelByIdMock.mockReset()
    updateTransportPersonnelMock.mockReset()
  })

  test('shows the driver contact name, document and license info', async () => {
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)

    expect((await screen.findAllByText('Juan Pérez')).length).toBeGreaterThan(0)
    expect(screen.getAllByText('123456').length).toBeGreaterThan(0)
    expect(screen.getByDisplayValue('LIC-001')).toBeInTheDocument()
  })

  test('license fields are optional: no required mark and no "(opcional)" text', async () => {
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    await screen.findByDisplayValue('LIC-001')

    expect(screen.getByText('Número de Licencia', { selector: 'label' })).not.toHaveAttribute('data-required')
    expect(screen.queryByText(/\(opcional\)/)).not.toBeInTheDocument()
  })

  test('saves license changes via updateTransportPersonnel', async () => {
    updateTransportPersonnelMock.mockResolvedValueOnce({
      transport_personnel: { ...driverDetail(), license_number: 'LIC-002' },
    })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    await screen.findByDisplayValue('LIC-001')

    fireEvent.change(screen.getByLabelText(/Número de Licencia/), { target: { value: 'LIC-002' } })
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    })

    expect(updateTransportPersonnelMock).toHaveBeenCalledWith(
      10,
      expect.objectContaining({ license_number: 'LIC-002' })
    )
  })

  // T061b (M9): el backend manda la fecha con hora; el <input type="date">
  // necesita "YYYY-MM-DD" o queda vacío (y al guardar se borraba).
  test('vencimiento de licencia con hora: se muestra la fecha y se conserva al guardar', async () => {
    fetchTransportPersonnelByIdMock.mockResolvedValue({ transport_personnel: driverDetail({ license_expiration_date: '2027-03-15T00:00:00.000000Z' }) })
    updateTransportPersonnelMock.mockResolvedValueOnce({ transport_personnel: driverDetail() })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    await screen.findByDisplayValue('LIC-001')
    expect(screen.getByLabelText(/Vencimiento de Licencia/)).toHaveValue('2027-03-15')
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    })
    expect(updateTransportPersonnelMock).toHaveBeenCalledWith(10, expect.objectContaining({ license_expiration_date: '2027-03-15' }))
  })

  test('shows a validation error on save failure', async () => {
    updateTransportPersonnelMock.mockRejectedValueOnce(
      new ApiValidationError('The given data was invalid.', { license_number: ['Formato inválido.'] })
    )
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    await screen.findByDisplayValue('LIC-001')

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    })

    expect(await screen.findByText('Formato inválido.')).toBeInTheDocument()
  })
})

async function pick(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const conductorUser = (overrides: Record<string, unknown> = {}) => ({
  id: 70,
  uuid: 'u-70',
  username: 'jperez',
  email: 'jperez@ecofleet.test',
  tenant_organization_id: 1,
  organization_id: 1,
  person_id: 5,
  person: { id: 5, full_name: 'Juan Pérez' },
  status: { code: 'ACTIVE', name: 'Activo' },
  roles: [],
  ...overrides,
})

// Spec 014 (T057, US3, FR-022a, contracts §4): cuenta Conductor/Auxiliar de la ficha.
describe('TransportPersonnelDetailScreen: cuenta de usuario', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    currentUser = { id: 1, is_platform_staff: false, permissions: ['transport_personnel.read', 'transport_personnel.update'] }
    fetchTransportPersonnelByIdMock.mockResolvedValue({ transport_personnel: driverDetail({ user: null }) })
    fetchUsersMock.mockResolvedValue({
      data: [
        conductorUser(),
        conductorUser({ id: 71, username: 'otra', person_id: 6, person: { id: 6, full_name: 'Otra Org' }, tenant_organization_id: 2 }),
        // T072 (aclaración 29): misma organización y rol, pero de otra persona.
        conductorUser({ id: 72, username: 'cgomez', person_id: 9, person: { id: 9, full_name: 'Carlos Gómez' } }),
      ],
      current_page: 1,
      last_page: 1,
      total: 3,
      per_page: 100,
    })
  })

  test('sin permiso de editar la ficha no se muestra', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['transport_personnel.read'] }
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    await screen.findByText('Información General')
    expect(screen.queryByRole('heading', { name: 'Cuenta de usuario' })).not.toBeInTheDocument()
    expect(fetchUsersMock).not.toHaveBeenCalled()
  })

  test('liga un usuario de la organización con el rol (el selector carga las opciones)', async () => {
    linkUserMock.mockResolvedValue({ transport_personnel: driverDetail({ user: { id: 70, username: 'jperez', name: 'Juan Pérez' } }) })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    await waitFor(() => expect(fetchUsersMock).toHaveBeenCalledWith(expect.objectContaining({ role: 'CONDUCTOR_AUXILIAR' })))
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    fireEvent.click(within(section).getByRole('combobox', { name: 'Usuario' }))
    expect(await screen.findByRole('option', { name: 'Juan Pérez (jperez)' })).toBeInTheDocument()
    // Solo los de la organización de la ficha.
    expect(screen.queryByRole('option', { name: /Otra Org/ })).not.toBeInTheDocument()
    // T072 (aclaración 29): solo la cuenta de la persona de la ficha.
    expect(screen.queryByRole('option', { name: /Carlos Gómez/ })).not.toBeInTheDocument()
    await pick(screen.getByRole('option', { name: 'Juan Pérez (jperez)' }))
    expect(within(section).getByRole('combobox', { name: 'Usuario' })).toHaveTextContent('Juan Pérez (jperez)')

    fireEvent.click(within(section).getByRole('button', { name: 'Ligar cuenta' }))
    await waitFor(() => expect(linkUserMock).toHaveBeenCalledWith(10, 70))
    expect(await within(section).findByText('Juan Pérez (jperez)')).toBeInTheDocument()
    expect(within(section).getByRole('button', { name: 'Desligar cuenta' })).toBeInTheDocument()
  })

  test('422 al ligar: muestra el error del servidor', async () => {
    linkUserMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { user_id: ['El usuario ya está ligado a otra ficha.'] }))
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    fireEvent.click(within(section).getByRole('combobox', { name: 'Usuario' }))
    await pick(await screen.findByRole('option', { name: 'Juan Pérez (jperez)' }))
    fireEvent.click(within(section).getByRole('button', { name: 'Ligar cuenta' }))
    expect(await within(section).findByRole('alert')).toHaveTextContent('El usuario ya está ligado a otra ficha.')
  })

  test('exige elegir un usuario', async () => {
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    await waitFor(() => expect(fetchUsersMock).toHaveBeenCalled())
    fireEvent.click(within(section).getByRole('button', { name: 'Ligar cuenta' }))
    expect(await within(section).findByRole('alert')).toHaveTextContent('Elija el usuario.')
    expect(linkUserMock).not.toHaveBeenCalled()
  })

  test('desliga la cuenta tras confirmar', async () => {
    fetchTransportPersonnelByIdMock.mockResolvedValue({ transport_personnel: driverDetail({ user: { id: 70, username: 'jperez', name: 'Juan Pérez' } }) })
    unlinkUserMock.mockResolvedValue({ transport_personnel: driverDetail({ user: null }) })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    fireEvent.click(within(section).getByRole('button', { name: 'Desligar cuenta' }))
    const dialog = await screen.findByRole('dialog', { name: 'Desligar cuenta' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Sí, desligar' }))
    await waitFor(() => expect(unlinkUserMock).toHaveBeenCalledWith(10))
    expect(await within(section).findByRole('button', { name: 'Ligar cuenta' })).toBeInTheDocument()
  })

  test('sin cuenta de la persona con el rol: sugiere "Crear cuenta" (T072)', async () => {
    fetchUsersMock.mockResolvedValue({
      data: [conductorUser({ id: 72, username: 'cgomez', person_id: 9, person: { id: 9, full_name: 'Carlos Gómez' } })],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 100,
    })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    expect(await within(section).findByText(/Juan Pérez no tiene una cuenta con el rol Conductor\/Auxiliar\./)).toBeInTheDocument()
    expect(within(section).getByText(/Créela con "Crear cuenta"/)).toBeInTheDocument()
    expect(within(section).getByRole('link', { name: 'Usuarios' })).toHaveAttribute('href', '/admin/users')
    expect(within(section).queryByRole('combobox', { name: 'Usuario' })).not.toBeInTheDocument()
    expect(within(section).queryByRole('button', { name: 'Ligar cuenta' })).not.toBeInTheDocument()
    expect(within(section).getByRole('button', { name: 'Crear cuenta' })).toBeEnabled()
  })
})

// Spec 014 (US6, T069, aclaración 29, contracts §4): una cuenta por persona.
describe('TransportPersonnelDetailScreen: crear cuenta y cuenta de otra persona (US6)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    currentUser = { id: 1, is_platform_staff: false, permissions: ['transport_personnel.read', 'transport_personnel.update', 'users.read'] }
    fetchTransportPersonnelByIdMock.mockResolvedValue({ transport_personnel: driverDetail({ user: null }) })
    fetchUsersMock.mockResolvedValue({ data: [conductorUser()], current_page: 1, last_page: 1, total: 1, per_page: 100 })
  })

  // El filtro por persona evita el caso habitual; el 422 sigue manejándose (p. ej. la persona cambió).
  test('422 PERSON_MISMATCH al ligar: el error queda en el campo del usuario', async () => {
    const message = 'La cuenta pertenece a otra persona que la ficha: la cuenta es de Carlos Gómez y la ficha, de Juan Pérez.'
    linkUserMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { user_id: [message] }, { code: 'PERSON_MISMATCH', errors: { user_id: [message] } }))
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    fireEvent.click(within(section).getByRole('combobox', { name: 'Usuario' }))
    await pick(await screen.findByRole('option', { name: 'Juan Pérez (jperez)' }))
    fireEvent.click(within(section).getByRole('button', { name: 'Ligar cuenta' }))
    const combobox = within(section).getByRole('combobox', { name: 'Usuario' })
    await waitFor(() => expect(combobox).toHaveAttribute('aria-invalid', 'true'))
    expect(combobox).toHaveAccessibleDescription(message)
  })

  test('crea la cuenta con el correo de la persona: solo pide usuario (opcional) y avisa el envío', async () => {
    inviteUserMock.mockResolvedValue({ transport_personnel: driverDetail({ user: { id: 80, username: 'juan.perez', name: 'Juan Pérez' } }) })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    fireEvent.click(within(section).getByRole('button', { name: 'Crear cuenta' }))
    const dialog = await screen.findByRole('dialog', { name: 'Crear cuenta' })
    expect(within(dialog).getByText('juan@ecolink.test')).toBeInTheDocument()
    expect(within(dialog).queryByLabelText(/Correo/)).not.toBeInTheDocument()
    expect(within(dialog).getByText('Nombre de usuario', { selector: 'label' })).not.toHaveAttribute('data-required')
    fireEvent.change(within(dialog).getByLabelText('Nombre de usuario'), { target: { value: 'juan.perez' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Enviar invitación' }))
    await waitFor(() => expect(inviteUserMock).toHaveBeenCalledWith(10, { username: 'juan.perez' }))
    expect(await within(section).findByRole('status')).toHaveTextContent('Se envió la invitación a juan@ecolink.test')
    expect(within(section).getByText('Juan Pérez (juan.perez)')).toBeInTheDocument()
    expect(within(section).getByText('Pendiente de activar')).toBeInTheDocument()
  })

  test('persona sin correo: el correo es obligatorio y los 422 quedan en su campo', async () => {
    fetchTransportPersonnelByIdMock.mockResolvedValue({
      transport_personnel: driverDetail({ user: null, person: { ...driverDetail().person, email: null } }),
    })
    inviteUserMock.mockRejectedValueOnce(new ApiValidationError('Datos inválidos.', { email: ['Ese correo ya lo usa otra cuenta de EcoLink.'] }))
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    fireEvent.click(within(section).getByRole('button', { name: 'Crear cuenta' }))
    const dialog = await screen.findByRole('dialog', { name: 'Crear cuenta' })
    expect(within(dialog).getByText('Correo', { selector: 'label' })).toHaveAttribute('data-required')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Enviar invitación' }))
    expect(await within(dialog).findByText('Escriba el correo al que se enviará la invitación.')).toBeInTheDocument()
    expect(inviteUserMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByLabelText(/Correo/), { target: { value: 'otro@ecolink.test' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Enviar invitación' }))
    await waitFor(() => expect(inviteUserMock).toHaveBeenCalledWith(10, { email: 'otro@ecolink.test' }))
    expect(await within(dialog).findByText('Ese correo ya lo usa otra cuenta de EcoLink.')).toBeInTheDocument()
    expect(within(dialog).getByLabelText(/Correo/)).toHaveAttribute('aria-invalid', 'true')
  })

  test('422 general (la persona ya tiene usuario) se muestra en el diálogo', async () => {
    inviteUserMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', { transport_personnel: ['Esta persona ya tiene una cuenta en EcoLink: ligue esa cuenta a la ficha en vez de crear otra.'] })
    )
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    fireEvent.click(within(section).getByRole('button', { name: 'Crear cuenta' }))
    const dialog = await screen.findByRole('dialog', { name: 'Crear cuenta' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Enviar invitación' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Esta persona ya tiene una cuenta en EcoLink')
  })

  test('cuenta ligada: muestra su estado desde la ficha, sin consultar el usuario (T071/T072)', async () => {
    fetchTransportPersonnelByIdMock.mockResolvedValue({
      transport_personnel: driverDetail({ user: { id: 70, username: 'jperez', name: 'Juan Pérez', status: 'ACTIVE', is_operational: true } }),
    })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    expect(await within(section).findByText('Activa')).toBeInTheDocument()
    expect(fetchUserMock).not.toHaveBeenCalled()
    expect(within(section).queryByText(/no podrá confirmar ni poner en ruta/i)).not.toBeInTheDocument()
    expect(within(section).queryByRole('button', { name: 'Crear cuenta' })).not.toBeInTheDocument()
  })

  test('cuenta ligada pendiente de activar', async () => {
    fetchTransportPersonnelByIdMock.mockResolvedValue({
      transport_personnel: driverDetail({ user: { id: 70, username: 'jperez', name: 'Juan Pérez', status: 'PENDING_ACTIVATION', is_operational: false } }),
    })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    expect(await within(section).findByText('Pendiente de activar')).toBeInTheDocument()
    expect(within(section).getByText(/no podrá confirmar ni poner en ruta/i)).toBeInTheDocument()
    expect(fetchUserMock).not.toHaveBeenCalled()
  })

  test('cuenta activa que no cuenta para operar (is_operational false): avisa igual', async () => {
    fetchTransportPersonnelByIdMock.mockResolvedValue({
      transport_personnel: driverDetail({ user: { id: 70, username: 'jperez', name: 'Juan Pérez', status: 'ACTIVE', is_operational: false } }),
    })
    render(<TransportPersonnelDetailScreen transportPersonnelId={10} />)
    const section = await screen.findByRole('region', { name: 'Cuenta de usuario' })
    expect(await within(section).findByText('Activa')).toBeInTheDocument()
    expect(within(section).getByText(/no podrá confirmar ni poner en ruta/i)).toBeInTheDocument()
  })
})
