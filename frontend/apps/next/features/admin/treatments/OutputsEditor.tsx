'use client'

import { PlusIcon, Trash2Icon } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  TREATMENT_OUTPUT_KIND_LABEL,
  type TreatmentOutput,
  type TreatmentOutputInput,
  type TreatmentOutputKind,
} from 'app/features/admin/treatmentExecutionsTypes'
import { formatQuantity } from '../collection-routes/collectionRouteFormat'
import { DECIMAL_INPUT_PROPS, kgInputValue, parseDecimalInput, toNumber } from '../unload-receptions/receptionFormat'
import { OUTPUT_TEXT_MAX } from './treatmentFormat'

/** §4 `measurement_units` (`symbol` = código del catálogo). */
export type MeasurementUnitOption = { id: number; symbol: string | null; name: string | null }

/** Fila del editor (texto tal cual lo escribe el usuario). */
export type OutputDraft = {
  key: string
  kind: TreatmentOutputKind
  description: string
  quantity: string
  measurement_unit_id: string
  destination: string
}

export type OutputFieldErrors = Partial<Record<'kind' | 'description' | 'quantity' | 'measurement_unit_id' | 'destination', string>>

const KIND_ITEMS = (['SUBPRODUCT', 'RESULTING_WASTE'] as TreatmentOutputKind[]).map((kind) => ({ value: kind, label: TREATMENT_OUTPUT_KIND_LABEL[kind] }))

export const OUTPUTS_INCOMPLETE_MESSAGE = 'Complete los subproductos: descripción, cantidad mayor que 0, unidad y destino.'

let draftCounter = 0
function nextKey(): string {
  draftCounter += 1
  return `output-${draftCounter}`
}

export function emptyOutputDraft(): OutputDraft {
  return { key: nextKey(), kind: 'SUBPRODUCT', description: '', quantity: '', measurement_unit_id: '', destination: '' }
}

export function outputDraftsOf(outputs: TreatmentOutput[]): OutputDraft[] {
  return outputs.map((output) => ({
    key: nextKey(),
    kind: output.kind,
    description: output.description ?? '',
    quantity: kgInputValue(output.quantity),
    measurement_unit_id: output.measurement_unit_id ? String(output.measurement_unit_id) : '',
    destination: output.destination ?? '',
  }))
}

/** FR-006: tipo, descripción, cantidad > 0, unidad y destino. */
export function isCompleteOutput(draft: OutputDraft): boolean {
  const quantity = parseDecimalInput(draft.quantity)
  return draft.description.trim() !== '' && quantity !== null && quantity > 0 && draft.measurement_unit_id !== '' && draft.destination.trim() !== ''
}

export function outputPayload(drafts: OutputDraft[]): TreatmentOutputInput[] {
  return drafts.map((draft) => ({
    kind: draft.kind,
    description: draft.description.trim(),
    quantity: parseDecimalInput(draft.quantity) ?? 0,
    measurement_unit_id: Number(draft.measurement_unit_id),
    destination: draft.destination.trim(),
  }))
}

function unitLabel(unit: MeasurementUnitOption): string {
  return [unit.symbol, unit.name].filter(Boolean).join(' — ') || `Unidad ${unit.id}`
}

function FieldError({ message }: { message?: string }) {
  return message ? <p className="text-xs text-destructive">{message}</p> : null
}

/**
 * Spec 025 (T013, FR-006, RN-TRT-022, RN-TRT-023, data-model §4):
 * subproductos y residuos resultantes del tratamiento (registro descriptivo,
 * no residuos nuevos del catálogo, Clarification 8). Las unidades son el
 * catálogo existente de unidades de medida. `errors` por índice de fila
 * (`errors["outputs.N.campo"]` del servidor).
 */
