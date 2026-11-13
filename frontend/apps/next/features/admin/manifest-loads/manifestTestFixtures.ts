// Spec 013: datos de prueba con la forma real del presenter
// (`ManifestLoadPresenter::for()`, contracts/api.md). Solo para tests.
import type { ManifestLoadDetail, ManifestLoadSignature, ManifestLoadSnapshot } from 'app/features/admin/api'

export function snapshot(overrides: Partial<ManifestLoadSnapshot> = {}): ManifestLoadSnapshot {
  return {
    template_version: 'v1',
    manifest_number: 'MAN-2026-000123',
    generator: { legal_name: 'Clínica Norte', tax_id: '900123456' },
    branch: { name: 'Sede Calle 80', address: 'Cl 80 # 20-10', municipality: 'Bogotá', address_line: 'Cl 80 # 20-10, Bogotá' },
    carrier: { legal_name: 'Subgestor S', tax_id: '901000111' },
    vehicle: { plate_number: 'TSX123' },
    driver: { full_name: 'Pedro Gómez', document_type: 'CC', document_number: '1012345' },
    destination_plant: { name: 'Planta Mosquera', address: 'Km 3 vía Mosquera' },
    plant_masked: false,
    lines: [
      {
        line_number: 1,
        waste: { name: 'Biosanitarios', code: 'A4020' },
        classification: { stream: 'Y1', hazard: ['Infeccioso'] },
        quantity: '120.000',
        unit: 'KG',
        actual_weight_kg: '120.000',
        actual_volume_m3: null,
      },
    ],
    collected_at: '2026-11-12T15:20:00Z',
    timezone: 'America/Bogota',
    ...overrides,
  }
}

export function signature(overrides: Partial<ManifestLoadSignature> = {}): ManifestLoadSignature {
  return {
    role: 'GENERATOR_REPRESENTATIVE',
    signer_name: 'Ana Ruiz',
    signer_document_type: 'CC',
    signer_document_number: '52123456',
    is_registered_contact: false,
    signed_at: '2026-11-12T15:24:10Z',
    capture_mode: 'ON_SITE',
    recorded_by: { id: 12, name: 'Logística S' },
    ...overrides,
  }
}

export const CONTENT_HASH = 'c'.repeat(64)
export const DOCUMENT_HASH = '3f9a1b2c4d5e6f708192a3b4c5d6e7f8091a2b3c4d5e6f708192a3b4c5d6e7f8'

/** Manifiesto recién generado, a la espera del encargado (vista del transportador). */
export function manifestDetail(overrides: Partial<ManifestLoadDetail> = {}): ManifestLoadDetail {
  const preview = snapshot()
  return {
    id: 77,
    manifest_number: 'MAN-2026-000123',
    version: 1,
    status: { code: 'GENERATED', name: 'Generado' },
    flow: { plant_masked: false },
    transport_schedule: { id: 3301, schedule_number: 'PRG-31-XYZ' },
    transport_route_stop_id: 901,
    generator: { id: 77, legal_name: 'Clínica Norte', tax_id: '900123456' },
    branch: { id: 140, name: 'Sede Calle 80', address: 'Cl 80 # 20-10', municipality: 'Bogotá' },
    carrier: { id: 31, legal_name: 'Subgestor S', tax_id: '901000111' },
    vehicle: { plate_number: 'TSX123' },
    driver: { full_name: 'Pedro Gómez', document_type: 'CC', document_number: '1012345' },
    destination_plant: { name: 'Planta Mosquera', address: 'Km 3 vía Mosquera' },
    arrived_at: null,
    collected_at: '2026-11-12T15:20:00Z',
    load_date: '2026-11-12',
    items: preview.lines,
    signatures: [],
    next_signer: 'GENERATOR_REPRESENTATIVE',
    preview,
    content_hash: CONTENT_HASH,
    document: { document_hash: null, file_sha256: null, file_size_bytes: null, template_version: 'v1', pdf_available: false },
    retention: { until: null, expired: false },
    void: null,
    replaced_by: null,
    replaces: null,
    deliveries: [],
    signer_defaults: null,
    signing_mode: 'ON_SITE',
    permissions: { can_sign: true, signable_roles: ['GENERATOR_REPRESENTATIVE', 'DRIVER'], can_resend: false, can_download: false },
    ...overrides,
  }
}

/** Manifiesto con las dos firmas y el PDF guardado. */
export function signedManifest(overrides: Partial<ManifestLoadDetail> = {}): ManifestLoadDetail {
  return manifestDetail({
    version: 3,
    status: { code: 'SIGNED', name: 'Firmado' },
    signatures: [signature(), signature({ role: 'DRIVER', signer_name: 'Pedro Gómez', signer_document_number: '1012345', is_registered_contact: true, signed_at: '2026-11-12T15:25:02Z' })],
    next_signer: null,
    preview: null,
    document: { document_hash: DOCUMENT_HASH, file_sha256: 'b71c'.repeat(16), file_size_bytes: 184233, template_version: 'v1', pdf_available: true },
    retention: { until: '2031-11-12', expired: false },
    permissions: { can_sign: false, signable_roles: ['GENERATOR_REPRESENTATIVE', 'DRIVER'], can_resend: true, can_download: true },
    ...overrides,
  })
}
