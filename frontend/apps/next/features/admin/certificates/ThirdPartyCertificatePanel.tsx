'use client'

import { useCallback, useEffect, useId, useMemo, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, ForbiddenError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import {
  certificateRejectionOf,
  downloadThirdPartyCertificate,
  listThirdPartyCertificates,
  uploadThirdPartyCertificate,
} from 'app/features/admin/certificateApi'
import type { CertificateRef, ThirdPartyCertificate } from 'app/features/admin/certificateTypes'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { TEXTAREA_CLASS } from '../unload-receptions/receptionFormat'
import { FUTURE_DATE_MESSAGE, formatDate, todayInBogota } from './certificateFormat'

/** FR-026: solo PDF, máximo 10 MB. */
export const THIRD_PARTY_MAX_BYTES = 10 * 1024 * 1024
const REASON_MAX = 2000
const TEXT_MAX = 255

const LOAD_ERROR = 'No se pudieron cargar los certificados del tercero.'
const NOT_FOUND_MESSAGE = 'No se encontró la solicitud o no tiene acceso a ella.'
const RATE_LIMIT_MESSAGE = 'Demasiados intentos, espere un momento.'
const FORBIDDEN_MESSAGE = 'No tiene permiso para realizar esta acción.'
const UPLOADED_NOTICE = 'Certificado del tercero subido.'
const REPLACED_NOTICE = 'Certificado del tercero reemplazado.'
const REJECTION_MESSAGE: Record<string, string> = {
  NOT_READY: 'La distribución de pesos de esta solicitud todavía no está confirmada. Podrá subir el certificado cuando se confirme.',
  NOT_EXTERNAL: 'Esta solicitud no tiene residuos descargados en ese gestor externo.',
  REASON_REQUIRED: 'Ya hay un certificado vigente de este gestor externo. Para reemplazarlo escriba el motivo.',
}

type Field = 'file' | 'external_certificate_number' | 'external_issued_on' | 'external_gestor_name' | 'replacement_reason'
type FieldErrors = Partial<Record<Field, string>>
const FIELDS: Field[] = ['file', 'external_certificate_number', 'external_issued_on', 'external_gestor_name', 'replacement_reason']

type GestorOption = CertificateRef & { has_current_certificate?: boolean }

function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}

