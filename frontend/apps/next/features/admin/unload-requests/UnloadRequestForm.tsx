'use client'

import { useEffect, useRef, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectLabel,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  isUnloadRequestGeneratorView,
  ApiValidationError,
  createUnloadRequest,
  fetchBranches,
  fetchMeasurementUnits,
  fetchPackagingTypes,
  fetchTransportPersonnel,
  fetchUnloadRequest,
  fetchUnloadRequestCounterparties,
  fetchUnloadRequestEligibleWastes,
  fetchUnloadRequestReceivingBranches,
  fetchVehicles,
  submitUnloadRequest,
  updateUnloadRequest,
  type AdminBranch,
  type AdminMeasurementUnit,
  type AdminPackagingType,
  type AdminTransportPersonnel,
  type AdminVehicle,
  type CreateUnloadRequestPayload,
  type UnloadRequestCounterparty,
  type UnloadRequestEligibleWaste,
  type UnloadRequestReceivingBranch,
  type UnloadRequestReceivingBranchGroup,
} from 'app/features/admin/api'
import { dateTimeLocalToIso, isoToDateTimeLocal } from 'app/features/admin/dateTimeLocal'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from '../OrganizationSearchSelect'

// Los 5 valores que acepta `UnloadRequestController` (T044e): los 4 de
// `CreateTransportScheduleForm.tsx`/`ServiceRequestWizard.tsx` más NORMAL, el
// valor por defecto de la columna (sin él, un Borrador guardado sin prioridad
// se veía en blanco al editarlo). Opcional: sin selección no se manda.
const PRIORITY_OPTIONS = [
  { value: 'LOW', label: 'Baja' },
  { value: 'NORMAL', label: 'Normal' },
  { value: 'MEDIUM', label: 'Media' },
  { value: 'HIGH', label: 'Alta' },
  { value: 'CRITICAL', label: 'Crítica' },
]

const ROLE_LABEL: Record<UnloadRequestCounterparty['role'], string> = {
  GESTOR: 'Gestor',
  SUBGESTOR: 'Subgestor',
}

type ItemState = {
  wasteId: number
  name: string
  quantity: string
  unit: string | null
  packaging: string | null
}

type FieldErrors = Partial<Record<string, string>>

type SaveMode = 'draft' | 'submit'

function counterpartyLabel(counterparty: UnloadRequestCounterparty): string {
  const base = `${counterparty.legal_name} (${ROLE_LABEL[counterparty.role] ?? counterparty.role})`
  return counterparty.cartera_blocked ? `${base} — cartera bloqueada` : base
}

// FR-004: nombre y dirección de la sede receptora.
function receivingBranchLabel(branch: UnloadRequestReceivingBranch): string {
  const location = [branch.address, branch.municipality?.name].filter(Boolean).join(', ')
  return location ? `${branch.name} — ${location}` : branch.name
}

function personnelLabel(person: AdminTransportPersonnel): string {
  const name = person.person?.full_name ?? `Personal #${person.id}`
  return person.license_number ? `${name} · ${person.license_number}` : name
}

function FieldError({ message }: { message?: string }) {
  if (!message) return null
  return (
    <p className="text-xs text-destructive" role="alert">
      {message}
    </p>
  )
}

/**
 * Solicitud de descargue creada por el Generador (spec 009, US1 — T030).
 * Formulario de una sola página con tres secciones: Destinatario y sedes,
 * Residuos, Transporte. Sin frame de Figma propio; sigue el lenguaje visual
 * de `CreateTransportScheduleForm.tsx`.
 *
 * - Destinatario (FR-003): `counterparties`; los que tienen bloqueo de cartera
 *   (FR-016a) se muestran deshabilitados con una explicación.
 * - Sede receptora (FR-004–006): `receiving-branches`, agrupadas por
 *   organización (`SelectGroup`). En la US1 llega un solo grupo.
 * - Sede de origen (FR-008): sedes activas propias.
 * - Residuos (FR-009/FR-010/FR-012): `eligible-wastes`. Al cambiar destinatario,
 *   origen o receptora se recargan y se quitan, con aviso, los que dejaron de
 *   ser elegibles.
 * - Transporte (FR-013/FR-014): vehículo y conductor opcionales en el
 *   Borrador; "Enviar solicitud" los exige (FR-017).
 *
 * El servidor revalida todo (FR-016); sus 422 se pintan en el campo de su clave.
 */
