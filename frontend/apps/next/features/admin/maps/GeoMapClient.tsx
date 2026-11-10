'use client'

/**
 * Spec 012b (R1.5, R2, FR-012, FR-015, FR-020, FR-023, T041): implementación
 * MapLibre del mapa. ÚNICO archivo que importa `maplibre-gl` (y su CSS); las
 * pantallas usan `GeoMap` con props neutrales (`types.ts`). Se carga solo en
 * el cliente (`GeoMap`, `next/dynamic` con `ssr: false`).
 *
 *   - marcadores = capa GeoJSON (circle + symbol con el número), no DOM;
 *   - líneas en su propia fuente, con tramos punteados;
 *   - error del estilo antes de cargar, timeout de 8 s o sin WebGL2 ->
 *     `MapUnavailableNotice` (la lista sigue funcionando);
 *   - atribución siempre visible (FR-023), sin el control plegable de MapLibre.
 */
import 'maplibre-gl/dist/maplibre-gl.css'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import {
  LngLatBounds,
  Map as MapLibreMap,
  Marker,
  NavigationControl,
  setWorkerUrl,
  type GeoJSONSource,
  type MapLayerMouseEvent,
} from 'maplibre-gl'
import { cn } from '@/lib/utils'
import { AreaSelectTool } from './AreaSelectTool'
import { MapUnavailableNotice } from './MapUnavailableNotice'
import { mapConfig } from './mapConfig'
import type { GeoMapProps, GeoPointLike } from './types'
import { supportsWebGL2 } from './webgl'

// maplibre-gl v6 (solo ESM) exige configurar el worker (research R2). Si este
// patrón falla con Turbopack, plan B: copiar el worker a `public/`.
const WORKER_URL = new URL('maplibre-gl/dist/maplibre-gl-worker.mjs', import.meta.url).toString()

export const STYLE_TIMEOUT_MS = 8000

const MARKERS_SOURCE = 'geo-markers'
const LINES_SOURCE = 'geo-lines'
export const MARKER_LAYER = 'geo-markers-circle'
const MARKER_LABEL_LAYER = 'geo-markers-label'
const CLUSTER_LAYER = 'geo-clusters'
const CLUSTER_COUNT_LAYER = 'geo-clusters-count'

// Fuentes del estilo "liberty" de OpenFreeMap (glyphs disponibles).
const LABEL_FONT = ['Noto Sans Bold']

// Colores por tipo: base (gris oscuro), recolección (verde), descargue (ámbar), punto (azul).
const KIND_COLOR = ['match', ['get', 'kind'], 'BASE', '#1e293b', 'PICKUP', '#15803d', 'UNLOAD', '#b45309', '#1d4ed8']

const EMPTY_COLLECTION = { type: 'FeatureCollection' as const, features: [] }

