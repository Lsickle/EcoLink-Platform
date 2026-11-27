'use client'

import * as React from 'react'
import { useRouter } from 'next/navigation'
import { listNotifications, markAllNotificationsRead, updateNotification } from 'app/features/notifications/notificationsApi'
import {
  NOTIFICATION_STATUS_FILTERS,
  notificationCategoryLabel,
  type InboxNotification,
  type ListNotificationsParams,
  type NotificationPage,
  type NotificationStatusFilter,
  type UpdateNotificationParams,
} from 'app/features/notifications/notificationsTypes'
import { NotFoundError } from 'app/lib/api-client'
import { useRequireAuth } from 'app/provider/auth'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { cn } from '@/lib/utils'
import { NOTIFICATIONS_PATH, formatAbsoluteDateTime, formatRelativeTime, safeNotificationHref } from './notificationFormat'
import { NOTIFICATION_UNAVAILABLE_MESSAGE, TestNotificationBadge, useOpenNotification } from './NotificationsPanel'
import { useNotificationSummary } from './useNotificationSummary'

const STATUS_LABEL: Record<NotificationStatusFilter, string> = {
  active: 'Activas',
  unread: 'No leídas',
  archived: 'Archivadas',
}

const STATUS_EMPTY: Record<NotificationStatusFilter, string> = {
  active: 'No tienes notificaciones.',
  unread: 'No tienes notificaciones sin leer.',
  archived: 'No tienes notificaciones archivadas.',
}

const ALL = 'all'
const LINK_CLASS = 'cursor-pointer text-left text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'

type Filters = Pick<ListNotificationsParams, 'category' | 'from' | 'to'>

function statusBadge(notification: InboxNotification) {
  if (notification.archived_at) return <Badge variant="secondary">Archivada</Badge>
  if (!notification.read_at) return <Badge>No leída</Badge>
  return <Badge variant="outline">Leída</Badge>
}

/**
 * Spec 022 (T019, US3, FR-010–FR-012): página "Notificaciones"
 * (`/admin/notifications`), sin ítem en el menú lateral (se llega desde
 * "Ver todas" de la campana). Bandeja propia: no exige permiso (FR-013).
 *   - Pestañas Activas / No leídas / Archivadas en `?status=` (contracts §2).
 *   - Filtros de módulo (opciones de `meta.categories`, en español) y fechas de
 *     creación; paginación del servidor.
 *   - Por fila: marcar leída/no leída, archivar/desarchivar (archivar la deja
 *     leída, §3); abrir la marca leída y navega a su elemento (FR-012).
 *   - Tras cada acción se recarga la lista y se refresca la campana.
 * Sin frame de Figma: mismo lenguaje que la bandeja de certificados (spec 021),
 * pero en lista (no tabla) para que quepa a 390 px sin scroll horizontal.
 */
