// Spec 021 (T020/T021/T029/T030): etiquetas, fechas y validación local de los
// certificados. Fuera de los módulos `'use client'` para que `page.tsx`
// (servidor) pueda usar `certificateUrlTab`.
import {
  CERTIFICATE_TABS_BY_PERSPECTIVE,
  type CertificateDeliveryStatus,
  type CertificateItem,
  type CertificatePerspective,
  type CertificateTab,
  type CertificateTimelineEventType,
} from 'app/features/admin/certificateTypes'

export const CERTIFICATES_BASE_PATH = '/admin/certificates'

export function certificateHref(uuid: string): string {
  return `${CERTIFICATES_BASE_PATH}/${encodeURIComponent(uuid)}`
}

// T029 (FR-012–FR-015): estado de entrega al generador.
export const CERTIFICATE_DELIVERY_LABEL: Record<CertificateDeliveryStatus, string> = {
  PENDING_ENABLEMENT: 'Por habilitar',
  RETAINED: 'Retenido',
  CORRECTION_REQUESTED: 'Corrección pedida',
  AVAILABLE: 'Disponible para el generador',
}

export const CERTIFICATE_DELIVERY_DESCRIPTION: Record<CertificateDeliveryStatus, string> = {
  PENDING_ENABLEMENT: 'El generador todavía no lo ve: el Subgestor debe habilitarlo.',
  RETAINED: 'El Subgestor lo retuvo; el generador no lo ve hasta que lo habilite.',
  CORRECTION_REQUESTED: 'El Subgestor pidió una corrección al gestor; el generador no lo ve.',
  AVAILABLE: 'El generador lo puede ver y descargar.',
}

// FR-018 (contracts §2): eventos de la línea de tiempo.
export const CERTIFICATE_TIMELINE_LABEL: Record<CertificateTimelineEventType, string> = {
  DRAFT_CREATED: 'Borrador generado',
  DRAFT_SAVED: 'Borrador guardado',
  ISSUED: 'Firmado y emitido',
  ENABLED: 'Habilitado para el generador',
  RETAINED: 'Retenido',
  CORRECTION_REQUESTED: 'Corrección pedida',
  CORRECTION_ANSWERED: 'Corrección respondida',
  REVOKED: 'Revocado',
  NEW_VERSION: 'Nueva versión',
  DOWNLOADED: 'PDF descargado',
}

// T030 (contracts §1): pestañas de la bandeja.
export const CERTIFICATE_TAB_LABEL: Record<CertificateTab, string> = {
  drafts: 'Borradores',
  issued: 'Emitidos',
  correction: 'Corrección pedida',
  revoked: 'Revocados',
  to_enable: 'Por habilitar',
  retained: 'Retenidos',
  enabled: 'Habilitados',
  available: 'Disponibles',
  third_party: 'Certificados del tercero',
}

export const CERTIFICATE_TAB_EMPTY: Record<CertificateTab, string> = {
  drafts: 'No hay certificados en borrador.',
  issued: 'No hay certificados emitidos.',
  correction: 'No hay correcciones pedidas.',
  revoked: 'No hay certificados revocados.',
  to_enable: 'No hay certificados por habilitar.',
  retained: 'No hay certificados retenidos.',
  enabled: 'No hay certificados habilitados.',
  available: 'No hay certificados disponibles.',
  third_party: 'No hay certificados del tercero.',
}

/** Todas las pestañas conocidas (validación de `?tab=`). */
const CANONICAL_TAB_ORDER: CertificateTab[] = [
  'drafts',
  'issued',
  'correction',
  'to_enable',
  'retained',
  'enabled',
  'available',
  'third_party',
  'revoked',
]

export const ALL_CERTIFICATE_TABS: CertificateTab[] = CANONICAL_TAB_ORDER

/** `?tab=` válido para alguna perspectiva; uno desconocido se ignora. */
export function certificateUrlTab(value: string | string[] | undefined): CertificateTab | undefined {
  return typeof value === 'string' && (ALL_CERTIFICATE_TABS as string[]).includes(value) ? (value as CertificateTab) : undefined
}

/**
 * Contracts §1: pestañas visibles = las llaves de `meta.counts` (la unión de
 * las perspectivas del actor), en el orden en que llegan. Se descartan las
 * desconocidas.
 */
export function tabsFromCounts(counts: Partial<Record<CertificateTab, number>>): CertificateTab[] {
  return Object.keys(counts).filter((key): key is CertificateTab => (ALL_CERTIFICATE_TABS as string[]).includes(key))
}

/**
 * Respaldo si `meta.counts` no llega: la unión de las pestañas de
 * `meta.perspectives` (o de `meta.perspective`), en ese orden.
 */
export function tabsFromPerspectives(perspectives: ReadonlyArray<keyof typeof CERTIFICATE_TABS_BY_PERSPECTIVE>): CertificateTab[] {
  const tabs: CertificateTab[] = []
  for (const perspective of perspectives) {
    for (const tab of CERTIFICATE_TABS_BY_PERSPECTIVE[perspective] ?? []) {
      if (!tabs.includes(tab)) tabs.push(tab)
    }
  }
  return tabs
}

