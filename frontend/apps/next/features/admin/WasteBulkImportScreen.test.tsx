import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, NotFoundError } from 'app/features/admin/api'
import type { WasteBulkImport, WasteBulkImportItem } from 'app/features/admin/types'
import { WasteBulkImportScreen } from './WasteBulkImportScreen'

const importWastesBulkMock = vi.fn()
const downloadWasteBulkImportTemplateMock = vi.fn()
const fetchGeneratorSubgestorRelationshipsMock = vi.fn()
const fetchGeneratorGestorRelationshipsMock = vi.fn()
const searchOrganizationsMock = vi.fn()
const fetchWasteBulkImportsMock = vi.fn()
const fetchWasteBulkImportMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    importWastesBulk: (...args: unknown[]) => importWastesBulkMock(...args),
    downloadWasteBulkImportTemplate: (...args: unknown[]) => downloadWasteBulkImportTemplateMock(...args),
    fetchGeneratorSubgestorRelationships: (...args: unknown[]) => fetchGeneratorSubgestorRelationshipsMock(...args),
    fetchGeneratorGestorRelationships: (...args: unknown[]) => fetchGeneratorGestorRelationshipsMock(...args),
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
    fetchWasteBulkImports: (...args: unknown[]) => fetchWasteBulkImportsMock(...args),
    fetchWasteBulkImport: (...args: unknown[]) => fetchWasteBulkImportMock(...args),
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

const UUID = '7a2d3c0f-0000-4000-8000-000000000018'

function item(overrides: Partial<WasteBulkImportItem> = {}): WasteBulkImportItem {
  return { row: 2, waste_id: 9, name: 'Residuo de Prueba', code: null, branch_name: null, waste_danger_name: null, ...overrides }
}

// Recurso `WasteBulkImport` de contracts/api.md (spec 018).
function bulkImport(overrides: Partial<WasteBulkImport> = {}): WasteBulkImport {
  return {
    uuid: UUID,
    status: 'COMPLETED',
    acting_organization: { id: 31, legal_name: 'Generador S.A.S.' },
    original_filename: 'residuos.xlsx',
    file_available: true,
    total_rows: 1,
    processed_rows: 1,
    created: 1,
    error_count: 0,
    failed_at_row: null,
    failure_reason: null,
    created_at: '2026-11-21T15:04:05Z',
    started_at: '2026-11-21T15:04:06Z',
    finished_at: '2026-11-21T15:05:00Z',
    errors: [],
    items: [item()],
    ...overrides,
  }
}

const queued = () =>
  bulkImport({ status: 'QUEUED', total_rows: null, processed_rows: 0, created: 0, started_at: null, finished_at: null, items: null })

function historyResponse(rows: WasteBulkImport[], meta: Partial<{ current_page: number; last_page: number }> = {}) {
  return {
    data: rows.map((row) => ({ ...row, items: undefined, errors: undefined })),
    meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1, ...meta },
  }
}

