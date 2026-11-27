'use client'

import Link from 'next/link'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { CertificateItem } from 'app/features/admin/certificateTypes'
import { formatKg } from '../unload-receptions/receptionFormat'
import { LINK_CLASS, treatmentExecutionHref } from '../treatments/treatmentFormat'
import { NO_TREATMENT_YET, formatDate, itemDisposalMethod, itemTreatmentRange } from './certificateFormat'

function Pending() {
  return <span className="text-muted-foreground italic">{NO_TREATMENT_YET}</span>
}

/**
 * Spec 021 (T020, US1 escenarios 3 y 4, FR-005): residuos del certificado.
 * Spec 025 (T016, FR-012, US3 escenarios 2 y 4): ya no es editable. En el
 * borrador, el método de disposición final (métodos distintos unidos) y la
 * fecha de tratamiento (primera de inicio – última de fin) salen de los
 * tratamientos finalizados (`treatment_summary`), con enlace a cada
 * tratamiento; un emitido muestra lo que quedó guardado al emitir (FR-014).
 * `highlightedIds` resalta los residuos del 422 `TREATMENT_PENDING` (o del
 * `INCOMPLETE_DATES` heredado de la spec 021).
 */
export function CertificateItemsForm({
  items,
  isDraft,
  highlightedIds = [],
}: {
  items: CertificateItem[]
  isDraft: boolean
  highlightedIds?: number[]
}) {
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <Table aria-label="Residuos del certificado">
        <TableHeader>
          <TableRow>
            <TableHead>Residuo</TableHead>
            <TableHead>Corriente y peligrosidad</TableHead>
            <TableHead className="text-right">Cantidad</TableHead>
            <TableHead>Tratamiento</TableHead>
            <TableHead>Método de disposición final</TableHead>
            <TableHead>Fecha de tratamiento</TableHead>
            <TableHead>Tratamientos</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {items.map((item) => {
            const name = item.waste.name ?? `Residuo ${item.waste.id}`
            const highlighted = highlightedIds.includes(item.id)
            const method = itemDisposalMethod(item, isDraft)
            const range = itemTreatmentRange(item, isDraft)
            const executions = item.treatment_summary?.executions ?? []
            return (
              <TableRow
                key={item.id}
                data-highlighted={highlighted ? 'true' : undefined}
                className={highlighted ? 'bg-destructive/5 outline outline-1 -outline-offset-1 outline-destructive' : undefined}
              >
                <TableCell className="align-top font-medium">
                  <div className="flex flex-col gap-0.5">
                    <span>{name}</span>
                    {item.first_received_on && (
                      <span className="text-xs font-normal text-muted-foreground">{`Recibido desde ${formatDate(item.first_received_on)}`}</span>
                    )}
                  </div>
                </TableCell>
                <TableCell className="align-top">
                  <div className="flex flex-col gap-0.5">
                    <span>{item.waste.streams ?? '—'}</span>
                    <span className="text-xs text-muted-foreground">{item.waste.hazard ?? 'No peligroso'}</span>
                  </div>
                </TableCell>
                <TableCell className="text-right align-top tabular-nums whitespace-nowrap">{formatKg(item.quantity_kg)}</TableCell>
                <TableCell className="align-top">{item.treatment.name ?? '—'}</TableCell>
                <TableCell className="min-w-48 align-top">
                  {method ? <span className="break-words whitespace-pre-line">{method}</span> : isDraft ? <Pending /> : '—'}
                </TableCell>
                <TableCell className="align-top whitespace-nowrap">
                  <div className="flex flex-col gap-0.5">
                    <span>{range ?? (isDraft ? <Pending /> : '—')}</span>
                    {isDraft && item.treatment_summary && !item.treatment_summary.is_treated && (
                      <span className="text-xs font-medium text-amber-700 dark:text-amber-400">{`Saldo por tratar: ${formatKg(item.treatment_summary.balance_kg)}`}</span>
                    )}
                  </div>
                </TableCell>
                <TableCell className="align-top">
                  {executions.length === 0 ? (
                    <span className="text-muted-foreground">—</span>
                  ) : (
                    <ul className="flex flex-col gap-0.5">
                      {executions.map((execution) => (
                        <li key={execution.uuid}>
                          <Link href={treatmentExecutionHref(execution.uuid)} className={LINK_CLASS}>
                            {execution.code ?? 'Ver tratamiento'}
                          </Link>
                        </li>
                      ))}
                    </ul>
                  )}
                </TableCell>
              </TableRow>
            )
          })}
        </TableBody>
      </Table>
    </div>
  )
}
