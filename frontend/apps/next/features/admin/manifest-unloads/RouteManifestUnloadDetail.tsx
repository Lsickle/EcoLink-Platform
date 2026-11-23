'use client'

import Link from 'next/link'
import { useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  ApiValidationError,
  ConflictError,
  downloadManifestUnloadPdf,
  receptionRejectionOf,
  signRouteManifestUnload,
  type RouteManifestUnload,
  type RouteManifestUnloadSignatureRole,
} from 'app/features/admin/api'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { SignaturePad } from '../manifest-loads/SignaturePad'
import { formatHash, manifestStatusBadge } from '../manifest-loads/manifestFormat'
import { ConciliationBadge } from '../unload-receptions/ConciliationBadge'
import { formatKg, formatPercent, formatSignedKg, groupCounts, groupTitle } from '../unload-receptions/receptionFormat'

const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'
const CONFLICT_MESSAGE = 'El manifiesto cambió mientras lo firmaba. Se cargó la versión vigente; revise y vuelva a firmar.'
const SAME_SIGNER_HINT =
  'Debe firmar otra persona de la tripulación (el conductor o el auxiliar que no firmó como receptor), aunque la receptora sea la misma organización.'
const SIGNABLE = new Set(['GENERATED', 'PARTIALLY_SIGNED'])

const CAPACITY_LABEL: Record<string, string> = { CONDUCTOR: 'Conductor', AUXILIAR: 'Auxiliar' }

const STEPS: Array<{ role: RouteManifestUnloadSignatureRole; title: string; padLabel: string }> = [
  { role: 'RECEIVER', title: 'Firma de quien recibe', padLabel: 'quien recibe en la planta' },
  { role: 'CARRIER', title: 'Firma del transportador', padLabel: 'la tripulación (conductor o auxiliar)' },
]

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex min-w-0 flex-col gap-0.5">
      <span className="text-xs text-muted-foreground">{label}</span>
      <span className="text-sm break-words">{children}</span>
    </div>
  )
}

export interface RouteManifestUnloadDetailProps {
  manifest: RouteManifestUnload
  /** Cada firma devuelve el manifiesto vigente. */
  onChange: (manifest: RouteManifestUnload) => void
  /** 409: el padre recarga. */
  onReload: () => void
}

/**
 * Spec 015 (T033, US2, FR-014, aclaraciones 6, 13 y 15): manifiesto de
 * descargue (MDE) de un recorrido, desde su instantánea congelada (sin
 * Generadores, D9/D10).
 *
 * - Firmas en sitio y en orden: RECEIVER (OPERACIONES de la planta) y luego
 *   CARRIER (conductor o auxiliar asignado), con `SignaturePad` de la 013.
 *   Deben ser personas distintas (422 `SAME_SIGNER`), también cuando la
 *   receptora es la organización transportadora ("Receptora = transportador").
 * - Con las dos firmas: PDF inmutable (`/pdf`).
 * - Anulado al volver a pesar (`VOIDED`): motivo, quién y su reemplazo.
 *
 * Lo que se ofrece sale de `permissions`; el backend decide igual (403/422).
 */
