'use client'

import Link from 'next/link'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  ApiValidationError,
  ConflictError,
  declareUnloadReception,
  deleteFile,
  downloadFile,
  externalCloseUnloadReception,
  fetchStopUnloadReception,
  missingManifestsOf,
  receptionRejectionOf,
  uploadUnloadReceptionReceipt,
  type MissingManifest,
  type UnloadReception,
  type UnloadReceptionGroup,
} from 'app/features/admin/api'
import {
  DECLARED_BY_CARRIER_LABEL,
  RECEIPT_ACCEPT,
  RECEIPT_MAX_FILES,
  RECEPTION_MISSING_LABEL,
  RECEPTION_MODE_LABEL,
  RECEPTION_STATUS_BADGE,
  STILL_ON_BOARD_REASON_LABEL,
  TEXTAREA_CLASS,
  formatKg,
  formatPercent,
  formatSignedKg,
  groupCounts,
  groupTitle,
  kgInputValue,
  receiptFileError,
  receptionMissingStep,
  receptionStatusLabel,
  toNumber,
  parseDecimalInput,
  DECIMAL_INPUT_PROPS,
  INVALID_DECIMAL_MESSAGE,
  isInvalidDecimalInput,
} from '../unload-receptions/receptionFormat'
import { ConciliationBadge } from '../unload-receptions/ConciliationBadge'
import { formatDateTime } from './collectionRouteFormat'

export const RECEPTION_CONFLICT_MESSAGE =
  'La recepción cambió mientras la editaba. Se cargó la versión vigente; revise y vuelva a intentar.'

type DeclareDraft = { partial: boolean; kg: string; reason: string }
type DraftErrors = Record<number, { kg?: string; reason?: string }>

function errorText(error: unknown): string {
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'Error inesperado.'
}

export interface UnloadReceptionPanelProps {
  routeId: number
  stopId: number
  /** Tras declarar o cerrar: el editor recarga el recorrido (estado de la parada, `can_void`). */
  onChanged?: (reception: UnloadReception) => void
  /**
   * RN-193: el editor muestra su bloque "Manifiestos sin firmar" (con firmar
   * y generar). Sin esto, el panel enlaza cada manifiesto.
   */
  onMissingManifests?: (message: string, list: MissingManifest[]) => void
  /**
   * T038b (M4): recorrido finalizado. Solo consulta: sin acciones ni aviso de
   * lo que falta para salir; muestra grupos, resultados y el enlace al MDE.
   */
  readOnly?: boolean
  /** H7 (spec 019): el usuario tiene `conciliations.read`; "Por conciliar" enlaza al grupo. */
  canReadConciliations?: boolean
}

/**
 * Spec 015 (T031, US1–US4, FR-001 a FR-008, FR-014a, FR-016): recepción del
 * punto de descargue por totales (tratamiento · gestor). Reemplaza al
 * "Descargado" de la 012/014 (el backend responde 410 a `/unload`).
 *
 * - Al abrir hace `GET …/reception`: la primera vez crea la recepción `OPEN`.
 * - `OPEN` + `can_declare`: se declara el total de cada grupo por defecto, o
 *   solo una parte con motivo obligatorio (FR-002; nunca más de lo cargado).
 * - `PLATFORM`: después pesa la planta y se firma el MDE (aclaraciones 6 y 8);
 *   aquí solo se ve el estado y el enlace al manifiesto.
 * - `EXTERNAL` (gestor de referencia, decisión 3): el transportador sube el
 *   comprobante (pdf o imagen, máx. 5) y registra lo recibido para cerrar.
 * - Siempre dice qué falta para poder registrar la salida (contracts §1).
 *
 * Una sola columna hasta `sm` (390 px); el servidor revalida todo.
 */
