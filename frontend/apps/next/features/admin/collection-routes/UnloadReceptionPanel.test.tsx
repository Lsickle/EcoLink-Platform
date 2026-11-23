import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { UnloadReceptionPanel } from './UnloadReceptionPanel'
import { carrierGroup, carrierReception } from '../unload-receptions/receptionTestFixtures'

const fetchMock = vi.fn()
const declareMock = vi.fn()
const externalCloseMock = vi.fn()
const uploadMock = vi.fn()
const deleteFileMock = vi.fn()
const downloadFileMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchStopUnloadReception: (...args: unknown[]) => fetchMock(...args),
    declareUnloadReception: (...args: unknown[]) => declareMock(...args),
    externalCloseUnloadReception: (...args: unknown[]) => externalCloseMock(...args),
    uploadUnloadReceptionReceipt: (...args: unknown[]) => uploadMock(...args),
    deleteFile: (...args: unknown[]) => deleteFileMock(...args),
    downloadFile: (...args: unknown[]) => downloadFileMock(...args),
  }
})

function renderPanel(props: Partial<React.ComponentProps<typeof UnloadReceptionPanel>> = {}) {
  return render(<UnloadReceptionPanel routeId={9} stopId={31} {...props} />)
}

describe('UnloadReceptionPanel (spec 015, T031)', () => {
  beforeEach(() => {
    fetchMock.mockReset()
    declareMock.mockReset()
    externalCloseMock.mockReset()
    uploadMock.mockReset()
    deleteFileMock.mockReset()
  })
  afterEach(() => vi.clearAllMocks())

  test('US1: muestra los grupos con kg, residuos y generadores, y lo que sigue a bordo', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        still_on_board: [
          {
            treatment: { id: 4, name: 'Celda de seguridad' },
            gestor: { id: 8, name: 'Ecoentorno' },
            waste_count: 2,
            loaded_weight_kg: '85.000',
            missing_weight_count: 0,
            unload_stop_id: 40,
            reason: 'OTHER_PLANT',
          },
        ],
      }),
    })
    renderPanel()

    const group = await screen.findByRole('group', { name: 'Incineración · Veolia' })
    expect(within(group).getByText('12 residuos de 7 generadores')).toBeInTheDocument()
    expect(within(group).getByText('340 kg')).toBeInTheDocument()
    expect(fetchMock).toHaveBeenCalledWith(9, 31)

    const onBoard = screen.getByRole('region', { name: 'Sigue a bordo' })
    expect(within(onBoard).getByText(/Celda de seguridad · Ecoentorno/)).toBeInTheDocument()
    expect(within(onBoard).getByText(/Va a otro descargue del recorrido/)).toBeInTheDocument()
    expect(screen.getByText(/Para salir de este punto falta: declarar lo que se descarga/)).toBeInTheDocument()
  })

  test('FR-004: advierte el peso faltante y nombra los residuos sin peso', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        groups: [
          carrierGroup({
            missing_weight_count: 1,
            items_without_weight: [{ transport_schedule_item_id: 70, waste_name: 'Aceite usado', stop_sequence: 2 }],
          }),
        ],
      }),
    })
    renderPanel()
    const warning = await screen.findByRole('note', { name: 'Peso incompleto' })
    expect(warning).toHaveTextContent('1 residuo sin peso registrado')
    expect(warning).toHaveTextContent('Aceite usado (parada 2)')
  })

  test('declara el total por defecto', async () => {
    fetchMock.mockResolvedValue({ reception: carrierReception() })
    declareMock.mockResolvedValue({ reception: carrierReception({ status: 'DECLARED', version: 2, permissions: { can_declare: false, can_weigh: false, can_upload_receipt: false, can_close: false } }) })
    const onChanged = vi.fn()
    renderPanel({ onChanged })

    fireEvent.click(await screen.findByRole('button', { name: 'Declarar descargue' }))
    await waitFor(() => expect(declareMock).toHaveBeenCalled())
    expect(declareMock).toHaveBeenCalledWith(9, 31, { expectedVersion: 1, groups: [{ id: 11, declared_unload_kg: 340 }] })
    expect(await screen.findByText(/Para salir de este punto falta: que la planta registre el peso recibido/)).toBeInTheDocument()
    expect(onChanged).toHaveBeenCalled()
  })

  test('US4: el parcial exige motivo y no deja superar lo cargado', async () => {
    fetchMock.mockResolvedValue({ reception: carrierReception() })
    declareMock.mockResolvedValue({ reception: carrierReception({ status: 'DECLARED' }) })
    renderPanel()

    fireEvent.click(await screen.findByRole('checkbox', { name: 'Descargar solo una parte' }))
    const kg = screen.getByLabelText(/Kg a descargar/)
    fireEvent.change(kg, { target: { value: '400' } })
    fireEvent.click(screen.getByRole('button', { name: 'Declarar descargue' }))
    expect(await screen.findByText('No puede descargar más de lo cargado (340 kg).')).toBeInTheDocument()

    fireEvent.change(kg, { target: { value: '60' } })
    fireEvent.click(screen.getByRole('button', { name: 'Declarar descargue' }))
    expect(await screen.findByText('Escriba el motivo del descargue parcial.')).toBeInTheDocument()
    expect(declareMock).not.toHaveBeenCalled()

    const reason = screen.getByLabelText(/Motivo del descargue parcial/)
    expect(reason).toHaveAttribute('aria-required', 'true')
    fireEvent.change(reason, { target: { value: 'Tambor con fuga' } })
    fireEvent.click(screen.getByRole('button', { name: 'Declarar descargue' }))
    await waitFor(() =>
      expect(declareMock).toHaveBeenCalledWith(9, 31, {
        expectedVersion: 1,
        groups: [{ id: 11, declared_unload_kg: 60, partial_reason: 'Tambor con fuga' }],
      })
    )
  })

  test('422 con code: muestra el mensaje del servidor; 409 avisa y recarga', async () => {
    fetchMock.mockResolvedValue({ reception: carrierReception() })
    declareMock.mockRejectedValueOnce(
      new ApiValidationError('x', { groups: ['Falta declarar algún grupo.'] }, { code: 'GROUPS_MISSING', missing_group_ids: [12] })
    )
    renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Declarar descargue' }))
    expect(await screen.findByText('Falta declarar algún grupo.')).toBeInTheDocument()

    declareMock.mockRejectedValueOnce(new ConflictError('cambió', { current_version: 2 }))
    fireEvent.click(screen.getByRole('button', { name: 'Declarar descargue' }))
    expect(await screen.findByText(/La recepción cambió mientras la editaba/)).toBeInTheDocument()
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2))
  })

  test('RN-193: sin manifiestos de cargue firmados enlaza cada uno', async () => {
    fetchMock.mockRejectedValue(
      new ApiValidationError('x', { manifests: ['Faltan manifiestos firmados.'] }, {
        code: 'MANIFEST_NOT_SIGNED',
        missing_manifests: [
          { stop_id: 1, stop_sequence: 2, generator: 'Clínica Norte', branch: null, manifest_load_id: 44, manifest_number: 'MC-1', status: null },
        ],
      })
    )
    renderPanel()
    expect(await screen.findByText('Faltan manifiestos firmados.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'MC-1' })).toHaveAttribute('href', '/admin/manifest-loads/44')
  })

  test('PLATFORM pesado: muestra lo recibido, la conciliación y enlaza el manifiesto', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        status: 'WEIGHED',
        requires_conciliation: true,
        groups: [
          carrierGroup({
            declared_unload_kg: '340.000',
            received_weight_kg: '350.000',
            discrepancy_kg: '10.000',
            discrepancy_percentage: '2.94',
            tolerance_percent: '2.00',
            requires_conciliation: true,
          }),
        ],
        manifest_unload: { id: 3, manifest_number: 'MDE-2026-000001', status: { code: 'GENERATED', name: 'Generado' } },
        permissions: { can_declare: false, can_weigh: false, can_upload_receipt: false, can_close: false },
      }),
    })
    renderPanel()
    const group = await screen.findByRole('group', { name: 'Incineración · Veolia' })
    expect(within(group).getByText('350 kg')).toBeInTheDocument()
    expect(within(group).getByText(/\+10 kg/)).toBeInTheDocument()
    expect(within(group).getByText(/\+2,94 %/)).toBeInTheDocument()
    expect(within(group).getByText('Pendiente de conciliación')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'MDE-2026-000001' })).toHaveAttribute('href', '/admin/manifest-unloads/3')
    expect(screen.getByText('Generado')).toBeInTheDocument()
    expect(screen.getByText(/las firmas del manifiesto de descargue/)).toBeInTheDocument()
  })

  // Spec 019 (T032, FR-022, contracts §7): estado de conciliación del grupo con enlace.
  test('grupo con conciliación abierta: badge con enlace al detalle', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        status: 'CLOSED',
        requires_conciliation: true,
        groups: [
          carrierGroup({
            declared_unload_kg: '340.000',
            received_weight_kg: '350.000',
            discrepancy_kg: '10.000',
            discrepancy_percentage: '2.94',
            tolerance_percent: '2.00',
            requires_conciliation: true,
            conciliation: { status: 'OPEN', uuid: 'c-1', reference_number: 'CNC-2026-000001', agreed_quantity_kg: null },
          }),
        ],
        permissions: { can_declare: false, can_weigh: false, can_upload_receipt: false, can_close: false },
      }),
    })
    renderPanel()
    const group = await screen.findByRole('group', { name: 'Incineración · Veolia' })
    expect(within(group).getByRole('link', { name: 'Conciliación abierta' })).toHaveAttribute('href', '/admin/conciliations/c-1')
  })

  // H7: "Por conciliar" enlaza al grupo solo con `conciliations.read`.
  test.each([
    [true, true],
    [false, false],
  ])('grupo por conciliar (canReadConciliations=%s): enlace=%s', async (canReadConciliations, linked) => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        status: 'CLOSED',
        requires_conciliation: true,
        groups: [
          carrierGroup({
            declared_unload_kg: '340.000',
            received_weight_kg: '350.000',
            discrepancy_kg: '10.000',
            discrepancy_percentage: '2.94',
            tolerance_percent: '2.00',
            requires_conciliation: true,
            conciliation: { status: 'NONE', uuid: null, reference_number: null, agreed_quantity_kg: null },
          }),
        ],
        permissions: { can_declare: false, can_weigh: false, can_upload_receipt: false, can_close: false },
      }),
    })
    renderPanel({ canReadConciliations })
    const group = await screen.findByRole('group', { name: 'Incineración · Veolia' })
    expect(within(group).getByText('Por conciliar')).toBeInTheDocument()
    if (linked) {
      expect(within(group).getByRole('link', { name: 'Por conciliar' })).toHaveAttribute('href', `/admin/conciliations/groups/${carrierGroup().id}`)
    } else {
      expect(within(group).queryByRole('link', { name: 'Por conciliar' })).not.toBeInTheDocument()
    }
  })

  test('US3 EXTERNAL: sube comprobante, valida tipo y cierra con lo recibido', async () => {
    const declared = carrierReception({
      status: 'DECLARED',
      mode: 'EXTERNAL',
      version: 2,
      received_weight_declared_by: 'CARRIER',
      groups: [carrierGroup({ declared_unload_kg: '200.000', loaded_weight_kg: '200.000' })],
      permissions: { can_declare: false, can_weigh: false, can_upload_receipt: true, can_close: true },
    })
    fetchMock.mockResolvedValue({ reception: declared })
    uploadMock.mockResolvedValue({ file: { id: 90, original_filename: 'manifiesto-veolia.pdf' } })
    externalCloseMock.mockResolvedValue({ reception: { ...declared, status: 'CLOSED', permissions: { ...declared.permissions, can_close: false, can_upload_receipt: false } } })
    const onChanged = vi.fn()
    renderPanel({ onChanged })

    const input = await screen.findByLabelText(/Comprobante del gestor/)
    fireEvent.change(input, { target: { files: [new File(['x'], 'nota.txt', { type: 'text/plain' })] } })
    expect(await screen.findByText(/debe ser un PDF o una imagen/)).toBeInTheDocument()
    expect(uploadMock).not.toHaveBeenCalled()

    fireEvent.change(input, { target: { files: [new File(['%PDF'], 'manifiesto-veolia.pdf', { type: 'application/pdf' })] } })
    await waitFor(() => expect(uploadMock).toHaveBeenCalledWith(5, expect.any(File)))
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2))

    const received = screen.getByLabelText(/Kg recibidos según el comprobante · Incineración · Veolia/)
    fireEvent.change(received, { target: { value: '204' } })
    fireEvent.click(screen.getByRole('button', { name: 'Cerrar descargue' }))
    await waitFor(() =>
      expect(externalCloseMock).toHaveBeenCalledWith(9, 31, { expectedVersion: 2, groups: [{ id: 11, received_weight_kg: 204 }] })
    )
    expect(onChanged).toHaveBeenCalled()
    expect(await screen.findByText(/Descargue cerrado/)).toBeInTheDocument()
  })

  test('EXTERNAL: exige el peso recibido antes de cerrar', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        status: 'DECLARED',
        mode: 'EXTERNAL',
        groups: [carrierGroup({ declared_unload_kg: '340.000' })],
        receipts: [{ id: 90, original_filename: 'a.pdf', mime_type: 'application/pdf', file_size_bytes: 10, uploaded_at: null }],
        permissions: { can_declare: false, can_weigh: false, can_upload_receipt: true, can_close: true },
      }),
    })
    renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Cerrar descargue' }))
    expect(await screen.findByText('Escriba los kg recibidos de cada grupo.')).toBeInTheDocument()
    expect(externalCloseMock).not.toHaveBeenCalled()
    expect(screen.getByRole('button', { name: 'Descargar a.pdf' })).toBeInTheDocument()
  })

  test('EXTERNAL cerrado: dice que el peso lo declaró el transportador', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        status: 'CLOSED',
        mode: 'EXTERNAL',
        received_weight_declared_by: 'CARRIER',
        groups: [carrierGroup({ declared_unload_kg: '200.000', received_weight_kg: '204.000', discrepancy_kg: '4.000', discrepancy_percentage: '2.00', tolerance_percent: '3.00' })],
        permissions: { can_declare: false, can_weigh: false, can_upload_receipt: false, can_close: false },
      }),
    })
    renderPanel()
    expect(await screen.findByText(/Peso declarado por el transportador/)).toBeInTheDocument()
    expect(screen.getByText('Dentro de la tolerancia')).toBeInTheDocument()
  })
})

