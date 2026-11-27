// Spec 025 (T012/T013/T019): datos de prueba con la forma de contracts/api.md §1, §2 y §4.
import type {
  TreatmentExecutionDetail,
  TreatmentExecutionRow,
  TreatmentPage,
  TreatmentPendingLine,
} from 'app/features/admin/treatmentExecutionsTypes'

export function pendingLine(overrides: Partial<TreatmentPendingLine> = {}): TreatmentPendingLine {
  return {
    line_id: 11,
    gestor_organization_id: 20,
    generator: { id: 10, name: 'Generador Andes' },
    service_request: { id: 42, uuid: 'sr-42', code: 'SOL-2026-0042' },
    waste: { id: 5, name: 'Aceite usado', code: 'RES-0005' },
    treatment: { id: 7, name: 'Incineración' },
    branch: { id: 4, name: 'Planta Mosquera' },
    receiving_branch: { id: 4, name: 'Planta Mosquera' },
    eligible_branches: [
      { id: 4, name: 'Planta Mosquera' },
      { id: 5, name: 'Planta Funza' },
    ],
    received_at: '2026-11-20T15:00:00Z',
    distributed_kg: '1200.000',
    treated_kg: '200.000',
    committed_kg: '0.000',
    closed_kg: '0.000',
    balance_kg: '1000.000',
    available_kg: '1000.000',
    ...overrides,
  }
}

export function page<Row>(rows: Row[], meta: Partial<TreatmentPage<Row>['meta']> = {}): TreatmentPage<Row> {
  return { data: rows, meta: { current_page: 1, last_page: 1, per_page: 25, total: rows.length, ...meta } }
}

export const GESTOR_OPTIONS = [
  { id: 20, name: 'Veolia' },
  { id: 21, name: 'Ecoeficiencia' },
]

export const FILTER_OPTIONS = {
  branches: [
    { id: 4, name: 'Planta Mosquera' },
    { id: 5, name: 'Planta Funza' },
  ],
  treatments: [
    { id: 7, name: 'Incineración' },
    { id: 8, name: 'Coprocesamiento' },
  ],
  generators: [
    { id: 10, name: 'Generador Andes' },
    { id: 12, name: 'Generador Caribe' },
  ],
}

export function executionRow(overrides: Partial<TreatmentExecutionRow> = {}): TreatmentExecutionRow {
  return {
    uuid: 'trt-1',
    code: 'TRT-2026-000001',
    gestor_organization_id: 20,
    status: { code: 'IN_PROGRESS', name: 'En proceso' },
    branch: { id: 4, name: 'Planta Mosquera' },
    treatment: { id: 7, name: 'Incineración' },
    started_on: '2026-11-21',
    finished_on: null,
    total_kg: '1800.000',
    inputs_count: 2,
    ...overrides,
  }
}

export function executionDetail(overrides: Partial<TreatmentExecutionDetail> = {}): TreatmentExecutionDetail {
  return {
    uuid: 'trt-1',
    code: 'TRT-2026-000001',
    status: { code: 'IN_PROGRESS', name: 'En proceso' },
    branch: { id: 4, name: 'Planta Mosquera' },
    treatment: { id: 7, name: 'Incineración', method: 'Incineración controlada', requires_evidence: false },
    started_on: '2026-11-21',
    finished_on: null,
    method_applied: 'Incineración controlada',
    observations: null,
    responsible: { name: 'Ana Ruiz' },
    cancellation_reason: null,
    inputs: [
      {
        line_id: 11,
        generator: { id: 10, name: 'Generador Andes' },
        service_request: { id: 42, code: 'SOL-2026-0042' },
        waste: { id: 5, name: 'Aceite usado', code: 'RES-0005' },
        received_at: '2026-11-20T15:00:00Z',
        distributed_kg: '1000.000',
        balance_kg: '1000.000',
        quantity_kg: '800.000',
      },
      {
        line_id: 12,
        generator: { id: 12, name: 'Generador Caribe' },
        service_request: { id: 43, code: 'SOL-2026-0043' },
        waste: { id: 6, name: 'Trapos contaminados', code: 'RES-0006' },
        received_at: '2026-11-21T15:00:00Z',
        distributed_kg: '30.000',
        balance_kg: '30.000',
        quantity_kg: null,
      },
    ],
    outputs: [],
    evidences: [],
    requires_evidence: false,
    history: [
      { to_status: 'PENDING', to_status_name: 'Pendiente', at: '2026-11-21T13:00:00Z', user: { name: 'Ana Ruiz' }, comment: null },
      { to_status: 'IN_PROGRESS', to_status_name: 'En proceso', at: '2026-11-21T14:00:00Z', user: { name: 'Ana Ruiz' }, comment: null },
    ],
    version: 2,
    total_kg: '800.000',
    permissions: { manage: true, finalize: true, cancel: true },
    measurement_units: [
      { id: 1, symbol: 'KG', name: 'Kilogramo' },
      { id: 2, symbol: 'L', name: 'Litro' },
    ],
    ...overrides,
  }
}
