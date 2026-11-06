'use client'

import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { fetchWastePreapprovedCatalog, type PreapprovedCatalogItem } from 'app/features/admin/api'

const PER_PAGE = 10
const SEARCH_DEBOUNCE_MS = 300

// Spec 004, T026 (FR-006, research D7): catálogo de la tarjeta "Residuo
// Preaprobado" del asistente. Lista solo lo que el backend considera visible
// para el Generador dueño del residuo (FR-001/FR-004) -- por eso la consulta
// va con el `wasteId` y nunca con una organización elegida en el cliente.
// Una fila por evaluación (tratamiento de sede) visible: si un preaprobado
// tiene dos tratamientos aprobados aparece dos veces, cada una con su sede.
export function PreapprovedPicker({
  wasteId,
  onSelect,
  onCancel,
  selectedApprovalId = null,
  isApplying = false,
}: {
  wasteId: number | string
  onSelect: (item: PreapprovedCatalogItem) => void
  onCancel?: () => void
  selectedApprovalId?: number | null
  isApplying?: boolean
}) {
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<PreapprovedCatalogItem[]>([])
  const [lastPage, setLastPage] = useState(1)
  const [loadError, setLoadError] = useState<string | null>(null)
  // La carga se deriva de qué consulta ya respondió (sin setState síncrono en
  // el efecto, regla react-hooks/set-state-in-effect).
  const requestKey = `${wasteId}|${search}|${page}`
  const [loadedKey, setLoadedKey] = useState<string | null>(null)
  const isLoading = loadedKey !== requestKey

  useEffect(() => {
    const timeout = setTimeout(() => {
      const next = searchInput.trim()
      if (next === search) return
      setSearch(next)
      setPage(1)
    }, SEARCH_DEBOUNCE_MS)
    return () => clearTimeout(timeout)
  }, [searchInput, search])

  useEffect(() => {
    let cancelled = false
    const key = `${wasteId}|${search}|${page}`
    fetchWastePreapprovedCatalog(wasteId, { search: search || undefined, page, perPage: PER_PAGE })
      .then((result) => {
        if (cancelled) return
        setItems(result.data)
        setLastPage(Math.max(1, result.last_page))
        setLoadError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setItems([])
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setLoadedKey(key)
      })
    return () => {
      cancelled = true
    }
  }, [wasteId, search, page])

  return (
    <div className="flex flex-col gap-3 rounded-lg border border-border bg-muted/20 p-3">
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <span className="text-xs font-semibold text-muted-foreground">RESIDUOS PREAPROBADOS DE TUS GESTORES</span>
        {onCancel && (
          <Button type="button" size="sm" variant="ghost" onClick={onCancel}>
            Cancelar
          </Button>
        )}
      </div>
      <Input
        aria-label="Buscar residuos preaprobados por nombre"
        placeholder="Buscar por nombre…"
        value={searchInput}
        onChange={(event) => setSearchInput(event.target.value)}
      />

      {loadError ? (
        <p className="text-sm text-destructive" role="alert">
          {loadError}
        </p>
      ) : isLoading ? (
        <p className="text-sm text-muted-foreground" role="status">
          Cargando residuos preaprobados…
        </p>
      ) : items.length === 0 ? (
        <p className="text-sm text-muted-foreground" role="status">
          {search ? `Ningún residuo preaprobado coincide con «${search}».` : 'No hay residuos preaprobados de tus Gestores.'}
        </p>
      ) : (
        <ul className="flex flex-col gap-2">
          {items.map((item) => {
            const waste = item.preapproved_waste
            const isChosen = item.treatment_approval_id === selectedApprovalId
            return (
              <li
                key={item.treatment_approval_id}
                className={`flex flex-col gap-2 rounded-lg border bg-background p-3 sm:flex-row sm:items-start sm:justify-between ${
                  isChosen ? 'border-primary ring-1 ring-primary' : 'border-border'
                }`}
              >
                <div className="flex min-w-0 flex-col gap-1.5 text-xs">
                  <p className="text-sm font-semibold">{waste.name}</p>
                  <p className="text-muted-foreground">
                    Ofrecido por <span className="font-medium text-foreground">{item.organization.legal_name}</span>
                  </p>
                  <div className="flex flex-wrap items-center gap-1">
                    {waste.waste_streams.map((stream) => (
                      <Badge key={`s-${stream.id}`} variant="outline">
                        {stream.code}
                      </Badge>
                    ))}
                    {waste.un_codes.map((unCode) => (
                      <Badge key={`u-${unCode.id}`} variant="outline">
                        {unCode.code}
                      </Badge>
                    ))}
                  </div>
                  <p className="text-muted-foreground">
                    Tratamiento:{' '}
                    <span className="font-medium text-foreground">
                      {/* Spec 006, US8: con Gestor alcanzado vía Subgestor la sede llega null. */}
                      {[item.branch_treatment.treatment.name, item.branch_treatment.branch?.name].filter(Boolean).join(' · ')}
                    </span>
                  </p>
                  <p className={waste.has_sds ? 'text-emerald-700 dark:text-emerald-400' : 'text-muted-foreground'}>
                    {waste.has_sds ? 'Incluye ficha de seguridad (SDS)' : 'Sin ficha de seguridad'}
                  </p>
                </div>
                {isChosen ? (
                  <Badge className="self-start">Elegido</Badge>
                ) : (
                  <Button
                    type="button"
                    size="sm"
                    className="self-start"
                    aria-label={`Usar ${waste.name}`}
                    disabled={isApplying}
                    onClick={() => onSelect(item)}
                  >
                    Usar este preaprobado
                  </Button>
                )}
              </li>
            )
          })}
        </ul>
      )}

      {lastPage > 1 && (
        <div className="flex items-center justify-between text-xs">
          <Button
            type="button"
            size="sm"
            variant="outline"
            aria-label="Página anterior"
            disabled={page <= 1 || isLoading}
            onClick={() => setPage((current) => Math.max(1, current - 1))}
          >
            ←
          </Button>
          <span className="text-muted-foreground">
            Página {page} de {lastPage}
          </span>
          <Button
            type="button"
            size="sm"
            variant="outline"
            aria-label="Página siguiente"
            disabled={page >= lastPage || isLoading}
            onClick={() => setPage((current) => Math.min(lastPage, current + 1))}
          >
            →
          </Button>
        </div>
      )}
    </div>
  )
}
