'use client'

/**
 * Spec 012b (US5, FR-013, R2, T104): selección por área (rectángulo o
 * polígono) con terra-draw. ÚNICO archivo que importa `terra-draw` y su
 * adaptador. Lo monta `GeoMapClient` cuando el mapa ya cargó; hacia afuera
 * solo sale el anillo `[lng, lat][]` (props neutrales). El filtrado de
 * puntos dentro del área lo hace la pantalla con `pointInPolygon`.
 *
 * Accesibilidad: los controles son botones nativos; la selección por clic
 * en la lista sigue siendo la vía principal con teclado.
 */
import { useEffect, useRef, useState } from 'react'
import { TerraDraw, TerraDrawPolygonMode, TerraDrawRectangleMode } from 'terra-draw'
import { TerraDrawMapLibreGLAdapter } from 'terra-draw-maplibre-gl-adapter'
import { Button } from '@/components/ui/button'
import type { GeoAreaRing } from './types'

type DrawMode = 'rectangle' | 'polygon'

/** MapLibre marca `_removed` en `remove()` (no hay equivalente público). */
function isMapRemoved(map: unknown): boolean {
  return Boolean((map as { _removed?: boolean } | null)?._removed)
}

export function AreaSelectTool({
  map,
  onAreaSelect,
  onClear,
  registerTeardown,
}: {
  /** Instancia de MapLibre (solo la pasa `GeoMapClient`). */
  map: unknown
  onAreaSelect: (ring: GeoAreaRing) => void
  onClear?: () => void
  /**
   * Hallazgo navegador 012b (B): `GeoMapClient` registra aquí cómo detener
   * terra-draw ANTES de `map.remove()` (al desmontar, React limpia primero el
   * efecto del padre). Devuelve la función para anular el registro.
   */
  registerTeardown?: (teardown: () => void) => () => void
}) {
  const drawRef = useRef<TerraDraw | null>(null)
  const [mode, setMode] = useState<DrawMode | null>(null)
  const callbacks = useRef({ onAreaSelect, onClear })
  useEffect(() => {
    callbacks.current = { onAreaSelect, onClear }
  })

  useEffect(() => {
    const draw = new TerraDraw({
      adapter: new TerraDrawMapLibreGLAdapter({ map: map as never }),
      modes: [new TerraDrawRectangleMode(), new TerraDrawPolygonMode()],
    })
    draw.start()
    draw.on('finish', (id) => {
      const feature = draw.getSnapshotFeature(id)
      if (!feature || feature.geometry.type !== 'Polygon') return
      // Un solo dibujo vigente: el nuevo reemplaza al anterior.
      const others = draw.getSnapshot().filter((candidate) => candidate.id !== id).map((candidate) => candidate.id as string)
      if (others.length > 0) draw.removeFeatures(others)
      const ring = (feature.geometry.coordinates[0] ?? []).map((position) => [position[0], position[1]] as [number, number])
      callbacks.current.onAreaSelect(ring)
    })
    drawRef.current = draw
    let stopped = false
    const stop = () => {
      if (stopped) return
      stopped = true
      drawRef.current = null
      // Si el mapa ya se removió, terra-draw no tiene dónde limpiar sus capas.
      if (isMapRemoved(map)) return
      try {
        draw.stop()
      } catch {
        // El mapa se está desmontando: no hay nada que limpiar.
      }
    }
    const unregister = registerTeardown?.(stop)
    return () => {
      unregister?.()
      stop()
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- registerTeardown es estable (ref del padre).
  }, [map])

  function choose(next: DrawMode) {
    drawRef.current?.setMode(next)
    setMode(next)
  }

  function clear() {
    drawRef.current?.clear()
    drawRef.current?.setMode('static')
    setMode(null)
    callbacks.current.onClear?.()
  }

  return (
    <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Seleccionar por área">
      <Button type="button" size="sm" variant={mode === 'rectangle' ? 'default' : 'outline'} aria-pressed={mode === 'rectangle'} onClick={() => choose('rectangle')}>
        Dibujar rectángulo
      </Button>
      <Button type="button" size="sm" variant={mode === 'polygon' ? 'default' : 'outline'} aria-pressed={mode === 'polygon'} onClick={() => choose('polygon')}>
        Dibujar polígono
      </Button>
      <Button type="button" size="sm" variant="ghost" onClick={clear}>
        Limpiar área
      </Button>
      {mode === 'polygon' && <span className="text-xs text-muted-foreground">Haga clic en cada vértice y cierre en el primero.</span>}
      {mode === 'rectangle' && <span className="text-xs text-muted-foreground">Haga clic en una esquina y luego en la opuesta.</span>}
    </div>
  )
}
