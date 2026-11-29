'use client'

// Spec 027 (T020, FR-012, US7): salidas que no son tratamiento. Merma o
// ajuste (justificación obligatoria, ≤ 1000) o entrega a otro gestor (destino
// ≤ 200 y referencia ≤ 100 obligatorios). La cantidad sale del espacio; la
// entrega suma a lo "entregado a otro gestor" del residuo recibido (spec 028).
import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { withdrawPlacement } from 'app/features/admin/storageInventoryApi'
import type { StoragePlacementItem, WithdrawParams, WithdrawType } from 'app/features/admin/storageInventoryTypes'
import { TEXTAREA_CLASS } from '../unload-receptions/receptionFormat'
import { PERSONAL_DATA_HINT, formatQty, inventoryErrorText, lotDetail, lotName, num, parseQuantity, quantityInputValue } from './inventoryFormat'

export interface WithdrawRequest {
  item: StoragePlacementItem
  spaceName: string
  spaceInLiters: boolean
}

const LIMITS = { destination: 200, reference: 100, reason: 1000 }

function FieldError({ id, text }: { id: string; text?: string }) {
  return text ? (
    <p id={id} className="text-xs text-destructive">
      {text}
    </p>
  ) : null
}

export function WithdrawDialog({ request, onClose, onDone }: { request: WithdrawRequest | null; onClose: () => void; onDone: (message: string) => void }) {
  const ids = useId()
  const [type, setType] = useState<WithdrawType>('SHRINKAGE')
  const [kg, setKg] = useState('')
  const [liters, setLiters] = useState('')
  const [destination, setDestination] = useState('')
  const [reference, setReference] = useState('')
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [serverError, setServerError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    if (!request) return
    setType('SHRINKAGE')
    setKg('')
    setLiters('')
    setDestination('')
    setReference('')
    setReason('')
    setErrors({})
    setServerError(null)
  }, [request])

  if (!request) return null
  const storedKg = num(request.item.quantity_kg)
  const storedL = request.item.quantity_l !== null ? num(request.item.quantity_l) : undefined

  async function submit(event: React.FormEvent) {
    event.preventDefault()
    if (!request) return
    const next: Record<string, string> = {}
    const parsedKg = parseQuantity(kg, storedKg, 'kg almacenados en este espacio')
    if ('error' in parsedKg) next.kg = parsedKg.error
    let quantityL: number | undefined
    if (request.spaceInLiters) {
      const parsed = liters.trim() === '' ? { error: 'Indique los litros que salen del espacio.' } : parseQuantity(liters, storedL, 'L almacenados en este espacio')
      if ('error' in parsed) next.liters = parsed.error
      else quantityL = parsed.value
    }
    const text = { destination: destination.trim(), reference: reference.trim(), reason: reason.trim() }
    if (type === 'DELIVERY') {
      if (!text.destination) next.destination = 'Indique el gestor de destino.'
      else if (text.destination.length > LIMITS.destination) next.destination = `Como máximo ${LIMITS.destination} caracteres.`
      if (!text.reference) next.reference = 'Indique la referencia de la entrega.'
      else if (text.reference.length > LIMITS.reference) next.reference = `Como máximo ${LIMITS.reference} caracteres.`
    } else if (!text.reason) next.reason = 'Escriba la justificación.'
    else if (text.reason.length > LIMITS.reason) next.reason = `Como máximo ${LIMITS.reason} caracteres.`
    setErrors(next)
    if (Object.keys(next).length > 0 || 'error' in parsedKg) return

    const params: WithdrawParams = {
      type,
      quantity_kg: parsedKg.value,
      ...(quantityL !== undefined ? { quantity_l: quantityL } : {}),
      ...(type === 'DELIVERY' ? { destination: text.destination, reference: text.reference } : { reason: text.reason }),
    }
    setIsSaving(true)
    setServerError(null)
    try {
      await withdrawPlacement(request.item.placement_uuid, params)
      onDone(
        type === 'DELIVERY'
          ? `Se registró la entrega de ${formatQty(parsedKg.value)} kg a ${text.destination}.`
          : `Se registró la merma de ${formatQty(parsedKg.value)} kg.`
      )
    } catch (err) {
      setServerError(inventoryErrorText(err, 'No se pudo registrar la salida.'))
    } finally {
      setIsSaving(false)
    }
  }

  const describedBy = (key: string) => (errors[key] ? `${ids}-${key}-error` : `${ids}-hint`)

  return (
    <Dialog open onOpenChange={(open) => !open && !isSaving && onClose()}>
      <DialogContent className="sm:max-w-md">
        <form onSubmit={submit} noValidate className="flex flex-col gap-4">
          <DialogHeader>
            <DialogTitle>Sacar del almacenamiento</DialogTitle>
            <DialogDescription>
              <span className="block font-medium text-foreground">{lotName(request.item.lot)}</span>
              <span className="block">{lotDetail(request.item.lot)}</span>
              <span className="block">
                Desde {request.spaceName}: {formatQty(storedKg)} kg{storedL !== undefined ? ` · ${formatQty(storedL)} L` : ''}
              </span>
            </DialogDescription>
          </DialogHeader>

          <fieldset className="flex flex-col gap-1.5">
            <legend className="mb-1 text-sm font-medium">Tipo de salida</legend>
            <label className="flex items-center gap-2 text-sm">
              <input type="radio" name={`${ids}-type`} checked={type === 'SHRINKAGE'} onChange={() => setType('SHRINKAGE')} />
              Merma o ajuste
            </label>
            <label className="flex items-center gap-2 text-sm">
              <input type="radio" name={`${ids}-type`} checked={type === 'DELIVERY'} onChange={() => setType('DELIVERY')} />
              Entrega a otro gestor
            </label>
          </fieldset>

          <div className="flex flex-col gap-1.5">
            <Label htmlFor={`${ids}-kg`} required>
              Cantidad (kg)
            </Label>
            <Input
              id={`${ids}-kg`}
              value={kg}
              inputMode="decimal"
              placeholder={quantityInputValue(storedKg)}
              aria-required="true"
              aria-invalid={errors.kg ? true : undefined}
              aria-describedby={errors.kg ? `${ids}-kg-error` : undefined}
              onChange={(event) => setKg(event.target.value)}
            />
            <FieldError id={`${ids}-kg-error`} text={errors.kg} />
          </div>
          {request.spaceInLiters && (
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`${ids}-l`} required>
                Litros que salen
              </Label>
              <Input
                id={`${ids}-l`}
                value={liters}
                inputMode="decimal"
                aria-required="true"
                aria-invalid={errors.liters ? true : undefined}
                aria-describedby={errors.liters ? `${ids}-liters-error` : undefined}
                onChange={(event) => setLiters(event.target.value)}
              />
              <FieldError id={`${ids}-liters-error`} text={errors.liters} />
            </div>
          )}

          {type === 'DELIVERY' ? (
            <>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor={`${ids}-destination`} required>
                  Gestor de destino
                </Label>
                <Input
                  id={`${ids}-destination`}
                  value={destination}
                  maxLength={LIMITS.destination}
                  aria-required="true"
                  aria-invalid={errors.destination ? true : undefined}
                  aria-describedby={describedBy('destination')}
                  onChange={(event) => setDestination(event.target.value)}
                />
                <FieldError id={`${ids}-destination-error`} text={errors.destination} />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor={`${ids}-reference`} required>
                  Referencia
                </Label>
                <Input
                  id={`${ids}-reference`}
                  value={reference}
                  maxLength={LIMITS.reference}
                  placeholder="Ej.: número de remisión o manifiesto"
                  aria-required="true"
                  aria-invalid={errors.reference ? true : undefined}
                  aria-describedby={describedBy('reference')}
                  onChange={(event) => setReference(event.target.value)}
                />
                <FieldError id={`${ids}-reference-error`} text={errors.reference} />
              </div>
            </>
          ) : (
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`${ids}-reason`} required>
                Justificación
              </Label>
              <textarea
                id={`${ids}-reason`}
                value={reason}
                maxLength={LIMITS.reason}
                rows={3}
                className={TEXTAREA_CLASS}
                aria-required="true"
                aria-invalid={errors.reason ? true : undefined}
                aria-describedby={describedBy('reason')}
                onChange={(event) => setReason(event.target.value)}
              />
              <FieldError id={`${ids}-reason-error`} text={errors.reason} />
            </div>
          )}
          <p id={`${ids}-hint`} className="text-xs text-muted-foreground">
            {PERSONAL_DATA_HINT}
          </p>

          {serverError && (
            <p className="text-sm text-destructive" role="alert">
              {serverError}
            </p>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" disabled={isSaving} onClick={onClose}>
              Cancelar
            </Button>
            <Button type="submit" disabled={isSaving}>
              {isSaving ? 'Guardando…' : 'Registrar salida'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
