'use client'

import { useEffect, useState } from 'react'
import { ClipboardListIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  ApiValidationError,
  approveServiceRequest,
  cancelServiceRequest,
  ConflictError,
  fetchCancellationReasons,
  fetchServiceRequest,
  rejectServiceRequest,
  reopenServiceRequest,
  submitServiceRequest,
  type AdminCancellationReason,
  type AdminServiceRequestDetail,
  type AdminServiceRequestItem,
  type AdminServiceRequestItemReduced,
  type ServiceRequestDecider,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ServiceRequestCollectionsBlock, SCHEDULING_STATUS_LABEL } from './ServiceRequestCollectionsBlock'
import { ServiceRequestQuantitiesBlock } from './ServiceRequestQuantitiesBlock'
import { SERVICE_REQUEST_ITEM_TREATMENT_LABEL } from 'app/features/admin/treatmentExecutionsTypes'
import { formatDate as formatPlainDate } from '../certificates/certificateFormat'

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-1.5">
      <span className="text-sm font-medium">{label}</span>
      <div className="text-sm text-muted-foreground">{children}</div>
    </div>
  )
}

// Discrimina entre la forma COMPLETA de un ítem y la REDUCIDA (ítem ajeno,
// visible solo para un Gestor sin acceso a él) -- ver AVISO completo en
// `AdminServiceRequestDetail` (types.ts). `waste_id` solo existe en la forma
// completa.
function isFullServiceRequestItem(
  item: AdminServiceRequestItem | AdminServiceRequestItemReduced
): item is AdminServiceRequestItem {
  return 'waste_id' in item
}

const STATUS_BADGE_VARIANT: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  DRAFT: 'secondary',
  SUBMITTED: 'outline',
  UNDER_REVIEW: 'outline',
  INTERMEDIARY_APPROVED: 'outline',
  APPROVED: 'default',
  REJECTED: 'destructive',
  SCHEDULED: 'default',
  IN_EXECUTION: 'default',
  COMPLETED: 'default',
  CANCELLED: 'destructive',
}

// Spec 011 (FR-010): aviso cuando otra persona decidió primero (409).
const CONFLICT_NOTICE =
  'La solicitud cambió mientras la revisabas (otra persona ya la decidió). Se recargó con su estado actual.'

// Spec 011 (FR-002): mismo rango que `ServiceRequestController::reject()`.
const REJECTION_REASON_MIN = 3
const REJECTION_REASON_MAX = 2000

// Estados con un paso pendiente de decisión (spec 011, FR-007): nunca
// Borrador, Aprobada, Rechazada ni Cancelada.
const DECIDABLE_STATUS_CODES = ['SUBMITTED', 'UNDER_REVIEW', 'INTERMEDIARY_APPROVED']

// Fecha y hora de una decisión, en la hora de Colombia.
// Spec 025 (T019, FR-016, contracts §12): estado de tratamiento por residuo.
const TREATMENT_STATUS_BADGE_CLASS: Record<string, string> = {
  PENDING: '',
  IN_PROGRESS: 'border-sky-600 text-sky-800 dark:text-sky-300',
  TREATED: 'border-emerald-600 text-emerald-800 dark:text-emerald-300',
  // Spec 028 (FR-015, R6).
  CERTIFIED: 'border-emerald-700 bg-emerald-600/10 text-emerald-900 dark:text-emerald-200',
}

function TreatmentStatusCell({ item }: { item: AdminServiceRequestItem }) {
  if (!item.treatment_status) return <span className="text-muted-foreground">—</span>
  const from = item.treated_from ? formatPlainDate(item.treated_from) : null
  const until = item.treated_until ? formatPlainDate(item.treated_until) : null
  const dates = from && until ? `Del ${from} al ${until}` : from ? `Desde el ${from}` : until ? `Hasta el ${until}` : null
  return (
    <div className="flex flex-col items-start gap-0.5">
      <Badge variant="outline" className={TREATMENT_STATUS_BADGE_CLASS[item.treatment_status]}>
        {SERVICE_REQUEST_ITEM_TREATMENT_LABEL[item.treatment_status] ?? item.treatment_status}
      </Badge>
      {dates && <span className="text-xs text-muted-foreground">{dates}</span>}
    </div>
  )
}

