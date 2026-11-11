// Spec 013: formato compartido de las pantallas del manifiesto de cargue.
// La UI nunca muestra códigos internos (SIGNED, GENERATOR_REPRESENTATIVE...).
import type { ManifestLoadLine, ManifestLoadSignerRole } from 'app/features/admin/api'
import { formatDateTime, formatQuantity } from '../collection-routes/collectionRouteFormat'

export { formatDateTime }

export const SIGNER_ROLE_LABEL: Record<ManifestLoadSignerRole, string> = {
  GENERATOR_REPRESENTATIVE: 'Encargado del Generador',
  DRIVER: 'Conductor',
}

// Nombres del catálogo `manifest_statuses` (D-MAN-01, P2); si el backend
// manda `name`, manda ese.
export const MANIFEST_STATUS_LABEL: Record<string, string> = {
  DRAFT: 'Borrador',
  GENERATED: 'Generado',
  PARTIALLY_SIGNED: 'Parcialmente firmado',
  SIGNED: 'Firmado',
  IN_TRANSIT: 'En tránsito',
  CANCELLED: 'Cancelado',
  VOIDED: 'Anulado',
}

export type BadgeVariant = 'default' | 'secondary' | 'destructive' | 'outline'

export const MANIFEST_STATUS_BADGE: Record<string, BadgeVariant> = {
  DRAFT: 'secondary',
  GENERATED: 'outline',
  PARTIALLY_SIGNED: 'outline',
  SIGNED: 'default',
  IN_TRANSIT: 'default',
  CANCELLED: 'destructive',
  VOIDED: 'destructive',
}

export function manifestStatusLabel(status: { code: string; name?: string | null } | null | undefined): string {
  if (!status) return '—'
  return status.name || MANIFEST_STATUS_LABEL[status.code] || '—'
}

export function manifestStatusBadge(code: string | null | undefined): BadgeVariant {
  return (code && MANIFEST_STATUS_BADGE[code]) || 'outline'
}

/** Cantidad canónica ("120.000") a texto legible ("120"). */
export function formatCanonicalQuantity(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—'
  const parsed = Number(value)
  return Number.isFinite(parsed) ? formatQuantity(parsed) : value
}

export function lineClassification(line: ManifestLoadLine): string {
  const parts = [line.classification?.stream, ...(line.classification?.hazard ?? [])].filter(Boolean)
  return parts.length > 0 ? parts.join(' · ') : '—'
}

/** Huella en grupos de 8, igual que en el PDF (FR-010). */
export function formatHash(hash: string | null | undefined): string {
  if (!hash) return '—'
  return hash.match(/.{1,8}/g)?.join(' ') ?? hash
}

/** "2031-11-12" (fecha local, sin hora) a "12/11/2031". */
export function formatLocalDate(value: string | null | undefined): string {
  if (!value) return '—'
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value)
  return match ? `${match[3]}/${match[2]}/${match[1]}` : value
}
