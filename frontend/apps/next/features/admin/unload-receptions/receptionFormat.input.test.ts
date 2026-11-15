import { describe, expect, test } from 'vitest'
import { kgInputValue, parseDecimalInput } from './receptionFormat'

// Revisión de código spec 015 (hallazgo 9): en es-CO se escribe la coma
// decimal; lo que escribe el usuario debe aceptarla.
describe('parseDecimalInput', () => {
  test.each([
    ['1250,5', 1250.5],
    ['1.250,5', 1250.5],
    ['1250.5', 1250.5],
    ['12', 12],
    [' 3,25 ', 3.25],
    ['0', 0],
    // Punto de miles de es-CO sin coma decimal: "1.250" es mil doscientos cincuenta.
    ['1.250', 1250],
    ['12.500.000', 12500000],
    ['12.5', 12.5],
    ['1.25', 1.25],
  ])('"%s" → %s', (raw, expected) => {
    expect(parseDecimalInput(raw)).toBe(expected)
  })

  test.each(['', '   ', 'abc', '1,2,3', '12,5kg'])('"%s" no es un número', (raw) => {
    expect(parseDecimalInput(raw)).toBeNull()
  })
})

// T038b (I1): el valor precargado en un campo de kg usa la coma de es-CO.
describe('kgInputValue', () => {
  test.each([
    ['340.000', '340'],
    ['350.250', '350,25'],
    [2.5, '2,5'],
    [null, ''],
  ] as const)('%s → "%s"', (value, expected) => {
    expect(kgInputValue(value)).toBe(expected)
  })
})
