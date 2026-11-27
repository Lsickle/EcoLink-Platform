'use client'

import Link from 'next/link'
import { useEffect, useState } from 'react'
import { ArrowLeftIcon, ShieldIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { formatAbsoluteDateTime } from '@/features/notifications/notificationFormat'
import { fetchMailHistoryHtml, getMailHistoryEntry } from 'app/features/admin/mailHistoryApi'
import { MAIL_CATEGORY_LABEL, type MailHistoryDetail } from 'app/features/admin/mailHistoryTypes'
import { NotFoundError } from 'app/lib/api-client'
import { useRequireAuth } from 'app/provider/auth'
import { DeliveryTimeline } from './DeliveryTimeline'
import { MailStatusBadge } from './MailStatusBadge'
import { ResendMailButton } from './ResendMailButton'
import { ACCOUNT_MASK_NOTICE, HTML_RETENTION_NOTICE, MAIL_HISTORY_PATH, formatBytes, mailHistoryHref, mailHtmlDocument, shortHash } from './mailHistoryFormat'

const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'
const NOT_FOUND_MESSAGE = 'Este correo no existe.'

function errorText(error: unknown, fallback: string): string {
  if (error instanceof NotFoundError) return NOT_FOUND_MESSAGE
  return error instanceof Error ? error.message : fallback
}

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex min-w-0 flex-col gap-0.5">
      <dt className="text-xs font-medium text-muted-foreground">{label}</dt>
      <dd className="text-sm break-words">{children}</dd>
    </div>
  )
}

/** contracts §3: el HTML guardado, a pedido, en un `<iframe sandbox="">` sin scripts. */
function HtmlPreview({ uuid }: { uuid: string }) {
  const [html, setHtml] = useState<string | null>(null)
  const [visible, setVisible] = useState(false)
  const [isLoading, setIsLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function show() {
    setError(null)
    if (html !== null) {
      setVisible(true)
      return
    }
    setIsLoading(true)
    try {
      setHtml(await fetchMailHistoryHtml(uuid))
      setVisible(true)
    } catch (caught) {
      setError(caught instanceof NotFoundError ? 'Este correo no tiene la versión con formato guardada.' : errorText(caught, 'No se pudo cargar el correo.'))
    } finally {
      setIsLoading(false)
    }
  }

  return (
    <div className="flex flex-col gap-2">
      <div>
        {visible ? (
          <Button type="button" variant="outline" size="sm" onClick={() => setVisible(false)}>
            Ocultar el correo
          </Button>
        ) : (
          <Button type="button" variant="outline" size="sm" disabled={isLoading} onClick={() => void show()}>
            {isLoading ? 'Cargando…' : 'Ver el correo tal como salió'}
          </Button>
        )}
      </div>
      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}
      {visible && html !== null && (
        // `sandbox=""` sin permisos: sin scripts, formularios, popups ni mismo
        // origen. `srcDoc` en vez de `src`: ver `fetchMailHistoryHtml()`.
        <iframe
          title="Correo tal como salió"
          sandbox=""
          referrerPolicy="no-referrer"
          srcDoc={mailHtmlDocument(html)}
          className="h-[36rem] w-full rounded-md border bg-white"
        />
      )}
    </div>
  )
}

/**
 * Spec 024 (T013, US2, FR-002, FR-003, FR-008, contracts §2–§3; T016, US3,
 * §4): detalle de un correo del historial (`/admin/mail-history/[uuid]`),
 * solo staff con `notifications.history.read`.
 *   - Asunto, estado, destinatario, organización, tipo, categoría, fecha,
 *     intentos y último error.
 *   - Cuenta y seguridad: aviso de que enlaces y códigos se ocultan
 *     (FR-003); sin vista HTML (la API solo la guarda en avisos de negocio).
 *   - Texto del correo; HTML a pedido en un iframe `sandbox` (solo BUSINESS
 *     con `html_available`).
 *   - Adjuntos (nombre, tipo, tamaño, huella abreviada), línea de tiempo de
 *     la evidencia y enlaces al original y a los reenvíos.
 *   - "Reenviar" (T016) con confirmación; tras el 202 se avisa con enlace a
 *     la entrada nueva y se recarga el detalle (aparece en "Reenvíos").
 * Sin frame de Figma: mismo lenguaje que "Notificaciones" (spec 023).
 */
