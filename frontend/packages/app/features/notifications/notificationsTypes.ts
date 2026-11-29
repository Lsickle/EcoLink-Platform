// Spec 022 "Bandeja de notificaciones" (contracts/api.md §1–§4, data-model §1–§2).
// Formas espejo del contrato; no inventar campos que la API no documenta.

/** data-model §1: módulo del tipo de aviso (`notification_events.category`). */
export type NotificationCategory =
  | 'service_requests'
  | 'logistics'
  | 'wastes'
  | 'relationships'
  | 'conciliation'
  | 'weight_distribution'
  | 'certificates'
  | 'reception'
  /** Spec 027 (contracts §5): ocupación de los espacios de almacenamiento. */
  | 'storage'

/** Etiquetas en español de cada módulo para la campana y el filtro de la página. */
export const NOTIFICATION_CATEGORY_LABEL: Record<NotificationCategory, string> = {
  service_requests: 'Solicitudes de servicio',
  logistics: 'Logística',
  wastes: 'Residuos',
  relationships: 'Vínculos',
  conciliation: 'Conciliación',
  weight_distribution: 'Distribución de pesos',
  certificates: 'Certificados',
  reception: 'Recepción',
  storage: 'Almacenamiento',
}

/** Un módulo que el cliente aún no conozca se muestra con su código. */
export function notificationCategoryLabel(category: string): string {
  return NOTIFICATION_CATEGORY_LABEL[category as NotificationCategory] ?? category
}

/** contracts §1: una notificación de la bandeja del usuario autenticado. */
export type InboxNotification = {
  uuid: string
  /** Código del tipo de aviso, p. ej. `certificate.available`. */
  event: string
  category: NotificationCategory | (string & {})
  title: string
  body: string
  /** Ruta relativa dentro de la web (CHECK `/%` y no `//%`), o null sin enlace. */
  href: string | null
  created_at: string
  read_at: string | null
  archived_at: string | null
  /**
   * Spec 023 (contracts §8, FR-007): notificación de prueba del administrador
   * ("Probar en mi bandeja"); sin enlace. Opcional mientras el backend no la mande.
   */
  is_test?: boolean
}

/** contracts §1: consulta periódica de la campana. */
export type NotificationSummary = {
  unread_count: number
  /** Hasta 10, no archivadas, más recientes primero. */
  latest: InboxNotification[]
}

/** contracts §2: `active` (por defecto, no archivadas), `unread` o `archived`. */
export type NotificationStatusFilter = 'active' | 'unread' | 'archived'

export const NOTIFICATION_STATUS_FILTERS: NotificationStatusFilter[] = ['active', 'unread', 'archived']

export type ListNotificationsParams = {
  status?: NotificationStatusFilter
  category?: string
  /** Fecha de creación desde (YYYY-MM-DD, America/Bogota). */
  from?: string
  /** Fecha de creación hasta (YYYY-MM-DD, America/Bogota). */
  to?: string
  page?: number
}

/** contracts §2: paginación estándar con `meta.categories` (módulos presentes). */
export type NotificationPage = {
  data: InboxNotification[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
    categories: string[]
  }
}

/** contracts §3: al menos uno de los dos. Archivar marca también leída. */
export type UpdateNotificationParams = {
  read?: boolean
  archived?: boolean
}

/** contracts §4. */
export type MarkAllReadResult = {
  updated: number
}
