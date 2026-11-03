'use client'

import { useCallback, useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { AlertTriangle, MoreHorizontal } from 'lucide-react'
import { CatalogPageHeader } from '@/components/catalog/CatalogPageHeader'
import { CatalogSidebarSection } from '@/components/catalog/CatalogSidebarSection'
import { CatalogSidebarStat } from '@/components/catalog/CatalogSidebarStat'
import { CatalogStatCard } from '@/components/catalog/CatalogStatCard'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { cn } from '@/lib/utils'
import {
  ApiValidationError,
  activateHazardCharacteristic,
  deactivateHazardCharacteristic,
  fetchHazardCharacteristics,
  type AdminHazardCharacteristic,
} from 'app/features/admin/api'
import { HAZARD_RISK_LEVEL_CLASSES, HAZARD_RISK_LEVEL_LABELS, hazardRiskLevel } from 'app/features/admin/hazardRiskLevel'
import { useRequireAuth } from 'app/provider/auth'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

type StatusFilter = 'all' | 'active' | 'inactive'

const statusFilterOptions: { value: StatusFilter; label: string }[] = [
  { value: 'all', label: 'Todos' },
  { value: 'active', label: 'Activo' },
  { value: 'inactive', label: 'Inactivo' },
]

const perPageOptions = [10, 25, 50] as const
const SEARCH_DEBOUNCE_MS = 300

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

// Badge de nivel de riesgo cualitativo (derivado de `risk_level`, NUNCA el
// número crudo -- mapeo confirmado en el diseño del proyecto, ver
// hazardRiskLevel.ts). Compartido entre la tabla y el sidebar del detalle
// (HazardCharacteristicDetailScreen.tsx), mismo criterio de reutilización
// que CapabilityBadges en BranchTypesListScreen.tsx.
export function RiskLevelBadge({ riskLevel }: { riskLevel: number }) {
  const level = hazardRiskLevel(riskLevel)
  return (
    <span className={cn('inline-flex h-5 w-fit items-center rounded-4xl px-2 py-0.5 text-xs font-medium', HAZARD_RISK_LEVEL_CLASSES[level])}>
      {HAZARD_RISK_LEVEL_LABELS[level]}
    </span>
  )
}

// Catálogo Maestro "Características de Peligrosidad" (Batch 2/3 RESPEL,
// backend cerrado -- 506 tests Pest, ver HazardCharacteristicController):
// mismo patrón EXACTO que BranchTypesListScreen.tsx (catálogo global, CRUD
// completo). Particularidad: orden por defecto `risk_level` descendente
// (mayor riesgo primero, pedido explícito del diseño) en vez de
// alfabético/`code` como el resto de catálogos del lote.
export function HazardCharacteristicsListScreen() {
  const router = useRouter()
  // Catálogo global gestionado solo por EcoLink (decisión del usuario, 2026-11-03).
  const { isAuthorized } = useRequireAuth('hazard_characteristics.read', { requirePlatformStaff: true })

  const [hazardCharacteristics, setHazardCharacteristics] = useState<AdminHazardCharacteristic[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState<StatusFilter>('all')

  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState<number>(perPageOptions[0])
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)

  const [busyId, setBusyId] = useState<number | null>(null)
  const [actionErrors, setActionErrors] = useState<Record<number, string>>({})

  const [totalCount, setTotalCount] = useState(0)
  const [activeCount, setActiveCount] = useState(0)
  const [inactiveCount, setInactiveCount] = useState(0)

  const loadStats = useCallback(() => {
    if (!isAuthorized) return
    fetchHazardCharacteristics({ perPage: 1 }).then((result) => setTotalCount(result.total))
    fetchHazardCharacteristics({ status: 'active', perPage: 1 }).then((result) => setActiveCount(result.total))
    fetchHazardCharacteristics({ status: 'inactive', perPage: 1 }).then((result) => setInactiveCount(result.total))
  }, [isAuthorized])

  useEffect(() => loadStats(), [loadStats])

  useEffect(() => {
    const timeout = setTimeout(() => {
      setSearch(searchInput.trim())
      setPage(1)
    }, SEARCH_DEBOUNCE_MS)
    return () => clearTimeout(timeout)
  }, [searchInput])

  const load = useCallback(() => {
    if (!isAuthorized) return
    let cancelled = false
    setIsLoading(true)
    fetchHazardCharacteristics({
      page,
      perPage,
      search: search || undefined,
      status: statusFilter === 'all' ? undefined : statusFilter,
      sort: 'risk_level',
      direction: 'desc',
    })
      .then((result) => {
        if (cancelled) return
        setHazardCharacteristics(result.data)
        setLastPage(result.last_page)
        setTotal(result.total)
        setLoadError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, page, perPage, search, statusFilter])

  useEffect(() => load(), [load])

  function handleStatusFilterChange(value: StatusFilter) {
    setStatusFilter(value)
    setPage(1)
  }

  function handlePerPageChange(value: string | null) {
    if (!value) return
    setPerPage(Number(value))
    setPage(1)
  }

  async function handleToggleActive(hazardCharacteristic: AdminHazardCharacteristic) {
    setBusyId(hazardCharacteristic.id)
    setActionErrors((current) => ({ ...current, [hazardCharacteristic.id]: '' }))
    try {
      const { hazard_characteristic: updated } = hazardCharacteristic.is_active
        ? await deactivateHazardCharacteristic(hazardCharacteristic.id)
        : await activateHazardCharacteristic(hazardCharacteristic.id)
      setHazardCharacteristics((current) =>
        current.map((item) => (item.id === hazardCharacteristic.id ? { ...item, ...updated } : item))
      )
      loadStats()
    } catch (error) {
      setActionErrors((current) => ({ ...current, [hazardCharacteristic.id]: errorMessage(error, 'hazard_characteristic') }))
    } finally {
      setBusyId(null)
    }
  }

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  const rangeStart = total === 0 ? 0 : (page - 1) * perPage + 1
  const rangeEnd = Math.min(page * perPage, total)

  return (
    <div className="flex flex-col gap-4">
      <CatalogPageHeader
        title="Características de Peligrosidad"
        description="Catálogo RESPEL de características de peligrosidad, ordenado por nivel de riesgo."
        colorVariant="red"
        actions={
          <Button onClick={() => router.push('/admin/catalogs/hazard-characteristics/new')}>
            + Crear Característica
          </Button>
        }
      />

      {/* Fichas de un clic (pedido del usuario, 2026-11-03): mismo filtro que
          el select de estado, que queda sincronizado. */}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <CatalogStatCard value={totalCount} label="Total" colorVariant="red" icon={<AlertTriangle className="size-5" />}
          selected={statusFilter === 'all'} onSelect={() => handleStatusFilterChange('all')} />
        <CatalogStatCard value={activeCount} label="Activos" colorVariant="green"
          selected={statusFilter === 'active'} onSelect={() => handleStatusFilterChange(statusFilter === 'active' ? 'all' : 'active')} />
        <CatalogStatCard value={inactiveCount} label="Inactivos" colorVariant="orange"
          selected={statusFilter === 'inactive'} onSelect={() => handleStatusFilterChange(statusFilter === 'inactive' ? 'all' : 'inactive')} />
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_300px]">
        <div className="flex flex-col gap-4">
          <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
            <Input
              placeholder="Buscar por código o nombre…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              className="sm:max-w-xs"
              aria-label="Buscar características de peligrosidad"
            />
            <Select
              items={statusFilterOptions}
              value={statusFilter}
              onValueChange={(value) => handleStatusFilterChange(value as StatusFilter)}
            >
              <SelectTrigger aria-label="Filtrar por estado" className="w-full sm:w-40">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {statusFilterOptions.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          {loadError && (
            <p className="text-sm text-destructive" role="alert">
              {loadError}
            </p>
          )}

          {isLoading ? (
            <EcoLinkSpinner />
          ) : (
            <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Código</TableHead>
                    <TableHead>Nombre</TableHead>
                    <TableHead>Nivel de Riesgo</TableHead>
                    <TableHead>Estado</TableHead>
                    <TableHead className="text-right">Acciones</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {hazardCharacteristics.length === 0 && (
                    <TableRow>
                      <TableCell colSpan={5} className="text-center text-muted-foreground">
                        No hay características de peligrosidad que coincidan con los filtros.
                      </TableCell>
                    </TableRow>
                  )}
                  {hazardCharacteristics.map((hazardCharacteristic) => (
                    <TableRow key={hazardCharacteristic.id}>
                      <TableCell className="text-muted-foreground">{hazardCharacteristic.code}</TableCell>
                      <TableCell>
                        <button
                          type="button"
                          className="text-left font-medium hover:underline"
                          onClick={() => router.push(`/admin/catalogs/hazard-characteristics/${hazardCharacteristic.id}`)}
                        >
                          {hazardCharacteristic.name}
                        </button>
                      </TableCell>
                      <TableCell>
                        <RiskLevelBadge riskLevel={hazardCharacteristic.risk_level} />
                      </TableCell>
                      <TableCell>
                        <Badge variant={hazardCharacteristic.is_active ? 'default' : 'secondary'}>
                          {hazardCharacteristic.is_active ? 'Activo' : 'Inactivo'}
                        </Badge>
                      </TableCell>
                      <TableCell className="text-right">
                        <div className="flex flex-col items-end gap-1">
                          <DropdownMenu>
                            <DropdownMenuTrigger
                              render={
                                <Button variant="outline" size="sm" aria-label={`Acciones para ${hazardCharacteristic.name}`}>
                                  <MoreHorizontal className="size-4" />
                                </Button>
                              }
                            />
                            <DropdownMenuContent align="end">
                              <DropdownMenuItem
                                onClick={() => router.push(`/admin/catalogs/hazard-characteristics/${hazardCharacteristic.id}`)}
                              >
                                Ver
                              </DropdownMenuItem>
                              <DropdownMenuItem
                                onClick={() => router.push(`/admin/catalogs/hazard-characteristics/${hazardCharacteristic.id}`)}
                              >
                                Editar
                              </DropdownMenuItem>
                              <DropdownMenuItem
                                disabled={busyId === hazardCharacteristic.id}
                                onClick={() => handleToggleActive(hazardCharacteristic)}
                              >
                                {hazardCharacteristic.is_active ? 'Inactivar' : 'Activar'}
                              </DropdownMenuItem>
                            </DropdownMenuContent>
                          </DropdownMenu>
                          {actionErrors[hazardCharacteristic.id] && (
                            <p className="max-w-56 text-right text-xs text-destructive" role="alert">
                              {actionErrors[hazardCharacteristic.id]}
                            </p>
                          )}
                        </div>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}

          <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
              <span>
                Mostrando {rangeStart}–{rangeEnd} de {total} características
              </span>
              <Select value={String(perPage)} onValueChange={handlePerPageChange}>
                <SelectTrigger aria-label="Filas por página" className="w-24">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {perPageOptions.map((option) => (
                    <SelectItem key={option} value={String(option)}>
                      {option}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="flex items-center gap-2">
              <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((current) => current - 1)}>
                Anterior
              </Button>
              <span className="text-sm text-muted-foreground">
                Página {page} de {lastPage}
              </span>
              <Button
                variant="outline"
                size="sm"
                disabled={page >= lastPage}
                onClick={() => setPage((current) => current + 1)}
              >
                Siguiente
              </Button>
            </div>
          </div>
        </div>

        <div className="flex flex-col gap-4">
          <CatalogSidebarSection title="Resumen del Catálogo" colorVariant="red" icon={<AlertTriangle className="size-4" />}>
            <CatalogSidebarStat label="Total" value={totalCount} colorVariant="red" />
            <CatalogSidebarStat label="Activos" value={activeCount} colorVariant="green" />
            <CatalogSidebarStat label="Inactivos" value={inactiveCount} colorVariant="orange" withDivider={false} />
          </CatalogSidebarSection>
        </div>
      </div>
    </div>
  )
}