function formatDecisionDateTime(value: string): string {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return value
  return new Intl.DateTimeFormat('es-CO', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'America/Bogota',
  }).format(date)
}

/**
 * Spec 011 (FR-024): texto claro del paso actual. En la vía directa el
 * destinatario es el Gestor; en la cadena primero decide el Subgestor y luego
 * el Gestor. `rejected_step` dice en qué paso se rechazó.
 */
function decisionStepLabel(detail: AdminServiceRequestDetail, isGeneratorView: boolean): string | null {
  const code = detail.service_status?.code
  switch (code) {
    case 'SUBMITTED':
    case 'UNDER_REVIEW':
      // Decisión del usuario (2026-11-09): el Generador no ve los pasos de la
      // cadena, solo "En revisión" (el backend le devuelve UNDER_REVIEW en vez
      // de INTERMEDIARY_APPROVED y `requires_intermediary_approval: false`).
      if (isGeneratorView) return 'En revisión'
      return detail.requires_intermediary_approval ? 'Pendiente del Subgestor' : 'Pendiente del Gestor'
    case 'INTERMEDIARY_APPROVED':
      // Defensivo: el backend ya no se lo envía al Generador.
      if (isGeneratorView) return 'En revisión'
      return 'Pendiente de la aprobación final del Gestor'
    case 'APPROVED':
      return 'Aprobada'
    case 'REJECTED':
      if (isGeneratorView) return 'Rechazada'
      if (detail.rejected_step === 'INTERMEDIARY') return 'Rechazada por el Subgestor'
      if (detail.rejected_step === 'FINAL') return 'Rechazada por el Gestor'
      return 'Rechazada'
    default:
      return null
  }
}

function DecisionRecord({
  label,
  user,
  at,
}: {
  label: string
  user: ServiceRequestDecider | null | undefined
  at: string
}) {
  // `user` llega `null` para el Generador cuando decidió el Gestor detrás de
  // su Subgestor (máscara de la spec 006, FR-013): se muestra solo la fecha.
  return (
    <InfoField label={label}>
      {user ? `${user.username} · ` : ''}
      {formatDecisionDateTime(at)}
    </InfoField>
  )
}

/**
 * Detalle de `waste_service_requests` (CU-014, Fase 1b). Renderiza los
 * ítems CONDICIONALMENTE según la forma real de la respuesta -- ver AVISO
 * de seguridad en el docblock de `ServiceRequestController::show()`: el
 * Generador dueño/platform staff ven TODOS los ítems completos; un Gestor
 * con al menos un ítem propio ve SOLO sus propios ítems completos, los
 * ajenos se reducen a `{id, item_sequence}` + `other_items_count` agregado.
 *
 * Spec 011 (FR-001, FR-025): la decisión es sobre la solicitud COMPLETA
 * ("Aprobar solicitud"/"Rechazar solicitud"), solo para la organización a la
 * que le toca el paso actual (`pending_decider_organization_id`) con
 * `service_requests.evaluate`, o platform staff. Se retiraron las acciones
 * por ítem.
 * Acciones de cabecera "Enviar"/"Cancelar": visibles solo para el Generador
 * dueño (o platform staff).
 */
