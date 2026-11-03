// Identificación de organizaciones (spec 002-normalizacion-nit). Gemelo de
// `backend/app/Services/TaxIdNormalizer.php`: mismas reglas, mensajes y
// vectores de prueba. El backend es la autoridad; aquí se valida en el
// formulario antes de enviar y se formatea para mostrar.

// Pesos de la DIAN, de derecha a izquierda sobre el número base.
const CHECK_DIGIT_WEIGHTS = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71]

const PLATFORM_TAX_ID = 'ECOLINK-PLATFORM'

const NIT_FORMAT_ERROR = 'El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación.'
const NIT_LENGTH_ERROR = 'El NIT debe tener entre 2 y 15 dígitos.'
const CHECK_DIGIT_ERROR = 'El dígito de verificación no corresponde a este NIT.'
const ALPHANUMERIC_ERROR = 'La identificación solo puede contener letras, números y guiones (hasta 30 caracteres).'
const RESERVED_ERROR = 'Esta identificación está reservada.'
const CEDULA_ERRORS: Record<string, string> = {
  CC: 'La cédula solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.',
  CE: 'La cédula de extranjería solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.',
}

export type TaxIdNormalization = { value: string } | { error: string }

export function nitCheckDigit(base: string): number {
  const sum = base
    .split('')
    .reverse()
    .reduce((total, digit, index) => total + Number(digit) * (CHECK_DIGIT_WEIGHTS[index] ?? 0), 0)
  const remainder = sum % 11

  return remainder < 2 ? remainder : 11 - remainder
}

export function normalizeTaxId(type: string, raw: string): TaxIdNormalization {
  if (raw.replace(/\s/g, '').toUpperCase() === PLATFORM_TAX_ID) {
    return { error: RESERVED_ERROR }
  }

  switch (type) {
    case 'NIT': {
      const match = /^(\d+)(?:-(\d))?$/.exec(raw.replace(/[.\s]/g, ''))
      if (!match) return { error: NIT_FORMAT_ERROR }

      // Sin ceros a la izquierda, como el backend (hallazgo A, 2026-11-03).
      const base = match[1]!.replace(/^0+/, '')
      if (base.length < 2 || base.length > 15) return { error: NIT_LENGTH_ERROR }
      if (match[2] !== undefined && Number(match[2]) !== nitCheckDigit(base)) return { error: CHECK_DIGIT_ERROR }

      return { value: base }
    }
    case 'CC':
    case 'CE': {
      const digits = raw.replace(/[.\s]/g, '')

      const withoutLeadingZeros = digits.replace(/^0+/, '')

      return /^\d{1,10}$/.test(digits) && withoutLeadingZeros !== ''
        ? { value: withoutLeadingZeros }
        : { error: CEDULA_ERRORS[type]! }
    }
    case 'Pasaporte':
    case 'Tax ID': {
      const value = raw.replace(/\s/g, '').toUpperCase()

      return /^(?=.*[A-Z0-9])[A-Z0-9-]{1,30}$/.test(value) ? { value } : { error: ALPHANUMERIC_ERROR }
    }
    default:
      return { value: raw.trim() }
  }
}

function withThousandsDots(digits: string): string {
  return digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.')
}

// Solo formatea valores ya normalizados (solo dígitos): un NIT sin migrar o
// la identificación de la Plataforma se muestran tal cual.
export function formatTaxId(type: string | null | undefined, value: string): string {
  if (!/^\d+$/.test(value)) return value
  if (type === 'NIT') return `${withThousandsDots(value)}-${nitCheckDigit(value)}`
  if (type === 'CC') return withThousandsDots(value)

  return value
}
