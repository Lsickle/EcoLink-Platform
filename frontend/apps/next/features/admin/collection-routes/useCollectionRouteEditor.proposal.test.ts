import { act, renderHook } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import type { SuggestOrderProposal } from 'app/features/admin/api'
import { applyProposal, useCollectionRouteEditor, type EditorPickupStop, type EditorStop, type EditorUnloadStop } from './useCollectionRouteEditor'

// Spec 012b (US4, FR-017, P2, P4, T096): aplicar la propuesta de "Sugerir orden".

function pickup(scheduleId: number, extra: Partial<EditorPickupStop> = {}): EditorPickupStop {
  return {
    key: `pickup-${scheduleId}`,
    stop_type: 'PICKUP',
    stop_id: scheduleId - 2400,
    transport_schedule_id: scheduleId,
    service_request: { id: scheduleId, request_code: `SOL-${scheduleId}`, flow_type: 'DIRECT', is_exclusive_service: false },
    gestor_organization_id: null,
    generator: null,
    branch: null,
    pickup_window_start: '2026-11-12T13:00:00Z',
    pickup_window_end: '2026-11-12T15:00:00Z',
    leg_km: 5,
    leg_km_source: 'CALCULATED',
    leg_geometry: 'abc',
    execution_status: 'PENDING',
    not_collected_reason: null,
    items: [
      {
        transport_schedule_item_id: 1,
        waste_service_request_item_id: scheduleId * 10,
        waste: { id: 1, name: 'Residuo', code: null },
        scheduled_quantity: 100,
        container_quantity: null,
        measurement_unit: { code: 'KG' },
        estimated_weight_kg: 100,
        estimated_volume_m3: null,
        actual_quantity: null,
        actual_weight_kg: null,
        actual_volume_m3: null,
      },
    ],
    ...extra,
  }
}

function unload(id: number, branchId = 55, extra: Partial<EditorUnloadStop> = {}): EditorUnloadStop {
  return {
    key: `unload-${id}`,
    stop_type: 'UNLOAD',
    stop_id: id,
    unload_branch: { id: branchId, name: `Planta ${branchId}`, organization_id: 31 },
    planned_arrival_at: null,
    leg_km: 3,
    leg_km_source: 'CALCULATED',
    execution_status: 'PENDING',
    unload_request: null,
    ...extra,
  }
}

// Recorrido guardado: 3301 (901), 3305 (905, km manual), 3310 (910), 3320 (920, sin ubicación), descargue 950 en 55.
const current: EditorStop[] = [
  pickup(3301),
  pickup(3305, { leg_km: 7.5, leg_km_source: 'MANUAL' }),
  pickup(3310),
  pickup(3320),
  unload(950),
]

const proposal: SuggestOrderProposal = {
  based_on_version: 5,
  stops: [
    { stop_type: 'PICKUP', transport_schedule_id: 3305, stop_id: 905 },
    { stop_type: 'PICKUP', transport_schedule_id: 3301, stop_id: 901 },
    { stop_type: 'UNLOAD', id: 950, unload_branch_id: 55 },
    { stop_type: 'PICKUP', transport_schedule_id: 3310, stop_id: 910 },
    { stop_type: 'UNLOAD', id: null, unload_branch_id: 55, is_new: true },
    { stop_type: 'PICKUP', transport_schedule_id: 3320, stop_id: 920, excluded: true },
  ],
  km_current: 61.3,
  km_proposed: 44.8,
  km_difference: -16.5,
  km_comparison: { available: true, message: null },
  duration_current_seconds: 9100,
  duration_proposed_seconds: 7300,
  compared_stops_count: 5,
  issues: [],
  unload_changes: [{ unload_branch_id: 55, visits_current: 1, visits_proposed: 2 }],
  attribution: 'Rutas y optimización: © openrouteservice.org by HeiGIT',
}

describe('applyProposal', () => {
  test('reordena con proposal.stops conservando residuos y franjas', () => {
    const next = applyProposal(current, proposal)
    expect(next.map((stop) => stop.key.startsWith('unload-new') ? 'unload-new' : stop.key)).toEqual([
      'pickup-3305',
      'pickup-3301',
      'unload-950',
      'pickup-3310',
      'unload-new',
      'pickup-3320',
    ])
    const moved = next[1] as EditorPickupStop
    expect(moved.items).toEqual(current[0]!.stop_type === 'PICKUP' ? (current[0] as EditorPickupStop).items : [])
    expect(moved.pickup_window_start).toBe('2026-11-12T13:00:00Z')
  })

  test('conserva el km MANUAL y marca los demás tramos CALCULATED (se recalculan al guardar)', () => {
    const next = applyProposal(current, proposal)
    expect(next[0]).toMatchObject({ leg_km: 7.5, leg_km_source: 'MANUAL' })
    expect(next[1]).toMatchObject({ leg_km: null, leg_km_source: 'CALCULATED', leg_geometry: null })
  })

  test('crea el UNLOAD nuevo con la planta (P4)', () => {
    const next = applyProposal(current, proposal)
    const created = next[4] as EditorUnloadStop
    expect(created).toMatchObject({ stop_type: 'UNLOAD', stop_id: null, unload_branch: { id: 55, name: 'Planta 55', organization_id: 31 } })
  })

  test('deja las excluidas al final, marcadas', () => {
    const next = applyProposal(current, proposal)
    expect(next[5]).toMatchObject({ key: 'pickup-3320', proposal_excluded: true })
    expect(next[0]).toMatchObject({ proposal_excluded: false })
  })

  test('un descargue que la propuesta junta (no aparece) se quita', () => {
    const joined: SuggestOrderProposal = {
      ...proposal,
      stops: [
        { stop_type: 'PICKUP', transport_schedule_id: 3301, stop_id: 901 },
        { stop_type: 'PICKUP', transport_schedule_id: 3305, stop_id: 905 },
        { stop_type: 'PICKUP', transport_schedule_id: 3310, stop_id: 910 },
        { stop_type: 'PICKUP', transport_schedule_id: 3320, stop_id: 920 },
        { stop_type: 'UNLOAD', id: 951, unload_branch_id: 55 },
      ],
    }
    const next = applyProposal([...current, unload(951)], joined)
    expect(next.filter((stop) => stop.stop_type === 'UNLOAD').map((stop) => stop.key)).toEqual(['unload-951'])
  })

  test('una planta nueva sin datos locales usa el nombre que se le pase', () => {
    const other: SuggestOrderProposal = { ...proposal, stops: [...proposal.stops, { stop_type: 'UNLOAD', id: null, unload_branch_id: 77, is_new: true }] }
    const next = applyProposal(current, other, (id) => (id === 77 ? { id: 77, name: 'Planta Funza', organization_id: 31 } : null))
    expect((next.at(-1) as EditorUnloadStop).unload_branch).toEqual({ id: 77, name: 'Planta Funza', organization_id: 31 })
  })
})

describe('useCollectionRouteEditor.applyProposal', () => {
  test('queda con cambios sin guardar y se puede seguir moviendo a mano (FR-017)', () => {
    const { result } = renderHook(() => useCollectionRouteEditor({ stops: current, organizationId: 31, capacity: { kg: null, m3: null } }))
    act(() => result.current.applyProposal(proposal))
    expect(result.current.isDirty).toBe(true)
    expect(result.current.stops[0]!.key).toBe('pickup-3305')
    act(() => result.current.moveStop(0, 1))
    expect(result.current.stops[0]!.key).toBe('pickup-3301')
  })
})
