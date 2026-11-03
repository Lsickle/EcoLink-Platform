import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { GeneratorBulkImportScreen } from './GeneratorBulkImportScreen'

const importGeneratorsBulkMock = vi.fn()
const downloadGeneratorBulkImportTemplateMock = vi.fn()
const searchOrganizationsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    importGeneratorsBulk: (...args: unknown[]) => importGeneratorsBulkMock(...args),
    downloadGeneratorBulkImportTemplate: (...args: unknown[]) => downloadGeneratorBulkImportTemplateMock(...args),
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
  }
})

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[] } | null = {
  id: 1,
  is_platform_staff: false,
  permissions: ['generator_subgestor_relationships.create'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

// La carga solo acepta la plantilla Excel desde 2026-11-02; el contenido no
// importa aquí (la API está mockeada).
function xlsxFile() {
  return new File(['xlsx'], 'generadores.xlsx', {
    type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  })
}

function bulkImportResult(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    created: 1,
    linked_existing: 0,
    errors: [],
    generators: [
      {
        organization_id: 5,
        legal_name: 'Generador X',
        tax_id: '900111222',
        was_existing: false,
        branches_created: 1,
        user_created: true,
        username: 'generador.x',
        temporary_password: 'aB3$xyz9Kq7L',
      },
    ],
    ...overrides,
  }
}

describe('GeneratorBulkImportScreen', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['generator_subgestor_relationships.create'] }
    importGeneratorsBulkMock.mockResolvedValue(bulkImportResult())
    searchOrganizationsMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 10 })
  })

  afterEach(() => {
    importGeneratorsBulkMock.mockReset()
    searchOrganizationsMock.mockReset()
  })

  test('muestra mensaje de acceso denegado sin ninguno de los dos permisos', () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [] }
    render(<GeneratorBulkImportScreen />)

    expect(screen.getByText(/No tiene permiso para realizar carga masiva/)).toBeInTheDocument()
    expect(screen.queryByLabelText('Archivo Excel')).not.toBeInTheDocument()
  })

  test('no muestra el selector "En nombre de" para un tenant admin (Subgestor)', () => {
    render(<GeneratorBulkImportScreen />)

    expect(screen.queryByLabelText('En nombre de')).not.toBeInTheDocument()
    expect(screen.getByLabelText('Archivo Excel')).toBeInTheDocument()
  })

  test('muestra el selector "En nombre de" para platform staff', () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: [] }
    render(<GeneratorBulkImportScreen />)

    expect(screen.getByLabelText('En nombre de')).toBeInTheDocument()
  })

  // Convención de etiquetas (2026-11-03): "En nombre de" (solo staff) y el
  // archivo son `required` en GeneratorBulkImportController y bloquean la carga.
  test('marca con * "En nombre de" y el archivo', () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: [] }
    render(<GeneratorBulkImportScreen />)

    for (const name of ['En nombre de', 'Archivo Excel']) {
      expect(screen.getByText(name, { selector: 'label' })).toHaveAttribute('data-required')
      expect(screen.getByLabelText(name)).toHaveAttribute('aria-required', 'true')
    }
  })

  test('el botón de carga queda deshabilitado sin archivo seleccionado', () => {
    render(<GeneratorBulkImportScreen />)

    expect(screen.getByRole('button', { name: 'Cargar Generadores' })).toBeDisabled()
  })

  test('sube el archivo y muestra el resultado con las credenciales del Generador nuevo', async () => {
    render(<GeneratorBulkImportScreen />)

    fireEvent.change(screen.getByLabelText('Archivo Excel'), { target: { files: [xlsxFile()] } })
    fireEvent.click(screen.getByRole('button', { name: 'Cargar Generadores' }))

    await waitFor(() => expect(importGeneratorsBulkMock).toHaveBeenCalledWith(expect.any(File), expect.objectContaining({})))

    expect(await screen.findByText('Generador X')).toBeInTheDocument()
    expect(screen.getByText('900111222')).toBeInTheDocument()
    expect(screen.getByText('generador.x')).toBeInTheDocument()
    expect(screen.getByText('aB3$xyz9Kq7L')).toBeInTheDocument()
    expect(screen.getByText(/Copia las credenciales de abajo ahora mismo/)).toBeInTheDocument()
  })

  // Para un Generador que ya existía el backend no devuelve su id
  // (especialista-seguridad, hallazgo #1, 2026-11-03): varias filas así no
  // deben pisarse entre sí.
  test('muestra "Vinculado (ya existía)" y sin credenciales cuando el Generador ya existía y ya tenía usuario', async () => {
    const existing = {
      organization_id: null,
      was_existing: true,
      branches_created: 0,
      user_created: false,
      username: null,
      temporary_password: null,
    }
    importGeneratorsBulkMock.mockResolvedValue(
      bulkImportResult({
        created: 0,
        linked_existing: 2,
        generators: [
          { ...existing, legal_name: 'Generador Existente', tax_id: '900999888' },
          { ...existing, legal_name: 'Otro Generador Existente', tax_id: '900999777' },
        ],
      })
    )

    render(<GeneratorBulkImportScreen />)
    fireEvent.change(screen.getByLabelText('Archivo Excel'), { target: { files: [xlsxFile()] } })
    fireEvent.click(screen.getByRole('button', { name: 'Cargar Generadores' }))

    expect(await screen.findAllByText('Vinculado (ya existía)')).toHaveLength(2)
    expect(screen.getByText('Otro Generador Existente')).toBeInTheDocument()
    expect(screen.queryByText(/Copia las credenciales de abajo ahora mismo/)).not.toBeInTheDocument()
  })

  test('muestra la lista de errores por fila', async () => {
    importGeneratorsBulkMock.mockResolvedValue(
      bulkImportResult({ created: 0, linked_existing: 0, generators: [], errors: [{ row: 2, message: 'NIT inválido.' }] })
    )

    render(<GeneratorBulkImportScreen />)
    fireEvent.change(screen.getByLabelText('Archivo Excel'), { target: { files: [xlsxFile()] } })
    fireEvent.click(screen.getByRole('button', { name: 'Cargar Generadores' }))

    expect(await screen.findByText('Fila 2: NIT inválido.')).toBeInTheDocument()
  })

  // Plantilla descargable + tabla de referencia de campos (pedido por el
  // usuario, 2026-08-11). Desde 2026-11-02 la plantilla es un Excel que arma
  // el backend, con listas desplegables de ubicación.
  describe('plantilla descargable y tabla de referencia de campos', () => {
    test('muestra la tabla de referencia con las 13 columnas y su Obligatorio/valores válidos correctos', () => {
      render(<GeneratorBulkImportScreen />)

      expect(screen.getByRole('columnheader', { name: 'Columna' })).toBeInTheDocument()
      for (const column of ['identificacion', 'nombre_sede', 'departamento', 'municipio', 'localidad', 'direccion_sede']) {
        expect(screen.getByText(column)).toBeInTheDocument()
      }
      // Licencia ambiental fuera (decisión del usuario, 2026-11-02): no la
      // diligencia un Generador.
      expect(screen.queryByText('licencia_ambiental')).not.toBeInTheDocument()
      expect(screen.queryByText('fecha_vencimiento_licencia')).not.toBeInTheDocument()
      // Solo NIT, CC y CE (hallazgo C, decisión del usuario 2026-11-03).
      expect(screen.getByText('NIT, CC o CE')).toBeInTheDocument()
      // identificacion, tipo_identificacion, razon_social, correo_organizacion,
      // nombre_sede + la ubicación obligatoria (decisión del usuario,
      // 2026-11-02): departamento, municipio y direccion_sede. La localidad
      // solo se exige en Bogotá.
      expect(screen.getAllByText('Sí')).toHaveLength(8)
      expect(screen.getByText('localidad').closest('tr')).toHaveTextContent('Solo en Bogotá')
    })

    // correo_organizacion requerida SOLO cuando el NIT es de un Generador
    // nuevo (ver GeneratorBulkImportService::assertOrganizationEmailProvided()).
    test('muestra "Sí" en la fila de correo_organizacion de la tabla de columnas', () => {
      render(<GeneratorBulkImportScreen />)

      const row = screen.getByText('correo_organizacion').closest('tr')
      expect(row).not.toBeNull()
      expect(row).toHaveTextContent('Sí')
      expect(row).toHaveTextContent('Obligatorio SOLO cuando el NIT es de un Generador nuevo')
    })

    test('el botón "Descargar plantilla Excel" pide la plantilla al backend', async () => {
      downloadGeneratorBulkImportTemplateMock.mockResolvedValueOnce(undefined)
      render(<GeneratorBulkImportScreen />)

      fireEvent.click(screen.getByRole('button', { name: 'Descargar plantilla Excel' }))

      await waitFor(() => expect(downloadGeneratorBulkImportTemplateMock).toHaveBeenCalledTimes(1))
    })

    test('si la descarga falla, muestra el error', async () => {
      downloadGeneratorBulkImportTemplateMock.mockRejectedValueOnce(new Error('Tu sesión expiró. Vuelve a iniciar sesión.'))
      render(<GeneratorBulkImportScreen />)

      fireEvent.click(screen.getByRole('button', { name: 'Descargar plantilla Excel' }))

      expect(await screen.findByText('Tu sesión expiró. Vuelve a iniciar sesión.')).toBeInTheDocument()
    })

    test('el selector de archivo solo ofrece .xlsx', () => {
      render(<GeneratorBulkImportScreen />)

      expect(screen.getByLabelText('Archivo Excel')).toHaveAttribute('accept', expect.stringContaining('.xlsx'))
      expect(screen.getByLabelText('Archivo Excel').getAttribute('accept')).not.toContain('csv')
    })
  })
})
