import { act, fireEvent, render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import * as terraDraw from 'terra-draw'
import { resetTerraDrawMock, type TerraDraw as FakeTerraDraw } from '../../../test/mocks/terra-draw'
import { AreaSelectTool } from './AreaSelectTool'

const FakeDraw = terraDraw.TerraDraw as unknown as typeof FakeTerraDraw

function lastDraw(): FakeTerraDraw {
  const draw = FakeDraw.instances.at(-1)
  if (!draw) throw new Error('No se creó terra-draw')
  return draw
}

const ring = [
  [-74.2, 4.5],
  [-74.0, 4.5],
  [-74.0, 4.7],
  [-74.2, 4.7],
  [-74.2, 4.5],
]

// Spec 012b (US5, FR-013, T103): selección por área con terra-draw (mockeado).
describe('AreaSelectTool', () => {
  beforeEach(() => resetTerraDrawMock())

  test('arranca terra-draw sobre el mapa con los modos rectángulo y polígono', () => {
    render(<AreaSelectTool map={{}} onAreaSelect={vi.fn()} />)
    const draw = lastDraw()
    expect(draw.started).toBe(true)
    const modes = (draw.options.modes as Array<{ mode: string }>).map((mode) => mode.mode)
    expect(modes).toEqual(expect.arrayContaining(['rectangle', 'polygon']))
  })

  test('modo rectángulo: al terminar emite el anillo por onAreaSelect', () => {
    const onAreaSelect = vi.fn()
    render(<AreaSelectTool map={{}} onAreaSelect={onAreaSelect} />)
    fireEvent.click(screen.getByRole('button', { name: 'Dibujar rectángulo' }))
    const draw = lastDraw()
    expect(draw.mode).toBe('rectangle')
    expect(screen.getByRole('button', { name: 'Dibujar rectángulo' })).toHaveAttribute('aria-pressed', 'true')
    act(() => draw.finishDrawing(ring))
    expect(onAreaSelect).toHaveBeenCalledWith(ring)
  })

  test('modo polígono y un solo dibujo vigente', () => {
    const onAreaSelect = vi.fn()
    render(<AreaSelectTool map={{}} onAreaSelect={onAreaSelect} />)
    fireEvent.click(screen.getByRole('button', { name: 'Dibujar polígono' }))
    const draw = lastDraw()
    expect(draw.mode).toBe('polygon')
    act(() => draw.finishDrawing(ring))
    act(() => draw.finishDrawing(ring))
    expect(draw.getSnapshot()).toHaveLength(1)
    expect(onAreaSelect).toHaveBeenCalledTimes(2)
  })

  test('"Limpiar área" quita el dibujo y avisa', () => {
    const onClear = vi.fn()
    render(<AreaSelectTool map={{}} onAreaSelect={vi.fn()} onClear={onClear} />)
    const draw = lastDraw()
    act(() => draw.finishDrawing(ring))
    fireEvent.click(screen.getByRole('button', { name: 'Limpiar área' }))
    expect(draw.getSnapshot()).toHaveLength(0)
    expect(onClear).toHaveBeenCalled()
  })

  test('los controles son botones nativos (accesibles por teclado)', () => {
    render(<AreaSelectTool map={{}} onAreaSelect={vi.fn()} />)
    for (const name of ['Dibujar rectángulo', 'Dibujar polígono', 'Limpiar área']) {
      const button = screen.getByRole('button', { name })
      expect(button.tagName).toBe('BUTTON')
      button.focus()
      expect(button).toHaveFocus()
    }
  })

  test('al desmontar detiene terra-draw', () => {
    const { unmount } = render(<AreaSelectTool map={{}} onAreaSelect={vi.fn()} />)
    const draw = lastDraw()
    unmount()
    expect(draw.started).toBe(false)
  })

  // Hallazgo navegador 012b (B): si el mapa ya se removió, no revienta al desmontar.
  test('al desmontar con el mapa ya removido no lanza error', () => {
    const map = { _removed: false }
    const { unmount } = render(<AreaSelectTool map={map} onAreaSelect={vi.fn()} />)
    act(() => lastDraw().finishDrawing(ring))
    map._removed = true
    expect(() => unmount()).not.toThrow()
  })
})
