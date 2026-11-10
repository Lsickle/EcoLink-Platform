/**
 * Spec 012b (US5, T039): `terra-draw` falso. `finishDrawing()` emite un
 * `Feature<Polygon>` como al terminar un rectángulo o un polígono.
 */
type Listener = (...args: unknown[]) => void

type FakeFeature = { id: string; geometry: { type: 'Polygon'; coordinates: number[][][] }; properties: Record<string, unknown> }

export class TerraDraw {
  static instances: TerraDraw[] = []
  listeners: Record<string, Listener[]> = {}
  mode = 'static'
  started = false
  features: FakeFeature[] = []
  constructor(public readonly options: Record<string, unknown>) {
    TerraDraw.instances.push(this)
  }
  start() {
    this.started = true
    for (const listener of this.listeners.ready ?? []) listener()
  }
  stop() {
    // Como el terra-draw real: al detenerse limpia sus capas con `setData` sobre
    // el mapa; si el mapa ya se removió, revienta (hallazgo navegador 012b, B).
    const adapter = this.options.adapter as { options?: { map?: { _removed?: boolean } } } | undefined
    if (adapter?.options?.map?._removed) throw new TypeError("Cannot read properties of undefined (reading 'setData')")
    this.started = false
  }
  setMode(mode: string) {
    this.mode = mode
  }
  getMode() {
    return this.mode
  }
  clear() {
    this.features = []
  }
  on(event: string, listener: Listener) {
    ;(this.listeners[event] ??= []).push(listener)
  }
  off() {}
  getSnapshot() {
    return this.features
  }
  getSnapshotFeature(id: string) {
    return this.features.find((feature) => feature.id === id)
  }
  removeFeatures(ids: string[]) {
    this.features = this.features.filter((feature) => !ids.includes(feature.id))
  }
  /** Solo para tests: termina un dibujo con este anillo `[lng, lat][]`. */
  finishDrawing(ring: number[][]) {
    const id = `feature-${this.features.length + 1}`
    this.features.push({ id, geometry: { type: 'Polygon', coordinates: [ring] }, properties: { mode: this.mode } })
    for (const listener of this.listeners.finish ?? []) listener(id, { mode: this.mode, action: 'draw' })
  }
}

function mode(name: string) {
  return class {
    mode = name
    constructor(public readonly options: Record<string, unknown> = {}) {}
  }
}

export const TerraDrawRectangleMode = mode('rectangle')
export const TerraDrawPolygonMode = mode('polygon')
export const TerraDrawSelectMode = mode('select')
export const TerraDrawRenderMode = mode('render')

export class TerraDrawMapLibreGLAdapter {
  constructor(public readonly options: Record<string, unknown>) {}
}

export function resetTerraDrawMock() {
  TerraDraw.instances = []
}
