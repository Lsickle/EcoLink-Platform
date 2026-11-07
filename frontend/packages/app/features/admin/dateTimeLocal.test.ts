// Zona fija antes de crear cualquier `Date`: Node relee `TZ` en caliente. Se
// restaura al final para no afectar a otros archivos del mismo worker.
const originalTz = process.env.TZ
process.env.TZ = 'America/Bogota'

import { afterAll, describe, expect, test } from 'vitest'
import { dateTimeLocalToIso, isoToDateTimeLocal } from './dateTimeLocal'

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
