"use client"

import * as React from "react"
import { usePathname } from "next/navigation"
import { Separator } from "@/components/ui/separator"
import { SidebarTrigger } from "@/components/ui/sidebar"
import { ThemeToggle } from "@/components/theme-toggle"
import { usePageTitle } from "@/components/page-title"
import { findPageModule } from "@/components/page-module"
import { NotificationBell } from "@/features/notifications/NotificationBell"

export function SiteHeader() {
  const title = usePageTitle()
  const pathname = usePathname()
  // Color del módulo (pedido del usuario, 2026-11-17): ícono y nombre del
  // grupo del sidebar al que pertenece la página, más una línea de acento
  // en su color al pie del encabezado. Inicio y rutas sin ítem quedan neutras.
  const pageModule = findPageModule(pathname)
  const moduleColor = pageModule ? `var(${pageModule.colorVar}-to)` : undefined

  return (
    // Sticky (pedido del usuario, 2026-11-03): el título de la página sigue a
    // la vista al hacer scroll. Fondo opaco para tapar el contenido que pasa
    // por debajo, y esquinas redondeadas como las del panel `inset`.
    <header className="sticky top-0 z-20 flex h-(--header-height) shrink-0 items-center gap-2 border-b bg-background transition-[width,height] md:rounded-t-xl ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-(--header-height)">
      <div className="flex w-full min-w-0 items-center gap-1 px-4 lg:gap-2 lg:px-6">
        <SidebarTrigger className="-ml-1" />
        <Separator
          orientation="vertical"
          className="mx-2 h-4 data-vertical:self-auto"
        />
        {pageModule && (
          <span
            data-testid="page-module"
            className="flex shrink-0 items-center gap-1.5 text-sm font-medium"
            style={{ color: moduleColor }}
          >
            {pageModule.icon && (
              <span
                aria-hidden="true"
                className="flex size-7 items-center justify-center rounded-md [&>svg]:size-4"
                style={{ backgroundColor: `color-mix(in oklch, ${moduleColor} 15%, transparent)` }}
              >
                {pageModule.icon}
              </span>
            )}
            <span className="hidden sm:inline">{pageModule.label}</span>
            <span aria-hidden="true" className="hidden text-muted-foreground sm:inline">
              /
            </span>
          </span>
        )}
        <h1 className="truncate text-base font-medium">{title}</h1>
        {/* Spec 022 (T015, FR-009): campana de notificaciones, solo con sesión. */}
        <div className="ml-auto flex shrink-0 items-center gap-2">
          <NotificationBell />
          <ThemeToggle />
        </div>
      </div>
      {pageModule && (
        <span
          data-testid="page-module-accent"
          aria-hidden="true"
          className="pointer-events-none absolute inset-x-0 -bottom-px h-0.5"
          style={{
            background: `linear-gradient(90deg, var(${pageModule.colorVar}-from), var(${pageModule.colorVar}-to) 40%, transparent)`,
          }}
        />
      )}
    </header>
  )
}
