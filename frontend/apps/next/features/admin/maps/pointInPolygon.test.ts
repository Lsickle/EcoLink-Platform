import { describe, expect, test } from 'vitest'
import { pointInPolygon, type LngLatRing } from './pointInPolygon'

// Spec 012b (US5, R2, T035): punto en polígono propio (ray casting). El
// sentido del anillo NO importa: terra-draw entrega GeoJSON RFC 7946
// (antihorario) y `geoContains` de d3-geo invertiría ese caso.
const square: LngLatRing = [
  [-74.2, 4.5],
  [-74.0, 4.5],
  [-74.0, 4.7],
  [-74.2, 4.7],
  [-74.2, 4.5],
]
const clockwise: LngLatRing = [...square].reverse()

// Polígono cóncavo en "U": el hueco central (x entre -74.15 y -74.05, y > 4.55) queda fuera.
const concave: LngLatRing = [
  [-74.2, 4.5],
  [-74.0, 4.5],
  [-74.0, 4.7],
  [-74.05, 4.7],
  [-74.05, 4.55],
  [-74.15, 4.55],
  [-74.15, 4.7],
  [-74.2, 4.7],
  [-74.2, 4.5],
]

describe('pointInPolygon', () => {
  test('rectángulo: dentro y fuera', () => {
    expect(pointInPolygon({ latitude: 4.6, longitude: -74.1 }, square)).toBe(true)
    expect(pointInPolygon({ latitude: 4.8, longitude: -74.1 }, square)).toBe(false)
    expect(pointInPolygon({ latitude: 4.6, longitude: -73.9 }, square)).toBe(false)
  })

  test('anillo horario y antihorario dan el mismo resultado', () => {
    for (const point of [
      { latitude: 4.6, longitude: -74.1 },
      { latitude: 4.8, longitude: -74.1 },
      { latitude: 4.51, longitude: -74.19 },
    ]) {
      expect(pointInPolygon(point, clockwise)).toBe(pointInPolygon(point, square))
    }
  })

  test('polígono cóncavo: el hueco queda fuera', () => {
    expect(pointInPolygon({ latitude: 4.52, longitude: -74.1 }, concave)).toBe(true)
    expect(pointInPolygon({ latitude: 4.65, longitude: -74.1 }, concave)).toBe(false)
    expect(pointInPolygon({ latitude: 4.65, longitude: -74.18 }, concave)).toBe(true)
    expect(pointInPolygon({ latitude: 4.65, longitude: -74.02 }, concave)).toBe(true)
  })

  test('un punto en el borde cuenta como dentro', () => {
    expect(pointInPolygon({ latitude: 4.5, longitude: -74.1 }, square)).toBe(true)
    expect(pointInPolygon({ latitude: 4.6, longitude: -74.0 }, square)).toBe(true)
    expect(pointInPolygon({ latitude: 4.7, longitude: -74.2 }, square)).toBe(true)
  })

  test('anillo sin cerrar se trata igual que cerrado', () => {
    expect(pointInPolygon({ latitude: 4.6, longitude: -74.1 }, square.slice(0, 4))).toBe(true)
  })

  test('anillo degenerado (menos de 3 vértices) = fuera', () => {
    expect(pointInPolygon({ latitude: 4.6, longitude: -74.1 }, [[-74.2, 4.5], [-74.0, 4.5]])).toBe(false)
  })
})
