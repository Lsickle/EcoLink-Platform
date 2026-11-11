'use client'

import { useEffect, useMemo, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { fetchRetentionExpiredManifestLoads, type ManifestLoadRow } from 'app/features/admin/api'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from '../OrganizationSearchSelect'
import { ManifestRetentionBadge } from './ManifestRetentionBadge'
import { formatDateTime, manifestStatusBadge, manifestStatusLabel } from './manifestFormat'

const PER_PAGE = 15
const ALL_YEARS = 'all'
const YEARS_BACK = 10

/**
 * Spec 013 (FR-022, US6, P6): manifiestos cuya conservación de 5 años ya
 * venció, incluidos los anulados (RN-MAN-022), ordenados por fecha de
 * vencimiento. Solo el personal de EcoLink (el backend responde 403 a los
 * demás; la entrada del menú es `audience: 'staff'`). Nada se borra: la
 * pantalla solo informa.
 */
export function RetentionExpiredListScreen() {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('manifest_loads.read')
  const isPlatformStaff = Boolean(user?.is_platform_staff)

  const [rows, setRows] = useState<ManifestLoadRow[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [organizationId, setOrganizationId] = useState<number | null>(null)
  const [organizationLabel, setOrganizationLabel] = useState<string | null>(null)
  const [year, setYear] = useState(ALL_YEARS)
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)

  const yearItems = useMemo(() => {
    const current = new Date().getFullYear()
    const years = Array.from({ length: YEARS_BACK + 1 }, (_, index) => String(current - index))
    return [{ value: ALL_YEARS, label: 'Todos los años' }, ...years.map((value) => ({ value, label: value }))]
  }, [])

  useEffect(() => {
    if (!isAuthorized || !isPlatformStaff) return
    let cancelled = false
    setIsLoading(true)
    fetchRetentionExpiredManifestLoads({
      organizationId: organizationId ?? undefined,
      year: year === ALL_YEARS ? undefined : Number(year),
      page,
      perPage: PER_PAGE,
    })
      .then((result) => {
        if (cancelled) return
        setRows(result.data)
        setLastPage(result.last_page)
        setTotal(result.total)
        setLoadError(null)
      })
      .catch((error) => {
        if (!cancelled) setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, isPlatformStaff, organizationId, year, page])

  if (!isAuthorized) return <EcoLinkSpinner />

  if (!isPlatformStaff) {
    return (
      <p className="text-sm text-destructive" role="alert">
        Solo el personal de EcoLink consulta los manifiestos con conservación vencida.
      </p>
    )
  }

  return (
    <div className="flex flex-col gap-4">
      <p className="rounded-lg border border-border bg-muted/40 p-3 text-sm">
        Manifiestos cuyo periodo de conservación de 5 años ya terminó. No se borra nada: el manifiesto, sus firmas y su PDF se
        conservan y se pueden consultar y descargar.
      </p>
      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
        <div className="sm:w-64">
          <OrganizationSearchSelect
            label="Transportador"
            htmlId="retentionExpiredOrganizationFilter"
            selectedId={organizationId}
            selectedLabel={organizationLabel}
            onSelect={(result) => {
              setOrganizationId(result.id)
              setOrganizationLabel(result.legal_name)
              setPage(1)
            }}
            onClear={() => {
              setOrganizationId(null)
              setOrganizationLabel(null)
              setPage(1)
            }}
          />
        </div>
        <Select
          items={yearItems}
          value={year}
          onValueChange={(value) => {
            if (!value) return
            setYear(value as string)
            setPage(1)
          }}
        >
          <SelectTrigger aria-label="Año de vencimiento" className="w-full sm:w-48">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {yearItems.map((item) => (
              <SelectItem key={item.value} value={item.value}>
                {item.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      {loadError && (
        <p className="text-sm text-destructive" role="alert">
          {loadError}
        </p>
      )}

      {isLoading ? (
        <EcoLinkSpinner />
      ) : (
        <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Número</TableHead>
                <TableHead>Transportador</TableHead>
                <TableHead>Generador</TableHead>
                <TableHead>Sede</TableHead>
                <TableHead>Firmado</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Conservación</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.length === 0 && (
                <TableRow>
                  <TableCell colSpan={7} className="text-center text-muted-foreground">
                    No hay manifiestos con la conservación vencida.
                  </TableCell>
                </TableRow>
              )}
              {rows.map((row) => (
                <TableRow key={row.id}>
                  <TableCell>
                    <Button variant="link" className="h-auto p-0" onClick={() => router.push(`/admin/manifest-loads/${row.id}`)}>
                      {row.manifest_number}
                    </Button>
                  </TableCell>
                  <TableCell className="text-muted-foreground">{row.carrier?.legal_name ?? '—'}</TableCell>
                  <TableCell className="text-muted-foreground">{row.generator?.legal_name ?? '—'}</TableCell>
                  <TableCell className="text-muted-foreground">{row.branch?.name ?? '—'}</TableCell>
                  <TableCell className="text-muted-foreground">{formatDateTime(row.signed_at)}</TableCell>
                  <TableCell>
                    <Badge variant={manifestStatusBadge(row.status?.code)}>{manifestStatusLabel(row.status)}</Badge>
                  </TableCell>
                  <TableCell>
                    <ManifestRetentionBadge retention={row.retention} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
        <span className="text-sm text-muted-foreground">{`${total} manifiestos`}</span>
        <div className="flex items-center gap-2">
          <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((current) => current - 1)}>
            Anterior
          </Button>
          <span className="text-sm text-muted-foreground">
            Página {page} de {lastPage}
          </span>
          <Button variant="outline" size="sm" disabled={page >= lastPage} onClick={() => setPage((current) => current + 1)}>
            Siguiente
          </Button>
        </div>
      </div>
    </div>
  )
}
