import { apiFetch } from '../../lib/api-client'
import type { HomeSummary } from './types'

// Spec 017 (T004, contracts/api.md): una sola consulta con todas las tarjetas
// que le aplican al usuario (FR-014). El servidor decide cuáles existen
// (permiso, módulo, audiencia y perspectiva, research R3); el cliente solo las
// muestra. RN-181: cookie de sesión + CSRF vía `apiFetch`.
//
// Aclaraciones 19–21: sin parámetros la respuesta puede venir de la caché de 5
// minutos por usuario (`generated_at` dice cuándo se calculó); `refresh` la
// recalcula ("Actualizar", "Reintentar"), limitado a 10 por minuto: el 429 llega
// como `RateLimitError` (de `lib/api-client`) con los segundos de `Retry-After`.
export async function fetchHomeSummary(options: { refresh?: boolean } = {}): Promise<HomeSummary> {
  return apiFetch<HomeSummary>(`/api/admin/home-summary${options.refresh ? '?refresh=1' : ''}`)
}
