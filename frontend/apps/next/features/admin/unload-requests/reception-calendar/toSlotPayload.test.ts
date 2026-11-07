// Zona fija antes de crear cualquier `Date` (mismo patrón que dateTimeLocal.test.ts).
const originalTz = process.env.TZ
process.env.TZ = 'America/Bogota'

import { afterAll, describe, expect, test } from 'vitest'
import { toSlotPayload } from './useReceptionCalendarState'

afterAll(() => {
  if (originalTz === undefined) delete process.env.TZ
  else process.env.TZ = originalTz
})

// Spec 010 (/code-review, FR-019): franjas desde las 19:00 en Bogotá.
describe('toSlotPayload (America/Bogota)', () => {
  test('una franja de 19:00 a 20:00 viaja con offset local y el día local de inicio', () => {
    expect(toSlotPayload(new Date(2026, 10, 10, 19, 0), new Date(2026, 10, 10, 20, 0))).toEqual({
      scheduled_date: '2026-11-10',
      scheduled_start_at: '2026-11-10T19:00:00-05:00',
      scheduled_end_at: '2026-11-10T20:00:00-05:00',
    })
  })

  test('una franja que cruza la medianoche toma el día local de inicio', () => {
    expect(toSlotPayload(new Date(2026, 10, 10, 23, 30), new Date(2026, 10, 11, 0, 30))).toEqual({
      scheduled_date: '2026-11-10',
      scheduled_start_at: '2026-11-10T23:30:00-05:00',
      scheduled_end_at: '2026-11-11T00:30:00-05:00',
    })
  })
})
