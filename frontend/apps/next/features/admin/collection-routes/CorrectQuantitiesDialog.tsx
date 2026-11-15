'use client'

import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  ApiValidationError,
  ConflictError,
  correctCollectionRouteStopQuantities,
  type CorrectCollectionRouteStopQuantitiesResult,
} from 'app/features/admin/api'
import { REASON_MAX, REASON_MIN, TEXTAREA_CLASS } from './StopExecutionDialog'
import type { EditorPickupStop } from './useCollectionRouteEditor'
import { DECIMAL_INPUT_PROPS, kgInputValue, parseDecimalInput } from '../unload-receptions/receptionFormat'

export interface CorrectQuantitiesDialogProps {
  routeId: number
  version: number
  stop: EditorPickupStop
  onClose: () => void
  /** El editor aplica el recorrido y abre la firma del manifiesto nuevo. */
  onDone: (result: CorrectCollectionRouteStopQuantitiesResult) => void
  /** 409: el padre muestra el aviso de recarga. */
  onConflict?: () => void
}

/**
 * Spec 013 (FR-011, FR-013, US4, RN-195, P2–P4): corregir las cantidades
 * reales de una recolección Recogida antes de "Descargado". Corregir anula el
 * manifiesto vigente (que se conserva con su PDF) y genera uno nuevo para
 * firmar; se avisa antes de enviar. Si el vigente ya tiene alguna firma, el
 * servidor responde `CONFIRM_VOID_REQUIRED` y aquí se pide la confirmación
 * explícita con el número que se anula.
 */
export function CorrectQuantitiesDialog({ routeId, version, stop, onClose, onDone, onConflict }: CorrectQuantitiesDialogProps) {
  const [quantities, setQuantities] = useState<Record<number, string>>(() =>
    Object.fromEntries(stop.items.map((item) => [item.transport_schedule_item_id ?? 0, kgInputValue(item.actual_quantity ?? item.scheduled_quantity)]))
  )
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [confirmation, setConfirmation] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const manifestNumber = stop.manifest_load?.manifest_number

  async function send(confirmVoid: boolean) {
    setError(null)
    if (reason.trim().length < REASON_MIN) {
      setError('Indique el motivo (mínimo 3 caracteres).')
      return
    }
    const items = stop.items.map((item) => ({
      transport_schedule_item_id: item.transport_schedule_item_id ?? 0,
      // T038b (I1): admite la coma decimal de es-CO ("1250,5").
      actual_quantity: parseDecimalInput(quantities[item.transport_schedule_item_id ?? 0]) ?? Number.NaN,
    }))
    if (items.some((item) => !Number.isFinite(item.actual_quantity) || item.actual_quantity < 0 || quantities[item.transport_schedule_item_id] === '')) {
      setError('Indique una cantidad igual o mayor que cero para cada residuo.')
      return
    }

    setIsSaving(true)
    try {
      const result = await correctCollectionRouteStopQuantities(routeId, stop.stop_id ?? 0, {
        expectedVersion: version,
        reason: reason.trim(),
        confirmVoid,
        items,
      })
      onDone(result)
    } catch (caught) {
      if (caught instanceof ConflictError) {
        onConflict?.()
        setError('Otra persona modificó este recorrido. Recargue para ver la versión vigente.')
      } else if (caught instanceof ApiValidationError && caught.body?.code === 'CONFIRM_VOID_REQUIRED') {
        setConfirmation(caught.firstError('confirm_void') ?? `Se anulará el manifiesto ${manifestNumber ?? ''} y habrá que firmar uno nuevo.`)
      } else if (caught instanceof ApiValidationError) {
        setError(Object.values(caught.errors).flat().join(' ') || caught.message)
      } else {
        setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      }
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Corregir cantidades</DialogTitle>
          <DialogDescription>
            {stop.service_request.request_code}
            {stop.generator ? ` · ${stop.generator.legal_name}` : ''}
          </DialogDescription>
        </DialogHeader>
        <form
          noValidate
          className="flex min-h-0 flex-1 flex-col gap-3"
          onSubmit={(event) => {
            event.preventDefault()
            void send(false)
          }}
        >
          <div className="-mx-4 flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-4">
            <p className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-sm">
              {manifestNumber
                ? `Corregir las cantidades anula el manifiesto vigente (${manifestNumber}) y genera uno nuevo para firmar. El anulado se conserva con su PDF.`
                : 'Corregir las cantidades genera un manifiesto nuevo para firmar.'}
            </p>
            {stop.items.map((item) => {
              const id = item.transport_schedule_item_id ?? 0
              const name = item.waste?.name ?? 'Residuo'
              const unit = item.measurement_unit?.code ?? ''
              return (
                <div key={id} className="flex flex-col gap-1.5">
                  <Label htmlFor={`correct-${id}`} required>
                    {`Cantidad real de ${name} (${unit})`}
                  </Label>
                  <Input
                    id={`correct-${id}`}
                    {...DECIMAL_INPUT_PROPS}
                    aria-required="true"
                    disabled={confirmation !== null}
                    value={quantities[id] ?? ''}
                    onChange={(event) => setQuantities((current) => ({ ...current, [id]: event.target.value }))}
                  />
                </div>
              )
            })}
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="correctQuantitiesReason" required>
                Motivo de la corrección
              </Label>
              <textarea
                id="correctQuantitiesReason"
                aria-required="true"
                maxLength={REASON_MAX}
                disabled={confirmation !== null}
                className={TEXTAREA_CLASS}
                value={reason}
                onChange={(event) => setReason(event.target.value)}
              />
            </div>
            {confirmation && (
              <div role="alert" className="flex flex-col gap-2 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
                <span>{confirmation}</span>
              </div>
            )}
            {error && (
              <p className="text-sm text-destructive" role="alert">
                {error}
              </p>
            )}
          </div>
          <DialogFooter className="shrink-0">
            <Button type="button" variant="outline" onClick={onClose} disabled={isSaving}>
              Volver
            </Button>
            {confirmation ? (
              <Button type="button" variant="destructive" disabled={isSaving} onClick={() => void send(true)}>
                {isSaving ? 'Guardando…' : 'Anular y generar uno nuevo'}
              </Button>
            ) : (
              <Button type="submit" disabled={isSaving}>
                {isSaving ? 'Guardando…' : 'Corregir cantidades'}
              </Button>
            )}
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
