'use client'

// Spec 027 (T021; FR-011, FR-012a; US6; Clarifications 11 y 22): paso "¿De qué
// espacio sale?" al tratar desde Tratamientos un residuo que tiene cantidad
// almacenada. Precarga lo almacenado de cada espacio (sin pasar de la cantidad
// a tratar) y deja editarlo; lo que no salga de un espacio se toma de lo que
// está por ubicar. Arma la lista plana `storage_sources` del contrato.
import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import type { StorageSourcesRequired, TreatmentStorageReturn, TreatmentStorageSource } from 'app/features/admin/storageInventoryTypes'
import { DECIMAL_INPUT_PROPS, formatKg, kgInputValue, parseDecimalInput, toNumber } from '../unload-receptions/receptionFormat'

export type StoragePlacementSource = StorageSourcesRequired['placements'][number]

export interface StorageSourcesLot {
  lot_uuid: string
  label: string
  /** Cantidad que entra al tratamiento (lo que crece); sin ella no se limita la suma en el cliente. */
  maxKg?: number
  /** `null` mientras se buscan las ubicaciones. */
  placements: StoragePlacementSource[] | null
  /** No se pudieron cargar las ubicaciones (403, 404, red): no se confirma. */
  loadError?: string
}

const LITERS_FORMAT = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 3 })

/** FR-012a: "Regresó al almacenamiento: 200 kg a Bodega A; 50 kg a Por ubicar (no cabía en Tanque)." */
export function storageReturnsText(returns: TreatmentStorageReturn[] | undefined): string {
  if (!returns || returns.length === 0) return ''
  const parts = returns.map((item) =>
    item.to_unplaced ? `${formatKg(item.quantity_kg)} a Por ubicar (no cabía en ${item.space.name})` : `${formatKg(item.quantity_kg)} a ${item.space.name}`
  )
  return `Regresó al almacenamiento: ${parts.join('; ')}.`
}

type Values = Record<string, { kg: string; liters: string }>

/** Precarga: de cada espacio lo almacenado, en orden, hasta completar la cantidad a tratar. */
function initialValues(lots: StorageSourcesLot[]): Values {
  const values: Values = {}
  for (const lot of lots) {
    let remaining = lot.maxKg ?? Number.POSITIVE_INFINITY
    for (const placement of lot.placements ?? []) {
      const stored = toNumber(placement.quantity_kg) ?? 0
      const take = Math.max(0, Math.min(stored, remaining))
      remaining -= take
      const all = take > 0 && Math.abs(take - stored) < 1e-9
      values[placement.placement_uuid] = {
        kg: kgInputValue(Math.round(take * 1000) / 1000),
        liters: all && placement.quantity_l !== null ? kgInputValue(placement.quantity_l) : '',
      }
    }
  }
  return values
}

