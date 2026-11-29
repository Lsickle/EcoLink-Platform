'use client'

// Spec 027 (T019; FR-002, FR-005, FR-009, FR-010, FR-013; US2, US4, US5):
// modal de cantidad al ubicar, trasladar o sacar a tratamiento. Pide los kg y,
// según la unidad de cada espacio, los litros que entran (destino en litros) o
// que salen (origen en litros). Muestra el cupo del destino. "Tratar" deja
// elegir un tratamiento nuevo o uno sin finalizar de la misma sede y del mismo
// tratamiento del catálogo (Clarification 19). Con la sede del espacio
// inactiva (Clarification 23) el tratamiento nuevo va a otra sede activa del
// gestor con el tratamiento habilitado (obligatoria) y se puede agregar a uno
// sin finalizar de cualquier sede. Si el destino no viene del arrastre
// (alternativa por botón), se elige de una lista.
import Link from 'next/link'
import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { placeLot, transferPlacement, treatPlacement } from 'app/features/admin/storageInventoryApi'
import type { StoragePlacementItem, TreatParams, UnplacedRow } from 'app/features/admin/storageInventoryTypes'
import { listTreatmentExecutions, treatmentStatusCodeOf } from 'app/features/admin/treatmentExecutionsApi'
import { TREATMENT_EXECUTION_STATUS_LABEL, type TreatmentExecutionRow } from 'app/features/admin/treatmentExecutionsTypes'
import { LINK_CLASS, treatmentExecutionHref } from '../treatments/treatmentFormat'
import { formatQty, inventoryErrorText, lotDetail, lotName, num, parseQuantity, quantityInputValue, unitText } from './inventoryFormat'
import { freeOf, spaceOptionLabel, type SpaceInfo } from './inventoryModel'

export type MovementRequest =
  | { mode: 'place'; row: UnplacedRow; targetSpaceId: number | null }
  | { mode: 'transfer'; item: StoragePlacementItem; fromSpaceId: number; targetSpaceId: number | null }
  | { mode: 'treat'; item: StoragePlacementItem; fromSpaceId: number }

const TITLES = { place: 'Ubicar residuo', transfer: 'Trasladar residuo', treat: 'Sacar a tratamiento' } as const
const SUBMIT = { place: 'Ubicar', transfer: 'Trasladar', treat: 'Tratar' } as const

function Field({ id, label, value, onChange, error, hint }: { id: string; label: string; value: string; onChange: (value: string) => void; error?: string; hint?: string }) {
  return (
    <div className="flex flex-col gap-1.5">
      <Label htmlFor={id} required>
        {label}
      </Label>
      <Input
        id={id}
        value={value}
        inputMode="decimal"
        aria-required="true"
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? `${id}-error` : hint ? `${id}-hint` : undefined}
        onChange={(event) => onChange(event.target.value)}
      />
      {hint && !error && (
        <p id={`${id}-hint`} className="text-xs text-muted-foreground">
          {hint}
        </p>
      )}
      {error && (
        <p id={`${id}-error`} className="text-xs text-destructive">
          {error}
        </p>
      )}
    </div>
  )
}

