'use client'

import { useState } from 'react'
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
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { ApiValidationError, ForbiddenError, RateLimitError } from 'app/lib/api-client'
import {
  answerCertificateCorrection,
  certificateRejectionOf,
  enableCertificate,
  requestCertificateCorrection,
  retainCertificate,
} from 'app/features/admin/certificateApi'
import type { CertificateDeliveryStatus, CertificateDetail } from 'app/features/admin/certificateTypes'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { CertificateNoteDialog } from './CertificateNoteDialog'
import { CERTIFICATE_DELIVERY_DESCRIPTION, CERTIFICATE_DELIVERY_LABEL } from './certificateFormat'

export const CERTIFICATE_CHANGED_MESSAGE =
  'Otra persona cambió el certificado mientras lo revisaba. Se cargó la versión vigente; sus cambios sin guardar se descartaron.'
const RATE_LIMIT_MESSAGE = 'Demasiados intentos, espere un momento.'
const FORBIDDEN_MESSAGE = 'No tiene permiso para realizar esta acción.'
// contracts §6: estado de entrega que ya no admite la acción -> recargar.
const STALE_CODES = ['CERTIFICATE_CHANGED', 'INVALID_DELIVERY_STATE', 'NOT_ISSUED']

const DELIVERY_BADGE_CLASS: Record<CertificateDeliveryStatus, string> = {
  PENDING_ENABLEMENT: 'border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200',
  RETAINED: 'border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200',
  CORRECTION_REQUESTED: 'border-destructive text-destructive',
  AVAILABLE: 'border-emerald-600 text-emerald-800 dark:text-emerald-300',
}

type NoteAction = 'retain' | 'request_correction' | 'answer_correction'

const NOTE_ACTIONS: Record<
  NoteAction,
  {
    button: string
    title: string
    description: string
    label: string
    submit: string
    required: string
    notice: string
    call: (uuid: string, params: { expected_version: number; note: string }) => Promise<CertificateDetail>
  }
> = {
  retain: {
    button: 'Retener',
    title: 'Retener el certificado',
    description:
      'El generador seguirá sin ver el certificado. La nota queda en la línea de tiempo; más adelante puede habilitarlo o pedir una corrección.',
    label: 'Nota',
    submit: 'Retener',
    required: 'Escriba la nota.',
    notice: 'Certificado retenido.',
    call: retainCertificate,
  },
  request_correction: {
    button: 'Pedir corrección',
    title: 'Pedir corrección al gestor',
    description:
      'El gestor emisor recibirá la solicitud con este motivo. Lo corrige revocándolo y emitiendo una nueva versión, o responde con una nota. El generador no lo ve mientras tanto.',
    label: 'Motivo de la corrección',
    submit: 'Pedir corrección',
    required: 'Escriba el motivo de la corrección.',
    notice: 'Corrección pedida al gestor.',
    call: requestCertificateCorrection,
  },
  answer_correction: {
    button: 'Responder corrección',
    title: 'Responder la corrección',
    description:
      'Responda sin revocar si no está de acuerdo con la corrección. Con la respuesta, el certificado vuelve a quedar por habilitar para el Subgestor.',
    label: 'Respuesta',
    submit: 'Responder',
    required: 'Escriba la respuesta.',
    notice: 'Corrección respondida. El certificado vuelve a quedar por habilitar.',
    call: answerCertificateCorrection,
  },
}

const NOTE_ORDER: NoteAction[] = ['retain', 'request_correction', 'answer_correction']

type DeliveryAction = 'enable' | NoteAction

/**
 * Estados de entrega desde los que cada acción es válida (espejo de
 * `CertificateDeliveryService::TRANSITIONS`). Se exige ADEMÁS del permiso del
 * backend: hoy `CertificatePolicy::retain` reutiliza `enable` (que admite
 * RETAINED), así que `permissions.retain` llega en true en un retenido y el
 * servicio lo rechazaría con 422 `INVALID_DELIVERY_STATE`.
 */
const ACTION_STATUSES: Record<DeliveryAction, CertificateDeliveryStatus[]> = {
  enable: ['PENDING_ENABLEMENT', 'RETAINED'],
  retain: ['PENDING_ENABLEMENT'],
  request_correction: ['PENDING_ENABLEMENT', 'RETAINED'],
  answer_correction: ['CORRECTION_REQUESTED'],
}

/** Última nota de un evento del tipo dado (solo llega al gestor, Subgestor y staff). */
function lastNote(certificate: CertificateDetail, type: 'RETAINED' | 'CORRECTION_REQUESTED'): string | null {
  for (let index = certificate.timeline.length - 1; index >= 0; index -= 1) {
    const event = certificate.timeline[index]!
    if (event.type === type) return typeof event.detail?.note === 'string' && event.detail.note !== '' ? event.detail.note : null
  }
  return null
}

/**
 * Spec 021 (T029, US2 escenarios 3–5, FR-012–FR-015, contracts §6): entrega
 * del certificado emitido al generador. Muestra el estado de entrega y, según
 * `permissions`, "Habilitar para el generador" (con confirmación), "Retener" y
 * "Pedir corrección" (Subgestor, con nota) y "Responder corrección" (gestor).
 * 409 `CERTIFICATE_CHANGED` y 422 `INVALID_DELIVERY_STATE`/`NOT_ISSUED`
 * llaman a `onStale` para que la pantalla avise y recargue.
 */
