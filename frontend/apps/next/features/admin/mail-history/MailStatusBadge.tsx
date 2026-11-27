import { Badge } from '@/components/ui/badge'
import { MAIL_STATUS_LABEL, type MailStatus } from 'app/features/admin/mailHistoryTypes'

const SENT_CLASS = 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200'

/** Spec 024 (FR-002): Enviado (verde), Fallido (rojo), En cola (contorno). */
export function MailStatusBadge({ status }: { status: MailStatus }) {
  const label = MAIL_STATUS_LABEL[status] ?? status
  if (status === 'FAILED') return <Badge variant="destructive">{label}</Badge>
  if (status === 'SENT') return <Badge className={SENT_CLASS}>{label}</Badge>
  return <Badge variant="outline">{label}</Badge>
}
