import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import type { SuggestOrderProposal } from 'app/features/admin/api'
import { SuggestOrderDialog } from './SuggestOrderDialog'

// Spec 012b (US4, FR-017, FR-019, P4, T098).

const proposal: SuggestOrderProposal = {
  based_on_version: 5,
  stops: [
    { stop_type: 'PICKUP', transport_schedule_id: 3305, stop_id: 905 },
    { stop_type: 'PICKUP', transport_schedule_id: 3310, stop_id: 910 },
    { stop_type: 'UNLOAD', id: 950, unload_branch_id: 55 },
  ],
  km_current: 61.3,
  km_proposed: 44.8,
  km_difference: -16.5,
  duration_current_seconds: 9100,
  duration_proposed_seconds: 7300,
  km_comparison: { available: true, message: null },
  compared_stops_count: 3,
  issues: [
    {
      code: 'WINDOW_LATE',
      transport_schedule_id: 3310,
      stop_id: 910,
      eta: '2026-11-12T16:40:00Z',
      window_end: '2026-11-12T16:00:00Z',
      message: 'Llegaría a las 11:40, después de su franja (hasta las 11:00).',
    },
    { code: 'EXCLUDED_PICKUP_WITHOUT_LOCATION', transport_schedule_id: 3320, stop_id: 920, message: 'La sede no tiene ubicación confirmada; queda al final.' },
  ],
  unload_changes: [{ unload_branch_id: 55, visits_current: 1, visits_proposed: 2 }],
  attribution: 'Rutas y optimización: © openrouteservice.org by HeiGIT | datos © colaboradores de OpenStreetMap',
}

const describeStop = (stopId: number | null | undefined) => (stopId === 910 ? 'SOL-2026-0910' : stopId === 920 ? 'SOL-2026-0920' : null)
const plantName = (id: number) => (id === 55 ? 'Planta Mosquera' : null)

function renderDialog(overrides: Partial<React.ComponentProps<typeof SuggestOrderDialog>> = {}) {
  const props = {
    open: true,
    proposal,
    isConfirmed: false,
    describeStop,
    plantName,
    onAccept: vi.fn(),
    onDiscard: vi.fn(),
    ...overrides,
  }
  render(<SuggestOrderDialog {...props} />)
  return props
}

describe('SuggestOrderDialog', () => {
  test('km actual, propuesto y diferencia; duración', () => {
    renderDialog()
    const dialog = screen.getByRole('dialog')
    expect(within(dialog).getByText('61,3 km')).toBeInTheDocument()
    expect(within(dialog).getByText('44,8 km')).toBeInTheDocument()
    expect(within(dialog).getByText('-16,5 km')).toBeInTheDocument()
    expect(within(dialog).getByText(/2 h 32 min/)).toBeInTheDocument()
    expect(within(dialog).getByText(/2 h 2 min/)).toBeInTheDocument()
  })

  test('issues por parada en español y cambios de visitas a planta (P4)', () => {
    renderDialog()
    expect(screen.getByText('SOL-2026-0910:')).toBeInTheDocument()
    expect(screen.getByText(/Llegaría a las 11:40/)).toBeInTheDocument()
    expect(screen.getByText(/queda al final/)).toBeInTheDocument()
    expect(screen.getByText('Agrega 1 visita a Planta Mosquera (de 1 a 2).')).toBeInTheDocument()
    expect(screen.getByText(/openrouteservice/)).toBeInTheDocument()
  })

  test('"Descartar" no aplica nada; "Aceptar" aplica', () => {
    const props = renderDialog()
    fireEvent.click(screen.getByRole('button', { name: 'Descartar' }))
    expect(props.onDiscard).toHaveBeenCalled()
    expect(props.onAccept).not.toHaveBeenCalled()
    fireEvent.click(screen.getByRole('button', { name: 'Aceptar propuesta' }))
    expect(props.onAccept).toHaveBeenCalled()
  })

  test('en un Confirmado avisa que aceptar es reprogramar (FR-019)', () => {
    renderDialog({ isConfirmed: true })
    expect(screen.getByText(/Aceptar esta propuesta es reprogramar/)).toBeInTheDocument()
  })

  test('juntar visitas se explica', () => {
    renderDialog({ proposal: { ...proposal, unload_changes: [{ unload_branch_id: 55, visits_current: 2, visits_proposed: 1 }] } })
    expect(screen.getByText('Junta las visitas a Planta Mosquera (de 2 a 1).')).toBeInTheDocument()
  })

  test('sin comparación disponible muestra el motivo en lugar de los km (revisión 2026-11-10)', () => {
    const message = 'Sin dato: la propuesta no cubre las mismas paradas que el recorrido guardado.'
    renderDialog({
      proposal: {
        ...proposal,
        km_current: null,
        km_proposed: null,
        km_difference: null,
        duration_current_seconds: null,
        duration_proposed_seconds: null,
        km_comparison: { available: false, message },
      },
    })
    const dialog = screen.getByRole('dialog')
    expect(within(dialog).getByText(message)).toBeInTheDocument()
    expect(within(dialog).queryByText('Km actuales')).not.toBeInTheDocument()
    expect(within(dialog).queryByText('Diferencia')).not.toBeInTheDocument()
    expect(dialog.textContent).not.toMatch(/NaN|0 km|0 min/)
  })

  test('con un km en null no muestra 0 ni NaN', () => {
    renderDialog({ proposal: { ...proposal, km_proposed: null, km_difference: null, duration_proposed_seconds: null } })
    const dialog = screen.getByRole('dialog')
    expect(dialog.textContent).not.toMatch(/NaN|0 km/)
    expect(within(dialog).getAllByText('—').length).toBeGreaterThanOrEqual(2)
  })
  // Hallazgo navegador 012b (A): con muchos avisos el diálogo crecía a 1748 px y
  // "Descartar"/"Aceptar" quedaban fuera de la ventana.
  test('con muchos avisos el cuerpo hace scroll y el pie queda fuera del scroll', () => {
    const many = Array.from({ length: 40 }, (_, index) => ({ ...proposal.issues[0], stop_id: 1000 + index }))
    renderDialog({ proposal: { ...proposal, issues: many } })
    const dialog = screen.getByRole('dialog')
    expect(dialog.className).toMatch(/max-h-\[85vh\]/)
    const body = screen.getByTestId('suggest-order-body')
    expect(body.className).toMatch(/overflow-y-auto/)
    expect(within(body).getByRole('region', { name: 'Paradas que no cumplen' })).toBeInTheDocument()
    const discard = within(dialog).getByRole('button', { name: 'Descartar' })
    expect(body.contains(discard)).toBe(false)
    expect(body.contains(within(dialog).getByRole('button', { name: 'Aceptar propuesta' }))).toBe(false)
  })
})
