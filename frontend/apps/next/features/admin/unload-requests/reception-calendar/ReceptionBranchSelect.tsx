import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { ReceptionBranchOption } from './useReceptionCalendarState'

function optionLabel(branch: ReceptionBranchOption): string {
  return branch.isOwn ? branch.name : `${branch.name} (solo lectura)`
}

export interface ReceptionBranchSelectProps {
  branches: ReceptionBranchOption[]
  value: number | null
  onChange: (branchId: number) => void
  /** Mientras llegan las sedes: "Cargando sedes…" en vez de "Sin sedes disponibles". */
  isLoading?: boolean
}

/**
 * Selector de sede del Calendario de Recepciones (spec 010, FR-007). Es un
 * filtro de la vista, no un campo de formulario: no lleva marca de
 * obligatorio. Las sedes de otra organización (lado que pide) se marcan
 * "solo lectura" (decisión 6).
 */
export function ReceptionBranchSelect({ branches, value, onChange, isLoading = false }: ReceptionBranchSelectProps) {
  const placeholder = isLoading
    ? 'Cargando sedes…'
    : branches.length === 0
      ? 'Sin sedes disponibles'
      : 'Selecciona una sede'
  return (
    <div className="flex flex-col gap-1.5 sm:w-72">
      <Label htmlFor="receptionCalendarBranch">Sede receptora</Label>
      <Select
        items={branches.map((branch) => ({ value: String(branch.id), label: optionLabel(branch) }))}
        value={value !== null ? String(value) : null}
        onValueChange={(next) => next && onChange(Number(next))}
        disabled={isLoading || branches.length === 0}
      >
        <SelectTrigger id="receptionCalendarBranch" aria-label="Sede receptora" className="w-full">
          <SelectValue placeholder={placeholder} />
        </SelectTrigger>
        <SelectContent>
          {branches.map((branch) => (
            <SelectItem key={branch.id} value={String(branch.id)}>
              {optionLabel(branch)}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </div>
  )
}
