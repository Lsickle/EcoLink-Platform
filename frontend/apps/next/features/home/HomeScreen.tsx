'use client'

import * as React from 'react'
import { RefreshCwIcon, RotateCwIcon } from 'lucide-react'
import { RateLimitError } from 'app/features/admin/api'
import { useRateLimitCountdown } from 'app/features/auth/useRateLimitCountdown'
import { fetchHomeSummary } from 'app/features/home/api'
import type { HomeSummary, HomeSummaryCard as HomeSummaryCardData, HomeSummaryModule } from 'app/features/home/types'
import { useRequireAuth } from 'app/provider/auth'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { findPageModule } from '@/components/page-module'
import { sidebarModuleGroups } from '@/config/sidebar-nav'
import { getVisibleSidebarGroups } from '@/config/sidebar-visibility'
import { cn } from '@/lib/utils'
import { HomeShortcuts } from './HomeShortcuts'
import { HomeSummaryCard } from './HomeSummaryCard'

// Spec 017 (T007): Inicio con el resumen de pendientes del usuario. Reemplaza
// el panel provisional (`WelcomeScreen`). El servidor decide qué tarjetas le
// aplican y en qué orden (research R1/R3); aquí solo se agrupan por módulo y
// se muestran.

// Encabezado de cada grupo: nombre y color del módulo del menú (FR-005).
// PLATAFORMA no es un módulo del menú pero sí una sección del sidebar.
const MODULE_SECTIONS: Record<string, { label: string; colorVar: string }> = {
  ...Object.fromEntries(sidebarModuleGroups.map((group) => [group.code, { label: group.label, colorVar: group.colorVar }])),
  PLATAFORMA: { label: 'Plataforma', colorVar: '--sidebar-group-plataforma' },
}

type CardGroup = { module: HomeSummaryModule; label: string; colorVar: string; cards: HomeSummaryCardData[] }

// Respeta el orden de la respuesta (ya viene por módulo en el orden del menú).
function groupByModule(cards: HomeSummaryCardData[]): CardGroup[] {
  const groups: CardGroup[] = []
  for (const card of cards) {
    let group = groups.find((candidate) => candidate.module === card.module)
    if (!group) {
      // Un módulo que el menú no conozca toma el de su destino.
      const section = MODULE_SECTIONS[card.module] ?? findPageModule(card.href) ?? { label: card.module, colorVar: '--primary' }
      group = { module: card.module, label: section.label, colorVar: section.colorVar, cards: [] }
      groups.push(group)
    }
    group.cards.push(card)
  }
  return groups
}

// Aclaración 20: con la pestaña visible, el resumen se vuelve a pedir cada 2
// minutos (lo sirve la caché del servidor, aclaración 19).
export const HOME_SUMMARY_POLL_MS = 2 * 60_000

// Aclaración 19: la hora en que el servidor calculó el resumen (`generated_at`,
// puede venir de la caché), en la zona de la organización.
function formatGeneratedAt(summary: HomeSummary): string | null {
  const date = new Date(summary.generated_at)
  if (Number.isNaN(date.getTime())) return null
  return new Intl.DateTimeFormat('es-CO', { hour: 'numeric', minute: '2-digit', timeZone: summary.timezone }).format(date)
}

