'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useId, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { NotFoundError } from 'app/lib/api-client'
import { listTreatmentExecutions, treatmentStatusCodeOf } from 'app/features/admin/treatmentExecutionsApi'
import {
  TREATMENT_EXECUTION_STATUSES,
  TREATMENT_EXECUTION_STATUS_LABEL,
  type TreatmentExecutionFilters,
  type TreatmentExecutionPage,
  type TreatmentExecutionStatusCode,
  type TreatmentRef,
} from 'app/features/admin/treatmentExecutionsTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDate } from '../certificates/certificateFormat'
import { formatKg } from '../unload-receptions/receptionFormat'
import { ALL, DateFilter, FilterSelect, filterItems, idOrUndefined, mergeOptions, type FilterOption } from './TreatmentFilterControls'
import { LINK_CLASS, TREATMENT_STATUS_BADGE, treatmentExecutionHref, treatmentExecutionsUrl, treatmentStatusLabel } from './treatmentFormat'

const STATUS_ITEMS: FilterOption[] = [
  { value: ALL, label: 'Todos' },
  ...TREATMENT_EXECUTION_STATUSES.map((status) => ({ value: status, label: TREATMENT_EXECUTION_STATUS_LABEL[status] })),
]

function withoutEmpty(filters: TreatmentExecutionFilters): TreatmentExecutionFilters {
  const next = { ...filters }
  for (const key of Object.keys(next) as Array<keyof TreatmentExecutionFilters>) {
    if (next[key] === undefined || next[key] === '') delete next[key]
  }
  return next
}

/**
 * Spec 025 (T019, US4 escenario 1, FR-015, contracts §2): "Tratamientos"
 * (`/admin/treatments/executions`), lista del gestor con filtros en la URL
 * por estado, sede, tratamiento y fechas. El código enlaza al detalle.
 */
