import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, RateLimitError } from 'app/lib/api-client'
import type { StorageArea, StorageLayout, StorageLayoutNode, StorageSpace, UpdateStorageAreaParams } from 'app/features/admin/storageLayoutTypes'
import { StorageDesignerScreen } from './StorageDesignerScreen'

const getStorageLayoutMock = vi.fn()
const createStorageFloorMock = vi.fn()
const updateStorageFloorMock = vi.fn()
const deleteStorageFloorMock = vi.fn()
const createStorageAreaMock = vi.fn()
const updateStorageAreaMock = vi.fn()
const deleteStorageAreaMock = vi.fn()

vi.mock('app/features/admin/storageLayoutApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/storageLayoutApi')>()
  return {
    ...actual,
    getStorageLayout: (...args: unknown[]) => getStorageLayoutMock(...args),
    createStorageFloor: (...args: unknown[]) => createStorageFloorMock(...args),
    updateStorageFloor: (...args: unknown[]) => updateStorageFloorMock(...args),
    deleteStorageFloor: (...args: unknown[]) => deleteStorageFloorMock(...args),
    createStorageArea: (...args: unknown[]) => createStorageAreaMock(...args),
    updateStorageArea: (...args: unknown[]) => updateStorageAreaMock(...args),
    deleteStorageArea: (...args: unknown[]) => deleteStorageAreaMock(...args),
  }
})

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ user: { id: 1, permissions: ['storage_areas.read', 'storage_areas.manage'] }, isLoading: false, isAuthorized: true }),
}))

// Lienzo a zoom 1 (jsdom no mide el contenedor): 28 px por metro y 4 m de margen.
const px = (meters: number) => (meters + 4) * 28

function space(id: number, overrides: Partial<StorageSpace> = {}): StorageSpace {
  return {
    id,
    name: `Espacio ${id}`,
    height_m: 5,
    max_capacity: '20000.000',
    capacity_unit: 'KG',
    warn_pct: 70,
    crit_pct: 90,
    area_m2: 240,
    volume_m3: 1200,
    has_stock: false,
    ...overrides,
  }
}

function bodega(overrides: Partial<StorageArea> = {}): StorageArea {
  return {
    id: 7,
    name: 'Bodega RESPEL',
    shape: 'RECT',
    x: 1,
    y: 1,
    length: 20,
    width: 12,
    radius_x: null,
    radius_y: null,
    points: null,
    layout: { space_id: 12 },
    version: 1,
    spaces: [space(12, { name: 'Bodega RESPEL' })],
    ...overrides,
  }
}

const patio: StorageArea = {
  id: 8,
  name: 'Patio de contenedores',
  shape: 'POLYGON',
  x: 1,
  y: 18,
  length: null,
  width: null,
  radius_x: null,
  radius_y: null,
  points: [[0, 0], [10, 0], [10, 6], [0, 6]],
  layout: null,
  version: 1,
  spaces: [space(30, { name: 'Patio de contenedores', max_capacity: 30000, height_m: 6 })],
}

const piscina: StorageArea = {
  id: 9,
  name: 'Piscina de lodos',
  shape: 'ELLIPSE',
  // Centro (contrato: x/y de la elipse es su centro).
  x: 37,
  y: 11,
  length: null,
  width: null,
  radius_x: 6,
  radius_y: 4,
  points: null,
  layout: null,
  version: 1,
  spaces: [space(40, { name: 'Piscina de lodos', capacity_unit: 'L', max_capacity: 120000, height_m: 2 })],
}

function layout(overrides: Partial<StorageLayout> = {}, areas: StorageArea[] = [bodega(), patio, piscina]): StorageLayout {
  return {
    branch: { id: 4, name: 'Planta Mosquera' },
    floors: [
      { id: 1, name: 'Piso 1', sort_order: 1, version: 1, areas },
      { id: 2, name: 'Piso 2', sort_order: 2, version: 1, areas: [] },
    ],
    permissions: { manage: true },
    ...overrides,
  }
}

// Servidor de mentira para el PUT: devuelve el área con ids definitivos y la versión siguiente.
let nextSpaceId = 100
function echoArea(id: number, payload: UpdateStorageAreaParams): StorageArea {
  const ids = new Map<string, number>()
  const spaces = payload.spaces.map((s) => {
    const spaceId = s.id ?? nextSpaceId++
    if (s.key) ids.set(s.key, spaceId)
    return { id: spaceId, name: s.name, height_m: s.height_m, max_capacity: s.max_capacity, capacity_unit: s.capacity_unit, warn_pct: s.warn_pct, crit_pct: s.crit_pct, has_stock: false }
  })
  const mapLayout = (node: StorageLayoutNode): StorageLayoutNode =>
    'dir' in node ? { ...node, a: mapLayout(node.a), b: mapLayout(node.b) } : 'key' in node ? { space_id: ids.get(node.key) as number } : node
  return {
    id,
    name: payload.name,
    shape: payload.radius_x !== null ? 'ELLIPSE' : payload.points !== null ? 'POLYGON' : 'RECT',
    x: payload.x,
    y: payload.y,
    width: payload.width,
    length: payload.length,
    radius_x: payload.radius_x,
    radius_y: payload.radius_y,
    points: payload.points,
    layout: payload.layout ? mapLayout(payload.layout) : null,
    version: payload.expected_version + 1,
    spaces,
  }
}

async function renderScreen(data: StorageLayout = layout()) {
  getStorageLayoutMock.mockResolvedValue(data)
  render(<StorageDesignerScreen branchId="4" />)
  await screen.findByRole('heading', { name: /Áreas de almacenamiento/ })
}

