import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { UnloadReceptionDetailScreen } from './UnloadReceptionDetailScreen'
import { plantReception } from './receptionTestFixtures'

const fetchMock = vi.fn()
const requestDistributionMock = vi.fn()
const pushMock = vi.fn()
const weighMock = vi.fn()
const reweighMock = vi.fn()
const updateHandlingMock = vi.fn()
let permissions: string[] = []

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchPlantUnloadReception: (...args: unknown[]) => fetchMock(...args),
    weighUnloadReception: (...args: unknown[]) => weighMock(...args),
    reweighUnloadReception: (...args: unknown[]) => reweighMock(...args),
  }
})

vi.mock('app/features/admin/weightDistributionApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/weightDistributionApi')>()
  return { ...actual, requestWeightDistribution: (...args: unknown[]) => requestDistributionMock(...args) }
})

vi.mock('app/features/admin/receivedLotsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/receivedLotsApi')>()
  return { ...actual, updateReceptionGroupHandling: (...args: unknown[]) => updateHandlingMock(...args) }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn(), refresh: vi.fn(), back: vi.fn() }),
}))

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: { id: 1, is_platform_staff: false, permissions }, isLoading: false }),
}))

const weighed = plantReception({
  status: 'WEIGHED',
  version: 3,
  requires_conciliation: true,
  weighed_at: '2026-11-14T15:30:00Z',
  groups: [
    {
      ...plantReception().groups[0]!,
      received_weight_kg: '350.000',
      discrepancy_kg: '10.000',
      discrepancy_percentage: '2.94',
      tolerance_percent: '2.00',
      requires_conciliation: true,
    },
  ],
  manifest_unload: { id: 3, manifest_number: 'MDE-2026-000001', status: { code: 'GENERATED', name: 'Generado' } },
  permissions: { can_weigh: false, can_reweigh: true },
})

