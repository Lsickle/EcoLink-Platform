import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, RateLimitError } from 'app/lib/api-client'
import type { SpaceContents, StorageInventoryMap, StorageLot, UnplacedRow } from 'app/features/admin/storageInventoryTypes'
import type { StorageArea, StorageSpace } from 'app/features/admin/storageLayoutTypes'
import { StorageInventoryScreen } from './StorageInventoryScreen'

const getStorageInventoryMock = vi.fn()
const getSpaceContentsMock = vi.fn()
const listUnplacedMock = vi.fn()
const searchMock = vi.fn()
const placeLotMock = vi.fn()
const transferMock = vi.fn()
const withdrawMock = vi.fn()
const treatMock = vi.fn()
const spaceMovementsMock = vi.fn()
const placementMovementsMock = vi.fn()
const listExecutionsMock = vi.fn()
const listPendingMock = vi.fn()

vi.mock('app/features/admin/storageInventoryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/storageInventoryApi')>()
  return {
    ...actual,
    getStorageInventory: (...args: unknown[]) => getStorageInventoryMock(...args),
    getSpaceContents: (...args: unknown[]) => getSpaceContentsMock(...args),
    listUnplaced: (...args: unknown[]) => listUnplacedMock(...args),
    searchStorageInventory: (...args: unknown[]) => searchMock(...args),
    placeLot: (...args: unknown[]) => placeLotMock(...args),
    transferPlacement: (...args: unknown[]) => transferMock(...args),
    withdrawPlacement: (...args: unknown[]) => withdrawMock(...args),
    treatPlacement: (...args: unknown[]) => treatMock(...args),
    listSpaceMovements: (...args: unknown[]) => spaceMovementsMock(...args),
    listPlacementMovements: (...args: unknown[]) => placementMovementsMock(...args),
  }
})

vi.mock('app/features/admin/treatmentExecutionsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/treatmentExecutionsApi')>()
  return {
    ...actual,
    listTreatmentExecutions: (...args: unknown[]) => listExecutionsMock(...args),
    listTreatmentPending: (...args: unknown[]) => listPendingMock(...args),
  }
})

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ user: { id: 1, permissions: ['storage_areas.read', 'storage_inventory.operate'] }, isLoading: false, isAuthorized: true }),
}))

// ---------- Datos ----------

const grouped: StorageLot = {
  uuid: 'lot-g',
  lot_uuid: 'lot-g',
  kind: 'GROUPED',
  name: 'Incineración agrupada',
  generator: null,
  service_request: null,
  waste: null,
  generators_count: 3,
  wastes_count: 5,
  weighed_at: '2026-11-20T15:00:00Z',
  received_at: '2026-11-20T15:00:00Z',
  treatment: { id: 3, name: 'Incineración' },
}

const perWaste: StorageLot = {
  ...grouped,
  uuid: 'lot-w',
  lot_uuid: 'lot-w',
  kind: 'PER_WASTE',
  name: 'Aceite usado',
  generator: { id: 10, name: 'Industrias Andinas' },
  service_request: { id: 42, code: 'SR-1' },
  waste: { id: 5, name: 'Aceite usado', code: 'RES-5' },
  generators_count: null,
  wastes_count: null,
  treatment: { id: 4, name: 'Aprovechamiento' },
}

function layoutSpace(id: number, name: string, unit: 'KG' | 'L' = 'KG'): StorageSpace {
  return { id, name, height_m: 4, max_capacity: '1000.000', capacity_unit: unit, warn_pct: 70, crit_pct: 90, area_m2: 96, volume_m3: 384, has_stock: false }
}

const bodega: StorageArea = {
  id: 7,
  name: 'Bodega',
  shape: 'RECT',
  x: 1,
  y: 1,
  length: 20,
  width: 12,
  radius_x: null,
  radius_y: null,
  points: null,
  layout: { dir: 'V', at: 8, a: { space_id: 12 }, b: { space_id: 13 } },
  version: 1,
  spaces: [layoutSpace(12, 'Cuarto A'), layoutSpace(13, 'Cuarto B', 'L')],
}

const mezzanine: StorageArea = { ...bodega, id: 8, name: 'Mezzanine', layout: { space_id: 20 }, spaces: [layoutSpace(20, 'Estantería')] }

