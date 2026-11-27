'use client'

import * as React from 'react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { BellOffIcon } from 'lucide-react'
import { markAllNotificationsRead, updateNotification } from 'app/features/notifications/notificationsApi'
import { notificationCategoryLabel, type InboxNotification } from 'app/features/notifications/notificationsTypes'
import { NotFoundError } from 'app/lib/api-client'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'
import { NOTIFICATIONS_PATH, formatAbsoluteDateTime, formatRelativeTime, safeNotificationHref } from './notificationFormat'
import { useNotificationSummary } from './useNotificationSummary'

/**
 * Spec 023 (T012, FR-007, contracts §8): marca de la notificación de prueba
 * que el administrador se envía desde la configuración de un aviso.
 */
export function TestNotificationBadge() {
  return (
    <Badge variant="outline" className="border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200">
      Prueba
    </Badge>
  )
}

export const NOTIFICATION_UNAVAILABLE_MESSAGE = 'Esta notificación ya no está disponible.'

/**
 * Abre una notificación (FR-012): si no está leída la marca, refresca el
 * contador compartido y navega a su `href` (solo rutas relativas internas).
 * Un 404 al marcarla (ajena, de otra organización o con el permiso retirado,
 * contracts §3) se informa sin navegar. Compartido por el panel y la página.
 */
export function useOpenNotification() {
  const router = useRouter()
  const { refresh } = useNotificationSummary()

  return React.useCallback(
    async (notification: InboxNotification): Promise<{ navigated: boolean; error: string | null }> => {
      if (!notification.read_at) {
        try {
          await updateNotification(notification.uuid, { read: true })
        } catch (caught) {
          if (caught instanceof NotFoundError) {
            void refresh()
            return { navigated: false, error: NOTIFICATION_UNAVAILABLE_MESSAGE }
          }
          // Otro fallo al marcarla no impide llegar al elemento.
        }
        void refresh()
      }
      const href = safeNotificationHref(notification.href)
      if (!href) return { navigated: false, error: null }
      router.push(href)
      return { navigated: true, error: null }
    },
    [refresh, router]
  )
}

type NotificationsPanelProps = {
  /** Las 10 más recientes no archivadas (contracts §1 `latest`). */
  notifications: InboxNotification[]
  unreadCount: number
  /** Se llama al salir del panel (abrir una notificación o "Ver todas"), para cerrarlo. */
  onNavigate?: () => void
}

/**
 * Spec 022 (T015, US1 escenarios 2–6, FR-009, FR-012): contenido del panel
 * de la campana. Sin frame de Figma: lista compacta con las no leídas
 * destacadas (fondo, punto y título en negrita, más el texto "Sin leer"
 * para lectores de pantalla), cada fila es un botón que abre el elemento.
 */
export function NotificationsPanel({ notifications, unreadCount, onNavigate }: NotificationsPanelProps) {
  const { refresh } = useNotificationSummary()
  const openNotification = useOpenNotification()
  const [busy, setBusy] = React.useState(false)
  const [error, setError] = React.useState<string | null>(null)

  async function open(notification: InboxNotification) {
    setError(null)
    const result = await openNotification(notification)
    if (result.error) setError(result.error)
    if (result.navigated) onNavigate?.()
  }

  async function markAll() {
    setBusy(true)
    setError(null)
    try {
      await markAllNotificationsRead()
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'No se pudieron marcar como leídas.')
    } finally {
      setBusy(false)
      void refresh()
    }
  }

  return (
    <div className="flex max-h-[min(32rem,calc(100dvh-6rem))] flex-col">
      <div className="flex items-center justify-between gap-2 border-b px-3 py-2">
        <h2 className="text-sm font-semibold">Notificaciones</h2>
        <Button
          type="button"
          variant="ghost"
          size="xs"
          className="text-blue-700 hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
          disabled={busy || unreadCount === 0}
          onClick={() => void markAll()}
        >
          Marcar todas como leídas
        </Button>
      </div>

      {error && (
        <p role="alert" className="border-b bg-destructive/5 px-3 py-2 text-xs text-destructive">
          {error}
        </p>
      )}

      {notifications.length === 0 ? (
        <div className="flex flex-col items-center gap-2 px-3 py-8 text-center text-sm text-muted-foreground">
          <BellOffIcon aria-hidden="true" className="size-6" />
          <p>No tienes notificaciones</p>
        </div>
      ) : (
        <ul className="min-h-0 flex-1 divide-y overflow-y-auto">
          {notifications.map((notification) => {
            const unread = !notification.read_at
            return (
              <li key={notification.uuid} data-unread={unread ? 'true' : 'false'} className={cn(unread && 'bg-primary/5')}>
                <button
                  type="button"
                  className="flex w-full cursor-pointer gap-2.5 px-3 py-2.5 text-left outline-none hover:bg-muted focus-visible:bg-muted focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:ring-inset"
                  onClick={() => void open(notification)}
                >
                  <span
                    aria-hidden="true"
                    className={cn('mt-1.5 size-2 shrink-0 rounded-full', unread ? 'bg-primary' : 'bg-transparent')}
                  />
                  <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className={cn('text-sm break-words', unread ? 'font-semibold text-foreground' : 'font-medium text-foreground/90')}>
                      {notification.title}
                    </span>
                    {unread && <span className="sr-only">Sin leer</span>}
                    <span className="text-xs break-words text-muted-foreground">{notification.body}</span>
                    <span className="flex flex-wrap items-center gap-x-1.5 text-xs text-muted-foreground">
                      {notification.is_test && <TestNotificationBadge />}
                      <span>{notificationCategoryLabel(notification.category)}</span>
                      <span aria-hidden="true">·</span>
                      <time dateTime={notification.created_at} title={formatAbsoluteDateTime(notification.created_at)}>
                        {formatRelativeTime(notification.created_at)}
                      </time>
                    </span>
                  </span>
                </button>
              </li>
            )
          })}
        </ul>
      )}

      <div className="border-t px-3 py-2 text-center">
        <Link
          href={NOTIFICATIONS_PATH}
          className="text-sm font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
          onClick={() => onNavigate?.()}
        >
          Ver todas
        </Link>
      </div>
    </div>
  )
}