export function UnloadRequestForm({ unloadRequestId }: { unloadRequestId?: number | string }) {
  const router = useRouter()
  const isEdit = unloadRequestId != null
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth(isEdit ? 'unload_requests.update' : 'unload_requests.create')
  const isPlatformStaff = Boolean(user?.is_platform_staff)

  // Organización transportadora (= el Generador). Solo el personal de EcoLink la escoge.
  const [organizationId, setOrganizationId] = useState<number | null>(null)
  const [organizationLabel, setOrganizationLabel] = useState<string | null>(null)
  const effectiveOrganizationId = isPlatformStaff ? organizationId : (user?.tenant_organization_id ?? null)

  // Edición
  const [isLoadingDetail, setIsLoadingDetail] = useState(isEdit)
  const [detailError, setDetailError] = useState<string | null>(null)
  const [notEditableStatus, setNotEditableStatus] = useState<string | null>(null)
  const [requestNumber, setRequestNumber] = useState<string | null>(null)
  // Id ya guardado: en creación, tras el primer POST, los reintentos van por PUT.
  const [savedId, setSavedId] = useState<number | string | null>(unloadRequestId ?? null)

  // Catálogos
  const [counterparties, setCounterparties] = useState<UnloadRequestCounterparty[]>([])
  const [receivingGroups, setReceivingGroups] = useState<UnloadRequestReceivingBranchGroup[]>([])
  const [originBranches, setOriginBranches] = useState<AdminBranch[]>([])
  const [vehicles, setVehicles] = useState<AdminVehicle[]>([])
  const [personnel, setPersonnel] = useState<AdminTransportPersonnel[]>([])
  const [measurementUnits, setMeasurementUnits] = useState<AdminMeasurementUnit[]>([])
  const [packagingTypes, setPackagingTypes] = useState<AdminPackagingType[]>([])
  const [eligibleWastes, setEligibleWastes] = useState<UnloadRequestEligibleWaste[]>([])
  const [isLoadingWastes, setIsLoadingWastes] = useState(false)
  // Error de CARGA de elegibles, aparte de los de validación/422 de `items`:
  // se limpia en cuanto una carga posterior sale bien.
  const [wastesLoadError, setWastesLoadError] = useState<string | null>(null)
  const [catalogsError, setCatalogsError] = useState<string | null>(null)

  // Valores
  const [targetOrganizationId, setTargetOrganizationId] = useState<number | null>(null)
  const [receivingBranchId, setReceivingBranchId] = useState<number | null>(null)
  const [originBranchId, setOriginBranchId] = useState<number | null>(null)
  const [items, setItems] = useState<ItemState[]>([])
  const [vehicleId, setVehicleId] = useState<number | null>(null)
  const [transportPersonnelId, setTransportPersonnelId] = useState<number | null>(null)
  const [assistantPersonnelId, setAssistantPersonnelId] = useState<number | null>(null)
  const [estimatedArrivalAt, setEstimatedArrivalAt] = useState('')
  const [priority, setPriority] = useState<string | null>(null)

  const [removedNotice, setRemovedNotice] = useState<string | null>(null)
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [savingMode, setSavingMode] = useState<SaveMode | null>(null)

  // Lectura de los ítems vigentes desde los efectos de elegibilidad sin
  // volverlos dependencia (la poda no debe dispararse al editar una cantidad).
  const itemsRef = useRef(items)
  itemsRef.current = items

  // Carga del Borrador en edición.
  useEffect(() => {
    if (!isAuthorized || !isEdit) return
    let cancelled = false
    fetchUnloadRequest(unloadRequestId!)
      .then(({ unload_request: detail }) => {
        if (cancelled) return
        setRequestNumber(detail.request_number)
        // Spec 012 (D4): la vista del Generador incluido nunca es editable.
        if (isUnloadRequestGeneratorView(detail)) {
          setNotEditableStatus(detail.unload_request_status?.name ?? 'Solo lectura')
          return
        }
        if (detail.unload_request_status.code !== 'DRAFT') {
          setNotEditableStatus(detail.unload_request_status.name)
          return
        }
        if (isPlatformStaff && detail.carrier_organization_id != null) {
          setOrganizationId(detail.carrier_organization_id)
          setOrganizationLabel(detail.carrier_organization?.legal_name ?? `Organización #${detail.carrier_organization_id}`)
        }
        setTargetOrganizationId(detail.target_organization_id ?? null)
        setReceivingBranchId(detail.receiving_branch_id)
        setOriginBranchId(detail.origin_branch_id)
        setVehicleId(detail.vehicle_id)
        setTransportPersonnelId(detail.transport_personnel_id)
        setAssistantPersonnelId(detail.assistant_personnel_id ?? null)
        setEstimatedArrivalAt(isoToDateTimeLocal(detail.estimated_arrival_at))
        setPriority(detail.priority || null)
        setItems(
          detail.items.map((item) => ({
            wasteId: item.waste_id,
            name: item.waste?.name ?? `Residuo #${item.waste_id}`,
            quantity: String(Number(item.requested_quantity)),
            unit: item.unit_of_measure || null,
            packaging: item.packaging_type,
          }))
        )
      })
      .catch((error) => {
        if (!cancelled) setDetailError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoadingDetail(false)
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, unloadRequestId])

  // Catálogos globales de solo lectura.
  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    Promise.all([
      fetchMeasurementUnits({ perPage: 100, status: 'active' }),
      fetchPackagingTypes({ perPage: 100, status: 'active' }),
    ])
      .then(([unitsResult, packagingResult]) => {
        if (cancelled) return
        setMeasurementUnits(unitsResult.data)
        setPackagingTypes(packagingResult.data)
      })
      .catch((error) => {
        if (!cancelled) setCatalogsError(error instanceof Error ? error.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  // Catálogos que dependen de la organización del Generador.
  useEffect(() => {
    if (!isAuthorized || effectiveOrganizationId == null) return
    let cancelled = false
    Promise.all([
      fetchUnloadRequestCounterparties({ organizationId: isPlatformStaff ? effectiveOrganizationId : undefined }),
      fetchBranches({
        organizationId: isPlatformStaff ? effectiveOrganizationId : undefined,
        perPage: 100,
        status: 'ACTIVE',
      }),
      fetchVehicles({ organizationId: effectiveOrganizationId, perPage: 100, operationalStatus: 'ACTIVE' }),
      fetchTransportPersonnel({ organizationId: effectiveOrganizationId, perPage: 100, isActive: true }),
    ])
      .then(([counterpartiesResult, branchesResult, vehiclesResult, personnelResult]) => {
        if (cancelled) return
        setCounterparties(counterpartiesResult.counterparties)
        // FR-008: solo sedes activas (el filtro del servidor más esta defensa).
        setOriginBranches(branchesResult.data.filter((branch) => branch.status === 'ACTIVE' && branch.is_active !== false))
        setVehicles(vehiclesResult.data)
        setPersonnel(personnelResult.data)
        setCatalogsError(null)
      })
      .catch((error) => {
        if (!cancelled) setCatalogsError(error instanceof Error ? error.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, effectiveOrganizationId, isPlatformStaff])

  // Sedes receptoras del destinatario.
  useEffect(() => {
    if (!isAuthorized || targetOrganizationId == null) {
      setReceivingGroups([])
      return
    }
    let cancelled = false
    fetchUnloadRequestReceivingBranches(targetOrganizationId, {
      organizationId: isPlatformStaff ? (effectiveOrganizationId ?? undefined) : undefined,
    })
      .then((result) => {
        if (cancelled) return
        setReceivingGroups(result.groups)
        const available = new Set(result.groups.flatMap((group) => group.branches.map((branch) => branch.id)))
        setReceivingBranchId((current) => (current != null && available.has(current) ? current : null))
      })
      .catch((error) => {
        if (cancelled) return
        setReceivingGroups([])
        setFieldErrors((current) => ({
          ...current,
          receiving_branch_id: error instanceof ApiValidationError ? (error.firstError('target_organization_id') ?? error.message) : (error instanceof Error ? error.message : 'Error inesperado.'),
        }))
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, targetOrganizationId, isPlatformStaff, effectiveOrganizationId])

  // Residuos elegibles; poda los ítems que dejaron de serlo.
  useEffect(() => {
    if (!isAuthorized || targetOrganizationId == null || originBranchId == null) {
      setEligibleWastes([])
      setWastesLoadError(null)
      return
    }
    let cancelled = false
    setIsLoadingWastes(true)
    fetchUnloadRequestEligibleWastes({
      targetOrganizationId,
      originBranchId,
      receivingBranchId: receivingBranchId ?? undefined,
      organizationId: isPlatformStaff ? (effectiveOrganizationId ?? undefined) : undefined,
    })
      .then((result) => {
        if (cancelled) return
        setEligibleWastes(result.wastes)
        setWastesLoadError(null)
        const eligibleIds = new Set(result.wastes.map((entry) => entry.waste.id))
        const current = itemsRef.current
        const removed = current.filter((item) => !eligibleIds.has(item.wasteId))
        if (removed.length > 0) {
          setItems(current.filter((item) => eligibleIds.has(item.wasteId)))
          setRemovedNotice(
            `Se quitaron residuos que ya no son elegibles: ${removed.map((item) => item.name).join(', ')}.`
          )
        }
      })
      .catch((error) => {
        if (cancelled) return
        setEligibleWastes([])
        setWastesLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoadingWastes(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, targetOrganizationId, originBranchId, receivingBranchId, isPlatformStaff, effectiveOrganizationId])

  function clearFieldError(key: string) {
    setFieldErrors((current) => {
      if (!(key in current)) return current
      const next = { ...current }
      delete next[key]
      return next
    })
  }

  function toggleWaste(entry: UnloadRequestEligibleWaste) {
    setItems((current) =>
      current.some((item) => item.wasteId === entry.waste.id)
        ? current.filter((item) => item.wasteId !== entry.waste.id)
        : [...current, { wasteId: entry.waste.id, name: entry.waste.name, quantity: '', unit: null, packaging: null }]
    )
    clearFieldError('items')
  }

  function updateItem(wasteId: number, patch: Partial<ItemState>) {
    setItems((current) => current.map((item) => (item.wasteId === wasteId ? { ...item, ...patch } : item)))
  }

  function validate(mode: SaveMode): FieldErrors {
    const errors: FieldErrors = {}
    const target = counterparties.find((counterparty) => counterparty.id === targetOrganizationId)
    if (isPlatformStaff && organizationId == null) errors.organization_id = 'Selecciona la organización generadora.'
    if (targetOrganizationId == null) errors.target_organization_id = 'Selecciona el destinatario.'
    else if (target?.cartera_blocked)
      errors.target_organization_id = 'Este destinatario tiene un bloqueo de cartera activo con tu organización.'
    if (receivingBranchId == null) errors.receiving_branch_id = 'Selecciona la sede receptora.'
    if (originBranchId == null) errors.origin_branch_id = 'Selecciona la sede de origen.'
    if (items.length === 0) errors.items = 'Incluye al menos un residuo.'
    items.forEach((item, index) => {
      const quantity = Number(item.quantity)
      if (!item.quantity.trim() || !Number.isFinite(quantity) || quantity <= 0) {
        errors[`items.${index}.requested_quantity`] = 'La cantidad debe ser mayor que cero.'
      }
      if (!item.unit) errors[`items.${index}.unit_of_measure`] = 'Selecciona la unidad.'
    })
    if (estimatedArrivalAt && new Date(estimatedArrivalAt).getTime() < Date.now()) {
      errors.estimated_arrival_at = 'La fecha estimada de llegada no puede estar en el pasado.'
    }
    if (mode === 'submit') {
      if (vehicleId == null) errors.vehicle_id = 'Selecciona el vehículo para enviar la solicitud.'
      if (transportPersonnelId == null) errors.transport_personnel_id = 'Selecciona el conductor para enviar la solicitud.'
    }
    return errors
  }

  function buildPayload(): CreateUnloadRequestPayload {
    return {
      target_organization_id: targetOrganizationId!,
      receiving_branch_id: receivingBranchId!,
      origin_branch_id: originBranchId!,
      vehicle_id: vehicleId,
      transport_personnel_id: transportPersonnelId,
      assistant_personnel_id: assistantPersonnelId,
      // Hora local del input -> UTC (el backend corre en UTC).
      estimated_arrival_at: dateTimeLocalToIso(estimatedArrivalAt),
      ...(priority ? { priority } : {}),
      // Solo el personal de EcoLink indica el transportador (contracts/api.md).
      ...(isPlatformStaff && organizationId != null ? { carrier_organization_id: organizationId } : {}),
      items: items.map((item) => ({
        waste_id: item.wasteId,
        requested_quantity: Number(item.quantity),
        unit_of_measure: item.unit!,
        packaging_type: item.packaging,
      })),
    }
  }

  async function save(mode: SaveMode) {
    setFormError(null)
    const errors = validate(mode)
    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors)
      setFormError('Revisa los campos marcados.')
      return
    }
    setFieldErrors({})
    setSavingMode(mode)
    let id = savedId
    let stage: 'save' | 'submit' = 'save'
    try {
      const payload = buildPayload()
      if (id == null) {
        const { unload_request: created } = await createUnloadRequest(payload)
        id = created.id
        setSavedId(created.id)
      } else {
        await updateUnloadRequest(id, payload)
      }
      if (mode === 'submit') {
        stage = 'submit'
        await submitUnloadRequest(id)
      }
      router.push(`/admin/unload-requests/${id}`)
    } catch (error) {
      if (error instanceof ApiValidationError) {
        const serverErrors: FieldErrors = {}
        for (const [key, messages] of Object.entries(error.errors)) {
          if (messages[0]) serverErrors[key] = messages[0]
        }
        setFieldErrors(serverErrors)
      }
      const message = error instanceof Error ? error.message : 'Error inesperado.'
      setFormError(
        stage === 'submit'
          ? `La solicitud quedó guardada como Borrador, pero no se pudo enviar: ${message}`
          : message
      )
    } finally {
      setSavingMode(null)
    }
  }

  if (!isAuthorized || isLoadingDetail) {
    return <EcoLinkSpinner />
  }

  if (detailError) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {detailError}
      </p>
    )
  }

  if (notEditableStatus) {
    return (
      <Card className="w-full max-w-4xl">
        <CardContent className="flex flex-col gap-3">
          <p className="text-sm" role="alert">
            Solo se puede editar una solicitud en Borrador. {requestNumber ?? 'Esta solicitud'} está en estado «
            {notEditableStatus}».
          </p>
          <div>
            <Button variant="outline" onClick={() => router.push(`/admin/unload-requests/${unloadRequestId}`)}>
              Volver al detalle
            </Button>
          </div>
        </CardContent>
      </Card>
    )
  }

  const hasBlockedCounterparty = counterparties.some((counterparty) => counterparty.cartera_blocked)
  // FR-014a: el auxiliar sale del mismo personal, sin el conductor elegido.
  const assistantOptions = personnel.filter((person) => person.id !== transportPersonnelId)
  const allReceivingBranches = receivingGroups.flatMap((group) => group.branches)
  const itemsByWaste = new Map(items.map((item, index) => [item.wasteId, { item, index }]))
  const isSaving = savingMode !== null

  return (
    <Card className="w-full max-w-5xl">
      <CardHeader>
        <CardTitle className="text-xl">
          {isEdit ? `Editar solicitud de descargue${requestNumber ? ` ${requestNumber}` : ''}` : 'Nueva solicitud de descargue'}
        </CardTitle>
      </CardHeader>
      <CardContent>
        <form
          onSubmit={(event) => {
            event.preventDefault()
            save('draft')
          }}
          className="flex flex-col gap-8"
          noValidate
        >
          {/* ---- Destinatario y sedes ---- */}
          <section className="flex flex-col gap-4" aria-labelledby="unload-section-target">
            <h3 id="unload-section-target" className="border-b border-border pb-2 text-sm font-semibold">
              Destinatario y sedes
            </h3>

            {isPlatformStaff && (
              <div className="flex flex-col gap-1.5">
                <OrganizationSearchSelect
                  label="Organización generadora"
                  required
                  htmlId="unloadRequestOrganizationId"
                  capability="can_generate_waste"
                  selectedId={organizationId}
                  selectedLabel={organizationLabel}
                  onSelect={(result) => {
                    setOrganizationId(result.id)
                    setOrganizationLabel(`${result.legal_name} (${result.tax_id})`)
                    clearFieldError('organization_id')
                  }}
                  onClear={() => {
                    setOrganizationId(null)
                    setOrganizationLabel(null)
                  }}
                />
                <FieldError message={fieldErrors.organization_id} />
              </div>
            )}

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5 sm:col-span-2">
                <Label htmlFor="targetOrganizationId" required>
                  Destinatario
                </Label>
                <Select
                  items={counterparties.map((counterparty) => ({
                    value: String(counterparty.id),
                    label: counterpartyLabel(counterparty),
                  }))}
                  value={targetOrganizationId !== null ? String(targetOrganizationId) : null}
                  onValueChange={(value) => {
                    const next = value !== null ? Number(value) : null
                    if (next === targetOrganizationId) return
                    setTargetOrganizationId(next)
                    setReceivingBranchId(null)
                    clearFieldError('target_organization_id')
                  }}
                >
                  <SelectTrigger
                    id="targetOrganizationId"
                    className="w-full"
                    aria-required="true"
                    aria-invalid={Boolean(fieldErrors.target_organization_id)}
                  >
                    <SelectValue placeholder="Selecciona el Gestor o Subgestor" />
                  </SelectTrigger>
                  <SelectContent>
                    {counterparties.map((counterparty) => (
                      <SelectItem
                        key={counterparty.id}
                        value={String(counterparty.id)}
                        disabled={counterparty.cartera_blocked}
                      >
                        {counterpartyLabel(counterparty)}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {hasBlockedCounterparty && (
                  <p className="text-xs text-muted-foreground">
                    Los destinatarios deshabilitados tienen un bloqueo de cartera activo con tu organización: no se les
                    pueden crear ni enviar solicitudes hasta que se levante.
                  </p>
                )}
                {effectiveOrganizationId != null && counterparties.length === 0 && !catalogsError && (
                  <p className="text-xs text-muted-foreground">
                    No hay Gestores ni Subgestores con vínculo activo con tu organización.
                  </p>
                )}
                <FieldError message={fieldErrors.target_organization_id} />
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="receivingBranchId" required>
                  Sede receptora
                </Label>
                <Select
                  items={allReceivingBranches.map((branch) => ({ value: String(branch.id), label: receivingBranchLabel(branch) }))}
                  value={receivingBranchId !== null ? String(receivingBranchId) : null}
                  onValueChange={(value) => {
                    setReceivingBranchId(value !== null ? Number(value) : null)
                    clearFieldError('receiving_branch_id')
                  }}
                >
                  <SelectTrigger
                    id="receivingBranchId"
                    className="w-full"
                    aria-required="true"
                    aria-invalid={Boolean(fieldErrors.receiving_branch_id)}
                    disabled={targetOrganizationId == null}
                  >
                    <SelectValue
                      placeholder={targetOrganizationId == null ? 'Primero selecciona el destinatario' : 'Selecciona la sede receptora'}
                    />
                  </SelectTrigger>
                  <SelectContent>
                    {receivingGroups.map((group) => (
                      <SelectGroup key={group.organization.id}>
                        <SelectLabel>{group.organization.legal_name}</SelectLabel>
                        {group.branches.map((branch) => (
                          <SelectItem key={branch.id} value={String(branch.id)}>
                            {receivingBranchLabel(branch)}
                          </SelectItem>
                        ))}
                      </SelectGroup>
                    ))}
                  </SelectContent>
                </Select>
                <FieldError message={fieldErrors.receiving_branch_id} />
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="originBranchId" required>
                  Sede de origen
                </Label>
                <Select
                  items={originBranches.map((branch) => ({ value: String(branch.id), label: branch.name }))}
                  value={originBranchId !== null ? String(originBranchId) : null}
                  onValueChange={(value) => {
                    setOriginBranchId(value !== null ? Number(value) : null)
                    clearFieldError('origin_branch_id')
                  }}
                >
                  <SelectTrigger
                    id="originBranchId"
                    className="w-full"
                    aria-required="true"
                    aria-invalid={Boolean(fieldErrors.origin_branch_id)}
                  >
                    <SelectValue placeholder="Selecciona la sede de origen" />
                  </SelectTrigger>
                  <SelectContent>
                    {originBranches.map((branch) => (
                      <SelectItem key={branch.id} value={String(branch.id)}>
                        {branch.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <FieldError message={fieldErrors.origin_branch_id} />
              </div>
            </div>
          </section>

          {/* ---- Residuos ---- */}
          <section className="flex flex-col gap-3" aria-labelledby="unload-section-wastes">
            <h3 id="unload-section-wastes" className="border-b border-border pb-2 text-sm font-semibold">
              Residuos
            </h3>
            <Label required>Residuos a descargar</Label>
            {removedNotice && (
              <div
                className="flex items-start justify-between gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
                role="status"
              >
                <span>{removedNotice}</span>
                <Button type="button" variant="ghost" size="sm" className="h-auto p-0" onClick={() => setRemovedNotice(null)}>
                  Cerrar
                </Button>
              </div>
            )}
            {targetOrganizationId == null || originBranchId == null ? (
              <p className="text-sm text-muted-foreground">
                Selecciona el destinatario y la sede de origen para ver los residuos que puedes descargar.
              </p>
            ) : isLoadingWastes ? (
              <EcoLinkSpinner label="Cargando residuos elegibles…" />
            ) : eligibleWastes.length === 0 ? (
              <p className="text-sm text-muted-foreground">
                No hay residuos aprobados para este destinatario desde la sede de origen seleccionada.
              </p>
            ) : (
              <div className="overflow-x-auto rounded-xl ring-1 ring-foreground/10">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead className="w-10" />
                      <TableHead>Residuo</TableHead>
                      <TableHead>Tratamiento</TableHead>
                      <TableHead>Cantidad</TableHead>
                      <TableHead>Unidad</TableHead>
                      <TableHead>Embalaje</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {eligibleWastes.map((entry) => {
                      const selected = itemsByWaste.get(entry.waste.id)
                      const name = entry.waste.name
                      const quantityError = selected ? fieldErrors[`items.${selected.index}.requested_quantity`] : undefined
                      const unitError = selected ? fieldErrors[`items.${selected.index}.unit_of_measure`] : undefined
                      const wasteError = selected ? fieldErrors[`items.${selected.index}.waste_id`] : undefined
                      return (
                        <TableRow key={entry.waste.id}>
                          <TableCell className="align-top">
                            <Checkbox
                              checked={Boolean(selected)}
                              onCheckedChange={() => toggleWaste(entry)}
                              aria-label={`Incluir ${name}`}
                            />
                          </TableCell>
                          <TableCell className="align-top">
                            <div className="font-medium">{name}</div>
                            <div className="text-xs text-muted-foreground">{entry.waste.code ?? '—'}</div>
                            <FieldError message={wasteError} />
                          </TableCell>
                          <TableCell className="align-top text-muted-foreground">
                            {entry.treatments.length > 0 ? entry.treatments.join(', ') : '—'}
                          </TableCell>
                          <TableCell className="align-top">
                            <Input
                              type="number"
                              min={0}
                              step="any"
                              className="w-28"
                              disabled={!selected}
                              value={selected?.item.quantity ?? ''}
                              onChange={(event) => updateItem(entry.waste.id, { quantity: event.target.value })}
                              aria-label={`Cantidad de ${name}`}
                              aria-invalid={Boolean(quantityError)}
                            />
                            <FieldError message={quantityError} />
                          </TableCell>
                          <TableCell className="align-top">
                            <Select
                              items={measurementUnits.map((unit) => ({ value: unit.code, label: unit.code }))}
                              value={selected?.item.unit ?? null}
                              onValueChange={(value) => updateItem(entry.waste.id, { unit: (value as string | null) ?? null })}
                            >
                              <SelectTrigger
                                className="w-24"
                                aria-label={`Unidad de ${name}`}
                                aria-invalid={Boolean(unitError)}
                                disabled={!selected}
                              >
                                <SelectValue placeholder="—" />
                              </SelectTrigger>
                              <SelectContent>
                                {measurementUnits.map((unit) => (
                                  <SelectItem key={unit.id} value={unit.code}>
                                    {unit.code}
                                  </SelectItem>
                                ))}
                              </SelectContent>
                            </Select>
                            <FieldError message={unitError} />
                          </TableCell>
                          <TableCell className="align-top">
                            <Select
                              items={packagingTypes.map((packaging) => ({ value: packaging.name, label: packaging.name }))}
                              value={selected?.item.packaging ?? null}
                              onValueChange={(value) => updateItem(entry.waste.id, { packaging: (value as string | null) ?? null })}
                            >
                              <SelectTrigger className="w-36" aria-label={`Embalaje de ${name}`} disabled={!selected}>
                                <SelectValue placeholder="Sin especificar" />
                              </SelectTrigger>
                              <SelectContent>
                                {packagingTypes.map((packaging) => (
                                  <SelectItem key={packaging.id} value={packaging.name}>
                                    {packaging.name}
                                  </SelectItem>
                                ))}
                              </SelectContent>
                            </Select>
                          </TableCell>
                        </TableRow>
                      )
                    })}
                  </TableBody>
                </Table>
              </div>
            )}
            <FieldError message={wastesLoadError ?? undefined} />
            <FieldError message={fieldErrors.items} />
          </section>

          {/* ---- Transporte ---- */}
          <section className="flex flex-col gap-4" aria-labelledby="unload-section-transport">
            <h3 id="unload-section-transport" className="border-b border-border pb-2 text-sm font-semibold">
              Transporte
            </h3>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="vehicleId">Vehículo</Label>
                <Select
                  items={vehicles.map((vehicle) => ({ value: String(vehicle.id), label: vehicle.plate_number }))}
                  value={vehicleId !== null ? String(vehicleId) : null}
                  onValueChange={(value) => {
                    setVehicleId(value !== null ? Number(value) : null)
                    clearFieldError('vehicle_id')
                  }}
                >
                  <SelectTrigger id="vehicleId" className="w-full" aria-invalid={Boolean(fieldErrors.vehicle_id)}>
                    <SelectValue placeholder="Selecciona un vehículo" />
                  </SelectTrigger>
                  <SelectContent>
                    {vehicles.map((vehicle) => (
                      <SelectItem key={vehicle.id} value={String(vehicle.id)}>
                        {vehicle.plate_number}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <p className="text-xs text-muted-foreground">Obligatorio para enviar la solicitud.</p>
                {effectiveOrganizationId != null && vehicles.length === 0 && !catalogsError && (
                  <p className="text-xs text-muted-foreground">Tu organización no tiene vehículos activos registrados.</p>
                )}
                <FieldError message={fieldErrors.vehicle_id} />
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="transportPersonnelId">Conductor</Label>
                <Select
                  items={personnel.map((driver) => ({
                    value: String(driver.id),
                    label: `${driver.person?.full_name ?? `Conductor #${driver.id}`}${driver.license_number ? ` · ${driver.license_number}` : ''}`,
                  }))}
                  value={transportPersonnelId !== null ? String(transportPersonnelId) : null}
                  onValueChange={(value) => {
                    const next = value !== null ? Number(value) : null
                    setTransportPersonnelId(next)
                    // FR-014a: el auxiliar no puede ser el conductor.
                    if (next !== null && next === assistantPersonnelId) setAssistantPersonnelId(null)
                    clearFieldError('transport_personnel_id')
                  }}
                >
                  <SelectTrigger
                    id="transportPersonnelId"
                    className="w-full"
                    aria-invalid={Boolean(fieldErrors.transport_personnel_id)}
                  >
                    <SelectValue placeholder="Selecciona un conductor" />
                  </SelectTrigger>
                  <SelectContent>
                    {personnel.map((driver) => (
                      <SelectItem key={driver.id} value={String(driver.id)}>
                        {driver.person?.full_name ?? `Conductor #${driver.id}`}
                        {driver.license_number ? ` · ${driver.license_number}` : ''}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <p className="text-xs text-muted-foreground">Obligatorio para enviar la solicitud.</p>
                {effectiveOrganizationId != null && personnel.length === 0 && !catalogsError && (
                  <p className="text-xs text-muted-foreground">Tu organización no tiene conductores activos registrados.</p>
                )}
                <FieldError message={fieldErrors.transport_personnel_id} />
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="assistantPersonnelId">Auxiliar</Label>
                <Select
                  items={assistantOptions.map((person) => ({
                    value: String(person.id),
                    label: personnelLabel(person),
                  }))}
                  value={assistantPersonnelId !== null ? String(assistantPersonnelId) : null}
                  onValueChange={(value) => {
                    setAssistantPersonnelId(value !== null ? Number(value) : null)
                    clearFieldError('assistant_personnel_id')
                  }}
                >
                  <SelectTrigger
                    id="assistantPersonnelId"
                    className="w-full"
                    aria-invalid={Boolean(fieldErrors.assistant_personnel_id)}
                  >
                    <SelectValue placeholder="Sin auxiliar" />
                  </SelectTrigger>
                  <SelectContent>
                    {assistantOptions.map((person) => (
                      <SelectItem key={person.id} value={String(person.id)}>
                        {personnelLabel(person)}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {assistantPersonnelId !== null && (
                  <Button
                    type="button"
                    variant="link"
                    size="sm"
                    className="h-auto self-start p-0"
                    onClick={() => setAssistantPersonnelId(null)}
                  >
                    Quitar auxiliar
                  </Button>
                )}
                <FieldError message={fieldErrors.assistant_personnel_id} />
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="estimatedArrivalAt">Fecha estimada de llegada</Label>
                <Input
                  id="estimatedArrivalAt"
                  type="datetime-local"
                  value={estimatedArrivalAt}
                  onChange={(event) => {
                    setEstimatedArrivalAt(event.target.value)
                    clearFieldError('estimated_arrival_at')
                  }}
                  aria-invalid={Boolean(fieldErrors.estimated_arrival_at)}
                />
                <FieldError message={fieldErrors.estimated_arrival_at} />
              </div>

              <div className="flex flex-col gap-1.5">
                <Label htmlFor="priority">Prioridad</Label>
                <Select
                  items={PRIORITY_OPTIONS}
                  value={priority}
                  onValueChange={(value) => setPriority((value as string | null) ?? null)}
                >
                  <SelectTrigger id="priority" className="w-full">
                    <SelectValue placeholder="Sin especificar" />
                  </SelectTrigger>
                  <SelectContent>
                    {PRIORITY_OPTIONS.map((option) => (
                      <SelectItem key={option.value} value={option.value}>
                        {option.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </div>
          </section>

          {catalogsError && (
            <p className="text-sm text-destructive" role="alert">
              No se pudieron cargar los datos del formulario: {catalogsError}
            </p>
          )}

          {formError && (
            <p className="text-sm text-destructive" role="alert" aria-live="polite">
              {formError}
            </p>
          )}

          <div className="flex flex-wrap justify-end gap-2">
            <Button
              type="button"
              variant="outline"
              onClick={() => router.push(savedId != null ? `/admin/unload-requests/${savedId}` : '/admin/unload-requests')}
            >
              Cancelar
            </Button>
            <Button type="submit" variant="outline" disabled={isSaving}>
              {savingMode === 'draft' ? 'Guardando…' : 'Guardar borrador'}
            </Button>
            <Button type="button" disabled={isSaving} onClick={() => save('submit')}>
              {savingMode === 'submit' ? 'Enviando…' : 'Enviar solicitud'}
            </Button>
          </div>
        </form>
      </CardContent>
    </Card>
  )
}
