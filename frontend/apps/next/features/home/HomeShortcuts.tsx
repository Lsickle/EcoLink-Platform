'use client'

import Link from 'next/link'
import type { VisibleSidebarGroup } from '@/config/sidebar-visibility'

// Spec 017 (T007, FR-010): sin tarjetas aplicables, Inicio ofrece los accesos
// de su menú -- los mismos grupos e ítems que ve en el sidebar
// (`getVisibleSidebarGroups`), con el color de cada módulo.
export function HomeShortcuts({ groups }: { groups: VisibleSidebarGroup[] }) {
  if (groups.length === 0) return null

  return (
    <section data-testid="home-shortcuts" aria-labelledby="home-shortcuts-title" className="flex flex-col gap-3">
      <h2 id="home-shortcuts-title" className="text-sm font-medium text-muted-foreground">
        No tienes pendientes por ahora. Estos son los accesos de tu menú:
      </h2>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
        {groups.map((group) => (
          <div
            key={group.key}
            className="flex min-w-0 flex-col gap-2 rounded-xl border border-l-4 bg-card p-3 text-card-foreground"
            style={{ borderLeftColor: `var(${group.colorVar}-to)` }}
          >
            <h3 className="text-sm font-semibold" style={{ color: `var(${group.colorVar}-to)` }}>
              {group.label}
            </h3>
            <ul className="flex flex-col gap-0.5">
              {group.items.map((item) => (
                <li key={item.url}>
                  <Link
                    href={item.url}
                    className="flex min-w-0 items-center gap-2 rounded-md px-1.5 py-1 text-sm text-foreground outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring/50 [&>svg]:size-4 [&>svg]:shrink-0"
                  >
                    <span aria-hidden="true" className="flex [&>svg]:size-4" style={{ color: `var(${item.iconColorVar ?? group.colorVar}-to)` }}>
                      {item.icon}
                    </span>
                    <span className="truncate">{item.title}</span>
                  </Link>
                </li>
              ))}
            </ul>
          </div>
        ))}
      </div>
    </section>
  )
}
