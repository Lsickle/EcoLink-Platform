import { render, screen, within } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import type { CollectionRouteSegment } from 'app/features/admin/api'
import { RouteSegmentsCard } from './RouteSegmentsCard'

const segment = (overrides: Partial<CollectionRouteSegment> = {}): CollectionRouteSegment => ({
  sequence: 1,
  kind: 'START',
  vehicle: { id: 4, plate_number: 'TSX123' },
  driver: { id: 8, name: 'Luis Pérez' },
  assistant: { id: 12, name: 'Ana Gómez' },
  started_at: '2026-11-15T12:00:00Z',
  recorded_by: { name: 'Luis Pérez' },
  reason: null,
  source: 'USER',
  ...overrides,
})

// Spec 016 (T024, US3-5, FR-011).
describe('RouteSegmentsCard', () => {
  test('muestra cada tramo con tipo, hora en Bogotá, recursos, autor y motivo', () => {
    render(
      <RouteSegmentsCard
        segments={[
          segment(),
          segment({
            sequence: 2,
            kind: 'TRANSFER',
            vehicle: { id: 7, plate_number: 'WPN456' },
            driver: { id: 14, name: 'Pedro Ruiz' },
            assistant: null,
            started_at: '2026-11-15T15:30:00Z',
            recorded_by: { name: 'Marta Logística' },
            reason: 'Falla mecánica',
          }),
          segment({ sequence: 3, kind: 'CREW_CHANGE', vehicle: { id: 7, plate_number: 'WPN456' }, started_at: '2026-11-15T17:05:00Z', reason: 'Relevo' }),
        ]}
      />
    )
    const table = screen.getByRole('table', { name: 'Historia de tramos' })
    const rows = within(table).getAllByRole('row').slice(1)
    expect(rows).toHaveLength(3)
    expect(within(rows[0]!).getByText('Inicio')).toBeInTheDocument()
    expect(within(rows[0]!).getByText('15/11/2026, 07:00')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Transbordo')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('15/11/2026, 10:30')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('WPN456')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Pedro Ruiz')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Sin auxiliar')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Marta Logística')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Falla mecánica')).toBeInTheDocument()
    expect(within(rows[2]!).getByText('Cambio de tripulación')).toBeInTheDocument()
    // Badge de conteo junto al título.
    expect(screen.getByText('Historia de tramos', { selector: '[data-slot="card-title"]' })).toHaveTextContent('Historia de tramos3')
  })

  // Aclaración 19 (Ley 1581): la tripulación recibe los tramos sin motivo.
  test('sin motivos (vista de la tripulación) no muestra la columna', () => {
    render(<RouteSegmentsCard segments={[segment(), segment({ sequence: 2, kind: 'CREW_CHANGE', reason: undefined })]} />)
    expect(screen.queryByRole('columnheader', { name: 'Motivo' })).not.toBeInTheDocument()
  })

  test('el tramo completado al desplegar no tiene autor', () => {
    render(<RouteSegmentsCard segments={[segment({ recorded_by: null, source: 'BACKFILL' })]} />)
    expect(screen.getByText('Completado por el sistema')).toBeInTheDocument()
  })

  test('sin tramos no se muestra', () => {
    const { container } = render(<RouteSegmentsCard segments={[]} />)
    expect(container).toBeEmptyDOMElement()
  })
})
