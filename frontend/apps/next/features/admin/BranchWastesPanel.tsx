'use client'

import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  excludeBranchWaste,
  fetchBranchWastes,
  includeBranchWaste,
  type AdminBranchWaste,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'

const PER_PAGE = 15
const SEARCH_DEBOUNCE_MS = 300

// Pestaña "Residuos" del detalle de la sede (spec 005, FR-006/FR-007/FR-008).
// Un residuo de la organización aplica en TODAS sus sedes salvo exclusión
// explícita (FR-001); aquí se ve el estado en ESTA sede y, si el backend
// devuelve `can_manage` (branches.update sobre la sede), se excluye o se
// vuelve a incluir. El permiso lo decide el backend, no el cliente.
//
// Se monta solo cuando la pestaña está activa (Radix desmonta el contenido
// inactivo), así que la carga es perezosa como la de Tratamientos.
export function BranchWastesPanel({ branchId }: { branchId: number | string }) {
  const [wastes, setWastes] = useState<AdminBranchWaste[]>([])
  const [canManage, setCanManage] = useState(false)
  const [isLoading, setIsLoading] = useState(true)
  const [hasLoaded, setHasLoaded] = useState(false)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [pendingWasteId, setPendingWasteId] = useState<number | null>(null)

  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)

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
    setIsLoading(true)
    fetchBranchWastes(branchId, { page, perPage: PER_PAGE, search: search || undefined })
      .then((result) => {
        if (cancelled) return
        setWastes(result.data)
        setCanManage(result.can_manage)
        setLastPage(Math.max(result.meta.last_page, 1))
        setTotal(result.meta.total)
        setLoadError(null)
        setHasLoaded(true)
      })
      .catch((error) => {
        if (cancelled) return
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [branchId, page, search])

  async function toggleExclusion(waste: AdminBranchWaste) {
    setActionError(null)
    setPendingWasteId(waste.id)
    try {
      if (waste.is_excluded) {
        await includeBranchWaste(branchId, waste.id)
      } else {
        await excludeBranchWaste(branchId, waste.id)
      }
      // Se vuelve a pedir la página: trae quién/cuándo excluyó desde el
      // backend en vez de inventarlo en el cliente. Se espera aquí, y no con
      // un efecto aparte, para que la fila siga en "Guardando…" hasta que
      // llega la página nueva (pedido del usuario, 2026-11-05).
      const result = await fetchBranchWastes(branchId, { page, perPage: PER_PAGE, search: search || undefined })
      setWastes(result.data)
      setCanManage(result.can_manage)
      setLastPage(Math.max(result.meta.last_page, 1))
      setTotal(result.meta.total)
      setLoadError(null)
    } catch (error) {
      setActionError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setPendingWasteId(null)
    }
  }

  const rangeStart = total === 0 ? 0 : (page - 1) * PER_PAGE + 1
  const rangeEnd = Math.min(page * PER_PAGE, total)
  const columnCount = canManage ? 5 : 4

  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-muted-foreground">
        Los residuos de la organización aplican en todas sus sedes. Excluya los que no se generan en esta sede: no
        podrán pedirse en solicitudes de servicio de esta sede.
      </p>
      <Input
        placeholder="Buscar por nombre o código…"
        value={searchInput}
        onChange={(event) => setSearchInput(event.target.value)}
        aria-label="Buscar residuos de la sede"
        className="max-w-sm"
      />
      {loadError && (
        <p className="text-sm text-destructive" role="alert">
          {loadError}
        </p>
      )}
      {actionError && (
        <p className="text-sm text-destructive" role="alert">
          {actionError}
        </p>
      )}
      {isLoading && !hasLoaded ? (
        <EcoLinkSpinner />
      ) : (
        <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Código</TableHead>
                <TableHead>Residuo</TableHead>
                <TableHead>Categoría</TableHead>
                <TableHead>En esta sede</TableHead>
                {canManage && <TableHead className="text-right">Acción</TableHead>}
              </TableRow>
            </TableHeader>
            <TableBody>
              {wastes.length === 0 && (
                <TableRow>
                  <TableCell colSpan={columnCount} className="text-center text-muted-foreground">
                    {search ? 'Ningún residuo coincide con la búsqueda.' : 'La organización no tiene residuos registrados.'}
                  </TableCell>
                </TableRow>
              )}
              {wastes.map((waste) => (
                <TableRow key={waste.id}>
                  <TableCell>{waste.code ?? '—'}</TableCell>
                  <TableCell>{waste.name}</TableCell>
                  <TableCell className="text-muted-foreground">{waste.waste_category?.name ?? '—'}</TableCell>
                  <TableCell>
                    <div className="flex flex-col gap-0.5">
                      <Badge variant={waste.is_excluded ? 'secondary' : 'default'} className="w-fit">
                        {waste.is_excluded ? 'Excluido' : 'Aplica'}
                      </Badge>
                      {waste.is_excluded && (waste.excluded_by || waste.excluded_at) && (
                        <span className="text-xs text-muted-foreground">
                          {waste.excluded_by ? `por ${waste.excluded_by.username}` : ''}
                          {waste.excluded_by && waste.excluded_at ? ' · ' : ''}
                          {waste.excluded_at ? formatDate(waste.excluded_at) : ''}
                        </span>
                      )}
                    </div>
                  </TableCell>
                  {canManage && (
                    <TableCell className="text-right">
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={pendingWasteId !== null}
                        aria-label={
                          waste.is_excluded ? `Incluir ${waste.name} en la sede` : `Excluir ${waste.name} de la sede`
                        }
                        onClick={() => toggleExclusion(waste)}
                      >
                        {pendingWasteId === waste.id ? 'Guardando…' : waste.is_excluded ? 'Incluir' : 'Excluir'}
                      </Button>
                    </TableCell>
                  )}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
        <span className="text-sm text-muted-foreground">
          Mostrando {rangeStart}–{rangeEnd} de {total} residuos
        </span>
        <div className="flex items-center gap-2">
          <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((current) => current - 1)}>
            Anterior
          </Button>
          <span className="text-sm text-muted-foreground">
            Página {page} de {lastPage}
          </span>
          <Button
            variant="outline"
            size="sm"
            disabled={page >= lastPage}
            onClick={() => setPage((current) => current + 1)}
          >
            Siguiente
          </Button>
        </div>
      </div>
    </div>
  )
}