function map(overrides: Partial<StorageInventoryMap> = {}): StorageInventoryMap {
  return {
    branch: { id: 34, name: 'Planta Mosquera', is_active: true },
    floors: [
      { id: 1, name: 'Piso 1', sort_order: 1, version: 1, areas: [bodega] },
      { id: 2, name: 'Piso 2', sort_order: 2, version: 1, areas: [mezzanine] },
    ],
    spaces: [
      { id: 12, name: 'Cuarto A', capacity_unit: 'KG', max_capacity: '1000.000', warn_pct: 70, crit_pct: 90, used: '300.000', percent: '30.00', level: 'GREEN', lots_count: 1 },
      { id: 13, name: 'Cuarto B', capacity_unit: 'L', max_capacity: '2000.000', warn_pct: 70, crit_pct: 90, used: '1900.000', percent: '95.00', level: 'RED', lots_count: 1 },
      { id: 20, name: 'Estantería', capacity_unit: 'KG', max_capacity: '500.000', warn_pct: 70, crit_pct: 90, used: '0.000', percent: '0.00', level: 'GREEN', lots_count: 0 },
    ],
    permissions: { operate: true, manage: true },
    ...overrides,
  }
}

const unplaced: UnplacedRow[] = [
  { lot: grouped, treatment: { id: 3, name: 'Incineración' }, received_at: '2026-11-20T15:00:00Z', unplaced_kg: '1245.000' },
  { lot: perWaste, treatment: { id: 4, name: 'Aprovechamiento' }, received_at: '2026-11-21T15:00:00Z', unplaced_kg: '200.000' },
]

function contents(spaceId: number): SpaceContents {
  if (spaceId === 13) {
    return {
      space: { ...map().spaces[1], area: { id: 7, name: 'Bodega' }, floor: { id: 1, name: 'Piso 1' } },
      used: '1900.000',
      free: '100.000',
      items: [{ placement_uuid: 'p-2', lot: perWaste, quantity_kg: '500.000', quantity_l: '1900.000', first_placed_at: '2026-11-22T10:00:00Z', first_placed_by: { name: 'Luis' } }],
    }
  }
  return {
    space: { ...map().spaces[0], area: { id: 7, name: 'Bodega' }, floor: { id: 1, name: 'Piso 1' } },
    used: '300.000',
    free: '700.000',
    items: [{ placement_uuid: 'p-1', lot: grouped, quantity_kg: '300.000', quantity_l: null, first_placed_at: '2026-11-22T10:00:00Z', first_placed_by: { name: 'Ana' } }],
  }
}

// ---------- Ayudas ----------

async function renderScreen(data: StorageInventoryMap = map()) {
  getStorageInventoryMock.mockResolvedValue(data)
  render(<StorageInventoryScreen branchId="34" />)
  await screen.findByRole('heading', { name: /Inventario de almacenamiento · Planta Mosquera/ })
}

const canvas = () => screen.getByRole('group', { name: /Plano de/ })
const space = (name: RegExp) => within(canvas()).getByRole('button', { name })
const unplacedPanel = () => screen.getByRole('region', { name: 'Por ubicar' })

/** Un residuo dentro de la columna de contenido del espacio (no la fila de "Por ubicar"). */
async function contentItem(spaceName: string, name: RegExp) {
  const column = await screen.findByRole('region', { name: `Contenido de ${spaceName}` })
  return within(column).findByRole('listitem', { name })
}

function selectSpace(name: RegExp, multi = false) {
  fireEvent.pointerDown(space(name), { pointerId: 1, button: 0, ctrlKey: multi })
}

/** Arrastre con eventos de puntero propios: presionar, mover más de 4 px y soltar sobre el destino. */
function dragTo(source: Element, target: Element) {
  fireEvent.pointerDown(source, { pointerId: 7, button: 0, clientX: 10, clientY: 10 })
  fireEvent.pointerMove(window, { pointerId: 7, clientX: 80, clientY: 80 })
  fireEvent.pointerUp(target, { pointerId: 7, clientX: 80, clientY: 80 })
}

