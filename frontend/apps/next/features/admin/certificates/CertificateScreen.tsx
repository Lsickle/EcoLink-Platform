'use client'

import Link from 'next/link'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, ForbiddenError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import {
  certificateItemErrorsOf,
  certificateRejectionOf,
  downloadCertificatePdf,
  getCertificate,
  issueCertificate,
  revokeCertificate,
  saveCertificateDraft,
} from 'app/features/admin/certificateApi'
import type { CertificateDetail, CertificateTimelineEvent } from 'app/features/admin/certificateTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { InfoField } from '../conciliations/ConciliationComparison'
import { CertificateItemsForm } from './CertificateItemsForm'
import { CertificateSignDialog, type CertificateSignature } from './CertificateSignDialog'
import { RevokeDialog } from './RevokeDialog'
import { ThirdPartyCertificatePanel } from './ThirdPartyCertificatePanel'
import { CERTIFICATE_CHANGED_MESSAGE, DeliveryActions } from './DeliveryActions'
import {
  CERTIFICATE_TIMELINE_LABEL,
  certificateHref,
  formatDate,
  incompleteItemIds,
  incompleteItemsMessage,
  initialItemValues,
  localItemErrors,
  todayInBogota,
  type ItemDraftValue,
  type ItemDraftValues,
  type ItemFieldErrors,
} from './certificateFormat'

const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'
const NOT_FOUND_MESSAGE = 'No se encontró el certificado o no tiene acceso a él.'
const NOT_DRAFT_MESSAGE = 'El certificado ya no es un borrador. Se cargó la versión vigente en solo lectura.'
const ITEM_ERRORS_MESSAGE = 'Hay residuos con datos no válidos. Corríjalos y vuelva a guardar.'
const RATE_LIMIT_MESSAGE = 'Demasiados intentos, espere un momento.'
const FORBIDDEN_MESSAGE = 'No tiene permiso para realizar esta acción.'
// T034 (contracts §7).
const REVOKED_NOTICE = 'Certificado revocado. Se generó un borrador nuevo para la misma solicitud.'
/** §7: `replaced_by` null = la solicitud no está lista; el borrador nuevo llega después. */
const REVOKED_PENDING_NOTICE = 'Certificado revocado.'
/**
 * `replaced_by` también es null cuando la nueva versión existe pero el actor
 * no la ve (p. ej. el generador mientras es borrador): texto neutro.
 */
const NEW_VERSION_PENDING = 'La nueva versión aparecerá aquí cuando esté disponible.'
const EXPIRED_MESSAGE = 'El certificado está vencido y ya no se puede revocar.'
const NOT_ISSUED_MESSAGE = 'El certificado ya no está emitido (pudo haber sido revocado). Se cargó la versión vigente.'

/**
 * T034: el motivo de la revocación sale del evento REVOKED de la línea de
 * tiempo (`detail.reason`; `detail.note` de respaldo). §2 no tiene un campo
 * propio para el motivo (ver flag del T034).
 */
function revocationReasonOf(detail: CertificateDetail): string | null {
  for (let index = detail.timeline.length - 1; index >= 0; index -= 1) {
    const event = detail.timeline[index]!
    if (event.type !== 'REVOKED') continue
    const raw = event.detail?.reason ?? event.detail?.note
    return typeof raw === 'string' && raw.trim() !== '' ? raw : null
  }
  return null
}

/**
 * Contracts §8 (`ThirdPartyCertificatePolicy::isPartyOf`): ven el certificado
 * del tercero el staff, el generador, su matriz, el Subgestor y la
 * transportadora; el gestor emisor como tal no es parte (404). El detalle no
 * trae `perspective`, así que se deduce de la organización del actor: solo
 * se omite cuando es el gestor emisor y no es además generador ni Subgestor.
 * Limitación: un gestor emisor que también fue transportadora de un descargue
 * externo no ve el panel aquí (lo ve en la pestaña de la bandeja).
 */
function seesThirdPartyCertificates(
  detail: CertificateDetail,
  user: { is_platform_staff?: boolean; tenant_organization_id?: number | null } | null
): boolean {
  if (!user) return false
  if (user.is_platform_staff) return true
  const organizationId = user.tenant_organization_id
  if (organizationId == null) return true
  if (organizationId === detail.generator.id || organizationId === detail.subgestor?.id) return true
  return organizationId !== detail.gestor.id
}

