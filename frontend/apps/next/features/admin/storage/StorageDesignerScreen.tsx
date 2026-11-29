'use client'

// Spec 026 (T012–T014, parte web de T016; US1–US4, FR-001–FR-013, research
// R2/R6): diseño de áreas de almacenamiento de una sede. Página aparte a
// pantalla completa (Clarification 9): pisos a la izquierda, plano SVG al
// centro y propiedades a la derecha, portado del prototipo aprobado
// (`.prototipos/editor-almacenamiento.html`).
//
// Guardado (R2): la edición es local; cada área se guarda como documento con
// `PUT storage-areas/{area}` + `expected_version`, con "Guardar cambios" y
// también al soltar una línea, un vértice, un asa o un área arrastrada.
// 409 `AREA_CHANGED` -> aviso y recarga (FR-010). 422 `SPACE_HAS_STOCK` /
// `INVALID_GEOMETRY` / `INVALID_THRESHOLDS` -> su mensaje, el borrador queda.
// Sin `permissions.manage` (FR-012) o en pantalla angosta: solo lectura.
import Link from 'next/link'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Minus, Plus } from 'lucide-react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ForbiddenError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import {
  createStorageArea,
  createStorageFloor,
  deleteStorageArea,
  deleteStorageFloor,
  getStorageLayout,
  storageRejectionOf,
  updateStorageArea,
  updateStorageFloor,
} from 'app/features/admin/storageLayoutApi'
import type { CreateStorageAreaParams, StorageLayout, StorageShape } from 'app/features/admin/storageLayoutTypes'
import { useRequireAuth } from 'app/provider/auth'
import { FloorNameDialog, FloorsPanel, type FloorMeta } from './FloorsPanel'
import { NewAreaDialog } from './NewAreaDialog'
import { RADIUS_ERROR, STOCK_NOTE, SpacePropertiesPanel, measureError, parseWholeMeters, type PanelActions } from './SpacePropertiesPanel'
import { StorageCanvas } from './StorageCanvas'
import { areaPayload, draftFromServer, nextTmpKey, remapLeafUid } from './storageDraft'
import type { CanvasTarget, DragSpec, MeterPoint, Selection, Tool } from './storageEditorTypes'
import {
  CANVAS_MARGIN_M,
  PX_PER_M,
  formatZoom,
  zoomIn,
  zoomOut,
  MAX_SIZE_M,
  areaBounds,
  boundsOverlap,
  canvasExtent,
  findLeafPath,
  fitZoom,
  formatMeters,
  insertVertex,
  layoutLeaves,
  leavesOf,
  minRectSize,
  moveDivider,
  moveVertex,
  nodeAt,
  normalizePolygon,
  polygonArea,
  removeDivider,
  removeVertex,
  replaceAt,
  HEIGHT_LOCKED_MESSAGE,
  SHAPE_LOCKED_MESSAGE,
  changedStockLeaves,
  dividerLocked,
  rectAt,
  spaceArea,
  splitLeaf,
  type AreaDraft,
  type DraftLeaf,
  type DraftNode,
} from './storageGeometry'
import { useNarrowScreen } from './useNarrowScreen'

const CHANGED_MESSAGE = 'Otra persona cambió esta área mientras la editabas. Se cargó la versión vigente; tus cambios sin guardar se descartaron.'
const FLOOR_CHANGED_MESSAGE = 'Otra persona cambió este piso. Se cargó la versión vigente.'
const NOT_FOUND_MESSAGE = 'No se encontró la sede o no tienes acceso a sus áreas de almacenamiento.'
const FORBIDDEN_MESSAGE = 'No tienes permiso para modificar el diseño.'
const FLOOR_LIMIT_MESSAGE = 'La sede ya tiene el máximo de 50 pisos.'
const AREA_LIMIT_MESSAGE = 'El piso ya tiene el máximo de 200 áreas.'
const rateLimitMessage = (seconds: number) => `Demasiados cambios seguidos: espera ${seconds} segundos e inténtalo de nuevo.`
const NOT_DIVISIBLE_MESSAGE = 'Las formas libres y las elipses no se dividen.'
const SPACE_PROTECTED_NOTE =
  'Un espacio queda protegido mientras tenga residuos almacenados o residuo que salió hacia un tratamiento sin finalizar (si el tratamiento se anula, regresa a él).'

const rectOf = (area: AreaDraft) => ({ x: 0, y: 0, w: area.length, h: area.width })

function sortFloors(floors: FloorMeta[]): FloorMeta[] {
  return [...floors].sort((p, q) => p.sort_order - q.sort_order || p.id - q.id)
}

function areaHasStock(area: AreaDraft): boolean {
  return leavesOf(area.root).some((leaf) => leaf.hasStock)
}

