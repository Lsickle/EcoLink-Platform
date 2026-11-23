// Spec 017 (contracts/api.md, data-model.md): respuesta de
// GET /api/admin/home-summary. Lógica sin JSX, para reutilizarla en Expo.

/** Código del módulo del menú (`sidebar_modules.code`) o `PLATAFORMA` para el staff. */
export type HomeSummaryModule =
  | 'ORGANIZACION'
  | 'RESIDUOS'
  | 'SERVICIOS'
  | 'LOGISTICA'
  | 'OPERACIONES'
  | 'CERTIFICADOS'
  | 'ADMINISTRACION'
  | 'PLATAFORMA'

export type HomeSummaryCardStatus = 'ok' | 'unavailable'

export type HomeSummaryBreakdownItem = {
  key: string
  label: string
  count: number
  /** Spec 019 (FR-023): enlace propio de este contador; sin él es solo texto. */
  href?: string
}

export type HomeSummaryCard = {
  /** Identificador estable (catálogo de `cardCatalog.ts`). */
  key: string
  module: HomeSummaryModule
  label: string
  /** `unavailable` si el cálculo de esa tarjeta falló en el servidor (FR-009). */
  status: HomeSummaryCardStatus
  /** `null` solo si `status = unavailable`. */
  count: number | null
  /** Desglose por estado (FR-007); el servidor omite los estados en cero. */
  breakdown: HomeSummaryBreakdownItem[]
  /** Ruta interna de la vista destino con su filtro; empieza por `/admin/`. */
  href: string
}

export type HomeSummary = {
  generated_at: string
  /** Fecha calendario (YYYY-MM-DD) en la zona de la organización (Bogotá por defecto). */
  today: string
  timezone: string
  /** Ya filtradas y ordenadas por el servidor (módulo en el orden del menú). */
  cards: HomeSummaryCard[]
}
