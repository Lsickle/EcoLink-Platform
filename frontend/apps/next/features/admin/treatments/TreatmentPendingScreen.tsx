'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useCallback, useEffect, useId, useMemo, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { ApiValidationError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import {
  closeTreatmentBalance,
  createTreatmentExecution,
  listTreatmentPending,
  treatmentRejectionOf,
} from 'app/features/admin/treatmentExecutionsApi'
import type {
  TreatmentPendingFilters,
  TreatmentPendingLine,
  TreatmentPendingPage,
  TreatmentRef,
} from 'app/features/admin/treatmentExecutionsTypes'
import { useRequireAuth } from 'app/provider/auth'
import { listLotStoragePlacements } from 'app/features/admin/storageInventoryApi'
import type { TreatmentStorageSource } from 'app/features/admin/storageInventoryTypes'
import { formatDate, todayInBogota } from '../certificates/certificateFormat'
import { DECIMAL_INPUT_PROPS, formatKg, kgInputValue, parseDecimalInput, toNumber } from '../unload-receptions/receptionFormat'
import { BalanceClosuresDialog } from './BalanceClosuresDialog'
import { StorageSourcesDialog, type StoragePlacementSource, type StorageSourcesLot } from './StorageSourcesDialog'
import { CloseBalanceDialog } from './CloseBalanceDialog'
import { ALL, DateFilter, FilterSelect, filterItems, idOrUndefined, mergeOptions } from './TreatmentFilterControls'
import {
  CLOSE_BALANCE_NEEDS_DISTRIBUTION,
  CLOSE_BALANCE_NEEDS_TREATMENT,
  LINK_CLASS,
  isGroupedLot,
  lotDescription,
  lotGeneratorLabel,
  lotName,
  lotWastesLabel,
  MIXED_SELECTION_MESSAGE,
  NO_COMMON_BRANCH_MESSAGE,
  commonEligibleBranches,
  isCompatibleLine,
  quantityError,
  serviceRequestHref,
  treatmentExecutionHref,
  treatmentPendingUrl,
} from './treatmentFormat'

const NOT_FOUND_MESSAGE = 'No se encontraron los pendientes o no tiene acceso a ellos.'
const PLACEMENTS_LOAD_ERROR = 'No se pudieron cargar las ubicaciones. Cierre e intente de nuevo.'
const RATE_LIMIT_MESSAGE = 'Demasiados intentos, espere un momento.'

function errorText(error: unknown, fallback: string): string {
  if (error instanceof NotFoundError) return NOT_FOUND_MESSAGE
  if (error instanceof RateLimitError) return RATE_LIMIT_MESSAGE
  const rejection = treatmentRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : fallback
}

function withoutEmpty(filters: TreatmentPendingFilters): TreatmentPendingFilters {
  const next = { ...filters }
  for (const key of Object.keys(next) as Array<keyof TreatmentPendingFilters>) {
    if (next[key] === undefined || next[key] === '') delete next[key]
  }
  return next
}

/** Clarification 22: el 422 del cierre de saldo, en palabras del usuario. */
function closeErrorText(error: unknown): string {
  const rejection = treatmentRejectionOf(error)
  if (rejection?.code === 'CLOSURE_REQUIRES_ADMIN' && rejection.free_limit_kg) {
    return `Este cierre supera el 5 % del tope del agrupado: solo lo puede hacer el Administrador. Sin él se cierran hasta ${formatKg(rejection.free_limit_kg)} en total y ya hay ${formatKg(rejection.closed_kg ?? '0')} cerrados.`
  }
  return errorText(error, 'No se pudo cerrar el saldo.')
}

/** Diferencia (FR-012a): "—" si no hay. */
function differenceText(value: string): string {
  return (toNumber(value) ?? 0) > 0 ? formatKg(value) : '—'
}

