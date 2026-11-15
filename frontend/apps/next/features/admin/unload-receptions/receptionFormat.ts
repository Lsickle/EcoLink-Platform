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

/**
 * Revisión de código spec 015 (hallazgo 9): número que escribe el usuario.
 * Acepta la coma decimal de es-CO ("1250,5" y "1.250,5", con punto de miles)
 * y también el punto decimal ("1250.5"). Los valores del backend se leen con
 * `toNumber` (siempre con punto).
 */
export function parseDecimalInput(raw: string | null | undefined): number | null {
  const value = (raw ?? '').trim()
  if (value === '') return null
  // Con coma: la coma es decimal y los puntos son de miles. Sin coma, un texto
  // con forma de miles ("1.250", "12.500.000") se lee como miles (es-CO); el
  // resto ("12.5", "1.25") como punto decimal.
  const normalized = value.includes(',')
    ? value.replace(/\./g, '').replace(',', '.')
    : /^-?\d{1,3}(\.\d{3})+$/.test(value)
      ? value.replace(/\./g, '')
      : value
  if (!/^-?\d+(\.\d+)?$/.test(normalized)) return null
  const parsed = Number(normalized)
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

/**
 * Texto de un número del backend para precargar un campo decimal, con la coma
 * de es-CO y sin separador de miles ("340.000" -> "340", "350.250" -> "350,25").
 * T038b (I1): se lee de vuelta con `parseDecimalInput`.
 */
export function kgInputValue(value: string | number | null | undefined): string {
  const parsed = toNumber(value)
  return parsed === null ? '' : String(parsed).replace('.', ',')
}

/**
 * T038b (I1): Chromium en es-CO/es-419 descarta la coma de un
 * `<input type="number">` ("2,5" -> 25). Los campos de kg, cantidades y
 * porcentajes van en texto con teclado decimal y se leen con `parseDecimalInput`.
 */
export const DECIMAL_INPUT_PROPS = { type: 'text', inputMode: 'decimal', autoComplete: 'off' } as const

export const INVALID_DECIMAL_MESSAGE = 'Escriba un número válido, por ejemplo 1250,5.'

/** Texto no vacío que no es un número (para dar un error distinto de "falta el dato"). */
export function isInvalidDecimalInput(raw: string | null | undefined): boolean {
  return (raw ?? '').trim() !== '' && parseDecimalInput(raw) === null
}
