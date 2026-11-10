'use client'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import type { SuggestOrderProposal } from 'app/features/admin/api'
import { formatKm } from './collectionRouteFormat'

export function formatDuration(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined) return '—'
  const minutes = Math.round(seconds / 60)
  const hours = Math.floor(minutes / 60)
  const rest = minutes % 60
  return hours > 0 ? `${hours} h ${rest} min` : `${rest} min`
}

function visitsText(name: string, current: number, proposed: number): string {
  if (proposed > current) {
    const added = proposed - current
    return `Agrega ${added} ${added === 1 ? 'visita' : 'visitas'} a ${name} (de ${current} a ${proposed}).`
  }
  return `Junta las visitas a ${name} (de ${current} a ${proposed}).`
}

/**
 * Spec 012b (US4, FR-017, FR-019, P4, T099): propuesta de "Sugerir orden"
 * ANTES de aplicarla: km actual, propuesto y diferencia (sobre las mismas
 * paradas, de base a base), duración, paradas que no cumplen y cambios en
 * las visitas a planta. "Descartar" no llama al servidor; "Aceptar" reordena
 * el estado local y el usuario guarda (en Confirmado es reprogramar).
 */
export function SuggestOrderDialog({
  open,
  proposal,
  isConfirmed,
  describeStop,
  plantName,
  onAccept,
  onDiscard,
}: {
  open: boolean
  proposal: SuggestOrderProposal | null
  isConfirmed: boolean
  /** Código de la solicitud de una parada (`stop_id`) para los issues. */
  describeStop: (stopId: number | null | undefined, transportScheduleId?: number | null) => string | null
  plantName: (unloadBranchId: number) => string | null
  onAccept: () => void
  onDiscard: () => void
}) {
  return (
    <Dialog open={open && proposal !== null} onOpenChange={(next) => !next && onDiscard()}>
      {/* Hallazgo navegador 012b (A): alto máximo con scroll interno; el pie
          (Descartar/Aceptar) queda siempre visible aunque haya muchos avisos. */}
      <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Orden sugerido</DialogTitle>
          <DialogDescription>Revise la propuesta. No se aplica hasta que la acepte, y después puede seguir moviendo paradas a mano.</DialogDescription>
        </DialogHeader>
        {proposal && (
          <div data-testid="suggest-order-body" className="-mx-4 flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-4 text-sm">
            {/* Revisión 2026-11-10: sin comparación válida (otras paradas, km parciales) se muestra el motivo, no km. */}
            {proposal.km_comparison?.available === false ? (
              <p className="rounded-lg border border-border p-3 text-muted-foreground">
                {proposal.km_comparison.message ?? 'Sin dato: no se pueden comparar los km de esta propuesta.'}
              </p>
            ) : (
              <dl className="grid grid-cols-3 gap-2 rounded-lg border border-border p-3">
                <div>
                  <dt className="text-xs text-muted-foreground">Km actuales</dt>
                  <dd className="font-medium">{formatKm(proposal.km_current)}</dd>
                </div>
                <div>
                  <dt className="text-xs text-muted-foreground">Km propuestos</dt>
                  <dd className="font-medium">{formatKm(proposal.km_proposed)}</dd>
                </div>
                <div>
                  <dt className="text-xs text-muted-foreground">Diferencia</dt>
                  <dd className={proposal.km_difference !== null && proposal.km_difference < 0 ? 'font-medium text-green-700 dark:text-green-400' : 'font-medium'}>
                    {formatKm(proposal.km_difference)}
                  </dd>
                </div>
                <div className="col-span-3 text-xs text-muted-foreground">
                  Duración: {formatDuration(proposal.duration_current_seconds)} actual · {formatDuration(proposal.duration_proposed_seconds)} propuesta.
                  Comparado sobre {proposal.compared_stops_count} {proposal.compared_stops_count === 1 ? 'parada' : 'paradas'} con ubicación, de la base a la base.
                </div>
              </dl>
            )}

            {proposal.unload_changes.length > 0 && (
              <ul className="ml-4 list-disc">
                {proposal.unload_changes.map((change) => (
                  <li key={change.unload_branch_id}>
                    {visitsText(plantName(change.unload_branch_id) ?? `la planta ${change.unload_branch_id}`, change.visits_current, change.visits_proposed)}
                  </li>
                ))}
              </ul>
            )}

            {proposal.issues.length > 0 && (
              <section aria-label="Paradas que no cumplen" className="rounded-lg border border-amber-500/60 bg-amber-50 p-3 dark:bg-amber-950/30">
                <p className="mb-1 font-medium">Avisos (la propuesta igual se puede aceptar)</p>
                <ul className="ml-4 list-disc">
                  {proposal.issues.map((issue, index) => {
                    const label = describeStop(issue.stop_id, issue.transport_schedule_id)
                    return (
                      <li key={`${issue.code}-${issue.stop_id ?? index}-${index}`}>
                        {label && <span className="font-medium">{label}:</span>} {issue.message}
                      </li>
                    )
                  })}
                </ul>
              </section>
            )}

            {isConfirmed && (
              <p className="rounded-lg border border-border bg-muted/40 p-2 text-xs">
                Aceptar esta propuesta es reprogramar el recorrido confirmado: al guardar se avisará a los Generadores afectados y, si una planta ya
                había aprobado o agendado su Solicitud de Descargue, volverá a revisión.
              </p>
            )}

            {proposal.attribution && <p className="text-[11px] text-muted-foreground">{proposal.attribution}</p>}
          </div>
        )}
        <DialogFooter className="shrink-0">
          <Button variant="outline" onClick={onDiscard}>
            Descartar
          </Button>
          <Button onClick={onAccept}>Aceptar propuesta</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
