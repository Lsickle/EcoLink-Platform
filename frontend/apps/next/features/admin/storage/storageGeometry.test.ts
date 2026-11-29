import { describe, expect, test } from 'vitest'
import {
  areaBounds,
  boundsOverlap,
  canvasExtent,
  edgeScrollDelta,
  formatZoom,
  gridSteps,
  zoomIn,
  zoomOut,
  ZOOM_MIN,
  dimensionChain,
  dividerRange,
  dividersOf,
  fitZoom,
  formatMeters,
  insertVertex,
  layoutLeaves,
  linesIn,
  minRectSize,
  moveDivider,
  moveVertex,
  normalizePolygon,
  polygonArea,
  polygonIsSimple,
  polygonSides,
  removeDivider,
  removeVertex,
  segmentsIntersect,
  changedStockLeaves,
  dividerLocked,
  splitCapacity,
  splitLeaf,
  thresholdError,
  ellipseArea,
  MAX_SPACES_PER_AREA,
  type AreaDraft,
  type DraftLeaf,
  type DraftNode,
  type DraftSplit,
} from './storageGeometry'

function leaf(uid: string, overrides: Partial<DraftLeaf> = {}): DraftLeaf {
  return {
    type: 'leaf',
    uid,
    spaceId: null,
    name: uid,
    heightM: 4,
    capacity: 1000,
    unit: 'KG',
    warnPct: 70,
    critPct: 90,
    hasStock: false,
    stored: 0,
    ...overrides,
  }
}

const full = (w: number, h: number) => ({ x: 0, y: 0, w, h })

// Bodega del prototipo: 20 × 12, corte vertical a 8 y el lado este cortado en horizontal a 5.
function bodega(): DraftNode {
  return {
    type: 'split',
    dir: 'V',
    at: 8,
    a: leaf('liquidos'),
    b: { type: 'split', dir: 'H', at: 5, a: leaf('solidos'), b: leaf('recepcion') },
  }
}

