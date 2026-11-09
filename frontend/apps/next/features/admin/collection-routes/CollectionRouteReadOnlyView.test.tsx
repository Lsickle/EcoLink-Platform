import { render, screen, within } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import type { CollectionRouteReadOnly } from 'app/features/admin/api'
import { CollectionRouteReadOnlyView } from './CollectionRouteReadOnlyView'

const route: CollectionRouteReadOnly = {
  id: 70,
  route_code: 'RUTA-S-1',
  read_only: true,
  status: { code: 'CONF', name: 'Confirmada' },
  route_date: '2026-11-12',
  departure_at: '2026-11-12T12:00:00Z',
  vehicle: { id: 9, plate_number: 'SUB111', vehicle_type_id: 2 },
  driver: { id: 3, person: { full_name: 'Pedro Ruiz', document_type: 'CC', document_number: '123' } },
  assistant: null,
  stops: [
    {
      stop_sequence: 1,
      stop_type: 'PICKUP',
      execution_status: 'PENDING',
      service_request: { id: 812, request_code: 'SOL-2026-0812' },
      branch: { id: 140, name: 'Sede Calle 80', address: 'Cra 80' },
      pickup_window_start: '2026-11-12T13:00:00Z',
      pickup_window_end: '2026-11-12T14:00:00Z',
      items: [{ waste: { name: 'Biosanitarios', code: 'A4020' }, scheduled_quantity: 120, measurement_unit: { code: 'KG' }, actual_quantity: null }],
    },
    {
      stop_sequence: 2,
      stop_type: 'UNLOAD',
      execution_status: 'PENDING',
      unload_branch: { id: 55, name: 'Planta Mosquera', address: 'Km 3' },
      planned_arrival_at: '2026-11-12T15:30:00Z',
      unload_request: { id: 300, request_number: 'SD-0300' },
    },
  ],
}

describe('CollectionRouteReadOnlyView (US4, FR-016)', () => {
  test('muestra fecha, estado, vehículo, conductor, sus recolecciones y descargues', () => {
    render(<CollectionRouteReadOnlyView route={route} />)

    expect(screen.getByText('Solo lectura')).toBeInTheDocument()
    expect(screen.getByText('Confirmado')).toBeInTheDocument()
    expect(screen.getByText('SUB111')).toBeInTheDocument()
    expect(screen.getByText('Pedro Ruiz')).toBeInTheDocument()

    const items = screen.getAllByRole('listitem').filter((item) => item.hasAttribute('data-stop-sequence'))
    expect(items).toHaveLength(2)
    expect(within(items[0]!).getByText('SOL-2026-0812')).toBeInTheDocument()
    expect(within(items[0]!).getByText('Franja: 08:00 – 09:00')).toBeInTheDocument()
    expect(within(items[0]!).getByText(/Biosanitarios · 120 KG/)).toBeInTheDocument()
    expect(within(items[1]!).getByText('Planta Mosquera')).toBeInTheDocument()
    expect(within(items[1]!).getByRole('link', { name: 'SD-0300' })).toHaveAttribute('href', '/admin/unload-requests/300')
  })

  test('sin acciones, km ni carga', () => {
    render(<CollectionRouteReadOnlyView route={route} />)
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
    expect(screen.queryByRole('meter')).not.toBeInTheDocument()
    expect(screen.queryByText(/km/)).not.toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })
})
