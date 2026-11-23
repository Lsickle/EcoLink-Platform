'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { getConciliationFilters, listConciliations } from 'app/features/admin/conciliationApi'
import type {
  ConciliationFilterOptions,
  ConciliationGroupComparison,
  ConciliationListRow,
  ConciliationPage,
  ConciliationTab,
  ConciliationToConciliateRow,
} from 'app/features/admin/conciliationTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { formatKg, formatPercent, formatSignedKg, groupTitle } from '../unload-receptions/receptionFormat'
import { CONCILIATION_STATUS_LABEL } from './conciliationFormat'

const BASE_PATH = '/admin/conciliations'
// contracts §1: `per_page` ≤ 50.
const PER_PAGE = 25
const ALL = 'all'
const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'

type TabDef = { value: ConciliationTab; label: string; empty: string }

// FR-020: para el staff las dos pestañas de turno se reemplazan por "Abiertas"
// (contracts §1: con otra pestaña, 422).
const TENANT_TABS: TabDef[] = [
  { value: 'to_conciliate', label: 'Por conciliar', empty: 'No hay grupos fuera de tolerancia por conciliar' },
  { value: 'awaiting_me', label: 'Esperan mi respuesta', empty: 'Ninguna conciliación espera la respuesta de su organización' },
  { value: 'awaiting_other', label: 'Esperan a la otra parte', empty: 'Ninguna conciliación espera la respuesta de la otra parte' },
  { value: 'agreed', label: 'Acordadas', empty: 'No hay conciliaciones acordadas' },
]

const STAFF_TABS: TabDef[] = [
  { value: 'to_conciliate', label: 'Por conciliar', empty: 'No hay grupos fuera de tolerancia por conciliar' },
  { value: 'open', label: 'Abiertas', empty: 'No hay conciliaciones abiertas' },
  { value: 'agreed', label: 'Acordadas', empty: 'No hay conciliaciones acordadas' },
]

type Option = { value: string; label: string }
type InboxPage = ConciliationPage<ConciliationToConciliateRow> | ConciliationPage<ConciliationListRow>

/** La otra organización del grupo para un tenant; para el staff, las dos partes. */
function counterpartName(row: ConciliationGroupComparison, ownOrganizationId: number | null, isStaff: boolean): string {
  const carrier = row.carrier_organization?.name ?? '—'
  const receiving = row.receiving_organization?.name ?? '—'
  if (isStaff || ownOrganizationId === null) return `${carrier} → ${receiving}`
  return row.carrier_organization?.id === ownOrganizationId ? receiving : carrier
}

function differenceText(row: ConciliationGroupComparison): string {
  return `${formatSignedKg(row.discrepancy_kg)} (${formatPercent(row.discrepancy_percentage, true)})`
}

/**
 * Spec 019 (T025, US2, FR-020, research R11): bandeja "Conciliación de pesos"
 * (`conciliations.read`, contracts §1). Pestañas en la URL (`?tab=`, la
 * tarjeta de Inicio enlaza a `awaiting_me` o `to_conciliate`, R9); por
 * defecto "Esperan mi respuesta" (tenant) o "Abiertas" (staff). Filtros
 * compartidos por todas las pestañas: la otra organización, la sede de
 * descargue y el rango de fechas de pesaje. "Por conciliar" lista grupos y
 * enlaza al comparativo con el formulario de apertura (`groups/[groupId]`);
 * las demás, conciliaciones con enlace a su detalle. Sin frame de Figma:
 * mismo lenguaje que los listados de la spec 015.
 */
