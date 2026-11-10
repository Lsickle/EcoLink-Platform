/**
 * Spec 012b (R1.5, FR-020): props NEUTRALES del mapa. Las pantallas solo ven
 * estos tipos; ningún objeto de MapLibre sale de `GeoMapClient`. Cambiar de
 * motor = otra implementación de `GeoMap` con estas mismas props.
 */
import type { GeoPointLike } from './polyline5'

export type { GeoPointLike }

/** BASE = sede de partida; PICKUP = recolección; UNLOAD = descargue/planta; POINT = punto genérico. */
export type GeoMarkerKind = 'BASE' | 'PICKUP' | 'UNLOAD' | 'POINT'

export type GeoMapMarker = {
  id: string
  latitude: number
  longitude: number
  kind: GeoMarkerKind
  /** Texto dentro del marcador (número de parada). */
  label?: string
  /** Descripción del marcador (nombre de la sede, código). */
  title?: string
  /** Marcador hueco: ubicación por confirmar (P6). */
  hollow?: boolean
}

export type GeoMapLine = {
  id: string
  points: GeoPointLike[]
  /** Recta punteada: tramo sin geometría (manual, pendiente o sin guardar). */
  dashed?: boolean
}

/** Anillo GeoJSON `[lng, lat][]` del área dibujada (RFC 7946). */
export type GeoAreaRing = Array<[number, number]>

export interface GeoMapProps {
  /** Nombre accesible del mapa. */
  ariaLabel: string
  markers?: GeoMapMarker[]
  lines?: GeoMapLine[]
  /** Marcador resaltado (sincronía con la lista). */
  selectedId?: string | null
  /** Varios marcadores resaltados (selección en lote del panel de pendientes). */
  selectedIds?: string[]
  /** Agrupa marcadores cercanos (panel de pendientes). */
  cluster?: boolean
  onMarkerClick?: (id: string) => void
  /** Activa la herramienta de selección por área (terra-draw). */
  onAreaSelect?: (ring: GeoAreaRing) => void
  /** Al limpiar el área dibujada. */
  onAreaClear?: () => void
  /** Punto editable (arrastrable) del panel de ubicación de la sede. */
  editablePoint?: GeoPointLike | null
  onEditablePointChange?: (point: GeoPointLike) => void
  /** Clic en el mapa (marcar el punto a mano). */
  onMapClick?: (point: GeoPointLike) => void
  /** Centro inicial (si no hay datos que encuadrar). */
  center?: GeoPointLike | null
  zoom?: number
  /** Ajusta la vista a lo dibujado cuando cambian las coordenadas (por defecto, sí). */
  fitToData?: boolean
  className?: string
  /** Se llama cuando el mapa no está disponible (error o timeout del estilo, sin WebGL2). */
  onUnavailable?: () => void
}
