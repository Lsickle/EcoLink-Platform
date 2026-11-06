import { Badge } from '@/components/ui/badge'
import type {
  TreatmentApprovalCommercialStatus,
  TreatmentApprovalTechnicalStage,
  TreatmentApprovalTechnicalStatus,
  WasteEvaluationSummary,
} from 'app/features/admin/api'

// Etiquetas y variantes de los dos ejes de una evaluación de tratamiento
// (técnico y comercial). Antes estaban copiadas en cada pantalla; spec 008 las
// usa además en el residuo (detalle y listado), así que viven aquí.

type BadgeVariant = 'default' | 'secondary' | 'destructive' | 'outline'

export const TECHNICAL_STATUS_LABELS: Record<TreatmentApprovalTechnicalStatus, string> = {
  PENDING: 'Pendiente',
  APPROVED: 'Aprobado',
  REJECTED: 'Rechazado',
  RESTRICTED: 'Aprobado con Restricciones',
}

export const TECHNICAL_STATUS_BADGE_VARIANT: Record<TreatmentApprovalTechnicalStatus, BadgeVariant> = {
  PENDING: 'secondary',
  APPROVED: 'default',
  REJECTED: 'destructive',
  RESTRICTED: 'outline',
}

export const COMMERCIAL_STATUS_LABELS: Record<TreatmentApprovalCommercialStatus, string> = {
  DRAFT: 'Borrador',
  QUOTED: 'Cotizado',
  NEGOTIATING: 'En Negociación',
  APPROVED: 'Aprobado',
  REJECTED: 'Rechazado',
  CANCELLED: 'Cancelado',
}

export const COMMERCIAL_STATUS_BADGE_VARIANT: Record<TreatmentApprovalCommercialStatus, BadgeVariant> = {
  DRAFT: 'secondary',
  QUOTED: 'outline',
  NEGOTIATING: 'outline',
  APPROVED: 'default',
  REJECTED: 'destructive',
  CANCELLED: 'destructive',
}

export const TERMINAL_COMMERCIAL_STATUSES: TreatmentApprovalCommercialStatus[] = ['APPROVED', 'REJECTED', 'CANCELLED']

// Spec 008, FR-013: para el Generador, con la técnica del Gestor ya dada y la
// del Subgestor pendiente, el backend manda `PENDING` + `technical_stage:
// 'INTERMEDIARY'`. Se muestra como "En evaluación del Subgestor".
export const INTERMEDIARY_STAGE_LABEL = 'En evaluación del Subgestor'

export function technicalStatusLabel(
  status: TreatmentApprovalTechnicalStatus,
  stage?: TreatmentApprovalTechnicalStage | null
): string {
  if (status === 'PENDING' && stage === 'INTERMEDIARY') return INTERMEDIARY_STAGE_LABEL
  return TECHNICAL_STATUS_LABELS[status]
}

export function TechnicalStatusBadge({
  status,
  stage,
}: {
  status: TreatmentApprovalTechnicalStatus
  stage?: TreatmentApprovalTechnicalStage | null
}) {
  return <Badge variant={TECHNICAL_STATUS_BADGE_VARIANT[status]}>{technicalStatusLabel(status, stage)}</Badge>
}

export function CommercialStatusBadge({ status }: { status: TreatmentApprovalCommercialStatus }) {
  return <Badge variant={COMMERCIAL_STATUS_BADGE_VARIANT[status]}>{COMMERCIAL_STATUS_LABELS[status]}</Badge>
}

// Spec 008, US5/FR-012: los dos estados del residuo, cada uno con su nombre.
// `summary` null o ausente = sin evaluación vigente, no se muestra nada.
export function EvaluationSummaryBadges({
  summary,
  layout = 'inline',
}: {
  summary: WasteEvaluationSummary | null | undefined
  layout?: 'inline' | 'stacked'
}) {
  if (!summary) return null
  return (
    <dl className={layout === 'inline' ? 'flex flex-wrap items-center gap-x-4 gap-y-1.5 text-sm' : 'flex flex-col gap-1.5 text-sm'}>
      <div className="flex items-center gap-1.5">
        <dt className="text-muted-foreground">Evaluación técnica</dt>
        <dd>
          <TechnicalStatusBadge status={summary.technical_status} stage={summary.technical_stage} />
        </dd>
      </div>
      <div className="flex items-center gap-1.5">
        <dt className="text-muted-foreground">Evaluación comercial</dt>
        <dd>
          <CommercialStatusBadge status={summary.commercial_status} />
        </dd>
      </div>
    </dl>
  )
}
