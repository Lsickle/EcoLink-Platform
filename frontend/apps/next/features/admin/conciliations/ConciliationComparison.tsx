import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { ConciliationGroupComparison } from 'app/features/admin/conciliationTypes'
import { formatKg, formatPercent, formatSignedKg } from '../unload-receptions/receptionFormat'

export function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex min-w-0 flex-col gap-0.5">
      <span className="text-xs text-muted-foreground">{label}</span>
      <span className="text-sm break-words">{children}</span>
    </div>
  )
}

/**
 * Spec 019 (FR-013, CU-073.2): comparativo de un grupo tratamiento · gestor,
 * con las mismas columnas que la tabla de la recepción (spec 015). En el
 * detalle se pasa la copia fija guardada al abrir.
 */
export function ConciliationComparisonTable({ group }: { group: ConciliationGroupComparison }) {
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <Table aria-label="Comparativo de pesos">
        <TableHeader>
          <TableRow>
            <TableHead className="text-right">Cargado</TableHead>
            <TableHead className="text-right">Declarado</TableHead>
            <TableHead className="text-right">Recibido</TableHead>
            <TableHead className="text-right">Diferencia</TableHead>
            <TableHead className="text-right">%</TableHead>
            <TableHead className="text-right">Tolerancia</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableRow>
            <TableCell className="text-right tabular-nums">{formatKg(group.loaded_weight_kg)}</TableCell>
            <TableCell className="text-right tabular-nums">{formatKg(group.declared_unload_kg)}</TableCell>
            <TableCell className="text-right tabular-nums">{formatKg(group.received_weight_kg)}</TableCell>
            <TableCell className="text-right tabular-nums">{formatSignedKg(group.discrepancy_kg)}</TableCell>
            <TableCell className="text-right tabular-nums">{formatPercent(group.discrepancy_percentage, true)}</TableCell>
            <TableCell className="text-right tabular-nums">{formatPercent(group.tolerance_percent)}</TableCell>
          </TableRow>
        </TableBody>
      </Table>
    </div>
  )
}
