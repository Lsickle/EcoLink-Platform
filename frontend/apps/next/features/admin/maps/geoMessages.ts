import { GeoServiceError, RateLimitError } from 'app/features/admin/api'

/**
 * Spec 012b (research R8, FR-022): mensajes en español para los 503 de
 * servicios externos. El texto del servidor se usa si viene; estos son los
 * de la tabla de R8 con la salida manual que corresponde a cada pantalla.
 */
export const GEO_MESSAGES: Record<string, string> = {
  GEOCODER_BUSY: 'El buscador está ocupado; intente en unos segundos o marque el punto a mano.',
  GEOCODER_UNAVAILABLE: 'El buscador de direcciones no responde. Puede marcar el punto a mano.',
  // M2 (revisión de seguridad 2026-11-10): el mismo código cubre la cuota del
  // proveedor y el tope diario de la organización; ambos se reabren al día siguiente.
  GEOCODER_QUOTA_EXCEEDED:
    'Se alcanzó el límite diario de consultas al buscador de direcciones. Intente mañana; mientras tanto puede marcar el punto a mano.',
  ROUTING_UNAVAILABLE: 'El servicio de rutas no responde. Intente más tarde; puede seguir trabajando.',
  ROUTING_QUOTA_EXCEEDED:
    'Se alcanzó el límite diario de consultas al servicio de rutas. Intente mañana; puede seguir ordenando y escribiendo los km a mano.',
  ROUTING_NOT_CONFIGURED: 'El cálculo de km y Sugerir orden no están disponibles (servicio sin configurar).',
}

export function geoErrorMessage(error: unknown, fallback = 'Error inesperado.'): string {
  if (error instanceof GeoServiceError) return GEO_MESSAGES[error.code] ?? error.message
  if (error instanceof RateLimitError) return error.message
  return error instanceof Error ? error.message : fallback
}

/**
 * M3 (revisión de seguridad 2026-11-10): el 429 de `branch-location-confirm`
 * (20 por minuto por usuario). No bloquea: el punto sigue marcado.
 */
export function confirmRateLimitMessage(error: RateLimitError): string {
  return `Demasiadas confirmaciones seguidas. Espere ${error.retryAfterSeconds} segundos e intente de nuevo; el punto marcado se conserva.`
}

/** Motivo legible de "No disponible" para km / Sugerir orden (capabilities). */
export function unavailableReasonLabel(reason: string | null | undefined): string {
  if (reason === 'QUOTA_EXCEEDED') return 'No disponible hoy (se alcanzó el límite diario del servicio de rutas)'
  if (reason === 'NOT_CONFIGURED') return 'No disponible (servicio de rutas sin configurar)'
  return 'No disponible (servicio de rutas sin configurar o sin cuota)'
}
