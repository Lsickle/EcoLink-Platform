import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, NotFoundError } from 'app/lib/api-client'
import { TreatmentExecutionScreen } from './TreatmentExecutionScreen'
import { executionDetail, executionInput, groupedLot, page, pendingLine } from './treatmentTestFixtures'

const getMock = vi.fn()
const closuresMock = vi.fn()
const updateMock = vi.fn()
const finalizeMock = vi.fn()
const cancelMock = vi.fn()
const uploadMock = vi.fn()
const deleteMock = vi.fn()
const downloadMock = vi.fn()
const pendingMock = vi.fn()
vi.mock('app/features/admin/treatmentExecutionsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/treatmentExecutionsApi')>()
  return {
    ...actual,
    getTreatmentExecution: (...args: unknown[]) => getMock(...args),
    listLotBalanceClosures: (...args: unknown[]) => closuresMock(...args),
    updateTreatmentExecution: (...args: unknown[]) => updateMock(...args),
    finalizeTreatmentExecution: (...args: unknown[]) => finalizeMock(...args),
    cancelTreatmentExecution: (...args: unknown[]) => cancelMock(...args),
    uploadTreatmentEvidence: (...args: unknown[]) => uploadMock(...args),
    deleteTreatmentEvidence: (...args: unknown[]) => deleteMock(...args),
    downloadTreatmentEvidence: (...args: unknown[]) => downloadMock(...args),
    listTreatmentPending: (...args: unknown[]) => pendingMock(...args),
  }
})

const useRequireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({ useRequireAuth: (...args: unknown[]) => useRequireAuthMock(...args) }))

vi.mock('../certificates/certificateFormat', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../certificates/certificateFormat')>()
  return { ...actual, todayInBogota: () => '2026-11-27' }
})

const MOCKS = [getMock, updateMock, finalizeMock, cancelMock, uploadMock, deleteMock, downloadMock, pendingMock]

async function renderScreen() {
  render(<TreatmentExecutionScreen uuid="trt-1" />)
  await screen.findByRole('heading', { name: 'TRT-2026-000001' })
}

function quantityInput(waste: string): HTMLElement {
  return screen.getByRole('textbox', { name: `Cantidad tratada — ${waste}` })
}

