import { MapIcon } from 'lucide-react'
import { cn } from '@/lib/utils'

export const MAP_UNAVAILABLE_MESSAGE = 'El mapa no está disponible en este momento. Puede seguir trabajando con la lista.'

/**
 * Spec 012b (R1.5, FR-015, US3-4): reemplaza el mapa si el estilo falla, no
 * carga a tiempo o el navegador no tiene WebGL2. La lista sigue funcionando.
 */
export function MapUnavailableNotice({ className, message = MAP_UNAVAILABLE_MESSAGE }: { className?: string; message?: string }) {
  return (
    <div
      role="status"
      className={cn(
        'flex min-h-24 items-center justify-center gap-2 rounded-lg border border-dashed border-border bg-muted/40 p-4 text-sm text-muted-foreground',
        className
      )}
    >
      <MapIcon className="size-4 shrink-0" aria-hidden="true" />
      <span>{message}</span>
    </div>
  )
}
