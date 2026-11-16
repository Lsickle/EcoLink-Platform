import { render, screen, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import type { CollectionRouteReadOnly } from 'app/features/admin/api'
import { geoMapState, lastGeoMapProps, resetGeoMapMock } from '../../../test/mocks/GeoMapMock'
import { CollectionRouteReadOnlyView } from './CollectionRouteReadOnlyView'

vi.mock('@/features/admin/maps/GeoMap', async () => {
  const { GeoMapMock } = await import('../../../test/mocks/GeoMapMock')
  return { GeoMap: GeoMapMock }
})

const route: CollectionRouteReadOnly = {
  id: 70,
  route_code: 'RUTA-S-1',
  read_only: true,
  view: 'chain',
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

// Spec 012b (FR-014, FR-024, R7, T086): el mapa del Gestor de la cadena
// muestra SOLO lo que recibe: marcadores sueltos 1..n, sin línea ni base.
describe('CollectionRouteReadOnlyView: mapa (spec 012b)', () => {
  beforeEach(() => resetGeoMapMock())

  const withLocations: CollectionRouteReadOnly = {
    ...route,
    stops: [
      { ...(route.stops[0] as Extract<CollectionRouteReadOnly['stops'][number], { stop_type: 'PICKUP' }>), branch: { id: 140, name: 'Sede Calle 80', address: 'Cra 80', location: { status: 'CONFIRMED', latitude: 4.6915, longitude: -74.0819 } } },
      { ...(route.stops[1] as Extract<CollectionRouteReadOnly['stops'][number], { stop_type: 'UNLOAD' }>), unload_branch: { id: 55, name: 'Planta Mosquera', address: 'Km 3', location: { status: 'CONFIRMED', latitude: 4.7083, longitude: -74.2303 } } },
    ],
  }

  test('marcadores numerados como la lista renumerada, sin línea ni base', () => {
    render(<CollectionRouteReadOnlyView route={withLocations} />)
    const props = lastGeoMapProps('Mapa de sus paradas')
    expect(props.markers?.map((marker) => [marker.label, marker.kind])).toEqual([
      ['1', 'PICKUP'],
      ['2', 'UNLOAD'],
    ])
    expect(props.lines ?? []).toEqual([])
    expect(props.markers?.some((marker) => marker.kind === 'BASE')).toBe(false)
  })

  test('una sede sin ubicación confirmada no se dibuja', () => {
    const partial: CollectionRouteReadOnly = {
      ...withLocations,
      stops: [withLocations.stops[0]!, { ...(withLocations.stops[1] as Extract<CollectionRouteReadOnly['stops'][number], { stop_type: 'UNLOAD' }>), unload_branch: { id: 55, name: 'Planta Mosquera', address: 'Km 3', location: { status: 'PENDING', latitude: null, longitude: null } } }],
    }
    render(<CollectionRouteReadOnlyView route={partial} />)
    expect(lastGeoMapProps().markers).toHaveLength(1)
  })

  test('sin coordenadas no hay mapa', () => {
    render(<CollectionRouteReadOnlyView route={route} />)
    expect(geoMapState.props).toHaveLength(0)
  })
})
