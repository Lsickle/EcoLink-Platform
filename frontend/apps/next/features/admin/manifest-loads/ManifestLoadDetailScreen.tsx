'use client'

import { useEffect, useState } from 'react'
import Link from 'next/link'
import { FileSignatureIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import {
  ApiValidationError,
  cancelManifestLoad,
  downloadManifestLoadPdf,
  fetchManifestLoad,
  generateManifestLoad,
  startManifestLoadTransit,
  type ManifestLoadDetail,
} from 'app/features/admin/api'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ManifestDeliveriesCard } from './ManifestDeliveriesCard'
import { ManifestLinesTable } from './ManifestPreview'
import { ManifestRetentionBadge } from './ManifestRetentionBadge'
import { ManifestSignaturesCard } from './ManifestSignaturesCard'
import { ManifestSigningDialog } from './ManifestSigningDialog'
import { collectedAtLabel, formatDateTime, formatHash, isReplacementManifest, manifestStatusBadge, manifestStatusLabel } from './manifestFormat'

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-1.5">
      <span className="text-sm font-medium">{label}</span>
      <div className="text-sm text-muted-foreground">{children}</div>
    </div>
  )
}

function ManifestLinkText({ link }: { link: { id: number; manifest_number: string; status?: { code: string; name?: string | null } | null } }) {
  return (
    <Link href={`/admin/manifest-loads/${link.id}`} className="font-medium text-primary underline-offset-4 hover:underline">
      {link.manifest_number}
      {link.status ? ` (${manifestStatusLabel(link.status)})` : ''}
    </Link>
  )
}

/**
 * Spec 013 (US1, US3, US4, US5, US6): detalle del manifiesto de cargue
 * armado por `ManifestLoadPresenter`. Muestra lo que llega y nada más: fuera
 * del flujo directo el Generador no recibe la planta (D9/D10, P1) y la web no
 * la reconstruye; la IP y el user agent solo llegan al personal de EcoLink
 * (P10).
 *
 * - Firmar: `permissions.can_sign`, nunca el personal de EcoLink (M1). En sitio
 *   firman los dos roles el conductor o el auxiliar del recorrido o, sin
 *   recorrido, de la programación (spec 014, aclaraciones 31 y 34; Logística
 *   ya no firma en sitio: el backend no le da `signable_roles` y aquí se le
 *   explica quién firma); el usuario del Generador, solo como encargado y de
 *   forma remota (P9).
 * - "Descargar PDF" con `document.pdf_available` (CU-034.12).
 * - Anulado (P2): motivo y enlaces al reemplazo y al reemplazado.
 * - Flujo viejo (sin recorrido): Generar, Iniciar tránsito (P11) y Cancelar.
 *   El presenter no trae permisos de esas transiciones: se ofrecen al
 *   transportador con el permiso del rol y el backend decide (403/422).
 */
