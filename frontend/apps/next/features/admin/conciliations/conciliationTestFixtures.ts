import type {
  ConciliationDetail,
  ConciliationGroupComparison,
  ConciliationGroupDetail,
  ConciliationListRow,
  ConciliationPage,
  ConciliationProposal,
  ConciliationToConciliateRow,
} from 'app/features/admin/conciliationTypes'

// Spec 019 (T018–T020): formas de contracts/api.md §2 y §4 para los tests web.

export function groupComparison(overrides: Partial<ConciliationGroupComparison> = {}): ConciliationGroupComparison {
  return {
    group_id: 812,
    reception_uuid: 'rec-1',
    route: { id: 12, code: 'REC-2026-0007' },
    weighed_at: '2026-11-14T15:30:00Z',
    receiving_branch: { id: 9, name: 'Planta Norte' },
    treatment: { id: 3, name: 'Incineración' },
    gestor: { id: 20, name: 'Veolia' },
    carrier_organization: { id: 1, name: 'Transportes Andes' },
    receiving_organization: { id: 20, name: 'Veolia' },
    mode: 'BILATERAL',
    loaded_weight_kg: '520.000',
    declared_unload_kg: '500.000',
    received_weight_kg: '470.000',
    discrepancy_kg: '-30.000',
    discrepancy_percentage: '-6.00',
    tolerance_percent: '3.00',
    ...overrides,
  }
}

export function groupDetail(overrides: Partial<ConciliationGroupDetail> = {}): ConciliationGroupDetail {
  return {
    ...groupComparison(),
    permissions: { can_open: true, can_register_single_party: false },
    ...overrides,
  }
}

export function proposal(overrides: Partial<ConciliationProposal> = {}): ConciliationProposal {
  return {
    uuid: 'p-1',
    sequence: 1,
    quantity_kg: '480.000',
    reason: 'Pesaje de la báscula de salida',
    status: 'PENDING',
    proposed_by: { user: 'Ana P.', organization: { id: 1, name: 'Transportes Andes' } },
    created_at: '2026-11-15T14:00:00Z',
    responded_by: null,
    responded_at: null,
    evidence: [],
    ...overrides,
  }
}

export function conciliationDetail(overrides: Partial<ConciliationDetail> = {}): ConciliationDetail {
  return {
    uuid: 'c-1',
    reference_number: 'CNC-2026-000001',
    status: 'OPEN',
    status_name: 'Abierta',
    mode: 'BILATERAL',
    group: groupComparison(),
    reception: { uuid: 'rec-1', receiving_branch: { id: 9, name: 'Planta Norte' } },
    route: { id: 12, code: 'REC-2026-0007' },
    manifest_unload: { id: 5, number: 'MDE-2026-000004' },
    carrier_organization: { id: 1, name: 'Transportes Andes' },
    receiving_organization: { id: 20, name: 'Veolia' },
    awaiting_organization: { id: 20, name: 'Veolia' },
    proposals: [proposal()],
    agreed_quantity_kg: null,
    agreed_at: null,
    agreed_by: null,
    timeline: [],
    permissions: { can_accept: true, can_counter: true },
    ...overrides,
  }
}

// T025 (contracts §1): filas de la bandeja.
export function toConciliateRow(overrides: Partial<ConciliationToConciliateRow> = {}): ConciliationToConciliateRow {
  return { ...groupComparison(), can_open: true, ...overrides }
}

export function listRow(overrides: Partial<ConciliationListRow> = {}): ConciliationListRow {
  return {
    ...groupComparison(),
    uuid: 'c-1',
    reference_number: 'CNC-2026-000001',
    status: 'OPEN',
    status_name: 'Abierta',
    awaiting_organization: { id: 20, name: 'Veolia' },
    last_proposal: { quantity_kg: '480.000', organization: { id: 1, name: 'Transportes Andes' }, created_at: '2026-11-15T14:00:00Z' },
    agreed_quantity_kg: null,
    ...overrides,
  }
}

export function page<T>(data: T[], meta: Partial<ConciliationPage<T>['meta']> = {}): ConciliationPage<T> {
  return { data, meta: { current_page: 1, last_page: 1, per_page: 25, total: data.length, ...meta } }
}
