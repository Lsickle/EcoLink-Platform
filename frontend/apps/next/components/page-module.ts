import type * as React from "react"
import { findActiveItem } from "@/components/nav-main"
import { navPlatformItems, navSystemCatalogItems, sidebarModuleGroups, type SidebarNavItem } from "@/config/sidebar-nav"

// Color del módulo en el encabezado de cada página (pedido del usuario,
// 2026-11-17, "la aplicación se ve muy blanca"): la página toma el color de
// su grupo del sidebar, o el `iconColorVar` propio del ítem si lo tiene
// (Catálogos del Sistema, vistas antiguas de programación). Mismo criterio de
// ítem activo que el sidebar (`findActiveItem`, url más larga que matchea).
export type PageModule = {
  /** Prefijo de la variable CSS; los tonos viven en `${colorVar}-from`/`-to`. */
  colorVar: string
  label: string
  icon?: React.ReactNode
  /** Código del grupo del menú, o `PLATAFORMA` / `CATALOGOS_SISTEMA` (spec 017). */
  sectionKey: string
  /** Ítem del menú que abre la ruta (spec 017, T008: permiso del destino). */
  item: SidebarNavItem
}

type Section = { key: string; label: string; colorVar: string; items: SidebarNavItem[] }

const SECTIONS: Section[] = [
  ...sidebarModuleGroups.map((group) => ({ key: group.code, label: group.label, colorVar: group.colorVar, items: group.items })),
  { key: "PLATAFORMA", label: "Plataforma", colorVar: "--sidebar-group-plataforma", items: navPlatformItems },
  { key: "CATALOGOS_SISTEMA", label: "Catálogos del Sistema", colorVar: "--sidebar-group-catalogos-sistema", items: navSystemCatalogItems },
]

const ENTRIES = SECTIONS.flatMap((section) => section.items.map((item) => ({ url: item.url, item, section })))

// Acepta una ruta o un `href` con query/fragmento (tarjetas de Inicio, spec
// 017): solo cuenta la ruta, como en el sidebar.
export function findPageModule(pathname: string): PageModule | null {
  const path = pathname.split(/[?#]/, 1)[0] ?? pathname
  const entry = findActiveItem(ENTRIES, path)
  if (!entry) return null
  return {
    colorVar: entry.item.iconColorVar ?? entry.section.colorVar,
    label: entry.section.label,
    icon: entry.item.icon,
    sectionKey: entry.section.key,
    item: entry.item,
  }
}