/** §1: pestañas donde aplican el filtro por residuo y las fechas (en `third_party` no). */
export function tabUsesWasteAndDates(tab: CertificateTab | null): boolean {
  return tab !== 'third_party'
}

export const PERSPECTIVE_LABEL: Record<CertificatePerspective, string> = {
  GESTOR: 'Gestor emisor',
  SUBGESTOR: 'Subgestor',
  GENERATOR: 'Generador',
  PARENT: 'Organización matriz (solo lectura)',
  STAFF: 'EcoLink',
}

// ---- Fechas -----------------------------------------------------------------

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})/

const BOGOTA_DATE_FORMATTER = new Intl.DateTimeFormat('en-CA', {
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
  timeZone: 'America/Bogota',
})

/** Hoy en Colombia como `YYYY-MM-DD` (spec: zona horaria de Colombia). */
export function todayInBogota(now: Date = new Date()): string {
  return BOGOTA_DATE_FORMATTER.format(now)
}

/** `2026-11-20` -> `20/11/2026`; un ISO con hora se convierte a la fecha de Bogotá. */
export function formatDate(value: string | null | undefined): string {
  if (!value) return '—'
  const plain = value.length === 10 ? value : (() => {
    const date = new Date(value)
    return Number.isNaN(date.getTime()) ? value : todayInBogota(date)
  })()
  const match = ISO_DATE.exec(plain)
  return match ? `${match[3]}/${match[2]}/${match[1]}` : '—'
}

export function formatDateRange(from: string | null | undefined, until: string | null | undefined): string {
  if (!from && !until) return '—'
  return `${formatDate(from)} – ${formatDate(until)}`
}

// ---- Ítems del borrador (FR-005, FR-006) -------------------------------------

export type ItemDraftValue = { disposal_method: string; treated_from: string; treated_until: string }
export type ItemDraftValues = Record<number, ItemDraftValue>
export type ItemFieldErrors = Partial<Record<'disposal_method' | 'treated_from' | 'treated_until', string>>

/** contracts §3 / data-model: `disposal_method` varchar(500). */
export const DISPOSAL_METHOD_MAX = 500

export function initialItemValues(items: CertificateItem[]): ItemDraftValues {
  const values: ItemDraftValues = {}
  for (const item of items) {
    values[item.id] = {
      disposal_method: item.disposal_method ?? '',
      treated_from: item.treated_from ?? '',
      treated_until: item.treated_until ?? '',
    }
  }
  return values
}

export const FUTURE_DATE_MESSAGE = 'No puede ser una fecha futura.'
export const UNTIL_BEFORE_FROM_MESSAGE = 'No puede ser anterior a la fecha «desde».'
export const MISSING_DATES_MESSAGE = 'Falta la fecha de tratamiento.'

/**
 * FR-006: desde ≥ primera recepción en planta, hasta ≥ desde, ninguna futura.
 * Las fechas `YYYY-MM-DD` se comparan como texto. Las vacías no son error
 * aquí (se puede guardar un borrador incompleto); ver `incompleteItemIds`.
 */
export function localItemErrors(items: CertificateItem[], values: ItemDraftValues, today: string): Record<number, ItemFieldErrors> {
  const errors: Record<number, ItemFieldErrors> = {}
  for (const item of items) {
    const value = values[item.id]
    if (!value) continue
    const itemErrors: ItemFieldErrors = {}
    const { treated_from: from, treated_until: until } = value
    if (from) {
      if (item.first_received_on && from < item.first_received_on) {
        itemErrors.treated_from = `No puede ser anterior a la primera recepción en planta (${formatDate(item.first_received_on)}).`
      } else if (from > today) {
        itemErrors.treated_from = FUTURE_DATE_MESSAGE
      }
    }
    if (until) {
      if (until > today) itemErrors.treated_until = FUTURE_DATE_MESSAGE
      else if (from && until < from) itemErrors.treated_until = UNTIL_BEFORE_FROM_MESSAGE
    }
    if (value.disposal_method.length > DISPOSAL_METHOD_MAX) {
      itemErrors.disposal_method = `Admite como máximo ${DISPOSAL_METHOD_MAX} caracteres.`
    }
    if (Object.keys(itemErrors).length > 0) errors[item.id] = itemErrors
  }
  return errors
}

/** FR-006: ítems sin las dos fechas o sin método de disposición (impiden firmar, como `INCOMPLETE_DATES`). */
export function incompleteItemIds(items: CertificateItem[], values: ItemDraftValues): number[] {
  return items
    .filter((item) => {
      const value = values[item.id]
      return !value?.treated_from || !value?.treated_until || !value?.disposal_method.trim()
    })
    .map((item) => item.id)
}

/** Aviso de los ítems incompletos al firmar (local o 422 `INCOMPLETE_DATES`). */
export function incompleteItemsMessage(names: string): string {
  return `Falta la fecha de tratamiento o el método de disposición de: ${names}.`
}
