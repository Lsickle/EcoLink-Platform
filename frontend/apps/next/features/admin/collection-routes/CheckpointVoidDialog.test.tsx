import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/features/admin/api'
import { CheckpointVoidDialog } from './CheckpointVoidDialog'

const voidMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, voidCollectionRouteCheckpoint: (...args: unknown[]) => voidMock(...args) }
})

const checkpoint = { id: 92, recorded_at: '2026-11-12T15:42:00Z', recorded_by: { id: 7, name: 'Andrea Rojas' }, source: 'USER', can_void: true }

function renderDialog(overrides: Partial<React.ComponentProps<typeof CheckpointVoidDialog>> = {}) {
  const props = {
    routeId: 51,
    version: 6,
    checkpoint,
    description: 'Llegada a la parada 1 · Clínica Norte',
    onClose: vi.fn(),
    onDone: vi.fn(),
    onConflict: vi.fn(),
    ...overrides,
  }
  render(<CheckpointVoidDialog {...props} />)
  return props
}

// Spec 014 (T053, US4, FR-014 a FR-018).
describe('CheckpointVoidDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  test('muestra la marca a anular, en hora de Bogotá, con quién la registró', () => {
    renderDialog()
    const dialog = screen.getByRole('dialog', { name: 'Anular marca' })
    expect(dialog).toHaveTextContent('Llegada a la parada 1 · Clínica Norte')
    expect(dialog).toHaveTextContent('Registrada a las 10:42 · Andrea Rojas')
    // T061b (M7): obligatorio con * rojo (`<Label required>`).
    expect(screen.getByText('Motivo', { selector: 'label' })).toHaveAttribute('data-required')
  })

  test('el motivo es obligatorio (mínimo 3 caracteres)', async () => {
    renderDialog()
    fireEvent.click(screen.getByRole('button', { name: 'Anular marca' }))
    expect(await screen.findByText('Indique el motivo (mínimo 3 caracteres).')).toBeInTheDocument()
    expect(voidMock).not.toHaveBeenCalled()
  })

  test('envía el motivo con expected_version y devuelve el recorrido', async () => {
    voidMock.mockResolvedValue({ collection_route: { id: 51, version: 7 } })
    const props = renderDialog()
    fireEvent.change(screen.getByLabelText(/Motivo/), { target: { value: '  Pulsé antes de llegar.  ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Anular marca' }))
    await waitFor(() => expect(voidMock).toHaveBeenCalledWith(51, 92, { expectedVersion: 6, reason: 'Pulsé antes de llegar.' }))
    expect(props.onDone).toHaveBeenCalledWith({ id: 51, version: 7 })
  })

  test('LATER_CHECKPOINT_EXISTS: pide anular primero la posterior, con su hora', async () => {
    voidMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', { checkpoint: ['Hay una marca posterior en el recorrido; anúlela primero.'] }, {
        code: 'LATER_CHECKPOINT_EXISTS',
        later_checkpoint: { id: 93, checkpoint_type: 'DEPARTURE', transport_route_stop_id: 901, recorded_at: '2026-11-12T16:03:00Z' },
      })
    )
    renderDialog()
    fireEvent.change(screen.getByLabelText(/Motivo/), { target: { value: 'Error' } })
    fireEvent.click(screen.getByRole('button', { name: 'Anular marca' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Hay una marca posterior en el recorrido; anúlela primero. (Salida de las 11:03)')
  })

  test('MANIFEST_EXISTS: remite a "Corregir" con el enlace al manifiesto', async () => {
    voidMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', { checkpoint: ['La llegada ya está en el manifiesto MAN-2026-000123; use Corregir.'] }, {
        code: 'MANIFEST_EXISTS',
        manifest_load: { id: 77, manifest_number: 'MAN-2026-000123', status: { code: 'GENERATED', name: 'Generado' } },
      })
    )
    renderDialog()
    fireEvent.change(screen.getByLabelText(/Motivo/), { target: { value: 'Error' } })
    fireEvent.click(screen.getByRole('button', { name: 'Anular marca' }))
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('La llegada ya está en el manifiesto MAN-2026-000123; use Corregir.')
    expect(alert).toHaveTextContent('Use "Corregir cantidades" en la parada: anula el manifiesto y genera otro.')
    expect(screen.getByRole('link', { name: 'Ver MAN-2026-000123' })).toHaveAttribute('href', '/admin/manifest-loads/77')
  })

  test('409: avisa al padre para recargar', async () => {
    voidMock.mockRejectedValue(new ConflictError('El recorrido cambió.'))
    const props = renderDialog()
    fireEvent.change(screen.getByLabelText(/Motivo/), { target: { value: 'Error' } })
    fireEvent.click(screen.getByRole('button', { name: 'Anular marca' }))
    await waitFor(() => expect(props.onConflict).toHaveBeenCalled())
  })
})
