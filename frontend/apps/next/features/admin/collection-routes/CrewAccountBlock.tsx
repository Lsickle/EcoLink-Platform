'use client'

import Link from 'next/link'
import type { CollectionRouteMissingCrew, CollectionRouteRejection } from 'app/features/admin/api'

export const CREW_ROLE_LABEL: Record<string, string> = { CONDUCTOR: 'Conductor', AUXILIAR: 'Auxiliar' }

export const MISSING_CREW_NOTICE_ID = 'collectionRouteMissingCrewNotice'

/**
 * Spec 014 (T072, T071, aclaraciones 30 y 36): `missing_crew` del detalle
 * avisa ANTES de confirmar quién de la tripulación no tiene cuenta activa
 * ligada a su ficha (una invitación pendiente no basta). Cada nombre enlaza
 * a su ficha, donde se crea o liga la cuenta. El 422 sigue manejándose con
 * `CrewAccountBlock` (p. ej. si la cuenta cambió después de cargar).
 */
export function MissingCrewNotice({ missing }: { missing: CollectionRouteMissingCrew[] }) {
  return (
    <div
      id={MISSING_CREW_NOTICE_ID}
      role="note"
      aria-label="Aviso de tripulación sin cuenta"
      className="flex flex-col gap-1 rounded-lg border border-amber-500/60 bg-amber-500/10 p-3 text-sm"
    >
      <p>
        <span className="font-medium">Tripulación sin cuenta activa: </span>
        {missing.map((member, index) => (
          <span key={`${member.role}-${member.transport_personnel_id}`}>
            {index > 0 && ', '}
            {CREW_ROLE_LABEL[member.role] ?? member.role}{' '}
            <Link
              href={`/admin/transport-personnel/${member.transport_personnel_id}`}
              className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
            >
              {member.name ?? `Ficha #${member.transport_personnel_id}`}
            </Link>
          </span>
        ))}
      </p>
      <p className="text-muted-foreground">
        No se puede confirmar ni registrar la salida del inicio hasta que cada uno tenga una cuenta activa de EcoLink ligada a su
        ficha (una invitación pendiente de activar no basta). Créela o líguela desde la ficha y vuelva a cargar esta página.
      </p>
    </div>
  )
}

/**
 * Spec 014 (US6, T066, aclaración 30): el conductor o el auxiliar sin cuenta
 * activa ligada a su ficha impide confirmar y poner en ruta. Se lista quién
 * falta con un enlace a su ficha, donde se crea o liga la cuenta. T072
 * (aclaraciones 34 y 36): también lo usa la programación suelta al confirmar.
 */
export function CrewAccountBlock({ rejection }: { rejection: Pick<CollectionRouteRejection, 'message' | 'missing_crew'> }) {
  const missing = rejection.missing_crew ?? []
  return (
    <div role="alert" aria-label="Tripulación sin cuenta activa" className="flex flex-col gap-2 rounded-lg border border-destructive bg-destructive/5 p-3 text-sm">
      <span className="font-medium">{rejection.message}</span>
      {missing.length > 0 && (
        <ul className="flex flex-col gap-1">
          {missing.map((member) => (
            <li key={`${member.role}-${member.transport_personnel_id}`} className="flex flex-wrap gap-1">
              <span>{CREW_ROLE_LABEL[member.role] ?? member.role}:</span>
              <Link
                href={`/admin/transport-personnel/${member.transport_personnel_id}`}
                className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
              >
                {member.name ?? `Ficha #${member.transport_personnel_id}`}
              </Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
