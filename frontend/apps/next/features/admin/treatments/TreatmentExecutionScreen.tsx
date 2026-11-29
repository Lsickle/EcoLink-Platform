'use client'

import Link from 'next/link'
import { useCallback, useEffect, useId, useMemo, useState } from 'react'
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
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, ForbiddenError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import {
  cancelTreatmentExecution,
  deleteTreatmentEvidence,
  downloadTreatmentEvidence,
  finalizeTreatmentExecution,
  getTreatmentExecution,
  listTreatmentPending,
  treatmentFieldErrorsOf,
  treatmentRejectionOf,
  treatmentStatusCodeOf,
  updateTreatmentExecution,
  uploadTreatmentEvidence,
} from 'app/features/admin/treatmentExecutionsApi'
import {
  TREATMENT_EXECUTION_STATUS_LABEL,
  type TreatmentEvidence,
  type TreatmentExecutionDetail,
  type TreatmentExecutionStatusCode,
  type TreatmentPendingLine,
  type UpdateTreatmentExecutionParams,
} from 'app/features/admin/treatmentExecutionsTypes'
import { useRequireAuth } from 'app/provider/auth'
import { formatDate, todayInBogota } from '../certificates/certificateFormat'
import { formatDateTime } from '../collection-routes/collectionRouteFormat'
import { InfoField } from '../conciliations/ConciliationComparison'
import { DECIMAL_INPUT_PROPS, TEXTAREA_CLASS, formatKg, kgInputValue, parseDecimalInput, toNumber } from '../unload-receptions/receptionFormat'
import { BalanceClosuresDialog } from './BalanceClosuresDialog'
import { EvidenceList } from './EvidenceList'
import {
  OutputsEditor,
  isCompleteOutput,
  outputDraftsOf,
  outputPayload,
  type OutputDraft,
  type OutputFieldErrors,
} from './OutputsEditor'
import { ReasonDialog } from './ReasonDialog'
import { StorageSourcesDialog, storageReturnsText, type StorageSourcesLot } from './StorageSourcesDialog'
import type { TreatmentStorageSource } from 'app/features/admin/storageInventoryTypes'
import type { TreatmentExecutionWriteResult } from 'app/features/admin/treatmentExecutionsTypes'
import {
  LINK_CLASS,
  METHOD_MAX,
  isGroupedLot,
  lotDescription,
  lotGeneratorLabel,
  lotName,
  lotWastesLabel,
  TREATMENT_STATUS_BADGE,
  isoDateInBogota,
  quantityError,
  serviceRequestHref,
  treatmentStatusLabel,
} from './treatmentFormat'

const NOT_FOUND_MESSAGE = 'No se encontró el tratamiento o no tiene acceso a él.'
const CHANGED_MESSAGE =
  'Otra persona cambió el tratamiento mientras lo editaba. Se cargó la versión vigente; sus cambios sin guardar se descartaron.'
const NOT_EDITABLE_MESSAGE = 'El tratamiento ya no admite cambios (fue finalizado o anulado). Se cargó la versión vigente.'
const INVALID_DATA_MESSAGE = 'Hay datos no válidos. Corríjalos y vuelva a guardar.'
const RATE_LIMIT_MESSAGE = 'Demasiados intentos, espere un momento.'
const FORBIDDEN_MESSAGE = 'No tiene permiso para realizar esta acción.'
/** 409/422 que recargan el detalle. */
const RELOAD_CODES = ['EXECUTION_CHANGED', 'NOT_EDITABLE']

const EDITABLE_STATUSES: TreatmentExecutionStatusCode[] = ['PENDING', 'IN_PROGRESS']

const OUTPUT_ERROR_PATTERN = /^outputs\.(\d+)\.(.+)$/
const INPUT_ERROR_PATTERN = /^inputs\.(\d+)\.quantity_kg$/

const FORM_FIELDS = ['started_on', 'method_applied', 'observations']

type FormValues = { started_on: string; method_applied: string; observations: string }

function errorText(error: unknown, fallback = 'Error inesperado.'): string {
  if (error instanceof NotFoundError) return NOT_FOUND_MESSAGE
  if (error instanceof RateLimitError) return RATE_LIMIT_MESSAGE
  if (error instanceof ForbiddenError) return FORBIDDEN_MESSAGE
  const rejection = treatmentRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : fallback
}

function nullable(value: string): string | null {
  const trimmed = value.trim()
  return trimmed === '' ? null : trimmed
}

function formOf(detail: TreatmentExecutionDetail): FormValues {
  return { started_on: detail.started_on ?? '', method_applied: detail.method_applied ?? '', observations: detail.observations ?? '' }
}

function quantitiesOf(detail: TreatmentExecutionDetail): Record<string, string> {
  return Object.fromEntries(detail.inputs.map((input) => [input.lot_uuid, kgInputValue(input.quantity_kg)]))
}

function balanceMessage(balance: string | undefined): string {
  return balance ? `Supera el saldo disponible (${formatKg(balance)}).` : 'Supera el saldo disponible del residuo.'
}

function FieldError({ id, message }: { id: string; message?: string }) {
  return message ? (
    <p id={id} className="text-xs text-destructive">
      {message}
    </p>
  ) : null
}

