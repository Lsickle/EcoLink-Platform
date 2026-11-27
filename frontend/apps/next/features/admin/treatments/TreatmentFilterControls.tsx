'use client'

import { Label } from '@/components/ui/label'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { TreatmentRef } from 'app/features/admin/treatmentExecutionsTypes'

export const ALL = 'all'

export type FilterOption = { value: string; label: string }

/** Opciones de `meta.filters` (+ la elegida por URL aunque no venga), con "Todas/Todos" primero. */
export function filterItems(options: TreatmentRef[], allLabel: string, selected?: number): FilterOption[] {
  const items = options.map((option) => ({ value: String(option.id), label: option.name ?? `#${option.id}` }))
  if (selected !== undefined && !items.some((item) => item.value === String(selected))) {
    items.push({ value: String(selected), label: `#${selected}` })
  }
  return [{ value: ALL, label: allLabel }, ...items]
}

/** Acumula opciones nuevas sin perder las ya vistas (elegir una no esconde las demás). */
export function mergeOptions(previous: TreatmentRef[], incoming: TreatmentRef[] | undefined): TreatmentRef[] {
  const missing = (incoming ?? []).filter((option) => !previous.some((known) => known.id === option.id))
  return missing.length > 0 ? [...previous, ...missing].sort((a, b) => (a.name ?? '').localeCompare(b.name ?? '', 'es')) : previous
}

export function FilterSelect({ label, items, value, onChange }: { label: string; items: FilterOption[]; value: string; onChange: (value: string) => void }) {
  return (
    <div className="flex min-w-0 flex-col gap-1.5">
      <Label>{label}</Label>
      <Select items={items} value={value} onValueChange={(selected) => onChange(selected ? String(selected) : ALL)}>
        <SelectTrigger aria-label={label} className="w-full">
          <SelectValue placeholder={items[0]?.label} />
        </SelectTrigger>
        <SelectContent>
          {items.map((item) => (
            <SelectItem key={item.value} value={item.value}>
              {item.label}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </div>
  )
}

export function DateFilter({
  id,
  label,
  value,
  min,
  max,
  onChange,
}: {
  id: string
  label: string
  value: string | undefined
  min?: string
  max?: string
  onChange: (value: string | undefined) => void
}) {
  return (
    <div className="flex min-w-0 flex-col gap-1.5">
      <Label htmlFor={id}>{label}</Label>
      <Input id={id} type="date" value={value ?? ''} min={min} max={max} onChange={(event) => onChange(event.target.value || undefined)} />
    </div>
  )
}

export function idOrUndefined(value: string): number | undefined {
  return value === ALL ? undefined : Number(value)
}
