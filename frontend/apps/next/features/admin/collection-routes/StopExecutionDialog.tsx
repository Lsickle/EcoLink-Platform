'use client'

import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  collectCollectionRouteStop,
  notCollectedCollectionRouteStop,
  type CollectionRouteDetail,
} from 'app/features/admin/api'
import { splitRouteErrors } from './routeErrors'
import type { EditorPickupStop } from './useCollectionRouteEditor'
import { DECIMAL_INPUT_PROPS, kgInputValue, parseDecimalInput } from '../unload-receptions/receptionFormat'

export const TEXTAREA_CLASS =
  'min-h-24 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50'

export const REASON_MIN = 3
export const REASON_MAX = 2000

export interface StopExecutionDialogProps {
  mode: 'collect' | 'not_collected'
  routeId: number
  version: number
  stop: EditorPickupStop
  onClose: () => void
  onDone: (route: CollectionRouteDetail) => void
  /** 409: el padre muestra el aviso de recarga. */
  onConflict?: () => void
}

/**
 * Propuesta de la cantidad real: la ya registrada o la programada. T061b (M1):
 * el residuo agregado en el punto (spec 014, US5) no tiene cantidad programada
 * real (llega en 0): va vacío para exigir su peso; 0 solo si se escribe.
 */
function initialQuantity(item: EditorPickupStop['items'][number]): string {
  if (item.actual_quantity !== null && item.actual_quantity !== undefined) return kgInputValue(item.actual_quantity)
  if (item.added_on_site) return ''
  return kgInputValue(item.scheduled_quantity)
}

/**
 * Spec 012 (US6, FR-028): marcar una recolección Recogido, con la cantidad
 * real de cada residuo (propuesta: la programada), o No recogido con motivo
 * obligatorio (sus residuos vuelven a pendientes y se avisa al Generador).
 */
export function StopExecutionDialog({ mode, routeId, version, stop, onClose, onDone, onConflict }: StopExecutionDialogProps) {
  const [quantities, setQuantities] = useState<Record<number, string>>(() =>
    Object.fromEntries(stop.items.map((item) => [item.transport_schedule_item_id ?? 0, initialQuantity(item)]))
  )
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setError(null)

    if (mode === 'not_collected' && reason.trim().length < REASON_MIN) {
      setError('Indique el motivo (mínimo 3 caracteres).')
      return
    }

    const items = stop.items.map((item) => ({
      transport_schedule_item_id: item.transport_schedule_item_id ?? 0,
      // T038b (I1): admite la coma decimal de es-CO ("1250,5").
      actual_quantity: parseDecimalInput(quantities[item.transport_schedule_item_id ?? 0]) ?? Number.NaN,
    }))
    if (mode === 'collect' && items.some((item) => !Number.isFinite(item.actual_quantity) || item.actual_quantity < 0 || (quantities[item.transport_schedule_item_id] ?? '').trim() === '')) {
      setError('Indique una cantidad igual o mayor que cero para cada residuo.')
      return
    }

    setIsSaving(true)
    try {
      const result =
        mode === 'collect'
          ? await collectCollectionRouteStop(routeId, stop.stop_id ?? 0, { expectedVersion: version, items })
          : await notCollectedCollectionRouteStop(routeId, stop.stop_id ?? 0, { expectedVersion: version, reason: reason.trim() })
      onDone(result.collection_route)
    } catch (caught) {
      const errors = splitRouteErrors(caught)
      if (errors.general.some((message) => message.startsWith('Otra persona'))) onConflict?.()
      setError([...errors.general, ...Object.values(errors.fields), ...Object.values(errors.stops).flat()].join(' '))
    } finally {
      setIsSaving(false)
    }
  }

  const title = mode === 'collect' ? 'Marcar recogido' : 'Marcar no recogido'

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      {/* Hallazgo navegador 012b (A): con muchos residuos el cuerpo hace scroll y el pie queda visible. */}
      <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>
            {stop.service_request.request_code}
            {stop.generator ? ` · ${stop.generator.legal_name}` : ''}
          </DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} noValidate className="flex min-h-0 flex-1 flex-col gap-3">
          <div className="-mx-4 flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-4">
          {mode === 'collect' && (
            // Spec 013 (FR-001): el manifiesto sale con estas cantidades reales.
            <p className="text-xs text-muted-foreground">Al marcarla Recogido se genera el manifiesto de cargue para firmar en pantalla.</p>
          )}
          {mode === 'collect' ? (
            stop.items.map((item) => {
              const id = item.transport_schedule_item_id ?? 0
              const unit = item.measurement_unit?.code ?? ''
              const name = item.waste?.name ?? 'Residuo'
              return (
                <div key={id} className="flex flex-col gap-1.5">
                  <Label htmlFor={`actual-${id}`} required>
                    {`Cantidad real de ${name} (${unit})`}
                  </Label>
                  <Input
                    id={`actual-${id}`}
                    {...DECIMAL_INPUT_PROPS}
                    aria-required="true"
                    value={quantities[id] ?? ''}
                    onChange={(event) => setQuantities((current) => ({ ...current, [id]: event.target.value }))}
                  />
                  {/* Spec 014 (US5, FR-033): el residuo agregado en el punto se pesa como los demás. */}
                  {item.added_on_site && <span className="text-xs text-sky-800 dark:text-sky-300">Incluido en sitio a solicitud del Generador</span>}
                </div>
              )
            })
          ) : (
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="notCollectedReason" required>
                Motivo
              </Label>
              <textarea
                id="notCollectedReason"
                aria-required="true"
                maxLength={REASON_MAX}
                className={TEXTAREA_CLASS}
                value={reason}
                onChange={(event) => setReason(event.target.value)}
              />
              <p className="text-xs text-muted-foreground">Los residuos vuelven a pendientes y se avisa al Generador.</p>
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
            <Button type="submit" variant={mode === 'collect' ? 'default' : 'destructive'} disabled={isSaving}>
              {isSaving ? 'Guardando…' : title}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
