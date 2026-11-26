'use client'

import * as React from 'react'
import { BellIcon } from 'lucide-react'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { cn } from '@/lib/utils'
import { formatUnreadBadge, unreadAriaLabel } from './notificationFormat'
import { NotificationsPanel } from './NotificationsPanel'
import { useNotificationSummary } from './useNotificationSummary'

/**
 * Spec 022 (T015, US1 escenario 1, FR-009): campana del encabezado, junto a
 * `ThemeToggle`. Contador de no leídas ("9+" desde 10, oculto en 0) y un
 * popover con las 10 últimas. El nombre accesible lleva el número real
 * ("Notificaciones, 12 sin leer"); Base UI mueve el foco al panel al abrir y
 * lo devuelve a la campana al cerrar (Escape o clic fuera). Al abrirla se
 * pide el resumen de inmediato, para no mostrar uno de hace casi un minuto.
 * Solo con sesión (el provider la deshabilita sin usuario).
 */
export function NotificationBell({ className }: { className?: string }) {
  const { enabled, unreadCount, latest, refresh } = useNotificationSummary()
  const [open, setOpen] = React.useState(false)

  if (!enabled) return null

  const badge = formatUnreadBadge(unreadCount)

  return (
    <Popover
      open={open}
      onOpenChange={(next) => {
        setOpen(next)
        if (next) void refresh()
      }}
    >
      <PopoverTrigger
        render={
          <button
            type="button"
            aria-label={unreadAriaLabel(unreadCount)}
            className={cn(
              'relative flex size-8 items-center justify-center rounded-md text-foreground outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring/50 aria-expanded:bg-muted',
              className
            )}
          >
            <BellIcon aria-hidden="true" className="size-5" />
            {badge && (
              <span
                aria-hidden="true"
                className="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-[0.625rem] leading-none font-semibold text-white tabular-nums"
              >
                {badge}
              </span>
            )}
          </button>
        }
      />
      <PopoverContent align="end" aria-label="Notificaciones" className="w-[min(24rem,calc(100vw-1.5rem))] gap-0 p-0">
        <NotificationsPanel notifications={latest} unreadCount={unreadCount} onNavigate={() => setOpen(false)} />
      </PopoverContent>
    </Popover>
  )
}
