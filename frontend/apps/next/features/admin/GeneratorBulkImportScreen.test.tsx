import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, NotFoundError } from 'app/features/admin/api'
import type { GeneratorBulkImport, GeneratorBulkImportItem } from 'app/features/admin/types'
import { GeneratorBulkImportScreen } from './GeneratorBulkImportScreen'

const importGeneratorsBulkMock = vi.fn()
const downloadGeneratorBulkImportTemplateMock = vi.fn()
const searchOrganizationsMock = vi.fn()
const fetchGeneratorBulkImportsMock = vi.fn()
const fetchGeneratorBulkImportMock = vi.fn()
const correctGeneratorBulkImportInvitedEmailMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    importGeneratorsBulk: (...args: unknown[]) => importGeneratorsBulkMock(...args),
    downloadGeneratorBulkImportTemplate: (...args: unknown[]) => downloadGeneratorBulkImportTemplateMock(...args),
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
    fetchGeneratorBulkImports: (...args: unknown[]) => fetchGeneratorBulkImportsMock(...args),
    fetchGeneratorBulkImport: (...args: unknown[]) => fetchGeneratorBulkImportMock(...args),
    correctGeneratorBulkImportInvitedEmail: (...args: unknown[]) => correctGeneratorBulkImportInvitedEmailMock(...args),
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

const UUID = '6f1c2b9e-0000-4000-8000-000000000001'

function item(overrides: Partial<GeneratorBulkImportItem> = {}): GeneratorBulkImportItem {
  return {
    row: 2,
    outcome: 'CREATED',
    legal_name: 'Generador X',
    tax_id: '900111222',
    organization_id: 5,
    branches_created: 1,
    invited_username: 'generador.x',
    invited_email: 'ge***@generadorx.com',
    invitation_status: 'PENDING',
    can_correct_email: true,
    ...overrides,
  }
}

// Recurso `GeneratorBulkImport` de contracts/api.md (spec 001).
function bulkImport(overrides: Partial<GeneratorBulkImport> = {}): GeneratorBulkImport {
  return {
    uuid: UUID,
    status: 'COMPLETED',
    acting_organization: { id: 12, legal_name: 'Subgestor S.A.S.' },
    link_as: null,
    original_filename: 'generadores.xlsx',
    file_available: true,
    total_rows: 3,
    processed_rows: 3,
    created: 1,
    linked_existing: 0,
    error_count: 0,
    failed_at_row: null,
    failure_reason: null,
    created_at: '2026-11-19T15:04:05Z',
    started_at: '2026-11-19T15:04:06Z',
    finished_at: '2026-11-19T15:05:00Z',
    errors: [],
    items: [item()],
    ...overrides,
  }
}

const queued = () =>
  bulkImport({ status: 'QUEUED', total_rows: 0, processed_rows: 0, created: 0, started_at: null, finished_at: null, items: null })

function historyResponse(rows: GeneratorBulkImport[]) {
  return { data: rows.map((row) => ({ ...row, items: undefined })), meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1 } }
}

async function flush() {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(0)
  })
}

async function advance(ms: number) {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms)
  })
}

function upload() {
  fireEvent.change(screen.getByLabelText('Archivo Excel'), { target: { files: [xlsxFile()] } })
  fireEvent.click(screen.getByRole('button', { name: 'Cargar Generadores' }))
}

// Abre una carga desde "Cargas recientes" (FR-009).
async function openFromHistory(row: GeneratorBulkImport) {
  fetchGeneratorBulkImportsMock.mockResolvedValue(historyResponse([row]))
  fetchGeneratorBulkImportMock.mockResolvedValue(row)
  render(<GeneratorBulkImportScreen />)
  const history = await screen.findByRole('region', { name: 'Cargas recientes' })
  fireEvent.click(await within(history).findByRole('button', { name: new RegExp(`de ${row.original_filename}`) }))
  await waitFor(() => expect(fetchGeneratorBulkImportMock).toHaveBeenCalledWith(row.uuid))
}

