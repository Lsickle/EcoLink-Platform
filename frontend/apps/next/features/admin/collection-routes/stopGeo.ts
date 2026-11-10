import type { GeoPointLike } from '@/features/admin/maps/types'
import type { GeoLocation } from 'app/features/admin/api'
import type { EditorStop } from './useCollectionRouteEditor'

/** Spec 012b (FR-003): solo una ubicación CONFIRMADA cuenta como punto. */
export function confirmedPoint(location: GeoLocation | undefined | null): GeoPointLike | null {
  if (!location || location.status !== 'CONFIRMED' || location.latitude === null || location.longitude === null) return null
  return { latitude: location.latitude, longitude: location.longitude }
}

/** Ubicación de la sede de la parada (`undefined` si el backend no la mandó). */
export function stopLocation(stop: EditorStop): GeoLocation | undefined {
  return stop.stop_type === 'PICKUP' ? stop.branch?.location : stop.unload_branch?.location
}

export function stopPoint(stop: EditorStop): GeoPointLike | null {
  return confirmedPoint(stopLocation(stop))
}
