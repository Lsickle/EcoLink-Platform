'use client'

import { useEffect, useState } from 'react'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { fetchMyUnloadTolerances, type MyUnloadTolerance } from 'app/features/admin/api'
import { useRequireAuth } from 'app/provider/auth'
import { UnloadToleranceField } from '../UnloadToleranceField'
import { formatPercent, toNumber } from '../unload-receptions/receptionFormat'

/**
 * Spec 015 (US5, FR-009, FR-012, aclaración 10, contracts §3): tolerancia de
 * descargue de la organización PROPIA. El ADMINISTRADOR (o quien tenga
 * `organizations.update_unload_tolerance`) del gestor o Subgestor la ve y,
 * si `can_edit`, la cambia con el PUT existente. Un gestor de referencia solo
 * la ve: la edita el personal de EcoLink. El staff recibe 403 (usa el detalle
 * de la organización). Sin frame de Figma.
 */
export function MyUnloadTolerancesScreen() {
  const { isAuthorized, user } = useRequireAuth('organizations.update_unload_tolerance')
  const [rows, setRows] = useState<MyUnloadTolerance[] | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    fetchMyUnloadTolerances()
      .then((data) => {
        if (!cancelled) setRows(data)
      })
      .catch((caught) => {
        if (!cancelled) setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  if (!isAuthorized) return <EcoLinkSpinner />

  const organizationId = user?.tenant_organization_id ?? null

  function updateRow(businessRoleId: number, value: string | number | null) {
    setRows((current) => current?.map((row) => (row.business_role_id === businessRoleId ? { ...row, unload_tolerance_percent: value } : row)) ?? current)
  }

  return (
    <div className="flex max-w-2xl flex-col gap-4">
      <p className="text-sm text-muted-foreground">
        Diferencia máxima permitida entre lo que declara el transportador y lo que recibe su planta. Si se supera, el descargue queda pendiente de
        conciliación.
      </p>
      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}
      {rows === null && !error && <EcoLinkSpinner />}
      {rows !== null && rows.length === 0 && (
        <p className="text-sm">Su organización no tiene un rol de Gestor o Subgestor con tolerancia de descargue.</p>
      )}
      {rows?.map((row) => (
        <Card key={row.business_role_id}>
          <CardHeader>
            <CardTitle>{row.name}</CardTitle>
            {!row.can_edit && (
              <CardDescription>
                Solo el personal de EcoLink puede cambiarla. Si necesita ajustarla, solicítelo a EcoLink.
              </CardDescription>
            )}
          </CardHeader>
          <CardContent>
            {row.can_edit && organizationId !== null ? (
              <UnloadToleranceField
                organizationId={organizationId}
                businessRoleId={row.business_role_id}
                roleLabel={row.name}
                value={row.unload_tolerance_percent}
                onSaved={(value) => updateRow(row.business_role_id, value)}
              />
            ) : (
              <dl className="flex flex-col gap-0.5">
                <dt className="text-sm text-muted-foreground">{`Tolerancia de descargue del ${row.name}`}</dt>
                <dd className="text-sm font-medium">
                  {toNumber(row.unload_tolerance_percent) === null ? 'Sin configurar (se aplica 0 %)' : formatPercent(row.unload_tolerance_percent)}
                </dd>
              </dl>
            )}
          </CardContent>
        </Card>
      ))}
    </div>
  )
}