export function NotificationsScreen({ initialStatus }: { initialStatus?: NotificationStatusFilter } = {}) {
  const { isAuthorized } = useRequireAuth()
  const router = useRouter()
  const id = React.useId()
  const { refresh, summary, unreadCount } = useNotificationSummary()
  const openNotification = useOpenNotification()

  const [status, setStatus] = React.useState<NotificationStatusFilter>(initialStatus ?? 'active')
  const [page, setPage] = React.useState(1)
  const [filters, setFilters] = React.useState<Filters>({})
  const [result, setResult] = React.useState<{ key: string; page: NotificationPage } | null>(null)
  const [knownCategories, setKnownCategories] = React.useState<string[]>([])
  const [reloadToken, setReloadToken] = React.useState(0)
  const [error, setError] = React.useState<string | null>(null)
  const [busyUuid, setBusyUuid] = React.useState<string | null>(null)
  const [isMarkingAll, setIsMarkingAll] = React.useState(false)

  const params: ListNotificationsParams = { status, page }
  for (const key of ['category', 'from', 'to'] as const) {
    if (filters[key]) params[key] = filters[key]
  }
  const requestKey = JSON.stringify(params)

  React.useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    listNotifications(params)
      .then((data) => {
        if (cancelled) return
        setResult({ key: requestKey, page: data })
        // Las opciones del filtro se acumulan: elegir un módulo no esconde los demás.
        setKnownCategories((previous) => {
          const incoming = data.meta?.categories ?? []
          const missing = incoming.filter((category) => !previous.includes(category))
          return missing.length > 0 ? [...previous, ...missing] : previous
        })
        setError(null)
      })
      .catch((caught) => {
        if (!cancelled) setError(caught instanceof Error ? caught.message : 'No se pudieron cargar las notificaciones.')
      })
    return () => {
      cancelled = true
    }
    // `requestKey` resume `params`.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, requestKey, reloadToken])

  // Si una acción vació la última página (archivar, filtrar "No leídas"…),
  // se vuelve a la última que exista en vez de mostrar la bandeja vacía.
  const loadedLastPage = result?.key === requestKey ? result.page.meta?.last_page : undefined
  React.useEffect(() => {
    if (loadedLastPage !== undefined && page > 1 && page > loadedLastPage) setPage(Math.max(1, loadedLastPage))
  }, [loadedLastPage, page])

  if (!isAuthorized) return <EcoLinkSpinner />

  const current = result?.key === requestKey ? result.page : null
  const meta = current?.meta
  const hasFilters = Boolean(filters.category || filters.from || filters.to)
  const categories = filters.category && !knownCategories.includes(filters.category) ? [...knownCategories, filters.category] : knownCategories
  const categoryItems = [{ value: ALL, label: 'Todos' }, ...categories.map((category) => ({ value: category, label: notificationCategoryLabel(category) }))]

  function afterChange() {
    setReloadToken((value) => value + 1)
    void refresh()
  }

  function changeStatus(next: NotificationStatusFilter) {
    setStatus(next)
    setPage(1)
    router.replace(`${NOTIFICATIONS_PATH}?status=${next}`, { scroll: false })
  }

  function changeFilter(patch: Partial<Filters>) {
    setFilters((previous) => ({ ...previous, ...patch }))
    setPage(1)
  }

  async function update(notification: InboxNotification, change: UpdateNotificationParams) {
    setBusyUuid(notification.uuid)
    setError(null)
    try {
      await updateNotification(notification.uuid, change)
    } catch (caught) {
      setError(
        caught instanceof NotFoundError
          ? NOTIFICATION_UNAVAILABLE_MESSAGE
          : caught instanceof Error
            ? caught.message
            : 'No se pudo actualizar la notificación.'
      )
    } finally {
      setBusyUuid(null)
      afterChange()
    }
  }

  async function markAll() {
    setIsMarkingAll(true)
    setError(null)
    try {
      await markAllNotificationsRead()
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'No se pudieron marcar como leídas.')
    } finally {
      setIsMarkingAll(false)
      afterChange()
    }
  }

  async function open(notification: InboxNotification) {
    setError(null)
    const outcome = await openNotification(notification)
    if (outcome.error) {
      setError(outcome.error)
      setReloadToken((value) => value + 1)
    }
  }

  const rows = current?.data ?? []

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <Tabs value={status} onValueChange={(value) => changeStatus(value as NotificationStatusFilter)}>
              <TabsList className="flex-wrap">
                {NOTIFICATION_STATUS_FILTERS.map((value) => (
                  <TabsTrigger key={value} value={value}>
                    {STATUS_LABEL[value]}
                  </TabsTrigger>
                ))}
              </TabsList>
            </Tabs>
            <Button
              type="button"
              variant="outline"
              size="sm"
              className="self-start sm:self-auto"
              disabled={isMarkingAll || (summary !== null && unreadCount === 0)}
              onClick={() => void markAll()}
            >
              Marcar todas como leídas
            </Button>
          </div>

          <div role="group" aria-label="Filtros" className="flex flex-wrap items-end gap-3">
            <div className="flex w-full min-w-48 flex-col gap-1.5 sm:w-56">
              <Label>Módulo</Label>
              <Select
                items={categoryItems}
                value={filters.category ?? ALL}
                onValueChange={(selected) => changeFilter({ category: !selected || selected === ALL ? undefined : String(selected) })}
              >
                <SelectTrigger aria-label="Módulo" className="w-full">
                  <SelectValue placeholder="Todos" />
                </SelectTrigger>
                <SelectContent>
                  {categoryItems.map((item) => (
                    <SelectItem key={item.value} value={item.value}>
                      {item.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`${id}-from`}>Desde</Label>
              <Input
                id={`${id}-from`}
                type="date"
                className="w-40"
                value={filters.from ?? ''}
                max={filters.to}
                onChange={(event) => changeFilter({ from: event.target.value || undefined })}
              />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor={`${id}-to`}>Hasta</Label>
              <Input
                id={`${id}-to`}
                type="date"
                className="w-40"
                value={filters.to ?? ''}
                min={filters.from}
                onChange={(event) => changeFilter({ to: event.target.value || undefined })}
              />
            </div>
            {hasFilters && (
              <Button
                type="button"
                variant="ghost"
                onClick={() => {
                  setFilters({})
                  setPage(1)
                }}
              >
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
        error ? null : <EcoLinkSpinner />
      ) : rows.length === 0 ? (
        <p className="text-sm text-muted-foreground">{hasFilters ? 'Ninguna notificación coincide con los filtros.' : STATUS_EMPTY[status]}</p>
      ) : (
        <ul aria-label="Notificaciones" className="divide-y overflow-hidden rounded-lg border border-border">
          {rows.map((notification) => {
            const unread = !notification.read_at
            const archived = Boolean(notification.archived_at)
            const href = safeNotificationHref(notification.href)
            const busy = busyUuid === notification.uuid
            const titleClass = cn('text-sm break-words', unread ? 'font-semibold' : 'font-medium')
            return (
              <li
                key={notification.uuid}
                data-unread={unread ? 'true' : 'false'}
                className={cn('flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-start sm:justify-between', unread && 'bg-primary/5')}
              >
                <div className="flex min-w-0 flex-1 gap-2.5">
                  <span aria-hidden="true" className={cn('mt-1.5 size-2 shrink-0 rounded-full', unread ? 'bg-primary' : 'bg-transparent')} />
                  <div className="flex min-w-0 flex-col gap-0.5">
                    {href ? (
                      <button type="button" data-slot="notification-title" className={cn(titleClass, LINK_CLASS)} onClick={() => void open(notification)}>
                        {notification.title}
                      </button>
                    ) : (
                      <span data-slot="notification-title" className={titleClass}>
                        {notification.title}
                      </span>
                    )}
                    <span className="text-sm break-words text-muted-foreground">{notification.body}</span>
                    <span className="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-muted-foreground">
                      {statusBadge(notification)}
                      {notification.is_test && <TestNotificationBadge />}
                      <span>{notificationCategoryLabel(notification.category)}</span>
                      <span aria-hidden="true">·</span>
                      <time dateTime={notification.created_at} title={formatAbsoluteDateTime(notification.created_at)}>
                        {formatRelativeTime(notification.created_at)}
                      </time>
                    </span>
                  </div>
                </div>
                <div className="flex shrink-0 flex-wrap gap-1.5 pl-4.5 sm:pl-0">
                  {archived ? (
                    // contracts §3: archivada implica leída; `{read: false}` solo sobre una
                    // archivada da 422, así que se desarchiva y se deja no leída a la vez.
                    <Button
                      type="button"
                      variant="outline"
                      size="xs"
                      disabled={busy}
                      onClick={() => void update(notification, { read: false, archived: false })}
                    >
                      Desarchivar y marcar como no leída
                    </Button>
                  ) : (
                    <Button type="button" variant="outline" size="xs" disabled={busy} onClick={() => void update(notification, { read: unread })}>
                      {unread ? 'Marcar como leída' : 'Marcar como no leída'}
                    </Button>
                  )}
                  <Button type="button" variant="outline" size="xs" disabled={busy} onClick={() => void update(notification, { archived: !archived })}>
                    {archived ? 'Desarchivar' : 'Archivar'}
                  </Button>
                </div>
              </li>
            )
          })}
        </ul>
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
