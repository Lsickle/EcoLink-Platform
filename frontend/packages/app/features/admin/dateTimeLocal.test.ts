// Zona fija antes de crear cualquier `Date`: Node relee `TZ` en caliente. Se
// restaura al final para no afectar a otros archivos del mismo worker.
const originalTz = process.env.TZ
process.env.TZ = 'America/Bogota'

import { afterAll, describe, expect, test } from 'vitest'
import { dateTimeLocalToIso, isoToDateTimeLocal, toLocalIsoWithOffset } from './dateTimeLocal'

// Spec 009 (/code-review): el valor de `<input type="datetime-local">` es hora
// local sin zona; el backend corre en UTC. Se convierte en los dos sentidos.
afterAll(() => {
  if (originalTz === undefined) delete process.env.TZ
  else process.env.TZ = originalTz
})

describe('dateTimeLocal (America/Bogota, UTC-5)', () => {
  test('convierte la hora local del input a ISO en UTC', () => {
    expect(dateTimeLocalToIso('2026-11-10T08:00')).toBe('2026-11-10T13:00:00.000Z')
  })

  test('convierte el ISO del servidor a la hora local del input', () => {
    expect(isoToDateTimeLocal('2026-11-10T13:00:00.000000Z')).toBe('2026-11-10T08:00')
    expect(isoToDateTimeLocal('2026-11-10T08:00:00-05:00')).toBe('2026-11-10T08:00')
  })

  test('ida y vuelta sin corrimiento', () => {
    const local = '2026-12-31T23:30'
    expect(isoToDateTimeLocal(dateTimeLocalToIso(local))).toBe(local)
    const iso = '2027-01-01T04:30:00.000Z'
    expect(dateTimeLocalToIso(isoToDateTimeLocal(iso))).toBe(iso)
  })

  test('vacío o inválido', () => {
    expect(dateTimeLocalToIso('')).toBeNull()
    expect(dateTimeLocalToIso('no-es-fecha')).toBeNull()
    expect(isoToDateTimeLocal(null)).toBe('')
    expect(isoToDateTimeLocal('no-es-fecha')).toBe('')
  })
})

// Spec 010 (/code-review): el instante viaja con el offset local, no en Z. En
// Bogotá, desde las 19:00 la fecha en UTC ya es el día siguiente y el servidor
// leía la franja como de "otro día".
describe('toLocalIsoWithOffset (America/Bogota, UTC-5)', () => {
  test('una franja a las 19:00 conserva el día local y el offset -05:00', () => {
    expect(toLocalIsoWithOffset(new Date(2026, 10, 10, 19, 0, 0))).toBe('2026-11-10T19:00:00-05:00')
  })

  test('representa el mismo instante que el ISO en UTC', () => {
    const date = new Date(2026, 10, 10, 23, 45, 0)
    expect(new Date(toLocalIsoWithOffset(date)).getTime()).toBe(date.getTime())
  })

  test('medianoche local', () => {
    expect(toLocalIsoWithOffset(new Date(2026, 0, 1, 0, 0, 0))).toBe('2026-01-01T00:00:00-05:00')
  })
})
