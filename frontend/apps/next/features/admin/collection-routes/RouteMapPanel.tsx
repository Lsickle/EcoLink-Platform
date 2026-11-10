'use client'

import { useMemo } from 'react'
import { GeoMap } from '@/features/admin/maps/GeoMap'
import { decodePolyline5 } from '@/features/admin/maps/polyline5'
import type { GeoMapLine, GeoMapMarker } from '@/features/admin/maps/types'
import type { GeoLocation } from 'app/features/admin/api'
import { stopLabel } from './CollectionRouteStopList'
import { confirmedPoint as pointOf, stopPoint } from './stopGeo'
import { legMatchesOrder, type EditorStop } from './useCollectionRouteEditor'

export const ROUTE_MAP_LABEL = 'Mapa del recorrido'

function Swatch({ className }: { className: string }) {
  return <span aria-hidden="true" className={`inline-block size-3 rounded-full border-2 ${className}`} />
}

/**
 * Spec 012b (US3, FR-012, FR-015, R5, T080): mapa del editor. Base, paradas
 * numeradas en el ORDEN ACTUAL (recolección verde, descargue ámbar con borde
 * más grueso), línea por tramo y regreso a la base.
 *
 *   - solo se dibujan sedes con ubicación CONFIRMADA (FR-003);
 *   - un tramo con geometría guardada y el mismo orden = línea por
 *     carretera; sin geometría (manual, pendiente o reordenado sin guardar) =
 *     recta punteada, solo si los dos extremos tienen coordenada;
 *   - clic en un marcador -> `onSelect(clave)`; la parada seleccionada se
 *     resalta (sincronía con la lista, US3-3). La lista sigue siendo la vía
 *     principal con teclado y lector de pantalla.
 */
export function RouteMapPanel({
  stops,
  startBranch,
  returnLegGeometry = null,
  returnLegFromKey = null,
  selectedKey = null,
  onSelect,
}: {
  stops: EditorStop[]
  startBranch: { id: number; name: string; location?: GeoLocation } | null
  returnLegGeometry?: string | null
  /** Última parada GUARDADA: si cambió, la geometría del regreso ya no vale. */
  returnLegFromKey?: string | null
  selectedKey?: string | null
  onSelect?: (key: string) => void
}) {
  const basePoint = pointOf(startBranch?.location)

  const { markers, lines, missing } = useMemo(() => {
    const nextMarkers: GeoMapMarker[] = []
    const nextLines: GeoMapLine[] = []
    let withoutLocation = 0

    if (basePoint && startBranch) {
      nextMarkers.push({ id: 'base', kind: 'BASE', label: 'B', title: `Base: ${startBranch.name}`, ...basePoint })
    }

    stops.forEach((stop, index) => {
      const point = stopPoint(stop)
      if (!point) {
        withoutLocation += 1
      } else {
        nextMarkers.push({
          id: `stop:${stop.key}`,
          kind: stop.stop_type === 'PICKUP' ? 'PICKUP' : 'UNLOAD',
          label: String(index + 1),
          title: `Parada ${index + 1}: ${stopLabel(stop)}`,
          ...point,
        })
      }

      const previous = index === 0 ? basePoint : stopPoint(stops[index - 1]!)
      if (!point || !previous) return
      const geometry = stop.leg_geometry && legMatchesOrder(stops, index) ? decodePolyline5(stop.leg_geometry) : []
      nextLines.push(geometry.length >= 2 ? { id: `leg:${stop.key}`, points: geometry } : { id: `leg:${stop.key}`, points: [previous, point], dashed: true })
    })

    const last = stops.at(-1)
    const lastPoint = last ? stopPoint(last) : null
    if (basePoint && last && lastPoint) {
      const geometry = returnLegGeometry && returnLegFromKey === last.key ? decodePolyline5(returnLegGeometry) : []
      nextLines.push(geometry.length >= 2 ? { id: 'return', points: geometry } : { id: 'return', points: [lastPoint, basePoint], dashed: true })
    }

    return { markers: nextMarkers, lines: nextLines, missing: withoutLocation }
    // `basePoint` se deriva de `startBranch`.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [stops, startBranch, returnLegGeometry, returnLegFromKey])

  const missingText =
    missing === 0 ? null : missing === 1 ? '1 parada sin ubicación confirmada no aparece en el mapa.' : `${missing} paradas sin ubicación confirmada no aparecen en el mapa.`

  if (markers.length === 0) {
    return (
      <p className="rounded-lg border border-dashed border-border p-3 text-sm text-muted-foreground">
        Ninguna parada tiene ubicación confirmada todavía: el mapa aparece cuando se confirmen las sedes.
      </p>
    )
  }

  return (
    <div className="flex flex-col gap-2">
      <GeoMap
        ariaLabel={ROUTE_MAP_LABEL}
        markers={markers}
        lines={lines}
        selectedId={selectedKey ? `stop:${selectedKey}` : null}
        onMarkerClick={(id) => {
          if (id.startsWith('stop:')) onSelect?.(id.slice('stop:'.length))
        }}
      />
      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
        <span className="flex items-center gap-1">
          <Swatch className="border-white bg-slate-800" />
          Base
        </span>
        <span className="flex items-center gap-1">
          <Swatch className="border-white bg-green-700" />
          Recolección
        </span>
        <span className="flex items-center gap-1">
          <Swatch className="border-white bg-amber-700" />
          Descargue
        </span>
        <span>Línea continua: por carretera · punteada: tramo sin calcular (manual, pendiente o sin guardar).</span>
      </div>
      {missingText && <p className="text-xs text-amber-700 dark:text-amber-400">{missingText}</p>}
    </div>
  )
}
