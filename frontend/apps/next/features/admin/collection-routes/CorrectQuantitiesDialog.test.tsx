import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { CorrectQuantitiesDialog } from './CorrectQuantitiesDialog'
import type { EditorPickupStop } from './useCollectionRouteEditor'

const correctMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, correctCollectionRouteStopQuantities: (...args: unknown[]) => correctMock(...args) }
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
  execution_status: 'COLLECTED',
  not_collected_reason: null,
  manifest_load: { id: 77, manifest_number: 'MAN-2026-000123', status: { code: 'SIGNED', name: 'Firmado' }, signatures_done: 2 },
  items: [
    { transport_schedule_item_id: 7001, waste_service_request_item_id: 3001, waste: { id: 9, name: 'Biosanitarios', code: null }, scheduled_quantity: 120, container_quantity: null, measurement_unit: { code: 'KG' }, estimated_weight_kg: 120, estimated_volume_m3: null, actual_quantity: 120, actual_weight_kg: 120, actual_volume_m3: null },
  ],
}

const result = {
  collection_route: { id: 51, version: 8 },
  voided_manifest_load: { id: 77, manifest_number: 'MAN-2026-000123' },
  manifest_load: { id: 78, manifest_number: 'MAN-2026-000124', status: { code: 'GENERATED', name: 'Generado' } },
}

describe('CorrectQuantitiesDialog (T083, FR-011, P3, P4)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('avisa antes de enviar que se anula el manifiesto y se genera uno nuevo', () => {
    render(<CorrectQuantitiesDialog routeId={51} version={7} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)
    expect(screen.getByText(/anula el manifiesto vigente \(MAN-2026-000123\) y genera uno nuevo para firmar/)).toBeInTheDocument()
    expect(screen.getByLabelText('Cantidad real de Biosanitarios (KG)')).toHaveValue('120')
  })

  test('el motivo es obligatorio', async () => {
    render(<CorrectQuantitiesDialog routeId={51} version={7} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)
    expect(screen.getByText('Motivo de la corrección', { selector: 'label' })).toHaveAttribute('data-required')
    fireEvent.click(screen.getByRole('button', { name: 'Corregir cantidades' }))
    expect(await screen.findByText('Indique el motivo (mínimo 3 caracteres).')).toBeInTheDocument()
    expect(correctMock).not.toHaveBeenCalled()
  })

  test('CONFIRM_VOID_REQUIRED muestra la confirmación con el número y reenvía con confirm_void', async () => {
    const onDone = vi.fn()
    correctMock
      .mockRejectedValueOnce(
        new ApiValidationError(
          'Confirme la anulación.',
          { confirm_void: ['Se anulará el manifiesto MAN-2026-000123 (Firmado) y habrá que firmar uno nuevo.'] },
          { code: 'CONFIRM_VOID_REQUIRED' }
        )
      )
      .mockResolvedValueOnce(result)
    render(<CorrectQuantitiesDialog routeId={51} version={7} stop={stop} onClose={vi.fn()} onDone={onDone} />)

    fireEvent.change(screen.getByLabelText('Cantidad real de Biosanitarios (KG)'), { target: { value: '115' } })
    fireEvent.change(screen.getByLabelText(/Motivo de la corrección/), { target: { value: 'Pesaje en báscula' } })
    fireEvent.click(screen.getByRole('button', { name: 'Corregir cantidades' }))

    await waitFor(() =>
      expect(correctMock).toHaveBeenCalledWith(51, 901, {
        expectedVersion: 7,
        reason: 'Pesaje en báscula',
        confirmVoid: false,
        items: [{ transport_schedule_item_id: 7001, actual_quantity: 115 }],
      })
    )
    expect(await screen.findByText('Se anulará el manifiesto MAN-2026-000123 (Firmado) y habrá que firmar uno nuevo.')).toBeInTheDocument()
    expect(onDone).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: 'Anular y generar uno nuevo' }))
    await waitFor(() => expect(correctMock).toHaveBeenLastCalledWith(51, 901, expect.objectContaining({ confirmVoid: true })))
    // Al terminar, el editor abre el panel de firma del nuevo.
    await waitFor(() => expect(onDone).toHaveBeenCalledWith(result))
  })

  test('409 → aviso de recarga en el editor', async () => {
    const onConflict = vi.fn()
    correctMock.mockRejectedValue(new ConflictError('El recorrido cambió.'))
    render(<CorrectQuantitiesDialog routeId={51} version={7} stop={stop} onClose={vi.fn()} onDone={vi.fn()} onConflict={onConflict} />)
    fireEvent.change(screen.getByLabelText(/Motivo de la corrección/), { target: { value: 'Pesaje en báscula' } })
    fireEvent.click(screen.getByRole('button', { name: 'Corregir cantidades' }))
    await waitFor(() => expect(onConflict).toHaveBeenCalled())
  })

  test('otro 422 (p. ej. descargue ya hecho, P4) se muestra en el diálogo', async () => {
    correctMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { stop: ['El descargue de esta recolección ya se hizo.'] }))
    render(<CorrectQuantitiesDialog routeId={51} version={7} stop={stop} onClose={vi.fn()} onDone={vi.fn()} />)
    fireEvent.change(screen.getByLabelText(/Motivo de la corrección/), { target: { value: 'Pesaje en báscula' } })
    fireEvent.click(screen.getByRole('button', { name: 'Corregir cantidades' }))
    expect(await screen.findByText('El descargue de esta recolección ya se hizo.')).toBeInTheDocument()
  })
})

// Spec 015 T038b (I1): cantidades con coma decimal (es-CO).
describe('CorrectQuantitiesDialog: coma decimal (T038b, I1)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('precarga con coma y "1250,5" se envía como 1250.5', async () => {
    correctMock.mockResolvedValue(result)
    const decimal = { ...stop, items: [{ ...stop.items[0]!, actual_quantity: 120.5 }] }
    render(<CorrectQuantitiesDialog routeId={51} version={7} stop={decimal} onClose={vi.fn()} onDone={vi.fn()} />)
    const field = screen.getByLabelText('Cantidad real de Biosanitarios (KG)')
    expect(field).toHaveAttribute('type', 'text')
    expect(field).toHaveAttribute('inputmode', 'decimal')
    expect(field).toHaveValue('120,5')
    fireEvent.change(field, { target: { value: '1250,5' } })
    fireEvent.change(screen.getByLabelText(/Motivo de la corrección/), { target: { value: 'Pesaje en báscula' } })
    fireEvent.click(screen.getByRole('button', { name: 'Corregir cantidades' }))
    await waitFor(() =>
      expect(correctMock).toHaveBeenCalledWith(51, 901, expect.objectContaining({ items: [{ transport_schedule_item_id: 7001, actual_quantity: 1250.5 }] }))
    )
  })
})
