import { CATALOG_COLOR_CLASSES } from '@/components/catalog/colors'
import { Badge } from '@/components/ui/badge'
import { cn } from '@/lib/utils'
import type { WasteStatus } from 'app/features/admin/api'
import { WASTE_STATUS_LABELS } from 'app/features/admin/wasteStatus'
import { WASTE_STATUS_COLOR } from './wasteStatusColors'

// Etiqueta del estado de un residuo, con el MISMO color que la ayuda del flujo
// y las fichas del listado (`wasteStatusColors.ts`) -- pedido del usuario,
// 2026-11-03. Se usa en la tabla del listado y en el encabezado del detalle.
export function WasteStatusBadge({ status, className }: { status: WasteStatus; className?: string }) {
  return (
    <Badge variant="outline" className={cn('border-transparent', CATALOG_COLOR_CLASSES[WASTE_STATUS_COLOR[status]].badge, className)}>
      {WASTE_STATUS_LABELS[status]}
    </Badge>
  )
}
