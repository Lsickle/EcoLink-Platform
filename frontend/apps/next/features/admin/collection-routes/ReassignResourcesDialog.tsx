'use client'

import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  ApiValidationError,
  ConflictError,
  reassignCollectionRoute,
  rejectionOf,
  type CollectionRouteDetail,
  type CollectionRouteRejection,
  type ReassignCollectionRouteParams,
  type ReassignCollectionRouteResult,
} from 'app/features/admin/api'
import { CrewAccountBlock } from './CrewAccountBlock'
import { NONE, type RouteResources } from './RouteHeaderFields'
import { REASON_MAX, REASON_MIN, TEXTAREA_CLASS } from './StopExecutionDialog'

/** Lo que el diálogo necesita del recorrido (detalle completo). */
export type ReassignRoute = Pick<CollectionRouteDetail, 'id' | 'version' | 'status' | 'vehicle' | 'max_load_kg'> & {
  driver: { id: number; person: { full_name: string | null } | null } | null
  assistant: { id: number; person: { full_name: string | null } | null } | null
}

/** Aclaración 19 (Ley 1581): el motivo lo ve Logística y la auditoría. */
export const SENSITIVE_DATA_NOTICE = 'No incluyas datos de salud ni información personal sensible.'

const RESOURCE_FIELDS = ['vehicle_id', 'transport_personnel_id', 'assistant_personnel_id', 'reason'] as const

type Item = { value: string; label: string; disabled?: boolean }

export interface ReassignResourcesDialogProps {
  route: ReassignRoute
  /** Las mismas fuentes que la cabecera del editor (`useRouteResources`). */
  resources: RouteResources
  onClose: () => void
  onDone: (result: ReassignCollectionRouteResult) => void
  /** 409: el padre muestra el aviso de recarga. */
  onConflict?: () => void
}

function personName(personnel: { id: number; person: { full_name: string | null } | null }): string {
  return personnel.person?.full_name ?? `Ficha ${personnel.id}`
}

function formatKg(value: number): string {
  return `${value.toLocaleString('es-CO', { maximumFractionDigits: 2 })} kg`
}

/**
 * Spec 016 (T022; US1, US3, US4; FR-001, FR-002, FR-006, FR-009; contracts
 * "POST /collection-routes/{route}/reassign"): acción rápida para cambiar el
 * vehículo, el conductor o el auxiliar sin abrir el editor completo.
 *
 *   - Confirmado: motivo opcional; no crea tramo.
 *   - En ruta: motivo obligatorio; con vehículo nuevo es un transbordo, sin
 *     él un cambio de tripulación (hora del servidor).
 *
 * Solo se envía lo que cambió; "Sin auxiliar" manda `null`. La capacidad
 * solo advierte (FR-002); las advertencias del servidor las muestra el
 * padre con `onDone`. 422 `CREW_ACCOUNT_REQUIRED` lista quién no tiene
 * cuenta (aclaración 9: toda la tripulación resultante).
 */
