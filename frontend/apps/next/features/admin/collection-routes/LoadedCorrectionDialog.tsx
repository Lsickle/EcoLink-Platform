'use client'

import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, ForbiddenError, NotFoundError } from 'app/lib/api-client'
import { correctLoadedQuantity, listLoadedQuantityHistory, receivedLotRejectionOf } from 'app/features/admin/receivedLotsApi'
import type { QuantityHistoryEntry } from 'app/features/admin/receivedLotsTypes'
import { QuantityHistoryTable } from '../service-requests/QuantityHistoryTable'
import { DECIMAL_INPUT_PROPS, TEXTAREA_CLASS, formatKg, kgInputValue, parseDecimalInput } from '../unload-receptions/receptionFormat'
import type { EditorPickupStop } from './useCollectionRouteEditor'

const REASON_MAX = 1000
const VALUE_MAX = 999_999_999.999
const REASON_REQUIRED_MESSAGE = 'Escriba el motivo de la corrección.'

function errorText(error: unknown, fallback: string): string {
  if (error instanceof ForbiddenError) return error.message || 'No tiene permiso para corregir la cargada.'
  if (error instanceof NotFoundError) return 'El residuo no es de esta parada o ya no existe.'
  const rejection = receivedLotRejectionOf(error)
  if (rejection?.code === 'STOP_NOT_COLLECTED') return 'Solo se corrige la cargada de una parada Recogida o Descargada.'
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : fallback
}

/**
 * Spec 028 (T021, Clarification 21, FR-024): el Administrador del
 * transportador (o el staff) corrige la cantidad cargada de un residuo desde
 * la parada de recolección, con motivo, y ve el historial de esa etapa. No
 * expone nada más de la solicitud. El backend decide el acceso (403).
 */