/**
 * Spec 025 (T013, US2 escenarios 1–5, US4 escenario 2; FR-003–FR-010,
 * FR-015, FR-017; contracts §4–§8; CU-039, CU-040): detalle de un tratamiento.
 *   - En proceso (o pendiente) con `permissions.manage`: fechas, método
 *     aplicado, observaciones, cantidad tratada por residuo validada contra
 *     su saldo, subproductos (`OutputsEditor`) y "Guardar cambios" con
 *     `expected_version`. Agregar residuos pendientes compatibles (mismo
 *     tratamiento, con la sede del tratamiento entre sus sedes elegibles y
 *     con disponible > 0; la sede de recepción puede ser otra) y quitarlos,
 *     con el formulario guardado.
 *   - Evidencias (`EvidenceList`): subir/borrar en proceso; aviso si el
 *     tratamiento del catálogo las exige (Clarification 7).
 *   - "Finalizar…" con la fecha de fin (no antes del inicio ni de la
 *     recepción, no futura) y la confirmación de que ya no se podrá
 *     modificar; "Anular…" con motivo (RN-199).
 *   - Finalizado o anulado: todo en solo lectura (RN-TRT-026, RN-TRT-037).
 *   - 409 `EXECUTION_CHANGED` / 422 `NOT_EDITABLE` recargan; 422 por campo y
 *     `QUANTITY_EXCEEDS_BALANCE` quedan junto al campo.
 *
 * Spec 028 (T019, FR-002, FR-004, FR-005; contracts §2): cada entrada es un
 * lote recibido. El agrupado aparece con su nombre y el nº de generadores y
 * residuos (sin datos de cada generador, SC-005), su tope y "Sin
 * distribución"; `balance_kg` = lo que el lote puede tomar aquí.
 * Sin frame de Figma: mismo lenguaje que la distribución de pesos (spec 020).
 */
