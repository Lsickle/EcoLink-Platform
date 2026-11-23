import type { ReactNode } from 'react'
import Link from 'next/link'
import { CircleCheck } from 'lucide-react'
import { Card, CardContent } from '@/components/ui/card'
import { cn } from '@/lib/utils'
import { CATALOG_COLOR_CLASSES, type CatalogColorVariant } from './colors'

interface CatalogStatCardProps {
  value: string | number
  label: string
  sublabel?: string
  colorVariant?: CatalogColorVariant
  icon?: ReactNode
  className?: string
  /** Color libre (hex) en vez de la paleta: estados con color propio en su catálogo. */
  accentColor?: string
  /** Con `onSelect` la ficha filtra la lista; `selected` la marca como filtro activo. */
  selected?: boolean
  onSelect?: () => void
  /**
   * Spec 017 (T005): con `href` la ficha es un enlace a la vista donde se
   * resuelve el pendiente (Inicio). Excluyente con `onSelect`.
   */
  href?: string
  /**
   * Spec 019 (FR-023): contenido interactivo bajo la etiqueta (p. ej. un
   * enlace por contador del desglose). Con `href`, el enlace de la ficha
   * cubre solo el valor y la etiqueta, para no anidar enlaces.
   */
  footer?: ReactNode
}

// Tarjeta KPI del patrón "Catálogos Maestros" (Figma CountriesPage /
// HazardCharacteristicsPage, fileKey pX6vqXxnJ66YSIYpE7v9pV): barra de
// acento a la izquierda, valor grande, etiqueta y sub-etiqueta pequeña.
// Componente de presentación pura -- no hace fetching ni conoce el
// catálogo concreto que la usa; cada pantalla de catálogo decide qué KPIs
// mostrar y con qué colorVariant.
//
// Ficha de un clic (pedido del usuario, 2026-11-03): con `onSelect` es un
// botón que filtra la lista -- el mismo filtro que el select de la pantalla,
// que es quien decide qué significa. Seleccionada: anillo en su color,
// tinte de fondo y marca de check, para que se vea sin depender del color.
export function CatalogStatCard({
  value,
  label,
  sublabel,
  colorVariant = 'default',
  icon,
  className,
  accentColor,
  selected = false,
  onSelect,
  href,
  footer,
}: CatalogStatCardProps) {
  const colors = CATALOG_COLOR_CLASSES[colorVariant]
  const interactive = Boolean(onSelect || href)
  // Con `accentColor` (hex de un catálogo o variable CSS del módulo del menú,
  // spec 017) el tinte y la ficha del ícono salen de ese mismo color, como en
  // la paleta: antes la ficha quedaba en el primario.
  const accentStyle = accentColor
    ? {
        borderLeftColor: accentColor,
        ...(selected
          ? { boxShadow: `0 0 0 2px ${accentColor}` }
          : { backgroundColor: `color-mix(in oklch, ${accentColor} 6%, transparent)` }),
      }
    : undefined
  const accentIconStyle = accentColor
    ? { color: accentColor, backgroundColor: `color-mix(in oklch, ${accentColor} 15%, transparent)` }
    : undefined

  const content = (
    <CardContent className="flex items-start justify-between gap-2 py-2.5">
      <div className="flex flex-col gap-0.5">
        <span className="text-xl leading-tight font-semibold tabular-nums text-foreground">{value}</span>
        <span className="text-xs font-medium text-foreground">{label}</span>
        {sublabel && <span className="text-xs text-muted-foreground">{sublabel}</span>}
      </div>
      {selected ? (
        <CircleCheck
          data-testid="catalog-stat-card-check"
          className={cn('size-4 shrink-0', !accentColor && colors.icon)}
          style={accentColor ? { color: accentColor } : undefined}
          aria-hidden="true"
        />
      ) : (
        icon && (
          <span
            className={cn(
              'flex size-7 shrink-0 items-center justify-center rounded-md [&>svg]:size-4',
              !accentColor && colors.badge
            )}
            style={accentIconStyle}
            aria-hidden="true"
          >
            {icon}
          </span>
        )
      )}
    </CardContent>
  )

  const card = (
    // Compacta (pedido del usuario, 2026-11-03): variante `sm` del Card del
    // framework, menos relleno vertical y número más pequeño -- en pantallas
    // como Residuos hay 8 fichas y ocupaban media pantalla.
    <Card
      size="sm"
      data-testid="catalog-stat-card"
      className={cn(
        'h-full gap-0 border-l-4 py-0',
        colors.bar,
        // Tinte de su color siempre (pedido del usuario, 2026-11-17, "la
        // aplicación se ve muy blanca"); la seleccionada se distingue por el
        // anillo y la marca de check.
        !accentColor && colors.tint,
        interactive && 'transition-shadow group-hover:shadow-md',
        selected && (accentColor ? 'bg-muted/40' : ['ring-2', colors.ring, colors.tint]),
        className
      )}
      style={accentStyle}
    >
      {footer ? (
        <>
          {href ? (
            <Link href={href} className="block outline-none focus-visible:ring-3 focus-visible:ring-ring/50">
              {content}
            </Link>
          ) : (
            content
          )}
          <div className="-mt-1.5 px-(--card-spacing) pb-2.5 text-xs text-muted-foreground">{footer}</div>
        </>
      ) : (
        content
      )}
    </Card>
  )

  // Con `footer` el enlace va dentro de la ficha (arriba); `group` mantiene
  // la sombra al pasar el puntero.
  if (href && footer) return <div className="group h-full">{card}</div>

  if (href) {
    return (
      <Link
        href={href}
        className="group block rounded-xl text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
      >
        {card}
      </Link>
    )
  }

  if (!onSelect) return card

  return (
    <button
      type="button"
      aria-pressed={selected}
      onClick={onSelect}
      className="group rounded-xl text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
    >
      {card}
    </button>
  )
}