export function ConciliationsInboxScreen({ initialTab }: { initialTab?: ConciliationTab } = {}) {
  const { isAuthorized, user } = useRequireAuth('conciliations.read')
  const router = useRouter()
  const isStaff = Boolean(user?.is_platform_staff)
  const ownOrganizationId = user?.tenant_organization_id ?? null
  const tabs = isStaff ? STAFF_TABS : TENANT_TABS
  const defaultTab: ConciliationTab = isStaff ? 'open' : 'awaiting_me'

  const [chosenTab, setChosenTab] = useState<ConciliationTab | null>(initialTab ?? null)
  const tab: ConciliationTab = chosenTab && tabs.some((def) => def.value === chosenTab) ? chosenTab : defaultTab
  const [organizationId, setOrganizationId] = useState(ALL)
  const [branchId, setBranchId] = useState(ALL)
  const [weighedFrom, setWeighedFrom] = useState('')
  const [weighedTo, setWeighedTo] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState<{ tab: ConciliationTab; page: InboxPage } | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [filterOptions, setFilterOptions] = useState<ConciliationFilterOptions | null>(null)

  // T025b (contracts §1b): opciones de los dos Select, solo de los grupos
  // visibles para el actor (FR-016), iguales para todas las pestañas. Si
  // fallan, los filtros quedan en "Todas" y la bandeja sigue.
  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    getConciliationFilters()
      .then((options) => !cancelled && setFilterOptions(options))
      .catch(() => !cancelled && setFilterOptions({ counterpart_organizations: [], receiving_branches: [] }))
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    setIsLoading(true)
    listConciliations({
      tab,
      counterpartOrganizationId: organizationId === ALL ? undefined : Number(organizationId),
      receivingBranchId: branchId === ALL ? undefined : Number(branchId),
      weighedFrom: weighedFrom || undefined,
      weighedTo: weighedTo || undefined,
      page,
      perPage: PER_PAGE,
    })
      .then((data) => {
        if (cancelled) return
        setResult({ tab, page: data })
        setError(null)
      })
      .catch((caught) => {
        if (!cancelled) setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, tab, organizationId, branchId, weighedFrom, weighedTo, page])

  if (!isAuthorized) return <EcoLinkSpinner />

  const organizationOptions: Option[] = [
    { value: ALL, label: 'Todas' },
    ...(filterOptions?.counterpart_organizations ?? []).map((org) => ({ value: String(org.id), label: org.name ?? `#${org.id}` })),
  ]
  const branchOptions: Option[] = [
    { value: ALL, label: 'Todas' },
    ...(filterOptions?.receiving_branches ?? []).map((branch) => ({ value: String(branch.id), label: branch.name ?? `#${branch.id}` })),
  ]
  const hasFilters = organizationId !== ALL || branchId !== ALL || weighedFrom !== '' || weighedTo !== ''
  const tabDef = tabs.find((def) => def.value === tab) ?? tabs[0]!
  // Mientras llega la pestaña nueva no se pintan filas de otra forma.
  const current = result?.tab === tab ? result.page : null
  const meta = current?.meta

  function changeTab(next: ConciliationTab) {
    setChosenTab(next)
    setPage(1)
    router.replace(`${BASE_PATH}?tab=${next}`, { scroll: false })
  }

  function clearFilters() {
    setOrganizationId(ALL)
    setBranchId(ALL)
    setWeighedFrom('')
    setWeighedTo('')
    setPage(1)
  }

  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardContent className="flex flex-col gap-4">
          <Tabs value={tab} onValueChange={(value) => changeTab(value as ConciliationTab)}>
            <TabsList className="flex-wrap">
              {tabs.map((def) => (
                <TabsTrigger key={def.value} value={def.value}>
                  {def.label}
                </TabsTrigger>
              ))}
            </TabsList>
          </Tabs>

          <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
            <FilterSelect
              label={isStaff ? 'Organización' : 'Otra organización'}
              options={organizationOptions}
              value={organizationId}
              onChange={(value) => {
                setOrganizationId(value)
                setPage(1)
              }}
            />
            <FilterSelect
              label="Sede de descargue"
              options={branchOptions}
              value={branchId}
              onChange={(value) => {
                setBranchId(value)
                setPage(1)
              }}
            />
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="conciliationsWeighedFrom">Pesado desde</Label>
              <Input
                id="conciliationsWeighedFrom"
                type="date"
                className="w-full sm:w-40"
                value={weighedFrom}
                max={weighedTo || undefined}
                onChange={(event) => {
                  setWeighedFrom(event.target.value)
                  setPage(1)
                }}
              />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="conciliationsWeighedTo">Pesado hasta</Label>
              <Input
                id="conciliationsWeighedTo"
                type="date"
                className="w-full sm:w-40"
                value={weighedTo}
                min={weighedFrom || undefined}
                onChange={(event) => {
                  setWeighedTo(event.target.value)
                  setPage(1)
                }}
              />
            </div>
            {hasFilters && (
              <Button type="button" variant="outline" onClick={clearFilters}>
                Limpiar filtros
              </Button>
            )}
          </div>
        </CardContent>
      </Card>

      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      {!current ? (
        isLoading ? <EcoLinkSpinner /> : null
      ) : current.data.length === 0 ? (
        <p className="text-sm text-muted-foreground">{`${tabDef.empty}${hasFilters ? ' con estos filtros' : ''}.`}</p>
      ) : tab === 'to_conciliate' ? (
        <ToConciliateTable rows={current.data as ConciliationToConciliateRow[]} ownOrganizationId={ownOrganizationId} isStaff={isStaff} />
      ) : (
        <ConciliationTable rows={current.data as ConciliationListRow[]} ownOrganizationId={ownOrganizationId} isStaff={isStaff} />
      )}

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <Button type="button" variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}>
            Anterior
          </Button>
          <span>{`Página ${meta.current_page} de ${meta.last_page}`}</span>
          <Button type="button" variant="outline" size="sm" disabled={page >= meta.last_page} onClick={() => setPage((value) => value + 1)}>
            Siguiente
          </Button>
        </div>
      )}
    </div>
  )
}

