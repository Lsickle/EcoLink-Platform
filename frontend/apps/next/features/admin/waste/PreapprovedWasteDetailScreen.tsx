'use client'

import { useEffect, useState } from 'react'
import { ClipboardCheck } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  ApiValidationError,
  activatePreapprovedWaste,
  deactivatePreapprovedWaste,
  deleteFile,
  downloadFile,
  fetchBranchTreatments,
  fetchGenerationFrequencies,
  fetchHazardCharacteristics,
  fetchMeasurementUnits,
  fetchPhysicalStates,
  fetchPreapprovedWaste,
  fetchUnCodes,
  fetchWasteCategories,
  fetchWasteStreams,
  updatePreapprovedWaste,
  uploadFile,
  type AdminBranchTreatment,
  type AdminGenerationFrequency,
  type AdminHazardCharacteristic,
  type AdminMeasurementUnit,
  type AdminPhysicalState,
  type AdminPreapprovedWasteDetail,
  type AdminUnCode,
  type AdminWasteCategory,
  type AdminWasteStream,
  type SdsFileSummary,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { HAZARD_RISK_LEVEL_CLASSES, HAZARD_RISK_LEVEL_LABELS, hazardRiskLevel } from 'app/features/admin/hazardRiskLevel'
import { MultiChipPicker } from './MultiChipPicker'
import { HazardRiskLevelInfo } from '../HazardRiskLevelInfo'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { PreapprovedSdsField } from './PreapprovedSdsField'

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-1.5">
      <span className="text-sm font-medium">{label}</span>
      <div className="text-sm text-muted-foreground">{children}</div>
    </div>
  )
}

