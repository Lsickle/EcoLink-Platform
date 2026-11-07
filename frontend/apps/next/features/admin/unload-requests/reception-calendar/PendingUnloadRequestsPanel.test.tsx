import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import type { AdminUnloadRequest } from 'app/features/admin/api'
import { PendingUnloadRequestsPanel } from './PendingUnloadRequestsPanel'

function request(overrides: Partial<AdminUnloadRequest> = {}): AdminUnloadRequest {
  return {
    id: 7,
    uuid: 'uuid-7',
    tenant_organization_id: 5,
    request_number: 'SOL-2-0007',
    receiving_branch_id: 27,
    manifest_load_id: null,
    transport_schedule_id: null,
    origin_branch_id: 3,
    carrier_organization_id: 2,
    vehicle_id: 4,
    transport_personnel_id: 6,
    service_modality: 'SELF_TRANSPORT',
    // 08:00 en Bogotá (UTC-5).
    estimated_arrival_at: '2030-11-10T13:00:00Z',
    priority: 'NORMAL',
    rejection_reason: null,
    transport_discrepancy_notes: null,
    is_active: true,
    created_at: '2030-11-01T00:00:00Z',
    updated_at: '2030-11-01T00:00:00Z',
    total_quantity: '120.50',
    unit_of_measure: 'KG',
    vehicle: { plate_number: 'ABC123' },
    origin_organization: { id: 2, legal_name: 'Inmetal S.A.S.' },
    ...overrides,
  }
}

describe('PendingUnloadRequestsPanel (spec 010, FR-008)', () => {
  test('cada tarjeta muestra número, Generador, cantidad, vehículo y fecha deseada', () => {
    render(<PendingUnloadRequestsPanel requests={[request()]} onHighlight={vi.fn()} highlightedRequestId={null} />)

    const card = screen.getByRole('listitem')
    expect(within(card).getByText('SOL-2-0007')).toBeInTheDocument()
    expect(within(card).getByText('Inmetal S.A.S.')).toBeInTheDocument()
    expect(within(card).getByText(/120,5\s*KG/)).toBeInTheDocument()
    expect(within(card).getByText(/ABC123/)).toBeInTheDocument()
    const expected = new Intl.DateTimeFormat('es-CO', {
      weekday: 'short',
      day: '2-digit',
      month: 'short',
      hour: '2-digit',
      minute: '2-digit',
    })
      .format(new Date('2030-11-10T13:00:00Z'))
      // Intl usa espacios duros; Testing Library normaliza los del DOM.
      .replace(/\s+/g, ' ')
    expect(within(card).getByText(`Llegada deseada: ${expected}`)).toBeInTheDocument()
  })

  test('sin fecha deseada lo dice explícitamente', () => {
    render(
      <PendingUnloadRequestsPanel
        requests={[request({ estimated_arrival_at: null })]}
        onHighlight={vi.fn()}
        highlightedRequestId={null}
      />
    )
    expect(screen.getByText('Sin fecha deseada')).toBeInTheDocument()
  })

  test('el data-event hace que el evento nazca de 1 hora (decisión 3)', () => {
    render(<PendingUnloadRequestsPanel requests={[request()]} onHighlight={vi.fn()} highlightedRequestId={null} />)

    const card = screen.getByRole('listitem')
    expect(card).toHaveClass('pending-unload-request-card')
    expect(JSON.parse(card.dataset.event ?? '{}')).toEqual({
      requestId: 7,
      title: 'SOL-2-0007 · Inmetal S.A.S.',
      duration: '01:00',
    })
  })

  test('al pasar el cursor o enfocar la tarjeta pide resaltar la fecha deseada, y al salir la quita', () => {
    const onHighlight = vi.fn()
    render(<PendingUnloadRequestsPanel requests={[request()]} onHighlight={onHighlight} highlightedRequestId={null} />)
    const card = screen.getByRole('listitem')

    fireEvent.mouseEnter(card)
    expect(onHighlight).toHaveBeenLastCalledWith(7)
    fireEvent.mouseLeave(card)
    expect(onHighlight).toHaveBeenLastCalledWith(null)
    fireEvent.focus(card)
    expect(onHighlight).toHaveBeenLastCalledWith(7)
    fireEvent.blur(card)
    expect(onHighlight).toHaveBeenLastCalledWith(null)
  })

  test('muestra el conteo y el estado vacío', () => {
    const { rerender } = render(
      <PendingUnloadRequestsPanel requests={[request(), request({ id: 8, request_number: 'SOL-2-0008' })]} onHighlight={vi.fn()} highlightedRequestId={null} />
    )
    expect(screen.getByText('2')).toBeInTheDocument()

    rerender(<PendingUnloadRequestsPanel requests={[]} onHighlight={vi.fn()} highlightedRequestId={null} />)
    expect(screen.getByText('No hay solicitudes de autotransporte pendientes de programar en esta sede.')).toBeInTheDocument()
  })
})