/**
 * Spec 025 (T012, US1 escenarios 1–3, FR-001–FR-003, FR-010, FR-017;
 * contracts §1, §3, §9): "Pendientes de tratar" (`/admin/treatments/pending`).
 *   - Filtros en la URL: sede, tratamiento, generador (de `meta.filters`) y
 *     fechas de recepción. Cambiar un filtro vuelve a la página 1.
 *   - Con `meta.permissions.manage`: selección múltiple solo del mismo
 *     tratamiento y sede (si mezcla, se avisa y no se marca) y "Crear
 *     tratamiento" con fecha de inicio opcional, que abre el detalle.
 *   - Con `meta.permissions.close_balance`: "Cerrar saldo" por fila, con
 *     justificación y aviso de que no se deshace; bloqueado si hay cantidad
 *     en un tratamiento en proceso (§9 `LINE_IN_PROGRESS`).
 *
 * Spec 028 (T019, US2, US5, FR-002, FR-004–FR-006, FR-012a; contracts §2):
 * una fila por lote recibido. El agrupado muestra su nombre, el nº de
 * generadores y residuos (sin datos de cada generador, SC-005); "Sin
 * distribución" cuando no hay distribución confirmada; tope, tratado, en
 * proceso, cerrado, saldo y diferencia. "Cerrar saldo…" usa
 * `balance-closures` con cantidad opcional (Clarification 16 y 20); Por
 * residuo sin distribución no cierra (Clarification 17).
 * Sin frame de Figma: mismo lenguaje de tabla que la distribución de pesos.
 */
/** Spec 027 (T021): ubicaciones vigentes del residuo recibido (`GET received-lots/{uuid}/storage-placements`). */
async function placementsOf(line: TreatmentPendingLine): Promise<StoragePlacementSource[]> {
  const rows = await listLotStoragePlacements(line.lot_uuid)
  return rows.map(({ placement_uuid, space, quantity_kg, quantity_l }) => ({ placement_uuid, space, quantity_kg, quantity_l }))
}

