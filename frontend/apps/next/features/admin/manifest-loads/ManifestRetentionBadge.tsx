import { Badge } from '@/components/ui/badge'
import type { ManifestLoadRetention } from 'app/features/admin/api'
import { formatLocalDate } from './manifestFormat'

/**
 * Spec 013 (FR-021, FR-022, P6): conservación de 5 años desde la firma (o
 * desde la anulación si nunca se firmó). Al vencer solo cambia el distintivo:
 * nada se borra y el PDF sigue descargable.
 */
export function ManifestRetentionBadge({ retention }: { retention: ManifestLoadRetention | null | undefined }) {
  if (!retention?.until) return null
  const date = formatLocalDate(retention.until)
  return retention.expired ? (
    <Badge variant="destructive" title="La conservación venció. No se borró nada: el manifiesto y su PDF se conservan.">
      {`Conservación vencida · ${date}`}
    </Badge>
  ) : (
    <Badge variant="secondary" title="Conservación legal del manifiesto firmado">
      {`Se conserva 5 años · hasta ${date}`}
    </Badge>
  )
}
