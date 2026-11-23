import Link from 'next/link'
import { Badge } from '@/components/ui/badge'
import type { UnloadReceptionGroupConciliation } from 'app/features/admin/api'
import { formatKg } from './receptionFormat'

const PENDING_CLASS = 'border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200'
// Enlace: subrayado al pasar el mouse para distinguirlo de una marca estática.
const LINK_CLASS = 'underline-offset-2 hover:underline focus-visible:underline'

const OPEN_CLASS = 'border-blue-600 text-blue-700 dark:border-blue-400 dark:text-blue-300'
const AGREED_CLASS = 'border-emerald-600 text-emerald-800 dark:border-emerald-500 dark:text-emerald-200'

type ConciliationBadgeProps = {
  /** Grupo tratamiento · gestor (para "Por conciliar" → formulario de apertura). */
  groupId?: number
  /** Spec 019 (contracts §7). Sin él se muestra la marca general de la spec 015. */
  conciliation?: UnloadReceptionGroupConciliation | null
  /**
   * H7: el usuario tiene `conciliations.read`. Decide el enlace de "Por
   * conciliar" (NONE nunca trae uuid). Por defecto `false`: sin enlace.
   */
  canReadConciliations?: boolean
}

/**
 * Spec 015 (FR-011) + spec 019 (T032, US4, FR-022, contracts §7).
 *
 * - Sin props (o sin `conciliation`): marca general "Pendiente de
 *   conciliación", la de la recepción en listas y encabezados, y el respaldo
 *   de respuestas que todavía no traen el estado por grupo.
 * - Con `conciliation` por grupo: "Por conciliar" (al grupo),
 *   "Conciliación abierta" o "Acordada: X kg" (al detalle), con enlace.
 * - H7 (revisión de seguridad): sin `conciliations.read` (p. ej. conductores)
 *   el backend anula uuid, reference_number y agreed_quantity_kg. El estado se
 *   muestra como texto sin enlace ("Acordada" sin cantidad); el enlace de
 *   NONE depende de `canReadConciliations`.
 */
export function ConciliationBadge({ groupId, conciliation, canReadConciliations = false }: ConciliationBadgeProps = {}) {
  if (conciliation?.status === 'NONE') {
    const linked = canReadConciliations && groupId !== undefined
    return (
      <Badge
        variant="outline"
        className={linked ? `${PENDING_CLASS} ${LINK_CLASS}` : PENDING_CLASS}
        render={linked ? <Link href={`/admin/conciliations/groups/${encodeURIComponent(String(groupId))}`} /> : undefined}
      >
        Por conciliar
      </Badge>
    )
  }

  if (conciliation?.status === 'OPEN' || conciliation?.status === 'AGREED') {
    const href = conciliation.uuid ? `/admin/conciliations/${encodeURIComponent(conciliation.uuid)}` : null
    const title = conciliation.reference_number ?? undefined
    const isOpen = conciliation.status === 'OPEN'
    const colorClass = isOpen ? OPEN_CLASS : AGREED_CLASS
    const label = isOpen
      ? 'Conciliación abierta'
      : conciliation.agreed_quantity_kg === null
        ? 'Acordada'
        : `Acordada: ${formatKg(conciliation.agreed_quantity_kg)}`
    return (
      <Badge
        variant="outline"
        title={title}
        className={href ? `${colorClass} ${LINK_CLASS}` : colorClass}
        render={href ? <Link href={href} /> : undefined}
      >
        {label}
      </Badge>
    )
  }

  return (
    <Badge variant="outline" className={PENDING_CLASS}>
      Pendiente de conciliación
    </Badge>
  )
}
