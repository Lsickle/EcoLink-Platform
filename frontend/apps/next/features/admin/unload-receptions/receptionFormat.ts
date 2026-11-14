// Spec 015 (T031–T035): formato compartido de la recepción por totales, la
// pantalla de la planta y el manifiesto de descargue de recorrido. La UI no
// muestra códigos internos (OPEN/DECLARED/…, PLATFORM/EXTERNAL): solo etiquetas.
import type {
  ReceptionMissingStep,
  UnloadReceptionMode,
  UnloadReceptionStatus,
} from 'app/features/admin/api'

const KG_FORMATTER = new Intl.NumberFormat('es-CO', { minimumFractionDigits: 0, maximumFractionDigits: 3 })
const PERCENT_FORMATTER = new Intl.NumberFormat('es-CO', { minimumFractionDigits: 0, maximumFractionDigits: 2 })

export function toNumber(value: string | number | null | undefined): number | null {
  if (value === null || value === undefined || value === '') return null
  const parsed = typeof value === 'number' ? value : Number(value)
  return Number.isFinite(parsed) ? parsed : null
}

/** "340 kg", "1.234,5 kg"; sin valor, "—". */
export function formatKg(value: string | number | null | undefined): string {
  const parsed = toNumber(value)
  return parsed === null ? '—' : `${KG_FORMATTER.format(parsed)} kg`
}

/** Diferencia con signo: "+3,2 kg" / "−1 kg" / "0 kg". */
export function formatSignedKg(value: string | number | null | undefined): string {
  const parsed = toNumber(value)
  if (parsed === null) return '—'
  if (parsed === 0) return '0 kg'
  return `${parsed > 0 ? '+' : '−'}${KG_FORMATTER.format(Math.abs(parsed))} kg`
}

export function formatPercent(value: string | number | null | undefined, signed = false): string {
  const parsed = toNumber(value)
  if (parsed === null) return '—'
  if (!signed || parsed === 0) return `${PERCENT_FORMATTER.format(parsed)} %`
  return `${parsed > 0 ? '+' : '−'}${PERCENT_FORMATTER.format(Math.abs(parsed))} %`
}

export const RECEPTION_STATUS_LABEL: Record<UnloadReceptionStatus, string> = {
  OPEN: 'Por declarar',
  DECLARED: 'Declarado',
  WEIGHED: 'Pesado, por firmar',
  CLOSED: 'Cerrado',
}

export const RECEPTION_STATUS_BADGE: Record<UnloadReceptionStatus, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  OPEN: 'outline',
  DECLARED: 'secondary',
  WEIGHED: 'secondary',
  CLOSED: 'default',
}

export function receptionStatusLabel(status: string | null | undefined): string {
  return (status && RECEPTION_STATUS_LABEL[status as UnloadReceptionStatus]) || 'Sin recepción'
}

export const RECEPTION_MODE_LABEL: Record<UnloadReceptionMode, string> = {
  PLATFORM: 'Planta que opera en EcoLink',
  EXTERNAL: 'Gestor externo',
}

/** Contracts §1 "Salida del punto": `missing` de `RECEPTION_NOT_CLOSED`. */
export const RECEPTION_MISSING_LABEL: Record<ReceptionMissingStep, string> = {
  DECLARATION: 'declarar lo que se descarga en este punto',
  PLANT_WEIGHT: 'que la planta registre el peso recibido',
  SIGNATURES: 'las firmas del manifiesto de descargue (planta y transportador)',
  RECEIPT: 'registrar lo descargado y subir el comprobante del gestor',
}

/** Lo que falta para poder registrar la salida, según el estado y el modo. */
export function receptionMissingStep(status: UnloadReceptionStatus | null, mode: UnloadReceptionMode): ReceptionMissingStep | null {
  if (status === 'CLOSED') return null
  if (status === null || status === 'OPEN') return 'DECLARATION'
  if (mode === 'EXTERNAL') return 'RECEIPT'
  return status === 'DECLARED' ? 'PLANT_WEIGHT' : 'SIGNATURES'
}

export const STILL_ON_BOARD_REASON_LABEL: Record<string, string> = {
  OTHER_PLANT: 'Va a otro descargue del recorrido',
  REMAINDER: 'Remanente de un descargue parcial, sin otro descargue de esta receptora',
}

export const DECLARED_BY_CARRIER_LABEL = 'Peso declarado por el transportador con el comprobante del gestor'

/** "Incineración · Veolia". */
export function groupTitle(group: { treatment: { name: string | null }; gestor: { name?: string | null; legal_name?: string | null } }): string {
  return `${group.treatment.name ?? 'Tratamiento sin nombre'} · ${group.gestor.name ?? group.gestor.legal_name ?? 'Gestor sin nombre'}`
}

/** "12 residuos de 7 generadores". */
export function groupCounts(group: { waste_count: number; generator_count: number }): string {
  const wastes = `${group.waste_count} ${group.waste_count === 1 ? 'residuo' : 'residuos'}`
  const generators = `${group.generator_count} ${group.generator_count === 1 ? 'generador' : 'generadores'}`
  return `${wastes} de ${generators}`
}

export const RECEIPT_ACCEPT = 'application/pdf,image/jpeg,image/png,image/webp'
export const RECEIPT_MAX_FILES = 5
export const RECEIPT_MAX_BYTES = 10 * 1024 * 1024

/** Validación previa del comprobante (el servidor revalida tipo y tamaño). */
export function receiptFileError(file: File): string | null {
  const okType = file.type === 'application/pdf' || file.type.startsWith('image/')
  if (!okType) return 'El comprobante debe ser un PDF o una imagen (JPG, PNG o WebP).'
  if (file.size > RECEIPT_MAX_BYTES) return 'El comprobante supera el tamaño máximo de 10 MB.'
  return null
}

export const TEXTAREA_CLASS =
  'min-h-20 w-full rounded-lg border border-input bg-transparent px-2.5 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50 aria-invalid:border-destructive'

/** Texto de un número de kg para un `<input type="number">` ("340.000" -> "340"). */
export function kgInputValue(value: string | number | null | undefined): string {
  const parsed = toNumber(value)
  return parsed === null ? '' : String(parsed)
}
