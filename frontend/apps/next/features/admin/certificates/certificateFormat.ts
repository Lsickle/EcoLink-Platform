// Spec 021 (T020/T021/T029/T030): etiquetas, fechas y validación local de los
// certificados. Fuera de los módulos `'use client'` para que `page.tsx`
// (servidor) pueda usar `certificateUrlTab`.
import {
  CERTIFICATE_TABS_BY_PERSPECTIVE,
  type CertificateDeliveryStatus,
  type CertificateItem,
  type CertificateLotNeed,
  type CertificatePendingTreatment,
  type CertificatePerspective,
  type CertificateTab,
  type CertificateTimelineEventType,
} from 'app/features/admin/certificateTypes'
import { formatKg, toNumber } from '../unload-receptions/receptionFormat'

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

// ---- Ítems del certificado -----------------------------------------------------
// Spec 025 (T016, FR-012, FR-014): las fechas de tratamiento y el método de
// disposición del borrador salen de los tratamientos finalizados
// (`treatment_summary`) y ya no se escriben a mano (reemplaza la
// Clarification 12 y el FR-006 de la spec 021). Un certificado emitido
// muestra lo que quedó guardado al emitir (los emitidos no cambian).

export const FUTURE_DATE_MESSAGE = 'No puede ser una fecha futura.'
export const NO_TREATMENT_YET = 'Sin tratamiento finalizado'
export const CLOSED_BY_BALANCE_ONLY = 'Saldo cerrado sin tratamiento'

/** Rango de tratamiento del ítem; `null` si el borrador aún no tiene tratamientos finalizados. */
export function itemTreatmentRange(item: CertificateItem, isDraft: boolean): string | null {
  if (!isDraft) return formatDateRange(item.treated_from, item.treated_until)
  const summary = item.treatment_summary
  if (!summary || (!summary.treated_from && !summary.treated_until)) return summary?.is_treated ? CLOSED_BY_BALANCE_ONLY : null
  return formatDateRange(summary.treated_from, summary.treated_until)
}

/** Métodos aplicados distintos, unidos con " · " (US3 escenario 4); `null` si no hay. */
export function itemDisposalMethod(item: CertificateItem, isDraft: boolean): string | null {
  if (!isDraft) return item.disposal_method || null
  const methods = (item.treatment_summary?.methods ?? []).map((method) => method.trim()).filter(Boolean)
  const unique = methods.filter((method, index) => methods.indexOf(method) === index)
  if (unique.length > 0) return unique.join(' · ')
  // §10: cerrado solo por saldo, el método queda el precargado.
  return item.treatment_summary?.is_treated ? item.disposal_method || null : null
}

function refName(value: CertificatePendingTreatment['waste']): string | null {
  if (!value) return null
  return typeof value === 'string' ? value : value.name
}

/** Spec 025 (FR-011): "Aceite usado · Generador Andes · saldo 200 kg". */
export function pendingTreatmentText(entry: CertificatePendingTreatment, options: { withBalance?: boolean } = {}): string {
  const balance = options.withBalance === false ? null : `saldo ${formatKg(entry.balance_kg)}`
  return [refName(entry.waste) ?? 'Residuo', refName(entry.generator), balance].filter(Boolean).join(' · ')
}

/**
 * Ítems del certificado que corresponden a los pendientes del 422: por
 * `item_id`; si no viene, por id o nombre del residuo.
 */
export function pendingItemIds(items: CertificateItem[], pending: CertificatePendingTreatment[]): number[] {
  return items
    .filter((item) =>
      pending.some((entry) => {
        if (typeof entry.item_id === 'number') return entry.item_id === item.id
        const waste = entry.waste
        if (!waste) return false
        if (typeof waste === 'string') return waste === item.waste.name
        return waste.id !== undefined ? waste.id === item.waste.id : waste.name === item.waste.name
      })
    )
    .map((item) => item.id)
}

/** Aviso de los ítems incompletos al firmar (local o 422 `INCOMPLETE_DATES`). */
export function incompleteItemsMessage(names: string): string {
  return `Falta la fecha de tratamiento o el método de disposición de: ${names}.`
}

// ---- Spec 028 (FR-008, FR-012, contracts §3): disponible por lote -------------

export const TREATMENT_PENDING_LOTS_MESSAGE = 'No se puede emitir: lo tratado y aún no certificado no alcanza.'

function lotLabel(lot: Pick<CertificateLotNeed, 'name'>): string {
  return lot.name ?? 'Residuo recibido'
}

/** "Agrupado X: necesita 700 kg, disponible 500 kg, faltan 200 kg". */
export function missingLotText(lot: CertificateLotNeed): string {
  return `${lotLabel(lot)}: necesita ${formatKg(lot.needed_kg)}, disponible ${formatKg(lot.available_kg ?? '0')}, faltan ${formatKg(lot.missing_kg)}`
}

/** Hay faltante en el lote. */
export function lotIsShort(lot: Pick<CertificateLotNeed, 'missing_kg'>): boolean {
  return (toNumber(lot.missing_kg) ?? 0) > 0
}

/**
 * US3 (FR-008): qué falta para emitir, desde los lotes del borrador (solo
 * gestor emisor y staff); `null` si alcanza o si no llegan lotes.
 */
export function issueBlockerText(items: CertificateItem[]): string | null {
  const seen = new Set<string>()
  const parts: string[] = []
  for (const item of items) {
    if (item.treatment_summary?.ready !== false) continue
    for (const lot of item.treatment_summary.lots ?? []) {
      const key = lot.lot_uuid ?? `${item.id}-${lot.name}`
      if (!lotIsShort(lot) || seen.has(key)) continue
      seen.add(key)
      parts.push(`${lotLabel(lot)} necesita ${formatKg(lot.needed_kg)} y tiene ${formatKg(lot.available_kg ?? '0')} disponibles (faltan ${formatKg(lot.missing_kg)})`)
    }
  }
  return parts.length > 0 ? `Aún no alcanza lo tratado: ${parts.join('; ')}.` : null
}

/** Ítems cuyos lotes aparecen en `missing` del 422. */
export function missingItemIds(items: CertificateItem[], missing: CertificateLotNeed[]): number[] {
  const uuids = new Set(missing.map((lot) => lot.lot_uuid).filter(Boolean))
  return items.filter((item) => (item.treatment_summary?.lots ?? []).some((lot) => lot.lot_uuid && uuids.has(lot.lot_uuid))).map((item) => item.id)
}
