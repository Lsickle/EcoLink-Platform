import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ConflictError, NotFoundError } from 'app/lib/api-client'
import { ConciliationGroupScreen } from './ConciliationGroupScreen'
import { conciliationDetail, groupDetail } from './conciliationTestFixtures'

const getGroupMock = vi.fn()
const openMock = vi.fn()
const replaceMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/admin/conciliationApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/conciliationApi')>()
  return {
    ...actual,
    getConciliationGroup: (...args: unknown[]) => getGroupMock(...args),
    openConciliation: (...args: unknown[]) => openMock(...args),
  }
})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: replaceMock }),
}))

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: { id: 1, is_platform_staff: false, permissions: ['conciliations.read'] }, isLoading: false }),
}))

function fillAndSubmit() {
  fireEvent.change(screen.getByLabelText('Cantidad conciliada (kg)'), { target: { value: '480' } })
  fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'Báscula de salida' } })
  fireEvent.click(screen.getByRole('button', { name: 'Abrir conciliación' }))
}

// Spec 019 (T019, US1 escenario 1, FR-005, FR-013, R11).
describe('ConciliationGroupScreen (spec 019, T019)', () => {
  beforeEach(() => {
    getGroupMock.mockReset()
    openMock.mockReset()
    replaceMock.mockReset()
    pushMock.mockReset()
  })

  test('muestra el comparativo del grupo y las dos organizaciones', async () => {
    getGroupMock.mockResolvedValue({ kind: 'group', group: groupDetail() })
    render(<ConciliationGroupScreen groupId="812" />)
    expect(await screen.findByText('Incineración · Veolia')).toBeInTheDocument()
    expect(getGroupMock).toHaveBeenCalledWith('812')
    expect(screen.getByText('REC-2026-0007')).toBeInTheDocument()
    expect(screen.getByText('Planta Norte')).toBeInTheDocument()
    expect(screen.getByText('Transportes Andes')).toBeInTheDocument()

    const table = screen.getByRole('table', { name: 'Comparativo de pesos' })
    expect(within(table).getByText('520 kg')).toBeInTheDocument()
    expect(within(table).getByText('500 kg')).toBeInTheDocument()
    expect(within(table).getByText('470 kg')).toBeInTheDocument()
    expect(within(table).getByText('−30 kg')).toBeInTheDocument()
    expect(within(table).getByText('−6 %')).toBeInTheDocument()
    expect(within(table).getByText('3 %')).toBeInTheDocument()
  })

  test('abre la conciliación y lleva al detalle', async () => {
    getGroupMock.mockResolvedValue({ kind: 'group', group: groupDetail() })
    openMock.mockResolvedValue({ conciliation: conciliationDetail({ uuid: 'c-9' }), warnings: [] })
    render(<ConciliationGroupScreen groupId="812" />)
    await screen.findByText('Incineración · Veolia')
    fillAndSubmit()
    await waitFor(() =>
      expect(openMock).toHaveBeenCalledWith({ groupId: 812, quantityKg: '480.000', reason: 'Báscula de salida', evidence: [] })
    )
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/conciliations/c-9'))
  })

  test('sin can_open no hay formulario', async () => {
    getGroupMock.mockResolvedValue({
      kind: 'group',
      group: groupDetail({ permissions: { can_open: false, can_register_single_party: false } }),
    })
    render(<ConciliationGroupScreen groupId="812" />)
    await screen.findByText('Incineración · Veolia')
    expect(screen.queryByRole('button', { name: 'Abrir conciliación' })).not.toBeInTheDocument()
    expect(screen.getByText(/Puede consultar este grupo, pero no abrir la conciliación/)).toBeInTheDocument()
  })

  test('si ya existe una conciliación redirige a su detalle', async () => {
    getGroupMock.mockResolvedValue({ kind: 'existing', conciliationUuid: 'c-7' })
    render(<ConciliationGroupScreen groupId="812" />)
    await waitFor(() => expect(replaceMock).toHaveBeenCalledWith('/admin/conciliations/c-7'))
  })

  test('409 CONCILIATION_EXISTS al abrir: redirige a la existente', async () => {
    getGroupMock.mockResolvedValue({ kind: 'group', group: groupDetail() })
    openMock.mockRejectedValue(
      new ConflictError('Ya existe', { code: 'CONCILIATION_EXISTS', conciliation_uuid: 'c-3', message: 'Ya existe' })
    )
    render(<ConciliationGroupScreen groupId="812" />)
    await screen.findByText('Incineración · Veolia')
    fillAndSubmit()
    await waitFor(() => expect(replaceMock).toHaveBeenCalledWith('/admin/conciliations/c-3'))
  })

  test('404: grupo inexistente o no visible', async () => {
    getGroupMock.mockRejectedValue(new NotFoundError('No encontrado'))
    render(<ConciliationGroupScreen groupId="999" />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No se encontró el grupo o no tiene acceso a él.')
  })

  // Spec 019 (T028, US3, FR-003, FR-011): una sola parte.
  test('una sola parte con receptora externa: registra con evidencia y va al detalle', async () => {
    getGroupMock.mockResolvedValue({
      kind: 'group',
      group: groupDetail({ mode: 'SINGLE_PARTY', permissions: { can_open: false, can_register_single_party: true } }),
    })
    openMock.mockResolvedValue({
      conciliation: conciliationDetail({ uuid: 'c-11', mode: 'SINGLE_PARTY', status: 'AGREED' }),
      warnings: [],
    })
    render(<ConciliationGroupScreen groupId="812" />)
    expect(await screen.findByText('Registrar cantidad conciliada', { selector: '[data-slot="card-title"]' })).toBeInTheDocument()
    expect(screen.getByText(/Veolia es un gestor externo que no opera en EcoLink/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Abrir conciliación' })).not.toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Cantidad conciliada (kg)'), { target: { value: '470' } })
    fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'Comprobante del gestor' } })
    const evidence = new File(['x'], 'comprobante.pdf', { type: 'application/pdf' })
    fireEvent.change(screen.getByLabelText(/Evidencias/), { target: { files: [evidence] } })
    fireEvent.click(screen.getByRole('button', { name: 'Registrar cantidad conciliada' }))
    await waitFor(() =>
      expect(openMock).toHaveBeenCalledWith({ groupId: 812, quantityKg: '470.000', reason: 'Comprobante del gestor', evidence: [evidence] })
    )
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/conciliations/c-11'))
  })

  test('una sola parte con la misma organización: lo explica', async () => {
    getGroupMock.mockResolvedValue({
      kind: 'group',
      group: groupDetail({
        mode: 'SINGLE_PARTY',
        receiving_organization: { id: 1, name: 'Transportes Andes' },
        permissions: { can_open: false, can_register_single_party: true },
      }),
    })
    render(<ConciliationGroupScreen groupId="812" />)
    expect(await screen.findByText(/la transportadora y la receptora son la misma organización/)).toBeInTheDocument()
  })

  test('una sola parte sin permiso para registrarla: solo consulta', async () => {
    getGroupMock.mockResolvedValue({
      kind: 'group',
      group: groupDetail({ mode: 'SINGLE_PARTY', permissions: { can_open: false, can_register_single_party: false } }),
    })
    render(<ConciliationGroupScreen groupId="812" />)
    expect(await screen.findByText(/la registra un usuario con permiso de conciliación de la transportadora/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Registrar cantidad conciliada' })).not.toBeInTheDocument()
  })
})
