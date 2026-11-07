import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { WasteBulkImportScreen } from './WasteBulkImportScreen'

const importWastesBulkMock = vi.fn()
const downloadWasteBulkImportTemplateMock = vi.fn()
const fetchGeneratorSubgestorRelationshipsMock = vi.fn()
const fetchGeneratorGestorRelationshipsMock = vi.fn()
const searchOrganizationsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    importWastesBulk: (...args: unknown[]) => importWastesBulkMock(...args),
    downloadWasteBulkImportTemplate: (...args: unknown[]) => downloadWasteBulkImportTemplateMock(...args),
    fetchGeneratorSubgestorRelationships: (...args: unknown[]) => fetchGeneratorSubgestorRelationshipsMock(...args),
    fetchGeneratorGestorRelationships: (...args: unknown[]) => fetchGeneratorGestorRelationshipsMock(...args),
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
  }
})

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[] } | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['wastes.create'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 100 }

const linkedGeneratorPage = {
  ...emptyPage,
  data: [{ id: 1, generator_organization: { id: 42, legal_name: 'Distribuidora Ejemplo Uno S.A.S.' } }],
}

// Desde specs/003 la carga solo acepta la plantilla Excel; el contenido no
// importa aquí (la API está mockeada).
function xlsxFile() {
  return new File(['xlsx'], 'residuos.xlsx', {
    type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  })
}

function bulkImportResult(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    created: 1,
    errors: [],
    wastes: [{ id: 9, name: 'Residuo de Prueba', code: null, branch_name: null, waste_danger: null, waste_danger_name: null }],
    ...overrides,
  }
}

async function uploadAndImport() {
  fireEvent.change(await screen.findByLabelText('Archivo Excel'), { target: { files: [xlsxFile()] } })
  fireEvent.click(screen.getByRole('button', { name: 'Cargar Residuos' }))
}

