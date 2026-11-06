'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  ApiValidationError,
  createPreapprovedWaste,
  fetchBranchTreatments,
  fetchGenerationFrequencies,
  fetchHazardCharacteristics,
  fetchMeasurementUnits,
  fetchPhysicalStates,
  fetchUnCodes,
  fetchWasteCategories,
  fetchWasteStreams,
  uploadFile,
  type AdminBranchTreatment,
  type AdminGenerationFrequency,
  type AdminHazardCharacteristic,
  type AdminMeasurementUnit,
  type AdminPhysicalState,
  type AdminUnCode,
  type AdminWasteCategory,
  type AdminWasteStream,
} from 'app/features/admin/api'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { HAZARD_RISK_LEVEL_CLASSES, HAZARD_RISK_LEVEL_LABELS, hazardRiskLevel } from 'app/features/admin/hazardRiskLevel'
import { MultiChipPicker } from './MultiChipPicker'
import { HazardRiskLevelInfo } from '../HazardRiskLevelInfo'
import { OrganizationSearchSelect } from '../OrganizationSearchSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { PreapprovedSdsField } from './PreapprovedSdsField'

// `required` reutiliza la misma marca `*` de `<Label required>` (regla CSS
// `[data-slot='label'][data-required]` en globals.css) para secciones cuyo
// requisito es del GRUPO y no de un campo suelto (Clasificación: al menos una
// corriente Y/A o un código UN).
function SectionHeading({ children, required }: { children: React.ReactNode; required?: boolean }) {
  return (
    <h3
      className="flex items-center gap-2 text-sm font-semibold text-foreground"
      data-slot={required ? 'label' : undefined}
      data-required={required || undefined}
    >
      {children}
    </h3>
  )
}

type FieldErrors = Partial<Record<'name' | 'branchTreatmentId' | 'classification' | 'hazardCharacteristics', string>>

// Mismos textos que el backend (regla de clasificación del 2026-11-05).
const CLASSIFICATION_REQUIRED_MESSAGE =
  'Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.'
const HAZARD_REQUIRED_MESSAGE =
  'Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).'

