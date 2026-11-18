'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Button } from '@/components/ui/button'
import { fetchUnloadRequests, type AdminUnloadRequest } from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  AWAITING_ME_FILTER,
  AWAITING_ME_LABEL,
  canFilterAwaitingMe,
  initialFilterValue,
  listFilterParams,
  listFilterUrl,
  withUrlOption,
} from '../listUrlFilters'
import { AppliedFilterNotice } from '../AppliedFilterNotice'

const PER_PAGE = 15
const SEARCH_DEBOUNCE_MS = 300
const allFilterValue = 'all'

// Etiquetas de códigos de estado que no son de un solo estado del catálogo
// (spec 017: el backend puede enlazar con `status=in_progress`).
const URL_STATUS_LABELS: Record<string, string> = { in_progress: 'En curso' }

// `unload_request_statuses.code` reales sembrados (`UnloadRequestStatusSeeder`,
// D-PRG-02) -- grafo grueso, sin agregado por ítems. Spec 009 suma
// `INTERMEDIARY_APPROVED` ("Pendiente del Gestor", FR-021).
const STATUS_FILTER_OPTIONS = [
  { value: allFilterValue, label: 'Todos' },
  { value: 'DRAFT', label: 'Borrador' },
  { value: 'SUBMITTED', label: 'Enviada' },
  { value: 'INTERMEDIARY_APPROVED', label: 'Pendiente del Gestor' },
  { value: 'APPROVED', label: 'Aprobada' },
  { value: 'REJECTED', label: 'Rechazada' },
  // Spec 012 (D5): estado final nuevo.
  { value: 'CANCELLED', label: 'Cancelada' },
  // Spec 015 (T028a, aclaración 11): gestor externo (sin aprobación en EcoLink).
  { value: 'EXTERNAL', label: 'Gestor externo' },
  { value: 'EXTERNAL_CLOSED', label: 'Cerrada con comprobante del gestor externo' },
  // Spec 015 (T038b, aclaración 17): final de la UR de una planta de EcoLink
  // al cerrar todas sus recepciones del recorrido.
  { value: 'RECEIVED', label: 'Recibida' },
]

const STATUS_BADGE_VARIANT: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  DRAFT: 'secondary',
  SUBMITTED: 'outline',
  INTERMEDIARY_APPROVED: 'outline',
  APPROVED: 'default',
  REJECTED: 'destructive',
  CANCELLED: 'destructive',
  EXTERNAL: 'secondary',
  EXTERNAL_CLOSED: 'default',
  RECEIVED: 'default',
}

function statusBadgeVariant(code: string | undefined): 'default' | 'secondary' | 'destructive' | 'outline' {
  return (code && STATUS_BADGE_VARIANT[code]) || 'outline'
}

// "Pendiente del Gestor" comparte variante con "Enviada"; un acento ámbar la
// distingue de un vistazo (FR-021: de quién depende la solicitud).
const STATUS_BADGE_CLASS: Record<string, string> = {
  INTERMEDIARY_APPROVED: 'border-amber-400 text-amber-800 dark:border-amber-600 dark:text-amber-200',
}

/**
 * Listado de `unload_requests`. Sin frame de Figma propio para el LISTADO
 * (la cita de recepción se programa en el Calendario de Recepciones y en el
 * detalle, spec 010) -- diseño PROPUESTO, mismo lenguaje
 * visual ya usado en `ManifestLoadsListScreen.tsx` (filtros Búsqueda/Estado +
 * tabla + badges de estado por color).
 *
 * `index()` solo acepta `search`/`status` como filtros -- SIN
 * `organization_id` (a diferencia de `ManifestLoadsListScreen`, ver AVISO en
 * `fetchUnloadRequests()`): el acceso DUAL NO simétrico ya lo resuelve el
 * backend por `carrier_organization_id`/`receivingBranch.organization_id`
 * del propio actor (`UnloadRequestPolicy`).
 *
 * Spec 017 (T022, aclaración 6): `initialAwaiting` / `initialStatus` vienen de
 * `?awaiting=me` / `?status=` (tarjetas de Inicio). "Esperando mi decisión" es
 * una opción más del filtro, solo para Gestor/Subgestor; en cadena le cuenta al
 * Subgestor antes que al Gestor (spec 009, lo decide el backend). `?status=`
 * acepta cualquier código y lo agrega al filtro.
 */
