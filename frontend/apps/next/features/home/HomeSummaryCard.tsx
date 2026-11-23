'use client'

import { Fragment } from 'react'
import Link from 'next/link'
import { RotateCwIcon } from 'lucide-react'
import type { HomeSummaryCard as HomeSummaryCardData } from 'app/features/home/types'
import { Button } from '@/components/ui/button'
import { CatalogStatCard } from '@/components/catalog/CatalogStatCard'
import { findPageModule } from '@/components/page-module'

// Spec 017 (T007, research R7): tarjeta de un pendiente de Inicio. Es un
// enlace real a la vista donde se resuelve (FR-002), con el color del módulo
// del grupo y el ícono del ítem del menú al que lleva (`findPageModule`).
type Props = {
  card: HomeSummaryCardData
  /** Prefijo de la variable CSS del módulo del grupo (ver `globals.css`). */
  colorVar: string
  onRetry: () => void
  /** Aclaración 21: mientras corre la cuenta regresiva del límite. */
  retryDisabled?: boolean
}

// Hallazgo #9 (revisión de seguridad, T034): solo rutas internas. `//host` y
// `/\host` el navegador los trata como otra web; cualquier otra cosa va a Inicio.
export function safeInternalHref(href: string): string {
  return href.startsWith('/') && href[1] !== '/' && href[1] !== '\\' ? href : '/'
}

// FR-007: desglose bajo el número. M1 (prueba en navegador, 2026-11-18): como
// "Etiqueta: N" ("Aprobada: 39 · Borradores: 2"), sin tocar la etiqueta del
// servidor -- "39 aprobada" rompía la concordancia. El servidor omite los ceros.
function breakdownText(card: HomeSummaryCardData): string | undefined {
  if (card.breakdown.length === 0) return undefined
  return card.breakdown.map((item) => `${item.label}: ${item.count}`).join(' · ')
}

// Spec 019 (FR-023, research R9): si alguna entrada trae `href`, cada contador
// con enlace es su propio <a> (misma regla de rutas internas) y va en el pie
// de la ficha, fuera del enlace de la tarjeta (no se anidan enlaces). Sin
// `href` en ninguna entrada, el desglose queda como texto (spec 017).
function breakdownLinks(card: HomeSummaryCardData) {
  if (!card.breakdown.some((item) => item.href)) return undefined
  return card.breakdown.map((item, index) => {
    const text = `${item.label}: ${item.count}`
    return (
      <Fragment key={item.key}>
        {index > 0 && ' · '}
        {item.href ? (
          <Link href={safeInternalHref(item.href)} className="underline-offset-2 hover:text-foreground hover:underline">
            {text}
          </Link>
        ) : (
          text
        )}
      </Fragment>
    )
  })
}

// FR-008: texto en cero; las demás tarjetas dicen "Al día". Aclaración 27: la
// del conductor ("Mis recorridos") cuenta también los En ruta de días
// anteriores, así que en cero dice "Sin recorridos pendientes". Acepta las dos
// keys mientras el backend confirma si cambia a `my_routes`.
const ZERO_TEXT_BY_KEY: Record<string, string> = {
  my_routes_today: 'Sin recorridos pendientes',
  my_routes: 'Sin recorridos pendientes',
}

export function HomeSummaryCard({ card, colorVar, onRetry, retryDisabled = false }: Props) {
  const href = safeInternalHref(card.href)
  const icon = findPageModule(href)?.icon
  const accentColor = `var(${colorVar}-to)`

  // FR-009: el cálculo de esta tarjeta falló en el servidor. El enlace sigue
  // sirviendo (la vista destino funciona); el reintento pide el resumen
  // completo (research R7) y va fuera del enlace (un botón dentro de un <a>
  // no es válido).
  if (card.status === 'unavailable' || card.count === null) {
    return (
      <div className="flex flex-col gap-1.5">
        <CatalogStatCard value="—" label={card.label} sublabel="No disponible" accentColor={accentColor} icon={icon} href={href} />
        <Button type="button" variant="outline" size="sm" className="self-start" onClick={onRetry} disabled={retryDisabled}>
          <RotateCwIcon aria-hidden="true" />
          Reintentar
        </Button>
      </div>
    )
  }

  // FR-008: en cero, atenuada y con "Al día", para que se note que no hay
  // pendientes y no que la pantalla está vacía.
  const isEmpty = card.count === 0
  const footer = isEmpty ? undefined : breakdownLinks(card)

  return (
    <CatalogStatCard
      value={card.count}
      label={card.label}
      sublabel={isEmpty ? (ZERO_TEXT_BY_KEY[card.key] ?? 'Al día') : footer ? undefined : breakdownText(card)}
      footer={footer}
      accentColor={accentColor}
      icon={icon}
      href={href}
      className={isEmpty ? 'opacity-70' : undefined}
    />
  )
}
