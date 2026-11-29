import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { StorageCanvas } from './StorageCanvas'
import type { AreaDraft, DraftLeaf } from './storageGeometry'

function leaf(uid: string, spaceId: number, name: string): DraftLeaf {
  return { type: 'leaf', uid, spaceId, name, heightM: 4, capacity: 1000, unit: 'KG', warnPct: 70, critPct: 90, hasStock: false, stored: 0 }
}

const bodega: AreaDraft = {
  id: 7,
  floorId: 1,
  name: 'Bodega',
  shape: 'RECT',
  x: 1,
  y: 1,
  length: 20,
  width: 12,
  rx: 1,
  ry: 1,
  points: [],
  root: { type: 'split', dir: 'V', at: 8, a: leaf('s-12', 12, 'Oeste'), b: leaf('s-13', 13, 'Este') },
  version: 1,
  dirty: false,
}

const piscina: AreaDraft = { ...bodega, id: 9, name: 'Piscina', shape: 'ELLIPSE', x: 37, y: 11, rx: 6, ry: 4, root: leaf('s-40', 40, 'Piscina') }

function renderCanvas(props: Partial<React.ComponentProps<typeof StorageCanvas>> = {}) {
  const onTargetDown = vi.fn(() => null)
  render(
    <div data-testid="scroll-box">
    <StorageCanvas
      floorName="Piso 1"
      areas={[bodega, piscina]}
      selection={null}
      tool="select"
      editable={false}
      zoom={1}
      overlaps={new Set()}
      onTargetDown={onTargetDown}
      onDragMove={vi.fn()}
      onDragEnd={vi.fn()}
      onNudge={vi.fn()}
      onActivate={vi.fn()}
      onBackgroundDown={vi.fn()}
      {...props}
    />
    </div>
  )
  return { onTargetDown, canvas: screen.getByRole('group', { name: 'Plano de Piso 1' }) }
}

