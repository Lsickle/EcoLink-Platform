'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  fetchPendingUnloadGroups,
  fetchUnloadReceptions,
  type PendingUnloadGroup,
  type PlantUnloadReception,
} from 'app/features/admin/api'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { RECEPTION_MODE_LABEL, formatKg, formatPercent, formatSignedKg, groupTitle } from './receptionFormat'

const PER_PAGE = 50
const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'

type Loaded<T> = { rows: T[]; total: number } | null

function SectionHeading({ id, title, total }: { id: string; title: string; total: number | null }) {
  return (
    <h2 id={id} className="flex items-center gap-2 text-base font-semibold">
      {title}
      {total !== null && <Badge variant="secondary">{total}</Badge>}
    </h2>
  )
}

/**
 * Spec 015 (T035, US4, FR-013, FR-014b, aclaración 7): seguimiento de
 * Logística del transportador (`transport_schedules.read`):
 *   - "Pendientes de descargue": remanentes de un parcial que quedaron a bordo
 *     al finalizar el recorrido (`GET /unload-receptions/pending-unload`).
 *   - "Pendientes de conciliación": descargues de sus recorridos con alguna
 *     diferencia fuera de tolerancia (`side=carrier&requires_conciliation=1`),
 *     en los dos modos; en EXTERNAL el peso lo declaró el transportador.
 * El proceso de conciliación en sí queda fuera de alcance (decisión 5).
 *
 * Spec 017 (T016, aclaración 8): con `initialSince="30d"` (enlace de la
 * tarjeta "Descargues por resolver" de Inicio) la conciliación se limita a
 * los últimos 30 días, con el aviso "Últimos 30 días · Ver todos". Los
 * remanentes no tienen ventana (aclaración 3). Desde el menú, sin cambios.
 */
