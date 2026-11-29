// Spec 027 (T018–T020): formato y mensajes del inventario de almacenamiento.
// Cantidades en formato colombiano (punto de miles, coma decimal), como la
// capacidad de la spec 026.
import { ForbiddenError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import { storageInventoryRejectionOf } from 'app/features/admin/storageInventoryApi'
import type { StorageLevel, StorageLot } from 'app/features/admin/storageInventoryTypes'
import type { CapacityUnit } from 'app/features/admin/storageLayoutTypes'

/** Tope del servidor por movimiento (contracts "Detalles": máx. 999.999.999). */
export const QUANTITY_MAX = 999_999_999

const qtyFormat = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 3 })
const pctFormat = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 2 })

export function num(value: string | number | null | undefined): number {
  const parsed = typeof value === 'number' ? value : Number(value ?? 0)
  return Number.isFinite(parsed) ? parsed : 0
}

export function formatQty(value: string | number | null | undefined): string {
  return qtyFormat.format(num(value))
}

export function formatPercent(value: string | number): string {
  return `${pctFormat.format(num(value))} %`
}

export function unitText(unit: CapacityUnit): string {
  return unit === 'L' ? 'L' : 'kg'
}

/** Valor inicial de un campo de cantidad, en el mismo formato en que se escribe. */
export function quantityInputValue(value: string | number): string {
  return formatQty(value)
}

const QUANTITY_PATTERN = /^(\d{1,3}(\.\d{3})+|\d+)(,\d{1,3})?$/
const QUANTITY_FORMAT_ERROR = 'Escribe la cantidad con punto de miles y coma decimal (p. ej. 1.245 o 300,5), con hasta 3 decimales.'

/** Cantidad > 0 con hasta 3 decimales; `max` con su descripción ("kg por ubicar"). */
export function parseQuantity(raw: string, max?: number, maxLabel = 'kg'): { value: number } | { error: string } {
  const text = raw.trim()
  if (text === '' || /^[0.,]+$/.test(text)) return { error: 'La cantidad debe ser mayor que 0.' }
  if (!QUANTITY_PATTERN.test(text)) return { error: QUANTITY_FORMAT_ERROR }
  const value = Number(text.replace(/\./g, '').replace(',', '.'))
  if (!(value > 0)) return { error: 'La cantidad debe ser mayor que 0.' }
  if (value > QUANTITY_MAX) return { error: `La cantidad no puede pasar de ${formatQty(QUANTITY_MAX)}.` }
  if (max !== undefined && value > max + 1e-9) return { error: `Como máximo ${formatQty(max)} ${maxLabel}.` }
  return { value }
}

export const LEVEL_LABEL: Record<StorageLevel, string> = { GREEN: 'normal', YELLOW: 'alerta amarilla', RED: 'alerta roja' }

/** FR-006: relleno del espacio en el plano según su nivel. */
export const LEVEL_FILL: Record<StorageLevel, string> = {
  GREEN: 'fill-emerald-100 dark:fill-emerald-950',
  YELLOW: 'fill-amber-200 dark:fill-amber-900',
  RED: 'fill-red-200 dark:fill-red-950',
}

export const LEVEL_BADGE: Record<StorageLevel, string> = {
  GREEN: 'bg-emerald-600',
  YELLOW: 'bg-amber-500',
  RED: 'bg-red-600',
}

/** Spec 028: el nombre del agrupado o del residuo. */
export function lotName(lot: StorageLot): string {
  return lot.name ?? lot.waste?.name ?? 'Residuo recibido'
}

/** Agrupado: cuántos generadores y residuos; por residuo: generador, solicitud y código. */
export function lotDetail(lot: StorageLot): string {
  if (lot.kind === 'GROUPED') {
    const generators = lot.generators_count ?? 0
    const wastes = lot.wastes_count ?? 0
    return `Agrupado · ${generators} ${generators === 1 ? 'generador' : 'generadores'} · ${wastes} ${wastes === 1 ? 'residuo' : 'residuos'}`
  }
  return [lot.generator?.name, lot.service_request?.code, lot.waste?.code].filter(Boolean).join(' · ')
}

