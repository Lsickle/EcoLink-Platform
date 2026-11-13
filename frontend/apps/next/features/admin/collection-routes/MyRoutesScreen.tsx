'use client'

import { useEffect, useState } from 'react'
import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent } from '@/components/ui/card'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { fetchCollectionRoutes, type CollectionRouteListRow } from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { useRequireAuth } from 'app/provider/auth'
import { formatTime, ROUTE_STATUS_BADGE, routeStatusLabel } from './collectionRouteFormat'

type OwnRow = Extract<CollectionRouteListRow, { read_only: false }>

// Lo que se está ejecutando primero; el resto en el orden del backend.

function plural(count: number, singular: string, pluralWord: string) {
  return `${count} ${count === 1 ? singular : pluralWord}`
}

/**
 * Spec 014 (US3, T055, FR-020, FR-021, aclaración 22): recorridos donde la
 * ficha ligada al usuario es conductor o auxiliar (Confirmado, En ruta o
 * Finalizado). El backend filtra (`GET /collection-routes` con
 * `transport_routes.read_assigned`); sin ficha ligada responde
 * `meta.unlinked: true`. Cada recorrido abre el editor en modo ejecución.
 */
export function MyRoutesScreen() {
  const { isAuthorized } = useRequireAuth('transport_routes.read_assigned')
  const [rows, setRows] = useState<OwnRow[] | null>(null)
  const [total, setTotal] = useState(0)
  const [unlinked, setUnlinked] = useState(false)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    // Revisión de código (hallazgos 3 y 5): `scope=assigned` hace que el servidor
    // devuelva solo los recorridos de la ficha del usuario (también si además
    // tiene Logística) y ya ordenados (EJEC, CONF, FIN): no se reordena aquí.
    fetchCollectionRoutes({ scope: 'assigned', perPage: 50 })
      .then((page) => {
        if (cancelled) return
        const own = page.data.filter((row): row is OwnRow => !row.read_only)
        setRows(own)
        setTotal(page.meta.total)
        setUnlinked(Boolean(page.meta.unlinked))
      })
      .catch((caught) => {
        if (!cancelled) setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  if (!isAuthorized || (rows === null && !error)) return <EcoLinkSpinner />

  if (error) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {error}
      </p>
    )
  }

  if (unlinked) {
    return (
      <div role="alert" className="rounded-lg border border-amber-500/60 bg-amber-50 p-4 text-sm dark:bg-amber-950/30">
        <p className="font-medium">Su cuenta no está ligada a una ficha de personal de transporte.</p>
        <p className="text-muted-foreground">Pida al administrador de su organización que la ligue a su ficha de conductor o auxiliar para ver sus recorridos.</p>
      </div>
    )
  }

  if (!rows || rows.length === 0) {
    return <p className="text-sm text-muted-foreground">No tiene recorridos asignados confirmados, en ruta o finalizados.</p>
  }

  return (
    <div className="flex flex-col gap-3">
      <ul aria-label="Mis recorridos" className="flex flex-col gap-2">
        {rows.map((row) => (
          <li key={row.id}>
            <Card className="py-3">
              <CardContent className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <Link href={`/admin/collection-routes/${row.id}`} className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400">
                  {row.route_code}
                </Link>
                <Badge variant={ROUTE_STATUS_BADGE[row.status?.code ?? ''] ?? 'outline'}>{routeStatusLabel(row.status)}</Badge>
                {row.route_date && <span className="text-sm">{formatDate(row.route_date)}</span>}
                <span className="w-full text-xs text-muted-foreground">
                  {[
                    `Salida ${formatTime(row.departure_at)}`,
                    row.vehicle?.plate_number,
                    `${plural(row.pickup_count, 'recolección', 'recolecciones')}, ${plural(row.unload_count, 'descargue', 'descargues')}`,
                  ]
                    .filter(Boolean)
                    .join(' · ')}
                </span>
              </CardContent>
            </Card>
          </li>
        ))}
      </ul>
      {total > rows.length && <p className="text-xs text-muted-foreground">{`Se muestran los ${rows.length} más recientes de ${total}.`}</p>}
    </div>
  )
}
