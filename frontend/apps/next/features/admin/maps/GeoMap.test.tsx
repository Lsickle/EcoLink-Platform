import { act, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import * as maplibre from 'maplibre-gl'
import type { Map as FakeMap, FakeSource } from '../../../test/mocks/maplibre-gl'
import { resetMapLibreMock } from '../../../test/mocks/maplibre-gl'
import GeoMapClient from './GeoMapClient'
import { MAP_UNAVAILABLE_MESSAGE } from './MapUnavailableNotice'
import { DEFAULT_MAP_ATTRIBUTION } from './mapConfig'
import * as terraDraw from 'terra-draw'
import { resetTerraDrawMock, type TerraDraw as FakeTerraDraw } from '../../../test/mocks/terra-draw'

const webglMock = vi.fn(() => true)
vi.mock('./webgl', () => ({ supportsWebGL2: () => webglMock() }))

// El doble de `maplibre-gl` (test/mocks) expone `instances` y `fire()`.
const FakeMapClass = maplibre.Map as unknown as typeof FakeMap

function lastMap(): FakeMap {
  const map = FakeMapClass.instances.at(-1)
  if (!map) throw new Error('No se creó el mapa')
  return map
}

function markerFeatures(map: FakeMap) {
  const source = map.sources['geo-markers'] as FakeSource
  return (source.data as { features: Array<{ properties: Record<string, unknown>; geometry: { coordinates: number[] } }> }).features
}

const markers = [
  { id: 'base', latitude: 4.6782, longitude: -74.1469, kind: 'BASE' as const, title: 'Base Fontibón' },
  { id: 'stop-901', latitude: 4.6915, longitude: -74.0819, kind: 'PICKUP' as const, label: '1', title: 'SOL-2026-0812' },
  { id: 'stop-905', latitude: 4.7083, longitude: -74.2303, kind: 'UNLOAD' as const, label: '2', title: 'Planta Mosquera' },
]

describe('GeoMapClient (spec 012b, R1.5, R2, T040)', () => {
  beforeEach(() => {
    resetMapLibreMock()
    webglMock.mockReturnValue(true)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  test('crea el mapa con el estilo configurado, configura el worker y muestra la atribución (FR-023)', () => {
    render(<GeoMapClient ariaLabel="Mapa del recorrido" markers={markers} />)
    expect(screen.getByRole('region', { name: 'Mapa del recorrido' })).toBeInTheDocument()
    expect(lastMap().options.style).toBe('https://tiles.openfreemap.org/styles/liberty')
    expect(maplibre.setWorkerUrl).toHaveBeenCalledWith(expect.stringContaining('maplibre-gl-worker'))
    expect(screen.getByText(DEFAULT_MAP_ATTRIBUTION)).toBeVisible()
  })

  test('el contenedor del lienzo se posiciona con estilo en línea (maplibre-gl.css le gana a las utilidades en @layer)', () => {
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} />)
    const canvas = screen.getByTestId('geo-map-canvas')
    expect(canvas.style.position).toBe('absolute')
    expect(canvas.style.inset).toBe('0px')
  })

  test('los marcadores van como capa GeoJSON (circle + symbol), no como elementos DOM', () => {
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} />)
    const map = lastMap()
    act(() => map.fire('load'))

    expect(map.sources['geo-markers']).toBeDefined()
    expect(map.layers.some((layer) => layer.type === 'symbol' && layer.source === 'geo-markers')).toBe(true)
    expect(map.layers.some((layer) => layer.type === 'circle' && layer.source === 'geo-markers')).toBe(true)
    expect((maplibre.Marker as unknown as { instances: unknown[] }).instances).toHaveLength(0)

    const features = markerFeatures(map)
    expect(features).toHaveLength(3)
    expect(features[1]!.properties).toMatchObject({ id: 'stop-901', kind: 'PICKUP', label: '1' })
    expect(features[1]!.geometry.coordinates).toEqual([-74.0819, 4.6915])
  })

  test('onMarkerClick recibe el id neutral, nunca un objeto de MapLibre', () => {
    const onMarkerClick = vi.fn()
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} onMarkerClick={onMarkerClick} />)
    const map = lastMap()
    act(() => map.fire('load'))
    act(() => map.fire('click', { features: [{ properties: { id: 'stop-905' } }] }, 'geo-markers-circle'))
    expect(onMarkerClick).toHaveBeenCalledWith('stop-905')
  })

  test('el marcador seleccionado se marca y los datos se actualizan al cambiar las props', () => {
    const { rerender } = render(<GeoMapClient ariaLabel="Mapa" markers={markers} selectedId="stop-901" />)
    const map = lastMap()
    act(() => map.fire('load'))
    expect(markerFeatures(map).find((feature) => feature.properties.id === 'stop-901')!.properties.selected).toBe(true)

    rerender(
      <GeoMapClient
        ariaLabel="Mapa"
        markers={[markers[0]!, { ...markers[2]!, label: '1' }, { ...markers[1]!, label: '2' }]}
        selectedId="stop-905"
      />
    )
    const features = markerFeatures(map)
    expect(features.find((feature) => feature.properties.id === 'stop-905')!.properties).toMatchObject({ label: '1', selected: true })
    expect(features.find((feature) => feature.properties.id === 'stop-901')!.properties.selected).toBe(false)
  })

  test('las líneas van en su propia fuente, con tramos punteados', () => {
    render(
      <GeoMapClient
        ariaLabel="Mapa"
        markers={markers}
        lines={[
          { id: 'leg-901', points: [markers[0]!, markers[1]!] },
          { id: 'leg-905', points: [markers[1]!, markers[2]!], dashed: true },
        ]}
      />
    )
    const map = lastMap()
    act(() => map.fire('load'))
    const data = map.sources['geo-lines']!.data as { features: Array<{ properties: { dashed: boolean }; geometry: { type: string } }> }
    expect(data.features).toHaveLength(2)
    expect(data.features[0]!.geometry.type).toBe('LineString')
    expect(data.features.map((feature) => feature.properties.dashed)).toEqual([false, true])
    expect(map.layers.some((layer) => layer.id === 'geo-lines-dashed')).toBe(true)
  })

  test('encuadra la vista a lo dibujado (fitBounds)', () => {
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} />)
    const map = lastMap()
    act(() => map.fire('load'))
    expect(map.fitBounds).toHaveBeenCalled()
  })

  test('un error del estilo antes de cargar muestra el aviso (FR-015)', () => {
    const onUnavailable = vi.fn()
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} onUnavailable={onUnavailable} />)
    act(() => lastMap().fire('error', { error: new Error('style 503') }))
    expect(screen.getByText(MAP_UNAVAILABLE_MESSAGE)).toBeInTheDocument()
    expect(MAP_UNAVAILABLE_MESSAGE).toBe('El mapa no está disponible en este momento. Puede seguir trabajando con la lista.')
    expect(onUnavailable).toHaveBeenCalled()
  })

  test('un error de teselas después de cargar no tumba el mapa', () => {
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} />)
    const map = lastMap()
    act(() => map.fire('load'))
    act(() => map.fire('error', { error: new Error('tile 404') }))
    expect(screen.queryByText(MAP_UNAVAILABLE_MESSAGE)).not.toBeInTheDocument()
  })

  test('si el estilo no carga en 8 s, aviso', () => {
    vi.useFakeTimers()
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} />)
    act(() => {
      vi.advanceTimersByTime(8000)
    })
    expect(screen.getByText(MAP_UNAVAILABLE_MESSAGE)).toBeInTheDocument()
  })

  test('sin WebGL2 no se crea el mapa y se muestra el aviso', () => {
    webglMock.mockReturnValue(false)
    render(<GeoMapClient ariaLabel="Mapa" markers={markers} />)
    expect(FakeMapClass.instances).toHaveLength(0)
    expect(screen.getByText(MAP_UNAVAILABLE_MESSAGE)).toBeInTheDocument()
  })

  test('el punto editable se puede arrastrar y avisa el punto nuevo', async () => {
    const onChange = vi.fn()
    render(<GeoMapClient ariaLabel="Mapa" editablePoint={{ latitude: 4.69, longitude: -74.08 }} onEditablePointChange={onChange} />)
    act(() => lastMap().fire('load'))
    const MarkerClass = maplibre.Marker as unknown as { instances: Array<{ options: Record<string, unknown>; setLngLat: (v: [number, number]) => void; fire: (t: string) => void }> }
    await waitFor(() => expect(MarkerClass.instances).toHaveLength(1))
    const marker = MarkerClass.instances[0]!
    expect(marker.options.draggable).toBe(true)
    marker.setLngLat([-74.1, 4.7])
    marker.fire('dragend')
    expect(onChange).toHaveBeenCalledWith({ latitude: 4.7, longitude: -74.1 })
  })

  test('clic en el mapa para marcar a mano', () => {
    const onMapClick = vi.fn()
    render(<GeoMapClient ariaLabel="Mapa" onMapClick={onMapClick} />)
    const map = lastMap()
    act(() => map.fire('load'))
    act(() => map.fire('click', { lngLat: { lng: -74.05, lat: 4.65 } }))
    expect(onMapClick).toHaveBeenCalledWith({ latitude: 4.65, longitude: -74.05 })
  })

  test('al desmontar se libera el mapa', () => {
    const { unmount } = render(<GeoMapClient ariaLabel="Mapa" markers={markers} />)
    const map = lastMap()
    unmount()
    expect(map.remove).toHaveBeenCalled()
  })

  // Hallazgo navegador 012b (B): salir del planificador con un área dibujada
  // rompía la página (`reading 'setData'`): draw.stop() corría tras map.remove().
  test('monta, dibuja un área y desmonta sin errores: detiene terra-draw antes de remover el mapa', () => {
    resetTerraDrawMock()
    const onAreaSelect = vi.fn()
    const { unmount } = render(<GeoMapClient ariaLabel="Mapa" markers={markers} onAreaSelect={onAreaSelect} />)
    const map = lastMap()
    act(() => map.fire('load'))
    const draw = (terraDraw.TerraDraw as unknown as typeof FakeTerraDraw).instances.at(-1)
    if (!draw) throw new Error('No se creó terra-draw')
    act(() => draw.finishDrawing([[-74.2, 4.5], [-74.0, 4.5], [-74.0, 4.7], [-74.2, 4.5]]))
    expect(onAreaSelect).toHaveBeenCalled()
    expect(() => unmount()).not.toThrow()
    expect(draw.started).toBe(false)
    expect(map.removed).toBe(true)
  })
})
