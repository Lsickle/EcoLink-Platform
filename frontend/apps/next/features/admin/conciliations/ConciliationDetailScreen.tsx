'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState } from 'react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, NotFoundError } from 'app/lib/api-client'
import { downloadFile } from 'app/features/admin/api'
import {
  acceptConciliation,
  conciliationRejectionOf,
  counterConciliation,
  getConciliation,
} from 'app/features/admin/conciliationApi'
import type { ConciliationActor, ConciliationDetail, ConciliationTimelineEvent } from 'app/features/admin/conciliationTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { formatKg, groupTitle } from '../unload-receptions/receptionFormat'
import { WeightDistributionBadge } from '../unload-receptions/WeightDistributionBadge'
import { ConciliationComparisonTable, InfoField } from './ConciliationComparison'
import { ConciliationProposalForm } from './ConciliationProposalForm'
import {
  CONCILIATION_STATUS_LABEL,
  PROPOSAL_STATUS_BADGE,
  PROPOSAL_STATUS_LABEL,
  TIMELINE_EVENT_LABEL,
} from './conciliationFormat'

const LINK_CLASS = 'min-w-0 break-all text-left font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'

const NOT_FOUND_MESSAGE = 'No se encontró la conciliación o no tiene acceso a ella.'
const CHANGED_MESSAGE =
  'La conciliación cambió mientras la revisaba (otra persona ya respondió). Se cargó la versión vigente; revísela antes de actuar.'

function errorText(error: unknown): string {
  if (error instanceof NotFoundError) return NOT_FOUND_MESSAGE
  const rejection = conciliationRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'Error inesperado.'
}

/** Línea de tiempo (FR-018): "Ana P. (Transportes Andes)". */
function timelineActorText(event: ConciliationTimelineEvent): string {
  if (event.user && event.organization) return `${event.user} (${event.organization})`
  return event.user ?? event.organization ?? '—'
}

function actorText(actor: ConciliationActor | null): string {
  if (!actor) return '—'
  const org = actor.organization.name ?? 'Organización sin nombre'
  return actor.user ? `${actor.user} (${org})` : org
}

/**
 * Spec 019 (T020, US1 escenarios 2–4, FR-006 a FR-008, FR-019, FR-021):
 * detalle de una conciliación. Encabezado, comparativo fijo (FR-013),
 * propuestas en orden y cantidad acordada. "Aceptar" y "Rechazar y
 * contraproponer" solo con `permissions.can_accept` / `can_counter` (el
 * turno lo decide el servidor). 409 `CONCILIATION_CHANGED` → aviso y recarga.
 */