export function LoadedCorrectionDialog({
  routeId,
  stop,
  onClose,
  onDone,
}: {
  routeId: number
  stop: EditorPickupStop
  onClose: () => void
  onDone: (message: string) => void
}) {
  const id = useId()
  // Solo los ítems que el backend deja corregir (`can_correct_loaded`).
  const items = stop.items.filter((item) => item.transport_schedule_item_id !== null && item.can_correct_loaded)
  const options = items.map((item) => ({ value: String(item.transport_schedule_item_id), label: item.waste?.name ?? 'Residuo' }))
  const [selected, setSelected] = useState<number | null>(items.length === 1 ? items[0]!.transport_schedule_item_id : null)
  const [history, setHistory] = useState<QuantityHistoryEntry[] | null>(null)
  const [historyError, setHistoryError] = useState<string | null>(null)
  const [value, setValue] = useState('')
  const [reason, setReason] = useState('')
  const [fieldErrors, setFieldErrors] = useState<{ item?: string; value?: string; reason?: string }>({})
  const [error, setError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const stopId = stop.stop_id

  useEffect(() => {
    if (selected === null || stopId === null) return
    let cancelled = false
    setHistory(null)
    setHistoryError(null)
    listLoadedQuantityHistory(routeId, stopId, selected)
      .then((entries) => {
        if (cancelled) return
        setHistory(entries)
        // El valor vigente: el último del historial de la cargada.
        const last = entries.at(-1)
        setValue(kgInputValue(last?.new_kg ?? null))
      })
      .catch((caught) => {
        if (!cancelled) setHistoryError(errorText(caught, 'No se pudo cargar el historial.'))
      })
    return () => {
      cancelled = true
    }
  }, [routeId, stopId, selected])

  const selectedItem = items.find((item) => item.transport_schedule_item_id === selected) ?? null

  async function submit() {
    const parsed = parseDecimalInput(value)
    const trimmed = reason.trim()
    const problems: typeof fieldErrors = {}
    if (!selectedItem) problems.item = 'Elija el residuo.'
    if (parsed === null) problems.value = 'Escriba la cantidad cargada en kg, por ejemplo 47,5.'
    else if (parsed < 0 || parsed > VALUE_MAX) problems.value = 'El valor debe estar entre 0 y 999.999.999,999 kg.'
    if (trimmed === '') problems.reason = REASON_REQUIRED_MESSAGE
    setFieldErrors(problems)
    setError(null)
    if (Object.keys(problems).length > 0 || !selectedItem || parsed === null || stopId === null || selected === null) return
    setIsWorking(true)
    try {
      const result = await correctLoadedQuantity(routeId, stopId, selected, { value_kg: parsed, reason: trimmed })
      onDone(`Cargada corregida: ${selectedItem.waste?.name ?? 'residuo'}, ${formatKg(result.loaded_kg ?? parsed)}.`)
    } catch (caught) {
      setError(errorText(caught, 'No se pudo corregir la cargada.'))
    } finally {
      setIsWorking(false)
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && !isWorking && onClose()}>
      <DialogContent className="sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{`Corregir cargada · ${stop.service_request.request_code}`}</DialogTitle>
          <DialogDescription>
            Corrige la cantidad cargada del residuo en el resumen de la solicitud. Queda en el historial con su motivo y no cambia el manifiesto
            firmado.
          </DialogDescription>
        </DialogHeader>
        <div className="flex flex-col gap-3">
          <div className="flex flex-col gap-1.5">
            <Label required>Residuo</Label>
            <Select
              items={options}
              value={selected !== null ? String(selected) : null}
              disabled={isWorking}
              onValueChange={(next) => {
                setSelected(next ? Number(next) : null)
                setFieldErrors((previous) => ({ ...previous, item: undefined }))
                setError(null)
              }}
            >
              <SelectTrigger aria-label="Residuo" className="w-full">
                <SelectValue placeholder="Elegir residuo" />
              </SelectTrigger>
              <SelectContent>
                {options.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {fieldErrors.item && <p className="text-xs text-destructive">{fieldErrors.item}</p>}
          </div>

          {selected !== null && (
            <section aria-label="Historial de la cargada" className="flex flex-col gap-1.5">
              <span className="text-sm font-medium">Historial de la cargada</span>
              {historyError ? (
                <p className="text-sm text-destructive">{historyError}</p>
              ) : history === null ? (
                <EcoLinkSpinner />
              ) : (
                <QuantityHistoryTable entries={history} />
              )}
            </section>
          )}

          <div className="flex flex-col gap-1.5">
            <Label htmlFor={`${id}-value`} required>
              Cargada corregida (kg)
            </Label>
            <Input
              id={`${id}-value`}
              {...DECIMAL_INPUT_PROPS}
              aria-required="true"
              aria-invalid={Boolean(fieldErrors.value)}
              className="w-40 text-right tabular-nums"
              value={value}
              disabled={isWorking}
              onChange={(event) => {
                setValue(event.target.value)
                setFieldErrors((previous) => ({ ...previous, value: undefined }))
              }}
            />
            {fieldErrors.value && <p className="text-xs text-destructive">{fieldErrors.value}</p>}
          </div>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor={`${id}-reason`} required>
              Motivo
            </Label>
            <textarea
              id={`${id}-reason`}
              aria-required="true"
              aria-invalid={Boolean(fieldErrors.reason)}
              aria-describedby={`${id}-reason-help`}
              maxLength={REASON_MAX}
              className={TEXTAREA_CLASS}
              value={reason}
              disabled={isWorking}
              onChange={(event) => {
                setReason(event.target.value)
                setFieldErrors((previous) => ({ ...previous, reason: undefined }))
              }}
            />
            <p id={`${id}-reason-help`} className="text-xs text-muted-foreground">
              No incluya datos personales (nombres, cédulas, teléfonos). Queda registrado y no se puede borrar.
            </p>
            {fieldErrors.reason && <p className="text-xs text-destructive">{fieldErrors.reason}</p>}
          </div>
          {error && (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}
        </div>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={isWorking} onClick={onClose}>
            Cancelar
          </Button>
          <Button type="button" disabled={isWorking} onClick={() => void submit()}>
            {isWorking ? 'Guardando…' : 'Guardar corrección'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
