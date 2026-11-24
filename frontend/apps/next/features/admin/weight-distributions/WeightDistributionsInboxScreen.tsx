'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { listWeightDistributions } from 'app/features/admin/weightDistributionApi'
import type {
  WeightDistributionInboxPage,
  WeightDistributionInboxRow,
  WeightDistributionTab,
} from 'app/features/admin/weightDistributionTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { formatKg } from '../unload-receptions/receptionFormat'
import { RequestWeightDistributionButton } from './RequestWeightDistributionButton'
import { DISTRIBUTION_MODE_LABEL } from './WeightDistributionScreen'

const BASE_PATH = '/admin/weight-distributions'
const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'
const PENDING_CLASS = 'border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200'

type TabDef = { value: WeightDistributionTab; label: string; empty: string }

// FR-020 (US4): tres pestañas del flujo y, aparte, los que esperan conciliación.
const TABS: TabDef[] = [
  { value: 'pending', label: 'Por distribuir', empty: 'No hay descargues por distribuir.' },
  { value: 'draft', label: 'En borrador', empty: 'No hay distribuciones en borrador.' },
  { value: 'confirmed', label: 'Confirmadas', empty: 'No hay distribuciones confirmadas.' },
  { value: 'awaiting_conciliation', label: 'Esperando conciliación', empty: 'No hay descargues esperando conciliación.' },
]

/** Estado de la fila según la pestaña (en `pending` el backend manda DRAFT sin guardar). */
function statusCell(row: WeightDistributionInboxRow, tab: WeightDistributionTab) {
  if (row.needs_preparation) {
    return (
      <Badge variant="outline" className={PENDING_CLASS}>
        Sin preparar
      </Badge>
    )
  }
  if (tab === 'awaiting_conciliation') return <Badge variant="outline">Esperando conciliación</Badge>
  if (tab === 'pending') {
    return (
      <Badge variant="outline" className={PENDING_CLASS}>
        Por distribuir
      </Badge>
    )
  }
  if (!row.status) return '—'
  return <Badge variant={row.status.code === 'CONFIRMED' ? 'default' : 'outline'}>{row.status.name}</Badge>
}

/**
 * Spec 020 (T044, US4, FR-020, FR-024, contracts §1 y §1b): bandeja
 * "Distribución de pesos" (`weight_distributions.read`). Pestañas en la URL
 * (`?tab=`, el correo de §8 enlaza al detalle) con su conteo de
 * `meta.counts`. Las filas con distribución enlazan a la matriz; las de
 * "Esperando conciliación" no tienen matriz todavía. Una fila con
 * `needs_preparation` (falló o no corrió la preparación) muestra "Sin
 * preparar" y, con `can_manage`, "Solicitar distribución", que abre la
 * matriz creada. Sin frame de Figma: mismo lenguaje que la bandeja de
 * conciliación (spec 019).
 */
export function WeightDistributionsInboxScreen({ initialTab }: { initialTab?: WeightDistributionTab } = {}) {
  const { isAuthorized } = useRequireAuth('weight_distributions.read')
  const router = useRouter()
  const [tab, setTab] = useState<WeightDistributionTab>(initialTab ?? 'pending')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState<{ tab: WeightDistributionTab; page: WeightDistributionInboxPage } | null>(null)
  const [counts, setCounts] = useState<WeightDistributionInboxPage['meta']['counts'] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(true)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    setIsLoading(true)
    listWeightDistributions({ tab, page })
      .then((data) => {
        if (cancelled) return
        setResult({ tab, page: data })
        if (data.meta?.counts) setCounts(data.meta.counts)
        setError(null)
      })
      .catch((caught) => {
        if (!cancelled) setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, tab, page])

  if (!isAuthorized) return <EcoLinkSpinner />

  const tabDef = TABS.find((def) => def.value === tab) ?? TABS[0]!
  // Mientras llega la pestaña nueva no se pintan filas de otra.
  const current = result?.tab === tab ? result.page : null
  const meta = current?.meta

  function changeTab(next: WeightDistributionTab) {
    setTab(next)
    setPage(1)
    router.replace(`${BASE_PATH}?tab=${next}`, { scroll: false })
  }

  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardContent>
          <Tabs value={tab} onValueChange={(value) => changeTab(value as WeightDistributionTab)}>
            <TabsList className="flex-wrap">
              {TABS.map((def) => (
                <TabsTrigger key={def.value} value={def.value} className="gap-1.5">
                  {def.label}
                  {counts && (
                    <Badge variant="secondary" className="tabular-nums">
                      {counts[def.value] ?? 0}
                    </Badge>
                  )}
                </TabsTrigger>
              ))}
            </TabsList>
          </Tabs>
        </CardContent>
      </Card>

      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      {!current ? (
        isLoading ? <EcoLinkSpinner /> : null
      ) : current.data.length === 0 ? (
        <p className="text-sm text-muted-foreground">{tabDef.empty}</p>
      ) : (
        <div className="overflow-x-auto rounded-lg border border-border">
          <Table aria-label="Distribuciones">
            <TableHeader>
              <TableRow>
                <TableHead>Fecha de pesaje</TableHead>
                <TableHead>Recorrido</TableHead>
                <TableHead>Planta receptora</TableHead>
                <TableHead className="text-right">Grupos</TableHead>
                <TableHead className="text-right">Generadores</TableHead>
                <TableHead className="text-right">Total a distribuir</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Modo</TableHead>
                <TableHead>
                  <span className="sr-only">Acciones</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {current.data.map((row, index) => {
                const route = row.reception.route_code ?? '—'
                const canRequest = Boolean(row.needs_preparation && row.can_manage && row.reception.uuid)
                return (
                  <TableRow key={row.uuid ?? `${row.reception.uuid}-${index}`}>
                    <TableCell className="whitespace-nowrap">{formatDateTime(row.reception.weighed_at)}</TableCell>
                    <TableCell>
                      {row.uuid ? (
                        <Link href={`${BASE_PATH}/${encodeURIComponent(row.uuid)}`} className={LINK_CLASS}>
                          {route}
                        </Link>
                      ) : (
                        route
                      )}
                    </TableCell>
                    <TableCell>{row.reception.receiving_organization?.name ?? '—'}</TableCell>
                    <TableCell className="text-right tabular-nums">{row.group_count}</TableCell>
                    <TableCell className="text-right tabular-nums">{row.generator_count}</TableCell>
                    <TableCell className="text-right tabular-nums">{formatKg(row.total_base_kg)}</TableCell>
                    <TableCell>{statusCell(row, tab)}</TableCell>
                    <TableCell>{row.mode ? (DISTRIBUTION_MODE_LABEL[row.mode] ?? row.mode) : '—'}</TableCell>
                    <TableCell className="text-right">
                      {canRequest && <RequestWeightDistributionButton receptionUuid={row.reception.uuid} />}
                    </TableCell>
                  </TableRow>
                )
              })}
            </TableBody>
          </Table>
        </div>
      )}

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <Button type="button" variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}>
            Anterior
          </Button>
          <span>{`Página ${meta.current_page} de ${meta.last_page}`}</span>
          <Button type="button" variant="outline" size="sm" disabled={page >= meta.last_page} onClick={() => setPage((value) => value + 1)}>
            Siguiente
          </Button>
        </div>
      )}
    </div>
  )
}