export function ManifestLoadDetailScreen({ manifestLoadId }: { manifestLoadId: number | string }) {
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('manifest_loads.read')

  const [detail, setDetail] = useState<ManifestLoadDetail | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [transitionError, setTransitionError] = useState<string | null>(null)
  const [busyAction, setBusyAction] = useState<'generate' | 'transit' | 'cancel' | null>(null)
  const [signingOpen, setSigningOpen] = useState(false)
  const [downloadError, setDownloadError] = useState<string | null>(null)

  function reload() {
    return fetchManifestLoad(manifestLoadId).then((result) => {
      setDetail(result.manifest_load)
      setLoadError(null)
    })
  }

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    reload()
      .catch((error) => {
        if (cancelled) return
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, manifestLoadId])

  async function runTransition(action: 'generate' | 'transit' | 'cancel') {
    setTransitionError(null)
    setBusyAction(action)
    try {
      if (action === 'generate') await generateManifestLoad(manifestLoadId)
      else if (action === 'transit') await startManifestLoadTransit(manifestLoadId)
      else await cancelManifestLoad(manifestLoadId)
      await reload()
    } catch (error) {
      setTransitionError(errorMessage(error, 'manifest_status'))
    } finally {
      setBusyAction(null)
    }
  }

  async function downloadPdf(manifest: ManifestLoadDetail) {
    setDownloadError(null)
    try {
      await downloadManifestLoadPdf(manifest.id, manifest.manifest_number)
    } catch (error) {
      setDownloadError(error instanceof Error ? error.message : 'No se pudo descargar el PDF.')
    }
  }

  if (!isAuthorized || isLoading) return <EcoLinkSpinner />

  if (loadError || !detail) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError ?? 'No se encontró el manifiesto de cargue.'}
      </p>
    )
  }

  const permissions = user?.permissions ?? []
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const isCarrier = isPlatformStaff || (detail.carrier?.id !== undefined && detail.carrier.id === user?.tenant_organization_id)
  const statusCode = detail.status?.code
  const isRouteFlow = detail.transport_route_stop_id !== null
  const canUpdate = isCarrier && permissions.includes('manifest_loads.update')
  const canGenerate = canUpdate && statusCode === 'DRAFT'
  const canStartTransit = canUpdate && !isRouteFlow && statusCode === 'SIGNED'
  const canCancel =
    isCarrier && permissions.includes('manifest_loads.cancel') && !isRouteFlow && (statusCode === 'GENERATED' || statusCode === 'PARTIALLY_SIGNED')
  // Spec 014 (US6, T068): Logística firma como transportador solo de forma remota y solo en un reemplazo.
  const remoteCarrier = detail.carrier_signer?.capture_mode === 'REMOTE'
  const remoteSigner = detail.signing_mode === 'REMOTE' && !remoteCarrier
  // Cuarta ronda (M1): el personal de EcoLink no firma en ningún rol (403).
  const canSign = !isPlatformStaff && detail.signing_mode !== null && detail.permissions.can_sign && detail.next_signer !== null
  const signLabel = remoteCarrier ? 'Firmar de forma remota como transportador' : remoteSigner ? 'Firmar como encargado' : 'Firmar manifiesto'
  // Spec 014 (T072, aclaraciones 31 y 34): el transportador que no puede firmar
  // (Logística, ADMINISTRADOR) ve quién registra las firmas en sitio.
  const showsOnSiteSignersHint =
    !isPlatformStaff &&
    isCarrier &&
    detail.signing_mode === null &&
    detail.next_signer !== null &&
    (statusCode === 'GENERATED' || statusCode === 'PARTIALLY_SIGNED')
  const onSiteSignersHint = `Las firmas en sitio las registra el conductor o el auxiliar ${isRouteFlow ? 'del recorrido' : 'de la programación'} desde su cuenta de EcoLink.`
  const waitsRepresentativeForRemoteCarrier = !isPlatformStaff && remoteCarrier && detail.next_signer === 'GENERATOR_REPRESENTATIVE'
  const pdfAvailable = detail.document.pdf_available
  const driverDocument = [detail.driver.document_type, detail.driver.document_number].filter(Boolean).join(' ')

  return (
    <div className="flex flex-col gap-4">
      <Card className="overflow-hidden py-0">
        <CardHeader className="flex flex-col gap-3 pt-4 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex items-start gap-3">
            <div className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
              <FileSignatureIcon className="size-5" aria-hidden="true" />
            </div>
            <div className="flex flex-col gap-1">
              <div className="flex flex-wrap items-center gap-2">
                <CardTitle className="text-xl">{detail.manifest_number}</CardTitle>
                <Badge variant={manifestStatusBadge(statusCode)}>{manifestStatusLabel(detail.status)}</Badge>
                <ManifestRetentionBadge retention={detail.retention} />
              </div>
              <p className="text-sm text-muted-foreground">
                {detail.carrier?.legal_name ?? '—'}
                {detail.transport_schedule ? ` · ${detail.transport_schedule.schedule_number}` : ''}
              </p>
            </div>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {canSign && (
              <Button size="sm" onClick={() => setSigningOpen(true)}>
                {signLabel}
              </Button>
            )}
            {pdfAvailable && (
              <Button size="sm" variant="outline" onClick={() => void downloadPdf(detail)}>
                Descargar PDF
              </Button>
            )}
            {canGenerate && (
              <Button size="sm" disabled={busyAction !== null} onClick={() => void runTransition('generate')}>
                {busyAction === 'generate' ? 'Generando…' : 'Generar'}
              </Button>
            )}
            {canStartTransit && (
              <Button size="sm" disabled={busyAction !== null} onClick={() => void runTransition('transit')}>
                {busyAction === 'transit' ? 'Iniciando…' : 'Iniciar tránsito'}
              </Button>
            )}
            {canCancel && (
              <Button size="sm" variant="outline" disabled={busyAction !== null} onClick={() => void runTransition('cancel')}>
                {busyAction === 'cancel' ? 'Cancelando…' : 'Cancelar'}
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent className="flex flex-col gap-2 pb-4">
          {waitsRepresentativeForRemoteCarrier && (
            <p className="text-sm text-muted-foreground">Podrá firmar de forma remota como transportador cuando firme el encargado del Generador.</p>
          )}
          {showsOnSiteSignersHint && <p className="text-sm text-muted-foreground">{onSiteSignersHint}</p>}
          {transitionError && (
            <p className="text-sm text-destructive" role="alert">
              {transitionError}
            </p>
          )}
          {downloadError && (
            <p className="text-sm text-destructive" role="alert">
              {downloadError}
            </p>
          )}
          {detail.document.document_hash && (
            <p className="flex flex-wrap gap-1 text-xs text-muted-foreground">
              <span>Huella del documento:</span>
              <span className="font-mono break-all">{formatHash(detail.document.document_hash)}</span>
            </p>
          )}
          {/* Cuarta ronda (M2): huella de los bytes del PDF; opcional mientras el backend la expone. */}
          {detail.document.pdf_sha256 && (
            <p className="flex flex-wrap gap-1 text-xs text-muted-foreground">
              <span>Huella del archivo:</span>
              <span className="font-mono break-all">{formatHash(detail.document.pdf_sha256)}</span>
            </p>
          )}
        </CardContent>
      </Card>

      {detail.void && (
        <div role="alert" aria-label="Manifiesto anulado" className="flex flex-col gap-1 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
          <span className="font-semibold">Anulado</span>
          <span>{`Motivo: ${detail.void.reason ?? '—'}`}</span>
          <span className="text-muted-foreground">
            {`Anulado el ${formatDateTime(detail.void.voided_at)}${detail.void.voided_by ? ` por ${detail.void.voided_by.name}` : ''}.`}
          </span>
          {detail.replaced_by && (
            <span>
              Lo reemplaza el manifiesto <ManifestLinkText link={detail.replaced_by} />.
            </span>
          )}
        </div>
      )}
      {detail.replaces && (
        <p className="rounded-lg border border-border bg-muted/40 p-3 text-sm">
          Este manifiesto reemplaza al anulado <ManifestLinkText link={detail.replaces} />.
        </p>
      )}

      <Card>
        <CardContent className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <InfoField label="Generador">{detail.generator?.legal_name ?? '—'}</InfoField>
          <InfoField label="Sede">
            {detail.branch?.name ?? '—'}
            {detail.branch?.address ? ` · ${detail.branch.address}` : ''}
            {detail.branch?.municipality ? `, ${detail.branch.municipality}` : ''}
          </InfoField>
          <InfoField label="Transportador">{detail.carrier?.legal_name ?? '—'}</InfoField>
          <InfoField label="Placa">{detail.vehicle.plate_number ?? '—'}</InfoField>
          <InfoField label="Conductor">
            {detail.driver.full_name ?? '—'}
            {driverDocument ? ` · ${driverDocument}` : ''}
          </InfoField>
          {/* Spec 014 (FR-012, FR-013): mismas filas que el PDF v3; "—" en los anteriores a la v3. */}
          <InfoField label="Hora de llegada al punto">{formatDateTime(detail.arrived_at)}</InfoField>
          <InfoField label={collectedAtLabel(isReplacementManifest(detail))}>{formatDateTime(detail.collected_at)}</InfoField>
          <InfoField label="Planta de destino">
            {detail.destination_plant ? (
              `${detail.destination_plant.name}${detail.destination_plant.address ? ` · ${detail.destination_plant.address}` : ''}`
            ) : (
              'Asignada por el transportador'
            )}
          </InfoField>
        </CardContent>
      </Card>

      {/* Spec 016 (T024, decisión 2, FR-007, aclaración 10): anexo trazable, sin motivo. */}
      {detail.transfers && detail.transfers.length > 0 && (
        <section aria-label="Transbordo" className="flex flex-col gap-2 rounded-lg border border-amber-500/60 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
          <h3 className="font-semibold">Transbordo</h3>
          <ul className="flex flex-col gap-1">
            {detail.transfers.map((transfer, index) => (
              <li key={`${transfer.at ?? ''}-${index}`}>
                {`De ${transfer.from_plate ?? '—'} a ${transfer.to_plate ?? '—'}, el ${formatDateTime(transfer.at)}`}
                {transfer.new_driver_name ? ` · Conductor: ${transfer.new_driver_name}` : ''}
              </li>
            ))}
          </ul>
          <p className="text-xs text-muted-foreground">
            {statusCode === 'SIGNED' || statusCode === 'IN_TRANSIT'
              ? 'La carga de este manifiesto pasó al vehículo nuevo después de su generación. El manifiesto firmado no cambia: conserva el vehículo y el conductor con los que se recogió.'
              : 'Este manifiesto se generó antes del transbordo; conserva el vehículo con el que se recogió.'}
          </p>
        </section>
      )}

      <ManifestSignaturesCard signatures={detail.signatures} nextSigner={detail.next_signer} />

      <Card>
        <CardContent className="flex flex-col gap-4">
          <h3 className="border-b border-border pb-3 text-sm font-semibold">Residuos</h3>
          <ManifestLinesTable lines={detail.items} />
        </CardContent>
      </Card>

      {(pdfAvailable || detail.deliveries.length > 0) && (
        <ManifestDeliveriesCard
          manifestId={detail.id}
          deliveries={detail.deliveries}
          canResend={detail.permissions.can_resend}
          onResent={() => void reload()}
        />
      )}

      {signingOpen && (
        <ManifestSigningDialog
          manifestLoadId={detail.id}
          manifest={detail}
          title={signLabel}
          onClose={() => {
            setSigningOpen(false)
            void reload()
          }}
          onSigned={(updated) => setDetail(updated)}
        />
      )}
    </div>
  )
}
