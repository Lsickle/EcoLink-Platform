'use client'

// Spec 027 (T018–T020; FR-016–FR-019, FR-022; US1–US7, US9; research R8):
// inventario de almacenamiento de una sede, a pantalla completa en tres
// columnas: pisos y "Por ubicar" a la izquierda; el plano de la spec 026 en
// solo lectura de geometría, con cada espacio coloreado por su nivel de
// ocupación, al centro; el contenido del espacio seleccionado a la derecha
// (con Ctrl/Shift, dos espacios y la columna dividida en dos).
//
// Movimientos (T019): arrastre con eventos de puntero propios desde "Por
// ubicar" o desde un espacio hacia otro espacio (plano o columna) o hacia
// "Tratar", con un modal de cantidad; cada uno tiene su alternativa con botón.
// Permisos: `permissions.operate` (Operaciones y Administrador) mueve; el
// resto solo consulta (FR-022). Sede inactiva: solo salidas (Clarification 21).
import Link from 'next/link'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Flame, Minus, Plus } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { NotFoundError } from 'app/lib/api-client'
import { getStorageInventory, listUnplaced } from 'app/features/admin/storageInventoryApi'
import type { SearchPlacement, SpaceContents, StorageInventoryMap, StoragePlacementItem, UnplacedRow } from 'app/features/admin/storageInventoryTypes'
import { useRequireAuth } from 'app/provider/auth'
import { FloorsPanel } from '../storage/FloorsPanel'
import { StorageCanvas } from '../storage/StorageCanvas'
import { canvasExtent, fitZoom, formatZoom, leavesOf, zoomIn, zoomOut } from '../storage/storageGeometry'
import type { CanvasTarget, DecorateLeaf, TargetModifiers } from '../storage/storageEditorTypes'
import { InventorySearch } from './InventorySearch'
import { LEVEL_BADGE, LEVEL_FILL, LEVEL_LABEL, formatPercent, formatQty, inventoryErrorText, unitText } from './inventoryFormat'
import { buildSpaceIndex, inventoryDrafts, sortedFloors } from './inventoryModel'
import { MovementDialog, type MovementRequest } from './MovementDialog'
import { MovementHistoryDialog, type HistorySource } from './MovementHistoryDialog'
import { SpaceContentsColumn, type PlacementAction } from './SpaceContentsColumn'
import { UnplacedPanel } from './UnplacedPanel'
import { useInventoryDrag, type DragPayload, type DropTarget } from './useInventoryDrag'
import { WithdrawDialog, type WithdrawRequest } from './WithdrawDialog'

const NOT_FOUND_MESSAGE = 'No se encontró la sede o no tiene acceso a su almacenamiento.'
const INACTIVE_MESSAGE = 'La sede está inactiva: solo se permiten salidas (tratar, entregar o registrar merma); no se ubica ni se traslada.'
const TREAT_ZONE_HINT =
  'Arrastre un residuo almacenado desde la columna de contenido de un espacio y suéltelo aquí para sacarlo a tratamiento. También puede usar el botón "Tratar…" de cada residuo.'
const TREAT_FROM_UNPLACED = 'Para tratar lo que está por ubicar use Tratamientos → Pendientes. Al mapa se arrastra a "Tratar" lo que está en un espacio.'
const MAX_SELECTED = 2

