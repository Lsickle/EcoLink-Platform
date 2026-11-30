import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { CertificatesInboxScreen } from './CertificatesInboxScreen'
import { certificatePage, certificateRow, thirdPartyRow } from './certificateTestFixtures'

const listMock = vi.fn()
const filtersMock = vi.fn()
const replaceMock = vi.fn()

vi.mock('app/features/admin/certificateApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/certificateApi')>()
  return {
    ...actual,
    listCertificates: (...args: unknown[]) => listMock(...args),
    getCertificateFilters: (...args: unknown[]) => filtersMock(...args),
  }
})

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: replaceMock }) }))

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: { id: 1, permissions: ['certificates.read'] }, isLoading: false }),
}))

// El panel tiene sus propios tests (ThirdPartyCertificatePanel.test.tsx).
vi.mock('./ThirdPartyCertificatePanel', () => ({
  ThirdPartyCertificatePanel: (props: { serviceRequest: { uuid: string; code: string | null }; externalGestors: unknown[]; canUpload: boolean }) => (
    <div data-testid="third-party-panel">{`Panel ${props.serviceRequest.uuid} · ${props.externalGestors.length} gestor(es) · ${props.canUpload ? 'sube' : 'lee'}`}</div>
  ),
}))

// §1: el backend manda en `meta.counts` exactamente las pestañas visibles (la unión), en su orden.
const SUBGESTOR_COUNTS = { to_enable: 4, retained: 1, enabled: 7, correction: 2, revoked: 0 }
const GENERATOR_COUNTS = { available: 5, revoked: 0, third_party: 1 }

const FILTER_OPTIONS = {
  generators: [
    { id: 10, name: 'Generador Andes' },
    { id: 12, name: 'Generador Sur' },
  ],
  branches: [
    { id: 11, name: 'Sede Norte', generator_id: 10 },
    { id: 13, name: 'Planta Sur', generator_id: 12 },
  ],
  wastes: [{ id: 5, name: 'Aceite usado' }],
}

function tabTexts() {
  return screen.getAllByRole('tab').map((tab) => tab.textContent?.trim())
}

async function optionsOf(comboboxName: string) {
  fireEvent.click(screen.getByRole('combobox', { name: comboboxName }))
  const listbox = await screen.findByRole('listbox')
  const names = within(listbox).getAllByRole('option').map((option) => option.textContent)
  fireEvent.keyDown(listbox, { key: 'Escape' })
  return names
}

