'use client'

import Link from 'next/link'
import { useCallback, useEffect, useMemo, useState } from 'react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import {
  annulWeightDistribution,
  confirmWeightDistribution,
  getWeightDistribution,
  saveWeightDistributionDraft,
  weightDistributionCellErrorsOf,
  weightDistributionRejectionOf,
} from 'app/features/admin/weightDistributionApi'
import type {
  WeightDistributionDetail,
  WeightDistributionMode,
  WeightDistributionTimelineEvent,
  WeightDistributionUnbalancedGroup,
} from 'app/features/admin/weightDistributionTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { InfoField } from '../conciliations/ConciliationComparison'
import { formatSignedKg, groupTitle } from '../unload-receptions/receptionFormat'
import { DistributionMatrix } from './DistributionMatrix'
import { distributionMatrixSummary, initialMatrixValues, matrixCellPayload, type MatrixValues } from './distributionMatrixMath'
import { TemplateImportPanel } from './TemplateImportPanel'
import { AnnulDistributionDialog } from './AnnulDistributionDialog'
import { DISTRIBUTION_STATUS_LABEL, DISTRIBUTION_TIMELINE_LABEL } from './weightDistributionFormat'

const BASE_PATH = '/admin/weight-distributions'
// Texto interactivo distinguible del dato de solo lectura (mismo estilo que la bandeja).
const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'

const NOT_FOUND_MESSAGE = 'No se encontró la distribución o no tiene acceso a ella.'
const CHANGED_MESSAGE =
  'Otra persona cambió la distribución mientras la editaba. Se cargó la versión vigente; sus cambios sin guardar se descartaron.'
const IMMUTABLE_MESSAGE = 'La distribución ya fue confirmada y no admite cambios. Se cargó en solo lectura.'
const CELL_ERRORS_MESSAGE = 'Hay celdas con valores no válidos. Corríjalas y vuelva a guardar.'
const RATE_LIMIT_MESSAGE = 'Demasiados intentos, espere un momento.'
const ANNULLED_NOTICE = 'Distribución anulada. Se preparará una nueva para este descargue.'
// §4b: 422 con código al anular; se muestra el mensaje del servidor y se recarga.
const ANNUL_REJECTION_CODES = ['NOT_CONFIRMED', 'ALREADY_ANNULLED', 'CERTIFIED']
// Spec 021 (T034, ECO-441, contracts §10): respalda un certificado emitido vigente.
const CERTIFIED_MESSAGE = 'Esta distribución respalda un certificado emitido. Primero hay que revocar el certificado.'

function distributionHref(uuid: string): string {
  return `${BASE_PATH}/${encodeURIComponent(uuid)}`
}

export const DISTRIBUTION_MODE_LABEL: Record<WeightDistributionMode, string> = {
  SUBGESTOR: 'Por el Subgestor',
  AUTOMATIC: 'Automática',
}

function errorText(error: unknown): string {
  if (error instanceof NotFoundError) return NOT_FOUND_MESSAGE
  const rejection = weightDistributionRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'Error inesperado.'
}

/** T045 (FR-019): "Ana P. (Transportes Andes)"; sin usuario, "El sistema". */
function timelineActorText(event: WeightDistributionTimelineEvent): string {
  const user = event.user?.name ?? 'El sistema'
  const organization = event.organization?.name
  return organization ? `${user} (${organization})` : user
}

/** IMPORT_REJECTED: el número de errores, si el servidor lo manda en `detail`. */
function timelineDetailText(event: WeightDistributionTimelineEvent): string | null {
  const count = event.detail?.error_count
  if (event.type !== 'IMPORT_REJECTED' || typeof count !== 'number') return null
  return `${count} ${count === 1 ? 'error' : 'errores'}`
}

/** T056: ANNULLED trae el motivo en `detail.reason` (si el backend lo manda). */
function timelineReasonText(event: WeightDistributionTimelineEvent): string | null {
  const reason = event.detail?.reason
  return event.type === 'ANNULLED' && typeof reason === 'string' && reason !== '' ? reason : null
}

