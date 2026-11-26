'use client'

import { forwardRef, useCallback, useEffect, useImperativeHandle, useRef, useState } from 'react'
import SignaturePadLibrary from 'signature_pad'
import { Button } from '@/components/ui/button'

export type SignaturePadHandle = {
  isEmpty: () => boolean
  toDataURL: () => string
  clear: () => void
}

export interface SignaturePadProps {
  /** Quién firma, para el nombre accesible: "Área de firma de {roleLabel}". */
  roleLabel: string
  onSave: (dataUrl: string) => void
  isSaving?: boolean
  /** 422 de `signature_png`, mostrado junto al lienzo. */
  error?: string | null
  disabled?: boolean
  /** Texto del botón (por defecto "Guardar firma"); spec 021 lo usa como "Firmar y emitir". */
  saveLabel?: string
}

/**
 * Spec 013 (FR-004, research R10): firma con el dedo o el mouse sobre
 * `signature_pad@5.1.4`. El lienzo se escala por `devicePixelRatio` al montar
 * y al cambiar de tamaño (la librería exige limpiar al redimensionar), y
 * `touch-action: none` evita que el dedo desplace la página en el celular.
 * "Guardar firma" queda deshabilitado mientras no hay trazo; el servidor
 * revalida la imagen (vacía, falsa o demasiado grande -> 422).
 */
export const SignaturePad = forwardRef<SignaturePadHandle, SignaturePadProps>(function SignaturePad(
  { roleLabel, onSave, isSaving = false, error = null, disabled = false, saveLabel = 'Guardar firma' },
  ref
) {
  const canvasRef = useRef<HTMLCanvasElement | null>(null)
  const padRef = useRef<SignaturePadLibrary | null>(null)
  const [hasInk, setHasInk] = useState(false)

  const resize = useCallback(() => {
    const canvas = canvasRef.current
    if (!canvas) return
    const ratio = Math.max(window.devicePixelRatio || 1, 1)
    canvas.width = canvas.offsetWidth * ratio
    canvas.height = canvas.offsetHeight * ratio
    canvas.getContext('2d')?.scale(ratio, ratio)
    padRef.current?.clear()
    setHasInk(false)
  }, [])

  useEffect(() => {
    const canvas = canvasRef.current
    if (!canvas) return
    const pad = new SignaturePadLibrary(canvas)
    padRef.current = pad
    const handleEndStroke = () => setHasInk(!pad.isEmpty())
    pad.addEventListener('endStroke', handleEndStroke)
    resize()
    window.addEventListener('resize', resize)
    return () => {
      window.removeEventListener('resize', resize)
      pad.removeEventListener('endStroke', handleEndStroke)
      pad.off()
      padRef.current = null
    }
  }, [resize])

  function clear() {
    padRef.current?.clear()
    setHasInk(false)
  }

  useImperativeHandle(
    ref,
    () => ({
      isEmpty: () => padRef.current?.isEmpty() ?? true,
      toDataURL: () => padRef.current?.toDataURL('image/png') ?? '',
      clear,
    }),
    []
  )

  function save() {
    const pad = padRef.current
    if (!pad || pad.isEmpty()) return
    onSave(pad.toDataURL('image/png'))
  }

  return (
    <div className="flex max-w-full min-w-0 flex-col gap-2">
      <p className="text-sm text-muted-foreground">Firme con el dedo o el mouse dentro del recuadro</p>
      <canvas
        ref={canvasRef}
        role="img"
        aria-label={`Área de firma de ${roleLabel}`}
        style={{ touchAction: 'none' }}
        className="block h-48 w-full max-w-full rounded-lg border-2 border-dashed border-input bg-white"
      />
      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}
      <div className="flex flex-wrap justify-end gap-2">
        <Button type="button" variant="outline" onClick={clear} disabled={isSaving || disabled}>
          Limpiar
        </Button>
        <Button type="button" onClick={save} disabled={!hasInk || isSaving || disabled}>
          {isSaving ? 'Guardando…' : saveLabel}
        </Button>
      </div>
    </div>
  )
})
