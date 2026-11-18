'use client'

import { useEffect, useMemo, useRef, useState } from 'react'
import type {
  AllowFunc,
  DatesSetInfo,
  EventClickInfo,
  EventDropInfo,
  EventReceiveInfo,
  EventResizeDoneInfo,
} from '@fullcalendar/react'
import { Draggable } from '@fullcalendar/react/interaction'
import esLocale from '@fullcalendar/react/locales/es'
import { EventCalendar } from '@/components/event-calendar'
import { cn } from '@/lib/utils'
import { useAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from '../../OrganizationSearchSelect'
import { PendingUnloadRequestsPanel } from './PendingUnloadRequestsPanel'
import { ReceptionBranchSelect } from './ReceptionBranchSelect'
import { ReceptionEventDialog } from './ReceptionEventDialog'
import { RECEPTION_CALENDAR_OPTIONS, initialDateOption, pickReceptionBranchId } from './receptionCalendarOptions'
import {
  RECEPTION_STATUS_STYLES,
  useReceptionBranchOptions,
  useReceptionCalendarState,
  validateSlot,
} from './useReceptionCalendarState'

const ONE_HOUR_MS = 60 * 60 * 1000

const LEGEND = [
  { label: 'Borrador', color: RECEPTION_STATUS_STYLES.DRAFT.color, dashed: true },
  { label: 'Programada', color: RECEPTION_STATUS_STYLES.SCHEDULED.color, dashed: false },
  { label: 'Programada · Cambios sin notificar', color: RECEPTION_STATUS_STYLES.UNNOTIFIED.color, dashed: false },
]

/**
 * Pieza que monta FullCalendar (cargada con `dynamic(..., { ssr: false })`
 * desde `ReceptionCalendarScreen`). Spec 010, US1–US3:
 *
 * - La planta arrastra una solicitud del panel y nace una cita de 1 hora en
 *   Borrador (decisión 3); la mueve o la estira en saltos de 15 minutos.
 * - `eventReceive` revierte de inmediato el evento "fantasma" y deja que el
 *   evento real entre por el estado de React cuando el backend responde
 *   (mismo patrón que `TransportScheduleCalendarWorkspace`).
 * - `eventDrop`/`eventResize` hacen `revert()` si la API rechaza; un 409
 *   recarga (FR-020, SC-004).
 * - `timeZone: 'local'`: FullCalendar entrega `Date` y se envía
 *   `toISOString()`; `scheduled_date` es el día local de inicio (FR-019).
 *
 * El personal de EcoLink escoge antes la organización receptora (FR-007).
 */
export function ReceptionCalendarWorkspace({
  initialDate,
  initialBranchId,
}: { initialDate?: string; initialBranchId?: number } = {}) {
  const panelRef = useRef<HTMLUListElement>(null)
  const workspaceRootRef = useRef<HTMLDivElement>(null)

  const { user } = useAuth()
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const canManagePermission = Boolean(user?.permissions?.includes('plant_reception_schedules.manage'))

  const [organizationId, setOrganizationId] = useState<number | null>(null)
  const [organizationLabel, setOrganizationLabel] = useState<string | null>(null)
  const effectiveOrganizationId = isPlatformStaff ? organizationId : (user?.tenant_organization_id ?? null)

  const { branches, error: branchesError, isLoading: isLoadingBranches } = useReceptionBranchOptions({
    organizationId: effectiveOrganizationId,
    isPlatformStaff,
  })
  const [selectedBranchId, setSelectedBranchId] = useState<number | null>(null)

  // Al cambiar las opciones, se conserva la sede si sigue disponible; si no,
  // la del enlace de Inicio (spec 017, aclaración 16) si es una de las del
  // usuario; si no, la primera propia (o la primera, para el lado que pide).
  useEffect(() => {
    setSelectedBranchId((current) => pickReceptionBranchId(current, branches, initialBranchId))
  }, [branches, initialBranchId])

  const selectedBranch = branches.find((branch) => branch.id === selectedBranchId) ?? null
  // FR-002: solo el dueño de la sede receptora o el personal de EcoLink.
  const canManage = canManagePermission && selectedBranch != null && (isPlatformStaff || selectedBranch.isOwn)

  const state = useReceptionCalendarState({ receivingBranchId: selectedBranchId, canManage })
  const { setHighlightedRequestId, setVisibleRange, createDraft, moveSlot } = state

  const [openScheduleId, setOpenScheduleId] = useState<number | null>(null)
  const openSchedule = state.schedules.find((schedule) => schedule.id === openScheduleId) ?? null

  useEffect(() => {
    const container = panelRef.current
    if (!container || !canManage) return
    const draggable = new Draggable(container, {
      itemSelector: '.pending-unload-request-card',
      eventData: (el) => JSON.parse(el.dataset.event ?? '{}'),
    })
    return () => draggable.destroy()
  }, [canManage])

  const calendarEvents = useMemo(
    () => (state.desiredArrivalEvent ? [...state.events, state.desiredArrivalEvent] : state.events),
    [state.events, state.desiredArrivalEvent]
  )

  // Solo franjas con hora (no "todo el día"), futuras y de 15 min a 24 h.
  const eventAllow: AllowFunc = (span) => !span.allDay && validateSlot(span.start, span.end) === null

  function handleEventReceive(info: EventReceiveInfo) {
    const requestId = Number(info.event.extendedProps.requestId)
    const start = info.event.start
    const end = info.event.end ?? (start ? new Date(start.getTime() + ONE_HOUR_MS) : null)
    info.revert()
    if (!Number.isFinite(requestId) || !start || !end || info.event.allDay) return
    void createDraft(requestId, start, end)
  }

  async function handleEventChange(info: EventDropInfo | EventResizeDoneInfo) {
    const scheduleId = Number(info.event.extendedProps.scheduleId)
    const { start, end } = info.event
    if (!Number.isFinite(scheduleId) || !start || !end || info.event.allDay) {
      info.revert()
      return
    }
    const outcome = await moveSlot(scheduleId, start, end)
    if (!outcome.ok) info.revert()
  }

  function handleEventClick(info: EventClickInfo) {
    const scheduleId = Number(info.event.extendedProps.scheduleId)
    if (Number.isFinite(scheduleId)) setOpenScheduleId(scheduleId)
  }

  return (
    <div ref={workspaceRootRef} className="flex flex-col gap-4">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
        {isPlatformStaff && (
          <div className="sm:w-96">
            <OrganizationSearchSelect
              label="Organización receptora"
              htmlId="receptionCalendarOrganizationId"
              capability="can_treat_waste"
              selectedId={organizationId}
              selectedLabel={organizationLabel}
              onSelect={(result) => {
                setOrganizationId(result.id)
                setOrganizationLabel(`${result.legal_name} (${result.tax_id})`)
              }}
              onClear={() => {
                setOrganizationId(null)
                setOrganizationLabel(null)
              }}
            />
          </div>
        )}
        <ReceptionBranchSelect
          branches={branches}
          value={selectedBranchId}
          onChange={setSelectedBranchId}
          isLoading={isLoadingBranches}
        />
        <ul className="flex flex-wrap gap-3 text-xs text-muted-foreground sm:ms-auto" aria-label="Leyenda de estados">
          {LEGEND.map((item) => (
            <li key={item.label} className="flex items-center gap-1.5">
              <span
                className={cn('size-3 rounded-sm border-2', item.dashed && 'border-dashed')}
                style={{ borderColor: item.color, backgroundColor: `color-mix(in oklab, ${item.color} 35%, transparent)` }}
                aria-hidden="true"
              />
              {item.label}
            </li>
          ))}
        </ul>
      </div>

      {isPlatformStaff && effectiveOrganizationId == null && (
        <p className="text-sm text-muted-foreground">Escoja la organización receptora para ver su calendario.</p>
      )}
      {branchesError && (
        <p className="text-sm text-destructive" role="alert">
          No se pudieron cargar las sedes: {branchesError}
        </p>
      )}
      {!canManage && selectedBranch && (
        <p className="text-sm text-muted-foreground">
          Ve las citas Programadas de sus solicitudes en solo lectura. Si no está de acuerdo con el día o la hora,
          comuníquese directamente con la planta receptora.
        </p>
      )}
      {state.feedback && (
        <p
          className={state.feedback.kind === 'error' ? 'text-sm text-destructive' : 'text-sm text-primary'}
          role={state.feedback.kind === 'error' ? 'alert' : 'status'}
          aria-live="polite"
        >
          {state.feedback.message}
        </p>
      )}

      <div className="flex flex-col gap-4 lg:flex-row lg:items-start">
        {canManage && (
          <PendingUnloadRequestsPanel
            requests={state.pendingRequests}
            highlightedRequestId={state.highlightedRequestId}
            onHighlight={setHighlightedRequestId}
            panelRef={panelRef}
          />
        )}

        <div className="min-w-0 flex-1">
          {/* Altura fija con scroll interno (ver `RECEPTION_CALENDAR_OPTIONS.height`),
              con un mínimo para pantallas bajas. */}
          <EventCalendar
            className="min-h-[560px]"
            {...RECEPTION_CALENDAR_OPTIONS}
            {...initialDateOption(initialDate)}
            locale={esLocale}
            editable={canManage}
            droppable={canManage}
            eventResizableFromStart={canManage}
            events={calendarEvents}
            eventAllow={eventAllow}
            datesSet={(info: DatesSetInfo) => setVisibleRange(info.start, info.end)}
            eventReceive={handleEventReceive}
            eventDrop={handleEventChange}
            eventResize={handleEventChange}
            eventClick={handleEventClick}
          />
        </div>
      </div>

      <ReceptionEventDialog
        open={openSchedule != null}
        onOpenChange={(open) => !open && setOpenScheduleId(null)}
        schedule={openSchedule}
        canManage={canManage}
        lastNotification={openSchedule ? (state.lastNotifications[openSchedule.id] ?? null) : null}
        onNotify={() => state.notify(openSchedule!.id)}
        onRemove={() => state.remove(openSchedule!.id)}
        portalContainer={workspaceRootRef}
      />
    </div>
  )
}
