import { describe, expect, test } from 'vitest'
import { createOrganizationSchema, createUserSchema, roleGeneralInfoSchema } from 'app/features/admin/schemas'

// Payload base válido de createOrganizationSchema -- todos los campos
// `required` del backend (organizationStatusId/timezone/countryCode/
// currencyCode + legalName/taxId/taxIdType + al menos un tipo de organización,
// RN-003) más customFieldsEnabled (boolean sin default en el schema). Usado
// como base para los tests de validación cruzada taxId/taxIdType (punto 1 del
// lote de correcciones).
const validOrganizationPayload = {
  legalName: 'EcoRecicla S.A.S.',
  taxId: '900123456-8',
  taxIdType: 'NIT' as const,
  email: 'contacto@ecorecicla.com',
  organizationStatusId: 1,
  timezone: 'America/Bogota' as const,
  countryCode: 'CO',
  currencyCode: 'COP' as const,
  customFieldsEnabled: true,
  businessRoleIds: [1],
}

// Mecanismo de invitación (CU-006.1 modificado): createUserSchema ya no
// lleva password/passwordConfirmation -- store() ya no los acepta, ver
// contrato del lote en UserManagementController.
describe('admin schemas', () => {
  test('createUserSchema accepts a valid payload without optional fields', () => {
    const result = createUserSchema.safeParse({
      documentType: 'CC',
      documentNumber: '123',
      firstName: 'Ana',
      lastName: 'Gomez',
      username: 'ana',
      email: 'ana@example.com',
      roleIds: [1],
    })

    expect(result.success).toBe(true)
  })

  // RN-027: `role_ids` required|min:1 en UserManagementController::store().
  test('createUserSchema rejects a user without roles', () => {
    const result = createUserSchema.safeParse({
      documentType: 'CC',
      documentNumber: '123',
      firstName: 'Ana',
      lastName: 'Gomez',
      username: 'ana',
      email: 'ana@example.com',
      roleIds: [],
    })

    expect(result.success).toBe(false)
    expect(result.error?.issues[0]).toMatchObject({ path: ['roleIds'], message: 'Selecciona al menos un rol.' })
  })

  test('createUserSchema rejects a missing username', () => {
    const result = createUserSchema.safeParse({
      documentType: 'CC',
      documentNumber: '123',
      firstName: 'Ana',
      lastName: 'Gomez',
      username: '',
      email: 'ana@example.com',
      roleIds: [],
    })

    expect(result.success).toBe(false)
  })

  // Ayuda visual del wizard: "usar guión bajo" -- el código no puede tener
  // espacios ni caracteres especiales fuera de letras/números/_.
  test('roleGeneralInfoSchema rejects a code with spaces', () => {
    const result = roleGeneralInfoSchema.safeParse({
      code: 'coordinador logistica',
      name: 'Coordinador de logística',
    })

    expect(result.success).toBe(false)
  })

  test('roleGeneralInfoSchema accepts a code with underscores', () => {
    const result = roleGeneralInfoSchema.safeParse({
      code: 'COORD_LOGISTICA',
      name: 'Coordinador de logística',
    })

    expect(result.success).toBe(true)
  })

  // Formato por tipo y dígito de verificación DIAN (spec
  // 002-normalizacion-nit, aprobada por el usuario el 2026-11-03; reemplaza
  // la decisión del 2026-08-09 de no validar el módulo 11). Misma regla que
  // el backend, vía `normalizeTaxId()`.
  test('createOrganizationSchema exige al menos un tipo de organización (RN-003)', () => {
    const result = createOrganizationSchema.safeParse({ ...validOrganizationPayload, businessRoleIds: [] })

    expect(result.success).toBe(false)
    expect(result.error?.issues[0].path).toEqual(['businessRoleIds'])
  })

  test('createOrganizationSchema rejects a NIT with letters when taxIdType is NIT', () => {
    const result = createOrganizationSchema.safeParse({
      ...validOrganizationPayload,
      taxId: 'ABC123456-1',
      taxIdType: 'NIT',
    })

    expect(result.success).toBe(false)
    if (!result.success) {
      const taxIdIssue = result.error.issues.find((issue) => issue.path[0] === 'taxId')
      expect(taxIdIssue?.message).toBe(
        'El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación.'
      )
    }
  })

  test('createOrganizationSchema accepts a NIT with dots and the right check digit', () => {
    const result = createOrganizationSchema.safeParse({
      ...validOrganizationPayload,
      taxId: '900.123.456-8',
      taxIdType: 'NIT',
    })

    expect(result.success).toBe(true)
  })

  test('createOrganizationSchema rejects a NIT whose check digit does not match', () => {
    const result = createOrganizationSchema.safeParse({
      ...validOrganizationPayload,
      taxId: '900123456-1',
      taxIdType: 'NIT',
    })

    expect(result.success).toBe(false)
    if (!result.success) {
      const taxIdIssue = result.error.issues.find((issue) => issue.path[0] === 'taxId')
      expect(taxIdIssue?.message).toBe('El dígito de verificación no corresponde a este NIT.')
    }
  })

  test('createOrganizationSchema accepts a NIT without the optional check digit', () => {
    const result = createOrganizationSchema.safeParse({
      ...validOrganizationPayload,
      taxId: '900123456',
      taxIdType: 'NIT',
    })

    expect(result.success).toBe(true)
  })

  test('createOrganizationSchema accepts a CC with dots but rejects letters', () => {
    expect(createOrganizationSchema.safeParse({ ...validOrganizationPayload, taxId: '1.127.607.127', taxIdType: 'CC' }).success).toBe(true)

    const result = createOrganizationSchema.safeParse({ ...validOrganizationPayload, taxId: 'CC-texto-123', taxIdType: 'CC' })
    expect(result.success).toBe(false)
    if (!result.success) {
      const taxIdIssue = result.error.issues.find((issue) => issue.path[0] === 'taxId')
      expect(taxIdIssue?.message).toBe('La cédula solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.')
    }
  })

  // `email` obligatorio SOLO al crear (decisión del usuario, 2026-08-13) --
  // ver docblock en schemas.ts. `update()` sigue sin usar este schema.
  test('createOrganizationSchema rejects a missing email', () => {
    // El form siempre manda `email` como string (useState('')) -- una cadena
    // vacía es el caso real de "no diligenciado", no una key ausente.
    const result = createOrganizationSchema.safeParse({ ...validOrganizationPayload, email: '' })

    expect(result.success).toBe(false)
    if (!result.success) {
      const emailIssue = result.error.issues.find((issue) => issue.path[0] === 'email')
      expect(emailIssue?.message).toBe('Ingresa el correo electrónico.')
    }
  })

  test('createOrganizationSchema rejects an invalid email format', () => {
    const result = createOrganizationSchema.safeParse({
      ...validOrganizationPayload,
      email: 'no-es-un-correo',
    })

    expect(result.success).toBe(false)
    if (!result.success) {
      const emailIssue = result.error.issues.find((issue) => issue.path[0] === 'email')
      expect(emailIssue?.message).toBe('Ingresa un correo válido.')
    }
  })
})
