import { Badge } from '@/components/ui/badge'

/** Spec 015 (FR-011): marca de "Pendiente de conciliación" (subproceso aparte, fuera de alcance). */
export function ConciliationBadge() {
  return (
    <Badge variant="outline" className="border-amber-500 text-amber-800 dark:border-amber-600 dark:text-amber-200">
      Pendiente de conciliación
    </Badge>
  )
}
