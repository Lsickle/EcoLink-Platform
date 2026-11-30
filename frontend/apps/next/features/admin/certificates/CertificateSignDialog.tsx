'use client'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { SignaturePad } from '../manifest-loads/SignaturePad'

/** Spec 029 (contracts §1, Clarification 15): solo el trazo; nombre y documento salen de la persona en el servidor. */
export type CertificateSignature = {
  signature: string
}

export const SIGNER_IDENTITY_MESSAGE = 'Complete su ficha de persona con su documento para poder firmar.'

/**
 * Spec 021 (T020, FR-007, FR-009) y spec 029 (Clarification 15): firma en
 * pantalla con el pad del MDE/manifiesto (spec 013). El nombre y el documento
 * de quien firma ya no se escriben: el servidor los toma de la persona del
 * usuario; aquí se muestran en solo lectura ("Firma como: …"). El padre llama
 * al API y pasa `signatureError` (422 `INVALID_SIGNATURE`) y `error` (otros).
 */
export function CertificateSignDialog({
  open,
  isWorking,
  signerName,
  signerDocument,
  signatureError = null,
  error = null,
  title = 'Firmar y emitir el certificado',
  description,
  submitLabel = 'Firmar y emitir',
  roleLabel = 'responsable técnico',
  onCancel,
  onSubmit,
}: {
  open: boolean
  isWorking: boolean
  /** Nombre de la persona del usuario autenticado. */
  signerName: string
  /** Tipo y número ("CC 52123456"); `null` si la ficha no lo tiene. */
  signerDocument: string | null
  signatureError?: string | null
  error?: string | null
  /** Spec 029: "Firmar como {casilla}". */
  title?: string
  description?: React.ReactNode
  /** Spec 029: "Firmar" o, en la última casilla, "Firmar y emitir". */
  submitLabel?: string
  roleLabel?: string
  onCancel: () => void
  onSubmit: (signature: CertificateSignature) => void
}) {
  return (
    <Dialog open={open} onOpenChange={(next) => !next && !isWorking && onCancel()}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>
            {description ??
              'Al firmar, el certificado queda emitido, con su número de la serie CER y su PDF, y no se podrá modificar. Para corregirlo después habrá que revocarlo.'}
          </DialogDescription>
        </DialogHeader>

        <div className="flex flex-col gap-1 rounded-md border border-border bg-muted/40 p-3 text-sm">
          <p className="font-medium">{`Firma como: ${signerName || '—'} · ${signerDocument ?? 'sin documento'}`}</p>
          <p className="text-xs text-muted-foreground">El nombre y el documento se toman de su ficha de persona.</p>
          {!signerDocument && <p className="text-xs text-amber-700 dark:text-amber-400">{SIGNER_IDENTITY_MESSAGE}</p>}
        </div>

        <SignaturePad
          roleLabel={roleLabel}
          saveLabel={submitLabel}
          isSaving={isWorking}
          error={signatureError}
          onSave={(signature) => onSubmit({ signature })}
        />

        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}

        <DialogFooter>
          <Button type="button" variant="outline" disabled={isWorking} onClick={onCancel}>
            Cancelar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
