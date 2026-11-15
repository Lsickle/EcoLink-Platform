import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { StopExecutionDialog } from './StopExecutionDialog'
import type { EditorPickupStop } from './useCollectionRouteEditor'

const collectMock = vi.fn()
const notCollectedMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    collectCollectionRouteStop: (...args: unknown[]) => collectMock(...args),
    notCollectedCollectionRouteStop: (...args: unknown[]) => notCollectedMock(...args),
  }
})

const stop: EditorPickupStop = {
  key: 'pickup-3301',
  stop_type: 'PICKUP',
  stop_id: 901,
  transport_schedule_id: 3301,
  service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: false },
  gestor_organization_id: null,
  generator: { id: 77, legal_name: 'Clínica Norte' },
  branch: null,
  pickup_window_start: null,
  pickup_window_end: null,
  leg_km: null,
  execution_status: 'PENDING',
  not_collected_reason: null,
  items: [
    { transport_schedule_item_id: 7001, waste_service_request_item_id: 3001, waste: { id: 9, name: 'Biosanitarios', code: null }, scheduled_quantity: 120, container_quantity: null, measurement_unit: { code: 'KG' }, estimated_weight_kg: 120, estimated_volume_m3: null, actual_quantity: null, actual_weight_kg: null, actual_volume_m3: null },
    { transport_schedule_item_id: 7002, waste_service_request_item_id: 3002, waste: { id: 10, name: 'Cortopunzantes', code: null }, scheduled_quantity: 5, container_quantity: null, measurement_unit: { code: 'LT' }, estimated_weight_kg: null, estimated_volume_m3: 0.005, actual_quantity: null, actual_weight_kg: null, actual_volume_m3: null },
  ],
}

