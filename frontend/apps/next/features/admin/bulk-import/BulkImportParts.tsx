'use client'

import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Progress } from '@/components/ui/progress'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { isFinalBulkImportStatus, type BulkImportStatus } from './useBulkImportPolling'

// Spec 018 research R7: piezas visuales compartidas por la carga masiva de
// Generadores (spec 001) y la de Residuos (spec 018).

const STATUS_LABELS: Record<BulkImportStatus, string> = {
  QUEUED: 'En cola',
  PROCESSING: 'Procesando',
  COMPLETED: 'Completada',
  FAILED: 'Fallida',
}

const STATUS_BADGE_VARIANT: Record<BulkImportStatus, 'secondary' | 'outline' | 'default' | 'destructive'> = {
  QUEUED: 'secondary',
  PROCESSING: 'outline',
  COMPLETED: 'default',
  FAILED: 'destructive',
}

export function BulkImportStatusBadge({ status }: { status: BulkImportStatus }) {
  return <Badge variant={STATUS_BADGE_VARIANT[status]}>{STATUS_LABELS[status]}</Badge>
}

const dateTimeFormat = new Intl.DateTimeFormat('es-CO', { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/Bogota' })

export function formatBulkImportDateTime(value: string): string {
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? value : dateTimeFormat.format(date)
}

type ProgressFields = {
  status: BulkImportStatus
  original_filename: string
  processed_rows: number
  total_rows: number | null
}

// Spec 001 FR-020 / spec 018 FR-014: "En cola" y luego "Procesando N de M filas".
export function BulkImportProgress({ bulkImport }: { bulkImport: ProgressFields }) {
  const { status, processed_rows: processed, total_rows: total } = bulkImport
  const percent = total !== null && total > 0 ? Math.min(100, Math.round((processed / total) * 100)) : 0
  return (
    <section aria-label="Estado de la carga" className="flex flex-col gap-3 rounded-xl border border-border p-4">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="text-sm font-medium">{bulkImport.original_filename}</h2>
        <BulkImportStatusBadge status={status} />
      </div>
      <div role="status" className="flex flex-col gap-2">
        {status === 'QUEUED' ? (
          <p className="text-sm text-muted-foreground">La carga está en cola y empezará en breve.</p>
        ) : (
          <>
            <p className="text-sm">{total !== null && total > 0 ? `Procesando ${processed} de ${total} filas` : 'Procesando…'}</p>
            <Progress value={percent} aria-label="Avance de la carga" />
          </>
        )}
      </div>
      <p className="text-xs text-muted-foreground">
        Puedes salir de esta pantalla: la carga sigue y su resultado queda en Cargas recientes.
      </p>
    </section>
  )
}

type HistoryRow = ProgressFields & {
  uuid: string
  created_at: string
  acting_organization: { id: number; legal_name: string } | null
}

// Cargas de los últimos 30 días; cada una se abre con su resultado o, si no
// ha terminado, con su avance (y retoma el sondeo).
export function RecentBulkImports<T extends HistoryRow>({
  idPrefix,
  organizationHeader,
  rows,
  isLoading,
  error,
  currentUuid,
  hasMore,
  totals,
  onLoadMore,
  onOpen,
}: {
  idPrefix: string
  organizationHeader: string
  rows: T[]
  isLoading: boolean
  error: string | null
  currentUuid: string | null
  hasMore: boolean
  // Totales de una carga terminada; mientras corre se muestra el avance.
  totals: (row: T) => string
  onLoadMore: () => void
  onOpen: (uuid: string) => void
}) {
  const headingId = `${idPrefix}-history`
  return (
    <section aria-labelledby={headingId} className="flex flex-col gap-3">
      <div className="flex items-center gap-2">
        <h2 id={headingId} className="text-base font-medium">
          Cargas recientes
        </h2>
        {rows.length > 0 && <Badge variant="secondary">{rows.length}</Badge>}
      </div>
      <p className="text-xs text-muted-foreground">Cargas de los últimos 30 días, de la más reciente a la más antigua.</p>

      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      {!error && !isLoading && rows.length === 0 && (
        <p className="text-sm text-muted-foreground">No hay cargas en los últimos 30 días.</p>
      )}

      {rows.length > 0 && (
        <div className="overflow-x-auto rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Fecha</TableHead>
                <TableHead>Archivo</TableHead>
                <TableHead>{organizationHeader}</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Totales</TableHead>
                <TableHead>
                  <span className="sr-only">Acciones</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((row) => {
                const isFinal = isFinalBulkImportStatus(row.status)
                const action = isFinal ? 'Ver resultado' : 'Ver avance'
                const rowTotals = isFinal
                  ? totals(row)
                  : row.total_rows !== null && row.total_rows > 0
                    ? `${row.processed_rows} de ${row.total_rows} filas`
                    : '—'
                return (
                  <TableRow key={row.uuid} data-state={row.uuid === currentUuid ? 'selected' : undefined}>
                    <TableCell className="whitespace-nowrap">{formatBulkImportDateTime(row.created_at)}</TableCell>
                    <TableCell>{row.original_filename}</TableCell>
                    <TableCell>{row.acting_organization?.legal_name ?? '—'}</TableCell>
                    <TableCell>
                      <BulkImportStatusBadge status={row.status} />
                    </TableCell>
                    <TableCell className="text-muted-foreground">{rowTotals}</TableCell>
                    <TableCell className="text-right">
                      <Button
                        type="button"
                        variant="link"
                        size="sm"
                        aria-label={`${action} de ${row.original_filename}`}
                        onClick={() => onOpen(row.uuid)}
                      >
                        {action}
                      </Button>
                    </TableCell>
                  </TableRow>
                )
              })}
            </TableBody>
          </Table>
        </div>
      )}

      {isLoading && <EcoLinkSpinner />}

      {hasMore && !isLoading && (
        <div>
          <Button type="button" variant="outline" size="sm" onClick={onLoadMore}>
            Ver más cargas
          </Button>
        </div>
      )}
    </section>
  )
}
