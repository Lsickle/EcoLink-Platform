'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  fetchEvaluationRequests,
  type EvaluationRequestStatus,
  type WasteEvaluationRequest,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'

const PER_PAGE = 15
const ALL_STATUSES = 'all'

type Scope = 'received' | 'sent'

const STATUS_FILTER_OPTIONS: { value: string; label: string }[] = [
  { value: ALL_STATUSES, label: 'Todas' },
  { value: 'PENDING', label: 'Pendientes' },
  { value: 'FORWARDED', label: 'Reenviadas' },
  { value: 'ASSIGNED', label: 'Con tratamiento asignado' },
  { value: 'DECLINED', label: 'Declinadas' },
]

const ROLE_LABELS: Record<WasteEvaluationRequest['recipient_role'], string> = {
  GESTOR: 'Gestor',
  SUBGESTOR: 'Subgestor',
}

// Spec 006 (FR-006): una solicitud PENDING dirigida a un Gestor se lee como
// "pendiente de asignar tratamiento". Compartido con el detalle.
export function evaluationRequestStatusLabel(request: Pick<WasteEvaluationRequest, 'status' | 'recipient_role'>): string {
  switch (request.status) {
    case 'PENDING':
      return request.recipient_role === 'GESTOR' ? 'Pendiente de asignar tratamiento' : 'Pendiente'
    case 'FORWARDED':
      return 'Reenviada'
    case 'ASSIGNED':
      return 'Tratamiento asignado'
    case 'DECLINED':
      return 'Declinada'
  }
}

export function evaluationRequestStatusVariant(status: EvaluationRequestStatus): 'default' | 'secondary' | 'outline' | 'destructive' {
  if (status === 'PENDING') return 'default'
  if (status === 'DECLINED') return 'destructive'
  if (status === 'ASSIGNED') return 'secondary'
  return 'outline'
}

// Sección "Solicitudes de evaluación" de la pantalla Evaluaciones de
// Tratamiento (spec 006, research R7): `GET /evaluation-requests` ya no cabe en
// el listado de evaluaciones, que filtra por la organización evaluadora.
// Recibidas = soy destinatario (Gestor o Subgestor); Enviadas = las pedí yo
// (Generador, o Subgestor que reenvió).
export function EvaluationRequestsPanel() {
  const router = useRouter()
  const [scope, setScope] = useState<Scope>('received')
  const [statusFilter, setStatusFilter] = useState<string>(ALL_STATUSES)
  const [page, setPage] = useState(1)
  const [requests, setRequests] = useState<WasteEvaluationRequest[]>([])
  const [lastPage, setLastPage] = useState(1)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    setIsLoading(true)
    fetchEvaluationRequests({
      scope,
      status: statusFilter === ALL_STATUSES ? undefined : (statusFilter as EvaluationRequestStatus),
      page,
      perPage: PER_PAGE,
    })
      .then((result) => {
        if (cancelled) return
        setRequests(result.data)
        setLastPage(Math.max(result.last_page, 1))
        setLoadError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setRequests([])
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [scope, statusFilter, page])

  return (
    <section className="flex flex-col gap-3 rounded-xl border border-border p-4" aria-labelledby="evaluation-requests-title">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 id="evaluation-requests-title" className="text-base font-semibold">
            Solicitudes de evaluación
          </h2>
          <p className="text-sm text-muted-foreground">
            Pedidos de evaluación de un residuo, antes de que tengan tratamiento asignado.
          </p>
        </div>
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
          <Tabs
            value={scope}
            onValueChange={(value) => {
              setScope(value as Scope)
              setPage(1)
            }}
          >
            <TabsList>
              <TabsTrigger value="received">Recibidas</TabsTrigger>
              <TabsTrigger value="sent">Enviadas</TabsTrigger>
            </TabsList>
          </Tabs>
          <Select
            items={STATUS_FILTER_OPTIONS}
            value={statusFilter}
            onValueChange={(value) => {
              if (!value) return
              setStatusFilter(value as string)
              setPage(1)
            }}
          >
            <SelectTrigger aria-label="Filtrar solicitudes por estado" className="w-full sm:w-56">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {STATUS_FILTER_OPTIONS.map((option) => (
                <SelectItem key={option.value} value={option.value}>
                  {option.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
      </div>

      {loadError && (
        <p className="text-sm text-destructive" role="alert">
          {loadError}
        </p>
      )}

      {isLoading && requests.length === 0 ? (
        <EcoLinkSpinner />
      ) : (
        <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Residuo</TableHead>
                <TableHead>{scope === 'received' ? 'Solicitada por' : 'Destinatario'}</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Fecha</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {requests.length === 0 && !loadError && (
                <TableRow>
                  <TableCell colSpan={4} className="text-center text-muted-foreground">
                    {scope === 'received'
                      ? 'No tiene solicitudes de evaluación recibidas.'
                      : 'No tiene solicitudes de evaluación enviadas.'}
                  </TableCell>
                </TableRow>
              )}
              {requests.map((request) => (
                <TableRow
                  key={request.id}
                  className="cursor-pointer"
                  onClick={() => router.push(`/admin/evaluation-requests/${request.id}`)}
                >
                  <TableCell>
                    <span className="text-primary hover:underline">
                      {request.waste?.code ? `${request.waste.code} · ` : ''}
                      {request.waste?.name ?? `Residuo #${request.waste_id}`}
                    </span>
                  </TableCell>
                  <TableCell>
                    {scope === 'received' ? (
                      // El backend oculta al Generador cuando hay intermediario (R8).
                      request.requested_by_organization?.legal_name ?? '—'
                    ) : (
                      <span className="flex flex-col">
                        <span>{request.recipient_organization?.legal_name ?? '—'}</span>
                        <span className="text-xs text-muted-foreground">{ROLE_LABELS[request.recipient_role]}</span>
                      </span>
                    )}
                  </TableCell>
                  <TableCell>
                    <Badge variant={evaluationRequestStatusVariant(request.status)}>
                      {evaluationRequestStatusLabel(request)}
                    </Badge>
                  </TableCell>
                  <TableCell className="text-muted-foreground">{formatDate(request.created_at)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      {lastPage > 1 && (
        <div className="flex items-center justify-end gap-2">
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
      )}
    </section>
  )
}