function errorText(error: unknown): string {
  if (error instanceof NotFoundError) return NOT_FOUND_MESSAGE
  if (error instanceof RateLimitError) return RATE_LIMIT_MESSAGE
  if (error instanceof ForbiddenError) return FORBIDDEN_MESSAGE
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function isPdf(file: File): boolean {
  return file.type === 'application/pdf' || (file.type === '' && file.name.toLowerCase().endsWith('.pdf'))
}

type FormValues = { file: File | null; number: string; issuedOn: string; gestorName: string; reason: string }

/**
 * T040: formulario de subida/reemplazo para un gestor externo. Valida en el
 * cliente (FR-026: PDF ≤ 10 MB, fecha de emisión no futura, motivo
 * obligatorio al reemplazar); el backend vuelve a validar todo.
 */
function UploadForm({
  serviceRequestUuid,
  gestor,
  replacing,
  onUploaded,
  onStale,
  onCancel,
}: {
  serviceRequestUuid: string
  gestor: GestorOption
  replacing: boolean
  /** `true` si la subida reemplazó un vigente (con motivo). */
  onUploaded: (replaced: boolean) => void
  onStale: () => void
  onCancel: () => void
}) {
  const id = useId()
  const today = useMemo(() => todayInBogota(), [])
  const [values, setValues] = useState<FormValues>({ file: null, number: '', issuedOn: '', gestorName: gestor.name ?? '', reason: '' })
  const [errors, setErrors] = useState<FieldErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [needsReason, setNeedsReason] = useState(replacing)
  const [isWorking, setIsWorking] = useState(false)
  const gestorName = gestor.name ?? `Gestor #${gestor.id}`
  const verb = replacing ? 'Reemplazar' : 'Subir'

  function change(patch: Partial<FormValues>, field: Field) {
    setValues((previous) => ({ ...previous, ...patch }))
    setErrors((previous) => {
      if (!previous[field]) return previous
      const next = { ...previous }
      delete next[field]
      return next
    })
  }

  function validate(): FieldErrors {
    const problems: FieldErrors = {}
    if (!values.file) problems.file = 'Adjunte el certificado en PDF.'
    else if (!isPdf(values.file)) problems.file = 'Solo se admiten archivos PDF.'
    else if (values.file.size > THIRD_PARTY_MAX_BYTES) problems.file = 'El archivo supera el máximo de 10 MB.'
    if (values.number.trim() === '') problems.external_certificate_number = 'Escriba el número del certificado.'
    if (values.issuedOn === '') problems.external_issued_on = 'Indique la fecha de emisión.'
    else if (values.issuedOn > today) problems.external_issued_on = FUTURE_DATE_MESSAGE
    if (values.gestorName.trim() === '') problems.external_gestor_name = 'Escriba el nombre del gestor externo como figura en el certificado.'
    if (needsReason && values.reason.trim() === '') problems.replacement_reason = 'Escriba el motivo del reemplazo.'
    return problems
  }

  async function submit(event: React.FormEvent) {
    event.preventDefault()
    setFormError(null)
    const problems = validate()
    setErrors(problems)
    if (Object.keys(problems).length > 0 || !values.file) return
    setIsWorking(true)
    try {
      await uploadThirdPartyCertificate(serviceRequestUuid, {
        external_gestor_organization_id: gestor.id,
        file: values.file,
        external_certificate_number: values.number.trim(),
        external_issued_on: values.issuedOn,
        external_gestor_name: values.gestorName.trim(),
        ...(needsReason ? { replacement_reason: values.reason.trim() } : {}),
      })
      onUploaded(needsReason)
    } catch (error) {
      const rejection = certificateRejectionOf(error)
      if (rejection?.code === 'REASON_REQUIRED') {
        // Otra persona subió uno vigente mientras tanto: ahora es un reemplazo.
        setNeedsReason(true)
        setFormError(REJECTION_MESSAGE.REASON_REQUIRED!)
        onStale()
      } else if (rejection && REJECTION_MESSAGE[rejection.code]) {
        setFormError(REJECTION_MESSAGE[rejection.code]!)
      } else if (error instanceof ApiValidationError) {
        const byField: FieldErrors = {}
        for (const field of FIELDS) {
          const message = error.firstError(field)
          if (message) byField[field] = message
        }
        if (Object.keys(byField).length > 0) setErrors(byField)
        else setFormError(errorText(error))
      } else {
        setFormError(errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  function describedBy(field: Field, help?: string): string | undefined {
    const ids = [help, errors[field] ? `${id}-${field}-error` : undefined].filter(Boolean)
    return ids.length > 0 ? ids.join(' ') : undefined
  }

  function fieldError(field: Field) {
    return errors[field] ? (
      <p id={`${id}-${field}-error`} className="text-sm text-destructive">
        {errors[field]}
      </p>
    ) : null
  }

  return (
    <form
      aria-label={`${verb} certificado de ${gestorName}`}
      noValidate
      className="flex flex-col gap-3 rounded-md border border-border bg-muted/30 p-3"
      onSubmit={(event) => void submit(event)}
    >
      {replacing && (
        <p className="text-sm text-muted-foreground">
          El certificado vigente se conserva como reemplazado. Indique por qué lo reemplaza.
        </p>
      )}
      <div className="flex flex-col gap-1.5">
        <Label htmlFor={`${id}-file`} required>
          Archivo PDF
        </Label>
        <Input
          id={`${id}-file`}
          type="file"
          accept="application/pdf,.pdf"
          aria-required="true"
          aria-invalid={Boolean(errors.file)}
          aria-describedby={describedBy('file', `${id}-file-help`)}
          disabled={isWorking}
          onChange={(event) => change({ file: event.target.files?.[0] ?? null }, 'file')}
        />
        <p id={`${id}-file-help`} className="text-xs text-muted-foreground">
          Solo PDF, máximo 10 MB.
        </p>
        {fieldError('file')}
      </div>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${id}-number`} required>
            Número del certificado
          </Label>
          <Input
            id={`${id}-number`}
            maxLength={TEXT_MAX}
            aria-required="true"
            aria-invalid={Boolean(errors.external_certificate_number)}
            aria-describedby={describedBy('external_certificate_number')}
            value={values.number}
            disabled={isWorking}
            onChange={(event) => change({ number: event.target.value }, 'external_certificate_number')}
          />
          {fieldError('external_certificate_number')}
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${id}-issued`} required>
            Fecha de emisión
          </Label>
          <Input
            id={`${id}-issued`}
            type="date"
            max={today}
            aria-required="true"
            aria-invalid={Boolean(errors.external_issued_on)}
            aria-describedby={describedBy('external_issued_on')}
            value={values.issuedOn}
            disabled={isWorking}
            onChange={(event) => change({ issuedOn: event.target.value }, 'external_issued_on')}
          />
          {fieldError('external_issued_on')}
        </div>
      </div>
      <div className="flex flex-col gap-1.5">
        <Label htmlFor={`${id}-gestor`} required>
          Nombre del gestor externo
        </Label>
        <Input
          id={`${id}-gestor`}
          maxLength={TEXT_MAX}
          aria-required="true"
          aria-invalid={Boolean(errors.external_gestor_name)}
          aria-describedby={describedBy('external_gestor_name', `${id}-gestor-help`)}
          value={values.gestorName}
          disabled={isWorking}
          onChange={(event) => change({ gestorName: event.target.value }, 'external_gestor_name')}
        />
        <p id={`${id}-gestor-help`} className="text-xs text-muted-foreground">
          Como figura en el certificado.
        </p>
        {fieldError('external_gestor_name')}
      </div>
      {needsReason && (
        <div className="flex flex-col gap-1.5">
          <Label htmlFor={`${id}-reason`} required>
            Motivo del reemplazo
          </Label>
          <textarea
            id={`${id}-reason`}
            maxLength={REASON_MAX}
            aria-required="true"
            aria-invalid={Boolean(errors.replacement_reason)}
            aria-describedby={describedBy('replacement_reason', `${id}-reason-help`)}
            className={TEXTAREA_CLASS}
            value={values.reason}
            disabled={isWorking}
            onChange={(event) => change({ reason: event.target.value }, 'replacement_reason')}
          />
          <div className="flex items-start justify-between gap-2 text-xs text-muted-foreground">
            <p id={`${id}-reason-help`}>No incluya datos personales (nombres, cédulas, teléfonos).</p>
            <p className="shrink-0 tabular-nums">{`${values.reason.length} / ${REASON_MAX}`}</p>
          </div>
          {fieldError('replacement_reason')}
        </div>
      )}
      {formError && (
        <p className="text-sm text-destructive" role="alert">
          {formError}
        </p>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" disabled={isWorking} onClick={onCancel}>
          Cancelar
        </Button>
        <Button type="submit" disabled={isWorking}>
          {verb}
        </Button>
      </div>
    </form>
  )
}

/**
 * Spec 021 (T040, US5, FR-026/FR-027, contracts §8): certificados del
 * tercero de una solicitud con residuos descargados en un gestor externo.
 *   - Una sección por gestor externo (los de la fila de la bandeja más los
 *     que traigan las versiones) con sus versiones, la vigente primero, y
 *     descarga (registrada por el backend).
 *   - Con `canUpload`: subir el primero; reemplazar el vigente (con
 *     `permissions.replace`) exige motivo.
 *   - Sin `canUpload` (generador, matriz, Subgestor): solo lectura con la
 *     etiqueta "Certificado del tercero"; `hideWhenEmpty` lo oculta si no hay
 *     versiones o la solicitud no es visible.
 */
export function ThirdPartyCertificatePanel({
  serviceRequest,
  externalGestors = [],
  canUpload,
  hideWhenEmpty = false,
  title,
  onChanged,
}: {
  serviceRequest: { uuid: string; code: string | null }
  externalGestors?: GestorOption[]
  canUpload: boolean
  hideWhenEmpty?: boolean
  /** Si viene, el panel se envuelve en una sección con este título (solo cuando se muestra). */
  title?: string
  onChanged?: () => void
}) {
  const [versions, setVersions] = useState<ThirdPartyCertificate[] | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [hidden, setHidden] = useState(false)
  const [formFor, setFormFor] = useState<{ gestorId: number; replacing: boolean } | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [downloadError, setDownloadError] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      setVersions(await listThirdPartyCertificates(serviceRequest.uuid))
      setLoadError(null)
    } catch (error) {
      if (hideWhenEmpty && (error instanceof NotFoundError || error instanceof ForbiddenError)) {
        setHidden(true)
        return
      }
      setLoadError(error instanceof NotFoundError ? NOT_FOUND_MESSAGE : LOAD_ERROR)
    }
  }, [serviceRequest.uuid, hideWhenEmpty])

  useEffect(() => {
    void load()
  }, [load])

  if (hidden) return null
  if (!versions && !loadError) return hideWhenEmpty ? null : <EcoLinkSpinner />
  if (!versions) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }
  if (hideWhenEmpty && versions.length === 0) return null

  // Gestores externos: los de la fila y los de las versiones, sin repetir.
  const gestors = new Map<number, GestorOption>()
  for (const gestor of externalGestors) gestors.set(gestor.id, gestor)
  for (const version of versions) {
    if (!gestors.has(version.external_gestor.id)) gestors.set(version.external_gestor.id, version.external_gestor)
  }

  async function download(version: ThirdPartyCertificate) {
    setDownloadError(null)
    try {
      const file = await downloadThirdPartyCertificate(version.uuid)
      saveBlob(file.blob, file.filename)
    } catch (error) {
      setDownloadError(errorText(error))
    }
  }

  const content = (
    <div className="flex flex-col gap-4">
      {notice && (
        <p className="rounded-md border border-emerald-600/50 bg-emerald-600/10 p-2 text-sm" role="status">
          {notice}
        </p>
      )}
      {downloadError && (
        <p className="text-sm text-destructive" role="alert">
          {downloadError}
        </p>
      )}
      {gestors.size === 0 && <p className="text-sm text-muted-foreground">Esta solicitud no tiene residuos descargados en un gestor externo.</p>}
      {Array.from(gestors.values()).map((gestor) => {
        const name = gestor.name ?? `Gestor #${gestor.id}`
        const own = versions.filter((version) => version.external_gestor.id === gestor.id)
        const currentVersion = own.find((version) => version.is_current) ?? null
        const headingId = `third-party-gestor-${gestor.id}`
        const canStartUpload = canUpload && !currentVersion
        const canReplace = canUpload && currentVersion?.permissions.replace === true
        const formOpen = formFor?.gestorId === gestor.id
        return (
          <section key={gestor.id} aria-labelledby={headingId} className="flex flex-col gap-3 rounded-lg border border-border p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 id={headingId} className="text-sm font-semibold">
                {name}
              </h3>
              {!formOpen && (canStartUpload || canReplace) && (
                <Button
                  type="button"
                  size="sm"
                  variant={canReplace ? 'outline' : 'default'}
                  onClick={() => {
                    setNotice(null)
                    setFormFor({ gestorId: gestor.id, replacing: canReplace })
                  }}
                >
                  {canReplace ? 'Reemplazar certificado' : 'Subir certificado'}
                </Button>
              )}
            </div>

            {own.length === 0 ? (
              <p className="text-sm text-muted-foreground">Todavía no se ha subido el certificado de este gestor externo.</p>
            ) : (
              <ul aria-label={`Versiones de ${name}`} className="flex flex-col divide-y divide-border">
                {own.map((version) => (
                  <li key={version.uuid} className="flex flex-col gap-1 py-2 text-sm first:pt-0 last:pb-0 sm:flex-row sm:items-start sm:justify-between">
                    <div className="flex flex-col gap-0.5">
                      <div className="flex flex-wrap items-center gap-1.5">
                        <span className="font-medium">{version.external_certificate_number}</span>
                        <Badge variant="secondary">Certificado del tercero</Badge>
                        <Badge variant={version.is_current ? 'default' : 'outline'}>{version.is_current ? 'Vigente' : 'Reemplazado'}</Badge>
                      </div>
                      <span>{`${version.external_gestor_name} · Emitido el ${formatDate(version.external_issued_on)}`}</span>
                      {version.replacement_reason && (
                        <span className="break-words whitespace-pre-line">{`Motivo del reemplazo: ${version.replacement_reason}`}</span>
                      )}
                      <span className="text-muted-foreground">
                        {`Subido por ${version.uploaded_by?.name ?? '—'} · ${formatDateTime(version.created_at)}`}
                      </span>
                    </div>
                    {version.permissions.download && (
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        aria-label={`Descargar ${version.external_certificate_number}`}
                        onClick={() => void download(version)}
                      >
                        Descargar
                      </Button>
                    )}
                  </li>
                ))}
              </ul>
            )}

            {formOpen && (
              <UploadForm
                serviceRequestUuid={serviceRequest.uuid}
                gestor={gestor}
                replacing={formFor.replacing}
                onCancel={() => setFormFor(null)}
                onStale={() => void load()}
                onUploaded={(replaced) => {
                  setFormFor(null)
                  setNotice(replaced ? REPLACED_NOTICE : UPLOADED_NOTICE)
                  void load()
                  onChanged?.()
                }}
              />
            )}
          </section>
        )
      })}
    </div>
  )

  if (!title) return content
  return (
    <section aria-labelledby="third-party-certificates-title" className="flex flex-col gap-3 rounded-lg border border-border p-4">
      <h2 id="third-party-certificates-title" className="text-base font-semibold">
        {title}
      </h2>
      <p className="text-sm text-muted-foreground">
        Certificados emitidos por el gestor externo que recibió parte de los residuos de esta solicitud; EcoLink solo los custodia.
      </p>
      {content}
    </section>
  )
}
