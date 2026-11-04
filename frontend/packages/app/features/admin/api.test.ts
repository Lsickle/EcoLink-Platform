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
