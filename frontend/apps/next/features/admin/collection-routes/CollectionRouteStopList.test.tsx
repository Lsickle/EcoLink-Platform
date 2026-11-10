import { render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { buildAnnouncements, CollectionRouteStopList, SCREEN_READER_INSTRUCTIONS } from './CollectionRouteStopList'
import type { EditorStop } from './useCollectionRouteEditor'

// D7 / research R10: los anuncios del arrastre para lector de pantalla van en español.
describe('anuncios de @dnd-kit en español', () => {
  const positions: Record<string, number> = { a: 1, b: 2, c: 3 }
  const announcements = buildAnnouncements((id) => ({ label: `recolección ${String(id)}`, position: positions[String(id)] ?? 0, total: 3 }))
  const active = { id: 'a' } as never
  const over = { id: 'c' } as never

  test('tomar, mover, soltar y cancelar', () => {
    expect(announcements.onDragStart({ active })).toBe('Se tomó la parada recolección a, en la posición 1 de 3.')
    expect(announcements.onDragOver({ active, over })).toBe('La parada recolección a se movió a la posición 3 de 3.')
    expect(announcements.onDragOver({ active, over: null })).toBe('La parada recolección a ya no está sobre una posición válida.')
    expect(announcements.onDragEnd({ active, over })).toBe('Se soltó la parada recolección a en la posición 3 de 3.')
    expect(announcements.onDragCancel({ active, over: null })).toBe(
      'Se canceló el movimiento. La parada recolección a volvió a la posición 1 de 3.'
    )
  })

  test('al tomar la parada no anuncia un movimiento sobre sí misma', () => {
    // onDragOver se dispara sobre la misma parada justo después de tomarla:
    // no debe pisar el "Se tomó…" con "se movió a la posición 1".
    expect(announcements.onDragOver({ active, over: { id: 'a' } as never })).toBeUndefined()
  })

  test('instrucciones de teclado (se conservan)', () => {
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/espacio o Enter/)
  })
})

// Spec 012b (US6, US3-2, T116): la parada cuya sede no tiene ubicación
// confirmada se marca, con enlace a "Sedes por confirmar".
describe('marca de sede sin confirmar', () => {
  function stop(location: { status: 'NONE' | 'PENDING' | 'CONFIRMED'; latitude: number | null; longitude: number | null }): EditorStop {
    return {
      key: 'pickup-1',
      stop_type: 'PICKUP',
      stop_id: 1,
      transport_schedule_id: 1,
      service_request: { id: 1, request_code: 'SOL-1', flow_type: 'DIRECT', is_exclusive_service: false },
      gestor_organization_id: null,
      generator: null,
      branch: { id: 9, name: 'Sede Chía', location },
      pickup_window_start: null,
      pickup_window_end: null,
      leg_km: null,
      execution_status: null,
      not_collected_reason: null,
      items: [],
    }
  }

  function renderList(stops: EditorStop[]) {
    render(
      <CollectionRouteStopList
        stops={stops}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
      />
    )
  }

  test.each([
    ['NONE', 'Sin ubicación'],
    ['PENDING', 'Ubicación por confirmar'],
  ] as const)('%s se marca y enlaza al listado', (status, label) => {
    renderList([stop({ status, latitude: null, longitude: null })])
    const row = screen.getAllByRole('listitem')[0]!
    expect(within(row).getByText(label)).toBeInTheDocument()
    expect(within(row).getByRole('link', { name: 'Sedes por confirmar' })).toHaveAttribute('href', '/admin/branches/location-review')
  })

  test('confirmada no se marca', () => {
    renderList([stop({ status: 'CONFIRMED', latitude: 4.8, longitude: -74.0 })])
    expect(screen.queryByRole('link', { name: 'Sedes por confirmar' })).not.toBeInTheDocument()
  })
})

describe('anuncios de @dnd-kit en español (instrucciones)', () => {
  test('instrucciones de teclado', () => {
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/espacio o Enter/)
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/Escape para cancelar/)
  })
})
