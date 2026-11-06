import type { TreatmentCompatibility } from 'app/features/admin/api'

// Compatibilidad del tratamiento con las corrientes/códigos UN del residuo.
//
// RECOMIENDA, nunca bloquea (decisión del usuario 2026-08-18, ratificada en la
// spec 006, FR-019, 2026-11-05): la decisión técnica la toma el técnico
// ambiental con criterios que la aplicación no calcula. Se muestra a quien
// asigna (Gestor al asignar u ofrecer; Subgestor al registrar una evaluación
// externa) con los tres valores de FR-019.
//
// Antes `unrestricted` no llevaba distintivo; FR-019 pide mostrar "Sin
// restricción" para que se lea distinto de "Compatible".
export const COMPATIBILITY_RECOMMENDATION_HINT =
  'Recomendación según las corrientes registradas en el tratamiento; no impide asignarlo'

const BADGES: Record<TreatmentCompatibility, { label: string; className: string }> = {
  match: {
    label: 'Compatible',
    className: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
  },
  unrestricted: {
    label: 'Sin restricción',
    className: 'bg-muted text-muted-foreground',
  },
  mismatch: {
    label: 'No coincide',
    className: 'bg-amber-500/15 text-amber-700 dark:text-amber-300',
  },
}

export function CompatibilityBadge({ compatibility }: { compatibility?: TreatmentCompatibility }) {
  if (!compatibility) return null
  const badge = BADGES[compatibility]

  return (
    <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${badge.className}`}>{badge.label}</span>
  )
}
