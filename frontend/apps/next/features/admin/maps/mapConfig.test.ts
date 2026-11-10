import { describe, expect, test } from 'vitest'
import { DEFAULT_MAP_ATTRIBUTION, DEFAULT_MAP_CENTER, DEFAULT_MAP_STYLE_URL, readMapConfig } from './mapConfig'

// Spec 012b (R1.5, FR-020, FR-023, T037).
describe('readMapConfig', () => {
  test('sin variables usa OpenFreeMap liberty, la atribución de OSM y Bogotá', () => {
    const config = readMapConfig({})
    expect(config.styleUrl).toBe('https://tiles.openfreemap.org/styles/liberty')
    expect(config.styleUrl).toBe(DEFAULT_MAP_STYLE_URL)
    expect(config.attribution).toBe(DEFAULT_MAP_ATTRIBUTION)
    expect(config.attribution).toContain('OpenStreetMap')
    expect(config.defaultCenter).toEqual({ longitude: -74.0721, latitude: 4.711 })
    expect(DEFAULT_MAP_CENTER).toEqual({ longitude: -74.0721, latitude: 4.711 })
  })

  test('lee las tres variables NEXT_PUBLIC_MAP_*', () => {
    const config = readMapConfig({
      NEXT_PUBLIC_MAP_STYLE_URL: 'https://example.test/style.json',
      NEXT_PUBLIC_MAP_ATTRIBUTION: '© Prueba',
      NEXT_PUBLIC_MAP_DEFAULT_CENTER: '-75.5636,6.2518',
    })
    expect(config.styleUrl).toBe('https://example.test/style.json')
    expect(config.attribution).toBe('© Prueba')
    expect(config.defaultCenter).toEqual({ longitude: -75.5636, latitude: 6.2518 })
  })

  test('un centro mal formado o fuera de rango cae al defecto', () => {
    for (const value of ['abc', '-74.07', '200,4', '-74,95', '', ' , ']) {
      expect(readMapConfig({ NEXT_PUBLIC_MAP_DEFAULT_CENTER: value }).defaultCenter).toEqual(DEFAULT_MAP_CENTER)
    }
  })

  test('variables vacías caen al defecto', () => {
    const config = readMapConfig({ NEXT_PUBLIC_MAP_STYLE_URL: '  ', NEXT_PUBLIC_MAP_ATTRIBUTION: '' })
    expect(config.styleUrl).toBe(DEFAULT_MAP_STYLE_URL)
    expect(config.attribution).toBe(DEFAULT_MAP_ATTRIBUTION)
  })
})
