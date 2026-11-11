import { act, fireEvent, render, screen } from '@testing-library/react'
import { createRef } from 'react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { SignaturePad, type SignaturePadHandle } from './SignaturePad'

// Spec 013 (T067, research R10): jsdom no tiene canvas real, así que la
// librería se reemplaza por un doble que guarda sus listeners.
const padInstances: Array<{
  clear: ReturnType<typeof vi.fn>
  isEmpty: ReturnType<typeof vi.fn>
  toDataURL: ReturnType<typeof vi.fn>
  off: ReturnType<typeof vi.fn>
  listeners: Record<string, Array<() => void>>
  canvas: HTMLCanvasElement
}> = []

vi.mock('signature_pad', () => {
  class FakeSignaturePad {
    clear = vi.fn()
    isEmpty = vi.fn(() => true)
    toDataURL = vi.fn(() => 'data:image/png;base64,FIRMA')
    off = vi.fn()
    listeners: Record<string, Array<() => void>> = {}
    canvas: HTMLCanvasElement
    constructor(canvas: HTMLCanvasElement) {
      this.canvas = canvas
      padInstances.push(this)
    }
    addEventListener(type: string, listener: () => void) {
      ;(this.listeners[type] ??= []).push(listener)
    }
    removeEventListener() {}
  }
  return { default: FakeSignaturePad }
})

const scaleMock = vi.fn()

function lastPad() {
  const pad = padInstances.at(-1)
  if (!pad) throw new Error('SignaturePad no se creó')
  return pad
}

function drawStroke() {
  const pad = lastPad()
  pad.isEmpty.mockReturnValue(false)
  act(() => pad.listeners.endStroke?.forEach((listener) => listener()))
}

describe('SignaturePad (T067, R10)', () => {
  beforeEach(() => {
    padInstances.length = 0
    scaleMock.mockReset()
    Object.defineProperty(window, 'devicePixelRatio', { configurable: true, value: 2 })
    Object.defineProperty(HTMLCanvasElement.prototype, 'offsetWidth', { configurable: true, get: () => 300 })
    Object.defineProperty(HTMLCanvasElement.prototype, 'offsetHeight', { configurable: true, get: () => 100 })
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ scale: scaleMock } as unknown as CanvasRenderingContext2D)
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  test('escala el lienzo por devicePixelRatio al montar y al cambiar de tamaño', () => {
    render(<SignaturePad roleLabel="encargado del Generador" onSave={vi.fn()} />)
    const canvas = screen.getByRole('img', { name: 'Área de firma de encargado del Generador' }) as HTMLCanvasElement
    expect(canvas.width).toBe(600)
    expect(canvas.height).toBe(200)
    expect(scaleMock).toHaveBeenCalledWith(2, 2)

    Object.defineProperty(window, 'devicePixelRatio', { configurable: true, value: 3 })
    lastPad().clear.mockClear()
    act(() => {
      window.dispatchEvent(new Event('resize'))
    })
    expect(canvas.width).toBe(900)
    expect(canvas.height).toBe(300)
    // Limitación conocida de la librería: al redimensionar se limpia.
    expect(lastPad().clear).toHaveBeenCalled()
  })

  test('"Guardar firma" queda deshabilitado mientras no hay trazo', () => {
    render(<SignaturePad roleLabel="conductor" onSave={vi.fn()} />)
    expect(screen.getByRole('button', { name: 'Guardar firma' })).toBeDisabled()
    drawStroke()
    expect(screen.getByRole('button', { name: 'Guardar firma' })).toBeEnabled()
  })

  test('"Limpiar" llama a clear() y vuelve a deshabilitar el guardado', () => {
    render(<SignaturePad roleLabel="conductor" onSave={vi.fn()} />)
    drawStroke()
    lastPad().clear.mockClear()
    lastPad().isEmpty.mockReturnValue(true)
    fireEvent.click(screen.getByRole('button', { name: 'Limpiar' }))
    expect(lastPad().clear).toHaveBeenCalledTimes(1)
    expect(screen.getByRole('button', { name: 'Guardar firma' })).toBeDisabled()
  })

  test('instrucción visible y touch-action: none para que el dedo no desplace la página', () => {
    render(<SignaturePad roleLabel="conductor" onSave={vi.fn()} />)
    expect(screen.getByText('Firme con el dedo o el mouse dentro del recuadro')).toBeInTheDocument()
    expect(screen.getByRole('img', { name: 'Área de firma de conductor' })).toHaveStyle({ touchAction: 'none' })
    // El lienzo ocupa el 100 % del ancho disponible, sin desbordar (390 px).
    expect(screen.getByRole('img', { name: 'Área de firma de conductor' }).className).toMatch(/\bw-full\b.*\bmax-w-full\b|\bmax-w-full\b.*\bw-full\b/)
  })

  test('toDataURL("image/png") llega a onSave', () => {
    const onSave = vi.fn()
    render(<SignaturePad roleLabel="conductor" onSave={onSave} />)
    drawStroke()
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(lastPad().toDataURL).toHaveBeenCalledWith('image/png')
    expect(onSave).toHaveBeenCalledWith('data:image/png;base64,FIRMA')
  })

  test('expone { isEmpty, toDataURL, clear } por ref', () => {
    const ref = createRef<SignaturePadHandle>()
    render(<SignaturePad ref={ref} roleLabel="conductor" onSave={vi.fn()} />)
    expect(ref.current?.isEmpty()).toBe(true)
    expect(ref.current?.toDataURL()).toBe('data:image/png;base64,FIRMA')
    act(() => ref.current?.clear())
    expect(lastPad().clear).toHaveBeenCalled()
  })

  test('muestra el error del servidor junto al lienzo y deshabilita mientras guarda', () => {
    render(<SignaturePad roleLabel="conductor" onSave={vi.fn()} error="Dibuje la firma dentro del recuadro." isSaving />)
    expect(screen.getByRole('alert')).toHaveTextContent('Dibuje la firma dentro del recuadro.')
    drawStroke()
    expect(screen.getByRole('button', { name: 'Guardando…' })).toBeDisabled()
  })
})