async function chooseOption(combobox: HTMLElement, optionName: string) {
  fireEvent.click(combobox)
  const listbox = await screen.findByRole('listbox')
  const option = within(listbox).getByRole('option', { name: optionName })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

// Spec 025 (T013, US2 escenarios 1–5, US4 escenario 2, FR-003–FR-010, FR-015; contracts §4–§8).
describe('TreatmentExecutionScreen', () => {
  beforeEach(() => {
    for (const mock of MOCKS) mock.mockReset()
    getMock.mockResolvedValue(executionDetail())
    useRequireAuthMock.mockReset().mockReturnValue({ isAuthorized: true, user: { id: 1 }, isLoading: false })
  })

  test('spec 025 FR-015 cabecera: código, estado, sede, tratamiento, responsable y fechas; historial', async () => {
    await renderScreen()
    expect(useRequireAuthMock).toHaveBeenCalledWith('treatments.executions.read')
    expect(getMock).toHaveBeenCalledWith('trt-1')
    const header = screen.getByRole('region', { name: 'TRT-2026-000001' })
    expect(within(header).getByText('En proceso')).toBeInTheDocument()
    expect(within(header).getByText('Planta Mosquera')).toBeInTheDocument()
    expect(within(header).getByText('Incineración')).toBeInTheDocument()
    expect(within(header).getByText('Ana Ruiz')).toBeInTheDocument()
    const history = screen.getByRole('list', { name: 'Historial de estados' })
    expect(history).toHaveTextContent('En proceso')
    expect(history).toHaveTextContent('Ana Ruiz')
  })

  test('spec 025 FR-004/FR-005 residuos con distribuido, saldo y cantidad editable validada contra el saldo', async () => {
    await renderScreen()
    const table = screen.getByRole('table', { name: 'Residuos del tratamiento' })
    const headers = within(table).getAllByRole('columnheader').map((cell) => cell.textContent)
    expect(headers).toEqual(['Residuo', 'Generador', 'Solicitud', 'Tope', 'Distribuido', 'Saldo', 'Cantidad tratada (kg)', 'Acciones'])
    const row = within(table).getByText('Aceite usado').closest('tr')!
    expect(within(row).getAllByText('1.000 kg')).toHaveLength(3)
    expect(within(row).getByRole('link', { name: 'SOL-2026-0042' })).toHaveAttribute('href', '/admin/service-requests/42')
    expect(quantityInput('Aceite usado')).toHaveValue('800')

    fireEvent.change(quantityInput('Aceite usado'), { target: { value: '1.200' } })
    expect(quantityInput('Aceite usado')).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('Supera el saldo disponible del residuo.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeDisabled()

    fireEvent.change(quantityInput('Aceite usado'), { target: { value: '1000' } })
    expect(screen.queryByText('Supera el saldo disponible del residuo.')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeEnabled()
  })

  test('spec 025 FR-004 §5 Guardar manda fechas, método, observaciones, cantidades y outputs con expected_version', async () => {
    updateMock.mockResolvedValue(executionDetail({ version: 3 }))
    await renderScreen()
    expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeDisabled()
    fireEvent.change(screen.getByLabelText('Fecha de inicio'), { target: { value: '2026-11-22' } })
    fireEvent.change(screen.getByLabelText('Método aplicado'), { target: { value: 'Incineración a 1.100 °C' } })
    fireEvent.change(screen.getByLabelText('Observaciones'), { target: { value: 'Sin novedad' } })
    fireEvent.change(quantityInput('Trapos contaminados'), { target: { value: '30' } })
    expect(screen.getByText('Hay cambios sin guardar.')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Agregar subproducto o residuo resultante' }))
    const outputs = screen.getByRole('table', { name: 'Subproductos y residuos resultantes' })
    await chooseOption(within(outputs).getByRole('combobox', { name: 'Tipo — fila 1' }), 'Residuo resultante')
    fireEvent.change(within(outputs).getByRole('textbox', { name: 'Descripción — fila 1' }), { target: { value: 'Cenizas' } })
    fireEvent.change(within(outputs).getByRole('textbox', { name: 'Cantidad — fila 1' }), { target: { value: '12,5' } })
    await chooseOption(within(outputs).getByRole('combobox', { name: 'Unidad — fila 1' }), 'KG — Kilogramo')
    fireEvent.change(within(outputs).getByRole('textbox', { name: 'Destino — fila 1' }), { target: { value: 'Celda de seguridad' } })

    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    await waitFor(() =>
      expect(updateMock).toHaveBeenCalledWith('trt-1', {
        expected_version: 2,
        started_on: '2026-11-22',
        method_applied: 'Incineración a 1.100 °C',
        observations: 'Sin novedad',
        inputs: [
          { lot_uuid: 'lot-11', quantity_kg: 800 },
          { lot_uuid: 'lot-12', quantity_kg: 30 },
        ],
        outputs: [{ kind: 'RESULTING_WASTE', description: 'Cenizas', quantity: 12.5, measurement_unit_id: 1, destination: 'Celda de seguridad' }],
      })
    )
    expect(await screen.findByText('Cambios guardados.')).toBeInTheDocument()
  })

  test('spec 025 FR-006 un subproducto incompleto impide guardar; se puede quitar la fila', async () => {
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Agregar subproducto o residuo resultante' }))
    expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeDisabled()
    expect(screen.getByText('Complete los subproductos: descripción, cantidad mayor que 0, unidad y destino.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Quitar fila 1' }))
    expect(screen.queryByRole('table', { name: 'Subproductos y residuos resultantes' })).not.toBeInTheDocument()
  })

  // Contrato final §4: `measurement_units` llega en el detalle (`symbol` = código del catálogo).
  test('spec 025 FR-006 las unidades salen de measurement_units del detalle', async () => {
    getMock.mockResolvedValue(executionDetail({ measurement_units: [{ id: 3, symbol: 'M3', name: 'Metro cúbico' }] }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Agregar subproducto o residuo resultante' }))
    fireEvent.click(screen.getByRole('combobox', { name: 'Unidad — fila 1' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['M3 — Metro cúbico'])
  })

  test('spec 028 §2 422 QUANTITY_EXCEEDS_BALANCE marca el lote (lot_uuid) con lo disponible del servidor', async () => {
    updateMock.mockRejectedValue(
      new ApiValidationError(
        'Supera el saldo.',
        { 'inputs.1.quantity_kg': ['Supera el saldo.'] },
        { code: 'QUANTITY_EXCEEDS_BALANCE', lot_uuid: 'lot-12', available_kg: '20.000', balance_kg: '20.000' }
      )
    )
    await renderScreen()
    fireEvent.change(quantityInput('Trapos contaminados'), { target: { value: '25' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    expect(await screen.findByText('Supera el saldo disponible (20 kg).')).toBeInTheDocument()
    expect(quantityInput('Trapos contaminados')).toHaveAttribute('aria-invalid', 'true')
  })

  test('spec 025 §5 422 por campo sin código queda junto al campo', async () => {
    updateMock.mockRejectedValue(new ApiValidationError('Inválido', { started_on: ['No puede ser una fecha futura.'] }))
    await renderScreen()
    fireEvent.change(screen.getByLabelText('Fecha de inicio'), { target: { value: '2026-11-20' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    expect(await screen.findByText('No puede ser una fecha futura.')).toBeInTheDocument()
    expect(screen.getByLabelText('Fecha de inicio')).toHaveAttribute('aria-invalid', 'true')
  })

  test('spec 025 §5 409 EXECUTION_CHANGED avisa y recarga', async () => {
    getMock.mockResolvedValueOnce(executionDetail()).mockResolvedValueOnce(executionDetail({ version: 5 }))
    updateMock.mockRejectedValue(new ConflictError('Cambió', { code: 'EXECUTION_CHANGED' }))
    await renderScreen()
    fireEvent.change(quantityInput('Trapos contaminados'), { target: { value: '5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    expect(await screen.findByText(/Otra persona cambió el tratamiento/)).toBeInTheDocument()
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
  })

  // Hallazgo del code review: la sede del tratamiento puede ser distinta de la
  // de recepción; se busca por sede elegible, solo con disponible, de a 100.
  test('spec 025 FR-003 agrega residuos pendientes compatibles (mismo tratamiento, sede elegible) y quita uno', async () => {
    pendingMock.mockResolvedValue(page([pendingLine({ lot_uuid: 'lot-11' }), pendingLine({ lot_uuid: 'lot-21', name: 'Filtros', waste: { id: 9, name: 'Filtros', code: null } })]))
    updateMock.mockResolvedValue(executionDetail({ version: 3 }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Agregar residuos pendientes' }))
    await waitFor(() =>
      expect(pendingMock).toHaveBeenCalledWith({ treatment_id: 7, eligible_branch_id: 4, available_only: true, per_page: 100, page: 1 })
    )
    const panel = await screen.findByRole('region', { name: 'Residuos pendientes compatibles' })
    expect(within(panel).queryByText('Aceite usado')).not.toBeInTheDocument()
    fireEvent.click(within(panel).getByRole('checkbox', { name: /Filtros/ }))
    fireEvent.click(within(panel).getByRole('button', { name: 'Agregar al tratamiento' }))
    await waitFor(() => expect(updateMock).toHaveBeenCalledWith('trt-1', { expected_version: 2, add_lot_uuids: ['lot-21'] }))

    fireEvent.click(await screen.findByRole('button', { name: 'Quitar Trapos contaminados' }))
    await waitFor(() => expect(updateMock).toHaveBeenLastCalledWith('trt-1', { expected_version: 3, remove_lot_uuids: ['lot-12'] }))
  })

  test('spec 025 FR-003 con más de una página, "Cargar más" trae la siguiente; sin disponible no se ofrecen', async () => {
    pendingMock
      .mockResolvedValueOnce(page([pendingLine({ lot_uuid: 'lot-21', name: 'Filtros', waste: { id: 9, name: 'Filtros', code: null } })], { current_page: 1, last_page: 2, per_page: 100, total: 3 }))
      .mockResolvedValueOnce(
        page(
          [
            pendingLine({ lot_uuid: 'lot-22', name: 'Envases', waste: { id: 10, name: 'Envases', code: null } }),
            pendingLine({ lot_uuid: 'lot-23', name: 'Comprometido', waste: { id: 11, name: 'Comprometido', code: null }, available_kg: '0.000' }),
          ],
          { current_page: 2, last_page: 2, per_page: 100, total: 3 }
        )
      )
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Agregar residuos pendientes' }))
    const panel = await screen.findByRole('region', { name: 'Residuos pendientes compatibles' })
    await within(panel).findByText(/Filtros/)
    fireEvent.click(within(panel).getByRole('button', { name: 'Cargar más' }))
    await waitFor(() => expect(pendingMock).toHaveBeenLastCalledWith({ treatment_id: 7, eligible_branch_id: 4, available_only: true, per_page: 100, page: 2 }))
    expect(await within(panel).findByText(/Envases/)).toBeInTheDocument()
    expect(within(panel).getByText(/Filtros/)).toBeInTheDocument()
    expect(within(panel).queryByText(/Comprometido/)).not.toBeInTheDocument()
    expect(within(panel).queryByRole('button', { name: 'Cargar más' })).not.toBeInTheDocument()
  })

  // Spec 028 (T019, FR-002, FR-004, SC-005, contracts §2): entradas por lote.
  test('spec 028 FR-002 un agrupado entra como un solo residuo: nombre, nº de generadores y residuos, "Sin distribución", sin solicitud', async () => {
    getMock.mockResolvedValue(
      executionDetail({
        inputs: [
          executionInput({
            lot_uuid: 'lot-g1',
            kind: 'GROUPED',
            name: 'Agrupado Incineración · MDE-2026-000001',
            generator: null,
            service_request: null,
            waste: null,
            generators_count: 3,
            wastes_count: 5,
            cap_kg: '1545.000',
            distributed_kg: null,
            distribution: 'PENDING',
            balance_kg: '1045.000',
            quantity_kg: '100.000',
          }),
        ],
      })
    )
    await renderScreen()
    const table = screen.getByRole('table', { name: 'Residuos del tratamiento' })
    const row = within(table).getByText('Agrupado Incineración · MDE-2026-000001').closest('tr')!
    expect(within(row).getByText('Agrupado')).toBeInTheDocument()
    expect(within(row).getByText('3 generadores')).toBeInTheDocument()
    expect(within(row).getByText('5 residuos')).toBeInTheDocument()
    expect(within(row).getByText('Sin distribución')).toBeInTheDocument()
    expect(within(row).getByText('1.545 kg')).toBeInTheDocument()
    expect(within(row).queryByRole('link')).not.toBeInTheDocument()
    expect(quantityInput('Agrupado Incineración · MDE-2026-000001')).toHaveValue('100')
  })

  test('spec 028 FR-004 "Agregar residuos pendientes" ofrece agrupados por su nombre y los agrega por lot_uuid', async () => {
    pendingMock.mockResolvedValue(page([groupedLot()]))
    updateMock.mockResolvedValue(executionDetail({ version: 3 }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Agregar residuos pendientes' }))
    const panel = await screen.findByRole('region', { name: 'Residuos pendientes compatibles' })
    fireEvent.click(await within(panel).findByRole('checkbox', { name: /Agrupado Incineración · MDE-2026-000001 \(3 generadores\) · saldo 1\.045 kg/ }))
    fireEvent.click(within(panel).getByRole('button', { name: 'Agregar al tratamiento' }))
    await waitFor(() => expect(updateMock).toHaveBeenCalledWith('trt-1', { expected_version: 2, add_lot_uuids: ['lot-g1'] }))
  })

  test('spec 028 Clarification 22 una entrada con saldo cerrado ofrece ver sus cierres', async () => {
    closuresMock.mockResolvedValue([])
    getMock.mockResolvedValue(
      executionDetail({ status: { code: 'FINALIZED', name: 'Finalizado' }, inputs: [executionInput({ closed_kg: '45.000', quantity_kg: '800.000' })] })
    )
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Ver cierres de saldo de Aceite usado' }))
    expect(await screen.findByText('Este residuo no tiene cierres de saldo.')).toBeInTheDocument()
    expect(closuresMock).toHaveBeenCalledWith('lot-11')
  })

  test('agregar y quitar residuos esperan a que se guarden los cambios', async () => {
    await renderScreen()
    fireEvent.change(quantityInput('Trapos contaminados'), { target: { value: '5' } })
    expect(screen.getByRole('button', { name: 'Agregar residuos pendientes' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Quitar Trapos contaminados' })).toBeDisabled()
  })

  test('spec 025 FR-007 §6 sube evidencias PDF/JPG/PNG ≤ 10 MB y las borra en proceso; aviso si es obligatoria', async () => {
    const withEvidence = executionDetail({ version: 3, evidences: [{ uuid: 'f-1', name: 'acta.pdf', size: 2048, mime_type: 'application/pdf', uploaded_at: '2026-11-26T15:00:00Z' }] })
    getMock.mockResolvedValue(executionDetail({ requires_evidence: true }))
    // §6: subir responde 201 y borrar 200, ambos con el detalle.
    uploadMock.mockResolvedValue(withEvidence)
    deleteMock.mockResolvedValue(executionDetail({ version: 4 }))
    await renderScreen()
    const section = screen.getByRole('region', { name: 'Evidencias' })
    expect(within(section).getByText('Este tratamiento exige al menos una evidencia para finalizar.')).toBeInTheDocument()

    const input = within(section).getByLabelText('Subir evidencia')
    fireEvent.change(input, { target: { files: [new File(['x'], 'nota.txt', { type: 'text/plain' })] } })
    expect(within(section).getByRole('alert')).toHaveTextContent('La evidencia debe ser un PDF o una imagen JPG o PNG.')
    const big = new File(['x'], 'grande.pdf', { type: 'application/pdf' })
    Object.defineProperty(big, 'size', { value: 11 * 1024 * 1024 })
    fireEvent.change(input, { target: { files: [big] } })
    expect(within(section).getByRole('alert')).toHaveTextContent('La evidencia supera el tamaño máximo de 10 MB.')
    expect(uploadMock).not.toHaveBeenCalled()

    const pdf = new File(['%PDF'], 'acta.pdf', { type: 'application/pdf' })
    fireEvent.change(input, { target: { files: [pdf] } })
    await waitFor(() => expect(uploadMock).toHaveBeenCalledWith('trt-1', pdf))
    expect(await within(section).findByText('acta.pdf')).toBeInTheDocument()
    expect(within(section).getByText(/^2 KB · /)).toBeInTheDocument()

    fireEvent.click(within(section).getByRole('button', { name: 'Borrar acta.pdf' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Borrar' }))
    await waitFor(() => expect(deleteMock).toHaveBeenCalledWith('trt-1', 'f-1'))
    expect(await within(section).findByText('No hay evidencias adjuntas.')).toBeInTheDocument()
    expect(getMock).toHaveBeenCalledTimes(1)
  })

  test('spec 025 §6 subir una evidencia no descarta lo que se está editando', async () => {
    uploadMock.mockResolvedValue(executionDetail({ version: 3, evidences: [{ uuid: 'f-1', name: 'acta.pdf', size: 10, uploaded_at: '2026-11-26T15:00:00Z' }] }))
    await renderScreen()
    fireEvent.change(quantityInput('Trapos contaminados'), { target: { value: '5' } })
    fireEvent.change(screen.getByLabelText('Subir evidencia'), { target: { files: [new File(['%PDF'], 'acta.pdf', { type: 'application/pdf' })] } })
    expect(await screen.findByText('acta.pdf')).toBeInTheDocument()
    expect(quantityInput('Trapos contaminados')).toHaveValue('5')
  })

  test('spec 025 §6 "Descargar" baja la evidencia con su nombre', async () => {
    getMock.mockResolvedValue(executionDetail({ evidences: [{ uuid: 'f-1', name: 'acta.pdf', size: 10, uploaded_at: '2026-11-26T15:00:00Z' }] }))
    downloadMock.mockResolvedValue({ blob: new Blob(['%PDF']), filename: 'acta.pdf' })
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }))
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Descargar acta.pdf' }))
    await waitFor(() => expect(downloadMock).toHaveBeenCalledWith('trt-1', expect.objectContaining({ uuid: 'f-1' })))
    await waitFor(() => expect(click).toHaveBeenCalled())
    click.mockRestore()
    vi.unstubAllGlobals()
  })

  test('spec 025 FR-009 §7 Finalizar pide la fecha de fin y confirma que ya no se podrá modificar', async () => {
    getMock.mockResolvedValue(
      executionDetail({ inputs: executionDetail().inputs.map((input) => ({ ...input, quantity_kg: '10.000' })) })
    )
    finalizeMock.mockResolvedValue(executionDetail({ status: { code: 'FINALIZED', name: 'Finalizado' }, finished_on: '2026-11-26', version: 3, permissions: { manage: true } }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Finalizar…' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Finalizar el tratamiento' })
    expect(dialog).toHaveTextContent('ya no se podrá modificar')
    const date = within(dialog).getByLabelText('Fecha de fin')
    expect(date).toHaveValue('2026-11-27')
    expect(date).toHaveAttribute('min', '2026-11-21')
    expect(date).toHaveAttribute('max', '2026-11-27')
    fireEvent.change(date, { target: { value: '2026-11-26' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Finalizar' }))
    await waitFor(() => expect(finalizeMock).toHaveBeenCalledWith('trt-1', { expected_version: 2, finished_on: '2026-11-26' }))
    expect(await screen.findByText('Tratamiento finalizado.')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Finalizar…' })).not.toBeInTheDocument()
  })

  test('spec 025 FR-007/FR-009 sin evidencia requerida o con cantidades en 0 el diálogo bloquea; el 422 EVIDENCE_REQUIRED se muestra', async () => {
    getMock.mockResolvedValue(executionDetail({ requires_evidence: true }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Finalizar…' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Finalizar el tratamiento' })
    expect(dialog).toHaveTextContent('Adjunte al menos una evidencia')
    expect(dialog).toHaveTextContent('Trapos contaminados no tiene cantidad tratada')
    expect(within(dialog).getByRole('button', { name: 'Finalizar' })).toBeDisabled()
  })

  test('spec 025 §7 el 422 INVALID_DATES del servidor queda en el diálogo', async () => {
    getMock.mockResolvedValue(executionDetail({ inputs: executionDetail().inputs.map((input) => ({ ...input, quantity_kg: '10.000' })) }))
    finalizeMock.mockRejectedValue(
      new ApiValidationError('Fechas', { finished_on: ['No puede ser anterior a la recepción en planta.'] }, { code: 'INVALID_DATES' })
    )
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Finalizar…' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Finalizar el tratamiento' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Finalizar' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('No puede ser anterior a la recepción en planta.')
  })

  // Revisión de seguridad (Clarification 14): habilitación no vigente en las fechas.
  test('spec 025 §7 422 TREATMENT_NOT_VALID_ON_DATES queda junto a la fecha de fin, con la vigencia', async () => {
    getMock.mockResolvedValue(executionDetail({ inputs: executionDetail().inputs.map((input) => ({ ...input, quantity_kg: '10.000' })) }))
    const message = 'La habilitación del tratamiento en la sede no está vigente en esas fechas (del 01/01/2026 al 30/06/2026).'
    finalizeMock.mockRejectedValue(new ApiValidationError('No vigente', { finished_on: [message] }, { code: 'TREATMENT_NOT_VALID_ON_DATES' }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Finalizar…' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Finalizar el tratamiento' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Finalizar' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent(message)
    const date = within(dialog).getByLabelText('Fecha de fin')
    expect(date).toHaveAttribute('aria-invalid', 'true')
    expect(date).toHaveAccessibleDescription(expect.stringContaining('del 01/01/2026 al 30/06/2026'))
  })

  test.each([
    ['EVIDENCE_LIMIT', 'Se alcanzó el límite de 20 evidencias o 100 MB por tratamiento, contando las quitadas.'],
    ['EVIDENCE_DAILY_QUOTA', 'Su organización alcanzó el máximo de 500 evidencias por día. Intente mañana.'],
  ])('spec 025 §6 422 %s: el mensaje del servidor queda en la sección de evidencias', async (code, message) => {
    uploadMock.mockRejectedValue(new ApiValidationError('Rechazado', { file: [message] }, { code }))
    await renderScreen()
    const section = screen.getByRole('region', { name: 'Evidencias' })
    fireEvent.change(within(section).getByLabelText('Subir evidencia'), { target: { files: [new File(['%PDF'], 'acta.pdf', { type: 'application/pdf' })] } })
    expect(await within(section).findByRole('alert')).toHaveTextContent(message)
  })

  test('Finalizar espera a que se guarden los cambios', async () => {
    await renderScreen()
    fireEvent.change(quantityInput('Trapos contaminados'), { target: { value: '5' } })
    expect(screen.getByRole('button', { name: 'Finalizar…' })).toBeDisabled()
    expect(screen.getByText('Guarde los cambios antes de finalizar.')).toBeInTheDocument()
  })

  test('spec 025 FR-008 §8 Anular exige motivo y deja el tratamiento en solo lectura con el motivo', async () => {
    cancelMock.mockResolvedValue(
      executionDetail({ status: { code: 'CANCELLED', name: 'Anulado' }, cancellation_reason: 'Registro duplicado', version: 3 })
    )
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Anular…' }))
    const dialog = await screen.findByRole('alertdialog', { name: 'Anular el tratamiento' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
    expect(within(dialog).getByText('Escriba el motivo de la anulación.')).toBeInTheDocument()
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: 'Registro duplicado' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
    await waitFor(() => expect(cancelMock).toHaveBeenCalledWith('trt-1', { expected_version: 2, reason: 'Registro duplicado' }))
    const note = await screen.findByRole('note', { name: 'Tratamiento anulado' })
    expect(note).toHaveTextContent('Registro duplicado')
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })

  test('spec 025 FR-008 finalizado: todo en solo lectura (sin subir ni borrar evidencias, sin acciones)', async () => {
    getMock.mockResolvedValue(
      executionDetail({
        status: { code: 'FINALIZED', name: 'Finalizado' },
        finished_on: '2026-11-26',
        observations: 'Sin novedad',
        outputs: [
          {
            id: 1,
            kind: 'SUBPRODUCT',
            description: 'Aceite recuperado',
            quantity: '40.000',
            measurement_unit_id: 2,
            measurement_unit: { id: 2, name: 'Litro', symbol: 'L' },
            destination: 'Venta',
          },
        ],
        evidences: [{ uuid: 'f-1', name: 'acta.pdf', size: 2048, uploaded_at: '2026-11-26T15:00:00Z' }],
      })
    )
    await renderScreen()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Finalizar|Anular|Guardar|Agregar|Quitar|Borrar/ })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Subir evidencia')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Descargar acta.pdf' })).toBeInTheDocument()
    expect(screen.getByText('Sin novedad')).toBeInTheDocument()
    expect(screen.getByText('800 kg')).toBeInTheDocument()
    const outputs = screen.getByRole('table', { name: 'Subproductos y residuos resultantes' })
    expect(within(outputs).getByText('Subproducto')).toBeInTheDocument()
    expect(within(outputs).getByText('Aceite recuperado')).toBeInTheDocument()
    expect(within(outputs).getByText('40 L')).toBeInTheDocument()
    expect(within(outputs).getByText('Venta')).toBeInTheDocument()
    expect(screen.getByText('acta.pdf')).toBeInTheDocument()
  })

  // Clarification 10: el staff de EcoLink recibe `permissions` en false.
  test('spec 025 staff: el tratamiento en proceso va en solo lectura, con descarga de evidencias', async () => {
    useRequireAuthMock.mockReturnValue({ isAuthorized: true, user: { id: 1, is_platform_staff: true }, isLoading: false })
    getMock.mockResolvedValue(
      executionDetail({
        permissions: { manage: false, finalize: false, cancel: false },
        evidences: [{ uuid: 'f-1', name: 'acta.pdf', size: 10, uploaded_at: '2026-11-26T15:00:00Z' }],
      })
    )
    await renderScreen()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Finalizar|Anular|Guardar|Agregar|Quitar|Borrar/ })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Subir evidencia')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Descargar acta.pdf' })).toBeInTheDocument()
  })

  test('spec 025 §4 "Finalizar" y "Anular" siguen a permissions.finalize y permissions.cancel', async () => {
    getMock.mockResolvedValue(executionDetail({ permissions: { manage: true, finalize: false, cancel: false } }))
    await renderScreen()
    expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Finalizar…' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Anular…' })).not.toBeInTheDocument()
  })

  test('404: no encontrado', async () => {
    getMock.mockRejectedValue(new NotFoundError('No encontrado'))
    render(<TreatmentExecutionScreen uuid="trt-x" />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No se encontró el tratamiento o no tiene acceso a él.')
  })

  describe('spec 027 T021: almacenamiento', () => {
    const returns = [
      { space: { id: 5, name: 'Bodega A' }, quantity_kg: '200.000', quantity_l: null, to_unplaced: false },
      { space: { id: 6, name: 'Tanque' }, quantity_kg: '50.000', quantity_l: '45.000', to_unplaced: true },
    ]

    test('spec 027 FR-012a al anular se informa lo que regresó al almacenamiento', async () => {
      cancelMock.mockResolvedValue({
        ...executionDetail({ status: { code: 'CANCELLED', name: 'Anulado' }, cancellation_reason: 'Duplicado', version: 3 }),
        storage_returns: returns,
      })
      await renderScreen()
      fireEvent.click(screen.getByRole('button', { name: 'Anular…' }))
      const dialog = await screen.findByRole('alertdialog', { name: 'Anular el tratamiento' })
      fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: 'Duplicado' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
      expect(await screen.findByText('Tratamiento anulado. Regresó al almacenamiento: 200 kg a Bodega A; 50 kg a Por ubicar (no cabía en Tanque).')).toBeInTheDocument()
    })

    test('spec 027 FR-012a al bajar una cantidad se informa lo que regresó', async () => {
      updateMock.mockResolvedValue({ ...executionDetail({ version: 3 }), storage_returns: [returns[0]] })
      await renderScreen()
      fireEvent.change(quantityInput('Aceite usado'), { target: { value: '600' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
      expect(await screen.findByText('Cambios guardados. Regresó al almacenamiento: 200 kg a Bodega A.')).toBeInTheDocument()
    })

    test('spec 027 FR-011 con lots pide todos los residuos que crecen de una vez', async () => {
      updateMock
        .mockRejectedValueOnce(
          new ApiValidationError('x', { storage_sources: ['Indique.'] }, {
            code: 'STORAGE_SOURCES_REQUIRED',
            lot_uuid: 'lot-11',
            placements: [{ placement_uuid: 'p-1', space: { id: 5, name: 'Bodega A' }, quantity_kg: '150.000', quantity_l: null }],
            lots: [
              { lot_uuid: 'lot-11', placements: [{ placement_uuid: 'p-1', space: { id: 5, name: 'Bodega A' }, quantity_kg: '150.000', quantity_l: null }] },
              { lot_uuid: 'lot-12', placements: [{ placement_uuid: 'p-2', space: { id: 6, name: 'Patio' }, quantity_kg: '10.000', quantity_l: null }] },
            ],
          })
        )
        .mockResolvedValueOnce(executionDetail({ version: 3 }))
      await renderScreen()
      fireEvent.change(quantityInput('Aceite usado'), { target: { value: '900' } })
      fireEvent.change(quantityInput('Trapos contaminados'), { target: { value: '20' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      const dialog = await screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
      expect(within(dialog).getByLabelText('Sale de Bodega A (kg)')).toHaveValue('100')
      expect(within(dialog).getByLabelText('Sale de Patio (kg)')).toHaveValue('10')
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
      await waitFor(() => expect(updateMock).toHaveBeenCalledTimes(2))
      expect(updateMock.mock.calls[1][1].storage_sources).toEqual([
        { placement_uuid: 'p-1', quantity_kg: 100 },
        { placement_uuid: 'p-2', quantity_kg: 10 },
      ])
    })

    test('spec 027 FR-011 US6-1 al aumentar un residuo almacenado pide de qué espacio sale y reenvía con storage_sources', async () => {
      updateMock
        .mockRejectedValueOnce(
          new ApiValidationError('x', { storage_sources: ['Indique de qué espacio sale.'] }, {
            code: 'STORAGE_SOURCES_REQUIRED',
            lot_uuid: 'lot-11',
            placements: [{ placement_uuid: 'p-1', space: { id: 5, name: 'Bodega A' }, quantity_kg: '150.000', quantity_l: null }],
          })
        )
        .mockResolvedValueOnce(executionDetail({ version: 3 }))
      await renderScreen()
      fireEvent.change(quantityInput('Aceite usado'), { target: { value: '900' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      const dialog = await screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
      // Crece 100 kg (de 800 a 900): se precarga hasta 100.
      expect(within(dialog).getByLabelText('Sale de Bodega A (kg)')).toHaveValue('100')
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
      await waitFor(() => expect(updateMock).toHaveBeenCalledTimes(2))
      expect(updateMock.mock.calls[1][1]).toMatchObject({
        expected_version: 2,
        inputs: [
          { lot_uuid: 'lot-11', quantity_kg: 900 },
          { lot_uuid: 'lot-12', quantity_kg: null },
        ],
        storage_sources: [{ placement_uuid: 'p-1', quantity_kg: 100 }],
      })
      expect(await screen.findByText('Cambios guardados.')).toBeInTheDocument()
    })
  })

  describe('hallazgos del /code-review (spec 027)', () => {
    const required = () =>
      new ApiValidationError('x', { storage_sources: ['Indique.'] }, {
        code: 'STORAGE_SOURCES_REQUIRED',
        lot_uuid: 'lot-11',
        placements: [{ placement_uuid: 'p-1', space: { id: 5, name: 'Bodega A' }, quantity_kg: '150.000', quantity_l: null }],
      })

    async function openPrompt() {
      await renderScreen()
      fireEvent.change(quantityInput('Aceite usado'), { target: { value: '900' } })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
      return screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
    }

    test('un 422 al reintentar desde "¿De qué espacio sale?" se ve dentro del diálogo', async () => {
      updateMock
        .mockRejectedValueOnce(required())
        .mockRejectedValueOnce(new ApiValidationError('x', { storage_sources: ['En Bodega A solo hay 100 kg de ese residuo.'] }, { code: 'QUANTITY_EXCEEDS_STORED', stored_kg: '100.000' }))
      const dialog = await openPrompt()
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
      expect(await within(dialog).findByText('En Bodega A solo hay 100 kg de ese residuo.')).toBeInTheDocument()
    })

    test('un 409 al reintentar desde "¿De qué espacio sale?" se ve dentro del diálogo', async () => {
      updateMock.mockRejectedValueOnce(required()).mockRejectedValueOnce(new ConflictError('Cambió.', { code: 'EXECUTION_CHANGED' }))
      const dialog = await openPrompt()
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
      expect(await within(dialog).findByText(/Otra persona cambió el tratamiento/)).toBeInTheDocument()
    })
  })
})
