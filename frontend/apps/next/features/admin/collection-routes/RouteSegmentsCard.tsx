'use client'

import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { CollectionRouteSegment } from 'app/features/admin/api'
import { formatDateTime } from './collectionRouteFormat'

export const SEGMENT_KIND_LABEL: Record<string, string> = {
  START: 'Inicio',
  TRANSFER: 'Transbordo',
  CREW_CHANGE: 'Cambio de tripulación',
}

/**
 * Spec 016 (T024, US3-5, FR-011, R1): historia de tramos del recorrido —
 * cada período con su vehículo y su tripulación, desde cuándo (hora de
 * Bogotá) y quién lo registró. El motivo solo llega a Logística y
 * Administrador (aclaración 19, Ley 1581); si ningún tramo lo trae (vista de
 * la tripulación), la columna no se muestra.
 */
export function RouteSegmentsCard({ segments }: { segments: CollectionRouteSegment[] }) {
  if (segments.length === 0) return null
  const showsReason = segments.some((segment) => Boolean(segment.reason))

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">
          Historia de tramos
          <Badge variant="secondary">{segments.length}</Badge>
        </CardTitle>
      </CardHeader>
      <CardContent>
        <Table aria-label="Historia de tramos">
          <TableHeader>
            <TableRow>
              <TableHead>Tramo</TableHead>
              <TableHead>Tipo</TableHead>
              <TableHead>Desde</TableHead>
              <TableHead>Vehículo</TableHead>
              <TableHead>Conductor</TableHead>
              <TableHead>Auxiliar</TableHead>
              <TableHead>Registró</TableHead>
              {showsReason && <TableHead>Motivo</TableHead>}
            </TableRow>
          </TableHeader>
          <TableBody>
            {segments.map((segment) => (
              <TableRow key={segment.sequence}>
                <TableCell>{segment.sequence}</TableCell>
                <TableCell>
                  <Badge variant={segment.kind === 'TRANSFER' ? 'default' : segment.kind === 'CREW_CHANGE' ? 'secondary' : 'outline'}>
                    {SEGMENT_KIND_LABEL[segment.kind] ?? segment.kind}
                  </Badge>
                </TableCell>
                <TableCell>{formatDateTime(segment.started_at)}</TableCell>
                <TableCell>{segment.vehicle?.plate_number ?? '—'}</TableCell>
                <TableCell>{segment.driver?.name ?? '—'}</TableCell>
                <TableCell>{segment.assistant ? (segment.assistant.name ?? '—') : 'Sin auxiliar'}</TableCell>
                <TableCell>{segment.recorded_by?.name ?? (segment.source === 'BACKFILL' ? 'Completado por el sistema' : '—')}</TableCell>
                {showsReason && <TableCell className="max-w-64 whitespace-normal">{segment.reason || '—'}</TableCell>}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </CardContent>
    </Card>
  )
}
