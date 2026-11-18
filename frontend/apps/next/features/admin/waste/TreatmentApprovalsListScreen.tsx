'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  fetchTreatmentApprovals,
  type AdminTreatmentApproval,
  type TreatmentApprovalCommercialStatus,
  type TreatmentApprovalTechnicalStatus,
} from 'app/features/admin/api'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { AWAITING_ME_FILTER, AWAITING_ME_LABEL, canFilterAwaitingMe, listFilterUrl, withUrlOption } from '../listUrlFilters'
import { AppliedFilterNotice } from '../AppliedFilterNotice'
import {
  COMMERCIAL_STATUS_LABELS,
  CommercialStatusBadge,
  TECHNICAL_STATUS_LABELS,
  TechnicalStatusBadge,
} from './treatmentApprovalStatus'

const PER_PAGE = 15
const SEARCH_DEBOUNCE_MS = 300
const allFilterValue = 'all'

const TECHNICAL_STATUSES: TreatmentApprovalTechnicalStatus[] = ['PENDING', 'APPROVED', 'REJECTED', 'RESTRICTED']
const COMMERCIAL_STATUSES: TreatmentApprovalCommercialStatus[] = [
  'DRAFT',
  'QUOTED',
  'NEGOTIATING',
  'APPROVED',
  'REJECTED',
  'CANCELLED',
]

const technicalFilterOptions = [
  { value: allFilterValue, label: 'Todos' },
  ...TECHNICAL_STATUSES.map((status) => ({ value: status, label: TECHNICAL_STATUS_LABELS[status] })),
]

const commercialFilterOptions = [
  { value: allFilterValue, label: 'Todos' },
  ...COMMERCIAL_STATUSES.map((status) => ({ value: status, label: COMMERCIAL_STATUS_LABELS[status] })),
]

// Nombre del tratamiento: las filas OWNER traen `treatment` (enmascaradas, sin
// `branch_treatment`); las del Gestor, `branch_treatment.operational_name`.
function treatmentName(approval: AdminTreatmentApproval): string {
  if (approval.treatment?.name) return approval.treatment.name
  if (approval.branch_treatment?.operational_name) return approval.branch_treatment.operational_name
  return approval.branch_treatment_id != null ? `Tratamiento #${approval.branch_treatment_id}` : '—'
}

function treatmentApprovalPrice(approval: AdminTreatmentApproval): string {
  return approval.unit_price != null ? `${approval.unit_price} ${approval.currency}/${approval.billing_unit}` : '—'
}

// Spec 008 (US5): una línea "Gestor"/"Subgestor" por eje, solo cuando el
// backend manda los datos del Subgestor (al propio Subgestor y a EcoLink).
function PartyLine({ party, children }: { party: string; children: React.ReactNode }) {
  return (
    <div className="flex items-center gap-1.5">
      <span className="w-16 text-xs text-muted-foreground">{party}</span>
      {children}
    </div>
  )
}

