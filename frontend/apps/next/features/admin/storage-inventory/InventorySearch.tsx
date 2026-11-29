'use client'

// Spec 027 (T018, FR-018, US3-1/US3-2): buscador por residuo o agrupado,
// generador (encuentra también los agrupados que lo contienen), solicitud o
// código. Resalta los espacios donde está; al elegir una ubicación, el mapa
// cambia de piso y selecciona el espacio.
import { useEffect, useState } from 'react'
import { Search, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { searchStorageInventory } from 'app/features/admin/storageInventoryApi'
import type { SearchPlacement, SearchResult } from 'app/features/admin/storageInventoryTypes'
import { OVER_PLACED_CLASS, formatQty, lotDetail, lotName, num, overPlacedText, searchErrorText } from './inventoryFormat'

const DEBOUNCE_MS = 300
const MIN_CHARS = 2
const MAX_CHARS = 100

export function InventorySearch({
  branchId,
  onResults,
  onPick,
}: {
  branchId: string
  /** Espacios a resaltar en el plano (vacío al limpiar). */
  onResults: (spaceIds: Set<number>) => void
  onPick: (placement: SearchPlacement) => void
}) {
  const [query, setQuery] = useState('')
  const [results, setResults] = useState<SearchResult[] | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    const text = query.trim()
    if (text.length < MIN_CHARS) {
      setResults(null)
      setError(null)
      onResults(new Set())
      return
    }
    let cancelled = false
    const timer = setTimeout(() => {
      searchStorageInventory(branchId, text.slice(0, MAX_CHARS))
        .then((data) => {
          if (cancelled) return
          setResults(data)
          setError(null)
          onResults(new Set(data.flatMap((result) => result.placements.map((placement) => placement.space.id))))
        })
        .catch((err: unknown) => {
          if (!cancelled) setError(searchErrorText(err))
        })
    }, DEBOUNCE_MS)
    return () => {
      cancelled = true
      clearTimeout(timer)
    }
    // `onResults` es estable en la pantalla.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [query, branchId])

  return (
    <div className="relative flex min-w-0 flex-col gap-1">
      <div className="relative">
        <Search className="pointer-events-none absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
        <Input
          type="search"
          aria-label="Buscar residuo"
          placeholder="Buscar residuo, generador, solicitud o código"
          className="w-72 max-w-full pl-7"
          maxLength={MAX_CHARS}
          value={query}
          onChange={(event) => setQuery(event.target.value)}
        />
      </div>
      {error && (
        <p className="text-xs text-destructive" role="alert">
          {error}
        </p>
      )}
      {results && (
        <section
          aria-label="Resultados de la búsqueda"
          className="absolute top-full z-20 mt-1 flex max-h-80 w-[22rem] max-w-[80vw] flex-col gap-1 overflow-auto rounded-lg border border-border bg-popover p-2 text-sm shadow-lg"
        >
          <div className="flex items-center justify-between">
            <span className="text-xs text-muted-foreground">{results.length === 0 ? 'Sin coincidencias.' : `${results.length} residuo(s)`}</span>
            <Button type="button" variant="ghost" size="icon-xs" aria-label="Limpiar búsqueda" onClick={() => setQuery('')}>
              <X aria-hidden="true" />
            </Button>
          </div>
          {results.map((result) => (
            <div key={result.lot.uuid} className="flex flex-col gap-0.5 border-t border-border pt-1">
              <p className="font-medium">{lotName(result.lot)}</p>
              <p className="text-xs text-muted-foreground">{lotDetail(result.lot)}</p>
              {result.placements.map((placement) => (
                <button
                  key={placement.placement_uuid}
                  type="button"
                  className="rounded px-1 py-0.5 text-left text-xs text-sky-700 hover:bg-muted hover:underline dark:text-sky-400"
                  onClick={() => onPick(placement)}
                >
                  {`${placement.floor.name} · ${placement.area.name} · ${placement.space.name} — ${formatQty(placement.quantity_kg)} kg`}
                </button>
              ))}
              {num(result.unplaced_kg) > 0 && <p className="text-xs">{formatQty(result.unplaced_kg)} kg por ubicar</p>}
              {overPlacedText(result.lot) && <p className={OVER_PLACED_CLASS}>{overPlacedText(result.lot)}</p>}
            </div>
          ))}
        </section>
      )}
    </div>
  )
}
