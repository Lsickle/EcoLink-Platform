'use client'

import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { QUANTITY_STAGE_LABEL, quantitySourceLabel, type QuantityHistoryEntry, type QuantityStage } from 'app/features/admin/receivedLotsTypes'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { formatKg } from '../unload-receptions/receptionFormat'

function stageLabel(stage: string): string {
  return QUANTITY_STAGE_LABEL[stage as QuantityStage] ?? (stage === 'DELIVERED' ? 'Entregada a otro gestor' : stage)
}

/** `user_hidden`: otra organización; `user` null sin ocultar: el sistema o la carga inicial. */
function userLabel(entry: QuantityHistoryEntry): string {
  if (entry.user_hidden) return 'Otra organización'
  if (entry.user) return entry.user.name ?? '—'
  return entry.user_hidden === false ? 'Sistema' : '—'
}

/**
 * Spec 028 (FR-023, contracts §5 y Clarification 21): historial de una
 * cantidad (etapa, antes, después, origen, motivo, quién y cuándo).
 */
export function QuantityHistoryTable({ entries }: { entries: QuantityHistoryEntry[] }) {
  if (entries.length === 0) return <p className="text-sm text-muted-foreground">Sin cambios registrados.</p>
  return (
    <div className="max-h-96 overflow-auto rounded-lg border border-border">
      <Table aria-label="Cambios de cantidades">
        <TableHeader>
          <TableRow>
            <TableHead>Etapa</TableHead>
            <TableHead className="text-right">Antes</TableHead>
            <TableHead className="text-right">Después</TableHead>
            <TableHead>Origen</TableHead>
            <TableHead>Motivo</TableHead>
            <TableHead>Quién</TableHead>
            <TableHead>Cuándo</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {entries.map((entry, index) => (
            <TableRow key={`${entry.created_at ?? ''}-${index}`}>
              <TableCell className="text-sm">{stageLabel(entry.stage)}</TableCell>
              <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(entry.old_kg)}</TableCell>
              <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(entry.new_kg)}</TableCell>
              <TableCell className="text-sm">{quantitySourceLabel(entry.source)}</TableCell>
              <TableCell className="max-w-56 text-sm break-words whitespace-normal">{entry.reason || '—'}</TableCell>
              <TableCell className="text-sm">{userLabel(entry)}</TableCell>
              <TableCell className="text-sm whitespace-nowrap">{formatDateTime(entry.created_at)}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  )
}
