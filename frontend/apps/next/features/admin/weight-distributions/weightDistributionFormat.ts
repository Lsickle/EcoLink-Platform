// Spec 020 (T044/T045): etiquetas de la distribución de pesos. Fuera de los
// módulos `'use client'` para que `page.tsx` (servidor) pueda usarlas.
import type {
  WeightDistributionStatusCode,
  WeightDistributionSummaryStatus,
  WeightDistributionTab,
  WeightDistributionTimelineEvent,
} from 'app/features/admin/weightDistributionTypes'

// T045 (FR-019, contracts §2): tipos de evento de la línea de tiempo.
export const DISTRIBUTION_TIMELINE_LABEL: Record<WeightDistributionTimelineEvent['type'], string> = {
  CREATED: 'Distribución preparada',
  DRAFT_SAVED: 'Borrador guardado',
  IMPORT_ACCEPTED: 'Plantilla cargada',
  IMPORT_REJECTED: 'Plantilla rechazada',
  CONFIRMED: 'Confirmada',
  AUTO_CONFIRMED: 'Confirmada automáticamente',
  // T056 (FR-025): el motivo se muestra aparte (`detail.reason`).
  ANNULLED: 'Anulada',
}

// T056 (contracts §2/§4b): respaldo si el servidor no manda `status.name`.
export const DISTRIBUTION_STATUS_LABEL: Record<WeightDistributionStatusCode, string> = {
  DRAFT: 'Borrador',
  CONFIRMED: 'Confirmada',
  ANNULLED: 'Anulada',
}

// T044 (contracts §1, FR-020): pestañas de la bandeja.
export const DISTRIBUTION_TABS: WeightDistributionTab[] = ['pending', 'draft', 'confirmed', 'awaiting_conciliation']

/** `?tab=` válido; uno desconocido se ignora y la pantalla usa "Por distribuir". */
export function distributionUrlTab(value: string | string[] | undefined): WeightDistributionTab | undefined {
  return typeof value === 'string' && (DISTRIBUTION_TABS as string[]).includes(value) ? (value as WeightDistributionTab) : undefined
}

// T045 (contracts §7, FR-023): estado de la distribución en las pantallas del
// descargue (spec 015) y de la conciliación (spec 019).
export const DISTRIBUTION_SUMMARY_LABEL: Record<WeightDistributionSummaryStatus, string> = {
  AWAITING_CONCILIATION: 'Esperando conciliación',
  NOT_PREPARED: 'Sin preparar',
  PENDING: 'Por distribuir',
  DRAFT: 'Borrador',
  CONFIRMED: 'Confirmada',
}

export const NOT_READY_MESSAGE =
  'El descargue todavía no se puede distribuir: la recepción no está cerrada o hay un grupo esperando conciliación.'