export function CarrierUnloadFollowUpScreen({ initialSince }: { initialSince?: '30d' } = {}) {
  const router = useRouter()
  const { isAuthorized } = useRequireAuth('transport_schedules.read')
  const [pending, setPending] = useState<Loaded<PendingUnloadGroup>>(null)
  const [conciliation, setConciliation] = useState<Loaded<PlantUnloadReception>>(null)
  const [since, setSince] = useState<'30d' | undefined>(initialSince)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    const fail = (caught: unknown) => {
      if (!cancelled) setError(caught instanceof Error ? caught.message : 'Error inesperado.')
    }
    fetchPendingUnloadGroups({ perPage: PER_PAGE })
      .then((page) => !cancelled && setPending({ rows: page.data, total: page.meta.total }))
      .catch(fail)
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    setConciliation(null)
    fetchUnloadReceptions({ side: 'carrier', requiresConciliation: true, ...(since ? { since } : {}), perPage: PER_PAGE })
      .then((page) => !cancelled && setConciliation({ rows: page.data, total: page.meta.total }))
      .catch((caught: unknown) => {
        if (!cancelled) setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, since])

  function showAllConciliation() {
    setSince(undefined)
    router.replace('/admin/unload-receptions/carrier')
  }

  if (!isAuthorized) return <EcoLinkSpinner />

  return (
    <div className="flex flex-col gap-6">
      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      <section aria-label="Pendientes de descargue" className="flex flex-col gap-2">
        <SectionHeading id="pendingUnloadHeading" title="Pendientes de descargue" total={pending?.total ?? null} />
        <p className="text-sm text-muted-foreground">
          Lo que no se descargó en un descargue parcial y siguió a bordo hasta finalizar el recorrido, sin otro descargue de esa receptora.
        </p>
        {pending === null ? (
          <EcoLinkSpinner />
        ) : pending.rows.length === 0 ? (
          <p className="text-sm text-muted-foreground">No hay remanentes pendientes de descargue.</p>
        ) : (
          <div className="overflow-x-auto rounded-lg border border-border">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Recorrido</TableHead>
                  <TableHead>Planta</TableHead>
                  <TableHead>Tratamiento · gestor</TableHead>
                  <TableHead className="text-right">Remanente</TableHead>
                  <TableHead>Motivo del parcial</TableHead>
                  <TableHead>Cerrado</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {pending.rows.map((row) => (
                  <TableRow key={row.group_id}>
                    <TableCell>
                      <Link href={`/admin/collection-routes/${row.route.id}`} className={LINK_CLASS}>
                        {row.route.route_code ?? `Recorrido #${row.route.id}`}
                      </Link>
                    </TableCell>
                    <TableCell>{row.plant.name ?? '—'}</TableCell>
                    <TableCell>{groupTitle(row)}</TableCell>
                    <TableCell className="text-right tabular-nums">{formatKg(row.remaining_kg)}</TableCell>
                    <TableCell className="max-w-64 break-words whitespace-normal">{row.partial_reason ?? '—'}</TableCell>
                    <TableCell>{formatDateTime(row.closed_at)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
      </section>

      <section aria-label="Pendientes de conciliación" className="flex flex-col gap-2">
        <SectionHeading id="conciliationHeading" title="Pendientes de conciliación" total={conciliation?.total ?? null} />
        <p className="text-sm text-muted-foreground">
          Descargues de sus recorridos con alguna diferencia mayor que la tolerancia del gestor. La conciliación se resuelve aparte.
        </p>
        {since === '30d' && (
          <p className="flex flex-wrap items-center gap-1.5 text-sm">
            <Badge variant="outline">Últimos 30 días</Badge>
            <span aria-hidden="true" className="text-muted-foreground">
              ·
            </span>
            <button type="button" onClick={showAllConciliation} className={`${LINK_CLASS} rounded-sm outline-none focus-visible:ring-3 focus-visible:ring-ring/50`}>
              Ver todos
            </button>
          </p>
        )}
        {conciliation === null ? (
          <EcoLinkSpinner />
        ) : conciliation.rows.length === 0 ? (
          <p className="text-sm text-muted-foreground">No hay descargues pendientes de conciliación.</p>
        ) : (
          <div className="overflow-x-auto rounded-lg border border-border">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Recorrido</TableHead>
                  <TableHead>Planta · receptora</TableHead>
                  <TableHead>Modo</TableHead>
                  <TableHead>Grupos fuera de tolerancia</TableHead>
                  <TableHead>Peso recibido</TableHead>
                  <TableHead>Cerrado</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {conciliation.rows.map((reception) => (
                  <TableRow key={reception.id}>
                    <TableCell>
                      {reception.route.id ? (
                        <Link href={`/admin/collection-routes/${reception.route.id}`} className={LINK_CLASS}>
                          {reception.route.route_code ?? `Recorrido #${reception.route.id}`}
                        </Link>
                      ) : (
                        (reception.route.route_code ?? '—')
                      )}
                    </TableCell>
                    <TableCell>{`${reception.plant.name} · ${reception.receiving_organization.name}`}</TableCell>
                    <TableCell>{RECEPTION_MODE_LABEL[reception.mode]}</TableCell>
                    <TableCell>
                      <ul className="flex flex-col gap-0.5">
                        {reception.groups
                          .filter((group) => group.requires_conciliation)
                          .map((group) => (
                            <li key={group.id} className="whitespace-normal">
                              <span className="font-medium">{groupTitle(group)}</span>
                              <span className="block text-xs tabular-nums">
                                {`${formatSignedKg(group.discrepancy_kg)} (${formatPercent(group.discrepancy_percentage, true)}) · tolerancia ${formatPercent(group.tolerance_percent)}`}
                              </span>
                            </li>
                          ))}
                      </ul>
                    </TableCell>
                    <TableCell>{reception.received_weight_declared_by === 'CARRIER' ? 'Declarado por el transportador' : 'Registrado por la planta'}</TableCell>
                    <TableCell>{formatDateTime(reception.closed_at)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
      </section>
    </div>
  )
}