export function StorageSourcesDialog({
  lots,
  isWorking,
  error,
  onCancel,
  onConfirm,
}: {
  lots: StorageSourcesLot[] | null
  isWorking: boolean
  error: string | null
  onCancel: () => void
  onConfirm: (sources: TreatmentStorageSource[]) => void
}) {
  const ids = useId()
  const [values, setValues] = useState<Values>({})
  const [errors, setErrors] = useState<Record<string, string>>({})

  // Se precarga cuando llegan (o cambian) las ubicaciones.
  const loadedKey = (lots ?? []).map((lot) => `${lot.lot_uuid}:${lot.placements === null ? 'x' : lot.placements.map((p) => p.placement_uuid).join(',')}`).join('|')
  // Al cerrar se olvida lo escrito: al reabrir gana la precarga nueva. Mientras
  // está abierto, lo que el usuario escribió se conserva cuando llegan las
  // ubicaciones de otro residuo.
  const isOpen = lots !== null
  useEffect(() => {
    if (!isOpen) {
      setValues({})
      setErrors({})
      return
    }
    if (lots) {
      const fresh = initialValues(lots)
      setValues((previous) => ({ ...fresh, ...Object.fromEntries(Object.entries(previous).filter(([key]) => key in fresh)) }))
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [loadedKey, isOpen])

  if (!lots) return null

  function set(uuid: string, patch: Partial<{ kg: string; liters: string }>) {
    setValues((previous) => ({ ...previous, [uuid]: { kg: previous[uuid]?.kg ?? '', liters: previous[uuid]?.liters ?? '', ...patch } }))
  }

  function confirm() {
    if (!lots) return
    const next: Record<string, string> = {}
    const sources: TreatmentStorageSource[] = []
    for (const lot of lots) {
      let sum = 0
      for (const placement of lot.placements ?? []) {
        const value = values[placement.placement_uuid] ?? { kg: '', liters: '' }
        const raw = value.kg.trim()
        if (raw === '') continue
        const kg = parseDecimalInput(raw)
        if (kg === null || kg < 0) {
          next[placement.placement_uuid] = 'Escriba un número válido, por ejemplo 1250,5.'
          continue
        }
        if (kg === 0) continue
        const stored = toNumber(placement.quantity_kg) ?? 0
        if (kg > stored + 1e-9) {
          next[placement.placement_uuid] = `Supera lo almacenado en ${placement.space.name} (${formatKg(stored)}).`
          continue
        }
        sum += kg
        const source: TreatmentStorageSource = { placement_uuid: placement.placement_uuid, quantity_kg: kg }
        if (placement.quantity_l !== null) {
          const liters = parseDecimalInput(value.liters)
          if (liters === null || liters <= 0) {
            next[`${placement.placement_uuid}-l`] = `Indique los litros que salen de ${placement.space.name}.`
            continue
          }
          if (liters > (toNumber(placement.quantity_l) ?? 0) + 1e-9) {
            next[`${placement.placement_uuid}-l`] = `Supera los litros almacenados en ${placement.space.name} (${LITERS_FORMAT.format(toNumber(placement.quantity_l) ?? 0)} L).`
            continue
          }
          source.quantity_l = liters
        }
        sources.push(source)
      }
      if (lot.maxKg !== undefined && sum > lot.maxKg + 1e-9) {
        next[lot.lot_uuid] = `Lo que sale de los espacios (${formatKg(sum)}) supera la cantidad a tratar (${formatKg(lot.maxKg)}).`
      }
    }
    setErrors(next)
    if (Object.keys(next).length === 0) onConfirm(sources)
  }

  const loading = lots.some((lot) => lot.placements === null)
  const failed = lots.some((lot) => lot.loadError)

  return (
    <Dialog open onOpenChange={(open) => !open && !isWorking && onCancel()}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>¿De qué espacio sale?</DialogTitle>
          <DialogDescription>
            Estos residuos tienen cantidad almacenada. Indique cuánto sale de cada espacio. Lo que no salga de un espacio se toma de lo que está por ubicar.
          </DialogDescription>
        </DialogHeader>
        <div className="flex max-h-[60vh] flex-col gap-4 overflow-auto">
          {lots.map((lot) => (
            <section key={lot.lot_uuid} aria-label={lot.label} className="flex flex-col gap-2 rounded-lg border border-border p-2">
              <h3 className="text-sm font-medium">
                {lot.label}
                {lot.maxKg !== undefined && <span className="font-normal text-muted-foreground"> · a tratar {formatKg(lot.maxKg)}</span>}
              </h3>
              {lot.loadError && (
                <p className="text-xs text-destructive" role="alert">
                  {lot.loadError}
                </p>
              )}
              {!lot.loadError && lot.placements === null && <p className="text-xs text-muted-foreground">Buscando ubicaciones…</p>}
              {!lot.loadError && lot.placements?.length === 0 && (
                <p className="text-xs text-muted-foreground">No se encontraron ubicaciones: todo sale de lo que está por ubicar.</p>
              )}
              {lot.placements?.map((placement) => {
                const value = values[placement.placement_uuid] ?? { kg: '', liters: '' }
                const kgId = `${ids}-${placement.placement_uuid}-kg`
                const lId = `${ids}-${placement.placement_uuid}-l`
                const kgError = errors[placement.placement_uuid]
                const lError = errors[`${placement.placement_uuid}-l`]
                return (
                  <div key={placement.placement_uuid} className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <div className="flex flex-col gap-1">
                      <Label htmlFor={kgId}>Sale de {placement.space.name} (kg)</Label>
                      <Input
                        id={kgId}
                        {...DECIMAL_INPUT_PROPS}
                        value={value.kg}
                        aria-invalid={kgError ? true : undefined}
                        aria-describedby={`${kgId}-hint`}
                        onChange={(event) => set(placement.placement_uuid, { kg: event.target.value })}
                      />
                      <p id={`${kgId}-hint`} className={`text-xs ${kgError ? 'text-destructive' : 'text-muted-foreground'}`}>
                        {kgError ?? `Hay ${formatKg(placement.quantity_kg)}${placement.quantity_l !== null ? ` · ${LITERS_FORMAT.format(toNumber(placement.quantity_l) ?? 0)} L` : ''}.`}
                      </p>
                    </div>
                    {placement.quantity_l !== null && (
                      <div className="flex flex-col gap-1">
                        <Label htmlFor={lId}>Litros que salen de {placement.space.name}</Label>
                        <Input
                          id={lId}
                          {...DECIMAL_INPUT_PROPS}
                          value={value.liters}
                          aria-invalid={lError ? true : undefined}
                          aria-describedby={lError ? `${lId}-error` : undefined}
                          onChange={(event) => set(placement.placement_uuid, { liters: event.target.value })}
                        />
                        {lError && (
                          <p id={`${lId}-error`} className="text-xs text-destructive">
                            {lError}
                          </p>
                        )}
                      </div>
                    )}
                  </div>
                )
              })}
              {errors[lot.lot_uuid] && <p className="text-xs text-destructive">{errors[lot.lot_uuid]}</p>}
            </section>
          ))}
        </div>
        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}
        <DialogFooter>
          <Button type="button" variant="outline" disabled={isWorking} onClick={onCancel}>
            Cancelar
          </Button>
          <Button type="button" disabled={isWorking || loading || failed} onClick={confirm}>
            {isWorking ? 'Guardando…' : 'Confirmar'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
