'use client'

import { useRouter } from 'next/navigation'
import { useCallback, useEffect, useState } from 'react'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { NotFoundError } from 'app/lib/api-client'
import { conciliationRejectionOf, getConciliationGroup, openConciliation } from 'app/features/admin/conciliationApi'
import type { ConciliationGroupDetail } from 'app/features/admin/conciliationTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { groupTitle } from '../unload-receptions/receptionFormat'
import { ConciliationComparisonTable, InfoField } from './ConciliationComparison'
import { ConciliationProposalForm } from './ConciliationProposalForm'

const NOT_FOUND_MESSAGE = 'No se encontró el grupo o no tiene acceso a él.'

function detailHref(uuid: string): string {
  return `/admin/conciliations/${encodeURIComponent(uuid)}`
}

/**
 * FR-003: solo hay dos causas de "una sola parte". Si transportadora y
 * receptora son la misma organización es la segunda; si no, la receptora es
 * un gestor externo (modo externo de la spec 015).
 */
function singlePartyReason(group: ConciliationGroupDetail): string {
  const carrier = group.carrier_organization
  const receiver = group.receiving_organization
  if (carrier.id === receiver.id) {
    return `No hay contraparte que acepte o rechace: la transportadora y la receptora son la misma organización (${carrier.name ?? '—'}).`
  }
  return `No hay contraparte que acepte o rechace: ${receiver.name ?? 'la receptora'} es un gestor externo que no opera en EcoLink.`
}

/**
 * Spec 019 (T019, US1 escenario 1, FR-005, FR-013, research R11): comparativo
 * de un grupo tratamiento · gestor fuera de tolerancia y formulario para
 * abrir la conciliación (contracts §2–§3). Si el grupo ya tiene una
 * conciliación (§2 con `conciliation_uuid`, o 409 `CONCILIATION_EXISTS` al
 * abrir), redirige a su detalle. 404 idéntico para inexistente o no visible
 * (FR-016).
 */
export function ConciliationGroupScreen({ groupId }: { groupId: string }) {
  const { isAuthorized } = useRequireAuth('conciliations.read')
  const router = useRouter()
  const [group, setGroup] = useState<ConciliationGroupDetail | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      const result = await getConciliationGroup(groupId)
      if (result.kind === 'existing') {
        router.replace(detailHref(result.conciliationUuid))
        return
      }
      setGroup(result.group)
      setLoadError(null)
    } catch (error) {
      setLoadError(error instanceof NotFoundError ? NOT_FOUND_MESSAGE : error instanceof Error ? error.message : 'Error inesperado.')
    }
  }, [groupId, router])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  if (!isAuthorized || (!group && !loadError)) return <EcoLinkSpinner />
  if (!group) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const current = group

  function handleError(error: unknown): boolean {
    const rejection = conciliationRejectionOf(error)
    if (rejection?.code === 'CONCILIATION_EXISTS' && rejection.conciliation_uuid) {
      router.replace(detailHref(rejection.conciliation_uuid))
      return true
    }
    return false
  }

  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardHeader>
          <CardTitle className="text-base">{groupTitle(current)}</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <InfoField label="Recorrido">{current.route.code ?? '—'}</InfoField>
            <InfoField label="Sede receptora">{current.receiving_branch.name ?? '—'}</InfoField>
            <InfoField label="Pesado">{formatDateTime(current.weighed_at)}</InfoField>
            <InfoField label="Transportadora">{current.carrier_organization.name ?? '—'}</InfoField>
            <InfoField label="Receptora">{current.receiving_organization.name ?? '—'}</InfoField>
          </div>
          <ConciliationComparisonTable group={current} />
        </CardContent>
      </Card>

      {current.mode === 'SINGLE_PARTY' ? (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Registrar cantidad conciliada</CardTitle>
          </CardHeader>
          <CardContent>
            {/*
              T028 (US3, FR-011): una sola parte. Misma llamada `openConciliation`
              (el servidor decide el modo, R3); la conciliación nace Acordada.
            */}
            <div className="flex flex-col gap-3">
              <p className="rounded-md border border-border bg-muted/40 p-2 text-sm" role="note">
                {singlePartyReason(current)}
              </p>
              {current.permissions.can_register_single_party ? (
                <>
                  <p className="text-sm text-muted-foreground">
                    Registre la cantidad conciliada con su motivo y al menos una evidencia (por ejemplo, el comprobante del gestor). Queda
                    acordada de inmediato y marcada como de una sola parte. El peso de báscula y el manifiesto no cambian.
                  </p>
                  <ConciliationProposalForm
                    mode="open"
                    singleParty
                    loadedWeightKg={current.loaded_weight_kg}
                    submit={(values) => openConciliation({ groupId: current.group_id, ...values })}
                    onSubmitted={(result) => router.push(detailHref(result.conciliation.uuid))}
                    onError={handleError}
                  />
                </>
              ) : (
                <p className="text-sm text-muted-foreground">
                  Puede consultar este grupo, pero no registrar la conciliación: la registra un usuario con permiso de conciliación de la
                  transportadora.
                </p>
              )}
            </div>
          </CardContent>
        </Card>
      ) : (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Abrir conciliación</CardTitle>
          </CardHeader>
          <CardContent>
            {current.permissions.can_open ? (
              <div className="flex flex-col gap-3">
                <p className="text-sm text-muted-foreground">
                  Proponga la cantidad conciliada del grupo con su motivo. La otra organización podrá aceptarla o rechazarla con una
                  contrapropuesta. El peso de báscula y el manifiesto no cambian.
                </p>
                <ConciliationProposalForm
                  mode="open"
                  loadedWeightKg={current.loaded_weight_kg}
                  submit={(values) => openConciliation({ groupId: current.group_id, ...values })}
                  onSubmitted={(result) => router.push(detailHref(result.conciliation.uuid))}
                  onError={handleError}
                />
              </div>
            ) : (
              <p className="text-sm text-muted-foreground">
                Puede consultar este grupo, pero no abrir la conciliación: lo hacen los usuarios con permiso de conciliación de la
                transportadora o de la receptora.
              </p>
            )}
          </CardContent>
        </Card>
      )}
    </div>
  )
}
