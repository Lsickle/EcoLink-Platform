'use client'

import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, ForbiddenError, NotFoundError } from 'app/lib/api-client'
import { correctWasteQuantity, listItemQuantityHistory, receivedLotRejectionOf } from 'app/features/admin/receivedLotsApi'
import {
  QUANTITY_STAGES,
  QUANTITY_STAGE_KEY,
  QUANTITY_STAGE_LABEL,
  visibleQuantityStages,
  type CorrectableQuantityStage,
  type CorrectedWasteQuantities,
  type QuantityStage,
} from 'app/features/admin/receivedLotsTypes'
import type { AdminServiceRequestItem } from 'app/features/admin/types'
import { DECIMAL_INPUT_PROPS, TEXTAREA_CLASS, formatKg, kgInputValue, parseDecimalInput } from '../unload-receptions/receptionFormat'
import { QuantityHistoryTable } from './QuantityHistoryTable'

/** data-model: motivo de la corrección ≤ 1000. */
const REASON_MAX = 1000
/** contracts §5: 0–999.999.999,999. */
const VALUE_MAX = 999_999_999.999
const REASON_REQUIRED_MESSAGE = 'Escriba el motivo de la corrección.'

function itemName(item: AdminServiceRequestItem): string {
  return item.waste_name_snapshot || 'Residuo'
}

function errorText(error: unknown, fallback: string): string {
  if (error instanceof ForbiddenError) return error.message || 'No tiene permiso para corregir esta cantidad.'
  if (error instanceof NotFoundError) return 'El residuo no existe o no tiene acceso a él.'
  const rejection = receivedLotRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : fallback
}

/**
 * Valor de una etapa. Clarification 13: en un agrupado (`lot_kind` GROUPED)
 * la tratada queda en null hasta emitir el certificado del generador y se
 * muestra 0.
 */
function stageText(item: AdminServiceRequestItem, stage: QuantityStage): string {
  const quantities = item.quantities ?? {}
  const key = QUANTITY_STAGE_KEY[stage]
  if (!(key in quantities)) return '—'
  const value = quantities[key]
  if (value === null || value === undefined) return stage === 'TREATED' && item.lot_kind === 'GROUPED' ? formatKg(0) : '—'
  return formatKg(value)
}

/**
 * Spec 028 (T021, US7, FR-019–FR-025; contracts §5): resumen de cantidades
 * por etapa de cada residuo de la solicitud, con su historial en un diálogo
 * y la corrección a mano (con motivo) de las etapas de `can_correct`. Solo
 * las claves que manda el backend (cada parte ve lo suyo, SC-005); sin
 * claves visibles no se muestra.
 */