async function choose(comboboxName: string, optionName: string) {
  fireEvent.click(screen.getByRole('combobox', { name: comboboxName }))
  const listbox = await screen.findByRole('listbox')
  const option = within(listbox).getByRole('option', { name: optionName })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

// Spec 021 (T030 + ajustes de contracts §1/§1b, US2 escenarios 6 y 7, FR-017, FR-018).
describe('CertificatesInboxScreen', () => {
  beforeEach(() => {
    listMock.mockReset()
    filtersMock.mockReset()
    replaceMock.mockReset()
    listMock.mockResolvedValue(certificatePage([certificateRow()]))
    filtersMock.mockResolvedValue(FILTER_OPTIONS)
  })

  test('primera carga sin pestaña; las pestañas salen de meta.counts (gestor) con conteos', async () => {
    render(<CertificatesInboxScreen />)
    await waitFor(() => expect(listMock).toHaveBeenCalledWith({ page: 1 }))
    await waitFor(() => expect(tabTexts()).toEqual(['Borradores1', 'Emitidos3', 'Corrección pedida0', 'Revocados2']))
    expect(screen.getByRole('tab', { name: /^Borradores/ })).toHaveAttribute('aria-selected', 'true')
    expect(listMock).toHaveBeenCalledTimes(1)
  })

  test('Subgestor: sus pestañas (incluye corrección y revocados) por meta.counts', async () => {
    listMock.mockResolvedValue(
      certificatePage([certificateRow({ perspective: 'SUBGESTOR', delivery_status: 'PENDING_ENABLEMENT' })], SUBGESTOR_COUNTS, {
        perspective: 'SUBGESTOR',
        perspectives: ['SUBGESTOR'],
      })
    )
    render(<CertificatesInboxScreen />)
    await waitFor(() => expect(tabTexts()).toEqual(['Por habilitar4', 'Retenidos1', 'Habilitados7', 'Corrección pedida2', 'Revocados0']))
    expect(screen.getByRole('row', { name: /CER-2026-000001/ })).toHaveTextContent('Por habilitar')
  })

  test('varias perspectivas (gestor y Subgestor): la unión de pestañas en el orden de meta.counts', async () => {
    listMock.mockResolvedValue(
      certificatePage(
        [certificateRow()],
        { drafts: 1, issued: 3, correction: 2, revoked: 0, to_enable: 4, retained: 1, enabled: 7 },
        { perspective: 'GESTOR', perspectives: ['GESTOR', 'SUBGESTOR'] }
      )
    )
    render(<CertificatesInboxScreen />)
    await waitFor(() =>
      expect(tabTexts()).toEqual([
        'Borradores1',
        'Emitidos3',
        'Corrección pedida2',
        'Revocados0',
        'Por habilitar4',
        'Retenidos1',
        'Habilitados7',
      ])
    )
    expect(screen.getByRole('tab', { name: /^Borradores/ })).toHaveAttribute('aria-selected', 'true')
    fireEvent.click(screen.getByRole('tab', { name: /^Por habilitar/ }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'to_enable', page: 1 }))
  })

  test('la pestaña de la URL gana, y cambiar de pestaña actualiza `?tab=`', async () => {
    render(<CertificatesInboxScreen initialTab="issued" />)
    await waitFor(() => expect(listMock).toHaveBeenCalledWith({ tab: 'issued', page: 1 }))
    fireEvent.click(await screen.findByRole('tab', { name: /^Revocados/ }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'revoked', page: 1 }))
    expect(replaceMock).toHaveBeenCalledWith('/admin/certificates?tab=revoked', { scroll: false })
  })

  test('pestaña de la URL de otra perspectiva: pasa a la primera de la propia', async () => {
    listMock.mockResolvedValue(certificatePage([certificateRow({ perspective: 'GENERATOR' })], GENERATOR_COUNTS, { perspective: 'GENERATOR' }))
    render(<CertificatesInboxScreen initialTab="drafts" />)
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'available', page: 1 }))
    await waitFor(() => expect(tabTexts()).toEqual(['Disponibles5', 'Revocados0', 'Certificados del tercero1']))
    expect(screen.getByRole('tab', { name: /^Disponibles/ })).toHaveAttribute('aria-selected', 'true')
  })

  test('columnas de la fila (§1): número enlazado, estado, solicitud, generador/sede, gestor, Subgestor, residuos, total, fechas', async () => {
    listMock.mockResolvedValue(
      certificatePage([
        certificateRow({ subgestor: { id: 30, name: 'Subgestor Caribe' } }),
        certificateRow({ uuid: 'cer-2', certificate_code: null, status: { code: 'DRAFT', name: 'Borrador' }, delivery_status: null, issued_at: null, version_number: 2, signed_slots: ['OPERATIONS'] }),
      ])
    )
    render(<CertificatesInboxScreen />)
    const table = await screen.findByRole('table', { name: 'Certificados' })
    expect(within(table).getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual([
      'Número',
      'Estado',
      'Solicitud',
      'Generador / Sede',
      'Gestor',
      'Subgestor',
      'Residuos',
      'Total',
      'Emitido',
      // Spec 029 (§3): sin vigencia; los borradores muestran cuántas firmas tienen.
      'Firmas',
    ])
    const issued = within(table).getByRole('row', { name: /CER-2026-000001/ })
    expect(within(issued).getByRole('link', { name: 'CER-2026-000001' })).toHaveAttribute('href', '/admin/certificates/cer-1')
    expect(issued).toHaveTextContent('Emitido')
    expect(issued).toHaveTextContent('Disponible para el generador')
    expect(issued).not.toHaveTextContent('Vencido')
    expect(issued).toHaveTextContent('SOL-2026-0042')
    expect(issued).toHaveTextContent('Generador Andes')
    expect(issued).toHaveTextContent('Sede Norte')
    expect(issued).toHaveTextContent('Subgestor Caribe')
    expect(issued).toHaveTextContent('150,5 kg')
    expect(issued).not.toHaveTextContent('23/11/2031')
    const draft = within(table).getByRole('row', { name: /Borrador.*Versión 2/ })
    expect(within(draft).getByRole('link', { name: /Borrador/ })).toHaveAttribute('href', '/admin/certificates/cer-2')
    expect(within(draft).getByText('1/3')).toHaveAccessibleName('1 de 3 firmas')
  })

  test('estado vacío por pestaña', async () => {
    listMock.mockResolvedValue(certificatePage([]))
    render(<CertificatesInboxScreen />)
    expect(await screen.findByText('No hay certificados en borrador.')).toBeInTheDocument()
  })

  test('filtros con opciones de certificates/filters: generador, sede (de ese generador) y residuo; reinician la página', async () => {
    render(<CertificatesInboxScreen />)
    await screen.findByRole('table', { name: 'Certificados' })
    await waitFor(() => expect(filtersMock).toHaveBeenCalledTimes(1))

    expect(await optionsOf('Generador')).toEqual(['Todos', 'Generador Andes', 'Generador Sur'])
    expect(await optionsOf('Sede')).toEqual(['Todas', 'Sede Norte', 'Planta Sur'])
    expect(await optionsOf('Residuo')).toEqual(['Todos', 'Aceite usado'])

    await choose('Generador', 'Generador Sur')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, generator_id: 12 }))
    expect(await optionsOf('Sede')).toEqual(['Todas', 'Planta Sur'])

    await choose('Sede', 'Planta Sur')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, generator_id: 12, branch_id: 13 }))

    await choose('Residuo', 'Aceite usado')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, generator_id: 12, branch_id: 13, waste_id: 5 }))

    fireEvent.click(screen.getByRole('button', { name: 'Limpiar filtros' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1 }))
  })

  test('cambiar de generador descarta una sede de otro generador', async () => {
    render(<CertificatesInboxScreen />)
    await screen.findByRole('table', { name: 'Certificados' })
    await choose('Sede', 'Sede Norte')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, branch_id: 11 }))
    await choose('Generador', 'Generador Sur')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, generator_id: 12 }))
  })

  test('filtro de solicitud por código: uno conocido filtra por service_request_id; otro viaja como service_request_code', async () => {
    render(<CertificatesInboxScreen />)
    await screen.findByRole('table', { name: 'Certificados' })
    const input = screen.getByRole('combobox', { name: 'Solicitud' })
    fireEvent.change(input, { target: { value: 'sol-2026-0042 ' } })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, service_request_id: 42 }))
    // §1: el backend busca por código exacto (sin depender de las filas ya cargadas).
    fireEvent.change(input, { target: { value: 'sol-2026-0099' } })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, service_request_code: 'SOL-2026-0099' }))
    expect(screen.queryByText(/No hay una solicitud con ese código/)).not.toBeInTheDocument()
    fireEvent.change(input, { target: { value: '' } })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1 }))
  })

  test('mientras se escribe un código desconocido no se consulta por cada tecla', async () => {
    render(<CertificatesInboxScreen />)
    await screen.findByRole('table', { name: 'Certificados' })
    const input = screen.getByRole('combobox', { name: 'Solicitud' })
    const before = listMock.mock.calls.length
    for (const value of ['S', 'SO', 'SOL', 'SOL-', 'SOL-9']) fireEvent.change(input, { target: { value } })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, service_request_code: 'SOL-9' }))
    expect(listMock.mock.calls.length - before).toBe(1)
  })

  test('fechas: por emisión; en borradores, por creación', async () => {
    render(<CertificatesInboxScreen />)
    await screen.findByRole('table', { name: 'Certificados' })
    fireEvent.change(screen.getByLabelText('Creado desde'), { target: { value: '2026-11-01' } })
    fireEvent.change(screen.getByLabelText('Creado hasta'), { target: { value: '2026-11-30' } })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, from: '2026-11-01', to: '2026-11-30' }))
    fireEvent.click(screen.getByRole('tab', { name: /^Emitidos/ }))
    expect(await screen.findByLabelText('Emitido desde')).toHaveValue('2026-11-01')
    expect(screen.getByLabelText('Emitido hasta')).toHaveValue('2026-11-30')
  })

  test('si certificates/filters falla, la bandeja sigue funcionando', async () => {
    filtersMock.mockRejectedValue(new Error('caído'))
    render(<CertificatesInboxScreen />)
    expect(await screen.findByRole('table', { name: 'Certificados' })).toBeInTheDocument()
    expect(await optionsOf('Generador')).toEqual(['Todos'])
  })

  test('paginación', async () => {
    listMock.mockResolvedValue(certificatePage([certificateRow()], undefined, { last_page: 2 }))
    render(<CertificatesInboxScreen />)
    fireEvent.click(await screen.findByRole('button', { name: 'Siguiente' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 2 }))
  })

  // T040 (US5, FR-026/FR-027): transportador con descargues a gestor externo.
  test('third_party: filas por solicitud; cada una abre el panel de su solicitud', async () => {
    listMock.mockResolvedValue(
      certificatePage(
        [
          thirdPartyRow(),
          thirdPartyRow({
            service_request: { id: 43, uuid: 'sr-2', code: 'SOL-2026-0043' },
            external_gestors: [{ id: 9, name: 'Gestor Externo SAS', has_current_certificate: true }],
            last_uploaded_at: '2026-11-21T13:00:00Z',
            can_upload: false,
          }),
        ] as never,
        { third_party: 2 },
        { perspective: 'TRANSPORTER' }
      )
    )
    render(<CertificatesInboxScreen />)
    const table = await screen.findByRole('table', { name: 'Certificados del tercero' })
    expect(within(table).getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual([
      'Solicitud',
      'Generador / Sede',
      'Gestor externo',
      'Certificado',
      'Última carga',
    ])
    const pending = within(table).getByRole('row', { name: /SOL-2026-0042/ })
    expect(pending).toHaveTextContent('Pendiente')
    const uploaded = within(table).getByRole('row', { name: /SOL-2026-0043/ })
    expect(uploaded).toHaveTextContent('Subido')

    fireEvent.click(within(uploaded).getByRole('button', { name: 'SOL-2026-0043' }))
    const sheet = await screen.findByRole('dialog', { name: 'Certificado del tercero · SOL-2026-0043' })
    expect(within(sheet).getByTestId('third-party-panel')).toHaveTextContent('Panel sr-2 · 1 gestor(es) · lee')
  })

  // §1: en `third_party` solo aplican generador, sede y solicitud (no residuo ni fechas).
  test('generador: pestaña third_party (solo lectura) con solo los filtros generador, sede y solicitud', async () => {
    listMock.mockImplementation(async (params: { tab?: string }) =>
      params.tab === 'third_party'
        ? certificatePage([thirdPartyRow({ can_upload: false })] as never, GENERATOR_COUNTS, { perspective: 'GENERATOR' })
        : certificatePage([certificateRow({ perspective: 'GENERATOR' })], GENERATOR_COUNTS, { perspective: 'GENERATOR' })
    )
    render(<CertificatesInboxScreen />)
    await screen.findByRole('table', { name: 'Certificados' })
    await choose('Residuo', 'Aceite usado')
    fireEvent.change(screen.getByLabelText('Emitido desde'), { target: { value: '2026-11-01' } })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1, waste_id: 5, from: '2026-11-01' }))

    fireEvent.click(screen.getByRole('tab', { name: /^Certificados del tercero/ }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'third_party', page: 1 }))
    expect(await screen.findByRole('table', { name: 'Certificados del tercero' })).toBeInTheDocument()
    const filters = screen.getByRole('group', { name: 'Filtros' })
    expect(within(filters).getByRole('combobox', { name: 'Generador' })).toBeInTheDocument()
    expect(within(filters).getByRole('combobox', { name: 'Sede' })).toBeInTheDocument()
    expect(within(filters).getByRole('combobox', { name: 'Solicitud' })).toBeInTheDocument()
    expect(within(filters).queryByRole('combobox', { name: 'Residuo' })).not.toBeInTheDocument()
    expect(within(filters).queryByLabelText(/desde/i)).not.toBeInTheDocument()
    expect(within(filters).queryByLabelText(/hasta/i)).not.toBeInTheDocument()
    expect(within(filters).queryByRole('button', { name: 'Limpiar filtros' })).not.toBeInTheDocument()

    await choose('Generador', 'Generador Sur')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'third_party', page: 1, generator_id: 12 }))
    fireEvent.change(screen.getByRole('combobox', { name: 'Solicitud' }), { target: { value: 'SOL-2026-0042' } })
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'third_party', page: 1, generator_id: 12, service_request_id: 42 }))

    // Al volver, los filtros de residuo y fecha siguen ahí.
    fireEvent.click(screen.getByRole('tab', { name: /^Disponibles/ }))
    await waitFor(() =>
      expect(listMock).toHaveBeenLastCalledWith({ tab: 'available', page: 1, generator_id: 12, service_request_id: 42, waste_id: 5, from: '2026-11-01' })
    )
  })
})

