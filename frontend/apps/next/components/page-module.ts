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
}

type Section = { label: string; colorVar: string; items: SidebarNavItem[] }

const SECTIONS: Section[] = [
  ...sidebarModuleGroups.map((group) => ({ label: group.label, colorVar: group.colorVar, items: group.items })),
  { label: "Plataforma", colorVar: "--sidebar-group-plataforma", items: navPlatformItems },
  { label: "Catálogos del Sistema", colorVar: "--sidebar-group-catalogos-sistema", items: navSystemCatalogItems },
]

const ENTRIES = SECTIONS.flatMap((section) => section.items.map((item) => ({ url: item.url, item, section })))

export function findPageModule(pathname: string): PageModule | null {
  const entry = findActiveItem(ENTRIES, pathname)
  if (!entry) return null
  return {
    colorVar: entry.item.iconColorVar ?? entry.section.colorVar,
    label: entry.section.label,
    icon: entry.item.icon,
  }
}