function addLayers(map: MapLibreMap, cluster: boolean) {
  map.addSource(LINES_SOURCE, { type: 'geojson', data: EMPTY_COLLECTION })
  map.addLayer({
    id: 'geo-lines-solid',
    type: 'line',
    source: LINES_SOURCE,
    filter: ['==', ['get', 'dashed'], false],
    layout: { 'line-join': 'round', 'line-cap': 'round' },
    paint: { 'line-color': '#2563eb', 'line-width': 4, 'line-opacity': 0.85 },
  })
  map.addLayer({
    id: 'geo-lines-dashed',
    type: 'line',
    source: LINES_SOURCE,
    filter: ['==', ['get', 'dashed'], true],
    paint: { 'line-color': '#2563eb', 'line-width': 3, 'line-opacity': 0.7, 'line-dasharray': [2, 2] },
  })

  map.addSource(MARKERS_SOURCE, {
    type: 'geojson',
    data: EMPTY_COLLECTION,
    ...(cluster ? { cluster: true, clusterRadius: 40, clusterMaxZoom: 14 } : {}),
  })
  if (cluster) {
    map.addLayer({
      id: CLUSTER_LAYER,
      type: 'circle',
      source: MARKERS_SOURCE,
      filter: ['has', 'point_count'],
      paint: { 'circle-color': '#1d4ed8', 'circle-radius': ['step', ['get', 'point_count'], 16, 10, 20, 50, 26], 'circle-opacity': 0.85 },
    })
    map.addLayer({
      id: CLUSTER_COUNT_LAYER,
      type: 'symbol',
      source: MARKERS_SOURCE,
      filter: ['has', 'point_count'],
      layout: { 'text-field': ['get', 'point_count_abbreviated'], 'text-font': LABEL_FONT, 'text-size': 12, 'text-allow-overlap': true },
      paint: { 'text-color': '#ffffff' },
    })
  }
  const unclustered: unknown[] = ['!', ['has', 'point_count']]
  map.addLayer({
    id: MARKER_LAYER,
    type: 'circle',
    source: MARKERS_SOURCE,
    filter: unclustered as never,
    paint: {
      'circle-radius': ['case', ['get', 'selected'], 14, ['==', ['get', 'kind'], 'BASE'], 12, 11],
      'circle-color': ['case', ['get', 'hollow'], '#ffffff', KIND_COLOR] as never,
      'circle-stroke-color': ['case', ['get', 'selected'], '#0f172a', ['get', 'hollow'], KIND_COLOR, '#ffffff'] as never,
      'circle-stroke-width': ['case', ['get', 'selected'], 4, ['get', 'hollow'], 3, ['==', ['get', 'kind'], 'UNLOAD'], 3, 2],
    },
  })
  map.addLayer({
    id: MARKER_LABEL_LAYER,
    type: 'symbol',
    source: MARKERS_SOURCE,
    filter: unclustered as never,
    layout: {
      'text-field': ['coalesce', ['get', 'label'], ''],
      'text-font': LABEL_FONT,
      'text-size': 12,
      'text-allow-overlap': true,
      'text-ignore-placement': true,
    },
    paint: { 'text-color': ['case', ['get', 'hollow'], KIND_COLOR, '#ffffff'] as never },
  })
}

function setSourceData(map: MapLibreMap, id: string, data: unknown) {
  const source = map.getSource(id) as GeoJSONSource | undefined
  source?.setData(data as GeoJSON.GeoJSON)
}

