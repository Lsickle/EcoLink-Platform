'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState } from 'react'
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
} from 'app/features/admin/certificateApi'
import { CERTIFICATE_SIGNATURE_SLOT_LABEL } from 'app/features/admin/certificateTypes'
import type {
  CertificateDetail,
  CertificateSignatureSlot,
  CertificateLotNeed,
  CertificatePendingTreatment,
  CertificateSlotSignature,
  CertificateTimelineEvent,
} from 'app/features/admin/certificateTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { InfoField } from '../conciliations/ConciliationComparison'
import { CertificateItemsForm } from './CertificateItemsForm'
import { CertificateSignDialog, SIGNER_IDENTITY_MESSAGE, type CertificateSignature } from './CertificateSignDialog'
import { RevokeDialog } from './RevokeDialog'
import { ThirdPartyCertificatePanel } from './ThirdPartyCertificatePanel'
import { CERTIFICATE_CHANGED_MESSAGE, DeliveryActions } from './DeliveryActions'
import {
  CERTIFICATE_TIMELINE_LABEL,
  certificateHref,
  TREATMENT_PENDING_LOTS_MESSAGE,
  incompleteItemsMessage,
  issueBlockerText,
  missingItemIds,
  missingLotText,
  pendingItemIds,
  pendingTreatmentText,
} from './certificateFormat'
import { TREATMENTS_PENDING_PATH } from '../treatments/treatmentFormat'

const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'
const NOT_FOUND_MESSAGE = 'No se encontró el certificado o no tiene acceso a él.'
const NOT_DRAFT_MESSAGE = 'El certificado ya no es un borrador. Se cargó la versión vigente en solo lectura.'
// Spec 025 (T016, FR-011, contracts §10).
const TREATMENT_PENDING_MESSAGE = 'No se puede emitir: hay residuos sin tratar.'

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
// Spec 029 (Clarifications 1–2): tres casillas de firma; la última emite.
const DISCARD_NOTE = 'Si cambian los datos del borrador, se descartan las firmas ya hechas.'

const SIGNED_CONTENT_CHANGED_MESSAGE = 'El contenido del certificado cambió (fechas o método de tratamiento); revise y vuelva a firmar.'

/** "A", "A y B", "A, B y C". */
function joinLabels(labels: string[]): string {
  return labels.length <= 1 ? (labels[0] ?? '') : `${labels.slice(0, -1).join(', ')} y ${labels[labels.length - 1]}`
}

const slotLabels = (slots: CertificateSignatureSlot[] | undefined) => (slots ?? []).map((slot) => CERTIFICATE_SIGNATURE_SLOT_LABEL[slot])

/** "Faltan las firmas de A y B." / "Falta la firma de A." / '' si no falta ninguna. */
export function missingSignaturesText(labels: string[]): string {
  if (labels.length === 0) return ''
  if (labels.length === 1) return `Falta la firma de ${labels[0]}.`
  return `Faltan las firmas de ${labels.slice(0, -1).join(', ')} y ${labels[labels.length - 1]}.`
}

/** Spec 029 (contracts §2): las tres casillas con su estado; en el borrador, el botón de las que el actor puede firmar. */
function SignaturesSection({
  signatures,
  isDraft,
  canSign,
  isWorking,
  describedBy,
  onSign,
  children,
}: {
  signatures: CertificateSlotSignature[]
  isDraft: boolean
  canSign: boolean
  isWorking: boolean
  describedBy?: string
  onSign: (slot: CertificateSlotSignature) => void
  children?: React.ReactNode
}) {
  const missing = missingSignaturesText(signatures.filter((slot) => !slot.signed).map((slot) => slot.label))
  return (
    <section aria-labelledby="certificate-signatures-title" className="flex flex-col gap-3 rounded-lg border border-border p-4">
      <h2 id="certificate-signatures-title" className="text-base font-semibold">
        Firmas
      </h2>
      <ul className="grid grid-cols-1 gap-3 md:grid-cols-3">
        {signatures.map((slot) => (
          <li key={slot.slot} className={`flex flex-col gap-1.5 rounded-md border p-3 text-sm ${slot.signed ? 'border-emerald-600/50 bg-emerald-600/5' : 'border-dashed border-border'}`}>
            <h3 className="font-medium">{slot.label}</h3>
            {slot.signed ? (
              <>
                <span>{`Firmada por ${slot.signer?.name ?? '—'}`}</span>
                {slot.signer?.document && <span className="text-muted-foreground">{slot.signer.document}</span>}
                <span className="text-muted-foreground">{formatDateTime(slot.signed_at)}</span>
              </>
            ) : (
              <span className="text-muted-foreground">Pendiente</span>
            )}
            {isDraft && canSign && !slot.signed && slot.can_sign && (
              <Button type="button" size="sm" className="self-start" disabled={isWorking} aria-describedby={describedBy} onClick={() => onSign(slot)}>
                {`Firmar como ${slot.label}`}
              </Button>
            )}
          </li>
        ))}
      </ul>
      {isDraft && missing && (
        <p className="text-sm text-amber-700 dark:text-amber-400" role="note">
          {missing}
        </p>
      )}
      {isDraft && <p className="text-xs text-muted-foreground">{DISCARD_NOTE}</p>}
      {children}
    </section>
  )
}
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