export function TreatmentExecutionScreen({ uuid }: { uuid: string }) {
  const { isAuthorized } = useRequireAuth('treatments.executions.read')
  const ids = useId()
  const [detail, setDetail] = useState<TreatmentExecutionDetail | null>(null)
  const [form, setForm] = useState<FormValues>({ started_on: '', method_applied: '', observations: '' })
  const [quantities, setQuantities] = useState<Record<string, string>>({})
  const [outputs, setOutputs] = useState<OutputDraft[]>([])
  const [isDirty, setIsDirty] = useState(false)
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [lineErrors, setLineErrors] = useState<Record<string, string>>({})
  const [outputErrors, setOutputErrors] = useState<Record<number, OutputFieldErrors>>({})
  const [loadError, setLoadError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  // Spec 027 (FR-011): "¿De qué espacio sale?" cuando el servidor pide las fuentes de un residuo almacenado.
  const [sourcesPrompt, setSourcesPrompt] = useState<{ lots: StorageSourcesLot[]; retry: (sources: TreatmentStorageSource[]) => Promise<void> } | null>(null)
  const [sourcesError, setSourcesError] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const [evidenceError, setEvidenceError] = useState<string | null>(null)
  const [adding, setAdding] = useState(false)
  const [candidates, setCandidates] = useState<TreatmentPendingLine[] | null>(null)
  const [candidatePages, setCandidatePages] = useState<{ current: number; last: number }>({ current: 0, last: 0 })
  const [loadingCandidates, setLoadingCandidates] = useState(false)
  const [toAdd, setToAdd] = useState<string[]>([])
  const [addError, setAddError] = useState<string | null>(null)
  const [finalizing, setFinalizing] = useState(false)
  const [finishedOn, setFinishedOn] = useState('')
  const [finalizeError, setFinalizeError] = useState<string | null>(null)
  const [cancelling, setCancelling] = useState(false)
  const [cancelError, setCancelError] = useState<string | null>(null)
  // Spec 028 (Clarification 22): cierres de saldo del lote de una entrada.
  const [closuresOf, setClosuresOf] = useState<{ lot_uuid: string; name: string } | null>(null)
  const today = useMemo(() => todayInBogota(), [])

  const show = useCallback((next: TreatmentExecutionDetail) => {
    setDetail(next)
    setForm(formOf(next))
    setQuantities(quantitiesOf(next))
    setOutputs(outputDraftsOf(next.outputs ?? []))
    setIsDirty(false)
    setFieldErrors({})
    setLineErrors({})
    setOutputErrors({})
  }, [])

  const load = useCallback(async () => {
    try {
      show(await getTreatmentExecution(uuid))
      setLoadError(null)
    } catch (error) {
      setLoadError(errorText(error))
    }
  }, [uuid, show])

  useEffect(() => {
    if (isAuthorized) void load()
  }, [isAuthorized, load])

  const statusCode = detail ? treatmentStatusCodeOf(detail.status) : null
  // Clarification 10: el staff recibe `permissions` en false (solo lectura).
  const editable = Boolean(detail && statusCode && EDITABLE_STATUSES.includes(statusCode) && detail.permissions?.manage)
  const canFinalize = editable && (detail?.permissions?.finalize ?? true)
  const canCancel = editable && (detail?.permissions?.cancel ?? true)

  if (!isAuthorized || (!detail && !loadError)) return <EcoLinkSpinner />
  if (!detail || !statusCode) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }

  const current = detail
  // FR-006, §4: catálogo de unidades del detalle.
  const units = current.measurement_units ?? []
  const isCancelled = statusCode === 'CANCELLED'
  const statusName = typeof current.status === 'string' ? null : current.status.name
  const localLineErrors: Record<string, string> = {}
  if (editable) {
    for (const input of current.inputs) {
      const problem = quantityError(quantities[input.lot_uuid] ?? '', input.balance_kg)
      if (problem) localLineErrors[input.lot_uuid] = problem
    }
  }
  const hasLocalErrors = Object.keys(localLineErrors).length > 0 || outputs.some((draft) => !isCompleteOutput(draft))
  const canSave = editable && isDirty && !hasLocalErrors && !isWorking

  // ---- Finalizar (FR-009) ----
  const receivedDates = current.inputs.map((input) => isoDateInBogota(input.received_at)).filter((value): value is string => Boolean(value))
  const finishMin = [current.started_on, ...receivedDates].filter((value): value is string => Boolean(value)).sort().at(-1)
  const withoutQuantity = current.inputs.filter((input) => {
    const value = toNumber(input.quantity_kg)
    return value === null || value <= 0
  })
  const finalizeBlockers: string[] = []
  if (!current.started_on) finalizeBlockers.push('Registre y guarde la fecha de inicio antes de finalizar.')
  if (withoutQuantity.length > 0) {
    const names = withoutQuantity.map(lotName).join(', ')
    finalizeBlockers.push(
      withoutQuantity.length === 1 ? `${names} no tiene cantidad tratada mayor que 0.` : `${names} no tienen cantidad tratada mayor que 0.`
    )
  }
  if (current.requires_evidence && current.evidences.length === 0) {
    finalizeBlockers.push('Adjunte al menos una evidencia: el tratamiento del catálogo la exige para finalizar.')
  }

  function markDirty() {
    setIsDirty(true)
    setNotice(null)
  }

  function changeForm(patch: Partial<FormValues>) {
    setForm((previous) => ({ ...previous, ...patch }))
    setFieldErrors((previous) => {
      const next = { ...previous }
      for (const key of Object.keys(patch)) delete next[key]
      return next
    })
    markDirty()
  }

  function changeQuantity(lineId: string, raw: string) {
    setQuantities((previous) => ({ ...previous, [lineId]: raw }))
    setLineErrors((previous) => {
      if (!(lineId in previous)) return previous
      const next = { ...previous }
      delete next[lineId]
      return next
    })
    markDirty()
  }

  /** 409/422 comunes. `true` si lo manejó. */
  function handleCommonError(error: unknown, inputsSent: string[] | null): boolean {
    const rejection = treatmentRejectionOf(error)
    if (rejection && RELOAD_CODES.includes(rejection.code)) {
      setFinalizing(false)
      setCancelling(false)
      setAdding(false)
      setNotice(rejection.code === 'EXECUTION_CHANGED' ? CHANGED_MESSAGE : NOT_EDITABLE_MESSAGE)
      void load()
      return true
    }
    const fields = treatmentFieldErrorsOf(error)
    const byLine: Record<string, string> = {}
    const byOutput: Record<number, OutputFieldErrors> = {}
    const general: Record<string, string> = {}
    for (const [field, message] of Object.entries(fields)) {
      const inputMatch = INPUT_ERROR_PATTERN.exec(field)
      const outputMatch = OUTPUT_ERROR_PATTERN.exec(field)
      const lineId = inputMatch && inputsSent ? inputsSent[Number(inputMatch[1])] : undefined
      if (lineId !== undefined) byLine[lineId] = message
      else if (outputMatch) byOutput[Number(outputMatch[1])] = { ...byOutput[Number(outputMatch[1])], [outputMatch[2] as string]: message }
      else general[field] = message
    }
    if (rejection?.code === 'QUANTITY_EXCEEDS_BALANCE' && rejection.lot_uuid !== undefined) {
      byLine[rejection.lot_uuid] = balanceMessage(rejection.available_kg ?? rejection.balance_kg)
    }
    const handled =
      Object.keys(byLine).length > 0 || Object.keys(byOutput).length > 0 || Object.keys(general).some((field) => FORM_FIELDS.includes(field))
    setLineErrors(byLine)
    setOutputErrors(byOutput)
    setFieldErrors(general)
    return handled
  }

  /** Spec 027 (FR-012a): el aviso de éxito con lo que regresó al almacenamiento. */
  function withReturns(message: string, result: TreatmentExecutionWriteResult): string {
    const returned = storageReturnsText(result.storage_returns)
    return returned ? `${message} ${returned}` : message
  }

  /**
   * Spec 027 (FR-011): si el servidor pide de qué espacio sale un residuo
   * almacenado, abre el paso y reintenta el mismo cambio con `storage_sources`.
   * `true` si lo manejó.
   */
  function promptSources(error: unknown, maxKgOf: (lotUuid: string) => number | undefined, retry: (sources: TreatmentStorageSource[]) => Promise<void>): boolean {
    const rejection = treatmentRejectionOf(error)
    if (rejection?.code !== 'STORAGE_SOURCES_REQUIRED') return false
    // Revisión de seguridad: `lots` trae todos los residuos que crecen sin fuentes.
    const required = rejection.lots ?? (rejection.lot_uuid && rejection.placements ? [{ lot_uuid: rejection.lot_uuid, placements: rejection.placements }] : [])
    if (required.length === 0) return false
    const labelOf = (lotUuid: string) => {
      const input = current.inputs.find((candidate) => candidate.lot_uuid === lotUuid)
      const candidate = candidates?.find((line) => line.lot_uuid === lotUuid)
      return input ? lotName(input) : candidate ? lotName(candidate) : 'Residuo'
    }
    setSourcesError(null)
    setSourcesPrompt({
      lots: required.map((entry) => ({ lot_uuid: entry.lot_uuid, label: labelOf(entry.lot_uuid), maxKg: maxKgOf(entry.lot_uuid), placements: entry.placements })),
      retry,
    })
    return true
  }

  /** Error del reintento con fuentes: 409/`NOT_EDITABLE` recargan el detalle y lo dicen en el diálogo. */
  function promptErrorText(error: unknown): string {
    const rejection = treatmentRejectionOf(error)
    if (rejection && RELOAD_CODES.includes(rejection.code)) {
      void load()
      return rejection.code === 'EXECUTION_CHANGED' ? CHANGED_MESSAGE : NOT_EDITABLE_MESSAGE
    }
    return errorText(error)
  }

  async function save(storageSources?: TreatmentStorageSource[]) {
    const inputs = current.inputs.map((input) => ({ lot_uuid: input.lot_uuid, quantity_kg: parseDecimalInput(quantities[input.lot_uuid] ?? '') }))
    const params: UpdateTreatmentExecutionParams = {
      expected_version: current.version,
      started_on: form.started_on || null,
      method_applied: nullable(form.method_applied),
      observations: nullable(form.observations),
      inputs,
      outputs: outputPayload(outputs),
      ...(storageSources !== undefined ? { storage_sources: storageSources } : {}),
    }
    setIsWorking(true)
    setActionError(null)
    setNotice(null)
    try {
      const result = await updateTreatmentExecution(uuid, params)
      setSourcesPrompt(null)
      show(result)
      setNotice(withReturns('Cambios guardados.', result))
    } catch (error) {
      // Lo que crece = cantidad nueva − la guardada.
      const increase = (lotUuid: string) => {
        const next = inputs.find((input) => input.lot_uuid === lotUuid)?.quantity_kg
        const before = toNumber(current.inputs.find((input) => input.lot_uuid === lotUuid)?.quantity_kg) ?? 0
        return next !== null && next !== undefined ? Math.max(0, next - before) : undefined
      }
      if (promptSources(error, increase, (sources) => save(sources))) return
      // Hallazgo del /code-review: el reintento viene del diálogo (trae fuentes);
      // su error se muestra ahí y no en la página detrás del modal.
      if (storageSources !== undefined) {
        setSourcesError(promptErrorText(error))
        return
      }
      const rejection = treatmentRejectionOf(error)
      const handledByField = handleCommonError(error, inputs.map((input) => input.lot_uuid))
      if (!(rejection && RELOAD_CODES.includes(rejection.code))) setActionError(handledByField ? INVALID_DATA_MESSAGE : errorText(error))
    } finally {
      setIsWorking(false)
    }
  }

  async function changeLines(
    params: Pick<UpdateTreatmentExecutionParams, 'add_lot_uuids' | 'remove_lot_uuids' | 'storage_sources'>,
    successNotice: string
  ) {
    setIsWorking(true)
    setActionError(null)
    setAddError(null)
    setNotice(null)
    try {
      const result = await updateTreatmentExecution(uuid, { expected_version: current.version, ...params })
      setSourcesPrompt(null)
      show(result)
      setAdding(false)
      setToAdd([])
      setNotice(withReturns(successNotice, result))
    } catch (error) {
      // Al agregar, el residuo entra con todo su saldo (028): lo que crece es lo disponible.
      const available = (lotUuid: string) => toNumber(candidates?.find((line) => line.lot_uuid === lotUuid)?.available_kg) ?? undefined
      if (params.add_lot_uuids && promptSources(error, available, (sources) => changeLines({ ...params, storage_sources: sources }, successNotice))) return
      if (params.storage_sources !== undefined) {
        setSourcesError(promptErrorText(error))
        return
      }
      if (!handleCommonError(error, null)) {
        const message = errorText(error)
        if (params.add_lot_uuids) setAddError(message)
        else setActionError(message)
      }
    } finally {
      setIsWorking(false)
    }
  }

  // Hallazgo del code review: `branch_id` de Pendientes es la sede de
  // recepción; aquí se busca por la sede del tratamiento entre las elegibles,
  // solo con disponible, de a 100, sin las líneas que ya están.
  async function loadCandidates(pageNumber: number) {
    setLoadingCandidates(true)
    try {
      const result = await listTreatmentPending({
        treatment_id: current.treatment.id,
        eligible_branch_id: current.branch.id,
        available_only: true,
        per_page: 100,
        page: pageNumber,
      })
      const present = new Set(current.inputs.map((input) => input.lot_uuid))
      const fresh = result.data.filter((line) => !present.has(line.lot_uuid) && (toNumber(line.available_kg) ?? 0) > 0)
      setCandidates((previous) => {
        const known = new Set((pageNumber === 1 ? [] : (previous ?? [])).map((line) => line.lot_uuid))
        return [...(pageNumber === 1 ? [] : (previous ?? [])), ...fresh.filter((line) => !known.has(line.lot_uuid))]
      })
      setCandidatePages({ current: result.meta?.current_page ?? pageNumber, last: result.meta?.last_page ?? pageNumber })
    } catch (error) {
      setCandidates((previous) => previous ?? [])
      setAddError(errorText(error, 'No se pudieron cargar los residuos pendientes.'))
    } finally {
      setLoadingCandidates(false)
    }
  }

  async function openAdding() {
    setAdding(true)
    setAddError(null)
    setToAdd([])
    setCandidates(null)
    await loadCandidates(1)
  }

  /** Tras subir o borrar evidencias (§6 responde el detalle): sin tocar el formulario en edición. */
  function refreshKeepingForm(next: TreatmentExecutionDetail) {
    if (isDirty) setDetail(next)
    else show(next)
  }

  async function download(evidence: TreatmentEvidence) {
    setEvidenceError(null)
    try {
      const file = await downloadTreatmentEvidence(uuid, evidence)
      const url = URL.createObjectURL(file.blob)
      const link = document.createElement('a')
      link.href = url
      link.download = file.filename
      link.click()
      setTimeout(() => URL.revokeObjectURL(url), 0)
    } catch (error) {
      setEvidenceError(errorText(error, 'No se pudo descargar la evidencia.'))
    }
  }

  async function upload(file: File) {
    setIsWorking(true)
    setEvidenceError(null)
    try {
      refreshKeepingForm(await uploadTreatmentEvidence(uuid, file))
    } catch (error) {
      if (!handleCommonError(error, null)) setEvidenceError(errorText(error, 'No se pudo subir la evidencia.'))
    } finally {
      setIsWorking(false)
    }
  }

  async function removeEvidence(evidence: TreatmentEvidence) {
    setIsWorking(true)
    setEvidenceError(null)
    try {
      refreshKeepingForm(await deleteTreatmentEvidence(uuid, evidence.uuid))
    } catch (error) {
      if (!handleCommonError(error, null)) setEvidenceError(errorText(error, 'No se pudo borrar la evidencia.'))
    } finally {
      setIsWorking(false)
    }
  }

  async function finalize() {
    setIsWorking(true)
    setFinalizeError(null)
    try {
      show(await finalizeTreatmentExecution(uuid, { expected_version: current.version, finished_on: finishedOn }))
      setFinalizing(false)
      setNotice('Tratamiento finalizado.')
    } catch (error) {
      const rejection = treatmentRejectionOf(error)
      if (rejection && RELOAD_CODES.includes(rejection.code)) {
        handleCommonError(error, null)
      } else {
        if (rejection?.code === 'QUANTITY_EXCEEDS_BALANCE' && rejection.lot_uuid !== undefined) {
          setLineErrors({ [rejection.lot_uuid]: balanceMessage(rejection.available_kg ?? rejection.balance_kg) })
        }
        const fields = treatmentFieldErrorsOf(error)
        setFinalizeError(fields.finished_on ?? errorText(error))
      }
    } finally {
      setIsWorking(false)
    }
  }

  async function cancel(reason: string) {
    setIsWorking(true)
    setCancelError(null)
    try {
      const result = await cancelTreatmentExecution(uuid, { expected_version: current.version, reason })
      show(result)
      setCancelling(false)
      setNotice(withReturns('Tratamiento anulado.', result))
    } catch (error) {
      const rejection = treatmentRejectionOf(error)
      if (rejection && RELOAD_CODES.includes(rejection.code)) handleCommonError(error, null)
      else setCancelError(error instanceof ApiValidationError ? (error.firstError('reason') ?? errorText(error)) : errorText(error))
    } finally {
      setIsWorking(false)
    }
  }

  const startedId = `${ids}-started`
  const methodId = `${ids}-method`
  const observationsId = `${ids}-observations`
  const finishedId = `${ids}-finished`
  const catalogMethod = current.treatment.method ?? null

  return (
    <div className="flex flex-col gap-4">
      {notice && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="status">
          {notice}
        </p>
      )}

      {isCancelled && (
        <div role="note" aria-label="Tratamiento anulado" className="flex flex-col gap-1 rounded-lg border border-destructive/50 bg-destructive/5 p-4 text-sm">
          <p className="font-semibold text-destructive">Tratamiento anulado</p>
          <p className="text-muted-foreground">Se conserva para consulta; no descuenta el saldo de sus residuos.</p>
          {current.cancellation_reason && <p className="break-words whitespace-pre-line">{`Motivo: ${current.cancellation_reason}`}</p>}
        </div>
      )}

      <section aria-labelledby={`${ids}-title`}>
        <Card>
          <CardHeader className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <h2 id={`${ids}-title`} className="text-lg font-semibold">
              {current.code}
            </h2>
            <div className="flex flex-wrap items-center gap-2">
              <Badge variant={TREATMENT_STATUS_BADGE[statusCode] ?? 'outline'}>{treatmentStatusLabel(statusCode, statusName)}</Badge>
              {canFinalize && (
                  <Button
                    type="button"
                    size="sm"
                    disabled={isDirty || isWorking}
                    onClick={() => {
                      setFinalizeError(null)
                      setFinishedOn(finishMin && finishMin > today ? finishMin : today)
                      setFinalizing(true)
                    }}
                  >
                    Finalizar…
                  </Button>
              )}
              {canCancel && (
                  <Button
                    type="button"
                    size="sm"
                    variant="destructive"
                    disabled={isWorking}
                    onClick={() => {
                      setCancelError(null)
                      setCancelling(true)
                    }}
                  >
                    Anular…
                  </Button>
              )}
            </div>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <InfoField label="Sede">{current.branch.name ?? '—'}</InfoField>
              <InfoField label="Tratamiento">{current.treatment.name ?? '—'}</InfoField>
              <InfoField label="Responsable">{current.responsible?.name ?? '—'}</InfoField>
              {!editable && <InfoField label="Fecha de inicio">{formatDate(current.started_on)}</InfoField>}
              <InfoField label="Fecha de fin">{formatDate(current.finished_on)}</InfoField>
            </div>
            {canFinalize && isDirty && <p className="text-xs text-muted-foreground">Guarde los cambios antes de finalizar.</p>}
          </CardContent>
        </Card>
      </section>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Registro del tratamiento</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {editable ? (
            <div className="grid grid-cols-1 gap-3 lg:grid-cols-3">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor={startedId}>Fecha de inicio</Label>
                <Input
                  id={startedId}
                  type="date"
                  max={today}
                  aria-invalid={Boolean(fieldErrors.started_on)}
                  aria-describedby={fieldErrors.started_on ? `${startedId}-error` : undefined}
                  value={form.started_on}
                  disabled={isWorking}
                  onChange={(event) => changeForm({ started_on: event.target.value })}
                />
                <FieldError id={`${startedId}-error`} message={fieldErrors.started_on} />
              </div>
              <div className="flex flex-col gap-1.5 lg:col-span-2">
                <Label htmlFor={methodId}>Método aplicado</Label>
                <Input
                  id={methodId}
                  maxLength={METHOD_MAX}
                  aria-invalid={Boolean(fieldErrors.method_applied)}
                  aria-describedby={`${methodId}-help`}
                  value={form.method_applied}
                  disabled={isWorking}
                  onChange={(event) => changeForm({ method_applied: event.target.value })}
                />
                <div id={`${methodId}-help`} className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                  <span>Se imprime en el certificado.</span>
                  {catalogMethod && form.method_applied.trim() !== catalogMethod && (
                    <Button type="button" variant="link" size="xs" className="h-auto p-0" onClick={() => changeForm({ method_applied: catalogMethod })}>
                      {`Usar el método del catálogo: ${catalogMethod}`}
                    </Button>
                  )}
                </div>
                <FieldError id={`${methodId}-error`} message={fieldErrors.method_applied} />
              </div>
              <div className="flex flex-col gap-1.5 lg:col-span-3">
                <Label htmlFor={observationsId}>Observaciones</Label>
                <textarea
                  id={observationsId}
                  className={TEXTAREA_CLASS}
                  aria-invalid={Boolean(fieldErrors.observations)}
                  value={form.observations}
                  disabled={isWorking}
                  onChange={(event) => changeForm({ observations: event.target.value })}
                />
                <FieldError id={`${observationsId}-error`} message={fieldErrors.observations} />
              </div>
            </div>
          ) : (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <InfoField label="Método aplicado">{current.method_applied || '—'}</InfoField>
              <InfoField label="Observaciones">
                <span className="break-words whitespace-pre-line">{current.observations || '—'}</span>
              </InfoField>
            </div>
          )}

          <div className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 className="text-sm font-semibold">Residuos</h3>
              {editable && (
                <Button type="button" size="sm" variant="outline" disabled={isDirty || isWorking} onClick={() => void openAdding()}>
                  Agregar residuos pendientes
                </Button>
              )}
            </div>
            <div className="overflow-x-auto rounded-lg border border-border">
              <Table aria-label="Residuos del tratamiento">
                <TableHeader>
                  <TableRow>
                    <TableHead>Residuo</TableHead>
                    <TableHead>Generador</TableHead>
                    <TableHead>Solicitud</TableHead>
                    <TableHead className="text-right">Tope</TableHead>
                    <TableHead className="text-right">Distribuido</TableHead>
                    <TableHead className="text-right">Saldo</TableHead>
                    <TableHead>{editable ? 'Cantidad tratada (kg)' : 'Cantidad tratada'}</TableHead>
                    {editable && <TableHead>Acciones</TableHead>}
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {current.inputs.map((input) => {
                    const name = lotName(input)
                    const grouped = isGroupedLot(input)
                    const wastesLabel = lotWastesLabel(input)
                    const error = lineErrors[input.lot_uuid] ?? localLineErrors[input.lot_uuid]
                    const errorId = `${ids}-line-${input.lot_uuid}-error`
                    return (
                      <TableRow key={input.lot_uuid}>
                        <TableCell className="min-w-48 text-sm whitespace-normal">
                          <span className="flex flex-col items-start gap-0.5">
                            <span className="font-medium">{name}</span>
                            {grouped && (
                              <span className="flex flex-wrap items-center gap-1.5">
                                <Badge variant="secondary">Agrupado</Badge>
                                {wastesLabel && <span className="text-xs text-muted-foreground">{wastesLabel}</span>}
                              </span>
                            )}
                            {!grouped && input.waste?.code && <span className="text-xs text-muted-foreground">{input.waste.code}</span>}
                            {(toNumber(input.closed_kg) ?? 0) > 0 && (
                              <button
                                type="button"
                                className={`text-xs ${LINK_CLASS}`}
                                aria-label={`Ver cierres de saldo de ${name}`}
                                onClick={() => setClosuresOf({ lot_uuid: input.lot_uuid, name })}
                              >
                                {`Saldo cerrado: ${formatKg(input.closed_kg)}`}
                              </button>
                            )}
                          </span>
                        </TableCell>
                        <TableCell className="text-sm">{lotGeneratorLabel(input)}</TableCell>
                        <TableCell className="text-sm">
                          {input.service_request ? (
                            <Link href={serviceRequestHref(input.service_request.id)} className={LINK_CLASS}>
                              {input.service_request.code ?? `#${input.service_request.id}`}
                            </Link>
                          ) : (
                            <span className="text-muted-foreground">—</span>
                          )}
                        </TableCell>
                        <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(input.cap_kg)}</TableCell>
                        <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">
                          {input.distribution === 'PENDING' ? <Badge variant="outline">Sin distribución</Badge> : formatKg(input.distributed_kg)}
                        </TableCell>
                        <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(input.balance_kg)}</TableCell>
                        <TableCell className="min-w-36 align-top">
                          {editable ? (
                            <div className="flex flex-col gap-1">
                              <Input
                                {...DECIMAL_INPUT_PROPS}
                                aria-label={`Cantidad tratada — ${name}`}
                                aria-invalid={Boolean(error)}
                                aria-describedby={error ? errorId : undefined}
                                className="w-32 text-right tabular-nums"
                                value={quantities[input.lot_uuid] ?? ''}
                                disabled={isWorking}
                                onChange={(event) => changeQuantity(input.lot_uuid, event.target.value)}
                              />
                              <FieldError id={errorId} message={error} />
                            </div>
                          ) : (
                            <span className="text-sm tabular-nums">{formatKg(input.quantity_kg)}</span>
                          )}
                        </TableCell>
                        {editable && (
                          <TableCell className="align-top">
                            <Button
                              type="button"
                              size="sm"
                              variant="ghost"
                              aria-label={`Quitar ${name}`}
                              disabled={isDirty || isWorking || current.inputs.length <= 1}
                              onClick={() => void changeLines({ remove_lot_uuids: [input.lot_uuid] }, `${name} se quitó del tratamiento.`)}
                            >
                              Quitar
                            </Button>
                          </TableCell>
                        )}
                      </TableRow>
                    )
                  })}
                </TableBody>
              </Table>
            </div>
            {editable && isDirty && <p className="text-xs text-muted-foreground">Guarde los cambios para agregar o quitar residuos.</p>}
          </div>

          {adding && (
            <section aria-label="Residuos pendientes compatibles" className="flex flex-col gap-2 rounded-lg border border-dashed border-border p-3">
              <p className="text-sm text-muted-foreground">{`Residuos pendientes de ${current.treatment.name ?? 'este tratamiento'} en ${current.branch.name ?? 'esta sede'}.`}</p>
              {!candidates ? (
                <EcoLinkSpinner />
              ) : candidates.length === 0 ? (
                <p className="text-sm">No hay otros residuos pendientes compatibles.</p>
              ) : (
                <ul className="flex flex-col gap-1.5">
                  {candidates.map((line) => {
                    const origin = isGroupedLot(line) ? `${lotName(line)} (${lotGeneratorLabel(line)})` : `${lotDescription(line)} (${line.service_request?.code ?? 'solicitud'})`
                    const label = `${origin} · saldo ${formatKg(line.balance_kg)}`
                    const checked = toAdd.includes(line.lot_uuid)
                    return (
                      <li key={line.lot_uuid} className="flex items-center gap-2 text-sm">
                        <Checkbox
                          aria-label={`Agregar ${label}`}
                          checked={checked}
                          onCheckedChange={(next) =>
                            setToAdd((previous) => (next === true ? [...previous, line.lot_uuid] : previous.filter((id) => id !== line.lot_uuid)))
                          }
                        />
                        <span>{label}</span>
                      </li>
                    )
                  })}
                </ul>
              )}
              {candidates && candidatePages.current < candidatePages.last && (
                <div>
                  <Button type="button" variant="outline" size="sm" disabled={loadingCandidates} onClick={() => void loadCandidates(candidatePages.current + 1)}>
                    {loadingCandidates ? 'Cargando…' : 'Cargar más'}
                  </Button>
                </div>
              )}
              {addError && (
                <p role="alert" className="text-sm text-destructive">
                  {addError}
                </p>
              )}
              <div className="flex justify-end gap-2">
                <Button type="button" variant="ghost" size="sm" disabled={isWorking} onClick={() => setAdding(false)}>
                  Cancelar
                </Button>
                <Button
                  type="button"
                  size="sm"
                  disabled={toAdd.length === 0 || isWorking}
                  onClick={() => void changeLines({ add_lot_uuids: toAdd }, toAdd.length === 1 ? 'Se agregó 1 residuo.' : `Se agregaron ${toAdd.length} residuos.`)}
                >
                  Agregar al tratamiento
                </Button>
              </div>
            </section>
          )}

          <div className="flex flex-col gap-2">
            <h3 className="text-sm font-semibold">Subproductos y residuos resultantes</h3>
            <OutputsEditor
              outputs={current.outputs ?? []}
              drafts={outputs}
              units={units}
              readOnly={!editable}
              disabled={isWorking}
              errors={outputErrors}
              onChange={(next) => {
                setOutputs(next)
                setOutputErrors({})
                markDirty()
              }}
            />
          </div>

          {actionError && (
            <p className="text-sm text-destructive" role="alert">
              {actionError}
            </p>
          )}

          {editable && (
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-end">
              {isDirty && <p className="text-sm text-amber-700 sm:mr-auto dark:text-amber-400">Hay cambios sin guardar.</p>}
              <Button type="button" disabled={!canSave} onClick={() => void save()}>
                Guardar cambios
              </Button>
            </div>
          )}
        </CardContent>
      </Card>

      <EvidenceList
        evidences={current.evidences ?? []}
        requiresEvidence={Boolean(current.requires_evidence) && editable}
        editable={editable}
        isWorking={isWorking}
        error={evidenceError}
        onUpload={(file) => void upload(file)}
        onDelete={(evidence) => void removeEvidence(evidence)}
        onDownload={(evidence) => void download(evidence)}
      />

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Historial de estados</CardTitle>
        </CardHeader>
        <CardContent>
          {(current.history ?? []).length === 0 ? (
            <p className="text-sm text-muted-foreground">Todavía no hay cambios de estado.</p>
          ) : (
            <ol aria-label="Historial de estados" className="flex flex-col gap-3 border-l border-border pl-4">
              {current.history.map((entry, index) => (
                <li key={`${entry.to_status}-${entry.at}-${index}`} className="relative flex flex-col gap-0.5 text-sm">
                  <span aria-hidden="true" className="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-background bg-primary" />
                  <span className="font-medium">
                    {entry.to_status_name || TREATMENT_EXECUTION_STATUS_LABEL[entry.to_status as TreatmentExecutionStatusCode] || entry.to_status}
                  </span>
                  {entry.comment && <span className="break-words whitespace-pre-line">{entry.comment}</span>}
                  <span className="text-muted-foreground">{`${entry.user?.name ?? 'El sistema'} · ${formatDateTime(entry.at)}`}</span>
                </li>
              ))}
            </ol>
          )}
        </CardContent>
      </Card>

      {canFinalize && (
        <AlertDialog open={finalizing} onOpenChange={(open) => !open && !isWorking && setFinalizing(false)}>
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>Finalizar el tratamiento</AlertDialogTitle>
              <AlertDialogDescription>
                Al finalizar, el tratamiento queda cerrado y ya no se podrá modificar ni anular. Lo tratado se descuenta del saldo de cada residuo.
              </AlertDialogDescription>
            </AlertDialogHeader>
            {finalizeBlockers.length > 0 ? (
              <ul className="flex list-disc flex-col gap-1 rounded-md border border-amber-500/60 bg-amber-500/10 p-2 pl-6 text-sm" role="note">
                {finalizeBlockers.map((blocker) => (
                  <li key={blocker}>{blocker}</li>
                ))}
              </ul>
            ) : (
              <div className="flex flex-col gap-1.5">
                <Label htmlFor={finishedId} required>
                  Fecha de fin
                </Label>
                <Input
                  id={finishedId}
                  type="date"
                  className="w-44"
                  min={finishMin}
                  max={today}
                  aria-required="true"
                  aria-invalid={Boolean(finalizeError)}
                  aria-describedby={finalizeError ? `${finishedId}-error` : `${finishedId}-help`}
                  value={finishedOn}
                  disabled={isWorking}
                  onChange={(event) => {
                    setFinishedOn(event.target.value)
                    setFinalizeError(null)
                  }}
                />
                <p id={`${finishedId}-help`} className="text-xs text-muted-foreground">
                  No puede ser anterior al inicio ni a la recepción en planta, ni futura, y debe caer en la vigencia de la habilitación.
                </p>
                {/* §7: INVALID_DATES y TREATMENT_NOT_VALID_ON_DATES (con la vigencia) llegan en `finished_on`. */}
                {finalizeError && (
                  <p id={`${finishedId}-error`} className="text-sm text-destructive" role="alert">
                    {finalizeError}
                  </p>
                )}
              </div>
            )}
            <AlertDialogFooter>
              <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
              <AlertDialogAction disabled={isWorking || finalizeBlockers.length > 0 || finishedOn === ''} onClick={() => void finalize()}>
                Finalizar
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      )}

      <StorageSourcesDialog
        lots={sourcesPrompt?.lots ?? null}
        isWorking={isWorking}
        error={sourcesError}
        onCancel={() => {
          setSourcesPrompt(null)
          setSourcesError(null)
        }}
        onConfirm={(sources) => void sourcesPrompt?.retry(sources)}
      />
      {canCancel && (
        <ReasonDialog
          open={cancelling}
          title="Anular el tratamiento"
          description="El tratamiento queda anulado y no descuenta el saldo de sus residuos. No se puede deshacer."
          label="Motivo"
          requiredMessage="Escriba el motivo de la anulación."
          confirmLabel="Anular"
          isWorking={isWorking}
          error={cancelError}
          onCancel={() => setCancelling(false)}
          onSubmit={(reason) => void cancel(reason)}
        />
      )}
      <BalanceClosuresDialog lot={closuresOf} onClose={() => setClosuresOf(null)} />
    </div>
  )
}