describe('storageGeometry (spec 026 T011)', () => {
  test('spec 026 FR-003 layoutLeaves ubica cada espacio con posiciones absolutas desde la esquina del área', () => {
    const cells = layoutLeaves(bodega(), full(20, 12)).map(({ leaf: l, r, path }) => [l.uid, r, path])
    expect(cells).toEqual([
      ['liquidos', { x: 0, y: 0, w: 8, h: 12 }, 'a'],
      ['solidos', { x: 8, y: 0, w: 12, h: 5 }, 'ba'],
      ['recepcion', { x: 8, y: 5, w: 12, h: 7 }, 'bb'],
    ])
  })

  test('spec 026 FR-003 dividersOf y linesIn listan las líneas con el rectángulo que cortan', () => {
    expect(dividersOf(bodega(), full(20, 12)).map(({ dir, at, r, path }) => [dir, at, r, path])).toEqual([
      ['V', 8, { x: 0, y: 0, w: 20, h: 12 }, ''],
      ['H', 5, { x: 8, y: 0, w: 12, h: 12 }, 'b'],
    ])
    expect(linesIn(bodega(), 'V')).toEqual([8])
    expect(linesIn(bodega(), 'H')).toEqual([5])
  })

  test('spec 026 FR-007 dimensionChain arma la cadena de cotas con los extremos', () => {
    expect(dimensionChain(bodega(), 20, 12)).toEqual({ xs: [0, 8, 20], ys: [0, 5, 12] })
    expect(dimensionChain(leaf('x'), 10, 6)).toEqual({ xs: [0, 10], ys: [0, 6] })
  })

  test('spec 026 US1-3 splitLeaf corta en el punto del clic ajustado a 1 m y hereda alto, unidad y umbrales', () => {
    const root = leaf('bodega', { name: 'Bodega RESPEL', capacity: 20000, heightM: 5, unit: 'KG', warnPct: 60, critPct: 85 })
    const result = splitLeaf(root, '', full(20, 12), 'V', 7.6, ['tmp-1', 'tmp-2'])
    if ('error' in result) throw new Error(result.error)
    expect(result.at).toBe(8)
    const split = result.root as DraftSplit
    expect(split).toMatchObject({ type: 'split', dir: 'V', at: 8 })
    expect(split.a).toMatchObject({ uid: 'tmp-1', spaceId: null, name: 'Bodega RESPEL oeste', heightM: 5, unit: 'KG', warnPct: 60, critPct: 85 })
    expect(split.b).toMatchObject({ uid: 'tmp-2', name: 'Bodega RESPEL este' })
    // FR-005: capacidad repartida en proporción a la superficie (8/20 y 12/20).
    expect((split.a as DraftLeaf).capacity).toBe(8000)
    expect((split.b as DraftLeaf).capacity).toBe(12000)
    expect(split.origin).toEqual(root)

    const horizontal = splitLeaf(root, '', full(20, 12), 'H', 0.2, ['tmp-3', 'tmp-4'])
    if ('error' in horizontal) throw new Error(horizontal.error)
    // Nunca deja un espacio de menos de 1 m.
    expect(horizontal.at).toBe(1)
    expect(((horizontal.root as DraftSplit).a as DraftLeaf).name).toBe('Bodega RESPEL norte')
    expect(((horizontal.root as DraftSplit).b as DraftLeaf).name).toBe('Bodega RESPEL sur')
  })

  test('spec 026 US1-3 FR-009 no divide espacios de menos de 2 m ni con residuos', () => {
    expect(splitLeaf(leaf('x'), '', full(1, 8), 'V', 0.5, ['a', 'b'])).toEqual({
      error: 'El espacio mide menos de 2 m en esa dirección: no se puede dividir.',
    })
    expect(splitLeaf(leaf('x', { hasStock: true }), '', full(10, 8), 'V', 5, ['a', 'b'])).toEqual({
      error: 'Este espacio tiene residuos almacenados: primero hay que vaciarlo para dividirlo.',
    })
    // Divide una hoja interna sin tocar las demás.
    const nested = splitLeaf(bodega(), 'ba', full(20, 12), 'V', 14, ['n1', 'n2'])
    if ('error' in nested) throw new Error(nested.error)
    expect(layoutLeaves(nested.root, full(20, 12)).map(({ leaf: l }) => l.uid)).toEqual(['liquidos', 'n1', 'n2', 'recepcion'])
  })

  test('spec 026 límite técnico: un área no pasa de 100 espacios', () => {
    expect(MAX_SPACES_PER_AREA).toBe(100)
    // Árbol con 100 hojas en columnas de 1 m sobre un área de 200 m.
    let root: DraftNode = leaf('l-0')
    for (let i = 1; i < 100; i++) {
      const result = splitLeaf(root, 'b'.repeat(i - 1), full(200, 4), 'V', i, [`p-${i}`, `l-${i}`])
      if ('error' in result) throw new Error(result.error)
      root = result.root
    }
    expect(layoutLeaves(root, full(200, 4))).toHaveLength(100)
    expect(splitLeaf(root, 'b'.repeat(99), full(200, 4), 'V', 150, ['x', 'y'])).toEqual({ error: 'El área no puede tener más de 100 espacios.' })
  })

  test('spec 026 FR-005 splitCapacity reparte en proporción y nunca deja un lado en 0', () => {
    expect(splitCapacity(20000, 8 / 20)).toEqual([8000, 12000])
    expect(splitCapacity(5000, 1 / 3)).toEqual([1667, 3333])
    expect(splitCapacity(1, 1 / 10)).toEqual([0.1, 0.9])
  })

  test('spec 026 US1-4 dividerRange no deja espacios de menos de 1 m ni cruza otras líneas', () => {
    const root = bodega()
    expect(dividerRange(root as DraftSplit, full(20, 12))).toEqual({ lo: 1, hi: 19 })
    // Con otra vertical dentro del lado este (a 14), la de 8 no pasa de 13.
    const withInner = splitLeaf(root, 'ba', full(20, 12), 'V', 14, ['n1', 'n2'])
    if ('error' in withInner) throw new Error(withInner.error)
    expect(dividerRange(withInner.root as DraftSplit, full(20, 12))).toEqual({ lo: 1, hi: 13 })

    const moved = moveDivider(withInner.root, '', 30, full(20, 12))
    expect((moved as DraftSplit).at).toBe(13)
    expect((moveDivider(withInner.root, '', 3.4, full(20, 12)) as DraftSplit).at).toBe(3)
  })

  test('spec 026 FR-005 al mover una línea recién creada la capacidad sigue la superficie mientras no se edite', () => {
    const created = splitLeaf(leaf('b', { capacity: 20000 }), '', full(20, 12), 'V', 10, ['tmp-1', 'tmp-2'])
    if ('error' in created) throw new Error(created.error)
    const moved = moveDivider(created.root, '', 8, full(20, 12)) as DraftSplit
    expect((moved.a as DraftLeaf).capacity).toBe(8000)
    expect((moved.b as DraftLeaf).capacity).toBe(12000)

    const edited: DraftSplit = { ...(created.root as DraftSplit), a: { ...((created.root as DraftSplit).a as DraftLeaf), capacity: 500, autoCapacity: false } }
    const kept = moveDivider(edited, '', 8, full(20, 12)) as DraftSplit
    expect((kept.a as DraftLeaf).capacity).toBe(500)
  })

  test('spec 026 US1-5 removeDivider une los espacios; si la línea se creó en la sesión vuelve al espacio original', () => {
    const original = leaf('s-12', { spaceId: 12, name: 'Bodega', capacity: 20000 })
    const created = splitLeaf(original, '', full(20, 12), 'V', 8, ['tmp-1', 'tmp-2'])
    if ('error' in created) throw new Error(created.error)
    expect(removeDivider(created.root, '', 'tmp-9')).toEqual({ root: original })

    // Línea que venía del servidor: un espacio nuevo con la suma de capacidades y los datos del primero.
    const merged = removeDivider(
      { type: 'split', dir: 'V', at: 8, a: leaf('s-1', { spaceId: 1, name: 'Oeste', capacity: 300 }), b: leaf('s-2', { spaceId: 2, capacity: 700 }) },
      '',
      'tmp-9'
    )
    expect(merged).toEqual({ root: leaf('tmp-9', { name: 'Oeste', capacity: 1000 }) })

    // FR-009: no se une un espacio con residuos.
    expect(
      removeDivider({ type: 'split', dir: 'V', at: 8, a: leaf('s-1', { hasStock: true }), b: leaf('s-2') }, '', 'tmp-9')
    ).toEqual({ error: 'Uno de los espacios tiene residuos: vacíalo antes de quitar la línea.' })
  })

  test('spec 026 US1-6 minRectSize da el mínimo de largo y ancho por las divisiones internas', () => {
    expect(minRectSize(bodega(), 'V')).toBe(9)
    expect(minRectSize(bodega(), 'H')).toBe(6)
    expect(minRectSize(leaf('x'), 'V')).toBe(1)
  })

  test('spec 026 FR-009 changedStockLeaves: la celda de un espacio con residuos no cambia de posición ni de medidas', () => {
    const before: DraftNode = { type: 'split', dir: 'V', at: 8, a: leaf('a', { hasStock: true }), b: leaf('b') }
    expect(changedStockLeaves(before, full(20, 12), moveDivider(before, '', 6, full(20, 12)), full(20, 12)).map((l) => l.uid)).toEqual(['a'])
    // Revisión de seguridad: tampoco crece.
    expect(changedStockLeaves(before, full(20, 12), moveDivider(before, '', 10, full(20, 12)), full(20, 12)).map((l) => l.uid)).toEqual(['a'])
    // Cambiar el largo solo afecta al espacio de la derecha (sin residuos).
    expect(changedStockLeaves(before, full(20, 12), before, full(24, 12))).toEqual([])
    expect(changedStockLeaves(before, full(20, 12), before, full(20, 14)).map((l) => l.uid)).toEqual(['a'])
  })

  test('spec 026 FR-009 dividerLocked: una línea que toca un espacio con residuos no se mueve', () => {
    const root: DraftNode = {
      type: 'split',
      dir: 'V',
      at: 8,
      a: leaf('a'),
      b: { type: 'split', dir: 'H', at: 5, a: leaf('b', { hasStock: true }), b: leaf('c') },
    }
    const [vertical, horizontal] = dividersOf(root, full(20, 12))
    // La vertical toca a "b" (su borde izquierdo está en 8).
    expect(dividerLocked(vertical.split, vertical.r)).toBe(true)
    expect(dividerLocked(horizontal.split, horizontal.r)).toBe(true)
    const free: DraftNode = { ...root, b: { type: 'split', dir: 'H', at: 5, a: leaf('b'), b: leaf('c') } } as DraftNode
    expect(dividerLocked(dividersOf(free, full(20, 12))[0].split, full(20, 12))).toBe(false)
  })

  test('spec 026 US2-1 polígono: superficie, lados y cruces', () => {
    const patio: Array<[number, number]> = [[0, 0], [16, 0], [16, 5], [24, 5], [24, 10], [0, 10]]
    expect(polygonArea(patio)).toBe(200)
    expect(polygonSides(patio)).toEqual([16, 5, 8, 5, 24, 10])
    expect(polygonSides([[0, 0], [3, 4], [0, 4]])[0]).toBe(5)
    expect(polygonIsSimple(patio)).toBe(true)
    // Moño: los lados se cruzan.
    expect(polygonIsSimple([[0, 0], [4, 4], [4, 0], [0, 4]])).toBe(false)
    // Vértice repetido o pliegue sobre el mismo lado.
    expect(polygonIsSimple([[0, 0], [0, 0], [4, 0], [0, 4]])).toBe(false)
    expect(polygonIsSimple([[0, 0], [4, 0], [2, 0]])).toBe(false)
    expect(segmentsIntersect([0, 0], [4, 4], [0, 4], [4, 0])).toBe(true)
    expect(segmentsIntersect([0, 0], [1, 0], [2, 0], [3, 0])).toBe(false)
  })

  test('spec 026 US2-1 US2-2 mover, agregar y quitar vértices sin cruces ni menos de 3', () => {
    const square: Array<[number, number]> = [[0, 0], [4, 0], [4, 4], [0, 4]]
    expect(moveVertex(square, 2, [6.4, 5.6])).toEqual([[0, 0], [4, 0], [6, 6], [0, 4]])
    // Cruzaría los lados: se rechaza.
    expect(moveVertex(square, 2, [2, -2])).toBeNull()
    expect(insertVertex(square, 0)).toEqual([[0, 0], [2, 0], [4, 0], [4, 4], [0, 4]])
    // Lado de 1 m: el punto medio ajustado cae sobre un vértice.
    expect(insertVertex([[0, 0], [1, 0], [1, 1]], 0)).toBeNull()
    expect(removeVertex(square, 1)).toEqual([[0, 0], [4, 4], [0, 4]])
    expect(removeVertex([[0, 0], [4, 0], [0, 4]], 1)).toBeNull()
  })

  test('spec 026 FR-002 normalizePolygon deja los vértices relativos desde 0 y el área en coordenadas ≥ 0', () => {
    expect(normalizePolygon(5, 5, [[-2, 1], [4, 1], [4, 6]])).toEqual({ x: 3, y: 6, points: [[0, 0], [6, 0], [6, 5]] })
    // Si queda a la izquierda del origen del piso, la forma se desplaza entera (no se deforma).
    expect(normalizePolygon(1, 0, [[-3, 0], [2, 0], [2, 2]])).toEqual({ x: 0, y: 0, points: [[0, 0], [5, 0], [5, 2]] })
  })

  test('spec 026 US2-3 FR-008 elipse: superficie con π', () => {
    expect(ellipseArea(6, 4)).toBeCloseTo(75.398, 2)
  })

  test('spec 026 FR-004 US3-1 umbrales: amarillo < rojo ≤ 100', () => {
    expect(thresholdError(70, 90)).toBeNull()
    expect(thresholdError(90, 90)).toBe('La alerta amarilla debe ser menor que la roja, y la roja como máximo 100 %.')
    expect(thresholdError(70, 101)).not.toBeNull()
    expect(thresholdError(0, 50)).not.toBeNull()
    expect(thresholdError(70.5, 90)).not.toBeNull()
  })

  test('spec 026 FR-006 límites, zoom ajustado al ancho y superposición', () => {
    const rect = { shape: 'RECT', x: 1, y: 1, length: 20, width: 12 } as AreaDraft
    const ellipse = { shape: 'ELLIPSE', x: 37, y: 11, rx: 6, ry: 4 } as AreaDraft
    const poly = { shape: 'POLYGON', x: 1, y: 16, points: [[0, 0], [24, 0], [0, 10]] } as AreaDraft
    expect(areaBounds(rect)).toEqual({ x1: 1, y1: 1, x2: 21, y2: 13 })
    expect(areaBounds(ellipse)).toEqual({ x1: 31, y1: 7, x2: 43, y2: 15 })
    expect(areaBounds(poly)).toEqual({ x1: 1, y1: 16, x2: 25, y2: 26 })
    expect(canvasExtent([rect, ellipse, poly])).toEqual({ maxX: 49, maxY: 32 })
    expect(canvasExtent([])).toEqual({ maxX: 40, maxY: 28 })
    expect(boundsOverlap(areaBounds(rect), areaBounds(poly))).toBe(false)
    expect(boundsOverlap(areaBounds(rect), { x1: 20, y1: 12, x2: 22, y2: 14 })).toBe(true)
    // Bordes que se tocan no son superposición.
    expect(boundsOverlap(areaBounds(rect), { x1: 21, y1: 1, x2: 25, y2: 5 })).toBe(false)
    expect(fitZoom(1000, 49)).toBe(0.65)
    expect(fitZoom(0, 49)).toBe(1)
    expect(fitZoom(5000, 40)).toBe(1.25)
  })

  test('formatMeters usa formato colombiano y un decimal solo si hace falta', () => {
    expect(formatMeters(20000)).toBe('20.000')
    expect(formatMeters(5.4)).toBe('5,4')
    expect(formatMeters(Math.hypot(3, 3))).toBe('4,2')
  })

  describe('plantas grandes (cientos de metros)', () => {
    test('la cuadrícula pasa a 5, 10, 50 o 100 m para no quedar a menos de 8 px; las reglas a ≥ 40 px', () => {
      // A 100 % un metro son 28 px.
      expect(gridSteps(1)).toEqual({ minor: 1, major: 5, label: 5 })
      expect(gridSteps(0.25)).toEqual({ minor: 5, major: 10, label: 10 })
      expect(gridSteps(0.05)).toEqual({ minor: 10, major: 50, label: 50 })
      expect(gridSteps(0.02)).toEqual({ minor: 50, major: 100, label: 100 })
      // Por debajo del mínimo (por si acaso): 50 m siguen a ≥ 8 px y la regla pasa a 500.
      expect(gridSteps(0.008)).toEqual({ minor: 50, major: 100, label: 500 })
      // Al acercar, la regla no baja de 5 m.
      expect(gridSteps(2.5)).toEqual({ minor: 1, major: 5, label: 5 })
    })

    test('zoom mínimo bajo (≈2 %) y "ajustar al ancho" sin tope del 50 %', () => {
      expect(ZOOM_MIN).toBe(0.02)
      // Planta de 1.000 m en 1.000 px: 1000 / (1004 × 28) ≈ 3,6 %.
      expect(fitZoom(1000, 1000)).toBe(0.035)
      expect(fitZoom(100, 1000)).toBe(ZOOM_MIN)
      expect(fitZoom(1000, 49)).toBe(0.65)
    })

    test('los botones +/− multiplican, con pasos útiles a zoom bajo, y respetan los límites', () => {
      expect(zoomIn(1)).toBe(1.25)
      expect(zoomOut(1)).toBe(0.8)
      expect(zoomOut(0.025)).toBe(0.02)
      expect(zoomOut(0.02)).toBe(0.02)
      expect(zoomIn(2.4)).toBe(2.5)
      expect(zoomIn(0.035)).toBeCloseTo(0.04375, 5)
      expect(formatZoom(1)).toBe('100 %')
      expect(formatZoom(0.035)).toBe('3,5 %')
      expect(formatZoom(0.65)).toBe('65 %')
    })

    test('el lienzo crece con el área hasta 1.000 m (sin tope por lo visible)', () => {
      const far = { shape: 'RECT', x: 300, y: 280, length: 20, width: 12 } as AreaDraft
      expect(canvasExtent([far])).toEqual({ maxX: 326, maxY: 298 })
    })

    test('al arrastrar cerca del borde del contenedor se desplaza hacia ese lado', () => {
      const rect = { left: 100, top: 50, right: 900, bottom: 650 }
      expect(edgeScrollDelta({ x: 500, y: 300 }, rect)).toEqual({ dx: 0, dy: 0 })
      const right = edgeScrollDelta({ x: 895, y: 300 }, rect)
      expect(right.dx).toBeGreaterThan(0)
      expect(right.dy).toBe(0)
      expect(edgeScrollDelta({ x: 500, y: 52 }, rect).dy).toBeLessThan(0)
      // Más allá del borde (con el puntero capturado) va a la velocidad máxima.
      expect(edgeScrollDelta({ x: 1200, y: 300 }, rect).dx).toBe(edgeScrollDelta({ x: 950, y: 300 }, rect).dx)
    })
  })
})
