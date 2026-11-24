import type {
  PlantUnloadReception,
  RouteManifestUnload,
  UnloadReception,
  UnloadReceptionGroup,
} from 'app/features/admin/api'

// Spec 015 (T031–T035): formas reales de `UnloadReceptionResource` y
// `ManifestUnloadPresenter` (backend), para los tests de la web.

export function carrierGroup(overrides: Partial<UnloadReceptionGroup> = {}): UnloadReceptionGroup {
  return {
    id: 11,
    treatment: { id: 3, name: 'Incineración' },
    gestor: { id: 7, name: 'Veolia' },
    waste_count: 12,
    generator_count: 7,
    loaded_weight_kg: '340.000',
    missing_weight_count: 0,
    items_without_weight: [],
    declared_unload_kg: null,
    partial_reason: null,
    remaining_kg: '0.000',
    remainder_kg: '0.000',
    estimated_split: null,
    pending_unload: false,
    received_weight_kg: null,
    discrepancy_kg: null,
    discrepancy_percentage: null,
    tolerance_percent: null,
    requires_conciliation: false,
    ...overrides,
  }
}

export function carrierReception(overrides: Partial<UnloadReception> = {}): UnloadReception {
  return {
    id: 5,
    uuid: 'rec-uuid-5',
    status: 'OPEN',
    mode: 'PLATFORM',
    version: 1,
    requires_conciliation: false,
    received_weight_declared_by: 'PLANT',
    plant: { id: 27, name: 'Planta Mosquera P1' },
    receiving_organization: { id: 7, name: 'Veolia' },
    declared_at: null,
    weighed_at: null,
    closed_at: null,
    groups: [carrierGroup()],
    still_on_board: [],
    receipts: [],
    manifest_unload: null,
    permissions: { can_declare: true, can_weigh: false, can_upload_receipt: false, can_close: false },
    ...overrides,
  }
}

export function plantReception(overrides: Partial<PlantUnloadReception> = {}): PlantUnloadReception {
  return {
    id: 5,
    uuid: 'rec-uuid-5',
    status: 'DECLARED',
    mode: 'PLATFORM',
    version: 2,
    requires_conciliation: false,
    received_weight_declared_by: 'PLANT',
    plant: { id: 27, name: 'Planta Mosquera P1' },
    receiving_organization: { id: 7, name: 'Veolia' },
    route: { route_code: 'REC-2026-0007', carrier_name: 'Transportes Andes', vehicle_plate: 'ABC123', driver_name: 'Juan Pérez' },
    arrived_at: '2026-11-14T15:00:00Z',
    declared_at: '2026-11-14T15:10:00Z',
    weighed_at: null,
    closed_at: null,
    groups: [
      {
        id: 11,
        treatment: { id: 3, name: 'Incineración' },
        gestor: { id: 7, name: 'Veolia' },
        waste_count: 12,
        generator_count: 7,
        loaded_weight_kg: '340.000',
        missing_weight_count: 0,
        declared_unload_kg: '340.000',
        partial_reason: null,
        received_weight_kg: null,
        discrepancy_kg: null,
        discrepancy_percentage: null,
        tolerance_percent: null,
        requires_conciliation: false,
      },
    ],
    manifest_unload: null,
    permissions: { can_weigh: true, can_reweigh: false },
    ...overrides,
  }
}

export function routeManifest(overrides: Partial<RouteManifestUnload> = {}): RouteManifestUnload {
  return {
    id: 3,
    manifest_number: 'MDE-2026-000001',
    status: { code: 'GENERATED', name: 'Generado' },
    version: 1,
    content_hash: 'a'.repeat(64),
    document_hash: null,
    content: {
      manifest_number: 'MDE-2026-000001',
      plant: { name: 'Planta Mosquera P1', address: 'Calle 1 # 2-3' },
      receiving_organization: { legal_name: 'Veolia S.A.', tax_id: '900123456' },
      carrier: { legal_name: 'Transportes Andes', tax_id: '800111222' },
      vehicle: { plate_number: 'ABC123' },
      driver: { full_name: 'Juan Pérez', document_type: 'CC', document_number: '1010' },
      route: { route_code: 'REC-2026-0007' },
      receiver_is_carrier: false,
      arrived_at: '2026-11-14T15:00:00Z',
      weighed_at: '2026-11-14T15:30:00Z',
      requires_conciliation: true,
      groups: [
        {
          treatment: { name: 'Incineración' },
          gestor: { legal_name: 'Veolia S.A.' },
          waste_count: 12,
          generator_count: 7,
          missing_weight_count: 0,
          loaded_weight_kg: '340.000',
          declared_unload_kg: '340.000',
          partial_reason: null,
          received_weight_kg: '350.000',
          discrepancy_kg: '10.000',
          discrepancy_percentage: '2.94',
          tolerance_percent: '2.00',
          requires_conciliation: true,
        },
      ],
      timezone: 'America/Bogota',
    },
    signed_at: null,
    retention_until: null,
    has_pdf: false,
    void: null,
    replaced_by: null,
    replaces: null,
    signatures: [],
    permissions: { can_sign_receiver: true, can_sign_carrier: false },
    ...overrides,
  }
}