// Spec 028 (T020, FR-012, US3, contracts §1 y §3): "Listos para emitir".
describe('CertificatesInboxScreen — listos para emitir (spec 028)', () => {
  const draft = (overrides: Parameters<typeof certificateRow>[0] = {}) =>
    certificateRow({ certificate_code: null, status: { code: 'DRAFT', name: 'Borrador' }, delivery_status: null, issued_at: null, ...overrides })

  beforeEach(() => {
    listMock.mockReset()
    filtersMock.mockReset()
    replaceMock.mockReset()
    filtersMock.mockResolvedValue(FILTER_OPTIONS)
    listMock.mockResolvedValue(
      certificatePage([draft({ uuid: 'cer-b', ready_to_issue: true }), draft({ uuid: 'cer-a', service_request: { id: 43, uuid: 'sr-2', code: 'SOL-2026-0043' }, ready_to_issue: false })])
    )
  })

  test('spec 028 FR-012 en Borradores cada fila dice si ya se puede emitir', async () => {
    render(<CertificatesInboxScreen initialTab="drafts" />)
    const ready = (await screen.findByText('SOL-2026-0042')).closest('tr')!
    expect(within(ready).getByText('Listo para emitir')).toBeInTheDocument()
    const notReady = screen.getByText('SOL-2026-0043').closest('tr')!
    expect(within(notReady).getByText('Falta lo tratado')).toBeInTheDocument()
    expect(within(notReady).queryByText('Listo para emitir')).not.toBeInTheDocument()
  })

  test('spec 028 FR-012 "Solo listos para emitir" pide ready_to_issue en drafts, vuelve a la página 1 y se limpia', async () => {
    render(<CertificatesInboxScreen initialTab="drafts" />)
    await screen.findByText('SOL-2026-0042')
    expect(listMock).toHaveBeenLastCalledWith({ tab: 'drafts', page: 1 })

    fireEvent.click(screen.getByRole('checkbox', { name: 'Solo listos para emitir' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'drafts', page: 1, ready_to_issue: true }))

    fireEvent.click(screen.getByRole('button', { name: 'Limpiar filtros' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ tab: 'drafts', page: 1 }))
    expect(screen.getByRole('checkbox', { name: 'Solo listos para emitir' })).toHaveAttribute('aria-checked', 'false')
  })

  test('spec 028 B6 con ready_to_issue_truncated avisa que solo se evaluaron los 200 borradores más recientes', async () => {
    const truncated = certificatePage([draft({ ready_to_issue: true })])
    listMock.mockImplementation((params: { ready_to_issue?: boolean }) =>
      Promise.resolve(params.ready_to_issue ? { ...truncated, meta: { ...truncated.meta, ready_to_issue_limit: 200, ready_to_issue_truncated: true } } : truncated)
    )
    render(<CertificatesInboxScreen initialTab="drafts" />)
    await screen.findByText('SOL-2026-0042')
    expect(screen.queryByText(/Se evaluaron los 200 borradores más recientes/)).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('checkbox', { name: 'Solo listos para emitir' }))
    expect(await screen.findByText('Se evaluaron los 200 borradores más recientes; filtra por sede o generador para ver más.')).toHaveAttribute('role', 'status')
  })

  test('spec 028 el filtro solo aparece en Borradores', async () => {
    listMock.mockResolvedValue(certificatePage([certificateRow()]))
    render(<CertificatesInboxScreen initialTab="issued" />)
    await screen.findByText('SOL-2026-0042')
    expect(screen.queryByRole('checkbox', { name: 'Solo listos para emitir' })).not.toBeInTheDocument()
    expect(screen.queryByText('Listo para emitir')).not.toBeInTheDocument()
  })
})