export function HomeScreen() {
  const { user, isLoading: isAuthLoading } = useRequireAuth()

  const [summary, setSummary] = React.useState<HomeSummary | null>(null)
  const [isLoading, setIsLoading] = React.useState(true)
  const [error, setError] = React.useState<string | null>(null)
  // Aclaración 21: "Actualizar" está limitado a 10 por minuto; con 429 el
  // botón cuenta los segundos de `Retry-After` y los números se quedan.
  const rateLimit = useRateLimitCountdown()
  const startRateLimit = rateLimit.start

  // Una sola petición a la vez (FR-014, aclaración 20) y hora de la última,
  // para que la actualización automática sepa cuánto falta.
  const inFlightRef = React.useRef(false)
  const lastRequestAtRef = React.useRef(0)
  const mountedRef = React.useRef(true)
  const hasSummaryRef = React.useRef(false)
  React.useEffect(() => {
    mountedRef.current = true
    return () => {
      mountedRef.current = false
    }
  }, [])

  // `refresh`: "Actualizar"/"Reintentar" recalculan sin la caché. Las
  // automáticas (`background`) no muestran error: se quedan los números.
  const load = React.useCallback(
    async ({
      refresh = false,
      background = false,
      initial = false,
    }: { refresh?: boolean; background?: boolean; initial?: boolean } = {}) => {
      if (inFlightRef.current) return
      inFlightRef.current = true
      lastRequestAtRef.current = Date.now()
      // La primera carga ya arranca con `isLoading` y sin error.
      if (!initial) {
        setIsLoading(true)
        if (!background) setError(null)
      }
      try {
        const result = await fetchHomeSummary(refresh ? { refresh: true } : undefined)
        if (mountedRef.current) {
          hasSummaryRef.current = true
          setSummary(result)
          // También tras un sondeo: un error anterior ya no aplica (y con 0
          // tarjetas, ocultaría los accesos directos). Hallazgo T036a.
          setError(null)
        }
      } catch (caught) {
        if (!mountedRef.current) return
        if (caught instanceof RateLimitError) {
          startRateLimit(caught.retryAfterSeconds)
          if (!background && !hasSummaryRef.current) setError(caught.message)
        } else if (!background) {
          setError('No se pudo cargar el resumen de pendientes.')
        }
      } finally {
        inFlightRef.current = false
        if (mountedRef.current) setIsLoading(false)
      }
    },
    [startRateLimit]
  )
  const refreshNow = React.useCallback(() => void load({ refresh: true }), [load])

  // FR-011: al entrar. Depende del id, no del objeto: refrescar la sesión no
  // repite la consulta.
  const userId = user?.id
  React.useEffect(() => {
    if (userId === undefined) return
    void load({ initial: true })
  }, [userId, load])

  // Aclaración 20: cada 2 minutos con la pestaña visible; en segundo plano no
  // hay temporizador, y al volver se pide de inmediato si ya pasó el intervalo.
  React.useEffect(() => {
    if (userId === undefined) return
    let timer: ReturnType<typeof setTimeout> | undefined
    const schedule = () => {
      clearTimeout(timer)
      if (document.visibilityState !== 'visible') return
      const wait = Math.max(0, HOME_SUMMARY_POLL_MS - (Date.now() - lastRequestAtRef.current))
      timer = setTimeout(async () => {
        if (Date.now() - lastRequestAtRef.current >= HOME_SUMMARY_POLL_MS) await load({ background: true })
        schedule()
      }, wait)
    }
    document.addEventListener('visibilitychange', schedule)
    schedule()
    return () => {
      clearTimeout(timer)
      document.removeEventListener('visibilitychange', schedule)
    }
  }, [userId, load])

  if (isAuthLoading || !user) return <EcoLinkSpinner />

  const displayName = user.person?.first_name ?? user.username
  const organizationName = user.organization?.legal_name
  const groups = summary ? groupByModule(summary.cards) : []
  const generatedAt = summary ? formatGeneratedAt(summary) : null
  const isFirstLoad = isLoading && !summary

  return (
    <div className="flex w-full min-w-0 flex-col gap-6">
      {/* FR-001: saludo con nombre y organización. */}
      <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div className="flex min-w-0 flex-col gap-0.5">
          <h2 className="text-xl font-semibold text-foreground">Hola, {displayName}</h2>
          {organizationName && <p className="truncate text-sm text-muted-foreground">{organizationName}</p>}
        </div>
        <div className="flex items-center gap-3">
          {generatedAt && (
            <span className="text-xs text-muted-foreground" aria-live="polite">
              Actualizado a las {generatedAt}
            </span>
          )}
          <Button type="button" variant="outline" size="sm" onClick={refreshNow} disabled={isLoading || rateLimit.isRateLimited}>
            <RefreshCwIcon aria-hidden="true" className={cn(isLoading && 'animate-spin')} />
            {rateLimit.isRateLimited ? `Espera ${rateLimit.secondsRemaining} s` : 'Actualizar'}
          </Button>
        </div>
      </div>

      {error && (
        <div
          role="alert"
          className="flex flex-col gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive sm:flex-row sm:items-center sm:justify-between"
        >
          <span>{error}</span>
          <Button
            type="button"
            variant="outline"
            size="sm"
            className="self-start sm:self-auto"
            onClick={refreshNow}
            disabled={rateLimit.isRateLimited}
          >
            <RotateCwIcon aria-hidden="true" />
            Reintentar
          </Button>
        </div>
      )}

      {isFirstLoad && (
        <div aria-busy="true" aria-label="Cargando el resumen" className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
          {Array.from({ length: 4 }, (_, index) => (
            <Skeleton key={index} className="h-20 rounded-xl" />
          ))}
        </div>
      )}

      {/* FR-005: grupos por módulo, en el orden del menú. */}
      {groups.map((group) => (
        <section
          key={group.module}
          data-testid="home-summary-group"
          aria-labelledby={`home-group-${group.module}`}
          className="flex flex-col gap-2"
          style={{ ['--home-module-color' as string]: `var(${group.colorVar}-to)` }}
        >
          <h3
            id={`home-group-${group.module}`}
            className="flex items-center gap-2 text-sm font-semibold text-(--home-module-color)"
          >
            <span aria-hidden="true" className="h-4 w-1 rounded-full bg-(--home-module-color)" />
            {group.label}
          </h3>
          {/* FR-012: 1 columna en celular, 2 en sm, 3–4 en pantallas anchas. */}
          <div data-testid="home-summary-grid" className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
            {group.cards.map((card) => (
              <HomeSummaryCard
                key={card.key}
                card={card}
                colorVar={group.colorVar}
                onRetry={refreshNow}
                retryDisabled={rateLimit.isRateLimited}
              />
            ))}
          </div>
        </section>
      ))}

      {/* FR-010: sin tarjetas aplicables, accesos directos a su menú. */}
      {summary && !error && summary.cards.length === 0 && <HomeShortcuts groups={getVisibleSidebarGroups(user)} />}
    </div>
  )
}
