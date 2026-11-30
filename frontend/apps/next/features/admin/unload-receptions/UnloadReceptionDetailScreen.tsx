'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  ApiValidationError,
  ConflictError,
  fetchPlantUnloadReception,
  receptionRejectionOf,
  reweighUnloadReception,
  weighUnloadReception,
  type PlantUnloadReception,
} from 'app/features/admin/api'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import type { ReceptionGroupHandling } from 'app/features/admin/receivedLotsTypes'
import { ConciliationBadge } from './ConciliationBadge'
import { ReceptionGroupHandlingPanel } from './ReceptionGroupHandlingPanel'
import { WeightDistributionBadge } from './WeightDistributionBadge'
import {
  DECLARED_BY_CARRIER_LABEL,
  RECEPTION_STATUS_BADGE,
  TEXTAREA_CLASS,
  formatKg,
  formatPercent,
  formatSignedKg,
  groupCounts,
  groupTitle,
  receptionStatusLabel,
  toNumber,
  parseDecimalInput,
  DECIMAL_INPUT_PROPS,
  INVALID_DECIMAL_MESSAGE,
  isInvalidDecimalInput,
  kgInputValue,
} from './receptionFormat'

const CONFLICT_MESSAGE = 'La recepción cambió mientras la editaba. Se cargó la versión vigente; revise y vuelva a intentar.'

function errorText(error: unknown): string {
  const rejected = receptionRejectionOf(error)
  if (rejected) return rejected.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex min-w-0 flex-col gap-0.5">
      <span className="text-xs text-muted-foreground">{label}</span>
      <span className="text-sm break-words">{children}</span>
    </div>
  )
}

/**
 * Spec 015 (T032, US2, FR-005, FR-007, FR-010 a FR-012, aclaración 15):
 * detalle de una recepción vista por la planta. Con `can_weigh` registra el
 * peso recibido de cada grupo (genera el MDE); con `can_reweigh`, antes de
 * las dos firmas, corrige con motivo (anula el MDE y genera otro). Muestra
 * diferencia en kg y %, tolerancia aplicada y la marca de conciliación.
 * Solo datos de su planta (FR-018): sin "sigue a bordo" ni Generadores.
 */
