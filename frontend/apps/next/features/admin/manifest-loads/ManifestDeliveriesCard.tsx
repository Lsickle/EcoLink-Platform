'use client'

import { useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import {
  RateLimitError,
  resendManifestLoadDelivery,
  type ManifestLoadDelivery,
  type ManifestLoadDeliveryRecipient,
} from 'app/features/admin/api'
import { formatDateTime, type BadgeVariant } from './manifestFormat'

const RECIPIENT_STATUS: Record<string, { label: string; variant: BadgeVariant }> = {
  QUEUED: { label: 'En cola', variant: 'outline' },
  SENT: { label: 'Enviado', variant: 'default' },
  FAILED: { label: 'Fallido', variant: 'destructive' },
  NO_EMAIL: { label: 'Sin correo', variant: 'secondary' },
}

const DELIVERY_KIND: Record<string, string> = {
  INITIAL: 'Envío inicial',
  RESEND: 'Reenvío',
}

function recipientDate(recipient: ManifestLoadDeliveryRecipient): string | null {
  return recipient.sent_at ?? recipient.failed_at ?? null
}

export interface ManifestDeliveriesCardProps {
  manifestId: number
  deliveries: ManifestLoadDelivery[]
  /** `permissions.can_resend`: transportador y personal de EcoLink (P7). */
  canResend: boolean
  onResent: () => void
}

/**
 * Spec 013 (FR-016, FR-017, US3): envíos del PDF firmado y su estado por
 * destinatario. El correo se muestra tal como lo entrega la API: enmascarado
 * para quien no es del Generador; la web no lo desenmascara. El encargado
 * no registrado queda "Sin correo" (P8) y no se le puede reenviar.
 */
export function ManifestDeliveriesCard({ manifestId, deliveries, canResend, onResent }: ManifestDeliveriesCardProps) {
  const [busyKey, setBusyKey] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)

  async function resend(recipient?: ManifestLoadDeliveryRecipient) {
    setError(null)
    setNotice(null)
    setBusyKey(recipient ? `recipient-${recipient.id}` : 'all')
    try {
      await resendManifestLoadDelivery(manifestId, recipient?.id)
      setNotice(recipient ? `Se reenvió el PDF a ${recipient.display_name}.` : 'Se reenvió el PDF a todos los destinatarios.')
      onResent()
    } catch (caught) {
      if (caught instanceof RateLimitError) setError('Espere un momento antes de reenviar.')
      else setError(caught instanceof Error ? caught.message : 'No se pudo reenviar el PDF.')
    } finally {
      setBusyKey(null)
    }
  }

  return (
    <section aria-label="Envíos del PDF">
      <Card>
        <CardContent className="flex flex-col gap-3">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
            <h3 className="text-sm font-semibold">Envíos del PDF</h3>
            {canResend && deliveries.length > 0 && (
              <Button type="button" size="sm" variant="outline" disabled={busyKey !== null} onClick={() => void resend()}>
                {busyKey === 'all' ? 'Reenviando…' : 'Reenviar a todos'}
              </Button>
            )}
          </div>
          {notice && (
            <p className="text-sm" role="status">
              {notice}
            </p>
          )}
          {error && (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          )}
          {deliveries.length === 0 ? (
            <p className="text-sm text-muted-foreground">Todavía no se ha enviado el PDF.</p>
          ) : (
            deliveries.map((delivery) => (
              <div key={delivery.id} className="flex flex-col gap-2">
                <p className="text-xs text-muted-foreground">
                  {`${DELIVERY_KIND[delivery.kind] ?? 'Envío'} · ${formatDateTime(delivery.requested_at)}`}
                  {delivery.requested_by ? ` · por ${delivery.requested_by.name}` : ''}
                </p>
                <ul className="flex flex-col divide-y divide-border rounded-lg border border-border">
                  {delivery.recipients.map((recipient) => {
                    const status = RECIPIENT_STATUS[recipient.status] ?? { label: '—', variant: 'outline' as const }
                    const date = recipientDate(recipient)
                    return (
                      <li key={recipient.id} className="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                        <div className="flex min-w-0 flex-1 flex-col">
                          <span className="font-medium">{recipient.display_name}</span>
                          {recipient.email && <span className="text-xs text-muted-foreground">{recipient.email}</span>}
                        </div>
                        <Badge variant={status.variant}>{status.label}</Badge>
                        {date && <span className="text-xs text-muted-foreground">{formatDateTime(date)}</span>}
                        {canResend && recipient.email && (
                          <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            aria-label={`Reenviar a ${recipient.display_name}`}
                            disabled={busyKey !== null}
                            onClick={() => void resend(recipient)}
                          >
                            {busyKey === `recipient-${recipient.id}` ? 'Reenviando…' : 'Reenviar'}
                          </Button>
                        )}
                      </li>
                    )
                  })}
                </ul>
              </div>
            ))
          )}
        </CardContent>
      </Card>
    </section>
  )
}
