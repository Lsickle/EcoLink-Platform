'use client'

import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { CertificateItem, CertificateLotNeed } from 'app/features/admin/certificateTypes'
import { formatKg } from '../unload-receptions/receptionFormat'
import { LINK_CLASS, treatmentExecutionHref } from '../treatments/treatmentFormat'
import { NO_TREATMENT_YET, formatDate, itemDisposalMethod, itemTreatmentRange, lotIsShort } from './certificateFormat'
import { toNumber } from '../unload-receptions/receptionFormat'

/**
 * Spec 028 (FR-012, contracts §3): un lote de origen del ítem. Borrador:
 * necesario, disponible y faltante; emitido: lo comprometido y, si lo hay, el
 * respaldo heredado (Clarification 19).
 */
function LotNeedItem({ lot, isDraft }: { lot: CertificateLotNeed; isDraft: boolean }) {
  const short = lotIsShort(lot)
  const legacy = toNumber(lot.legacy_kg) ?? 0
  return (
    <li className="flex flex-col gap-0.5">
      <span className="flex flex-wrap items-center gap-1.5">
        <span className="font-medium">{lot.name ?? 'Residuo recibido'}</span>
        {lot.kind === 'GROUPED' && <Badge variant="secondary">Agrupado</Badge>}
      </span>
      {isDraft ? (
        <span className="flex flex-wrap gap-x-3 text-xs tabular-nums">
          <span>{`Necesario ${formatKg(lot.needed_kg)}`}</span>
          <span>{`Disponible ${formatKg(lot.available_kg ?? '0')}`}</span>
          {short ? (
            <span className="font-medium text-amber-700 dark:text-amber-400">{`Faltan ${formatKg(lot.missing_kg)}`}</span>
          ) : (
            <span className="font-medium text-emerald-700 dark:text-emerald-400">Alcanza</span>
          )}
        </span>
      ) : (
        <span className="flex flex-wrap gap-x-3 text-xs tabular-nums">
          <span>{`Comprometido ${formatKg(lot.needed_kg)}`}</span>
          {legacy > 0 && <span className="text-muted-foreground">{`Emitido antes de Tratamientos: ${formatKg(lot.legacy_kg)}`}</span>}
        </span>
      )}
    </li>
  )
}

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
 * Spec 028 (T020, FR-012): "Lote de origen" con necesario, disponible y
 * faltante por lote; solo aparece si llegan lotes (gestor emisor y staff,
 * SC-005: el generador no ve el disponible de un agrupado).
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
  const showsLots = items.some((item) => (item.treatment_summary?.lots ?? []).length > 0)
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <Table aria-label="Residuos del certificado">
        <TableHeader>
          <TableRow>
            <TableHead>Residuo</TableHead>
            <TableHead>Corriente y peligrosidad</TableHead>
            <TableHead className="text-right">Cantidad</TableHead>
            <TableHead>Tratamiento</TableHead>
            {showsLots && <TableHead>Lote de origen</TableHead>}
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
            const lots = item.treatment_summary?.lots ?? []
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
                {showsLots && (
                  <TableCell className="min-w-56 align-top whitespace-normal">
                    {lots.length === 0 ? (
                      <span className="text-muted-foreground">—</span>
                    ) : (
                      <ul aria-label={`Lotes de origen de ${name}`} className="flex flex-col gap-2">
                        {lots.map((lot, index) => (
                          <LotNeedItem key={lot.lot_uuid ?? index} lot={lot} isDraft={isDraft} />
                        ))}
                      </ul>
                    )}
                  </TableCell>
                )}
                <TableCell className="min-w-48 align-top">
                  {method ? <span className="break-words whitespace-pre-line">{method}</span> : isDraft ? <Pending /> : '—'}
                </TableCell>
                <TableCell className="align-top whitespace-nowrap">
                  <div className="flex flex-col gap-0.5">
                    <span>{range ?? (isDraft ? <Pending /> : '—')}</span>
                    {isDraft && item.treatment_summary && !item.treatment_summary.is_treated && (
                      <span className="text-xs font-medium text-amber-700 dark:text-amber-400">{`Faltan ${formatKg(item.treatment_summary.balance_kg)} tratados`}</span>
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