export function UnloadReceptionDetailScreen({ receptionId }: { receptionId: string }) {
  // Spec 029: se abre con la lectura del lado de planta (`.read`) o con `.weigh`.
  const { isAuthorized, user } = useRequireAuth(['unload_receptions.read', 'unload_receptions.weigh'])
  // Pesar, corregir el peso y cerrar solo con `.weigh` (además de lo que diga el servidor).
  const hasWeighPermission = (user?.permissions ?? []).includes('unload_receptions.weigh')
  // H7 (spec 019): "Por conciliar" enlaza al grupo solo con `conciliations.read`.
  const canReadConciliations = (user?.permissions ?? []).includes('conciliations.read')
  const [reception, setReception] = useState<PlantUnloadReception | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [weights, setWeights] = useState<Record<number, string>>({})
  const [reweighing, setReweighing] = useState(false)
  const [reason, setReason] = useState('')
  const [formError, setFormError] = useState<string | null>(null)
  const [reasonError, setReasonError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)

  const load = useCallback(async () => {
    try {
      const result = await fetchPlantUnloadReception(receptionId)
      setReception(result.reception)
      setLoadError(null)
    } catch (error) {
      setLoadError(errorText(error))
    }
  }, [receptionId])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  if (!isAuthorized || (!reception && !loadError)) return <EcoLinkSpinner />
  if (!reception) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const current = reception
  const canWeigh = hasWeighPermission && current.status === 'DECLARED' && Boolean(current.permissions.can_weigh)
  const canReweigh = hasWeighPermission && current.status === 'WEIGHED' && Boolean(current.permissions.can_reweigh)
  const editing = canWeigh || (canReweigh && reweighing)

  function collectGroups() {
    if (current.groups.some((group) => isInvalidDecimalInput(weights[group.id]))) {
      setFormError(INVALID_DECIMAL_MESSAGE)
      return null
    }
    const groups = current.groups.map((group) => ({ id: group.id, received_weight_kg: parseDecimalInput(weights[group.id]) }))
    if (groups.some((group) => group.received_weight_kg === null || group.received_weight_kg < 0)) {
      setFormError('Escriba los kg recibidos de cada grupo.')
      return null
    }
    return groups.map((group) => ({ id: group.id, received_weight_kg: group.received_weight_kg as number }))
  }

  async function submit() {
    setFormError(null)
    setReasonError(null)
    const groups = collectGroups()
    if (!groups) return
    if (!canWeigh && reason.trim() === '') {
      setReasonError('Escriba el motivo de la corrección.')
      return
    }
    setIsWorking(true)
    try {
      const result = canWeigh
        ? await weighUnloadReception(receptionId, { expectedVersion: current.version, groups })
        : await reweighUnloadReception(receptionId, { expectedVersion: current.version, reason: reason.trim(), groups })
      setReception(result.reception)
      setWeights({})
      setReweighing(false)
      setReason('')
    } catch (error) {
      if (error instanceof ConflictError) {
        setFormError(CONFLICT_MESSAGE)
        await load()
      } else {
        setFormError(errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  // Spec 028 (T018, FR-001): actualiza el manejo del grupo con la respuesta del PUT.
  function handlingSaved(groupId: number, handling: ReceptionGroupHandling) {
    setReception((previous) =>
      previous ? { ...previous, groups: previous.groups.map((group) => (group.id === groupId ? { ...group, handling } : group)) } : previous
    )
  }

  const handledGroups = current.groups.filter((group) => group.handling)
  const manifest = current.manifest_unload
  const showResults = current.status === 'WEIGHED' || current.status === 'CLOSED'

  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardHeader className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <CardTitle className="text-base">{`Recepción en ${current.plant.name}`}</CardTitle>
          <div className="flex flex-wrap gap-2">
            <Badge variant={RECEPTION_STATUS_BADGE[current.status]}>{receptionStatusLabel(current.status)}</Badge>
            {current.requires_conciliation && <ConciliationBadge />}
          </div>
        </CardHeader>
        <CardContent className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <InfoField label="Recorrido">{current.route.route_code ?? '—'}</InfoField>
          <InfoField label="Transportador">{current.route.carrier_name ?? '—'}</InfoField>
          <InfoField label="Vehículo">{current.route.vehicle_plate ?? '—'}</InfoField>
          <InfoField label="Conductor">{current.route.driver_name ?? '—'}</InfoField>
          <InfoField label="Llegada">{formatDateTime(current.arrived_at)}</InfoField>
          <InfoField label="Declarado">{formatDateTime(current.declared_at)}</InfoField>
          {current.weighed_at && <InfoField label="Pesado">{formatDateTime(current.weighed_at)}</InfoField>}
          {current.closed_at && <InfoField label="Cerrado">{formatDateTime(current.closed_at)}</InfoField>}
          {/* Spec 020 (T045, FR-023, FR-024, contracts §1b/§7): "Solicitar distribución"
              solo si el backend manda `can_request` (la receptora recibe false); al
              solicitar, el botón abre la matriz. `null` = descargue sin cerrar. */}
          {current.weight_distribution && (
            <InfoField label="Distribución de pesos">
              <WeightDistributionBadge distribution={current.weight_distribution} receptionUuid={current.uuid ?? null} />
            </InfoField>
          )}
          {manifest && (
            <InfoField label="Manifiesto de descargue">
              <span className="flex flex-wrap items-center gap-2">
                <Link
                  href={`/admin/manifest-unloads/${manifest.id}`}
                  className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
                >
                  {manifest.manifest_number}
                </Link>
                {manifest.status && <Badge variant="outline">{manifest.status.name}</Badge>}
              </span>
            </InfoField>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Grupos descargados</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          {canReweigh && reweighing && manifest && (
            <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
              {`Se anula el manifiesto ${manifest.manifest_number} y se genera otro con el peso corregido; las firmas empiezan de cero.`}
            </p>
          )}
          <div className="overflow-x-auto rounded-lg border border-border">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Tratamiento · gestor</TableHead>
                  <TableHead className="text-right">Cargado</TableHead>
                  <TableHead className="text-right">Declarado</TableHead>
                  <TableHead className="text-right">Recibido</TableHead>
                  <TableHead className="text-right">Diferencia</TableHead>
                  <TableHead className="text-right">%</TableHead>
                  <TableHead className="text-right">Tolerancia</TableHead>
                  <TableHead>Conciliación</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {current.groups.map((group) => {
                  const title = groupTitle(group)
                  return (
                    <TableRow key={group.id}>
                      <TableCell className="align-top">
                        <div className="flex flex-col gap-0.5">
                          <span className="font-medium">{title}</span>
                          <span className="text-xs text-muted-foreground">{groupCounts(group)}</span>
                          {group.missing_weight_count > 0 && (
                            <span className="text-xs text-amber-800 dark:text-amber-200">
                              {`${group.missing_weight_count} ${group.missing_weight_count === 1 ? 'residuo sin peso' : 'residuos sin peso'}: comparación incompleta`}
                            </span>
                          )}
                        </div>
                      </TableCell>
                      <TableCell className="text-right align-top tabular-nums">{formatKg(group.loaded_weight_kg)}</TableCell>
                      <TableCell className="text-right align-top tabular-nums">
                        <div className="flex flex-col items-end gap-0.5">
                          <span>{formatKg(group.declared_unload_kg)}</span>
                          {group.partial_reason && (
                            <span className="max-w-48 text-xs break-words whitespace-normal text-muted-foreground">{`Parcial: ${group.partial_reason}`}</span>
                          )}
                        </div>
                      </TableCell>
                      <TableCell className="text-right align-top">
                        {editing ? (
                          <div className="flex flex-col items-end gap-1">
                            <Label htmlFor={`weigh-${group.id}`} required className="sr-only">
                              {`Kg recibidos · ${title}`}
                            </Label>
                            <Input
                              id={`weigh-${group.id}`}
                              {...DECIMAL_INPUT_PROPS}
                              className="w-32 text-right"
                              aria-required="true"
                              placeholder="kg"
                              value={weights[group.id] ?? ''}
                              onChange={(event) => setWeights((value) => ({ ...value, [group.id]: event.target.value }))}
                            />
                          </div>
                        ) : (
                          <span className="tabular-nums">{formatKg(group.received_weight_kg)}</span>
                        )}
                      </TableCell>
                      <TableCell className="text-right align-top tabular-nums">{showResults ? formatSignedKg(group.discrepancy_kg) : '—'}</TableCell>
                      <TableCell className="text-right align-top tabular-nums">
                        {showResults ? formatPercent(group.discrepancy_percentage, true) : '—'}
                      </TableCell>
                      <TableCell className="text-right align-top tabular-nums">{showResults ? formatPercent(group.tolerance_percent) : '—'}</TableCell>
                      <TableCell className="align-top">
                        {!showResults ? '—' : group.requires_conciliation ? (
                          <ConciliationBadge groupId={group.id} conciliation={group.conciliation} canReadConciliations={canReadConciliations} />
                        ) : (
                          <Badge variant="outline">Dentro de la tolerancia</Badge>
                        )}
                      </TableCell>
                    </TableRow>
                  )
                })}
              </TableBody>
            </Table>
          </div>

          {current.received_weight_declared_by === 'CARRIER' && <p className="text-xs text-muted-foreground">{DECLARED_BY_CARRIER_LABEL}.</p>}

          {canReweigh && reweighing && (
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="reweighReason" required>
                Motivo de la corrección
              </Label>
              <textarea
                id="reweighReason"
                aria-required="true"
                aria-invalid={Boolean(reasonError)}
                maxLength={2000}
                className={TEXTAREA_CLASS}
                value={reason}
                onChange={(event) => setReason(event.target.value)}
              />
              {reasonError && <p className="text-sm text-destructive">{reasonError}</p>}
            </div>
          )}

          {formError && (
            <p className="text-sm text-destructive" role="alert">
              {formError}
            </p>
          )}

          <div className="flex flex-col gap-2 sm:flex-row sm:justify-end">
            {canWeigh && (
              <Button type="button" disabled={isWorking} onClick={() => void submit()}>
                Registrar peso recibido
              </Button>
            )}
            {canReweigh && !reweighing && (
              <Button
                type="button"
                variant="outline"
                disabled={isWorking}
                onClick={() => {
                  // T038b (M3): se corrige partiendo del peso recibido vigente.
                  setWeights(Object.fromEntries(current.groups.map((group) => [group.id, kgInputValue(group.received_weight_kg)])))
                  setReweighing(true)
                }}
              >
                Corregir peso
              </Button>
            )}
            {canReweigh && reweighing && (
              <>
                <Button
                  type="button"
                  variant="outline"
                  disabled={isWorking}
                  onClick={() => {
                    setReweighing(false)
                    setWeights({})
                    setFormError(null)
                    setReasonError(null)
                  }}
                >
                  Cancelar
                </Button>
                <Button type="button" disabled={isWorking} onClick={() => void submit()}>
                  Guardar corrección
                </Button>
              </>
            )}
          </div>
          {current.status === 'WEIGHED' && !reweighing && (
            <p className="text-sm text-muted-foreground">
              Falta firmar el manifiesto de descargue: primero quien recibe en la planta y después el conductor o el auxiliar.
            </p>
          )}
        </CardContent>
      </Card>

      {/* Spec 028 (T018, US1, FR-001–FR-003, contracts §1): solo con el descargue
          cerrado, para el gestor del grupo y el staff (el backend manda `handling`). */}
      {handledGroups.length > 0 && (
        <section aria-label="Manejo de los residuos recibidos">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Manejo de los residuos recibidos</CardTitle>
              <p className="text-sm text-muted-foreground">
                Por cada grupo, elija si lo maneja como un solo residuo agrupado (para tratarlo sin esperar la distribución de pesos) o residuo por
                residuo. Solo se puede cambiar mientras el grupo no tenga nada tratado ni almacenado.
              </p>
            </CardHeader>
            <CardContent className="flex flex-col gap-3">
              {handledGroups.map((group) => (
                <ReceptionGroupHandlingPanel key={group.id} group={group} onSaved={handlingSaved} onReload={() => void load()} />
              ))}
            </CardContent>
          </Card>
        </section>
      )}
    </div>
  )
}
