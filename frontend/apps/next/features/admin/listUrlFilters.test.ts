import { describe, expect, test } from 'vitest'
import {
  AWAITING_ME_FILTER,
  canFilterAwaitingMe,
  initialFilterValue,
  listFilterUrl,
  singleSearchParam,
  withUrlOption,
} from './listUrlFilters'

// Spec 017 (T022/T025, research R5, aclaración 6): filtros que llegan por la
// URL desde las tarjetas de Inicio.
describe('filtros desde la URL (spec 017)', () => {
  test('singleSearchParam: un solo valor no vacío; repetidos o vacíos no cuentan', () => {
    expect(singleSearchParam('PRO')).toBe('PRO')
    expect(singleSearchParam('')).toBeUndefined()
    expect(singleSearchParam(['A', 'B'])).toBeUndefined()
    expect(singleSearchParam(undefined)).toBeUndefined()
  })

  test('"Esperando mi decisión" solo para organizaciones Gestor o Subgestor, nunca al staff (el backend lo ignora)', () => {
    expect(canFilterAwaitingMe({ is_platform_staff: false, organization_business_roles: ['GESTOR'] })).toBe(true)
    expect(canFilterAwaitingMe({ is_platform_staff: false, organization_business_roles: ['GENERATOR', 'SUBGESTOR'] })).toBe(true)
    expect(canFilterAwaitingMe({ is_platform_staff: false, organization_business_roles: ['GENERATOR'] })).toBe(false)
    expect(canFilterAwaitingMe({ is_platform_staff: true, organization_business_roles: [] })).toBe(false)
    expect(canFilterAwaitingMe(null)).toBe(false)
  })

  test('initialFilterValue: awaiting=me gana si aplica; si no, el estado; si no, todos', () => {
    expect(initialFilterValue({ awaiting: 'me', status: 'SUBMITTED', canAwait: true })).toBe(AWAITING_ME_FILTER)
    expect(initialFilterValue({ awaiting: 'me', status: 'SUBMITTED', canAwait: false })).toBe('SUBMITTED')
    expect(initialFilterValue({ status: 'in_progress', canAwait: true })).toBe('in_progress')
    expect(initialFilterValue({ canAwait: true })).toBe('all')
  })

  test('withUrlOption agrega un código que no está en las opciones (cualquier código del backend)', () => {
    const options = [
      { value: 'all', label: 'Todos' },
      { value: 'DRAFT', label: 'Borrador' },
    ]
    expect(withUrlOption(options, 'DRAFT')).toBe(options)
    expect(withUrlOption(options, 'all')).toBe(options)
    expect(withUrlOption(options, 'in_progress', { in_progress: 'En curso' }).at(-1)).toEqual({ value: 'in_progress', label: 'En curso' })
    expect(withUrlOption(options, 'XYZ').at(-1)).toEqual({ value: 'XYZ', label: 'XYZ' })
  })

  test('listFilterUrl: la URL que conserva el filtro del select al quitar otro', () => {
    expect(listFilterUrl('/admin/service-requests', 'all')).toBe('/admin/service-requests')
    expect(listFilterUrl('/admin/service-requests', AWAITING_ME_FILTER)).toBe('/admin/service-requests?awaiting=me')
    expect(listFilterUrl('/admin/service-requests', 'in_progress')).toBe('/admin/service-requests?status=in_progress')
  })

  test('listFilterUrl con otro nombre de parámetro para el estado (Evaluaciones: technical_status)', () => {
    expect(listFilterUrl('/admin/treatment-approvals', 'PENDING', 'technical_status')).toBe('/admin/treatment-approvals?technical_status=PENDING')
    expect(listFilterUrl('/admin/treatment-approvals', AWAITING_ME_FILTER, 'technical_status')).toBe('/admin/treatment-approvals?awaiting=me')
  })
})
