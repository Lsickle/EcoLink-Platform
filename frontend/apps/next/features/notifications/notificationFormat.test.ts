import { describe, expect, test } from 'vitest'
import { formatRelativeTime, formatUnreadBadge, safeNotificationHref, unreadAriaLabel } from './notificationFormat'

const NOW = new Date('2026-11-26T10:00:00-05:00').getTime()

function ago(ms: number): string {
  return new Date(NOW - ms).toISOString()
}

// Spec 022 (T015, FR-009, US1 escenarios 1–3).
describe('notificationFormat', () => {
  test('contador: oculto en 0, número hasta 9 y "9+" desde 10', () => {
    expect(formatUnreadBadge(0)).toBeNull()
    expect(formatUnreadBadge(1)).toBe('1')
    expect(formatUnreadBadge(9)).toBe('9')
    expect(formatUnreadBadge(10)).toBe('9+')
    expect(formatUnreadBadge(250)).toBe('9+')
  })

  test('aria-label con el número real', () => {
    expect(unreadAriaLabel(0)).toBe('Notificaciones, ninguna sin leer')
    expect(unreadAriaLabel(1)).toBe('Notificaciones, 1 sin leer')
    expect(unreadAriaLabel(12)).toBe('Notificaciones, 12 sin leer')
  })

  test('tiempo relativo en español', () => {
    expect(formatRelativeTime(ago(20_000), NOW)).toBe('hace un momento')
    expect(formatRelativeTime(ago(5 * 60_000), NOW)).toBe('hace 5 minutos')
    expect(formatRelativeTime(ago(3 * 3_600_000), NOW)).toBe('hace 3 horas')
    expect(formatRelativeTime(ago(26 * 3_600_000), NOW)).toBe('ayer')
    expect(formatRelativeTime(ago(4 * 86_400_000), NOW)).toBe('hace 4 días')
    expect(formatRelativeTime('2026-10-03T09:00:00-05:00', NOW)).toMatch(/^3 .*oct.* 2026$/)
    expect(formatRelativeTime('no-es-fecha', NOW)).toBe('')
  })

  test('solo rutas relativas internas: empiezan por "/" y no por "//" ni "/\\"', () => {
    expect(safeNotificationHref('/admin/certificates/abc')).toBe('/admin/certificates/abc')
    expect(safeNotificationHref('/admin/conciliations/7?tab=1')).toBe('/admin/conciliations/7?tab=1')
    expect(safeNotificationHref('//evil.example/x')).toBeNull()
    expect(safeNotificationHref('/\\evil.example')).toBeNull()
    expect(safeNotificationHref('https://evil.example')).toBeNull()
    expect(safeNotificationHref('javascript:alert(1)')).toBeNull()
    expect(safeNotificationHref('admin/x')).toBeNull()
    expect(safeNotificationHref('')).toBeNull()
    expect(safeNotificationHref(null)).toBeNull()
  })
})
