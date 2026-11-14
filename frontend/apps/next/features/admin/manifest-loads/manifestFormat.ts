// Spec 013: formato compartido de las pantallas del manifiesto de cargue.
// La UI nunca muestra códigos internos (SIGNED, GENERATOR_REPRESENTATIVE...).
import type { ManifestLoadCaptureMode, ManifestLoadLine, ManifestLoadSignerCapacity, ManifestLoadSignerRole } from 'app/features/admin/api'
import { formatDateTime, formatQuantity } from '../collection-routes/collectionRouteFormat'

export { formatDateTime }

export const SIGNER_ROLE_LABEL: Record<ManifestLoadSignerRole, string> = {
  GENERATOR_REPRESENTATIVE: 'Encargado del Generador',
  DRIVER: 'Conductor',
}

/**
 * Spec 014 (US6, T067, T068, data-model §7): rótulo de la firma del
 * transportador, igual que el PDF v3. En sitio, "Conductor" o "Auxiliar"
 * según `signer_capacity` (las anteriores a la spec, sin calidad, siguen como
 * "Conductor"); la remota, "Transportador". El encargado no cambia.
 */
export function signatureRoleLabel(
  role: ManifestLoadSignerRole,
  capacity: ManifestLoadSignerCapacity | null | undefined,
  captureMode: ManifestLoadCaptureMode | null | undefined
): string {
  if (role !== 'DRIVER') return SIGNER_ROLE_LABEL[role] ?? '—'
  if (captureMode === 'REMOTE') return 'Transportador'
  return capacity === 'AUXILIAR' ? 'Auxiliar' : 'Conductor'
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

/**
 * Spec 014 (aclaración 41, T061b M5/M7): el manifiesto es un reemplazo por
 * corrección. `is_replacement` lo manda el backend (T061a); mientras no
 * llegue, se deduce de `replaces`.
 */
export function isReplacementManifest(manifest: { is_replacement?: boolean; replaces?: { id: number } | null }): boolean {
  return manifest.is_replacement ?? Boolean(manifest.replaces)
}

/** Aclaración 41: el reemplazo conserva la hora de la recolección original. */
export function collectedAtLabel(isReplacement: boolean): string {
  return isReplacement ? 'Hora de recolección' : 'Hora de generación del manifiesto'
}