// Spec 027 (T018, R8): el inventario reutiliza el plano de la 026 con la ocupación encima.
describe('StorageCanvas decorado (spec 027 FR-006 FR-016)', () => {
  test('sin decoración todo sigue como en el diseño, con el id del espacio para soltar', () => {
    const { canvas } = renderCanvas()
    const oeste = within(canvas).getByRole('button', { name: 'Espacio Oeste, 8 × 12 m' })
    expect(oeste).toHaveAttribute('data-space-id', '12')
    expect(within(canvas).getByRole('button', { name: /Área Piscina/ })).toHaveAttribute('data-space-id', '40')
  })

  test('colorea por nivel, marca selección y resaltado y cambia las líneas de la etiqueta', () => {
    const decorateLeaf = (item: DraftLeaf) =>
      item.spaceId === 12
        ? { fillClass: 'fill-amber-200', selected: true, highlighted: true, lines: ['75 %', '750 / 1.000 kg'], label: '75 %, alerta amarilla' }
        : item.spaceId === 40
          ? { fillClass: 'fill-red-200', lines: ['95 %'], label: '95 %, alerta roja' }
          : undefined
    const { canvas } = renderCanvas({ decorateLeaf })

    const oeste = within(canvas).getByRole('button', { name: 'Espacio Oeste, 8 × 12 m, 75 %, alerta amarilla' })
    expect(oeste).toHaveClass('fill-amber-200')
    expect(oeste).toHaveAttribute('aria-pressed', 'true')
    expect(oeste).toHaveAttribute('data-highlighted', 'true')
    expect(within(canvas).getByText('75 %')).toBeInTheDocument()
    expect(within(canvas).getByText('750 / 1.000 kg')).toBeInTheDocument()

    const piscinaShape = within(canvas).getByRole('button', { name: /Área Piscina.*95 %, alerta roja/ })
    expect(piscinaShape).toHaveClass('fill-red-200')
    expect(within(canvas).getByText('95 %')).toBeInTheDocument()
  })

  test('el clic avisa si se pidió selección múltiple (Ctrl, Shift o Cmd)', () => {
    const { canvas, onTargetDown } = renderCanvas()
    fireEvent.pointerDown(within(canvas).getByRole('button', { name: /Espacio Este/ }), { pointerId: 1, ctrlKey: true })
    expect(onTargetDown).toHaveBeenLastCalledWith({ kind: 'leaf', areaId: 7, leafUid: 's-13' }, expect.any(Object), { multi: true })
    fireEvent.pointerDown(within(canvas).getByRole('button', { name: /Espacio Este/ }), { pointerId: 1 })
    expect(onTargetDown).toHaveBeenLastCalledWith({ kind: 'leaf', areaId: 7, leafUid: 's-13' }, expect.any(Object), { multi: false })
  })

  describe('plantas grandes', () => {
    const far: AreaDraft = { ...bodega, id: 11, name: 'Lejos', x: 980, y: 900, root: leaf('s-50', 50, 'Patio lejano') }

    test('la cuadrícula es un <pattern> (pocos nodos aunque la planta mida 1.000 m) y se adapta al zoom', () => {
      const { canvas } = renderCanvas({ areas: [bodega, far], zoom: 0.02 })
      expect(canvas.querySelectorAll('pattern').length).toBeGreaterThanOrEqual(2)
      expect(canvas.querySelectorAll('line').length).toBeLessThan(60)
      // A 2 % la cuadrícula va de 50 en 50 m y las reglas de 100 en 100.
      expect(canvas.querySelector('pattern')).toHaveAttribute('width', String(50 * 28 * 0.02))
      expect(within(canvas).getByText('1000')).toBeInTheDocument()
      expect(within(canvas).queryByText('5')).not.toBeInTheDocument()
    })

    function scrollBox() {
      const box = screen.getByTestId('scroll-box')
      let left = 300
      let top = 200
      Object.defineProperty(box, 'scrollLeft', { configurable: true, get: () => left, set: (value: number) => (left = value) })
      Object.defineProperty(box, 'scrollTop', { configurable: true, get: () => top, set: (value: number) => (top = value) })
      return box
    }

    test('espacio + arrastrar desplaza el lienzo sin seleccionar ni arrastrar la forma', () => {
      const { canvas, onTargetDown } = renderCanvas({ editable: true })
      const box = scrollBox()
      fireEvent.keyDown(window, { key: ' ', code: 'Space' })
      expect(canvas).toHaveStyle({ cursor: 'grab' })
      fireEvent.pointerDown(within(canvas).getByRole('button', { name: /Espacio Oeste/ }), { pointerId: 1, button: 0, clientX: 200, clientY: 200 })
      fireEvent.pointerMove(canvas, { pointerId: 1, clientX: 150, clientY: 170 })
      fireEvent.pointerUp(canvas, { pointerId: 1, clientX: 150, clientY: 170 })
      fireEvent.keyUp(window, { key: ' ', code: 'Space' })
      expect(onTargetDown).not.toHaveBeenCalled()
      expect(box.scrollLeft).toBe(350)
      expect(box.scrollTop).toBe(230)
    })

    test('el botón central también desplaza; soltar el espacio vuelve a seleccionar', () => {
      const { canvas, onTargetDown } = renderCanvas({ editable: true })
      const box = scrollBox()
      fireEvent.pointerDown(within(canvas).getByRole('button', { name: /Espacio Este/ }), { pointerId: 2, button: 1, clientX: 100, clientY: 100 })
      fireEvent.pointerMove(canvas, { pointerId: 2, clientX: 140, clientY: 100 })
      fireEvent.pointerUp(canvas, { pointerId: 2 })
      expect(onTargetDown).not.toHaveBeenCalled()
      expect(box.scrollLeft).toBe(260)

      fireEvent.pointerDown(within(canvas).getByRole('button', { name: /Espacio Este/ }), { pointerId: 3, button: 0 })
      expect(onTargetDown).toHaveBeenCalledTimes(1)
    })

    test('escribir un espacio en un campo no activa el desplazamiento', () => {
      const { canvas } = renderCanvas()
      const input = document.createElement('input')
      document.body.appendChild(input)
      fireEvent.keyDown(input, { key: ' ', code: 'Space' })
      expect(canvas).not.toHaveStyle({ cursor: 'grab' })
      input.remove()
    })
  })
})
