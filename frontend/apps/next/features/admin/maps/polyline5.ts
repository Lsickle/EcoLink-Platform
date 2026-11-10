/**
 * Spec 012b (R5, T034): decodifica una polyline de precisión 5 (formato de
 * Google, el que guarda el backend en `leg_geometry`) a puntos con nombre.
 * Función propia, sin `@mapbox/polyline` (sin publicar desde 2023, R2).
 * Una cadena corrupta no lanza: devuelve lo decodificable hasta ahí.
 */
export type GeoPointLike = { latitude: number; longitude: number }

export function decodePolyline5(encoded: string | null | undefined): GeoPointLike[] {
  if (!encoded) return []
  const points: GeoPointLike[] = []
  let index = 0
  let latitude = 0
  let longitude = 0

  const next = (): number | null => {
    let result = 0
    let shift = 0
    let byte: number
    do {
      if (index >= encoded.length) return null
      byte = encoded.charCodeAt(index++) - 63
      result |= (byte & 0x1f) << shift
      shift += 5
    } while (byte >= 0x20)
    return result & 1 ? ~(result >> 1) : result >> 1
  }

  while (index < encoded.length) {
    const deltaLat = next()
    const deltaLng = next()
    if (deltaLat === null || deltaLng === null) break
    latitude += deltaLat
    longitude += deltaLng
    points.push({ latitude: latitude / 1e5, longitude: longitude / 1e5 })
  }

  return points
}
