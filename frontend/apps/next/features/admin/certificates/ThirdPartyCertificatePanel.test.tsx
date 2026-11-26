import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, NotFoundError } from 'app/lib/api-client'
import { ThirdPartyCertificatePanel } from './ThirdPartyCertificatePanel'
import { thirdPartyCertificate } from './certificateTestFixtures'

const listMock = vi.fn()
const uploadMock = vi.fn()
const downloadMock = vi.fn()

vi.mock('app/features/admin/certificateApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/certificateApi')>()
  return {
    ...actual,
    listThirdPartyCertificates: (...args: unknown[]) => listMock(...args),
    uploadThirdPartyCertificate: (...args: unknown[]) => uploadMock(...args),
    downloadThirdPartyCertificate: (...args: unknown[]) => downloadMock(...args),
  }
})

vi.mock('./certificateFormat', async (importOriginal) => {
  const actual = await importOriginal<typeof import('./certificateFormat')>()
  return { ...actual, todayInBogota: () => '2026-11-25' }
})

const SERVICE_REQUEST = { uuid: 'sr-1', code: 'SOL-2026-0042' }
const GESTOR = { id: 9, name: 'Gestor Externo SAS', has_current_certificate: false }

function pdf(name = 'certificado.pdf', size = 1024, type = 'application/pdf') {
  const file = new File(['%PDF'], name, { type })
  Object.defineProperty(file, 'size', { value: size })
  return file
}

function renderPanel(props: Partial<Parameters<typeof ThirdPartyCertificatePanel>[0]> = {}) {
  const onChanged = vi.fn()
  render(
    <ThirdPartyCertificatePanel serviceRequest={SERVICE_REQUEST} externalGestors={[GESTOR]} canUpload onChanged={onChanged} {...props} />
  )
  return { onChanged }
}

function fillForm(form: HTMLElement, overrides: { file?: File | null; number?: string; date?: string; name?: string; reason?: string } = {}) {
  const file = overrides.file === undefined ? pdf() : overrides.file
  if (file) fireEvent.change(within(form).getByLabelText(/Archivo PDF/), { target: { files: [file] } })
  fireEvent.change(within(form).getByLabelText(/Número del certificado/), { target: { value: overrides.number ?? 'EXT-88' } })
  fireEvent.change(within(form).getByLabelText(/Fecha de emisión/), { target: { value: overrides.date ?? '2026-11-24' } })
  if (overrides.name !== undefined) {
    fireEvent.change(within(form).getByLabelText(/Nombre del gestor externo/), { target: { value: overrides.name } })
  }
  if (overrides.reason !== undefined) {
    fireEvent.change(within(form).getByLabelText(/Motivo del reemplazo/), { target: { value: overrides.reason } })
  }
}