export function MovementDialog({
  request,
  spaces,
  branchId,
  branchActive = true,
  onClose,
  onDone,
}: {
  request: MovementRequest | null
  spaces: SpaceInfo[]
  branchId: number
  /** Clarification 23: con la sede inactiva el tratamiento va a otra sede activa. */
  branchActive?: boolean
  onClose: () => void
  onDone: (message: React.ReactNode) => void
}) {
  const ids = useId()
  const [targetId, setTargetId] = useState<number | null>(null)
  const [kg, setKg] = useState('')
  const [litersIn, setLitersIn] = useState('')
  const [litersOut, setLitersOut] = useState('')
  const [execution, setExecution] = useState<string>('new')
  const [executions, setExecutions] = useState<TreatmentExecutionRow[]>([])
  const [treatBranchId, setTreatBranchId] = useState<number | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [serverError, setServerError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  const info = (spaceId: number | null) => (spaceId === null ? undefined : spaces.find((entry) => entry.space.id === spaceId))
  const source = request && request.mode !== 'place' ? info(request.fromSpaceId) : undefined
  const target = request && request.mode !== 'treat' ? info(targetId) : undefined
  const lot = request ? (request.mode === 'place' ? request.row.lot : request.item.lot) : null
  const treatmentId = lot?.treatment.id
  const sourceInLiters = source?.space.capacity_unit === 'L'
  const targetInLiters = target?.space.capacity_unit === 'L'

  // Al abrir: destino del arrastre y cantidades precargadas.
  useEffect(() => {
    if (!request) return
    setErrors({})
    setServerError(null)
    setExecution('new')
    setExecutions([])
    setTreatBranchId(null)
    setLitersIn('')
    if (request.mode === 'place') {
      setTargetId(request.targetSpaceId)
      const destination = info(request.targetSpaceId)
      const unplaced = num(request.row.unplaced_kg)
      const fits = destination && destination.space.capacity_unit === 'KG' ? Math.min(unplaced, freeOf(destination.space)) : unplaced
      setKg(fits > 0 ? quantityInputValue(fits) : '')
      setLitersOut('')
    } else {
      setTargetId(request.mode === 'transfer' ? request.targetSpaceId : null)
      setKg(quantityInputValue(request.item.quantity_kg))
      setLitersOut(request.item.quantity_l !== null ? quantityInputValue(request.item.quantity_l) : '')
    }
    // `info` lee `spaces`, que no cambia mientras el modal está abierto.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [request])

  // "Tratar": tratamientos sin finalizar del mismo tratamiento del catálogo; de
  // la sede del espacio, o de cualquier sede del gestor si está inactiva.
  useEffect(() => {
    if (request?.mode !== 'treat' || treatmentId === undefined) return
    let cancelled = false
    Promise.all(
      (['PENDING', 'IN_PROGRESS'] as const).map((status) =>
        listTreatmentExecutions({ status, treatment_id: treatmentId, ...(branchActive ? { branch_id: branchId } : {}) })
      )
    )
      .then((pages) => {
        if (!cancelled) setExecutions(pages.flatMap((page) => page.data))
      })
      .catch(() => {
        if (!cancelled) setExecutions([])
      })
    return () => {
      cancelled = true
    }
  }, [request, branchId, treatmentId, branchActive])


  if (!request) return null
  // Clarification 23: las sedes activas del gestor con el tratamiento habilitado vienen en la estancia.
  const eligibleBranches = request.mode === 'treat' ? (request.item.eligible_branches ?? []).filter((branch) => branch.id !== branchId) : []

  const maxKg = request.mode === 'place' ? num(request.row.unplaced_kg) : num(request.item.quantity_kg)
  // Clarification 26: en Por residuo, el remanente es del propio residuo.
  const maxLabel = request.mode === 'place' ? 'kg por ubicar' : 'kg almacenados en este espacio'
  const storedLiters = request.mode !== 'place' && request.item.quantity_l !== null ? num(request.item.quantity_l) : undefined
  const targetOptions = spaces.filter((entry) => request.mode !== 'transfer' || entry.space.id !== request.fromSpaceId)

  async function submit(event: React.FormEvent) {
    event.preventDefault()
    if (!request) return
    const next: Record<string, string> = {}
    const parsedKg = parseQuantity(kg, maxKg, maxLabel)
    if ('error' in parsedKg) next.kg = parsedKg.error
    if (request.mode !== 'treat' && !target) next.target = 'Elija el espacio de destino.'
    if (request.mode === 'treat' && !branchActive && execution === 'new' && treatBranchId === null) next.treatBranch = 'Elija la sede del tratamiento.'
    let lIn: number | undefined
    let lOut: number | undefined
    if (request.mode !== 'treat' && targetInLiters) {
      if (litersIn.trim() === '') next.litersIn = 'Indique los litros que entran al espacio.'
      else {
        const parsed = parseQuantity(litersIn)
        if ('error' in parsed) next.litersIn = parsed.error
        else lIn = parsed.value
      }
    }
    if (request.mode !== 'place' && sourceInLiters) {
      if (litersOut.trim() === '') next.litersOut = 'Indique los litros que salen del espacio.'
      else {
        const parsed = parseQuantity(litersOut, storedLiters, 'L almacenados en este espacio')
        if ('error' in parsed) next.litersOut = parsed.error
        else lOut = parsed.value
      }
    }
    setErrors(next)
    if (Object.keys(next).length > 0 || 'error' in parsedKg) return
    const quantity = parsedKg.value

    setIsSaving(true)
    setServerError(null)
    try {
      if (request.mode === 'place' && target) {
        await placeLot({ lot_uuid: request.row.lot.uuid, space_id: target.space.id, quantity_kg: quantity, ...(lIn !== undefined ? { quantity_l: lIn } : {}) })
        onDone(`Se ubicaron ${formatQty(quantity)} kg en ${target.space.name}.`)
      } else if (request.mode === 'transfer' && target) {
        await transferPlacement(request.item.placement_uuid, {
          to_space_id: target.space.id,
          quantity_kg: quantity,
          ...(lOut !== undefined ? { quantity_l_out: lOut } : {}),
          ...(lIn !== undefined ? { quantity_l_in: lIn } : {}),
        })
        onDone(`Se trasladaron ${formatQty(quantity)} kg de ${source?.space.name ?? 'el origen'} a ${target.space.name}.`)
      } else if (request.mode === 'treat') {
        const liters = lOut !== undefined ? { quantity_l: lOut } : {}
        let params: TreatParams
        if (execution === 'new') {
          params = { quantity_kg: quantity, ...liters, new: { treatment_id: request.item.lot.treatment.id, ...(branchActive ? {} : { branch_id: treatBranchId as number }) } }
        } else {
          params = { quantity_kg: quantity, ...liters, execution_uuid: execution }
        }
        const result = await treatPlacement(request.item.placement_uuid, params)
        onDone(
          <>
            Salieron {formatQty(quantity)} kg a{' '}
            <Link href={treatmentExecutionHref(result.execution_uuid)} className={LINK_CLASS}>
              {result.execution_code}
            </Link>
            .
          </>
        )
      }
    } catch (err) {
      setServerError(inventoryErrorText(err))
      setIsSaving(false)
      return
    }
    setIsSaving(false)
  }

const treatBranchItems = eligibleBranches.map((branch) => ({ value: String(branch.id), label: branch.name ?? `Sede ${branch.id}` }))
  const targetItems = targetOptions.map((entry) => ({ value: String(entry.space.id), label: spaceOptionLabel(entry) }))
  const fromTo =
    request.mode === 'place'
      ? target
        ? `A ${target.space.name} (${target.floorName} · ${target.areaName})`
        : 'Elija el espacio de destino.'
      : request.mode === 'transfer'
        ? `De ${source?.space.name ?? '—'} a ${target?.space.name ?? '—'}`
        : `Desde ${source?.space.name ?? '—'}`

  return (
    <Dialog open onOpenChange={(open) => !open && !isSaving && onClose()}>
      <DialogContent className="sm:max-w-md">
        <form onSubmit={submit} noValidate className="flex flex-col gap-4">
          <DialogHeader>
            <DialogTitle>{TITLES[request.mode]}</DialogTitle>
            <DialogDescription>
              <span className="block font-medium text-foreground">{lot ? lotName(lot) : ''}</span>
              <span className="block">{lot ? lotDetail(lot) : ''}</span>
              <span className="block">{fromTo}</span>
            </DialogDescription>
          </DialogHeader>

          {request.mode !== 'treat' && request.targetSpaceId === null && (
            <div className="flex flex-col gap-1.5">
              <Label required>Espacio de destino</Label>
              <Select items={targetItems} value={targetId !== null ? String(targetId) : null} onValueChange={(value) => setTargetId(value ? Number(value) : null)}>
                <SelectTrigger aria-label="Espacio de destino" className="w-full">
                  <SelectValue placeholder="Elegir espacio" />
                </SelectTrigger>
                <SelectContent>
                  {targetItems.map((item) => (
                    <SelectItem key={item.value} value={item.value}>
                      {item.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {errors.target && <p className="text-xs text-destructive">{errors.target}</p>}
            </div>
          )}

          {target && (
            <p className="rounded-md bg-muted/50 p-2 text-xs">
              Cupo del destino: {formatQty(freeOf(target.space))} {unitText(target.space.capacity_unit)}
            </p>
          )}

          {request.mode === 'treat' && (
            <fieldset className="flex flex-col gap-1.5">
              <legend className="mb-1 text-sm font-medium">Tratamiento</legend>
              <label className="flex items-center gap-2 text-sm">
                <input type="radio" name={`${ids}-execution`} value="new" checked={execution === 'new'} onChange={() => setExecution('new')} />
                Tratamiento nuevo
              </label>
              {executions.map((row) => {
                const label = `${row.code} · ${TREATMENT_EXECUTION_STATUS_LABEL[treatmentStatusCodeOf(row.status)]}${branchActive ? '' : ` · ${row.branch.name ?? 'sede'}`}${row.started_on ? ` · desde ${row.started_on}` : ''}`
                return (
                  <label key={row.uuid} className="flex items-center gap-2 text-sm">
                    <input type="radio" name={`${ids}-execution`} value={row.uuid} checked={execution === row.uuid} onChange={() => setExecution(row.uuid)} />
                    {label}
                  </label>
                )
              })}
              {branchActive ? (
                <p className="text-xs text-muted-foreground">
                  Solo tratamientos sin finalizar de esta sede y de {lot?.treatment.name ?? 'su tratamiento'}. Para tratar en otra sede use la pantalla de Tratamientos.
                </p>
              ) : (
                <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-xs" role="note">
                  La sede de este espacio está inactiva: el tratamiento se registra en otra sede activa con {lot?.treatment.name ?? 'el tratamiento'} habilitado,
                  o en uno sin finalizar de cualquier sede.
                </p>
              )}
            </fieldset>
          )}

          {request.mode === 'treat' && !branchActive && execution === 'new' && (
            <div className="flex flex-col gap-1.5">
              <Label required>Sede del tratamiento</Label>
              {eligibleBranches.length === 0 ? (
                <p className="text-xs text-muted-foreground">No hay otra sede activa con este tratamiento habilitado: elija un tratamiento sin finalizar.</p>
              ) : (
                <Select items={treatBranchItems} value={treatBranchId !== null ? String(treatBranchId) : null} onValueChange={(value) => setTreatBranchId(value ? Number(value) : null)}>
                  <SelectTrigger aria-label="Sede del tratamiento" className="w-full">
                    <SelectValue placeholder="Elegir sede" />
                  </SelectTrigger>
                  <SelectContent>
                    {treatBranchItems.map((item) => (
                      <SelectItem key={item.value} value={item.value}>
                        {item.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              )}
              {errors.treatBranch && <p className="text-xs text-destructive">{errors.treatBranch}</p>}
            </div>
          )}

          <Field
            id={`${ids}-kg`}
            label="Cantidad (kg)"
            value={kg}
            onChange={setKg}
            error={errors.kg}
            hint={`Máximo ${formatQty(maxKg)} ${maxLabel}.`}
          />
          {request.mode !== 'place' && sourceInLiters && (
            <Field
              id={`${ids}-lout`}
              label="Litros que salen"
              value={litersOut}
              onChange={setLitersOut}
              error={errors.litersOut}
              hint={storedLiters !== undefined ? `Hay ${formatQty(storedLiters)} L. Si salen todos los kg, salen también todos los litros.` : undefined}
            />
          )}
          {request.mode !== 'treat' && targetInLiters && (
            <Field id={`${ids}-lin`} label="Litros que entran" value={litersIn} onChange={setLitersIn} error={errors.litersIn} hint="El destino mide su capacidad en litros." />
          )}

          {serverError && (
            <p className="text-sm text-destructive" role="alert">
              {serverError}
            </p>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" disabled={isSaving} onClick={onClose}>
              Cancelar
            </Button>
            <Button type="submit" disabled={isSaving}>
              {isSaving ? 'Guardando…' : SUBMIT[request.mode]}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
