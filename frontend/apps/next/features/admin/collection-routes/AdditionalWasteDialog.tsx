'use client'

import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  addAdditionalWaste,
  ConflictError,
  listAdditionalWastes,
  rejectionOf,
  withdrawAdditionalWaste,
  type AddAdditionalWasteResult,
  type AdditionalWasteEligible,
  type AdditionalWasteOptions,
  type AdditionalWasteUnloadStop,
  type CollectionRouteDetail,
} from 'app/features/admin/api'
import { ADDED_ON_SITE_LABEL } from './CollectionRouteStopList'
import { splitRouteErrors } from './routeErrors'
import { REASON_MAX, REASON_MIN, TEXTAREA_CLASS } from './StopExecutionDialog'

function eligibleLabel(option: AdditionalWasteEligible): string {
  const waste = option.waste.code ? `${option.waste.name} (${option.waste.code})` : option.waste.name
  return option.treatment.name ? `${waste} · ${option.treatment.name}` : waste
}

/** Spec 015 (aclaración 16): sin `unload_stop_ids` (respuesta anterior) o sin residuo elegido, todos valen. */
function unloadValidFor(option: AdditionalWasteEligible | null, unloadStopId: number): boolean {
  if (!option || !option.unload_stop_ids) return true
  return option.unload_stop_ids.includes(unloadStopId)
}

const WARNING_TAIL = 'Se puede agregar igual; quedará registrada la advertencia.'

/**
 * Aclaraciones 19 y 24 / FR-031 (T061b, M2): se avisa ANTES de confirmar si la
 * planta del tratamiento aprobado no está en el recorrido o si no es la del
 * descargue elegido. Sin `treatment_plant` (cadena o delegada, D9/D10) solo se
 * sabe `plant_in_route`; el servidor igual devuelve su advertencia al agregar.
 */
export function plantWarningText(option: AdditionalWasteEligible, unload: AdditionalWasteUnloadStop | null): string | null {
  const plant = option.treatment_plant
  if (!option.plant_in_route) {
    return plant
      ? `La planta del tratamiento aprobado (${plant.name}) no es un punto de descargue de este recorrido. ${WARNING_TAIL}`
      : `La planta del tratamiento aprobado no es un punto de descargue de este recorrido. ${WARNING_TAIL}`
  }
  if (plant && unload && unload.branch.id !== plant.id) {
    return `La planta del tratamiento aprobado (${plant.name}) no es la del descargue elegido (${unload.branch.name}). ${WARNING_TAIL}`
  }
  return null
}

function errorText(error: unknown): string {
  const rejected = rejectionOf(error)
  if (rejected) return rejected.message
  const errors = splitRouteErrors(error)
  return [...errors.general, ...Object.values(errors.fields)].join(' ') || 'Error inesperado.'
}

export interface AdditionalWasteDialogProps {
  routeId: number
  version: number
  stopId: number
  /** p. ej. "SOL-2026-0812 · Clínica Norte". */
  stopLabel: string
  onClose: () => void
  /** 201: el padre aplica el recorrido y muestra `warnings` (planta, capacidad). */
  onDone: (result: AddAdditionalWasteResult) => void
  onConflict?: () => void
}

/**
 * Spec 014 (US5, FR-028 a FR-032, aclaraciones 16–20): Logística agrega en
 * el punto un residuo del Generador que no estaba en la solicitud, antes de
 * marcar Recogido. Solo lista los elegibles que da el servidor y los
 * descargues válidos (`unload_stops`; hoy, el descargue de esta recolección).
 * La aclaración 24 (elegir otro descargue posterior) está pausada.
 */
