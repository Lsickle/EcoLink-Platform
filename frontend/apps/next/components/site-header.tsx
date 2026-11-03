"use client"

import { Separator } from "@/components/ui/separator"
import { SidebarTrigger } from "@/components/ui/sidebar"
import { ThemeToggle } from "@/components/theme-toggle"
import { usePageTitle } from "@/components/page-title"

export function SiteHeader() {
  const title = usePageTitle()
  return (
    // Sticky (pedido del usuario, 2026-11-03): el título de la página sigue a
    // la vista al hacer scroll. Fondo opaco para tapar el contenido que pasa
    // por debajo, y esquinas redondeadas como las del panel `inset`.
    <header className="sticky top-0 z-20 flex h-(--header-height) shrink-0 items-center gap-2 border-b bg-background transition-[width,height] md:rounded-t-xl ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-(--header-height)">
      <div className="flex w-full items-center gap-1 px-4 lg:gap-2 lg:px-6">
        <SidebarTrigger className="-ml-1" />
        <Separator
          orientation="vertical"
          className="mx-2 h-4 data-vertical:self-auto"
        />
        <h1 className="text-base font-medium">{title}</h1>
        <ThemeToggle className="ml-auto" />
      </div>
    </header>
  )
}
