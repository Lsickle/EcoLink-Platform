/**
 * Spec 012b (US5, R2, T036; decisión 2026-11-09): punto en polígono propio,
 * por *ray casting* plano y sin dependencias. El sentido del anillo no
 * importa (a diferencia de `geoContains` de d3-geo, que trata un anillo
 * antihorario como el complemento del globo). Un punto en el borde cuenta
 * como dentro. Las áreas de selección son de escala urbana/regional, así que
 * la aproximación plana basta.
 */
export type LngLatRing = Array<[number, number] | number[]>

const EPSILON = 1e-12

function onSegment(px: number, py: number, ax: number, ay: number, bx: number, by: number): boolean {
  const cross = (px - ax) * (by - ay) - (py - ay) * (bx - ax)
  if (Math.abs(cross) > EPSILON) return false
  return px >= Math.min(ax, bx) - EPSILON && px <= Math.max(ax, bx) + EPSILON && py >= Math.min(ay, by) - EPSILON && py <= Math.max(ay, by) + EPSILON
}

export function pointInPolygon(point: { latitude: number; longitude: number }, ring: LngLatRing): boolean {
  const vertices = ring.filter((vertex) => vertex.length >= 2) as Array<[number, number]>
  if (vertices.length < 3) return false
  const x = point.longitude
  const y = point.latitude
  let inside = false

  for (let i = 0, j = vertices.length - 1; i < vertices.length; j = i++) {
    const [xi, yi] = vertices[i]!
    const [xj, yj] = vertices[j]!
    if (onSegment(x, y, xi, yi, xj, yj)) return true
    if (yi > y !== yj > y && x < ((xj - xi) * (y - yi)) / (yj - yi) + xi) inside = !inside
  }

  return inside
}