function FilterSelect({ label, options, value, onChange }: { label: string; options: Option[]; value: string; onChange: (value: string) => void }) {
  return (
    <div className="flex flex-col gap-1.5">
      <Label>{label}</Label>
      <Select items={options} value={value} onValueChange={(next) => onChange((next as string | null) ?? ALL)}>
        <SelectTrigger aria-label={label} className="w-full sm:w-56">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          {options.map((option) => (
            <SelectItem key={option.value} value={option.value}>
              {option.label}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </div>
  )
}

type TableProps<T> = { rows: T[]; ownOrganizationId: number | null; isStaff: boolean }

// US2 escenario 1: recorrido, fecha de pesaje, sede, tratamiento, gestor, la
// otra organización, declarado, recibido, diferencia y tolerancia.
function ToConciliateTable({ rows, ownOrganizationId, isStaff }: TableProps<ConciliationToConciliateRow>) {
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <Table aria-label="Grupos por conciliar">
        <TableHeader>
          <TableRow>
            <TableHead>Tratamiento · gestor</TableHead>
            <TableHead>Recorrido</TableHead>
            <TableHead>Pesaje</TableHead>
            <TableHead>Sede de descargue</TableHead>
            <TableHead>{isStaff ? 'Transportador → receptora' : 'Otra organización'}</TableHead>
            <TableHead className="text-right">Declarado</TableHead>
            <TableHead className="text-right">Recibido</TableHead>
            <TableHead className="text-right">Diferencia</TableHead>
            <TableHead className="text-right">Tolerancia</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {rows.map((row) => (
            <TableRow key={row.group_id}>
              <TableCell>
                <Link href={`${BASE_PATH}/groups/${row.group_id}`} className={LINK_CLASS}>
                  {groupTitle(row)}
                </Link>
              </TableCell>
              <TableCell>{row.route?.code ?? '—'}</TableCell>
              <TableCell>{formatDateTime(row.weighed_at)}</TableCell>
              <TableCell>{row.receiving_branch?.name ?? '—'}</TableCell>
              <TableCell>{counterpartName(row, ownOrganizationId, isStaff)}</TableCell>
              <TableCell className="text-right tabular-nums">{formatKg(row.declared_unload_kg)}</TableCell>
              <TableCell className="text-right tabular-nums">{formatKg(row.received_weight_kg)}</TableCell>
              <TableCell className="text-right tabular-nums">{differenceText(row)}</TableCell>
              <TableCell className="text-right tabular-nums">{formatPercent(row.tolerance_percent)}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  )
}

function ConciliationTable({ rows, ownOrganizationId, isStaff }: TableProps<ConciliationListRow>) {
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <Table aria-label="Conciliaciones">
        <TableHeader>
          <TableRow>
            <TableHead>Referencia</TableHead>
            <TableHead>Estado</TableHead>
            <TableHead>Tratamiento · gestor</TableHead>
            <TableHead>Recorrido</TableHead>
            <TableHead>Pesaje</TableHead>
            <TableHead>{isStaff ? 'Transportador → receptora' : 'Otra organización'}</TableHead>
            <TableHead>Última propuesta</TableHead>
            <TableHead className="text-right">Acordado</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {rows.map((row) => (
            <TableRow key={row.uuid}>
              <TableCell>
                <Link href={`${BASE_PATH}/${encodeURIComponent(row.uuid)}`} className={LINK_CLASS}>
                  {row.reference_number}
                </Link>
              </TableCell>
              <TableCell>
                <div className="flex flex-col items-start gap-1">
                  <Badge variant={row.status === 'AGREED' ? 'default' : 'outline'}>
                    {row.status_name ?? CONCILIATION_STATUS_LABEL[row.status] ?? row.status}
                  </Badge>
                  {row.status === 'OPEN' && isStaff && row.awaiting_organization && (
                    <span className="text-xs text-muted-foreground">{`Espera a ${row.awaiting_organization.name ?? '—'}`}</span>
                  )}
                </div>
              </TableCell>
              <TableCell>{groupTitle(row)}</TableCell>
              <TableCell>{row.route?.code ?? '—'}</TableCell>
              <TableCell>{formatDateTime(row.weighed_at)}</TableCell>
              <TableCell>{counterpartName(row, ownOrganizationId, isStaff)}</TableCell>
              <TableCell>
                {row.last_proposal ? (
                  <div className="flex flex-col">
                    <span className="tabular-nums">{formatKg(row.last_proposal.quantity_kg)}</span>
                    <span className="text-xs text-muted-foreground">
                      {`${row.last_proposal.organization?.name ?? '—'} · ${formatDateTime(row.last_proposal.created_at)}`}
                    </span>
                  </div>
                ) : (
                  '—'
                )}
              </TableCell>
              <TableCell className="text-right tabular-nums">{formatKg(row.agreed_quantity_kg)}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  )
}
