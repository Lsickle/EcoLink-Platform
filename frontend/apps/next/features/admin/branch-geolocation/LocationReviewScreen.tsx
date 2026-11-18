'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import {
  fetchBranchLocationReview,
  type BranchLocationReviewFacets,
  type BranchLocationReviewPage,
  type BranchLocationReviewRow,
  type GeoLocationStatus,
} from 'app/features/admin/api'
import { useRequireAuth } from 'app/provider/auth'
import { BatchProgress } from './BatchProgress'
import { BranchGeolocationPanel } from './BranchGeolocationPanel'

const ALL = 'all'
const PER_PAGE = 25
const SEARCH_DEBOUNCE_MS = 300

type Scope = 'own' | 'schedulable'
type Option = { value: string; label: string }

const STATUS_FILTERS: Array<{ value: string; label: string; statuses: GeoLocationStatus[] }> = [
  { value: 'open', label: 'Sin ubicación y por confirmar', statuses: ['NONE', 'PENDING'] },
  { value: 'NONE', label: 'Sin ubicación', statuses: ['NONE'] },
  { value: 'PENDING', label: 'Por confirmar', statuses: ['PENDING'] },
  { value: 'CONFIRMED', label: 'Confirmadas', statuses: ['CONFIRMED'] },
]

const STATUS_LABEL: Record<GeoLocationStatus, string> = { NONE: 'Sin ubicación', PENDING: 'Por confirmar', CONFIRMED: 'Confirmada' }

/**
 * Spec 012b (US6-2, FR-006 opción B, P10, T114): "Sedes por confirmar".
 *
 *   - "Propias" (`scope=own`, `branches.read`): las de la organización; el
 *     personal de EcoLink ve todas;
 *   - "Clientes" (`scope=schedulable`, `transport_schedules.update`): sedes de
 *     Generadores cuyas recolecciones programa la organización;
 *   - se confirma o corrige una a una con `BranchGeolocationPanel`;
 *   - "Sugerir ubicaciones" en lote: staff (todas) y ADMINISTRADOR con
 *     `branches.update` (la suya). LOGÍSTICA confirma una a una.
 *
 * Departamento y municipio salen de `facets` de la propia respuesta
 * (hallazgo web 2026-11-10): LOGÍSTICA no tiene `geography.read`, así que no
 * se pide el catálogo. `facets` no se colapsa al filtrar.
 */
