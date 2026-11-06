import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { downloadWasteBulkImportTemplate } from './api'

// Respuesta mínima de `fetch` (el `Response` de Node no acepta el `Blob` de jsdom).
function fakeResponse(status: number, body: unknown = null) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    blob: () => Promise.resolve(new Blob(['xlsx'])),
  }
}

// Carga Masiva de Residuos con plantilla Excel (specs/003, US4, FR-019):
// GET /api/admin/wastes/bulk-import/template?on_behalf_of_organization_id=
describe('downloadWasteBulkImportTemplate', () => {
  const fetchMock = vi.fn()
  let clickSpy: ReturnType<typeof vi.spyOn>
  let downloadedAs: string[]

  beforeEach(() => {
    downloadedAs = []
    fetchMock.mockResolvedValue(fakeResponse(200))
    vi.stubGlobal('fetch', fetchMock)
    URL.createObjectURL = vi.fn().mockReturnValue('blob:mock-url')
    URL.revokeObjectURL = vi.fn()
    clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      downloadedAs.push(this.download)
    })
  })

  afterEach(() => {
    clickSpy?.mockRestore()
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  test('pide la plantilla con la organización indicada y la guarda como .xlsx', async () => {
    await downloadWasteBulkImportTemplate({ onBehalfOfOrganizationId: 42 })

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    const parsed = new URL(String(url))
    expect(parsed.pathname).toBe('/api/admin/wastes/bulk-import/template')
    expect(parsed.searchParams.get('on_behalf_of_organization_id')).toBe('42')
    expect(init).toMatchObject({ credentials: 'include' })
    expect(downloadedAs).toEqual(['plantilla-carga-masiva-residuos.xlsx'])
  })

  test('sin organización indicada no manda el parámetro (propio tenant)', async () => {
    await downloadWasteBulkImportTemplate()

    const parsed = new URL(String(fetchMock.mock.calls[0][0]))
    expect(parsed.pathname).toBe('/api/admin/wastes/bulk-import/template')
    expect(parsed.searchParams.has('on_behalf_of_organization_id')).toBe(false)
  })

  test('si el backend rechaza, propaga su mensaje y no descarga nada', async () => {
    fetchMock.mockResolvedValue(fakeResponse(403, { message: 'No tienes una relación activa con este Generador.' }))

    await expect(downloadWasteBulkImportTemplate({ onBehalfOfOrganizationId: 7 })).rejects.toThrow(
      'No tienes una relación activa con este Generador.'
    )
    expect(downloadedAs).toEqual([])
  })
})

// Spec 008 (contracts/api.md): acciones del Subgestor sobre la evaluación,
// bajo `/api/admin/treatment-approvals/{id}/intermediary/*`. La ruta
// `approve-final` se eliminó.
describe('acciones del Subgestor sobre una evaluación de tratamiento (spec 008)', () => {
  const fetchMock = vi.fn()

  beforeEach(() => {
    fetchMock.mockResolvedValue(fakeResponse(200, { treatment_approval: {} }))
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
  })

  function lastCall() {
    const [url, init] = fetchMock.mock.calls[fetchMock.mock.calls.length - 1]
    return { path: new URL(String(url)).pathname, init: init as RequestInit }
  }

  test.each([
    ['approveTreatmentApprovalIntermediaryTechnical', 'approve-technical'],
    ['quoteTreatmentApprovalIntermediary', 'quote'],
    ['negotiateTreatmentApprovalIntermediary', 'negotiate'],
    ['approveTreatmentApprovalIntermediaryCommercial', 'approve-commercial'],
    ['cancelTreatmentApprovalIntermediary', 'cancel'],
  ] as const)('%s hace POST a …/intermediary/%s', async (fn, route) => {
    const api = await import('./api')
    await (api[fn] as (id: number) => Promise<unknown>)(5)

    const { path, init } = lastCall()
    expect(path).toBe(`/api/admin/treatment-approvals/5/intermediary/${route}`)
    expect(init.method).toBe('POST')
  })

  test.each([
    ['rejectTreatmentApprovalIntermediaryTechnical', 'reject-technical'],
    ['rejectTreatmentApprovalIntermediaryCommercial', 'reject-commercial'],
  ] as const)('%s envía el motivo como `notes`', async (fn, route) => {
    const api = await import('./api')
    await (api[fn] as (id: number, payload: { notes: string }) => Promise<unknown>)(5, { notes: 'Motivo' })

    const { path, init } = lastCall()
    expect(path).toBe(`/api/admin/treatment-approvals/5/intermediary/${route}`)
    expect(JSON.parse(String(init.body))).toEqual({ notes: 'Motivo' })
  })

  test('ya no existe el cliente de la aprobación final', async () => {
    const api = await import('./api')
    expect('approveTreatmentApprovalFinal' in api).toBe(false)
  })
})
