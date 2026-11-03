import type { WasteStatus } from 'app/features/admin/api'
import type { CatalogColorVariant } from '@/components/catalog/colors'

// Color de cada estado del residuo, ÚNICA fuente para la ayuda del flujo
// (WasteStatusFlowInfo) y las fichas del listado (WastesListScreen) --
// pedido del usuario, 2026-11-03: antes cada una tenía los suyos y no
// coincidían. Suspendido en rojo: es el único estado que saca un residuo de
// circulación.
export const WASTE_STATUS_COLOR: Record<WasteStatus, CatalogColorVariant> = {
  BR: 'slate',
  DEC: 'sky',
  REV: 'amber',
  CLS: 'indigo',
  APR: 'green',
  SUS: 'red',
}

/** "Pendientes de evaluación": naranja, distinto del ámbar de "En Revisión". */
export const PENDING_EVALUATION_COLOR: CatalogColorVariant = 'orange'
