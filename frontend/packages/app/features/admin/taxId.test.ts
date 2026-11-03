import { describe, expect, test } from 'vitest'
import { formatTaxId, nitCheckDigit, normalizeTaxId } from './taxId'

// Gemelo de `backend/app/Services/TaxIdNormalizer.php` (spec
// 002-normalizacion-nit): mismos vectores y mensajes que
// `backend/tests/Unit/TaxIdNormalizerTest.php`, para que ambos lados no
// diverjan.

const NIT_FORMAT_ERROR = 'El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación.'

describe('nitCheckDigit', () => {
  test.each([
    ['900123456', 8], // cálculo a mano (research §1)
    ['890903938', 8], // Bancolombia
    ['899999068', 1], // Ecopetrol
    ['800197268', 4], // DIAN
    ['900000009', 0],
    ['1127607127', 5], // persona natural de 10 dígitos
  ])('%s → %i', (base, checkDigit) => {
    expect(nitCheckDigit(base)).toBe(checkDigit)
  })
})

describe('normalizeTaxId', () => {
  test.each(['900123456', '900.123.456', ' 900 123 456 ', '900123456-8', '900.123.456-8', '900.123.456 - 8'])(
    'NIT "%s" → número base',
    (raw) => {
      expect(normalizeTaxId('NIT', raw)).toEqual({ value: '900123456' })
    }
  )

  test('sin guion, todos los dígitos son el número base', () => {
    expect(normalizeTaxId('NIT', '1127607127')).toEqual({ value: '1127607127' })
  })

  test('rechaza un dígito de verificación que no corresponde', () => {
    expect(normalizeTaxId('NIT', '900123456-1')).toEqual({ error: 'El dígito de verificación no corresponde a este NIT.' })
  })

  test.each([
    ['90012A456', NIT_FORMAT_ERROR],
    ['900123456-81', NIT_FORMAT_ERROR],
    ['  ', NIT_FORMAT_ERROR],
    ['9', 'El NIT debe tener entre 2 y 15 dígitos.'],
    ['1234567890123456', 'El NIT debe tener entre 2 y 15 dígitos.'],
  ])('NIT inválido "%s"', (raw, error) => {
    expect(normalizeTaxId('NIT', raw)).toEqual({ error })
  })

  test.each(['CC', 'CE'])('%s se guarda solo con dígitos', (type) => {
    expect(normalizeTaxId(type, '1.127.607.127')).toEqual({ value: '1127607127' })
  })

  test.each([
    ['CC', '11276A', 'La cédula solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.'],
    ['CC', '1127607127-5', 'La cédula solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.'],
    ['CE', '12345678901', 'La cédula de extranjería solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.'],
  ])('%s inválida "%s"', (type, raw, error) => {
    expect(normalizeTaxId(type, raw)).toEqual({ error })
  })

  test.each(['Pasaporte', 'Tax ID'])('%s en mayúsculas, sin espacios y con guiones', (type) => {
    expect(normalizeTaxId(type, ' ab 12-3456789 ')).toEqual({ value: 'AB12-3456789' })
  })

  test.each(['AB.123', 'AB/123', '---', '', 'A'.repeat(31)])('pasaporte inválido "%s"', (raw) => {
    expect(normalizeTaxId('Pasaporte', raw)).toEqual({
      error: 'La identificación solo puede contener letras, números y guiones (hasta 30 caracteres).',
    })
  })

  test.each(['NIT', 'Pasaporte', 'Tax ID'])('la identificación de la Plataforma está reservada como %s', (type) => {
    expect(normalizeTaxId(type, 'ecolink-platform')).toEqual({ error: 'Esta identificación está reservada.' })
  })

  // Hallazgo A (especialista-seguridad, 2026-11-03), mismos vectores que el backend.
  test.each([
    ['NIT', '0900123456', '900123456'],
    ['NIT', '00900.123.456-8', '900123456'],
    ['CC', '00123456', '123456'],
    ['CE', '0.123.456', '123456'],
  ])('%s "%s" sin ceros a la izquierda', (type, raw, value) => {
    expect(normalizeTaxId(type, raw)).toEqual({ value })
  })

  test.each(['NIT', 'CC', 'CE'])('%s con solo ceros no es válido', (type) => {
    expect('error' in normalizeTaxId(type, '000')).toBe(true)
  })

  test('un tipo desconocido no se normaliza', () => {
    expect(normalizeTaxId('XYZ', ' 123 ')).toEqual({ value: '123' })
  })
})

describe('formatTaxId', () => {
  test('NIT con puntos y dígito de verificación calculado', () => {
    expect(formatTaxId('NIT', '900123456')).toBe('900.123.456-8')
  })

  test('CC con puntos', () => {
    expect(formatTaxId('CC', '1127607127')).toBe('1.127.607.127')
  })

  test.each([
    ['Pasaporte', 'AB12-3456789'],
    ['CE', '1234567'],
    [null, '900123456'],
  ])('%s se muestra tal cual', (type, value) => {
    expect(formatTaxId(type, value)).toBe(value)
  })

  test('un valor que no es solo dígitos se muestra tal cual aunque sea NIT (datos sin migrar o la Plataforma)', () => {
    expect(formatTaxId('NIT', 'ECOLINK-PLATFORM')).toBe('ECOLINK-PLATFORM')
    expect(formatTaxId('NIT', '900123456-1')).toBe('900123456-1')
  })
})