export function RouteManifestUnloadDetail({ manifest, onChange, onReload }: RouteManifestUnloadDetailProps) {
  const [savingRole, setSavingRole] = useState<RouteManifestUnloadSignatureRole | null>(null)
  const [errors, setErrors] = useState<Partial<Record<RouteManifestUnloadSignatureRole, { message: string; sameSigner: boolean }>>>({})
  const [generalError, setGeneralError] = useState<string | null>(null)
  const [pdfError, setPdfError] = useState<string | null>(null)

  const content = manifest.content
  const statusCode = manifest.status?.code ?? ''
  const isVoided = statusCode === 'VOIDED'
  const signedRoles = new Set(manifest.signatures.map((signature) => signature.role))

  async function sign(role: RouteManifestUnloadSignatureRole, signaturePng: string) {
    setErrors((current) => ({ ...current, [role]: undefined }))
    setGeneralError(null)
    setSavingRole(role)
    try {
      const result = await signRouteManifestUnload(manifest.id, { role, signaturePng, expectedVersion: manifest.version })
      onChange(result.manifest_unload)
    } catch (error) {
      if (error instanceof ConflictError) {
        setGeneralError(CONFLICT_MESSAGE)
        onReload()
      } else if (error instanceof ApiValidationError) {
        const rejected = receptionRejectionOf(error)
        const message = rejected?.message ?? error.firstError('signature_png') ?? error.firstError('role') ?? error.message
        setErrors((current) => ({ ...current, [role]: { message, sameSigner: rejected?.code === 'SAME_SIGNER' } }))
      } else {
        setGeneralError(error instanceof Error ? error.message : 'Error inesperado.')
      }
    } finally {
      setSavingRole(null)
    }
  }

  async function downloadPdf() {
    setPdfError(null)
    try {
      await downloadManifestUnloadPdf(manifest.id, manifest.manifest_number)
    } catch (error) {
      setPdfError(error instanceof Error ? error.message : 'Error inesperado.')
    }
  }

  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardHeader className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex min-w-0 flex-col">
            <span className="text-xs text-muted-foreground">Manifiesto de descargue</span>
            <CardTitle className="text-base break-words">{manifest.manifest_number}</CardTitle>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <Badge variant={isVoided ? 'destructive' : manifestStatusBadge(statusCode)}>{manifest.status?.name ?? '—'}</Badge>
            {content?.requires_conciliation && <ConciliationBadge />}
            {manifest.has_pdf && (
              <Button type="button" size="sm" variant="outline" onClick={() => void downloadPdf()}>
                Descargar PDF
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          {pdfError && (
            <p className="text-sm text-destructive" role="alert">
              {pdfError}
            </p>
          )}
          {manifest.void && (
            <div role="note" aria-label="Manifiesto anulado" className="flex flex-col gap-1 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm">
              <span className="font-medium">
                {`Anulado el ${formatDateTime(manifest.void.voided_at)}${manifest.void.voided_by?.name ? ` por ${manifest.void.voided_by.name}` : ''}.`}
              </span>
              {manifest.void.reason && <span className="break-words">{`Motivo: ${manifest.void.reason}`}</span>}
              {manifest.replaced_by && (
                <span>
                  {'Lo reemplaza '}
                  <Link href={`/admin/manifest-unloads/${manifest.replaced_by.id}`} className={LINK_CLASS}>
                    {manifest.replaced_by.manifest_number}
                  </Link>
                  {'. Sus firmas se conservan aquí.'}
                </span>
              )}
            </div>
          )}
          {manifest.replaces && (
            <p className="text-sm">
              {'Reemplaza al manifiesto anulado '}
              <Link href={`/admin/manifest-unloads/${manifest.replaces.id}`} className={LINK_CLASS}>
                {manifest.replaces.manifest_number}
              </Link>
              {' (se volvió a pesar).'}
            </p>
          )}

          {content && (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <InfoField label="Planta">
                <span className="flex flex-col">
                  <span>{content.plant.name ?? '—'}</span>
                  {content.plant.address && <span className="text-xs text-muted-foreground">{content.plant.address}</span>}
                </span>
              </InfoField>
              <InfoField label="Receptora">
                {`${content.receiving_organization.legal_name ?? '—'}${content.receiving_organization.tax_id ? ` · NIT ${content.receiving_organization.tax_id}` : ''}`}
              </InfoField>
              <InfoField label="Transportador">
                <span className="flex flex-col">
                  <span>{content.carrier.legal_name ?? '—'}</span>
                  {content.receiver_is_carrier && <span className="text-xs font-medium">(Receptora = transportador)</span>}
                </span>
              </InfoField>
              <InfoField label="Vehículo">{content.vehicle.plate_number ?? '—'}</InfoField>
              <InfoField label="Conductor">
                {[content.driver.full_name ?? '—', [content.driver.document_type, content.driver.document_number].filter(Boolean).join(' ')]
                  .filter(Boolean)
                  .join(' · ')}
              </InfoField>
              <InfoField label="Recorrido">{content.route.route_code ?? '—'}</InfoField>
              <InfoField label="Llegada">{formatDateTime(content.arrived_at)}</InfoField>
              <InfoField label="Pesado">{formatDateTime(content.weighed_at)}</InfoField>
              {manifest.content_hash && <InfoField label="Huella del contenido">{formatHash(manifest.content_hash)}</InfoField>}
            </div>
          )}
        </CardContent>
      </Card>

      {content && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Grupos</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="overflow-x-auto rounded-lg border border-border">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Tratamiento · gestor</TableHead>
                    <TableHead className="text-right">Cargado</TableHead>
                    <TableHead className="text-right">Declarado</TableHead>
                    <TableHead className="text-right">Recibido</TableHead>
                    <TableHead className="text-right">Diferencia</TableHead>
                    <TableHead className="text-right">%</TableHead>
                    <TableHead className="text-right">Tolerancia</TableHead>
                    <TableHead>Conciliación</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {content.groups.map((group, index) => (
                    <TableRow key={index}>
                      <TableCell className="align-top">
                        <div className="flex flex-col gap-0.5">
                          <span className="font-medium">{groupTitle(group)}</span>
                          <span className="text-xs text-muted-foreground">{groupCounts(group)}</span>
                          {group.missing_weight_count > 0 && (
                            <span className="text-xs text-amber-800 dark:text-amber-200">{`${group.missing_weight_count} sin peso: comparación incompleta`}</span>
                          )}
                        </div>
                      </TableCell>
                      <TableCell className="text-right align-top tabular-nums">{formatKg(group.loaded_weight_kg)}</TableCell>
                      <TableCell className="text-right align-top tabular-nums">
                        <div className="flex flex-col items-end">
                          <span>{formatKg(group.declared_unload_kg)}</span>
                          {group.partial_reason && (
                            <span className="max-w-48 text-xs break-words whitespace-normal text-muted-foreground">{`Parcial: ${group.partial_reason}`}</span>
                          )}
                        </div>
                      </TableCell>
                      <TableCell className="text-right align-top tabular-nums">{formatKg(group.received_weight_kg)}</TableCell>
                      <TableCell className="text-right align-top tabular-nums">{formatSignedKg(group.discrepancy_kg)}</TableCell>
                      <TableCell className="text-right align-top tabular-nums">{formatPercent(group.discrepancy_percentage, true)}</TableCell>
                      <TableCell className="text-right align-top tabular-nums">{formatPercent(group.tolerance_percent)}</TableCell>
                      <TableCell className="align-top">
                        {/*
                          Spec 019 (T032): aquí queda la marca general. La
                          instantánea congelada del MDE no trae el id del grupo
                          ni su estado de conciliación (contracts §7 no lo agrega
                          a `GET manifest-unloads/{id}`), así que no hay a dónde
                          enlazar sin otra llamada.
                        */}
                        {group.requires_conciliation ? <ConciliationBadge /> : <Badge variant="outline">Dentro de la tolerancia</Badge>}
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Firmas</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {generalError && (
            <p className="text-sm text-destructive" role="alert">
              {generalError}
            </p>
          )}
          <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
            {STEPS.map((step, index) => {
              const signature = manifest.signatures.find((candidate) => candidate.role === step.role)
              const previousDone = index === 0 || signedRoles.has(STEPS[index - 1]!.role)
              const permitted = step.role === 'RECEIVER' ? manifest.permissions.can_sign_receiver : manifest.permissions.can_sign_carrier
              const canSign = !signature && !isVoided && SIGNABLE.has(statusCode) && previousDone && permitted
              const error = errors[step.role]
              return (
                <div key={step.role} role="group" aria-label={step.title} className="flex min-w-0 flex-col gap-2 rounded-lg border border-border p-3">
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-sm font-semibold">{step.title}</span>
                    <Badge variant={signature ? 'default' : 'outline'}>{signature ? 'Firmada' : 'Pendiente'}</Badge>
                  </div>
                  {signature ? (
                    <div className="flex flex-col text-sm">
                      <span>
                        {signature.signer_capacity
                          ? `${signature.signer_name ?? '—'} · ${CAPACITY_LABEL[signature.signer_capacity] ?? signature.signer_capacity}`
                          : (signature.signer_name ?? '—')}
                      </span>
                      <span className="text-xs text-muted-foreground">{formatDateTime(signature.signed_at)}</span>
                    </div>
                  ) : isVoided ? (
                    <span className="text-sm text-muted-foreground">Manifiesto anulado: ya no se firma.</span>
                  ) : !previousDone ? (
                    <span className="text-sm text-muted-foreground">Primero firma quien recibe en la planta.</span>
                  ) : canSign ? (
                    <>
                      <SignaturePad
                        roleLabel={step.padLabel}
                        isSaving={savingRole === step.role}
                        disabled={savingRole !== null}
                        error={error?.message ?? null}
                        onSave={(dataUrl) => void sign(step.role, dataUrl)}
                      />
                      {error?.sameSigner && <p className="text-sm text-muted-foreground">{SAME_SIGNER_HINT}</p>}
                    </>
                  ) : (
                    <span className="text-sm text-muted-foreground">
                      {step.role === 'RECEIVER'
                        ? 'La firma el personal de OPERACIONES de la planta que recibe.'
                        : 'La firma en sitio el conductor o el auxiliar asignado al recorrido.'}
                    </span>
                  )}
                </div>
              )
            })}
          </div>
          {manifest.signed_at && <p className="text-sm text-muted-foreground">{`Firmado por las dos partes el ${formatDateTime(manifest.signed_at)}.`}</p>}
        </CardContent>
      </Card>
    </div>
  )
}
