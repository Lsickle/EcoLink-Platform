'use client'

import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { CertificateItem } from 'app/features/admin/certificateTypes'
import { formatKg } from '../unload-receptions/receptionFormat'
import {
  DISPOSAL_METHOD_MAX,
  MISSING_DATES_MESSAGE,
  formatDate,
  formatDateRange,
  localItemErrors,
  type ItemDraftValue,
  type ItemDraftValues,
  type ItemFieldErrors,
} from './certificateFormat'

function FieldError({ id, message }: { id: string; message?: string }) {
  return message ? (
    <p id={id} className="text-xs text-destructive">
      {message}
    </p>
  ) : null
}

/**
 * Spec 021 (T020, US1 escenarios 3 y 4, FR-005, FR-006): residuos del
 * certificado. En borrador se editan el método de disposición final y la
 * fecha de tratamiento desde–hasta, con validación local (desde ≥ primera
 * recepción en planta, hasta ≥ desde, ninguna futura); el servidor revalida
 * (`serverErrors`, por id de ítem). `highlightedIds` resalta los ítems de un
 * 422 `INCOMPLETE_DATES` (o del chequeo local antes de firmar).
 * Sin frame de Figma: mismo lenguaje de tabla que la distribución (spec 020).
 */
export function CertificateItemsForm({
  items,
  values,
  onChange,
  today,
  readOnly = false,
  serverErrors = {},
  highlightedIds = [],
  disabled = false,
}: {
  items: CertificateItem[]
  values: ItemDraftValues
  onChange: (id: number, patch: Partial<ItemDraftValue>) => void
  /** `YYYY-MM-DD` en Colombia: tope de las fechas. */
  today: string
  readOnly?: boolean
  serverErrors?: Record<number, ItemFieldErrors>
  highlightedIds?: number[]
  disabled?: boolean
}) {
  const local = readOnly ? {} : localItemErrors(items, values, today)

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
          </TableRow>
        </TableHeader>
        <TableBody>
          {items.map((item) => {
            const name = item.waste.name ?? `Residuo ${item.waste.id}`
            const value = values[item.id] ?? { disposal_method: '', treated_from: '', treated_until: '' }
            const errors: ItemFieldErrors = { ...local[item.id], ...serverErrors[item.id] }
            const highlighted = highlightedIds.includes(item.id)
            const base = `certificate-item-${item.id}`
            const fromMin = item.first_received_on ?? undefined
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
                <TableCell className="min-w-56 align-top">
                  {readOnly ? (
                    <span className="break-words whitespace-pre-line">{item.disposal_method || '—'}</span>
                  ) : (
                    <div className="flex flex-col gap-1">
                      <Input
                        aria-label={`Método de disposición final — ${name}`}
                        aria-invalid={Boolean(errors.disposal_method)}
                        aria-describedby={errors.disposal_method ? `${base}-method-error` : undefined}
                        maxLength={DISPOSAL_METHOD_MAX}
                        value={value.disposal_method}
                        disabled={disabled}
                        onChange={(event) => onChange(item.id, { disposal_method: event.target.value })}
                      />
                      <FieldError id={`${base}-method-error`} message={errors.disposal_method} />
                    </div>
                  )}
                </TableCell>
                <TableCell className="min-w-72 align-top">
                  {readOnly ? (
                    <span className="whitespace-nowrap">{formatDateRange(item.treated_from, item.treated_until)}</span>
                  ) : (
                    <div className="flex flex-col gap-1">
                      <div className="flex flex-wrap items-start gap-2">
                        <div className="flex flex-col gap-1">
                          <span className="text-xs text-muted-foreground" aria-hidden="true">
                            Desde
                          </span>
                          <Input
                            type="date"
                            aria-label={`Tratado desde — ${name}`}
                            aria-required="true"
                            aria-invalid={Boolean(errors.treated_from) || (highlighted && !value.treated_from)}
                            aria-describedby={errors.treated_from ? `${base}-from-error` : undefined}
                            min={fromMin}
                            max={today}
                            className="w-40"
                            value={value.treated_from}
                            disabled={disabled}
                            onChange={(event) => onChange(item.id, { treated_from: event.target.value })}
                          />
                          <FieldError id={`${base}-from-error`} message={errors.treated_from} />
                        </div>
                        <div className="flex flex-col gap-1">
                          <span className="text-xs text-muted-foreground" aria-hidden="true">
                            Hasta
                          </span>
                          <Input
                            type="date"
                            aria-label={`Tratado hasta — ${name}`}
                            aria-required="true"
                            aria-invalid={Boolean(errors.treated_until) || (highlighted && !value.treated_until)}
                            aria-describedby={errors.treated_until ? `${base}-until-error` : undefined}
                            min={value.treated_from || fromMin}
                            max={today}
                            className="w-40"
                            value={value.treated_until}
                            disabled={disabled}
                            onChange={(event) => onChange(item.id, { treated_until: event.target.value })}
                          />
                          <FieldError id={`${base}-until-error`} message={errors.treated_until} />
                        </div>
                      </div>
                      {highlighted && (!value.treated_from || !value.treated_until) && (
                        <p className="text-xs font-medium text-destructive">{MISSING_DATES_MESSAGE}</p>
                      )}
                    </div>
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