export default function GeoMapClient({
  ariaLabel,
  markers = [],
  lines = [],
  selectedId = null,
  selectedIds,
  cluster = false,
  onMarkerClick,
  onAreaSelect,
  onAreaClear,
  editablePoint = null,
  onEditablePointChange,
  onMapClick,
  center = null,
  zoom = 11,
  fitToData = true,
  className,
  onUnavailable,
}: GeoMapProps) {
  const containerRef = useRef<HTMLDivElement>(null)
  const mapRef = useRef<MapLibreMap | null>(null)
  // Hallazgo navegador 012b (B): herramientas que deben detenerse antes de `map.remove()`.
  const teardownsRef = useRef(new Set<() => void>())
  const registerTeardown = useCallback((teardown: () => void) => {
    teardownsRef.current.add(teardown)
    return () => {
      teardownsRef.current.delete(teardown)
    }
  }, [])
  const markerRef = useRef<Marker | null>(null)
  const [ready, setReady] = useState(false)
  // Instancia del mapa como estado (no `mapRef.current`) para poder pasarla en el render a `AreaSelectTool`.
  const [mapInstance, setMapInstance] = useState<MapLibreMap | null>(null)
  const [unavailable, setUnavailable] = useState(() => !supportsWebGL2())

  // Callbacks vigentes sin recrear el mapa en cada render.
  const callbacks = useRef({ onMarkerClick, onMapClick, onEditablePointChange, onUnavailable })
  useEffect(() => {
    callbacks.current = { onMarkerClick, onMapClick, onEditablePointChange, onUnavailable }
  })

  const initial = useRef({ center, zoom, cluster })

  useEffect(() => {
    if (unavailable) callbacks.current.onUnavailable?.()
  }, [unavailable])

  useEffect(() => {
    const container = containerRef.current
    if (unavailable || !container) return

    // El Set nunca se reemplaza: se copia para la limpieza (react-hooks/exhaustive-deps).
    const teardowns = teardownsRef.current
    setWorkerUrl(WORKER_URL)
    let loaded = false
    const start = initial.current.center ?? mapConfig.defaultCenter
    let map: MapLibreMap
    try {
      map = new MapLibreMap({
        container,
        style: mapConfig.styleUrl,
        center: [start.longitude, start.latitude],
        zoom: initial.current.zoom,
        attributionControl: false,
      })
    } catch {
      setUnavailable(true)
      return
    }
    mapRef.current = map
    const timeout = setTimeout(() => {
      if (!loaded) setUnavailable(true)
    }, STYLE_TIMEOUT_MS)

    map.addControl(new NavigationControl({ showCompass: false }), 'top-right')
    map.on('error', () => {
      // Antes de cargar = el estilo no está disponible. Después, un error de
      // una tesela suelta no tumba el mapa.
      if (!loaded) setUnavailable(true)
    })
    map.on('load', () => {
      loaded = true
      clearTimeout(timeout)
      addLayers(map, initial.current.cluster)
      setMapInstance(map)
      setReady(true)
    })
    map.on('click', MARKER_LAYER, (event: MapLayerMouseEvent) => {
      const id = event?.features?.[0]?.properties?.id
      if (id !== undefined && id !== null) callbacks.current.onMarkerClick?.(String(id))
    })
    map.on('click', CLUSTER_LAYER, (event: MapLayerMouseEvent) => {
      const feature = event?.features?.[0]
      const clusterId = feature?.properties?.cluster_id
      const source = map.getSource(MARKERS_SOURCE) as GeoJSONSource | undefined
      if (clusterId === undefined || !source || feature?.geometry.type !== 'Point') return
      void source.getClusterExpansionZoom(clusterId).then((nextZoom) => {
        map.easeTo({ center: (feature.geometry as GeoJSON.Point).coordinates as [number, number], zoom: nextZoom })
      })
    })
    for (const layer of [MARKER_LAYER, CLUSTER_LAYER]) {
      map.on('mouseenter', layer, () => {
        map.getCanvas().style.cursor = 'pointer'
      })
      map.on('mouseleave', layer, () => {
        map.getCanvas().style.cursor = ''
      })
    }
    map.on('click', (event: MapLayerMouseEvent) => {
      if (event?.lngLat) callbacks.current.onMapClick?.({ latitude: event.lngLat.lat, longitude: event.lngLat.lng })
    })

    return () => {
      clearTimeout(timeout)
      markerRef.current?.remove()
      markerRef.current = null
      // Primero se detiene terra-draw (usa las fuentes del mapa) y después se remueve el mapa.
      Array.from(teardowns).forEach((teardown) => teardown())
      teardowns.clear()
      map.remove()
      mapRef.current = null
      setMapInstance(null)
      setReady(false)
    }
  }, [unavailable])

  const highlighted = useMemo(() => new Set([...(selectedIds ?? []), ...(selectedId ? [selectedId] : [])]), [selectedId, selectedIds])

  const markerCollection = useMemo(
    () => ({
      type: 'FeatureCollection' as const,
      features: markers.map((marker) => ({
        type: 'Feature' as const,
        id: undefined,
        properties: {
          id: marker.id,
          kind: marker.kind,
          label: marker.label ?? '',
          title: marker.title ?? '',
          hollow: Boolean(marker.hollow),
          selected: highlighted.has(marker.id),
        },
        geometry: { type: 'Point' as const, coordinates: [marker.longitude, marker.latitude] },
      })),
    }),
    [markers, highlighted]
  )

  const lineCollection = useMemo(
    () => ({
      type: 'FeatureCollection' as const,
      features: lines
        .filter((line) => line.points.length >= 2)
        .map((line) => ({
          type: 'Feature' as const,
          properties: { id: line.id, dashed: Boolean(line.dashed) },
          geometry: { type: 'LineString' as const, coordinates: line.points.map((point) => [point.longitude, point.latitude]) },
        })),
    }),
    [lines]
  )

  useEffect(() => {
    const map = mapRef.current
    if (!ready || !map) return
    setSourceData(map, MARKERS_SOURCE, markerCollection)
    setSourceData(map, LINES_SOURCE, lineCollection)
  }, [ready, markerCollection, lineCollection])

  // Encuadre: solo cuando cambian las coordenadas (no al seleccionar).
  const allPoints = useMemo<GeoPointLike[]>(
    () => [...markers, ...lines.flatMap((line) => line.points), ...(editablePoint ? [editablePoint] : [])],
    [markers, lines, editablePoint]
  )
  const fitKey = allPoints.map((point) => `${point.longitude.toFixed(5)},${point.latitude.toFixed(5)}`).sort().join('|')
  const editableKey = editablePoint ? `${editablePoint.longitude},${editablePoint.latitude}` : ''

  useEffect(() => {
    const map = mapRef.current
    if (!ready || !map || !fitToData) return
    if (allPoints.length === 0) {
      if (center) map.jumpTo({ center: [center.longitude, center.latitude], zoom })
      return
    }
    if (allPoints.length === 1) {
      map.jumpTo({ center: [allPoints[0]!.longitude, allPoints[0]!.latitude], zoom: Math.max(zoom, 15) })
      return
    }
    const bounds = new LngLatBounds()
    for (const point of allPoints) bounds.extend([point.longitude, point.latitude])
    map.fitBounds(bounds, { padding: 48, maxZoom: 15, duration: 0 })
    // `allPoints` se resume en `fitKey`.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ready, fitKey, fitToData])

  // Centro pedido explícitamente sin datos (p. ej. centro del municipio, US1-3).
  useEffect(() => {
    const map = mapRef.current
    if (!ready || !map || !center || allPoints.length > 0) return
    map.jumpTo({ center: [center.longitude, center.latitude], zoom })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ready, center?.latitude, center?.longitude])

  // Punto editable (arrastrable) del panel de ubicación de la sede.
  useEffect(() => {
    const map = mapRef.current
    if (!ready || !map) return
    if (!editablePoint) {
      markerRef.current?.remove()
      markerRef.current = null
      return
    }
    if (!markerRef.current) {
      const marker = new Marker({ draggable: true, color: '#1d4ed8' })
      marker.on('dragend', () => {
        const value = marker.getLngLat()
        callbacks.current.onEditablePointChange?.({ latitude: value.lat, longitude: value.lng })
      })
      markerRef.current = marker
      marker.setLngLat([editablePoint.longitude, editablePoint.latitude]).addTo(map)
    } else {
      markerRef.current.setLngLat([editablePoint.longitude, editablePoint.latitude])
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ready, editableKey])

  if (unavailable) return <MapUnavailableNotice className={className} />

  return (
    <div className={cn('flex flex-col gap-2', className)}>
      {ready && onAreaSelect && mapInstance && (
        <AreaSelectTool map={mapInstance} onAreaSelect={onAreaSelect} onClear={onAreaClear} registerTeardown={registerTeardown} />
      )}
      <div role="region" aria-label={ariaLabel} className="relative h-80 w-full overflow-hidden rounded-lg border border-border">
        {/* Estilo en línea y no la utilidad `absolute inset-0`: `.maplibregl-map { position: relative }` de maplibre-gl.css no va en capa y le gana a las utilidades de Tailwind v4, que van en @layer, así que el contenedor quedaba con alto 0. */}
        <div ref={containerRef} data-testid="geo-map-canvas" style={{ position: 'absolute', inset: 0 }} />
        <div className="pointer-events-none absolute right-0 bottom-0 z-10 max-w-full bg-background/85 px-1.5 py-0.5 text-[10px] leading-tight text-foreground">
          {mapConfig.attribution}
        </div>
      </div>
    </div>
  )
}
