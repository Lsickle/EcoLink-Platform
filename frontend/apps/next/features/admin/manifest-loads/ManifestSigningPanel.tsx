'use client'

import { useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  ApiValidationError,
  ConflictError,
  ForbiddenError,
  MANIFEST_SIGNER_DOCUMENT_TYPES,
  createManifestLoadSignature,
  downloadManifestLoadPdf,
  type CreateManifestLoadSignaturePayload,
  type ManifestLoadDetail,
  type ManifestSignerDocumentType,
} from 'app/features/admin/api'
import { ContactSearchSelect } from '../ContactSearchSelect'
import { ManifestPreview } from './ManifestPreview'
import { SignaturePad } from './SignaturePad'
import { SIGNER_ROLE_LABEL, formatHash, isReplacementManifest, signatureRoleLabel } from './manifestFormat'

export const MANIFEST_CONFLICT_MESSAGE = 'El manifiesto cambió, recargue para ver la versión vigente antes de firmar.'
const FORBIDDEN_MESSAGE = 'No tiene permiso para firmar este manifiesto'

const DOCUMENT_TYPE_ITEMS = MANIFEST_SIGNER_DOCUMENT_TYPES.map((code) => ({ value: code, label: code }))

type FreeSigner = { name: string; documentType: string; documentNumber: string }
type FieldErrors = Partial<Record<'contact' | 'signer_name' | 'signer_document_type' | 'signer_document_number', string>>

function isDocumentType(value: string): value is ManifestSignerDocumentType {
  return (MANIFEST_SIGNER_DOCUMENT_TYPES as readonly string[]).includes(value)
}

function validateFree(signer: FreeSigner): FieldErrors {
  const errors: FieldErrors = {}
  if (signer.name.trim().length === 0) errors.signer_name = 'Escriba el nombre de quien firma.'
  if (!isDocumentType(signer.documentType)) errors.signer_document_type = 'Indique el tipo de documento.'
  if (signer.documentNumber.trim().length === 0) errors.signer_document_number = 'Escriba el número de documento.'
  return errors
}

function FieldError({ message }: { message?: string }) {
  return message ? <p className="text-sm text-destructive">{message}</p> : null
}

