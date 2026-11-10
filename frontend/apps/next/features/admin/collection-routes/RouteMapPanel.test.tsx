import { fireEvent, render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { geoMapState, lastGeoMapProps, resetGeoMapMock } from '../../../test/mocks/GeoMapMock'
import { RouteMapPanel } from './RouteMapPanel'
import { moveStop, type EditorStop } from './useCollectionRouteEditor'

vi.mock('@/features/admin/maps/GeoMap', async () => {
  const { GeoMapMock } = await import('../../../test/mocks/GeoMapMock')
  return { GeoMap: GeoMapMock }
})

const confirmed = (latitude: number, longitude: number) => ({ status: 'CONFIRMED' as const, latitude, longitude })

function pickup(key: string, location: ReturnType<typeof confirmed> | { status: 'NONE' | 'PENDING'; latitude: null; longitude: null }, extra: Partial<EditorStop> = {}): EditorStop {
  return {
    key,
    stop_type: 'PICKUP',
    stop_id: Number(key.replace(/\D/g, '')),
    transport_schedule_id: null,
    service_request: { id: 1, request_code: `SOL-${key}`, flow_type: 'DIRECT', is_exclusive_service: false },
    gestor_organization_id: null,
    generator: null,
    branch: { id: 1, name: `Sede ${key}`, location },
    pickup_window_start: null,
    pickup_window_end: null,
    leg_km: null,
    execution_status: null,
    not_collected_reason: null,
    items: [],
    ...extra,
  } as EditorStop
}

function unload(key: string, location: ReturnType<typeof confirmed>, extra: Partial<EditorStop> = {}): EditorStop {
  return {
    key,
    stop_type: 'UNLOAD',
    stop_id: Number(key.replace(/\D/g, '')),
    unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: 31, location },
    planned_arrival_at: null,
    leg_km: null,
    execution_status: null,
    unload_request: null,
    ...extra,
  } as EditorStop
}

const base = { id: 20, name: 'Base Fontibón', location: confirmed(4.6782, -74.1469) }

// 'a~l~Fjk~uOwHJy@P' no importa: se decodifica a puntos reales.
const stops: EditorStop[] = [
  pickup('p1', confirmed(4.69, -74.08), { leg_geometry: '_p~iF~ps|U_ulLnnqC', leg_from_key: 'START', leg_km_source: 'CALCULATED' }),
  pickup('p2', { status: 'PENDING', latitude: null, longitude: null }, { leg_from_key: 'p1' }),
  pickup('p3', confirmed(4.70, -74.05), { leg_from_key: 'p2' }),
  unload('u4', confirmed(4.71, -74.23), { leg_from_key: 'p3' }),
]