function unbalancedText(distribution: WeightDistributionDetail, groups: WeightDistributionUnbalancedGroup[]): string[] {
  return groups.map((item) => {
    const group = distribution.groups.find((candidate) => candidate.id === item.id)
    const empty = item.empty_count ?? 0
    // §3: las celdas vacías también impiden confirmar; el backend las cuenta por grupo.
    const emptyText = empty > 0 ? ` · ${empty} ${empty === 1 ? 'celda vacía' : 'celdas vacías'}` : ''
    return `${group ? groupTitle(group) : `Grupo ${item.id}`}: diferencia ${formatSignedKg(item.difference_kg)}${emptyText}`
  })
}

/**
 * Spec 020 (T020, US1 escenarios 1–4, FR-005 a FR-012; T027, US3 escenario 3):
 * distribución de pesos de un descargue por generador/sede.
 *   - "Guardar borrador" (FR-008, aunque no cuadre) y "Confirmar distribución"
 *     (FR-009, con diálogo: queda inmutable) solo con `permissions.manage`;
 *   - 422 `GROUPS_UNBALANCED` resalta los grupos hasta que se edite una celda;
 *   - 409 `DISTRIBUTION_CHANGED` (FR-012) y 422 `CONFIRMED_IMMUTABLE` recargan;
 *   - confirmada o automática (R3, FR-016): solo lectura.
 * T035 (US2): plantilla de Excel en el mismo caso en que se edita; si se
 * acepta, reemplaza los valores de la matriz (FR-015).
 * T045 (US4 escenario 5, FR-019): línea de tiempo en el orden del servidor.
 * T056 (US5, FR-025, Clarification 21, contracts §4b): una CONFIRMED con
 * `permissions.annul` se puede anular con motivo; la ANNULLED queda en solo
 * lectura con banner y enlace a la que la reemplazó (o "se está preparando");
 * la que reemplaza a anuladas lo avisa con enlace. 409 recarga; 429 avisa.
 */
