import { cn } from '@/lib/utils'
import { formatQuantity } from './collectionRouteFormat'

const UNIT_LABEL = { kg: 'kg', m3: 'm³' } as const
const MISSING_LABEL = { kg: 'peso', m3: 'volumen' } as const

export interface LoadBarProps {
  dimension: 'kg' | 'm3'
  value: number
  capacity: number | null
  /** Algún residuo a bordo no tiene dato en esta dimensión (FR-011). */
  missing?: boolean
  className?: string
}

/**
 * Spec 012 (US3, FR-012): carga a bordo frente a la capacidad del vehículo.
 * Exceder solo advierte en rojo (decisión 5), nunca bloquea. Sin capacidad
 * registrada (supuesto S2: solo KG/TON cuentan en kg) se muestra la carga sin
 * barra. El exceso se dice también en texto, no solo con color.
 */
export function LoadBar({ dimension, value, capacity, missing = false, className }: LoadBarProps) {
  const unit = UNIT_LABEL[dimension]
  const exceeded = capacity !== null && value > capacity
  const percent = capacity && capacity > 0 ? Math.min(100, (value / capacity) * 100) : 0

  return (
    <div className={cn('flex min-w-32 flex-col gap-0.5 text-xs', className)}>
      {capacity === null ? (
        <span className="text-muted-foreground">
          {formatQuantity(value)} {unit} · sin capacidad registrada
        </span>
      ) : (
        <>
          <div
            role="meter"
            aria-label={`Carga en ${unit}`}
            aria-valuemin={0}
            aria-valuemax={capacity}
            aria-valuenow={value}
            data-exceeded={exceeded ? 'true' : undefined}
            className="h-2 w-full overflow-hidden rounded-full bg-muted"
          >
            <div
              className={cn('h-full rounded-full', exceeded ? 'bg-destructive' : 'bg-primary')}
              style={{ width: `${exceeded ? 100 : percent}%` }}
            />
          </div>
          <span className={cn(exceeded ? 'font-medium text-destructive' : 'text-muted-foreground')}>
            {formatQuantity(value)} / {formatQuantity(capacity)} {unit}
          </span>
          {exceeded && <span className="font-medium text-destructive">Excede la capacidad en {unit}</span>}
        </>
      )}
      {missing && <span className="text-amber-700 dark:text-amber-400">Hay residuos sin dato de {MISSING_LABEL[dimension]}</span>}
    </div>
  )
}
