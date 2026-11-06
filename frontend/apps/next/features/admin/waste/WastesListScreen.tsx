'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { MoreHorizontal } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  fetchWasteCategories,
  fetchWastes,
  type AdminWaste,
  type AdminWasteCategory,
  type WasteKpis,
  type WasteStatus,
} from 'app/features/admin/api'
import {
  WASTE_DECLARATION_STATUSES,
  WASTE_STATUS_LABELS,
} from 'app/features/admin/wasteStatus'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from '../OrganizationSearchSelect'
import { WasteStatusFlowInfo } from './WasteStatusFlowInfo'
import { CatalogStatCard } from '@/components/catalog/CatalogStatCard'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { WasteStatusBadge } from './WasteStatusBadge'
import { CommercialStatusBadge, TechnicalStatusBadge } from './treatmentApprovalStatus'
import { PENDING_EVALUATION_COLOR, WASTE_STATUS_COLOR } from './wasteStatusColors'

const PER_PAGE = 15
const SEARCH_DEBOUNCE_MS = 300
const allFilterValue = 'all'

// RN del wizard de Residuos (esquema-bd punto 14/L-22): workflow de
// declaración BR/DEC/REV/CLS/APR/SUS -- DISTINTO de `operational_status_id`
// (eje independiente, no filtrado aquí por simplicidad, igual que
// VehiclesListScreen no filtra por catálogos secundarios sin selector
// propio de Figma). Etiquetas y colores en `wasteStatus.ts`, compartidos con
// el detalle y el diagrama de ayuda.
const statusFilterOptions = [
  { value: allFilterValue, label: 'Todos' },
  ...WASTE_DECLARATION_STATUSES.map((status) => ({ value: status, label: WASTE_STATUS_LABELS[status] })),
]

const emptyKpis: WasteKpis = {
  total: 0,
  active: 0,
  inactive: 0,
  by_status: { BR: 0, DEC: 0, REV: 0, CLS: 0, APR: 0, SUS: 0 },
  pending_evaluation: 0,
}