describe('WasteBulkImportScreen', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['wastes.create'] }
    fetchGeneratorSubgestorRelationshipsMock.mockResolvedValue(emptyPage)
    fetchGeneratorGestorRelationshipsMock.mockResolvedValue(emptyPage)
    searchOrganizationsMock.mockResolvedValue(emptyPage)
  })

  afterEach(() => {
    importWastesBulkMock.mockReset()
    downloadWasteBulkImportTemplateMock.mockReset()
    fetchGeneratorSubgestorRelationshipsMock.mockReset()
    fetchGeneratorGestorRelationshipsMock.mockReset()
    searchOrganizationsMock.mockReset()
  })

  test('muestra un mensaje sin el permiso wastes.create', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [] }
    render(<WasteBulkImportScreen />)

    expect(await screen.findByText('No tiene permiso para realizar carga masiva de Residuos.')).toBeInTheDocument()
  })

  // Convención de etiquetas (2026-11-03): el archivo es `required` en
  // WasteBulkImportController y sin él no se puede cargar.
  test('marca con * el archivo Excel', async () => {
    render(<WasteBulkImportScreen />)

    const input = await screen.findByLabelText('Archivo Excel')
    expect(screen.getByText('Archivo Excel', { selector: 'label' })).toHaveAttribute('data-required')
    expect(input).toHaveAttribute('aria-required', 'true')
  })

  test('autoservicio: sube el archivo y llama importWastesBulk sin on_behalf_of cuando no hay Generadores vinculados', async () => {
    importWastesBulkMock.mockResolvedValue(bulkImportResult())
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    await waitFor(() => expect(importWastesBulkMock).toHaveBeenCalledWith(expect.any(File), { onBehalfOfOrganizationId: undefined }))
    // Los residuos de la carga quedan en Borrador, no declarados (spec 003, FR-015).
    expect(await screen.findByText(/residuo\(s\) creado\(s\) en Borrador/)).toBeInTheDocument()
    expect(screen.getByText('Residuo de Prueba')).toBeInTheDocument()
  })

  // Spec 005 (FR-017/FR-018/FR-019): la sede es opcional. Sin sede, el residuo
  // aplica en todas las sedes; con sede, solo en esa.
  test('la columna Sede dice "Todas las sedes" cuando la fila no trae sede, y el nombre cuando sí', async () => {
    importWastesBulkMock.mockResolvedValue(
      bulkImportResult({
        wastes: [
          { id: 9, name: 'Residuo de Prueba', code: null, branch_name: null, waste_danger: null, waste_danger_name: null },
          { id: 10, name: 'Residuo de Planta', code: null, branch_name: 'Planta Norte', waste_danger: null, waste_danger_name: null },
        ],
      }),
    )
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    const general = (await screen.findByText('Residuo de Prueba')).closest('tr') as HTMLElement
    expect(within(general).getByText('Todas las sedes')).toBeInTheDocument()
    const planta = screen.getByText('Residuo de Planta').closest('tr') as HTMLElement
    expect(within(planta).getByText('Planta Norte')).toBeInTheDocument()
  })

  test('el texto de ayuda explica que la sede es opcional', async () => {
    render(<WasteBulkImportScreen />)

    expect(
      await screen.findByText(/sede es opcional: vacía, el residuo aplica en todas las sedes; con sede, solo en esa sede/i)
    ).toBeInTheDocument()
  })

  test('la columna Peligrosidad muestra el nombre completo de la característica, no el código corto', async () => {
    importWastesBulkMock.mockResolvedValue(
      bulkImportResult({
        wastes: [{ id: 9, name: 'Residuo de Prueba', code: null, branch_name: null, waste_danger: 'TOX', waste_danger_name: 'TOXICO' }],
      }),
    )
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(await screen.findByText('TOXICO')).toBeInTheDocument()
    expect(screen.queryByText('TOX')).not.toBeInTheDocument()
  })

  test('cuando hay Generadores vinculados, el selector "Declarar para" aparece y permite declarar a nombre de uno', async () => {
    fetchGeneratorSubgestorRelationshipsMock.mockResolvedValue(linkedGeneratorPage)
    importWastesBulkMock.mockResolvedValue(bulkImportResult())

    render(<WasteBulkImportScreen />)

    fireEvent.change(await screen.findByLabelText('Declarar para'), { target: { value: 'generator' } })
    fireEvent.change(screen.getByLabelText('Generador'), { target: { value: '42' } })
    await uploadAndImport()

    await waitFor(() => expect(importWastesBulkMock).toHaveBeenCalledWith(expect.any(File), { onBehalfOfOrganizationId: 42 }))
  })

  // ECO-419: con más de 100 clientes, el selector solo ofrecía la primera
  // página. Ahora trae todas las páginas de los dos tipos de vínculo.
  test('ECO-419: el selector "Generador" ofrece los clientes de todas las páginas de vínculos', async () => {
    const relationshipPage = (generator: { id: number; legal_name: string }, page: number, lastPage: number) => ({
      data: [{ id: generator.id, is_active: true, generator_organization: generator }],
      current_page: page,
      last_page: lastPage,
      total: lastPage,
      per_page: 100,
    })
    fetchGeneratorSubgestorRelationshipsMock.mockImplementation((params: { page?: number }) =>
      Promise.resolve(
        (params.page ?? 1) === 1
          ? relationshipPage({ id: 101, legal_name: 'Cliente Página Uno' }, 1, 2)
          : relationshipPage({ id: 102, legal_name: 'Cliente Página Dos' }, 2, 2),
      ),
    )
    fetchGeneratorGestorRelationshipsMock.mockImplementation((params: { page?: number }) =>
      Promise.resolve(
        (params.page ?? 1) === 1
          ? relationshipPage({ id: 201, legal_name: 'Cliente Gestor Uno' }, 1, 2)
          : relationshipPage({ id: 202, legal_name: 'Cliente Gestor Dos' }, 2, 2),
      ),
    )

    render(<WasteBulkImportScreen />)
    fireEvent.change(await screen.findByLabelText('Declarar para'), { target: { value: 'generator' } })

    const options = Array.from((screen.getByLabelText('Generador') as HTMLSelectElement).options).map((option) => option.textContent)
    expect(options).toEqual(expect.arrayContaining(['Cliente Página Uno', 'Cliente Página Dos', 'Cliente Gestor Uno', 'Cliente Gestor Dos']))
  })

  test('platform staff exige seleccionar una organización antes de importar', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create'] }

    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(await screen.findByText('Selecciona en nombre de qué organización se ejecuta la carga.')).toBeInTheDocument()
    expect(importWastesBulkMock).not.toHaveBeenCalled()
  })

  test('muestra los errores por fila devueltos por el backend, con su número', async () => {
    importWastesBulkMock.mockResolvedValue(
      bulkImportResult({ created: 0, wastes: [], errors: [{ row: 2, message: "'XYZ' no es un valor válido para categoria_residuo." }] })
    )
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(await screen.findByText("Fila 2: 'XYZ' no es un valor válido para categoria_residuo.")).toBeInTheDocument()
  })

  // El contrato (contracts/api.md) muestra mensajes que ya traen "Fila N:";
  // la pantalla no debe repetirlo.
  test('no repite el número de fila si el mensaje ya lo trae', async () => {
    importWastesBulkMock.mockResolvedValue(
      bulkImportResult({ created: 0, wastes: [], errors: [{ row: 4, message: 'Fila 4: faltan categoria_residuo, cantidad.' }] })
    )
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(await screen.findByText('Fila 4: faltan categoria_residuo, cantidad.')).toBeInTheDocument()
    expect(screen.queryByText(/Fila 4: Fila 4/)).not.toBeInTheDocument()
  })

  test('muestra el error del servidor cuando rechaza el archivo', async () => {
    importWastesBulkMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', {
        file: ['El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.'],
      })
    )
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(
      await screen.findByText('El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.')
    ).toBeInTheDocument()
  })

  // specs/003 US4 / FR-019: la plantilla la arma el backend para la
  // organización elegida; ya no hay plantilla CSV ni tabla de códigos.
  describe('plantilla Excel', () => {
    test('el selector de archivo solo ofrece .xlsx', async () => {
      render(<WasteBulkImportScreen />)

      const input = await screen.findByLabelText('Archivo Excel')
      expect(input).toHaveAttribute('accept', expect.stringContaining('.xlsx'))
      expect(input.getAttribute('accept')).not.toContain('csv')
    })

    test('ya no muestra la tabla de columnas/códigos ni la plantilla CSV', async () => {
      render(<WasteBulkImportScreen />)

      await screen.findByLabelText('Archivo Excel')
      expect(screen.queryByRole('columnheader', { name: 'Columna' })).not.toBeInTheDocument()
      expect(screen.queryByText('codigos_caracteristicas_peligrosidad')).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: /plantilla CSV/ })).not.toBeInTheDocument()
    })

    test('organización propia: descarga la plantilla sin on_behalf_of', async () => {
      downloadWasteBulkImportTemplateMock.mockResolvedValueOnce(undefined)
      render(<WasteBulkImportScreen />)

      fireEvent.click(await screen.findByRole('button', { name: 'Descargar plantilla Excel' }))

      await waitFor(() =>
        expect(downloadWasteBulkImportTemplateMock).toHaveBeenCalledWith({ onBehalfOfOrganizationId: undefined })
      )
    })

    test('Generador vinculado: deshabilitada hasta elegirlo y luego descarga la de ese Generador', async () => {
      fetchGeneratorSubgestorRelationshipsMock.mockResolvedValue(linkedGeneratorPage)
      downloadWasteBulkImportTemplateMock.mockResolvedValueOnce(undefined)
      render(<WasteBulkImportScreen />)

      fireEvent.change(await screen.findByLabelText('Declarar para'), { target: { value: 'generator' } })
      const button = screen.getByRole('button', { name: 'Descargar plantilla Excel' })
      expect(button).toBeDisabled()

      fireEvent.change(screen.getByLabelText('Generador'), { target: { value: '42' } })
      expect(button).toBeEnabled()
      fireEvent.click(button)

      await waitFor(() => expect(downloadWasteBulkImportTemplateMock).toHaveBeenCalledWith({ onBehalfOfOrganizationId: 42 }))
    })

    test('volver a "Mis propios residuos" descarga la plantilla propia', async () => {
      fetchGeneratorSubgestorRelationshipsMock.mockResolvedValue(linkedGeneratorPage)
      downloadWasteBulkImportTemplateMock.mockResolvedValueOnce(undefined)
      render(<WasteBulkImportScreen />)

      fireEvent.change(await screen.findByLabelText('Declarar para'), { target: { value: 'generator' } })
      fireEvent.change(screen.getByLabelText('Generador'), { target: { value: '42' } })
      fireEvent.change(screen.getByLabelText('Declarar para'), { target: { value: 'self' } })
      fireEvent.click(screen.getByRole('button', { name: 'Descargar plantilla Excel' }))

      await waitFor(() =>
        expect(downloadWasteBulkImportTemplateMock).toHaveBeenCalledWith({ onBehalfOfOrganizationId: undefined })
      )
    })

    test('platform staff: deshabilitada hasta elegir la organización y luego descarga la de esa organización', async () => {
      currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create'] }
      searchOrganizationsMock.mockResolvedValue({
        ...emptyPage,
        data: [{ id: 7, legal_name: 'EcoRecicla S.A.S.', tax_id: '900123456' }],
      })
      downloadWasteBulkImportTemplateMock.mockResolvedValueOnce(undefined)
      render(<WasteBulkImportScreen />)

      const button = await screen.findByRole('button', { name: 'Descargar plantilla Excel' })
      expect(button).toBeDisabled()

      fireEvent.focus(screen.getByLabelText('En nombre de'))
      fireEvent.click(await screen.findByRole('button', { name: /EcoRecicla S\.A\.S\./ }, { timeout: 3000 }))

      await waitFor(() => expect(button).toBeEnabled())
      fireEvent.click(button)

      await waitFor(() => expect(downloadWasteBulkImportTemplateMock).toHaveBeenCalledWith({ onBehalfOfOrganizationId: 7 }))
    })

    test('si la descarga falla, muestra el mensaje del servidor', async () => {
      downloadWasteBulkImportTemplateMock.mockRejectedValueOnce(new Error('Tu sesión expiró. Vuelve a iniciar sesión.'))
      render(<WasteBulkImportScreen />)

      fireEvent.click(await screen.findByRole('button', { name: 'Descargar plantilla Excel' }))

      expect(await screen.findByText('Tu sesión expiró. Vuelve a iniciar sesión.')).toBeInTheDocument()
    })
  })
})