// Formulario de creación de un "Residuo Preaprobado" (`wastes.waste_type_id=
// PREAPPROVED`, RN-191, ver docblock completo de `PreapprovedWasteController`).
// Sin validación con zod (a diferencia de CreateOrganizationalAreaForm.tsx) --
// mismo criterio manual que WasteWizard.tsx, más simple dado el volumen de
// campos y los 2 selectores multi-chip.
//
// Organización -- `OrganizationSearchSelect` (NO `OrganizationQuickSelect`,
// que es específico del wizard de residuos declarados: este catálogo lo
// pueden usar organizaciones nuevas en el futuro), acotada a
// `capability="can_treat_waste"` (el backend revalida esto siempre en
// `store()`), OBLIGATORIA solo para `is_platform_staff` -- para cualquier
// otro actor el backend fuerza su propia organización server-side.
//
// Clasificación -- mismos 3 `MultiChipPicker` EXACTOS que WasteWizard.tsx
// (Corrientes Y, Corrientes A, Códigos UN). Regla del 2026-11-05 (corrige
// RN-041/D-R01 para residuos NO peligrosos y aplica RN-044), la misma que la
// declaración y que el backend, que se replica en cliente antes de enviar:
//   R1: con característica de peligrosidad => al menos una corriente Y/A o UN
//       (422 en `waste_stream_ids`).
//   R2 (RN-044): con corriente Y/A => al menos una característica
//       (422 en `hazard_characteristic_ids`).
//   Sin ninguna de las dos, la clasificación es opcional.
//
// `branch_treatment_id` -- `<Select>` simple (no combobox de búsqueda, un
// Gestor típico tiene pocos `branch_treatments` propios) SCOPED a la
// organización elegida arriba, filtrado a `operationalStatus: 'ACTIVE'`.
//
// Alineado con el asistente de declaración (WasteWizard.tsx) por decisión
// del usuario 2026-11-03 -- los preaprobados son la base sobre la que los
// Generadores declaran sus residuos. Por eso se retiraron el peso promedio,
// las 4 casillas del residuo (transporte/EPP especial, caracterización
// química, SDS) y toda la sección "Términos Comerciales" (de `approval`
// solo viaja `branch_treatment_id`), y se agregaron las "Características de
// Peligrosidad" (opcionales, `hazard_characteristic_ids`) con la misma
// presentación que el asistente. Ver docblock de
// `CreatePreapprovedWastePayload` en types.ts.
export function CreatePreapprovedWasteForm() {
  const router = useRouter()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('preapproved_wastes.manage')
  const isPlatformStaff = Boolean(user?.is_platform_staff)

  const [organizationId, setOrganizationId] = useState<number | null>(null)
  const [organizationLabel, setOrganizationLabel] = useState<string | null>(null)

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
  const [catalogsError, setCatalogsError] = useState<string | null>(null)

  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)

  // Spec 004, T035 (FR-016b): la SDS se sube al preaprobado YA creado (el
  // archivo necesita `entity_id`). Si esa subida falla, el preaprobado ya
  // existe: no se vuelve a crear y se ofrece ir a su detalle.
  const [pendingSds, setPendingSds] = useState<File | null>(null)
  const [createdId, setCreatedId] = useState<number | null>(null)

  // Catálogos de solo lectura -- mismo Promise.all que WasteWizard.tsx.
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
    ]).catch((error) => setCatalogsError(error instanceof Error ? error.message : 'Error inesperado.'))
  }, [isAuthorized])

  // Tratamientos de sede -- SOLO los de la organización elegida (para
  // platform staff) o los de la propia organización (tenant admin, el
  // backend ya acota `fetchBranchTreatments()` sin necesidad de
  // `organizationId`). RN-191: `approval.branch_treatment_id` DEBE
  // pertenecer a la MISMA organización del residuo preaprobado.
  useEffect(() => {
    if (!isAuthorized) return
    if (isPlatformStaff && !organizationId) {
      setBranchTreatments([])
      return
    }
    let cancelled = false
    fetchBranchTreatments({
      organizationId: isPlatformStaff ? organizationId ?? undefined : undefined,
      operationalStatus: 'ACTIVE',
      perPage: 100,
    })
      .then((result) => {
        if (cancelled) return
        setBranchTreatments(result.data)
      })
      .catch((error) => {
        if (cancelled) return
        setCatalogsError(error instanceof Error ? error.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, isPlatformStaff, organizationId])

  const hasStreamYA = streamYIds.length > 0 || streamAIds.length > 0
  const hasClassification = hasStreamYA || unCodeIds.length > 0
  const hasHazardCharacteristics = hazardCharacteristicIds.length > 0

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    if (createdId != null) return
    setFormError(null)

    const errors: FieldErrors = {}
    if (!name.trim()) errors.name = 'El nombre es obligatorio.'
    if (!branchTreatmentId) errors.branchTreatmentId = 'Selecciona el tratamiento de sede.'
    if (hasHazardCharacteristics && !hasClassification) {
      errors.classification = CLASSIFICATION_REQUIRED_MESSAGE
    }
    if (hasStreamYA && !hasHazardCharacteristics) {
      errors.hazardCharacteristics = HAZARD_REQUIRED_MESSAGE
    }

    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors)
      return
    }

    if (isPlatformStaff && !organizationId) {
      setFormError('Selecciona la organización dueña del residuo preaprobado.')
      return
    }

    setFieldErrors({})
    setIsSubmitting(true)
    try {
      const { waste: created } = await createPreapprovedWaste({
        organization_id: isPlatformStaff ? organizationId! : undefined,
        name: name.trim(),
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
          branch_treatment_id: branchTreatmentId!,
        },
      })
      if (pendingSds) {
        try {
          await uploadFile({ file: pendingSds, entityType: 'WASTE', entityId: created.id, fileCategory: 'SDS' })
        } catch (uploadError) {
          setCreatedId(created.id)
          const reason = uploadError instanceof ApiValidationError
            ? uploadError.firstError('file') ?? uploadError.message
            : uploadError instanceof Error ? uploadError.message : 'Error inesperado.'
          setFormError(
            `El residuo preaprobado se creó, pero no se pudo adjuntar la ficha de seguridad: ${reason} Puede adjuntarla desde su detalle.`
          )
          return
        }
      }
      router.push(`/admin/preapproved-wastes/${created.id}`)
    } catch (error) {
      if (error instanceof ApiValidationError) {
        setFormError(
          error.firstError('name') ??
            error.firstError('organization_id') ??
            error.firstError('waste_stream_ids') ??
            error.firstError('hazard_characteristic_ids') ??
            error.firstError('approval.branch_treatment_id') ??
            error.message
        )
      } else {
        setFormError(error instanceof Error ? error.message : 'Error inesperado.')
      }
    } finally {
      setIsSubmitting(false)
    }
  }

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  const streamYItems = wasteStreamsY.map((s) => ({ id: s.id, label: s.code, sublabel: s.name }))
  const streamAItems = wasteStreamsA.map((s) => ({ id: s.id, label: s.code, sublabel: s.name }))
  const unCodeItems = unCodes.map((c) => ({ id: c.id, label: c.code, sublabel: c.name }))

  return (
    <Card className="w-full max-w-3xl">
      <CardHeader>
        <CardTitle className="text-xl">Crear Residuo Preaprobado</CardTitle>
      </CardHeader>
      <CardContent>
        <form onSubmit={handleSubmit} className="flex flex-col gap-6" noValidate>
          <div className="flex flex-col gap-4">
            <SectionHeading>Identificación</SectionHeading>
            {isPlatformStaff && (
              <OrganizationSearchSelect
                label="Organización"
                htmlId="preapprovedWasteOrganizationId"
                required
                capability="can_treat_waste"
                selectedId={organizationId}
                selectedLabel={organizationLabel}
                onSelect={(result) => {
                  setOrganizationId(result.id)
                  setOrganizationLabel(result.legal_name)
                  setBranchTreatmentId(null)
                }}
                onClear={() => {
                  setOrganizationId(null)
                  setOrganizationLabel(null)
                  setBranchTreatmentId(null)
                }}
              />
            )}
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="name" required>Nombre</Label>
                <Input
                  id="name"
                  aria-required="true"
                  value={name}
                  onChange={(event) => setName(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.name)}
                />
                {fieldErrors.name && (
                  <p className="text-xs text-destructive" role="alert">
                    {fieldErrors.name}
                  </p>
                )}
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="code">
                  Código
                </Label>
                <Input id="code" value={code} onChange={(event) => setCode(event.target.value)} />
              </div>
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="description">
                Descripción
              </Label>
              <textarea
                id="description"
                className="min-h-16 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
                value={description}
                onChange={(event) => setDescription(event.target.value)}
              />
            </div>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="wasteCategoryId">
                  Categoría de Residuo
                </Label>
                <Select
                  items={wasteCategories.map((c) => ({ value: String(c.id), label: c.name }))}
                  value={wasteCategoryId !== null ? String(wasteCategoryId) : null}
                  onValueChange={(value) => setWasteCategoryId(value !== null ? Number(value) : null)}
                >
                  <SelectTrigger id="wasteCategoryId">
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
                <Label htmlFor="physicalStateId">
                  Estado Físico
                </Label>
                <Select
                  items={physicalStates.map((p) => ({ value: String(p.id), label: p.name }))}
                  value={physicalStateId !== null ? String(physicalStateId) : null}
                  onValueChange={(value) => setPhysicalStateId(value !== null ? Number(value) : null)}
                >
                  <SelectTrigger id="physicalStateId">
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
                <Label htmlFor="measurementUnitId">
                  Unidad de Medida <span className="text-muted-foreground">(por defecto KG)</span>
                </Label>
                <Select
                  items={measurementUnits.map((u) => ({ value: String(u.id), label: u.name }))}
                  value={measurementUnitId !== null ? String(measurementUnitId) : null}
                  onValueChange={(value) => setMeasurementUnitId(value !== null ? Number(value) : null)}
                >
                  <SelectTrigger id="measurementUnitId">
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
                <Label htmlFor="generationFrequencyId">
                  Frecuencia de Generación
                </Label>
                <Select
                  items={generationFrequencies.map((f) => ({ value: String(f.id), label: f.name }))}
                  value={generationFrequencyId !== null ? String(generationFrequencyId) : null}
                  onValueChange={(value) => setGenerationFrequencyId(value !== null ? Number(value) : null)}
                >
                  <SelectTrigger id="generationFrequencyId">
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
            <SectionHeading required={hasHazardCharacteristics}>Clasificación</SectionHeading>
            <p className="-mt-2 text-xs text-muted-foreground">
              Obligatoria solo si marca una característica de peligrosidad: al menos una corriente Y/A o un código UN.
              Un residuo no peligroso puede quedar sin corrientes.
            </p>
            <MultiChipPicker
              label="Corrientes Y"
              addLabel="+ Agregar Y"
              items={streamYItems}
              selectedIds={streamYIds}
              onChange={setStreamYIds}
            />
            <MultiChipPicker
              label="Corrientes A"
              addLabel="+ Agregar A"
              items={streamAItems}
              selectedIds={streamAIds}
              onChange={setStreamAIds}
            />
            <MultiChipPicker
              label="Códigos UN"
              addLabel="+ Agregar UN"
              items={unCodeItems}
              selectedIds={unCodeIds}
              onChange={setUnCodeIds}
            />
            {fieldErrors.classification && (
              <p className="text-xs text-destructive" role="alert">
                {fieldErrors.classification}
              </p>
            )}

            {/* Características de Peligrosidad -- misma presentación que el
                asistente de declaración (WasteWizard.tsx): casillas con el
                nivel de riesgo y `HazardRiskLevelInfo`. Obligatoria al menos
                una solo con corriente Y/A (RN-044, regla del 2026-11-05). */}
            <div className="flex flex-col gap-3">
              <span
                className="flex items-center gap-1.5 text-sm font-semibold text-foreground"
                data-slot={hasStreamYA ? 'label' : undefined}
                data-required={hasStreamYA || undefined}
              >
                Características de Peligrosidad
                <HazardRiskLevelInfo />
              </span>
              <p className="-mt-2 text-xs text-muted-foreground">
                Obligatoria al menos una si asigna una corriente Y/A (RN-044).
              </p>
              <div className="flex flex-col gap-2">
                {hazardCharacteristics.map((characteristic) => {
                  const checked = hazardCharacteristicIds.includes(characteristic.id)
                  const level = hazardRiskLevel(characteristic.risk_level)
                  return (
                    <label key={characteristic.id} className="flex items-center justify-between gap-2 rounded-lg border border-border p-2">
                      <span className="flex items-center gap-2 text-sm">
                        <Checkbox
                          checked={checked}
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
              {fieldErrors.hazardCharacteristics && (
                <p className="text-xs text-destructive" role="alert">
                  {fieldErrors.hazardCharacteristics}
                </p>
              )}
            </div>
          </div>

          <div className="flex flex-col gap-4 border-t border-border pt-4">
            <SectionHeading>Tratamiento de Sede</SectionHeading>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="branchTreatmentId" required>Tratamiento de Sede</Label>
              <Select
                items={branchTreatments.map((bt) => ({
                  value: String(bt.id),
                  label: bt.operational_name ?? bt.internal_code ?? `Tratamiento de sede #${bt.id}`,
                }))}
                value={branchTreatmentId !== null ? String(branchTreatmentId) : null}
                disabled={isPlatformStaff && !organizationId}
                onValueChange={(value) => setBranchTreatmentId(value !== null ? Number(value) : null)}
              >
                <SelectTrigger id="branchTreatmentId" aria-required="true" aria-invalid={Boolean(fieldErrors.branchTreatmentId)}>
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
              {fieldErrors.branchTreatmentId && (
                <p className="text-xs text-destructive" role="alert">
                  {fieldErrors.branchTreatmentId}
                </p>
              )}
            </div>
          </div>

          <div className="flex flex-col gap-4 border-t border-border pt-4">
            <PreapprovedSdsField
              fileName={pendingSds?.name ?? null}
              isBusy={isSubmitting || createdId != null}
              onSelectFile={setPendingSds}
              onRemove={() => setPendingSds(null)}
            />
          </div>

          {catalogsError && (
            <p className="text-sm text-destructive" role="alert" aria-live="polite">
              No se pudieron cargar los catálogos: {catalogsError}
            </p>
          )}

          {formError && (
            <p className="text-sm text-destructive" role="alert" aria-live="polite">
              {formError}
            </p>
          )}

          <div className="flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={() => router.push('/admin/preapproved-wastes')}>
              Cancelar
            </Button>
            {createdId != null && (
              <Button type="button" variant="outline" onClick={() => router.push(`/admin/preapproved-wastes/${createdId}`)}>
                Ir al residuo preaprobado
              </Button>
            )}
            <Button type="submit" disabled={isSubmitting || createdId != null}>
              {isSubmitting ? 'Creando…' : 'Crear Residuo Preaprobado'}
            </Button>
          </div>
        </form>
      </CardContent>
    </Card>
  )
}
