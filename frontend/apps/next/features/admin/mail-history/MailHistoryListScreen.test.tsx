import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import { MailHistoryListScreen } from './MailHistoryListScreen'
import { mailHistoryListUrl, mailHistoryUrlState } from './mailHistoryFormat'
import { mailList, mailRow } from './mailHistoryTestFixtures'

const listMock = vi.fn()
const exportMock = vi.fn()
vi.mock('app/features/admin/mailHistoryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/mailHistoryApi')>()
  return {
    ...actual,
    listMailHistory: (...args: unknown[]) => listMock(...args),
    exportMailHistory: (...args: unknown[]) => exportMock(...args),
  }
})

const replaceMock = vi.fn()
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: replaceMock }) }))

const useRequireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({
  useRequireAuth: (...args: unknown[]) => useRequireAuthMock(...args),
}))


const ROWS = [
  mailRow(),
  mailRow({
    uuid: 'mail-2',
    status: 'FAILED',
    category: 'ACCOUNT',
    mail_type: 'account.password_recovery_code',
    mail_type_label: 'Código de recuperación de contraseña',
    recipient_email: 'externo@transportes.co',
    recipient_user: null,
    organization: null,
    subject: 'Tu código de recuperación',
    attempts: 3,
  }),
  mailRow({ uuid: 'mail-3', status: 'QUEUED', is_resend: true, subject: 'Solicitud SC-2026-000001 enviada (reenvío)' }),
]

function authAs(permissions: string[] = ['notifications.history.read']) {
  useRequireAuthMock.mockReturnValue({ isAuthorized: true, user: { id: 1, is_platform_staff: true, permissions }, isLoading: false })
}

async function renderScreen(props: Parameters<typeof MailHistoryListScreen>[0] = {}) {
  render(<MailHistoryListScreen {...props} />)
  await waitFor(() => expect(listMock).toHaveBeenCalled())
  await act(async () => {})
}