export function ServiceRequestDetailScreen({ serviceRequestId }: { serviceRequestId: number | string }) {
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('service_requests.read')

  const [detail, setDetail] = useState<AdminServiceRequestDetail | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [submitError, setSubmitError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [isReopening, setIsReopening] = useState(false)

  const [isCancelling, setIsCancelling] = useState(false)
  const [cancellationReasons, setCancellationReasons] = useState<AdminCancellationReason[]>([])
  const [isLoadingCancellationReasons, setIsLoadingCancellationReasons] = useState(false)
  const [cancellationReasonId, setCancellationReasonId] = useState<number | null>(null)
  const [cancelDetails, setCancelDetails] = useState('')
  const [cancelError, setCancelError] = useState<string | null>(null)
  const [isConfirmingCancel, setIsConfirmingCancel] = useState(false)

  // Spec 011: decisión de la solicitud completa.
  const [isDeciding, setIsDeciding] = useState(false)
  const [isRejectDialogOpen, setIsRejectDialogOpen] = useState(false)
  const [rejectReason, setRejectReason] = useState('')
  const [decisionError, setDecisionError] = useState<string | null>(null)
  const [conflictNotice, setConflictNotice] = useState<string | null>(null)

  function reload() {
    return fetchServiceRequest(serviceRequestId).then((result) => {
      setDetail(result.service_request)
      setLoadError(null)
    })
  }

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    reload()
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
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, serviceRequestId])

  // Catálogo de motivos de cancelación -- se carga bajo demanda (solo al
  // abrir el panel "Cancelar Solicitud"), gap de contrato ya cerrado
  // (2026-07-19, ver `fetchCancellationReasons()` en api.ts).
  // `activeOnly: true` -- nunca se ofrece un motivo inactivo en el selector.
  useEffect(() => {
    if (!isCancelling) return
    let cancelled = false
    setIsLoadingCancellationReasons(true)
    fetchCancellationReasons({ activeOnly: true })
      .then((result) => {
        if (!cancelled) setCancellationReasons(result.data)
      })
      .catch(() => {
        if (!cancelled) setCancellationReasons([])
      })
      .finally(() => {
        if (!cancelled) setIsLoadingCancellationReasons(false)
      })
    return () => {
      cancelled = true
    }
  }, [isCancelling])

  const selectedCancellationReason = cancellationReasons.find((reason) => reason.id === cancellationReasonId) ?? null
  // RN-SOL-009 (`ServiceRequestController::cancel()`): si el motivo es
  // `is_other=true`, el backend exige `cancellation_details` no vacío -- se
  // refleja aquí como validación de UI, no solo como el 422 del backend.
  const cancellationDetailsRequired = selectedCancellationReason?.is_other === true
  const canConfirmCancel =
    cancellationReasonId != null && (!cancellationDetailsRequired || cancelDetails.trim().length > 0)

  function closeCancelPanel() {
    setIsCancelling(false)
    setCancellationReasonId(null)
    setCancelDetails('')
    setCancelError(null)
  }

  async function handleSubmit() {
    setSubmitError(null)
    setIsSubmitting(true)
    try {
      await submitServiceRequest(serviceRequestId)
      await reload()
    } catch (error) {
      setSubmitError(errorMessage(error, 'items'))
    } finally {
      setIsSubmitting(false)
    }
  }

  // Reabrir devuelve la solicitud a Borrador y sus ítems rechazados a
  // Pendiente, para que pueda corregirse y volver a enviarse (D-S23).
  async function handleReopen() {
    setSubmitError(null)
    setIsReopening(true)
    try {
      await reopenServiceRequest(serviceRequestId)
      await reload()
    } catch (error) {
      setSubmitError(errorMessage(error, 'service_status'))
    } finally {
      setIsReopening(false)
    }
  }

  async function handleConfirmCancel() {
    setCancelError(null)
    if (!cancellationReasonId) {
      setCancelError('Selecciona un motivo de cancelación.')
      return
    }
    setIsConfirmingCancel(true)
    try {
      await cancelServiceRequest(serviceRequestId, {
        cancellation_reason_id: cancellationReasonId,
        cancellation_details: cancelDetails || undefined,
      })
      await reload()
      closeCancelPanel()
    } catch (error) {
      setCancelError(errorMessage(error, 'cancellation_reason_id'))
    } finally {
      setIsConfirmingCancel(false)
    }
  }

  // Spec 011 (FR-010): ante un 409 se avisa y se recarga la versión vigente;
  // cualquier otro error (403, 422 de vínculo inactivo, FR-019) se muestra.
  async function handleDecisionError(error: unknown, key: string) {
    if (error instanceof ConflictError) {
      setConflictNotice(CONFLICT_NOTICE)
      setIsRejectDialogOpen(false)
      setRejectReason('')
      await reload().catch(() => undefined)
      return
    }
    setDecisionError(
      error instanceof ApiValidationError
        ? error.firstError(key) ?? error.firstError('relationship') ?? error.firstError('service_status') ?? error.message
        : error instanceof Error
          ? error.message
          : 'Error inesperado.'
    )
  }

  async function handleApprove(expectedStatus: string) {
    setDecisionError(null)
    setConflictNotice(null)
    setIsDeciding(true)
    try {
      await approveServiceRequest(serviceRequestId, { expectedStatus })
      await reload()
    } catch (error) {
      await handleDecisionError(error, 'expected_status')
    } finally {
      setIsDeciding(false)
    }
  }

  async function handleConfirmReject(expectedStatus: string) {
    setDecisionError(null)
    setConflictNotice(null)
    setIsDeciding(true)
    try {
      await rejectServiceRequest(serviceRequestId, { expectedStatus, reason: rejectReason.trim() })
      await reload()
      setIsRejectDialogOpen(false)
      setRejectReason('')
    } catch (error) {
      await handleDecisionError(error, 'reason')
    } finally {
      setIsDeciding(false)
    }
  }

  if (!isAuthorized || isLoading) {
    return (
      <EcoLinkSpinner />
    )
  }

  if (loadError || !detail) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError ?? 'No se encontró la solicitud de servicio.'}
      </p>
    )
  }

  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const permissions = user?.permissions ?? []
  const isOwnerGenerator = isPlatformStaff || detail.organization_id === user?.tenant_organization_id

  const canSubmit = isOwnerGenerator && permissions.includes('service_requests.update') && detail.service_status?.code === 'DRAFT'
  const canCancel =
    isOwnerGenerator && permissions.includes('service_requests.cancel') && !detail.service_status?.is_terminal_status
  // Reapertura (D-S23, 2026-08-19). Solo el Generador dueño: el destinatario
  // rechazó, y la decisión de reintentar es de quien pide el servicio.
  const canReopen =
    isOwnerGenerator && permissions.includes('service_requests.update') && detail.service_status?.code === 'REJECTED'

  const statusBadgeVariant = (detail.service_status?.code && STATUS_BADGE_VARIANT[detail.service_status.code]) || 'outline'

  // Spec 011 (FR-007, FR-025): espeja `ServiceRequestPolicy`/
  // `ServiceRequestDecisionService` -- decide la organización a la que le toca
  // el paso actual, con `service_requests.evaluate`; platform staff también.
  // Para el Generador, en el paso del Gestor, `pending_decider_organization_id`
  // llega enmascarado con el id del Subgestor: nunca coincide con su tenant.
  const statusCode = detail.service_status?.code ?? ''
  // Spec 025 (FR-016): la columna aparece si la API manda el estado de tratamiento.
  const showsTreatmentStatus = detail.items.some((item) => isFullServiceRequestItem(item) && item.treatment_status != null)
  const canDecide =
    permissions.includes('service_requests.evaluate') &&
    DECIDABLE_STATUS_CODES.includes(statusCode) &&
    detail.pending_decider_organization_id != null &&
    (isPlatformStaff || detail.pending_decider_organization_id === user?.tenant_organization_id)

  // El Generador dueño (no staff): sin pasos de la cadena (decisión del
  // usuario 2026-11-09). Subgestor, Gestor y staff ven el estado real.
  const isGeneratorView = !isPlatformStaff && detail.organization_id === user?.tenant_organization_id
  const stepLabel = decisionStepLabel(detail, isGeneratorView)
  const showIntermediaryRecord = !isGeneratorView && detail.intermediary_decided_at != null
  const trimmedRejectReason = rejectReason.trim()
  const canConfirmReject = trimmedRejectReason.length >= REJECTION_REASON_MIN && !isDeciding

  return (
    <div className="flex flex-col gap-4">
      <Card className="overflow-hidden py-0">
        <CardHeader className="flex flex-col gap-3 pt-4 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex items-start gap-3">
            <div className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
              <ClipboardListIcon className="size-5" aria-hidden="true" />
            </div>
            <div>
              <div className="flex flex-wrap items-center gap-2">
                <CardTitle className="text-xl">{detail.request_code}</CardTitle>
                <Badge variant={statusBadgeVariant}>{detail.service_status?.name ?? '—'}</Badge>
                {/* Spec 011 (FR-030) */}
                {detail.is_exclusive_service && <Badge variant="secondary">Servicio exclusivo</Badge>}
                {/* Spec 012 (FR-007): estado de programación, solo en una solicitud Aprobada. */}
                {detail.scheduling_status && (
                  <Badge variant={detail.scheduling_status === 'PARTIAL' ? 'outline' : 'secondary'}>
                    {SCHEDULING_STATUS_LABEL[detail.scheduling_status]}
                  </Badge>
                )}
              </div>
              <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Solicitud de Cargue</p>
              <p className="text-sm text-muted-foreground">
                {detail.organization.legal_name} · {detail.branch.name}
              </p>
            </div>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {canSubmit && (
              <Button size="sm" disabled={isSubmitting} onClick={handleSubmit}>
                {isSubmitting ? 'Enviando…' : 'Enviar Solicitud'}
              </Button>
            )}
            {canReopen && (
              <Button size="sm" disabled={isReopening} onClick={handleReopen}>
                {isReopening ? 'Reabriendo…' : 'Reabrir Solicitud'}
              </Button>
            )}
            {canDecide && (
              <>
                <Button size="sm" disabled={isDeciding} onClick={() => handleApprove(statusCode)}>
                  {isDeciding && !isRejectDialogOpen ? 'Aprobando…' : 'Aprobar solicitud'}
                </Button>
                <Button
                  size="sm"
                  variant="outline"
                  disabled={isDeciding}
                  onClick={() => {
                    setDecisionError(null)
                    setIsRejectDialogOpen(true)
                  }}
                >
                  Rechazar solicitud
                </Button>
              </>
            )}
            {canCancel && !isCancelling && (
              <Button size="sm" variant="outline" onClick={() => setIsCancelling(true)}>
                Cancelar Solicitud
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent className="flex flex-col gap-3 pb-4">
          {/* Spec 011 (FR-024): paso actual, quién decidió cada paso y motivo. */}
          {stepLabel && (
            <div
              className={
                statusCode === 'REJECTED'
                  ? 'flex flex-col gap-3 rounded-lg border border-destructive/40 bg-destructive/5 p-3'
                  : 'flex flex-col gap-3 rounded-lg border border-border bg-muted/40 p-3'
              }
            >
              <p className="text-sm">
                <span className="font-medium">{isGeneratorView ? 'Estado: ' : 'Paso actual: '}</span>
                <span data-slot="decision-step" className="font-semibold">
                  {stepLabel}
                </span>
              </p>
              {(showIntermediaryRecord || detail.decided_at || detail.rejection_reason) && (
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  {showIntermediaryRecord && detail.intermediary_decided_at && (
                    <DecisionRecord
                      label="Aprobación del Subgestor"
                      user={detail.intermediary_decided_by_user}
                      at={detail.intermediary_decided_at}
                    />
                  )}
                  {detail.decided_at && (
                    <DecisionRecord
                      label={statusCode === 'REJECTED' ? 'Rechazo' : isGeneratorView ? 'Aprobación' : 'Aprobación final'}
                      user={detail.decided_by_user}
                      at={detail.decided_at}
                    />
                  )}
                  {detail.rejection_reason && (
                    <InfoField label="Motivo del rechazo">
                      <span className="whitespace-pre-line">{detail.rejection_reason}</span>
                    </InfoField>
                  )}
                </div>
              )}
            </div>
          )}

          {conflictNotice && (
            <p className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm" role="status">
              {conflictNotice}
            </p>
          )}

          {decisionError && (
            <p className="text-sm text-destructive" role="alert">
              {decisionError}
            </p>
          )}

          {submitError && (
            <p className="text-sm text-destructive" role="alert">
              {submitError}
            </p>
          )}

          {isCancelling && (
            <div className="flex flex-col gap-2 rounded-lg border border-border p-3">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="cancellationReasonId" required>Motivo de Cancelación</Label>
                <Select
                  items={cancellationReasons.map((reason) => ({ value: String(reason.id), label: reason.name }))}
                  value={cancellationReasonId !== null ? String(cancellationReasonId) : null}
                  onValueChange={(value) => setCancellationReasonId(value !== null ? Number(value) : null)}
                >
                  <SelectTrigger id="cancellationReasonId" aria-required="true" disabled={isLoadingCancellationReasons}>
                    <SelectValue placeholder={isLoadingCancellationReasons ? 'Cargando motivos…' : 'Selecciona un motivo'} />
                  </SelectTrigger>
                  <SelectContent>
                    {cancellationReasons.map((reason) => (
                      <SelectItem key={reason.id} value={String(reason.id)}>
                        {reason.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="flex flex-col gap-1.5">
                {/* Obligatorio solo con el motivo "Otra razón" (`is_other`), igual que
                    `ServiceRequestController::cancel()`: `*` dinámico. */}
                <Label htmlFor="cancelDetails" required={cancellationDetailsRequired}>
                  Detalle de la cancelación
                </Label>
                <Input
                  id="cancelDetails"
                  aria-required={cancellationDetailsRequired}
                  value={cancelDetails}
                  onChange={(event) => setCancelDetails(event.target.value)}
                />
              </div>
              {cancelError && (
                <p className="text-sm text-destructive" role="alert">
                  {cancelError}
                </p>
              )}
              <div className="flex gap-2">
                <Button size="sm" disabled={!canConfirmCancel || isConfirmingCancel} onClick={handleConfirmCancel}>
                  Confirmar Cancelación
                </Button>
                <Button size="sm" variant="outline" onClick={closeCancelPanel} disabled={isConfirmingCancel}>
                  Volver
                </Button>
              </div>
            </div>
          )}
        </CardContent>
      </Card>

      {/* Spec 012 (FR-018, D9): solo llega para el Generador dueño. */}
      {isGeneratorView && detail.collections && (
        <ServiceRequestCollectionsBlock
          collections={detail.collections}
          wasteNames={Object.fromEntries(
            detail.items.filter(isFullServiceRequestItem).map((item) => [item.id, item.waste_name_snapshot ?? 'Residuo'])
          )}
          withdrawnItemIds={detail.items.filter(isFullServiceRequestItem).filter((item) => Boolean(item.withdrawn)).map((item) => item.id)}
        />
      )}

      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="grid grid-cols-1 gap-4 border-b border-border pb-4 sm:grid-cols-2">
            {/* Destinatario (2026-08-18): a quién va dirigida y quién trata.
                Cuando hay un Subgestor de por medio no son la misma
                organización, y saber ambas cosas importa -- con el Subgestor es
                con quien se habla, el Gestor es quien recibe el residuo. */}
            <InfoField label="Destinatario">
              {detail.counterparty_organization?.legal_name ?? '—'}
            </InfoField>
            {detail.gestor_organization != null &&
              detail.gestor_organization.id !== detail.counterparty_organization?.id && (
                <InfoField label="Gestor que trata">{detail.gestor_organization.legal_name}</InfoField>
              )}
            <InfoField label="Fecha Deseada de Recolección">{detail.requested_collection_date ? formatDate(detail.requested_collection_date) : '—'}</InfoField>
            <InfoField label="Fecha Disponibilidad de Residuos">{detail.estimated_ready_date ?? '—'}</InfoField>
            <InfoField label="Prioridad">{detail.priority}</InfoField>
            <InfoField label="Origen de Solicitud">{detail.request_source}</InfoField>
            <InfoField label="Peso Estimado Total">{detail.estimated_total_weight ?? '—'}</InfoField>
            <InfoField label="Volumen Estimado Total">{detail.estimated_total_volume != null ? `${detail.estimated_total_volume} m³` : '—'}</InfoField>
            <InfoField label="Fecha de Creación">{formatDate(detail.created_at)}</InfoField>
            <InfoField label="Última Actualización">{formatDate(detail.updated_at)}</InfoField>
          </div>
          {detail.observations && (
            <InfoField label="Observaciones Generales">{detail.observations}</InfoField>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="flex items-center justify-between border-b border-border pb-3">
            <h3 className="text-sm font-semibold">Ítems de la Solicitud</h3>
            {detail.other_items_count != null && detail.other_items_count > 0 && (
              <Badge variant="outline">+{detail.other_items_count} ítem(s) de otros Gestores</Badge>
            )}
          </div>

          <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>#</TableHead>
                  <TableHead>Residuo</TableHead>
                  <TableHead>Tratamiento</TableHead>
                  <TableHead>Cantidad</TableHead>
                  <TableHead>Estado</TableHead>
                  {showsTreatmentStatus && <TableHead>Tratamiento del gestor</TableHead>}
                </TableRow>
              </TableHeader>
              <TableBody>
                {detail.items.map((item) => {
                  if (!isFullServiceRequestItem(item)) {
                    return (
                      <TableRow key={item.id}>
                        <TableCell>{item.item_sequence}</TableCell>
                        <TableCell colSpan={showsTreatmentStatus ? 5 : 4} className="text-muted-foreground">
                          Ítem de otro Gestor -- sin acceso al detalle.
                        </TableCell>
                      </TableRow>
                    )
                  }

                  return (
                    <TableRow key={item.id}>
                      <TableCell>{item.item_sequence}</TableCell>
                      <TableCell>
                        <div className={item.withdrawn ? 'font-medium text-muted-foreground line-through' : 'font-medium'}>{item.waste_name_snapshot}</div>
                        <div className="text-xs text-muted-foreground">{item.waste_code_snapshot ?? '—'}</div>
                        {/* Spec 014 (US5, FR-030, FR-035, FR-036): agregado en el punto y su retiro. */}
                        {item.added_on_site && (
                          <div className="mt-1 flex flex-col items-start gap-0.5">
                            <Badge variant="outline" className="border-sky-600 text-sky-800 dark:text-sky-300">
                              Incluido en sitio a solicitud del Generador
                            </Badge>
                            <span className="text-xs text-muted-foreground">
                              {`Agregado${item.added_on_site.by.name ? ` por ${item.added_on_site.by.name}` : ''} el ${formatDateTime(item.added_on_site.at)}`}
                            </span>
                          </div>
                        )}
                        {item.withdrawn && (
                          <div className="mt-1 flex flex-col items-start gap-0.5">
                            <Badge variant="secondary">Retirado</Badge>
                            <span className="text-xs text-muted-foreground">
                              {`Retirado el ${formatDateTime(item.withdrawn.at)}. Motivo: ${item.withdrawn.reason ?? '—'}`}
                            </span>
                          </div>
                        )}
                      </TableCell>
                      <TableCell className="text-muted-foreground">
                        <div>{item.treatment_snapshot ?? '—'}</div>
                        <div className="text-xs">{item.waste_treatment_approval?.organization.legal_name ?? '—'}</div>
                      </TableCell>
                      <TableCell className="text-muted-foreground">
                        {item.estimated_quantity ?? '—'} {item.measurement_unit?.code ?? ''}
                      </TableCell>
                      <TableCell>
                        <Badge variant="outline">{item.item_status?.name ?? '—'}</Badge>
                      </TableCell>
                      {showsTreatmentStatus && (
                        <TableCell>
                          <TreatmentStatusCell item={item} />
                        </TableCell>
                      )}
                    </TableRow>
                  )
                })}
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>

      {/* Spec 028 (T021, US7, FR-019–FR-025): resumen de cantidades por etapa, historial y corrección. */}
      <ServiceRequestQuantitiesBlock
        items={detail.items.filter(isFullServiceRequestItem)}
        onItemUpdated={(itemId, updated) =>
          setDetail((previous) =>
            previous
              ? {
                  ...previous,
                  items: previous.items.map((candidate) =>
                    candidate.id === itemId && isFullServiceRequestItem(candidate)
                      ? { ...candidate, quantities: updated.quantities, can_correct: updated.can_correct }
                      : candidate
                  ),
                }
              : previous
          )
        }
      />

      {/* Spec 011 (FR-002): rechazar exige motivo (3–2000 caracteres). */}
      <Dialog
        open={isRejectDialogOpen}
        onOpenChange={(open) => {
          if (isDeciding) return
          setIsRejectDialogOpen(open)
          if (!open) setRejectReason('')
        }}
      >
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Rechazar Solicitud de Cargue</DialogTitle>
            <DialogDescription>
              El motivo queda guardado en la solicitud y lo verán el Generador y las organizaciones que participaron.
            </DialogDescription>
          </DialogHeader>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="rejectionReason" required>
              Motivo del rechazo
            </Label>
            <textarea
              id="rejectionReason"
              required
              aria-required="true"
              aria-describedby="rejectionReasonHint"
              maxLength={REJECTION_REASON_MAX}
              className="min-h-24 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
              value={rejectReason}
              onChange={(event) => setRejectReason(event.target.value)}
            />
            <p id="rejectionReasonHint" className="text-xs text-muted-foreground">
              Mínimo {REJECTION_REASON_MIN} caracteres ({trimmedRejectReason.length}/{REJECTION_REASON_MAX}).
            </p>
          </div>
          {decisionError && (
            <p className="text-sm text-destructive" role="alert">
              {decisionError}
            </p>
          )}
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={isDeciding}
              onClick={() => {
                setIsRejectDialogOpen(false)
                setRejectReason('')
              }}
            >
              Volver
            </Button>
            <Button type="button" variant="destructive" disabled={!canConfirmReject} onClick={() => handleConfirmReject(statusCode)}>
              {isDeciding ? 'Rechazando…' : 'Confirmar rechazo'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