export function UnloadReceptionPanel({ routeId, stopId, onChanged, onMissingManifests, readOnly = false, canReadConciliations = false }: UnloadReceptionPanelProps) {
  const [reception, setReception] = useState<UnloadReception | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [missingManifests, setMissingManifests] = useState<MissingManifest[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isWorking, setIsWorking] = useState(false)
  const [actionError, setActionError] = useState<string | null>(null)
  const [declareDrafts, setDeclareDrafts] = useState<Record<number, DeclareDraft>>({})
  const [receivedDrafts, setReceivedDrafts] = useState<Record<number, string>>({})
  const [draftErrors, setDraftErrors] = useState<DraftErrors>({})
  const [receivedError, setReceivedError] = useState<string | null>(null)
  const [receiptError, setReceiptError] = useState<string | null>(null)

  // Ref: el callback del padre suele ser una flecha nueva en cada render.
  const missingManifestsRef = useRef(onMissingManifests)
  useEffect(() => {
    missingManifestsRef.current = onMissingManifests
  }, [onMissingManifests])

  const load = useCallback(async () => {
    setIsLoading(true)
    try {
      const result = await fetchStopUnloadReception(routeId, stopId)
      setReception(result.reception)
      setLoadError(null)
      setMissingManifests([])
    } catch (error) {
      const list = missingManifestsOf(error)
      setLoadError(errorText(error))
      if (list.length > 0 && missingManifestsRef.current) {
        missingManifestsRef.current(error instanceof Error ? error.message : '', list)
        setMissingManifests([])
      } else {
        setMissingManifests(list)
      }
    } finally {
      setIsLoading(false)
    }
  }, [routeId, stopId])

  useEffect(() => {
    void load()
  }, [load])

  async function run(action: () => Promise<{ reception: UnloadReception }>) {
    setActionError(null)
    setIsWorking(true)
    try {
      const result = await action()
      setReception(result.reception)
      onChanged?.(result.reception)
    } catch (error) {
      if (error instanceof ConflictError) {
        setActionError(RECEPTION_CONFLICT_MESSAGE)
        await load()
      } else {
        setActionError(receptionRejectionOf(error)?.message ?? errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  function declareDraft(group: UnloadReceptionGroup): DeclareDraft {
    return declareDrafts[group.id] ?? { partial: false, kg: kgInputValue(group.loaded_weight_kg), reason: '' }
  }

  function patchDeclare(group: UnloadReceptionGroup, patch: Partial<DeclareDraft>) {
    setDeclareDrafts((current) => ({ ...current, [group.id]: { ...declareDraft(group), ...patch } }))
  }

  function submitDeclare() {
    if (!reception) return
    const errors: DraftErrors = {}
    const groups = reception.groups.map((group) => {
      const draft = declareDraft(group)
      const loaded = toNumber(group.loaded_weight_kg) ?? 0
      if (!draft.partial) return { id: group.id, declared_unload_kg: loaded }
      const kg = parseDecimalInput(draft.kg)
      if (isInvalidDecimalInput(draft.kg)) errors[group.id] = { kg: INVALID_DECIMAL_MESSAGE }
      else if (kg === null || kg < 0) errors[group.id] = { kg: 'Escriba los kg que se descargan.' }
      else if (kg > loaded) errors[group.id] = { kg: `No puede descargar más de lo cargado (${formatKg(loaded)}).` }
      if (draft.reason.trim() === '') errors[group.id] = { ...errors[group.id], reason: 'Escriba el motivo del descargue parcial.' }
      return { id: group.id, declared_unload_kg: kg ?? 0, partial_reason: draft.reason.trim() }
    })
    setDraftErrors(errors)
    if (Object.keys(errors).length > 0) return
    void run(() => declareUnloadReception(routeId, stopId, { expectedVersion: reception.version, groups }))
  }

  function submitExternalClose() {
    if (!reception) return
    if (reception.groups.some((group) => isInvalidDecimalInput(receivedDrafts[group.id]))) {
      setReceivedError(INVALID_DECIMAL_MESSAGE)
      return
    }
    const groups = reception.groups.map((group) => ({ id: group.id, received_weight_kg: parseDecimalInput(receivedDrafts[group.id]) }))
    if (groups.some((group) => group.received_weight_kg === null || group.received_weight_kg < 0)) {
      setReceivedError('Escriba los kg recibidos de cada grupo.')
      return
    }
    setReceivedError(null)
    void run(() =>
      externalCloseUnloadReception(routeId, stopId, {
        expectedVersion: reception.version,
        groups: groups.map((group) => ({ id: group.id, received_weight_kg: group.received_weight_kg as number })),
      })
    )
  }

  async function uploadReceipt(file: File | undefined) {
    if (!reception || !file) return
    const invalid = receiptFileError(file)
    setReceiptError(invalid)
    if (invalid) return
    setIsWorking(true)
    try {
      await uploadUnloadReceptionReceipt(reception.id, file)
      await load()
    } catch (error) {
      setReceiptError(errorText(error))
    } finally {
      setIsWorking(false)
    }
  }

  async function removeReceipt(id: number) {
    setReceiptError(null)
    setIsWorking(true)
    try {
      await deleteFile(id)
      await load()
    } catch (error) {
      setReceiptError(errorText(error))
    } finally {
      setIsWorking(false)
    }
  }

  async function downloadReceipt(id: number, filename: string) {
    setReceiptError(null)
    try {
      await downloadFile(id, filename)
    } catch (error) {
      setReceiptError(errorText(error))
    }
  }

  if (isLoading && !reception) {
    return <p className="text-sm text-muted-foreground">Cargando el descargue…</p>
  }

  if (!reception) {
    return (
      <div className="flex flex-col gap-2 rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm" role="alert">
        <p>{loadError ?? 'No se pudo abrir el descargue.'}</p>
        {missingManifests.length > 0 && (
          <ul className="flex flex-col gap-1">
            {missingManifests.map((missing) => (
              <li key={missing.stop_id}>
                {`Parada ${missing.stop_sequence ?? '—'}${missing.generator ? ` · ${missing.generator}` : ''}: `}
                {missing.manifest_load_id ? (
                  <Link
                    href={`/admin/manifest-loads/${missing.manifest_load_id}`}
                    className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
                  >
                    {missing.manifest_number ?? `Manifiesto #${missing.manifest_load_id}`}
                  </Link>
                ) : (
                  'sin manifiesto'
                )}
              </li>
            ))}
          </ul>
        )}
        <div>
          <Button type="button" size="sm" variant="outline" onClick={() => void load()}>
            Reintentar
          </Button>
        </div>
      </div>
    )
  }

  const { status, mode, permissions } = reception
  const canDeclare = !readOnly && status === 'OPEN' && permissions.can_declare
  const isExternalPending = mode === 'EXTERNAL' && status === 'DECLARED'
  const canClose = !readOnly && isExternalPending && permissions.can_close
  const canUploadReceipt = !readOnly && permissions.can_upload_receipt && status !== 'CLOSED'
  const missingStep = receptionMissingStep(status, mode)
  const showResults = status === 'WEIGHED' || status === 'CLOSED'
  const manifest = reception.manifest_unload

  return (
    <section
      aria-label={`Descargue en ${reception.plant.name}`}
      className="flex min-w-0 flex-col gap-3 rounded-lg border border-border bg-muted/30 p-3 text-sm"
    >
      <header className="flex flex-col gap-1 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <div className="flex min-w-0 flex-col">
          <span className="font-medium break-words">{`Descargue en ${reception.plant.name}`}</span>
          <span className="text-xs text-muted-foreground">{RECEPTION_MODE_LABEL[mode]}</span>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Badge variant={RECEPTION_STATUS_BADGE[status]}>{receptionStatusLabel(status)}</Badge>
          {reception.requires_conciliation && <ConciliationBadge />}
          <Button type="button" size="sm" variant="ghost" disabled={isWorking || isLoading} onClick={() => void load()}>
            Actualizar
          </Button>
        </div>
      </header>

      {!readOnly && (
        <p
          role="status"
          className={missingStep ? 'rounded-md border border-amber-500/60 bg-amber-500/10 p-2' : 'rounded-md border border-emerald-600/40 bg-emerald-600/10 p-2'}
        >
          {missingStep
            ? `Para salir de este punto falta: ${RECEPTION_MISSING_LABEL[missingStep]}.`
            : 'Descargue cerrado. Ya puede registrar la salida del punto.'}
        </p>
      )}

      {reception.groups.length === 0 && <p className="text-muted-foreground">No hay carga a bordo para esta planta.</p>}

      <ul className="flex flex-col gap-2" aria-label="Grupos a descargar">
        {reception.groups.map((group) => {
          const title = groupTitle(group)
          const draft = declareDraft(group)
          const errors = draftErrors[group.id] ?? {}
          return (
            <li key={group.id}>
              <div role="group" aria-label={title} className="flex flex-col gap-2 rounded-md border border-border bg-background p-3">
                <div className="flex flex-col gap-0.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-3">
                  <span className="font-medium break-words">{title}</span>
                  <span className="font-semibold tabular-nums">{formatKg(group.loaded_weight_kg)}</span>
                </div>
                <span className="text-xs text-muted-foreground">{groupCounts(group)}</span>
                {toNumber(group.remainder_kg) ? (
                  <span className="text-xs text-muted-foreground">{`Incluye ${formatKg(group.remainder_kg)} de remanente de un descargue anterior.`}</span>
                ) : null}

                {group.missing_weight_count > 0 && (
                  <div role="note" aria-label="Peso incompleto" className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-xs">
                    <p className="font-medium">
                      {`${group.missing_weight_count} ${group.missing_weight_count === 1 ? 'residuo sin peso registrado' : 'residuos sin peso registrado'}: el total está incompleto y la comparación usa solo lo que tiene peso.`}
                    </p>
                    {group.items_without_weight.length > 0 && (
                      <ul className="mt-1 list-disc pl-4">
                        {group.items_without_weight.map((item) => (
                          <li key={item.transport_schedule_item_id}>
                            {`${item.waste_name ?? 'Residuo sin nombre'}${item.stop_sequence !== null ? ` (parada ${item.stop_sequence})` : ''}`}
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>
                )}

                {canDeclare && (
                  <div className="flex flex-col gap-2 border-t border-border pt-2">
                    <div className="flex items-center gap-2">
                      <Checkbox
                        id={`partial-${group.id}`}
                        checked={draft.partial}
                        disabled={isWorking}
                        onCheckedChange={(checked) =>
                          patchDeclare(group, checked === true ? { partial: true } : { partial: false, kg: kgInputValue(group.loaded_weight_kg), reason: '' })
                        }
                      />
                      <Label htmlFor={`partial-${group.id}`} className="font-normal">
                        Descargar solo una parte
                      </Label>
                    </div>
                    {!draft.partial ? (
                      <span className="text-xs text-muted-foreground">Se descarga el total del grupo.</span>
                    ) : (
                      <div className="grid gap-2 sm:grid-cols-[10rem_1fr]">
                        <div className="flex flex-col gap-1">
                          <Label htmlFor={`declared-${group.id}`} required>
                            Kg a descargar<span className="sr-only">{` · ${title}`}</span>
                          </Label>
                          <Input
                            id={`declared-${group.id}`}
                            {...DECIMAL_INPUT_PROPS}
                            aria-required="true"
                            aria-invalid={Boolean(errors.kg)}
                            value={draft.kg}
                            onChange={(event) => patchDeclare(group, { kg: event.target.value })}
                          />
                          {errors.kg && <p className="text-xs text-destructive">{errors.kg}</p>}
                        </div>
                        <div className="flex flex-col gap-1">
                          <Label htmlFor={`reason-${group.id}`} required>
                            Motivo del descargue parcial<span className="sr-only">{` · ${title}`}</span>
                          </Label>
                          <textarea
                            id={`reason-${group.id}`}
                            aria-required="true"
                            aria-invalid={Boolean(errors.reason)}
                            maxLength={2000}
                            className={TEXTAREA_CLASS}
                            value={draft.reason}
                            onChange={(event) => patchDeclare(group, { reason: event.target.value })}
                          />
                          {errors.reason && <p className="text-xs text-destructive">{errors.reason}</p>}
                        </div>
                      </div>
                    )}
                  </div>
                )}

                {status !== 'OPEN' && (
                  <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 border-t border-border pt-2 text-xs">
                    <dt className="text-muted-foreground">Declarado</dt>
                    <dd className="tabular-nums">{formatKg(group.declared_unload_kg)}</dd>
                    {group.partial_reason && (
                      <>
                        <dt className="text-muted-foreground">Parcial</dt>
                        <dd className="break-words">{`${group.partial_reason} · sigue a bordo ${formatKg(group.remaining_kg)}`}</dd>
                      </>
                    )}
                    {showResults && (
                      <>
                        <dt className="text-muted-foreground">Recibido</dt>
                        <dd className="tabular-nums">{formatKg(group.received_weight_kg)}</dd>
                        <dt className="text-muted-foreground">Diferencia</dt>
                        <dd className="tabular-nums">
                          {`${formatSignedKg(group.discrepancy_kg)} (${formatPercent(group.discrepancy_percentage, true)}) · tolerancia ${formatPercent(group.tolerance_percent)}`}
                        </dd>
                      </>
                    )}
                    {group.pending_unload && (
                      <>
                        <dt className="text-muted-foreground">Remanente</dt>
                        <dd>Pendiente de descargue</dd>
                      </>
                    )}
                  </dl>
                )}
                {showResults && group.received_weight_kg !== null && (
                  <div>
                    {group.requires_conciliation ? (
                      <ConciliationBadge groupId={group.id} conciliation={group.conciliation} canReadConciliations={canReadConciliations} />
                    ) : (
                      <Badge variant="outline">Dentro de la tolerancia</Badge>
                    )}
                  </div>
                )}

                {canClose && (
                  <div className="flex flex-col gap-1 border-t border-border pt-2">
                    <Label htmlFor={`received-${group.id}`} required>
                      Kg recibidos según el comprobante<span className="sr-only">{` · ${title}`}</span>
                    </Label>
                    <Input
                      id={`received-${group.id}`}
                      {...DECIMAL_INPUT_PROPS}
                      className="sm:w-40"
                      aria-required="true"
                      value={receivedDrafts[group.id] ?? ''}
                      onChange={(event) => setReceivedDrafts((current) => ({ ...current, [group.id]: event.target.value }))}
                    />
                  </div>
                )}
              </div>
            </li>
          )
        })}
      </ul>

      {reception.still_on_board.length > 0 && (
        <section aria-label="Sigue a bordo" className="flex flex-col gap-1 rounded-md border border-dashed border-border p-2">
          <span className="font-medium">Sigue a bordo</span>
          <ul className="flex flex-col gap-1 text-xs">
            {reception.still_on_board.map((entry, index) => (
              <li key={`${entry.treatment.id}-${entry.gestor.id}-${index}`} className="break-words">
                {`${groupTitle(entry)}: ${formatKg(entry.loaded_weight_kg)} · ${STILL_ON_BOARD_REASON_LABEL[entry.reason] ?? entry.reason}`}
              </li>
            ))}
          </ul>
        </section>
      )}

      {mode === 'EXTERNAL' && status !== 'OPEN' && (
        <section aria-label="Comprobantes del gestor" className="flex flex-col gap-2 border-t border-border pt-2">
          {reception.receipts.length > 0 ? (
            <ul className="flex flex-col gap-1">
              {reception.receipts.map((receipt) => (
                <li key={receipt.id} className="flex flex-wrap items-center gap-2">
                  <button
                    type="button"
                    aria-label={`Descargar ${receipt.original_filename}`}
                    className="min-w-0 break-all text-left font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
                    onClick={() => void downloadReceipt(receipt.id, receipt.original_filename)}
                  >
                    {receipt.original_filename}
                  </button>
                  {receipt.uploaded_at && <span className="text-xs text-muted-foreground">{formatDateTime(receipt.uploaded_at)}</span>}
                  {canUploadReceipt && (
                    <Button type="button" size="sm" variant="ghost" disabled={isWorking} onClick={() => void removeReceipt(receipt.id)}>
                      Quitar
                    </Button>
                  )}
                </li>
              ))}
            </ul>
          ) : (
            <p className="text-muted-foreground">Todavía no hay comprobante del gestor.</p>
          )}
          {canUploadReceipt && (
            <div className="flex flex-col gap-1">
              <Label htmlFor={`receipt-${reception.id}`} required>
                Comprobante del gestor (PDF o imagen, máx. {RECEIPT_MAX_FILES})
              </Label>
              <Input
                id={`receipt-${reception.id}`}
                type="file"
                accept={RECEIPT_ACCEPT}
                disabled={isWorking || reception.receipts.length >= RECEIPT_MAX_FILES}
                onChange={(event) => {
                  void uploadReceipt(event.target.files?.[0])
                  event.target.value = ''
                }}
              />
              {reception.receipts.length >= RECEIPT_MAX_FILES && (
                <span className="text-xs text-muted-foreground">Ya tiene el máximo de {RECEIPT_MAX_FILES} comprobantes.</span>
              )}
            </div>
          )}
          {receiptError && (
            <p className="text-destructive" role="alert">
              {receiptError}
            </p>
          )}
        </section>
      )}

      {reception.received_weight_declared_by === 'CARRIER' && showResults && (
        <p className="text-xs text-muted-foreground">{DECLARED_BY_CARRIER_LABEL}.</p>
      )}

      {mode === 'PLATFORM' && status === 'DECLARED' && (
        <p className="text-muted-foreground">Espere a que la planta registre el peso recibido; después se firma el manifiesto de descargue.</p>
      )}

      {manifest && (
        <p className="flex flex-wrap items-center gap-2">
          <span>Manifiesto de descargue:</span>
          <Link
            href={`/admin/manifest-unloads/${manifest.id}`}
            className="font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
          >
            {manifest.manifest_number}
          </Link>
          {manifest.status && <Badge variant="outline">{manifest.status.name}</Badge>}
        </p>
      )}

      {(receivedError || actionError) && (
        <p className="text-destructive" role="alert">
          {receivedError ?? actionError}
        </p>
      )}

      {(canDeclare || canClose) && (
        <div className="grid grid-cols-1 sm:flex sm:justify-end">
          {canDeclare && (
            <Button type="button" disabled={isWorking} onClick={submitDeclare}>
              Declarar descargue
            </Button>
          )}
          {canClose && (
            <Button type="button" disabled={isWorking} onClick={submitExternalClose}>
              Cerrar descargue
            </Button>
          )}
        </div>
      )}
    </section>
  )
}