// Detalle + edición de un "Residuo Preaprobado" (`wastes.waste_type_id=
// PREAPPROVED`, RN-191, ver docblock completo de `PreapprovedWasteController`).
// Gateado por `preapproved_wastes.read` -- el guardado/toggle exige
// `preapproved_wastes.manage` en el backend (`PreapprovedWastePolicy::
// update()`), la UI no repite el gate a nivel de pantalla completa (mismo
// criterio que OrganizationalAreaDetailScreen.tsx/BranchTypeDetailScreen.tsx),
// pero SÍ oculta el botón de guardar/Activar-Desactivar si el actor no tiene
// el permiso `.manage` (defensa en profundidad visual, el backend igual
// rechaza con 403).
//
// Edición inline sin modo separado, un único "Guardar cambios" que manda
// TODO en un solo `updatePreapprovedWaste()` (identificación + clasificación
// + `approval.*` anidado) -- a diferencia de WasteDetailScreen.tsx (que usa
// endpoints `sync*` separados para las 3 pivotes), aquí el backend acepta
// `waste_stream_ids`/`un_code_ids`/`approval` en el MISMO payload de
// `update()` (ver docblock de `PreapprovedWasteController::update()`).
// Tras guardar/activar/desactivar, se REFRESCA con `fetchPreapprovedWaste()`
// (show(), SIEMPRE completo) en vez de intentar mezclar la respuesta parcial
// de `update()`/`activate()`/`deactivate()` -- evita el GAP de contrato
// documentado en api.ts (esas 3 respuestas no traen todas las relaciones).
//
// Decisión del usuario 2026-11-03: misma forma que la creación
// (CreatePreapprovedWasteForm.tsx, alineada con el asistente de declaración)
// -- sin peso promedio, sin las 4 casillas del residuo y sin términos
// comerciales (de `approval` solo viaja `branch_treatment_id`); con
// "Características de Peligrosidad" editables (`hazard_characteristic_ids`,
// conjunto completo en cada guardado).
export function PreapprovedWasteDetailScreen({ preapprovedWasteId }: { preapprovedWasteId: number | string }) {
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('preapproved_wastes.read')
  const canManage = Boolean(user?.permissions?.includes('preapproved_wastes.manage'))

  const [waste, setWaste] = useState<AdminPreapprovedWasteDetail | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [name, setName] = useState('')
  const [code, setCode] = useState('')
  const [description, setDescription] = useState('')
  const [wasteCategoryId, setWasteCategoryId] = useState<number | null>(null)
  const [physicalStateId, setPhysicalStateId] = useState<number | null>(null)
  const [measurementUnitId, setMeasurementUnitId] = useState<number | null>(null)
  const [generationFrequencyId, setGenerationFrequencyId] = useState<number | null>(null)

  const [streamYIds, setStreamYIds] = useState<number[]>([])
  const [streamAIds, setStreamAIds] = useState<number[]>([])
  const [unCodeIds, setUnCodeIds] = useState<number[]>([])
  const [hazardCharacteristicIds, setHazardCharacteristicIds] = useState<number[]>([])

  const [branchTreatmentId, setBranchTreatmentId] = useState<number | null>(null)

  const [wasteCategories, setWasteCategories] = useState<AdminWasteCategory[]>([])
  const [physicalStates, setPhysicalStates] = useState<AdminPhysicalState[]>([])
  const [measurementUnits, setMeasurementUnits] = useState<AdminMeasurementUnit[]>([])
  const [generationFrequencies, setGenerationFrequencies] = useState<AdminGenerationFrequency[]>([])
  const [wasteStreamsY, setWasteStreamsY] = useState<AdminWasteStream[]>([])
  const [wasteStreamsA, setWasteStreamsA] = useState<AdminWasteStream[]>([])
  const [unCodes, setUnCodes] = useState<AdminUnCode[]>([])
  const [hazardCharacteristics, setHazardCharacteristics] = useState<AdminHazardCharacteristic[]>([])
  const [branchTreatments, setBranchTreatments] = useState<AdminBranchTreatment[]>([])

  const [saveError, setSaveError] = useState<string | null>(null)
  const [saveMessage, setSaveMessage] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  const [isTogglingActive, setIsTogglingActive] = useState(false)
  const [toggleError, setToggleError] = useState<string | null>(null)

  // Spec 004, T035/T036 (FR-016b): ficha de seguridad opcional. Subir,
  // reemplazar y quitar son acciones inmediatas (no esperan "Guardar
  // cambios"); el backend desactiva la anterior al reemplazar.
  const [sdsFile, setSdsFile] = useState<SdsFileSummary | null>(null)
  const [isSdsBusy, setIsSdsBusy] = useState(false)
  const [sdsError, setSdsError] = useState<string | null>(null)

  function applyLoaded(loaded: AdminPreapprovedWasteDetail) {
    setWaste(loaded)
    setSdsFile(loaded.sds_file ?? null)
    setName(loaded.name)
    setCode(loaded.code ?? '')
    setDescription(loaded.description ?? '')
    setWasteCategoryId(loaded.waste_category_id)
    setPhysicalStateId(loaded.physical_state_id)
    setMeasurementUnitId(loaded.measurement_unit_id)
    setGenerationFrequencyId(loaded.generation_frequency_id)
    setStreamYIds(loaded.waste_stream_assignments.filter((a) => a.waste_stream.tipo === 'Y').map((a) => a.waste_stream_id))
    setStreamAIds(loaded.waste_stream_assignments.filter((a) => a.waste_stream.tipo === 'A').map((a) => a.waste_stream_id))
    setUnCodeIds(loaded.waste_un_codes.map((a) => a.un_code_id))
    setHazardCharacteristicIds((loaded.waste_hazard_characteristics ?? []).map((a) => a.hazard_characteristic_id))

    const approval = loaded.treatment_approvals[0] ?? null
    setBranchTreatmentId(approval?.branch_treatment_id ?? null)
  }

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    fetchPreapprovedWaste(preapprovedWasteId)
      .then((result) => {
        if (cancelled) return
        applyLoaded(result.waste)
        setLoadError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, preapprovedWasteId])

  // Catálogos de solo lectura -- mismo Promise.all que CreatePreapprovedWasteForm.tsx.
  useEffect(() => {
    if (!isAuthorized) return
    Promise.all([
      fetchWasteCategories({ perPage: 100, status: 'active' }).then((result) => setWasteCategories(result.data)),
      fetchPhysicalStates({ perPage: 100, status: 'active' }).then((result) => setPhysicalStates(result.data)),
      fetchMeasurementUnits({ perPage: 100, status: 'active' }).then((result) => setMeasurementUnits(result.data)),
      fetchGenerationFrequencies({ perPage: 100, status: 'active' }).then((result) => setGenerationFrequencies(result.data)),
      fetchWasteStreams({ perPage: 200, status: 'active', tipo: 'Y' }).then((result) => setWasteStreamsY(result.data)),
      fetchWasteStreams({ perPage: 200, status: 'active', tipo: 'A' }).then((result) => setWasteStreamsA(result.data)),
      fetchUnCodes({ perPage: 200, status: 'active' }).then((result) => setUnCodes(result.data)),
      fetchHazardCharacteristics({ perPage: 100, status: 'active' }).then((result) => setHazardCharacteristics(result.data)),
    ]).catch(() => {})
  }, [isAuthorized])

  // Tratamientos de sede -- SIEMPRE scoped a la organización DUEÑA del
  // residuo (`waste.organization_id`, inmutable tras crear -- RN-191).
  useEffect(() => {
    if (!isAuthorized || !waste) return
    let cancelled = false
    fetchBranchTreatments({ organizationId: waste.organization_id, operationalStatus: 'ACTIVE', perPage: 100 })
      .then((result) => {
        if (cancelled) return
        setBranchTreatments(result.data)
      })
      .catch(() => {
        if (cancelled) return
        setBranchTreatments([])
      })
    return () => {
      cancelled = true
    }
    // Solo `organization_id` debe disparar el refetch (inmutable tras crear)
    // -- referenciar `waste` completo re-consultaría en cada guardado.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, waste?.organization_id])

  async function handleSave(event: React.FormEvent) {
    event.preventDefault()
    if (!waste) return
    setSaveError(null)
    setSaveMessage(null)
    setIsSaving(true)
    try {
      await updatePreapprovedWaste(waste.id, {
        name,
        code: code || undefined,
        description: description || undefined,
        waste_category_id: wasteCategoryId ?? undefined,
        physical_state_id: physicalStateId ?? undefined,
        measurement_unit_id: measurementUnitId ?? undefined,
        generation_frequency_id: generationFrequencyId ?? undefined,
        waste_stream_ids: [...streamYIds, ...streamAIds],
        un_code_ids: unCodeIds,
        hazard_characteristic_ids: hazardCharacteristicIds,
        approval: {
          branch_treatment_id: branchTreatmentId ?? undefined,
        },
      })
      const refreshed = await fetchPreapprovedWaste(waste.id)
      applyLoaded(refreshed.waste)
      setSaveMessage('Cambios guardados.')
    } catch (error) {
      setSaveError(errorMessage(error, 'name'))
    } finally {
      setIsSaving(false)
    }
  }

  async function handleToggleActive() {
    if (!waste) return
    setToggleError(null)
    setIsTogglingActive(true)
    try {
      if (waste.is_active) {
        await deactivatePreapprovedWaste(waste.id)
      } else {
        await activatePreapprovedWaste(waste.id)
      }
      const refreshed = await fetchPreapprovedWaste(waste.id)
      applyLoaded(refreshed.waste)
    } catch (error) {
      setToggleError(errorMessage(error, 'waste'))
    } finally {
      setIsTogglingActive(false)
    }
  }

  async function handleUploadSds(file: File) {
    if (!waste) return
    setSdsError(null)
    setIsSdsBusy(true)
    try {
      const { file: uploaded } = await uploadFile({ file, entityType: 'WASTE', entityId: waste.id, fileCategory: 'SDS' })
      setSdsFile({ id: uploaded.id, original_filename: uploaded.original_filename, uploaded_at: uploaded.uploaded_at })
    } catch (error) {
      setSdsError(errorMessage(error, 'file'))
    } finally {
      setIsSdsBusy(false)
    }
  }

  async function handleRemoveSds() {
    if (!sdsFile) return
    setSdsError(null)
    setIsSdsBusy(true)
    try {
      await deleteFile(sdsFile.id)
      setSdsFile(null)
    } catch (error) {
      setSdsError(errorMessage(error, 'file'))
    } finally {
      setIsSdsBusy(false)
    }
  }

  async function handleDownloadSds() {
    if (!sdsFile) return
    setSdsError(null)
    try {
      await downloadFile(sdsFile.id, sdsFile.original_filename)
    } catch (error) {
      setSdsError(errorMessage(error, 'file'))
    }
  }

  if (!isAuthorized || isLoading) {
    return (
      <EcoLinkSpinner />
    )
  }

  if (loadError || !waste) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError ?? 'No se encontró el residuo preaprobado.'}
      </p>
    )
  }

  const streamYItems = wasteStreamsY.map((s) => ({ id: s.id, label: s.code, sublabel: s.name }))
  const streamAItems = wasteStreamsA.map((s) => ({ id: s.id, label: s.code, sublabel: s.name }))
  const unCodeItems = unCodes.map((c) => ({ id: c.id, label: c.code, sublabel: c.name }))

  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex items-start gap-3">
            <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted">
              <ClipboardCheck className="size-5 text-muted-foreground" aria-hidden="true" />
            </div>
            <div>
              <div className="flex flex-wrap items-center gap-2">
                <CardTitle className="text-xl">{waste.name}</CardTitle>
              </div>
              <p className="text-sm text-muted-foreground">
                {waste.code ?? '—'} · {waste.organization.legal_name}
              </p>
            </div>
          </div>
          <div className="flex items-center gap-2">
            <Badge variant={waste.is_active ? 'default' : 'secondary'}>
              {waste.is_active ? 'Activo' : 'Inactivo'}
            </Badge>
            {canManage && (
              <Button variant="outline" size="sm" disabled={isTogglingActive} onClick={handleToggleActive}>
                {waste.is_active ? 'Inactivar' : 'Activar'}
              </Button>
            )}
          </div>
        </CardHeader>
        {toggleError && (
          <CardContent>
            <p className="text-sm text-destructive" role="alert">
              {toggleError}
            </p>
          </CardContent>
        )}
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <form onSubmit={handleSave} className="flex flex-col gap-6">
            <div className="flex flex-col gap-4">
              <h3 className="text-sm font-semibold">Identificación</h3>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="editName" required>Nombre</Label>
                  <Input id="editName" aria-required="true" disabled={!canManage} value={name} onChange={(event) => setName(event.target.value)} />
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="editCode">
                    Código
                  </Label>
                  <Input id="editCode" disabled={!canManage} value={code} onChange={(event) => setCode(event.target.value)} />
                </div>
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="editDescription">
                  Descripción
                </Label>
                <textarea
                  id="editDescription"
                  disabled={!canManage}
                  className="min-h-16 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
                  value={description}
                  onChange={(event) => setDescription(event.target.value)}
                />
              </div>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="editWasteCategoryId">
                    Categoría de Residuo
                  </Label>
                  <Select
                    items={wasteCategories.map((c) => ({ value: String(c.id), label: c.name }))}
                    value={wasteCategoryId !== null ? String(wasteCategoryId) : null}
                    disabled={!canManage}
                    onValueChange={(value) => setWasteCategoryId(value !== null ? Number(value) : null)}
                  >
                    <SelectTrigger id="editWasteCategoryId">
                      <SelectValue placeholder="Selecciona una categoría" />
                    </SelectTrigger>
                    <SelectContent>
                      {wasteCategories.map((category) => (
                        <SelectItem key={category.id} value={String(category.id)}>
                          {category.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="editPhysicalStateId">
                    Estado Físico
                  </Label>
                  <Select
                    items={physicalStates.map((p) => ({ value: String(p.id), label: p.name }))}
                    value={physicalStateId !== null ? String(physicalStateId) : null}
                    disabled={!canManage}
                    onValueChange={(value) => setPhysicalStateId(value !== null ? Number(value) : null)}
                  >
                    <SelectTrigger id="editPhysicalStateId">
                      <SelectValue placeholder="Selecciona un estado" />
                    </SelectTrigger>
                    <SelectContent>
                      {physicalStates.map((physicalState) => (
                        <SelectItem key={physicalState.id} value={String(physicalState.id)}>
                          {physicalState.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
              </div>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="editMeasurementUnitId">Unidad de Medida</Label>
                  <Select
                    items={measurementUnits.map((u) => ({ value: String(u.id), label: u.name }))}
                    value={measurementUnitId !== null ? String(measurementUnitId) : null}
                    disabled={!canManage}
                    onValueChange={(value) => setMeasurementUnitId(value !== null ? Number(value) : null)}
                  >
                    <SelectTrigger id="editMeasurementUnitId">
                      <SelectValue placeholder="Selecciona una unidad" />
                    </SelectTrigger>
                    <SelectContent>
                      {measurementUnits.map((unit) => (
                        <SelectItem key={unit.id} value={String(unit.id)}>
                          {unit.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="editGenerationFrequencyId">
                    Frecuencia de Generación
                  </Label>
                  <Select
                    items={generationFrequencies.map((f) => ({ value: String(f.id), label: f.name }))}
                    value={generationFrequencyId !== null ? String(generationFrequencyId) : null}
                    disabled={!canManage}
                    onValueChange={(value) => setGenerationFrequencyId(value !== null ? Number(value) : null)}
                  >
                    <SelectTrigger id="editGenerationFrequencyId">
                      <SelectValue placeholder="Selecciona una frecuencia" />
                    </SelectTrigger>
                    <SelectContent>
                      {generationFrequencies.map((frequency) => (
                        <SelectItem key={frequency.id} value={String(frequency.id)}>
                          {frequency.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
              </div>
            </div>

            <div className="flex flex-col gap-4 border-t border-border pt-4">
              <h3 className="text-sm font-semibold">Clasificación</h3>
              <MultiChipPicker
                label="Corrientes Y"
                addLabel="+ Agregar Y"
                items={streamYItems}
                selectedIds={streamYIds}
                onChange={canManage ? setStreamYIds : () => {}}
              />
              <MultiChipPicker
                label="Corrientes A"
                addLabel="+ Agregar A"
                items={streamAItems}
                selectedIds={streamAIds}
                onChange={canManage ? setStreamAIds : () => {}}
              />
              <MultiChipPicker
                label="Códigos UN"
                addLabel="+ Agregar UN"
                items={unCodeItems}
                selectedIds={unCodeIds}
                onChange={canManage ? setUnCodeIds : () => {}}
              />

              {/* Características de Peligrosidad -- misma presentación que
                  CreatePreapprovedWasteForm.tsx / WasteWizard.tsx. Opcionales. */}
              <div className="flex flex-col gap-3">
                <span className="flex items-center gap-1.5 text-sm font-semibold text-foreground">
                  Características de Peligrosidad
                  <HazardRiskLevelInfo />
                </span>
                <div className="flex flex-col gap-2">
                  {hazardCharacteristics.map((characteristic) => {
                    const checked = hazardCharacteristicIds.includes(characteristic.id)
                    const level = hazardRiskLevel(characteristic.risk_level)
                    return (
                      <label key={characteristic.id} className="flex items-center justify-between gap-2 rounded-lg border border-border p-2">
                        <span className="flex items-center gap-2 text-sm">
                          <Checkbox
                            checked={checked}
                            disabled={!canManage}
                            onCheckedChange={(next) => {
                              setHazardCharacteristicIds((current) =>
                                next === true ? [...current, characteristic.id] : current.filter((id) => id !== characteristic.id)
                              )
                            }}
                          />
                          {characteristic.name}
                        </span>
                        <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${HAZARD_RISK_LEVEL_CLASSES[level]}`}>
                          {HAZARD_RISK_LEVEL_LABELS[level]}
                        </span>
                      </label>
                    )
                  })}
                </div>
              </div>
            </div>

            <div className="flex flex-col gap-4 border-t border-border pt-4">
              <h3 className="text-sm font-semibold">Tratamiento de Sede</h3>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="editBranchTreatmentId" required>Tratamiento de Sede</Label>
                <Select
                  items={branchTreatments.map((bt) => ({
                    value: String(bt.id),
                    label: bt.operational_name ?? bt.internal_code ?? `Tratamiento de sede #${bt.id}`,
                  }))}
                  value={branchTreatmentId !== null ? String(branchTreatmentId) : null}
                  disabled={!canManage}
                  onValueChange={(value) => setBranchTreatmentId(value !== null ? Number(value) : null)}
                >
                  <SelectTrigger id="editBranchTreatmentId" aria-required="true">
                    <SelectValue placeholder="Selecciona un tratamiento de sede" />
                  </SelectTrigger>
                  <SelectContent>
                    {branchTreatments.map((bt) => (
                      <SelectItem key={bt.id} value={String(bt.id)}>
                        {bt.operational_name ?? bt.internal_code ?? `Tratamiento de sede #${bt.id}`}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </div>

            <div className="flex flex-col gap-4 border-t border-border pt-4">
              <PreapprovedSdsField
                fileName={sdsFile?.original_filename ?? null}
                canManage={canManage}
                isBusy={isSdsBusy}
                helpText={
                  canManage
                    ? 'Formato PDF · Máx. 10 MB. Los cambios en la ficha se guardan al instante. Los residuos que se declaren desde este preaprobado reciben una copia; los ya declarados conservan la suya.'
                    : undefined
                }
                error={sdsError}
                onSelectFile={handleUploadSds}
                onRemove={handleRemoveSds}
                onDownload={sdsFile ? handleDownloadSds : undefined}
              />
            </div>

            <div className="grid grid-cols-1 gap-4 border-t border-border pt-4 sm:grid-cols-2">
              <InfoField label="Fecha de Creación">{formatDate(waste.created_at)}</InfoField>
              <InfoField label="Última Actualización">{formatDate(waste.updated_at)}</InfoField>
            </div>

            {saveError && (
              <p className="text-sm text-destructive" role="alert">
                {saveError}
              </p>
            )}
            {saveMessage && (
              <p className="text-sm text-muted-foreground" role="status">
                {saveMessage}
              </p>
            )}

            {canManage && (
              <div className="flex justify-end">
                <Button type="submit" disabled={isSaving}>
                  {isSaving ? 'Guardando…' : 'Guardar cambios'}
                </Button>
              </div>
            )}
          </form>
        </CardContent>
      </Card>
    </div>
  )
}
