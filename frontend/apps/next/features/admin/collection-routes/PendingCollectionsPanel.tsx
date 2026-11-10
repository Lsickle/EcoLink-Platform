'use client'

import { useEffect, useMemo, useState } from 'react'
import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  fetchCollectionRoutePendingItems,
  type CollectionRoutePendingFacets,
  type CollectionRoutePendingRequest,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { formatQuantity } from './collectionRouteFormat'
import { PendingMapView } from './PendingMapView'

const ALL = 'all'
const PER_PAGE = 25
const SEARCH_DEBOUNCE_MS = 300

type Option = { value: string; label: string }

export interface PendingCollectionsPanelProps {
  /** Solo para el personal de EcoLink (el backend lo exige a staff). */
  organizationId?: number | null
  /** Tablero: "Agregar a recorrido nuevo". */
  onAddToNew?: (requests: CollectionRoutePendingRequest[], itemIds: number[]) => void
  /** Tablero: "Agregar a recorrido existente" con el recorrido elegido. */
  onAddToExisting?: (routeId: number, requests: CollectionRoutePendingRequest[], itemIds: number[]) => void
  existingRoutes?: Array<{ id: number; label: string }>
  /** Editor: agrega al recorrido abierto (sin guardar todavía). */
  onAdd?: (requests: CollectionRoutePendingRequest[], itemIds: number[]) => void
  /** Residuos ya puestos en el editor y aún sin guardar: no se ofrecen. */
  excludeItemIds?: number[]
  /** Cambiarlo fuerza recargar (después de guardar). */
  reloadKey?: number
  isBusy?: boolean
}

/**
 * Spec 012 (US2, FR-008, FR-009, research R10): solicitudes aprobadas con
 * residuos sin programar que le toca programar a la organización
 * (`GET /collection-routes/pending-items`). Filtros de departamento,
 * municipio y localidad de la sede de origen con las opciones de `facets` de
 * la misma respuesta (hallazgo 2026-11-09: LOGÍSTICA no tiene
 * `geography.read`), en cascada: municipios del departamento elegido y
 * localidades del municipio elegido. Búsqueda, selección en lote por
 * solicitud o por residuo y paginación del servidor (25 por página).
 */