export function ReassignResourcesDialog({ route, resources, onClose, onDone, onConflict }: ReassignResourcesDialogProps) {
  const initial = {
    vehicleId: route.vehicle ? String(route.vehicle.id) : null,
    driverId: route.driver ? String(route.driver.id) : null,
    assistantId: route.assistant ? String(route.assistant.id) : NONE,
  }
  const [vehicleId, setVehicleId] = useState<string | null>(initial.vehicleId)
  const [driverId, setDriverId] = useState<string | null>(initial.driverId)
  const [assistantId, setAssistantId] = useState<string>(initial.assistantId)
  const [reason, setReason] = useState('')
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const [crewBlock, setCrewBlock] = useState<CollectionRouteRejection | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  const inRoute = route.status?.code === 'EJEC'
  const resourcesLoaded = !resources.isLoading && !resources.error
  const missingSuffix = resourcesLoaded ? ' (no disponible)' : ''

  const vehicleItems: Item[] = resources.vehicles.map((vehicle) => ({
    value: String(vehicle.id),
    label: vehicle.is_assignable
      ? `${vehicle.plate_number}${vehicle.vehicle_type ? ` · ${vehicle.vehicle_type.name}` : ''}`
      : `${vehicle.plate_number} (no disponible)`,
    disabled: !vehicle.is_assignable,
  }))
  if (route.vehicle && !vehicleItems.some((item) => item.value === String(route.vehicle?.id))) {
    vehicleItems.unshift({ value: String(route.vehicle.id), label: `${route.vehicle.plate_number}${missingSuffix}` })
  }
  const withCurrent = (list: RouteResources['drivers'], current: ReassignRoute['driver']): Item[] => {
    const items = list.map((personnel) => ({ value: String(personnel.id), label: personName(personnel) }))
    if (current && !items.some((item) => item.value === String(current.id))) {
      items.unshift({ value: String(current.id), label: `${personName(current)}${missingSuffix}` })
    }
    return items
  }
  const driverItems = withCurrent(resources.drivers, route.driver)
  const assistantItems: Item[] = [
    { value: NONE, label: 'Sin auxiliar' },
    ...withCurrent(resources.assistants, route.assistant).filter((item) => item.value !== driverId),
  ]

  // FR-002: la capacidad solo advierte. En ruta el servidor compara con lo
  // que va a bordo; aquí, con la carga máxima del recorrido.
  const selectedVehicle = resources.vehicles.find((vehicle) => String(vehicle.id) === vehicleId)
  const capacityKg = selectedVehicle?.capacity_kg ?? null
  const overCapacity =
    vehicleId !== initial.vehicleId && capacityKg !== null && route.max_load_kg !== null && route.max_load_kg > capacityKg

  const placeholder = (ready: string) => (resources.isLoading ? 'Cargando…' : resources.error ? 'No disponible' : ready)

  function changes(): Omit<ReassignCollectionRouteParams, 'expectedVersion' | 'reason'> {
    const result: Omit<ReassignCollectionRouteParams, 'expectedVersion' | 'reason'> = {}
    if (vehicleId !== initial.vehicleId && vehicleId !== null) result.vehicleId = Number(vehicleId)
    if (driverId !== initial.driverId && driverId !== null) result.transportPersonnelId = Number(driverId)
    if (assistantId !== initial.assistantId) result.assistantPersonnelId = assistantId === NONE ? null : Number(assistantId)
    return result
  }

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setError(null)
    setFieldErrors({})
    setCrewBlock(null)
    const changed = changes()
    if (Object.keys(changed).length === 0) {
      setError('No hay cambios: el vehículo, el conductor y el auxiliar son los mismos.')
      return
    }
    const trimmed = reason.trim()
    if (inRoute && trimmed.length < REASON_MIN) {
      setFieldErrors({ reason: 'Indique el motivo (mínimo 3 caracteres): el recorrido está En ruta.' })
      return
    }
    if (trimmed !== '' && trimmed.length < REASON_MIN) {
      setFieldErrors({ reason: 'El motivo debe tener al menos 3 caracteres.' })
      return
    }
    setIsSaving(true)
    try {
      const result = await reassignCollectionRoute(route.id, { expectedVersion: route.version, ...changed, reason: trimmed === '' ? null : trimmed })
      onDone(result)
    } catch (caught) {
      if (caught instanceof ConflictError) {
        onConflict?.()
        return
      }
      const rejected = rejectionOf(caught)
      if (rejected?.code === 'CREW_ACCOUNT_REQUIRED') {
        setCrewBlock(rejected)
        return
      }
      if (rejected) {
        setError(rejected.message)
        return
      }
      if (caught instanceof ApiValidationError) {
        const byField: Record<string, string> = {}
        const general: string[] = []
        for (const [key, messages] of Object.entries(caught.errors)) {
          if (!messages[0]) continue
          if ((RESOURCE_FIELDS as readonly string[]).includes(key)) byField[key] = messages[0]
          else general.push(...messages)
        }
        setFieldErrors(byField)
        if (general.length > 0 || Object.keys(byField).length === 0) setError(general.join(' ') || caught.message)
        return
      }
      setError(caught instanceof Error ? caught.message : 'Error inesperado.')
    } finally {
      setIsSaving(false)
    }
  }

  const fieldError = (key: string) =>
    fieldErrors[key] ? (
      <p id={`reassign-${key}-error`} className="text-xs text-destructive" role="alert">
        {fieldErrors[key]}
      </p>
    ) : null

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Reasignar recursos</DialogTitle>
          <DialogDescription>
            {inRoute
              ? 'El recorrido está En ruta: si cambia el vehículo se registra un transbordo; si solo cambia la tripulación, un cambio de tripulación. Queda con la hora del servidor; lo hecho antes sigue a nombre de quien lo hizo.'
              : 'El recorrido sigue Confirmado con los recursos nuevos. Se actualizan las Solicitudes de Descargue sin perder su aprobación ni su cita, y se avisa a los Generadores, a las plantas y a la tripulación.'}
          </DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} noValidate className="flex flex-col gap-3">
          {resources.error && (
            <p className="text-sm text-destructive" role="alert">
              {resources.error}
            </p>
          )}
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5 sm:col-span-2">
              <Label required>Vehículo</Label>
              <Select items={vehicleItems} value={vehicleId} disabled={isSaving} onValueChange={(value) => setVehicleId((value as string) ?? null)}>
                <SelectTrigger aria-label="Vehículo" aria-required="true" aria-invalid={Boolean(fieldErrors.vehicle_id)} className="w-full">
                  <SelectValue placeholder={placeholder('Elija un vehículo')} />
                </SelectTrigger>
                <SelectContent>
                  {vehicleItems.map((item) => (
                    <SelectItem key={item.value} value={item.value} disabled={item.disabled}>
                      {item.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {fieldError('vehicle_id')}
            </div>
            <div className="flex flex-col gap-1.5">
              <Label required>Conductor</Label>
              <Select
                items={driverItems}
                value={driverId}
                disabled={isSaving}
                onValueChange={(value) => {
                  const next = (value as string) ?? null
                  setDriverId(next)
                  if (next !== null && next === assistantId) setAssistantId(NONE)
                }}
              >
                <SelectTrigger aria-label="Conductor" aria-required="true" aria-invalid={Boolean(fieldErrors.transport_personnel_id)} className="w-full">
                  <SelectValue placeholder={placeholder('Elija un conductor')} />
                </SelectTrigger>
                <SelectContent>
                  {driverItems.map((item) => (
                    <SelectItem key={item.value} value={item.value}>
                      {item.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {fieldError('transport_personnel_id')}
            </div>
            <div className="flex flex-col gap-1.5">
              <Label>Auxiliar</Label>
              <Select items={assistantItems} value={assistantId} disabled={isSaving} onValueChange={(value) => setAssistantId((value as string) ?? NONE)}>
                <SelectTrigger aria-label="Auxiliar" aria-invalid={Boolean(fieldErrors.assistant_personnel_id)} className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {assistantItems.map((item) => (
                    <SelectItem key={item.value} value={item.value}>
                      {item.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {fieldError('assistant_personnel_id')}
            </div>
          </div>

          {overCapacity && route.max_load_kg !== null && capacityKg !== null && (
            <p role="status" aria-label="Advertencia de capacidad" className="rounded-lg border border-amber-500/60 bg-amber-50 p-2 text-sm dark:bg-amber-950/30">
              {`La carga del recorrido (${formatKg(route.max_load_kg)}) supera la capacidad del vehículo elegido (${formatKg(capacityKg)}). Se puede reasignar igual.`}
            </p>
          )}

          <div className="flex flex-col gap-1.5">
            <Label htmlFor="reassignReason" required={inRoute}>
              Motivo
            </Label>
            <textarea
              id="reassignReason"
              aria-required={inRoute ? 'true' : undefined}
              aria-describedby="reassignReasonHint"
              aria-invalid={Boolean(fieldErrors.reason)}
              maxLength={REASON_MAX}
              className={TEXTAREA_CLASS}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
            />
            <p id="reassignReasonHint" className="text-xs text-muted-foreground">
              {SENSITIVE_DATA_NOTICE}
            </p>
            {fieldError('reason')}
          </div>

          {crewBlock && <CrewAccountBlock rejection={crewBlock} />}
          {error && (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={isSaving}>
              Volver
            </Button>
            <Button type="submit" disabled={isSaving}>
              {isSaving ? 'Reasignando…' : 'Reasignar'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
