// Zona fija (America/Bogota, UTC-5) para los tests de la fecha estimada; se
// restaura al final para no afectar a otros archivos del mismo worker.
const originalTz = process.env.TZ
process.env.TZ = 'America/Bogota'

import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterAll, afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { UnloadRequestForm } from './UnloadRequestForm'

// Spec 009, US1 (T027): el Generador crea su propia solicitud de descargue
// (autotransporte) hacia un destinatario con vínculo activo.

const fetchCounterpartiesMock = vi.fn()
const fetchReceivingBranchesMock = vi.fn()
const fetchEligibleWastesMock = vi.fn()
const fetchBranchesMock = vi.fn()
const fetchVehiclesMock = vi.fn()
const fetchTransportPersonnelMock = vi.fn()
const fetchMeasurementUnitsMock = vi.fn()
const fetchPackagingTypesMock = vi.fn()
const fetchUnloadRequestMock = vi.fn()
const createUnloadRequestMock = vi.fn()
const updateUnloadRequestMock = vi.fn()
const submitUnloadRequestMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchUnloadRequestCounterparties: (...args: unknown[]) => fetchCounterpartiesMock(...args),
    fetchUnloadRequestReceivingBranches: (...args: unknown[]) => fetchReceivingBranchesMock(...args),
    fetchUnloadRequestEligibleWastes: (...args: unknown[]) => fetchEligibleWastesMock(...args),
    fetchBranches: (...args: unknown[]) => fetchBranchesMock(...args),
    fetchVehicles: (...args: unknown[]) => fetchVehiclesMock(...args),
    fetchTransportPersonnel: (...args: unknown[]) => fetchTransportPersonnelMock(...args),
    fetchMeasurementUnits: (...args: unknown[]) => fetchMeasurementUnitsMock(...args),
    fetchPackagingTypes: (...args: unknown[]) => fetchPackagingTypesMock(...args),
    fetchUnloadRequest: (...args: unknown[]) => fetchUnloadRequestMock(...args),
    createUnloadRequest: (...args: unknown[]) => createUnloadRequestMock(...args),
    updateUnloadRequest: (...args: unknown[]) => updateUnloadRequestMock(...args),
    submitUnloadRequest: (...args: unknown[]) => submitUnloadRequestMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
}))

let currentUser: { id: number; is_platform_staff: boolean; tenant_organization_id: number; permissions: string[] } | null = null

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

afterAll(() => {
  if (originalTz === undefined) delete process.env.TZ
  else process.env.TZ = originalTz
})

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 100 }

const aceite = { waste: { id: 7, name: 'Aceite usado', code: 'R-007', waste_category: null }, treatments: ['Incineración'] }
const baterias = { waste: { id: 8, name: 'Baterías', code: 'R-008', waste_category: null }, treatments: ['Reciclaje'] }

