'use client'

import { Badge } from '@/components/ui/badge'

// Spec 017: aviso de un filtro que llegó por la URL desde una tarjeta de
// Inicio ("Solo las mías", "Solo mis residuos"…), con la acción para quitarlo.
// "Quitar filtro" es una acción, con estilo de enlace para distinguirlo del
// texto.
export function AppliedFilterNotice({ label, onClear }: { label: string; onClear: () => void }) {
  return (
    <div className="flex flex-wrap items-center gap-1.5 text-sm">
      <span className="text-muted-foreground">Filtro aplicado:</span>
      <Badge variant="outline">{label}</Badge>
      <button
        type="button"
        onClick={onClear}
        aria-label={`Quitar filtro "${label}"`}
        className="rounded-sm font-medium text-blue-700 underline-offset-4 outline-none hover:underline focus-visible:ring-3 focus-visible:ring-ring/50 dark:text-blue-400"
      >
        Quitar filtro
      </button>
    </div>
  )
}