export function TreatmentExecutionsListScreen({ initialFilters = {}, initialPage = 1 }: { initialFilters?: TreatmentExecutionFilters; initialPage?: number } = {}) {
  const { isAuthorized, user } = useRequireAuth('treatments.executions.read')
  const router = useRouter()
  const ids = useId()
  const [filters, setFilters] = useState<TreatmentExecutionFilters>(initialFilters)
  const [pageNumber, setPageNumber] = useState(initialPage)
  const [result, setResult] = useState<{ key: string; page: TreatmentExecutionPage } | null>(null)
  const [gestors, setGestors] = useState<TreatmentRef[]>([])
  const [branches, setBranches] = useState<TreatmentRef[]>([])
  const [treatments, setTreatments] = useState<TreatmentRef[]>([])
  const [error, setError] = useState<string | null>(null)
  const requestKey = JSON.stringify({ filters, pageNumber })

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    listTreatmentExecutions({ ...filters, page: pageNumber })
      .then((page) => {
        if (cancelled) return
        setResult({ key: requestKey, page })
        setGestors((previous) => mergeOptions(previous, page.meta?.filters?.gestors))
        setBranches((previous) => mergeOptions(previous, page.meta?.filters?.branches))
        setTreatments((previous) => mergeOptions(previous, page.meta?.filters?.treatments))
        setError(null)
      })
      .catch((caught) => {
        if (cancelled) return
        setError(
          caught instanceof NotFoundError
            ? 'No se encontraron los tratamientos o no tiene acceso a ellos.'
            : caught instanceof Error
              ? caught.message
              : 'No se pudieron cargar los tratamientos.'
        )
      })
    return () => {
      cancelled = true
    }
    // `requestKey` resume `filters` y `pageNumber`.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, requestKey])

  if (!isAuthorized) return <EcoLinkSpinner />

  function apply(nextFilters: TreatmentExecutionFilters, nextPage = 1) {
    const clean = withoutEmpty(nextFilters)
    setFilters(clean)
    setPageNumber(nextPage)
    router.replace(treatmentExecutionsUrl(clean, nextPage), { scroll: false })
  }

  function changeFilter(patch: Partial<TreatmentExecutionFilters>) {
    apply({ ...filters, ...patch })
  }

  const current = result?.key === requestKey ? result.page : null
  const meta = current?.meta
  const hasFilters = Object.keys(filters).length > 0
  // Clarification 10: el staff filtra por gestor y ve la columna.
  const isStaff = Boolean(user?.is_platform_staff)
  const gestorName = (id: number | undefined) => (id === undefined ? '—' : (gestors.find((gestor) => gestor.id === id)?.name ?? `#${id}`))

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <Card>
        <CardContent>
          <div role="group" aria-label="Filtros" className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-5">
            {isStaff && (
              <FilterSelect
                label="Gestor"
                items={filterItems(gestors, 'Todos', filters.gestor_organization_id)}
                value={filters.gestor_organization_id ? String(filters.gestor_organization_id) : ALL}
                onChange={(value) => changeFilter({ gestor_organization_id: idOrUndefined(value) })}
              />
            )}
            <FilterSelect
              label="Estado"
              items={STATUS_ITEMS}
              value={filters.status ?? ALL}
              onChange={(value) => changeFilter({ status: value === ALL ? undefined : (value as TreatmentExecutionStatusCode) })}
            />
            <FilterSelect
              label="Sede"
              items={filterItems(branches, 'Todas', filters.branch_id)}
              value={filters.branch_id ? String(filters.branch_id) : ALL}
              onChange={(value) => changeFilter({ branch_id: idOrUndefined(value) })}
            />
            <FilterSelect
              label="Tratamiento"
              items={filterItems(treatments, 'Todos', filters.treatment_id)}
              value={filters.treatment_id ? String(filters.treatment_id) : ALL}
              onChange={(value) => changeFilter({ treatment_id: idOrUndefined(value) })}
            />
            <DateFilter id={`${ids}-from`} label="Desde" value={filters.from} max={filters.to} onChange={(value) => changeFilter({ from: value })} />
            <DateFilter id={`${ids}-to`} label="Hasta" value={filters.to} min={filters.from} onChange={(value) => changeFilter({ to: value })} />
          </div>
          {hasFilters && (
            <div className="mt-3 flex justify-end">
              <Button type="button" variant="ghost" onClick={() => apply({})}>
                Limpiar filtros
              </Button>
            </div>
          )}
        </CardContent>
      </Card>

      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}

      {!current ? (
        error ? null : <EcoLinkSpinner />
      ) : current.data.length === 0 ? (
        <p className="text-sm text-muted-foreground">{hasFilters ? 'Ningún tratamiento coincide con los filtros.' : 'Todavía no hay tratamientos registrados.'}</p>
      ) : (
        <>
          <div className="overflow-x-auto rounded-lg border">
            <Table aria-label="Tratamientos">
              <TableHeader>
                <TableRow>
                  {isStaff && <TableHead>Gestor</TableHead>}
                  <TableHead>Código</TableHead>
                  <TableHead>Estado</TableHead>
                  <TableHead>Sede</TableHead>
                  <TableHead>Tratamiento</TableHead>
                  <TableHead>Inicio</TableHead>
                  <TableHead>Fin</TableHead>
                  <TableHead className="text-right">Residuos</TableHead>
                  <TableHead className="text-right">Total tratado</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {current.data.map((row) => {
                  const code = treatmentStatusCodeOf(row.status)
                  return (
                    <TableRow key={row.uuid}>
                      {isStaff && <TableCell className="text-sm">{gestorName(row.gestor_organization_id)}</TableCell>}
                      <TableCell>
                        <Link href={treatmentExecutionHref(row.uuid)} className={LINK_CLASS}>
                          {row.code}
                        </Link>
                      </TableCell>
                      <TableCell>
                        <Badge variant={TREATMENT_STATUS_BADGE[code] ?? 'outline'}>
                          {treatmentStatusLabel(code, typeof row.status === 'string' ? null : row.status.name)}
                        </Badge>
                      </TableCell>
                      <TableCell className="text-sm">{row.branch.name ?? '—'}</TableCell>
                      <TableCell className="text-sm">{row.treatment.name ?? '—'}</TableCell>
                      <TableCell className="text-sm whitespace-nowrap">{formatDate(row.started_on)}</TableCell>
                      <TableCell className="text-sm whitespace-nowrap">{formatDate(row.finished_on)}</TableCell>
                      <TableCell className="text-right text-sm tabular-nums">{row.inputs_count}</TableCell>
                      <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(row.total_kg)}</TableCell>
                    </TableRow>
                  )
                })}
              </TableBody>
            </Table>
          </div>

          {meta && meta.last_page > 1 && (
            <nav aria-label="Paginación" className="flex items-center justify-end gap-3 text-sm">
              <Button type="button" variant="outline" size="sm" disabled={pageNumber <= 1} onClick={() => apply(filters, pageNumber - 1)}>
                Anterior
              </Button>
              <span>{`Página ${meta.current_page} de ${meta.last_page}`}</span>
              <Button type="button" variant="outline" size="sm" disabled={pageNumber >= meta.last_page} onClick={() => apply(filters, pageNumber + 1)}>
                Siguiente
              </Button>
            </nav>
          )}
        </>
      )}
    </div>
  )
}
