'use client'

import Link from 'next/link'
import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { fetchUnloadReceptions, type PlantUnloadReception, type UnloadReceptionPage } from 'app/features/admin/api'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { ConciliationBadge } from './ConciliationBadge'
import type { UnloadReceptionUrlStatus } from './receptionUrlStatus'
import { RECEPTION_STATUS_BADGE, formatKg, receptionStatusLabel, toNumber } from './receptionFormat'

const PER_PAGE = 15
const ALL = 'all'

type StatusFilter = 'DECLARED' | 'WEIGHED' | 'CLOSED' | typeof ALL

const STATUS_ITEMS: Array<{ value: StatusFilter; label: string }> = [
  { value: 'DECLARED', label: 'Por pesar' },
  { value: 'WEIGHED', label: 'Pesadas, por firmar' },
  { value: 'CLOSED', label: 'Cerradas' },
  { value: ALL, label: 'Todas' },
]

/** Suma de lo declarado (o de lo cargado si todavía no hay declarado) de los grupos. */
function declaredTotal(reception: PlantUnloadReception): number {
  return reception.groups.reduce((sum, group) => sum + (toNumber(group.declared_unload_kg ?? group.loaded_weight_kg) ?? 0), 0)
}

/**
 * Spec 015 (T032, US2, FR-005, FR-013): "Recepciones por registrar" de la
 * planta que opera en EcoLink (OPERACIONES o ADMINISTRADOR de la receptora,
 * `unload_receptions.weigh`). `side=plant`: solo PLATFORM y ya declaradas; por
 * defecto "Por pesar". Sin frame de Figma: mismo lenguaje que los listados de
 * manifiestos (filtros arriba, tabla, badges). La planta no ve el resto del
 * recorrido (FR-018).
 *
 * Spec 017 (T025, research R5): `initialStatus` viene de `?status=` (tarjeta
 * "Recepciones por registrar" de Inicio, que manda el valor por defecto).
 */
export function UnloadReceptionsListScreen({ initialStatus }: { initialStatus?: UnloadReceptionUrlStatus } = {}) {
  // Spec 029: basta la lectura del lado de planta (`.read`) o registrar el peso (`.weigh`).
  const { isAuthorized } = useRequireAuth(['unload_receptions.read', 'unload_receptions.weigh'])
  const [status, setStatus] = useState<StatusFilter>(initialStatus ?? 'DECLARED')
  const [onlyConciliation, setOnlyConciliation] = useState(false)
  const [page, setPage] = useState(1)
  const [result, setResult] = useState<UnloadReceptionPage<PlantUnloadReception> | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(true)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    setIsLoading(true)
    fetchUnloadReceptions({
      side: 'plant',
      status: status === ALL ? undefined : status,
      requiresConciliation: onlyConciliation ? true : undefined,
      page,
      perPage: PER_PAGE,
    })
      .then((data) => {
        if (cancelled) return
        setResult(data)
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
  }, [isAuthorized, status, onlyConciliation, page])

  if (!isAuthorized) return <EcoLinkSpinner />

  const rows = result?.data ?? []
  const meta = result?.meta

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
        <div className="flex flex-col gap-1.5">
          <Label>Estado</Label>
          <Select
            items={STATUS_ITEMS}
            value={status}
            onValueChange={(value) => {
              setStatus(((value as StatusFilter | null) ?? 'DECLARED'))
              setPage(1)
            }}
          >
            <SelectTrigger aria-label="Estado" className="w-full sm:w-56">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {STATUS_ITEMS.map((item) => (
                <SelectItem key={item.value} value={item.value}>
                  {item.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <div className="flex items-center gap-2 pb-2">
          <Checkbox
            id="receptionsOnlyConciliation"
            checked={onlyConciliation}
            onCheckedChange={(checked) => {
              setOnlyConciliation(checked === true)
              // T038b (M2): una recepción por pesar nunca está en conciliación
              // (la diferencia sale al pesar): desde "Por pesar" el estado pasa a
              // "Todas"; "Pesadas" o "Cerradas" se conservan.
              if (checked === true && status === 'DECLARED') setStatus(ALL)
              setPage(1)
            }}
          />
          <Label htmlFor="receptionsOnlyConciliation" className="font-normal">
            Solo pendientes de conciliación
          </Label>
        </div>
      </div>

      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      {isLoading && !result ? (
        <EcoLinkSpinner />
      ) : rows.length === 0 ? (
        <p className="text-sm text-muted-foreground">No hay recepciones con este filtro.</p>
      ) : (
        <div className="overflow-x-auto rounded-lg border border-border">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Recorrido</TableHead>
                <TableHead>Planta</TableHead>
                <TableHead>Transportador · vehículo</TableHead>
                <TableHead>Conductor</TableHead>
                <TableHead>Llegada</TableHead>
                <TableHead className="text-right">Declarado</TableHead>
                <TableHead>Estado</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((reception) => (
                <TableRow key={reception.id}>
                  <TableCell>
                    <Link
                      href={`/admin/unload-receptions/${reception.id}`}
                      className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
                    >
                      {reception.route.route_code ?? `Recepción #${reception.id}`}
                    </Link>
                  </TableCell>
                  <TableCell>{reception.plant.name}</TableCell>
                  <TableCell>{`${reception.route.carrier_name ?? '—'} · ${reception.route.vehicle_plate ?? '—'}`}</TableCell>
                  <TableCell>{reception.route.driver_name ?? '—'}</TableCell>
                  <TableCell>{formatDateTime(reception.arrived_at)}</TableCell>
                  <TableCell className="text-right tabular-nums">{formatKg(declaredTotal(reception))}</TableCell>
                  <TableCell>
                    <div className="flex flex-wrap gap-1">
                      <Badge variant={RECEPTION_STATUS_BADGE[reception.status]}>{receptionStatusLabel(reception.status)}</Badge>
                      {reception.requires_conciliation && <ConciliationBadge />}
                    </div>
                  </TableCell>
                </TableRow>
              ))}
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