// T038b (I1): Chromium en es-CO descarta la coma de un `type="number"`
// ("2,5" → 25). Los kg van en texto con teclado decimal y `parseDecimalInput`.
describe('UnloadReceptionPanel: kg con coma decimal (T038b, I1)', () => {
  beforeEach(() => {
    fetchMock.mockReset()
    declareMock.mockReset()
    externalCloseMock.mockReset()
  })

  test('declarar una parte con "250,5" envía 250.5; texto inválido muestra error', async () => {
    fetchMock.mockResolvedValue({ reception: carrierReception() })
    declareMock.mockResolvedValue({ reception: carrierReception({ status: 'DECLARED' }) })
    renderPanel()

    fireEvent.click(await screen.findByRole('checkbox', { name: 'Descargar solo una parte' }))
    const kg = screen.getByLabelText(/Kg a descargar/)
    expect(kg).toHaveAttribute('type', 'text')
    expect(kg).toHaveAttribute('inputmode', 'decimal')
    expect(kg).toHaveAttribute('autocomplete', 'off')
    fireEvent.change(screen.getByLabelText(/Motivo del descargue parcial/), { target: { value: 'Tambor con fuga' } })

    fireEvent.change(kg, { target: { value: '25O' } })
    fireEvent.click(screen.getByRole('button', { name: 'Declarar descargue' }))
    expect(await screen.findByText('Escriba un número válido, por ejemplo 1250,5.')).toBeInTheDocument()
    expect(declareMock).not.toHaveBeenCalled()

    fireEvent.change(kg, { target: { value: '250,5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Declarar descargue' }))
    await waitFor(() =>
      expect(declareMock).toHaveBeenCalledWith(9, 31, {
        expectedVersion: 1,
        groups: [{ id: 11, declared_unload_kg: 250.5, partial_reason: 'Tambor con fuga' }],
      })
    )
  })

  test('EXTERNAL: "1250,5" recibidos se envían como 1250.5', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        status: 'DECLARED',
        version: 2,
        mode: 'EXTERNAL',
        groups: [carrierGroup({ declared_unload_kg: '340.000' })],
        receipts: [{ id: 90, original_filename: 'a.pdf', mime_type: 'application/pdf', file_size_bytes: 10, uploaded_at: null }],
        permissions: { can_declare: false, can_weigh: false, can_upload_receipt: true, can_close: true },
      }),
    })
    externalCloseMock.mockResolvedValue({ reception: carrierReception({ status: 'CLOSED', mode: 'EXTERNAL' }) })
    renderPanel()

    const received = await screen.findByLabelText(/Kg recibidos según el comprobante · Incineración · Veolia/)
    expect(received).toHaveAttribute('type', 'text')
    expect(received).toHaveAttribute('inputmode', 'decimal')
    fireEvent.change(received, { target: { value: 'abc' } })
    fireEvent.click(screen.getByRole('button', { name: 'Cerrar descargue' }))
    expect(await screen.findByText('Escriba un número válido, por ejemplo 1250,5.')).toBeInTheDocument()
    expect(externalCloseMock).not.toHaveBeenCalled()

    fireEvent.change(received, { target: { value: '1250,5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Cerrar descargue' }))
    await waitFor(() =>
      expect(externalCloseMock).toHaveBeenCalledWith(9, 31, { expectedVersion: 2, groups: [{ id: 11, received_weight_kg: 1250.5 }] })
    )
  })

  // T038b (M4): en un recorrido finalizado el panel es de consulta.
  test('readOnly: sin acciones ni aviso de salida, con el enlace al MDE', async () => {
    fetchMock.mockResolvedValue({
      reception: carrierReception({
        status: 'CLOSED',
        groups: [carrierGroup({ declared_unload_kg: '340.000', received_weight_kg: '338.000' })],
        manifest_unload: { id: 3, manifest_number: 'MDE-2026-000001', status: { code: 'SIGNED', name: 'Firmado' } },
        permissions: { can_declare: true, can_weigh: false, can_upload_receipt: true, can_close: true },
      }),
    })
    renderPanel({ readOnly: true })
    expect(await screen.findByRole('link', { name: 'MDE-2026-000001' })).toHaveAttribute('href', '/admin/manifest-unloads/3')
    expect(screen.queryByText(/Para salir de este punto/)).not.toBeInTheDocument()
    expect(screen.queryByText(/Ya puede registrar la salida/)).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/Comprobante del gestor/)).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Declarar descargue' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cerrar descargue' })).not.toBeInTheDocument()
  })
})