export function MailHistoryDetailScreen({ uuid }: { uuid: string }) {
  const { isAuthorized } = useRequireAuth('notifications.history.read', { requirePlatformStaff: true })
  const [mail, setMail] = useState<MailHistoryDetail | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [resentUuid, setResentUuid] = useState<string | null>(null)

  const [reloadKey, setReloadKey] = useState(0)

  // Otro correo (p. ej. "Ver el envío nuevo") remonta la pantalla: la página la monta con `key={uuid}`.
  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    getMailHistoryEntry(uuid)
      .then((detail) => {
        if (cancelled) return
        setMail(detail)
        setError(null)
      })
      .catch((caught) => {
        if (!cancelled) setError(errorText(caught, 'No se pudo cargar el correo.'))
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, uuid, reloadKey])

  if (!isAuthorized) return <EcoLinkSpinner />

  const backLink = (
    <Link href={MAIL_HISTORY_PATH} className={`inline-flex items-center gap-1 text-sm ${LINK_CLASS}`}>
      <ArrowLeftIcon aria-hidden="true" className="size-4" />
      Volver al historial
    </Link>
  )

  if (!mail) {
    return (
      <div className="flex flex-col gap-4">
        {backLink}
        {error ? (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        ) : (
          <EcoLinkSpinner />
        )}
      </div>
    )
  }

  const isAccount = mail.category === 'ACCOUNT'
  const hasRelated = mail.parent !== null || mail.resends.length > 0

  return (
    <div className="flex min-w-0 flex-col gap-4">
      {backLink}

      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex min-w-0 flex-col gap-1.5">
          <h2 className="text-lg font-semibold break-words">{mail.subject}</h2>
          <div className="flex flex-wrap items-center gap-1.5">
            <MailStatusBadge status={mail.status} />
            {mail.is_resend && <Badge variant="outline">Reenvío</Badge>}
          </div>
        </div>
        <ResendMailButton
          mail={mail}
          onResent={(newUuid) => {
            setResentUuid(newUuid)
            setReloadKey((value) => value + 1)
          }}
        />
      </div>

      {resentUuid && (
        <div role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-100">
          El reenvío quedó en cola.{' '}
          <Link href={mailHistoryHref(resentUuid)} className={LINK_CLASS}>
            Ver el envío nuevo
          </Link>
        </div>
      )}

      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}

      {isAccount && (
        <div role="note" className="flex gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100">
          <ShieldIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
          <p>{ACCOUNT_MASK_NOTICE}</p>
        </div>
      )}

      <Card>
        <CardContent>
          <section aria-label="Datos del correo">
            <dl className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
              <Field label="Destinatario">
                <span className="flex flex-col">
                  {mail.recipient_user && <span>{mail.recipient_user.name}</span>}
                  <span className={mail.recipient_user ? 'text-muted-foreground' : undefined}>{mail.recipient_email}</span>
                </span>
              </Field>
              <Field label="Organización">{mail.organization ? mail.organization.name : <span className="text-muted-foreground">Sin organización</span>}</Field>
              <Field label="Tipo de correo">
                <span className="flex flex-col">
                  <span>{mail.mail_type_label}</span>
                  <span className="text-muted-foreground">{MAIL_CATEGORY_LABEL[mail.category] ?? mail.category}</span>
                </span>
              </Field>
              <Field label="Fecha">
                <time dateTime={mail.created_at}>{formatAbsoluteDateTime(mail.created_at)}</time>
              </Field>
              <Field label="Intentos">{mail.attempts}</Field>
              {mail.last_error && (
                <Field label="Último error">
                  <span className="text-destructive">{mail.last_error}</span>
                </Field>
              )}
            </dl>
          </section>
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="flex min-w-0 flex-col gap-4 lg:col-span-2">
          <Card>
            <CardHeader>
              <CardTitle id="mail-text-heading">Texto del correo</CardTitle>
            </CardHeader>
            <CardContent>
              <section aria-labelledby="mail-text-heading" className="flex flex-col gap-3">
                <pre className="max-h-[32rem] overflow-auto rounded-md bg-muted p-3 font-sans text-sm whitespace-pre-wrap break-words">{mail.text_body}</pre>
                {!isAccount && (mail.html_available ? <HtmlPreview uuid={mail.uuid} /> : <p className="text-xs text-muted-foreground">{HTML_RETENTION_NOTICE}</p>)}
              </section>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle id="mail-attachments-heading">Adjuntos</CardTitle>
            </CardHeader>
            <CardContent>
              <section aria-labelledby="mail-attachments-heading">
                {mail.attachments.length === 0 ? (
                  <p className="text-sm text-muted-foreground">Este correo no llevó adjuntos.</p>
                ) : (
                  <div className="overflow-x-auto rounded-lg border">
                    <Table>
                      <TableHeader>
                        <TableRow>
                          <TableHead>Nombre</TableHead>
                          <TableHead>Tipo</TableHead>
                          <TableHead>Tamaño</TableHead>
                          <TableHead>Huella (SHA-256)</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {mail.attachments.map((attachment, index) => (
                          <TableRow key={`${attachment.name}-${index}`}>
                            <TableCell className="min-w-44 whitespace-normal break-all">{attachment.name}</TableCell>
                            <TableCell className="text-sm text-muted-foreground">{attachment.mime || 'Desconocido'}</TableCell>
                            <TableCell className="text-sm whitespace-nowrap tabular-nums">{formatBytes(attachment.size)}</TableCell>
                            <TableCell className="font-mono text-xs">
                              {attachment.sha256 ? <span title={attachment.sha256}>{shortHash(attachment.sha256)}</span> : <span className="text-muted-foreground">Sin huella</span>}
                            </TableCell>
                          </TableRow>
                        ))}
                      </TableBody>
                    </Table>
                  </div>
                )}
              </section>
            </CardContent>
          </Card>
        </div>

        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle>Evidencia de envío</CardTitle>
            </CardHeader>
            <CardContent>
              <DeliveryTimeline deliveries={mail.deliveries} />
            </CardContent>
          </Card>

          {hasRelated && (
            <Card>
              <CardHeader>
                <CardTitle id="mail-related-heading">Envíos relacionados</CardTitle>
              </CardHeader>
              <CardContent>
                <section aria-labelledby="mail-related-heading" className="flex flex-col gap-3 text-sm">
                  {mail.parent && (
                    <Link href={mailHistoryHref(mail.parent.uuid)} className={LINK_CLASS}>
                      {`Envío original del ${formatAbsoluteDateTime(mail.parent.created_at)}`}
                    </Link>
                  )}
                  {mail.resends.length > 0 && (
                    <div className="flex flex-col gap-1.5">
                      <h3 className="text-xs font-medium text-muted-foreground">Reenvíos</h3>
                      <ul className="flex flex-col gap-1.5">
                        {mail.resends.map((resend) => (
                          <li key={resend.uuid} className="flex flex-wrap items-center gap-2">
                            <Link href={mailHistoryHref(resend.uuid)} className={LINK_CLASS}>
                              {`Reenvío del ${formatAbsoluteDateTime(resend.created_at)}`}
                            </Link>
                            <MailStatusBadge status={resend.status} />
                          </li>
                        ))}
                      </ul>
                    </div>
                  )}
                </section>
              </CardContent>
            </Card>
          )}
        </div>
      </div>
    </div>
  )
}
