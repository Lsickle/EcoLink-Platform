'use client'

import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  ApiValidationError,
  ConflictError,
  confirmPlantReceptionSchedule,
  counterProposePlantReceptionSchedule,
  fetchBranchLocations,
  proposePlantReceptionSchedule,
  reschedulePlantReceptionSchedule,
  type AdminBranchLocation,
  type AdminPlantReceptionSchedule,
  type PlantReceptionScheduleRole,
  type PlantReceptionScheduleSide,
} from 'app/features/admin/api'
import { dateTimeLocalToIso } from 'app/features/admin/dateTimeLocal'

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

// Las franjas viajan en UTC; se muestran en la hora y el DÍA locales del
// navegador. `formatDate()` compartido no sirve aquí: fuerza `timeZone: 'UTC'`
// y una franja de la noche saldría con el día siguiente.
function formatDateTime(value: string): string {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return value
  return new Intl.DateTimeFormat('es-CO', {
    hour: '2-digit',
    minute: '2-digit',
    hour12: true,
  }).format(date)
}

function formatLocalDay(value: string): string {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return value
  return new Intl.DateTimeFormat('es-CO', { day: '2-digit', month: '2-digit', year: 'numeric' }).format(date)
}

// Día local ("YYYY-MM-DD") de un valor de `datetime-local`: ya viene en hora
// local, así que es su parte de fecha (`scheduled_date`/`counter_proposed_date`).
function localDayOf(dateTimeLocal: string): string {
  return dateTimeLocal.slice(0, 10)
}

type SlotPayload = { date: string; startAt: string; endAt: string }

// Franja capturada en hora local -> payload en UTC con el día local de inicio.
function buildSlot(startLocal: string, endLocal: string): SlotPayload | string {
  const startAt = dateTimeLocalToIso(startLocal)
  const endAt = dateTimeLocalToIso(endLocal)
  if (!startAt || !endAt) return 'Completa la hora de inicio y la hora de fin.'
  if (new Date(endAt).getTime() <= new Date(startAt).getTime()) return 'La hora de fin debe ser posterior a la de inicio.'
  return { date: localDayOf(startLocal), startAt, endAt }
}

// Rol de quien propuso, sin usernames de otras organizaciones (spec 009).
// RECEPTION_COORDINATOR es el dueño de la sede receptora, que puede ser un
// Gestor o un Subgestor (US2): por eso "Planta receptora" y no "Gestor".
const ROLE_LABELS: Record<string, string> = {
  LOGISTICS_COORDINATOR: 'Transportador',
  GENERATOR: 'Generador',
  INTERMEDIARY: 'Subgestor',
  RECEPTION_COORDINATOR: 'Planta receptora',
}

const STATUS_LABELS: Record<AdminPlantReceptionSchedule['status'], string> = {
  PROPOSED: 'Propuesta',
  COUNTER_PROPOSED: 'Contrapropuesta',
  CONFIRMED: 'Confirmada',
  SUPERSEDED: 'Superada',
}

const STATUS_BADGE_VARIANT: Record<AdminPlantReceptionSchedule['status'], 'default' | 'secondary' | 'destructive' | 'outline'> = {
  PROPOSED: 'outline',
  COUNTER_PROPOSED: 'secondary',
  CONFIRMED: 'default',
  SUPERSEDED: 'destructive',
}

