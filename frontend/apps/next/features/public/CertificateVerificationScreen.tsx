'use client'

import { useEffect, useId, useState } from 'react'
import { CheckCircle2, CircleAlert, Clock, SearchX, XCircle } from 'lucide-react'
import { Card, CardContent, CardHeader } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { RateLimitError } from 'app/lib/api-client'
import {
  CertificateNotFoundError,
  verifyCertificate,
  type PublicCertificateStatus,
  type PublicCertificateVerification,
} from 'app/features/public/certificateVerificationApi'
import { formatDate } from '@/features/admin/certificates/certificateFormat'
import { formatKg } from '@/features/admin/unload-receptions/receptionFormat'
import { cn } from '@/lib/utils'

type StatusKey = PublicCertificateStatus | 'NOT_FOUND'

const STATUS: Record<StatusKey, { title: string; description: string; className: string; Icon: typeof CheckCircle2 }> = {
  VALID: {
    title: 'Certificado vigente',
    description: 'Este certificado fue emitido en EcoLink y es válido.',
    className: 'border-emerald-600/60 bg-emerald-50 text-emerald-900 dark:border-emerald-500/60 dark:bg-emerald-950/40 dark:text-emerald-100',
    Icon: CheckCircle2,
  },
  REVOKED: {
    title: 'Certificado revocado',
    description: 'El gestor revocó este certificado: ya no es válido para amparar los residuos.',
    className: 'border-destructive/60 bg-destructive/10 text-destructive',
    Icon: XCircle,
  },
  REPLACED: {
    title: 'Certificado reemplazado',
    description: 'Este certificado fue revocado y reemplazado por una versión nueva, que es la válida.',
    className: 'border-amber-500/70 bg-amber-50 text-amber-900 dark:border-amber-500/60 dark:bg-amber-950/40 dark:text-amber-100',
    Icon: CircleAlert,
  },
  EXPIRED: {
    title: 'Certificado vencido',
    description: 'El certificado fue emitido, pero ya pasó su fecha de vencimiento.',
    className: 'border-amber-500/70 bg-amber-50 text-amber-900 dark:border-amber-500/60 dark:bg-amber-950/40 dark:text-amber-100',
    Icon: Clock,
  },
  NOT_FOUND: {
    title: 'Certificado no encontrado',
    description:
      'El código de verificación no corresponde a ningún certificado emitido. Revise que el enlace o el código QR esté completo.',
    className: 'border-border bg-muted text-foreground',
    Icon: SearchX,
  },
}

/** `replaced_by_url` viene del backend; solo se enlaza si es http(s). */
function safeHttpUrl(value: string | null): string | null {
  if (!value) return null
  try {
    const url = new URL(value)
    return url.protocol === 'https:' || url.protocol === 'http:' ? url.toString() : null
  } catch {
    return null
  }
}

function StatusBanner({ status, children }: { status: StatusKey; children?: React.ReactNode }) {
  const { title, description, className, Icon } = STATUS[status]
  const titleId = useId()
  return (
    <div role="status" aria-labelledby={titleId} data-state={status} className={cn('flex gap-3 rounded-lg border p-4', className)}>
      <Icon aria-hidden="true" className="mt-0.5 size-6 shrink-0" />
      <div className="flex flex-col gap-1">
        <p id={titleId} className="text-base font-semibold">
          {title}
        </p>
        <p className="text-sm">{description}</p>
        {children}
      </div>
    </div>
  )
}

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-0.5">
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd className="text-sm font-medium break-words">{children}</dd>
    </div>
  )
}

type State =
  | { kind: 'loading' }
  | { kind: 'found'; data: PublicCertificateVerification }
  | { kind: 'not_found' }
  | { kind: 'rate_limited'; seconds: number }
  | { kind: 'error'; message: string }

