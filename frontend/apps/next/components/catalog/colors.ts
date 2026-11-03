// Paleta semántica compartida por el sistema visual de "Catálogos Maestros"
// (Figma CountriesPage / HazardCharacteristicsPage, fileKey
// pX6vqXxnJ66YSIYpE7v9pV): cada tarjeta KPI, cabecera de página y sección
// de sidebar usa una barra de acento a la izquierda con intención semántica
// (ej. "Total"=azul/neutral, "Activos"=verde, "Inactivos"=rojo,
// métricas específicas=naranja/púrpura), no un solo color repetido.
//
// `default` reutiliza el color primario del tema Emerald/Nova ya aplicado
// (--primary, verde #009869) vía las utilidades `*-primary` generadas por
// Tailwind a partir de `@theme inline` en globals.css -- no son clases de
// paleta literal, así que no dependen del escaneo de contenido.
export type CatalogColorVariant =
  | 'default'
  | 'blue'
  | 'green'
  | 'red'
  | 'orange'
  | 'purple'
  | 'slate'
  | 'sky'
  | 'amber'
  | 'indigo'

interface CatalogColorClasses {
  /** Barra de acento vertical (border-l-4) para tarjetas/headers. */
  bar: string
  /** Relleno sólido (barra de sidebar, punto indicador). */
  solid: string
  /** Color de texto/ícono a juego, con variante dark. */
  icon: string
  /** Tinte de fondo sutil opcional. */
  tint: string
  /** Color del anillo de una ficha seleccionada (ver `CatalogStatCard`). */
  ring: string
  /** Píldora de texto (fondo suave + texto), p. ej. los pasos de un flujo de estados. */
  badge: string
}

export const CATALOG_COLOR_CLASSES: Record<CatalogColorVariant, CatalogColorClasses> = {
  default: {
    bar: 'border-l-primary',
    solid: 'bg-primary',
    icon: 'text-primary',
    tint: 'bg-primary/5',
    ring: 'ring-primary',
    badge: 'bg-primary/15 text-primary',
  },
  blue: {
    bar: 'border-l-blue-500',
    solid: 'bg-blue-500',
    icon: 'text-blue-600 dark:text-blue-400',
    tint: 'bg-blue-500/5',
    ring: 'ring-blue-500',
    badge: 'bg-blue-500/15 text-blue-700 dark:text-blue-300',
  },
  green: {
    bar: 'border-l-emerald-500',
    solid: 'bg-emerald-500',
    icon: 'text-emerald-600 dark:text-emerald-400',
    tint: 'bg-emerald-500/5',
    ring: 'ring-emerald-500',
    badge: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
  },
  red: {
    bar: 'border-l-red-500',
    solid: 'bg-red-500',
    icon: 'text-red-600 dark:text-red-400',
    tint: 'bg-red-500/5',
    ring: 'ring-red-500',
    badge: 'bg-red-500/15 text-red-700 dark:text-red-300',
  },
  orange: {
    bar: 'border-l-orange-500',
    solid: 'bg-orange-500',
    icon: 'text-orange-600 dark:text-orange-400',
    tint: 'bg-orange-500/5',
    ring: 'ring-orange-500',
    badge: 'bg-orange-500/15 text-orange-700 dark:text-orange-300',
  },
  purple: {
    bar: 'border-l-purple-500',
    solid: 'bg-purple-500',
    icon: 'text-purple-600 dark:text-purple-400',
    tint: 'bg-purple-500/5',
    ring: 'ring-purple-500',
    badge: 'bg-purple-500/15 text-purple-700 dark:text-purple-300',
  },
  slate: {
    bar: 'border-l-slate-500',
    solid: 'bg-slate-500',
    icon: 'text-slate-600 dark:text-slate-400',
    tint: 'bg-slate-500/5',
    ring: 'ring-slate-500',
    badge: 'bg-slate-500/15 text-slate-700 dark:text-slate-300',
  },
  sky: {
    bar: 'border-l-sky-500',
    solid: 'bg-sky-500',
    icon: 'text-sky-600 dark:text-sky-400',
    tint: 'bg-sky-500/5',
    ring: 'ring-sky-500',
    badge: 'bg-sky-500/15 text-sky-700 dark:text-sky-300',
  },
  amber: {
    bar: 'border-l-amber-500',
    solid: 'bg-amber-500',
    icon: 'text-amber-600 dark:text-amber-400',
    tint: 'bg-amber-500/5',
    ring: 'ring-amber-500',
    badge: 'bg-amber-500/15 text-amber-700 dark:text-amber-300',
  },
  indigo: {
    bar: 'border-l-indigo-500',
    solid: 'bg-indigo-500',
    icon: 'text-indigo-600 dark:text-indigo-400',
    tint: 'bg-indigo-500/5',
    ring: 'ring-indigo-500',
    badge: 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300',
  },
}