function FreeSignerFields({
  idPrefix,
  value,
  onChange,
  errors,
}: {
  idPrefix: string
  value: FreeSigner
  onChange: (patch: Partial<FreeSigner>) => void
  errors: FieldErrors
}) {
  return (
    <div className="grid gap-3 sm:grid-cols-3">
      <div className="flex flex-col gap-1.5 sm:col-span-3">
        <Label htmlFor={`${idPrefix}-name`} required>
          Nombre de quien firma
        </Label>
        <Input
          id={`${idPrefix}-name`}
          aria-required="true"
          aria-invalid={Boolean(errors.signer_name)}
          maxLength={200}
          autoComplete="off"
          value={value.name}
          onChange={(event) => onChange({ name: event.target.value })}
        />
        <FieldError message={errors.signer_name} />
      </div>
      <div className="flex flex-col gap-1.5">
        <Label required>Tipo de documento</Label>
        <Select
          items={DOCUMENT_TYPE_ITEMS}
          value={value.documentType || null}
          onValueChange={(selected) => onChange({ documentType: (selected as string) ?? '' })}
        >
          <SelectTrigger
            aria-label="Tipo de documento"
            aria-required="true"
            aria-invalid={Boolean(errors.signer_document_type)}
            className="w-full"
          >
            <SelectValue placeholder="Elija el tipo" />
          </SelectTrigger>
          <SelectContent>
            {DOCUMENT_TYPE_ITEMS.map((item) => (
              <SelectItem key={item.value} value={item.value}>
                {item.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <FieldError message={errors.signer_document_type} />
      </div>
      <div className="flex flex-col gap-1.5 sm:col-span-2">
        <Label htmlFor={`${idPrefix}-document`} required>
          Número de documento
        </Label>
        <Input
          id={`${idPrefix}-document`}
          aria-required="true"
          aria-invalid={Boolean(errors.signer_document_number)}
          maxLength={20}
          autoComplete="off"
          inputMode="text"
          value={value.documentNumber}
          onChange={(event) => onChange({ documentNumber: event.target.value })}
        />
        <FieldError message={errors.signer_document_number} />
      </div>
    </div>
  )
}

export interface ManifestSigningPanelProps {
  manifest: ManifestLoadDetail
  /** Cada firma guardada, con el manifiesto que devuelve el servidor. */
  onSigned: (manifest: ManifestLoadDetail) => void
  /** 409: el padre recarga el manifiesto vigente. */
  onReload?: () => void
}

/**
 * Spec 013 (FR-004 a FR-007, FR-020, research R10): firma del manifiesto en
 * pantalla, en dos pasos.
 *
 * - **En sitio** (transportador; el personal de EcoLink no firma, M1; `signable_roles`
 *   incluye `DRIVER`): primero el encargado del Generador (un contacto
 *   registrado o una persona nueva "no registrada como contacto", sin
 *   correo, P8) y después el conductor, con su nombre y documento de solo
 *   lectura. Se retoma en el paso que diga `next_signer`.
 * - **Remota** (usuario del Generador, P9): solo el paso del encargado y
 *   solo a nombre propio (decisión del usuario 2026-11-10, cuarta ronda): el
 *   firmante es el usuario autenticado, con su nombre y documento de solo
 *   lectura, y se envía su `person_id` con la huella del contenido que se
 *   está viendo (B2, obligatoria en la remota; si cambió, 409). Nunca manda
 *   `capture_mode`: lo fija el servidor.
 *
 * - **Spec 014 (US6, T067, T068, aclaraciones 31 y 32)**: en un recorrido, la
 *   firma del transportador en sitio la registra el conductor o el auxiliar
 *   con SUS datos (`carrier_signer`, de solo lectura; "Conductor" o "Auxiliar"
 *   según `signer_capacity`). Logística firma como transportador solo de forma
 *   remota y solo en un reemplazo (`carrier_signer.capture_mode = REMOTE`); en
 *   un original, 422 `REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED` (aviso general).
 *   Spec 016 (aclaraciones 5 y 18): también tras un tramo (transbordo o cambio
 *   de tripulación) posterior a la generación; lo decide el servidor con
 *   `carrier_signer.capture_mode`.
 *
 * La autorización la decide el backend (403); aquí solo se ofrece lo que
 * `permissions.signable_roles` permite.
 */
export function ManifestSigningPanel({ manifest: initialManifest, onSigned, onReload }: ManifestSigningPanelProps) {
  const [manifest, setManifest] = useState(initialManifest)
  // Quinta ronda: el modo lo fija el servidor (`signing_mode`).
  const remote = manifest.signing_mode === 'REMOTE'
  const defaults = manifest.signer_defaults
  // Spec 014 (US6): quién firmaría como transportador (null/ausente en la 013).
  const carrierSigner = manifest.carrier_signer ?? null
  const remoteCarrier = carrierSigner?.capture_mode === 'REMOTE'

  const [contact, setContact] = useState<{ id: number; label: string } | null>(null)
  const [notRegistered, setNotRegistered] = useState(false)
  const [freeSigner, setFreeSigner] = useState<FreeSigner>({ name: '', documentType: '', documentNumber: '' })
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})
  const [padError, setPadError] = useState<string | null>(null)
  const [generalError, setGeneralError] = useState<string | null>(null)
  const [hasConflict, setHasConflict] = useState(false)
  const [isSaving, setIsSaving] = useState(false)
  const [downloadError, setDownloadError] = useState<string | null>(null)

  const step = manifest.next_signer
  const statusCode = manifest.status?.code

  function buildRepresentativePayload(): Omit<CreateManifestLoadSignaturePayload, 'signature_png' | 'expected_version' | 'role'> | null {
    if (remote) {
      // A nombre propio (cuarta y quinta ronda): el servidor usa la persona
      // del usuario; `person_id` es opcional y nunca van nombre ni documento.
      return defaults?.person_id ? { person_id: defaults.person_id } : {}
    }
    if (!notRegistered) {
      if (!contact) {
        setFieldErrors({ contact: 'Elija el contacto del Generador o marque «No está registrado como contacto».' })
        return null
      }
      return { person_id: contact.id }
    }
    const errors = validateFree(freeSigner)
    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors)
      return null
    }
    return {
      signer_name: freeSigner.name.trim(),
      signer_document_type: freeSigner.documentType as ManifestSignerDocumentType,
      signer_document_number: freeSigner.documentNumber.trim(),
    }
  }

  async function save(signaturePng: string) {
    if (!step) return
    setFieldErrors({})
    setPadError(null)
    setGeneralError(null)
    setHasConflict(false)

    let signer: ReturnType<typeof buildRepresentativePayload> = {}
    if (step === 'GENERATOR_REPRESENTATIVE') {
      signer = buildRepresentativePayload()
      if (!signer) return
    }

    setIsSaving(true)
    try {
      const result = await createManifestLoadSignature(manifest.id, {
        role: step,
        expected_version: manifest.version,
        content_hash: manifest.content_hash,
        ...signer,
        signature_png: signaturePng,
      })
      setManifest(result.manifest_load)
      onSigned(result.manifest_load)
    } catch (error) {
      if (error instanceof ConflictError) {
        setHasConflict(true)
      } else if (error instanceof ForbiddenError) {
        setGeneralError(FORBIDDEN_MESSAGE)
      } else if (error instanceof ApiValidationError) {
        const nextFields: FieldErrors = {}
        const general: string[] = []
        for (const [key, messages] of Object.entries(error.errors)) {
          const message = messages[0]
          if (!message) continue
          if (key === 'signature_png') setPadError(message)
          else if (key === 'person_id' && remote) general.push(message)
          else if (key === 'person_id') nextFields.contact = message
          else if (key === 'signer_name' || key === 'signer_document_type' || key === 'signer_document_number') nextFields[key] = message
          else general.push(message)
        }
        setFieldErrors(nextFields)
        if (general.length > 0 || Object.keys(error.errors).length === 0) setGeneralError(general.join(' ') || error.message)
      } else {
        setGeneralError(error instanceof Error ? error.message : 'Error inesperado.')
      }
    } finally {
      setIsSaving(false)
    }
  }

  async function downloadPdf() {
    setDownloadError(null)
    try {
      await downloadManifestLoadPdf(manifest.id, manifest.manifest_number)
    } catch (error) {
      setDownloadError(error instanceof Error ? error.message : 'No se pudo descargar el PDF.')
    }
  }

  const alerts = (
    <>
      {hasConflict && (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
          <span>{MANIFEST_CONFLICT_MESSAGE}</span>
          {onReload && (
            <Button type="button" size="sm" variant="outline" onClick={onReload}>
              Recargar
            </Button>
          )}
        </div>
      )}
      {generalError && (
        <p className="text-sm text-destructive" role="alert">
          {generalError}
        </p>
      )}
    </>
  )

  if (statusCode === 'SIGNED' || statusCode === 'IN_TRANSIT') {
    return (
      <section aria-label={`Firma del manifiesto ${manifest.manifest_number}`} className="flex flex-col gap-3">
        <div className="flex flex-wrap items-center gap-2">
          <Badge>Firmado</Badge>
          <span className="text-sm font-medium">{manifest.manifest_number}</span>
        </div>
        <p className="text-sm">
          <span className="text-muted-foreground">Huella del documento: </span>
          <span className="font-mono break-all">{formatHash(manifest.document.document_hash)}</span>
        </p>
        {manifest.document.pdf_available && (
          <div>
            <Button type="button" onClick={() => void downloadPdf()}>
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
    )
  }

  // El paso siguiente no lo firma este usuario: la remota del encargado ya
  // terminó (el conductor firma solo en sitio, P9) o, spec 014 (T068), Logística
  // espera la firma del encargado antes de la remota del transportador.
  const waitsForOther =
    step !== null &&
    (!manifest.permissions.signable_roles.includes(step) || (step === 'DRIVER' && remote && !remoteCarrier))
  if (manifest.signing_mode !== null && waitsForOther) {
    return (
      <section aria-label={`Firma del manifiesto ${manifest.manifest_number}`} className="flex flex-col gap-2">
        <Badge variant="outline" className="w-fit">
          {manifest.status?.name ?? 'Parcialmente firmado'}
        </Badge>
        {step === 'DRIVER' ? (
          <>
            {/* Spec 014 (T072, aclaraciones 31 y 34): conductor o auxiliar, del recorrido o de la programación suelta. */}
            <p className="text-sm">Pendiente de la firma del transportador (conductor o auxiliar)</p>
            <p className="text-xs text-muted-foreground">
              {/* T061b (M7, aclaraciones 32 y 35): en un reemplazo también firma Logística de forma remota. */}
              {isReplacementManifest(manifest)
                ? 'Es un manifiesto de reemplazo: lo firma en sitio el conductor o el auxiliar, o Logística del transportador de forma remota.'
                : manifest.transport_route_stop_id === null
                  ? 'El conductor o el auxiliar de la programación firma en sitio, desde su cuenta.'
                  : 'El conductor o el auxiliar del recorrido firma en sitio, con el transportador.'}
            </p>
          </>
        ) : (
          <>
            <p className="text-sm">Pendiente de la firma del encargado del Generador</p>
            {remoteCarrier && (
              <p className="text-xs text-muted-foreground">Cuando firme el encargado, podrá firmar de forma remota como transportador.</p>
            )}
          </>
        )}
        {alerts}
      </section>
    )
  }

  if (manifest.signing_mode === null) {
    return <p className="text-sm text-muted-foreground">No puede firmar este manifiesto.</p>
  }

  if (!step) {
    return (
      <p className="text-sm text-muted-foreground">
        Este manifiesto no está pendiente de firma ({manifest.status?.name ?? '—'}).
      </p>
    )
  }

  // Sin `carrier_signer` (flujo 013), el conductor del manifiesto.
  const carrierLabel = signatureRoleLabel('DRIVER', carrierSigner?.signer_capacity, carrierSigner?.capture_mode)
  const carrierName = carrierSigner ? carrierSigner.signer_name : manifest.driver.full_name
  const carrierDocument = carrierSigner
    ? [carrierSigner.signer_document_type, carrierSigner.signer_document_number].filter(Boolean).join(' ')
    : [manifest.driver.document_type, manifest.driver.document_number].filter(Boolean).join(' ')

  return (
    <section aria-label={`Firma del manifiesto ${manifest.manifest_number}`} className="flex max-w-full min-w-0 flex-col gap-4">
      {manifest.preview && <ManifestPreview snapshot={manifest.preview} isReplacement={isReplacementManifest(manifest)} />}

      {step === 'GENERATOR_REPRESENTATIVE' ? (
        <fieldset className="flex min-w-0 flex-col gap-3 rounded-lg border border-border p-3">
          <legend className="px-1 text-sm font-semibold">{`Paso 1 de 2 · ${SIGNER_ROLE_LABEL.GENERATOR_REPRESENTATIVE}`}</legend>
          {remote ? (
            <>
              <p className="rounded-md border border-primary/40 bg-primary/5 p-2 text-sm">
                Está firmando de forma remota como encargado del Generador
              </p>
              {defaults?.person_id ? (
                <div role="group" aria-label="Firmante" className="flex flex-col gap-0.5 text-sm">
                  <span className="font-medium">{defaults.signer_name ?? '—'}</span>
                  {(defaults.signer_document_type || defaults.signer_document_number) && (
                    <span className="text-muted-foreground">
                      {[defaults.signer_document_type, defaults.signer_document_number].filter(Boolean).join(' ')}
                    </span>
                  )}
                  <span className="text-xs text-muted-foreground">La firma queda a su nombre.</span>
                </div>
              ) : (
                <p className="text-sm text-muted-foreground">La firma queda a nombre de la persona asociada a su usuario.</p>
              )}
            </>
          ) : (
            <>
              {!notRegistered && (
                <div className="flex flex-col gap-1">
                  <ContactSearchSelect
                    label="Contacto del Generador"
                    htmlId="manifestRepresentativeContact"
                    required
                    selectedId={contact?.id ?? null}
                    selectedLabel={contact?.label ?? null}
                    transportScheduleId={manifest.transport_schedule?.id}
                    onSelect={(result) => {
                      setContact({ id: result.id, label: `${result.first_name} ${result.last_name} (${result.document_number})` })
                      setFieldErrors({})
                    }}
                    onClear={() => setContact(null)}
                  />
                  <FieldError message={fieldErrors.contact} />
                </div>
              )}
              <div className="flex items-center gap-2">
                <Checkbox
                  id="manifestRepresentativeNotRegistered"
                  checked={notRegistered}
                  onCheckedChange={(checked) => {
                    setNotRegistered(checked === true)
                    setFieldErrors({})
                  }}
                />
                <Label htmlFor="manifestRepresentativeNotRegistered" className="font-normal">
                  No está registrado como contacto
                </Label>
              </div>
              {notRegistered && (
                <FreeSignerFields
                  idPrefix="newSigner"
                  value={freeSigner}
                  errors={fieldErrors}
                  onChange={(patch) => setFreeSigner((value) => ({ ...value, ...patch }))}
                />
              )}
            </>
          )}
          {alerts}
          <SignaturePad roleLabel="encargado del Generador" onSave={(dataUrl) => void save(dataUrl)} isSaving={isSaving} error={padError} />
        </fieldset>
      ) : (
        <fieldset className="flex min-w-0 flex-col gap-3 rounded-lg border border-border p-3">
          <legend className="px-1 text-sm font-semibold">{`Paso 2 de 2 · ${carrierLabel}`}</legend>
          {remoteCarrier && (
            <p className="rounded-md border border-primary/40 bg-primary/5 p-2 text-sm">Está firmando de forma remota como transportador</p>
          )}
          {/* Spec 014 (T067): los datos del firmante los da el servidor (los suyos); de solo lectura. */}
          <div role="group" aria-label={remoteCarrier ? 'Firmante' : carrierLabel} className="flex flex-col gap-0.5 text-sm">
            <span className="font-medium">{carrierName ?? '—'}</span>
            <span className="text-muted-foreground">{carrierDocument || '—'}</span>
            {(remoteCarrier || carrierSigner) && (
              <span className="text-xs text-muted-foreground">
                {remoteCarrier ? 'La firma queda a su nombre y marcada como remota.' : 'La firma queda a su nombre.'}
              </span>
            )}
          </div>
          {alerts}
          <SignaturePad roleLabel={carrierLabel.toLowerCase()} onSave={(dataUrl) => void save(dataUrl)} isSaving={isSaving} error={padError} />
        </fieldset>
      )}
    </section>
  )
}
