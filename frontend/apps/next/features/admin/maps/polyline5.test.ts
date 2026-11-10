import { describe, expect, test } from 'vitest'
import { decodePolyline5 } from './polyline5'

// Spec 012b (R5, T033): mismos vectores que el backend (tests/Unit/Geo/Polyline5Test.php, T013).
describe('decodePolyline5', () => {
  test('decodifica el vector canónico de Google a {latitude, longitude}', () => {
    expect(decodePolyline5('_p~iF~ps|U_ulLnnqC_mqNvxq`@')).toEqual([
      { latitude: 38.5, longitude: -120.2 },
      { latitude: 40.7, longitude: -120.95 },
      { latitude: 43.252, longitude: -126.453 },
    ])
  })

  test('cadena vacía o nula = sin puntos', () => {
    expect(decodePolyline5('')).toEqual([])
    expect(decodePolyline5(null)).toEqual([])
  })

  test('coordenadas de Bogotá con 5 decimales', () => {
    // Codificado de [(4.6533, -74.08363), (4.65412, -74.08)] con el algoritmo estándar.
    const points = decodePolyline5('czk[tmdcMcDuU')
    expect(points).toHaveLength(2)
    expect(points[0]!.latitude).toBeCloseTo(4.6533, 5)
    expect(points[0]!.longitude).toBeCloseTo(-74.08363, 5)
    expect(points[1]!.latitude).toBeCloseTo(4.65412, 5)
    expect(points[1]!.longitude).toBeCloseTo(-74.08, 5)
  })

  test('una cadena corrupta no lanza: devuelve lo decodificable', () => {
    expect(() => decodePolyline5('_p~iF~ps|U_')).not.toThrow()
  })
})
