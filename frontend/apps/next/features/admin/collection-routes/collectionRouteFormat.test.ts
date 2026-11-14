import { afterAll, beforeAll, describe, expect, test } from 'vitest'
import { bogotaLocalToIso, bogotaTimeToIso, formatBogotaLocal, isoToBogotaLocal, isoToBogotaTime } from './collectionRouteFormat'

// Spec 014 (T061b, M4, FR-027): los campos de fecha/hora del recorrido se leen
// y se escriben en hora de Bogotá aunque el navegador esté en otra zona.
describe('fecha y hora del recorrido en Bogotá, con el navegador en Tokio', () => {
  const originalTz = process.env.TZ
  beforeAll(() => {
    process.env.TZ = 'Asia/Tokyo'
  })
  afterAll(() => {
    if (originalTz === undefined) delete process.env.TZ
    else process.env.TZ = originalTz
  })

  test('ISO -> valor de datetime-local en Bogotá', () => {
    expect(isoToBogotaLocal('2026-11-14T00:00:00Z')).toBe('2026-11-13T19:00')
    expect(isoToBogotaLocal(null)).toBe('')
    expect(isoToBogotaLocal('no-es-fecha')).toBe('')
  })

  test('valor de datetime-local (Bogotá) -> ISO en UTC', () => {
    expect(bogotaLocalToIso('2026-11-13T19:00')).toBe('2026-11-14T00:00:00.000Z')
    expect(bogotaLocalToIso('')).toBeNull()
  })

  test('hora de la franja (HH:MM) en Bogotá, con la fecha del recorrido', () => {
    expect(isoToBogotaTime('2026-11-12T15:00:00Z')).toBe('10:00')
    expect(bogotaTimeToIso('2026-11-12', '10:00')).toBe('2026-11-12T15:00:00.000Z')
    expect(bogotaTimeToIso('', '10:00')).toBeNull()
    expect(bogotaTimeToIso('2026-11-12', '')).toBeNull()
  })

  test('valor de datetime-local en texto legible (dd/mm/aaaa, HH:MM)', () => {
    expect(formatBogotaLocal('2026-11-13T19:00')).toBe('13/11/2026, 19:00')
    expect(formatBogotaLocal('')).toBe('—')
  })
})
