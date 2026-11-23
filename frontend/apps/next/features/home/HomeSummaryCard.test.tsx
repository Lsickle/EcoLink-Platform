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

// Spec 019 (FR-023, research R9): con `href` en una entrada del desglose, ese
// contador es su propio enlace; sin `href`, el desglose sigue siendo texto.
describe('HomeSummaryCard: enlace por contador del desglose (spec 019 FR-023)', () => {
  const conciliations = {
    ...base,
    key: 'conciliations_pending',
    module: 'CERTIFICADOS' as const,
    label: 'Conciliaciones de peso',
    count: 3,
    href: '/admin/conciliations?tab=awaiting_me',
    breakdown: [
      { key: 'awaiting_me', label: 'Esperan tu respuesta', count: 2, href: '/admin/conciliations?tab=awaiting_me' },
      { key: 'to_conciliate', label: 'Por conciliar', count: 1, href: '/admin/conciliations?tab=to_conciliate' },
    ],
  }

  test('cada contador enlaza a su pestaña y la tarjeta conserva su enlace, sin enlaces anidados', () => {
    const { container } = render(<HomeSummaryCard card={conciliations} colorVar="--sidebar-group-certificados" onRetry={() => {}} />)

    expect(screen.getByRole('link', { name: 'Esperan tu respuesta: 2' })).toHaveAttribute('href', '/admin/conciliations?tab=awaiting_me')
    expect(screen.getByRole('link', { name: 'Por conciliar: 1' })).toHaveAttribute('href', '/admin/conciliations?tab=to_conciliate')
    expect(screen.getByRole('link', { name: /Conciliaciones de peso/ })).toHaveAttribute('href', '/admin/conciliations?tab=awaiting_me')
    expect(container.querySelector('a a')).toBeNull()
  })

  test('el enlace de un contador también solo acepta rutas internas', () => {
    const card = { ...conciliations, breakdown: [{ key: 'awaiting_me', label: 'Esperan tu respuesta', count: 3, href: '//evil.example/x' }] }
    render(<HomeSummaryCard card={card} colorVar="--sidebar-group-certificados" onRetry={() => {}} />)

    expect(screen.getByRole('link', { name: 'Esperan tu respuesta: 3' })).toHaveAttribute('href', '/')
  })

  test('sin href en el desglose, los contadores son texto dentro del enlace de la tarjeta (como antes)', () => {
    const card = {
      ...base,
      breakdown: [
        { key: 'CONF', label: 'Confirmados', count: 2 },
        { key: 'EJEC', label: 'En ruta', count: 1 },
      ],
    }
    render(<HomeSummaryCard card={{ ...card, href: '/admin/collection-routes' }} colorVar="--sidebar-group-logistica" onRetry={() => {}} />)

    expect(screen.getAllByRole('link')).toHaveLength(1)
    expect(screen.getByRole('link', { name: /Recorridos de hoy/ })).toHaveTextContent('Confirmados: 2 · En ruta: 1')
  })
})
