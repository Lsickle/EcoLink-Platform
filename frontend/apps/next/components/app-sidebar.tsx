"use client"

import * as React from "react"
import Image from "next/image"
import Link from "next/link"
import { usePathname } from "next/navigation"
import { useTheme } from "next-themes"

import { NavMain, findActiveItem } from "@/components/nav-main"
import { NavSecondary } from "@/components/nav-secondary"
import { NavUser } from "@/components/nav-user"
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
} from "@/components/ui/sidebar"
import { Settings2Icon, SearchIcon } from "lucide-react"
import { useAuth } from "app/provider/auth"
import { navHomeItems } from "@/config/sidebar-nav"
import { getVisibleSidebarGroups } from "@/config/sidebar-visibility"

// "Buscar" y "Configuración" son placeholders inertes (url: "#") a
// propósito -- esas pantallas todavía no existen. Fuera del mecanismo de
// grupos por módulo, sin cambios respecto a la versión anterior.
const navSecondary = [
  {
    title: "Configuración",
    url: "#",
    icon: <Settings2Icon />,
  },
  {
    title: "Buscar",
    url: "#",
    icon: <SearchIcon />,
  },
]

export function AppSidebar({ ...props }: React.ComponentProps<typeof Sidebar>) {
  // Mismo patrón anti-parpadeo de hidratación que features/auth/AuthLayout.tsx
  // -- el tema real solo se conoce en cliente.
  const { resolvedTheme } = useTheme()
  const [mounted, setMounted] = React.useState(false)
  React.useEffect(() => setMounted(true), [])

  const iconSrc = !mounted ? null : resolvedTheme === "dark" ? "/icon-mark-dark.png" : "/icon-mark-light.png"

  // Filtro del menú (permiso, módulo habilitado, audiencia y rol
  // organizacional) en `config/sidebar-visibility.ts` -- spec 017 (T006) lo
  // extrajo para que Inicio ofrezca los mismos accesos directos.
  const { user } = useAuth()
  const allVisibleGroups = getVisibleSidebarGroups(user)
  const visibleGroups = allVisibleGroups.filter(
    (group) => group.key !== "PLATAFORMA" && group.key !== "CATALOGOS_SISTEMA"
  )
  const visiblePlatformItems = allVisibleGroups.find((group) => group.key === "PLATAFORMA")?.items ?? []
  const visibleSystemCatalogItems = allVisibleGroups.find((group) => group.key === "CATALOGOS_SISTEMA")?.items ?? []

  // Comportamiento tipo "acordeón" (pedido explícito, 2026-09-30): al abrir
  // una sección, la que estuviera abierta se cierra -- por eso "cuál está
  // abierta" es UN solo valor compartido entre todos los grupos, no un
  // estado independiente por grupo (que es como vivía antes, dentro de cada
  // `NavMain`). Incluye "Plataforma" (clave sintética, no tiene `code` de
  // módulo); "Inicio" queda fuera, no tiene label ni mecanismo de plegado.
  const pathname = usePathname()
  const accordionSections = [
    ...visibleGroups.map((group) => ({ key: group.key as string, items: group.items })),
    ...(visiblePlatformItems.length > 0 ? [{ key: "PLATAFORMA", items: visiblePlatformItems }] : []),
    ...(visibleSystemCatalogItems.length > 0 ? [{ key: "CATALOGOS_SISTEMA", items: visibleSystemCatalogItems }] : []),
  ]
  // Un SOLO ítem activo entre todas las secciones (el de `url` más largo que
  // matchea): "/admin/unload-requests/agenda" (Logística) también empieza por
  // "/admin/unload-requests" (Servicios), y elegir por sección resaltaba
  // ambos y abría la sección equivocada (bug visto 2026-11-07, spec 010).
  const activeUrl = findActiveItem(accordionSections.flatMap((section) => section.items), pathname)?.url ?? null
  const activeSectionKey = accordionSections.find((section) => section.items.some((item) => item.url === activeUrl))?.key ?? null

  // Misma sección auto-desplegada al navegar a ella (ver nav-main.tsx),
  // ahora a nivel global: ajuste de estado durante el render, no en un
  // efecto.
  const [openSection, setOpenSection] = React.useState<string | null>(activeSectionKey)
  const [lastActiveSectionKey, setLastActiveSectionKey] = React.useState(activeSectionKey)
  if (activeSectionKey !== lastActiveSectionKey) {
    setLastActiveSectionKey(activeSectionKey)
    if (activeSectionKey) setOpenSection(activeSectionKey)
  }

  return (
    <Sidebar collapsible="offcanvas" {...props}>
      <SidebarHeader>
        <SidebarMenu>
          <SidebarMenuItem>
            <SidebarMenuButton
              className="data-[slot=sidebar-menu-button]:p-1.5!"
              render={<Link href="/" />}
            >
              {iconSrc && <Image src={iconSrc} alt="" width={28} height={18} priority unoptimized />}
              <span className="text-base font-semibold">EcoLink</span>
            </SidebarMenuButton>
          </SidebarMenuItem>
        </SidebarMenu>
      </SidebarHeader>
      <SidebarContent>
        <NavMain items={navHomeItems} />
        {visibleGroups.map((group) => (
          <NavMain
            key={group.key}
            items={group.items}
            label={group.label}
            colorVar={group.colorVar}
            isOpen={openSection === group.key}
            activeUrl={activeUrl}
            onOpenChange={(open) => setOpenSection(open ? group.key : null)}
          />
        ))}
        {visiblePlatformItems.length > 0 && (
          <NavMain
            items={visiblePlatformItems}
            label="Plataforma"
            colorVar="--sidebar-group-plataforma"
            isOpen={openSection === "PLATAFORMA"}
            activeUrl={activeUrl}
            onOpenChange={(open) => setOpenSection(open ? "PLATAFORMA" : null)}
          />
        )}
        {visibleSystemCatalogItems.length > 0 && (
          <NavMain
            items={visibleSystemCatalogItems}
            label="Catálogos del Sistema"
            colorVar="--sidebar-group-catalogos-sistema"
            isOpen={openSection === "CATALOGOS_SISTEMA"}
            activeUrl={activeUrl}
            onOpenChange={(open) => setOpenSection(open ? "CATALOGOS_SISTEMA" : null)}
          />
        )}
        <NavSecondary items={navSecondary} className="mt-auto" />
      </SidebarContent>
      <SidebarFooter>
        <NavUser />
      </SidebarFooter>
    </Sidebar>
  )
}
