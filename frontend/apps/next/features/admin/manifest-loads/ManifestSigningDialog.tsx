'use client'

import { useCallback, useEffect, useState } from 'react'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { fetchManifestLoad, type ManifestLoadDetail } from 'app/features/admin/api'
import { ManifestSigningPanel } from './ManifestSigningPanel'

export interface ManifestSigningDialogProps {
  manifestLoadId: number
  /** Si ya se tiene el detalle, no se vuelve a pedir al abrir. */
  manifest?: ManifestLoadDetail | null
  title?: string
  onClose: () => void
  onSigned?: (manifest: ManifestLoadDetail) => void
}

/**
 * Spec 013 (T075, research R10): `ManifestSigningPanel` en un diálogo que
 * ocupa toda la pantalla en el celular (390 px) y se centra en escritorio.
 * Ante un 409 recarga el manifiesto vigente y reinicia el panel.
 */
export function ManifestSigningDialog({ manifestLoadId, manifest: initial = null, title = 'Firmar manifiesto', onClose, onSigned }: ManifestSigningDialogProps) {
  const [manifest, setManifest] = useState<ManifestLoadDetail | null>(initial)
  const [error, setError] = useState<string | null>(null)
  const [reloads, setReloads] = useState(0)

  const load = useCallback(() => {
    setError(null)
    return fetchManifestLoad(manifestLoadId)
      .then((result) => {
        setManifest(result.manifest_load)
        setReloads((value) => value + 1)
      })
      .catch((caught) => setError(caught instanceof Error ? caught.message : 'No se pudo cargar el manifiesto.'))
  }, [manifestLoadId])

  useEffect(() => {
    if (!initial) void load()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [manifestLoadId])

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent
        data-testid="manifest-signing-dialog"
        className="h-dvh max-h-dvh w-full max-w-full min-w-0 grid-cols-1 content-start overflow-x-hidden overflow-y-auto rounded-none sm:h-auto sm:max-h-[90vh] sm:max-w-2xl sm:rounded-xl"
      >
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{manifest ? manifest.manifest_number : 'Cargando el manifiesto…'}</DialogDescription>
        </DialogHeader>
        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}
        {manifest ? (
          <ManifestSigningPanel
            key={`${manifest.id}-${reloads}`}
            manifest={manifest}
            onSigned={(updated) => onSigned?.(updated)}
            onReload={() => void load()}
          />
        ) : (
          !error && <EcoLinkSpinner />
        )}
      </DialogContent>
    </Dialog>
  )
}
