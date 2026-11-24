'use client'

// Spec 020 (T019, FR-005, FR-007, FR-009, US1): matriz de distribución de
// pesos de un descargue.
//   - filas: generador / sede (columna fija al desplazar en horizontal);
//   - columnas: tratamiento · gestor (grupo) / residuo, en dos niveles;
//   - celdas: kg; las que no vienen en `cells` no tienen carga y van
//     bloqueadas en gris.
// Cada grupo muestra base, suma y diferencia en vivo (en gramos enteros,
// `distributionMatrixMath.ts`) y se resalta si no cuadra.
//
// Componente controlado: la pantalla (T020) es dueña de `values` y decide
// guardar/confirmar con `distributionMatrixSummary` y `matrixCellPayload`.
import { Fragment, useId, useMemo } from 'react'
import type { WeightDistributionDetail } from 'app/features/admin/weightDistributionTypes'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { cn } from '@/lib/utils'
import { DECIMAL_INPUT_PROPS, formatKg, formatSignedKg } from '../unload-receptions/receptionFormat'
import {
  cellErrorMessage,
  distributionMatrixSummary,
  parseCellGrams,
  type MatrixGroupSummary,
  type MatrixValues,
} from './distributionMatrixMath'

export type DistributionMatrixProps = {
  distribution: Pick<WeightDistributionDetail, 'groups' | 'columns' | 'rows' | 'cells'>
  /** Texto de cada celda habilitada, por llave `{group_id}:{waste_id}:{branch_id}`. */
  values: MatrixValues
  onChange: (key: string, raw: string) => void
  readOnly?: boolean
  /** Grupos que el servidor devolvió en 422 `GROUPS_UNBALANCED` (contracts §4). */
  serverUnbalancedGroupIds?: readonly number[]
  /** Errores por celda del servidor (`errors["cells.<llave>"]`); ganan al del cliente. */
  cellErrors?: Readonly<Record<string, string>>
  className?: string
}

const GROUP_EDGE = 'border-l border-border'

function name(value: string | null | undefined, fallback: string): string {
  return value && value.trim() !== '' ? value : fallback
}

function groupLabel(group: WeightDistributionDetail['groups'][number]): string {
  return `${name(group.treatment.name, 'Tratamiento sin nombre')} · ${name(group.gestor.name, 'Gestor sin nombre')}`
}

function GroupTotals({ summary, unbalanced }: { summary: MatrixGroupSummary; unbalanced: boolean }) {
  return (
    <div className="mt-1 flex flex-col gap-0.5 text-[11px] font-normal tracking-normal normal-case">
      <span>Base: {formatKg(summary.baseGrams / 1000)}</span>
      <span>Suma: {formatKg(summary.sumGrams / 1000)}</span>
      <span className={cn(unbalanced && 'font-semibold text-destructive')}>
        Diferencia: {formatSignedKg(summary.differenceGrams / 1000)}
      </span>
      {summary.emptyCount > 0 && (
        <span className="text-muted-foreground">
          {summary.emptyCount === 1 ? '1 celda vacía' : `${summary.emptyCount} celdas vacías`}
        </span>
      )}
      {unbalanced && (
        <span className="mt-0.5 w-fit rounded-sm bg-destructive/15 px-1.5 py-0.5 font-semibold text-destructive">No cuadra</span>
      )}
    </div>
  )
}

