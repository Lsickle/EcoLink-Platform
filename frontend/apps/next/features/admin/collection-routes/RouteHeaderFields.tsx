'use client'

import { useEffect, useState } from 'react'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatBogotaLocal } from './collectionRouteFormat'
import {
  fetchCollectionRouteResources,
  type CollectionRouteResourcePersonnel,
  type CollectionRouteResources,
  type CollectionRouteResourceVehicle,
} from 'app/features/admin/api'

export const NONE = 'none'

export type RouteHeaderValues = {
  vehicleId: string | null
  driverId: string | null
  assistantId: string
  startBranchId: string
  departureLocal: string
  plannedEndLocal: string
}

export type RouteResources = {
  vehicles: CollectionRouteResourceVehicle[]
  drivers: CollectionRouteResourcePersonnel[]
  assistants: CollectionRouteResourcePersonnel[]
  branches: CollectionRouteResources['start_branches']
  isLoading: boolean
  error: string | null
}

export const RESOURCES_ERROR = 'No se pudieron cargar vehículos, conductores y sedes.'

/**
 * Recursos de la organización que programa (FR-015): vehículos, conductores,
 * auxiliares y sedes de partida, en UNA llamada a
 * `GET /collection-routes/resources` (spec 012, hallazgo 2026-11-09:
 * LOGÍSTICA no tiene `branches.read` y recibía 403 en `/branches`).
 * `organizationId` solo para el personal de EcoLink (al tenant le da 422).
 * Un fallo deja `isLoading` en false y un `error` legible: los Selects no se
 * quedan en "Cargando…".
 */
export function useRouteResources(organizationId: number | null | undefined, enabled = true): RouteResources {
  const [state, setState] = useState<RouteResources>({
    vehicles: [],
    drivers: [],
    assistants: [],
    branches: [],
    isLoading: true,
    error: null,
  })

  useEffect(() => {
    if (!enabled) return
    let cancelled = false
    setState((current) => ({ ...current, isLoading: true, error: null }))
    fetchCollectionRouteResources(organizationId == null ? {} : { organizationId })
      .then(({ data }) => {
        if (cancelled) return
        setState({
          vehicles: data.vehicles,
          drivers: data.drivers,
          assistants: data.assistants,
          branches: data.start_branches,
          isLoading: false,
          error: null,
        })
      })
      .catch((error) => {
        if (cancelled) return
        const detail = error instanceof Error && error.message ? ` ${error.message}` : ''
        setState({ vehicles: [], drivers: [], assistants: [], branches: [], isLoading: false, error: `${RESOURCES_ERROR}${detail}` })
      })
    return () => {
      cancelled = true
    }
  }, [organizationId, enabled])

  return state
}

function personName(personnel: CollectionRouteResourcePersonnel): string {
  return personnel.person?.full_name ?? `Conductor ${personnel.id}`
}

export interface RouteHeaderFieldsProps {
  idPrefix: string
  values: RouteHeaderValues
  onChange: (patch: Partial<RouteHeaderValues>) => void
  resources: RouteResources
  errors?: Record<string, string | undefined>
  disabled?: boolean
  /**
   * Spec 014 (T061b, M4): la cabecera no se puede editar; salida y fin
   * estimado se muestran como texto en hora de Bogotá ("13/11/2026, 19:00"),
   * no con el formato del `datetime-local` del navegador.
   */
  readOnly?: boolean
  /** En ruta no se cambia fecha ni vehículo (US5-5). */
  lockScheduleAndVehicle?: boolean
  /** Muestra la opción actual aunque ya no esté en el listado (p. ej. vehículo fuera de servicio). */
  currentVehicle?: { id: number; plate_number: string } | null
  currentDriver?: { id: number; name: string } | null
  currentAssistant?: { id: number; name: string } | null
  currentStartBranch?: { id: number; name: string } | null
}

/**
 * Cabecera del recorrido (FR-001, FR-002): vehículo, conductor, auxiliar
 * opcional (distinto del conductor), punto de partida (por defecto la sede
 * del vehículo), salida y fin estimado. Campos obligatorios con `<Label
 * required>` (asterisco rojo).
 */