describe('GeneratorBulkImportScreen', () => {
  beforeEach(() => {
    currentUser = { id: 1, is_platform_staff: false, permissions: ['generator_subgestor_relationships.create'] }
    importGeneratorsBulkMock.mockResolvedValue(queued())
    fetchGeneratorBulkImportsMock.mockResolvedValue(historyResponse([]))
    searchOrganizationsMock.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 10 })
  })

  afterEach(() => {
    importGeneratorsBulkMock.mockReset()
    searchOrganizationsMock.mockReset()
    fetchGeneratorBulkImportsMock.mockReset()
    fetchGeneratorBulkImportMock.mockReset()
    correctGeneratorBulkImportInvitedEmailMock.mockReset()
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

  // Spec 001 FR-020, research R7 (T035): la carga va en cola; la pantalla
  // sondea cada 3 s con la pestaña visible, como el Inicio de la spec 017.
  describe('carga en cola y sondeo (spec 001 FR-020)', () => {
    let visibility: DocumentVisibilityState = 'visible'

    function setVisibility(state: DocumentVisibilityState) {
      visibility = state
      document.dispatchEvent(new Event('visibilitychange'))
    }

    beforeEach(() => {
      vi.useFakeTimers()
      visibility = 'visible'
      Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility })
      importGeneratorsBulkMock.mockResolvedValue(queued())
    })

    afterEach(() => {
      vi.useRealTimers()
    })

    test('al subir muestra "En cola", luego "Procesando N de M filas" y se detiene al terminar', async () => {
      fetchGeneratorBulkImportMock
        .mockResolvedValueOnce(bulkImport({ status: 'PROCESSING', total_rows: 1000, processed_rows: 420, items: null }))
        .mockResolvedValueOnce(bulkImport())
      render(<GeneratorBulkImportScreen />)
      await flush()

      upload()
      await flush()
      expect(importGeneratorsBulkMock).toHaveBeenCalledWith(expect.any(File), expect.objectContaining({}))
      const status = screen.getByRole('region', { name: 'Estado de la carga' })
      expect(within(status).getByText('En cola')).toBeInTheDocument()
      expect(fetchGeneratorBulkImportMock).not.toHaveBeenCalled()

      await advance(2_999)
      expect(fetchGeneratorBulkImportMock).not.toHaveBeenCalled()
      await advance(1)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(1)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledWith(UUID)
      expect(screen.getByText('Procesando 420 de 1000 filas')).toBeInTheDocument()

      await advance(3_000)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(2)
      expect(screen.queryByText(/Procesando \d+ de/)).not.toBeInTheDocument()
      expect(screen.queryByRole('region', { name: 'Estado de la carga' })).not.toBeInTheDocument()
      expect(within(screen.getByRole('region', { name: 'Resultado de la carga' })).getByText('Generador X')).toBeInTheDocument()

      await advance(30_000)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(2)
    })

    test('con la pestaña oculta no sondea y al volver pide de inmediato', async () => {
      fetchGeneratorBulkImportMock.mockResolvedValue(bulkImport({ status: 'PROCESSING', total_rows: 10, processed_rows: 4, items: null }))
      render(<GeneratorBulkImportScreen />)
      await flush()
      upload()
      await flush()

      await act(async () => setVisibility('hidden'))
      await advance(30_000)
      expect(fetchGeneratorBulkImportMock).not.toHaveBeenCalled()

      await act(async () => setVisibility('visible'))
      await advance(0)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(1)
      expect(screen.getByText('Procesando 4 de 10 filas')).toBeInTheDocument()
    })

    test('al desmontar deja de sondear', async () => {
      const { unmount } = render(<GeneratorBulkImportScreen />)
      await flush()
      upload()
      await flush()
      unmount()

      await advance(30_000)
      expect(fetchGeneratorBulkImportMock).not.toHaveBeenCalled()
    })

    // Si la carga deja de existir o de ser visible (404), el sondeo se
    // detiene en vez de seguir preguntando cada 3 s.
    test('un 404 durante el sondeo muestra el mensaje y deja de sondear', async () => {
      fetchGeneratorBulkImportMock.mockRejectedValue(new NotFoundError('La carga masiva no existe.'))
      render(<GeneratorBulkImportScreen />)
      await flush()
      upload()
      await flush()

      await advance(3_000)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(1)
      expect(screen.getByText('La carga masiva no existe.')).toBeInTheDocument()

      await advance(30_000)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(1)
    })

    // Al entrar, una carga sin terminar del historial se puede abrir y
    // retoma su sondeo.
    test('una carga sin terminar del historial se abre y retoma el sondeo', async () => {
      const processing = bulkImport({ status: 'PROCESSING', total_rows: 100, processed_rows: 10, items: null })
      fetchGeneratorBulkImportsMock.mockResolvedValue(historyResponse([processing]))
      fetchGeneratorBulkImportMock.mockResolvedValueOnce(processing).mockResolvedValueOnce(bulkImport())
      render(<GeneratorBulkImportScreen />)
      await flush()

      const history = screen.getByRole('region', { name: 'Cargas recientes' })
      fireEvent.click(within(history).getByRole('button', { name: /Ver avance de generadores\.xlsx/ }))
      await flush()
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(1)
      expect(screen.getByText('Procesando 10 de 100 filas')).toBeInTheDocument()

      await advance(3_000)
      expect(fetchGeneratorBulkImportMock).toHaveBeenCalledTimes(2)
      expect(screen.getByText('Generador X')).toBeInTheDocument()
    })
  })

  // FR-009: historial de los últimos 30 días con fecha, archivo, estado y
  // totales.
  test('"Cargas recientes" lista el historial con archivo, estado y totales', async () => {
    fetchGeneratorBulkImportsMock.mockResolvedValue(
      historyResponse([
        bulkImport({ uuid: 'a', original_filename: 'noviembre.xlsx', created: 380, linked_existing: 30, error_count: 10 }),
        bulkImport({ uuid: 'b', original_filename: 'octubre.xlsx', status: 'FAILED', failure_reason: 'x', failed_at_row: 9 }),
        bulkImport({ uuid: 'c', original_filename: 'hoy.xlsx', status: 'QUEUED' }),
      ])
    )
    render(<GeneratorBulkImportScreen />)

    const history = await screen.findByRole('region', { name: 'Cargas recientes' })
    expect(fetchGeneratorBulkImportsMock).toHaveBeenCalledWith(expect.objectContaining({ page: 1 }))
    // La sección aparece antes de que llegue la respuesta: esperar la fila.
    const november = (await within(history).findByText('noviembre.xlsx')).closest('tr') as HTMLElement
    expect(november).toHaveTextContent('Completada')
    expect(november).toHaveTextContent('380 nuevos')
    expect(november).toHaveTextContent('30 vinculados')
    expect(november).toHaveTextContent('10 con error')
    expect(within(history).getByText('octubre.xlsx').closest('tr')).toHaveTextContent('Fallida')
    expect(within(history).getByText('hoy.xlsx').closest('tr')).toHaveTextContent('En cola')
  })

  // Una carga recién subida se antepone en el historial; la página
  // siguiente del servidor llega corrida una fila y no debe duplicarla.
  test('"Ver más cargas" no duplica una carga que ya está en la lista', async () => {
    const older = bulkImport({ uuid: 'older', original_filename: 'octubre.xlsx' })
    const oldest = bulkImport({ uuid: 'oldest', original_filename: 'septiembre.xlsx' })
    fetchGeneratorBulkImportsMock
      .mockResolvedValueOnce({ ...historyResponse([older]), meta: { current_page: 1, per_page: 1, total: 2, last_page: 2 } })
      .mockResolvedValueOnce({ ...historyResponse([older, oldest]), meta: { current_page: 2, per_page: 1, total: 3, last_page: 2 } })
    render(<GeneratorBulkImportScreen />)
    const history = await screen.findByRole('region', { name: 'Cargas recientes' })

    fireEvent.click(await within(history).findByRole('button', { name: 'Ver más cargas' }))

    await waitFor(() => expect(within(history).getByText('septiembre.xlsx')).toBeInTheDocument())
    expect(within(history).getAllByText('octubre.xlsx')).toHaveLength(1)
  })

  test('sin cargas en el historial lo indica', async () => {
    render(<GeneratorBulkImportScreen />)

    const history = await screen.findByRole('region', { name: 'Cargas recientes' })
    expect(await within(history).findByText(/No hay cargas en los últimos 30 días/)).toBeInTheDocument()
  })

  // FR-006: el resultado conserva lo de hoy (creados, vinculados, errores
  // por fila y detalle por Generador).
  test('abre el resultado completo de una carga terminada', async () => {
    await openFromHistory(
      bulkImport({
        created: 1,
        linked_existing: 1,
        error_count: 1,
        errors: [{ row: 7, message: 'NIT inválido.' }],
        items: [
          item(),
          item({
            row: 5,
            outcome: 'LINKED_EXISTING',
            legal_name: 'Generador Existente',
            tax_id: '800222333',
            organization_id: null,
            branches_created: 0,
            invited_username: null,
            invited_email: null,
            invitation_status: undefined,
            can_correct_email: undefined,
          }),
        ],
      })
    )

    const result = await screen.findByRole('region', { name: 'Resultado de la carga' })
    expect(result).toHaveTextContent('1 Generador(es) nuevo(s)')
    expect(result).toHaveTextContent('1 vinculado(s)')
    expect(result).toHaveTextContent('1 fila(s) con error')
    expect(within(result).getByText('Generador X').closest('tr')).toHaveTextContent('Nuevo')
    expect(within(result).getByText('Generador X').closest('tr')).toHaveTextContent('generador.x')
    expect(within(result).getByText('Generador Existente').closest('tr')).toHaveTextContent('Vinculado (ya existía)')
    expect(within(result).getByText('Fila 7: NIT inválido.')).toBeInTheDocument()
  })

  test('un administrador invitado desactivado muestra "Cuenta inactiva"', async () => {
    await openFromHistory(bulkImport({ items: [item({ invitation_status: 'INACTIVE', can_correct_email: false })] }))

    const result = await screen.findByRole('region', { name: 'Resultado de la carga' })
    expect(within(result).getByText('Generador X').closest('tr')).toHaveTextContent('Cuenta inactiva')
  })

  // FR-021: sin aviso de credenciales ni contraseñas; sí la invitación.
  test('no muestra contraseñas ni el aviso de credenciales, sí "Invitado a" y la invitación de 30 días', async () => {
    await openFromHistory(bulkImport())

    const result = await screen.findByRole('region', { name: 'Resultado de la carga' })
    expect(within(result).getByText('Invitado a ge***@generadorx.com')).toBeInTheDocument()
    expect(result).toHaveTextContent(/recibió una invitación por correo/)
    expect(result).toHaveTextContent(/30 días/)
    expect(screen.queryByText(/Copia las credenciales/)).not.toBeInTheDocument()
    expect(screen.queryByText(/Contraseña/i)).not.toBeInTheDocument()
  })

  test('una carga fallida muestra el motivo y la fila donde se detuvo', async () => {
    await openFromHistory(
      bulkImport({
        status: 'FAILED',
        total_rows: 100,
        processed_rows: 56,
        failed_at_row: 57,
        failure_reason: 'La organización ya no tiene la capacidad para vincular Generadores.',
      })
    )

    const result = await screen.findByRole('region', { name: 'Resultado de la carga' })
    expect(result).toHaveTextContent('Fallida')
    expect(result).toHaveTextContent('La organización ya no tiene la capacidad para vincular Generadores.')
    expect(result).toHaveTextContent('Se detuvo en la fila 57')
    // FR-005: conserva lo procesado.
    expect(within(result).getByText('Generador X')).toBeInTheDocument()
  })

  // FR-023 (aclaración 4): corregir el correo de un administrador pendiente.
  describe('Corregir correo (spec 001 FR-023)', () => {
    const withTwoAdmins = () =>
      bulkImport({
        created: 2,
        items: [
          item(),
          item({
            row: 3,
            legal_name: 'Generador Activo',
            tax_id: '900333444',
            invited_email: 'ac***@activo.com',
            invitation_status: 'ACCEPTED',
            can_correct_email: false,
          }),
        ],
      })

    test('el botón solo aparece con can_correct_email', async () => {
      await openFromHistory(withTwoAdmins())

      const result = await screen.findByRole('region', { name: 'Resultado de la carga' })
      const pending = within(result).getByText('Generador X').closest('tr') as HTMLElement
      const accepted = within(result).getByText('Generador Activo').closest('tr') as HTMLElement
      expect(within(pending).getByRole('button', { name: /Corregir correo/ })).toBeInTheDocument()
      expect(within(accepted).queryByRole('button', { name: /Corregir correo/ })).not.toBeInTheDocument()
      expect(accepted).toHaveTextContent('Aceptada')
    })

    async function openDialog() {
      await openFromHistory(withTwoAdmins())
      const result = await screen.findByRole('region', { name: 'Resultado de la carga' })
      fireEvent.click(within(result).getByRole('button', { name: /Corregir correo/ }))
      return screen.findByRole('dialog')
    }

    test('el campo es obligatorio y valida el formato antes de enviar', async () => {
      const dialog = await openDialog()

      const label = within(dialog).getByText('Nuevo correo del administrador', { selector: 'label' })
      expect(label).toHaveAttribute('data-required')
      const input = within(dialog).getByLabelText('Nuevo correo del administrador')
      expect(input).toHaveAttribute('aria-required', 'true')

      fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar y reenviar' }))
      expect(await within(dialog).findByText('Escribe el correo del administrador.')).toBeInTheDocument()

      fireEvent.change(input, { target: { value: 'no-es-correo' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar y reenviar' }))
      expect(await within(dialog).findByText('Escribe un correo válido.')).toBeInTheDocument()
      expect(correctGeneratorBulkImportInvitedEmailMock).not.toHaveBeenCalled()
    })

    test('muestra el error 422 del servidor', async () => {
      const message = 'No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.'
      correctGeneratorBulkImportInvitedEmailMock.mockRejectedValue(new ApiValidationError(message, { email: [message] }))
      const dialog = await openDialog()

      fireEvent.change(within(dialog).getByLabelText('Nuevo correo del administrador'), { target: { value: 'usado@otra.com' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar y reenviar' }))

      expect(await within(dialog).findByText(message)).toBeInTheDocument()
      expect(correctGeneratorBulkImportInvitedEmailMock).toHaveBeenCalledWith(UUID, 2, 'usado@otra.com')
    })

    test('al guardar actualiza la fila y cierra el diálogo', async () => {
      correctGeneratorBulkImportInvitedEmailMock.mockResolvedValue(item({ invited_email: 'nu***@empresa.com' }))
      const dialog = await openDialog()

      fireEvent.change(within(dialog).getByLabelText('Nuevo correo del administrador'), { target: { value: ' nuevo@empresa.com ' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar y reenviar' }))

      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
      expect(correctGeneratorBulkImportInvitedEmailMock).toHaveBeenCalledWith(UUID, 2, 'nuevo@empresa.com')
      const result = screen.getByRole('region', { name: 'Resultado de la carga' })
      expect(within(result).getByText('Invitado a nu***@empresa.com')).toBeInTheDocument()
      expect(within(result).queryByText('Invitado a ge***@generadorx.com')).not.toBeInTheDocument()
    })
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