describe('StorageInventoryScreen (spec 027 T018–T020)', () => {
  beforeEach(() => {
    listUnplacedMock.mockResolvedValue(unplaced)
    getSpaceContentsMock.mockImplementation(async (id: number) => contents(id))
    listExecutionsMock.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 } })
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('spec 027 FR-016 FR-006 US1-1 plano con cada espacio coloreado por nivel y su porcentaje', async () => {
    await renderScreen()

    expect(getStorageInventoryMock).toHaveBeenCalledWith('34')
    expect(screen.getByRole('button', { name: /Piso 1.*área/ })).toHaveAttribute('aria-current', 'true')
    const cuartoA = space(/Espacio Cuarto A, 8 × 12 m, 30 %, normal/)
    expect(cuartoA).toHaveClass('fill-emerald-100')
    expect(space(/Espacio Cuarto B, 12 × 12 m, 95 %, alerta roja/)).toHaveClass('fill-red-200')
    expect(within(canvas()).getByText('30 %')).toBeInTheDocument()
    expect(within(canvas()).getByText('300 / 1.000 kg')).toBeInTheDocument()
    expect(within(canvas()).getByText('1.900 / 2.000 L')).toBeInTheDocument()
  })

  test('spec 027 FR-017 US1-2 Clarification 26 "Por ubicar": agrupado con sus conteos y por residuo con su propio remanente', async () => {
    await renderScreen()

    const panel = unplacedPanel()
    const groupedRow = await within(panel).findByRole('listitem', { name: /Incineración agrupada/ })
    expect(groupedRow).toHaveTextContent('Agrupado · 3 generadores · 5 residuos')
    expect(groupedRow).toHaveTextContent('1.245 kg por ubicar')
    const wasteRow = within(panel).getByRole('listitem', { name: /Aceite usado/ })
    expect(wasteRow).toHaveTextContent('Industrias Andinas · SR-1 · RES-5')
    expect(wasteRow).toHaveTextContent('200 kg por ubicar')
    expect(wasteRow).not.toHaveTextContent('del grupo')
    expect(panel).not.toHaveTextContent('lo pendiente es del grupo')
  })

  test('spec 027 FR-016 US3-3 US3-4 contenido del espacio y columna dividida con selección múltiple', async () => {
    await renderScreen()

    selectSpace(/Espacio Cuarto A/)
    const columnA = await screen.findByRole('region', { name: 'Contenido de Cuarto A' })
    const item = await within(columnA).findByRole('listitem', { name: /Incineración agrupada, 300 kg/ })
    expect(item).toHaveTextContent('Agrupado · 3 generadores · 5 residuos')
    expect(item).toHaveTextContent('Ana')
    expect(columnA).toHaveTextContent('Libre: 700 kg')

    selectSpace(/Espacio Cuarto B/, true)
    const columnB = await screen.findByRole('region', { name: 'Contenido de Cuarto B' })
    expect(within(columnB).getByRole('listitem', { name: /Aceite usado, 500 kg/ })).toHaveTextContent('1.900 L')
    expect(screen.getByRole('region', { name: 'Contenido de Cuarto A' })).toBeInTheDocument()

    // Un clic simple vuelve a un solo espacio.
    selectSpace(/Espacio Cuarto B/)
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Contenido de Cuarto A' })).not.toBeInTheDocument())
  })

  test('spec 027 FR-002 US2-1 arrastrar de Por ubicar a un espacio abre el modal y ubica', async () => {
    await renderScreen()
    placeLotMock.mockResolvedValue({ placement_uuid: 'p-1', unplaced_kg: '945.000' })

    const row = await within(unplacedPanel()).findByRole('listitem', { name: /Incineración agrupada/ })
    dragTo(row, space(/Espacio Cuarto A/))

    const dialog = await screen.findByRole('dialog', { name: 'Ubicar residuo' })
    expect(dialog).toHaveTextContent('Cuarto A')
    expect(dialog).toHaveTextContent('Cupo del destino: 700 kg')
    // Precarga lo que cabe: el mínimo entre lo por ubicar y el cupo.
    expect(within(dialog).getByLabelText('Cantidad (kg)')).toHaveValue('700')
    fireEvent.change(within(dialog).getByLabelText('Cantidad (kg)'), { target: { value: '300' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Ubicar' }))

    await waitFor(() => expect(placeLotMock).toHaveBeenCalledWith({ lot_uuid: 'lot-g', space_id: 12, quantity_kg: 300 }))
    expect(await screen.findByRole('status')).toHaveTextContent('Se ubicaron 300 kg en Cuarto A.')
    await waitFor(() => expect(getStorageInventoryMock).toHaveBeenCalledTimes(2))
    expect(listUnplacedMock).toHaveBeenCalledTimes(2)
  })

  test('spec 027 FR-002 FR-005 US2-2 US2-3 un espacio en litros pide los litros; el rechazo de cupo dice cuánto queda', async () => {
    await renderScreen()
    placeLotMock.mockRejectedValue(new ApiValidationError('x', { quantity_l: ['Sin cupo.'] }, { code: 'CAPACITY_EXCEEDED', free: '100.000', unit: 'L' }))

    dragTo(await within(unplacedPanel()).findByRole('listitem', { name: /Aceite usado/ }), space(/Espacio Cuarto B/))
    const dialog = await screen.findByRole('dialog', { name: 'Ubicar residuo' })
    // Clarification 26: el máximo es el remanente del propio residuo.
    expect(dialog).toHaveTextContent('Máximo 200 kg por ubicar.')
    expect(dialog).not.toHaveTextContent('del grupo')
    fireEvent.change(within(dialog).getByLabelText('Cantidad (kg)'), { target: { value: '150' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Ubicar' }))
    expect(within(dialog).getByText('Indique los litros que entran al espacio.')).toBeInTheDocument()
    expect(placeLotMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByLabelText('Litros que entran'), { target: { value: '140' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Ubicar' }))
    await waitFor(() => expect(placeLotMock).toHaveBeenCalledWith({ lot_uuid: 'lot-w', space_id: 13, quantity_kg: 150, quantity_l: 140 }))
    expect(await within(dialog).findByText('El espacio no tiene cupo suficiente: quedan 100 L.')).toBeInTheDocument()
  })

  test('spec 027 FR-002 alternativa por botón: "Ubicar en…" elige el espacio de una lista', async () => {
    await renderScreen()
    placeLotMock.mockResolvedValue({ placement_uuid: 'p-9', unplaced_kg: '1045.000' })

    const row = await within(unplacedPanel()).findByRole('listitem', { name: /Incineración agrupada/ })
    fireEvent.click(within(row).getByRole('button', { name: 'Ubicar en…' }))
    const dialog = await screen.findByRole('dialog', { name: 'Ubicar residuo' })
    fireEvent.click(within(dialog).getByRole('combobox', { name: 'Espacio de destino' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual([
      'Piso 1 · Bodega · Cuarto A (libre 700 kg)',
      'Piso 1 · Bodega · Cuarto B (libre 100 L)',
      'Piso 2 · Mezzanine · Estantería (libre 500 kg)',
    ])
    const option = within(listbox).getByRole('option', { name: /Estantería/ })
    // Base UI elige con pointerdown + click (mismo patrón que TreatmentPendingScreen.test).
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    await waitFor(() => expect(dialog).toHaveTextContent('Cupo del destino: 500 kg'))
    fireEvent.change(within(dialog).getByLabelText('Cantidad (kg)'), { target: { value: '200' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Ubicar' }))
    await waitFor(() => expect(placeLotMock).toHaveBeenCalledWith({ lot_uuid: 'lot-g', space_id: 20, quantity_kg: 200 }))
  })

  test('spec 027 FR-009 US4-1 US4-3 trasladar arrastrando entre las dos columnas, con los litros del destino', async () => {
    await renderScreen()
    transferMock.mockResolvedValue({ from: {}, to: {} })

    selectSpace(/Espacio Cuarto A/)
    selectSpace(/Espacio Cuarto B/, true)
    const columnA = await screen.findByRole('region', { name: 'Contenido de Cuarto A' })
    const columnB = await screen.findByRole('region', { name: 'Contenido de Cuarto B' })
    dragTo(await within(columnA).findByRole('listitem', { name: /Incineración agrupada/ }), columnB)

    const dialog = await screen.findByRole('dialog', { name: 'Trasladar residuo' })
    expect(dialog).toHaveTextContent('De Cuarto A a Cuarto B')
    expect(within(dialog).queryByLabelText('Litros que salen')).not.toBeInTheDocument()
    fireEvent.change(within(dialog).getByLabelText('Cantidad (kg)'), { target: { value: '100' } })
    fireEvent.change(within(dialog).getByLabelText('Litros que entran'), { target: { value: '90' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Trasladar' }))

    await waitFor(() => expect(transferMock).toHaveBeenCalledWith('p-1', { to_space_id: 13, quantity_kg: 100, quantity_l_in: 90 }))
  })

  test('spec 027 FR-013 US4-4 desde un espacio en litros: si salen todos los kg salen todos los litros', async () => {
    await renderScreen()
    transferMock.mockResolvedValue({ from: {}, to: {} })

    selectSpace(/Espacio Cuarto B/)
    const column = await screen.findByRole('region', { name: 'Contenido de Cuarto B' })
    dragTo(await within(column).findByRole('listitem', { name: /Aceite usado/ }), space(/Espacio Cuarto A/))
    const dialog = await screen.findByRole('dialog', { name: 'Trasladar residuo' })
    expect(within(dialog).getByLabelText('Cantidad (kg)')).toHaveValue('500')
    expect(within(dialog).getByLabelText('Litros que salen')).toHaveValue('1.900')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Trasladar' }))
    await waitFor(() => expect(transferMock).toHaveBeenCalledWith('p-2', { to_space_id: 12, quantity_kg: 500, quantity_l_out: 1900 }))
  })

  test('spec 027 US4-5 soltar en el mismo espacio o fuera de un destino no hace nada', async () => {
    await renderScreen()
    selectSpace(/Espacio Cuarto A/)
    const column = await screen.findByRole('region', { name: 'Contenido de Cuarto A' })
    const item = await within(column).findByRole('listitem', { name: /Incineración agrupada/ })
    dragTo(item, space(/Espacio Cuarto A/))
    dragTo(item, screen.getByRole('heading', { name: /Inventario de almacenamiento/ }))
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  test('spec 027 FR-010 la zona "Tratar" se explica sola: no parece un botón deshabilitado', async () => {
    await renderScreen()
    const zone = screen.getByRole('region', { name: /Tratar/ })
    expect(zone).toHaveTextContent('Arrastre aquí para tratar')
    expect(zone).toHaveAttribute('title', expect.stringMatching(/Arrastre un residuo almacenado[\s\S]*Tratar…/))
    expect(within(zone).queryByRole('button')).not.toBeInTheDocument()
  })

  test('spec 027 FR-010 US5-1 US5-2 arrastrar a "Tratar": tratamiento nuevo o uno en proceso de la misma sede y tratamiento', async () => {
    await renderScreen()
    listExecutionsMock.mockImplementation(async (params: { status: string }) => ({
      data:
        params.status === 'IN_PROGRESS'
          ? [{ uuid: 'trt-7', code: 'TRT-0007', status: { code: 'IN_PROGRESS' }, branch: { id: 34, name: 'Planta Mosquera' }, treatment: { id: 3, name: 'Incineración' }, started_on: '2026-11-20', finished_on: null, total_kg: '100.000', inputs_count: 1 }]
          : [],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
    }))
    treatMock.mockResolvedValue({ execution_uuid: 'trt-9', execution_code: 'TRT-0009' })

    selectSpace(/Espacio Cuarto A/)
    const column = await screen.findByRole('region', { name: 'Contenido de Cuarto A' })
    dragTo(await within(column).findByRole('listitem', { name: /Incineración agrupada/ }), screen.getByRole('region', { name: /Tratar/ }))

    const dialog = await screen.findByRole('dialog', { name: 'Sacar a tratamiento' })
    expect(listExecutionsMock).toHaveBeenCalledWith(expect.objectContaining({ branch_id: 34, treatment_id: 3, status: 'IN_PROGRESS' }))
    const existing = await within(dialog).findByRole('radio', { name: /TRT-0007/ })
    expect(within(dialog).getByRole('radio', { name: 'Tratamiento nuevo' })).toBeChecked()
    fireEvent.change(within(dialog).getByLabelText('Cantidad (kg)'), { target: { value: '200' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Tratar' }))
    await waitFor(() => expect(treatMock).toHaveBeenCalledWith('p-1', { quantity_kg: 200, new: { treatment_id: 3 } }))
    const status = await screen.findByRole('status')
    expect(status).toHaveTextContent('Salieron 200 kg a TRT-0009.')
    expect(within(status).getByRole('link', { name: 'TRT-0009' })).toHaveAttribute('href', '/admin/treatments/executions/trt-9')

    // Con teclado: "Tratar…" y un tratamiento en proceso.
    fireEvent.click(within(await contentItem('Cuarto A', /Incineración agrupada/)).getByRole('button', { name: 'Tratar…' }))
    const second = await screen.findByRole('dialog', { name: 'Sacar a tratamiento' })
    fireEvent.click(await within(second).findByRole('radio', { name: /TRT-0007/ }))
    fireEvent.change(within(second).getByLabelText('Cantidad (kg)'), { target: { value: '50' } })
    fireEvent.click(within(second).getByRole('button', { name: 'Tratar' }))
    await waitFor(() => expect(treatMock).toHaveBeenLastCalledWith('p-1', { quantity_kg: 50, execution_uuid: 'trt-7' }))
    expect(existing).toBeDefined()
  })

  test('spec 027 FR-010 US5-3 el tope del tratamiento se explica', async () => {
    await renderScreen()
    treatMock.mockRejectedValue(new ApiValidationError('x', { quantity_kg: ['Tope.'] }, { code: 'QUANTITY_EXCEEDS_BALANCE', available_kg: '150.000', lot_uuid: 'lot-g' }))

    selectSpace(/Espacio Cuarto A/)
    fireEvent.click(within(await contentItem('Cuarto A', /Incineración agrupada/)).getByRole('button', { name: 'Tratar…' }))
    const dialog = await screen.findByRole('dialog', { name: 'Sacar a tratamiento' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Tratar' }))
    expect(await within(dialog).findByText('El residuo admite como máximo 150 kg en ese tratamiento.')).toBeInTheDocument()
  })

  test('spec 027 FR-012 US7-1 US7-2 merma con justificación y entrega con destino y referencia', async () => {
    await renderScreen()
    withdrawMock.mockResolvedValue({})

    selectSpace(/Espacio Cuarto A/)
    const item = await contentItem('Cuarto A', /Incineración agrupada/)
    fireEvent.click(within(item).getByRole('button', { name: 'Sacar…' }))
    const dialog = await screen.findByRole('dialog', { name: 'Sacar del almacenamiento' })
    expect(dialog).toHaveTextContent('No incluya datos personales.')
    fireEvent.click(within(dialog).getByRole('radio', { name: 'Merma o ajuste' }))
    fireEvent.change(within(dialog).getByLabelText('Cantidad (kg)'), { target: { value: '5' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Registrar salida' }))
    expect(within(dialog).getByText('Escriba la justificación.')).toBeInTheDocument()
    fireEvent.change(within(dialog).getByLabelText('Justificación'), { target: { value: 'Humedad' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Registrar salida' }))
    await waitFor(() => expect(withdrawMock).toHaveBeenCalledWith('p-1', { type: 'SHRINKAGE', quantity_kg: 5, reason: 'Humedad' }))

    fireEvent.click(within(await contentItem('Cuarto A', /Incineración agrupada/)).getByRole('button', { name: 'Sacar…' }))
    const delivery = await screen.findByRole('dialog', { name: 'Sacar del almacenamiento' })
    fireEvent.click(within(delivery).getByRole('radio', { name: 'Entrega a otro gestor' }))
    fireEvent.change(within(delivery).getByLabelText('Cantidad (kg)'), { target: { value: '50' } })
    fireEvent.click(within(delivery).getByRole('button', { name: 'Registrar salida' }))
    expect(within(delivery).getByText('Indique el gestor de destino.')).toBeInTheDocument()
    expect(within(delivery).getByText('Indique la referencia de la entrega.')).toBeInTheDocument()
    fireEvent.change(within(delivery).getByLabelText('Gestor de destino'), { target: { value: 'Ecoaceites S.A.S.' } })
    fireEvent.change(within(delivery).getByLabelText('Referencia'), { target: { value: 'REM-123' } })
    fireEvent.click(within(delivery).getByRole('button', { name: 'Registrar salida' }))
    await waitFor(() =>
      expect(withdrawMock).toHaveBeenLastCalledWith('p-1', { type: 'DELIVERY', quantity_kg: 50, destination: 'Ecoaceites S.A.S.', reference: 'REM-123' })
    )
  })

  test('spec 027 FR-019 US9 historial paginado del espacio y de la estancia', async () => {
    await renderScreen()
    const row = (n: number) => ({
      uuid: `m-${n}`,
      type: 'TRANSFER',
      created_at: '2026-11-22T10:00:00Z',
      user: { name: 'Ana' },
      lot: grouped,
      quantity_kg: '100.000',
      quantity_l_out: null,
      quantity_l_in: '90.000',
      from: { id: 12, name: 'Cuarto A' },
      to: { id: 13, name: 'Cuarto B' },
      execution: null,
      destination: null,
      reference: null,
      reason: null,
      balances: null,
    })
    spaceMovementsMock.mockImplementation(async (_id: number, page?: number) => ({
      data: [row(page ?? 1)],
      meta: { current_page: page ?? 1, last_page: 2, per_page: 50, total: 51 },
    }))

    selectSpace(/Espacio Cuarto A/)
    const column = await screen.findByRole('region', { name: 'Contenido de Cuarto A' })
    fireEvent.click(within(column).getByRole('button', { name: 'Historial del espacio' }))
    const dialog = await screen.findByRole('dialog', { name: 'Historial de Cuarto A' })
    const table = await within(dialog).findByRole('table')
    expect(table).toHaveTextContent('Traslado')
    expect(table).toHaveTextContent('Cuarto A → Cuarto B')
    expect(table).toHaveTextContent('90 L entran')
    expect(dialog).toHaveTextContent('Página 1 de 2')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Siguiente' }))
    await waitFor(() => expect(spaceMovementsMock).toHaveBeenLastCalledWith(12, 2))

    placementMovementsMock.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } })
    fireEvent.keyDown(dialog, { key: 'Escape' })
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    fireEvent.click(within(await contentItem('Cuarto A', /Incineración agrupada/)).getByRole('button', { name: 'Historial' }))
    await waitFor(() => expect(placementMovementsMock).toHaveBeenCalledWith('p-1', 1))
    expect(await screen.findByText('Sin movimientos.')).toBeInTheDocument()
  })

  test('spec 027 FR-018 US3-1 US3-2 el buscador resalta los espacios y cambia de piso', async () => {
    await renderScreen()
    searchMock.mockResolvedValue([
      {
        lot: grouped,
        unplaced_kg: '945.000',
        placements: [
          { placement_uuid: 'p-5', space: { id: 20, name: 'Estantería' }, area: { id: 8, name: 'Mezzanine' }, floor: { id: 2, name: 'Piso 2' }, quantity_kg: '300.000', quantity_l: null },
        ],
      },
    ])

    fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar residuo' }), { target: { value: 'Andinas' } })
    await waitFor(() => expect(searchMock).toHaveBeenCalledWith('34', 'Andinas'))
    const results = await screen.findByRole('region', { name: 'Resultados de la búsqueda' })
    expect(results).toHaveTextContent('Incineración agrupada')
    expect(results).toHaveTextContent('945 kg por ubicar')
    fireEvent.click(within(results).getByRole('button', { name: 'Piso 2 · Mezzanine · Estantería — 300 kg' }))

    expect(screen.getByRole('button', { name: /Piso 2.*área/ })).toHaveAttribute('aria-current', 'true')
    expect(space(/Espacio Estantería/)).toHaveAttribute('data-highlighted', 'true')
    expect(await screen.findByRole('region', { name: 'Contenido de Estantería' })).toBeInTheDocument()
  })

  test('spec 027 FR-022 US1-4 sin permiso de operar: se ve todo pero sin acciones', async () => {
    await renderScreen(map({ permissions: { operate: false, manage: false } }))

    expect(screen.getByText(/Solo consulta/)).toBeInTheDocument()
    const row = await within(unplacedPanel()).findByRole('listitem', { name: /Incineración agrupada/ })
    expect(within(row).queryByRole('button', { name: 'Ubicar en…' })).not.toBeInTheDocument()
    expect(screen.queryByRole('region', { name: /Tratar/ })).not.toBeInTheDocument()
    selectSpace(/Espacio Cuarto A/)
    const item = await contentItem('Cuarto A', /Incineración agrupada/)
    expect(within(item).queryByRole('button', { name: 'Trasladar…' })).not.toBeInTheDocument()
    expect(within(item).getByRole('button', { name: 'Historial' })).toBeInTheDocument()
    dragTo(row, space(/Espacio Cuarto A/))
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  test('spec 027 Clarification 21 sede inactiva: solo salidas', async () => {
    await renderScreen(map({ branch: { id: 34, name: 'Planta Mosquera', is_active: false } }))

    expect(screen.getByText(/La sede está inactiva/)).toBeInTheDocument()
    const row = await within(unplacedPanel()).findByRole('listitem', { name: /Incineración agrupada/ })
    expect(within(row).queryByRole('button', { name: 'Ubicar en…' })).not.toBeInTheDocument()
    selectSpace(/Espacio Cuarto A/)
    const item = await contentItem('Cuarto A', /Incineración agrupada/)
    expect(within(item).queryByRole('button', { name: 'Trasladar…' })).not.toBeInTheDocument()
    expect(within(item).getByRole('button', { name: 'Tratar…' })).toBeInTheDocument()
    expect(within(item).getByRole('button', { name: 'Sacar…' })).toBeInTheDocument()
  })

  test('spec 027 edge "sede sin áreas": invita a diseñarlas y "Por ubicar" sigue visible', async () => {
    await renderScreen(map({ floors: [], spaces: [] }))

    expect(screen.getByText(/Esta sede todavía no tiene áreas de almacenamiento/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Diseñar áreas' })).toHaveAttribute('href', '/admin/branches/34/storage')
    expect(await within(unplacedPanel()).findByRole('listitem', { name: /Incineración agrupada/ })).toBeInTheDocument()
  })

  test('el modal se cierra con Cancelar sin mover nada', async () => {
    await renderScreen()
    dragTo(await within(unplacedPanel()).findByRole('listitem', { name: /Incineración agrupada/ }), space(/Espacio Cuarto A/))
    const dialog = await screen.findByRole('dialog', { name: 'Ubicar residuo' })
    await act(async () => fireEvent.click(within(dialog).getByRole('button', { name: 'Cancelar' })))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(placeLotMock).not.toHaveBeenCalled()
  })

  describe('revisión de seguridad y Clarifications 23 y 25', () => {
    const OVER = 'Ubicado de más: 50 kg — ajústelo con una merma.'

    test('spec 027 Clarification 25 lo ubicado de más se marca en Por ubicar, en el contenido y en la búsqueda', async () => {
      const over = { ...grouped, uuid: 'lot-o', lot_uuid: 'lot-o', name: 'Lodos conciliados', over_placed_kg: '50.000' }
      listUnplacedMock.mockResolvedValue([...unplaced, { lot: over, treatment: { id: 3, name: 'Incineración' }, received_at: null, unplaced_kg: '0.000' }])
      getSpaceContentsMock.mockImplementation(async (id: number) => {
        const data = contents(id)
        return { ...data, items: data.items.map((item) => ({ ...item, lot: over })) }
      })
      searchMock.mockResolvedValue([{ lot: over, unplaced_kg: '0.000', placements: [] }])
      await renderScreen()

      const row = await within(unplacedPanel()).findByRole('listitem', { name: /Lodos conciliados/ })
      expect(row).toHaveTextContent(OVER)
      // Nada por ubicar: no se ofrece ubicar.
      expect(within(row).queryByRole('button', { name: 'Ubicar en…' })).not.toBeInTheDocument()

      selectSpace(/Espacio Cuarto A/)
      expect(await contentItem('Cuarto A', /Lodos conciliados/)).toHaveTextContent(OVER)

      fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar residuo' }), { target: { value: 'Lodos' } })
      expect(await screen.findByRole('region', { name: 'Resultados de la búsqueda' })).toHaveTextContent(OVER)
    })

    test('spec 027 429 de la búsqueda (30 por minuto)', async () => {
      searchMock.mockRejectedValue(new RateLimitError(20))
      await renderScreen()
      fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar residuo' }), { target: { value: 'Aceite' } })
      expect(await screen.findByText('Demasiadas búsquedas seguidas: espere 20 segundos e inténtelo de nuevo.')).toBeInTheDocument()
    })

    test('spec 027 Clarification 23 con la sede inactiva, "Tratar" exige otra sede activa y lista tratamientos de cualquier sede', async () => {
      // Las sedes elegibles vienen en cada ítem del contenido (sedes activas con el tratamiento habilitado).
      getSpaceContentsMock.mockImplementation(async (id: number) => {
        const data = contents(id)
        return { ...data, items: data.items.map((item) => ({ ...item, eligible_branches: [{ id: 35, name: 'Planta Funza' }] })) }
      })
      await renderScreen(map({ branch: { id: 34, name: 'Planta Mosquera', is_active: false } }))
      treatMock.mockResolvedValue({ execution_uuid: 'trt-9', execution_code: 'TRT-0009' })

      selectSpace(/Espacio Cuarto A/)
      fireEvent.click(within(await contentItem('Cuarto A', /Incineración agrupada/)).getByRole('button', { name: 'Tratar…' }))
      const dialog = await screen.findByRole('dialog', { name: 'Sacar a tratamiento' })
      expect(dialog).toHaveTextContent('La sede de este espacio está inactiva')
      await waitFor(() => expect(listExecutionsMock).toHaveBeenCalled())
      expect(listExecutionsMock.mock.calls[0][0]).not.toHaveProperty('branch_id')
      // Ya no se pagina Pendientes para buscar las sedes.
      expect(listPendingMock).not.toHaveBeenCalled()

      fireEvent.click(within(dialog).getByRole('button', { name: 'Tratar' }))
      expect(within(dialog).getByText('Elija la sede del tratamiento.')).toBeInTheDocument()
      expect(treatMock).not.toHaveBeenCalled()

      fireEvent.click(within(dialog).getByRole('combobox', { name: 'Sede del tratamiento' }))
      const listbox = await screen.findByRole('listbox')
      const option = within(listbox).getByRole('option', { name: 'Planta Funza' })
      await act(async () => {
        fireEvent.pointerDown(option)
        fireEvent.click(option)
      })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Tratar' }))
      await waitFor(() => expect(treatMock).toHaveBeenCalledWith('p-1', { quantity_kg: 300, new: { treatment_id: 3, branch_id: 35 } }))
    })
  })
})