// Núcleo del Módulo Residuos -- listado (CU del wizard de declaración,
// Figma fileKey pX6vqXxnJ66YSIYpE7v9pV). Acceso DUAL, mismo mecanismo EXACTO
// que VehiclesListScreen.tsx: platform staff ve/gestiona TODOS los residuos
// de cualquier organización; un tenant admin (o `wastes.read` sin ser
// platform staff) solo ve los suyos. 3 KPIs reales (objeto plano
// {total,active,inactive}, ver `WasteController::statusKpis()`) + filtros
// (búsqueda, Organización [solo platform staff], Categoría de Residuo,
// Estado de Declaración) + tabla. Botón "+ Declarar Residuo" abre el wizard
// de 5 pasos (`/admin/wastes/new`).
export function WastesListScreen() {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('wastes.read')
  const isPlatformStaff = Boolean(user?.is_platform_staff)

  const [wastes, setWastes] = useState<AdminWaste[]>([])
  // Cadena Generador -> Subgestor -> Gestor (2026-08-09): antes la columna
  // "Organización" solo se mostraba a platform staff, asumiendo que un
  // actor de tenant SIEMPRE ve una única organización (la suya). Ya no es
  // cierto -- un Subgestor ve sus propios residuos MÁS los de sus
  // Generadores clientes (`WasteController::applyOrganizationVisibility()`).
  // Criterio DATA-DRIVEN (sin llamada extra al API): se muestra la columna
  // si platform staff, O si la página actual ya trae más de una
  // organización distinta -- cubre el caso real sin depender de exponer
  // `business_role` en el frontend (que hoy no existe, ver AuthUser).
  const [kpis, setKpis] = useState<WasteKpis>(emptyKpis)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [organizationFilterId, setOrganizationFilterId] = useState<number | null>(null)
  const [organizationFilterLabel, setOrganizationFilterLabel] = useState<string | null>(null)
  const [wasteCategoryFilter, setWasteCategoryFilter] = useState(allFilterValue)
  // Código interno oculto por defecto para ahorrar espacio (pedido del
  // usuario, 2026-11-03). Solo cambia la vista, no vuelve a consultar.
  const [showsCodes, setShowsCodes] = useState(false)
  const [statusFilter, setStatusFilter] = useState(allFilterValue)
  // "Evaluación del Gestor" (waste_treatment_approvals, 2026-08-12): reusa
  // el scope `Waste::scopeWithoutViableTreatment()` ya expuesto por
  // `WasteController::index()` como `pending_evaluation=1` -- residuos SIN
  // ninguna evaluación con AMBOS ejes (technical/commercial) en APPROVED.
  const [pendingEvaluationFilter, setPendingEvaluationFilter] = useState(false)

  const [wasteCategories, setWasteCategories] = useState<AdminWasteCategory[]>([])

  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)

  useEffect(() => {
    if (!isAuthorized) return
    fetchWasteCategories({ perPage: 100, status: 'active' })
      .then((result) => setWasteCategories(result.data))
      .catch(() => {})
  }, [isAuthorized])

  useEffect(() => {
    const timeout = setTimeout(() => {
      setSearch(searchInput.trim())
      setPage(1)
    }, SEARCH_DEBOUNCE_MS)
    return () => clearTimeout(timeout)
  }, [searchInput])

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    setIsLoading(true)
    fetchWastes({
      page,
      perPage: PER_PAGE,
      search: search || undefined,
      organizationId: isPlatformStaff && organizationFilterId ? organizationFilterId : undefined,
      wasteCategoryId: wasteCategoryFilter === allFilterValue ? undefined : wasteCategoryFilter,
      status: statusFilter === allFilterValue ? undefined : (statusFilter as WasteStatus),
      pendingEvaluation: pendingEvaluationFilter || undefined,
    })
      .then((result) => {
        if (cancelled) return
        // Página fuera de rango (2026-08-13): al activar un filtro que deja
        // MENOS páginas de las que había, la página actual puede quedar más
        // allá de `last_page`. El backend responde `data: []` aunque SÍ haya
        // resultados en páginas anteriores -- la tabla se ve vacía y el
        // usuario tiene que navegar a mano para encontrarlos. Se corrige
        // solo volviendo a la última página válida; el cambio de `page`
        // vuelve a disparar este efecto.
        if (result.data.length === 0 && result.total > 0 && page > result.last_page) {
          setLastPage(result.last_page)
          setTotal(result.total)
          setPage(result.last_page)
          return
        }
        setWastes(result.data)
        setKpis(result.kpis)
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
  }, [
    isAuthorized,
    page,
    search,
    isPlatformStaff,
    organizationFilterId,
    wasteCategoryFilter,
    statusFilter,
    pendingEvaluationFilter,
  ])

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  const rangeStart = total === 0 ? 0 : (page - 1) * PER_PAGE + 1
  const rangeEnd = Math.min(page * PER_PAGE, total)

  const showsOrganizationColumn =
    isPlatformStaff || new Set(wastes.map((waste) => waste.organization_id)).size > 1

  const wasteCategoryFilterItems = [
    { value: allFilterValue, label: 'Todas las categorías' },
    ...wasteCategories.map((category) => ({ value: String(category.id), label: category.name })),
  ]

  function selectStatus(value: string) {
    setStatusFilter(value)
    setPage(1)
  }

  function selectPendingEvaluation(value: boolean) {
    setPendingEvaluationFilter(value)
    setPage(1)
  }

  return (
    <div className="flex flex-col gap-4">
      {/* Fichas de un clic (pedido del usuario, 2026-11-03): una por estado
          del flujo (mismo filtro que el select "estado de declaración") y la
          de "Pendientes de evaluación" (mismo filtro que su checkbox); se
          combinan entre sí. "Total" limpia ambos. Activos/Inactivos salieron:
          no correspondían a ningún filtro de esta pantalla. */}
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-8">
        <CatalogStatCard
          value={kpis.total}
          label="Total"
          colorVariant="blue"
          selected={statusFilter === allFilterValue && !pendingEvaluationFilter}
          onSelect={() => {
            setStatusFilter(allFilterValue)
            setPendingEvaluationFilter(false)
            setPage(1)
          }}
        />
        {WASTE_DECLARATION_STATUSES.map((status) => (
          <CatalogStatCard
            key={status}
            value={kpis.by_status[status]}
            label={WASTE_STATUS_LABELS[status]}
            colorVariant={WASTE_STATUS_COLOR[status]}
            selected={statusFilter === status}
            onSelect={() => selectStatus(statusFilter === status ? allFilterValue : status)}
          />
        ))}
        <CatalogStatCard
          value={kpis.pending_evaluation}
          label="Pendientes de evaluación"
          colorVariant={PENDING_EVALUATION_COLOR}
          selected={pendingEvaluationFilter}
          onSelect={() => selectPendingEvaluation(!pendingEvaluationFilter)}
        />
      </div>

      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <div className="flex flex-1 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
          <Input
            placeholder="Buscar por nombre o código…"
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
            className="sm:max-w-xs"
            aria-label="Buscar residuos"
          />
          {isPlatformStaff && (
            <div className="sm:w-64">
              <OrganizationSearchSelect
                label="Organización"
                htmlId="wasteOrganizationFilter"
                hideLabel
                selectedId={organizationFilterId}
                selectedLabel={organizationFilterLabel}
                onSelect={(result) => {
                  setOrganizationFilterId(result.id)
                  setOrganizationFilterLabel(result.legal_name)
                  setPage(1)
                }}
                onClear={() => {
                  setOrganizationFilterId(null)
                  setOrganizationFilterLabel(null)
                  setPage(1)
                }}
              />
            </div>
          )}
          <Select
            items={wasteCategoryFilterItems}
            value={wasteCategoryFilter}
            onValueChange={(value) => {
              if (!value) return
              setWasteCategoryFilter(value as string)
              setPage(1)
            }}
          >
            <SelectTrigger aria-label="Filtrar por categoría de residuo" className="w-full sm:w-52">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {wasteCategoryFilterItems.map((option) => (
                <SelectItem key={option.value} value={option.value}>
                  {option.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <Select
            items={statusFilterOptions}
            value={statusFilter}
            onValueChange={(value) => {
              if (!value) return
              selectStatus(value as string)
            }}
          >
            <SelectTrigger aria-label="Filtrar por estado de declaración" className="w-full sm:w-44">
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
          <div className="flex items-center gap-2">
            <Checkbox
              id="pendingEvaluationFilter"
              checked={pendingEvaluationFilter}
              onCheckedChange={(checked) => selectPendingEvaluation(checked === true)}
            />
            <Label htmlFor="pendingEvaluationFilter" className="font-normal">
              Pendientes de evaluación
            </Label>
          </div>
          <div className="flex items-center gap-2">
            <Checkbox id="showsCodes" checked={showsCodes} onCheckedChange={(checked) => setShowsCodes(checked === true)} />
            <Label htmlFor="showsCodes" className="font-normal">
              Ver códigos internos
            </Label>
          </div>
        </div>
        <Button onClick={() => router.push('/admin/wastes/new')}>+ Declarar Residuo</Button>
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
                <TableHead>Residuo</TableHead>
                <TableHead>Categoría</TableHead>
                <TableHead>Peligrosidad</TableHead>
                <TableHead>
                  <span className="flex items-center gap-1.5">
                    Estado
                    <WasteStatusFlowInfo />
                  </span>
                </TableHead>
                {/* Spec 008 (US5, FR-012): los dos ejes de la evaluación vigente. */}
                <TableHead>Evaluación técnica</TableHead>
                <TableHead>Evaluación comercial</TableHead>
                {showsOrganizationColumn && <TableHead>Organización</TableHead>}
                <TableHead className="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {wastes.length === 0 && (
                <TableRow>
                  <TableCell colSpan={showsOrganizationColumn ? 8 : 7} className="text-center text-muted-foreground">
                    No hay residuos que coincidan con los filtros.
                  </TableCell>
                </TableRow>
              )}
              {wastes.map((waste) => (
                <TableRow key={waste.id}>
                  <TableCell>
                    <button
                      type="button"
                      className="text-left hover:underline"
                      onClick={() => router.push(`/admin/wastes/${waste.id}`)}
                    >
                      <div className="font-medium">{waste.name}</div>
                      {showsCodes && <div className="text-xs text-muted-foreground">{waste.code ?? '—'}</div>}
                    </button>
                  </TableCell>
                  <TableCell className="text-muted-foreground">{waste.waste_category?.name ?? '—'}</TableCell>
                  <TableCell>
                    {waste.waste_danger ? (
                      <Badge variant="destructive">{waste.waste_danger_characteristic?.name ?? waste.waste_danger}</Badge>
                    ) : (
                      '—'
                    )}
                  </TableCell>
                  <TableCell>
                    <WasteStatusBadge status={waste.status} />
                  </TableCell>
                  <TableCell>
                    {waste.evaluation_summary ? (
                      <TechnicalStatusBadge
                        status={waste.evaluation_summary.technical_status}
                        stage={waste.evaluation_summary.technical_stage}
                      />
                    ) : (
                      <span className="text-muted-foreground">—</span>
                    )}
                  </TableCell>
                  <TableCell>
                    {waste.evaluation_summary ? (
                      <CommercialStatusBadge status={waste.evaluation_summary.commercial_status} />
                    ) : (
                      <span className="text-muted-foreground">—</span>
                    )}
                  </TableCell>
                  {showsOrganizationColumn && (
                    <TableCell className="text-muted-foreground">{waste.organization?.legal_name ?? '—'}</TableCell>
                  )}
                  <TableCell className="text-right">
                    <DropdownMenu>
                      <DropdownMenuTrigger
                        render={
                          <Button variant="outline" size="sm" aria-label={`Acciones para ${waste.name}`}>
                            <MoreHorizontal className="size-4" />
                          </Button>
                        }
                      />
                      <DropdownMenuContent align="end">
                        <DropdownMenuItem onClick={() => router.push(`/admin/wastes/${waste.id}`)}>
                          Ver detalle
                        </DropdownMenuItem>
                      </DropdownMenuContent>
                    </DropdownMenu>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
        <span className="text-sm text-muted-foreground">
          Mostrando {rangeStart}–{rangeEnd} de {total} residuos
        </span>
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
  )
}