export function LocationReviewScreen({ initialScope }: { initialScope?: Scope } = {}) {
  const { isAuthorized, user } = useRequireAuth()
  const permissions = useMemo(() => user?.permissions ?? [], [user?.permissions])
  const isStaff = Boolean(user?.is_platform_staff)
  const canOwn = permissions.includes('branches.read')
  const canSchedulable = !isStaff && permissions.includes('transport_schedules.update')
  const canLaunchBatch = isStaff || permissions.includes('branches.update')

  // Hallazgo navegador 012b (C): la pestaña inicial se deriva de los permisos
  // ya cargados ("Propias" si tiene `branches.read`; si no, "Clientes"). Solo
  // se guarda la elección explícita del usuario. Spec 017 (aclaración 25): la
  // tarjeta de Inicio la trae en `?scope=`, sujeta a los mismos permisos.
  const [chosenScope, setScope] = useState<Scope | null>(initialScope ?? null)
  const scope: Scope = (chosenScope === 'schedulable' && canSchedulable) || !canOwn ? 'schedulable' : 'own'
  const [statusFilter, setStatusFilter] = useState('open')
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [departmentId, setDepartmentId] = useState(ALL)
  const [municipalityId, setMunicipalityId] = useState(ALL)
  const [facets, setFacets] = useState<BranchLocationReviewFacets | null>(null)
  const [page, setPage] = useState(1)
  const [reloadKey, setReloadKey] = useState(0)
  const [result, setResult] = useState<BranchLocationReviewPage | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [target, setTarget] = useState<BranchLocationReviewRow | null>(null)

  useEffect(() => {
    const timeout = setTimeout(() => {
      setSearch(searchInput.trim())
      setPage(1)
    }, SEARCH_DEBOUNCE_MS)
    return () => clearTimeout(timeout)
  }, [searchInput])

  const load = useCallback(async () => {
    setIsLoading(true)
    try {
      const statuses = STATUS_FILTERS.find((filter) => filter.value === statusFilter)?.statuses ?? ['NONE', 'PENDING']
      const next = await fetchBranchLocationReview({
        scope,
        status: statuses,
        departmentId: departmentId === ALL ? undefined : departmentId,
        municipalityId: municipalityId === ALL ? undefined : municipalityId,
        search: search || undefined,
        page,
        perPage: PER_PAGE,
      })
      setResult(next)
      // Las opciones se calculan sobre todo el alcance: se conservan las
      // últimas recibidas (y se reemplazan al cambiar de pestaña).
      setFacets(next.facets ?? null)
      setLoadError(null)
    } catch (error) {
      setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setIsLoading(false)
    }
    // `reloadKey` fuerza recargar tras confirmar o terminar un lote.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [scope, statusFilter, departmentId, municipalityId, search, page, reloadKey])

  useEffect(() => {
    if (isAuthorized && (canOwn || canSchedulable)) void load()
  }, [isAuthorized, canOwn, canSchedulable, load])

  if (!isAuthorized) return <EcoLinkSpinner />
  if (!canOwn && !canSchedulable) {
    return <p className="text-sm text-muted-foreground">No tiene permiso para revisar ubicaciones de sedes.</p>
  }

  const statusItems = STATUS_FILTERS.map((filter) => ({ value: filter.value, label: filter.label }))
  const canFilterGeography = (facets?.departments.length ?? 0) > 0
  const departmentItems: Option[] = [
    { value: ALL, label: 'Todos' },
    ...(facets?.departments ?? []).map((department) => ({ value: String(department.id), label: department.name })),
  ]
  const municipalityItems: Option[] = [
    { value: ALL, label: 'Todos' },
    ...(facets?.municipalities ?? [])
      .filter((municipality) => departmentId !== ALL && String(municipality.department_id) === departmentId)
      .map((municipality) => ({ value: String(municipality.id), label: municipality.name })),
  ]
  const rows = result?.data ?? []
  const lastPage = result?.meta.last_page ?? 1

  return (
    <div className="flex flex-col gap-4">
      <p className="text-sm text-muted-foreground">
        Las sedes sin ubicación confirmada no aparecen en el mapa ni cuentan para los km reales ni para &quot;Sugerir orden&quot;. Revíselas y confirme el punto
        de cada una.
      </p>

      {canLaunchBatch && <BatchProgress allOrganizations={isStaff} onFinished={() => setReloadKey((value) => value + 1)} />}

      <Card>
        <CardContent className="flex flex-col gap-3">
          <Tabs
            value={scope}
            onValueChange={(value) => {
              setScope(value as Scope)
              // Cada alcance trae sus propias `facets`.
              setDepartmentId(ALL)
              setMunicipalityId(ALL)
              setPage(1)
            }}
          >
            <TabsList>
              {canOwn && <TabsTrigger value="own">{isStaff ? 'Todas' : 'Propias'}</TabsTrigger>}
              {canSchedulable && <TabsTrigger value="schedulable">Clientes</TabsTrigger>}
            </TabsList>
          </Tabs>

          {result && (
            <div className="flex flex-wrap gap-2">
              <Badge variant="outline">Sin ubicación: {result.counts.NONE}</Badge>
              <Badge variant="secondary">Por confirmar: {result.counts.PENDING}</Badge>
              <Badge>Confirmadas: {result.counts.CONFIRMED}</Badge>
            </div>
          )}

          <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <div className="flex flex-col gap-1">
              <Label htmlFor="locationReviewSearch">Buscar sede</Label>
              <Input id="locationReviewSearch" value={searchInput} placeholder="Nombre o dirección" onChange={(event) => setSearchInput(event.target.value)} />
            </div>
            <div className="flex flex-col gap-1">
              <Label>Estado</Label>
              <Select
                items={statusItems}
                value={statusFilter}
                onValueChange={(value) => {
                  if (!value) return
                  setStatusFilter(value as string)
                  setPage(1)
                }}
              >
                <SelectTrigger aria-label="Estado de la ubicación" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {statusItems.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                      {option.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {canFilterGeography && (
              <>
                <div className="flex flex-col gap-1">
                  <Label>Departamento</Label>
                  <Select
                    items={departmentItems}
                    value={departmentId}
                    onValueChange={(value) => {
                      if (!value) return
                      setDepartmentId(value as string)
                      setMunicipalityId(ALL)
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
              </>
            )}
          </div>

          {loadError && (
            <p role="alert" className="text-sm text-destructive">
              {loadError}
            </p>
          )}

          {isLoading && !result ? (
            <p className="text-sm text-muted-foreground">Cargando sedes…</p>
          ) : rows.length === 0 ? (
            <p className="text-sm text-muted-foreground">No hay sedes con estos filtros.</p>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Sede</TableHead>
                  {scope === 'schedulable' && <TableHead>Organización</TableHead>}
                  <TableHead>Dirección</TableHead>
                  <TableHead>Estado</TableHead>
                  {scope === 'schedulable' && <TableHead className="text-right">Solicitudes por programar</TableHead>}
                  <TableHead className="text-right">Acción</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {rows.map((row) => (
                  <TableRow key={row.id}>
                    <TableCell className="font-medium">{row.name}</TableCell>
                    {scope === 'schedulable' && <TableCell>{row.organization?.legal_name ?? '—'}</TableCell>}
                    <TableCell>
                      {row.address ?? '—'}
                      {row.municipality ? ` · ${row.municipality.name}` : ''}
                    </TableCell>
                    <TableCell>
                      <Badge variant={row.location.status === 'CONFIRMED' ? 'default' : row.location.status === 'PENDING' ? 'secondary' : 'outline'}>
                        {STATUS_LABEL[row.location.status]}
                      </Badge>
                      {row.location.status !== 'CONFIRMED' && row.suggested?.status === 'NOT_FOUND' && (
                        <span className="ml-2 text-xs text-muted-foreground">sin resultado del buscador</span>
                      )}
                    </TableCell>
                    {scope === 'schedulable' && <TableCell className="text-right">{row.pending_requests_count}</TableCell>}
                    <TableCell className="text-right">
                      {row.can_confirm ? (
                        <Button
                          type="button"
                          size="sm"
                          variant="link"
                          className="h-auto p-0 text-blue-700 dark:text-blue-400"
                          aria-label={`Confirmar o corregir ${row.name}`}
                          onClick={() => setTarget(row)}
                        >
                          {row.location.status === 'CONFIRMED' ? 'Corregir' : 'Confirmar'}
                        </Button>
                      ) : (
                        <span className="text-xs text-muted-foreground">
                          {row.blocked_reason === 'LOCATION_CONFIRMED_BY_OWNER' ? 'La confirmó la dueña' : 'Solo lectura'}
                        </span>
                      )}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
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
        </CardContent>
      </Card>

      <Dialog open={target !== null} onOpenChange={(open) => !open && setTarget(null)}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
          <DialogHeader>
            <DialogTitle>Ubicación de {target?.name}</DialogTitle>
            <DialogDescription>Confirme el punto sugerido, muévalo en el mapa o márquelo a mano.</DialogDescription>
          </DialogHeader>
          {target && (
            <BranchGeolocationPanel
              branchId={target.id}
              onConfirmed={() => {
                setTarget(null)
                setReloadKey((value) => value + 1)
              }}
            />
          )}
        </DialogContent>
      </Dialog>
    </div>
  )
}