async function chooseOption(comboboxName: string, optionName: string) {
  fireEvent.click(screen.getByRole('combobox', { name: comboboxName }))
  const listbox = await screen.findByRole('listbox')
  const option = within(listbox).getByRole('option', { name: optionName })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

function lastListCall() {
  return listMock.mock.calls.at(-1)?.[0]
}

function rowOf(subject: string): HTMLElement {
  const row = screen.getByRole('link', { name: subject }).closest('tr')
  if (!row) throw new Error(`Sin fila para ${subject}`)
  return row
}

// Spec 024 (T012, US1, FR-007, FR-013, FR-014, contracts §1; T019, US4, FR-012, §5).
describe('MailHistoryListScreen', () => {
  beforeEach(() => {
    listMock.mockReset().mockResolvedValue(mailList(ROWS, { total: 3 }))
    exportMock.mockReset()
    replaceMock.mockReset()
    useRequireAuthMock.mockReset()
    authAs()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  test('spec 024 FR-013 exige notifications.history.read y ser staff', async () => {
    await renderScreen()
    expect(useRequireAuthMock).toHaveBeenCalledWith('notifications.history.read', { requirePlatformStaff: true })
  })

  test('spec 024 FR-007 pide la página y los filtros de la URL', async () => {
    await renderScreen({ initialFilters: { status: 'FAILED', q: 'Solicitud' }, initialPage: 2 })
    expect(listMock).toHaveBeenCalledWith({ status: 'FAILED', q: 'Solicitud', page: 2 })
  })

  test('spec 024 FR-007 cada fila muestra fecha, estado, tipo, destinatario, organización, asunto con enlace, intentos y la marca de reenvío', async () => {
    await renderScreen()

    const headers = screen.getAllByRole('columnheader').map((header) => header.textContent)
    expect(headers).toEqual(['Fecha', 'Estado', 'Tipo', 'Destinatario', 'Organización', 'Asunto', 'Intentos'])

    const first = rowOf('Solicitud SC-2026-000001 enviada')
    expect(within(first).getByText('Enviado')).toBeInTheDocument()
    expect(within(first).getByText('Solicitud de Cargue enviada')).toBeInTheDocument()
    expect(within(first).getByText('Ana Pérez')).toBeInTheDocument()
    expect(within(first).getByText('ana@generador.co')).toBeInTheDocument()
    expect(within(first).getByText('Generador Andes')).toBeInTheDocument()
    expect(within(first).getByText('1')).toBeInTheDocument()
    expect(within(first).getByRole('link', { name: 'Solicitud SC-2026-000001 enviada' })).toHaveAttribute('href', '/admin/mail-history/mail-1')
    expect(within(first).queryByText('Reenvío')).not.toBeInTheDocument()

    const failed = rowOf('Tu código de recuperación')
    expect(within(failed).getByText('Fallido')).toBeInTheDocument()
    expect(within(failed).getByText('externo@transportes.co')).toBeInTheDocument()
    expect(within(failed).getByText('Sin organización')).toBeInTheDocument()
    expect(within(failed).getByText('3')).toBeInTheDocument()

    const resend = rowOf('Solicitud SC-2026-000001 enviada (reenvío)')
    expect(within(resend).getByText('En cola')).toBeInTheDocument()
    expect(within(resend).getByText('Reenvío')).toBeInTheDocument()

    expect(screen.getByText('3 correos')).toBeInTheDocument()
  })

  test('spec 024 FR-007 el estado y la categoría filtran, vuelven a la página 1 y quedan en la URL', async () => {
    await renderScreen({ initialPage: 3 })

    await chooseOption('Estado', 'Fallido')
    await waitFor(() => expect(lastListCall()).toEqual({ status: 'FAILED', page: 1 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/mail-history?status=FAILED', { scroll: false })

    await chooseOption('Categoría', 'Cuenta y seguridad')
    await waitFor(() => expect(lastListCall()).toEqual({ status: 'FAILED', category: 'ACCOUNT', page: 1 }))
  })

  test('spec 024 FR-007 el tipo sale de meta.mail_types y se acota a la categoría elegida', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('combobox', { name: 'Tipo de correo' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual([
      'Todos',
      'Solicitud de Cargue enviada',
      'Certificado disponible',
      'Código de recuperación de contraseña',
    ])
    const option = within(listbox).getByRole('option', { name: 'Certificado disponible' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    await waitFor(() => expect(lastListCall()).toEqual({ mail_type: 'certificate.available', page: 1 }))

    // Al elegir otra categoría, un tipo que no le pertenece se quita del filtro.
    await chooseOption('Categoría', 'Cuenta y seguridad')
    await waitFor(() => expect(lastListCall()).toEqual({ category: 'ACCOUNT', page: 1 }))

    fireEvent.click(screen.getByRole('combobox', { name: 'Tipo de correo' }))
    const accountList = await screen.findByRole('listbox')
    expect(within(accountList).getAllByRole('option').map((item) => item.textContent)).toEqual(['Todos', 'Código de recuperación de contraseña'])
  })

  test('spec 024 FR-007 la organización sale de meta.organizations (las que tienen correos), se busca y filtra por id', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('combobox', { name: 'Organización' }))
    const search = await screen.findByPlaceholderText('Buscar organización…')
    fireEvent.change(search, { target: { value: 'verde' } })
    const option = await screen.findByRole('option', { name: /Gestor Verde/ })
    expect(screen.queryByRole('option', { name: /Generador Andes/ })).not.toBeInTheDocument()
    await act(async () => {
      fireEvent.click(option)
    })

    await waitFor(() => expect(lastListCall()).toEqual({ organization_id: 7, page: 1 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/mail-history?organization_id=7', { scroll: false })
  })

  test('una organización de la URL que ya no viene en meta sigue elegida', async () => {
    await renderScreen({ initialFilters: { organization_id: 99 } })
    expect(screen.getByRole('combobox', { name: 'Organización' })).toHaveTextContent('Organización #99')
  })

  test('spec 024 FR-007 destinatario y asunto se aplican al dejar de escribir; las fechas al cambiar', async () => {
    await renderScreen()

    fireEvent.change(screen.getByLabelText('Destinatario'), { target: { value: 'ana' } })
    fireEvent.change(screen.getByLabelText('Asunto'), { target: { value: 'SC-2026' } })
    await waitFor(() => expect(lastListCall()).toEqual({ recipient: 'ana', q: 'SC-2026', page: 1 }), { timeout: 2000 })

    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '2026-11-01' } })
    await waitFor(() => expect(lastListCall()).toEqual({ recipient: 'ana', q: 'SC-2026', from: '2026-11-01', page: 1 }))
    fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '2026-11-30' } })
    await waitFor(() => expect(lastListCall()).toEqual({ recipient: 'ana', q: 'SC-2026', from: '2026-11-01', to: '2026-11-30', page: 1 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/mail-history?recipient=ana&from=2026-11-01&to=2026-11-30&q=SC-2026', { scroll: false })
  })

  test('"Limpiar filtros" vuelve a la lista completa', async () => {
    await renderScreen({ initialFilters: { status: 'SENT', recipient: 'ana' } })

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Limpiar filtros' }))
    })

    await waitFor(() => expect(lastListCall()).toEqual({ page: 1 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/mail-history', { scroll: false })
    expect(screen.getByLabelText('Destinatario')).toHaveValue('')
  })

  test('spec 024 FR-007 pagina con Anterior/Siguiente y deja la página en la URL', async () => {
    listMock.mockResolvedValue(mailList(ROWS, { current_page: 1, last_page: 2, total: 30 }))
    await renderScreen({ initialFilters: { status: 'SENT' } })

    expect(screen.getByText('Página 1 de 2')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Anterior' })).toBeDisabled()
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Siguiente' }))
    })

    await waitFor(() => expect(lastListCall()).toEqual({ status: 'SENT', page: 2 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/mail-history?status=SENT&page=2', { scroll: false })
  })

  test('sin resultados muestra un mensaje según haya filtros o no', async () => {
    listMock.mockResolvedValue(mailList([]))
    await renderScreen({ initialFilters: { status: 'FAILED' } })
    expect(screen.getByText('Ningún correo coincide con los filtros.')).toBeInTheDocument()
  })

  test('spec 024 FR-013 un 404 se muestra como página inexistente', async () => {
    listMock.mockRejectedValue(new NotFoundError('No encontrado.'))
    await renderScreen()
    expect(await screen.findByRole('alert')).toHaveTextContent('Esta página no existe.')
  })

  describe('Exportar CSV (T019, US4, FR-012, §5)', () => {
    test('spec 024 FR-012 sin meta.permissions.export no aparece (aunque el usuario tenga el permiso en sesión)', async () => {
      authAs(['notifications.history.read', 'notifications.history.export'])
      listMock.mockResolvedValue(mailList(ROWS, { permissions: { resend: true, export: false } }))
      await renderScreen()
      expect(screen.queryByRole('button', { name: 'Exportar CSV' })).not.toBeInTheDocument()
    })

    test('spec 024 FR-012 descarga el CSV con los filtros actuales y el nombre del servidor', async () => {
      listMock.mockResolvedValue(mailList(ROWS, { permissions: { resend: false, export: true } }))
      const blob = new Blob(['x'], { type: 'text/csv' })
      exportMock.mockResolvedValue({ blob, filename: 'historial-correos-20261126-1030.csv' })
      const createObjectURL = vi.fn(() => 'blob:csv')
      const revokeObjectURL = vi.fn()
      vi.stubGlobal('URL', Object.assign(URL, { createObjectURL, revokeObjectURL }))
      const clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

      await renderScreen({ initialFilters: { status: 'FAILED', from: '2026-11-01' }, initialPage: 2 })
      await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Exportar CSV' }))
      })

      expect(exportMock).toHaveBeenCalledWith({ status: 'FAILED', from: '2026-11-01' })
      expect(createObjectURL).toHaveBeenCalledWith(blob)
      expect(clickSpy).toHaveBeenCalled()
      expect((clickSpy.mock.contexts[0] as HTMLAnchorElement).download).toBe('historial-correos-20261126-1030.csv')
      vi.unstubAllGlobals()
    })

    test('spec 024 FR-012 422 EXPORT_TOO_LARGE pide acotar los filtros', async () => {
      listMock.mockResolvedValue(mailList(ROWS, { permissions: { resend: false, export: true } }))
      exportMock.mockRejectedValue(new ApiValidationError('Demasiadas filas.', {}, { code: 'EXPORT_TOO_LARGE', message: 'Demasiadas filas.' }))

      await renderScreen()
      await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Exportar CSV' }))
      })

      expect(await screen.findByRole('alert')).toHaveTextContent('La exportación supera las 50 000 filas. Acota el rango de fechas u otros filtros e inténtalo de nuevo.')
    })

    test('429 muestra cuánto esperar', async () => {
      listMock.mockResolvedValue(mailList(ROWS, { permissions: { resend: false, export: true } }))
      exportMock.mockRejectedValue(new RateLimitError(40))

      await renderScreen()
      await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Exportar CSV' }))
      })

      expect(await screen.findByRole('alert')).toHaveTextContent('Demasiados intentos. Intenta de nuevo en 40 segundos.')
    })
  })
})

// Spec 024 (T012, FR-007): filtros en la URL.
describe('mailHistoryUrlState / mailHistoryListUrl', () => {
  test('lee los filtros válidos e ignora los desconocidos', () => {
    expect(
      mailHistoryUrlState({
        status: 'FAILED',
        category: 'NOPE',
        mail_type: 'service_request.submitted',
        organization_id: '7',
        recipient: ' ana ',
        from: '2026-11-01',
        to: '30/11/2026',
        q: 'SC',
        page: '3',
      })
    ).toEqual({ filters: { status: 'FAILED', mail_type: 'service_request.submitted', organization_id: 7, recipient: 'ana', from: '2026-11-01', q: 'SC' }, page: 3 })
    expect(mailHistoryUrlState({ organization_id: '-1', page: 'x', mail_type: '<script>' })).toEqual({ filters: {}, page: 1 })
  })

  test('arma la URL con el mismo formato', () => {
    expect(mailHistoryListUrl({})).toBe('/admin/mail-history')
    expect(mailHistoryListUrl({ category: 'BUSINESS', organization_id: 3 }, 2)).toBe('/admin/mail-history?category=BUSINESS&organization_id=3&page=2')
  })
})
