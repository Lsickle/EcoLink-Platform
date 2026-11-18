import { render, screen } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { HomeSummaryCard } from './HomeSummaryCard'

vi.mock('next/navigation', () => ({ usePathname: () => '/' }))

const base = {
  key: 'routes_today',
  module: 'LOGISTICA' as const,
  label: 'Recorridos de hoy',
  status: 'ok' as const,
  count: 3,
  breakdown: [],
}

// Spec 017 (T034, hallazgo #9 de seguridad): el enlace de la tarjeta solo
// acepta rutas internas; cualquier otra cosa lleva a Inicio.
describe('HomeSummaryCard: solo enlaces internos (spec 017 T034)', () => {
  test.each(['/admin/collection-routes?date=2026-11-17', '/admin/my-routes'])('conserva la ruta interna %s', (href) => {
    render(<HomeSummaryCard card={{ ...base, href }} colorVar="--sidebar-group-logistica" onRetry={() => {}} />)

    expect(screen.getByRole('link', { name: /Recorridos de hoy/ })).toHaveAttribute('href', href)
  })

  test.each(['//evil.example/x', '/\\evil.example', 'https://evil.example', 'javascript:alert(1)', 'admin/x', ''])(
    'cambia %j por "/"',
    (href) => {
      render(<HomeSummaryCard card={{ ...base, href }} colorVar="--sidebar-group-logistica" onRetry={() => {}} />)

      expect(screen.getByRole('link', { name: /Recorridos de hoy/ })).toHaveAttribute('href', '/')
    }
  )
})
