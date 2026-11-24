// Spec 020 (T019, FR-005, FR-007, FR-009): aritmética de la matriz de
// distribución. Todo en GRAMOS ENTEROS para que la suma de un grupo cuadre
// "al gramo" igual que en el backend (0,1 + 0,2 = 0,3 sin errores de float).
import type { WeightDistributionDetail } from 'app/features/admin/weightDistributionTypes'
import { kgInputValue, parseDecimalInput } from '../unload-receptions/receptionFormat'

export type MatrixValues = Record<string, string>

export type ParsedCell =
  | { kind: 'empty' }
  | { kind: 'invalid' }
  | { kind: 'negative' }
  | { kind: 'too_many_decimals' }
  | { kind: 'ok'; grams: number }

export const CELL_ERROR_MESSAGE: Record<Exclude<ParsedCell['kind'], 'ok' | 'empty'>, string> = {
  invalid: 'Escriba un número válido, por ejemplo 1250,5.',
  negative: 'No puede ser negativo.',
  too_many_decimals: 'Máximo 3 decimales.',
}

/** Texto del usuario (coma decimal es-CO) -> gramos enteros. FR-007. */
export function parseCellGrams(raw: string | null | undefined): ParsedCell {
  if ((raw ?? '').trim() === '') return { kind: 'empty' }
  const value = parseDecimalInput(raw)
  if (value === null) return { kind: 'invalid' }
  if (value < 0) return { kind: 'negative' }
  // `String()` da la representación más corta que vuelve al mismo número, así
  // que sus decimales son los que escribió el usuario. Notación exponencial:
  // `e-` es un valor diminuto (demasiados decimales), `e+` uno absurdo.
  const text = String(value)
  if (text.includes('e-')) return { kind: 'too_many_decimals' }
  if (text.includes('e+')) return { kind: 'invalid' }
  if ((text.split('.')[1]?.length ?? 0) > 3) return { kind: 'too_many_decimals' }
  return { kind: 'ok', grams: Math.round(value * 1000) }
}

/** Mensaje de error de la celda, o `null`. Vacía no es error (FR-008: borrador). */
export function cellErrorMessage(raw: string | null | undefined): string | null {
  const parsed = parseCellGrams(raw)
  return parsed.kind === 'ok' || parsed.kind === 'empty' ? null : CELL_ERROR_MESSAGE[parsed.kind]
}

/** kg del backend ("500.000") -> gramos. */
export function apiKgToGrams(value: string | null | undefined): number {
  const parsed = Number(value ?? 0)
  return Number.isFinite(parsed) ? Math.round(parsed * 1000) : 0
}

/** Gramos -> "120.500" (punto y 3 decimales, como los serializa el backend). */
export function gramsToApiKg(grams: number): string {
  const sign = grams < 0 ? '-' : ''
  const abs = Math.abs(grams)
  return `${sign}${Math.floor(abs / 1000)}.${String(abs % 1000).padStart(3, '0')}`
}

/** Valores iniciales de los campos: `quantity_kg` del servidor con coma. */
export function initialMatrixValues(distribution: Pick<WeightDistributionDetail, 'cells'>): MatrixValues {
  const values: MatrixValues = {}
  for (const [key, cell] of Object.entries(distribution.cells)) values[key] = kgInputValue(cell.quantity_kg)
  return values
}

export type MatrixGroupSummary = {
  id: number
  baseGrams: number
  sumGrams: number
  /** suma − base (negativo = falta, positivo = sobra), como `difference_kg`. */
  differenceGrams: number
  emptyCount: number
  errorCount: number
  balanced: boolean
}

export type MatrixSummary = {
  groups: MatrixGroupSummary[]
  /** Todos los grupos suman su base al gramo (FR-009). */
  allBalanced: boolean
  hasErrors: boolean
  hasEmpty: boolean
}

/** Suma en vivo por grupo. Las celdas vacías o con error cuentan 0 en la suma. */
export function distributionMatrixSummary(
  distribution: Pick<WeightDistributionDetail, 'groups' | 'cells'>,
  values: MatrixValues
): MatrixSummary {
  const byGroup = new Map<number, MatrixGroupSummary>()
  for (const group of distribution.groups) {
    byGroup.set(group.id, { id: group.id, baseGrams: apiKgToGrams(group.base_kg), sumGrams: 0, differenceGrams: 0, emptyCount: 0, errorCount: 0, balanced: false })
  }
  for (const key of Object.keys(distribution.cells)) {
    const summary = byGroup.get(Number(key.split(':')[0]))
    if (!summary) continue
    const parsed = parseCellGrams(values[key])
    if (parsed.kind === 'ok') summary.sumGrams += parsed.grams
    else if (parsed.kind === 'empty') summary.emptyCount += 1
    else summary.errorCount += 1
  }
  const groups = Array.from(byGroup.values()).map((summary) => {
    const differenceGrams = summary.sumGrams - summary.baseGrams
    return { ...summary, differenceGrams, balanced: differenceGrams === 0 }
  })
  return {
    groups,
    allBalanced: groups.every((group) => group.balanced),
    hasErrors: groups.some((group) => group.errorCount > 0),
    hasEmpty: groups.some((group) => group.emptyCount > 0),
  }
}

/**
 * Cuerpo `cells` del PUT (contracts §3): todas las celdas habilitadas, en kg
 * con punto y 3 decimales; vacías en `null`. Las inválidas también van en
 * `null`: la pantalla no debe enviar mientras `summary.hasErrors`.
 */
export function matrixCellPayload(
  distribution: Pick<WeightDistributionDetail, 'cells'>,
  values: MatrixValues
): Record<string, string | null> {
  const payload: Record<string, string | null> = {}
  for (const key of Object.keys(distribution.cells)) {
    const parsed = parseCellGrams(values[key])
    payload[key] = parsed.kind === 'ok' ? gramsToApiKg(parsed.grams) : null
  }
  return payload
}
