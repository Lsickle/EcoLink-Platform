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
