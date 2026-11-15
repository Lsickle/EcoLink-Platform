'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { PackageSearchIcon } from 'lucide-react'
import {
  AlertDialog,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  isUnloadRequestGeneratorView,
  type AdminUnloadRequestGeneratorView,
  ApiValidationError,
  approveUnloadRequest,
  createManifestUnload,
  deleteUnloadRequest,
  fetchUnloadRequest,
  rejectUnloadRequest,
  submitUnloadRequest,
  type AdminUnloadRequestDetail,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { createManifestUnloadSchema } from 'app/features/admin/schemas'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { ContactSearchSelect } from '../ContactSearchSelect'
import { ReceptionSchedulePanel } from './ReceptionSchedulePanel'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { UnloadRequestGeneratorDetail } from './UnloadRequestGeneratorDetail'
import { isRouteUnloadRequest, itemsHaveOriginBranch, originBranchLabel } from './unloadRequestOrigin'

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

const STATUS_BADGE_VARIANT: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  DRAFT: 'secondary',
  SUBMITTED: 'outline',
  INTERMEDIARY_APPROVED: 'outline',
  APPROVED: 'default',
  REJECTED: 'destructive',
  // Spec 012 (D5): la UR de una planta que sale del recorrido o de un recorrido cancelado.
  CANCELLED: 'destructive',
  // Spec 015 (T028a, aclaración 11): gestor externo; no hay decisión pendiente.
  EXTERNAL: 'secondary',
  EXTERNAL_CLOSED: 'default',
  // Spec 015 (T038b, aclaración 17): recibida en la planta de EcoLink.
  RECEIVED: 'default',
}

// Mismo acento que el listado para "Pendiente del Gestor" (spec 009, FR-021).
const STATUS_BADGE_CLASS: Record<string, string> = {
  INTERMEDIARY_APPROVED: 'border-amber-400 text-amber-800 dark:border-amber-600 dark:text-amber-200',
}

// Estados en los que hay una decisión pendiente (spec 009, data-model.md).
const DECIDABLE_STATUSES = ['SUBMITTED', 'INTERMEDIARY_APPROVED']

/**
 * Detalle de `unload_requests`. Sin frame de Figma propio: mismo lenguaje
 * visual que `ManifestLoadDetailScreen.tsx` (cabecera con badge de estado +
 * botones de transición, tabla de ítems) más el panel de la cita de recepción
 * (`ReceptionSchedulePanel.tsx`).
 *
 * Acceso DUAL NO SIMÉTRICO (ver `UnloadRequestPolicy`): el lado
 * TRANSPORTADOR (`carrier_organization_id`) envía (`submit`); el lado
 * RECEPTOR (dueño de `receiving_branch_id`) decide (`approve`/`reject`).
 * Spec 010 (decisiones 1 y 10): la cita la programa y notifica solo el lado
 * que recibe (o el personal de EcoLink); el Generador y el Subgestor de la
 * cadena la ven en solo lectura.
 *
 * Punto de entrada de Manifiesto de Descargue, Fase 5: "Generar Manifiesto de
 * Descargue" gateado por `manifest_unloads.create` + ser del lado que recibe
 * (o personal de EcoLink) + la solicitud `APPROVED` + la cita vigente
 * `SCHEDULED` y sin cambios sin notificar (spec 010, decisiones 11 y 15, FR-021; el
 * backend lo exige en `ManifestUnloadController::assertUnloadRequestReadyForUnload()`).
 *
 * `ContactSearchSelect` se usa SIN `transportScheduleId` -- a diferencia de
 * Fase 3, aquí el firmante Receptor pertenece a la MISMA organización del
 * actor que crea el manifiesto (no hace falta acotar la búsqueda a una
 * organización cruzada), el backend ya auto-limita la búsqueda de contactos
 * al tenant del actor.
 */