export function AdditionalWasteDialog({ routeId, version, stopId, stopLabel, onClose, onDone, onConflict }: AdditionalWasteDialogProps) {
  const [options, setOptions] = useState<AdditionalWasteOptions | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [approvalId, setApprovalId] = useState<string | null>(null)
  const [unloadStopId, setUnloadStopId] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    let cancelled = false
    listAdditionalWastes(routeId, stopId)
      .then((loaded) => {
        if (cancelled) return
        setOptions(loaded)
        // Un único descargue válido: se propone.
        if (loaded.unload_stops.length === 1) setUnloadStopId(String(loaded.unload_stops[0]!.id))
      })
      .catch((caught) => {
        if (!cancelled) setLoadError(errorText(caught))
      })
    return () => {
      cancelled = true
    }
  }, [routeId, stopId])

  const wasteItems = (options?.eligible ?? []).map((option) => ({ value: String(option.waste_treatment_approval_id), label: eligibleLabel(option) }))
  const selected = options?.eligible.find((option) => String(option.waste_treatment_approval_id) === approvalId) ?? null
  const unloadItems = (options?.unload_stops ?? []).map((unload) => ({
    value: String(unload.id),
    label: `Parada ${unload.stop_sequence} · ${unload.branch.name}`,
    disabled: !unloadValidFor(selected, unload.id),
  }))
  const noValidUnloadForWaste = selected !== null && unloadItems.length > 0 && unloadItems.every((item) => item.disabled)
  const selectedUnload = options?.unload_stops.find((unload) => String(unload.id) === unloadStopId) ?? null
  const plantWarning = selected ? plantWarningText(selected, selectedUnload) : null
  const noEligible = options !== null && options.eligible.length === 0
  const noUnload = options !== null && options.unload_stops.length === 0

  // Spec 015 (aclaración 16): al elegir el residuo, el descargue elegido que
  // no sea válido para él se limpia; si queda uno solo válido, se propone.
  function handleWasteChange(value: string | null) {
    setApprovalId(value)
    const option = options?.eligible.find((candidate) => String(candidate.waste_treatment_approval_id) === value) ?? null
    const valid = (options?.unload_stops ?? []).filter((unload) => unloadValidFor(option, unload.id))
    setUnloadStopId((current) => {
      if (current !== null && valid.some((unload) => String(unload.id) === current)) return current
      return valid.length === 1 ? String(valid[0]!.id) : null
    })
  }

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setError(null)
    if (!approvalId) {
      setError('Elija el residuo.')
      return
    }
    if (!unloadStopId) {
      setError('Elija el punto de descargue.')
      return
    }
    setIsSaving(true)
    try {
      const result = await addAdditionalWaste(routeId, stopId, {
        expectedVersion: version,
        wasteTreatmentApprovalId: Number(approvalId),
        unloadStopId: Number(unloadStopId),
      })
      onDone(result)
    } catch (caught) {
      if (caught instanceof ConflictError) onConflict?.()
      else setError(errorText(caught))
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Agregar residuo adicional</DialogTitle>
          <DialogDescription>{stopLabel}</DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} noValidate className="flex min-h-0 flex-1 flex-col gap-3">
          <div className="-mx-4 flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-4">
            <p className="text-xs text-muted-foreground">
              {`Solo residuos de este Generador con declaración aprobada y evaluación técnica vigente con la misma contraparte del servicio. Quedará marcado "${ADDED_ON_SITE_LABEL}" y entra al manifiesto al marcar Recogido.`}
            </p>
            {loadError && (
              <p className="text-sm text-destructive" role="alert">
                {loadError}
              </p>
            )}
            {options === null && !loadError && <p className="text-sm text-muted-foreground">Cargando residuos…</p>}
            {noEligible && <p className="text-sm">No hay residuos de este Generador que se puedan agregar en este punto.</p>}
            {noUnload && <p className="text-sm">Esta recolección no tiene un punto de descargue válido en el recorrido.</p>}
            {options !== null && !noEligible && (
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="additionalWasteApproval" required>
                  Residuo
                </Label>
                <Select items={wasteItems} value={approvalId} onValueChange={(value) => handleWasteChange((value as string) ?? null)}>
                  <SelectTrigger id="additionalWasteApproval" aria-label="Residuo" className="w-full">
                    <SelectValue placeholder="Elija un residuo" />
                  </SelectTrigger>
                  <SelectContent>
                    {wasteItems.map((item) => (
                      <SelectItem key={item.value} value={item.value}>
                        {item.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
            {noValidUnloadForWaste && (
              <p className="text-sm text-destructive" role="alert">
                Ningún punto de descargue del recorrido es válido para este residuo: su tratamiento aprobado es de la planta de otro gestor.
              </p>
            )}
            {options !== null && !noUnload && !noEligible && !noValidUnloadForWaste && (
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="additionalWasteUnloadStop" required>
                  Punto de descargue
                </Label>
                <Select items={unloadItems} value={unloadStopId} onValueChange={(value) => setUnloadStopId((value as string) ?? null)}>
                  <SelectTrigger id="additionalWasteUnloadStop" aria-label="Punto de descargue" className="w-full">
                    <SelectValue placeholder="Elija el descargue" />
                  </SelectTrigger>
                  <SelectContent>
                    {unloadItems.map((item) => (
                      <SelectItem key={item.value} value={item.value} disabled={item.disabled}>
                        {item.label}
                        {item.disabled && <span className="text-xs text-muted-foreground"> (no válido para este residuo)</span>}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
            {/* Aclaración 19 / FR-031: se permite igual, con advertencia. */}
            {plantWarning && (
              <p
                role="status"
                aria-label="Advertencia de planta"
                className="rounded-lg border border-amber-500/60 bg-amber-50 p-2 text-sm dark:bg-amber-950/30"
              >
                {plantWarning}
              </p>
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
            <Button type="submit" disabled={isSaving || options === null || noEligible || noUnload || noValidUnloadForWaste}>
              {isSaving ? 'Agregando…' : 'Agregar residuo'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

export interface WithdrawAdditionalWasteDialogProps {
  routeId: number
  version: number
  stopId: number
  /** `waste_service_request_item_id` del residuo agregado. */
  itemId: number
  wasteName: string
  onClose: () => void
  onDone: (route: CollectionRouteDetail) => void
  onConflict?: () => void
}

/**
 * Spec 014 (US5, FR-035): retirar un residuo agregado por error, antes de
 * Recogido, con motivo. Queda en el historial de la solicitud como retirado.
 */
export function WithdrawAdditionalWasteDialog({ routeId, version, stopId, itemId, wasteName, onClose, onDone, onConflict }: WithdrawAdditionalWasteDialogProps) {
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setError(null)
    const trimmed = reason.trim()
    if (trimmed.length < REASON_MIN) {
      setError('Indique el motivo (mínimo 3 caracteres).')
      return
    }
    setIsSaving(true)
    try {
      const result = await withdrawAdditionalWaste(routeId, stopId, itemId, { expectedVersion: version, reason: trimmed })
      onDone(result.collection_route)
    } catch (caught) {
      if (caught instanceof ConflictError) onConflict?.()
      else setError(errorText(caught))
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Retirar residuo adicional</DialogTitle>
          <DialogDescription>
            {wasteName}. Sale de la carga del punto y de la Solicitud de Descargue; en la solicitud de servicio queda como retirado.
          </DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} noValidate className="flex flex-col gap-3">
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="withdrawAdditionalWasteReason" required>
              Motivo
            </Label>
            <textarea
              id="withdrawAdditionalWasteReason"
              aria-required="true"
              maxLength={REASON_MAX}
              className={TEXTAREA_CLASS}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
            />
          </div>
          {error && (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={isSaving}>
              Volver
            </Button>
            <Button type="submit" variant="destructive" disabled={isSaving}>
              {isSaving ? 'Retirando…' : 'Retirar residuo'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
