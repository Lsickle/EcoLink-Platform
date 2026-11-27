import { render, screen, within } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import type { MailDeliveryEvent } from 'app/features/admin/mailHistoryTypes'
import { DeliveryTimeline } from './DeliveryTimeline'

// Spec 024 (T013, US2, FR-002, contracts §2 `deliveries`).
describe('DeliveryTimeline', () => {
  test('spec 024 FR-002 muestra cada evento en el orden de inserción (contracts §2), con su hora, el Message-ID y el motivo del fallo', () => {
    render(
      <DeliveryTimeline
        deliveries={[
          { event_type: 'QUEUED', attempt: null, occurred_at: '2026-11-26T10:00:00-05:00', external_message_id: null, error_message: null, unconfirmed: false },
          { event_type: 'ATTEMPT', attempt: 1, occurred_at: '2026-11-26T10:00:05-05:00', external_message_id: null, error_message: null, unconfirmed: false },
          { event_type: 'FAILED', attempt: 1, occurred_at: '2026-11-26T10:00:05-05:00', external_message_id: null, error_message: 'Connection refused', unconfirmed: false },
          { event_type: 'ATTEMPT', attempt: 2, occurred_at: '2026-11-26T10:05:00-05:00', external_message_id: null, error_message: null, unconfirmed: false },
          { event_type: 'ACCEPTED', attempt: 2, occurred_at: '2026-11-26T10:05:01-05:00', external_message_id: '<abc123@ecolink.co>', error_message: null, unconfirmed: false },
        ]}
      />
    )

    const list = screen.getByRole('list', { name: 'Línea de tiempo de envío' })
    const items = within(list).getAllByRole('listitem')
    expect(items.map((item) => within(item).getByRole('heading').textContent)).toEqual([
      'En cola',
      'Intento 1',
      'Falló: Connection refused',
      'Intento 2',
      'Aceptado por el servidor de correo',
    ])
    expect(items[4]).toHaveTextContent('Message-ID: <abc123@ecolink.co>')
    expect(within(items[0]!).getByText((_, element) => element?.tagName === 'TIME')).toHaveAttribute('dateTime', '2026-11-26T10:00:00-05:00')
  })

  test('spec 024 FR-002 un FAILED con `unconfirmed` aclara que el correo pudo haber salido; el texto no decide si el campo viene', () => {
    render(
      <DeliveryTimeline
        deliveries={[
          { event_type: 'FAILED', attempt: 1, occurred_at: '2026-11-26T10:20:00-05:00', external_message_id: null, error_message: 'Cierre de intentos', unconfirmed: true },
          { event_type: 'FAILED', attempt: 2, occurred_at: '2026-11-26T10:30:00-05:00', external_message_id: null, error_message: 'Sin confirmación del servidor de correo', unconfirmed: false },
          { event_type: 'FAILED', attempt: 3, occurred_at: '2026-11-26T10:40:00-05:00', external_message_id: null, error_message: 'Connection refused', unconfirmed: false },
        ]}
      />
    )
    const items = screen.getAllByRole('listitem')
    expect(items[0]).toHaveTextContent('Sin confirmación no garantiza que el correo no haya salido.')
    expect(items[1]).not.toHaveTextContent('no garantiza')
    expect(items[2]).not.toHaveTextContent('no garantiza')
  })

  test('respaldo: sin el campo `unconfirmed`, se reconoce por el texto "Sin confirmación del servidor de correo"', () => {
    const legacy = { event_type: 'FAILED', attempt: 1, occurred_at: '2026-11-26T10:20:00-05:00', external_message_id: null, error_message: 'Sin confirmación del servidor de correo' }
    render(<DeliveryTimeline deliveries={[legacy as unknown as MailDeliveryEvent]} />)
    expect(screen.getByText('Sin confirmación no garantiza que el correo no haya salido.')).toBeInTheDocument()
  })

  test('sin eventos lo dice', () => {
    render(<DeliveryTimeline deliveries={[]} />)
    expect(screen.getByText('Todavía no hay eventos de envío registrados.')).toBeInTheDocument()
  })
})