/**
 * Spec 021 (T021, US1 escenarios 3–5, FR-005–FR-011; T029, US2): detalle de
 * un certificado (`certificates.read`).
 *   - Borrador: residuos en solo lectura. Spec 025 (T016, FR-011, FR-012):
 *     las fechas de tratamiento y el método salen de los tratamientos
 *     finalizados (`treatment_summary`, con enlace a cada uno) y ya no se
 *     editan ni se guardan. Con `permissions.sign`, "Firmar y emitir"
 *     (FR-007); el 422 `TREATMENT_PENDING` cierra la firma, resalta los
 *     residuos y lista los pendientes con su saldo y enlace a Pendientes.
 *   - 422 `INCOMPLETE_DATES` (heredado, resalta los ítems), `INVALID_SIGNATURE`
 *     (junto al lienzo), `NOT_DRAFT` y 409 `CERTIFICATE_CHANGED` recargan.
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
  const [highlightedIds, setHighlightedIds] = useState<number[]>([])
  const [pendingTreatments, setPendingTreatments] = useState<CertificatePendingTreatment[] | null>(null)
  // Spec 028 (FR-008): lotes sin disponible suficiente del 422 `TREATMENT_PENDING`.
  const [missingLots, setMissingLots] = useState<CertificateLotNeed[]>([])
  // Spec 028: `TREATMENT_PENDING` sin lotes faltantes y con saldo 0 = falta el método aplicado.
  const [missingMethodMessage, setMissingMethodMessage] = useState<string | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  // Spec 029: la casilla que se está firmando (null = diálogo cerrado).
  const [signingSlot, setSigningSlot] = useState<CertificateSlotSignature | null>(null)
  const setSigning = (open: false) => {
    if (!open) setSigningSlot(null)
  }
  const [signatureError, setSignatureError] = useState<string | null>(null)
  const [signError, setSignError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const [downloadError, setDownloadError] = useState<string | null>(null)
  const [revoking, setRevoking] = useState(false)
  const [revokeError, setRevokeError] = useState<string | null>(null)

  const show = useCallback((detail: CertificateDetail) => {
    setCertificate(detail)
    setHighlightedIds([])
    setPendingTreatments(null)
    setMissingLots([])
    setMissingMethodMessage(null)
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
  const signatures = current.signatures ?? []
  // `can_sign` por casilla, y además `permissions.sign` (alguna casilla) por si el servidor no los alinea.
  const signAllowed = isDraft && current.permissions.sign
  const title = current.certificate_code ?? 'Borrador'
  const issueBlocker = isDraft ? issueBlockerText(current.items) : null

  function namesOf(ids: number[]): string {
    return current.items
      .filter((item) => ids.includes(item.id))
      .map((item) => item.waste.name ?? `Residuo ${item.waste.id}`)
      .join(', ')
  }

  /** 409/NOT_DRAFT recargan; 422 `TREATMENT_PENDING` lista los pendientes. `true` si lo manejó. */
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
    if (rejection?.code === 'TREATMENT_PENDING') {
      const pending = rejection.pending ?? []
      const missing = rejection.missing ?? []
      setSigning(false)
      setHighlightedIds(Array.from(new Set([...pendingItemIds(current.items, pending), ...missingItemIds(current.items, missing)])))
      setPendingTreatments(pending)
      setMissingLots(missing)
      const onlyMethod = missing.length === 0 && pending.length > 0 && pending.every((entry) => Number(entry.balance_kg) === 0)
      setMissingMethodMessage(onlyMethod ? rejection.message : null)
      setActionError(null)
      return true
    }
    const byIndex = certificateItemErrorsOf(error)
    const first = Object.values(byIndex).flatMap((fields) => Object.values(fields))[0]
    if (first) {
      setSigning(false)
      setActionError(first)
      return true
    }
    return false
  }

  // Spec 025 (FR-011): si faltan tratamientos lo decide el servidor al emitir
  // (422 `TREATMENT_PENDING`); ya no hay fechas que completar antes de firmar.
  function startSigning(slot: CertificateSlotSignature) {
    setActionError(null)
    setNotice(null)
    setPendingTreatments(null)
    setMissingLots([])
    setMissingMethodMessage(null)
    setSignatureError(null)
    setSignError(null)
    setSigningSlot(slot)
  }

  // Spec 029 (contracts §1): firma una casilla; con la tercera el certificado queda emitido.
  async function sign(signature: CertificateSignature) {
    const slot = signingSlot
    if (!slot) return
    setIsWorking(true)
    setSignatureError(null)
    setSignError(null)
    try {
      // Code-review 4: cada firma parcial devuelve una versión nueva (`show` la toma del detalle).
      const detail = await issueCertificate(uuid, {
        expected_version: current.version,
        slot: slot.slot,
        signature: signature.signature,
        ...(current.content_hash ? { content_hash: current.content_hash } : {}),
      })
      show(detail)
      setSigningSlot(null)
      if (detail.status.code === 'DRAFT') {
        const missing = missingSignaturesText((detail.signatures ?? []).filter((entry) => !entry.signed).map((entry) => entry.label))
        setNotice(`Firma registrada como ${slot.label}.${missing ? ` ${missing}` : ''}`)
      } else {
        setNotice(detail.certificate_code ? `Certificado emitido con el número ${detail.certificate_code}.` : 'Certificado emitido.')
      }
    } catch (error) {
      const rejection = certificateRejectionOf(error)
      if (rejection?.code === 'INVALID_SIGNATURE') {
        setSignatureError(rejection.message)
      } else if (rejection?.code === 'SIGNED_CONTENT_CHANGED') {
        // Clarification 14: las firmas de otro contenido se descartaron; hay que volver a firmar.
        const discarded = slotLabels(rejection.slots)
        setSigningSlot(null)
        setNotice(`${SIGNED_CONTENT_CHANGED_MESSAGE}${discarded.length ? ` Se descartaron las firmas de ${joinLabels(discarded)}.` : ''}`)
        void load()
      } else if (rejection?.code === 'SIGNER_IDENTITY_REQUIRED') {
        setSignError(SIGNER_IDENTITY_MESSAGE)
      } else if (rejection?.code === 'SIGNATURE_TRACE_INVALID') {
        const freed = slotLabels(rejection.slots)
        setSigningSlot(null)
        setNotice(
          freed.length > 1
            ? `Las firmas de ${joinLabels(freed)} quedaron libres: hay que volver a firmarlas.`
            : `La firma de ${freed[0] ?? 'una casilla'} quedó libre: hay que volver a firmarla.`
        )
        void load()
      } else if (error instanceof ForbiddenError) {
        setSignError(`No tiene permiso para firmar como ${slot.label}.`)
      } else if (rejection?.code === 'SLOT_ALREADY_SIGNED') {
        setSigningSlot(null)
        setNotice(`Otra persona ya firmó como ${slot.label}. Se cargó el certificado vigente.`)
        void load()
      } else if (rejection?.code === 'SOURCES_NOT_CONFIRMED') {
        setSigningSlot(null)
        setActionError(rejection.message)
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
      // Spec 029 (§4): ya no existe el 422 EXPIRED.
      if (rejection && ['CERTIFICATE_CHANGED', 'NOT_ISSUED'].includes(rejection.code)) {
        setRevoking(false)
        setNotice(rejection.code === 'CERTIFICATE_CHANGED' ? CERTIFICATE_CHANGED_MESSAGE : NOT_ISSUED_MESSAGE)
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

      {/* Spec 029: tres firmas (borrador y emitidos nuevos). Los emitidos antes de la 029 traen `signatures: []` y la firma única. */}
      {signatures.length > 0 && (
        <SignaturesSection
          signatures={signatures}
          isDraft={isDraft}
          canSign={signAllowed}
          isWorking={isWorking}
          describedBy={issueBlocker ? 'certificate-issue-blocker' : undefined}
          onSign={startSigning}
        >
          {isDraft && issueBlocker && (
            <p id="certificate-issue-blocker" className="text-sm text-amber-700 dark:text-amber-400">
              {issueBlocker}
            </p>
          )}
          {!isDraft && current.permissions.download && (
            <div>
              <Button type="button" onClick={() => void download()}>
                Descargar PDF
              </Button>
            </div>
          )}
          {!isDraft && downloadError && (
            <p className="text-sm text-destructive" role="alert">
              {downloadError}
            </p>
          )}
        </SignaturesSection>
      )}

      {!isDraft && signatures.length === 0 && (signer || current.permissions.download) && (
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
          {isDraft && (
            <p className="text-sm text-muted-foreground">
              Las fechas de tratamiento y el método de disposición se toman de los tratamientos finalizados de los que el certificado toma
              kilos, en orden cronológico. Para emitir, lo tratado y aún no certificado de cada residuo (o de su agrupado) debe alcanzar su
              cantidad.
            </p>
          )}
          <CertificateItemsForm items={current.items} isDraft={isDraft} highlightedIds={highlightedIds} />

          {pendingTreatments && (
            <div className="flex flex-col gap-2 rounded-md border border-destructive/50 bg-destructive/5 p-3 text-sm" role="alert">
              <p className="font-medium text-destructive">
                {missingMethodMessage
                  ? `No se puede emitir: ${missingMethodMessage}`
                  : missingLots.length > 0
                    ? TREATMENT_PENDING_LOTS_MESSAGE
                    : TREATMENT_PENDING_MESSAGE}
              </p>
              {/* Spec 028 (FR-008): por lote si llega `missing`; si no, por residuo (025). */}
              {missingMethodMessage ? (
                <ul aria-label="Residuos sin método aplicado" className="list-disc pl-5">
                  {pendingTreatments.map((entry, index) => (
                    <li key={index}>{pendingTreatmentText(entry, { withBalance: false })}</li>
                  ))}
                </ul>
              ) : missingLots.length > 0 ? (
                <ul aria-label="Lo que falta para emitir" className="list-disc pl-5">
                  {missingLots.map((lot, index) => (
                    <li key={lot.lot_uuid ?? index}>{missingLotText(lot)}</li>
                  ))}
                </ul>
              ) : pendingTreatments.length > 0 && (
                <ul aria-label="Residuos pendientes de tratar" className="list-disc pl-5">
                  {pendingTreatments.map((entry, index) => (
                    <li key={index}>{pendingTreatmentText(entry)}</li>
                  ))}
                </ul>
              )}
              {/* Sin método, se corrige en los tratamientos del residuo (enlazados en la tabla), no en Pendientes. */}
              {!missingMethodMessage && (
                <Link href={TREATMENTS_PENDING_PATH} className={LINK_CLASS}>
                  Ir a Pendientes de tratar
                </Link>
              )}
            </div>
          )}

          {actionError && (
            <p className="text-sm text-destructive" role="alert">
              {actionError}
            </p>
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

      {signingSlot && (
        <CertificateSignDialog
          key={signingSlot.slot}
          open
          isWorking={isWorking}
          signerName={user?.person?.full_name ?? user?.username ?? ''}
          signerDocument={[user?.person?.document_type, user?.person?.document_number].filter(Boolean).join(' ') || null}
          signatureError={signatureError}
          error={signError}
          title={`Firmar como ${signingSlot.label}`}
          description={
            signatures.filter((slot) => !slot.signed).length <= 1
              ? 'Es la última firma: al firmar se emite el certificado con su número de la serie CER, su PDF y su QR, y ya no se podrá modificar.'
              : `Firma en la casilla ${signingSlot.label}. El certificado se emite cuando estén las tres firmas (Operaciones, Dirección de planta y Logística).`
          }
          submitLabel={signatures.filter((slot) => !slot.signed).length <= 1 ? 'Firmar y emitir' : 'Firmar'}
          roleLabel={signingSlot.label}
          onCancel={() => setSigningSlot(null)}
          onSubmit={(signature) => void sign(signature)}
        />
      )}
    </div>
  )
}
