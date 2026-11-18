'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { withUrlOption } from './listUrlFilters'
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
  fetchBusinessRoles,
  fetchDepartments,
  fetchOrganizations,
  type AdminBusinessRole,
  type AdminDepartment,
  type AdminOrganizationListItem,
  type OrganizationKpi,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { formatTaxId } from 'app/features/admin/taxId'
import { useRequireAuth } from 'app/provider/auth'
import { CatalogStatCard } from '@/components/catalog/CatalogStatCard'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

// Etiqueta del estado de la URL mientras no llegan los KPIs (aclaración 4:
// la tarjeta de Inicio enlaza con Prospecto).
const URL_STATUS_LABELS: Record<string, string> = { PRO: 'Prospecto' }

const PER_PAGE = 15

// Debounce de la búsqueda -- mismo umbral usado en RolesListScreen.tsx/
// UsersListScreen.tsx.
const SEARCH_DEBOUNCE_MS = 300

// Acento de color de cada tarjeta KPI/badge de Estado, tomado del
// `color_hex` REAL que ya devuelve el backend (`organization_statuses.
// color_hex`, ver OrganizationController::statusKpis()) -- nunca una
// paleta propia inventada aquí. Tailwind v4 no puede generar clases
// arbitrarias a partir de un hex conocido solo en tiempo de ejecución (el
// escaneo JIT es estático sobre el código fuente), así que el color se
// aplica vía `style` inline.
function statusBadgeStyle(colorHex: string | null): React.CSSProperties {
  if (!colorHex) return {}
  // ~15% de opacidad de fondo, texto sólido -- misma proporción visual que
  // RISK_LEVEL_CLASSES (riskLevel.ts), aplicada aquí con un color dinámico
  // en vez de una clase Tailwind fija.
  return { backgroundColor: `${colorHex}26`, color: colorHex }
}