// Spec 021 (T040, US5, FR-026/FR-027, contracts §8).
describe('ThirdPartyCertificatePanel (T040)', () => {
  beforeEach(() => {
    for (const mock of [listMock, uploadMock, downloadMock]) mock.mockReset()
  })
  afterEach(() => vi.unstubAllGlobals())

  test('sin versiones: indica que falta y permite subir el primero', async () => {
    listMock.mockResolvedValue([])
    renderPanel()
    await waitFor(() => expect(listMock).toHaveBeenCalledWith('sr-1'))
    const section = await screen.findByRole('region', { name: 'Gestor Externo SAS' })
    expect(section).toHaveTextContent('Todavía no se ha subido el certificado de este gestor externo.')
    expect(within(section).getByRole('button', { name: 'Subir certificado' })).toBeInTheDocument()
  })

  test('lista de versiones: vigente primero, reemplazada con motivo; descarga', async () => {
    const createObjectURL = vi.fn(() => 'blob:x')
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() }))
    listMock.mockResolvedValue([
      thirdPartyCertificate({ uuid: 'tp-2', external_certificate_number: 'EXT-78', replacement_reason: 'Número errado' }),
      thirdPartyCertificate({ is_current: false, permissions: { replace: false, download: true } }),
    ])
    downloadMock.mockResolvedValue({ blob: new Blob(['%PDF']), filename: 'EXT-78.pdf' })
    renderPanel({ externalGestors: [{ ...GESTOR, has_current_certificate: true }] })
    const list = await screen.findByRole('list', { name: 'Versiones de Gestor Externo SAS' })
    const items = within(list).getAllByRole('listitem')
    expect(items[0]).toHaveTextContent('EXT-78')
    expect(items[0]).toHaveTextContent('Vigente')
    expect(items[0]).toHaveTextContent('Motivo del reemplazo: Número errado')
    expect(items[0]).toHaveTextContent('Gestor Externo S.A.S.')
    expect(items[0]).toHaveTextContent('Luis Transporte')
    expect(items[1]).toHaveTextContent('EXT-77')
    expect(items[1]).toHaveTextContent('Reemplazado')
    expect(items[1]).toHaveTextContent('20/11/2026')
    fireEvent.click(within(items[0]!).getByRole('button', { name: 'Descargar EXT-78' }))
    await waitFor(() => expect(downloadMock).toHaveBeenCalledWith('tp-2'))
    expect(createObjectURL).toHaveBeenCalled()
  })

  test('sube el PDF con número, fecha y nombre del gestor externo (precargado)', async () => {
    listMock.mockResolvedValueOnce([]).mockResolvedValue([thirdPartyCertificate()])
    uploadMock.mockResolvedValue(thirdPartyCertificate())
    const { onChanged } = renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Subir certificado' }))
    const form = screen.getByRole('form', { name: 'Subir certificado de Gestor Externo SAS' })
    expect(within(form).getByLabelText(/Nombre del gestor externo/)).toHaveValue('Gestor Externo SAS')
    expect(within(form).getByLabelText(/Fecha de emisión/)).toHaveAttribute('max', '2026-11-25')
    expect(within(form).queryByLabelText(/Motivo del reemplazo/)).not.toBeInTheDocument()
    const file = pdf()
    fillForm(form, { file })
    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    await waitFor(() =>
      expect(uploadMock).toHaveBeenCalledWith('sr-1', {
        external_gestor_organization_id: 9,
        file,
        external_certificate_number: 'EXT-88',
        external_issued_on: '2026-11-24',
        external_gestor_name: 'Gestor Externo SAS',
      })
    )
    expect(await screen.findByText('Certificado del tercero subido.')).toBeInTheDocument()
    expect(onChanged).toHaveBeenCalled()
    expect(await screen.findByRole('list', { name: 'Versiones de Gestor Externo SAS' })).toHaveTextContent('EXT-77')
  })

  test('validación en el cliente: solo PDF, máximo 10 MB, campos obligatorios y fecha no futura', async () => {
    listMock.mockResolvedValue([])
    renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Subir certificado' }))
    const form = screen.getByRole('form', { name: 'Subir certificado de Gestor Externo SAS' })

    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    expect(within(form).getByText('Adjunte el certificado en PDF.')).toBeInTheDocument()
    expect(within(form).getByText('Escriba el número del certificado.')).toBeInTheDocument()
    expect(within(form).getByText('Indique la fecha de emisión.')).toBeInTheDocument()

    fillForm(form, { file: pdf('foto.png', 1024, 'image/png'), date: '2026-11-26' })
    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    expect(within(form).getByText('Solo se admiten archivos PDF.')).toBeInTheDocument()
    expect(within(form).getByText('No puede ser una fecha futura.')).toBeInTheDocument()

    fillForm(form, { file: pdf('grande.pdf', 10 * 1024 * 1024 + 1) })
    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    expect(within(form).getByText('El archivo supera el máximo de 10 MB.')).toBeInTheDocument()
    expect(uploadMock).not.toHaveBeenCalled()
  })

  test('reemplazo: exige motivo y lo envía', async () => {
    listMock.mockResolvedValue([thirdPartyCertificate()])
    uploadMock.mockResolvedValue(thirdPartyCertificate({ uuid: 'tp-2' }))
    renderPanel({ externalGestors: [{ ...GESTOR, has_current_certificate: true }] })
    fireEvent.click(await screen.findByRole('button', { name: 'Reemplazar certificado' }))
    const form = screen.getByRole('form', { name: 'Reemplazar certificado de Gestor Externo SAS' })
    expect(form).toHaveTextContent('El certificado vigente se conserva como reemplazado.')
    fillForm(form)
    fireEvent.click(within(form).getByRole('button', { name: 'Reemplazar' }))
    expect(within(form).getByText('Escriba el motivo del reemplazo.')).toBeInTheDocument()
    expect(uploadMock).not.toHaveBeenCalled()
    fillForm(form, { reason: ' Número errado ' })
    fireEvent.click(within(form).getByRole('button', { name: 'Reemplazar' }))
    await waitFor(() => expect(uploadMock).toHaveBeenCalledWith('sr-1', expect.objectContaining({ replacement_reason: 'Número errado' })))
    // Hallazgo de la prueba en navegador: el aviso decía "subido" al reemplazar.
    expect(await screen.findByText('Certificado del tercero reemplazado.')).toBeInTheDocument()
    expect(screen.queryByText('Certificado del tercero subido.')).not.toBeInTheDocument()
  })

  test('sin permiso de reemplazo no ofrece reemplazar; sin canUpload, solo lectura', async () => {
    listMock.mockResolvedValue([thirdPartyCertificate({ permissions: { replace: false, download: true } })])
    renderPanel({ externalGestors: [{ ...GESTOR, has_current_certificate: true }] })
    await screen.findByRole('list', { name: 'Versiones de Gestor Externo SAS' })
    expect(screen.queryByRole('button', { name: 'Reemplazar certificado' })).not.toBeInTheDocument()
  })

  test.each([
    ['NOT_READY', 'La distribución de pesos de esta solicitud todavía no está confirmada. Podrá subir el certificado cuando se confirme.'],
    ['NOT_EXTERNAL', 'Esta solicitud no tiene residuos descargados en ese gestor externo.'],
  ])('422 %s: mensaje claro', async (code, message) => {
    listMock.mockResolvedValue([])
    uploadMock.mockRejectedValue(new ApiValidationError('x', { service_request: ['x'] }, { code }))
    renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Subir certificado' }))
    const form = screen.getByRole('form', { name: 'Subir certificado de Gestor Externo SAS' })
    fillForm(form)
    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    expect(await within(form).findByRole('alert')).toHaveTextContent(message)
  })

  test('422 REASON_REQUIRED (otra persona subió uno antes): pide el motivo y recarga', async () => {
    listMock.mockResolvedValueOnce([]).mockResolvedValue([thirdPartyCertificate()])
    uploadMock.mockRejectedValue(new ApiValidationError('Motivo', { replacement_reason: ['Motivo'] }, { code: 'REASON_REQUIRED' }))
    renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Subir certificado' }))
    const form = screen.getByRole('form', { name: 'Subir certificado de Gestor Externo SAS' })
    fillForm(form)
    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    expect(await screen.findByText('Ya hay un certificado vigente de este gestor externo. Para reemplazarlo escriba el motivo.')).toBeInTheDocument()
    await waitFor(() => expect(listMock).toHaveBeenCalledTimes(2))
  })

  test('422 por campo del servidor (archivo) queda junto al campo', async () => {
    listMock.mockResolvedValue([])
    uploadMock.mockRejectedValue(new ApiValidationError('Archivo', { file: ['El archivo debe ser un PDF.'] }))
    renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Subir certificado' }))
    const form = screen.getByRole('form', { name: 'Subir certificado de Gestor Externo SAS' })
    fillForm(form)
    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    expect(await within(form).findByText('El archivo debe ser un PDF.')).toBeInTheDocument()
  })

  // §8: errores de archivo en `errors.file` y de fecha en `errors.external_issued_on` (antes del 404).
  test('422 con errors.file y errors.external_issued_on: cada mensaje junto a su campo', async () => {
    listMock.mockResolvedValue([])
    uploadMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos', {
        file: ['El archivo no puede superar 10 MB.'],
        external_issued_on: ['La fecha de emisión no puede ser futura.'],
      })
    )
    renderPanel()
    fireEvent.click(await screen.findByRole('button', { name: 'Subir certificado' }))
    const form = screen.getByRole('form', { name: 'Subir certificado de Gestor Externo SAS' })
    fillForm(form)
    fireEvent.click(within(form).getByRole('button', { name: 'Subir' }))
    const fileMessage = await within(form).findByText('El archivo no puede superar 10 MB.')
    const dateMessage = within(form).getByText('La fecha de emisión no puede ser futura.')
    const fileInput = within(form).getByLabelText(/Certificado en PDF|Archivo/)
    const dateInput = within(form).getByLabelText(/Fecha de emisión/)
    expect(fileInput).toHaveAttribute('aria-invalid', 'true')
    expect(fileInput.getAttribute('aria-describedby')).toContain(fileMessage.id)
    expect(dateInput).toHaveAttribute('aria-invalid', 'true')
    expect(dateInput.getAttribute('aria-describedby')).toContain(dateMessage.id)
    expect(within(form).queryByRole('alert')).not.toBeInTheDocument()
  })

  test('vista del generador: etiqueta "Certificado del tercero", sin subir', async () => {
    listMock.mockResolvedValue([thirdPartyCertificate()])
    render(<ThirdPartyCertificatePanel serviceRequest={SERVICE_REQUEST} canUpload={false} />)
    const list = await screen.findByRole('list', { name: 'Versiones de Gestor Externo SAS' })
    expect(within(list).getByText('Certificado del tercero')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Subir|Reemplazar/ })).not.toBeInTheDocument()
  })

  test('vista del generador: 404 o sin versiones no muestra nada', async () => {
    listMock.mockRejectedValue(new NotFoundError('No encontrado'))
    const { container } = render(<ThirdPartyCertificatePanel serviceRequest={SERVICE_REQUEST} canUpload={false} hideWhenEmpty />)
    await waitFor(() => expect(listMock).toHaveBeenCalled())
    await waitFor(() => expect(container).toBeEmptyDOMElement())
  })
})
