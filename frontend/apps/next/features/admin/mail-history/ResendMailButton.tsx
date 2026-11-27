'use client'

import { useId, useState } from 'react'
import { RotateCwIcon } from 'lucide-react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Button } from '@/components/ui/button'
import { mailHistoryRejectionOf, resendMail } from 'app/features/admin/mailHistoryApi'
import type { MailHistoryDetail, MailResendBlockedReason } from 'app/features/admin/mailHistoryTypes'
import { RESEND_BLOCKED_MESSAGE } from './mailHistoryFormat'

function blockedMessage(code: string | undefined): string | null {
  return code && code in RESEND_BLOCKED_MESSAGE ? RESEND_BLOCKED_MESSAGE[code as MailResendBlockedReason] : null
}

/**
 * Spec 024 (T016, US3, FR-009–FR-011, RN-NOT-159–164, contracts §4):
 * "Reenviar" un aviso de negocio al mismo destinatario y con el mismo
 * contenido, con confirmación. Solo con `permissions.resend`.
 *   - `NOT_RESENDABLE` (cuenta y seguridad, o de más de 90 días): sin botón,
 *     con la explicación (`resend_blocked_message` del servidor si viene).
 *   - El diálogo muestra la dirección efectiva (`resend_address`, el correo
 *     actual del usuario) y avisa si cambió respecto del envío original.
 *   - `RECIPIENT_UNAVAILABLE` / `ATTACHMENT_UNAVAILABLE`: botón deshabilitado
 *     con el motivo como descripción accesible.
 *   - 202: cierra y avisa al padre con el uuid de la entrada nueva.
 *   - 422 / 429: el motivo queda dentro del diálogo.
 */
export function ResendMailButton({ mail, onResent }: { mail: MailHistoryDetail; onResent: (uuid: string) => void }) {
  const reasonId = useId()
  const [open, setOpen] = useState(false)
  const [isWorking, setIsWorking] = useState(false)
  const [dialogError, setDialogError] = useState<string | null>(null)

  if (!mail.permissions?.resend) return null

  const blockedReason = mail.resend_blocked_reason
  // El motivo concreto del servidor (90 días, ya no pertenece a la organización…) gana sobre el texto fijo.
  const serverMessage = mail.resend_blocked_message?.trim() || null
  if (blockedReason === 'NOT_RESENDABLE') {
    return <p className="text-sm text-muted-foreground">{serverMessage ?? RESEND_BLOCKED_MESSAGE.NOT_RESENDABLE}</p>
  }

  const disabledReason = blockedReason
    ? (serverMessage ?? RESEND_BLOCKED_MESSAGE[blockedReason] ?? 'Este correo no se puede reenviar.')
    : !mail.can_resend
      ? (serverMessage ?? 'Este correo no se puede reenviar.')
      : null
  const address = mail.resend_address?.trim() || mail.recipient_email
  const addressChanged = address.toLowerCase() !== mail.recipient_email.toLowerCase()

  async function confirm() {
    setIsWorking(true)
    setDialogError(null)
    try {
      const result = await resendMail(mail.uuid)
      setOpen(false)
      onResent(result.uuid)
    } catch (error) {
      const rejection = mailHistoryRejectionOf(error)
      // El mensaje del servidor es el más concreto; el texto fijo por código solo si no viene.
      setDialogError(rejection?.message || blockedMessage(rejection?.code) || (error instanceof Error ? error.message : 'No se pudo reenviar el correo.'))
    } finally {
      setIsWorking(false)
    }
  }

  return (
    <div className="flex flex-col items-start gap-1.5">
      <Button
        type="button"
        variant="outline"
        disabled={disabledReason !== null}
        aria-describedby={disabledReason ? reasonId : undefined}
        onClick={() => {
          setDialogError(null)
          setOpen(true)
        }}
      >
        <RotateCwIcon aria-hidden="true" />
        Reenviar
      </Button>
      {disabledReason && (
        <p id={reasonId} className="text-sm text-muted-foreground">
          {disabledReason}
        </p>
      )}

      <AlertDialog open={open} onOpenChange={(next) => !isWorking && setOpen(next)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>¿Reenviar este correo?</AlertDialogTitle>
            <AlertDialogDescription>
              {`Se enviará de nuevo a ${address} con el mismo contenido. Queda como un envío nuevo enlazado a este, con su propia evidencia; este registro no cambia.`}
            </AlertDialogDescription>
            {addressChanged && (
              <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">
                {`El usuario cambió su correo; se enviará a la dirección actual (antes: ${mail.recipient_email}).`}
              </p>
            )}
          </AlertDialogHeader>
          {dialogError && (
            <p role="alert" className="text-sm text-destructive">
              {dialogError}
            </p>
          )}
          <AlertDialogFooter>
            <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
            <AlertDialogAction disabled={isWorking} onClick={() => void confirm()}>
              Reenviar
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  )
}