// CU "CRUD de Organizaciones vs. Figma" -- pantalla EXCLUSIVA de platform
// staff (gate `requirePlatformStaff`, NO un permiso RBAC -- ver
// OrganizationController, `isPlatformStaff()` en vez de una Policy). 5
// tarjetas KPI (una por cada organization_status real) + filtros
// (búsqueda/Tipo/Estado/Departamento) + tabla, mismo patrón EXACTO de
// filtros con debounce/paginación server-side que RolesListScreen.tsx/
// UsersListScreen.tsx.
//
// Las columnas Sucursales/Contactos/Usuarios vienen de `index()`, que trae
// por fila los mismos 3 conteos que `show()` (ver
// `OrganizationController::summaryCounts()`).
//
// Spec 017 (T031, research R5): `initialStatus` / `initialInactiveOnly` vienen
// de `?status=` / `?active=0` (tarjeta "Organizaciones por revisar" de Inicio,
// aclaración 4). "Solo sin activar" se ve como filtro aplicado y se puede
// quitar; desde el menú la lista abre sin filtros, como antes.
export function OrganizationsListScreen({
  initialStatus,
  initialInactiveOnly = false,
}: { initialStatus?: string; initialInactiveOnly?: boolean } = {}) {
  const router = useRouter()
  const { isAuthorized } = useRequireAuth(undefined, { requirePlatformStaff: true })

  const [organizations, setOrganizations] = useState<AdminOrganizationListItem[]>([])
  const [kpis, setKpis] = useState<OrganizationKpi[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [businessRoleFilter, setBusinessRoleFilter] = useState('all')
  const [statusFilter, setStatusFilter] = useState(initialStatus ?? 'all')
  const [inactiveOnly, setInactiveOnly] = useState(initialInactiveOnly)
  const [departmentFilter, setDepartmentFilter] = useState('all')
  // NIT oculto por defecto para ahorrar espacio (pedido del usuario, 2026-11-03).
  const [showsTaxIds, setShowsTaxIds] = useState(false)
  const [departments, setDepartments] = useState<AdminDepartment[]>([])
  const [businessRoles, setBusinessRoles] = useState<AdminBusinessRole[]>([])

  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)

  // Catálogos de departamentos y tipos de organización para los filtros --
  // extra sobre la tabla ya funcional, un fallo aquí no debe bloquear el
  // listado (mismo criterio que el catálogo de roles en
  // UsersListScreen.tsx). `fetchBusinessRoles()` cierra el gap que antes
  // resolvía `BUSINESS_ROLES_FALLBACK` (ver organizationCatalogs.ts).
  useEffect(() => {
    if (!isAuthorized) return
    fetchDepartments({ perPage: 100 })
      .then((result) => setDepartments(result.data))
      .catch(() => {})
    fetchBusinessRoles({ activeOnly: true })
      .then((result) => setBusinessRoles(result.data))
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
    fetchOrganizations({
      page,
      perPage: PER_PAGE,
      search: search || undefined,
      status: statusFilter === 'all' ? undefined : statusFilter,
      ...(inactiveOnly ? { active: false } : {}),
      businessRole: businessRoleFilter === 'all' ? undefined : businessRoleFilter,
      department: departmentFilter === 'all' ? undefined : departmentFilter,
    })
      .then((result) => {
        if (cancelled) return
        setOrganizations(result.data)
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
  }, [isAuthorized, page, search, statusFilter, inactiveOnly, businessRoleFilter, departmentFilter])

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  const rangeStart = total === 0 ? 0 : (page - 1) * PER_PAGE + 1
  const rangeEnd = Math.min(page * PER_PAGE, total)

  function selectStatus(value: string) {
    setStatusFilter(value)
    setPage(1)
  }

  function clearInactiveOnly() {
    setInactiveOnly(false)
    setPage(1)
    router.replace(statusFilter === 'all' ? '/admin/organizations' : `/admin/organizations?status=${encodeURIComponent(statusFilter)}`)
  }

  // Hallazgo T036a: las opciones salen de los KPIs del listado; el estado de la
  // URL (p. ej. PRO) tiene su opción aunque todavía no hayan llegado o fallen.
  const statusFilterOptions = withUrlOption(
    [{ value: 'all', label: 'Todos' }, ...kpis.map((kpi) => ({ value: kpi.code, label: kpi.name }))],
    statusFilter,
    URL_STATUS_LABELS
  )
  const businessRoleFilterOptions = [
    { value: 'all', label: 'Todos' },
    ...businessRoles.map((role) => ({ value: role.code, label: role.name })),
  ]
  const departmentFilterOptions = [
    { value: 'all', label: 'Todos' },
    ...departments.map((department) => ({ value: String(department.id), label: department.name })),
  ]

  return (
    <div className="flex flex-col gap-4">
      {/* Fichas de un clic (pedido del usuario, 2026-11-03): mismo filtro que
          el select "Filtrar por estado", que queda sincronizado. Cada estado
          con el color de su catálogo. */}
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <CatalogStatCard
          value={kpis.reduce((sum, kpi) => sum + kpi.count, 0)}
          label="Total"
          colorVariant="blue"
          selected={statusFilter === 'all'}
          onSelect={() => selectStatus('all')}
        />
        {kpis.map((kpi) => (
          <CatalogStatCard
            key={kpi.code}
            value={kpi.count}
            label={kpi.name}
            accentColor={kpi.color_hex ?? undefined}
            selected={statusFilter === kpi.code}
            onSelect={() => selectStatus(statusFilter === kpi.code ? 'all' : kpi.code)}
          />
        ))}
      </div>

      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <div className="flex flex-1 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
          <Input
            placeholder="Buscar por razón social, nombre comercial o NIT…"
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
            className="sm:max-w-xs"
            aria-label="Buscar organizaciones"
          />
          <Select
            items={businessRoleFilterOptions}
            value={businessRoleFilter}
            onValueChange={(value) => {
              setBusinessRoleFilter(value as string)
              setPage(1)
            }}
          >
            <SelectTrigger aria-label="Filtrar por tipo" className="w-full sm:w-44">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {businessRoleFilterOptions.map((option) => (
                <SelectItem key={option.value} value={option.value}>
                  {option.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <Select
            items={statusFilterOptions}
            value={statusFilter}
            onValueChange={(value) => selectStatus(value as string)}
          >
            <SelectTrigger aria-label="Filtrar por estado" className="w-full sm:w-44">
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
          <Select
            items={departmentFilterOptions}
            value={departmentFilter}
            onValueChange={(value) => {
              setDepartmentFilter(value as string)
              setPage(1)
            }}
          >
            <SelectTrigger aria-label="Filtrar por departamento" className="w-full sm:w-48">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {departmentFilterOptions.map((option) => (
                <SelectItem key={option.value} value={option.value}>
                  {option.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <div className="flex items-center gap-2">
            <Checkbox id="showsTaxIds" checked={showsTaxIds} onCheckedChange={(checked) => setShowsTaxIds(checked === true)} />
            <Label htmlFor="showsTaxIds" className="font-normal">
              Ver NIT
            </Label>
          </div>
        </div>
        <Button onClick={() => router.push('/admin/organizations/new')}>+ Nueva Organización</Button>
      </div>

      {inactiveOnly && (
        <div className="flex flex-wrap items-center gap-1.5 text-sm">
          <span className="text-muted-foreground">Filtro aplicado:</span>
          <Badge variant="outline">Solo sin activar</Badge>
          <button
            type="button"
            onClick={clearInactiveOnly}
            aria-label='Quitar filtro "Solo sin activar"'
            className="rounded-sm font-medium text-blue-700 underline-offset-4 outline-none hover:underline focus-visible:ring-3 focus-visible:ring-ring/50 dark:text-blue-400"
          >
            Quitar filtro
          </button>
        </div>
      )}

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
                <TableHead>Organización</TableHead>
                <TableHead>Tipo</TableHead>
                <TableHead>Ciudad Principal</TableHead>
                <TableHead>Sucursales</TableHead>
                <TableHead>Contactos</TableHead>
                <TableHead>Usuarios</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Creación</TableHead>
                <TableHead className="text-right">Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {organizations.length === 0 && (
                <TableRow>
                  <TableCell colSpan={9} className="text-center text-muted-foreground">
                    No hay organizaciones que coincidan con los filtros.
                  </TableCell>
                </TableRow>
              )}
              {organizations.map((organization) => {
                const primaryBranch = organization.primary_branch
                const cityLabel = primaryBranch?.municipality
                  ? `${primaryBranch.municipality.name}${primaryBranch.department ? `, ${primaryBranch.department.name}` : ''}`
                  : '—'
                return (
                  <TableRow key={organization.id}>
                    <TableCell>
                      <button
                        type="button"
                        className="text-left hover:underline"
                        onClick={() => router.push(`/admin/organizations/${organization.id}`)}
                      >
                        <div className="font-medium">{organization.legal_name}</div>
                        {showsTaxIds && (
                          <div className="text-xs text-muted-foreground">
                            {formatTaxId(organization.tax_id_type, organization.tax_id)}
                          </div>
                        )}
                      </button>
                    </TableCell>
                    <TableCell>
                      <div className="flex flex-wrap gap-1">
                        {organization.type.length === 0 && <span className="text-xs text-muted-foreground">—</span>}
                        {organization.type.map((typeName) => (
                          <Badge key={typeName} variant="outline">
                            {typeName}
                          </Badge>
                        ))}
                        {/* Distingue al Gestor DE REFERENCIA sin entrar al
                            detalle: no tiene usuarios aquí y no se le pueden
                            solicitar evaluaciones, así que confundirlo con uno
                            operativo deja residuos esperando a nadie. */}
                        {organization.gestor_operates_in_platform === false && (
                          <Badge variant="secondary">De referencia</Badge>
                        )}
                      </div>
                    </TableCell>
                    <TableCell className="text-muted-foreground">{cityLabel}</TableCell>
                    <TableCell className="text-muted-foreground">{organization.branches_count}</TableCell>
                    <TableCell className="text-muted-foreground">{organization.contacts_count}</TableCell>
                    <TableCell className="text-muted-foreground">{organization.users_count}</TableCell>
                    <TableCell>
                      <Badge style={statusBadgeStyle(organization.status.color_hex)}>{organization.status.name}</Badge>
                    </TableCell>
                    <TableCell className="text-muted-foreground">{formatDate(organization.created_at)}</TableCell>
                    <TableCell className="text-right">
                      <DropdownMenu>
                        <DropdownMenuTrigger
                          render={
                            <Button variant="outline" size="sm" aria-label={`Acciones para ${organization.legal_name}`}>
                              <MoreHorizontal className="size-4" />
                            </Button>
                          }
                        />
                        <DropdownMenuContent align="end">
                          <DropdownMenuItem onClick={() => router.push(`/admin/organizations/${organization.id}`)}>
                            Ver detalle
                          </DropdownMenuItem>
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </TableCell>
                  </TableRow>
                )
              })}
            </TableBody>
          </Table>
        </div>
      )}

      <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
        <span className="text-sm text-muted-foreground">
          Mostrando {rangeStart}–{rangeEnd} de {total} organizaciones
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