export function PendingCollectionsPanel({
  organizationId,
  onAddToNew,
  onAddToExisting,
  existingRoutes = [],
  onAdd,
  excludeItemIds = [],
  reloadKey = 0,
  isBusy = false,
}: PendingCollectionsPanelProps) {
  // `facets` se calcula sobre TODAS las pendientes sin aplicar filtros: se
  // guarda el último que llegó y no se colapsa al escoger una opción.
  const [facets, setFacets] = useState<CollectionRoutePendingFacets | null>(null)
  const [departmentId, setDepartmentId] = useState(ALL)
  const [municipalityId, setMunicipalityId] = useState(ALL)
  const [localityId, setLocalityId] = useState(ALL)
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)

  const [requests, setRequests] = useState<CollectionRoutePendingRequest[]>([])
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  // Selección que sobrevive al cambio de página: solicitud -> residuos.
  const [selected, setSelected] = useState<Map<number, { request: CollectionRoutePendingRequest; itemIds: Set<number> }>>(
    new Map()
  )
  const [targetRouteId, setTargetRouteId] = useState<string | null>(null)
  // Spec 012b (US5): sub-vista lista o mapa; comparten filtros y cabecera.
  const [view, setView] = useState<'list' | 'map'>('list')

  const excluded = useMemo(() => new Set(excludeItemIds), [excludeItemIds])

  useEffect(() => {
    const timeout = setTimeout(() => {
      setSearch(searchInput.trim())
      setPage(1)
    }, SEARCH_DEBOUNCE_MS)
    return () => clearTimeout(timeout)
  }, [searchInput])

  useEffect(() => {
    let cancelled = false
    setIsLoading(true)
    fetchCollectionRoutePendingItems({
      departmentId: departmentId === ALL ? undefined : departmentId,
      municipalityId: municipalityId === ALL ? undefined : municipalityId,
      localityId: localityId === ALL ? undefined : localityId,
      search: search || undefined,
      page,
      perPage: PER_PAGE,
      organizationId: organizationId ?? undefined,
    })
      .then((result) => {
        if (cancelled) return
        setRequests(result.data)
        setLastPage(result.meta.last_page)
        setTotal(result.meta.total)
        if (result.facets) setFacets(result.facets)
        setLoadError(null)
      })
      .catch((error) => {
        if (!cancelled) setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [departmentId, municipalityId, localityId, search, page, organizationId, reloadKey])

  // Después de recargar (guardado), la selección vieja ya no aplica.
  useEffect(() => {
    setSelected(new Map())
  }, [reloadKey])

  function visibleItems(request: CollectionRoutePendingRequest) {
    return request.items.filter((item) => !excluded.has(item.id))
  }

  function toggleItem(request: CollectionRoutePendingRequest, itemId: number, checked: boolean) {
    setSelected((current) => {
      const next = new Map(current)
      const entry = next.get(request.id) ?? { request, itemIds: new Set<number>() }
      const itemIds = new Set(entry.itemIds)
      if (checked) itemIds.add(itemId)
      else itemIds.delete(itemId)
      if (itemIds.size === 0) next.delete(request.id)
      else next.set(request.id, { request, itemIds })
      return next
    })
  }

  function toggleRequest(request: CollectionRoutePendingRequest, checked: boolean) {
    setSelected((current) => {
      const next = new Map(current)
      if (checked) next.set(request.id, { request, itemIds: new Set(visibleItems(request).map((item) => item.id)) })
      else next.delete(request.id)
      return next
    })
  }

  const selectedEntries = Array.from(selected.values())
  const selectedRequests = selectedEntries.map((entry) => entry.request)
  const selectedItemIds = selectedEntries.flatMap((entry) =>
    entry.request.items.filter((item) => entry.itemIds.has(item.id)).map((item) => item.id)
  )
  const hasSelection = selectedItemIds.length > 0

  function clearSelection() {
    setSelected(new Map())
  }

  const departments: Option[] = (facets?.departments ?? []).map((d) => ({ value: String(d.id), label: d.name }))
  const municipalities: Option[] =
    departmentId === ALL
      ? []
      : (facets?.municipalities ?? [])
          .filter((m) => String(m.department_id) === departmentId)
          .map((m) => ({ value: String(m.id), label: m.name }))
  const localities: Option[] =
    municipalityId === ALL
      ? []
      : (facets?.localities ?? [])
          .filter((l) => String(l.municipality_id) === municipalityId)
          .map((l) => ({ value: String(l.id), label: l.name }))
  const departmentItems: Option[] = [{ value: ALL, label: 'Todos' }, ...departments]
  const municipalityItems: Option[] = [{ value: ALL, label: 'Todos' }, ...municipalities]
  const localityItems: Option[] = [{ value: ALL, label: 'Todas' }, ...localities]
  const routeItems: Option[] = existingRoutes.map((route) => ({ value: String(route.id), label: route.label }))

  return (
    <Card>
      <CardHeader className="flex flex-row items-center justify-between gap-2">
        <CardTitle className="flex items-center gap-2 text-base">
          Recolecciones pendientes
          <Badge variant="secondary" aria-label={`${total} solicitudes pendientes`}>
            {total}
          </Badge>
        </CardTitle>
        <div className="flex gap-1" role="group" aria-label="Vista de pendientes">
          <Button size="sm" variant={view === 'list' ? 'default' : 'outline'} aria-pressed={view === 'list'} onClick={() => setView('list')}>
            Lista
          </Button>
          <Button size="sm" variant={view === 'map' ? 'default' : 'outline'} aria-pressed={view === 'map'} onClick={() => setView('map')}>
            Mapa
          </Button>
        </div>
      </CardHeader>
      <CardContent className="flex flex-col gap-3">
        <div className="grid gap-2 sm:grid-cols-2">
          <div className="flex flex-col gap-1">
            <Label htmlFor="pendingSearch">Buscar</Label>
            <Input
              id="pendingSearch"
              value={searchInput}
              placeholder="Código o Generador"
              onChange={(event) => setSearchInput(event.target.value)}
            />
          </div>
          <div className="flex flex-col gap-1">
            <Label>Departamento</Label>
            <Select
              items={departmentItems}
              value={departmentId}
              onValueChange={(value) => {
                if (!value) return
                setDepartmentId(value as string)
                setMunicipalityId(ALL)
                setLocalityId(ALL)
                setPage(1)
              }}
            >
              <SelectTrigger aria-label="Departamento" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {departmentItems.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="flex flex-col gap-1">
            <Label>Municipio</Label>
            <Select
              items={municipalityItems}
              value={municipalityId}
              disabled={departmentId === ALL}
              onValueChange={(value) => {
                if (!value) return
                setMunicipalityId(value as string)
                setLocalityId(ALL)
                setPage(1)
              }}
            >
              <SelectTrigger aria-label="Municipio" className="w-full">
                <SelectValue placeholder="Elija un departamento" />
              </SelectTrigger>
              <SelectContent>
                {municipalityItems.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="flex flex-col gap-1">
            <Label>Localidad</Label>
            <Select
              items={localityItems}
              value={localityId}
              disabled={municipalityId === ALL}
              onValueChange={(value) => {
                if (!value) return
                setLocalityId(value as string)
                setPage(1)
              }}
            >
              <SelectTrigger aria-label="Localidad" className="w-full">
                <SelectValue placeholder="Elija un municipio" />
              </SelectTrigger>
              <SelectContent>
                {localityItems.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </div>

        {view === 'map' ? (
          <PendingMapView
            departmentId={departmentId === ALL ? undefined : departmentId}
            municipalityId={municipalityId === ALL ? undefined : municipalityId}
            localityId={localityId === ALL ? undefined : localityId}
            search={search}
            organizationId={organizationId}
            reloadKey={reloadKey}
            excludeItemIds={excludeItemIds}
            onAdd={onAdd}
            onAddToNew={onAddToNew}
            onAddToExisting={onAddToExisting}
            existingRoutes={existingRoutes}
            isBusy={isBusy}
          />
        ) : (
        <>
        <div className="flex flex-wrap items-center gap-2 rounded-lg border border-border bg-muted/40 p-2">
          <span className="text-sm" aria-live="polite">
            {hasSelection
              ? `${selectedItemIds.length} ${selectedItemIds.length === 1 ? 'residuo seleccionado' : 'residuos seleccionados'}`
              : 'Seleccione residuos para agregarlos'}
          </span>
          {onAdd && (
            <Button
              size="sm"
              disabled={!hasSelection || isBusy}
              onClick={() => {
                onAdd(selectedRequests, selectedItemIds)
                clearSelection()
              }}
            >
              Agregar al recorrido
            </Button>
          )}
          {onAddToNew && (
            <Button size="sm" disabled={!hasSelection || isBusy} onClick={() => onAddToNew(selectedRequests, selectedItemIds)}>
              Agregar a recorrido nuevo
            </Button>
          )}
          {onAddToExisting && (
            <div className="flex flex-wrap items-center gap-2">
              <Select
                items={routeItems}
                value={targetRouteId}
                onValueChange={(value) => setTargetRouteId((value as string) ?? null)}
                disabled={routeItems.length === 0}
              >
                <SelectTrigger aria-label="Recorrido existente" size="sm" className="min-w-48">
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
                disabled={!hasSelection || !targetRouteId || isBusy}
                onClick={() => targetRouteId && onAddToExisting(Number(targetRouteId), selectedRequests, selectedItemIds)}
              >
                Agregar a recorrido existente
              </Button>
            </div>
          )}
        </div>

        {loadError && (
          <p className="text-sm text-destructive" role="alert">
            {loadError}
          </p>
        )}

        {isLoading ? (
          <p className="text-sm text-muted-foreground">Cargando recolecciones pendientes…</p>
        ) : requests.length === 0 ? (
          <p className="text-sm text-muted-foreground">No hay recolecciones pendientes con estos filtros.</p>
        ) : (
          <ul className="flex flex-col gap-2">
            {requests.map((request) => {
              const items = visibleItems(request)
              const entry = selected.get(request.id)
              const allChecked = items.length > 0 && items.every((item) => entry?.itemIds.has(item.id))
              return (
                <li
                  key={request.id}
                  data-testid={`pending-request-${request.id}`}
                  className="flex flex-col gap-2 rounded-lg border border-border p-3"
                >
                  <div className="flex items-start gap-2">
                    <Checkbox
                      aria-label={`Seleccionar toda la solicitud ${request.request_code}`}
                      checked={allChecked}
                      disabled={items.length === 0}
                      onCheckedChange={(checked) => toggleRequest(request, checked === true)}
                    />
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{request.request_code}</span>
                        {request.scheduling_status === 'PARTIAL' && <Badge variant="outline">Programada parcialmente</Badge>}
                        {request.is_exclusive_service && <Badge>Servicio exclusivo</Badge>}
                        {request.flow_type === 'CHAIN' && <Badge variant="secondary">Cadena</Badge>}
                        {request.flow_type === 'DELEGATED' && <Badge variant="secondary">Delegada</Badge>}
                        {/* Spec 012b (US6, T116): la sede no cuenta para el mapa ni los km. */}
                        {request.branch?.location && request.branch.location.status !== 'CONFIRMED' && (
                          <>
                            <Badge variant="outline" className="border-amber-500 text-amber-800 dark:text-amber-300">
                              {request.branch.location.status === 'PENDING' ? 'Ubicación por confirmar' : 'Sin ubicación'}
                            </Badge>
                            <Link href="/admin/branches/location-review" className="text-xs text-blue-700 underline-offset-4 hover:underline dark:text-blue-400">
                              Sedes por confirmar
                            </Link>
                          </>
                        )}
                      </div>
                      <span className="text-sm">{request.generator?.legal_name ?? '—'}</span>
                      <span className="text-xs text-muted-foreground">
                        {request.branch?.name ?? '—'}
                        {request.branch?.locality ? ` · ${request.branch.locality.name}` : ''}
                        {request.branch?.municipality ? ` · ${request.branch.municipality.name}` : ''}
                      </span>
                      {request.requested_collection_date && (
                        <span className="text-xs text-muted-foreground">
                          Fecha solicitada: {formatDate(request.requested_collection_date)}
                        </span>
                      )}
                    </div>
                  </div>
                  <ul className="ml-6 flex flex-col gap-1">
                    {items.map((item) => (
                      <li key={item.id} className="flex items-center gap-2 text-sm">
                        <Checkbox
                          aria-label={`${item.waste?.name ?? 'Residuo'} (${request.request_code})`}
                          checked={entry?.itemIds.has(item.id) ?? false}
                          onCheckedChange={(checked) => toggleItem(request, item.id, checked === true)}
                        />
                        <span>
                          {item.waste?.name ?? 'Residuo'} · {formatQuantity(item.estimated_quantity)}{' '}
                          {item.measurement_unit?.code ?? ''}
                        </span>
                        <span className="text-xs text-muted-foreground">
                          {item.estimated_weight_kg === null ? 'sin dato de peso' : `${formatQuantity(item.estimated_weight_kg)} kg`}
                          {' · '}
                          {item.estimated_volume_m3 === null ? 'sin dato de volumen' : `${formatQuantity(item.estimated_volume_m3)} m³`}
                        </span>
                      </li>
                    ))}
                  </ul>
                </li>
              )
            })}
          </ul>
        )}

        <div className="flex items-center justify-between gap-2">
          <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage((current) => current - 1)}>
            Anterior
          </Button>
          <span className="text-sm text-muted-foreground">
            Página {page} de {Math.max(lastPage, 1)}
          </span>
          <Button size="sm" variant="outline" disabled={page >= lastPage} onClick={() => setPage((current) => current + 1)}>
            Siguiente
          </Button>
        </div>
        </>
        )}
      </CardContent>
    </Card>
  )
}
