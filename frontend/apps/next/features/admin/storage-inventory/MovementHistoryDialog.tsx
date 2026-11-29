'use client'

// Spec 027 (T020, FR-019, US9): historial de movimientos (libro de solo
// inserción) de un espacio, de una estancia o de un residuo recibido. Paginado
// de a 50, más reciente primero.
import Link from 'next/link'
import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { listLotStorageMovements, listPlacementMovements, listSpaceMovements } from 'app/features/admin/storageInventoryApi'
import { STORAGE_MOVEMENT_LABEL, type StorageMovement, type StorageMovementPage } from 'app/features/admin/storageInventoryTypes'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { LINK_CLASS, treatmentExecutionHref } from '../treatments/treatmentFormat'
import { formatQty, inventoryErrorText, lotName } from './inventoryFormat'

export type HistorySource =
  | { kind: 'space'; id: number; title: string }
  | { kind: 'placement'; uuid: string; title: string }
  | { kind: 'lot'; uuid: string; title: string }

function load(source: HistorySource, page: number): Promise<StorageMovementPage> {
  if (source.kind === 'space') return listSpaceMovements(source.id, page)
  if (source.kind === 'placement') return listPlacementMovements(source.uuid, page)
  return listLotStorageMovements(source.uuid, page)
}

/** Origen → destino según el tipo (Por ubicar, tratamiento, entrega o merma). */
function route(row: StorageMovement): React.ReactNode {
  const from = row.from?.name ?? 'Por ubicar'
  switch (row.type) {
    case 'PLACE':
      return `Por ubicar → ${row.to?.name ?? '—'}`
    case 'TRANSFER':
      return `${from} → ${row.to?.name ?? '—'}`
    case 'TREATMENT':
      return `${from} → tratamiento`
    case 'RETURN':
      return `Tratamiento → ${row.to?.name ?? 'Por ubicar'}`
    case 'DELIVERY':
      return `${from} → ${row.destination ?? 'otro gestor'}`
    case 'SHRINKAGE':
      return `${from} → merma`
  }
}

function quantities(row: StorageMovement): string {
  const parts = [`${formatQty(row.quantity_kg)} kg`]
  if (row.quantity_l_out !== null) parts.push(`${formatQty(row.quantity_l_out)} L salen`)
  if (row.quantity_l_in !== null) parts.push(`${formatQty(row.quantity_l_in)} L entran`)
  return parts.join(' · ')
}

export function MovementHistoryDialog({ source, onClose }: { source: HistorySource | null; onClose: () => void }) {
  const [page, setPage] = useState(1)
  const [result, setResult] = useState<StorageMovementPage | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    setPage(1)
    setResult(null)
  }, [source])

  useEffect(() => {
    if (!source) return
    let cancelled = false
    setError(null)
    load(source, page)
      .then((data) => {
        if (!cancelled) setResult(data)
      })
      .catch((err: unknown) => {
        if (!cancelled) setError(inventoryErrorText(err, 'No se pudo cargar el historial.'))
      })
    return () => {
      cancelled = true
    }
  }, [source, page])

  if (!source) return null
  const meta = result?.meta

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-4xl">
        <DialogHeader>
          <DialogTitle>Historial de {source.title}</DialogTitle>
          <DialogDescription>Ingresos, traslados y salidas, del más reciente al más antiguo. Los movimientos no se editan ni se borran.</DialogDescription>
        </DialogHeader>
        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}
        {!result && !error && <p className="text-sm text-muted-foreground">Cargando…</p>}
        {result && result.data.length === 0 && <p className="text-sm text-muted-foreground">Sin movimientos.</p>}
        {result && result.data.length > 0 && (
          <div className="max-h-[60vh] overflow-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Fecha</TableHead>
                  <TableHead>Movimiento</TableHead>
                  <TableHead>Residuo</TableHead>
                  <TableHead>Cantidad</TableHead>
                  <TableHead>Origen → destino</TableHead>
                  <TableHead>Detalle</TableHead>
                  <TableHead>Usuario</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {result.data.map((row) => (
                  <TableRow key={row.uuid}>
                    <TableCell className="whitespace-nowrap">{formatDateTime(row.created_at)}</TableCell>
                    <TableCell>{STORAGE_MOVEMENT_LABEL[row.type] ?? row.type}</TableCell>
                    <TableCell>{lotName(row.lot)}</TableCell>
                    <TableCell className="font-mono text-xs whitespace-nowrap tabular-nums">{quantities(row)}</TableCell>
                    <TableCell>{route(row)}</TableCell>
                    <TableCell className="max-w-60 text-xs">
                      {row.execution && (
                        <Link href={treatmentExecutionHref(row.execution.uuid)} className={LINK_CLASS}>
                          {row.execution.code}
                        </Link>
                      )}
                      {row.reference && <span className="block">Ref. {row.reference}</span>}
                      {row.reason && <span className="block whitespace-pre-wrap">{row.reason}</span>}
                    </TableCell>
                    <TableCell>{row.user?.name ?? '—'}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
        {meta && meta.last_page > 1 && (
          <div className="flex items-center justify-end gap-2 text-sm">
            <span className="text-muted-foreground">
              Página {meta.current_page} de {meta.last_page}
            </span>
            <Button type="button" variant="outline" size="sm" disabled={meta.current_page <= 1} onClick={() => setPage((value) => value - 1)}>
              Anterior
            </Button>
            <Button type="button" variant="outline" size="sm" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((value) => value + 1)}>
              Siguiente
            </Button>
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