export function UnloadRequestDetailScreen({ unloadRequestId }: { unloadRequestId: number | string }) {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('unload_requests.read')

  const [detail, setDetail] = useState<AdminUnloadRequestDetail | AdminUnloadRequestGeneratorView | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [transitionError, setTransitionError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [isApproving, setIsApproving] = useState(false)

  const [rejecting, setRejecting] = useState(false)
  const [rejectionReason, setRejectionReason] = useState('')
  const [rejectError, setRejectError] = useState<string | null>(null)
  const [isRejecting, setIsRejecting] = useState(false)

  const [confirmingDelete, setConfirmingDelete] = useState(false)
  const [deleteError, setDeleteError] = useState<string | null>(null)
  const [isDeleting, setIsDeleting] = useState(false)

  const [manifestDialogOpen, setManifestDialogOpen] = useState(false)
  const [receiverPersonId, setReceiverPersonId] = useState<number | null>(null)
  const [receiverPersonLabel, setReceiverPersonLabel] = useState<string | null>(null)
  const [manifestUnloadDate, setManifestUnloadDate] = useState('')
  const [manifestObservations, setManifestObservations] = useState('')
  const [manifestFormError, setManifestFormError] = useState<string | null>(null)
  const [isCreatingManifest, setIsCreatingManifest] = useState(false)

  function reload() {
    return fetchUnloadRequest(unloadRequestId).then((result) => {
      setDetail(result.unload_request)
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
  }, [isAuthorized, unloadRequestId])

  async function handleSubmit() {
    setTransitionError(null)
    setIsSubmitting(true)
    try {
      await submitUnloadRequest(unloadRequestId)
      await reload()
    } catch (error) {
      setTransitionError(errorMessage(error, 'unload_request_status'))
    } finally {
      setIsSubmitting(false)
    }
  }

  async function handleApprove() {
    setTransitionError(null)
    setIsApproving(true)
    try {
      await approveUnloadRequest(unloadRequestId)
      await reload()
    } catch (error) {
      setTransitionError(errorMessage(error, 'unload_request_status'))
    } finally {
      setIsApproving(false)
    }
  }

  async function handleConfirmReject() {
    setRejectError(null)
    if (!rejectionReason.trim()) {
      setRejectError('El motivo de rechazo es obligatorio.')
      return
    }
    setIsRejecting(true)
    try {
      await rejectUnloadRequest(unloadRequestId, { rejection_reason: rejectionReason.trim() })
      setRejecting(false)
      setRejectionReason('')
      await reload()
    } catch (error) {
      setRejectError(errorMessage(error, 'rejection_reason'))
    } finally {
      setIsRejecting(false)
    }
  }

  // Spec 009 (FR-018): solo el Borrador se elimina (soft delete en el servidor).
  async function handleConfirmDelete() {
    setDeleteError(null)
    setIsDeleting(true)
    try {
      await deleteUnloadRequest(unloadRequestId)
      setConfirmingDelete(false)
      router.push('/admin/unload-requests')
    } catch (error) {
      setDeleteError(errorMessage(error, 'unload_request_status'))
    } finally {
      setIsDeleting(false)
    }
  }

  function resetManifestForm() {
    setReceiverPersonId(null)
    setReceiverPersonLabel(null)
    setManifestUnloadDate('')
    setManifestObservations('')
    setManifestFormError(null)
  }

  function handleManifestDialogOpenChange(open: boolean) {
    setManifestDialogOpen(open)
    if (!open) resetManifestForm()
  }

  async function handleCreateManifest(event: React.FormEvent) {
    event.preventDefault()
    setManifestFormError(null)

    const parsed = createManifestUnloadSchema.safeParse({
      unloadRequestId: Number(unloadRequestId),
      receiverPersonId: receiverPersonId ?? 0,
      unloadDate: manifestUnloadDate,
      observations: manifestObservations,
    })

    if (!parsed.success) {
      setManifestFormError(parsed.error.issues[0]?.message ?? 'Revisa los datos del formulario.')
      return
    }

    setIsCreatingManifest(true)
    try {
      const { manifest_unload: created } = await createManifestUnload({
        unload_request_id: parsed.data.unloadRequestId,
        receiver_person_id: parsed.data.receiverPersonId,
        unload_date: parsed.data.unloadDate || undefined,
        observations: parsed.data.observations || undefined,
      })
      handleManifestDialogOpenChange(false)
      router.push(`/admin/manifest-unloads/${created.id}`)
    } catch (error) {
      setManifestFormError(errorMessage(error, 'receiver_person_id'))
    } finally {
      setIsCreatingManifest(false)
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
        {loadError ?? 'No se encontró la solicitud de descargue.'}
      </p>
    )
  }

  // Spec 012 (D4, D9): el Generador incluido en una UR agrupada recibe su
  // vista reducida; se pinta aparte y sin acciones.
  if (isUnloadRequestGeneratorView(detail)) {
    return <UnloadRequestGeneratorDetail detail={detail} />
  }

  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const permissions = user?.permissions ?? []
  const isCarrierOwner = isPlatformStaff || (detail.carrier_organization_id !== null && detail.carrier_organization_id === user?.tenant_organization_id)
  const statusCode = detail.unload_request_status.code

  // Policy `manage`: enviar, editar y eliminar (spec 009, FR-018) el Borrador.
  const canManageDraft = isCarrierOwner && permissions.includes('unload_requests.update') && statusCode === 'DRAFT'
  // Spec 009: decide quien indica el servidor (`pending_decider_organization_id`):
  // la receptora en un paso; en dos pasos, primero el destinatario (Subgestor) y
  // luego la receptora (Gestor). El personal de EcoLink conserva su acceso.
  const isPendingDecider =
    isPlatformStaff ||
    (detail.pending_decider_organization_id != null &&
      detail.pending_decider_organization_id === user?.tenant_organization_id)
  const canDecide =
    isPendingDecider && permissions.includes('unload_requests.decide') && DECIDABLE_STATUSES.includes(statusCode)

  const statusBadgeVariant = STATUS_BADGE_VARIANT[statusCode] || 'outline'
  // Spec 012: UR agrupada de un recorrido -- la sede de origen va por línea.
  const isRouteRequest = isRouteUnloadRequest(detail)
  const showLineOrigin = isRouteRequest && itemsHaveOriginBranch(detail.items)
  const itemColumns = showLineOrigin ? 4 : 3
  // Spec 010 (FR-002, decisión 10): lado que recibe = dueño de la sede
  // receptora, o personal de EcoLink. Todos los demás ven la cita en solo lectura.
  const isReceivingSide = isPlatformStaff || detail.receiving_branch.organization_id === user?.tenant_organization_id
  const canManageSchedule = isReceivingSide && permissions.includes('plant_reception_schedules.manage')
  const canStartManifestUnload =
    isReceivingSide &&
    permissions.includes('manifest_unloads.create') &&
    statusCode === 'APPROVED' &&
    detail.active_reception_schedule?.status === 'SCHEDULED'
  // Decisión 15: con cambios sin notificar, el Generador no conoce el horario
  // vigente; primero hay que notificar (el backend también lo exige).
  const hasUnnotifiedChanges = Boolean(detail.active_reception_schedule?.has_unnotified_changes)
  const canCreateManifestUnload = canStartManifestUnload && !hasUnnotifiedChanges

  return (
    <div className="flex flex-col gap-4">
      <Card className="overflow-hidden py-0">
        <CardHeader className="flex flex-col gap-3 pt-4 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex items-start gap-3">
            <div className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
              <PackageSearchIcon className="size-5" aria-hidden="true" />
            </div>
            <div>
              <div className="flex flex-wrap items-center gap-2">
                <CardTitle className="text-xl">{detail.request_number}</CardTitle>
                <Badge variant={statusBadgeVariant} className={STATUS_BADGE_CLASS[statusCode]}>
                  {detail.unload_request_status.name}
                </Badge>
              </div>
              <p className="text-sm text-muted-foreground">
                {detail.receiving_branch.name}
                {detail.carrier_organization ? ` · ${detail.carrier_organization.legal_name}` : ''}
              </p>
            </div>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {canManageDraft && (
              <>
                <Button size="sm" variant="outline" onClick={() => router.push(`/admin/unload-requests/${detail.id}/edit`)}>
                  Editar
                </Button>
                <Button size="sm" variant="outline" onClick={() => setConfirmingDelete(true)}>
                  Eliminar
                </Button>
              </>
            )}
            {canManageDraft && (
              <Button size="sm" disabled={isSubmitting} onClick={handleSubmit}>
                {isSubmitting ? 'Enviando…' : 'Enviar'}
              </Button>
            )}
            {canDecide && (
              <>
                <Button size="sm" disabled={isApproving} onClick={handleApprove}>
                  {isApproving ? 'Aprobando…' : 'Aprobar'}
                </Button>
                <Button size="sm" variant="outline" onClick={() => setRejecting(true)}>
                  Rechazar
                </Button>
              </>
            )}
            {canCreateManifestUnload && (
              <Dialog open={manifestDialogOpen} onOpenChange={handleManifestDialogOpenChange}>
                <DialogTrigger render={<Button size="sm" variant="outline">Generar Manifiesto de Descargue</Button>} />
                <DialogContent className="sm:max-w-md">
                  <DialogHeader>
                    <DialogTitle>Generar Manifiesto de Descargue</DialogTitle>
                  </DialogHeader>
                  <form onSubmit={handleCreateManifest} className="flex flex-col gap-4" noValidate>
                    <ContactSearchSelect
                      label="Firmante del Receptor"
                      htmlId="manifestUnloadReceiverPersonId"
                      required
                      selectedId={receiverPersonId}
                      selectedLabel={receiverPersonLabel}
                      onSelect={(result) => {
                        setReceiverPersonId(result.id)
                        setReceiverPersonLabel(`${result.first_name} ${result.last_name} (${result.document_number})`)
                      }}
                      onClear={() => {
                        setReceiverPersonId(null)
                        setReceiverPersonLabel(null)
                      }}
                    />
                    <div className="flex flex-col gap-1.5">
                      <Label htmlFor="manifestUnloadDate">
                        Fecha de Descargue
                      </Label>
                      <Input
                        id="manifestUnloadDate"
                        type="date"
                        value={manifestUnloadDate}
                        onChange={(event) => setManifestUnloadDate(event.target.value)}
                      />
                    </div>
                    <div className="flex flex-col gap-1.5">
                      <Label htmlFor="manifestUnloadObservations">
                        Observaciones
                      </Label>
                      <Input
                        id="manifestUnloadObservations"
                        value={manifestObservations}
                        onChange={(event) => setManifestObservations(event.target.value)}
                      />
                    </div>
                    {manifestFormError && (
                      <p className="text-sm text-destructive" role="alert">
                        {manifestFormError}
                      </p>
                    )}
                    <DialogFooter>
                      <Button type="button" variant="outline" onClick={() => handleManifestDialogOpenChange(false)}>
                        Cancelar
                      </Button>
                      <Button type="submit" disabled={isCreatingManifest}>
                        {isCreatingManifest ? 'Generando…' : 'Generar Manifiesto'}
                      </Button>
                    </DialogFooter>
                  </form>
                </DialogContent>
              </Dialog>
            )}
          </div>
        </CardHeader>
        <CardContent className="pb-4">
          {canStartManifestUnload && hasUnnotifiedChanges && (
            <p className="mb-2 rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-600 dark:bg-amber-950/40 dark:text-amber-100">
              La cita tiene cambios sin notificar. Notifique el agendamiento antes de iniciar el manifiesto de descargue.
            </p>
          )}
          {transitionError && (
            <p className="text-sm text-destructive" role="alert">
              {transitionError}
            </p>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="grid grid-cols-1 gap-4 border-b border-border pb-4 sm:grid-cols-2">
            <InfoField label="Destinatario">{detail.target_organization?.legal_name ?? '—'}</InfoField>
            <InfoField label="Sede Receptora">{detail.receiving_branch.name}</InfoField>
            <InfoField label="Sede de Origen">{originBranchLabel(detail)}</InfoField>
            <InfoField label="Modalidad">
              {detail.service_modality === 'SELF_TRANSPORT' ? 'Autotransporte' : 'Recolección'}
            </InfoField>
            <InfoField label="Programación de Transporte">{detail.transport_schedule?.schedule_number ?? '—'}</InfoField>
            <InfoField label="Vehículo">{detail.vehicle?.plate_number ?? '—'}</InfoField>
            <InfoField label="Conductor">
              {detail.transport_personnel?.person.full_name ?? '—'}
            </InfoField>
            {detail.assistant_personnel && (
              <InfoField label="Auxiliar">{detail.assistant_personnel.person.full_name}</InfoField>
            )}
            {/* Spec 009, US3 (FR-020/FR-021): primer paso de la aprobación en dos pasos. */}
            {detail.intermediary_decided_at && (
              <InfoField label="Primer paso aprobado por">
                {`${detail.target_organization?.legal_name ?? 'Destinatario'} · ${formatDate(detail.intermediary_decided_at)}`}
              </InfoField>
            )}
            <InfoField label="Fecha Estimada de Llegada">
              {detail.estimated_arrival_at ? formatDate(detail.estimated_arrival_at) : '—'}
            </InfoField>
            <InfoField label="Última Actualización">{formatDate(detail.updated_at)}</InfoField>
          </div>
          {detail.rejection_reason && <InfoField label="Motivo de Rechazo">{detail.rejection_reason}</InfoField>}
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <h3 className="border-b border-border pb-3 text-sm font-semibold">Ítems Solicitados</h3>
          <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Residuo</TableHead>
                  {showLineOrigin && <TableHead>Sede de Origen</TableHead>}
                  <TableHead>Cantidad Solicitada</TableHead>
                  <TableHead>Empaque</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {detail.items.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={itemColumns} className="text-center text-muted-foreground">
                      Sin ítems asociados.
                    </TableCell>
                  </TableRow>
                )}
                {detail.items.map((item) => (
                  <TableRow key={item.id}>
                    <TableCell>
                      <div className="font-medium">{item.waste?.name ?? '—'}</div>
                      <div className="text-xs text-muted-foreground">{item.waste?.code ?? '—'}</div>
                    </TableCell>
                    {showLineOrigin && (
                      <TableCell>
                        <div>{item.origin_branch?.name ?? '—'}</div>
                        {item.generator_organization && (
                          <div className="text-xs text-muted-foreground">{item.generator_organization.legal_name}</div>
                        )}
                      </TableCell>
                    )}
                    <TableCell className="text-muted-foreground">
                      {item.requested_quantity} {item.unit_of_measure}
                    </TableCell>
                    <TableCell className="text-muted-foreground">{item.packaging_type ?? '—'}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>

      <ReceptionSchedulePanel
        unloadRequestId={unloadRequestId}
        unloadRequestStatusCode={statusCode}
        schedule={detail.active_reception_schedule}
        isReceivingSide={isReceivingSide}
        canManage={canManageSchedule}
        desiredArrivalAt={detail.estimated_arrival_at}
        isRouteRequest={isRouteRequest}
        onChanged={() => {
          reload()
        }}
      />

      <AlertDialog open={confirmingDelete} onOpenChange={(open) => !open && setConfirmingDelete(false)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Eliminar solicitud {detail.request_number}</AlertDialogTitle>
            <AlertDialogDescription>
              El Borrador dejará de aparecer en el listado. Esta acción no se puede deshacer desde la pantalla.
            </AlertDialogDescription>
          </AlertDialogHeader>
          {deleteError && (
            <p className="text-sm text-destructive" role="alert">
              {deleteError}
            </p>
          )}
          <AlertDialogFooter>
            <Button variant="outline" disabled={isDeleting} onClick={() => setConfirmingDelete(false)}>
              Cancelar
            </Button>
            <Button variant="destructive" disabled={isDeleting} onClick={handleConfirmDelete}>
              {isDeleting ? 'Eliminando…' : 'Eliminar solicitud'}
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      <AlertDialog open={rejecting} onOpenChange={(open) => !open && setRejecting(false)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Rechazar solicitud {detail.request_number}</AlertDialogTitle>
          </AlertDialogHeader>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="rejectionReason" required>Motivo de Rechazo</Label>
            <textarea
              id="rejectionReason"
              aria-required="true"
              className="min-h-20 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
              value={rejectionReason}
              onChange={(event) => setRejectionReason(event.target.value)}
            />
            {rejectError && (
              <p className="text-sm text-destructive" role="alert">
                {rejectError}
              </p>
            )}
          </div>
          <AlertDialogFooter>
            <Button variant="outline" disabled={isRejecting} onClick={() => setRejecting(false)}>
              Cancelar
            </Button>
            <Button variant="destructive" disabled={isRejecting} onClick={handleConfirmReject}>
              {isRejecting ? 'Rechazando…' : 'Confirmar rechazo'}
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  )
}
