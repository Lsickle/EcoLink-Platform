import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ConflictError, NotFoundError } from 'app/lib/api-client'
import { ConciliationDetailScreen } from './ConciliationDetailScreen'
import { conciliationDetail, proposal } from './conciliationTestFixtures'

const getMock = vi.fn()
const acceptMock = vi.fn()
const counterMock = vi.fn()

vi.mock('app/features/admin/conciliationApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/conciliationApi')>()
  return {
    ...actual,
    getConciliation: (...args: unknown[]) => getMock(...args),
    acceptConciliation: (...args: unknown[]) => acceptMock(...args),
    counterConciliation: (...args: unknown[]) => counterMock(...args),
  }
})

const downloadFileMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, downloadFile: (...args: unknown[]) => downloadFileMock(...args) }
})

const pushMock = vi.fn()
const requestMock = vi.fn()

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
}))

vi.mock('app/features/admin/weightDistributionApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/weightDistributionApi')>()
  return { ...actual, requestWeightDistribution: (...args: unknown[]) => requestMock(...args) }
})

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: { id: 1, is_platform_staff: false, permissions: ['conciliations.read'] }, isLoading: false }),
}))

const withHistory = conciliationDetail({
  awaiting_organization: { id: 1, name: 'Transportes Andes' },
  proposals: [
    proposal({
      status: 'REJECTED',
      responded_by: { user: 'Luis G.', organization: { id: 20, name: 'Veolia' } },
      responded_at: '2026-11-15T16:00:00Z',
      evidence: [{ id: 991, original_filename: 'acta.pdf', mime_type: 'application/pdf', size_bytes: 12345 }],
    }),
    proposal({
      uuid: 'p-2',
      sequence: 2,
      quantity_kg: '470.000',
      reason: 'Báscula de la planta',
      proposed_by: { user: 'Luis G.', organization: { id: 20, name: 'Veolia' } },
      created_at: '2026-11-15T16:00:00Z',
    }),
  ],
})

const agreed = conciliationDetail({
  status: 'AGREED',
  status_name: 'Acordada',
  awaiting_organization: null,
  agreed_quantity_kg: '470.000',
  agreed_at: '2026-11-15T17:00:00Z',
  agreed_by: { user: 'Ana P.', organization: { id: 1, name: 'Transportes Andes' } },
  proposals: [withHistory.proposals[0]!, { ...withHistory.proposals[1]!, status: 'ACCEPTED' }],
  permissions: { can_accept: false, can_counter: false },
})