// "Evaluación del Gestor" (waste_treatment_approvals) -- listado GENERAL
// desde la perspectiva del GESTOR evaluador (acceso dual: platform staff ve
// todas, un Gestor solo las suyas por `organization_id`, ver
// `WasteTreatmentApprovalController::index()`). Sin botón "Crear" -- las
// solicitudes SIEMPRE se crean desde el detalle de un Residuo (el Generador
// elige el tratamiento, esa elección ES la invitación), nunca desde este
// listado. Sin KPIs -- `index()` no los calcula (a diferencia de
// BranchTreatmentsListScreen.tsx/VehiclesListScreen.tsx).
//
// GAP de contrato parcial (queda solo el de "Tratamiento"): `index()`
// eager-carga `branchTreatment:id,operational_name,branch_id,treatment_id`
// (SIN `treatment` anidado) -- por eso la columna "Tratamiento" usa
// `operational_name` (el nombre que el propio Gestor le dio a esa
// habilitación) en vez del nombre del tratamiento base, con el nombre del
// Gestor (`approval.organization.legal_name` -- ESTE SÍ disponible en
// `index()`, es el otro lado de la relación cruzada) como subtítulo -- útil
// sobre todo para platform staff, que ve evaluaciones de múltiples Gestores
// a la vez. La columna "Organización Generadora" (el dueño del residuo, NO
// el Gestor) SÍ resuelve a nombre real (`approval.waste.organization.legal_name`)
// -- `index()` ahora eager-carga `waste.organization:id,legal_name` (fix de
// gap de contrato, antes mostraba "—"). El detalle (`show()`) sigue trayendo
// ambos lados completos, ver TreatmentApprovalDetailScreen.tsx.
//
// Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
// reales, 2026-08-09): cuando la fila llegó vía reenvío de un Subgestor
// (`forwarded_by_organization` no `null`), esta MISMA columna muestra
// "Remitido por: {Subgestor}" en vez del nombre del Generador -- el backend
// ya devuelve `waste.organization: null` para esos casos (ver
// `WasteTreatmentApprovalController::maskForwardedWasteOrganization()`), el
// dato NO se pierde en base de datos, solo no se expone a este actor.
//
// Spec 017 (T022, aclaración 6): `initialAwaiting` viene de `?awaiting=me`
// (tarjeta "Evaluaciones por responder"): "Esperando mi decisión" es una opción
// del filtro técnico, solo para Gestor/Subgestor (lo que espera su respuesta
// técnica lo decide el backend).
//
// Spec 017 (`evaluations_waiting`): `initialTechnicalStatus` (cualquier código
// que mande el backend) e `initialPerspective` vienen de `?technical_status=` y
// `?perspective=owner`; "Solo mis residuos" se ve como filtro aplicado.
export function TreatmentApprovalsListScreen({
  initialAwaiting,
  initialTechnicalStatus,
  initialPerspective,
}: { initialAwaiting?: 'me'; initialTechnicalStatus?: string; initialPerspective?: 'owner' } = {}) {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('treatment_approvals.read')
  const canAwait = canFilterAwaitingMe(user)
  const [technicalAll, ...technicalStatuses] = technicalFilterOptions
  const technicalOptions = withUrlOption(
    [technicalAll!, ...(canAwait ? [{ value: AWAITING_ME_FILTER, label: AWAITING_ME_LABEL }] : []), ...technicalStatuses],
    initialTechnicalStatus,
    TECHNICAL_STATUS_LABELS as Record<string, string>
  )

  const [approvals, setApprovals] = useState<AdminTreatmentApproval[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [technicalStatusFilter, setTechnicalStatusFilter] = useState(() =>
    initialAwaiting === 'me' && canAwait ? AWAITING_ME_FILTER : (initialTechnicalStatus ?? allFilterValue)
  )
  const [ownerOnly, setOwnerOnly] = useState(initialPerspective === 'owner')
  const [commercialStatusFilter, setCommercialStatusFilter] = useState(allFilterValue)

  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)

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
    fetchTreatmentApprovals({
      page,
      perPage: PER_PAGE,
      search: search || undefined,
      technicalStatus:
        technicalStatusFilter === allFilterValue || technicalStatusFilter === AWAITING_ME_FILTER
          ? undefined
          : (technicalStatusFilter as TreatmentApprovalTechnicalStatus),
      ...(technicalStatusFilter === AWAITING_ME_FILTER ? { awaiting: 'me' as const } : {}),
      ...(ownerOnly ? { perspective: 'owner' as const } : {}),
      commercialStatus: commercialStatusFilter === allFilterValue ? undefined : (commercialStatusFilter as TreatmentApprovalCommercialStatus),
    })
      .then((result) => {
        if (cancelled) return
        setApprovals(result.data)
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
  }, [isAuthorized, page, search, technicalStatusFilter, commercialStatusFilter, ownerOnly])

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  // Decisión del usuario (2026-11-06): el Generador ve aquí las evaluaciones
  // de sus residuos (`viewer_perspective: 'OWNER'`). Para él "Organización
  // Generadora" sería la propia, así que la columna pasa a "Contraparte" y
  // muestra quién evalúa. Si la página mezcla perspectivas (organización con
  // varios roles), cada fila rotula su contraparte ("Evaluado por" /
  // "Generador" / "Remitido por") para que no se confundan. Sin filas OWNER
  // la columna queda como antes.
  const hasOwnerRows = approvals.some((approval) => approval.viewer_perspective === 'OWNER')

  const rangeStart = total === 0 ? 0 : (page - 1) * PER_PAGE + 1
  const rangeEnd = Math.min(page * PER_PAGE, total)

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
        <Input
          placeholder="Buscar por residuo…"
          value={searchInput}
          onChange={(event) => setSearchInput(event.target.value)}
          className="sm:max-w-xs"
          aria-label="Buscar evaluaciones de residuos"
        />
        <Select
          items={technicalOptions}
          value={technicalStatusFilter}
          onValueChange={(value) => {
            if (!value) return
            setTechnicalStatusFilter(value as string)
            setPage(1)
          }}
        >
          <SelectTrigger aria-label="Filtrar por estado técnico" className="w-full sm:w-56">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {technicalOptions.map((option) => (
              <SelectItem key={option.value} value={option.value}>
                {option.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <Select
          items={commercialFilterOptions}
          value={commercialStatusFilter}
          onValueChange={(value) => {
            if (!value) return
            setCommercialStatusFilter(value as string)
            setPage(1)
          }}
        >
          <SelectTrigger aria-label="Filtrar por estado comercial" className="w-full sm:w-56">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {commercialFilterOptions.map((option) => (
              <SelectItem key={option.value} value={option.value}>
                {option.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      {ownerOnly && (
        <AppliedFilterNotice
          label="Solo mis residuos"
          onClear={() => {
            setOwnerOnly(false)
            setPage(1)
            // Conserva "Esperando mi decisión" o el estado técnico (hallazgo T036a).
            router.replace(listFilterUrl('/admin/treatment-approvals', technicalStatusFilter, 'technical_status'))
          }}
        />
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
                <TableHead>Residuo</TableHead>
                <TableHead>{hasOwnerRows ? 'Contraparte' : 'Organización Generadora'}</TableHead>
                <TableHead>Tratamiento</TableHead>
                <TableHead>Evaluación técnica</TableHead>
                <TableHead>Evaluación comercial</TableHead>
                <TableHead>Precio</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {approvals.length === 0 && (
                <TableRow>
                  <TableCell colSpan={6} className="text-center text-muted-foreground">
                    No hay evaluaciones de residuos que coincidan con los filtros.
                  </TableCell>
                </TableRow>
              )}
              {approvals.map((approval) => (
                <TableRow key={approval.id}>
                  <TableCell>
                    <button
                      type="button"
                      className="text-left hover:underline"
                      onClick={() => router.push(`/admin/treatment-approvals/${approval.id}`)}
                    >
                      <div className="font-medium">{approval.waste?.name ?? '—'}</div>
                      <div className="text-xs text-muted-foreground">{approval.waste?.code ?? '—'}</div>
                    </button>
                  </TableCell>
                  <TableCell className="text-muted-foreground">
                    {approval.viewer_perspective === 'OWNER' ? (
                      <span>Evaluado por: {approval.organization?.legal_name ?? '—'}</span>
                    ) : approval.forwarded_by_organization ? (
                      <span title="El Generador reenvió este residuo a través de un Subgestor -- su identidad no se expone en esta pantalla.">
                        Remitido por: {approval.forwarded_by_organization.legal_name}
                      </span>
                    ) : (
                      <span>
                        {hasOwnerRows ? 'Generador: ' : ''}
                        {approval.waste?.organization?.legal_name ?? '—'}
                      </span>
                    )}
                  </TableCell>
                  <TableCell>
                    <div>{treatmentName(approval)}</div>
                    {/* En OWNER la organización ya figura como contraparte. */}
                    {approval.viewer_perspective !== 'OWNER' && (
                      <div className="text-xs text-muted-foreground">{approval.organization?.legal_name ?? '—'}</div>
                    )}
                  </TableCell>
                  <TableCell>
                    {approval.intermediary_technical_status != null ? (
                      <div className="flex flex-col gap-1">
                        <PartyLine party="Gestor">
                          <TechnicalStatusBadge status={approval.technical_status} />
                        </PartyLine>
                        <PartyLine party="Subgestor">
                          <TechnicalStatusBadge status={approval.intermediary_technical_status} />
                        </PartyLine>
                      </div>
                    ) : (
                      <TechnicalStatusBadge status={approval.technical_status} stage={approval.technical_stage} />
                    )}
                  </TableCell>
                  <TableCell>
                    {approval.intermediary_commercial_status != null ? (
                      <div className="flex flex-col gap-1">
                        <PartyLine party="Gestor">
                          <CommercialStatusBadge status={approval.commercial_status} />
                        </PartyLine>
                        <PartyLine party="Subgestor">
                          <CommercialStatusBadge status={approval.intermediary_commercial_status} />
                        </PartyLine>
                      </div>
                    ) : (
                      <CommercialStatusBadge status={approval.commercial_status} />
                    )}
                  </TableCell>
                  <TableCell className="text-muted-foreground">
                    <div>{treatmentApprovalPrice(approval)}</div>
                    {approval.intermediary_unit_price != null && (
                      <div className="text-xs">
                        Subgestor: {approval.intermediary_unit_price} {approval.intermediary_currency ?? ''}/
                        {approval.intermediary_billing_unit ?? ''}
                      </div>
                    )}
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
        <span className="text-sm text-muted-foreground">
          Mostrando {rangeStart}–{rangeEnd} de {total} evaluaciones de residuos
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