export function ServiceRequestQuantitiesBlock({
  items,
  onItemUpdated,
}: {
  items: AdminServiceRequestItem[]
  onItemUpdated: (itemId: number, updated: CorrectedWasteQuantities) => void
}) {
  const [historyOf, setHistoryOf] = useState<AdminServiceRequestItem | null>(null)
  const [correcting, setCorrecting] = useState<AdminServiceRequestItem | null>(null)
  const [notice, setNotice] = useState<string | null>(null)

  const rows = items.filter((item) => visibleQuantityStages(item.quantities).length > 0)
  if (rows.length === 0) return null
  const stages = QUANTITY_STAGES.filter((stage) => rows.some((item) => visibleQuantityStages(item.quantities).includes(stage)))

  return (
    <Card>
      <CardContent className="flex flex-col gap-3">
        <div className="flex flex-col gap-1 border-b border-border pb-3">
          <h3 className="text-sm font-semibold">Cantidades por etapa</h3>
          <p className="text-xs text-muted-foreground">Kilos de cada residuo a medida que avanza el proceso. Lo que aún no ocurre queda vacío.</p>
        </div>
        {notice && (
          <p role="status" className="rounded-md border border-emerald-600/50 bg-emerald-600/10 p-2 text-sm">
            {notice}
          </p>
        )}
        <div className="overflow-x-auto rounded-lg border border-border">
          <Table aria-label="Cantidades por etapa">
            <TableHeader>
              <TableRow>
                <TableHead>Residuo</TableHead>
                {stages.map((stage) => (
                  <TableHead key={stage} className="text-right">
                    {QUANTITY_STAGE_LABEL[stage]}
                  </TableHead>
                ))}
                <TableHead>Acciones</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((item) => {
                const name = itemName(item)
                return (
                  <TableRow key={item.id}>
                    <TableCell className="min-w-40 text-sm font-medium whitespace-normal">{name}</TableCell>
                    {stages.map((stage) => (
                      <TableCell key={stage} className="text-right text-sm tabular-nums whitespace-nowrap">
                        {stageText(item, stage)}
                      </TableCell>
                    ))}
                    <TableCell>
                      <div className="flex flex-wrap gap-1">
                        <Button
                          type="button"
                          size="sm"
                          variant="link"
                          className="text-blue-700 dark:text-blue-400"
                          aria-label={`Historial de cantidades · ${name}`}
                          onClick={() => setHistoryOf(item)}
                        >
                          Historial
                        </Button>
                        {(item.can_correct ?? []).length > 0 && (
                          <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            aria-label={`Corregir cantidad · ${name}`}
                            onClick={() => {
                              setNotice(null)
                              setCorrecting(item)
                            }}
                          >
                            Corregir
                          </Button>
                        )}
                      </div>
                    </TableCell>
                  </TableRow>
                )
              })}
            </TableBody>
          </Table>
        </div>
      </CardContent>

      <HistoryDialog item={historyOf} onClose={() => setHistoryOf(null)} />
      <CorrectionDialog
        item={correcting}
        onClose={() => setCorrecting(null)}
        onCorrected={(item, stage, updated) => {
          onItemUpdated(item.id, updated)
          setCorrecting(null)
          setNotice(`Cantidad corregida: ${QUANTITY_STAGE_LABEL[stage]} de ${itemName(item)}.`)
        }}
      />
    </Card>
  )
}

function HistoryDialog({ item, onClose }: { item: AdminServiceRequestItem | null; onClose: () => void }) {
  const [entries, setEntries] = useState<Awaited<ReturnType<typeof listItemQuantityHistory>> | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!item) return
    let cancelled = false
    setEntries(null)
    setError(null)
    listItemQuantityHistory(item.id)
      .then((result) => {
        if (!cancelled) setEntries(result)
      })
      .catch((caught) => {
        if (!cancelled) setError(errorText(caught, 'No se pudo cargar el historial.'))
      })
    return () => {
      cancelled = true
    }
  }, [item])

  const title = item ? `Historial de cantidades · ${itemName(item)}` : 'Historial de cantidades'
  return (
    <Dialog open={item !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>Cada cambio con su origen. El nombre de quien lo hizo solo se muestra si es de su organización.</DialogDescription>
        </DialogHeader>
        {error ? (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        ) : entries === null ? (
          <EcoLinkSpinner />
        ) : (
          <QuantityHistoryTable entries={entries} />
        )}
      </DialogContent>
    </Dialog>
  )
}