export function WeightDistributionScreen({ uuid }: { uuid: string }) {
  const { isAuthorized } = useRequireAuth('weight_distributions.read')
  const [distribution, setDistribution] = useState<WeightDistributionDetail | null>(null)
  const [values, setValues] = useState<MatrixValues>({})
  const [isDirty, setIsDirty] = useState(false)
  const [serverUnbalancedIds, setServerUnbalancedIds] = useState<number[]>([])
  const [unbalancedLines, setUnbalancedLines] = useState<string[]>([])
  const [cellErrors, setCellErrors] = useState<Record<string, string>>({})
  const [loadError, setLoadError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [confirming, setConfirming] = useState(false)
  const [annulling, setAnnulling] = useState(false)
  const [annulError, setAnnulError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)

  const show = useCallback((detail: WeightDistributionDetail) => {
    setDistribution(detail)
    setValues(initialMatrixValues(detail))
    setIsDirty(false)
    setServerUnbalancedIds([])
    setUnbalancedLines([])
    setCellErrors({})
  }, [])

  const load = useCallback(async () => {
    try {
      show(await getWeightDistribution(uuid))
      setLoadError(null)
    } catch (error) {
      setLoadError(errorText(error))
    }
  }, [uuid, show])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  const summary = useMemo(() => (distribution ? distributionMatrixSummary(distribution, values) : null), [distribution, values])

  if (!isAuthorized || (!distribution && !loadError)) return <EcoLinkSpinner />
  if (!distribution || !summary) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const current = distribution
  const isAutomatic = current.mode === 'AUTOMATIC'
  const isConfirmed = current.status.code === 'CONFIRMED'
  const isAnnulled = current.status.code === 'ANNULLED'
  // Solo un borrador del Subgestor se edita (una ANNULLED tampoco, FR-010/FR-025).
  const editable = current.status.code === 'DRAFT' && !isAutomatic && current.permissions.manage
  const canAnnul = isConfirmed && current.permissions.annul === true
  const predecessors = current.annulled_predecessors ?? []
  const canSave = editable && !summary.hasErrors && !isWorking
  const canConfirm = editable && !isDirty && !summary.hasErrors && !summary.hasEmpty && summary.allBalanced && !isWorking

  function handleChange(key: string, raw: string) {
    setValues((previous) => ({ ...previous, [key]: raw }))
    setIsDirty(true)
    // El resaltado del 422 GROUPS_UNBALANCED describe valores que ya cambiaron.
    setServerUnbalancedIds([])
    setUnbalancedLines([])
    setCellErrors((previous) => {
      if (!(key in previous)) return previous
      const next = { ...previous }
      delete next[key]
      return next
    })
  }

  function handleError(error: unknown) {
    setConfirming(false)
    const rejection = weightDistributionRejectionOf(error)
    if (rejection?.code === 'DISTRIBUTION_CHANGED') {
      setNotice(CHANGED_MESSAGE)
      void load()
      return
    }
    if (rejection?.code === 'CONFIRMED_IMMUTABLE') {
      setNotice(IMMUTABLE_MESSAGE)
      void load()
      return
    }
    if (rejection?.code === 'GROUPS_UNBALANCED' && rejection.groups) {
      setServerUnbalancedIds(rejection.groups.map((group) => group.id))
      setUnbalancedLines(unbalancedText(current, rejection.groups))
      setActionError('No se confirmó: hay grupos que no suman su base.')
      return
    }
    const perCell = weightDistributionCellErrorsOf(error)
    if (Object.keys(perCell).length > 0) {
      setCellErrors(perCell)
      setActionError(CELL_ERRORS_MESSAGE)
      return
    }
    setActionError(errorText(error))
  }

  async function run(action: () => Promise<WeightDistributionDetail>, successNotice: string) {
    setIsWorking(true)
    setActionError(null)
    setNotice(null)
    try {
      show(await action())
      setConfirming(false)
      setNotice(successNotice)
    } catch (error) {
      handleError(error)
    } finally {
      setIsWorking(false)
    }
  }

  const save = () =>
    run(
      () => saveWeightDistributionDraft(uuid, { expected_version: current.version, cells: matrixCellPayload(current, values) }),
      'Borrador guardado.'
    )

  const confirm = () => run(() => confirmWeightDistribution(uuid, { expected_version: current.version }), 'Distribución confirmada.')

  async function annul(reason: string) {
    setIsWorking(true)
    setAnnulError(null)
    setActionError(null)
    setNotice(null)
    try {
      show(await annulWeightDistribution(uuid, { expected_version: current.version, reason }))
      setAnnulling(false)
      setNotice(ANNULLED_NOTICE)
    } catch (error) {
      const rejection = weightDistributionRejectionOf(error)
      if (error instanceof RateLimitError) {
        setAnnulError(RATE_LIMIT_MESSAGE)
      } else if (rejection?.code === 'DISTRIBUTION_CHANGED' || (rejection && ANNUL_REJECTION_CODES.includes(rejection.code))) {
        setAnnulling(false)
        setNotice(
          rejection.code === 'DISTRIBUTION_CHANGED'
            ? CHANGED_MESSAGE
            : rejection.code === 'CERTIFIED'
              ? CERTIFIED_MESSAGE
              : rejection.message
        )
        void load()
      } else {
        // Validación del motivo (422 sin código) u otro error: dentro del diálogo.
        setAnnulError(error instanceof ApiValidationError ? (error.firstError('reason') ?? errorText(error)) : errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  return (
    <div className="flex flex-col gap-4">
      {notice && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="status">
          {notice}
        </p>
      )}

      {isAnnulled && (
        <section
          aria-labelledby="weight-distribution-annulled-title"
          className="flex flex-col gap-3 rounded-lg border border-destructive/50 bg-destructive/5 p-4"
        >
          <div className="flex flex-col gap-1">
            <h2 id="weight-distribution-annulled-title" className="text-base font-semibold text-destructive">
              Distribución anulada
            </h2>
            <p className="text-sm text-muted-foreground">
              Se conserva en solo lectura para consulta; ya no es la base del certificado de este descargue.
            </p>
          </div>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <InfoField label="Anulada el">{formatDateTime(current.annulled_at ?? null)}</InfoField>
            <InfoField label="Anuló">{current.annulled_by?.name ?? '—'}</InfoField>
          </div>
          <InfoField label="Motivo">
            <span className="break-words whitespace-pre-line">{current.annulment_reason ?? '—'}</span>
          </InfoField>
          {current.replaced_by_uuid ? (
            <Link href={distributionHref(current.replaced_by_uuid)} className={`${LINK_CLASS} text-sm`}>
              Ver la distribución vigente
            </Link>
          ) : (
            <div className="flex flex-wrap items-center gap-2 text-sm">
              <p>La nueva distribución se está preparando.</p>
              <Button type="button" variant="outline" size="sm" onClick={() => void load()}>
                Recargar
              </Button>
            </div>
          )}
        </section>
      )}

      <Card>
        <CardHeader className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <CardTitle className="text-base">Descargue</CardTitle>
          <div className="flex flex-wrap gap-2">
            <Badge variant={isAnnulled ? 'destructive' : isConfirmed ? 'default' : 'outline'}>
              {current.status.name || DISTRIBUTION_STATUS_LABEL[current.status.code]}
            </Badge>
            <Badge variant="secondary">
              {DISTRIBUTION_MODE_LABEL[current.mode] ?? current.mode}
            </Badge>
          </div>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {isAutomatic && (
            <p className="rounded-md border border-border bg-muted/40 p-2 text-sm" role="note">
              Distribución automática: no hubo Subgestor, así que el sistema repartió la base de cada grupo entre los generadores en proporción
              al peso cargado. Nadie la puede editar.
            </p>
          )}
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <InfoField label="Recorrido">{current.reception.route_code ?? '—'}</InfoField>
            <InfoField label="Planta receptora">{current.reception.receiving_organization.name ?? '—'}</InfoField>
            <InfoField label="Fecha de pesaje">{formatDateTime(current.reception.weighed_at)}</InfoField>
          </div>
          {(isConfirmed || isAnnulled) && (
            <div className="grid grid-cols-1 gap-3 rounded-md border border-border bg-muted/40 p-3 sm:grid-cols-3">
              <InfoField label="Confirmada el">{formatDateTime(current.confirmed_at)}</InfoField>
              <InfoField label="Confirmó">{current.confirmed_by?.name ?? (isAutomatic ? 'El sistema' : '—')}</InfoField>
              {canAnnul && (
                <div className="flex items-end sm:justify-end">
                  <Button
                    type="button"
                    variant="destructive"
                    disabled={isWorking}
                    onClick={() => {
                      setAnnulError(null)
                      setAnnulling(true)
                    }}
                  >
                    Anular distribución
                  </Button>
                </div>
              )}
            </div>
          )}
          {predecessors.length > 0 && (
            <div
              role="note"
              aria-label="Reemplaza a una distribución anulada"
              className="flex flex-col gap-1 rounded-md border border-amber-500/60 bg-amber-500/10 p-3 text-sm"
            >
              <p className="font-medium">
                {predecessors.length === 1
                  ? 'Esta distribución reemplaza a una distribución anulada.'
                  : `Esta distribución reemplaza a ${predecessors.length} distribuciones anuladas.`}
              </p>
              <ul className="flex flex-col gap-1">
                {predecessors.map((item) => (
                  <li key={item.uuid} className="flex flex-col gap-0.5">
                    <span className="text-muted-foreground">
                      {`Anulada el ${formatDateTime(item.annulled_at)} por ${item.annulled_by?.name ?? '—'}${item.reason ? ` · Motivo: ${item.reason}` : ''}`}
                    </span>
                    <Link href={distributionHref(item.uuid)} className={LINK_CLASS}>
                      Ver la distribución anulada
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </CardContent>
      </Card>

      {editable && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Plantilla de Excel</CardTitle>
          </CardHeader>
          <CardContent>
            <TemplateImportPanel
              uuid={uuid}
              hasUnsavedChanges={isDirty}
              onImported={(detail) => {
                setActionError(null)
                setNotice(null)
                show(detail)
              }}
              onConfirmedElsewhere={() => {
                setNotice(IMMUTABLE_MESSAGE)
                void load()
              }}
            />
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Distribución por generador / sede</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          <DistributionMatrix
            distribution={current}
            values={values}
            onChange={handleChange}
            readOnly={!editable}
            serverUnbalancedGroupIds={serverUnbalancedIds}
            cellErrors={cellErrors}
          />

          {actionError && (
            <div className="text-sm text-destructive" role="alert">
              <p>{actionError}</p>
              {unbalancedLines.length > 0 && (
                <ul className="mt-1 list-disc pl-5">
                  {unbalancedLines.map((line) => (
                    <li key={line}>{line}</li>
                  ))}
                </ul>
              )}
            </div>
          )}

          {editable && (
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-end">
              {isDirty && <p className="text-sm text-amber-700 sm:mr-auto dark:text-amber-400">Hay cambios sin guardar.</p>}
              {isDirty && !summary.hasErrors && (
                <p className="text-xs text-muted-foreground">Guarde el borrador antes de confirmar.</p>
              )}
              <Button type="button" variant="outline" disabled={!canSave} onClick={() => void save()}>
                Guardar borrador
              </Button>
              <Button type="button" disabled={!canConfirm} onClick={() => setConfirming(true)}>
                Confirmar distribución
              </Button>
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Línea de tiempo</CardTitle>
        </CardHeader>
        <CardContent>
          {current.timeline.length === 0 ? (
            <p className="text-sm text-muted-foreground">Todavía no hay eventos registrados.</p>
          ) : (
            <ol aria-label="Línea de tiempo" className="flex flex-col gap-3 border-l border-border pl-4">
              {current.timeline.map((event, index) => {
                const detail = timelineDetailText(event)
                const reason = timelineReasonText(event)
                return (
                  <li key={`${event.type}-${event.at}-${index}`} className="relative flex flex-col gap-0.5 text-sm">
                    <span aria-hidden="true" className="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-background bg-primary" />
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium">{DISTRIBUTION_TIMELINE_LABEL[event.type] ?? event.type}</span>
                      {detail && <Badge variant="outline">{detail}</Badge>}
                    </div>
                    {reason && <span className="break-words whitespace-pre-line">{`Motivo: ${reason}`}</span>}
                    <span className="text-muted-foreground">{`${timelineActorText(event)} · ${formatDateTime(event.at)}`}</span>
                  </li>
                )
              })}
            </ol>
          )}
        </CardContent>
      </Card>

      {editable && (
        <AlertDialog open={confirming} onOpenChange={(open) => !open && setConfirming(false)}>
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>Confirmar la distribución</AlertDialogTitle>
              <AlertDialogDescription>
                Todos los grupos suman su base. Al confirmar, la distribución queda fija y no se podrá modificar por ningún medio.
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
              <AlertDialogAction disabled={isWorking} onClick={() => void confirm()}>
                Confirmar
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      )}

      {canAnnul && (
        <AnnulDistributionDialog
          open={annulling}
          isWorking={isWorking}
          error={annulError}
          onCancel={() => setAnnulling(false)}
          onSubmit={(reason) => void annul(reason)}
        />
      )}
    </div>
  )
}
