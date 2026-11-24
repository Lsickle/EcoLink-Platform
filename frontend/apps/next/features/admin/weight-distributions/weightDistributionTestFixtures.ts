import type {
  WeightDistributionDetail,
  WeightDistributionInboxPage,
  WeightDistributionInboxRow,
} from 'app/features/admin/weightDistributionTypes'

// Spec 020: detalle de distribución para los tests de pantalla (contracts §2).
//   grupo 10 Incineración · Veolia (base 500): Aceite usado (10:55), Trapos (10:56)
//   grupo 20 Celda de seguridad · Ecoserv (base 100): Lodos (20:70)
// Celdas con carga: 10:55:31, 10:56:31, 10:55:32, 20:70:32 (todo cuadra).
export function weightDistributionDetail(overrides: Partial<WeightDistributionDetail> = {}): WeightDistributionDetail {
  return {
    uuid: 'wd-1',
    mode: 'SUBGESTOR',
    status: { code: 'DRAFT', name: 'Borrador' },
    version: 3,
    structure_hash: 'h',
    reception: {
      uuid: 'r-1',
      weighed_at: '2026-11-15T14:00:00Z',
      route_code: 'REC-2026-0007',
      receiving_organization: { id: 1, name: 'Planta Norte' },
    },
    groups: [
      {
        id: 10,
        treatment: { id: 1, name: 'Incineración' },
        gestor: { id: 2, name: 'Veolia' },
        base_kg: '500.000',
        base_source: 'SCALE',
        conciliation_uuid: null,
        sum_kg: '500.000',
        difference_kg: '0.000',
      },
      {
        id: 20,
        treatment: { id: 3, name: 'Celda de seguridad' },
        gestor: { id: 4, name: 'Ecoserv' },
        base_kg: '100.000',
        base_source: 'AGREED',
        conciliation_uuid: 'c-1',
        sum_kg: '100.000',
        difference_kg: '0.000',
      },
    ],
    columns: [
      { key: '10:55', group_id: 10, waste: { id: 55, name: 'Aceite usado' } },
      { key: '10:56', group_id: 10, waste: { id: 56, name: 'Trapos' } },
      { key: '20:70', group_id: 20, waste: { id: 70, name: 'Lodos' } },
    ],
    rows: [
      { key: '7:31', generator: { id: 7, name: 'Generador A' }, branch: { id: 31, name: 'Sede Norte' } },
      { key: '8:32', generator: { id: 8, name: 'Generador B' }, branch: { id: 32, name: 'Sede Sur' } },
    ],
    cells: {
      '10:55:31': { quantity_kg: '300.000', suggested_kg: '300.000', loaded_kg: '290.000', line_count: 1 },
      '10:56:31': { quantity_kg: '100.000', suggested_kg: '100.000', loaded_kg: '95.000', line_count: 1 },
      '10:55:32': { quantity_kg: '100.000', suggested_kg: '100.000', loaded_kg: '100.000', line_count: 2 },
      '20:70:32': { quantity_kg: '100.000', suggested_kg: '100.000', loaded_kg: '98.000', line_count: 1 },
    },
    confirmed_at: null,
    confirmed_by: null,
    timeline: [],
    permissions: { manage: true },
    ...overrides,
  }
}

export function confirmedWeightDistribution(overrides: Partial<WeightDistributionDetail> = {}): WeightDistributionDetail {
  return weightDistributionDetail({
    version: 4,
    status: { code: 'CONFIRMED', name: 'Confirmada' },
    confirmed_at: '2026-11-15T17:00:00Z',
    confirmed_by: { name: 'Ana P.' },
    ...overrides,
  })
}

// T056 (contracts §4b, FR-025): anulada, con la que la reemplazó.
export function annulledWeightDistribution(overrides: Partial<WeightDistributionDetail> = {}): WeightDistributionDetail {
  return confirmedWeightDistribution({
    version: 5,
    status: { code: 'ANNULLED', name: 'Anulada' },
    annulled_at: '2026-11-16T15:30:00Z',
    annulled_by: { name: 'Luis R.' },
    annulment_reason: 'Se digitó mal la sede del Generador B.',
    replaced_by_uuid: 'wd-2',
    annulled_predecessors: [],
    permissions: { manage: true, annul: true },
    ...overrides,
  })
}

// T044 (contracts §1): fila de la bandeja.
export function inboxRow(overrides: Partial<WeightDistributionInboxRow> = {}): WeightDistributionInboxRow {
  return {
    uuid: 'wd-1',
    reception: {
      uuid: 'r-1',
      weighed_at: '2026-11-15T14:00:00Z',
      route_code: 'REC-2026-0007',
      receiving_organization: { id: 1, name: 'Planta Norte' },
      mode: 'PLATFORM',
    },
    mode: 'SUBGESTOR',
    status: { code: 'DRAFT', name: 'Borrador' },
    group_count: 2,
    generator_count: 5,
    total_base_kg: '1234.500',
    draft_saved_at: null,
    confirmed_at: null,
    can_manage: true,
    ...overrides,
  }
}

export function inboxPage(
  data: WeightDistributionInboxRow[],
  meta: Partial<WeightDistributionInboxPage['meta']> = {}
): WeightDistributionInboxPage {
  return {
    data,
    meta: {
      current_page: 1,
      last_page: 1,
      per_page: 25,
      total: data.length,
      counts: { pending: 3, draft: 1, confirmed: 12, awaiting_conciliation: 2 },
      ...meta,
    },
  }
}