export function TreatmentPendingScreen({ initialFilters = {}, initialPage = 1 }: { initialFilters?: TreatmentPendingFilters; initialPage?: number } = {}) {
  const { isAuthorized, user } = useRequireAuth('treatments.executions.read')
  const router = useRouter()
  const ids = useId()
  const [filters, setFilters] = useState<TreatmentPendingFilters>(initialFilters)
  const [pageNumber, setPageNumber] = useState(initialPage)
  const [result, setResult] = useState<{ key: string; page: TreatmentPendingPage } | null>(null)
  const [reloadCount, setReloadCount] = useState(0)
  const [gestors, setGestors] = useState<TreatmentRef[]>([])
  const [branches, setBranches] = useState<TreatmentRef[]>([])
  const [treatments, setTreatments] = useState<TreatmentRef[]>([])
  const [generators, setGenerators] = useState<TreatmentRef[]>([])
  const [error, setError] = useState<string | null>(null)
  const [selected, setSelected] = useState<TreatmentPendingLine[]>([])
  const [selectionWarning, setSelectionWarning] = useState<string | null>(null)
  const [startedOn, setStartedOn] = useState('')
  const [chosenBranchId, setChosenBranchId] = useState<number | null>(null)
  const [createError, setCreateError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const [closing, setClosing] = useState<TreatmentPendingLine | null>(null)
  // Spec 027 (Clarification 22): cantidad por residuo al crear (vacío = todo su saldo).
  const [quantities, setQuantities] = useState<Record<string, string>>({})
  const [quantityErrors, setQuantityErrors] = useState<Record<string, string>>({})
  // Spec 027 (FR-011): paso "¿De qué espacio sale?" (`base` = fuentes ya indicadas).
  const [sources, setSources] = useState<{ lots: StorageSourcesLot[]; base: TreatmentStorageSource[]; quantities: Array<{ lot_uuid: string; quantity_kg: number }> } | null>(null)
  const [closeError, setCloseError] = useState<string | null>(null)
  // Spec 028 (Clarification 22): cierres del lote con sus evidencias.
  const [closuresOf, setClosuresOf] = useState<{ lot_uuid: string; name: string } | null>(null)
  const today = useMemo(() => todayInBogota(), [])
  const requestKey = JSON.stringify({ filters, pageNumber, reloadCount })

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    listTreatmentPending({ ...filters, page: pageNumber })
      .then((page) => {
        if (cancelled) return
        setResult({ key: requestKey, page })
        setGestors((previous) => mergeOptions(previous, page.meta?.filters?.gestors))
        setBranches((previous) => mergeOptions(previous, page.meta?.filters?.branches))
        setTreatments((previous) => mergeOptions(previous, page.meta?.filters?.treatments))
        setGenerators((previous) => mergeOptions(previous, page.meta?.filters?.generators))
        setError(null)
      })
      .catch((caught) => {
        if (!cancelled) setError(errorText(caught, 'No se pudieron cargar los pendientes.'))
      })
    return () => {
      cancelled = true
    }
    // `requestKey` resume `filters`, `pageNumber` y las recargas.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, requestKey])

  const clearSelection = useCallback(() => {
    setSelected([])
    setQuantities({})
    setQuantityErrors({})
    setSelectionWarning(null)
    setCreateError(null)
  }, [])

  if (!isAuthorized) return <EcoLinkSpinner />

  function apply(nextFilters: TreatmentPendingFilters, nextPage = 1) {
    const clean = withoutEmpty(nextFilters)
    setFilters(clean)
    setPageNumber(nextPage)
    clearSelection()
    router.replace(treatmentPendingUrl(clean, nextPage), { scroll: false })
  }

  function changeFilter(patch: Partial<TreatmentPendingFilters>) {
    apply({ ...filters, ...patch })
  }

  function toggle(line: TreatmentPendingLine, checked: boolean) {
    setCreateError(null)
    if (!checked) {
      setSelected((previous) => previous.filter((candidate) => candidate.lot_uuid !== line.lot_uuid))
      setSelectionWarning(null)
      return
    }
    if (!isCompatibleLine(line, selected)) {
      setSelectionWarning(MIXED_SELECTION_MESSAGE)
      return
    }
    setSelectionWarning(null)
    setSelected((previous) => [...previous, line])
  }

  /** Cantidad a tratar escrita de un residuo, o su saldo disponible si no se cambió. */
  function quantityOf(line: TreatmentPendingLine): number {
    const raw = quantities[line.lot_uuid]
    const parsed = raw === undefined || raw.trim() === '' ? null : parseDecimalInput(raw)
    return parsed ?? toNumber(line.available_kg) ?? 0
  }

  async function create() {
    const first = selected[0]
    if (!first || !branchId) return
    // Clarification 22: cada residuo con su cantidad (≤ lo que admite); solo viajan las cambiadas.
    const errors: Record<string, string> = {}
    for (const line of selected) {
      const raw = quantities[line.lot_uuid] ?? ''
      const problem = quantityError(raw, line.available_kg) ?? (raw.trim() !== '' && parseDecimalInput(raw) === 0 ? 'La cantidad debe ser mayor que 0.' : null)
      if (problem) errors[line.lot_uuid] = problem
    }
    setQuantityErrors(errors)
    if (Object.keys(errors).length > 0) return
    const changed = selected
      .map((line) => ({ lot_uuid: line.lot_uuid, quantity_kg: quantityOf(line) }))
      .filter((entry, index) => Math.abs(entry.quantity_kg - (toNumber(selected[index].available_kg) ?? 0)) > 1e-9)

    // FR-011: con algo almacenado, primero "¿De qué espacio sale?".
    const storedLines = selected.filter((line) => (toNumber(line.stored_kg) ?? 0) > 0)
    if (storedLines.length > 0) {
      setCreateError(null)
      setSources({
        lots: storedLines.map((line) => ({ lot_uuid: line.lot_uuid, label: lotName(line), maxKg: quantityOf(line), placements: null })),
        base: [],
        quantities: changed,
      })
      // Hallazgo del /code-review: un error al cargar (403, 404, red) no es "sin
      // ubicaciones" (mandaría `storage_sources: []`): se marca y bloquea Confirmar.
      const update = (lotUuid: string, patch: Partial<StorageSourcesLot>) =>
        setSources((current) => (current ? { ...current, lots: current.lots.map((lot) => (lot.lot_uuid === lotUuid ? { ...lot, ...patch } : lot)) } : current))
      for (const line of storedLines) {
        placementsOf(line)
          .then((placements) => update(line.lot_uuid, { placements }))
          .catch(() => update(line.lot_uuid, { placements: [], loadError: PLACEMENTS_LOAD_ERROR }))
      }
      return
    }
    await submitCreate(changed, undefined)
  }

  async function submitCreate(changed: Array<{ lot_uuid: string; quantity_kg: number }>, storageSources: TreatmentStorageSource[] | undefined) {
    const first = selected[0]
    if (!first || !branchId) return
    setIsWorking(true)
    setCreateError(null)
    try {
      const detail = await createTreatmentExecution({
        branch_id: branchId,
        treatment_id: first.treatment.id,
        lot_uuids: selected.map((line) => line.lot_uuid),
        ...(startedOn ? { started_on: startedOn } : {}),
        ...(changed.length > 0 ? { quantities: changed } : {}),
        ...(storageSources !== undefined ? { storage_sources: storageSources } : {}),
      })
      router.push(treatmentExecutionHref(detail.uuid))
    } catch (caught) {
      const rejection = treatmentRejectionOf(caught)
      // El servidor pide las fuentes de un residuo que Pendientes no mostraba como almacenado.
      // Revisión de seguridad: `lots` trae todos los residuos que faltan; se piden de una vez.
      const required = rejection?.code === 'STORAGE_SOURCES_REQUIRED' ? (rejection.lots ?? (rejection.lot_uuid && rejection.placements ? [{ lot_uuid: rejection.lot_uuid, placements: rejection.placements }] : [])) : []
      if (required.length > 0) {
        setSources({
          lots: required.map((entry) => {
            const line = selected.find((candidate) => candidate.lot_uuid === entry.lot_uuid)
            return { lot_uuid: entry.lot_uuid, label: line ? lotName(line) : 'Residuo', maxKg: line ? quantityOf(line) : undefined, placements: entry.placements }
          }),
          base: storageSources ?? [],
          quantities: changed,
        })
      } else {
        // Con el paso abierto el error se ve dentro del diálogo; si no, en la sección.
        setCreateError(errorText(caught, 'No se pudo crear el tratamiento.'))
      }
      setIsWorking(false)
    }
  }

  async function closeBalance(params: { quantity_kg?: number; justification: string; evidences?: File[] }) {
    if (!closing) return
    setIsWorking(true)
    setCloseError(null)
    try {
      await closeTreatmentBalance({ lot_uuid: closing.lot_uuid, ...params })
      setNotice(`Saldo cerrado: ${lotDescription(closing)}.`)
      setClosing(null)
      setSelected((previous) => previous.filter((line) => line.lot_uuid !== closing.lot_uuid))
      setReloadCount((count) => count + 1)
    } catch (caught) {
      setCloseError(closeErrorText(caught))
    } finally {
      setIsWorking(false)
    }
  }

  const current = result?.key === requestKey ? result.page : (result?.page ?? null)
  const meta = current?.meta
  const canManage = Boolean(meta?.permissions?.manage)
  const canCloseBalance = Boolean(meta?.permissions?.close_balance)
  const hasFilters = Object.keys(filters).length > 0
  const selectedIds = new Set(selected.map((line) => line.lot_uuid))
  const first = selected[0]
  const committed = closing ? (toNumber(closing.in_progress_kg) ?? 0) : 0
  // Clarification 11: la sede del tratamiento, entre las elegibles comunes; con una sola, preseleccionada.
  const commonBranches = commonEligibleBranches(selected)
  const branchId =
    chosenBranchId !== null && commonBranches.some((branch) => branch.id === chosenBranchId)
      ? chosenBranchId
      : commonBranches.length === 1
        ? commonBranches[0]!.id
        : null
  const branchItems = commonBranches.map((branch) => ({ value: String(branch.id), label: branch.name ?? `Sede ${branch.id}` }))
  // Clarification 10: el staff ve el filtro y la columna Gestor (`meta.filters.gestors`).
  const isStaff = Boolean(user?.is_platform_staff)
  const gestorName = (id: number | undefined) => (id === undefined ? '—' : (gestors.find((gestor) => gestor.id === id)?.name ?? `#${id}`))

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <Card>
        <CardContent>
          <div role="group" aria-label="Filtros" className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-5">
            {isStaff && (
              <FilterSelect
                label="Gestor"
                items={filterItems(gestors, 'Todos', filters.gestor_organization_id)}
                value={filters.gestor_organization_id ? String(filters.gestor_organization_id) : ALL}
                onChange={(value) => changeFilter({ gestor_organization_id: idOrUndefined(value) })}
              />
            )}
            <FilterSelect
              label="Sede de recepción"
              items={filterItems(branches, 'Todas', filters.branch_id)}
              value={filters.branch_id ? String(filters.branch_id) : ALL}
              onChange={(value) => changeFilter({ branch_id: idOrUndefined(value) })}
            />
            <FilterSelect
              label="Tratamiento"
              items={filterItems(treatments, 'Todos', filters.treatment_id)}
              value={filters.treatment_id ? String(filters.treatment_id) : ALL}
              onChange={(value) => changeFilter({ treatment_id: idOrUndefined(value) })}
            />
            <FilterSelect
              label="Generador"
              items={filterItems(generators, 'Todos', filters.generator_organization_id)}
              value={filters.generator_organization_id ? String(filters.generator_organization_id) : ALL}
              onChange={(value) => changeFilter({ generator_organization_id: idOrUndefined(value) })}
            />
            <DateFilter
              id={`${ids}-from`}
              label="Recibido desde"
              value={filters.received_from}
              max={filters.received_to}
              onChange={(value) => changeFilter({ received_from: value })}
            />
            <DateFilter
              id={`${ids}-to`}
              label="Recibido hasta"
              value={filters.received_to}
              min={filters.received_from}
              onChange={(value) => changeFilter({ received_to: value })}
            />
          </div>
          {hasFilters && (
            <div className="mt-3 flex justify-end">
              <Button type="button" variant="ghost" onClick={() => apply({})}>
                Limpiar filtros
              </Button>
            </div>
          )}
        </CardContent>
      </Card>

      {notice && (
        <p className="rounded-md border border-emerald-600/50 bg-emerald-600/10 p-2 text-sm" role="status">
          {notice}
        </p>
      )}

      {canManage && (
        <section aria-label="Crear tratamiento" className="flex flex-col gap-3 rounded-lg border border-border p-3">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div className="flex flex-col gap-0.5 text-sm">
              <span className="font-medium">
                {selected.length === 0
                  ? 'Seleccione los residuos que va a tratar juntos'
                  : selected.length === 1
                    ? '1 residuo seleccionado'
                    : `${selected.length} residuos seleccionados`}
              </span>
              <span className="text-xs text-muted-foreground">{first ? (first.treatment.name ?? 'Tratamiento') : 'Solo del mismo tratamiento.'}</span>
            </div>
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
              {selected.length > 0 && commonBranches.length > 0 && (
                <div className="flex flex-col gap-1.5">
                  <Label required>Sede del tratamiento</Label>
                  <Select
                    items={branchItems}
                    value={branchId !== null ? String(branchId) : null}
                    onValueChange={(value) => setChosenBranchId(value ? Number(value) : null)}
                  >
                    <SelectTrigger aria-label="Sede del tratamiento" className="w-52">
                      <SelectValue placeholder="Elegir sede" />
                    </SelectTrigger>
                    <SelectContent>
                      {branchItems.map((item) => (
                        <SelectItem key={item.value} value={item.value}>
                          {item.label}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
              )}
              <div className="flex flex-col gap-1.5">
                <Label htmlFor={`${ids}-started`}>Fecha de inicio (opcional)</Label>
                <Input id={`${ids}-started`} type="date" className="w-44" max={today} value={startedOn} onChange={(event) => setStartedOn(event.target.value)} />
              </div>
              {selected.length > 0 && (
                <Button type="button" variant="ghost" disabled={isWorking} onClick={clearSelection}>
                  Quitar selección
                </Button>
              )}
              <Button type="button" disabled={selected.length === 0 || branchId === null || isWorking} onClick={() => void create()}>
                {isWorking && !closing ? 'Creando…' : 'Crear tratamiento'}
              </Button>
            </div>
          </div>
          {selected.length > 0 && (
            <ul className="flex flex-col gap-2" aria-label="Cantidad por residuo">
              {selected.map((line) => {
                const inputId = `${ids}-qty-${line.lot_uuid}`
                const name = lotName(line)
                const storedKg = toNumber(line.stored_kg) ?? 0
                const qtyError = quantityErrors[line.lot_uuid]
                return (
                  <li key={line.lot_uuid} className="flex flex-col gap-1 sm:flex-row sm:items-end sm:gap-3">
                    <div className="flex flex-col gap-1">
                      <Label htmlFor={inputId}>Cantidad a tratar de {name} (kg)</Label>
                      <Input
                        id={inputId}
                        {...DECIMAL_INPUT_PROPS}
                        className="w-40"
                        value={quantities[line.lot_uuid] ?? kgInputValue(line.available_kg)}
                        aria-invalid={qtyError ? true : undefined}
                        aria-describedby={`${inputId}-hint`}
                        onChange={(event) => {
                          const value = event.target.value
                          setQuantities((previous) => ({ ...previous, [line.lot_uuid]: value }))
                          setQuantityErrors((previous) => {
                            const next = { ...previous }
                            delete next[line.lot_uuid]
                            return next
                          })
                        }}
                      />
                    </div>
                    <p id={`${inputId}-hint`} className={`text-xs ${qtyError ? 'text-destructive' : 'text-muted-foreground'}`}>
                      {qtyError ?? `Admite hasta ${formatKg(line.available_kg)}.`}
                      {storedKg > 0 && (
                        <span className="ml-1 text-foreground">
                          {`Almacenado: ${formatKg(storedKg)} en ${line.placements_count ?? 1} ${(line.placements_count ?? 1) === 1 ? 'espacio' : 'espacios'}.`}
                        </span>
                      )}
                    </p>
                  </li>
                )
              })}
            </ul>
          )}
          {selected.length > 0 && commonBranches.length === 0 && (
            <p role="note" className="text-sm text-amber-700 dark:text-amber-400">
              {NO_COMMON_BRANCH_MESSAGE}
            </p>
          )}
          {selectionWarning && (
            <p role="alert" className="text-sm text-amber-700 dark:text-amber-400">
              {selectionWarning}
            </p>
          )}
          {createError && (
            <p role="alert" className="text-sm text-destructive">
              {createError}
            </p>
          )}
        </section>
      )}

      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}

      {!current ? (
        error ? null : <EcoLinkSpinner />
      ) : current.data.length === 0 ? (
        <p className="text-sm text-muted-foreground">{hasFilters ? 'Ningún residuo pendiente coincide con los filtros.' : 'No hay residuos pendientes de tratar.'}</p>
      ) : (
        <>
          <p className="text-sm text-muted-foreground">{meta?.total === 1 ? '1 residuo pendiente' : `${(meta?.total ?? current.data.length).toLocaleString('es-CO')} residuos pendientes`}</p>
          <div className="overflow-x-auto rounded-lg border">
            <Table aria-label="Residuos pendientes de tratar">
              <TableHeader>
                <TableRow>
                  {canManage && (
                    <TableHead className="w-10">
                      <span className="sr-only">Seleccionar</span>
                    </TableHead>
                  )}
                  {isStaff && <TableHead>Gestor</TableHead>}
                  <TableHead>Generador</TableHead>
                  <TableHead>Solicitud</TableHead>
                  <TableHead>Residuo</TableHead>
                  <TableHead>Tratamiento</TableHead>
                  <TableHead>Sede de recepción</TableHead>
                  <TableHead>Recibido el</TableHead>
                  <TableHead className="text-right">Tope</TableHead>
                  <TableHead className="text-right">Distribuido</TableHead>
                  <TableHead className="text-right">Tratado</TableHead>
                  <TableHead className="text-right">En proceso</TableHead>
                  <TableHead className="text-right">Cerrado</TableHead>
                  <TableHead className="text-right">Saldo</TableHead>
                  <TableHead className="text-right">Diferencia</TableHead>
                  {canCloseBalance && <TableHead>Acciones</TableHead>}
                </TableRow>
              </TableHeader>
              <TableBody>
                {current.data.map((line) => {
                  const name = lotName(line)
                  const grouped = isGroupedLot(line)
                  const wastesLabel = lotWastesLabel(line)
                  const isSelected = selectedIds.has(line.lot_uuid)
                  // Clarification 12 (025): sin kg tratado en un tratamiento finalizado no se cierra el saldo.
                  const needsTreatment = (toNumber(line.treated_kg) ?? 0) <= 0
                  // Clarification 17: Por residuo sin distribución confirmada no cierra saldo.
                  const needsDistribution = !grouped && line.distribution === 'PENDING'
                  const closeHint = needsDistribution ? CLOSE_BALANCE_NEEDS_DISTRIBUTION : needsTreatment ? CLOSE_BALANCE_NEEDS_TREATMENT : null
                  const closeHintId = `${ids}-close-${line.lot_uuid}`
                  return (
                    <TableRow key={line.lot_uuid} data-state={isSelected ? 'selected' : undefined}>
                      {canManage && (
                        <TableCell>
                          <Checkbox
                            aria-label={grouped ? `Seleccionar ${name}` : `Seleccionar ${name} de ${line.generator?.name ?? 'el generador'}`}
                            checked={isSelected}
                            onCheckedChange={(checked) => toggle(line, checked === true)}
                          />
                        </TableCell>
                      )}
                      {isStaff && <TableCell className="text-sm">{gestorName(line.gestor_organization_id)}</TableCell>}
                      <TableCell className="text-sm">{lotGeneratorLabel(line)}</TableCell>
                      <TableCell className="text-sm">
                        {line.service_request ? (
                          <Link href={serviceRequestHref(line.service_request.id)} className={LINK_CLASS}>
                            {line.service_request.code ?? `#${line.service_request.id}`}
                          </Link>
                        ) : (
                          <span className="text-muted-foreground">—</span>
                        )}
                      </TableCell>
                      <TableCell className="min-w-48 text-sm whitespace-normal">
                        <span className="flex flex-col items-start gap-0.5">
                          <span className="font-medium">{name}</span>
                          {grouped && (
                            <span className="flex flex-wrap items-center gap-1.5">
                              <Badge variant="secondary">Agrupado</Badge>
                              {wastesLabel && <span className="text-xs text-muted-foreground">{wastesLabel}</span>}
                            </span>
                          )}
                          {!grouped && line.waste?.code && <span className="text-xs text-muted-foreground">{line.waste.code}</span>}
                          {/* Spec 027 (T021): lo almacenado se indica al crear ("¿De qué espacio sale?"). */}
                          {(toNumber(line.stored_kg) ?? 0) > 0 && (
                            <Badge variant="outline">{`Almacenado: ${formatKg(line.stored_kg)}`}</Badge>
                          )}
                        </span>
                      </TableCell>
                      <TableCell className="text-sm">{line.treatment.name ?? '—'}</TableCell>
                      <TableCell className="text-sm">{(line.receiving_branch ?? line.branch).name ?? '—'}</TableCell>
                      <TableCell className="text-sm whitespace-nowrap">{formatDate(line.weighed_at ?? line.received_at)}</TableCell>
                      <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(line.cap_kg)}</TableCell>
                      <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">
                        {line.distribution === 'PENDING' ? <Badge variant="outline">Sin distribución</Badge> : formatKg(line.distributed_kg)}
                      </TableCell>
                      <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(line.treated_kg)}</TableCell>
                      <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(line.in_progress_kg)}</TableCell>
                      <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">
                        {(toNumber(line.closed_kg) ?? 0) > 0 ? (
                          <button
                            type="button"
                            className={LINK_CLASS}
                            aria-label={`Ver cierres de saldo de ${name}`}
                            onClick={() => setClosuresOf({ lot_uuid: line.lot_uuid, name })}
                          >
                            {formatKg(line.closed_kg)}
                          </button>
                        ) : (
                          formatKg(line.closed_kg)
                        )}
                      </TableCell>
                      <TableCell className="text-right text-sm font-semibold tabular-nums whitespace-nowrap">{formatKg(line.balance_kg)}</TableCell>
                      <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{differenceText(line.difference_kg)}</TableCell>
                      {canCloseBalance && (
                        <TableCell>
                          <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            aria-label={`Cerrar saldo de ${name}`}
                            aria-describedby={closeHint ? closeHintId : undefined}
                            disabled={isWorking || closeHint !== null}
                            onClick={() => {
                              setCloseError(null)
                              setNotice(null)
                              setClosing(line)
                            }}
                          >
                            Cerrar saldo…
                          </Button>
                          {closeHint && (
                            <p id={closeHintId} className="mt-1 max-w-48 text-xs whitespace-normal text-muted-foreground">
                              {closeHint}
                            </p>
                          )}
                        </TableCell>
                      )}
                    </TableRow>
                  )
                })}
              </TableBody>
            </Table>
          </div>

          {meta && meta.last_page > 1 && (
            <nav aria-label="Paginación" className="flex items-center justify-end gap-3 text-sm">
              <Button type="button" variant="outline" size="sm" disabled={pageNumber <= 1} onClick={() => apply(filters, pageNumber - 1)}>
                Anterior
              </Button>
              <span>{`Página ${meta.current_page} de ${meta.last_page}`}</span>
              <Button type="button" variant="outline" size="sm" disabled={pageNumber >= meta.last_page} onClick={() => apply(filters, pageNumber + 1)}>
                Siguiente
              </Button>
            </nav>
          )}
        </>
      )}

      <BalanceClosuresDialog lot={closuresOf} onClose={() => setClosuresOf(null)} />

      <StorageSourcesDialog
        lots={sources?.lots ?? null}
        isWorking={isWorking}
        error={sources ? createError : null}
        onCancel={() => {
          setSources(null)
          setCreateError(null)
        }}
        onConfirm={(chosen) => {
          if (!sources) return
          const placementsHere = new Set(sources.lots.flatMap((lot) => (lot.placements ?? []).map((placement) => placement.placement_uuid)))
          void submitCreate(sources.quantities, [...sources.base.filter((source) => !placementsHere.has(source.placement_uuid)), ...chosen])
        }}
      />

      {canCloseBalance && (
        <CloseBalanceDialog
          open={closing !== null}
          balanceKg={closing?.balance_kg ?? null}
          description={
            closing ? (
              <>
                {`Saldo de ${formatKg(closing.balance_kg)} de ${
                  isGroupedLot(closing) ? lotName(closing) : `${lotName(closing)} (${closing.generator?.name ?? 'generador'}, ${closing.service_request?.code ?? 'solicitud'})`
                }. `}
                Lo cerrado cuenta como disponible para certificar y no se puede deshacer.
              </>
            ) : null
          }
          freeClosureLimitKg={closing?.free_closure_limit_kg ?? null}
          isWorking={isWorking}
          error={closeError}
          blockedNote={
            committed > 0
              ? `Tiene ${formatKg(committed)} en un tratamiento en proceso. Finalice o anule ese tratamiento antes de cerrar el saldo.`
              : null
          }
          onCancel={() => setClosing(null)}
          onSubmit={(params) => void closeBalance(params)}
        />
      )}
    </div>
  )
}
