'use client'

// Spec 026 (T012, US1-1, FR-001, FR-006): columna izquierda. Pisos con su
// número de áreas; el piso actual despliega sus áreas; acciones del piso
// (renombrar, eliminar si está vacío) y botones de área nueva por forma
// (prototipo `renderLeft`). Solo lectura: sin acciones.
import { useEffect, useId, useState } from 'react'
import { Pencil, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import type { StorageShape } from 'app/features/admin/storageLayoutTypes'
import type { AreaDraft } from './storageGeometry'

export interface FloorMeta {
  id: number
  name: string
  sort_order: number
  version: number
}

const PANEL_TITLE = 'text-xs font-semibold tracking-wide text-muted-foreground uppercase'

export function FloorsPanel({
  floors,
  areas,
  floorId,
  selectedAreaId,
  editable,
  onSelectFloor,
  onSelectArea,
  onAddFloor,
  onRenameFloor,
  onDeleteFloor,
  onNewArea,
}: {
  floors: FloorMeta[]
  areas: AreaDraft[]
  floorId: number | null
  selectedAreaId: number | null
  editable: boolean
  onSelectFloor: (floorId: number) => void
  onSelectArea: (areaId: number) => void
  onAddFloor: () => void
  onRenameFloor: () => void
  onDeleteFloor: () => void
  onNewArea: (shape: StorageShape) => void
}) {
  const current = floors.find((floor) => floor.id === floorId) ?? null
  const currentHasAreas = areas.some((area) => area.floorId === floorId)

  return (
    <div className="flex flex-col gap-3">
      <h2 className={PANEL_TITLE}>Pisos</h2>
      <ul className="flex flex-col gap-1.5">
        {floors.map((floor) => {
          const floorAreas = areas.filter((area) => area.floorId === floor.id)
          const active = floor.id === floorId
          return (
            <li key={floor.id}>
              <button
                type="button"
                aria-current={active}
                onClick={() => onSelectFloor(floor.id)}
                className="flex w-full items-center justify-between gap-2 rounded-lg border border-border bg-muted/30 px-2.5 py-2 text-left text-sm hover:border-primary aria-[current=true]:border-primary aria-[current=true]:shadow-[inset_3px_0_0_var(--primary)]"
              >
                <span className="truncate">{floor.name}</span>
                <small className="shrink-0 text-xs text-muted-foreground tabular-nums">
                  {floorAreas.length} {floorAreas.length === 1 ? 'área' : 'áreas'}
                  {floorAreas.some((area) => area.dirty) && <span className="sr-only"> con cambios sin guardar</span>}
                </small>
              </button>
              {active && floorAreas.length > 0 && (
                <ul className="mt-1 flex flex-col gap-0.5" aria-label={`Áreas de ${floor.name}`}>
                  {floorAreas.map((area) => (
                    <li key={area.id}>
                      <button
                        type="button"
                        aria-current={selectedAreaId === area.id}
                        onClick={() => onSelectArea(area.id)}
                        className="flex w-full items-center justify-between gap-1 rounded-md px-2 py-1 text-left text-sm text-muted-foreground hover:bg-muted hover:text-foreground aria-[current=true]:bg-muted aria-[current=true]:text-foreground"
                      >
                        <span className="truncate">{area.name}</span>
                        {area.dirty && (
                          <span aria-hidden="true" title="Cambios sin guardar" className="size-1.5 shrink-0 rounded-full bg-amber-500" />
                        )}
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </li>
          )
        })}
      </ul>
      {editable && (
        <div className="flex flex-col gap-2">
          <div className="flex items-center gap-1">
            <Button variant="outline" size="sm" className="flex-1" onClick={onAddFloor}>
              + Agregar piso
            </Button>
            {current && (
              <>
                <Button variant="ghost" size="icon-sm" aria-label="Renombrar piso" title="Renombrar piso" onClick={onRenameFloor}>
                  <Pencil aria-hidden="true" />
                </Button>
                <Button
                  variant="ghost"
                  size="icon-sm"
                  className="text-destructive"
                  aria-label="Eliminar piso"
                  title={currentHasAreas ? 'Quita primero sus áreas para eliminar el piso' : 'Eliminar piso'}
                  disabled={currentHasAreas}
                  onClick={onDeleteFloor}
                >
                  <Trash2 aria-hidden="true" />
                </Button>
              </>
            )}
          </div>
          {current && (
            <>
              <hr className="my-1 border-dashed border-border" />
              <h2 className={PANEL_TITLE}>Nueva área en {current.name}</h2>
              <Button variant="outline" size="sm" onClick={() => onNewArea('RECT')}>
                + Rectangular (divisible)
              </Button>
              <Button variant="outline" size="sm" onClick={() => onNewArea('POLYGON')}>
                + Forma libre (polígono)
              </Button>
              <Button variant="outline" size="sm" onClick={() => onNewArea('ELLIPSE')}>
                + Elipse o círculo
              </Button>
            </>
          )}
        </div>
      )}
    </div>
  )
}

/** Crear o renombrar un piso. */
export function FloorNameDialog({
  mode,
  initialName,
  onCancel,
  onSubmit,
}: {
  mode: 'create' | 'rename' | null
  initialName: string
  onCancel: () => void
  /** Devuelve el error del servidor o `null`. */
  onSubmit: (name: string) => Promise<string | null>
}) {
  const id = useId()
  const [name, setName] = useState(initialName)
  const [error, setError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    if (mode) {
      setName(initialName)
      setError(null)
    }
  }, [mode, initialName])

  async function submit(event: React.FormEvent) {
    event.preventDefault()
    const trimmed = name.trim()
    if (!trimmed) {
      setError('Escribe el nombre del piso.')
      return
    }
    setIsSaving(true)
    const serverError = await onSubmit(trimmed)
    setIsSaving(false)
    if (serverError) setError(serverError)
  }

  return (
    <Dialog open={mode !== null} onOpenChange={(open) => !open && !isSaving && onCancel()}>
      <DialogContent>
        <form onSubmit={submit} noValidate className="flex flex-col gap-4">
          <DialogHeader>
            <DialogTitle>{mode === 'rename' ? 'Renombrar piso' : 'Nuevo piso'}</DialogTitle>
            <DialogDescription>Los pisos agrupan las áreas de almacenamiento de la sede.</DialogDescription>
          </DialogHeader>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor={id} required>
              Nombre del piso
            </Label>
            <Input
              id={id}
              value={name}
              maxLength={100}
              aria-required="true"
              aria-invalid={error ? true : undefined}
              aria-describedby={error ? `${id}-error` : undefined}
              onChange={(event) => setName(event.target.value)}
            />
            {error && (
              <p id={`${id}-error`} className="text-xs text-destructive">
                {error}
              </p>
            )}
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" disabled={isSaving} onClick={onCancel}>
              Cancelar
            </Button>
            <Button type="submit" disabled={isSaving}>
              {mode === 'rename' ? 'Guardar' : 'Crear piso'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