export function ConciliationDetailScreen({ uuid }: { uuid: string }) {
  const { isAuthorized } = useRequireAuth('conciliations.read')
  const [conciliation, setConciliation] = useState<ConciliationDetail | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [confirmingAccept, setConfirmingAccept] = useState(false)
  const [countering, setCountering] = useState(false)
  const [isWorking, setIsWorking] = useState(false)
  const [downloadError, setDownloadError] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      setConciliation(await getConciliation(uuid))
      setLoadError(null)
    } catch (error) {
      setLoadError(errorText(error))
    }
  }, [uuid])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  if (!isAuthorized || (!conciliation && !loadError)) return <EcoLinkSpinner />
  if (!conciliation) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const current = conciliation
  const pending = [...current.proposals].reverse().find((item) => item.status === 'PENDING') ?? null
  const canAccept = current.status === 'OPEN' && Boolean(current.permissions.can_accept) && pending !== null
  const canCounter = current.status === 'OPEN' && Boolean(current.permissions.can_counter) && pending !== null
  const statusLabel = current.status_name ?? CONCILIATION_STATUS_LABEL[current.status] ?? current.status

  /** FR-019: otra acción ganó; se avisa y se recarga. */
  function handleConflict(error: unknown): boolean {
    if (conciliationRejectionOf(error)?.code !== 'CONCILIATION_CHANGED') return false
    setCountering(false)
    setConfirmingAccept(false)
    setNotice(CHANGED_MESSAGE)
    void load()
    return true
  }

  async function accept() {
    if (!pending) return
    setIsWorking(true)
    setActionError(null)
    setNotice(null)
    try {
      setConciliation(await acceptConciliation(uuid, { proposalUuid: pending.uuid }))
      setConfirmingAccept(false)
      setNotice(`Conciliación acordada en ${formatKg(pending.quantity_kg)}.`)
    } catch (error) {
      if (!handleConflict(error)) {
        setConfirmingAccept(false)
        setActionError(errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  /** FR-017: evidencias por `GET files/{id}/download` (autoriza `ConciliationProposalPolicy`). */
  async function downloadEvidence(id: number, filename: string) {
    setDownloadError(null)
    try {
      await downloadFile(id, filename)
    } catch (error) {
      setDownloadError(error instanceof Error ? error.message : 'Error inesperado.')
    }
  }

  return (
    <div className="flex flex-col gap-4">
      {notice && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="status">
          {notice}
        </p>
      )}

      <Card>
        <CardHeader className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <CardTitle className="text-base">{current.reference_number}</CardTitle>
          <div className="flex flex-wrap gap-2">
            <Badge variant={current.status === 'AGREED' ? 'default' : 'outline'}>{statusLabel}</Badge>
            {current.mode === 'SINGLE_PARTY' && <Badge variant="secondary">Una sola parte</Badge>}
          </div>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {current.mode === 'SINGLE_PARTY' && (
            <p className="rounded-md border border-border bg-muted/40 p-2 text-sm" role="note">
              Conciliación registrada por una sola parte: no hubo contraparte que aceptara o rechazara (la receptora es un gestor externo,
              o transportadora y receptora son la misma organización).
            </p>
          )}
          {current.status === 'OPEN' && current.awaiting_organization && (
            <p className="text-sm font-medium">{`Esperando respuesta de ${current.awaiting_organization.name ?? 'la otra organización'}`}</p>
          )}
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <InfoField label="Tratamiento · gestor">{groupTitle(current.group)}</InfoField>
            <InfoField label="Recorrido">{current.route.code ?? '—'}</InfoField>
            <InfoField label="Sede receptora">{current.reception.receiving_branch.name ?? '—'}</InfoField>
            <InfoField label="Transportadora">{current.carrier_organization.name ?? '—'}</InfoField>
            <InfoField label="Receptora">{current.receiving_organization.name ?? '—'}</InfoField>
            <InfoField label="Pesado">{formatDateTime(current.group.weighed_at)}</InfoField>
            {/* Spec 020 (T045, FR-023, FR-024, contracts §7): distribución del descargue. */}
            {current.weight_distribution && (
              <InfoField label="Distribución de pesos">
                <WeightDistributionBadge distribution={current.weight_distribution} receptionUuid={current.reception.uuid} />
              </InfoField>
            )}
            {current.manifest_unload && (
              <InfoField label="Manifiesto de descargue">
                <Link
                  href={`/admin/manifest-unloads/${current.manifest_unload.id}`}
                  className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
                >
                  {current.manifest_unload.number}
                </Link>
              </InfoField>
            )}
          </div>
          {current.status === 'AGREED' && (
            <div className="grid grid-cols-1 gap-3 rounded-md border border-border bg-muted/40 p-3 sm:grid-cols-3">
              <InfoField label="Cantidad acordada">
                <span className="font-semibold tabular-nums">{formatKg(current.agreed_quantity_kg)}</span>
              </InfoField>
              <InfoField label="Acordada el">{formatDateTime(current.agreed_at)}</InfoField>
              <InfoField label="Aceptó">{actorText(current.agreed_by)}</InfoField>
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Comparativo al abrir</CardTitle>
        </CardHeader>
        <CardContent>
          <ConciliationComparisonTable group={current.group} />
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Propuestas</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          <div className="overflow-x-auto rounded-lg border border-border">
            <Table aria-label="Propuestas">
              <TableHeader>
                <TableRow>
                  <TableHead>#</TableHead>
                  <TableHead className="text-right">Cantidad</TableHead>
                  <TableHead>Motivo</TableHead>
                  <TableHead>Propuso</TableHead>
                  <TableHead>Fecha</TableHead>
                  <TableHead>Estado</TableHead>
                  <TableHead>Evidencias</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {[...current.proposals]
                  .sort((a, b) => a.sequence - b.sequence)
                  .map((item) => (
                    <TableRow key={item.uuid}>
                      <TableCell className="align-top tabular-nums">{item.sequence}</TableCell>
                      <TableCell className="text-right align-top tabular-nums">{formatKg(item.quantity_kg)}</TableCell>
                      <TableCell className="max-w-72 align-top break-words whitespace-pre-line">{item.reason}</TableCell>
                      <TableCell className="align-top">{actorText(item.proposed_by)}</TableCell>
                      <TableCell className="align-top">{formatDateTime(item.created_at)}</TableCell>
                      <TableCell className="align-top">
                        <Badge variant={PROPOSAL_STATUS_BADGE[item.status]}>{PROPOSAL_STATUS_LABEL[item.status] ?? item.status}</Badge>
                      </TableCell>
                      <TableCell className="align-top">
                        {item.evidence.length === 0 ? (
                          <span className="text-muted-foreground">—</span>
                        ) : (
                          <ul className="flex flex-col gap-0.5">
                            {item.evidence.map((file) => (
                              <li key={file.id}>
                                <button
                                  type="button"
                                  aria-label={`Descargar ${file.original_filename}`}
                                  className={LINK_CLASS}
                                  onClick={() => void downloadEvidence(file.id, file.original_filename)}
                                >
                                  {file.original_filename}
                                </button>
                              </li>
                            ))}
                          </ul>
                        )}
                      </TableCell>
                    </TableRow>
                  ))}
              </TableBody>
            </Table>
          </div>

          {downloadError && (
            <p className="text-sm text-destructive" role="alert">
              {downloadError}
            </p>
          )}

          {actionError && (
            <p className="text-sm text-destructive" role="alert">
              {actionError}
            </p>
          )}

          {countering && pending ? (
            <div className="flex flex-col gap-2 rounded-md border border-border p-3">
              <h3 className="text-sm font-semibold">Rechazar y contraproponer</h3>
              <ConciliationProposalForm
                mode="counter"
                loadedWeightKg={current.group.loaded_weight_kg}
                rejectedQuantityKg={pending.quantity_kg}
                rejectedOrganizationName={pending.proposed_by.organization.name}
                submit={(values) => counterConciliation(uuid, { proposalUuid: pending.uuid, ...values })}
                onSubmitted={(result) => {
                  setConciliation(result.conciliation)
                  setCountering(false)
                  setNotice('Contrapropuesta enviada. Ahora le toca responder a la otra organización.')
                }}
                onError={handleConflict}
                onCancel={() => setCountering(false)}
              />
            </div>
          ) : (
            (canAccept || canCounter) && (
              <div className="flex flex-col gap-2 sm:flex-row sm:justify-end">
                {canCounter && (
                  <Button
                    type="button"
                    variant="outline"
                    disabled={isWorking}
                    onClick={() => {
                      setActionError(null)
                      setNotice(null)
                      setCountering(true)
                    }}
                  >
                    Rechazar y contraproponer
                  </Button>
                )}
                {canAccept && (
                  <Button type="button" disabled={isWorking} onClick={() => setConfirmingAccept(true)}>
                    Aceptar
                  </Button>
                )}
              </div>
            )
          )}
        </CardContent>
      </Card>

      {/* T032 (US4, FR-018, RN-CNC-025): línea de tiempo, en el orden del servidor. */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Línea de tiempo</CardTitle>
        </CardHeader>
        <CardContent>
          {current.timeline.length === 0 ? (
            <p className="text-sm text-muted-foreground">Todavía no hay eventos registrados.</p>
          ) : (
            <ol aria-label="Línea de tiempo" className="flex flex-col gap-3 border-l border-border pl-4">
              {current.timeline.map((event, index) => (
                <li key={`${event.type}-${event.at}-${index}`} className="relative flex flex-col gap-0.5 text-sm">
                  <span aria-hidden="true" className="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-background bg-primary" />
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{TIMELINE_EVENT_LABEL[event.type] ?? event.type}</span>
                    {event.quantity_kg !== null && <span className="tabular-nums">{formatKg(event.quantity_kg)}</span>}
                  </div>
                  <span className="text-muted-foreground">{`${timelineActorText(event)} · ${formatDateTime(event.at)}`}</span>
                </li>
              ))}
            </ol>
          )}
        </CardContent>
      </Card>

      {pending && (
        <AlertDialog open={confirmingAccept} onOpenChange={(open) => !open && setConfirmingAccept(false)}>
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>Aceptar la propuesta</AlertDialogTitle>
              <AlertDialogDescription>
                {`Acepta ${formatKg(pending.quantity_kg)} propuestos por ${pending.proposed_by.organization.name ?? 'la otra organización'}. La conciliación queda acordada en esa cantidad y no se puede cambiar. El peso de báscula y el manifiesto no cambian.`}
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
              <AlertDialogAction disabled={isWorking} onClick={() => void accept()}>
                {`Aceptar ${formatKg(pending.quantity_kg)}`}
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      )}
    </div>
  )
}
