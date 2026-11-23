// Spec 019 (T018–T020): etiquetas y validaciones de la conciliación de pesos.
// El formato de kg y % se reutiliza de la spec 015 (`receptionFormat.ts`, R11).
import type {
  ConciliationProposalStatus,
  ConciliationStatus,
  ConciliationTab,
  ConciliationTimelineEvent,
  ConciliationWarning,
} from 'app/features/admin/conciliationTypes'
import { formatKg } from '../unload-receptions/receptionFormat'

export const CONCILIATION_STATUS_LABEL: Record<ConciliationStatus, string> = {
  OPEN: 'Abierta',
  AGREED: 'Acordada',
}

export const PROPOSAL_STATUS_LABEL: Record<ConciliationProposalStatus, string> = {
  PENDING: 'Pendiente',
  ACCEPTED: 'Aceptada',
  REJECTED: 'Rechazada',
}

export const PROPOSAL_STATUS_BADGE: Record<ConciliationProposalStatus, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  PENDING: 'outline',
  ACCEPTED: 'default',
  REJECTED: 'secondary',
}

// T032 (FR-018, contracts §4): tipos de evento de la línea de tiempo.
export const TIMELINE_EVENT_LABEL: Record<ConciliationTimelineEvent['type'], string> = {
  OPENED: 'Abierta',
  COUNTERED: 'Contrapropuesta',
  AGREED: 'Acordada',
  SINGLE_PARTY_AGREED: 'Conciliación de una sola parte',
}

// contracts §3/§6: evidencias pdf, jpg, jpeg, png, webp; 10 MB; máximo 5.
export const EVIDENCE_ACCEPT = 'application/pdf,image/jpeg,image/png,image/webp,.pdf,.jpg,.jpeg,.png,.webp'
export const EVIDENCE_MAX_FILES = 5
export const EVIDENCE_MAX_BYTES = 10 * 1024 * 1024

const EVIDENCE_TYPES = new Set(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
const EVIDENCE_EXTENSIONS = /\.(pdf|jpe?g|png|webp)$/i

/** Validación previa (el servidor revalida tipo y tamaño). */
export function evidenceFileError(file: File): string | null {
  const okType = file.type ? EVIDENCE_TYPES.has(file.type) : EVIDENCE_EXTENSIONS.test(file.name)
  if (!okType) return `«${file.name}» no es un PDF ni una imagen JPG, PNG o WebP.`
  if (file.size > EVIDENCE_MAX_BYTES) return `«${file.name}» supera el tamaño máximo de 10 MB.`
  return null
}

/** research R4: avisos no bloqueantes que devuelve el servidor. */
export function warningText(warning: ConciliationWarning, loadedWeightKg: string | null): string {
  if (warning === 'ABOVE_LOADED') {
    return `La cantidad propuesta es mayor que lo cargado (${formatKg(loadedWeightKg)}). Se permite, pero revise que sea correcta.`
  }
  return 'El servidor devolvió un aviso sobre la propuesta.'
}

// T025 (contracts §1, FR-020): pestañas de la bandeja. Fuera del módulo
// `'use client'` de la pantalla para que `page.tsx` (servidor) pueda usarlo.
export const CONCILIATION_TABS: ConciliationTab[] = ['to_conciliate', 'awaiting_me', 'awaiting_other', 'open', 'agreed']

/** `?tab=` válido (cualquier audiencia); la pantalla descarta el que no aplique a la suya. */
export function conciliationUrlTab(value: string | string[] | undefined): ConciliationTab | undefined {
  return typeof value === 'string' && (CONCILIATION_TABS as string[]).includes(value) ? (value as ConciliationTab) : undefined
}