// Spec 019 (T020, US1 escenarios 2–4, FR-006–FR-008, FR-019, FR-021).
describe('ConciliationDetailScreen (spec 019, T020)', () => {
  beforeEach(() => {
    getMock.mockReset()
    acceptMock.mockReset()
    counterMock.mockReset()
    downloadFileMock.mockReset()
    downloadFileMock.mockResolvedValue(undefined)
  })

  test('encabezado: referencia, estado, recorrido, sede, grupo, organizaciones y turno', async () => {
    getMock.mockResolvedValue(withHistory)
    render(<ConciliationDetailScreen uuid="c-1" />)
    expect(await screen.findByText('CNC-2026-000001')).toBeInTheDocument()
    expect(getMock).toHaveBeenCalledWith('c-1')
    expect(screen.getByText('Abierta')).toBeInTheDocument()
    expect(screen.getByText('REC-2026-0007')).toBeInTheDocument()
    expect(screen.getByText('Planta Norte')).toBeInTheDocument()
    expect(screen.getByText('Incineración · Veolia')).toBeInTheDocument()
    expect(screen.getByText('MDE-2026-000004')).toBeInTheDocument()
    expect(screen.getByText('Esperando respuesta de Transportes Andes')).toBeInTheDocument()
    expect(within(screen.getByRole('table', { name: 'Comparativo de pesos' })).getByText('470 kg')).toBeInTheDocument()
  })

  test('propuestas en orden con cantidad, motivo, organización, usuario, estado y evidencias', async () => {
    getMock.mockResolvedValue(withHistory)
    render(<ConciliationDetailScreen uuid="c-1" />)
    const table = await screen.findByRole('table', { name: 'Propuestas' })
    const rows = within(table).getAllByRole('row').slice(1)
    expect(rows).toHaveLength(2)
    expect(within(rows[0]!).getByText('480 kg')).toBeInTheDocument()
    expect(within(rows[0]!).getByText('Pesaje de la báscula de salida')).toBeInTheDocument()
    expect(within(rows[0]!).getByText('Rechazada')).toBeInTheDocument()
    expect(within(rows[0]!).getByRole('button', { name: 'Descargar acta.pdf' })).toHaveTextContent('acta.pdf')
    expect(within(rows[0]!).getByText(/Ana P\./)).toBeInTheDocument()
    expect(within(rows[1]!).getByText('470 kg')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Pendiente')).toBeInTheDocument()
    expect(within(rows[1]!).getByText(/Veolia/)).toBeInTheDocument()
  })

  test('sin permisos no hay acciones; acordada muestra la cantidad acordada', async () => {
    getMock.mockResolvedValue(agreed)
    render(<ConciliationDetailScreen uuid="c-1" />)
    expect(await screen.findByText('Acordada')).toBeInTheDocument()
    expect(screen.getByText('Cantidad acordada')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Aceptar' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Rechazar y contraproponer' })).not.toBeInTheDocument()
  })

  test('Aceptar pide confirmación y acepta la propuesta pendiente', async () => {
    getMock.mockResolvedValue(withHistory)
    acceptMock.mockResolvedValue(agreed)
    render(<ConciliationDetailScreen uuid="c-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(dialog).toHaveTextContent('470 kg')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Aceptar 470 kg' }))
    await waitFor(() => expect(acceptMock).toHaveBeenCalledWith('c-1', { proposalUuid: 'p-2' }))
    expect(await screen.findByText('Acordada')).toBeInTheDocument()
  })

  test('Rechazar y contraproponer abre el formulario y envía la contrapropuesta', async () => {
    getMock.mockResolvedValue(withHistory)
    counterMock.mockResolvedValue({ conciliation: { ...withHistory, permissions: { can_accept: false, can_counter: false } }, warnings: [] })
    render(<ConciliationDetailScreen uuid="c-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Rechazar y contraproponer' }))
    expect(screen.getByText(/Rechaza la propuesta de Veolia \(470 kg\)/)).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Cantidad conciliada (kg)'), { target: { value: '475' } })
    fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'Promedio' } })
    fireEvent.click(screen.getByRole('button', { name: 'Rechazar y contraproponer' }))
    await waitFor(() =>
      expect(counterMock).toHaveBeenCalledWith('c-1', { proposalUuid: 'p-2', quantityKg: '475.000', reason: 'Promedio', evidence: [] })
    )
    await waitFor(() => expect(screen.queryByLabelText('Motivo')).not.toBeInTheDocument())
  })

  test('409 CONCILIATION_CHANGED: avisa y recarga', async () => {
    getMock.mockResolvedValueOnce(withHistory).mockResolvedValueOnce(agreed)
    acceptMock.mockRejectedValue(new ConflictError('Cambió', { code: 'CONCILIATION_CHANGED', message: 'Cambió' }))
    render(<ConciliationDetailScreen uuid="c-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Aceptar' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Aceptar 470 kg' }))
    expect(await screen.findByText(/La conciliación cambió mientras la revisaba/)).toBeInTheDocument()
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
    expect(await screen.findByText('Acordada')).toBeInTheDocument()
  })

  test('404: conciliación inexistente o no visible', async () => {
    getMock.mockRejectedValue(new NotFoundError('No encontrado'))
    render(<ConciliationDetailScreen uuid="nope" />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No se encontró la conciliación o no tiene acceso a ella.')
  })

  // Spec 019 (T032, US4, FR-017, FR-018, FR-021).
  test('descarga cada evidencia con el endpoint de archivos', async () => {
    getMock.mockResolvedValue(withHistory)
    render(<ConciliationDetailScreen uuid="c-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Descargar acta.pdf' }))
    await waitFor(() => expect(downloadFileMock).toHaveBeenCalledWith(991, 'acta.pdf'))
  })

  test('si la descarga falla muestra el error', async () => {
    getMock.mockResolvedValue(withHistory)
    downloadFileMock.mockRejectedValue(new Error('No tiene acceso al archivo.'))
    render(<ConciliationDetailScreen uuid="c-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Descargar acta.pdf' }))
    expect(await screen.findByText('No tiene acceso al archivo.')).toBeInTheDocument()
  })

  test('línea de tiempo: tipo, usuario, organización, fecha y cantidad, en orden', async () => {
    getMock.mockResolvedValue({
      ...agreed,
      timeline: [
        { type: 'OPENED', at: '2026-11-15T14:00:00Z', user: 'Ana P.', organization: 'Transportes Andes', quantity_kg: '480.000' },
        { type: 'COUNTERED', at: '2026-11-15T16:00:00Z', user: 'Luis G.', organization: 'Veolia', quantity_kg: '470.000' },
        { type: 'AGREED', at: '2026-11-15T17:00:00Z', user: 'Ana P.', organization: 'Transportes Andes', quantity_kg: '470.000' },
      ],
    })
    render(<ConciliationDetailScreen uuid="c-1" />)
    const timeline = await screen.findByRole('list', { name: 'Línea de tiempo' })
    const items = within(timeline).getAllByRole('listitem')
    expect(items).toHaveLength(3)
    expect(items[0]).toHaveTextContent('Abierta')
    expect(items[0]).toHaveTextContent('Ana P. (Transportes Andes)')
    expect(items[0]).toHaveTextContent('480 kg')
    expect(items[0]).toHaveTextContent('15/11/2026, 09:00')
    expect(items[1]).toHaveTextContent('Contrapropuesta')
    expect(items[1]).toHaveTextContent('Luis G. (Veolia)')
    expect(items[2]).toHaveTextContent('Acordada')
    expect(items[2]).toHaveTextContent('470 kg')
  })

  test('una sola parte: marca visible y evento propio en la línea de tiempo', async () => {
    getMock.mockResolvedValue({
      ...agreed,
      mode: 'SINGLE_PARTY',
      timeline: [
        { type: 'SINGLE_PARTY_AGREED', at: '2026-11-15T17:00:00Z', user: 'Ana P.', organization: 'Transportes Andes', quantity_kg: '470.000' },
      ],
    })
    render(<ConciliationDetailScreen uuid="c-1" />)
    expect(await screen.findByText('Una sola parte')).toBeInTheDocument()
    expect(screen.getByText(/Conciliación registrada por una sola parte/)).toBeInTheDocument()
    const timeline = screen.getByRole('list', { name: 'Línea de tiempo' })
    expect(within(timeline).getByRole('listitem')).toHaveTextContent('Conciliación de una sola parte')
  })

  test('sin eventos: lo indica', async () => {
    getMock.mockResolvedValue(withHistory)
    render(<ConciliationDetailScreen uuid="c-1" />)
    expect(await screen.findByText('Todavía no hay eventos registrados.')).toBeInTheDocument()
  })

  // Spec 020 (T045, FR-023, FR-024, contracts §7): distribución del descargue de la conciliación.
  describe('distribución de pesos (spec 020, T045)', () => {
    test('acordada con distribución automática: "Automática" con enlace', async () => {
      getMock.mockResolvedValue({ ...agreed, weight_distribution: { status: 'CONFIRMED', mode: 'AUTOMATIC', uuid: 'wd-9', can_request: false } })
      render(<ConciliationDetailScreen uuid="c-1" />)
      expect(await screen.findByText('Distribución de pesos')).toBeInTheDocument()
      expect(screen.getByRole('link', { name: 'Automática' })).toHaveAttribute('href', '/admin/weight-distributions/wd-9')
    })

    test('sin preparar con can_request: "Solicitar distribución" con el uuid del descargue', async () => {
      requestMock.mockResolvedValue({ uuid: 'wd-new' })
      getMock.mockResolvedValue({ ...agreed, weight_distribution: { status: 'NOT_PREPARED', mode: 'SUBGESTOR', uuid: null, can_request: true } })
      render(<ConciliationDetailScreen uuid="c-1" />)
      fireEvent.click(await screen.findByRole('button', { name: 'Solicitar distribución' }))
      await waitFor(() => expect(requestMock).toHaveBeenCalledWith(agreed.reception.uuid))
      await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/weight-distributions/wd-new'))
    })

    test('weight_distribution null (descargue sin cerrar) no rompe la pantalla ni se muestra', async () => {
      getMock.mockResolvedValue({ ...agreed, weight_distribution: null })
      render(<ConciliationDetailScreen uuid="c-1" />)
      await screen.findByText('Línea de tiempo')
      expect(screen.queryByText('Distribución de pesos')).not.toBeInTheDocument()
    })

    test('sin el campo no se muestra', async () => {
      getMock.mockResolvedValue(agreed)
      render(<ConciliationDetailScreen uuid="c-1" />)
      await screen.findByText('Línea de tiempo')
      expect(screen.queryByText('Distribución de pesos')).not.toBeInTheDocument()
    })
  })
})
