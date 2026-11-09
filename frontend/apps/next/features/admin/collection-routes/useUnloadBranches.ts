import { useEffect, useMemo, useState } from 'react'
import { fetchCollectionRouteUnloadBranches, type CollectionRouteUnloadBranch } from 'app/features/admin/api'
import type { EditorStop } from './useCollectionRouteEditor'

export type PlantOption = { id: number; name: string; organization_id: number | null }
export type PlantGroup = { label: string | null; options: PlantOption[] }

/** Ids únicos y ordenados de las solicitudes que recoge el recorrido. */
export function serviceRequestIdsOf(stops: EditorStop[]): number[] {
  const ids = new Set<number>()
  for (const stop of stops) {
    if (stop.stop_type === 'PICKUP' && stop.service_request.id > 0) ids.add(stop.service_request.id)
  }
  return Array.from(ids).sort((a, b) => a - b)
}

/**
 * Spec 012: sedes de descargue válidas para las recolecciones del editor
 * (`GET /collection-routes/unload-branches`). Se vuelve a pedir solo cuando
 * cambia el conjunto de solicitudes (reordenar no dispara otra petición).
 *
 * `organizationId`: solo para el personal de EcoLink (el backend se lo exige
 * y se lo prohíbe al tenant): la organización que programa, que el detalle
 * del recorrido trae como `organization_id` solo para EcoLink.
 *
 * `enabled = false` deja `branches` en `null` para que el editor use su lista
 * anterior.
 */
export function useUnloadBranches(stops: EditorStop[], enabled: boolean, organizationId?: number) {
  const key = serviceRequestIdsOf(stops).join(',')
  const [state, setState] = useState<{ branches: CollectionRouteUnloadBranch[] | null; isLoading: boolean; error: string | null }>({
    branches: null,
    isLoading: enabled,
    error: null,
  })

  useEffect(() => {
    if (!enabled) {
      setState({ branches: null, isLoading: false, error: null })
      return
    }
    let cancelled = false
    setState((current) => ({ ...current, isLoading: true }))
    const serviceRequestIds = key === '' ? [] : key.split(',').map(Number)
    Promise.resolve(
      fetchCollectionRouteUnloadBranches(
        organizationId === undefined ? { serviceRequestIds } : { serviceRequestIds, organizationId }
      )
    )
      .then((response) => {
        if (!cancelled) setState({ branches: response?.data ?? [], isLoading: false, error: null })
      })
      .catch((error) => {
        if (cancelled) return
        setState({
          branches: [],
          isLoading: false,
          error: error instanceof Error ? error.message : 'No se pudieron cargar las sedes de descargue.',
        })
      })
    return () => {
      cancelled = true
    }
  }, [key, enabled, organizationId])

  return state
}

/**
 * Grupos del selector: "Propias", "Del Gestor: {legal_name}" por organización
 * ajena, y "Ya en el recorrido" para plantas guardadas que el backend ya no
 * ofrece (p. ej. vínculo inactivo): siguen visibles para no perder el dato.
 * Sin listado del backend (`branches === null`) se usa `fallback` sin grupo.
 */
export function buildPlantGroups(
  branches: CollectionRouteUnloadBranch[] | null,
  fallback: PlantOption[],
  stops: EditorStop[]
): PlantGroup[] {
  const groups: PlantGroup[] = []
  const seen = new Set<number>()

  if (branches === null) {
    const options: PlantOption[] = []
    for (const option of fallback) {
      if (seen.has(option.id)) continue
      seen.add(option.id)
      options.push(option)
    }
    if (options.length > 0) groups.push({ label: null, options })
  } else {
    const own: PlantOption[] = []
    const foreign = new Map<number, PlantGroup>()
    for (const branch of branches) {
      if (seen.has(branch.id)) continue
      seen.add(branch.id)
      const option = { id: branch.id, name: branch.name, organization_id: branch.organization.id }
      if (branch.is_own) {
        own.push(option)
        continue
      }
      const group = foreign.get(branch.organization.id) ?? { label: `Del Gestor: ${branch.organization.legal_name}`, options: [] }
      group.options.push(option)
      foreign.set(branch.organization.id, group)
    }
    if (own.length > 0) groups.push({ label: 'Propias', options: own })
    groups.push(...Array.from(foreign.values()))
  }

  const saved: PlantOption[] = []
  for (const stop of stops) {
    if (stop.stop_type === 'UNLOAD' && stop.unload_branch && !seen.has(stop.unload_branch.id)) {
      seen.add(stop.unload_branch.id)
      saved.push(stop.unload_branch)
    }
  }
  if (saved.length > 0) groups.push({ label: branches === null ? null : 'Ya en el recorrido', options: saved })

  return groups
}

export function usePlantGroups(branches: CollectionRouteUnloadBranch[] | null, fallback: PlantOption[], stops: EditorStop[]) {
  return useMemo(() => buildPlantGroups(branches, fallback, stops), [branches, fallback, stops])
}
