/**
 * Spec 012b (R2, T039): `maplibre-gl` falso para Vitest (jsdom no tiene
 * WebGL2). Registra fuentes, capas, `setData`, `fitBounds` y los manejadores
 * de eventos, y permite dispararlos desde el test con `fire()`.
 */
import { vi } from 'vitest'

type Handler = (event?: unknown) => void

export const setWorkerUrl = vi.fn()

export class LngLatBounds {
  sw: [number, number] | null = null
  ne: [number, number] | null = null
  extend(point: [number, number] | { lng: number; lat: number }) {
    const [lng, lat] = Array.isArray(point) ? point : [point.lng, point.lat]
    this.sw = this.sw ? [Math.min(this.sw[0], lng), Math.min(this.sw[1], lat)] : [lng, lat]
    this.ne = this.ne ? [Math.max(this.ne[0], lng), Math.max(this.ne[1], lat)] : [lng, lat]
    return this
  }
  isEmpty() {
    return this.sw === null
  }
  toArray() {
    return [this.sw, this.ne]
  }
}

export class FakeSource {
  data: unknown
  constructor(public readonly spec: Record<string, unknown>) {
    this.data = spec.data
  }
  setData = vi.fn((data: unknown) => {
    this.data = data
  })
  getClusterExpansionZoom = vi.fn(async () => 12)
}

export class Map {
  static instances: Map[] = []
  options: Record<string, unknown>
  sources: Record<string, FakeSource> = {}
  layers: Array<Record<string, unknown>> = []
  handlers: Array<{ type: string; layer: string | null; handler: Handler }> = []
  controls: unknown[] = []
  removed = false
  /** Como el MapLibre real: `remove()` marca `_removed`. */
  _removed = false
  loaded = false
  canvas = { style: { cursor: '' } }

  constructor(options: Record<string, unknown>) {
    this.options = options
    Map.instances.push(this)
  }

  on(type: string, layerOrHandler: string | Handler, maybeHandler?: Handler) {
    if (typeof layerOrHandler === 'function') this.handlers.push({ type, layer: null, handler: layerOrHandler })
    else this.handlers.push({ type, layer: layerOrHandler, handler: maybeHandler as Handler })
    return this
  }
  once(type: string, handler: Handler) {
    return this.on(type, handler)
  }
  off() {
    return this
  }
  /** Solo para tests: dispara un evento (global o de una capa). */
  fire(type: string, event?: unknown, layer: string | null = null) {
    if (type === 'load') this.loaded = true
    for (const entry of this.handlers.filter((candidate) => candidate.type === type && candidate.layer === layer)) {
      entry.handler(event)
    }
  }
  addSource = vi.fn((id: string, spec: Record<string, unknown>) => {
    this.sources[id] = new FakeSource(spec)
    return this
  })
  getSource = vi.fn((id: string) => this.sources[id])
  addLayer = vi.fn((layer: Record<string, unknown>) => {
    this.layers.push(layer)
    return this
  })
  getLayer = vi.fn((id: string) => this.layers.find((layer) => layer.id === id))
  setFilter = vi.fn()
  setPaintProperty = vi.fn()
  fitBounds = vi.fn()
  easeTo = vi.fn()
  jumpTo = vi.fn()
  flyTo = vi.fn()
  resize = vi.fn()
  addControl = vi.fn((control: unknown) => {
    this.controls.push(control)
    return this
  })
  isStyleLoaded = vi.fn(() => this.loaded)
  getCanvas = vi.fn(() => this.canvas)
  getContainer = vi.fn(() => this.options.container)
  remove = vi.fn(() => {
    this.removed = true
    this._removed = true
  })
}

export class Marker {
  static instances: Marker[] = []
  lngLat: { lng: number; lat: number } = { lng: 0, lat: 0 }
  handlers: Record<string, Handler[]> = {}
  removed = false
  constructor(public readonly options: Record<string, unknown> = {}) {
    Marker.instances.push(this)
  }
  setLngLat(value: [number, number] | { lng: number; lat: number }) {
    this.lngLat = Array.isArray(value) ? { lng: value[0], lat: value[1] } : value
    return this
  }
  getLngLat() {
    return this.lngLat
  }
  addTo() {
    return this
  }
  on(type: string, handler: Handler) {
    ;(this.handlers[type] ??= []).push(handler)
    return this
  }
  /** Solo para tests. */
  fire(type: string) {
    for (const handler of this.handlers[type] ?? []) handler()
  }
  remove() {
    this.removed = true
    return this
  }
}

export class NavigationControl {
  constructor(public readonly options: Record<string, unknown> = {}) {}
}

export class AttributionControl {
  constructor(public readonly options: Record<string, unknown> = {}) {}
}

export function resetMapLibreMock() {
  Map.instances = []
  Marker.instances = []
  setWorkerUrl.mockClear()
}
