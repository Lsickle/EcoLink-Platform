// ---- Spec 019: conciliación de pesos de descargue (contracts/api.md §1–§6,
// research R11). Mismo patrón que `geoApi.ts`: archivo propio, `apiFetch`
// compartido (RN-181: cookie de sesión + ciclo CSRF, `FormData` sin
// Content-Type para que el navegador ponga el boundary).
//
// Errores (api-client.ts): 422 con `code` -> `ApiValidationError`
// (`SAME_AS_REJECTED`, `EVIDENCE_REQUIRED`, ...); 409 -> `ConflictError`
// (`CONCILIATION_EXISTS` con `conciliation_uuid`, `CONCILIATION_CHANGED`);
// 403 -> `ForbiddenError`; 404 -> `NotFoundError` (FR-016: idéntico al de un
// id inexistente). `conciliationRejectionOf()` normaliza 409/422 con código.
import { ApiValidationError, ConflictError, apiFetch } from '../../lib/api-client'
import type {
  ConciliationDetail,
  ConciliationFilterOptions,
  ConciliationGroupDetail,
  ConciliationGroupLookup,
  ConciliationListRow,
  ConciliationMutationResult,
  ConciliationPage,
  ConciliationRejection,
  ConciliationTab,
  ConciliationToConciliateRow,
  ConciliationWarning,
} from './conciliationTypes'

const BASE = '/api/admin/conciliations'

function query(params: Record<string, number | string | null | undefined>): string {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') search.set(key, String(value))
  }
  const qs = search.toString()
  return qs ? `?${qs}` : ''
}

function proposalFormData(fields: Record<string, string>, evidence: File[] = []): FormData {
  const formData = new FormData()
  for (const [key, value] of Object.entries(fields)) formData.append(key, value)
  for (const file of evidence) formData.append('evidence[]', file)
  return formData
}

// §3 y §6: `warnings` puede venir junto a `data` o dentro de ella; se acepta
// cualquiera de las dos (el contrato no lo fija).
function mutationResult(body: { data: ConciliationDetail & { warnings?: ConciliationWarning[] }; warnings?: ConciliationWarning[] }): ConciliationMutationResult {
  const { warnings: inner, ...conciliation } = body.data
  return { conciliation: conciliation as ConciliationDetail, warnings: body.warnings ?? inner ?? [] }
}

export type ListConciliationsParams = {
  tab: ConciliationTab
  counterpartOrganizationId?: number
  receivingBranchId?: number
  /** Fecha `YYYY-MM-DD`. */
  weighedFrom?: string
  weighedTo?: string
  page?: number
  /** ≤ 50. */
  perPage?: number
}

// §1 (FR-020): `to_conciliate` trae un grupo por fila; las demás, una conciliación.
export function listConciliations(params: ListConciliationsParams & { tab: 'to_conciliate' }): Promise<ConciliationPage<ConciliationToConciliateRow>>
export function listConciliations(params: ListConciliationsParams): Promise<ConciliationPage<ConciliationListRow>>
export async function listConciliations(
  params: ListConciliationsParams
): Promise<ConciliationPage<ConciliationToConciliateRow> | ConciliationPage<ConciliationListRow>> {
  return apiFetch(
    `${BASE}${query({
      tab: params.tab,
      counterpart_organization_id: params.counterpartOrganizationId,
      receiving_branch_id: params.receivingBranchId,
      weighed_from: params.weighedFrom,
      weighed_to: params.weighedTo,
      page: params.page,
      per_page: params.perPage,
    })}`
  )
}

// §1b (T025b): opciones de los filtros de la bandeja (otra organización y
// sede de descargue), derivadas solo de lo visible para el actor.
export async function getConciliationFilters(): Promise<ConciliationFilterOptions> {
  const body = await apiFetch<{ data: ConciliationFilterOptions }>(`${BASE}/filters`)
  return body.data
}

// §2 (US1): comparativo del grupo para abrir. Si ya existe una conciliación,
// el backend responde 200 con `conciliation_uuid` y el frontend redirige.
export async function getConciliationGroup(groupId: number | string): Promise<ConciliationGroupLookup> {
  const body = await apiFetch<Record<string, unknown>>(`${BASE}/groups/${encodeURIComponent(String(groupId))}`)
  const payload = (body?.data ?? body) as Record<string, unknown>
  if (typeof payload.conciliation_uuid === 'string') {
    return { kind: 'existing', conciliationUuid: payload.conciliation_uuid }
  }
  return { kind: 'group', group: payload as unknown as ConciliationGroupDetail }
}

// §3 (FR-005, FR-011): abre la bilateral o registra la de una sola parte (el
// modo lo decide el servidor, R3). `evidence`: 0–5 archivos; en una sola
// parte, 1–5 (`EVIDENCE_REQUIRED`).
export async function openConciliation(params: {
  groupId: number
  quantityKg: number | string
  reason: string
  evidence?: File[]
}): Promise<ConciliationMutationResult> {
  const body = await apiFetch<Parameters<typeof mutationResult>[0]>(BASE, {
    method: 'POST',
    body: proposalFormData(
      { unload_reception_group_id: String(params.groupId), quantity_kg: String(params.quantityKg), reason: params.reason },
      params.evidence
    ),
  })
  return mutationResult(body)
}

// §4 (FR-021, US4).
export async function getConciliation(uuid: string): Promise<ConciliationDetail> {
  const body = await apiFetch<{ data: ConciliationDetail }>(`${BASE}/${encodeURIComponent(uuid)}`)
  return body.data
}

// §5 (FR-006, FR-008): acepta la propuesta pendiente. 409
// `CONCILIATION_CHANGED` si ya no es la pendiente.
export async function acceptConciliation(uuid: string, params: { proposalUuid: string }): Promise<ConciliationDetail> {
  const body = await apiFetch<{ data: ConciliationDetail }>(`${BASE}/${encodeURIComponent(uuid)}/accept`, {
    method: 'POST',
    body: JSON.stringify({ proposal_uuid: params.proposalUuid }),
  })
  return body.data
}

// §6 (FR-007): rechaza la pendiente y contrapropone. 422 `SAME_AS_REJECTED`.
export async function counterConciliation(
  uuid: string,
  params: { proposalUuid: string; quantityKg: number | string; reason: string; evidence?: File[] }
): Promise<ConciliationMutationResult> {
  const body = await apiFetch<Parameters<typeof mutationResult>[0]>(`${BASE}/${encodeURIComponent(uuid)}/counter`, {
    method: 'POST',
    body: proposalFormData(
      { proposal_uuid: params.proposalUuid, quantity_kg: String(params.quantityKg), reason: params.reason },
      params.evidence
    ),
  })
  return mutationResult(body)
}

// 409/422 con `code` -> forma única para las pantallas (T019/T020). `null` si
// no es un rechazo con código.
export function conciliationRejectionOf(error: unknown): ConciliationRejection | null {
  if (error instanceof ApiValidationError) {
    if (typeof error.body?.code !== 'string') return null
    return { status: 422, code: error.body.code, message: Object.values(error.errors)[0]?.[0] ?? error.message }
  }
  if (error instanceof ConflictError) {
    const code = error.code
    if (!code) return null
    const uuid = error.body?.conciliation_uuid
    return {
      status: 409,
      code,
      message: error.message,
      ...(typeof uuid === 'string' ? { conciliation_uuid: uuid } : {}),
    }
  }
  return null
}