async function chooseOption(label: string | RegExp, optionName: string | RegExp) {
  fireEvent.click(screen.getByLabelText(label))
  const option = await screen.findByRole('option', { name: optionName })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

async function fillHeader() {
  await chooseOption('Destinatario', /EcoGestor SAS/)
  await waitFor(() => expect(fetchReceivingBranchesMock).toHaveBeenCalledWith(12, { organizationId: undefined }))
  await chooseOption('Sede receptora', /Planta Norte/)
  await chooseOption('Sede de origen', 'Bodega Central')
  await screen.findByText('Aceite usado')
}

async function includeWaste(name: string, quantity = '120.5') {
  fireEvent.click(screen.getByRole('checkbox', { name: `Incluir ${name}` }))
  fireEvent.change(screen.getByLabelText(`Cantidad de ${name}`), { target: { value: quantity } })
  await chooseOption(`Unidad de ${name}`, 'KG')
}

describe('UnloadRequestForm', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, tenant_organization_id: 3, permissions: ['unload_requests.create'] }
    fetchCounterpartiesMock.mockResolvedValue({
      counterparties: [
        { id: 12, legal_name: 'EcoGestor SAS', tax_id: '900111', role: 'GESTOR', cartera_blocked: false },
        { id: 13, legal_name: 'Gestor Moroso SAS', tax_id: '900222', role: 'GESTOR', cartera_blocked: true },
      ],
    })
    fetchReceivingBranchesMock.mockResolvedValue({
      groups: [
        {
          organization: { id: 12, legal_name: 'EcoGestor SAS', role: 'GESTOR', is_target: true },
          branches: [
            {
              id: 5,
              name: 'Planta Norte',
              address: 'Cra 1 # 2-3',
              municipality: { id: 1, name: 'Bogotá' },
              department: { id: 1, name: 'Cundinamarca' },
            },
          ],
        },
      ],
    })
    fetchEligibleWastesMock.mockResolvedValue({ wastes: [aceite, baterias] })
    fetchBranchesMock.mockResolvedValue({
      ...emptyPage,
      data: [
        { id: 3, name: 'Bodega Central', status: 'ACTIVE', is_active: true },
        { id: 4, name: 'Bodega Sur', status: 'ACTIVE', is_active: true },
        { id: 9, name: 'Sede Cerrada', status: 'INACTIVE', is_active: false },
      ],
      kpis: {},
    })
    fetchVehiclesMock.mockResolvedValue({ ...emptyPage, data: [{ id: 50, plate_number: 'ABC123' }] })
    fetchTransportPersonnelMock.mockResolvedValue({
      ...emptyPage,
      data: [
        { id: 60, license_number: 'C2-1', person: { id: 1, full_name: 'Juan Pérez' } },
        { id: 61, license_number: null, person: { id: 2, full_name: 'Ana Gómez' } },
      ],
    })
    fetchMeasurementUnitsMock.mockResolvedValue({ ...emptyPage, data: [{ id: 1, code: 'KG', name: 'Kilogramo' }, { id: 2, code: 'L', name: 'Litro' }] })
    fetchPackagingTypesMock.mockResolvedValue({ ...emptyPage, data: [{ id: 1, code: 'CAN', name: 'Caneca' }] })
    createUnloadRequestMock.mockResolvedValue({ unload_request: { id: 99 } })
    updateUnloadRequestMock.mockResolvedValue({ unload_request: { id: 9 } })
    submitUnloadRequestMock.mockResolvedValue({ unload_request: { id: 99 } })
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('marca como obligatorios destinatario, sedes y residuos; vehículo y conductor solo para enviar', async () => {
    render(<UnloadRequestForm />)
    await screen.findByLabelText('Destinatario')

    for (const label of ['Destinatario', 'Sede receptora', 'Sede de origen', 'Residuos a descargar']) {
      expect(screen.getByText(label, { selector: 'label' })).toHaveAttribute('data-required')
    }
    expect(screen.getByLabelText('Destinatario')).toHaveAttribute('aria-required', 'true')
    for (const label of ['Vehículo', 'Conductor', 'Fecha estimada de llegada', 'Prioridad']) {
      expect(screen.getByText(label, { selector: 'label' })).not.toHaveAttribute('data-required')
    }
    expect(screen.getAllByText('Obligatorio para enviar la solicitud.')).toHaveLength(2)
    expect(screen.getByRole('heading', { name: 'Destinatario y sedes' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Residuos' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Transporte' })).toBeInTheDocument()
  })

  test('lista los destinatarios vinculados y explica la cartera bloqueada', async () => {
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchCounterpartiesMock).toHaveBeenCalled())

    fireEvent.click(screen.getByLabelText('Destinatario'))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getByRole('option', { name: /EcoGestor SAS/ })).not.toHaveAttribute('aria-disabled', 'true')
    expect(within(listbox).getByRole('option', { name: /Gestor Moroso SAS/ })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByText(/bloqueo de cartera/i)).toBeInTheDocument()
  })

  test('la sede receptora muestra nombre, dirección y municipio, agrupada por organización', async () => {
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchCounterpartiesMock).toHaveBeenCalled())
    await chooseOption('Destinatario', /EcoGestor SAS/)
    await waitFor(() => expect(fetchReceivingBranchesMock).toHaveBeenCalledWith(12, { organizationId: undefined }))

    fireEvent.click(screen.getByLabelText('Sede receptora'))
    expect(await screen.findByRole('option', { name: 'Planta Norte — Cra 1 # 2-3, Bogotá' })).toBeInTheDocument()
    expect(screen.getByText('EcoGestor SAS', { selector: '[data-slot="select-label"]' })).toBeInTheDocument()
  })

  test('solo ofrece las sedes de origen activas', async () => {
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchBranchesMock).toHaveBeenCalled())

    fireEvent.click(screen.getByLabelText('Sede de origen'))
    expect(await screen.findByRole('option', { name: 'Bodega Central' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Sede Cerrada' })).not.toBeInTheDocument()
  })

  test('al cambiar la sede de origen quita los residuos que dejaron de ser elegibles y avisa', async () => {
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')
    await includeWaste('Baterías')

    fetchEligibleWastesMock.mockResolvedValue({ wastes: [aceite] })
    await chooseOption('Sede de origen', 'Bodega Sur')

    expect(await screen.findByText(/Se quitaron residuos que ya no son elegibles: Baterías/)).toBeInTheDocument()
    expect(fetchEligibleWastesMock).toHaveBeenLastCalledWith({ targetOrganizationId: 12, originBranchId: 4, receivingBranchId: 5 })
    expect(screen.queryByText('Baterías')).not.toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Incluir Aceite usado' })).toBeChecked()
  })

  test('al cambiar el destinatario recarga las sedes y los residuos', async () => {
    fetchCounterpartiesMock.mockResolvedValue({
      counterparties: [
        { id: 12, legal_name: 'EcoGestor SAS', tax_id: '900111', role: 'GESTOR', cartera_blocked: false },
        { id: 14, legal_name: 'Otro Gestor SAS', tax_id: '900333', role: 'GESTOR', cartera_blocked: false },
      ],
    })
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Baterías')

    fetchEligibleWastesMock.mockResolvedValue({ wastes: [aceite] })
    await chooseOption('Destinatario', /Otro Gestor SAS/)

    await waitFor(() => expect(fetchReceivingBranchesMock).toHaveBeenCalledWith(14, { organizationId: undefined }))
    expect(await screen.findByText(/Se quitaron residuos que ya no son elegibles: Baterías/)).toBeInTheDocument()
  })

  // /code-review: un error de carga de residuos no debe quedarse pegado.
  test('limpia el error de carga de residuos cuando una carga posterior sale bien', async () => {
    fetchEligibleWastesMock.mockRejectedValueOnce(new Error('Falló la carga de residuos.'))
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchCounterpartiesMock).toHaveBeenCalled())
    await chooseOption('Destinatario', /EcoGestor SAS/)
    await chooseOption('Sede de origen', 'Bodega Central')
    expect(await screen.findByText('Falló la carga de residuos.')).toBeInTheDocument()

    await chooseOption('Sede de origen', 'Bodega Sur')

    await screen.findByText('Aceite usado')
    expect(screen.queryByText('Falló la carga de residuos.')).not.toBeInTheDocument()
  })

  test('manda la fecha estimada en UTC', async () => {
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')
    fireEvent.change(screen.getByLabelText('Fecha estimada de llegada'), { target: { value: '2030-11-10T08:00' } })

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    await waitFor(() =>
      expect(createUnloadRequestMock).toHaveBeenCalledWith(
        expect.objectContaining({ estimated_arrival_at: '2030-11-10T13:00:00.000Z' })
      )
    )
  })

  test('ofrece la prioridad Normal', async () => {
    render(<UnloadRequestForm />)
    await screen.findByLabelText('Prioridad')

    fireEvent.click(screen.getByLabelText('Prioridad'))
    expect(await screen.findByRole('option', { name: 'Normal' })).toBeInTheDocument()
  })

  test('exige una cantidad mayor que cero', async () => {
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado', '0')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    expect(await screen.findByText('La cantidad debe ser mayor que cero.')).toBeInTheDocument()
    expect(createUnloadRequestMock).not.toHaveBeenCalled()
  })

  test('exige destinatario, sedes y al menos un residuo para guardar', async () => {
    render(<UnloadRequestForm />)
    await screen.findByLabelText('Destinatario')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    expect(await screen.findByText('Selecciona el destinatario.')).toBeInTheDocument()
    expect(screen.getByText('Selecciona la sede receptora.')).toBeInTheDocument()
    expect(screen.getByText('Selecciona la sede de origen.')).toBeInTheDocument()
    expect(screen.getByText('Incluye al menos un residuo.')).toBeInTheDocument()
    expect(createUnloadRequestMock).not.toHaveBeenCalled()
  })

  test('guarda el Borrador sin vehículo ni conductor y va al detalle', async () => {
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')
    await chooseOption(`Embalaje de Aceite usado`, 'Caneca')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    await waitFor(() => expect(createUnloadRequestMock).toHaveBeenCalled())
    expect(createUnloadRequestMock).toHaveBeenCalledWith({
      target_organization_id: 12,
      receiving_branch_id: 5,
      origin_branch_id: 3,
      vehicle_id: null,
      transport_personnel_id: null,
      assistant_personnel_id: null,
      estimated_arrival_at: null,
      items: [{ waste_id: 7, requested_quantity: 120.5, unit_of_measure: 'KG', packaging_type: 'Caneca' }],
    })
    expect(submitUnloadRequestMock).not.toHaveBeenCalled()
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/unload-requests/99'))
  })

  // Spec 009, T054 (decisión 13, FR-014a): auxiliar opcional, distinto del conductor.
  test('el auxiliar es opcional y no ofrece al conductor elegido', async () => {
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchTransportPersonnelMock).toHaveBeenCalled())

    expect(screen.getByText('Auxiliar', { selector: 'label' })).not.toHaveAttribute('data-required')
    await chooseOption('Conductor', /Juan Pérez/)

    fireEvent.click(screen.getByLabelText('Auxiliar'))
    expect(await screen.findByRole('option', { name: /Ana Gómez/ })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /Juan Pérez/ })).not.toBeInTheDocument()
  })

  test('si el auxiliar pasa a ser el conductor, se limpia el auxiliar', async () => {
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchTransportPersonnelMock).toHaveBeenCalled())
    await chooseOption('Auxiliar', /Ana Gómez/)
    expect(screen.getByLabelText('Auxiliar')).toHaveTextContent('Ana Gómez')

    await chooseOption('Conductor', /Ana Gómez/)

    expect(screen.getByLabelText('Auxiliar')).not.toHaveTextContent('Ana Gómez')
  })

  test('manda el auxiliar como assistant_personnel_id', async () => {
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')
    await chooseOption('Vehículo', 'ABC123')
    await chooseOption('Conductor', /Juan Pérez/)
    await chooseOption('Auxiliar', /Ana Gómez/)

    fireEvent.click(screen.getByRole('button', { name: 'Enviar solicitud' }))

    await waitFor(() => expect(submitUnloadRequestMock).toHaveBeenCalledWith(99))
    expect(createUnloadRequestMock).toHaveBeenCalledWith(
      expect.objectContaining({ transport_personnel_id: 60, assistant_personnel_id: 61 })
    )
  })

  // Spec 009, US2 (T035): un Subgestor como destinatario, con sede propia.
  test('acepta un Subgestor como destinatario y descarga en su propia sede', async () => {
    fetchCounterpartiesMock.mockResolvedValue({
      counterparties: [{ id: 30, legal_name: 'SubGestor SAS', tax_id: '900444', role: 'SUBGESTOR', cartera_blocked: false }],
    })
    fetchReceivingBranchesMock.mockResolvedValue({
      groups: [
        {
          organization: { id: 30, legal_name: 'SubGestor SAS', role: 'SUBGESTOR', is_target: true },
          branches: [{ id: 15, name: 'Acopio Sur', address: 'Cl 9 # 1-1', municipality: { id: 2, name: 'Soacha' }, department: null }],
        },
      ],
    })
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchCounterpartiesMock).toHaveBeenCalled())

    await chooseOption('Destinatario', 'SubGestor SAS (Subgestor)')
    await waitFor(() => expect(fetchReceivingBranchesMock).toHaveBeenCalledWith(30, { organizationId: undefined }))
    await chooseOption('Sede receptora', 'Acopio Sur — Cl 9 # 1-1, Soacha')
    await chooseOption('Sede de origen', 'Bodega Central')
    await screen.findByText('Aceite usado')
    expect(fetchEligibleWastesMock).toHaveBeenLastCalledWith(
      expect.objectContaining({ targetOrganizationId: 30, originBranchId: 3, receivingBranchId: 15 })
    )
    await includeWaste('Aceite usado')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    await waitFor(() =>
      expect(createUnloadRequestMock).toHaveBeenCalledWith(
        expect.objectContaining({ target_organization_id: 30, receiving_branch_id: 15 })
      )
    )
  })

  // Spec 009, US3 (T041): con un Subgestor, sus sedes y las de sus Gestores,
  // agrupadas por organización con el nombre de cada una (FR-006).
  test('agrupa las sedes del Subgestor y de sus Gestores por organización', async () => {
    fetchCounterpartiesMock.mockResolvedValue({
      counterparties: [{ id: 30, legal_name: 'SubGestor SAS', tax_id: '900444', role: 'SUBGESTOR', cartera_blocked: false }],
    })
    fetchReceivingBranchesMock.mockResolvedValue({
      groups: [
        {
          organization: { id: 30, legal_name: 'SubGestor SAS', role: 'SUBGESTOR', is_target: true },
          branches: [{ id: 15, name: 'Acopio Sur', address: null, municipality: null, department: null }],
        },
        {
          organization: { id: 40, legal_name: 'Gestor B SAS', role: 'GESTOR', is_target: false },
          branches: [{ id: 41, name: 'Planta B', address: 'Km 5', municipality: { id: 3, name: 'Mosquera' }, department: null }],
        },
      ],
    })
    render(<UnloadRequestForm />)
    await waitFor(() => expect(fetchCounterpartiesMock).toHaveBeenCalled())
    await chooseOption('Destinatario', 'SubGestor SAS (Subgestor)')
    await waitFor(() => expect(fetchReceivingBranchesMock).toHaveBeenCalled())

    fireEvent.click(screen.getByLabelText('Sede receptora'))
    const listbox = await screen.findByRole('listbox')
    const groupLabels = within(listbox)
      .getAllByText(/SAS/, { selector: '[data-slot="select-label"]' })
      .map((node) => node.textContent)
    expect(groupLabels).toEqual(['SubGestor SAS', 'Gestor B SAS'])
    const gestorGroup = within(listbox).getByRole('group', { name: 'Gestor B SAS' })
    expect(within(gestorGroup).getByRole('option', { name: 'Planta B — Km 5, Mosquera' })).toBeInTheDocument()
    expect(within(listbox).getByRole('option', { name: 'Acopio Sur' })).toBeInTheDocument()

    const option = within(gestorGroup).getByRole('option', { name: 'Planta B — Km 5, Mosquera' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    await chooseOption('Sede de origen', 'Bodega Central')

    await waitFor(() =>
      expect(fetchEligibleWastesMock).toHaveBeenLastCalledWith(
        expect.objectContaining({ targetOrganizationId: 30, originBranchId: 3, receivingBranchId: 41 })
      )
    )
  })

  test('enviar exige vehículo y conductor', async () => {
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')

    fireEvent.click(screen.getByRole('button', { name: 'Enviar solicitud' }))

    expect(await screen.findByText('Selecciona el vehículo para enviar la solicitud.')).toBeInTheDocument()
    expect(screen.getByText('Selecciona el conductor para enviar la solicitud.')).toBeInTheDocument()
    expect(createUnloadRequestMock).not.toHaveBeenCalled()
    expect(submitUnloadRequestMock).not.toHaveBeenCalled()
  })

  test('enviar guarda y luego envía', async () => {
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')
    await waitFor(() => expect(fetchVehiclesMock).toHaveBeenCalledWith({ organizationId: 3, perPage: 100, operationalStatus: 'ACTIVE' }))
    await chooseOption('Vehículo', 'ABC123')
    await chooseOption('Conductor', /Juan Pérez/)

    fireEvent.click(screen.getByRole('button', { name: 'Enviar solicitud' }))

    await waitFor(() => expect(submitUnloadRequestMock).toHaveBeenCalledWith(99))
    expect(createUnloadRequestMock).toHaveBeenCalledWith(expect.objectContaining({ vehicle_id: 50, transport_personnel_id: 60 }))
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/unload-requests/99'))
  })

  test('si el envío falla, no vuelve a crear la solicitud al reintentar', async () => {
    submitUnloadRequestMock.mockRejectedValueOnce(
      new ApiValidationError('Datos inválidos.', { transport_personnel_id: ['El conductor no tiene vínculo activo.'] })
    )
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')
    await chooseOption('Vehículo', 'ABC123')
    await chooseOption('Conductor', /Juan Pérez/)

    fireEvent.click(screen.getByRole('button', { name: 'Enviar solicitud' }))
    expect(await screen.findByText('El conductor no tiene vínculo activo.')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Enviar solicitud' }))
    await waitFor(() => expect(updateUnloadRequestMock).toHaveBeenCalledWith(99, expect.anything()))
    expect(createUnloadRequestMock).toHaveBeenCalledTimes(1)
  })

  test('muestra los errores 422 del servidor en su campo', async () => {
    createUnloadRequestMock.mockRejectedValueOnce(
      new ApiValidationError('Datos inválidos.', {
        target_organization_id: ['El destinatario tiene un bloqueo de cartera.'],
        'items.0.requested_quantity': ['La cantidad supera lo permitido.'],
        'items.0.waste_id': ['El residuo ya no es elegible.'],
      })
    )
    render(<UnloadRequestForm />)
    await fillHeader()
    await includeWaste('Aceite usado')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    expect(await screen.findByText('El destinatario tiene un bloqueo de cartera.')).toBeInTheDocument()
    expect(screen.getByText('La cantidad supera lo permitido.')).toBeInTheDocument()
    expect(screen.getByText('El residuo ya no es elegible.')).toBeInTheDocument()
    expect(screen.getByLabelText('Cantidad de Aceite usado')).toHaveAttribute('aria-invalid', 'true')
    expect(pushMock).not.toHaveBeenCalled()
  })
})

describe('UnloadRequestForm -- edición del Borrador', () => {
  function draftDetail(overrides: Record<string, unknown> = {}) {
    return {
      id: 9,
      request_number: 'SOL-3-ABC',
      target_organization_id: 12,
      receiving_branch_id: 5,
      origin_branch_id: 3,
      carrier_organization_id: 3,
      vehicle_id: null,
      transport_personnel_id: null,
      estimated_arrival_at: null,
      priority: 'HIGH',
      unload_request_status: { id: 1, code: 'DRAFT', name: 'Borrador' },
      receiving_branch: { id: 5, name: 'Planta Norte', organization_id: 12 },
      items: [
        { id: 1, waste_id: 7, requested_quantity: '10.000', unit_of_measure: 'KG', packaging_type: null, line_number: 1, waste: { id: 7, name: 'Aceite usado', code: 'R-007' } },
      ],
      ...overrides,
    }
  }

  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, tenant_organization_id: 3, permissions: ['unload_requests.update'] }
    fetchCounterpartiesMock.mockResolvedValue({
      counterparties: [{ id: 12, legal_name: 'EcoGestor SAS', tax_id: '900111', role: 'GESTOR', cartera_blocked: false }],
    })
    fetchReceivingBranchesMock.mockResolvedValue({
      groups: [
        {
          organization: { id: 12, legal_name: 'EcoGestor SAS', role: 'GESTOR', is_target: true },
          branches: [{ id: 5, name: 'Planta Norte', address: 'Cra 1 # 2-3', municipality: { id: 1, name: 'Bogotá' }, department: null }],
        },
      ],
    })
    fetchEligibleWastesMock.mockResolvedValue({ wastes: [aceite, baterias] })
    fetchBranchesMock.mockResolvedValue({ ...emptyPage, data: [{ id: 3, name: 'Bodega Central', status: 'ACTIVE', is_active: true }], kpis: {} })
    fetchVehiclesMock.mockResolvedValue(emptyPage)
    fetchTransportPersonnelMock.mockResolvedValue(emptyPage)
    fetchMeasurementUnitsMock.mockResolvedValue({ ...emptyPage, data: [{ id: 1, code: 'KG', name: 'Kilogramo' }] })
    fetchPackagingTypesMock.mockResolvedValue(emptyPage)
    updateUnloadRequestMock.mockResolvedValue({ unload_request: { id: 9 } })
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('precarga el auxiliar del Borrador', async () => {
    fetchTransportPersonnelMock.mockResolvedValue({
      ...emptyPage,
      data: [
        { id: 60, license_number: null, person: { id: 1, full_name: 'Juan Pérez' } },
        { id: 61, license_number: null, person: { id: 2, full_name: 'Ana Gómez' } },
      ],
    })
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: draftDetail({ transport_personnel_id: 60, assistant_personnel_id: 61 }),
    })
    render(<UnloadRequestForm unloadRequestId={9} />)
    await screen.findByRole('checkbox', { name: 'Incluir Aceite usado' })

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    await waitFor(() =>
      expect(updateUnloadRequestMock).toHaveBeenCalledWith(
        9,
        expect.objectContaining({ transport_personnel_id: 60, assistant_personnel_id: 61 })
      )
    )
  })

  // /code-review: editar y guardar sin tocar la fecha no la corre.
  test('la fecha estimada va y vuelve sin corrimiento de zona horaria', async () => {
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: draftDetail({ estimated_arrival_at: '2030-11-10T13:00:00.000000Z', priority: 'NORMAL' }),
    })
    render(<UnloadRequestForm unloadRequestId={9} />)
    await screen.findByRole('checkbox', { name: 'Incluir Aceite usado' })

    expect(screen.getByLabelText('Fecha estimada de llegada')).toHaveValue('2030-11-10T08:00')
    // El valor por defecto del servidor se ve, no queda en blanco.
    expect(screen.getByLabelText('Prioridad')).toHaveTextContent('Normal')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    await waitFor(() =>
      expect(updateUnloadRequestMock).toHaveBeenCalledWith(
        9,
        expect.objectContaining({ estimated_arrival_at: '2030-11-10T13:00:00.000Z', priority: 'NORMAL' })
      )
    )
  })

  test('precarga el Borrador y guarda con PUT', async () => {
    fetchUnloadRequestMock.mockResolvedValue({ unload_request: draftDetail() })
    render(<UnloadRequestForm unloadRequestId={9} />)

    expect(await screen.findByRole('checkbox', { name: 'Incluir Aceite usado' })).toBeChecked()
    expect(screen.getByLabelText('Cantidad de Aceite usado')).toHaveValue(10)

    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))

    await waitFor(() =>
      expect(updateUnloadRequestMock).toHaveBeenCalledWith(9, {
        target_organization_id: 12,
        receiving_branch_id: 5,
        origin_branch_id: 3,
        vehicle_id: null,
        transport_personnel_id: null,
        assistant_personnel_id: null,
        estimated_arrival_at: null,
        priority: 'HIGH',
        items: [{ waste_id: 7, requested_quantity: 10, unit_of_measure: 'KG', packaging_type: null }],
      })
    )
    expect(createUnloadRequestMock).not.toHaveBeenCalled()
  })

  test('no permite editar una solicitud que ya no está en Borrador', async () => {
    fetchUnloadRequestMock.mockResolvedValue({
      unload_request: draftDetail({ unload_request_status: { id: 2, code: 'SUBMITTED', name: 'Enviada' } }),
    })
    render(<UnloadRequestForm unloadRequestId={9} />)

    expect(await screen.findByText(/Solo se puede editar una solicitud en Borrador/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar borrador' })).not.toBeInTheDocument()
  })
})
