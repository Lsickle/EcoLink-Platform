// Spec 021 (T020/T021/T029/T030): datos de prueba con la forma de
// contracts/api.md §1 y §2.
import type {
  CertificateDetail,
  CertificateInboxPage,
  CertificateItem,
  CertificateLotNeed,
  CertificatePermissions,
  CertificateRow,
  CertificateTreatmentSummary,
  ThirdPartyCertificate,
  ThirdPartyInboxRow,
} from 'app/features/admin/certificateTypes'

export const NO_PERMISSIONS: CertificatePermissions = {
  edit: false,
  sign: false,
  enable: false,
  retain: false,
  request_correction: false,
  answer_correction: false,
  revoke: false,
  download: false,
}

// Spec 025 (T016, contracts §10): resumen de los tratamientos finalizados de un ítem.
export function treatmentSummary(overrides: Partial<CertificateTreatmentSummary> = {}): CertificateTreatmentSummary {
  return {
    treated_from: '2026-11-21',
    treated_until: '2026-11-24',
    methods: ['Incineración controlada'],
    executions: [
      { uuid: 'trt-1', code: 'TRT-2026-000001' },
      { uuid: 'trt-2', code: 'TRT-2026-000002' },
    ],
    balance_kg: '0.000',
    is_treated: true,
    ...overrides,
  }
}

// Spec 028 (contracts §3): lote de origen de un ítem (el agrupado del ejemplo de referencia).
export function lotNeed(overrides: Partial<CertificateLotNeed> = {}): CertificateLotNeed {
  return {
    lot_uuid: 'lot-g1',
    kind: 'GROUPED',
    name: 'Agrupado Incineración · MDE-2026-000001',
    needed_kg: '700.000',
    available_kg: '500.000',
    missing_kg: '200.000',
    ...overrides,
  }
}

export function certificateItem(overrides: Partial<CertificateItem> = {}): CertificateItem {
  return {
    id: 1,
    waste: { id: 5, name: 'Aceite usado', streams: 'Y8', hazard: 'Tóxico' },
    quantity_kg: '120.500',
    treatment: { id: 3, name: 'Incineración' },
    disposal_method: 'Incineración controlada',
    first_received_on: '2026-11-20',
    treated_from: null,
    treated_until: null,
    sources: [{ reception_uuid: 'rec-1', route_code: 'REC-2026-0007', quantity_kg: '120.500' }],
    ...overrides,
  }
}

export function certificateDetail(overrides: Partial<CertificateDetail> = {}): CertificateDetail {
  return {
    uuid: 'cer-1',
    certificate_code: null,
    status: { code: 'DRAFT', name: 'Borrador' },
    delivery_status: null,
    is_expired: false,
    version: 2,
    version_number: 1,
    service_request: { uuid: 'sr-1', code: 'SOL-2026-0042' },
    generator: { id: 10, name: 'Generador Andes' },
    branch: { id: 11, name: 'Sede Norte' },
    gestor: { id: 20, name: 'Veolia' },
    subgestor: null,
    items: [
      certificateItem(),
      certificateItem({
        id: 2,
        waste: { id: 6, name: 'Trapos contaminados', streams: 'Y9, A4060', hazard: 'Inflamable' },
        quantity_kg: '30.000',
        first_received_on: '2026-11-21',
      }),
    ],
    issued_at: null,
    expires_at: null,
    signer: null,
    replaces: null,
    replaced_by: null,
    timeline: [
      { type: 'DRAFT_CREATED', at: '2026-11-22T14:00:00Z', user: null, organization: { name: 'Veolia' }, detail: {} },
    ],
    permissions: { ...NO_PERMISSIONS, edit: true, sign: true },
    ...overrides,
  }
}

export function issuedCertificate(overrides: Partial<CertificateDetail> = {}): CertificateDetail {
  return certificateDetail({
    certificate_code: 'CER-2026-000001',
    status: { code: 'ISSUED', name: 'Emitido' },
    delivery_status: 'AVAILABLE',
    version: 4,
    items: [
      certificateItem({ treated_from: '2026-11-21', treated_until: '2026-11-22' }),
      certificateItem({
        id: 2,
        waste: { id: 6, name: 'Trapos contaminados', streams: 'Y9, A4060', hazard: 'Inflamable' },
        quantity_kg: '30.000',
        first_received_on: '2026-11-21',
        treated_from: '2026-11-21',
        treated_until: '2026-11-21',
      }),
    ],
    issued_at: '2026-11-23T15:30:00Z',
    expires_at: '2031-11-23',
    signer: { name: 'Ana Ruiz', document_type: 'CC', document_number: '52123456', signed_at: '2026-11-23T15:30:00Z' },
    timeline: [
      { type: 'DRAFT_CREATED', at: '2026-11-22T14:00:00Z', user: null, organization: { name: 'Veolia' }, detail: {} },
      { type: 'ISSUED', at: '2026-11-23T15:30:00Z', user: { name: 'Ana Ruiz' }, organization: { name: 'Veolia' }, detail: {} },
    ],
    permissions: { ...NO_PERMISSIONS, download: true },
    ...overrides,
  })
}

export function certificateRow(overrides: Partial<CertificateRow> = {}): CertificateRow {
  return {
    uuid: 'cer-1',
    certificate_code: 'CER-2026-000001',
    status: { code: 'ISSUED', name: 'Emitido' },
    delivery_status: 'AVAILABLE',
    is_expired: false,
    version_number: 1,
    service_request: { id: 42, uuid: 'sr-1', code: 'SOL-2026-0042' },
    generator: { id: 10, name: 'Generador Andes' },
    branch: { id: 11, name: 'Sede Norte' },
    gestor: { id: 20, name: 'Veolia' },
    subgestor: null,
    waste_count: 2,
    total_kg: '150.500',
    issued_at: '2026-11-23T15:30:00Z',
    expires_at: '2031-11-23',
    perspective: 'GESTOR',
    ...overrides,
  }
}

// T040 (§1 `third_party` y §8).
export function thirdPartyRow(overrides: Partial<ThirdPartyInboxRow> = {}): ThirdPartyInboxRow {
  return {
    service_request: { id: 42, uuid: 'sr-1', code: 'SOL-2026-0042' },
    generator: { id: 10, name: 'Generador Andes' },
    branch: { id: 11, name: 'Sede Norte' },
    external_gestors: [{ id: 9, name: 'Gestor Externo SAS', has_current_certificate: false }],
    last_uploaded_at: null,
    can_upload: true,
    ...overrides,
  }
}

export function thirdPartyCertificate(overrides: Partial<ThirdPartyCertificate> = {}): ThirdPartyCertificate {
  return {
    uuid: 'tp-1',
    external_gestor: { id: 9, name: 'Gestor Externo SAS' },
    external_certificate_number: 'EXT-77',
    external_issued_on: '2026-11-20',
    external_gestor_name: 'Gestor Externo S.A.S.',
    is_current: true,
    replacement_reason: null,
    uploaded_by: { name: 'Luis Transporte' },
    created_at: '2026-11-21T13:00:00Z',
    permissions: { replace: true, download: true },
    ...overrides,
  }
}

export function certificatePage(
  rows: CertificateRow[],
  counts: CertificateInboxPage['meta']['counts'] = { drafts: 1, issued: 3, correction: 0, revoked: 2 },
  meta: Partial<Omit<CertificateInboxPage['meta'], 'counts'>> = { perspective: 'GESTOR' }
): CertificateInboxPage {
  return {
    data: rows,
    meta: { current_page: 1, last_page: 1, per_page: 50, total: rows.length, counts, perspective: 'GESTOR', ...meta },
  }
}