export function DistributionMatrix({
  distribution,
  values,
  onChange,
  readOnly = false,
  serverUnbalancedGroupIds,
  cellErrors,
  className,
}: DistributionMatrixProps) {
  const id = useId()
  const summary = useMemo(() => distributionMatrixSummary(distribution, values), [distribution, values])
  const summaryById = useMemo(() => new Map(summary.groups.map((group) => [group.id, group])), [summary])
  const serverUnbalanced = useMemo(() => new Set(serverUnbalancedGroupIds ?? []), [serverUnbalancedGroupIds])

  // Columnas en el orden de los grupos; la primera de cada grupo lleva el borde.
  const groupedColumns = useMemo(
    () =>
      distribution.groups.map((group) => ({
        group,
        columns: distribution.columns.filter((column) => column.group_id === group.id),
      })),
    [distribution.groups, distribution.columns]
  )
  const groupById = useMemo(() => new Map(distribution.groups.map((group) => [group.id, group])), [distribution.groups])

  const isUnbalanced = (groupId: number) => serverUnbalanced.has(groupId) || summaryById.get(groupId)?.balanced === false
  const unbalancedCount = distribution.groups.filter((group) => isUnbalanced(group.id)).length

  return (
    <div className={cn('flex flex-col gap-2', className)}>
      {!readOnly && (
        <p role="status" aria-live="polite" className={cn('text-sm', unbalancedCount > 0 ? 'text-destructive' : 'text-muted-foreground')}>
          {unbalancedCount === 0
            ? 'Todos los grupos cuadran con su base.'
            : unbalancedCount === 1
              ? '1 grupo no cuadra con su base.'
              : `${unbalancedCount} grupos no cuadran con su base.`}
        </p>
      )}
      <div className="rounded-lg border border-border">
        <Table className="w-max min-w-full border-separate border-spacing-0">
          <TableHeader>
            <TableRow>
              <TableHead rowSpan={2} scope="col" className="sticky left-0 z-20 min-w-56 border-r border-border bg-background align-bottom">
                Generador / Sede
              </TableHead>
              {groupedColumns.map(({ group, columns }) => {
                const unbalanced = isUnbalanced(group.id)
                const groupSummary = summaryById.get(group.id)
                if (columns.length === 0) return null
                return (
                  <TableHead
                    key={group.id}
                    colSpan={columns.length}
                    scope="colgroup"
                    data-unbalanced={unbalanced ? 'true' : 'false'}
                    className={cn(
                      GROUP_EDGE,
                      'h-auto py-2 align-top whitespace-normal',
                      unbalanced && 'bg-destructive/10 text-destructive'
                    )}
                  >
                    <span>{groupLabel(group)}</span>
                    {groupSummary && <GroupTotals summary={groupSummary} unbalanced={unbalanced} />}
                  </TableHead>
                )
              })}
            </TableRow>
            <TableRow>
              {groupedColumns.flatMap(({ columns }) =>
                columns.map((column, index) => (
                  <TableHead key={column.key} scope="col" className={cn('min-w-32 whitespace-normal normal-case', index === 0 && GROUP_EDGE)}>
                    {name(column.waste.name, 'Residuo sin nombre')}
                  </TableHead>
                ))
              )}
            </TableRow>
          </TableHeader>
          <TableBody>
            {distribution.rows.map((row) => {
              const generator = name(row.generator.name, 'Generador sin nombre')
              const branch = name(row.branch.name, 'Sede sin nombre')
              return (
                <TableRow key={row.key}>
                  <TableHead scope="row" className="sticky left-0 z-10 h-auto border-r border-border bg-background py-2 text-sm font-medium tracking-normal whitespace-normal normal-case">
                    <span className="block">{generator}</span>
                    <span className="block text-xs font-normal text-muted-foreground">{branch}</span>
                  </TableHead>
                  {groupedColumns.map(({ group, columns }) => (
                    <Fragment key={group.id}>
                      {columns.map((column, index) => {
                        const key = `${column.group_id}:${column.waste.id}:${row.branch.id}`
                        const edge = index === 0 && GROUP_EDGE
                        if (!(key in distribution.cells)) {
                          return (
                            <TableCell key={key} data-blocked="true" className={cn(edge, 'bg-muted text-center text-xs text-muted-foreground')}>
                              <span aria-hidden="true">—</span>
                              <span className="sr-only">Sin carga</span>
                            </TableCell>
                          )
                        }
                        const raw = values[key] ?? ''
                        if (readOnly) {
                          const parsed = parseCellGrams(raw)
                          return (
                            <TableCell key={key} className={cn(edge, 'text-right tabular-nums')}>
                              {parsed.kind === 'ok' ? formatKg(parsed.grams / 1000) : '—'}
                            </TableCell>
                          )
                        }
                        const error = cellErrors?.[key] ?? cellErrorMessage(raw)
                        const errorId = `${id}-${key}-error`
                        const owner = groupById.get(column.group_id)
                        return (
                          <TableCell key={key} className={cn(edge, 'align-top')}>
                            <Input
                              {...DECIMAL_INPUT_PROPS}
                              value={raw}
                              onChange={(event) => onChange(key, event.target.value)}
                              aria-label={`${generator} / ${branch} — ${name(column.waste.name, 'Residuo sin nombre')} (${owner ? groupLabel(owner) : ''}), kg`}
                              aria-invalid={error ? true : undefined}
                              aria-describedby={error ? errorId : undefined}
                              className="w-28 text-right tabular-nums"
                            />
                            {error && (
                              <p id={errorId} className="mt-1 max-w-28 text-xs text-destructive">
                                {error}
                              </p>
                            )}
                          </TableCell>
                        )
                      })}
                    </Fragment>
                  ))}
                </TableRow>
              )
            })}
          </TableBody>
        </Table>
      </div>
    </div>
  )
}