function errorText(error: unknown): string {
  if (error instanceof NotFoundError) return NOT_FOUND_MESSAGE
  if (error instanceof RateLimitError) return RATE_LIMIT_MESSAGE
  if (error instanceof ForbiddenError) return FORBIDDEN_MESSAGE
  const rejection = certificateRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function timelineActorText(event: CertificateTimelineEvent): string {
  const user = event.user?.name ?? 'El sistema'
  const organization = event.organization?.name
  return organization ? `${user} (${organization})` : user
}

function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}

function nullable(value: string): string | null {
  const trimmed = value.trim()
  return trimmed === '' ? null : trimmed
}

/**
 * Spec 021 (T021, US1 escenarios 3–5, FR-005–FR-011; T029, US2): detalle de
 * un certificado (`certificates.read`).
 *   - Borrador con `permissions.edit`: residuos editables y "Guardar"
 *     (FR-005, aunque falten fechas); con `permissions.sign`, "Firmar y
 *     emitir" (FR-007), que exige el borrador guardado y las fechas
 *     completas (FR-006) y abre la firma en pantalla.
 *   - 422 por ítem (`errors["items.N.campo"]`, N = índice enviado), 422
 *     `INCOMPLETE_DATES` (resalta los ítems), `INVALID_SIGNATURE` (junto al
 *     lienzo), `NOT_DRAFT` y 409 `CERTIFICATE_CHANGED` (FR-011) recargan.
 *   - Emitido o revocado: solo lectura con número, fechas, firmante y
 *     "Descargar PDF" (`permissions.download`, FR-019 lo registra el backend).
 *   - Entrega (T029): `DeliveryActions` mientras está emitido.
 *   - Revocación (T034, US3, FR-020/FR-021): con `permissions.revoke`,
 *     `RevokeDialog`; el revocado muestra el motivo y el enlace a la nueva
 *     versión (`replaced_by`), y la nueva avisa "Reemplaza al …".
 * Sin frame de Figma: mismo lenguaje que la distribución de pesos (spec 020).
 */