function CorrectionDialog({
  item,
  onClose,
  onCorrected,
}: {
  item: AdminServiceRequestItem | null
  onClose: () => void
  onCorrected: (item: AdminServiceRequestItem, stage: CorrectableQuantityStage, updated: CorrectedWasteQuantities) => void
}) {
  const id = useId()
  const [stage, setStage] = useState<CorrectableQuantityStage | null>(null)
  const [value, setValue] = useState('')
  const [reason, setReason] = useState('')
  const [fieldErrors, setFieldErrors] = useState<{ stage?: string; value?: string; reason?: string }>({})
  const [error, setError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)

  function currentValue(target: AdminServiceRequestItem, next: CorrectableQuantityStage | null): string {
    if (!next) return ''
    return kgInputValue(target.quantities?.[QUANTITY_STAGE_KEY[next]] ?? null)
  }

  useEffect(() => {
    if (!item) return
    const stages = item.can_correct ?? []
    const initial = stages.length === 1 ? stages[0]! : null
    setStage(initial)
    setValue(currentValue(item, initial))
    setReason('')
    setFieldErrors({})
    setError(null)
  }, [item])

  if (!item) return <Dialog open={false} />

  const target = item
  const name = itemName(target)
  const stageItems = (target.can_correct ?? []).map((code) => ({ value: code, label: QUANTITY_STAGE_LABEL[code] }))

  async function submit() {
    const parsed = parseDecimalInput(value)
    const trimmed = reason.trim()
    const problems: typeof fieldErrors = {}
    if (!stage) problems.stage = 'Elija la etapa que va a corregir.'
    if (parsed === null) problems.value = 'Escriba el nuevo valor en kg, por ejemplo 47,5.'
    else if (parsed < 0 || parsed > VALUE_MAX) problems.value = 'El valor debe estar entre 0 y 999.999.999,999 kg.'
    if (trimmed === '') problems.reason = REASON_REQUIRED_MESSAGE
    setFieldErrors(problems)
    setError(null)
    if (Object.keys(problems).length > 0 || !stage || parsed === null) return
    setIsWorking(true)
    try {
      const updated = await correctWasteQuantity(target.id, { stage, value_kg: parsed, reason: trimmed })
      onCorrected(target, stage, updated)
    } catch (caught) {
      if (caught instanceof ApiValidationError && !receivedLotRejectionOf(caught)) {
        const next = {
          stage: caught.firstError('stage'),
          value: caught.firstError('value_kg'),
          reason: caught.firstError('reason'),
        }
        if (next.stage || next.value || next.reason) setFieldErrors(next)
        else setError(errorText(caught, 'No se pudo corregir la cantidad.'))
      } else {
        setError(errorText(caught, 'No se pudo corregir la cantidad.'))
      }
    } finally {
      setIsWorking(false)
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && !isWorking && onClose()}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{`Corregir cantidad · ${name}`}</DialogTitle>
          <DialogDescription>
            La corrección queda en el historial con su motivo. No cambia los manifiestos firmados ni recalcula una distribución ya hecha.
          </DialogDescription>
        </DialogHeader>
        <div className="flex flex-col gap-3">
          <div className="flex flex-col gap-1.5">
            <Label required>Etapa</Label>
            <Select
              items={stageItems}
              value={stage}
              disabled={isWorking}
              onValueChange={(next) => {
                const chosen = (target.can_correct ?? []).find((code) => code === next) ?? null
                setStage(chosen)
                setValue(currentValue(target, chosen))
                setFieldErrors((previous) => ({ ...previous, stage: undefined }))
              }}
            >
              <SelectTrigger aria-label="Etapa" aria-invalid={Boolean(fieldErrors.stage)} className="w-full">
                <SelectValue placeholder="Elegir etapa" />
              </SelectTrigger>
              <SelectContent>
                {stageItems.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {fieldErrors.stage && <p className="text-xs text-destructive">{fieldErrors.stage}</p>}
          </div>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor={`${id}-value`} required>
              Nuevo valor (kg)
            </Label>
            <Input
              id={`${id}-value`}
              {...DECIMAL_INPUT_PROPS}
              aria-required="true"
              aria-invalid={Boolean(fieldErrors.value)}
              className="w-40 text-right tabular-nums"
              value={value}
              disabled={isWorking}
              onChange={(event) => {
                setValue(event.target.value)
                setFieldErrors((previous) => ({ ...previous, value: undefined }))
              }}
            />
            {fieldErrors.value && <p className="text-xs text-destructive">{fieldErrors.value}</p>}
          </div>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor={`${id}-reason`} required>
              Motivo
            </Label>
            <textarea
              id={`${id}-reason`}
              aria-required="true"
              aria-invalid={Boolean(fieldErrors.reason)}
              aria-describedby={`${id}-reason-help`}
              maxLength={REASON_MAX}
              className={TEXTAREA_CLASS}
              value={reason}
              disabled={isWorking}
              onChange={(event) => {
                setReason(event.target.value)
                setFieldErrors((previous) => ({ ...previous, reason: undefined }))
              }}
            />
            <p id={`${id}-reason-help`} className="text-xs text-muted-foreground">
              No incluya datos personales (nombres, cédulas, teléfonos). Queda registrado y no se puede borrar.
            </p>
            {fieldErrors.reason && <p className="text-xs text-destructive">{fieldErrors.reason}</p>}
          </div>
          {error && (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}
        </div>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={isWorking} onClick={onClose}>
            Cancelar
          </Button>
          <Button type="button" disabled={isWorking} onClick={() => void submit()}>
            {isWorking ? 'Guardando…' : 'Guardar corrección'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
