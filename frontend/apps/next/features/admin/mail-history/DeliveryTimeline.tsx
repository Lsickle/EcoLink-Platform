import { CheckCircle2Icon, CircleDotIcon, ClockIcon, SendIcon, XCircleIcon } from 'lucide-react'
import { formatAbsoluteDateTime } from '@/features/notifications/notificationFormat'
import type { MailDeliveryEvent, MailDeliveryEventType } from 'app/features/admin/mailHistoryTypes'
import { UNCONFIRMED_NOTICE, deliveryEventTitle, isUnconfirmedFailure } from './mailHistoryFormat'

const ICON: Record<MailDeliveryEventType, React.ReactNode> = {
  QUEUED: <ClockIcon aria-hidden="true" className="size-4 text-muted-foreground" />,
  ATTEMPT: <SendIcon aria-hidden="true" className="size-4 text-blue-700 dark:text-blue-400" />,
  ACCEPTED: <CheckCircle2Icon aria-hidden="true" className="size-4 text-emerald-700 dark:text-emerald-400" />,
  FAILED: <XCircleIcon aria-hidden="true" className="size-4 text-destructive" />,
}

/**
 * Spec 024 (T013, US2, FR-002, RN-NOT-152–154, RN-180): línea de tiempo de la
 * evidencia de envío en el orden en que se registró (contracts §2): En cola, Intento N,
 * Aceptado por el servidor de correo (con el Message-ID) o Falló con el
 * motivo, cada uno con su hora. Solo lectura (FR-004).
 */
export function DeliveryTimeline({ deliveries }: { deliveries: MailDeliveryEvent[] }) {
  if (deliveries.length === 0) {
    return <p className="text-sm text-muted-foreground">Todavía no hay eventos de envío registrados.</p>
  }
  return (
    <ol aria-label="Línea de tiempo de envío" className="relative flex flex-col gap-4 border-l pl-5">
      {deliveries.map((event, index) => (
        <li key={`${event.event_type}-${event.attempt ?? 0}-${event.occurred_at}-${index}`} className="relative">
          <span className="absolute top-0.5 -left-[1.95rem] flex size-5 items-center justify-center rounded-full bg-background">
            {ICON[event.event_type] ?? <CircleDotIcon aria-hidden="true" className="size-4" />}
          </span>
          <h3 className={event.event_type === 'FAILED' ? 'text-sm font-medium break-words text-destructive' : 'text-sm font-medium'}>{deliveryEventTitle(event)}</h3>
          <time dateTime={event.occurred_at} className="text-xs text-muted-foreground">
            {formatAbsoluteDateTime(event.occurred_at)}
          </time>
          {isUnconfirmedFailure(event) && <p className="mt-0.5 text-xs text-muted-foreground">{UNCONFIRMED_NOTICE}</p>}
          {event.external_message_id && <p className="mt-0.5 font-mono text-xs break-all text-muted-foreground">{`Message-ID: ${event.external_message_id}`}</p>}
        </li>
      ))}
    </ol>
  )
}