describe('RouteMapPanel (spec 012b, US3, FR-012, T079)', () => {
  beforeEach(() => resetGeoMapMock())

  test('base, recolecciones y descargues con su tipo, numerados en el orden actual', () => {
    render(<RouteMapPanel stops={stops} startBranch={base} />)
    const { markers } = lastGeoMapProps('Mapa del recorrido')
    expect(markers?.map((marker) => [marker.id, marker.kind, marker.label])).toEqual([
      ['base', 'BASE', 'B'],
      ['stop:p1', 'PICKUP', '1'],
      ['stop:p3', 'PICKUP', '3'],
      ['stop:u4', 'UNLOAD', '4'],
    ])
  })

  test('las paradas sin ubicación confirmada no se dibujan y se avisa cuántas son', () => {
    render(<RouteMapPanel stops={stops} startBranch={base} />)
    expect(lastGeoMapProps().markers?.some((marker) => marker.id === 'stop:p2')).toBe(false)
    expect(screen.getByText('1 parada sin ubicación confirmada no aparece en el mapa.')).toBeInTheDocument()
  })

  test('línea por tramo: geometría guardada continua; sin geometría, recta punteada solo si los dos extremos tienen coordenada', () => {
    render(<RouteMapPanel stops={stops} startBranch={base} />)
    const { lines } = lastGeoMapProps()
    const byId = Object.fromEntries((lines ?? []).map((line) => [line.id, line]))
    // base -> p1 con geometría
    expect(byId['leg:p1']!.dashed).toBeFalsy()
    expect(byId['leg:p1']!.points[0]).toEqual({ latitude: 38.5, longitude: -120.2 })
    // p1 -> p2 y p2 -> p3: p2 no tiene coordenada, no hay línea
    expect(byId['leg:p2']).toBeUndefined()
    expect(byId['leg:p3']).toBeUndefined()
    // p3 -> u4 sin geometría: recta punteada
    expect(byId['leg:u4']).toMatchObject({ dashed: true, points: [{ latitude: 4.7, longitude: -74.05 }, { latitude: 4.71, longitude: -74.23 }] })
    // regreso u4 -> base, punteado sin geometría
    expect(byId.return).toMatchObject({ dashed: true })
  })

  test('reordenar actualiza números y línea al instante; la geometría de un tramo reordenado ya no vale', () => {
    const { rerender } = render(<RouteMapPanel stops={stops} startBranch={base} />)
    const reordered = moveStop(stops, 0, 2)
    rerender(<RouteMapPanel stops={reordered} startBranch={base} />)
    const { markers, lines } = lastGeoMapProps()
    // Orden nuevo: p2 (sin coordenada), p3, p1, u4.
    expect(markers?.find((marker) => marker.id === 'stop:p1')?.label).toBe('3')
    expect(markers?.find((marker) => marker.id === 'stop:p3')?.label).toBe('2')
    // p3 -> p1: la geometría guardada era base -> p1, ya no vale: recta punteada.
    expect(lines?.find((line) => line.id === 'leg:p1')).toMatchObject({
      dashed: true,
      points: [{ latitude: 4.7, longitude: -74.05 }, { latitude: 4.69, longitude: -74.08 }],
    })
    // p2 -> p3: p2 no tiene coordenada, no hay línea.
    expect(lines?.find((line) => line.id === 'leg:p3')).toBeUndefined()
  })

  test('sin base no hay marcador de base ni regreso', () => {
    render(<RouteMapPanel stops={stops} startBranch={null} />)
    const { markers, lines } = lastGeoMapProps()
    expect(markers?.some((marker) => marker.kind === 'BASE')).toBe(false)
    expect(lines?.some((line) => line.id === 'return')).toBe(false)
  })

  test('regreso con geometría guardada si el último tramo no cambió', () => {
    render(<RouteMapPanel stops={stops} startBranch={base} returnLegGeometry="_p~iF~ps|U_ulLnnqC" returnLegFromKey="u4" />)
    expect(lastGeoMapProps().lines?.find((line) => line.id === 'return')?.dashed).toBeFalsy()
  })

  test('clic en un marcador avisa la parada; la seleccionada se resalta', () => {
    const onSelect = vi.fn()
    render(<RouteMapPanel stops={stops} startBranch={base} selectedKey="p3" onSelect={onSelect} />)
    expect(lastGeoMapProps().selectedId).toBe('stop:p3')
    fireEvent.click(screen.getByRole('button', { name: 'marcador stop:u4' }))
    expect(onSelect).toHaveBeenCalledWith('u4')
    fireEvent.click(screen.getByRole('button', { name: 'marcador base' }))
    expect(onSelect).toHaveBeenCalledTimes(1)
  })

  test('leyenda de tipos y de líneas', () => {
    render(<RouteMapPanel stops={stops} startBranch={base} />)
    expect(screen.getByText('Base')).toBeInTheDocument()
    expect(screen.getByText('Recolección')).toBeInTheDocument()
    expect(screen.getByText('Descargue')).toBeInTheDocument()
    expect(screen.getByText(/punteada/)).toBeInTheDocument()
  })

  test('con el mapa caído, aviso (la lista sigue aparte, US3-4)', () => {
    geoMapState.down = true
    render(<RouteMapPanel stops={stops} startBranch={base} />)
    expect(screen.getByText(/El mapa no está disponible/)).toBeInTheDocument()
  })

  test('sin ninguna coordenada no pinta el mapa y lo explica', () => {
    render(<RouteMapPanel stops={[pickup('p2', { status: 'NONE', latitude: null, longitude: null })]} startBranch={{ id: 20, name: 'Base', location: { status: 'NONE', latitude: null, longitude: null } }} />)
    expect(screen.queryByRole('region', { name: 'Mapa del recorrido' })).not.toBeInTheDocument()
    expect(screen.getByText(/Ninguna parada tiene ubicación confirmada/)).toBeInTheDocument()
  })
})