describe('StopExecutionDialog (US6, FR-028)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('Recogido propone la cantidad estimada y envía la real de cada residuo', async () => {
    const onDone = vi.fn()
    collectMock.mockResolvedValue({ collection_route: { id: 51 } })
    render(<StopExecutionDialog mode="collect" routeId={51} version={6} stop={stop} onClose={vi.fn()} onDone={onDone} />)

    const biosanitarios = screen.getByLabelText('Cantidad real de Biosanitarios (KG)')
    expect(biosanitarios).toHaveValue('120')
    expect(screen.getByLabelText('Cantidad real de Cortopunzantes (LT)')).toHaveValue('5')
    fireEvent.change(biosanitarios, { target: { value: '115' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar recogido' }))

    await waitFor(() =>
      expect(collectMock).toHaveBeenCalledWith(51, 901, {
        expectedVersion: 6,
        items: [
          { transport_schedule_item_id: 7001, actual_quantity: 115 },
          { transport_schedule_item_id: 7002, actual_quantity: 5 },
        ],
      })
    )
    expect(onDone).toHaveBeenCalled()
  })

  test('no admite cantidades negativas', async () => {
    render(<StopExecutionDialog mode="collect" routeId={51} version={6} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)
    fireEvent.change(screen.getByLabelText('Cantidad real de Biosanitarios (KG)'), { target: { value: '-1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar recogido' }))
    expect(await screen.findByText('Indique una cantidad igual o mayor que cero para cada residuo.')).toBeInTheDocument()
    expect(collectMock).not.toHaveBeenCalled()
  })

  test('No recogido exige motivo', async () => {
    notCollectedMock.mockResolvedValue({ collection_route: { id: 51 } })
    render(<StopExecutionDialog mode="not_collected" routeId={51} version={6} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)

    fireEvent.click(screen.getByRole('button', { name: 'Marcar no recogido' }))
    expect(await screen.findByText('Indique el motivo (mínimo 3 caracteres).')).toBeInTheDocument()
    expect(notCollectedMock).not.toHaveBeenCalled()

    fireEvent.change(screen.getByLabelText(/Motivo/), { target: { value: 'El Generador no estaba.' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar no recogido' }))
    await waitFor(() => expect(notCollectedMock).toHaveBeenCalledWith(51, 901, { expectedVersion: 6, reason: 'El Generador no estaba.' }))
  })

  // Spec 013 (T075, edge case): todas las cantidades en 0 -> el mensaje del servidor.
  test('todas las cantidades en 0: muestra el mensaje del servidor y no cierra', async () => {
    const onDone = vi.fn()
    collectMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', { items: ['Si no se recogió nada, márquela No recogido.'] })
    )
    render(<StopExecutionDialog mode="collect" routeId={51} version={6} stop={stop} onClose={vi.fn()} onDone={onDone} />)
    fireEvent.change(screen.getByLabelText('Cantidad real de Biosanitarios (KG)'), { target: { value: '0' } })
    fireEvent.change(screen.getByLabelText('Cantidad real de Cortopunzantes (LT)'), { target: { value: '0' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar recogido' }))
    expect(await screen.findByText('Si no se recogió nada, márquela No recogido.')).toBeInTheDocument()
    expect(onDone).not.toHaveBeenCalled()
  })

  test('Recogido avisa que después se firma el manifiesto (FR-001)', () => {
    render(<StopExecutionDialog mode="collect" routeId={51} version={6} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)
    expect(screen.getByText('Al marcarla Recogido se genera el manifiesto de cargue para firmar en pantalla.')).toBeInTheDocument()
  })

  test('muestra el error del servidor', async () => {
    notCollectedMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { reason: ['El motivo es demasiado corto.'] }))
    render(<StopExecutionDialog mode="not_collected" routeId={51} version={6} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)
    fireEvent.change(screen.getByLabelText(/Motivo/), { target: { value: 'abc' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar no recogido' }))
    expect(await screen.findByText('El motivo es demasiado corto.')).toBeInTheDocument()
  })

  // Spec 014 (US5, FR-033).
  test('el residuo agregado en el punto lleva su marca y pide su cantidad real', () => {
    const withAdded = { ...stop, items: [{ ...stop.items[0]!, added_on_site: true }] }
    render(<StopExecutionDialog mode="collect" routeId={51} version={6} stop={withAdded} onClose={vi.fn()} onDone={vi.fn()} />)
    expect(screen.getByLabelText('Cantidad real de Biosanitarios (KG)')).toBeInTheDocument()
    expect(screen.getByText('Incluido en sitio a solicitud del Generador')).toBeInTheDocument()
  })

  // T061b (M1): el residuo agregado en el punto no trae cantidad programada;
  // llega vacío y exige el peso real (0 solo si se escribe).
  test('el residuo adicional llega sin cantidad y no deja confirmar con el campo vacío', async () => {
    const added = { ...stop.items[1]!, scheduled_quantity: 0, added_on_site: true }
    const withAdded = { ...stop, items: [stop.items[0]!, added] }
    collectMock.mockResolvedValue({ collection_route: { id: 51 } })
    render(<StopExecutionDialog mode="collect" routeId={51} version={6} stop={withAdded} onClose={vi.fn()} onDone={vi.fn()} />)

    const field = screen.getByLabelText('Cantidad real de Cortopunzantes (LT)')
    expect(field).toHaveValue('')
    expect(screen.getByLabelText('Cantidad real de Biosanitarios (KG)')).toHaveValue('120')
    fireEvent.click(screen.getByRole('button', { name: 'Marcar recogido' }))
    expect(await screen.findByText('Indique una cantidad igual o mayor que cero para cada residuo.')).toBeInTheDocument()
    expect(collectMock).not.toHaveBeenCalled()

    fireEvent.change(field, { target: { value: '0' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar recogido' }))
    await waitFor(() =>
      expect(collectMock).toHaveBeenCalledWith(51, 901, {
        expectedVersion: 6,
        items: [
          { transport_schedule_item_id: 7001, actual_quantity: 120 },
          { transport_schedule_item_id: 7002, actual_quantity: 0 },
        ],
      })
    )
  })
})

// Spec 015 T038b (I1): cantidades con coma decimal (es-CO).
describe('StopExecutionDialog: coma decimal (T038b, I1)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('"1250,5" se envía como 1250.5; texto inválido no se envía', async () => {
    collectMock.mockResolvedValue({ collection_route: { id: 51 } })
    render(<StopExecutionDialog mode="collect" routeId={51} version={6} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)
    const field = screen.getByLabelText('Cantidad real de Biosanitarios (KG)')
    expect(field).toHaveAttribute('type', 'text')
    expect(field).toHaveAttribute('inputmode', 'decimal')
    fireEvent.change(field, { target: { value: '12,5kg' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar recogido' }))
    expect(await screen.findByText('Indique una cantidad igual o mayor que cero para cada residuo.')).toBeInTheDocument()
    expect(collectMock).not.toHaveBeenCalled()

    fireEvent.change(field, { target: { value: '1250,5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Marcar recogido' }))
    await waitFor(() =>
      expect(collectMock).toHaveBeenCalledWith(51, 901, {
        expectedVersion: 6,
        items: [
          { transport_schedule_item_id: 7001, actual_quantity: 1250.5 },
          { transport_schedule_item_id: 7002, actual_quantity: 5 },
        ],
      })
    )
  })
})
