'use client'

import * as React from 'react'
import { getNotificationSummary } from 'app/features/notifications/notificationsApi'
import type { InboxNotification, NotificationSummary } from 'app/features/notifications/notificationsTypes'
import { ForbiddenError, RateLimitError, UnauthenticatedError } from 'app/lib/api-client'
import { useAuth } from 'app/provider/auth'

/** FR-014: con la pestaña visible, el contador se vuelve a pedir cada 60 s. */
export const NOTIFICATION_POLL_MS = 60_000

export type NotificationSummaryValue = {
  /** Hay sesión: la campana se muestra y se consulta. */
  enabled: boolean
  summary: NotificationSummary | null
  unreadCount: number
  latest: InboxNotification[]
  /** Consulta enseguida (tras marcar, archivar…); la campana y la página se sincronizan. */
  refresh: () => Promise<void>
}

const INERT: NotificationSummaryValue = {
  enabled: false,
  summary: null,
  unreadCount: 0,
  latest: [],
  refresh: async () => {},
}

const NotificationSummaryContext = React.createContext<NotificationSummaryValue>(INERT)

/**
 * Spec 022 (T020, US4, FR-014, research R8): estado compartido del contador
 * de la campana. Un solo sondeo por pestaña, montado en el shell del
 * dashboard; la campana y la página `/admin/notifications` lo leen con
 * `useNotificationSummary()`.
 *   - Consulta al montar y cada 60 s, solo con `document.visibilityState === 'visible'`
 *     (oculta: sin temporizador); al volver a visible, consulta de inmediato.
 *   - 401 (sesión expirada): deja de consultar y pide `useAuth().refresh()`, que
 *     deja `user` en null y las pantallas con `useRequireAuth` mandan a /login.
 *   - 403: deja de consultar (usuario inactivo o bloqueado por el backend,
 *     p. ej. con `must_change_password`). T022 H7: se reanuda cuando cambia
 *     el estado de la sesión (`useAuth().user`, que se vuelve a pedir tras
 *     cambiar la contraseña); sin un 403 previo, ese cambio no reinicia nada.
 *   - 429 (limitador `inbox`): no consulta antes de `Retry-After`, tampoco al
 *     volver a la pestaña.
 *   - Otros errores: conserva el último contador y sigue el ciclo.
 *   - Una consulta a la vez; un `refresh()` durante otra la repite al terminar
 *     (para no quedarse con un resultado anterior a la acción del usuario).
 * Patrón de `HomeScreen.tsx` (spec 017). Sin dependencias nuevas.
 */
type SummaryPoller = {
  /** Arranca el ciclo (al haber sesión). */
  start: () => void
  /** Detiene el ciclo y descarta lo que llegue de una consulta en vuelo. */
  stop: () => void
  /** Consulta ya (o al terminar la que está en vuelo). */
  load: () => Promise<void>
  /** Qué hacer ante un 401 (sesión expirada). */
  setOnUnauthenticated: (handler: () => void) => void
  /** T022 H7: si el ciclo se detuvo por un 403, lo vuelve a arrancar. */
  resumeIfForbidden: () => void
}

