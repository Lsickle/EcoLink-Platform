import { PackageSearchIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { AdminUnloadRequestGeneratorView } from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { formatQuantity, formatWindow } from '../collection-routes/collectionRouteFormat'

const RECEPTION_STATUS: Record<string, string> = { SCHEDULED: 'Programada', CANCELLED: 'Cancelada' }

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-0.5">
      <span className="text-xs font-medium text-muted-foreground">{label}</span>
      <span className="text-sm">{children}</span>
    </div>
  )
}

/**
 * Spec 012 (FR-018a, D4, D9, research R16): la Solicitud de Descargue
 * agrupada tal como la ve UNO de sus Generadores. Solo pinta lo que el
 * backend ya filtró (`UnloadRequestGeneratorView`): sus residuos y su sede,
 * transportador, vehículo, conductor y la cita vigente. La sede receptora solo
 * aparece si el backend la manda (flujo directo); en la cadena no (D9). Sin
 * acciones: el Generador no decide la UR ni la cita.
 */
/**
 * Sedes de origen distintas del Generador, tomadas de sus líneas (un
 * Generador puede tener residuos en varias sedes dentro de la misma UR del
 * recorrido). Si las líneas no traen sede, cae a `origin_branch` de la vista.
 */
export function generatorOriginBranches(detail: AdminUnloadRequestGeneratorView): Array<{ id: number; name: string }> {
  const seen = new Map<number, { id: number; name: string }>()
  for (const item of detail.items) {
    if (item.origin_branch && !seen.has(item.origin_branch.id)) seen.set(item.origin_branch.id, item.origin_branch)
  }
  if (seen.size === 0 && detail.origin_branch) return [detail.origin_branch]
  return Array.from(seen.values())
}

export function UnloadRequestGeneratorDetail({ detail }: { detail: AdminUnloadRequestGeneratorView }) {
  const reception = detail.active_reception_schedule
  const originBranches = generatorOriginBranches(detail)

  return (
    <div className="flex flex-col gap-4">
      <Card className="overflow-hidden py-0">
        <CardHeader className="flex flex-row items-start gap-3 pt-4 pb-4">
          <div className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
            <PackageSearchIcon className="size-5" aria-hidden="true" />
          </div>
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <CardTitle className="text-xl">{detail.request_number}</CardTitle>
              <Badge variant={detail.unload_request_status?.code === 'CANCELLED' ? 'destructive' : 'outline'}>
                {detail.unload_request_status?.name ?? '—'}
              </Badge>
            </div>
            <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Solicitud de Descargue</p>
          </div>
        </CardHeader>
      </Card>

      <Card>
        <CardContent className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label={originBranches.length > 1 ? 'Sus sedes' : 'Su sede'}>
            {originBranches.length > 0 ? originBranches.map((branch) => branch.name).join(', ') : '—'}
          </Field>
          <Field label="Transportador">{detail.carrier_organization?.legal_name ?? '—'}</Field>
          {detail.receiving_branch && (
            <Field label="Sede Receptora">
              {`${detail.receiving_branch.name}${detail.receiving_branch.address ? ` · ${detail.receiving_branch.address}` : ''}`}
            </Field>
          )}
          <Field label="Vehículo">{detail.vehicle?.plate_number ?? '—'}</Field>
          <Field label="Conductor">{detail.transport_personnel?.person?.full_name ?? '—'}</Field>
          {detail.assistant_personnel && <Field label="Auxiliar">{detail.assistant_personnel.person?.full_name ?? '—'}</Field>}
          <Field label="Fecha Estimada de Llegada">
            {detail.estimated_arrival_at ? formatDate(detail.estimated_arrival_at) : '—'}
          </Field>
          <Field label="Recepción en planta">
            {reception
              ? `${reception.scheduled_date ? formatDate(reception.scheduled_date) : '—'}, ${formatWindow(
                  reception.scheduled_start_at,
                  reception.scheduled_end_at
                )} (${RECEPTION_STATUS[reception.status] ?? 'Programada'})`
              : 'La planta aún no ha agendado la recepción.'}
          </Field>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <h3 className="border-b border-border pb-3 text-sm font-semibold">Sus residuos en esta solicitud</h3>
          <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Residuo</TableHead>
                  <TableHead>Cantidad</TableHead>
                  <TableHead>Empaque</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {detail.items.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={3} className="text-center text-muted-foreground">
                      Sin residuos asociados.
                    </TableCell>
                  </TableRow>
                )}
                {detail.items.map((item) => (
                  <TableRow key={item.id}>
                    <TableCell>
                      <div className="font-medium">{item.waste?.name ?? '—'}</div>
                      <div className="text-xs text-muted-foreground">{item.waste?.code ?? '—'}</div>
                    </TableCell>
                    <TableCell className="text-muted-foreground">
                      {formatQuantity(item.requested_quantity)} {item.unit_of_measure ?? ''}
                    </TableCell>
                    <TableCell className="text-muted-foreground">{item.packaging_type ?? '—'}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>
    </div>
  )
}
