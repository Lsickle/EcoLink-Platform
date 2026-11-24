import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import type { WeightDistributionSummary } from 'app/features/admin/weightDistributionTypes'
import { RequestWeightDistributionButton } from '../weight-distributions/RequestWeightDistributionButton'
import { DISTRIBUTION_SUMMARY_LABEL } from '../weight-distributions/weightDistributionFormat'

// Enlace: color de acento y subrayado al pasar el mouse, para distinguirlo de
// una marca estática (mismo criterio que `ConciliationBadge`).
const LINK_CLASS = 'underline-offset-2 hover:underline focus-visible:underline'

const STATUS_CLASS: Record<WeightDistributionSummary['status'], string> = {
  AWAITING_CONCILIATION: 'border-muted-foreground/40 text-muted-foreground',
  NOT_PREPARED: 'border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200',
  PENDING: 'border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200',
  DRAFT: 'border-blue-600 text-blue-700 dark:border-blue-400 dark:text-blue-300',
  CONFIRMED: 'border-emerald-600 text-emerald-800 dark:border-emerald-500 dark:text-emerald-200',
}

type WeightDistributionBadgeProps = {
  /** contracts §7. Sin `weight_distributions.read`, solo `status`. */
  distribution: WeightDistributionSummary
  /** uuid del descargue, necesario para "Solicitar distribución" (§1b). */
  receptionUuid?: string | null
}

/**
 * Spec 020 (T045, FR-023, FR-024, contracts §7): estado de la distribución de
 * pesos de un descargue en las pantallas de la recepción (spec 015) y de la
 * conciliación (spec 019): Esperando conciliación, Sin preparar, Por
 * distribuir, Borrador, Confirmada o Automática (confirmada por el sistema).
 * Enlaza a la matriz solo si el backend manda el `uuid` (quien tiene
 * `weight_distributions.read`). Con `can_request` y el uuid del descargue,
 * "Solicitar distribución" (Clarification 20).
 */
export function WeightDistributionBadge({ distribution, receptionUuid }: WeightDistributionBadgeProps) {
  const isAutomatic = distribution.status === 'CONFIRMED' && distribution.mode === 'AUTOMATIC'
  const label = isAutomatic ? 'Automática' : (DISTRIBUTION_SUMMARY_LABEL[distribution.status] ?? distribution.status)
  const colorClass = STATUS_CLASS[distribution.status] ?? ''
  const href = distribution.uuid ? `/admin/weight-distributions/${encodeURIComponent(distribution.uuid)}` : null
  const canRequest = Boolean(distribution.can_request && receptionUuid)

  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <Badge
        variant="outline"
        className={href ? `${colorClass} ${LINK_CLASS}` : colorClass}
        render={href ? <Link href={href} /> : undefined}
      >
        {label}
      </Badge>
      {canRequest && receptionUuid && <RequestWeightDistributionButton receptionUuid={receptionUuid} />}
    </span>
  )
}
