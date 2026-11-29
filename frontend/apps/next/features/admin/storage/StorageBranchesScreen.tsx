'use client'

// Spec 026 (FR-013): entrada del menú "Áreas de almacenamiento". Lista las
// sedes de la organización con enlace a su editor. Reutiliza el listado de
// sedes (`fetchBranches`, ya acotado a la organización del usuario por el
// backend) y, para el staff de EcoLink (FR-012), el buscador de organizaciones
// para elegir de cuál. Solo las organizaciones gestoras o subgestoras tienen
// áreas (R5: el resto responde 404).
import Link from 'next/link'
import { useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { fetchBranches, type AdminBranch } from 'app/features/admin/api'
import { hasStorageAreas } from 'app/features/admin/branchFieldVisibility'
import { fetchAllPages } from 'app/features/admin/fetchAllPages'
import { useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from '../OrganizationSearchSelect'

const LINK_CLASS = 'font-medium text-sky-700 underline-offset-4 hover:underline dark:text-sky-400'

/** `design` = editor de áreas (spec 026); `inventory` = inventario (spec 027). */
export type StorageBranchesTarget = 'design' | 'inventory'

const TARGETS: Record<StorageBranchesTarget, { title: string; intro: string; path: string }> = {
  design: {
    title: 'Áreas de almacenamiento por sede',
    intro: 'Elige una sede para ver o diseñar sus pisos, áreas y espacios de almacenamiento.',
    path: 'storage',
  },
  inventory: {
    title: 'Inventario de almacenamiento por sede',
    intro: 'Elige una sede para ver qué residuos hay en cada espacio, ubicar lo recibido, trasladarlo o sacarlo.',
    path: 'storage-inventory',
  },
}

export function StorageBranchesScreen({ target: screenTarget = 'design' }: { target?: StorageBranchesTarget } = {}) {
  const copy = TARGETS[screenTarget]
  const { isAuthorized, user } = useRequireAuth('storage_areas.read')
  const isStaff = Boolean(user?.is_platform_staff)
  const ownOrganizationEligible = hasStorageAreas(user?.organization_business_roles)

  const [organization, setOrganization] = useState<{ id: number; name: string; eligible: boolean } | null>(null)
  const [branches, setBranches] = useState<AdminBranch[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(false)

  // Staff: la organización elegida; resto: la propia (el backend acota el listado).
  const target = isStaff ? (organization?.eligible ? organization.id : null) : ownOrganizationEligible ? 'own' : null

  useEffect(() => {
    if (!isAuthorized || target === null) {
      setBranches(null)
      return
    }
    let cancelled = false
    setIsLoading(true)
    setError(null)
    fetchAllPages((page) => fetchBranches({ page, perPage: 100, sort: 'name', ...(target === 'own' ? {} : { organizationId: target }) }))
      .then((items) => {
        if (!cancelled) setBranches(items)
      })
      .catch((err: unknown) => {
        if (!cancelled) setError(err instanceof Error ? err.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, target])

  if (!isAuthorized) return <EcoLinkSpinner />

  return (
    <Card>
      <CardHeader>
        <CardTitle className="text-base">{copy.title}</CardTitle>
        <p className="text-sm text-muted-foreground">{copy.intro}</p>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {isStaff && (
          <div className="max-w-md">
            <OrganizationSearchSelect
              label="Organización"
              htmlId="storageAreasOrganization"
              selectedId={organization?.id ?? null}
              selectedLabel={organization?.name ?? null}
              onSelect={(result) =>
                setOrganization({ id: result.id, name: result.legal_name, eligible: hasStorageAreas(result.business_roles?.map((role) => role.code)) })
              }
              onClear={() => setOrganization(null)}
            />
          </div>
        )}

        {isStaff && !organization && <p className="text-sm text-muted-foreground">Busca una organización gestora o subgestora para ver sus sedes.</p>}
        {isStaff && organization && !organization.eligible && (
          <p className="text-sm text-muted-foreground" role="note">
            La organización elegida no es gestora ni subgestora: sus sedes no tienen áreas de almacenamiento.
          </p>
        )}
        {!isStaff && !ownOrganizationEligible && (
          <p className="text-sm text-muted-foreground" role="note">
            Tu organización no es gestora ni subgestora: sus sedes no tienen áreas de almacenamiento.
          </p>
        )}

        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}
        {isLoading && <EcoLinkSpinner />}
        {!isLoading && branches && branches.length === 0 && <p className="text-sm text-muted-foreground">La organización no tiene sedes registradas.</p>}
        {!isLoading && branches && branches.length > 0 && (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Sede</TableHead>
                <TableHead>Código</TableHead>
                <TableHead>Municipio</TableHead>
                <TableHead>Estado</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {branches.map((item) => (
                <TableRow key={item.id}>
                  <TableCell>
                    <Link href={`/admin/branches/${item.id}/${copy.path}`} className={LINK_CLASS}>
                      {item.name}
                    </Link>
                  </TableCell>
                  <TableCell>{item.code ?? '—'}</TableCell>
                  <TableCell>{item.municipality?.name ?? '—'}</TableCell>
                  <TableCell>
                    {/* Sede inactiva: su diseño se ve en solo lectura. */}
                    <Badge variant={item.is_active ? 'default' : 'secondary'}>{item.is_active ? 'Activa' : 'Inactiva'}</Badge>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </CardContent>
    </Card>
  )
}