/**
 * Spec 021 (T037, US4, FR-023–FR-025, contracts §9): verificación pública del
 * QR de un certificado. Sin sesión: solo `verifyCertificate` (GET público con
 * `credentials: 'omit'`); no usa `useAuth`/`useRequireAuth`. Estados Vigente,
 * Revocado, Reemplazado (con enlace a la versión vigente), Vencido y No
 * encontrado (mismo mensaje para cualquier token inválido o borrador); 429 con
 * mensaje de esperar. Solo los datos mínimos del contrato (sin NIT,
 * direcciones ni personas). Sin frame de Figma.
 */
export function CertificateVerificationScreen({ token }: { token: string }) {
  const [state, setState] = useState<State>({ kind: 'loading' })

  useEffect(() => {
    let cancelled = false
    setState({ kind: 'loading' })
    verifyCertificate(token)
      .then((data) => {
        if (!cancelled) setState({ kind: 'found', data })
      })
      .catch((error) => {
        if (cancelled) return
        if (error instanceof CertificateNotFoundError) setState({ kind: 'not_found' })
        else if (error instanceof RateLimitError) setState({ kind: 'rate_limited', seconds: error.retryAfterSeconds })
        else setState({ kind: 'error', message: error instanceof Error ? error.message : 'No pudimos verificar el certificado.' })
      })
    return () => {
      cancelled = true
    }
  }, [token])

  return (
    <div className="flex w-full max-w-3xl flex-col gap-4">
      <h1 className="text-xl font-semibold">Verificación de certificado</h1>

      {state.kind === 'loading' && <EcoLinkSpinner />}

      {state.kind === 'not_found' && <StatusBanner status="NOT_FOUND" />}

      {state.kind === 'rate_limited' && (
        <p className="rounded-lg border border-amber-500/70 bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-100" role="alert">
          {`Se hicieron demasiadas consultas. Espere unos ${state.seconds} segundos y vuelva a intentarlo.`}
        </p>
      )}

      {state.kind === 'error' && (
        <p className="rounded-lg border border-destructive/60 bg-destructive/10 p-4 text-sm text-destructive" role="alert">
          {state.message}
        </p>
      )}

      {state.kind === 'found' && <VerificationResult data={state.data} />}
    </div>
  )
}

function VerificationResult({ data }: { data: PublicCertificateVerification }) {
  const replacedByUrl = data.status === 'REPLACED' ? safeHttpUrl(data.replaced_by_url) : null
  return (
    <>
      <StatusBanner status={data.status}>
        {replacedByUrl && (
          <a href={replacedByUrl} className="text-sm font-medium text-blue-700 underline underline-offset-4 dark:text-blue-400">
            Ver el certificado vigente
          </a>
        )}
      </StatusBanner>

      <Card>
        <CardHeader>
          <p className="text-xs text-muted-foreground">Certificado de tratamiento y disposición final</p>
          <h2 className="text-lg font-semibold">{data.certificate_code}</h2>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Field label="Generador">{data.generator_name}</Field>
            <Field label="Gestor que emite">{data.gestor_name}</Field>
            <Field label="Emitido el">{formatDate(data.issued_at)}</Field>
            <Field label="Vence el">{formatDate(data.expires_at)}</Field>
          </dl>

          <div className="overflow-x-auto rounded-lg border border-border">
            <Table aria-label="Residuos certificados">
              <TableHeader>
                <TableRow>
                  <TableHead>Residuo</TableHead>
                  <TableHead className="text-right">Cantidad</TableHead>
                  <TableHead>Tratado desde</TableHead>
                  <TableHead>Tratado hasta</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {data.items.map((item, index) => (
                  <TableRow key={`${item.waste_name}-${index}`}>
                    <TableCell>{item.waste_name}</TableCell>
                    <TableCell className="text-right tabular-nums whitespace-nowrap">{formatKg(item.quantity_kg)}</TableCell>
                    <TableCell className="whitespace-nowrap">{formatDate(item.treated_from)}</TableCell>
                    <TableCell className="whitespace-nowrap">{formatDate(item.treated_until)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>
    </>
  )
}
