/**
 * Spec 012b: doble de `GeoMap` para las pantallas. Guarda las últimas props
 * (marcadores, líneas, selección) y expone botones para simular clic en un
 * marcador, arrastre del punto editable, clic en el mapa, área dibujada y la
 * caída del mapa. Las pantallas se prueban por props y callbacks (research R2).
 */
import type { GeoMapProps } from '@/features/admin/maps/types'
import { MapUnavailableNotice } from '@/features/admin/maps/MapUnavailableNotice'

export const geoMapState: { props: GeoMapProps[]; down: boolean } = { props: [], down: false }

export function resetGeoMapMock() {
  geoMapState.props = []
  geoMapState.down = false
}

export function lastGeoMapProps(label?: string): GeoMapProps {
  const candidates = label ? geoMapState.props.filter((props) => props.ariaLabel === label) : geoMapState.props
  const props = candidates.at(-1)
  if (!props) throw new Error(`No se pintó el mapa${label ? ` "${label}"` : ''}`)
  return props
}

export function GeoMapMock(props: GeoMapProps) {
  geoMapState.props.push(props)
  if (geoMapState.down) return <MapUnavailableNotice />
  return (
    <div role="region" aria-label={props.ariaLabel} data-testid="geo-map">
      <span data-testid="geo-map-markers">{(props.markers ?? []).map((marker) => `${marker.id}:${marker.kind}:${marker.label ?? ''}`).join(',')}</span>
      {(props.markers ?? []).map((marker) => (
        <button key={marker.id} type="button" onClick={() => props.onMarkerClick?.(marker.id)}>
          {`marcador ${marker.id}`}
        </button>
      ))}
      <button type="button" onClick={() => props.onEditablePointChange?.({ latitude: 4.7, longitude: -74.1 })}>
        simular arrastre
      </button>
      <button type="button" onClick={() => props.onMapClick?.({ latitude: 4.65, longitude: -74.05 })}>
        simular clic en el mapa
      </button>
      <button
        type="button"
        onClick={() =>
          props.onAreaSelect?.([
            [-74.2, 4.6],
            [-74.0, 4.6],
            [-74.0, 4.75],
            [-74.2, 4.75],
            [-74.2, 4.6],
          ])
        }
      >
        simular área
      </button>
      <button type="button" onClick={() => props.onAreaClear?.()}>
        simular limpiar área
      </button>
    </div>
  )
}
