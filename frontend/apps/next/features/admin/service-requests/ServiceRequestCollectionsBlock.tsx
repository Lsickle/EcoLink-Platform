'use client'

import { useState } from 'react'
import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { downloadManifestLoadPdf, type ServiceRequestCollection, type ServiceRequestSchedulingStatus } from 'app/features/admin/api'
import { ManifestSigningDialog } from '../manifest-loads/ManifestSigningDialog'
import { manifestStatusBadge, manifestStatusLabel } from '../manifest-loads/manifestFormat'
import { formatDate } from 'app/features/admin/formatDate'
import { formatQuantity, formatWindow } from '../collection-routes/collectionRouteFormat'

const COLLECTION_STATUS: Record<ServiceRequestCollection['status'], { label: string; variant: 'default' | 'secondary' | 'destructive' | 'outline' }> = {
  CONFIRMED: { label: 'Confirmada', variant: 'default' },
  IN_ROUTE: { label: 'En ruta', variant: 'default' },
  COLLECTED: { label: 'Recogida', variant: 'outline' },
  NOT_COLLECTED: { label: 'No recogida', variant: 'destructive' },
  CANCELLED: { label: 'Cancelada', variant: 'destructive' },
}

// Estados de la cita (spec 010); el Generador solo recibe citas Programadas.
const RECEPTION_STATUS: Record<string, string> = {
  SCHEDULED: 'Programada',
  CANCELLED: 'Cancelada',
}

export const SCHEDULING_STATUS_LABEL: Record<ServiceRequestSchedulingStatus, string> = {
  UNSCHEDULED: 'Sin programar',
  PARTIAL: 'Programada parcialmente',
  SCHEDULED: 'Programada',
}

type CollectionManifest = NonNullable<ServiceRequestCollection['manifest_load']>

/**
 * Spec 013 (T086, T063, P9): manifiesto de la recolección para su Generador:
 * estado, "Ver manifiesto", "Descargar PDF" si ya está firmado y "Firmar
 * manifiesto" (firma remota del encargado, a nombre propio) si `can_sign`.
 */
function CollectionManifestActions({ manifest, onSign }: { manifest: CollectionManifest; onSign: (id: number) => void }) {
  const [error, setError] = useState<string | null>(null)
  return (
    <div className="flex flex-col gap-1">
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-muted-foreground">Manifiesto:</span>
        <span className="font-medium">{manifest.manifest_number}</span>
        <Badge variant={manifestStatusBadge(manifest.status?.code)}>{manifestStatusLabel(manifest.status)}</Badge>
        <Link
          href={`/admin/manifest-loads/${manifest.id}`}
          aria-label={`Ver manifiesto ${manifest.manifest_number}`}
          className="text-primary underline-offset-4 hover:underline"
        >
          Ver manifiesto
        </Link>
        {manifest.pdf_available && (
          <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={async () => {
              setError(null)
              try {
                await downloadManifestLoadPdf(manifest.id, manifest.manifest_number)
              } catch (caught) {
                setError(caught instanceof Error ? caught.message : 'No se pudo descargar el PDF.')
              }
            }}
          >
            Descargar PDF
          </Button>
        )}
        {manifest.can_sign && (
          <Button type="button" size="sm" onClick={() => onSign(manifest.id)}>
            Firmar manifiesto
          </Button>
        )}
      </div>
      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}
    </div>
  )
}

/**
 * Spec 012 (FR-018, FR-018a, D9): recolecciones de la Solicitud de Cargue
 * tal como las ve su Generador dueño (`collections[]` de `show()`): fecha,
 * franja, estado, placa y conductor, sus residuos y la recepción en planta.
 * La planta (nombre y dirección) solo llega en el flujo directo: si el
 * backend no la manda (cadena), no se muestra nada que la delate.
 */
export function ServiceRequestCollectionsBlock({
  collections,
  wasteNames,
  withdrawnItemIds = [],
}: {
  collections: ServiceRequestCollection[]
  /** Nombre del residuo por `waste_service_request_item_id`. */
  wasteNames: Record<number, string>
  /**
   * Spec 014 (FR-035, T061b M3): residuos adicionales retirados antes de
   * Recogido; se marcan "Retirado", igual que en "Ítems de la Solicitud".
   */
  withdrawnItemIds?: number[]
}) {
  const [signingId, setSigningId] = useState<number | null>(null)
  return (
    <section aria-label="Recolecciones">
      <Card>
        <CardContent className="flex flex-col gap-3">
          <h3 className="border-b border-border pb-3 text-sm font-semibold">Recolecciones</h3>
          {collections.length === 0 ? (
            <p className="text-sm text-muted-foreground">Todavía no hay recolecciones confirmadas para esta solicitud.</p>
          ) : (
            <ul className="flex flex-col gap-3">
              {collections.map((collection) => {
                const status = COLLECTION_STATUS[collection.status] ?? { label: '—', variant: 'outline' as const }
                return (
                  <li key={collection.transport_schedule_id} className="flex flex-col gap-1.5 rounded-lg border border-border p-3 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium">{collection.date ? formatDate(collection.date) : '—'}</span>
                      <span>{formatWindow(collection.pickup_window_start, collection.pickup_window_end)}</span>
                      <Badge variant={status.variant}>{status.label}</Badge>
                    </div>
                    <dl className="grid gap-x-4 gap-y-1 sm:grid-cols-2">
                      <div className="flex gap-1">
                        <dt className="text-muted-foreground">Vehículo:</dt>
                        <dd>{collection.vehicle?.plate_number ?? '—'}</dd>
                      </div>
                      <div className="flex gap-1">
                        <dt className="text-muted-foreground">Conductor:</dt>
                        <dd>{collection.driver?.full_name ?? '—'}</dd>
                      </div>
                    </dl>
                    <ul className="ml-4 list-disc">
                      {collection.items.map((item) => {
                        const name = wasteNames[item.waste_service_request_item_id] ?? 'Residuo'
                        if (withdrawnItemIds.includes(item.waste_service_request_item_id)) {
                          return (
                            <li key={item.waste_service_request_item_id} className="text-muted-foreground">
                              <del>{name}</del>{' '}
                              <Badge variant="secondary">Retirado</Badge>
                            </li>
                          )
                        }
                        return (
                          <li key={item.waste_service_request_item_id}>
                            {name} · {formatQuantity(item.scheduled_quantity)}
                            {item.actual_quantity !== null && ` · recogido: ${formatQuantity(item.actual_quantity)}`}
                          </li>
                        )
                      })}
                    </ul>
                    {collection.not_collected_reason && <span>Motivo: {collection.not_collected_reason}</span>}
                    {collection.reception && (
                      <span>
                        {`Recepción en planta: ${collection.reception.date ? formatDate(collection.reception.date) : '—'}, ${formatWindow(
                          collection.reception.start_at,
                          collection.reception.end_at
                        )} (${RECEPTION_STATUS[collection.reception.status] ?? 'Programada'})`}
                      </span>
                    )}
                    {collection.manifest_load && <CollectionManifestActions manifest={collection.manifest_load} onSign={setSigningId} />}
                    {collection.plant && (
                      <span className="text-muted-foreground">
                        {collection.plant.name}
                        {collection.plant.address ? ` · ${collection.plant.address}` : ''}
                      </span>
                    )}
                  </li>
                )
              })}
            </ul>
          )}
        </CardContent>
      </Card>
      {signingId !== null && (
        <ManifestSigningDialog manifestLoadId={signingId} title="Firmar como encargado" onClose={() => setSigningId(null)} />
      )}
    </section>
  )
}