export function DeliveryActions({
  certificate,
  onUpdated,
  onStale,
}: {
  certificate: CertificateDetail
  onUpdated: (detail: CertificateDetail, notice: string) => void
  onStale: (message: string) => void
}) {
  const [enabling, setEnabling] = useState(false)
  const [noteAction, setNoteAction] = useState<NoteAction | null>(null)
  const [dialogError, setDialogError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)

  const status = certificate.delivery_status
  if (!status) return null
  const permissions = certificate.permissions
  const allows = (action: DeliveryAction) => permissions[action] && ACTION_STATUSES[action].includes(status)
  const correctionNote = status === 'CORRECTION_REQUESTED' ? lastNote(certificate, 'CORRECTION_REQUESTED') : null
  const retainedNote = status === 'RETAINED' ? lastNote(certificate, 'RETAINED') : null
  const madeAvailable =
    status === 'AVAILABLE' ? [...certificate.timeline].reverse().find((event) => event.type === 'ENABLED') : undefined

  function close() {
    setEnabling(false)
    setNoteAction(null)
    setDialogError(null)
  }

  async function run(action: () => Promise<CertificateDetail>, notice: string) {
    setIsWorking(true)
    setDialogError(null)
    try {
      const detail = await action()
      close()
      onUpdated(detail, notice)
    } catch (error) {
      const rejection = certificateRejectionOf(error)
      if (rejection && STALE_CODES.includes(rejection.code)) {
        close()
        onStale(rejection.code === 'CERTIFICATE_CHANGED' ? CERTIFICATE_CHANGED_MESSAGE : rejection.message)
      } else if (error instanceof RateLimitError) {
        setDialogError(RATE_LIMIT_MESSAGE)
      } else if (error instanceof ForbiddenError) {
        setDialogError(FORBIDDEN_MESSAGE)
      } else if (error instanceof ApiValidationError) {
        setDialogError(error.firstError('note') ?? Object.values(error.errors)[0]?.[0] ?? error.message)
      } else {
        setDialogError(error instanceof Error ? error.message : 'Error inesperado.')
      }
    } finally {
      setIsWorking(false)
    }
  }

  const version = certificate.version
  const current = noteAction ? NOTE_ACTIONS[noteAction] : null

  return (
    <section aria-labelledby="certificate-delivery-title" className="flex flex-col gap-3 rounded-lg border border-border p-4">
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex flex-col gap-1">
          <div className="flex flex-wrap items-center gap-2">
            <h2 id="certificate-delivery-title" className="text-base font-semibold">
              Entrega al generador
            </h2>
            <Badge variant="outline" className={DELIVERY_BADGE_CLASS[status]}>
              {CERTIFICATE_DELIVERY_LABEL[status]}
            </Badge>
          </div>
          <p className="text-sm text-muted-foreground">
            {CERTIFICATE_DELIVERY_DESCRIPTION[status]}
            {madeAvailable && certificate.subgestor ? ` Habilitado el ${formatDateTime(madeAvailable.at)}.` : ''}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {allows('enable') && (
            <Button type="button" disabled={isWorking} onClick={() => setEnabling(true)}>
              Habilitar para el generador
            </Button>
          )}
          {NOTE_ORDER.filter(allows).map((action) => (
            <Button key={action} type="button" variant="outline" disabled={isWorking} onClick={() => setNoteAction(action)}>
              {NOTE_ACTIONS[action].button}
            </Button>
          ))}
        </div>
      </div>

      {(correctionNote || retainedNote) && (
        <div className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
          <span className="font-medium">{correctionNote ? 'Motivo de la corrección: ' : 'Nota de retención: '}</span>
          <span className="break-words whitespace-pre-line">{correctionNote ?? retainedNote}</span>
        </div>
      )}

      <AlertDialog open={enabling} onOpenChange={(open) => !open && !isWorking && close()}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Habilitar para el generador</AlertDialogTitle>
            <AlertDialogDescription>
              El generador podrá ver y descargar el certificado y recibirá un correo. La fecha de habilitación queda registrada.
            </AlertDialogDescription>
          </AlertDialogHeader>
          {dialogError && (
            <p className="text-sm text-destructive" role="alert">
              {dialogError}
            </p>
          )}
          <AlertDialogFooter>
            <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
            <AlertDialogAction
              disabled={isWorking}
              onClick={() =>
                void run(() => enableCertificate(certificate.uuid, { expected_version: version }), 'Certificado habilitado para el generador.')
              }
            >
              Habilitar
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      <CertificateNoteDialog
        open={current !== null}
        title={current?.title ?? ''}
        description={current?.description ?? ''}
        label={current?.label ?? ''}
        submitLabel={current?.submit ?? ''}
        requiredMessage={current?.required ?? ''}
        isWorking={isWorking}
        error={dialogError}
        onCancel={close}
        onSubmit={(note) => {
          if (!current) return
          void run(() => current.call(certificate.uuid, { expected_version: version, note }), current.notice)
        }}
      />
    </section>
  )
}
