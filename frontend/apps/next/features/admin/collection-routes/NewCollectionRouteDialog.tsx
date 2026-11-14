'use client'

import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { createCollectionRoute, type CollectionRouteDetail } from 'app/features/admin/api'
import { bogotaLocalToIso } from './collectionRouteFormat'
import { NONE, RouteHeaderFields, useRouteResources, validateHeader, type RouteHeaderValues } from './RouteHeaderFields'
import { splitRouteErrors, type RouteErrors } from './routeErrors'
import { toStopPayloads, type EditorStop } from './useCollectionRouteEditor'

export interface NewCollectionRouteDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  /** Fecha del tablero ("YYYY-MM-DD"): la salida por defecto es ese día a las 07:00. */
  date: string
  vehicleId?: number | null
  /** Recolecciones elegidas en pendientes (FR-009), ya en el orden de la selección. */
  initialStops?: EditorStop[]
  organizationId?: number | null
  isPlatformStaff?: boolean
  onCreated: (route: CollectionRouteDetail) => void
}

/** US1 (FR-001, FR-002): crea el recorrido en Borrador y lleva al editor. */
export function NewCollectionRouteDialog({
  open,
  onOpenChange,
  date,
  vehicleId,
  initialStops = [],
  organizationId,
  isPlatformStaff = false,
  onCreated,
}: NewCollectionRouteDialogProps) {
  const resources = useRouteResources(organizationId, open)
  const [values, setValues] = useState<RouteHeaderValues>(() => defaults(date, vehicleId))
  const [clientErrors, setClientErrors] = useState<Record<string, string>>({})
  const [serverErrors, setServerErrors] = useState<RouteErrors | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    if (open) {
      setValues(defaults(date, vehicleId))
      setClientErrors({})
      setServerErrors(null)
    }
  }, [open, date, vehicleId])

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    const errors = validateHeader(values)
    setClientErrors(errors)
    setServerErrors(null)
    if (Object.keys(errors).length > 0) return

    setIsSaving(true)
    try {
      const { collection_route: created } = await createCollectionRoute({
        ...(isPlatformStaff && organizationId ? { organization_id: organizationId } : {}),
        vehicle_id: Number(values.vehicleId),
        transport_personnel_id: Number(values.driverId),
        assistant_personnel_id: values.assistantId === NONE ? null : Number(values.assistantId),
        start_branch_id: values.startBranchId === NONE ? null : Number(values.startBranchId),
        // Spec 014 (T061b, M4): el valor del campo es hora de Bogotá.
        departure_at: bogotaLocalToIso(values.departureLocal) ?? values.departureLocal,
        planned_end_at: bogotaLocalToIso(values.plannedEndLocal),
        stops: toStopPayloads(initialStops),
      })
      onCreated(created)
    } catch (error) {
      setServerErrors(splitRouteErrors(error))
    } finally {
      setIsSaving(false)
    }
  }

  const errors = { ...clientErrors, ...(serverErrors?.fields ?? {}) }
  const stopMessages = serverErrors
    ? Object.entries(serverErrors.stops).flatMap(([index, messages]) =>
        messages.map((message) => `Recolección ${Number(index) + 1}: ${message}`)
      )
    : []
  const pickupCount = initialStops.filter((stop) => stop.stop_type === 'PICKUP').length

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>Nuevo recorrido</DialogTitle>
          <DialogDescription>
            {pickupCount > 0
              ? `Se creará en Borrador con ${pickupCount} ${pickupCount === 1 ? 'recolección' : 'recolecciones'}. Después podrá ordenar las paradas y agregar los descargues.`
              : 'Se creará en Borrador. Después podrá agregar recolecciones y descargues.'}
          </DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} noValidate className="flex flex-col gap-4">
          {resources.error && (
            <p className="text-sm text-destructive" role="alert">
              {resources.error}
            </p>
          )}
          <RouteHeaderFields
            idPrefix="newRoute"
            values={values}
            onChange={(patch) => setValues((current) => ({ ...current, ...patch }))}
            resources={resources}
            errors={errors}
            disabled={isSaving}
          />
          {(serverErrors?.general.length || stopMessages.length) ? (
            <ul className="flex flex-col gap-1 text-sm text-destructive" role="alert">
              {[...(serverErrors?.general ?? []), ...stopMessages].map((message, index) => (
                <li key={index}>{message}</li>
              ))}
            </ul>
          ) : null}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={isSaving}>
              Cancelar
            </Button>
            <Button type="submit" disabled={isSaving}>
              {isSaving ? 'Creando…' : 'Crear recorrido'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

function defaults(date: string, vehicleId: number | null | undefined): RouteHeaderValues {
  return {
    vehicleId: vehicleId ? String(vehicleId) : null,
    driverId: null,
    assistantId: NONE,
    startBranchId: NONE,
    departureLocal: `${date}T07:00`,
    plannedEndLocal: '',
  }
}