describe('UnloadReceptionDetailScreen (spec 015, T032)', () => {
  beforeEach(() => {
    permissions = ['unload_receptions.weigh', 'conciliations.read']
    fetchMock.mockReset()
    weighMock.mockReset()
    reweighMock.mockReset()
    requestDistributionMock.mockReset()
    pushMock.mockReset()
  })

  test('muestra el recorrido, el vehículo, el conductor y la llegada en Bogotá', async () => {
    fetchMock.mockResolvedValue({ reception: plantReception() })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    expect(await screen.findByText('REC-2026-0007')).toBeInTheDocument()
    expect(screen.getByText('Transportes Andes')).toBeInTheDocument()
    expect(screen.getByText('ABC123')).toBeInTheDocument()
    expect(screen.getByText('Juan Pérez')).toBeInTheDocument()
    expect(screen.getByText('14/11/2026, 10:00')).toBeInTheDocument()
  })

  test('registra el peso de cada grupo (obligatorio) y queda pesado con su manifiesto', async () => {
    fetchMock.mockResolvedValue({ reception: plantReception() })
    weighMock.mockResolvedValue({ reception: weighed })
    render(<UnloadReceptionDetailScreen receptionId="5" />)

    fireEvent.click(await screen.findByRole('button', { name: 'Registrar peso recibido' }))
    expect(await screen.findByText('Escriba los kg recibidos de cada grupo.')).toBeInTheDocument()
    expect(weighMock).not.toHaveBeenCalled()

    const input = screen.getByLabelText(/Kg recibidos · Incineración · Veolia/)
    expect(input).toHaveAttribute('aria-required', 'true')
    fireEvent.change(input, { target: { value: '350' } })
    fireEvent.click(screen.getByRole('button', { name: 'Registrar peso recibido' }))
    await waitFor(() => expect(weighMock).toHaveBeenCalledWith('5', { expectedVersion: 2, groups: [{ id: 11, received_weight_kg: 350 }] }))

    const row = (await screen.findByRole('row', { name: /Incineración · Veolia/ })) as HTMLElement
    expect(within(row).getByText('350 kg')).toBeInTheDocument()
    expect(within(row).getByText('+10 kg')).toBeInTheDocument()
    expect(within(row).getByText('+2,94 %')).toBeInTheDocument()
    expect(within(row).getByText('2 %')).toBeInTheDocument()
    expect(within(row).getByText('Pendiente de conciliación')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'MDE-2026-000001' })).toHaveAttribute('href', '/admin/manifest-unloads/3')
  })

  // Spec 019 (T032, FR-022, contracts §7): estado de conciliación por grupo con enlace.
  test.each([
    [{ status: 'NONE' as const, uuid: null, reference_number: null, agreed_quantity_kg: null }, 'Por conciliar', '/admin/conciliations/groups/11'],
    [{ status: 'OPEN' as const, uuid: 'c-1', reference_number: 'CNC-2026-000001', agreed_quantity_kg: null }, 'Conciliación abierta', '/admin/conciliations/c-1'],
    [{ status: 'AGREED' as const, uuid: 'c-2', reference_number: 'CNC-2026-000002', agreed_quantity_kg: '345.000' }, 'Acordada: 345 kg', '/admin/conciliations/c-2'],
  ])('grupo con conciliación (caso %#): badge con enlace', async (conciliation, label, href) => {
    fetchMock.mockResolvedValue({ reception: { ...weighed, groups: [{ ...weighed.groups[0]!, conciliation }] } })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    const row = (await screen.findByRole('row', { name: /Incineración · Veolia/ })) as HTMLElement
    expect(within(row).getByRole('link', { name: label })).toHaveAttribute('href', href)
    expect(within(row).queryByText('Pendiente de conciliación')).not.toBeInTheDocument()
  })

  // H7: sin `conciliations.read` el backend anula uuid/referencia/cantidad;
  // el estado se ve sin enlace.
  test.each([
    [{ status: 'NONE' as const, uuid: null, reference_number: null, agreed_quantity_kg: null }, 'Por conciliar'],
    [{ status: 'OPEN' as const, uuid: null, reference_number: null, agreed_quantity_kg: null }, 'Conciliación abierta'],
    [{ status: 'AGREED' as const, uuid: null, reference_number: null, agreed_quantity_kg: null }, 'Acordada'],
  ])('sin conciliations.read (caso %#): estado sin enlace', async (conciliation, label) => {
    permissions = ['unload_receptions.weigh']
    fetchMock.mockResolvedValue({ reception: { ...weighed, groups: [{ ...weighed.groups[0]!, conciliation }] } })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    const row = (await screen.findByRole('row', { name: /Incineración · Veolia/ })) as HTMLElement
    expect(within(row).getByText(label)).toBeInTheDocument()
    expect(within(row).queryByRole('link', { name: label })).not.toBeInTheDocument()
  })

  test('corrige el peso con motivo obligatorio (reweigh)', async () => {
    fetchMock.mockResolvedValue({ reception: weighed })
    reweighMock.mockResolvedValue({
      reception: { ...weighed, version: 4, manifest_unload: { id: 4, manifest_number: 'MDE-2026-000002', status: { code: 'GENERATED', name: 'Generado' } } },
    })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Corregir peso' }))
    expect(screen.getByText(/Se anula el manifiesto MDE-2026-000001/)).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText(/Kg recibidos · Incineración · Veolia/), { target: { value: '341' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar corrección' }))
    expect(await screen.findByText('Escriba el motivo de la corrección.')).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText(/Motivo de la corrección/), { target: { value: 'Báscula descalibrada' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar corrección' }))
    await waitFor(() =>
      expect(reweighMock).toHaveBeenCalledWith('5', { expectedVersion: 3, reason: 'Báscula descalibrada', groups: [{ id: 11, received_weight_kg: 341 }] })
    )
    expect(await screen.findByRole('link', { name: 'MDE-2026-000002' })).toBeInTheDocument()
  })

  test('sin can_reweigh no ofrece corregir', async () => {
    fetchMock.mockResolvedValue({ reception: { ...weighed, permissions: { can_weigh: false, can_reweigh: false } } })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    await screen.findByText('REC-2026-0007')
    expect(screen.queryByRole('button', { name: 'Corregir peso' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Registrar peso recibido' })).not.toBeInTheDocument()
  })

  test('409 recarga y 422 con code muestra el mensaje', async () => {
    fetchMock.mockResolvedValue({ reception: plantReception() })
    weighMock.mockRejectedValueOnce(new ApiValidationError('x', { status: ['La recepción no está declarada.'] }, { code: 'RECEPTION_NOT_DECLARED' }))
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    fireEvent.change(await screen.findByLabelText(/Kg recibidos · Incineración · Veolia/), { target: { value: '1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Registrar peso recibido' }))
    expect(await screen.findByText('La recepción no está declarada.')).toBeInTheDocument()

    weighMock.mockRejectedValueOnce(new ConflictError('cambió', { current_version: 3 }))
    fireEvent.click(screen.getByRole('button', { name: 'Registrar peso recibido' }))
    expect(await screen.findByText(/La recepción cambió/)).toBeInTheDocument()
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2))
  })

  test('grupo parcial y con residuos sin peso', async () => {
    fetchMock.mockResolvedValue({
      reception: plantReception({
        groups: [{ ...plantReception().groups[0]!, declared_unload_kg: '60.000', partial_reason: 'Tambor con fuga', missing_weight_count: 2 }],
      }),
    })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    expect(await screen.findByText(/Parcial: Tambor con fuga/)).toBeInTheDocument()
    expect(screen.getByText(/2 residuos sin peso/)).toBeInTheDocument()
  })
})

// T038b: I1 (kg con coma decimal) y M3 (corregir con el peso vigente precargado).
describe('UnloadReceptionDetailScreen: kg con coma y corrección precargada (T038b)', () => {
  beforeEach(() => {
    fetchMock.mockReset()
    weighMock.mockReset()
    reweighMock.mockReset()
  })

  test('I1: "1250,5" se registra como 1250.5; texto inválido muestra error', async () => {
    fetchMock.mockResolvedValue({ reception: plantReception() })
    weighMock.mockResolvedValue({ reception: weighed })
    render(<UnloadReceptionDetailScreen receptionId="5" />)

    const input = await screen.findByLabelText(/Kg recibidos · Incineración · Veolia/)
    expect(input).toHaveAttribute('type', 'text')
    expect(input).toHaveAttribute('inputmode', 'decimal')
    expect(input).toHaveAttribute('autocomplete', 'off')
    fireEvent.change(input, { target: { value: '12,5,0' } })
    fireEvent.click(screen.getByRole('button', { name: 'Registrar peso recibido' }))
    expect(await screen.findByText('Escriba un número válido, por ejemplo 1250,5.')).toBeInTheDocument()
    expect(weighMock).not.toHaveBeenCalled()

    fireEvent.change(input, { target: { value: '1250,5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Registrar peso recibido' }))
    await waitFor(() => expect(weighMock).toHaveBeenCalledWith('5', { expectedVersion: 2, groups: [{ id: 11, received_weight_kg: 1250.5 }] }))
  })

  test('M3: "Corregir peso" abre los campos con el peso recibido vigente', async () => {
    const decimal = { ...weighed, groups: [{ ...weighed.groups[0]!, received_weight_kg: '350.250' }] }
    fetchMock.mockResolvedValue({ reception: decimal })
    reweighMock.mockResolvedValue({ reception: decimal })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Corregir peso' }))
    const input = screen.getByLabelText(/Kg recibidos · Incineración · Veolia/)
    expect(input).toHaveValue('350,25')

    fireEvent.change(screen.getByLabelText(/Motivo de la corrección/), { target: { value: 'Báscula descalibrada' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar corrección' }))
    await waitFor(() =>
      expect(reweighMock).toHaveBeenCalledWith('5', { expectedVersion: 3, reason: 'Báscula descalibrada', groups: [{ id: 11, received_weight_kg: 350.25 }] })
    )
  })

  // Spec 020 (T045, FR-023, contracts §7): estado de la distribución del descargue.
  test('spec 020: muestra la distribución de pesos con enlace si viene el uuid', async () => {
    fetchMock.mockResolvedValue({
      reception: { ...weighed, status: 'CLOSED', weight_distribution: { status: 'DRAFT', mode: 'SUBGESTOR', uuid: 'wd-1', can_request: false } },
    })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    expect(await screen.findByText('Distribución de pesos')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Borrador' })).toHaveAttribute('href', '/admin/weight-distributions/wd-1')
  })

  test('spec 020: sin el campo no se muestra la distribución', async () => {
    fetchMock.mockResolvedValue({ reception: weighed })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    await screen.findByText('REC-2026-0007')
    expect(screen.queryByText('Distribución de pesos')).not.toBeInTheDocument()
  })

  test('spec 020 (§1b): con can_request ofrece "Solicitar distribución" con el uuid de la recepción y abre la matriz', async () => {
    fetchMock.mockResolvedValue({
      reception: { ...weighed, uuid: 'rec-uuid-5', status: 'CLOSED', weight_distribution: { status: 'NOT_PREPARED', mode: null, uuid: null, can_request: true } },
    })
    requestDistributionMock.mockResolvedValue({ uuid: 'wd-9' })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Solicitar distribución' }))
    await waitFor(() => expect(requestDistributionMock).toHaveBeenCalledWith('rec-uuid-5'))
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/weight-distributions/wd-9'))
  })

  test('spec 020: sin can_request (la receptora) no ofrece "Solicitar distribución"', async () => {
    fetchMock.mockResolvedValue({
      reception: { ...weighed, uuid: 'rec-uuid-5', status: 'CLOSED', weight_distribution: { status: 'NOT_PREPARED', mode: null, uuid: null, can_request: false } },
    })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    expect(await screen.findByText('Distribución de pesos')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Solicitar distribución' })).not.toBeInTheDocument()
  })

  test('spec 020: weight_distribution null (descargue sin cerrar) no rompe la pantalla', async () => {
    fetchMock.mockResolvedValue({ reception: { ...weighed, weight_distribution: null } })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    expect(await screen.findByText('REC-2026-0007')).toBeInTheDocument()
    expect(screen.queryByText('Distribución de pesos')).not.toBeInTheDocument()
  })

  // Spec 028 (T018, US1, FR-001–FR-003, contracts §1): manejo por grupo en el descargue cerrado.
  test('spec 028 FR-001 en un descargue cerrado muestra el manejo de cada grupo con handling; al guardar actualiza el grupo', async () => {
    const handling = {
      id: 9,
      mode: 'PER_WASTE' as const,
      suggested_mode: 'GROUPED' as const,
      grouped_name: null,
      proposed_name: 'Agrupado Incineración · MDE-2026-000001',
      version: 1,
      can_change: true,
      can_rename: true,
      locked_reason: null,
      lots: [],
    }
    fetchMock.mockResolvedValue({ reception: { ...weighed, status: 'CLOSED', groups: [{ ...weighed.groups[0]!, handling }] } })
    updateHandlingMock.mockResolvedValue({ ...handling, mode: 'GROUPED', grouped_name: 'Agrupado Incineración · MDE-2026-000001', version: 2 })
    render(<UnloadReceptionDetailScreen receptionId="5" />)

    const section = await screen.findByRole('region', { name: 'Manejo de los residuos recibidos' })
    const trigger = within(section).getByRole('combobox', { name: 'Manejo · Incineración · Veolia' })
    expect(trigger).toHaveTextContent('Por residuo')
    fireEvent.click(trigger)
    const listbox = await screen.findByRole('listbox')
    await act(async () => {
      const option = within(listbox).getByRole('option', { name: 'Agrupado' })
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    fireEvent.click(within(section).getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' }))
    await waitFor(() =>
      expect(updateHandlingMock).toHaveBeenCalledWith(9, { expected_version: 1, mode: 'GROUPED', grouped_name: 'Agrupado Incineración · MDE-2026-000001' })
    )
    await waitFor(() => expect(within(section).getByRole('combobox', { name: 'Manejo · Incineración · Veolia' })).toHaveTextContent('Agrupado'))
    expect(within(section).getByRole('button', { name: 'Guardar manejo · Incineración · Veolia' })).toBeDisabled()
  })

  test('spec 028 sin handling en los grupos (sin cerrar, otro gestor) no aparece la sección', async () => {
    fetchMock.mockResolvedValue({ reception: { ...weighed, groups: [{ ...weighed.groups[0]!, handling: null }] } })
    render(<UnloadReceptionDetailScreen receptionId="5" />)
    expect(await screen.findByText('REC-2026-0007')).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Manejo de los residuos recibidos' })).not.toBeInTheDocument()
  })

  describe('spec 029: lectura de planta (unload_receptions.read)', () => {
    test('sin unload_receptions.weigh no se ofrece pesar ni corregir, aunque el servidor mande can_weigh', async () => {
      const previous = permissions
      permissions = ['unload_receptions.read']
      try {
        fetchMock.mockResolvedValue({ reception: plantReception() })
        const { unmount } = render(<UnloadReceptionDetailScreen receptionId="5" />)
        expect(await screen.findByText('REC-2026-0007')).toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Registrar peso recibido' })).not.toBeInTheDocument()
        unmount()

        fetchMock.mockResolvedValue({ reception: weighed })
        render(<UnloadReceptionDetailScreen receptionId="5" />)
        expect(await screen.findByText('REC-2026-0007')).toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Corregir peso' })).not.toBeInTheDocument()
        // §6 (code-review 6): con la lectura de planta se ve el enlace al MDE.
        expect(screen.getByRole('link', { name: weighed.manifest_unload?.manifest_number ?? 'MDE' })).toHaveAttribute('href', `/admin/manifest-unloads/${weighed.manifest_unload?.id}`)
      } finally {
        permissions = previous
      }
    })

    test('con unload_receptions.weigh sí se ofrece pesar', async () => {
      const previous = permissions
      permissions = ['unload_receptions.weigh']
      try {
        fetchMock.mockResolvedValue({ reception: plantReception() })
        render(<UnloadReceptionDetailScreen receptionId="5" />)
        expect(await screen.findByRole('button', { name: 'Registrar peso recibido' })).toBeInTheDocument()
      } finally {
        permissions = previous
      }
    })
  })
})
