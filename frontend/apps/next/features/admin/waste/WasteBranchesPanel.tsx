'use client'

import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  excludeBranchWaste,
  fetchWasteBranches,
  includeBranchWaste,
  type AdminWasteBranch,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { InfoTooltip } from '../PermissionInfoTooltips'

// Texto de la ayuda (spec 005, FR-025). Se exporta aparte del tooltip para
// poder testear el contenido: el popup vive en un portal y solo existe
// mientras está abierto (mismo criterio que `PermissionLevelLegend`).
export function WasteBranchesLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Sucursales del residuo</p>
      <p className="mt-1 text-xs text-muted-foreground">
        Al declararse, el residuo queda habilitado en todas las sucursales de la organización, incluidas las que se
        creen después.
      </p>
      <p className="mt-2 text-xs text-muted-foreground">
        Excluya las sucursales donde no se genera: desde ellas no se podrá pedir su recolección en una solicitud de
        servicio.
      </p>
      <p className="mt-2 text-xs text-muted-foreground">Puede volver a incluirlas cuando quiera.</p>
    </>
  )
}

export function WasteBranchesInfo() {
  return (
    <InfoTooltip label="Ver cómo se habilita el residuo en las sucursales">
      <WasteBranchesLegend />
    </InfoTooltip>
  )
}

// Pestaña "Sucursales" del detalle del residuo (spec 005, US6: FR-023/FR-024),
// el espejo de `BranchWastesPanel`: todas las sedes de la organización con el
// estado del residuo en cada una. Sin paginación (contracts/api.md). Los
// botones dependen de `can_manage`, que decide el backend.
//
// Se monta solo con la pestaña activa (Radix desmonta el contenido inactivo),
// así que la carga es perezosa como la del resto de pestañas.
export function WasteBranchesPanel({ wasteId }: { wasteId: number | string }) {
  const [branches, setBranches] = useState<AdminWasteBranch[]>([])
  const [canManage, setCanManage] = useState(false)
  const [hasLoaded, setHasLoaded] = useState(false)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [pendingBranchId, setPendingBranchId] = useState<number | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchWasteBranches(wasteId)
      .then((result) => {
        if (cancelled) return
        setBranches(result.data)
        setCanManage(result.can_manage)
        setLoadError(null)
        setHasLoaded(true)
      })
      .catch((error) => {
        if (cancelled) return
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
        setHasLoaded(true)
      })
    return () => {
      cancelled = true
    }
  }, [wasteId])

  async function toggleExclusion(branch: AdminWasteBranch) {
    setActionError(null)
    setPendingBranchId(branch.id)
    try {
      if (branch.is_excluded) {
        await includeBranchWaste(branch.id, wasteId)
      } else {
        await excludeBranchWaste(branch.id, wasteId)
      }
      // Vuelve a pedir la lista: quién/cuándo excluyó lo trae el backend. Se
      // espera aquí para que la fila siga en "Guardando…" hasta que llega la
      // lista nueva (pedido del usuario, 2026-11-05).
      const result = await fetchWasteBranches(wasteId)
      setBranches(result.data)
      setCanManage(result.can_manage)
      setLoadError(null)
    } catch (error) {
      setActionError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setPendingBranchId(null)
    }
  }

  const columnCount = canManage ? 3 : 2

  return (
    <div className="flex flex-col gap-3">
      <p className="flex items-center gap-1.5 text-sm text-muted-foreground">
        Sucursales de la organización donde aplica este residuo.
        <WasteBranchesInfo />
      </p>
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
      {!hasLoaded ? (
        <EcoLinkSpinner />
      ) : loadError && branches.length === 0 ? null : (
        <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Sucursal</TableHead>
                <TableHead>En este residuo</TableHead>
                {canManage && <TableHead className="text-right">Acción</TableHead>}
              </TableRow>
            </TableHeader>
            <TableBody>
              {branches.length === 0 && (
                <TableRow>
                  <TableCell colSpan={columnCount} className="text-center text-muted-foreground">
                    La organización no tiene sucursales registradas.
                  </TableCell>
                </TableRow>
              )}
              {branches.map((branch) => (
                <TableRow key={branch.id}>
                  <TableCell>
                    <div className="flex flex-col gap-0.5">
                      <span className="flex flex-wrap items-center gap-2">
                        {branch.name}
                        {!branch.is_active && <Badge variant="secondary">Inactiva</Badge>}
                      </span>
                      {branch.code && <span className="text-xs text-muted-foreground">{branch.code}</span>}
                    </div>
                  </TableCell>
                  <TableCell>
                    <div className="flex flex-col gap-0.5">
                      <Badge variant={branch.is_excluded ? 'secondary' : 'default'} className="w-fit">
                        {branch.is_excluded ? 'Excluido' : 'Aplica'}
                      </Badge>
                      {branch.is_excluded && (branch.excluded_by || branch.excluded_at) && (
                        <span className="text-xs text-muted-foreground">
                          {branch.excluded_by ? `por ${branch.excluded_by.username}` : ''}
                          {branch.excluded_by && branch.excluded_at ? ' · ' : ''}
                          {branch.excluded_at ? formatDate(branch.excluded_at) : ''}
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
                        disabled={pendingBranchId !== null}
                        aria-label={
                          branch.is_excluded
                            ? `Incluir el residuo en ${branch.name}`
                            : `Excluir el residuo de ${branch.name}`
                        }
                        onClick={() => toggleExclusion(branch)}
                      >
                        {pendingBranchId === branch.id ? 'Guardando…' : branch.is_excluded ? 'Incluir' : 'Excluir'}
                      </Button>
                    </TableCell>
                  )}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  )
}