function SlotFields({
  idPrefix,
  dockLocationId,
  onDockLocationIdChange,
  dockLocations,
  startAt,
  onStartAtChange,
  endAt,
  onEndAtChange,
}: {
  idPrefix: string
  dockLocationId: number | null
  onDockLocationIdChange: (value: number | null) => void
  dockLocations: AdminBranchLocation[]
  startAt: string
  onStartAtChange: (value: string) => void
  endAt: string
  onEndAtChange: (value: string) => void
}) {
  return (
    <>
      {/* El día de la cita es el de la hora de inicio (hora local). */}
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${idPrefix}-startAt`} required>Hora de Inicio</Label>
          <Input
            id={`${idPrefix}-startAt`}
            aria-required="true"
            type="datetime-local"
            value={startAt}
            onChange={(event) => onStartAtChange(event.target.value)}
          />
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${idPrefix}-endAt`} required>Hora de Fin Estimada</Label>
          <Input
            id={`${idPrefix}-endAt`}
            aria-required="true"
            type="datetime-local"
            value={endAt}
            onChange={(event) => onEndAtChange(event.target.value)}
          />
        </div>
      </div>
      {dockLocations.length > 0 && (
        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${idPrefix}-dock`}>
            Muelle Asignado
          </Label>
          <Select
            items={[
              { value: 'none', label: 'Sin muelle asignado' },
              ...dockLocations.map((dock) => ({ value: String(dock.id), label: `${dock.code} — ${dock.name}` })),
            ]}
            value={dockLocationId !== null ? String(dockLocationId) : 'none'}
            onValueChange={(value) => onDockLocationIdChange(value === 'none' ? null : Number(value))}
          >
            <SelectTrigger id={`${idPrefix}-dock`}>
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="none">Sin muelle asignado</SelectItem>
              {dockLocations.map((dock) => (
                <SelectItem key={dock.id} value={String(dock.id)}>
                  {dock.code} — {dock.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
      )}
    </>
  )
}

function ScheduleSlotSummary({
  title,
  startAt,
  endAt,
  dockLabel,
  proposerLabel,
  proposedAt,
}: {
  title: string
  startAt: string
  endAt: string
  dockLabel: string
  // `null` cuando no se conoce el lado de quien propuso (ver `lastProposalSide`).
  proposerLabel: string | null
  proposedAt: string | null
}) {
  return (
    <div className="flex flex-col gap-1 rounded-lg border border-border p-3">
      <span className="text-xs font-semibold text-muted-foreground">{title}</span>
      {/* Día y horas locales a partir del instante de inicio (no de `scheduled_date`). */}
      <span className="text-sm font-medium">{formatLocalDay(startAt)}</span>
      <span className="text-sm text-muted-foreground">
        {formatDateTime(startAt)} – {formatDateTime(endAt)}
      </span>
      <span className="text-xs text-muted-foreground">
        Muelle: <span className="font-medium text-foreground">{dockLabel}</span>
      </span>
      {proposerLabel && (
        <span className="text-xs text-muted-foreground">
          Propuesta por: <span className="font-medium text-foreground">{proposerLabel}</span>
        </span>
      )}
      {proposedAt && (
        <span className="text-xs text-muted-foreground">
          El {formatLocalDay(proposedAt)} a las {formatDateTime(proposedAt)}
        </span>
      )}
    </div>
  )
}

/**
 * Panel de negociación bilateral de `plant_reception_schedules` (Fase 4
 * "Cita de Recepción en Planta"), embebido en `UnloadRequestDetailScreen`.
 *
 * FIDELIDAD A FIGMA: el formulario de "Programar Recepción" (propose, dialog
 * de este panel) sigue el node 991:14338 -- secciones "Planta y Fecha"
 * (Planta/Fecha ya se muestran en la cabecera del detalle, no se repiten
 * aquí) y "Franja Horaria y Muelle" (Hora Inicio/Fin/Muelle Asignado). Las
 * secciones "Operador y Recursos" e "Instrucciones Especiales" del frame de
 * Figma se OMITEN a propósito -- `PlantReceptionScheduleController::propose()`
 * (`slotValidationRules()`) NO acepta esos campos (sin operador/equipos/
 * notificaciones en `plant_reception_schedules`), y este agente no inventa
 * campos que el backend real no soporta (ver resumen del lote).
 *
 * EXTENSIÓN PROPIA (sin frame de Figma -- el frame confirmado solo cubre el
 * lado propuesta/confirmación): la vista de "Contrapropuesta" (2 franjas
 * lado a lado, con quién propuso cada una) y los botones Contraproponer/
 * Confirmar/Reprogramar, diseñados aquí siguiendo el mismo lenguaje visual
 * (Card + badges de estado + diálogos de formulario) ya usado en el resto de
 * este módulo.
 */
/**
 * Lado de la cita de quien mira (spec 009, decisión 14). Espejo de
 * `UnloadRequest::receptionScheduleSideOf()`: REQUESTING = transportador o
 * Subgestor destinatario de dos pasos; RECEIVING = dueño de la sede receptora.
 */
export type ReceptionScheduleViewer = {
  side: 'REQUESTING' | 'RECEIVING' | 'STAFF'
  sameOrganizationOnBothSides: boolean
}

type ProposalSide = 'REQUESTING' | 'RECEIVING'

const SIDE_FROM_API: Record<PlantReceptionScheduleSide, ProposalSide> = {
  requesting: 'REQUESTING',
  receiving: 'RECEIVING',
}

const SIDE_LABELS: Record<ProposalSide, string> = {
  REQUESTING: 'Lado que pide',
  RECEIVING: 'Planta receptora',
}

/**
 * Lado de la última propuesta VIGENTE (spec 009): `proposed_by_side` en
 * PROPOSED, `counter_proposed_by_side` en COUNTER_PROPOSED. `null` si el
 * backend no lo indica.
 */
function lastProposalSide(schedule: AdminPlantReceptionSchedule): ProposalSide | null {
  const side = schedule.status === 'COUNTER_PROPOSED' ? schedule.counter_proposed_by_side : schedule.proposed_by_side
  return side ? SIDE_FROM_API[side] : null
}

function isLastProposalMine(schedule: AdminPlantReceptionSchedule): boolean {
  return schedule.status === 'COUNTER_PROPOSED' ? Boolean(schedule.counter_proposed_by_me) : Boolean(schedule.proposed_by_me)
}

/**
 * `true` si quien mira hizo (o está del lado de) la última propuesta vigente,
 * y por tanto no puede confirmarla. Espejo de
 * `PlantReceptionScheduleService::assertActorIsOppositeSideOfLastProposal()`;
 * el backend sigue siendo la autoridad.
 */
function isViewerLastProposer(schedule: AdminPlantReceptionSchedule, viewer: ReceptionScheduleViewer): boolean {
  if (viewer.side === 'STAFF') return false
  if (isLastProposalMine(schedule)) return true
  // Misma organización en los dos lados: el backend solo bloquea al mismo usuario.
  if (viewer.sameOrganizationOnBothSides) return false
  const side = lastProposalSide(schedule)
  return side !== null && side === viewer.side
}

// "Tú (rol)" si fue quien mira; si no, el rol; si no hay rol, el lado.
function proposerLabel(
  role: PlantReceptionScheduleRole | null,
  side: PlantReceptionScheduleSide | null,
  mine: boolean
): string | null {
  const base = role ? (ROLE_LABELS[role] ?? role) : side ? SIDE_LABELS[SIDE_FROM_API[side]] : null
  if (!base) return mine ? 'Tú' : null
  return mine ? `Tú (${base})` : base
}

const CONFLICT_NOTICE = 'La cita cambió mientras la revisabas. Se recargó la versión actual; revísala antes de continuar.'

export function PlantReceptionSchedulePanel({
  unloadRequestId,
  unloadRequestStatusCode,
  receivingBranchId,
  schedule,
  canManage,
  viewer,
  onChanged,
}: {
  unloadRequestId: number | string
  unloadRequestStatusCode: string | undefined
  receivingBranchId: number
  schedule: AdminPlantReceptionSchedule | null
  canManage: boolean
  // Opcional: sin él, el panel no filtra por lado (comportamiento anterior).
  viewer?: ReceptionScheduleViewer
  onChanged: () => void
}) {
  const [dockLocations, setDockLocations] = useState<AdminBranchLocation[]>([])

  useEffect(() => {
    let cancelled = false
    fetchBranchLocations({ branchId: receivingBranchId, isActive: true, perPage: 100 })
      .then((result) => {
        if (!cancelled) setDockLocations(result.data)
      })
      .catch(() => {
        if (!cancelled) setDockLocations([])
      })
    return () => {
      cancelled = true
    }
  }, [receivingBranchId])

  const [proposeOpen, setProposeOpen] = useState(false)
  const [proposeDockId, setProposeDockId] = useState<number | null>(null)
  const [proposeStartAt, setProposeStartAt] = useState('')
  const [proposeEndAt, setProposeEndAt] = useState('')
  const [proposeError, setProposeError] = useState<string | null>(null)
  const [isProposing, setIsProposing] = useState(false)

  const [counterOpen, setCounterOpen] = useState(false)
  const [counterStartAt, setCounterStartAt] = useState('')
  const [counterEndAt, setCounterEndAt] = useState('')
  const [counterError, setCounterError] = useState<string | null>(null)
  const [isCounterProposing, setIsCounterProposing] = useState(false)

  const [rescheduleOpen, setRescheduleOpen] = useState(false)
  const [rescheduleDockId, setRescheduleDockId] = useState<number | null>(null)
  const [rescheduleStartAt, setRescheduleStartAt] = useState('')
  const [rescheduleEndAt, setRescheduleEndAt] = useState('')
  const [rescheduleReason, setRescheduleReason] = useState('')
  const [rescheduleError, setRescheduleError] = useState<string | null>(null)
  const [isRescheduling, setIsRescheduling] = useState(false)

  const [confirmError, setConfirmError] = useState<string | null>(null)
  const [isConfirming, setIsConfirming] = useState(false)

  // 409 (spec 009): la franja cambió entre que se cargó y se actuó sobre ella.
  const [conflictNotice, setConflictNotice] = useState<string | null>(null)

  function handleConflict(error: unknown): boolean {
    if (!(error instanceof ConflictError)) return false
    setProposeOpen(false)
    setCounterOpen(false)
    setRescheduleOpen(false)
    setConflictNotice(CONFLICT_NOTICE)
    onChanged()
    return true
  }

  async function handlePropose(event: React.FormEvent) {
    event.preventDefault()
    setProposeError(null)
    const slot = buildSlot(proposeStartAt, proposeEndAt)
    if (typeof slot === 'string') {
      setProposeError(slot)
      return
    }
    setIsProposing(true)
    try {
      await proposePlantReceptionSchedule(unloadRequestId, {
        dock_location_id: proposeDockId ?? undefined,
        scheduled_date: slot.date,
        scheduled_start_at: slot.startAt,
        scheduled_end_at: slot.endAt,
      })
      setProposeOpen(false)
      setConflictNotice(null)
      onChanged()
    } catch (error) {
      if (handleConflict(error)) return
      setProposeError(errorMessage(error, 'scheduled_date'))
    } finally {
      setIsProposing(false)
    }
  }

  async function handleCounterPropose(event: React.FormEvent) {
    event.preventDefault()
    setCounterError(null)
    if (!schedule) return
    const slot = buildSlot(counterStartAt, counterEndAt)
    if (typeof slot === 'string') {
      setCounterError(slot)
      return
    }
    setIsCounterProposing(true)
    try {
      await counterProposePlantReceptionSchedule(schedule.id, {
        counter_proposed_date: slot.date,
        counter_proposed_start_at: slot.startAt,
        counter_proposed_end_at: slot.endAt,
      })
      setCounterOpen(false)
      setConflictNotice(null)
      onChanged()
    } catch (error) {
      if (handleConflict(error)) return
      setCounterError(errorMessage(error, 'counter_proposed_date'))
    } finally {
      setIsCounterProposing(false)
    }
  }

  async function handleConfirm() {
    if (!schedule) return
    setConfirmError(null)
    setIsConfirming(true)
    try {
      await confirmPlantReceptionSchedule(schedule.id)
      setConflictNotice(null)
      onChanged()
    } catch (error) {
      if (handleConflict(error)) return
      // El backend rechaza con 422 si el actor pertenece al mismo lado que
      // hizo la última propuesta/contrapropuesta vigente (hallazgo de
      // seguridad 2026-07-19) -- se muestra el mensaje del backend tal cual.
      setConfirmError(errorMessage(error, 'confirmed_by'))
    } finally {
      setIsConfirming(false)
    }
  }

  async function handleReschedule(event: React.FormEvent) {
    event.preventDefault()
    setRescheduleError(null)
    if (!schedule) return
    const slot = buildSlot(rescheduleStartAt, rescheduleEndAt)
    if (typeof slot === 'string') {
      setRescheduleError(slot)
      return
    }
    if (!rescheduleReason.trim()) {
      setRescheduleError('Indica el motivo de la reprogramación.')
      return
    }
    setIsRescheduling(true)
    try {
      await reschedulePlantReceptionSchedule(schedule.id, {
        dock_location_id: rescheduleDockId ?? undefined,
        scheduled_date: slot.date,
        scheduled_start_at: slot.startAt,
        scheduled_end_at: slot.endAt,
        reschedule_reason: rescheduleReason.trim(),
      })
      setRescheduleOpen(false)
      setConflictNotice(null)
      onChanged()
    } catch (error) {
      if (handleConflict(error)) return
      setRescheduleError(errorMessage(error, 'scheduled_date'))
    } finally {
      setIsRescheduling(false)
    }
  }

  if (unloadRequestStatusCode !== 'APPROVED') {
    return (
      <Card>
        <CardContent>
          <p className="text-sm text-muted-foreground">
            La franja de recepción en planta solo puede proponerse sobre una solicitud Aprobada (RN-RCP-015).
          </p>
        </CardContent>
      </Card>
    )
  }

  const dockLabel = (dockLocationId: number | null | undefined) => {
    if (!dockLocationId) return '—'
    const dock = dockLocations.find((item) => item.id === dockLocationId)
    return dock ? `${dock.code} — ${dock.name}` : `Muelle #${dockLocationId}`
  }

  const conflictBanner = conflictNotice && (
    <div
      className="flex items-start justify-between gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
      role="status"
    >
      <span>{conflictNotice}</span>
      <Button type="button" variant="ghost" size="sm" className="h-auto p-0" onClick={() => setConflictNotice(null)}>
        Cerrar
      </Button>
    </div>
  )

  if (!schedule) {
    return (
      <Card>
        <CardHeader className="flex flex-row items-center justify-between">
          <CardTitle className="text-base">Cita de Recepción en Planta</CardTitle>
          {canManage && (
            <Dialog open={proposeOpen} onOpenChange={setProposeOpen}>
              <DialogTrigger render={<Button size="sm">+ Programar Recepción</Button>} />
              <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                  <DialogTitle>Programar Recepción</DialogTitle>
                </DialogHeader>
                <form onSubmit={handlePropose} className="flex flex-col gap-3" noValidate>
                  <SlotFields
                    idPrefix="propose"
                    dockLocationId={proposeDockId}
                    onDockLocationIdChange={setProposeDockId}
                    dockLocations={dockLocations}
                    startAt={proposeStartAt}
                    onStartAtChange={setProposeStartAt}
                    endAt={proposeEndAt}
                    onEndAtChange={setProposeEndAt}
                  />
                  {proposeError && (
                    <p className="text-sm text-destructive" role="alert">
                      {proposeError}
                    </p>
                  )}
                  <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => setProposeOpen(false)}>
                      Cancelar
                    </Button>
                    <Button type="submit" disabled={isProposing}>
                      {isProposing ? 'Confirmando…' : '✓ Confirmar Recepción'}
                    </Button>
                  </DialogFooter>
                </form>
              </DialogContent>
            </Dialog>
          )}
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          {conflictBanner}
          <p className="text-sm text-muted-foreground">Todavía no se ha propuesto ninguna franja de recepción.</p>
        </CardContent>
      </Card>
    )
  }

  // Nunca usernames de otras organizaciones (spec 009): rol, o "Tú (rol)".
  const originalProposerLabel = proposerLabel(schedule.proposed_by_role, schedule.proposed_by_side, Boolean(schedule.proposed_by_me))
  const counterProposerLabel = proposerLabel(
    schedule.counter_proposed_by_role ?? null,
    schedule.counter_proposed_by_side ?? null,
    Boolean(schedule.counter_proposed_by_me)
  )

  const canCounterProposeOrConfirm = canManage && ['PROPOSED', 'COUNTER_PROPOSED'].includes(schedule.status)
  const confirmBlockedForViewer = viewer != null && isViewerLastProposer(schedule, viewer)
  const canConfirm = canCounterProposeOrConfirm && !confirmBlockedForViewer
  const canReschedule = canManage && schedule.status === 'CONFIRMED'

  return (
    <Card>
      <CardHeader className="flex flex-row items-center justify-between">
        <CardTitle className="text-base">Cita de Recepción en Planta</CardTitle>
        <Badge variant={STATUS_BADGE_VARIANT[schedule.status]}>{STATUS_LABELS[schedule.status]}</Badge>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {conflictBanner}
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <ScheduleSlotSummary
            title="Propuesta Original"
            startAt={schedule.scheduled_start_at}
            endAt={schedule.scheduled_end_at}
            dockLabel={dockLabel(schedule.dock_location_id)}
            proposerLabel={originalProposerLabel}
            proposedAt={schedule.proposed_at}
          />
          {schedule.status === 'COUNTER_PROPOSED' && schedule.counter_proposed_date && (
            <ScheduleSlotSummary
              title="Contrapropuesta"
              startAt={schedule.counter_proposed_start_at ?? ''}
              endAt={schedule.counter_proposed_end_at ?? ''}
              dockLabel={dockLabel(schedule.dock_location_id)}
              proposerLabel={counterProposerLabel}
              proposedAt={schedule.counter_proposed_at}
            />
          )}
        </div>

        {confirmError && (
          <p className="text-sm text-destructive" role="alert">
            {confirmError}
          </p>
        )}

        <div className="flex flex-wrap gap-2">
          {canCounterProposeOrConfirm && (
            <>
              <Dialog open={counterOpen} onOpenChange={setCounterOpen}>
                <DialogTrigger render={<Button size="sm" variant="outline">Contraproponer</Button>} />
                <DialogContent className="sm:max-w-lg">
                  <DialogHeader>
                    <DialogTitle>Contraproponer Franja</DialogTitle>
                  </DialogHeader>
                  <form onSubmit={handleCounterPropose} className="flex flex-col gap-3" noValidate>
                    <SlotFields
                      idPrefix="counter"
                      dockLocationId={null}
                      onDockLocationIdChange={() => {}}
                      dockLocations={[]}
                      startAt={counterStartAt}
                      onStartAtChange={setCounterStartAt}
                      endAt={counterEndAt}
                      onEndAtChange={setCounterEndAt}
                    />
                    {counterError && (
                      <p className="text-sm text-destructive" role="alert">
                        {counterError}
                      </p>
                    )}
                    <DialogFooter>
                      <Button type="button" variant="outline" onClick={() => setCounterOpen(false)}>
                        Cancelar
                      </Button>
                      <Button type="submit" disabled={isCounterProposing}>
                        {isCounterProposing ? 'Enviando…' : 'Contraproponer'}
                      </Button>
                    </DialogFooter>
                  </form>
                </DialogContent>
              </Dialog>
              {canConfirm ? (
                <Button size="sm" disabled={isConfirming} onClick={handleConfirm}>
                  {isConfirming ? 'Confirmando…' : 'Confirmar'}
                </Button>
              ) : (
                <p className="self-center text-xs text-muted-foreground">
                  La última propuesta es de tu lado. Debe confirmarla la otra parte.
                </p>
              )}
            </>
          )}
          {canReschedule && (
            <Dialog open={rescheduleOpen} onOpenChange={setRescheduleOpen}>
              <DialogTrigger render={<Button size="sm" variant="outline">Reprogramar</Button>} />
              <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                  <DialogTitle>Reprogramar Recepción</DialogTitle>
                </DialogHeader>
                <form onSubmit={handleReschedule} className="flex flex-col gap-3" noValidate>
                  <SlotFields
                    idPrefix="reschedule"
                    dockLocationId={rescheduleDockId}
                    onDockLocationIdChange={setRescheduleDockId}
                    dockLocations={dockLocations}
                    startAt={rescheduleStartAt}
                    onStartAtChange={setRescheduleStartAt}
                    endAt={rescheduleEndAt}
                    onEndAtChange={setRescheduleEndAt}
                  />
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="reschedule-reason" required>Motivo de la Reprogramación</Label>
                    <Input
                      id="reschedule-reason"
                      aria-required="true"
                      value={rescheduleReason}
                      onChange={(event) => setRescheduleReason(event.target.value)}
                    />
                  </div>
                  {rescheduleError && (
                    <p className="text-sm text-destructive" role="alert">
                      {rescheduleError}
                    </p>
                  )}
                  <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => setRescheduleOpen(false)}>
                      Cancelar
                    </Button>
                    <Button type="submit" disabled={isRescheduling}>
                      {isRescheduling ? 'Reprogramando…' : 'Reprogramar'}
                    </Button>
                  </DialogFooter>
                </form>
              </DialogContent>
            </Dialog>
          )}
        </div>
      </CardContent>
    </Card>
  )
}