// Abre una carga desde "Cargas recientes" (FR-011) y espera su detalle.
async function openFromHistory(row: WasteBulkImport) {
  fetchWasteBulkImportsMock.mockResolvedValue(historyResponse([row]))
  fetchWasteBulkImportMock.mockResolvedValue(row)
  render(<WasteBulkImportScreen />)
  const history = await screen.findByRole('region', { name: 'Cargas recientes' })
  fireEvent.click(await within(history).findByRole('button', { name: new RegExp(`de ${row.original_filename}`) }))
  await waitFor(() => expect(fetchWasteBulkImportMock).toHaveBeenCalledWith(row.uuid))
  return screen.findByRole('region', { name: 'Resultado de la carga' })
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
    importWastesBulkMock.mockResolvedValue(queued())
    fetchWasteBulkImportsMock.mockResolvedValue(historyResponse([]))
  })

  afterEach(() => {
    importWastesBulkMock.mockReset()
    downloadWasteBulkImportTemplateMock.mockReset()
    fetchGeneratorSubgestorRelationshipsMock.mockReset()
    fetchGeneratorGestorRelationshipsMock.mockReset()
    searchOrganizationsMock.mockReset()
    fetchWasteBulkImportsMock.mockReset()
    fetchWasteBulkImportMock.mockReset()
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

  // Spec 018: el POST responde 202 con la carga en cola (contracts/api.md).
  test('autoservicio: sube el archivo y llama importWastesBulk sin on_behalf_of cuando no hay Generadores vinculados', async () => {
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    await waitFor(() => expect(importWastesBulkMock).toHaveBeenCalledWith(expect.any(File), { onBehalfOfOrganizationId: undefined }))
    const status = await screen.findByRole('region', { name: 'Estado de la carga' })
    expect(within(status).getByText('En cola')).toBeInTheDocument()
  })

  // Revisión de código spec 018: sin deduplicación entre cargas, un segundo
  // clic con el mismo archivo crearía todos los residuos dos veces.
  test('después de encolar, el archivo se limpia y el botón queda deshabilitado', async () => {
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    await screen.findByRole('region', { name: 'Estado de la carga' })
    expect(screen.getByRole('button', { name: 'Cargar Residuos' })).toBeDisabled()
    expect((screen.getByLabelText('Archivo Excel') as HTMLInputElement).value).toBe('')
    expect(importWastesBulkMock).toHaveBeenCalledTimes(1)
  })

  // Spec 005 (FR-017/FR-018/FR-019): la sede es opcional. Sin sede, el residuo
  // aplica en todas las sedes; con sede, solo en esa.
  test('la columna Sede dice "Todas las sedes" cuando la fila no trae sede, y el nombre cuando sí', async () => {
    const result = await openFromHistory(
      bulkImport({
        created: 2,
        items: [item(), item({ row: 3, waste_id: 10, name: 'Residuo de Planta', branch_name: 'Planta Norte' })],
      })
    )

    const general = (await within(result).findByText('Residuo de Prueba')).closest('tr') as HTMLElement
    expect(within(general).getByText('Todas las sedes')).toBeInTheDocument()
    const planta = within(result).getByText('Residuo de Planta').closest('tr') as HTMLElement
    expect(within(planta).getByText('Planta Norte')).toBeInTheDocument()
  })

  test('el texto de ayuda explica que la sede es opcional', async () => {
    render(<WasteBulkImportScreen />)

    expect(
      await screen.findByText(/sede es opcional: vacía, el residuo aplica en todas las sedes; con sede, solo en esa sede/i)
    ).toBeInTheDocument()
  })

  test('el resultado muestra nombre, código, sede y el nombre completo de la peligrosidad', async () => {
    const result = await openFromHistory(
      bulkImport({ items: [item({ name: 'Aceite usado', code: 'RES-0901', branch_name: 'Planta Norte', waste_danger_name: 'TOXICO' })] })
    )

    for (const header of ['Residuo', 'Código', 'Sede', 'Peligrosidad']) {
      expect(within(result).getByRole('columnheader', { name: header })).toBeInTheDocument()
    }
    const row = (await within(result).findByText('Aceite usado')).closest('tr') as HTMLElement
    expect(row).toHaveTextContent('RES-0901')
    expect(row).toHaveTextContent('Planta Norte')
    expect(row).toHaveTextContent('TOXICO')
    expect(result).toHaveTextContent('1 residuo(s) creado(s) en Borrador')
  })

  test('muestra los errores por fila de la carga terminada, con su número', async () => {
    const result = await openFromHistory(
      bulkImport({
        created: 0,
        error_count: 1,
        items: [],
        errors: [{ row: 2, message: "'XYZ' no es un valor válido para categoria_residuo." }],
      })
    )

    expect(await within(result).findByText("Fila 2: 'XYZ' no es un valor válido para categoria_residuo.")).toBeInTheDocument()
    expect(result).toHaveTextContent('1 fila(s) con error')
  })

  // El contrato (contracts/api.md) muestra mensajes que ya traen "Fila N:";
  // la pantalla no debe repetirlo.
  test('no repite el número de fila si el mensaje ya lo trae', async () => {
    const result = await openFromHistory(
      bulkImport({ created: 0, error_count: 1, items: [], errors: [{ row: 4, message: 'Fila 4: faltan categoria_residuo, cantidad.' }] })
    )

    expect(await within(result).findByText('Fila 4: faltan categoria_residuo, cantidad.')).toBeInTheDocument()
    expect(screen.queryByText(/Fila 4: Fila 4/)).not.toBeInTheDocument()
  })

  // FR-005 / US2: una carga fallida conserva lo creado y dice dónde se detuvo.
  test('una carga fallida muestra el motivo, la fila donde se detuvo y lo ya creado', async () => {
    const result = await openFromHistory(
      bulkImport({
        status: 'FAILED',
        total_rows: 100,
        processed_rows: 56,
        failed_at_row: 57,
        failure_reason: 'La autorización de quien ejecutó la carga cambió.',
      })
    )

    expect(result).toHaveTextContent('Fallida')
    expect(result).toHaveTextContent('La autorización de quien ejecutó la carga cambió.')
    expect(result).toHaveTextContent('Se detuvo en la fila 57')
    expect(within(result).getByText('Residuo de Prueba')).toBeInTheDocument()
    // Sin deduplicación entre cargas (spec 018, Assumptions): no prometer que
    // subir de nuevo el archivo no duplica.
    expect(result).not.toHaveTextContent(/sin duplicarse/)
    expect(result).toHaveTextContent(/se crearán otra vez/)
  })

  // FR-011: historial con fecha, archivo, organización destino, estado y totales.
  test('"Cargas recientes" muestra archivo, organización destino, estado y totales', async () => {
    fetchWasteBulkImportsMock.mockResolvedValue(
      historyResponse([
        bulkImport({ uuid: 'a', original_filename: 'noviembre.xlsx', created: 990, error_count: 10 }),
        bulkImport({ uuid: 'b', original_filename: 'octubre.xlsx', status: 'FAILED', acting_organization: { id: 7, legal_name: 'EcoRecicla S.A.S.' } }),
        bulkImport({ uuid: 'c', original_filename: 'hoy.xlsx', status: 'PROCESSING', total_rows: 1000, processed_rows: 420 }),
      ])
    )
    render(<WasteBulkImportScreen />)

    const history = await screen.findByRole('region', { name: 'Cargas recientes' })
    expect(within(history).getByRole('columnheader', { name: 'Organización' })).toBeInTheDocument()
    // La sección aparece antes de que llegue la respuesta: esperar la fila.
    const november = (await within(history).findByText('noviembre.xlsx')).closest('tr') as HTMLElement
    expect(november).toHaveTextContent('Generador S.A.S.')
    expect(november).toHaveTextContent('Completada')
    expect(november).toHaveTextContent('990 creados')
    expect(november).toHaveTextContent('10 con error')
    const october = within(history).getByText('octubre.xlsx').closest('tr') as HTMLElement
    expect(october).toHaveTextContent('EcoRecicla S.A.S.')
    expect(october).toHaveTextContent('Fallida')
    expect(within(history).getByText('hoy.xlsx').closest('tr')).toHaveTextContent('420 de 1000 filas')
  })

  // FR-015: una carga recién subida se antepone; la página siguiente llega
  // corrida una fila y no debe duplicarla.
  test('"Ver más cargas" no duplica una carga que ya está en la lista', async () => {
    const older = bulkImport({ uuid: 'older', original_filename: 'octubre.xlsx' })
    const oldest = bulkImport({ uuid: 'oldest', original_filename: 'septiembre.xlsx' })
    fetchWasteBulkImportsMock
      .mockResolvedValueOnce(historyResponse([older], { last_page: 2 }))
      .mockResolvedValueOnce(historyResponse([older, oldest], { current_page: 2, last_page: 2 }))
    render(<WasteBulkImportScreen />)
    const history = await screen.findByRole('region', { name: 'Cargas recientes' })

    fireEvent.click(await within(history).findByRole('button', { name: 'Ver más cargas' }))

    expect(await within(history).findByText('septiembre.xlsx')).toBeInTheDocument()
    expect(within(history).getAllByText('octubre.xlsx')).toHaveLength(1)
  })

  test('sin cargas en el historial lo indica', async () => {
    render(<WasteBulkImportScreen />)

    const history = await screen.findByRole('region', { name: 'Cargas recientes' })
    expect(await within(history).findByText(/No hay cargas en los últimos 30 días/)).toBeInTheDocument()
  })

  test('sin el permiso wastes.create no pide el historial', async () => {
    currentUser = { id: 1, is_platform_staff: false, permissions: [] }
    render(<WasteBulkImportScreen />)

    await screen.findByText('No tiene permiso para realizar carga masiva de Residuos.')
    expect(fetchWasteBulkImportsMock).not.toHaveBeenCalled()
  })

  // Contrato: 503 si no se pudo encolar; 422 si la organización destino está inactiva.
  test('muestra el mensaje del 503 cuando no se pudo poner la carga en cola', async () => {
    importWastesBulkMock.mockRejectedValue(new Error('No se pudo poner la carga en cola. Vuelve a subir el archivo.'))
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(await screen.findByText('No se pudo poner la carga en cola. Vuelve a subir el archivo.')).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Estado de la carga' })).not.toBeInTheDocument()
  })

  test('muestra el 422 de una organización destino inactiva', async () => {
    importWastesBulkMock.mockRejectedValue(
      new ApiValidationError('Los datos no son válidos.', {
        on_behalf_of_organization_id: ['La organización seleccionada está inactiva.'],
      })
    )
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(await screen.findByText('La organización seleccionada está inactiva.')).toBeInTheDocument()
  })

  test('muestra el 422 de la organización propia inactiva', async () => {
    importWastesBulkMock.mockRejectedValue(
      new ApiValidationError('Los datos no son válidos.', { organization: ['Tu organización está inactiva.'] })
    )
    render(<WasteBulkImportScreen />)

    await uploadAndImport()

    expect(await screen.findByText('Tu organización está inactiva.')).toBeInTheDocument()
  })

  test('cuando hay Generadores vinculados, el selector "Declarar para" aparece y permite declarar a nombre de uno', async () => {
    fetchGeneratorSubgestorRelationshipsMock.mockResolvedValue(linkedGeneratorPage)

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

  // Staff: el historial se filtra por la organización de "En nombre de".
  test('platform staff: el historial se filtra por "En nombre de"', async () => {
    currentUser = { id: 1, is_platform_staff: true, permissions: ['wastes.create'] }
    searchOrganizationsMock.mockResolvedValue({
      ...emptyPage,
      data: [{ id: 7, legal_name: 'EcoRecicla S.A.S.', tax_id: '900123456' }],
    })
    render(<WasteBulkImportScreen />)

    await waitFor(() =>
      expect(fetchWasteBulkImportsMock).toHaveBeenCalledWith({ page: 1, per_page: 20, on_behalf_of_organization_id: undefined })
    )

    fireEvent.focus(screen.getByLabelText('En nombre de'))
    fireEvent.click(await screen.findByRole('button', { name: /EcoRecicla S\.A\.S\./ }, { timeout: 3000 }))

    await waitFor(() =>
      expect(fetchWasteBulkImportsMock).toHaveBeenLastCalledWith({ page: 1, per_page: 20, on_behalf_of_organization_id: 7 })
    )
  })

  // Spec 018 FR-014 / research R7: avance en pantalla con sondeo cada 3 s y
  // la pestaña visible, como la carga de Generadores (spec 001).
  describe('carga en cola y sondeo (spec 018 FR-014)', () => {
    let visibility: DocumentVisibilityState = 'visible'

    function setVisibility(state: DocumentVisibilityState) {
      visibility = state
      document.dispatchEvent(new Event('visibilitychange'))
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
      fireEvent.click(screen.getByRole('button', { name: 'Cargar Residuos' }))
    }

    beforeEach(() => {
      vi.useFakeTimers()
      visibility = 'visible'
      Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility })
    })

    afterEach(() => {
      vi.useRealTimers()
    })

    test('al subir muestra "En cola", luego "Procesando N de M filas" y al terminar el resultado', async () => {
      fetchWasteBulkImportMock
        .mockResolvedValueOnce(bulkImport({ status: 'PROCESSING', total_rows: 1000, processed_rows: 420, items: null }))
        .mockResolvedValueOnce(
          bulkImport({
            total_rows: 1000,
            processed_rows: 1000,
            created: 999,
            error_count: 1,
            errors: [{ row: 7, message: 'Fila 7: faltan cantidad.' }],
            items: [item({ name: 'Aceite usado', code: 'RES-0901', branch_name: null, waste_danger_name: 'Tóxico' })],
          })
        )
      render(<WasteBulkImportScreen />)
      await flush()

      upload()
      await flush()
      const status = screen.getByRole('region', { name: 'Estado de la carga' })
      expect(within(status).getByText('En cola')).toBeInTheDocument()
      // La carga recién subida aparece en "Cargas recientes".
      const history = screen.getByRole('region', { name: 'Cargas recientes' })
      expect(within(history).getByText('residuos.xlsx')).toBeInTheDocument()
      expect(fetchWasteBulkImportMock).not.toHaveBeenCalled()

      await advance(2_999)
      expect(fetchWasteBulkImportMock).not.toHaveBeenCalled()
      await advance(1)
      expect(fetchWasteBulkImportMock).toHaveBeenCalledWith(UUID)
      expect(screen.getByText('Procesando 420 de 1000 filas')).toBeInTheDocument()

      await advance(3_000)
      expect(screen.queryByRole('region', { name: 'Estado de la carga' })).not.toBeInTheDocument()
      const result = screen.getByRole('region', { name: 'Resultado de la carga' })
      expect(result).toHaveTextContent('999 residuo(s) creado(s) en Borrador')
      const row = within(result).getByText('Aceite usado').closest('tr') as HTMLElement
      expect(row).toHaveTextContent('RES-0901')
      expect(row).toHaveTextContent('Todas las sedes')
      expect(row).toHaveTextContent('Tóxico')
      expect(within(result).getByText('Fila 7: faltan cantidad.')).toBeInTheDocument()
      // El sondeo también actualiza la fila del historial.
      expect(within(history).getByText('residuos.xlsx').closest('tr')).toHaveTextContent('Completada')

      await advance(30_000)
      expect(fetchWasteBulkImportMock).toHaveBeenCalledTimes(2)
    })

    test('con la pestaña oculta no sondea y al volver pide de inmediato', async () => {
      fetchWasteBulkImportMock.mockResolvedValue(bulkImport({ status: 'PROCESSING', total_rows: 10, processed_rows: 4, items: null }))
      render(<WasteBulkImportScreen />)
      await flush()
      upload()
      await flush()

      await act(async () => setVisibility('hidden'))
      await advance(30_000)
      expect(fetchWasteBulkImportMock).not.toHaveBeenCalled()

      await act(async () => setVisibility('visible'))
      await advance(0)
      expect(fetchWasteBulkImportMock).toHaveBeenCalledTimes(1)
      expect(screen.getByText('Procesando 4 de 10 filas')).toBeInTheDocument()
    })

    test('un 404 durante el sondeo muestra el mensaje y deja de sondear', async () => {
      fetchWasteBulkImportMock.mockRejectedValue(new NotFoundError('No se encontró la carga masiva.'))
      render(<WasteBulkImportScreen />)
      await flush()
      upload()
      await flush()

      await advance(3_000)
      expect(screen.getByText('No se encontró la carga masiva.')).toBeInTheDocument()

      await advance(30_000)
      expect(fetchWasteBulkImportMock).toHaveBeenCalledTimes(1)
    })

    test('al desmontar deja de sondear', async () => {
      const { unmount } = render(<WasteBulkImportScreen />)
      await flush()
      upload()
      await flush()
      unmount()

      await advance(30_000)
      expect(fetchWasteBulkImportMock).not.toHaveBeenCalled()
    })

    test('una carga sin terminar del historial se abre y retoma el sondeo', async () => {
      const processing = bulkImport({ status: 'PROCESSING', total_rows: 100, processed_rows: 10, items: null })
      fetchWasteBulkImportsMock.mockResolvedValue(historyResponse([processing]))
      fetchWasteBulkImportMock.mockResolvedValueOnce(processing).mockResolvedValueOnce(bulkImport())
      render(<WasteBulkImportScreen />)
      await flush()

      const history = screen.getByRole('region', { name: 'Cargas recientes' })
      fireEvent.click(within(history).getByRole('button', { name: /Ver avance de residuos\.xlsx/ }))
      await flush()
      expect(screen.getByText('Procesando 10 de 100 filas')).toBeInTheDocument()

      await advance(3_000)
      expect(fetchWasteBulkImportMock).toHaveBeenCalledTimes(2)
      expect(within(screen.getByRole('region', { name: 'Resultado de la carga' })).getByText('Residuo de Prueba')).toBeInTheDocument()
    })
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