const canvas = () => screen.getByRole('group', { name: /Plano de/ })
const svg = () => canvas() as unknown as SVGSVGElement

function drag(element: Element, to: { x: number; y: number }) {
  fireEvent.pointerDown(element, { pointerId: 1, clientX: 0, clientY: 0, button: 0 })
  fireEvent.pointerMove(svg(), { pointerId: 1, clientX: px(to.x), clientY: px(to.y) })
  fireEvent.pointerUp(svg(), { pointerId: 1, clientX: px(to.x), clientY: px(to.y) })
}

describe('StorageDesignerScreen (spec 026 T012–T014, T016)', () => {
  beforeEach(() => {
    updateStorageAreaMock.mockImplementation(async (id: number, payload: UpdateStorageAreaParams) => echoArea(id, payload))
  })

  afterEach(() => {
    vi.clearAllMocks()
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: 1024 })
  })

  test('spec 026 FR-006 US1-1 muestra pisos, áreas y el plano con sus espacios y cotas', async () => {
    await renderScreen()

    expect(getStorageLayoutMock).toHaveBeenCalledWith('4')
    expect(screen.getByRole('heading', { name: /Áreas de almacenamiento · Planta Mosquera/ })).toBeInTheDocument()
    const piso1 = screen.getByRole('button', { name: /Piso 1/ })
    expect(piso1).toHaveAttribute('aria-current', 'true')
    expect(piso1).toHaveTextContent('3 áreas')
    expect(screen.getByRole('button', { name: /Piso 2/ })).toHaveTextContent('0 áreas')
    expect(within(canvas()).getByRole('button', { name: 'Espacio Bodega RESPEL, 20 × 12 m' })).toBeInTheDocument()
    // El nombre completo como tooltip (la etiqueta se recorta al ancho de la celda).
    expect(within(canvas()).getByRole('button', { name: 'Espacio Bodega RESPEL, 20 × 12 m' }).querySelector('title')).toHaveTextContent('Bodega RESPEL')
    expect(within(canvas()).getByRole('button', { name: /Área Patio de contenedores/ }).querySelector('title')).toHaveTextContent('Patio de contenedores')
    expect(within(canvas()).getByRole('button', { name: /Área Piscina de lodos/ }).querySelector('title')).toHaveTextContent('Piscina de lodos')
    expect(within(canvas()).getByRole('button', { name: /Área Patio de contenedores/ })).toBeInTheDocument()
    expect(within(canvas()).getByRole('button', { name: /Área Piscina de lodos/ })).toBeInTheDocument()
    // Elipse: diámetros como cotas.
    expect(within(canvas()).getByText('12 m')).toBeInTheDocument()
    expect(within(canvas()).getByText('8 m')).toBeInTheDocument()
  })

  test('spec 026 US1-3 US1-4 FR-005 FR-010 divide con un clic, arrastra la línea y guarda al soltar', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('button', { name: 'Dividir vertical' }))
    // Clic a 7,6 m de la esquina del área (x = 1): la línea cae a 8 m.
    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1, clientX: px(8.6), clientY: px(5) })

    expect(screen.getByRole('status')).toHaveTextContent('Línea vertical a 8 m')
    expect(within(canvas()).getByRole('button', { name: 'Espacio Bodega RESPEL oeste, 8 × 12 m' })).toBeInTheDocument()
    expect(within(canvas()).getByRole('button', { name: 'Espacio Bodega RESPEL este, 12 × 12 m' })).toBeInTheDocument()
    // Cotas encadenadas (8 | 12) y el total.
    expect(within(canvas()).getByText('20 m')).toBeInTheDocument()
    expect(updateStorageAreaMock).not.toHaveBeenCalled()

    // Arrastrar la línea hasta los 10 m (x absoluta 11) guarda al soltar.
    const line = within(canvas()).getByRole('slider', { name: 'Línea vertical' })
    expect(line).toHaveAttribute('aria-valuenow', '8')
    drag(line, { x: 11, y: 5 })

    await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))
    const [id, payload] = updateStorageAreaMock.mock.calls[0]
    expect(id).toBe(7)
    expect(payload).toMatchObject({ expected_version: 1, length: 20, width: 12 })
    expect(payload.layout).toMatchObject({ dir: 'V', at: 10, a: { key: expect.stringMatching(/^tmp-/) }, b: { key: expect.stringMatching(/^tmp-/) } })
    // Capacidad repartida por superficie y siguiendo a la línea (10 | 10).
    expect(payload.spaces.map((s: { name: string; max_capacity: number }) => [s.name, s.max_capacity])).toEqual([
      ['Bodega RESPEL oeste', 10000],
      ['Bodega RESPEL este', 10000],
    ])
    // Tras guardar, los espacios quedan con sus ids definitivos y el borrador limpio.
    expect(await screen.findByText('Cambios guardados.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeDisabled()
    expect(within(canvas()).getByRole('button', { name: 'Espacio Bodega RESPEL oeste, 10 × 12 m' })).toBeInTheDocument()

    // Un segundo guardado usa la versión nueva y los ids que asignó el servidor (no duplica espacios).
    drag(within(canvas()).getByRole('slider', { name: 'Línea vertical' }), { x: 9, y: 5 })
    await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(2))
    const second = updateStorageAreaMock.mock.calls[1][1]
    expect(second.expected_version).toBe(2)
    expect(second.layout).toEqual({ dir: 'V', at: 8, a: { space_id: expect.any(Number) }, b: { space_id: expect.any(Number) } })
    expect(second.spaces.every((s: { id: number | null; key: string | null }) => s.id !== null && s.key === null)).toBe(true)
  })

  test('spec 026 US1-5 quitar la línea une los espacios y "Guardar cambios" hace el PUT', async () => {
    await renderScreen(layout({}, [bodega({ layout: { dir: 'V', at: 8, a: { space_id: 12 }, b: { space_id: 13 } }, spaces: [space(12, { name: 'Oeste', max_capacity: 8000 }), space(13, { name: 'Este', max_capacity: 12000 })] })]))

    fireEvent.pointerDown(within(canvas()).getByRole('slider', { name: 'Línea vertical' }), { pointerId: 1 })
    fireEvent.pointerUp(svg(), { pointerId: 1 })
    fireEvent.click(screen.getByRole('button', { name: 'Quitar línea (une los dos espacios)' }))

    expect(within(canvas()).getByRole('button', { name: 'Espacio Oeste, 20 × 12 m' })).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))
    const payload = updateStorageAreaMock.mock.calls[0][1]
    expect(payload.layout).toEqual({ key: expect.stringMatching(/^tmp-/) })
    expect(payload.spaces).toEqual([expect.objectContaining({ id: null, name: 'Oeste', max_capacity: 20000 })])
  })

  test('spec 026 FR-010 un 409 avisa y recarga el diseño', async () => {
    await renderScreen()
    updateStorageAreaMock.mockRejectedValueOnce(new ConflictError('Cambió.', { code: 'AREA_CHANGED', current_version: 2 }))

    fireEvent.click(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }))
    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1 })
    fireEvent.pointerUp(svg(), { pointerId: 1 })
    fireEvent.change(screen.getByLabelText('Capacidad máxima'), { target: { value: '25000' } })
    fireEvent.blur(screen.getByLabelText('Capacidad máxima'))
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Otra persona cambió esta área')
    await waitFor(() => expect(getStorageLayoutMock).toHaveBeenCalledTimes(2))
  })

  test('spec 026 FR-009 T016 un 422 SPACE_HAS_STOCK muestra el motivo con los espacios afectados', async () => {
    await renderScreen()
    updateStorageAreaMock.mockRejectedValueOnce(
      new ApiValidationError('Tiene residuos.', { layout: ['El espacio tiene residuos almacenados.'] }, { code: 'SPACE_HAS_STOCK', space_ids: [12] })
    )

    fireEvent.click(screen.getByRole('button', { name: 'Dividir horizontal' }))
    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1, clientX: px(5), clientY: px(6) })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('El espacio tiene residuos almacenados.')
    expect(alert).toHaveTextContent('Bodega RESPEL')
    // Spec 027 (revisión M1): también protege el residuo que salió hacia un tratamiento sin finalizar.
    expect(alert).toHaveTextContent(
      'Un espacio queda protegido mientras tenga residuos almacenados o residuo que salió hacia un tratamiento sin finalizar (si el tratamiento se anula, regresa a él).'
    )
    // El borrador queda para corregirlo o descartarlo.
    expect(screen.getByRole('button', { name: 'Descartar cambios' })).toBeEnabled()
  })

  test('spec 026 FR-009 en el cliente: un espacio con residuos no se divide ni cambia de unidad', async () => {
    await renderScreen(layout({}, [bodega({ spaces: [space(12, { name: 'Bodega RESPEL', has_stock: true })] })]))

    fireEvent.click(screen.getByRole('button', { name: 'Dividir vertical' }))
    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1, clientX: px(8), clientY: px(5) })
    expect(screen.getByRole('alert')).toHaveTextContent('Este espacio tiene residuos almacenados')

    fireEvent.click(screen.getByRole('button', { name: 'Seleccionar y mover' }))
    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1 })
    fireEvent.pointerUp(svg(), { pointerId: 1 })
    expect(screen.getByRole('radio', { name: 'litros' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Eliminar área' })).toBeDisabled()
  })

  test('spec 026 FR-004 US3-1 US3-2 T014 edita capacidad, unidad y umbrales del espacio con validación', async () => {
    await renderScreen()

    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1 })
    fireEvent.pointerUp(svg(), { pointerId: 1 })

    // US3-2: medidas, superficie y volumen.
    const panel = screen.getByRole('region', { name: 'Propiedades' })
    expect(panel).toHaveTextContent('20 × 12 m')
    expect(panel).toHaveTextContent('240 m²')
    expect(panel).toHaveTextContent('1.200 m³')

    const warn = screen.getByLabelText('Alerta amarilla desde (%)')
    fireEvent.change(warn, { target: { value: '95' } })
    fireEvent.blur(warn)
    expect(within(panel).getByText('La alerta amarilla debe ser menor que la roja, y la roja como máximo 100 %.')).toBeInTheDocument()

    fireEvent.change(warn, { target: { value: '60' } })
    fireEvent.blur(warn)
    fireEvent.change(screen.getByLabelText('Capacidad máxima'), { target: { value: '0' } })
    fireEvent.blur(screen.getByLabelText('Capacidad máxima'))
    expect(within(panel).getByText('La capacidad debe ser mayor que 0.')).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Capacidad máxima'), { target: { value: '15000,5' } })
    fireEvent.blur(screen.getByLabelText('Capacidad máxima'))
    fireEvent.click(screen.getByRole('radio', { name: 'litros' }))
    fireEvent.change(screen.getByLabelText('Nombre del espacio'), { target: { value: 'Cuarto RESPEL' } })
    fireEvent.blur(screen.getByLabelText('Nombre del espacio'))

    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
    await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))
    expect(updateStorageAreaMock.mock.calls[0][1].spaces).toEqual([
      { id: 12, key: null, name: 'Cuarto RESPEL', height_m: 5, max_capacity: 15000.5, capacity_unit: 'L', warn_pct: 60, crit_pct: 90 },
    ])
  })

  test('spec 026 US1-6 no deja reducir el largo por debajo de las divisiones internas', async () => {
    await renderScreen(layout({}, [bodega({ layout: { dir: 'V', at: 8, a: { space_id: 12 }, b: { space_id: 13 } }, spaces: [space(12), space(13)] })]))

    fireEvent.click(screen.getByRole('button', { name: 'Bodega RESPEL' }))
    const length = screen.getByLabelText('Largo (m)')
    fireEvent.change(length, { target: { value: '6' } })
    fireEvent.blur(length)
    expect(screen.getByText('El largo no puede ser menor que 9 m por las divisiones internas.')).toBeInTheDocument()

    fireEvent.change(length, { target: { value: '24' } })
    fireEvent.blur(length)
    expect(within(canvas()).getByRole('button', { name: 'Espacio Espacio 13, 16 × 12 m' })).toBeInTheDocument()
  })

  test('spec 026 FR-002 FR-004 NewAreaDialog crea un área rectangular con umbrales y leyenda en vivo', async () => {
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: /Piso 2/ }))
    createStorageAreaMock.mockResolvedValue(bodega({ id: 50, name: 'Bodega nueva', x: 1, y: 1, layout: { space_id: 60 }, spaces: [space(60, { name: 'Bodega nueva' })] }))

    fireEvent.click(screen.getByRole('button', { name: '+ Rectangular (divisible)' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('Amarilla: 70 % a 90 %')).toBeInTheDocument()
    fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: 'Bodega nueva' } })
    fireEvent.change(within(dialog).getByLabelText('Largo (m)'), { target: { value: '20' } })
    fireEvent.change(within(dialog).getByLabelText('Ancho (m)'), { target: { value: '12' } })
    fireEvent.change(within(dialog).getByLabelText('Alto (m)'), { target: { value: '5' } })
    fireEvent.change(within(dialog).getByLabelText('Capacidad máxima'), { target: { value: '20000' } })
    fireEvent.change(within(dialog).getByLabelText('Alerta amarilla desde (%)'), { target: { value: '90' } })
    fireEvent.change(within(dialog).getByLabelText('Alerta roja desde (%)'), { target: { value: '80' } })
    expect(within(dialog).getByText('Amarilla: 90 % a 80 %')).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
    expect(within(dialog).getByText('La alerta amarilla debe ser menor que la roja, y la roja como máximo 100 %.')).toBeInTheDocument()
    expect(createStorageAreaMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByLabelText('Alerta amarilla desde (%)'), { target: { value: '75' } })
    fireEvent.change(within(dialog).getByLabelText('Alerta roja desde (%)'), { target: { value: '95' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))

    await waitFor(() => expect(createStorageAreaMock).toHaveBeenCalledTimes(1))
    expect(createStorageAreaMock).toHaveBeenCalledWith(2, {
      name: 'Bodega nueva',
      shape: 'RECT',
      x: 1,
      y: 1,
      length: 20,
      width: 12,
      height_m: 5,
      max_capacity: 20000,
      capacity_unit: 'KG',
      warn_pct: 75,
      crit_pct: 95,
    })
    expect(await within(canvas()).findByRole('button', { name: 'Espacio Bodega nueva, 20 × 12 m' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Piso 2/ })).toHaveTextContent('1 área')
  })

  test('spec 026 US2-3 NewAreaDialog de elipse pide diámetros pares y profundidad en litros', async () => {
    await renderScreen()
    createStorageAreaMock.mockResolvedValue(piscina)

    fireEvent.click(screen.getByRole('button', { name: '+ Elipse o círculo' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByRole('radio', { name: 'litros' })).toHaveAttribute('aria-checked', 'true')
    fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: 'Piscina' } })
    fireEvent.change(within(dialog).getByLabelText('Diámetro horizontal (m)'), { target: { value: '11' } })
    fireEvent.change(within(dialog).getByLabelText('Profundidad (m)'), { target: { value: '2' } })
    fireEvent.change(within(dialog).getByLabelText('Capacidad máxima'), { target: { value: '120000' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
    expect(within(dialog).getByText('Usa un número par: el radio se guarda en metros enteros.')).toBeInTheDocument()

    fireEvent.change(within(dialog).getByLabelText('Diámetro horizontal (m)'), { target: { value: '12' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
    await waitFor(() => expect(createStorageAreaMock).toHaveBeenCalledTimes(1))
    // Debajo de la última área del piso (el patio llega a y = 24): rectángulo envolvente desde (1, 27), centro en (7, 31).
    expect(createStorageAreaMock.mock.calls[0][1]).toMatchObject({ shape: 'ELLIPSE', x: 7, y: 31, radius_x: 6, radius_y: 4, capacity_unit: 'L', height_m: 2 })
  })

  test('spec 026 US2-1 US2-2 T013 forma libre: agregar, mover y quitar vértices', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('button', { name: 'Patio de contenedores' }))
    const panel = screen.getByRole('region', { name: 'Propiedades' })
    expect(panel).toHaveTextContent('60 m²')
    expect(within(canvas()).getAllByRole('button', { name: /^Vértice/ })).toHaveLength(4)
    // Medida de cada lado.
    expect(within(canvas()).getAllByText('10 m').length).toBeGreaterThanOrEqual(2)

    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: 'Agregar vértice en el lado 1' }), { pointerId: 1 })
    fireEvent.pointerUp(svg(), { pointerId: 1 })
    expect(within(canvas()).getAllByRole('button', { name: /^Vértice/ })).toHaveLength(5)

    // Mover el vértice nuevo (5, 0) hacia afuera: (5, -2) relativo = (6, 16) absoluto.
    await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))
    drag(within(canvas()).getByRole('button', { name: 'Vértice 2 en (5, 0) m' }), { x: 6, y: 16 })
    await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(2))
    expect(updateStorageAreaMock.mock.calls[1][1]).toMatchObject({ x: 1, y: 16, points: [[0, 2], [5, 0], [10, 2], [10, 8], [0, 8]], layout: null })
    expect(panel).toHaveTextContent('70 m²')

    fireEvent.click(screen.getByRole('button', { name: 'Quitar el vértice seleccionado' }))
    expect(within(canvas()).getAllByRole('button', { name: /^Vértice/ })).toHaveLength(4)
  })

  test('spec 026 US2-3 T013 elipse: el asa cambia el radio y las cotas, y guarda al soltar', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('button', { name: 'Piscina de lodos' }))
    const handle = within(canvas()).getByRole('slider', { name: 'Radio horizontal' })
    // Centro en x = 37: soltar en x = 44 deja un radio de 7 (diámetro 14).
    drag(handle, { x: 44, y: 11 })

    expect(within(canvas()).getByText('14 m')).toBeInTheDocument()
    await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))
    expect(updateStorageAreaMock.mock.calls[0][1]).toMatchObject({ x: 37, y: 11, radius_x: 7, radius_y: 4, points: null, layout: null })
  })

  test('spec 026 FR-012 US4-2 T016 sin permissions.manage todo queda en solo lectura', async () => {
    await renderScreen(layout({ permissions: { manage: false } }))

    expect(screen.getByText(/Solo lectura/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Dividir vertical' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '+ Agregar piso' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar cambios' })).not.toBeInTheDocument()
    expect(within(canvas()).queryByRole('slider')).not.toBeInTheDocument()

    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1 })
    fireEvent.pointerUp(svg(), { pointerId: 1 })
    expect(screen.getByLabelText('Capacidad máxima')).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Eliminar área' })).not.toBeInTheDocument()
  })

  test('spec 026 edge "pantallas pequeñas": en una pantalla angosta se ve en solo lectura con aviso', async () => {
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: 600 })
    await renderScreen()

    expect(screen.getByText(/En pantallas pequeñas el diseño se ve en solo lectura/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Dividir vertical' })).not.toBeInTheDocument()
  })

  test('spec 026 edge "sede sin pisos": invita a crear el primero', async () => {
    await renderScreen(layout({ floors: [] }))
    createStorageFloorMock.mockResolvedValue({ id: 3, name: 'Piso 1', sort_order: 1, version: 1, areas: [] })

    expect(screen.getByText('Esta sede todavía no tiene pisos. Crea el primero para empezar a diseñar.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: '+ Agregar piso' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByLabelText('Nombre del piso')).toHaveValue('Piso 1')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Crear piso' }))

    await waitFor(() => expect(createStorageFloorMock).toHaveBeenCalledWith('4', { name: 'Piso 1' }))
    expect(await screen.findByRole('button', { name: /Piso 1/ })).toHaveAttribute('aria-current', 'true')
  })

  test('spec 026 edge "piso con áreas": no se elimina; uno vacío sí, con confirmación', async () => {
    await renderScreen()
    deleteStorageFloorMock.mockResolvedValue(undefined)

    expect(screen.getByRole('button', { name: 'Eliminar piso' })).toBeDisabled()
    fireEvent.click(screen.getByRole('button', { name: /Piso 2/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar piso' }))
    const confirm = await screen.findByRole('alertdialog')
    fireEvent.click(within(confirm).getByRole('button', { name: 'Eliminar' }))

    await waitFor(() => expect(deleteStorageFloorMock).toHaveBeenCalledWith(2, 1))
    await waitFor(() => expect(screen.queryByRole('button', { name: /Piso 2/ })).not.toBeInTheDocument())
  })

  test('spec 026 FR-001 eliminar un área pide confirmación', async () => {
    await renderScreen()
    deleteStorageAreaMock.mockResolvedValue(undefined)

    fireEvent.click(screen.getByRole('button', { name: 'Piscina de lodos' }))
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar área' }))
    const confirm = await screen.findByRole('alertdialog')
    expect(confirm).toHaveTextContent('Piscina de lodos')
    await act(async () => {
      fireEvent.click(within(confirm).getByRole('button', { name: 'Eliminar' }))
    })

    expect(deleteStorageAreaMock).toHaveBeenCalledWith(9, 1)
    await waitFor(() => expect(within(canvas()).queryByRole('button', { name: /Área Piscina de lodos/ })).not.toBeInTheDocument())
  })

  test('spec 026 edge "sede inactiva": el diseño queda en solo lectura con aviso', async () => {
    await renderScreen(layout({ branch: { id: 4, name: 'Planta Mosquera', is_active: false }, permissions: { manage: false } }))

    expect(screen.getByText('La sede está inactiva: su diseño queda en solo lectura.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Dividir vertical' })).not.toBeInTheDocument()
  })

  test('spec 026 FR-009 la capacidad no queda por debajo de lo almacenado', async () => {
    await renderScreen(layout({}, [bodega({ spaces: [space(12, { name: 'Bodega RESPEL', has_stock: true, stored_quantity: '6000.000' })] })]))

    fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1 })
    fireEvent.pointerUp(svg(), { pointerId: 1 })
    const panel = screen.getByRole('region', { name: 'Propiedades' })
    expect(panel).toHaveTextContent('6.000 kg')

    const capacity = screen.getByLabelText('Capacidad máxima')
    fireEvent.change(capacity, { target: { value: '5000' } })
    fireEvent.blur(capacity)
    expect(within(panel).getByText('La capacidad no puede quedar por debajo de lo almacenado (6.000 kg).')).toBeInTheDocument()

    fireEvent.change(capacity, { target: { value: '7000' } })
    fireEvent.blur(capacity)
    expect(within(panel).queryByText(/por debajo de lo almacenado/)).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeEnabled()
  })

  test('spec 026 límite técnico: medidas hasta 1000 m en el panel y en la ventana de nueva área', async () => {
    await renderScreen()

    fireEvent.click(screen.getByRole('button', { name: 'Bodega RESPEL' }))
    const length = screen.getByLabelText('Largo (m)')
    fireEvent.change(length, { target: { value: '1001' } })
    fireEvent.blur(length)
    expect(screen.getByText('El largo debe estar entre 1 y 1000 m, en metros enteros.')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: '+ Rectangular (divisible)' }))
    const dialog = await screen.findByRole('dialog')
    fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: 'Grande' } })
    fireEvent.change(within(dialog).getByLabelText('Ancho (m)'), { target: { value: '1500' } })
    fireEvent.change(within(dialog).getByLabelText('Capacidad máxima'), { target: { value: '10' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
    expect(within(dialog).getByText('El ancho debe estar entre 1 y 1000 m, en metros enteros.')).toBeInTheDocument()
    expect(createStorageAreaMock).not.toHaveBeenCalled()
  })

  test('spec 026 FR-010 renombrar un piso manda nombre, orden y versión; conserva sus áreas', async () => {
    await renderScreen()
    updateStorageFloorMock.mockResolvedValue({ id: 1, name: 'Planta baja', sort_order: 1, version: 2, areas: [bodega(), patio, piscina] })

    fireEvent.click(screen.getByRole('button', { name: 'Renombrar piso' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByLabelText('Nombre del piso')).toHaveValue('Piso 1')
    fireEvent.change(within(dialog).getByLabelText('Nombre del piso'), { target: { value: 'Planta baja' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar' }))

    await waitFor(() => expect(updateStorageFloorMock).toHaveBeenCalledWith(1, { name: 'Planta baja', sort_order: 1, expected_version: 1 }))
    const floor = await screen.findByRole('button', { name: /Planta baja/ })
    expect(floor).toHaveTextContent('3 áreas')
    expect(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ })).toBeInTheDocument()
  })

  test('spec 026 FR-010 un 409 FLOOR_CHANGED al renombrar avisa y recarga', async () => {
    await renderScreen()
    updateStorageFloorMock.mockRejectedValue(new ConflictError('El piso cambió.', { code: 'FLOOR_CHANGED', current_version: 3 }))

    fireEvent.click(screen.getByRole('button', { name: 'Renombrar piso' }))
    const dialog = await screen.findByRole('dialog')
    fireEvent.change(within(dialog).getByLabelText('Nombre del piso'), { target: { value: 'Otro' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Otra persona cambió este piso')
    await waitFor(() => expect(getStorageLayoutMock).toHaveBeenCalledTimes(2))
  })

  test('spec 026 FR-009 borrar un piso puede rechazarse con SPACE_HAS_STOCK (antes que FLOOR_HAS_AREAS)', async () => {
    await renderScreen()
    deleteStorageFloorMock.mockRejectedValue(
      new ApiValidationError('Tiene residuos.', { spaces: ['Hay espacios con residuos almacenados.'] }, { code: 'SPACE_HAS_STOCK', space_ids: [12] })
    )

    fireEvent.click(screen.getByRole('button', { name: /Piso 2/ }))
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar piso' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Eliminar' }))

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Hay espacios con residuos almacenados.')
    expect(alert).toHaveTextContent('Bodega RESPEL')
    expect(screen.getByRole('button', { name: /Piso 2/ })).toBeInTheDocument()
  })

  describe('revisión de seguridad: un espacio con residuos no cambia de forma (FR-009)', () => {
    const LOCKED = 'Este espacio tiene residuos: su forma no se puede cambiar.'
    const stocked = (id: number, overrides: Partial<StorageSpace> = {}) => space(id, { has_stock: true, stored_quantity: '500.000', ...overrides })

    test('la línea que toca el espacio queda bloqueada; el ancho tampoco cambia; el largo sí si no lo toca', async () => {
      await renderScreen(
        layout({}, [bodega({ layout: { dir: 'V', at: 8, a: { space_id: 12 }, b: { space_id: 13 } }, spaces: [stocked(12, { name: 'Oeste' }), space(13, { name: 'Este' })] })])
      )

      const line = within(canvas()).getByRole('slider', { name: 'Línea vertical' })
      expect(line).toHaveAttribute('aria-disabled', 'true')
      drag(line, { x: 12, y: 5 })
      expect(screen.getByRole('alert')).toHaveTextContent(LOCKED)
      expect(line).toHaveAttribute('aria-valuenow', '8')
      expect(updateStorageAreaMock).not.toHaveBeenCalled()
      expect(screen.getByRole('region', { name: 'Propiedades' })).toHaveTextContent(LOCKED)

      fireEvent.click(screen.getByRole('button', { name: 'Bodega RESPEL' }))
      fireEvent.change(screen.getByLabelText('Ancho (m)'), { target: { value: '14' } })
      fireEvent.blur(screen.getByLabelText('Ancho (m)'))
      expect(within(screen.getByRole('region', { name: 'Propiedades' })).getByText(LOCKED)).toBeInTheDocument()
      fireEvent.change(screen.getByLabelText('Largo (m)'), { target: { value: '24' } })
      fireEvent.blur(screen.getByLabelText('Largo (m)'))
      expect(within(canvas()).getByRole('button', { name: 'Espacio Este, 16 × 12 m' })).toBeInTheDocument()
    })

    test('el alto no puede bajar', async () => {
      await renderScreen(layout({}, [bodega({ spaces: [stocked(12, { name: 'Bodega RESPEL' })] })]))

      fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1 })
      fireEvent.pointerUp(svg(), { pointerId: 1 })
      const height = screen.getByLabelText('Alto (m)')
      fireEvent.change(height, { target: { value: '4' } })
      fireEvent.blur(height)
      expect(screen.getByText('Este espacio tiene residuos: su alto no puede bajar.')).toBeInTheDocument()
      fireEvent.change(height, { target: { value: '6' } })
      fireEvent.blur(height)
      expect(screen.queryByText('Este espacio tiene residuos: su alto no puede bajar.')).not.toBeInTheDocument()
    })

    test('elipse: sin asas ni cambio de diámetros, pero el área completa se traslada', async () => {
      await renderScreen(layout({}, [{ ...piscina, spaces: [stocked(40, { name: 'Piscina de lodos', capacity_unit: 'L' })] }]))

      fireEvent.click(screen.getByRole('button', { name: 'Piscina de lodos', exact: true } as never))
      expect(within(canvas()).queryByRole('slider', { name: 'Radio horizontal' })).not.toBeInTheDocument()
      expect(screen.getByLabelText('Diámetro horizontal (m)')).toBeDisabled()
      expect(screen.getByRole('region', { name: 'Propiedades' })).toHaveTextContent(LOCKED)

      // Arrastrar el cuerpo desde el centro (37, 11) hasta (40, 11).
      const body = within(canvas()).getByRole('button', { name: /Área Piscina de lodos/ })
      fireEvent.pointerDown(body, { pointerId: 1, clientX: px(37), clientY: px(11) })
      fireEvent.pointerMove(svg(), { pointerId: 1, clientX: px(40), clientY: px(11) })
      fireEvent.pointerUp(svg(), { pointerId: 1 })
      await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))
      expect(updateStorageAreaMock.mock.calls[0][1]).toMatchObject({ x: 40, y: 11, radius_x: 6, radius_y: 4 })
    })

    test('polígono: sin vértices ni "+" para editar', async () => {
      await renderScreen(layout({}, [{ ...patio, spaces: [stocked(30, { name: 'Patio de contenedores' })] }]))

      fireEvent.click(screen.getByRole('button', { name: 'Patio de contenedores', exact: true } as never))
      expect(within(canvas()).queryAllByRole('button', { name: /^Vértice/ })).toHaveLength(0)
      expect(within(canvas()).queryAllByRole('button', { name: /^Agregar vértice/ })).toHaveLength(0)
      expect(screen.queryByRole('button', { name: 'Quitar el vértice seleccionado' })).not.toBeInTheDocument()
      expect(screen.getByRole('region', { name: 'Propiedades' })).toHaveTextContent(LOCKED)
    })
  })

  describe('revisión de seguridad: topes y limitador de escrituras', () => {
    test('422 FLOOR_LIMIT al crear un piso', async () => {
      await renderScreen()
      createStorageFloorMock.mockRejectedValue(new ApiValidationError('x', { storage_floor: ['Tope.'] }, { code: 'FLOOR_LIMIT' }))

      fireEvent.click(screen.getByRole('button', { name: '+ Agregar piso' }))
      const dialog = await screen.findByRole('dialog')
      fireEvent.click(within(dialog).getByRole('button', { name: 'Crear piso' }))
      expect(await within(dialog).findByText('La sede ya tiene el máximo de 50 pisos.')).toBeInTheDocument()
    })

    test('422 AREA_LIMIT al crear un área', async () => {
      await renderScreen()
      createStorageAreaMock.mockRejectedValue(new ApiValidationError('x', { storage_area: ['Tope.'] }, { code: 'AREA_LIMIT' }))

      fireEvent.click(screen.getByRole('button', { name: '+ Forma libre (polígono)' }))
      const dialog = await screen.findByRole('dialog')
      fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: 'Patio 2' } })
      fireEvent.change(within(dialog).getByLabelText('Capacidad máxima'), { target: { value: '100' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
      expect(await within(dialog).findByText('El piso ya tiene el máximo de 200 áreas.')).toBeInTheDocument()
    })

    test('429 del limitador al guardar', async () => {
      await renderScreen()
      updateStorageAreaMock.mockRejectedValueOnce(new RateLimitError(30))

      fireEvent.click(screen.getByRole('button', { name: 'Dividir vertical' }))
      fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1, clientX: px(8), clientY: px(5) })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      expect(await screen.findByRole('alert')).toHaveTextContent('Demasiados cambios seguidos: espera 30 segundos e inténtalo de nuevo.')
      expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeEnabled()
    })
  })

  describe('hallazgos del /code-review', () => {
    test('un guardado que termina mientras se sigue editando no deja volver un espacio que el servidor borró', async () => {
      await renderScreen(layout({}, [bodega()]))
      let resolveSave: (area: StorageArea) => void = () => {}
      updateStorageAreaMock.mockImplementationOnce(
        (id: number, payload: UpdateStorageAreaParams) => new Promise<StorageArea>((resolve) => (resolveSave = () => resolve(echoArea(id, payload))))
      )

      // Dividir (el espacio 12 deja de ser hoja) y guardar; el guardado queda en curso.
      fireEvent.click(screen.getByRole('button', { name: 'Dividir vertical' }))
      fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1, clientX: px(9), clientY: px(5) })
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
      await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))

      // Mientras tanto se edita un nombre.
      fireEvent.click(screen.getByRole('button', { name: 'Seleccionar y mover' }))
      fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL oeste,/ }), { pointerId: 1 })
      fireEvent.pointerUp(svg(), { pointerId: 1 })
      fireEvent.change(screen.getByLabelText('Nombre del espacio'), { target: { value: 'Cuarto oeste' } })
      fireEvent.blur(screen.getByLabelText('Nombre del espacio'))

      await act(async () => resolveSave(bodega()))
      expect(await screen.findByText('Cambios guardados.')).toBeInTheDocument()

      // Quitar la línea y guardar: el espacio 12 (borrado por el servidor) no vuelve.
      fireEvent.pointerDown(within(canvas()).getByRole('slider', { name: 'Línea vertical' }), { pointerId: 1 })
      fireEvent.pointerUp(svg(), { pointerId: 1 })
      fireEvent.click(screen.getByRole('button', { name: 'Quitar línea (une los dos espacios)' }))
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))

      await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(2))
      const second = updateStorageAreaMock.mock.calls[1][1] as UpdateStorageAreaParams
      expect(second.expected_version).toBe(2)
      expect(second.spaces.map((s) => s.id)).not.toContain(12)
      expect(second.layout).toEqual({ key: expect.stringMatching(/^tmp-/) })
      expect(second.spaces).toEqual([expect.objectContaining({ id: null, key: expect.stringMatching(/^tmp-/), name: 'Cuarto oeste' })])
    })

    test('la capacidad se escribe con punto de miles y coma decimal', async () => {
      await renderScreen()

      fireEvent.pointerDown(within(canvas()).getByRole('button', { name: /Espacio Bodega RESPEL,/ }), { pointerId: 1 })
      fireEvent.pointerUp(svg(), { pointerId: 1 })
      const capacity = screen.getByLabelText('Capacidad máxima')
      // Se muestra en el mismo formato.
      expect(capacity).toHaveValue('20.000')
      fireEvent.change(capacity, { target: { value: '20.5' } })
      fireEvent.blur(capacity)
      expect(screen.getByText(/punto de miles y coma decimal/)).toBeInTheDocument()
      fireEvent.change(capacity, { target: { value: '1.000,5' } })
      fireEvent.blur(capacity)
      fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }))
      await waitFor(() => expect(updateStorageAreaMock).toHaveBeenCalledTimes(1))
      expect(updateStorageAreaMock.mock.calls[0][1].spaces[0].max_capacity).toBe(1000.5)
    })

    test('NewAreaDialog: capacidad "20.000" son 20000 y el centro de la elipse no pasa de 1000 m', async () => {
      await renderScreen()
      createStorageAreaMock.mockResolvedValue(piscina)

      fireEvent.click(screen.getByRole('button', { name: '+ Elipse o círculo' }))
      const dialog = await screen.findByRole('dialog')
      fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: 'Piscina' } })
      fireEvent.change(within(dialog).getByLabelText('Capacidad máxima'), { target: { value: '20.000' } })
      // Debajo del patio (y = 27): con radio 974 el centro quedaría en 1001.
      fireEvent.change(within(dialog).getByLabelText('Diámetro vertical (m)'), { target: { value: '1948' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
      const field = within(dialog).getByLabelText('Diámetro vertical (m)')
      expect(field).toHaveAttribute('aria-invalid', 'true')
      expect(within(dialog).getByText('El centro de la elipse quedaría a más de 1000 m: usa un diámetro menor.')).toBeInTheDocument()
      expect(createStorageAreaMock).not.toHaveBeenCalled()

      fireEvent.change(within(dialog).getByLabelText('Diámetro vertical (m)'), { target: { value: '8' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
      await waitFor(() => expect(createStorageAreaMock).toHaveBeenCalledTimes(1))
      expect(createStorageAreaMock.mock.calls[0][1]).toMatchObject({ max_capacity: 20000, radius_y: 4 })
    })
  })

  describe('plantas grandes', () => {
    test('el zoom baja hasta el 2 % con pasos multiplicativos', async () => {
      await renderScreen()
      const zoom = screen.getByRole('group', { name: 'Zoom' })
      fireEvent.click(within(zoom).getByRole('button', { name: 'Alejar' }))
      expect(within(zoom).getByRole('button', { name: 'Ajustar al ancho' })).toHaveTextContent('80 %')
      for (let i = 0; i < 25; i++) fireEvent.click(within(zoom).getByRole('button', { name: 'Alejar' }))
      expect(within(zoom).getByRole('button', { name: 'Ajustar al ancho' })).toHaveTextContent('2 %')
      fireEvent.click(within(zoom).getByRole('button', { name: 'Acercar' }))
      expect(within(zoom).getByRole('button', { name: 'Ajustar al ancho' })).toHaveTextContent('2,5 %')
    })

    test('al crear un área el plano se desplaza hasta ella', async () => {
      const scrollTo = vi.fn()
      HTMLElement.prototype.scrollTo = scrollTo as unknown as typeof HTMLElement.prototype.scrollTo
      await renderScreen()
      createStorageAreaMock.mockResolvedValue(bodega({ id: 50, name: 'Lejana', x: 300, y: 280, layout: { space_id: 60 }, spaces: [space(60, { name: 'Lejana' })] }))
      fireEvent.click(screen.getByRole('button', { name: '+ Rectangular (divisible)' }))
      const dialog = await screen.findByRole('dialog')
      fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: 'Lejana' } })
      fireEvent.change(within(dialog).getByLabelText('Capacidad máxima'), { target: { value: '100' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Crear área' }))
      // A 100 %: (300 + 4) × 28 − 48 px.
      await waitFor(() => expect(scrollTo).toHaveBeenCalledWith({ left: 8464, top: 7904, behavior: 'smooth' }))
      expect(within(canvas()).getByRole('button', { name: /Espacio Lejana/ })).toBeInTheDocument()
    })
  })
})