export function StorageDesignerScreen({ branchId }: { branchId: string }) {
  const { isAuthorized } = useRequireAuth('storage_areas.read')
  const narrow = useNarrowScreen()

  const [branchName, setBranchName] = useState('')
  const [branchActive, setBranchActive] = useState(true)
  const [canManage, setCanManage] = useState(false)
  const [floors, setFloors] = useState<FloorMeta[]>([])
  const [areas, setAreasState] = useState<AreaDraft[]>([])
  const areasRef = useRef<AreaDraft[]>([])
  const [floorId, setFloorId] = useState<number | null>(null)
  const [selection, setSelection] = useState<Selection | null>(null)
  const [tool, setTool] = useState<Tool>('select')
  const [zoom, setZoom] = useState(1)
  const [notice, setNotice] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [savingCount, setSavingCount] = useState(0)
  const [newAreaShape, setNewAreaShape] = useState<StorageShape | null>(null)
  const [floorDialog, setFloorDialog] = useState<'create' | 'rename' | null>(null)
  const [confirm, setConfirm] = useState<{ kind: 'area'; id: number } | { kind: 'floor'; id: number } | null>(null)
  const canvasBoxRef = useRef<HTMLDivElement | null>(null)
  /** Nombres de los espacios según el servidor (para explicar un `SPACE_HAS_STOCK`). */
  const serverSpaceNames = useRef(new Map<number, string>())
  const inFlight = useRef(new Set<number>())
  const resave = useRef(new Set<number>())

  const editable = canManage && !narrow

  const setAreas = useCallback((next: AreaDraft[] | ((current: AreaDraft[]) => AreaDraft[])) => {
    const value = typeof next === 'function' ? next(areasRef.current) : next
    areasRef.current = value
    setAreasState(value)
  }, [])

  const say = (text: string) => {
    setNotice(text)
    setError(null)
  }
  const fail = (text: string) => {
    setError(text)
    setNotice(null)
  }

  const rememberSpaceNames = (data: StorageLayout['floors']) => {
    for (const floor of data) for (const area of floor.areas) for (const space of area.spaces) serverSpaceNames.current.set(space.id, space.name)
  }

  const load = useCallback(
    async (keepFloorId: number | null = null) => {
      try {
        const data = await getStorageLayout(branchId)
        rememberSpaceNames(data.floors)
        const metas = sortFloors(data.floors.map(({ id, name, sort_order, version }) => ({ id, name, sort_order, version })))
        setBranchName(data.branch.name)
        setBranchActive(data.branch.is_active !== false)
        setCanManage(Boolean(data.permissions?.manage))
        setFloors(metas)
        setAreas(data.floors.flatMap((floor) => floor.areas.map((area) => draftFromServer(area, floor.id))))
        setFloorId(keepFloorId !== null && metas.some((floor) => floor.id === keepFloorId) ? keepFloorId : (metas[0]?.id ?? null))
        setSelection(null)
        setLoadError(null)
      } catch (err) {
        if (err instanceof NotFoundError) setLoadError(NOT_FOUND_MESSAGE)
        else setLoadError(err instanceof Error ? err.message : 'Error inesperado.')
      } finally {
        setIsLoading(false)
      }
    },
    [branchId, setAreas]
  )

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  const floorAreas = useMemo(() => areas.filter((area) => area.floorId === floorId), [areas, floorId])
  const currentFloor = floors.find((floor) => floor.id === floorId) ?? null
  const selectedArea = selection ? (areas.find((area) => area.id === selection.areaId) ?? null) : null
  const dirtyCount = areas.filter((area) => area.dirty).length

  const overlaps = useMemo(() => {
    const hits = new Set<number>()
    floorAreas.forEach((area, i) => {
      for (const other of floorAreas.slice(i + 1)) {
        if (boundsOverlap(areaBounds(area), areaBounds(other))) {
          hits.add(area.id)
          hits.add(other.id)
        }
      }
    })
    return hits
  }, [floorAreas])

  const fit = useCallback(() => {
    const width = (canvasBoxRef.current?.clientWidth ?? 0) - 8
    setZoom(fitZoom(width, canvasExtent(areasRef.current.filter((area) => area.floorId === floorId)).maxX))
  }, [floorId])

  // Zoom "ajustar al ancho" al abrir cada piso (prototipo `fitted`).
  useEffect(() => {
    if (!isLoading) fit()
  }, [isLoading, fit])

  // Aviso del navegador al salir con cambios sin guardar.
  useEffect(() => {
    if (dirtyCount === 0) return
    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault()
    }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [dirtyCount])

  const getArea = (id: number) => areasRef.current.find((area) => area.id === id) ?? null

  function updateArea(id: number, change: (area: AreaDraft) => AreaDraft) {
    setAreas((current) => current.map((area) => (area.id === id ? { ...change(area), dirty: true } : area)))
  }

  // ---------- Guardado ----------

  function rejectionMessage(err: unknown, draft: AreaDraft): string {
    const rejection = storageRejectionOf(err)
    if (rejection?.code === 'SPACE_HAS_STOCK') {
      const names = (rejection.space_ids ?? []).map((spaceId) => serverSpaceNames.current.get(spaceId) ?? `#${spaceId}`)
      // Spec 027 (revisión M1): el bloqueo también cubre lo que salió hacia un tratamiento sin finalizar.
      return `${rejection.message}${names.length ? ` Espacios: ${names.join(', ')}.` : ''} ${SPACE_PROTECTED_NOTE}`
    }
    if (rejection && (rejection.code === 'INVALID_GEOMETRY' || rejection.code === 'INVALID_THRESHOLDS')) {
      const details = Object.values(rejection.field_errors ?? {}).filter((text) => text !== rejection.message)
      return [`«${draft.name}» no se guardó: ${rejection.message}`, ...details].join(' ')
    }
    // Revisión de seguridad (R5): topes por sede y por piso.
    if (rejection?.code === 'FLOOR_LIMIT') return FLOOR_LIMIT_MESSAGE
    if (rejection?.code === 'AREA_LIMIT') return AREA_LIMIT_MESSAGE
    if (rejection) return rejection.message
    if (err instanceof NotFoundError) return NOT_FOUND_MESSAGE
    if (err instanceof ForbiddenError) return FORBIDDEN_MESSAGE
    // Limitador de escrituras (60 por minuto); el borrador queda para reintentar.
    if (err instanceof RateLimitError) return rateLimitMessage(err.retryAfterSeconds)
    return err instanceof Error ? err.message : 'Error inesperado.'
  }

  async function saveArea(id: number): Promise<boolean> {
    const draft = getArea(id)
    if (!draft || !draft.dirty) return true
    if (inFlight.current.has(id)) {
      resave.current.add(id)
      return true
    }
    inFlight.current.add(id)
    setSavingCount((count) => count + 1)
    try {
      const saved = await updateStorageArea(id, areaPayload(draft))
      for (const space of saved.spaces) serverSpaceNames.current.set(space.id, space.name)
      const fromServer = draftFromServer(saved, draft.floorId)
      const latest = getArea(id)
      setAreas((current) =>
        current.map((area) => {
          if (area.id !== id) return area
          if (latest === draft) return fromServer
          // Se siguió editando mientras se guardaba: queda el borrador con la versión y los ids nuevos.
          return { ...area, version: fromServer.version, root: adoptSpaceIds(area.root, draft.root, fromServer.root) }
        })
      )
      setSelection((current) => {
        if (!current || current.areaId !== id || !current.leafUid || latest !== draft) return current
        return { ...current, leafUid: remapLeafUid(draft.root, fromServer.root, current.leafUid) ?? undefined }
      })
      say('Cambios guardados.')
      return true
    } catch (err) {
      const rejection = storageRejectionOf(err)
      if (rejection?.status === 409) {
        fail(CHANGED_MESSAGE)
        await load(floorId)
      } else {
        fail(rejectionMessage(err, draft))
      }
      return false
    } finally {
      inFlight.current.delete(id)
      setSavingCount((count) => count - 1)
      if (resave.current.delete(id) && getArea(id)?.dirty) void saveArea(id)
    }
  }

  async function saveAll() {
    for (const area of areasRef.current.filter((item) => item.dirty)) {
      const ok = await saveArea(area.id)
      if (!ok) return
    }
  }

  async function discardChanges() {
    await load(floorId)
    say('Se descartaron los cambios sin guardar.')
  }

  // ---------- Lienzo ----------

  function handleTargetDown(target: CanvasTarget, at: MeterPoint): DragSpec | null {
    const area = getArea(target.areaId)
    if (!area) return null
    switch (target.kind) {
      case 'leaf': {
        if (editable && tool !== 'select') {
          if (area.shape !== 'RECT') {
            fail(NOT_DIVISIBLE_MESSAGE)
            return null
          }
          const path = findLeafPath(area.root, target.leafUid) ?? ''
          const local = tool === 'V' ? at.x - area.x : at.y - area.y
          const result = splitLeaf(area.root, path, rectOf(area), tool, local, [nextTmpKey(), nextTmpKey()])
          if ('error' in result) {
            fail(result.error)
            return null
          }
          updateArea(area.id, (current) => ({ ...current, root: result.root }))
          setSelection({ areaId: area.id, dividerPath: path })
          say(`Línea ${tool === 'V' ? 'vertical' : 'horizontal'} a ${formatMeters(result.at)} m. Arrástrala para ubicarla.`)
          return null
        }
        setSelection({ areaId: area.id, leafUid: area.shape === 'RECT' ? target.leafUid : undefined })
        return editable ? { kind: 'move', areaId: area.id, ox: at.x - area.x, oy: at.y - area.y, start: area } : null
      }
      case 'divider':
        setSelection({ areaId: area.id, dividerPath: target.path })
        if (!editable) return null
        if (isDividerLocked(area, target.path)) {
          fail(SHAPE_LOCKED_MESSAGE)
          return null
        }
        return { kind: 'divider', areaId: area.id, path: target.path, start: area }
      case 'vertex':
        setSelection({ areaId: area.id, vertex: target.index })
        return editable ? { kind: 'vertex', areaId: area.id, index: target.index, start: area } : null
      case 'mid': {
        if (!editable) return null
        if (areaHasStock(area)) {
          fail(SHAPE_LOCKED_MESSAGE)
          return null
        }
        const points = insertVertex(area.points, target.index)
        if (!points) {
          fail('No cabe otro vértice en ese lado (mide 1 m o quedarían lados cruzados).')
          return null
        }
        updateArea(area.id, (current) => ({ ...current, points }))
        setSelection({ areaId: area.id, vertex: target.index + 1 })
        return { kind: 'vertex', areaId: area.id, index: target.index + 1, start: area }
      }
      case 'radius':
        return editable ? { kind: 'radius', areaId: area.id, axis: target.axis, start: area } : null
    }
  }

  /** La línea en `path` toca un espacio con residuos (FR-009). */
  function isDividerLocked(area: AreaDraft, path: string): boolean {
    const node = nodeAt(area.root, path)
    const r = rectAt(area.root, path, rectOf(area))
    return node?.type === 'split' && r !== null && dividerLocked(node, r)
  }

  /** Aplica un cambio de forma respetando FR-009 (con residuos no cambia); devuelve `false` si se bloqueó. */
  function applyGeometry(area: AreaDraft, next: Partial<AreaDraft>): boolean {
    const candidate = { ...area, ...next }
    if (area.shape === 'RECT' && changedStockLeaves(area.root, rectOf(area), candidate.root, rectOf(candidate)).length > 0) {
      fail(SHAPE_LOCKED_MESSAGE)
      return false
    }
    if (area.shape !== 'RECT' && areaHasStock(area)) {
      fail(SHAPE_LOCKED_MESSAGE)
      return false
    }
    updateArea(area.id, (current) => ({ ...current, ...next }))
    return true
  }

  function moveDividerTo(area: AreaDraft, path: string, local: number) {
    const root = moveDivider(area.root, path, local, rectOf(area))
    if (root !== area.root) applyGeometry(area, { root })
  }

  function moveVertexTo(area: AreaDraft, index: number, local: [number, number]) {
    // El vértice no sale del piso (coordenadas ≥ 0).
    const clamped: [number, number] = [Math.max(local[0], -area.x), Math.max(local[1], -area.y)]
    const points = moveVertex(area.points, index, clamped)
    if (!points || points.every((p, i) => p[0] === area.points[i][0] && p[1] === area.points[i][1])) return
    const normalized = normalizePolygon(area.x, area.y, points)
    // Límite técnico: vértices hasta 1000 m del origen y origen hasta 1000 m.
    if (normalized.x > MAX_SIZE_M || normalized.y > MAX_SIZE_M || normalized.points.some(([px, py]) => px > MAX_SIZE_M || py > MAX_SIZE_M)) return
    applyGeometry(area, normalized)
  }

  function setRadius(area: AreaDraft, axis: 'rx' | 'ry', value: number) {
    // El centro queda fijo; la elipse no sale del piso.
    const center = axis === 'rx' ? area.x : area.y
    const radius = Math.max(1, Math.min(center, MAX_SIZE_M, Math.round(value)))
    if (radius !== area[axis]) applyGeometry(area, { [axis]: radius })
  }

  function handleDragMove(drag: DragSpec, at: MeterPoint) {
    const area = getArea(drag.areaId)
    if (!area) return
    if (drag.kind === 'divider') {
      const node = nodeAt(area.root, drag.path)
      if (node?.type === 'split') moveDividerTo(area, drag.path, node.dir === 'V' ? at.x - area.x : at.y - area.y)
    } else if (drag.kind === 'vertex') {
      moveVertexTo(area, drag.index, [at.x - area.x, at.y - area.y])
    } else if (drag.kind === 'radius') {
      setRadius(area, drag.axis, Math.abs(drag.axis === 'rx' ? at.x - area.x : at.y - area.y))
    } else {
      const minX = area.shape === 'ELLIPSE' ? area.rx : 0
      const minY = area.shape === 'ELLIPSE' ? area.ry : 0
      // Límite técnico: posiciones hasta 1000 m.
      const x = Math.min(MAX_SIZE_M, Math.max(minX, Math.round(at.x - drag.ox)))
      const y = Math.min(MAX_SIZE_M, Math.max(minY, Math.round(at.y - drag.oy)))
      if (x !== area.x || y !== area.y) updateArea(area.id, (current) => ({ ...current, x, y }))
    }
  }

  function handleDragEnd(drag: DragSpec) {
    const area = getArea(drag.areaId)
    if (area && area !== drag.start && area.dirty) void saveArea(area.id)
  }

  function handleNudge(target: CanvasTarget, dx: number, dy: number) {
    const area = getArea(target.areaId)
    if (!area) return
    if (target.kind === 'divider') {
      const node = nodeAt(area.root, target.path)
      setSelection({ areaId: area.id, dividerPath: target.path })
      if (isDividerLocked(area, target.path)) {
        fail(SHAPE_LOCKED_MESSAGE)
        return
      }
      if (node?.type === 'split') moveDividerTo(area, target.path, node.at + (node.dir === 'V' ? dx : dy))
    } else if (target.kind === 'vertex') {
      const [x, y] = area.points[target.index]
      moveVertexTo(area, target.index, [x + dx, y + dy])
      setSelection({ areaId: area.id, vertex: target.index })
    } else if (target.kind === 'radius') {
      setRadius(area, target.axis, area[target.axis] + (target.axis === 'rx' ? dx : dy))
    }
  }

  function handleActivate(target: CanvasTarget) {
    const area = getArea(target.areaId)
    if (!area) return
    if (target.kind === 'leaf') setSelection({ areaId: area.id, leafUid: area.shape === 'RECT' ? target.leafUid : undefined })
    if (target.kind === 'mid') handleTargetDown(target, { x: 0, y: 0 })
  }

  // ---------- Panel de propiedades ----------

  const panelActions: PanelActions = {
    renameArea: (raw) => {
      const name = raw.trim()
      if (!name) return 'Escribe el nombre del área.'
      if (!selectedArea) return null
      updateArea(selectedArea.id, (area) => ({
        ...area,
        name,
        // Las formas libres y elipses son un solo espacio: se llama como el área.
        root: area.shape !== 'RECT' && area.root.type === 'leaf' ? { ...area.root, name } : area.root,
      }))
      return null
    },
    resizeRect: (dim, raw) => {
      if (!selectedArea) return null
      const value = parseWholeMeters(raw)
      if (value === null) return measureError(dim === 'length' ? 'largo' : 'ancho')
      const min = minRectSize(selectedArea.root, dim === 'length' ? 'V' : 'H')
      if (value < min) return `El ${dim === 'length' ? 'largo' : 'ancho'} no puede ser menor que ${min} m por las divisiones internas.`
      const candidate = { ...selectedArea, [dim]: value }
      if (changedStockLeaves(selectedArea.root, rectOf(selectedArea), candidate.root, rectOf(candidate)).length > 0) return SHAPE_LOCKED_MESSAGE
      updateArea(selectedArea.id, (area) => ({ ...area, [dim]: value }))
      return null
    },
    setDiameter: (axis, raw) => {
      if (!selectedArea) return null
      const diameter = parseWholeMeters(raw, 2, 2 * MAX_SIZE_M)
      if (diameter === null || diameter % 2 !== 0) return RADIUS_ERROR
      const radius = diameter / 2
      if (areaHasStock(selectedArea)) return SHAPE_LOCKED_MESSAGE
      // Si no cabe con el centro actual, el centro se corre para que la elipse no salga del piso.
      const centerKey = axis === 'rx' ? 'x' : 'y'
      updateArea(selectedArea.id, (area) => ({ ...area, [axis]: radius, [centerKey]: Math.max(area[centerKey], radius) }))
      return null
    },
    changeLeaf: (leafUid, patch) => {
      if (!selectedArea) return null
      const path = findLeafPath(selectedArea.root, leafUid)
      const leaf = path !== null ? nodeAt(selectedArea.root, path) : null
      if (path === null || !leaf || leaf.type !== 'leaf') return null
      if (patch.unit && patch.unit !== leaf.unit && leaf.hasStock) return STOCK_NOTE
      if (patch.heightM !== undefined && patch.heightM < leaf.heightM && leaf.hasStock) return HEIGHT_LOCKED_MESSAGE
      const next: DraftLeaf = { ...leaf, ...patch, ...('capacity' in patch ? { autoCapacity: false } : {}) }
      updateArea(selectedArea.id, (area) => ({ ...area, root: replaceAt(area.root, path, next) }))
      return null
    },
    removeDivider: () => {
      if (!selectedArea || selection?.dividerPath === undefined) return
      const path = selection.dividerPath
      const result = removeDivider(selectedArea.root, path, nextTmpKey())
      if ('error' in result) {
        fail(result.error)
        return
      }
      updateArea(selectedArea.id, (area) => ({ ...area, root: result.root }))
      const merged = nodeAt(result.root, path)
      setSelection({ areaId: selectedArea.id, leafUid: merged?.type === 'leaf' ? merged.uid : undefined })
      say('Se quitó la línea: los dos espacios quedaron unidos.')
    },
    removeVertex: () => {
      if (!selectedArea || selection?.vertex === undefined) return
      const points = removeVertex(selectedArea.points, selection.vertex)
      if (!points) {
        fail('No se puede quitar ese vértice: quedarían menos de 3 o lados cruzados.')
        return
      }
      if (applyGeometry(selectedArea, normalizePolygon(selectedArea.x, selectedArea.y, points))) {
        setSelection({ areaId: selectedArea.id })
      }
    },
    deleteArea: () => {
      if (selectedArea) setConfirm({ kind: 'area', id: selectedArea.id })
    },
  }

  // ---------- Pisos y áreas ----------

  async function submitFloor(name: string): Promise<string | null> {
    try {
      if (floorDialog === 'rename' && currentFloor) {
        const saved = await updateStorageFloor(currentFloor.id, { name, sort_order: currentFloor.sort_order, expected_version: currentFloor.version })
        setFloors((current) => current.map((floor) => (floor.id === saved.id ? { id: saved.id, name: saved.name, sort_order: saved.sort_order, version: saved.version } : floor)))
        say('Piso renombrado.')
      } else {
        const created = await createStorageFloor(branchId, { name })
        setFloors((current) => sortFloors([...current, { id: created.id, name: created.name, sort_order: created.sort_order, version: created.version }]))
        setFloorId(created.id)
        setSelection(null)
        say(`Se creó ${created.name}.`)
      }
      setFloorDialog(null)
      return null
    } catch (err) {
      if (storageRejectionOf(err)?.status === 409) {
        setFloorDialog(null)
        fail(FLOOR_CHANGED_MESSAGE)
        await load(floorId)
        return null
      }
      return rejectionMessage(err, { name } as AreaDraft)
    }
  }

  async function createArea(params: CreateStorageAreaParams): Promise<string | null> {
    if (floorId === null) return null
    try {
      const created = await createStorageArea(floorId, params)
      for (const space of created.spaces) serverSpaceNames.current.set(space.id, space.name)
      const draft = draftFromServer(created, floorId)
      setAreas((current) => [...current, draft])
      setSelection({ areaId: created.id })
      scrollToArea(draft)
      setNewAreaShape(null)
      setTool('select')
      say(params.shape === 'RECT' ? 'Área creada. Divídela con la barra de herramientas.' : 'Área creada. Ajusta su forma con las asas.')
      return null
    } catch (err) {
      return rejectionMessage(err, { name: params.name } as AreaDraft)
    }
  }

  /** Lleva el plano hasta el área (p. ej. la nueva, que puede quedar a cientos de metros). */
  function scrollToArea(area: AreaDraft) {
    const box = canvasBoxRef.current
    if (!box || typeof box.scrollTo !== 'function') return
    const b = areaBounds(area)
    const px = (meters: number) => Math.max(0, Math.round((meters + CANVAS_MARGIN_M) * PX_PER_M * zoom - 48))
    const run = typeof requestAnimationFrame === 'function' ? requestAnimationFrame : (callback: FrameRequestCallback) => callback(0)
    // Después de pintar: el lienzo ya creció con el área.
    run(() => box.scrollTo({ left: px(b.x1), top: px(b.y1), behavior: 'smooth' }))
  }

  async function confirmDelete() {
    const pending = confirm
    setConfirm(null)
    if (!pending) return
    try {
      if (pending.kind === 'area') {
        await deleteStorageArea(pending.id, getArea(pending.id)?.version ?? 1)
        setAreas((current) => current.filter((area) => area.id !== pending.id))
        setSelection(null)
        say('Área eliminada.')
      } else {
        await deleteStorageFloor(pending.id, floors.find((floor) => floor.id === pending.id)?.version ?? 1)
        const rest = floors.filter((floor) => floor.id !== pending.id)
        setFloors(rest)
        setFloorId(rest[0]?.id ?? null)
        setSelection(null)
        say('Piso eliminado.')
      }
    } catch (err) {
      if (storageRejectionOf(err)?.status === 409) {
        fail(pending.kind === 'floor' ? FLOOR_CHANGED_MESSAGE : CHANGED_MESSAGE)
        await load(floorId)
        return
      }
      fail(rejectionMessage(err, { name: '' } as AreaDraft))
    }
  }

  // ---------- Render ----------

  if (!isAuthorized || isLoading) return <EcoLinkSpinner />

  if (loadError) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const newAreaOrigin = { x: 1, y: floorAreas.length ? Math.max(...floorAreas.map((area) => areaBounds(area).y2)) + 3 : 1 }
  const confirmArea = confirm?.kind === 'area' ? getArea(confirm.id) : null
  const confirmFloor = confirm?.kind === 'floor' ? floors.find((floor) => floor.id === confirm.id) : null
  const summary = currentFloor
    ? {
        floorName: currentFloor.name,
        areas: floorAreas.length,
        spaces: floorAreas.reduce((sum, area) => sum + leavesOf(area.root).length, 0),
        surface: floorAreas.reduce((sum, area) => sum + (area.shape === 'RECT' ? area.length * area.width : spaceArea(area)), 0),
        overlaps: overlaps.size,
      }
    : null
  const toolButton = (value: Tool, label: string) => (
    <button
      type="button"
      aria-pressed={tool === value}
      onClick={() => setTool(value)}
      className="px-2.5 py-1 text-sm aria-pressed:bg-primary aria-pressed:text-primary-foreground"
    >
      {label}
    </button>
  )

  return (
    <div className="flex min-h-[560px] flex-col gap-3 xl:h-[calc(100svh-var(--header-height)-3rem)]">
      <header className="flex flex-wrap items-center gap-3 rounded-xl border border-border bg-card px-3 py-2.5">
        <div className="mr-auto flex min-w-0 flex-col">
          <h1 className="text-lg font-semibold text-balance">Áreas de almacenamiento · {branchName}</h1>
          <Link href={`/admin/branches/${branchId}`} className="text-sm text-sky-700 underline-offset-4 hover:underline dark:text-sky-400">
            Volver a la sede
          </Link>
        </div>
        {/* En la cabecera para no desplazar el plano al aparecer (sí desplaza el error, que debe verse). */}
        <p className="max-w-md text-sm text-muted-foreground" role="status">
          {notice}
        </p>
        {!canManage && <Badge variant="secondary">Solo lectura</Badge>}
        {editable && (
          <>
            {dirtyCount > 0 && (
              <span className="text-sm text-amber-700 dark:text-amber-400">
                {dirtyCount === 1 ? '1 área con cambios sin guardar' : `${dirtyCount} áreas con cambios sin guardar`}
              </span>
            )}
            <Button variant="outline" size="sm" disabled={dirtyCount === 0 || savingCount > 0} onClick={() => void discardChanges()}>
              Descartar cambios
            </Button>
            <Button size="sm" disabled={dirtyCount === 0 || savingCount > 0} onClick={() => void saveAll()}>
              {savingCount > 0 ? 'Guardando…' : 'Guardar cambios'}
            </Button>
          </>
        )}
      </header>

      {!branchActive && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
          La sede está inactiva: su diseño queda en solo lectura.
        </p>
      )}
      {narrow && canManage && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
          En pantallas pequeñas el diseño se ve en solo lectura. Ábrelo en un computador o portátil para editarlo.
        </p>
      )}
      {error && (
        <p className="rounded-md border border-destructive/50 bg-destructive/10 p-2 text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      <div className="grid min-h-0 flex-1 grid-cols-1 gap-3 lg:grid-cols-[200px_minmax(0,1fr)] xl:grid-cols-[200px_minmax(0,1fr)_300px]">
        <aside className="min-h-0 overflow-auto rounded-xl border border-border bg-card p-3">
          <FloorsPanel
            floors={floors}
            areas={areas}
            floorId={floorId}
            selectedAreaId={selection?.areaId ?? null}
            editable={editable}
            onSelectFloor={(id) => {
              setFloorId(id)
              setSelection(null)
            }}
            onSelectArea={(id) => setSelection({ areaId: id })}
            onAddFloor={() => setFloorDialog('create')}
            onRenameFloor={() => setFloorDialog('rename')}
            onDeleteFloor={() => floorId !== null && setConfirm({ kind: 'floor', id: floorId })}
            onNewArea={setNewAreaShape}
          />
        </aside>

        <section className="flex min-h-[420px] min-w-0 flex-col overflow-hidden rounded-xl border border-border bg-card" aria-label="Plano">
          <div className="flex flex-wrap items-center gap-2 border-b border-border px-2.5 py-2">
            {editable ? (
              <div role="group" aria-label="Herramienta" className="inline-flex overflow-hidden rounded-lg border border-border">
                {toolButton('select', 'Seleccionar y mover')}
                {toolButton('V', 'Dividir vertical')}
                {toolButton('H', 'Dividir horizontal')}
              </div>
            ) : (
              <b className="text-sm">{currentFloor?.name ?? ''}</b>
            )}
            <span className="ml-auto text-xs text-muted-foreground">
              {!editable
                ? canManage
                  ? 'Para editar, abre esta página en una pantalla más ancha.'
                  : 'Puedes consultar el diseño; solo el administrador de la organización lo modifica.'
                : tool === 'select'
                  ? 'Arrastra las líneas divisorias, los vértices o el área completa. Todo se ajusta a 1 m.'
                  : 'Haz clic dentro de un espacio para agregar la línea donde hiciste clic.'}
            </span>
            <div role="group" aria-label="Zoom" className="inline-flex items-center overflow-hidden rounded-lg border border-border">
              <button type="button" aria-label="Alejar" className="px-2 py-1" onClick={() => setZoom(zoomOut)}>
                <Minus className="size-3.5" aria-hidden="true" />
              </button>
              <button type="button" aria-label="Ajustar al ancho" title="Ajustar al ancho" className="px-2 py-1 font-mono text-xs tabular-nums" onClick={fit}>
                {formatZoom(zoom)}
              </button>
              <button type="button" aria-label="Acercar" className="px-2 py-1" onClick={() => setZoom(zoomIn)}>
                <Plus className="size-3.5" aria-hidden="true" />
              </button>
            </div>
          </div>
          <div ref={canvasBoxRef} className="min-h-0 flex-1 overflow-auto">
            {currentFloor ? (
              <StorageCanvas
                floorName={currentFloor.name}
                areas={floorAreas}
                selection={selection}
                tool={tool}
                editable={editable}
                zoom={zoom}
                overlaps={overlaps}
                onTargetDown={handleTargetDown}
                onDragMove={handleDragMove}
                onDragEnd={handleDragEnd}
                onNudge={handleNudge}
                onActivate={handleActivate}
                onBackgroundDown={() => setSelection(null)}
              />
            ) : (
              <p className="p-6 text-sm text-muted-foreground">
                {editable
                  ? 'Esta sede todavía no tiene pisos. Crea el primero para empezar a diseñar.'
                  : 'Esta sede todavía no tiene áreas de almacenamiento diseñadas.'}
              </p>
            )}
          </div>
        </section>

        <section aria-label="Propiedades" className="min-h-0 overflow-auto rounded-xl border border-border bg-card p-3 lg:col-span-2 xl:col-span-1">
          <h2 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">Propiedades</h2>
          <SpacePropertiesPanel area={selectedArea} selection={selection} editable={editable} summary={summary} actions={panelActions} />
        </section>
      </div>

      <NewAreaDialog
        shape={newAreaShape}
        floorName={currentFloor?.name ?? ''}
        origin={newAreaOrigin}
        onCancel={() => setNewAreaShape(null)}
        onCreate={createArea}
      />
      <FloorNameDialog
        mode={floorDialog}
        initialName={floorDialog === 'rename' ? (currentFloor?.name ?? '') : `Piso ${floors.length + 1}`}
        onCancel={() => setFloorDialog(null)}
        onSubmit={submitFloor}
      />
      <AlertDialog open={confirm !== null} onOpenChange={(open) => !open && setConfirm(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{confirm?.kind === 'floor' ? 'Eliminar piso' : 'Eliminar área'}</AlertDialogTitle>
            <AlertDialogDescription>
              {confirm?.kind === 'floor'
                ? `Se eliminará «${confirmFloor?.name ?? ''}».`
                : `Se eliminará «${confirmArea?.name ?? ''}» con todas sus divisiones y espacios.`}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>Cancelar</AlertDialogCancel>
            <AlertDialogAction variant="destructive" onClick={() => void confirmDelete()}>
              Eliminar
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  )
}

/**
 * Tras un guardado con el borrador ya modificado: a las hojas que se mandaron
 * como `tmp-N` y siguen en el borrador se les pone el `space_id` que asignó el
 * servidor (misma posición en el árbol enviado), para no duplicarlas al volver a guardar.
 *
 * Hallazgo del /code-review: el `origin` de un corte (el espacio que se dividió,
 * para restaurarlo al quitar la línea) se descarta si ese espacio ya no existe en
 * la respuesta: el servidor lo borró al guardar la división, y restaurarlo haría
 * fallar todo guardado posterior con 422 ("no pertenece a esta área").
 */
function adoptSpaceIds(current: DraftNode, sent: DraftNode, saved: DraftNode): DraftNode {
  const zero = { x: 0, y: 0, w: 0, h: 0 }
  const assigned = new Map<string, { uid: string; spaceId: number | null }>()
  const savedLeaves = layoutLeaves(saved, zero)
  const savedIds = new Set(savedLeaves.map((cell) => cell.leaf.spaceId).filter((spaceId): spaceId is number => spaceId !== null))
  const savedByPath = new Map(savedLeaves.map((cell) => [cell.path, cell.leaf]))
  for (const cell of layoutLeaves(sent, zero)) {
    const match = savedByPath.get(cell.path)
    if (cell.leaf.spaceId === null && match) assigned.set(cell.leaf.uid, { uid: match.uid, spaceId: match.spaceId })
  }
  const adopt = (leaf: DraftLeaf): DraftLeaf => {
    const hit = assigned.get(leaf.uid)
    return hit ? { ...leaf, ...hit } : leaf
  }
  const walk = (node: DraftNode): DraftNode => {
    if (node.type === 'leaf') return adopt(node)
    const { origin, ...split } = node
    const kept = origin ? adopt(origin) : undefined
    const valid = kept && (kept.spaceId === null || savedIds.has(kept.spaceId)) ? kept : undefined
    return { ...split, a: walk(node.a), b: walk(node.b), ...(valid ? { origin: valid } : {}) }
  }
  return walk(current)
}

