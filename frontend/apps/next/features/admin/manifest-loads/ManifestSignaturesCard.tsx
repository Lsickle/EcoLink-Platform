import { Badge } from '@/components/ui/badge'
import { Card, CardContent } from '@/components/ui/card'
import type { ManifestLoadSignature, ManifestLoadSignerRole } from 'app/features/admin/api'
import { SIGNER_ROLE_LABEL, formatDateTime, signatureRoleLabel } from './manifestFormat'

const ROLES: ManifestLoadSignerRole[] = ['GENERATOR_REPRESENTATIVE', 'DRIVER']

function SignatureEntry({ signature }: { signature: ManifestLoadSignature }) {
  const document = [signature.signer_document_type, signature.signer_document_number].filter(Boolean).join(' ')
  const remote = signature.capture_mode === 'REMOTE'
  const recordedBy = signature.recorded_by?.name ?? 'usuario no disponible'
  const remoteCarrier = remote && signature.role === 'DRIVER'
  return (
    <li className="flex flex-col gap-1 rounded-lg border border-border p-3 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-xs font-semibold text-muted-foreground uppercase">{signatureRoleLabel(signature.role, signature.signer_capacity, signature.capture_mode)}</span>
        <Badge>Firmado</Badge>
        {remote && <Badge variant="outline">Firma remota</Badge>}
      </div>
      <span className="font-medium">{signature.signer_name}</span>
      {document && <span className="text-muted-foreground">{document}</span>}
      {!signature.is_registered_contact && <span className="text-xs text-muted-foreground">No registrado como contacto</span>}
      <span className="text-xs text-muted-foreground">{`Firmado el ${formatDateTime(signature.signed_at)} (hora del servidor)`}</span>
      <span className="text-xs text-muted-foreground">
        {/* Spec 014 (T068, aclaración 32): la remota del transportador, a nombre de quien firmó (como el PDF). */}
        {remoteCarrier
          ? `Firma remota del transportador por ${signature.signer_name}`
          : remote
            ? `Firmado de forma remota por ${recordedBy}`
            : `Registrada en sitio por ${recordedBy}`}
      </span>
      {/* P10: la API solo los entrega al personal de EcoLink. */}
      {signature.ip_address && <span className="text-xs text-muted-foreground">{`Dirección IP: ${signature.ip_address}`}</span>}
      {signature.user_agent && <span className="text-xs break-all text-muted-foreground">{`Dispositivo: ${signature.user_agent}`}</span>}
    </li>
  )
}

/**
 * Spec 013 (FR-006, FR-020, P9, P10): firmas del encargado del Generador y
 * del conductor, con la hora del servidor y quién la registró. Nunca la
 * imagen: solo vive en el PDF (R7.4).
 */
export function ManifestSignaturesCard({
  signatures,
  nextSigner,
}: {
  signatures: ManifestLoadSignature[]
  nextSigner: ManifestLoadSignerRole | null
}) {
  return (
    <section aria-label="Firmas">
      <Card>
        <CardContent className="flex flex-col gap-3">
          <h3 className="border-b border-border pb-3 text-sm font-semibold">Firmas</h3>
          <ul className="grid gap-3 sm:grid-cols-2">
            {ROLES.map((role) => {
              const found = signatures.find((signature) => signature.role === role)
              if (found) return <SignatureEntry key={role} signature={found} />
              return (
                <li key={role} className="flex flex-col gap-1 rounded-lg border border-dashed border-border p-3 text-sm">
                  <span className="text-xs font-semibold text-muted-foreground uppercase">{SIGNER_ROLE_LABEL[role]}</span>
                  <span className="text-muted-foreground">
                    {nextSigner === role
                      ? role === 'DRIVER'
                        ? 'Pendiente de la firma del transportador (conductor o auxiliar)'
                        : 'Pendiente de la firma del encargado'
                      : 'Sin firma'}
                  </span>
                </li>
              )
            })}
          </ul>
        </CardContent>
      </Card>
    </section>
  )
}
