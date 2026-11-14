// Spec 012: formato compartido del planificador. La UI nunca muestra códigos
// internos de estado (BOR/CONF/..., PENDING/COLLECTED/...): solo etiquetas.

const QUANTITY_FORMATTER = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 3 })
const KM_FORMATTER = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 2 })
const TIME_FORMATTER = new Intl.DateTimeFormat('es-CO', {
  hour: '2-digit',
  minute: '2-digit',
  hour12: false,
  timeZone: 'America/Bogota',
})
const DATE_TIME_FORMATTER = new Intl.DateTimeFormat('es-CO', {
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
  hour12: false,
  timeZone: 'America/Bogota',
})

export function formatQuantity(value: number | null | undefined): string {
  return value === null || value === undefined ? '—' : QUANTITY_FORMATTER.format(value)
}

export function formatKm(value: number | null | undefined): string {
  return value === null || value === undefined ? '—' : `${KM_FORMATTER.format(value)} km`
}

/** Hora en Bogotá (zona del negocio, research: `date` en America/Bogota). */
export function formatTime(value: string | null | undefined): string {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : TIME_FORMATTER.format(date)
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : DATE_TIME_FORMATTER.format(date)
}

// Spec 014 (T061b, M4, FR-027): los campos `datetime-local`/`time` del
// recorrido se leen y escriben en hora de Bogotá, no en la del navegador.
// Colombia no tiene horario de verano: UTC-5 fijo todo el año.
const BOGOTA_OFFSET = '-05:00'
const BOGOTA_PARTS_FORMATTER = new Intl.DateTimeFormat('en-CA', {
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
  hour: '2-digit',
  minute: '2-digit',
  hourCycle: 'h23',
  timeZone: 'America/Bogota',
})

/** ISO del servidor -> "2026-11-13T19:00" (valor de `datetime-local`) en Bogotá. */
export function isoToBogotaLocal(value: string | null | undefined): string {
  if (!value) return ''
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return ''
  const parts = Object.fromEntries(BOGOTA_PARTS_FORMATTER.formatToParts(date).map((part) => [part.type, part.value]))
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`
}

/** "2026-11-13T19:00" (hora de Bogotá) -> ISO en UTC; null si no es válido. */
export function bogotaLocalToIso(value: string): string | null {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(value)) return null
  const date = new Date(`${value.slice(0, 16)}:00${BOGOTA_OFFSET}`)
  return Number.isNaN(date.getTime()) ? null : date.toISOString()
}

/** ISO -> "10:00" (valor de `<input type="time">`) en Bogotá. */
export function isoToBogotaTime(value: string | null | undefined): string {
  return isoToBogotaLocal(value).slice(11, 16)
}

/** Fecha del recorrido ("YYYY-MM-DD") + "10:00" en Bogotá -> ISO en UTC. */
export function bogotaTimeToIso(datePart: string, time: string): string | null {
  if (!datePart || !time) return null
  return bogotaLocalToIso(`${datePart}T${time}`)
}

/** "2026-11-13T19:00" -> "13/11/2026, 19:00" (mismo formato que `formatDateTime`). */
export function formatBogotaLocal(value: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})/.exec(value)
  return match ? `${match[3]}/${match[2]}/${match[1]}, ${match[4]}` : '—'
}

export function formatWindow(start: string | null | undefined, end: string | null | undefined): string {
  if (!start && !end) return 'Sin franja'
  return `${formatTime(start)} – ${formatTime(end)}`
}

// Nombres del catálogo `transport_statuses`; si el backend manda `name`, manda.
const ROUTE_STATUS_LABELS: Record<string, string> = {
  BOR: 'Borrador',
  CONF: 'Confirmado',
  EJEC: 'En ruta',
  FIN: 'Finalizado',
  CANC: 'Cancelado',
}

export function routeStatusLabel(status: { code: string; name?: string | null } | null | undefined): string {
  if (!status) return '—'
  return ROUTE_STATUS_LABELS[status.code] ?? status.name ?? '—'
}

export const ROUTE_STATUS_BADGE: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  BOR: 'secondary',
  CONF: 'default',
  EJEC: 'default',
  FIN: 'outline',
  CANC: 'destructive',
}

// research R6: estados de ejecución de una parada.
const EXECUTION_LABELS: Record<string, string> = {
  PENDING: 'Pendiente',
  COLLECTED: 'Recogido',
  NOT_COLLECTED: 'No recogido',
  CANCELLED: 'Cancelada',
  UNLOADED: 'Descargado',
  SKIPPED: 'Sin carga para descargar',
}

export function executionStatusLabel(code: string | null | undefined): string | null {
  if (!code) return null
  return EXECUTION_LABELS[code] ?? null
}
