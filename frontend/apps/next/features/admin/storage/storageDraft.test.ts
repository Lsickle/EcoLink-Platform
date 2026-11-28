import { describe, expect, test } from 'vitest'
import type { StorageArea, StorageSpace } from 'app/features/admin/storageLayoutTypes'
import { areaPayload, draftFromServer, remapLeafUid } from './storageDraft'
import { splitLeaf, type DraftSplit } from './storageGeometry'

function space(id: number, overrides: Partial<StorageSpace> = {}): StorageSpace {
  return {
    id,
    name: `Espacio ${id}`,
    height_m: 5,
    max_capacity: '1000.000',
    capacity_unit: 'KG',
    warn_pct: 70,
    crit_pct: 90,
    area_m2: 10,
    volume_m3: 50,
    has_stock: false,
    ...overrides,
  }
}

function rectArea(overrides: Partial<StorageArea> = {}): StorageArea {
  return {
    id: 7,
    name: 'Bodega RESPEL',
    shape: 'RECT',
    x: 1,
    y: 1,
    width: 12,
    length: 20,
    radius_x: null,
    radius_y: null,
    points: null,
    layout: { dir: 'V', at: 8, a: { space_id: 12 }, b: { space_id: 13 } },
    version: 3,
    spaces: [space(12, { name: 'Líquidos', capacity_unit: 'L', has_stock: true }), space(13, { name: 'Sólidos', max_capacity: 8000 })],
    ...overrides,
  }
}

describe('storageDraft (spec 026)', () => {
  test('spec 026 FR-003 draftFromServer arma el árbol con los espacios del servidor', () => {
    const draft = draftFromServer(rectArea(), 1)
    expect(draft).toMatchObject({ id: 7, floorId: 1, name: 'Bodega RESPEL', shape: 'RECT', x: 1, y: 1, length: 20, width: 12, version: 3, dirty: false })
    const root = draft.root as DraftSplit
    expect(root).toMatchObject({ type: 'split', dir: 'V', at: 8 })
    expect(root.a).toEqual({
      type: 'leaf',
      uid: 's-12',
      spaceId: 12,
      name: 'Líquidos',
      heightM: 5,
      capacity: 1000,
      unit: 'L',
      warnPct: 70,
      critPct: 90,
      hasStock: true,
      stored: 0,
    })
    expect(root.b).toMatchObject({ uid: 's-13', capacity: 8000 })
  })

  test('spec 026 FR-009 jsonb devuelve las claves de layout reordenadas (a, b, at, dir): se lee por contenido', () => {
    const reordered = JSON.parse('{"a": {"space_id": 12}, "b": {"space_id": 13}, "at": 8, "dir": "V"}')
    const draft = draftFromServer(rectArea({ layout: reordered }), 1)
    expect(draft.root).toMatchObject({ type: 'split', dir: 'V', at: 8, a: { uid: 's-12' }, b: { uid: 's-13' } })
    expect(areaPayload(draft).layout).toEqual({ dir: 'V', at: 8, a: { space_id: 12 }, b: { space_id: 13 } })
  })

  test('spec 026 FR-009 stored_quantity llega como texto y marca el espacio con residuos', () => {
    const draft = draftFromServer(
      rectArea({ layout: { space_id: 12 }, spaces: [space(12, { stored_quantity: '1500.500', has_stock: false })] }),
      1
    )
    expect(draft.root).toMatchObject({ stored: 1500.5, hasStock: true })
    expect(draftFromServer(rectArea({ layout: { space_id: 12 }, spaces: [space(12, { stored_quantity: '0.000' })] }), 1).root).toMatchObject({ stored: 0, hasStock: false })
  })

  test('spec 026 FR-002 elipse: x/y es el centro, en el borrador y en el contrato (como el prototipo y el backend)', () => {
    const ellipse = rectArea({ shape: 'ELLIPSE', x: 7, y: 9, width: null, length: null, radius_x: 6, radius_y: 4, layout: null, spaces: [space(20)] })
    const draft = draftFromServer(ellipse, 1)
    expect(draft).toMatchObject({ x: 7, y: 9, rx: 6, ry: 4 })
    expect(draft.root).toMatchObject({ type: 'leaf', uid: 's-20' })
    const payload = areaPayload(draft)
    expect(payload).toMatchObject({ x: 7, y: 9, radius_x: 6, radius_y: 4, width: null, length: null, points: null, layout: null })
    expect(payload.spaces).toEqual([
      { id: 20, key: null, name: 'Espacio 20', height_m: 5, max_capacity: 1000, capacity_unit: 'KG', warn_pct: 70, crit_pct: 90 },
    ])
  })

  test('spec 026 FR-010 areaPayload manda el documento con expected_version y claves tmp para las hojas nuevas', () => {
    const draft = draftFromServer(rectArea({ layout: { space_id: 13 }, spaces: [space(13, { max_capacity: 20000 })] }), 1)
    const result = splitLeaf(draft.root, '', { x: 0, y: 0, w: 20, h: 12 }, 'V', 8, ['tmp-1', 'tmp-2'])
    if ('error' in result) throw new Error(result.error)
    const payload = areaPayload({ ...draft, root: result.root })
    expect(payload).toEqual({
      expected_version: 3,
      name: 'Bodega RESPEL',
      x: 1,
      y: 1,
      length: 20,
      width: 12,
      radius_x: null,
      radius_y: null,
      points: null,
      layout: { dir: 'V', at: 8, a: { key: 'tmp-1' }, b: { key: 'tmp-2' } },
      spaces: [
        { id: null, key: 'tmp-1', name: 'Espacio 13 oeste', height_m: 5, max_capacity: 8000, capacity_unit: 'KG', warn_pct: 70, crit_pct: 90 },
        { id: null, key: 'tmp-2', name: 'Espacio 13 este', height_m: 5, max_capacity: 12000, capacity_unit: 'KG', warn_pct: 70, crit_pct: 90 },
      ],
    })
  })

  test('spec 026 FR-002 polígono: vértices relativos', () => {
    const poly = rectArea({ shape: 'POLYGON', x: 1, y: 16, width: null, length: null, points: [[0, 0], [16, 0], [16, 5], [0, 5]], layout: null, spaces: [space(30)] })
    const draft = draftFromServer(poly, 2)
    expect(draft.points).toEqual([[0, 0], [16, 0], [16, 5], [0, 5]])
    expect(areaPayload(draft)).toMatchObject({ x: 1, y: 16, points: [[0, 0], [16, 0], [16, 5], [0, 5]], layout: null, width: null, length: null })
  })

  test('spec 026 remapLeafUid conserva la selección cuando el servidor asigna el id definitivo', () => {
    const before = draftFromServer(rectArea({ layout: { dir: 'V', at: 8, a: { space_id: 12 }, b: { key: 'tmp-1' } } as never, spaces: [space(12)] }), 1)
    const after = draftFromServer(rectArea(), 1)
    expect(remapLeafUid(before.root, after.root, 'tmp-1')).toBe('s-13')
    expect(remapLeafUid(before.root, after.root, 'nada')).toBeNull()
  })
})