export function OutputsEditor({
  outputs,
  drafts,
  units,
  unitsError,
  readOnly,
  disabled,
  errors = {},
  onChange,
}: {
  /** Solo lectura: los guardados. */
  outputs: TreatmentOutput[]
  drafts: OutputDraft[]
  units: MeasurementUnitOption[]
  unitsError?: string | null
  readOnly: boolean
  disabled?: boolean
  errors?: Record<number, OutputFieldErrors>
  onChange: (drafts: OutputDraft[]) => void
}) {
  if (readOnly) {
    if (outputs.length === 0) return <p className="text-sm text-muted-foreground">No se registraron subproductos ni residuos resultantes.</p>
    return (
      <div className="overflow-x-auto rounded-lg border border-border">
        <Table aria-label="Subproductos y residuos resultantes">
          <TableHeader>
            <TableRow>
              <TableHead>Tipo</TableHead>
              <TableHead>Descripción</TableHead>
              <TableHead className="text-right">Cantidad</TableHead>
              <TableHead>Destino</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {outputs.map((output, index) => {
              const unit = output.measurement_unit ?? units.find((candidate) => candidate.id === output.measurement_unit_id)
              return (
                <TableRow key={output.id ?? index}>
                  <TableCell className="text-sm">{TREATMENT_OUTPUT_KIND_LABEL[output.kind] ?? output.kind}</TableCell>
                  <TableCell className="text-sm whitespace-normal">{output.description}</TableCell>
                  <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{`${formatQuantity(toNumber(output.quantity))} ${unit?.symbol ?? ''}`.trim()}</TableCell>
                  <TableCell className="text-sm whitespace-normal">{output.destination}</TableCell>
                </TableRow>
              )
            })}
          </TableBody>
        </Table>
      </div>
    )
  }

  const unitItems = units.map((unit) => ({ value: String(unit.id), label: unitLabel(unit) }))

  function patch(index: number, change: Partial<OutputDraft>) {
    onChange(drafts.map((draft, position) => (position === index ? { ...draft, ...change } : draft)))
  }

  return (
    <div className="flex flex-col gap-3">
      {unitsError && (
        <p className="text-sm text-destructive" role="alert">
          {unitsError}
        </p>
      )}
      {drafts.length === 0 ? (
        <p className="text-sm text-muted-foreground">Sin subproductos ni residuos resultantes.</p>
      ) : (
        <div className="overflow-x-auto rounded-lg border border-border">
          <Table aria-label="Subproductos y residuos resultantes">
            <TableHeader>
              <TableRow>
                <TableHead>Tipo</TableHead>
                <TableHead>Descripción</TableHead>
                <TableHead>Cantidad</TableHead>
                <TableHead>Unidad</TableHead>
                <TableHead>Destino</TableHead>
                <TableHead>
                  <span className="sr-only">Acciones</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {drafts.map((draft, index) => {
                const row = index + 1
                const rowErrors = errors[index] ?? {}
                const quantity = parseDecimalInput(draft.quantity)
                const quantityInvalid = draft.quantity.trim() !== '' && (quantity === null || quantity <= 0)
                return (
                  <TableRow key={draft.key}>
                    <TableCell className="min-w-44 align-top">
                      <Select items={KIND_ITEMS} value={draft.kind} disabled={disabled} onValueChange={(value) => value && patch(index, { kind: value as TreatmentOutputKind })}>
                        <SelectTrigger aria-label={`Tipo — fila ${row}`} className="w-full">
                          <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                          {KIND_ITEMS.map((item) => (
                            <SelectItem key={item.value} value={item.value}>
                              {item.label}
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                      <FieldError message={rowErrors.kind} />
                    </TableCell>
                    <TableCell className="min-w-52 align-top">
                      <Input
                        aria-label={`Descripción — fila ${row}`}
                        aria-required="true"
                        aria-invalid={Boolean(rowErrors.description)}
                        maxLength={OUTPUT_TEXT_MAX}
                        value={draft.description}
                        disabled={disabled}
                        onChange={(event) => patch(index, { description: event.target.value })}
                      />
                      <FieldError message={rowErrors.description} />
                    </TableCell>
                    <TableCell className="min-w-28 align-top">
                      <Input
                        {...DECIMAL_INPUT_PROPS}
                        aria-label={`Cantidad — fila ${row}`}
                        aria-required="true"
                        aria-invalid={quantityInvalid || Boolean(rowErrors.quantity)}
                        value={draft.quantity}
                        disabled={disabled}
                        onChange={(event) => patch(index, { quantity: event.target.value })}
                      />
                      <FieldError message={rowErrors.quantity ?? (quantityInvalid ? 'Debe ser un número mayor que 0.' : undefined)} />
                    </TableCell>
                    <TableCell className="min-w-44 align-top">
                      <Select
                        items={unitItems}
                        value={draft.measurement_unit_id || null}
                        disabled={disabled}
                        onValueChange={(value) => patch(index, { measurement_unit_id: value ? String(value) : '' })}
                      >
                        <SelectTrigger aria-label={`Unidad — fila ${row}`} aria-invalid={Boolean(rowErrors.measurement_unit_id)} className="w-full">
                          <SelectValue placeholder="Elegir unidad" />
                        </SelectTrigger>
                        <SelectContent>
                          {unitItems.map((item) => (
                            <SelectItem key={item.value} value={item.value}>
                              {item.label}
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                      <FieldError message={rowErrors.measurement_unit_id} />
                    </TableCell>
                    <TableCell className="min-w-52 align-top">
                      <Input
                        aria-label={`Destino — fila ${row}`}
                        aria-required="true"
                        aria-invalid={Boolean(rowErrors.destination)}
                        maxLength={OUTPUT_TEXT_MAX}
                        value={draft.destination}
                        disabled={disabled}
                        onChange={(event) => patch(index, { destination: event.target.value })}
                      />
                      <FieldError message={rowErrors.destination} />
                    </TableCell>
                    <TableCell className="align-top">
                      <Button
                        type="button"
                        size="icon-sm"
                        variant="ghost"
                        aria-label={`Quitar fila ${row}`}
                        disabled={disabled}
                        onClick={() => onChange(drafts.filter((_, position) => position !== index))}
                      >
                        <Trash2Icon aria-hidden="true" />
                      </Button>
                    </TableCell>
                  </TableRow>
                )
              })}
            </TableBody>
          </Table>
        </div>
      )}
      <div>
        <Button type="button" variant="outline" size="sm" disabled={disabled} onClick={() => onChange([...drafts, emptyOutputDraft()])}>
          <PlusIcon aria-hidden="true" />
          Agregar subproducto o residuo resultante
        </Button>
      </div>
      {drafts.some((draft) => !isCompleteOutput(draft)) && <p className="text-xs text-amber-700 dark:text-amber-400">{OUTPUTS_INCOMPLETE_MESSAGE}</p>}
    </div>
  )
}
