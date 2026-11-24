import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/lib/api-client'
import { TemplateImportPanel } from './TemplateImportPanel'
import { weightDistributionDetail } from './weightDistributionTestFixtures'

const downloadMock = vi.fn()
const importMock = vi.fn()

vi.mock('app/features/admin/weightDistributionApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/weightDistributionApi')>()
  return {
    ...actual,
    downloadWeightDistributionTemplate: (...args: unknown[]) => downloadMock(...args),
    importWeightDistribution: (...args: unknown[]) => importMock(...args),
  }
})

function xlsx(name = 'plantilla.xlsx', size = 1024) {
  const file = new File(['x'], name, { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })
  Object.defineProperty(file, 'size', { value: size })
  return file
}

function rejected(code: string, extra: Record<string, unknown> = {}) {
  return new ApiValidationError('Mensaje del servidor.', { file: ['Mensaje del servidor.'] }, { code, message: 'Mensaje del servidor.', ...extra })
}

function choose(file: File) {
  fireEvent.change(screen.getByLabelText('Archivo de la plantilla (.xlsx)'), { target: { files: [file] } })
}

// Spec 020 (T035, US2 escenarios 1–6, FR-013–FR-015): plantilla de Excel.
describe('TemplateImportPanel (spec 020, T035)', () => {
  const onImported = vi.fn()
  const onConfirmedElsewhere = vi.fn()

  beforeEach(() => {
    downloadMock.mockReset()
    importMock.mockReset()
    onImported.mockReset()
    onConfirmedElsewhere.mockReset()
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }))
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  function renderPanel(hasUnsavedChanges = false) {
    render(
      <TemplateImportPanel
        uuid="wd-1"
        hasUnsavedChanges={hasUnsavedChanges}
        onImported={onImported}
        onConfirmedElsewhere={onConfirmedElsewhere}
      />
    )
  }

  test('Descargar plantilla pide el archivo de la distribución y lo guarda con el nombre del servidor', async () => {
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    downloadMock.mockResolvedValue({ blob: new Blob(['x']), filename: 'distribucion-REC-1.xlsx' })
    renderPanel()
    fireEvent.click(screen.getByRole('button', { name: 'Descargar plantilla' }))
    await waitFor(() => expect(downloadMock).toHaveBeenCalledWith('wd-1'))
    await waitFor(() => expect(click).toHaveBeenCalled())
    expect((click.mock.contexts[0] as HTMLAnchorElement).download).toBe('distribucion-REC-1.xlsx')
    click.mockRestore()
  })

  test('el error al descargar se muestra', async () => {
    downloadMock.mockRejectedValue(new Error('No se pudo descargar.'))
    renderPanel()
    fireEvent.click(screen.getByRole('button', { name: 'Descargar plantilla' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('No se pudo descargar.')
  })

  test('Cargar plantilla se habilita con un archivo; al aceptarse devuelve la distribución nueva', async () => {
    const distribution = weightDistributionDetail({ version: 4 })
    importMock.mockResolvedValue({ import: { uuid: 'imp-1', status: 'ACCEPTED' }, distribution })
    renderPanel()
    const upload = screen.getByRole('button', { name: 'Cargar plantilla' })
    expect(upload).toBeDisabled()
    const file = xlsx()
    choose(file)
    expect(upload).toBeEnabled()
    fireEvent.click(upload)
    await waitFor(() => expect(importMock).toHaveBeenCalledWith('wd-1', file))
    expect(onImported).toHaveBeenCalledWith(distribution)
    expect(await screen.findByRole('status')).toHaveTextContent(/Plantilla cargada/)
  })

  test('valida en el cliente que sea .xlsx y de máximo 2 MB, sin llamar al servidor', () => {
    renderPanel()
    choose(xlsx('datos.csv'))
    expect(screen.getByRole('alert')).toHaveTextContent('no es un archivo de Excel (.xlsx)')
    expect(screen.getByRole('button', { name: 'Cargar plantilla' })).toBeDisabled()
    choose(xlsx('grande.xlsx', 2 * 1024 * 1024 + 1))
    expect(screen.getByRole('alert')).toHaveTextContent('supera el tamaño máximo de 2 MB')
    expect(screen.getByRole('button', { name: 'Cargar plantilla' })).toBeDisabled()
    expect(importMock).not.toHaveBeenCalled()
  })

  test('IMPORT_REJECTED: tabla con fila, columna (letra y encabezado) y motivo; el borrador no cambia', async () => {
    importMock.mockRejectedValue(
      new ApiValidationError(
        'La plantilla tiene errores.',
        {},
        {
          code: 'IMPORT_REJECTED',
          import: { uuid: 'imp-2', status: 'REJECTED', error_count: 2 },
          errors: [
            { row: 7, column: 'E', header: 'Incineración · Veolia / Aceite usado', code: 'NEGATIVE', message: 'No puede ser negativo.' },
            { row: 9, column: 'F', header: 'Incineración · Veolia / Trapos', code: 'LOCKED_CELL', message: 'La celda está bloqueada.' },
          ],
        }
      )
    )
    renderPanel()
    choose(xlsx())
    fireEvent.click(screen.getByRole('button', { name: 'Cargar plantilla' }))
    const table = await screen.findByRole('table', { name: 'Errores de la plantilla' })
    expect(screen.getByRole('alert')).toHaveTextContent('Se rechazó la plantilla con 2 errores. El borrador no cambió.')
    const rows = within(table).getAllByRole('row')
    expect(within(rows[0]!).getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual(['Fila', 'Columna', 'Motivo'])
    expect(within(rows[1]!).getAllByRole('cell').map((cell) => cell.textContent)).toEqual([
      '7',
      'E — Incineración · Veolia / Aceite usado',
      'No puede ser negativo.',
    ])
    expect(rows).toHaveLength(3)
    expect(onImported).not.toHaveBeenCalled()
  })

  test('IMPORT_REJECTED con más errores de los listados avisa que se muestran solo los primeros', async () => {
    importMock.mockRejectedValue(
      new ApiValidationError('x', {}, {
        code: 'IMPORT_REJECTED',
        import: { uuid: 'imp-3', status: 'REJECTED', error_count: 250 },
        errors: [{ row: 7, column: 'E', header: null, code: 'X', message: 'Mal.' }],
      })
    )
    renderPanel()
    choose(xlsx())
    fireEvent.click(screen.getByRole('button', { name: 'Cargar plantilla' }))
    expect(await screen.findByText('Se muestran 1 de 250 errores.')).toBeInTheDocument()
    expect(screen.getByRole('cell', { name: 'E' })).toBeInTheDocument()
  })

  test.each(['TEMPLATE_OUTDATED', 'TEMPLATE_OTHER_DISTRIBUTION'])('%s: avisa que debe descargar una plantilla nueva', async (code) => {
    importMock.mockRejectedValue(rejected(code))
    renderPanel()
    choose(xlsx())
    fireEvent.click(screen.getByRole('button', { name: 'Cargar plantilla' }))
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Descargue una plantilla nueva')
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })

  test('INVALID_FILE: muestra el motivo del servidor', async () => {
    importMock.mockRejectedValue(rejected('INVALID_FILE'))
    renderPanel()
    choose(xlsx())
    fireEvent.click(screen.getByRole('button', { name: 'Cargar plantilla' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Mensaje del servidor.')
  })

  test('CONFIRMED_IMMUTABLE: avisa a la pantalla para que recargue', async () => {
    importMock.mockRejectedValue(rejected('CONFIRMED_IMMUTABLE'))
    renderPanel()
    choose(xlsx())
    fireEvent.click(screen.getByRole('button', { name: 'Cargar plantilla' }))
    await waitFor(() => expect(onConfirmedElsewhere).toHaveBeenCalled())
  })

  test('con cambios sin guardar avisa que la carga los reemplaza', () => {
    renderPanel(true)
    expect(screen.getByRole('note')).toHaveTextContent('Hay cambios sin guardar: cargar una plantilla los reemplaza.')
  })
})
