import { describe, expect, test } from 'vitest'
import { CAPACITY_FORMAT_ERROR, CAPACITY_MAX_ERROR, parseCapacity } from './SpacePropertiesPanel'

// Hallazgo del /code-review (spec 026 FR-004): convención colombiana, punto de miles y coma decimal.
describe('parseCapacity (spec 026 FR-004)', () => {
  test('punto de miles y coma decimal', () => {
    expect(parseCapacity('20.000')).toEqual({ value: 20000 })
    expect(parseCapacity('1.000,5')).toEqual({ value: 1000.5 })
    expect(parseCapacity('15000,25')).toEqual({ value: 15000.25 })
    expect(parseCapacity(' 1.234.567 ')).toEqual({ value: 1234567 })
    expect(parseCapacity('5000')).toEqual({ value: 5000 })
    expect(parseCapacity('0,5')).toEqual({ value: 0.5 })
  })

  test('rechaza lo ambiguo o mal formado con un mensaje', () => {
    for (const raw of ['20.5', '1,000.5', '1.00', '12.3456', '1,2345', 'abc', '1.000.00', '-5']) {
      expect(parseCapacity(raw)).toEqual({ error: CAPACITY_FORMAT_ERROR })
    }
  })

  test('mayor que 0 y como máximo 99.999.999.999 (tope del servidor)', () => {
    expect(parseCapacity('0')).toEqual({ error: 'La capacidad debe ser mayor que 0.' })
    expect(parseCapacity('')).toEqual({ error: 'La capacidad debe ser mayor que 0.' })
    expect(parseCapacity('99.999.999.999')).toEqual({ value: 99999999999 })
    expect(parseCapacity('100.000.000.000')).toEqual({ error: CAPACITY_MAX_ERROR })
  })
})