export function RouteHeaderFields({
  idPrefix,
  values,
  onChange,
  resources,
  errors = {},
  disabled = false,
  readOnly = false,
  lockScheduleAndVehicle = false,
  currentVehicle,
  currentDriver,
  currentAssistant,
  currentStartBranch,
}: RouteHeaderFieldsProps) {
  const vehicleItems: Array<{ value: string; label: string; disabled?: boolean }> = resources.vehicles.map((vehicle) => ({
    value: String(vehicle.id),
    label: vehicle.is_assignable
      ? `${vehicle.plate_number}${vehicle.vehicle_type ? ` · ${vehicle.vehicle_type.name}` : ''}`
      : `${vehicle.plate_number} (no disponible)`,
    // US2-4: fuera de servicio se lista pero no se puede elegir.
    disabled: !vehicle.is_assignable,
  }))
  // Spec 012 (hallazgo 2026-11-09): el valor guardado que no está en la
  // lista solo se marca "(no disponible)" cuando los recursos YA cargaron;
  // mientras cargan (o si fallaron) se muestra tal cual (placa o nombre).
  const resourcesLoaded = !resources.isLoading && !resources.error
  const missingSuffix = resourcesLoaded ? ' (no disponible)' : ''
  if (currentVehicle && !vehicleItems.some((item) => item.value === String(currentVehicle.id))) {
    vehicleItems.unshift({ value: String(currentVehicle.id), label: `${currentVehicle.plate_number}${missingSuffix}` })
  }

  const withCurrent = (list: CollectionRouteResourcePersonnel[], currents: Array<{ id: number; name: string } | null | undefined>) => {
    const items = list.map((personnel) => ({ value: String(personnel.id), label: personName(personnel) }))
    for (const current of currents) {
      if (current && !items.some((item) => item.value === String(current.id))) {
        items.unshift({ value: String(current.id), label: `${current.name}${missingSuffix}` })
      }
    }
    return items
  }
  const driverItems = withCurrent(resources.drivers, [currentDriver])
  const assistantItems = [
    { value: NONE, label: 'Sin auxiliar' },
    ...withCurrent(resources.assistants, [currentAssistant]).filter((item) => item.value !== values.driverId),
  ]

  const branchItems = [
    { value: NONE, label: 'Sede del vehículo' },
    ...resources.branches.map((branch) => ({ value: String(branch.id), label: branch.name })),
  ]
  if (currentStartBranch && !branchItems.some((item) => item.value === String(currentStartBranch.id))) {
    branchItems.push({ value: String(currentStartBranch.id), label: currentStartBranch.name })
  }

  const placeholder = (ready: string) => (resources.isLoading ? 'Cargando…' : resources.error ? 'No disponible' : ready)

  const fieldError = (key: string) =>
    errors[key] ? (
      <p id={`${idPrefix}-${key}-error`} className="text-xs text-destructive" role="alert">
        {errors[key]}
      </p>
    ) : null

  return (
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
      <div className="flex flex-col gap-1.5">
        <Label required>Vehículo</Label>
        <Select
          items={vehicleItems}
          value={values.vehicleId}
          disabled={disabled || lockScheduleAndVehicle}
          onValueChange={(value) => onChange({ vehicleId: (value as string) ?? null })}
        >
          <SelectTrigger aria-label="Vehículo" aria-required="true" aria-invalid={Boolean(errors.vehicle_id)} className="w-full">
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
          value={values.driverId}
          disabled={disabled}
          onValueChange={(value) => {
            const driverId = (value as string) ?? null
            onChange(driverId !== null && driverId === values.assistantId ? { driverId, assistantId: NONE } : { driverId })
          }}
        >
          <SelectTrigger
            aria-label="Conductor"
            aria-required="true"
            aria-invalid={Boolean(errors.transport_personnel_id)}
            className="w-full"
          >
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
        <Select
          items={assistantItems}
          value={values.assistantId}
          disabled={disabled}
          onValueChange={(value) => onChange({ assistantId: (value as string) ?? NONE })}
        >
          <SelectTrigger aria-label="Auxiliar" aria-invalid={Boolean(errors.assistant_personnel_id)} className="w-full">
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

      <div className="flex flex-col gap-1.5">
        <Label>Punto de partida</Label>
        <Select
          items={branchItems}
          value={values.startBranchId}
          disabled={disabled}
          onValueChange={(value) => onChange({ startBranchId: (value as string) ?? NONE })}
        >
          <SelectTrigger aria-label="Punto de partida" aria-invalid={Boolean(errors.start_branch_id)} className="w-full">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {branchItems.map((item) => (
              <SelectItem key={item.value} value={item.value}>
                {item.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        {fieldError('start_branch_id')}
      </div>

      <div className="flex flex-col gap-1.5">
        <Label htmlFor={`${idPrefix}-departure`} required>
          Salida
        </Label>
        {readOnly ? (
          <Input id={`${idPrefix}-departure`} type="text" readOnly disabled value={formatBogotaLocal(values.departureLocal)} />
        ) : (
          <Input
            id={`${idPrefix}-departure`}
            type="datetime-local"
            aria-required="true"
            aria-invalid={Boolean(errors.departure_at)}
            value={values.departureLocal}
            disabled={disabled || lockScheduleAndVehicle}
            onChange={(event) => onChange({ departureLocal: event.target.value })}
          />
        )}
        {fieldError('departure_at')}
      </div>

      <div className="flex flex-col gap-1.5">
        <Label htmlFor={`${idPrefix}-planned-end`}>Fin estimado</Label>
        {readOnly ? (
          <Input
            id={`${idPrefix}-planned-end`}
            type="text"
            readOnly
            disabled
            value={values.plannedEndLocal ? formatBogotaLocal(values.plannedEndLocal) : '—'}
          />
        ) : (
          <Input
            id={`${idPrefix}-planned-end`}
            type="datetime-local"
            aria-invalid={Boolean(errors.planned_end_at)}
            value={values.plannedEndLocal}
            disabled={disabled}
            onChange={(event) => onChange({ plannedEndLocal: event.target.value })}
          />
        )}
        {fieldError('planned_end_at')}
      </div>
    </div>
  )
}

/** Valida en cliente lo obligatorio antes de ir al servidor. */
export function validateHeader(values: RouteHeaderValues): Record<string, string> {
  const errors: Record<string, string> = {}
  if (!values.vehicleId) errors.vehicle_id = 'Elija un vehículo.'
  if (!values.driverId) errors.transport_personnel_id = 'Elija un conductor.'
  if (!values.departureLocal) errors.departure_at = 'Indique la fecha y hora de salida.'
  if (values.plannedEndLocal && values.departureLocal && values.plannedEndLocal <= values.departureLocal) {
    errors.planned_end_at = 'El fin estimado debe ser posterior a la salida.'
  }
  return errors
}