export function UnloadRequestsListScreen({
  initialStatus,
  initialAwaiting,
  initialOwn = false,
}: { initialStatus?: string; initialAwaiting?: 'me'; initialOwn?: boolean } = {}) {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('unload_requests.read')
  const canAwait = canFilterAwaitingMe(user)
  const [baseAll, ...baseStatuses] = STATUS_FILTER_OPTIONS
  const statusFilterOptions = withUrlOption(
    [baseAll!, ...(canAwait ? [{ value: AWAITING_ME_FILTER, label: AWAITING_ME_LABEL }] : []), ...baseStatuses],
    initialStatus,
    URL_STATUS_LABELS
  )
  // FR-002 (spec 009): el botón solo con permiso de creación.
  const canCreate = (user?.permissions ?? []).includes('unload_requests.create')

  const [unloadRequests, setUnloadRequests] = useState<AdminUnloadRequest[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState(() => initialFilterValue({ awaiting: initialAwaiting, status: initialStatus, canAwait }))
  // Spec 017 (aclaraciones 14–15): `?own=1` desde "en curso" de Inicio.
  const [ownOnly, setOwnOnly] = useState(initialOwn)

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
    fetchUnloadRequests({
      page,
      perPage: PER_PAGE,
      search: search || undefined,
      ...listFilterParams(statusFilter),
      ...(ownOnly ? { own: true } : {}),
    })
      .then((result) => {
        if (cancelled) return
        setUnloadRequests(result.data)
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
  }, [isAuthorized, page, search, statusFilter, ownOnly])

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  const rangeStart = total === 0 ? 0 : (page - 1) * PER_PAGE + 1
  const rangeEnd = Math.min(page * PER_PAGE, total)

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <div className="flex flex-1 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
          <Input
            placeholder="Buscar por número de solicitud…"
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
            className="sm:max-w-xs"
            aria-label="Buscar solicitudes de descargue"
          />
          <Select
            items={statusFilterOptions}
            value={statusFilter}
            onValueChange={(value) => {
              if (!value) return
              setStatusFilter(value as string)
              setPage(1)
            }}
          >
            <SelectTrigger aria-label="Filtrar por estado" className="w-full sm:w-56">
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
        {canCreate && (
          <Button onClick={() => router.push('/admin/unload-requests/new')}>Nueva solicitud de descargue</Button>
        )}
      </div>

      {ownOnly && (
        <AppliedFilterNotice
          label="Solo las mías"
          onClear={() => {
            setOwnOnly(false)
            setPage(1)
            router.replace(listFilterUrl('/admin/unload-requests', statusFilter))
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
                <TableHead>Número</TableHead>
                <TableHead>Destinatario</TableHead>
                <TableHead>Sede Receptora</TableHead>
                <TableHead>Transportador</TableHead>
                <TableHead>Programación</TableHead>
                <TableHead>Modalidad</TableHead>
                <TableHead>Fecha</TableHead>
                <TableHead>Estado</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {unloadRequests.length === 0 && (
                <TableRow>
                  <TableCell colSpan={8} className="text-center text-muted-foreground">
                    No hay solicitudes de descargue que coincidan con los filtros.
                  </TableCell>
                </TableRow>
              )}
              {unloadRequests.map((unloadRequest) => (
                <TableRow key={unloadRequest.id}>
                  <TableCell>
                    <Button
                      variant="link"
                      className="h-auto p-0"
                      onClick={() => router.push(`/admin/unload-requests/${unloadRequest.id}`)}
                    >
                      {unloadRequest.request_number}
                    </Button>
                  </TableCell>
                  <TableCell className="text-muted-foreground">
                    {unloadRequest.target_organization?.legal_name ?? '—'}
                  </TableCell>
                  <TableCell className="text-muted-foreground">{unloadRequest.receiving_branch?.name ?? '—'}</TableCell>
                  <TableCell className="text-muted-foreground">
                    {unloadRequest.carrier_organization?.legal_name ?? '—'}
                  </TableCell>
                  <TableCell className="text-muted-foreground">
                    {unloadRequest.transport_schedule?.schedule_number ?? '—'}
                  </TableCell>
                  <TableCell className="text-muted-foreground">
                    {unloadRequest.service_modality === 'SELF_TRANSPORT' ? 'Autotransporte' : 'Recolección'}
                  </TableCell>
                  <TableCell className="text-muted-foreground">{formatDate(unloadRequest.created_at)}</TableCell>
                  <TableCell>
                    <Badge
                      variant={statusBadgeVariant(unloadRequest.unload_request_status?.code)}
                      className={STATUS_BADGE_CLASS[unloadRequest.unload_request_status?.code ?? '']}
                    >
                      {unloadRequest.unload_request_status?.name ?? '—'}
                    </Badge>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
        <span className="text-sm text-muted-foreground">
          Mostrando {rangeStart}–{rangeEnd} de {total} solicitudes
        </span>
        <div className="flex items-center gap-2">
          <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((current) => current - 1)}>
            Anterior
          </Button>
          <span className="text-sm text-muted-foreground">
            Página {page} de {lastPage}
          </span>
          <Button variant="outline" size="sm" disabled={page >= lastPage} onClick={() => setPage((current) => current + 1)}>
            Siguiente
          </Button>
        </div>
      </div>
    </div>
  )
}