/** Lógica del sondeo, fuera de React: un temporizador y una consulta a la vez. */
function createSummaryPoller(onSummary: (summary: NotificationSummary) => void): SummaryPoller {
  let onUnauthenticated: () => void = () => {}
  let timer: ReturnType<typeof setTimeout> | undefined
  let inFlight: Promise<void> | null = null
  let repeat = false
  let stopped = true
  let forbidden = false
  let blockedUntil = 0
  // Cada `start()` abre una generación nueva: lo de una anterior se descarta.
  let generation = 0

  const clearTimer = () => {
    clearTimeout(timer)
    timer = undefined
  }

  const schedule = (delay: number) => {
    clearTimer()
    if (stopped || document.visibilityState !== 'visible') return
    timer = setTimeout(() => void load(), delay)
  }

  const onVisibilityChange = () => {
    if (document.visibilityState === 'visible') void load()
    else clearTimer()
  }

  async function load(): Promise<void> {
    if (stopped) return
    if (inFlight) {
      repeat = true
      return inFlight
    }
    const remaining = blockedUntil - Date.now()
    if (remaining > 0) {
      schedule(remaining)
      return
    }
    clearTimer()
    const current = generation

    const request = (async () => {
      let nextDelay = NOTIFICATION_POLL_MS
      try {
        const result = await getNotificationSummary()
        if (current === generation && !stopped) onSummary(result)
      } catch (caught) {
        if (current !== generation) return
        if (caught instanceof UnauthenticatedError || caught instanceof ForbiddenError) {
          stopped = true
          forbidden = caught instanceof ForbiddenError
          repeat = false
          clearTimer()
          document.removeEventListener('visibilitychange', onVisibilityChange)
          if (caught instanceof UnauthenticatedError) onUnauthenticated()
          return
        }
        if (caught instanceof RateLimitError) {
          nextDelay = Math.max(0, caught.retryAfterSeconds * 1000)
          blockedUntil = Date.now() + nextDelay
          repeat = false
        }
        // Errores de red u otros: se queda el último contador.
      } finally {
        if (current === generation) inFlight = null
      }
      if (current !== generation) return
      if (repeat) {
        repeat = false
        await load()
        return
      }
      schedule(nextDelay)
    })()
    inFlight = request
    return request
  }

  function start() {
    generation += 1
    stopped = false
    forbidden = false
    repeat = false
    inFlight = null
    blockedUntil = 0
    document.addEventListener('visibilitychange', onVisibilityChange)
    if (document.visibilityState === 'visible') void load()
  }

  return {
    start,
    resumeIfForbidden() {
      if (forbidden) start()
    },
    stop() {
      generation += 1
      stopped = true
      forbidden = false
      repeat = false
      inFlight = null
      clearTimer()
      document.removeEventListener('visibilitychange', onVisibilityChange)
    },
    load,
    setOnUnauthenticated(handler) {
      onUnauthenticated = handler
    },
  }
}

export function NotificationSummaryProvider({ children }: { children: React.ReactNode }) {
  const { user, refresh: refreshAuth } = useAuth()
  const userId = user?.id
  const enabled = userId !== undefined && userId !== null

  const [summary, setSummary] = React.useState<NotificationSummary | null>(null)

  const [poller] = React.useState(() => createSummaryPoller(setSummary))

  // 401: `useAuth().refresh()` deja `user` en null y `useRequireAuth` manda a /login.
  React.useEffect(() => {
    poller.setOnUnauthenticated(() => void refreshAuth())
  }, [poller, refreshAuth])

  // Al iniciar sesión (o cambiar de usuario) se arranca de cero; sin sesión,
  // no hay temporizador ni contador.
  React.useEffect(() => {
    if (!enabled) return
    poller.start()
    return () => {
      poller.stop()
      setSummary(null)
    }
  }, [enabled, userId, poller])

  // T022 H7: tras un 403 (p. ej. contraseña por cambiar), un cambio en la
  // sesión —el `user` que devuelve de nuevo /api/user— reanuda el sondeo.
  React.useEffect(() => {
    if (enabled) poller.resumeIfForbidden()
  }, [enabled, user, poller])

  const value = React.useMemo<NotificationSummaryValue>(
    () =>
      enabled
        ? {
            enabled: true,
            summary,
            unreadCount: summary?.unread_count ?? 0,
            latest: summary?.latest ?? [],
            refresh: poller.load,
          }
        : INERT,
    [enabled, summary, poller]
  )

  return React.createElement(NotificationSummaryContext.Provider, { value }, children)
}

/** Contador y últimas notificaciones del usuario; inerte fuera del provider o sin sesión. */
export function useNotificationSummary(): NotificationSummaryValue {
  return React.useContext(NotificationSummaryContext)
}