export function CertificateScreen({ uuid }: { uuid: string }) {
  const { isAuthorized, user } = useRequireAuth('certificates.read')
  const [certificate, setCertificate] = useState<CertificateDetail | null>(null)
  const [values, setValues] = useState<ItemDraftValues>({})
  const [isDirty, setIsDirty] = useState(false)
  const [serverErrors, setServerErrors] = useState<Record<number, ItemFieldErrors>>({})
  const [highlightedIds, setHighlightedIds] = useState<number[]>([])
  const [loadError, setLoadError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [signing, setSigning] = useState(false)
  const [signatureError, setSignatureError] = useState<string | null>(null)
  const [signError, setSignError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const [downloadError, setDownloadError] = useState<string | null>(null)
  const [revoking, setRevoking] = useState(false)
  const [revokeError, setRevokeError] = useState<string | null>(null)
  const today = useMemo(() => todayInBogota(), [])

  const show = useCallback((detail: CertificateDetail) => {
    setCertificate(detail)
    setValues(initialItemValues(detail.items))
    setIsDirty(false)
    setServerErrors({})
    setHighlightedIds([])
  }, [])

  const load = useCallback(async () => {
    try {
      show(await getCertificate(uuid))
      setLoadError(null)
    } catch (error) {
      setLoadError(errorText(error))
    }
  }, [uuid, show])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  if (!isAuthorized || (!certificate && !loadError)) return <EcoLinkSpinner />
  if (!certificate) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const current = certificate
  const isDraft = current.status.code === 'DRAFT'
  const isIssued = current.status.code === 'ISSUED'
  const isRevoked = current.status.code === 'REVOKED'
  const editable = isDraft && current.permissions.edit
  const canSign = isDraft && current.permissions.sign
  const hasLocalErrors = editable && Object.keys(localItemErrors(current.items, values, today)).length > 0
  const title = current.certificate_code ?? 'Borrador'

  function namesOf(ids: number[]): string {
    return current.items
      .filter((item) => ids.includes(item.id))
      .map((item) => item.waste.name ?? `Residuo ${item.waste.id}`)
      .join(', ')
  }

  function handleChange(id: number, patch: Partial<ItemDraftValue>) {
    setValues((previous) => ({ ...previous, [id]: { ...previous[id]!, ...patch } }))
    setIsDirty(true)
    setHighlightedIds((previous) => previous.filter((candidate) => candidate !== id))
    setServerErrors((previous) => {
      if (!(id in previous)) return previous
      const next = { ...previous }
      const fields = { ...next[id] }
      for (const key of Object.keys(patch)) delete fields[key as keyof ItemFieldErrors]
      next[id] = fields
      return next
    })
  }

  /** 409/NOT_DRAFT recargan; 422 por ítem se reparte por id. `true` si lo manejó. */
  function handleCommonError(error: unknown): boolean {
    const rejection = certificateRejectionOf(error)
    if (rejection?.code === 'CERTIFICATE_CHANGED' || rejection?.code === 'NOT_DRAFT') {
      setSigning(false)
      setNotice(rejection.code === 'CERTIFICATE_CHANGED' ? CERTIFICATE_CHANGED_MESSAGE : NOT_DRAFT_MESSAGE)
      void load()
      return true
    }
    if (rejection?.code === 'INCOMPLETE_DATES') {
      const ids = rejection.incomplete_items ?? []
      setSigning(false)
      setHighlightedIds(ids)
      setActionError(ids.length > 0 ? incompleteItemsMessage(namesOf(ids)) : rejection.message)
      return true
    }
    const byIndex = certificateItemErrorsOf(error)
    if (Object.keys(byIndex).length > 0) {
      const byId: Record<number, ItemFieldErrors> = {}
      for (const [index, fields] of Object.entries(byIndex)) {
        const item = current.items[Number(index)]
        if (item) byId[item.id] = fields as ItemFieldErrors
      }
      setSigning(false)
      setServerErrors(byId)
      setActionError(ITEM_ERRORS_MESSAGE)
      return true
    }
    return false
  }

  async function save() {
    setIsWorking(true)
    setActionError(null)
    setNotice(null)
    try {
      const detail = await saveCertificateDraft(uuid, {
        expected_version: current.version,
        items: current.items.map((item) => {
          const value = values[item.id]!
          return {
            id: item.id,
            disposal_method: nullable(value.disposal_method),
            treated_from: nullable(value.treated_from),
            treated_until: nullable(value.treated_until),
          }
        }),
      })
      show(detail)
      setNotice('Borrador guardado.')
    } catch (error) {
      if (!handleCommonError(error)) setActionError(errorText(error))
    } finally {
      setIsWorking(false)
    }
  }

  function startSigning() {
    setActionError(null)
    setNotice(null)
    const missing = incompleteItemIds(current.items, values)
    if (missing.length > 0) {
      setHighlightedIds(missing)
      setActionError(incompleteItemsMessage(namesOf(missing)))
      return
    }
    setSignatureError(null)
    setSignError(null)
    setSigning(true)
  }

  async function sign(signature: CertificateSignature) {
    setIsWorking(true)
    setSignatureError(null)
    setSignError(null)
    try {
      const detail = await issueCertificate(uuid, { expected_version: current.version, ...signature })
      show(detail)
      setSigning(false)
      setNotice(detail.certificate_code ? `Certificado emitido con el número ${detail.certificate_code}.` : 'Certificado emitido.')
    } catch (error) {
      const rejection = certificateRejectionOf(error)
      if (rejection?.code === 'INVALID_SIGNATURE') {
        setSignatureError(rejection.message)
      } else if (!handleCommonError(error)) {
        setSignError(errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  async function download() {
    setDownloadError(null)
    try {
      const file = await downloadCertificatePdf(uuid)
      saveBlob(file.blob, file.filename)
    } catch (error) {
      setDownloadError(errorText(error))
    }
  }

  // T034 (FR-020/FR-021, contracts §7): 409, NOT_ISSUED y EXPIRED cierran
  // el diálogo y recargan; la validación del motivo, 403 y 429 quedan dentro.
  async function revoke(reason: string) {
    setIsWorking(true)
    setRevokeError(null)
    setNotice(null)
    setActionError(null)
    try {
      const revoked = await revokeCertificate(uuid, { expected_version: current.version, reason })
      show(revoked)
      setRevoking(false)
      setNotice(revoked.replaced_by ? REVOKED_NOTICE : REVOKED_PENDING_NOTICE)
    } catch (error) {
      const rejection = certificateRejectionOf(error)
      if (rejection && ['CERTIFICATE_CHANGED', 'NOT_ISSUED', 'EXPIRED'].includes(rejection.code)) {
        setRevoking(false)
        setNotice(
          rejection.code === 'CERTIFICATE_CHANGED'
            ? CERTIFICATE_CHANGED_MESSAGE
            : rejection.code === 'EXPIRED'
              ? EXPIRED_MESSAGE
              : NOT_ISSUED_MESSAGE
        )
        void load()
      } else {
        setRevokeError(error instanceof ApiValidationError ? (error.firstError('reason') ?? errorText(error)) : errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  const canRevoke = isIssued && current.permissions.revoke
  const showThirdParty = !isDraft && seesThirdPartyCertificates(current, user)
  const revocationReason = isRevoked ? revocationReasonOf(current) : null
  const signer = current.signer
  const signerDocument = signer ? [signer.document_type, signer.document_number].filter(Boolean).join(' ') : ''

  return (
    <div className="flex flex-col gap-4">
      {notice && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="status">
          {notice}
        </p>
      )}

      {isRevoked && (
        <div className="flex flex-col gap-1 rounded-lg border border-destructive/50 bg-destructive/5 p-4 text-sm" role="note">
          <p className="font-semibold text-destructive">Certificado revocado</p>
          <p className="text-muted-foreground">Se conserva para consulta; ya no ampara los residuos de esta solicitud.</p>
          {revocationReason && <p className="break-words whitespace-pre-line">{`Motivo: ${revocationReason}`}</p>}
          {current.replaced_by ? (
            <Link href={certificateHref(current.replaced_by.uuid)} className={LINK_CLASS}>
              Ver la nueva versión
            </Link>
          ) : (
            <p className="text-muted-foreground">{NEW_VERSION_PENDING}</p>
          )}
        </div>
      )}

      <section aria-labelledby="certificate-title">
        <Card>
          <CardHeader className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <h2 id="certificate-title" className="text-lg font-semibold">
              {title}
            </h2>
            <div className="flex flex-wrap gap-2">
              <Badge variant={isRevoked ? 'destructive' : isIssued ? 'default' : 'outline'}>{current.status.name}</Badge>
              <Badge variant="secondary">{`Versión ${current.version_number}`}</Badge>
              {current.is_expired && <Badge variant="destructive">Vencido</Badge>}
              {canRevoke && (
                <Button
                  type="button"
                  size="sm"
                  variant="destructive"
                  onClick={() => {
                    setRevokeError(null)
                    setRevoking(true)
                  }}
                >
                  Revocar certificado…
                </Button>
              )}
            </div>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <InfoField label="Generador">{current.generator.name ?? '—'}</InfoField>
              <InfoField label="Sede">{current.branch.name ?? '—'}</InfoField>
              <InfoField label="Solicitud de servicio">{current.service_request.code ?? '—'}</InfoField>
              <InfoField label="Gestor emisor">{current.gestor.name ?? '—'}</InfoField>
              <InfoField label="Subgestor">{current.subgestor?.name ?? 'Sin Subgestor'}</InfoField>
              <InfoField label="Emitido el">{formatDateTime(current.issued_at)}</InfoField>
              <InfoField label="Vence el">{formatDate(current.expires_at)}</InfoField>
            </div>
            {current.replaces && (
              <p className="text-sm">
                {'Reemplaza al certificado revocado '}
                <Link href={certificateHref(current.replaces.uuid)} className={LINK_CLASS}>
                  {current.replaces.certificate_code ?? 'anterior'}
                </Link>
              </p>
            )}
          </CardContent>
        </Card>
      </section>

      {isIssued && (
        <DeliveryActions
          certificate={current}
          onUpdated={(detail, message) => {
            show(detail)
            setNotice(message)
          }}
          onStale={(message) => {
            setNotice(message)
            void load()
          }}
        />
      )}

      {!isDraft && (signer || current.permissions.download) && (
        <section aria-labelledby="certificate-signer-title" className="flex flex-col gap-3 rounded-lg border border-border p-4">
          <h2 id="certificate-signer-title" className="text-base font-semibold">
            Firma del responsable técnico
          </h2>
          {signer && (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <InfoField label="Firmó">{signer.name ?? '—'}</InfoField>
              <InfoField label="Documento">{signerDocument || '—'}</InfoField>
              <InfoField label="Firmado el">{formatDateTime(signer.signed_at ?? null)}</InfoField>
            </div>
          )}
          {current.permissions.download && (
            <div>
              <Button type="button" onClick={() => void download()}>
                Descargar PDF
              </Button>
            </div>
          )}
          {downloadError && (
            <p className="text-sm text-destructive" role="alert">
              {downloadError}
            </p>
          )}
        </section>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Residuos certificados</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {editable && (
            <p className="text-sm text-muted-foreground">
              Indique la fecha de tratamiento de cada residuo (desde–hasta): no puede ser anterior a la recepción en planta ni futura. Puede
              ajustar el método de disposición final.
            </p>
          )}
          <CertificateItemsForm
            items={current.items}
            values={values}
            onChange={handleChange}
            today={today}
            readOnly={!editable}
            serverErrors={serverErrors}
            highlightedIds={highlightedIds}
            disabled={isWorking}
          />

          {actionError && (
            <p className="text-sm text-destructive" role="alert">
              {actionError}
            </p>
          )}

          {(editable || canSign) && (
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-end">
              {isDirty && <p className="text-sm text-amber-700 sm:mr-auto dark:text-amber-400">Hay cambios sin guardar.</p>}
              {isDirty && canSign && <p className="text-xs text-muted-foreground">Guarde el borrador antes de firmar.</p>}
              {editable && (
                <Button type="button" variant="outline" disabled={isWorking || !isDirty || hasLocalErrors} onClick={() => void save()}>
                  Guardar
                </Button>
              )}
              {canSign && (
                <Button type="button" disabled={isWorking || isDirty || hasLocalErrors} onClick={startSigning}>
                  Firmar y emitir…
                </Button>
              )}
            </div>
          )}
        </CardContent>
      </Card>

      {showThirdParty && (
        // T040 (US5, FR-027): certificados del tercero de la misma solicitud
        // (gestor externo). Solo lectura; se oculta si no hay o no son visibles.
        <ThirdPartyCertificatePanel
          serviceRequest={current.service_request}
          canUpload={false}
          hideWhenEmpty
          title="Certificados del tercero"
        />
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Línea de tiempo</CardTitle>
        </CardHeader>
        <CardContent>
          {current.timeline.length === 0 ? (
            <p className="text-sm text-muted-foreground">Todavía no hay eventos registrados.</p>
          ) : (
            <ol aria-label="Línea de tiempo" className="flex flex-col gap-3 border-l border-border pl-4">
              {current.timeline.map((event, index) => {
                const note = typeof event.detail?.note === 'string' && event.detail.note !== '' ? event.detail.note : null
                return (
                  <li key={`${event.type}-${event.at}-${index}`} className="relative flex flex-col gap-0.5 text-sm">
                    <span aria-hidden="true" className="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-background bg-primary" />
                    <span className="font-medium">{CERTIFICATE_TIMELINE_LABEL[event.type] ?? event.type}</span>
                    {note && <span className="break-words whitespace-pre-line">{`Nota: ${note}`}</span>}
                    <span className="text-muted-foreground">{`${timelineActorText(event)} · ${formatDateTime(event.at)}`}</span>
                  </li>
                )
              })}
            </ol>
          )}
        </CardContent>
      </Card>

      {canRevoke && (
        <RevokeDialog
          open={revoking}
          certificateCode={current.certificate_code}
          isWorking={isWorking}
          error={revokeError}
          onCancel={() => setRevoking(false)}
          onSubmit={(reason) => void revoke(reason)}
        />
      )}

      {canSign && (
        <CertificateSignDialog
          open={signing}
          isWorking={isWorking}
          defaultSignerName={user?.person?.full_name ?? ''}
          signatureError={signatureError}
          error={signError}
          onCancel={() => setSigning(false)}
          onSubmit={(signature) => void sign(signature)}
        />
      )}
    </div>
  )
}
