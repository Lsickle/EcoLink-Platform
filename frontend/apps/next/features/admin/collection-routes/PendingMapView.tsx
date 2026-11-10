'use client'

import Link from 'next/link'
import { useEffect, useMemo, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { GeoMap } from '@/features/admin/maps/GeoMap'
import { geoErrorMessage } from '@/features/admin/maps/geoMessages'
import { pointInPolygon } from '@/features/admin/maps/pointInPolygon'
import type { GeoAreaRing, GeoMapMarker } from '@/features/admin/maps/types'
import {
  fetchCollectionRoutePendingItems,
  fetchCollectionRoutePendingMap,
  type CollectionRoutePendingMap,
  type CollectionRoutePendingRequest,
} from 'app/features/admin/api'

const DETAIL_PAGE_SIZE = 50

export interface PendingMapViewProps {
  departmentId?: string
  municipalityId?: string
  localityId?: string
  search?: string
  organizationId?: number | null
  reloadKey?: number
  excludeItemIds?: number[]
  onAdd?: (requests: CollectionRoutePendingRequest[], itemIds: number[]) => void
  onAddToNew?: (requests: CollectionRoutePendingRequest[], itemIds: number[]) => void
  onAddToExisting?: (routeId: number, requests: CollectionRoutePendingRequest[], itemIds: number[]) => void
  existingRoutes?: Array<{ id: number; label: string }>
  isBusy?: boolean
}

/**
 * Spec 012b (US5, FR-013, FR-024, P6, T106): pendientes como puntos en el
 * mapa (`GET /collection-routes/pending-items/map`, mismos filtros que la
 * lista). Se selecciona por área (punto en polígono en el navegador) o por
 * clic; "Agregar" pide el detalle con `pending-items?service_request_ids[]` y
 * sigue el flujo de la 012 (recorrido nuevo, existente o el abierto).
 *
 *   - CONFIRMED = marcador lleno; PENDING = hueco, "ubicación por confirmar" (P6);
 *   - sin ubicación: lista aparte;
 *   - `truncated`: aviso para usar filtros.
 */
export function PendingMapView({
  departmentId,
  municipalityId,
  localityId,
  search,
  organizationId,
  reloadKey = 0,
  excludeItemIds = [],
  onAdd,
  onAddToNew,
  onAddToExisting,
  existingRoutes = [],
  isBusy = false,
}: PendingMapViewProps) {
  const [data, setData] = useState<CollectionRoutePendingMap | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [selected, setSelected] = useState<Set<number>>(new Set())
  const [targetRouteId, setTargetRouteId] = useState<string | null>(null)
  const [isResolving, setIsResolving] = useState(false)
  const [actionError, setActionError] = useState<string | null>(null)

  const excluded = useMemo(() => new Set(excludeItemIds), [excludeItemIds])

  useEffect(() => {
    let cancelled = false
    setIsLoading(true)
    fetchCollectionRoutePendingMap({
      departmentId,
      municipalityId,
      localityId,
      search: search || undefined,
      organizationId: organizationId ?? undefined,
    })
      .then(({ data: next }) => {
        if (cancelled) return
        setData(next)
        setLoadError(null)
        // La selección se queda solo con lo que sigue visible.
        const visible = new Set(next.points.map((point) => point.service_request_id))
        setSelected((current) => new Set(Array.from(current).filter((id) => visible.has(id))))
      })
      .catch((error) => {
        if (!cancelled) setLoadError(`No se pudieron cargar los puntos del mapa: ${geoErrorMessage(error)} Puede seguir con la lista.`)
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [departmentId, municipalityId, localityId, search, organizationId, reloadKey])

  const markers = useMemo<GeoMapMarker[]>(
    () =>
      (data?.points ?? []).map((point) => ({
        id: `req:${point.service_request_id}`,
        kind: 'POINT',
        latitude: point.latitude,
        longitude: point.longitude,
        hollow: point.location_status === 'PENDING',
        title: `${point.request_code} · ${point.branch_name}${point.location_status === 'PENDING' ? ' (ubicación por confirmar)' : ''}`,
      })),
    [data]
  )

  function toggle(id: number) {
    setSelected((current) => {
      const next = new Set(current)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }

  function selectArea(ring: GeoAreaRing) {
    const inside = (data?.points ?? []).filter((point) => pointInPolygon(point, ring)).map((point) => point.service_request_id)
    setSelected(new Set(inside))
  }

  async function resolveSelection(): Promise<{ requests: CollectionRoutePendingRequest[]; itemIds: number[] } | null> {
    const ids = Array.from(selected)
    if (ids.length === 0) return null
    setIsResolving(true)
    setActionError(null)
    try {
      const requests: CollectionRoutePendingRequest[] = []
      let page = 1
      let lastPage = 1
      do {
        const result = await fetchCollectionRoutePendingItems({ serviceRequestIds: ids, perPage: DETAIL_PAGE_SIZE, page, organizationId: organizationId ?? undefined })
        requests.push(...result.data)
        lastPage = result.meta.last_page
        page += 1
      } while (page <= lastPage)
      const itemIds = requests.flatMap((request) => request.items.filter((item) => !excluded.has(item.id)).map((item) => item.id))
      return { requests, itemIds }
    } catch (error) {
      setActionError(geoErrorMessage(error))
      return null
    } finally {
      setIsResolving(false)
    }
  }

  async function run(action: (requests: CollectionRoutePendingRequest[], itemIds: number[]) => void) {
    const resolved = await resolveSelection()
    if (!resolved || resolved.itemIds.length === 0) {
      if (resolved) setActionError('Las solicitudes seleccionadas no tienen residuos por agregar.')
      return
    }
    action(resolved.requests, resolved.itemIds)
    setSelected(new Set())
  }

  const count = selected.size
  const busy = isBusy || isResolving
  const routeItems = existingRoutes.map((route) => ({ value: String(route.id), label: route.label }))

  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-2 rounded-lg border border-border bg-muted/40 p-2">
        <span className="text-sm" aria-live="polite">
          {count === 0 ? 'Seleccione en el mapa (por área o con clic)' : `${count} ${count === 1 ? 'solicitud seleccionada' : 'solicitudes seleccionadas'} en el mapa`}
        </span>
        {count > 0 && (
          <Button size="sm" variant="ghost" onClick={() => setSelected(new Set())}>
            Limpiar selección
          </Button>
        )}
        {onAdd && (
          <Button size="sm" disabled={count === 0 || busy} onClick={() => void run(onAdd)}>
            Agregar al recorrido
          </Button>
        )}
        {onAddToNew && (
          <Button size="sm" disabled={count === 0 || busy} onClick={() => void run(onAddToNew)}>
            Agregar a recorrido nuevo
          </Button>
        )}
        {onAddToExisting && (
          <div className="flex flex-wrap items-center gap-2">
            <Select items={routeItems} value={targetRouteId} onValueChange={(value) => setTargetRouteId((value as string) ?? null)} disabled={routeItems.length === 0}>
              <SelectTrigger aria-label="Recorrido existente (mapa)" size="sm" className="min-w-48">
                <SelectValue placeholder={routeItems.length === 0 ? 'Sin recorridos editables' : 'Elija un recorrido'} />
              </SelectTrigger>
              <SelectContent>
                {routeItems.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Button
              size="sm"
              variant="outline"
              disabled={count === 0 || !targetRouteId || busy}
              onClick={() => targetRouteId && void run((requests, itemIds) => onAddToExisting(Number(targetRouteId), requests, itemIds))}
            >
              Agregar a recorrido existente
            </Button>
          </div>
        )}
      </div>

      {actionError && (
        <p role="alert" className="text-sm text-destructive">
          {actionError}
        </p>
      )}
      {loadError && (
        <p role="alert" className="text-sm text-destructive">
          {loadError}
        </p>
      )}
      {data?.truncated && (
        <p role="status" className="text-sm text-amber-700 dark:text-amber-400">
          Hay más de {data.limit} pendientes: el mapa muestra las primeras. Use los filtros de departamento, municipio o localidad para ver el resto.
        </p>
      )}

      {isLoading && !data ? (
        <p className="text-sm text-muted-foreground">Cargando el mapa de pendientes…</p>
      ) : (
        data && (
          <>
            <GeoMap
              ariaLabel="Mapa de recolecciones pendientes"
              markers={markers}
              cluster
              selectedIds={Array.from(selected).map((id) => `req:${id}`)}
              onMarkerClick={(id) => {
                if (id.startsWith('req:')) toggle(Number(id.slice('req:'.length)))
              }}
              onAreaSelect={selectArea}
              onAreaClear={() => setSelected(new Set())}
            />
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
              <span className="flex items-center gap-1">
                <span aria-hidden="true" className="inline-block size-3 rounded-full border-2 border-white bg-blue-700" />
                Ubicación confirmada
              </span>
              <span className="flex items-center gap-1">
                <span aria-hidden="true" className="inline-block size-3 rounded-full border-2 border-blue-700 bg-white" />
                Ubicación por confirmar (punto sugerido)
              </span>
              <span>El número en un círculo agrupa puntos cercanos: acerque el mapa para separarlos.</span>
            </div>
            {data.points.length === 0 && <p className="text-sm text-muted-foreground">Ninguna pendiente con estos filtros tiene ubicación para el mapa.</p>}
          </>
        )
      )}

      {data && data.without_location.length > 0 && (
        <section aria-label="Pendientes sin ubicación" className="rounded-lg border border-border p-3 text-sm">
          <p className="mb-1 flex items-center gap-2 font-medium">
            Sin ubicación
            <Badge variant="secondary">{data.without_location.length}</Badge>
          </p>
          <p className="mb-2 text-xs text-muted-foreground">No aparecen en el mapa. Se pueden agregar desde la lista.</p>
          <ul className="flex flex-col gap-1">
            {data.without_location.map((entry) => (
              <li key={entry.service_request_id} className="flex flex-wrap items-center gap-2">
                <span>
                  {entry.request_code} · {entry.branch_name}
                </span>
                {entry.can_confirm && (
                  <Link href="/admin/branches/location-review" className="text-xs text-blue-700 underline-offset-4 hover:underline dark:text-blue-400">
                    Confirmar en Sedes por confirmar
                  </Link>
                )}
              </li>
            ))}
          </ul>
        </section>
      )}
    </div>
  )
}