export function StorageInventoryScreen({ branchId }: { branchId: string }) {
  const { isAuthorized } = useRequireAuth('storage_areas.read')

  const [map, setMap] = useState<StorageInventoryMap | null>(null)
  const [unplaced, setUnplaced] = useState<UnplacedRow[]>([])
  const [unplacedLoading, setUnplacedLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [floorId, setFloorId] = useState<number | null>(null)
  const [selected, setSelected] = useState<number[]>([])
  const [highlighted, setHighlighted] = useState<Set<number>>(new Set())
  const [reloadKey, setReloadKey] = useState(0)
  const [zoom, setZoom] = useState(1)
  const [notice, setNotice] = useState<React.ReactNode>(null)
  const [error, setError] = useState<string | null>(null)
  const [movement, setMovement] = useState<MovementRequest | null>(null)
  const [withdraw, setWithdraw] = useState<WithdrawRequest | null>(null)
  const [history, setHistory] = useState<HistorySource | null>(null)
  const canvasBoxRef = useRef<HTMLDivElement | null>(null)

  const load = useCallback(async () => {
    setUnplacedLoading(true)
    const [mapResult, unplacedResult] = await Promise.allSettled([getStorageInventory(branchId), listUnplaced(branchId)])
    if (mapResult.status === 'fulfilled') {
      setMap(mapResult.value)
      setLoadError(null)
      setFloorId((current) => {
        const floors = sortedFloors(mapResult.value)
        return current !== null && floors.some((floor) => floor.id === current) ? current : (floors[0]?.id ?? null)
      })
    } else {
      setLoadError(mapResult.reason instanceof NotFoundError ? NOT_FOUND_MESSAGE : inventoryErrorText(mapResult.reason, 'No se pudo cargar el inventario.'))
    }
    if (unplacedResult.status === 'fulfilled') setUnplaced(unplacedResult.value)
    setUnplacedLoading(false)
  }, [branchId])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  const drafts = useMemo(() => (map ? inventoryDrafts(map) : []), [map])
  const spaces = useMemo(() => (map ? buildSpaceIndex(map, drafts) : []), [map, drafts])
  const spaceById = useMemo(() => new Map(spaces.map((info) => [info.space.id, info])), [spaces])
  const floorAreas = useMemo(() => drafts.filter((area) => area.floorId === floorId), [drafts, floorId])

  const operate = Boolean(map?.permissions.operate)
  const active = map?.branch.is_active !== false
  const canPlace = operate && active
  const canMove = operate && active
  const canExit = operate

  const fit = useCallback(() => {
    const width = (canvasBoxRef.current?.clientWidth ?? 0) - 8
    setZoom(fitZoom(width, canvasExtent(floorAreas).maxX))
  }, [floorAreas])

  useEffect(() => {
    fit()
    // Solo al cambiar de piso (o al cargar), como el diseño de la 026.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [floorId, map === null])

  const say = (message: React.ReactNode) => {
    setNotice(message)
    setError(null)
  }
  const fail = (message: string) => {
    setError(message)
    setNotice(null)
  }

  /** Tras un movimiento: mapa, "Por ubicar" y contenido de los espacios seleccionados. */
  async function afterMovement(message: React.ReactNode) {
    setMovement(null)
    setWithdraw(null)
    say(message)
    setReloadKey((key) => key + 1)
    await load()
  }

  function selectSpace(spaceId: number, multi: boolean) {
    setSelected((current) => {
      if (!multi) return [spaceId]
      if (current.includes(spaceId)) return current.filter((id) => id !== spaceId)
      return [...current, spaceId].slice(-MAX_SELECTED)
    })
  }

  // ---------- Arrastre (T019) ----------

  const handleDrop = useCallback(
    (payload: DragPayload, target: DropTarget) => {
      if (payload.kind === 'unplaced') {
        if (target.kind === 'treat') fail(TREAT_FROM_UNPLACED)
        else if (canPlace) setMovement({ mode: 'place', row: payload.row, targetSpaceId: target.spaceId })
        return
      }
      if (target.kind === 'treat') {
        if (canExit) setMovement({ mode: 'treat', item: payload.item, fromSpaceId: payload.fromSpaceId })
        return
      }
      // US4-5: soltar en el mismo espacio no hace nada.
      if (target.spaceId === payload.fromSpaceId) return
      if (!canMove) {
        if (operate && !active) fail(INACTIVE_MESSAGE)
        return
      }
      setMovement({ mode: 'transfer', item: payload.item, fromSpaceId: payload.fromSpaceId, targetSpaceId: target.spaceId })
    },
    [canPlace, canExit, canMove, operate, active]
  )

  const { start: startDrag, ghost } = useInventoryDrag(handleDrop)

  function handleAction(action: PlacementAction, item: StoragePlacementItem, contents: SpaceContents) {
    const fromSpaceId = contents.space.id
    if (action === 'transfer') setMovement({ mode: 'transfer', item, fromSpaceId, targetSpaceId: null })
    else if (action === 'treat') setMovement({ mode: 'treat', item, fromSpaceId })
    else if (action === 'withdraw') setWithdraw({ item, spaceName: contents.space.name, spaceInLiters: contents.space.capacity_unit === 'L' })
    else setHistory({ kind: 'placement', uuid: item.placement_uuid, title: `${item.lot.name ?? item.lot.waste?.name ?? 'residuo'} en ${contents.space.name}` })
  }

  function handlePick(placement: SearchPlacement) {
    setFloorId(placement.floor.id)
    setSelected([placement.space.id])
  }

  // ---------- Plano ----------

  const decorateLeaf: DecorateLeaf = (leaf) => {
    const info = leaf.spaceId !== null ? spaceById.get(leaf.spaceId) : undefined
    if (!info) return undefined
    const { space } = info
    const unit = unitText(space.capacity_unit)
    return {
      fillClass: LEVEL_FILL[space.level],
      selected: selected.includes(space.id),
      highlighted: highlighted.has(space.id),
      lines: [formatPercent(space.percent), `${formatQty(space.used)} / ${formatQty(space.max_capacity)} ${unit}`],
      label: `${formatPercent(space.percent)}, ${LEVEL_LABEL[space.level]}`,
    }
  }

  function handleTargetDown(target: CanvasTarget, _at: unknown, modifiers: TargetModifiers) {
    if (target.kind !== 'leaf') return null
    const area = drafts.find((item) => item.id === target.areaId)
    const leaf = area ? leavesOf(area.root).find((item) => item.uid === target.leafUid) : undefined
    if (leaf?.spaceId) selectSpace(leaf.spaceId, modifiers.multi)
    return null
  }

  function handleActivate(target: CanvasTarget) {
    handleTargetDown(target, null, { multi: false })
  }

  // ---------- Render ----------

  if (!isAuthorized || (!map && !loadError)) return <EcoLinkSpinner />
  if (loadError || !map) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const floors = sortedFloors(map)
  const currentFloor = floors.find((floor) => floor.id === floorId) ?? null
  const selectedInfos = selected.map((id) => spaceById.get(id)).filter((info) => info !== undefined)
  const dragging = ghost !== null

  return (
    <div className="flex min-h-[560px] flex-col gap-3 xl:h-[calc(100svh-var(--header-height)-3rem)]">
      <header className="flex flex-wrap items-center gap-3 rounded-xl border border-border bg-card px-3 py-2.5">
        <div className="mr-auto flex min-w-0 flex-col">
          <h1 className="text-lg font-semibold text-balance">Inventario de almacenamiento · {map.branch.name}</h1>
          <div className="flex flex-wrap gap-3 text-sm">
            <Link href={`/admin/branches/${branchId}`} className="text-sky-700 underline-offset-4 hover:underline dark:text-sky-400">
              Volver a la sede
            </Link>
            {floors.length > 0 && (
              <Link href={`/admin/branches/${branchId}/storage`} className="text-sky-700 underline-offset-4 hover:underline dark:text-sky-400">
                Diseño de áreas
              </Link>
            )}
          </div>
        </div>
        <p className="max-w-md text-sm text-muted-foreground" role="status">
          {notice}
        </p>
        {!operate && <Badge variant="secondary">Solo consulta: puede ver el inventario, pero no mover residuos.</Badge>}
      </header>

      {!active && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
          {INACTIVE_MESSAGE}
        </p>
      )}
      {error && (
        <p className="rounded-md border border-destructive/50 bg-destructive/10 p-2 text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      <div
        className={`grid min-h-0 flex-1 grid-cols-1 gap-3 lg:grid-cols-[220px_minmax(0,1fr)] ${selectedInfos.length > 1 ? 'xl:grid-cols-[220px_minmax(0,1fr)_560px]' : 'xl:grid-cols-[220px_minmax(0,1fr)_320px]'}`}
      >
        <aside className="flex min-h-0 flex-col gap-4 overflow-auto rounded-xl border border-border bg-card p-3">
          {floors.length > 0 && (
            <FloorsPanel
              floors={floors.map(({ id, name, sort_order, version }) => ({ id, name, sort_order, version }))}
              areas={drafts}
              floorId={floorId}
              selectedAreaId={null}
              editable={false}
              onSelectFloor={setFloorId}
              onSelectArea={(areaId) => {
                const first = leavesOf(drafts.find((area) => area.id === areaId)?.root ?? { type: 'leaf' } as never).find((leaf) => leaf?.spaceId)
                if (first?.spaceId) selectSpace(first.spaceId, false)
              }}
              onAddFloor={() => undefined}
              onRenameFloor={() => undefined}
              onDeleteFloor={() => undefined}
              onNewArea={() => undefined}
            />
          )}
          <div className="flex flex-col gap-1 text-xs text-muted-foreground" aria-label="Leyenda de ocupación">
            {(['GREEN', 'YELLOW', 'RED'] as const).map((level) => (
              <span key={level} className="inline-flex items-center gap-1.5">
                <span aria-hidden="true" className={`inline-block size-2.5 rounded-sm ${LEVEL_BADGE[level]}`} />
                {level === 'GREEN' ? 'Normal' : level === 'YELLOW' ? 'Alerta amarilla' : 'Alerta roja'}
              </span>
            ))}
            <span>Según los umbrales de cada espacio.</span>
          </div>
          <UnplacedPanel rows={unplaced} isLoading={unplacedLoading} canPlace={canPlace} onDragStart={startDrag} onPlace={(row) => setMovement({ mode: 'place', row, targetSpaceId: null })} />
        </aside>

        <section className="flex min-h-[420px] min-w-0 flex-col overflow-hidden rounded-xl border border-border bg-card" aria-label="Plano">
          <div className="flex flex-wrap items-start gap-2 border-b border-border px-2.5 py-2">
            <InventorySearch branchId={branchId} onResults={setHighlighted} onPick={handlePick} />
            <span className="mt-1.5 text-xs text-muted-foreground">Clic en un espacio para ver su contenido; con Ctrl o Shift, un segundo espacio.</span>
            <div className="ml-auto flex items-center gap-2">
              {canExit && (
                <div
                  role="region"
                  aria-label="Tratar: suelte aquí un residuo almacenado"
                  title={TREAT_ZONE_HINT}
                  data-drop-treat=""
                  className={`inline-flex cursor-default items-center gap-1.5 rounded-lg border-2 border-dashed px-3 py-1 text-sm font-medium ${dragging ? 'border-sky-500 bg-sky-500/10 text-sky-700 dark:text-sky-300' : 'border-emerald-600/50 bg-emerald-500/5 text-emerald-800 dark:text-emerald-300'}`}
                >
                  <Flame className="size-3.5" aria-hidden="true" />
                  {dragging ? 'Suelte aquí para tratar' : 'Arrastre aquí para tratar'}
                </div>
              )}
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
          </div>
          <div ref={canvasBoxRef} className="min-h-0 flex-1 overflow-auto">
            {currentFloor ? (
              <StorageCanvas
                floorName={currentFloor.name}
                areas={floorAreas}
                selection={null}
                tool="select"
                editable={false}
                zoom={zoom}
                overlaps={new Set()}
                onTargetDown={handleTargetDown}
                onDragMove={() => undefined}
                onDragEnd={() => undefined}
                onNudge={() => undefined}
                onActivate={handleActivate}
                onBackgroundDown={() => setSelected([])}
                decorateLeaf={decorateLeaf}
              />
            ) : (
              <div className="flex flex-col gap-2 p-6 text-sm text-muted-foreground">
                <p>Esta sede todavía no tiene áreas de almacenamiento.</p>
                {map.permissions.manage ? (
                  <Link href={`/admin/branches/${branchId}/storage`} className="font-medium text-sky-700 underline-offset-4 hover:underline dark:text-sky-400">
                    Diseñar áreas
                  </Link>
                ) : (
                  <p>El administrador de la organización puede diseñarlas.</p>
                )}
              </div>
            )}
          </div>
        </section>

        <section aria-label="Contenido" className="flex min-h-0 flex-col gap-2 overflow-hidden rounded-xl border border-border bg-card p-3 lg:col-span-2 xl:col-span-1">
          <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">Contenido</h2>
          {selectedInfos.length === 0 ? (
            <p className="rounded-md border border-dashed border-border bg-muted/40 p-2 text-xs text-muted-foreground">
              Seleccione un espacio en el plano. Con dos espacios seleccionados verá su contenido lado a lado y podrá arrastrar residuos de uno a otro.
            </p>
          ) : (
            <div className="flex min-h-0 flex-1 gap-2">
              {selectedInfos.map((info) => (
                <SpaceContentsColumn
                  key={info.space.id}
                  spaceId={info.space.id}
                  spaceName={info.space.name}
                  reloadKey={reloadKey}
                  canMove={canMove}
                  canExit={canExit}
                  dragging={dragging}
                  onDragStart={startDrag}
                  onAction={handleAction}
                  onSpaceHistory={() => setHistory({ kind: 'space', id: info.space.id, title: info.space.name })}
                  onClose={() => setSelected((current) => current.filter((id) => id !== info.space.id))}
                />
              ))}
            </div>
          )}
        </section>
      </div>

      {ghost && (
        <div
          aria-hidden="true"
          className="pointer-events-none fixed z-50 max-w-60 truncate rounded-md border border-sky-500 bg-popover px-2 py-1 text-xs shadow-lg"
          style={{ left: ghost.x + 12, top: ghost.y + 12 }}
        >
          {ghost.label}
        </div>
      )}

      <MovementDialog request={movement} spaces={spaces} branchId={map.branch.id} branchActive={active} onClose={() => setMovement(null)} onDone={(message) => void afterMovement(message)} />
      <WithdrawDialog request={withdraw} onClose={() => setWithdraw(null)} onDone={(message) => void afterMovement(message)} />
      <MovementHistoryDialog source={history} onClose={() => setHistory(null)} />
    </div>
  )
}