export const PERSONAL_DATA_HINT = 'No incluya datos personales.'

/** Clarification 25: marca de lo ubicado de más (una conciliación bajó el tope); `null` si no hay. */
export function overPlacedText(lot: Pick<StorageLot, 'over_placed_kg'>): string | null {
  return num(lot.over_placed_kg) > 0 ? `Ubicado de más: ${formatQty(lot.over_placed_kg)} kg — ajústelo con una merma.` : null
}

/** Marca visible de lo ubicado de más. */
export const OVER_PLACED_CLASS = 'rounded border border-amber-500/60 bg-amber-500/10 px-1.5 py-0.5 text-xs text-amber-800 dark:text-amber-300'

/** Spec 027: la búsqueda tiene su propio límite (30 por minuto). */
export function searchErrorText(error: unknown): string {
  if (error instanceof RateLimitError) return `Demasiadas búsquedas seguidas: espere ${error.retryAfterSeconds} segundos e inténtelo de nuevo.`
  return inventoryErrorText(error, 'No se pudo buscar.')
}

/** Mensaje de un rechazo del inventario o de Tratamientos (contracts §2–§3). */
export function inventoryErrorText(error: unknown, fallback = 'No se pudo registrar el movimiento.'): string {
  if (error instanceof RateLimitError) return `Demasiados movimientos seguidos: espere ${error.retryAfterSeconds} segundos e inténtelo de nuevo.`
  if (error instanceof ForbiddenError) return 'No tiene permiso para mover residuos en este almacenamiento.'
  if (error instanceof NotFoundError) return 'El espacio, el residuo o el tratamiento ya no existe o no tiene acceso a él.'
  const rejection = storageInventoryRejectionOf(error)
  if (rejection) {
    switch (rejection.code) {
      case 'CAPACITY_EXCEEDED':
        if (rejection.free !== undefined) return `El espacio no tiene cupo suficiente: quedan ${formatQty(rejection.free)} ${unitText(rejection.unit ?? 'KG')}.`
        break
      case 'UNPLACED_EXCEEDED':
        if (rejection.unplaced_kg !== undefined) return `Solo quedan ${formatQty(rejection.unplaced_kg)} kg por ubicar.`
        if (rejection.excess_kg !== undefined) return `Lo que se trata sin salir de un espacio supera lo que está por ubicar en ${formatQty(rejection.excess_kg)} kg.`
        break
      case 'QUANTITY_EXCEEDS_STORED':
        if (rejection.stored_l !== undefined) return `En este espacio solo hay ${formatQty(rejection.stored_l)} L de ese residuo.`
        if (rejection.stored_kg !== undefined) return `En este espacio solo hay ${formatQty(rejection.stored_kg)} kg de ese residuo.`
        break
      case 'WRONG_BRANCH':
        return 'El destino es de otra sede: el almacenamiento y el tratamiento deben ser de la misma sede.'
      case 'BRANCH_INACTIVE':
        return 'La sede está inactiva: solo se permiten salidas (tratar, entregar o registrar merma).'
      case 'SAME_SPACE':
        return 'El origen y el destino son el mismo espacio.'
      case 'LITERS_REQUIRED':
        return 'Indique los litros: el espacio mide su capacidad en litros.'
      case 'QUANTITY_EXCEEDS_BALANCE':
        if (rejection.available_kg !== undefined) return `El residuo admite como máximo ${formatQty(rejection.available_kg)} kg en ese tratamiento.`
        break
      case 'EXECUTION_CHANGED':
        return 'El tratamiento cambió mientras tanto. Elija de nuevo.'
    }
    return rejection.message
  }
  return error instanceof Error && error.message ? error.message : fallback
}
