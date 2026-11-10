'use client'

import { useEffect, useState } from 'react'
import { useRouter, useSearchParams } from 'next/navigation'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  ApiValidationError,
  createBranch,
  fetchBranchTypes,
  fetchCountries,
  fetchDepartments,
  fetchLocalities,
  fetchMunicipalities,
  fetchOrganization,
  locationWarningsOf,
  type AdminBranchType,
  type GeoCoordinates,
  type GeoLocationWarning,
  type AdminCountry,
  type AdminDepartment,
  type AdminLocality,
  type AdminMunicipality,
} from 'app/features/admin/api'
import { createBranchSchema } from 'app/features/admin/schemas'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import {
  showsEnvironmentalLicenseFields,
  showsOperationalCapacityFields,
} from 'app/features/admin/branchFieldVisibility'
import {
  BranchAdditionalSections,
  BranchLocationFields,
  branchSectionsWithErrors,
  type BranchAdditionalValues,
  type BranchLocationValues,
  type BranchSection,
} from './BranchFormSections'
import { OrganizationSearchSelect } from './OrganizationSearchSelect'
import { NewBranchLocationPicker } from './branch-geolocation/NewBranchLocationPicker'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

type FieldErrors = Partial<
  Record<'name' | 'code' | 'branchTypeId' | 'email' | 'countryId' | 'departmentId' | 'municipalityId' | 'localityId' | 'address', string>
>

// Formulario de creación (POST /api/admin/branches) -- plan "CRUD de Sedes
// (Branches) + Contactos". Organizado en secciones (decisión del usuario,
// 2026-11-02, mismos principios que Organizaciones): a la vista lo
// obligatorio -- "Datos básicos" y "Ubicación" -- y lo opcional en un
// acordeón compartido con el detalle (BranchFormSections.tsx). El selector de Organización dueña SOLO se
// muestra si `user.is_platform_staff` (para cualquier otro actor el backend
// fuerza su propia organización server-side, ver contrato del lote) --
// `?organizationId=` en la URL pre-carga el valor cuando se navega desde el
// botón "Crear Sede" de `OrganizationDetailScreen.tsx` (tab Sedes).
export function CreateBranchForm() {
  const router = useRouter()
  const searchParams = useSearchParams()
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('branches.create')
  const isPlatformStaff = Boolean(user?.is_platform_staff)

  const [branchTypes, setBranchTypes] = useState<AdminBranchType[]>([])
  const [countries, setCountries] = useState<AdminCountry[]>([])
  const [departments, setDepartments] = useState<AdminDepartment[]>([])
  const [municipalities, setMunicipalities] = useState<AdminMunicipality[]>([])
  const [localities, setLocalities] = useState<AdminLocality[]>([])
  const [catalogsError, setCatalogsError] = useState<string | null>(null)

  // Sección 1 -- Identificación
  const [organizationId, setOrganizationId] = useState<number | null>(null)
  // Roles de negocio de la organización DUEÑA de la sede, para decidir qué
  // campos aplican. Platform staff la elige en el formulario (los roles
  // vienen en el resultado del buscador); un actor de tenant siempre crea
  // en la suya, así que se toman de su propio usuario.
  const [selectedOrganizationRoles, setSelectedOrganizationRoles] = useState<string[]>([])

  // Platform staff elige la organización dueña; el resto siempre crea en la
  // suya, así que los roles salen de su propio usuario (GET /api/user).
  const organizationRoles = isPlatformStaff ? selectedOrganizationRoles : (user?.organization_business_roles ?? [])
  const showsLicenseFields = showsEnvironmentalLicenseFields(organizationRoles)
  const showsCapacityFields = showsOperationalCapacityFields(organizationRoles)
  const [organizationLabel, setOrganizationLabel] = useState<string | null>(null)
  const [branchTypeId, setBranchTypeId] = useState<number | null>(null)
  const [name, setName] = useState('')

  // Ubicación (obligatoria)
  const [location, setLocation] = useState<BranchLocationValues>({
    countryId: null,
    departmentId: null,
    municipalityId: null,
    localityId: null,
    address: '',
  })
  const { countryId, departmentId, municipalityId, localityId } = location

  // Spec 012b (US1, FR-002, FR-007): punto opcional en el mapa y las
  // advertencias del 422 (`location.warnings`) para reenviar reconocidas.
  const [point, setPoint] = useState<GeoCoordinates | null>(null)
  const [locationWarnings, setLocationWarnings] = useState<GeoLocationWarning[]>([])

  // Información adicional
  const [additional, setAdditional] = useState<BranchAdditionalValues>({
    code: '',
    phone: '',
    email: '',
    environmentalLicense: '',
    licenseExpirationDate: '',
    operationalCapacityKg: '',
    operationalCapacityLiters: '',
    operationalCapacityM3: '',
    observations: '',
  })
  const [openSections, setOpenSections] = useState<BranchSection[]>([])

  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)

  // Punto 4 del lote de correcciones -- el placeholder `Organización #N`
  // nunca se reemplazaba por el nombre real. Se preselecciona el id de
  // inmediato (deja el botón "Crear Sucursal" operativo) y se resuelve el
  // label real vía `fetchOrganization()`, mismo formato que el resto del
  // archivo (`${legal_name} (${tax_id})`, ver `onSelect` del picker más
  // abajo). Si el fetch falla (organización inexistente/sin permiso), el
  // campo queda sin preseleccionar en vez de romper el resto del
  // formulario -- ver AVISO de seguridad: el id nunca se usa para eludir el
  // gate `isPlatformStaff` server-side, solo es una preselección visual.
  useEffect(() => {
    const queryOrganizationId = searchParams.get('organizationId')
    if (!queryOrganizationId) return
    const parsed = Number(queryOrganizationId)
    if (!Number.isFinite(parsed) || parsed <= 0) return
    setOrganizationId(parsed)
    setOrganizationLabel(`Organización #${parsed}`)
    fetchOrganization(parsed)
      .then((result) => {
        setOrganizationLabel(`${result.organization.legal_name} (${result.organization.tax_id})`)
      })
      .catch(() => {
        setOrganizationId(null)
        setOrganizationLabel(null)
      })
    // Solo se lee una vez, al montar -- `searchParams` no cambia después.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    Promise.all([fetchBranchTypes({ perPage: 100, status: 'active' }), fetchCountries({ perPage: 300, status: 'active' })])
      .then(([branchTypesResult, countriesResult]) => {
        if (cancelled) return
        setBranchTypes(branchTypesResult.data)
        setCountries(countriesResult.data)
        // Punto 6 -- "Tipo de Sucursal" por defecto Administrativa (ADM),
        // solo si el usuario no eligió ya un valor (evita pisarlo si este
        // efecto corre de nuevo). Punto 7 -- mismo criterio para País con
        // Colombia (iso_code CO).
        setBranchTypeId((current) => current ?? branchTypesResult.data.find((type) => type.code === 'ADM')?.id ?? current)
        setLocation((current) => ({
          ...current,
          countryId: current.countryId ?? countriesResult.data.find((country) => country.iso_code === 'CO')?.id ?? null,
        }))
        setCatalogsError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setCatalogsError(error instanceof Error ? error.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  useEffect(() => {
    if (!isAuthorized || !countryId) {
      setDepartments([])
      return
    }
    fetchDepartments({ countryId, perPage: 100, status: 'active' })
      .then((result) => setDepartments(result.data))
      .catch(() => {})
  }, [isAuthorized, countryId])

  useEffect(() => {
    if (!isAuthorized || !departmentId) {
      setMunicipalities([])
      return
    }
    fetchMunicipalities({ departmentId, perPage: 200, status: 'active' })
      .then((result) => setMunicipalities(result.data))
      .catch(() => {})
  }, [isAuthorized, departmentId])

  useEffect(() => {
    if (!isAuthorized || !municipalityId) {
      setLocalities([])
      return
    }
    fetchLocalities({ municipalityId, perPage: 100, status: 'active' })
      .then((result) => setLocalities(result.data))
      .catch(() => {})
  }, [isAuthorized, municipalityId])

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    await submit(false)
  }

  async function submit(acknowledgeWarnings: boolean) {
    setFormError(null)
    setLocationWarnings([])

    const parsed = createBranchSchema.safeParse({
      organizationId: isPlatformStaff ? (organizationId ?? undefined) : undefined,
      branchTypeId: branchTypeId ?? 0,
      code: additional.code,
      name,
      countryId: countryId ?? undefined,
      departmentId: departmentId ?? undefined,
      municipalityId: municipalityId ?? undefined,
      localityId: localityId ?? undefined,
      address: location.address,
      phone: additional.phone,
      email: additional.email,
      environmentalLicense: additional.environmentalLicense,
      licenseExpirationDate: additional.licenseExpirationDate,
      operationalCapacityKg: additional.operationalCapacityKg ? Number(additional.operationalCapacityKg) : undefined,
      operationalCapacityLiters: additional.operationalCapacityLiters
        ? Number(additional.operationalCapacityLiters)
        : undefined,
      operationalCapacityM3: additional.operationalCapacityM3 ? Number(additional.operationalCapacityM3) : undefined,
      observations: additional.observations,
    })

    if (!parsed.success) {
      const errors: FieldErrors = {}
      for (const issue of parsed.error.issues) {
        const key = issue.path[0] as keyof FieldErrors
        errors[key] ??= issue.message
      }
      setFieldErrors(errors)
      // Una sección opcional con errores se abre para mostrarlos.
      const withErrors = branchSectionsWithErrors(errors)
      if (withErrors.length > 0) {
        setOpenSections((current) => [...current, ...withErrors.filter((section) => !current.includes(section))])
      }
      return
    }

    // Punto 10 del lote de correcciones -- Localidad es obligatoria SOLO
    // cuando el municipio elegido tiene localidades reales (dato, no
    // comparación de string "Bogotá") -- el formulario ya sabe
    // `localities.length` en tiempo de render, chequeo adicional aquí
    // (mismo patrón que la validación de `organizationId` para platform
    // staff, unos párrafos abajo) en vez de meterlo en el zod schema.
    if (localities.length > 0 && !localityId) {
      setFieldErrors({ localityId: 'Selecciona una localidad.' })
      return
    }

    if (isPlatformStaff && !parsed.data.organizationId) {
      setFormError('Selecciona la organización dueña de la sucursal.')
      return
    }

    setFieldErrors({})
    setIsSubmitting(true)
    try {
      const { branch: created } = await createBranch({
        organization_id: isPlatformStaff ? (parsed.data.organizationId ?? undefined) : undefined,
        branch_type_id: parsed.data.branchTypeId,
        code: parsed.data.code || undefined,
        name: parsed.data.name,
        country_id: parsed.data.countryId,
        department_id: parsed.data.departmentId,
        municipality_id: parsed.data.municipalityId,
        locality_id: parsed.data.localityId,
        address: parsed.data.address || undefined,
        phone: parsed.data.phone || undefined,
        email: parsed.data.email || undefined,
        environmental_license: parsed.data.environmentalLicense || undefined,
        license_expiration_date: parsed.data.licenseExpirationDate || undefined,
        operational_capacity_kg: parsed.data.operationalCapacityKg,
        operational_capacity_liters: parsed.data.operationalCapacityLiters,
        operational_capacity_m3: parsed.data.operationalCapacityM3,
        observations: parsed.data.observations || undefined,
        ...(point ? { location: { latitude: point.latitude, longitude: point.longitude, acknowledge_warnings: acknowledgeWarnings } } : {}),
      })
      router.push(`/admin/branches/${created.id}`)
    } catch (error) {
      const warnings = locationWarningsOf(error)
      if (warnings.length > 0) {
        setLocationWarnings(warnings)
      } else if (error instanceof ApiValidationError) {
        setFormError(error.firstError('code') ?? error.firstError('name') ?? error.message)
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

  return (
    <form onSubmit={handleSubmit} className="flex w-full max-w-3xl flex-col gap-4" noValidate>
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Datos básicos</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          {isPlatformStaff && (
            <OrganizationSearchSelect
              label="Organización dueña"
              required
              htmlId="organizationId"
              selectedId={organizationId}
              selectedLabel={organizationLabel}
              onSelect={(result) => {
                setOrganizationId(result.id)
                setOrganizationLabel(`${result.legal_name} (${result.tax_id})`)
                setSelectedOrganizationRoles((result.business_roles ?? []).map((role) => role.code))
              }}
              onClear={() => {
                setOrganizationId(null)
                setOrganizationLabel(null)
                setSelectedOrganizationRoles([])
              }}
            />
          )}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="name" required>
                Nombre
              </Label>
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
              <Label htmlFor="branchTypeId" required>Tipo de Sucursal</Label>
              <Select
                items={branchTypes.map((type) => ({ value: String(type.id), label: type.name }))}
                value={branchTypeId !== null ? String(branchTypeId) : null}
                onValueChange={(value) => setBranchTypeId(value !== null ? Number(value) : null)}
              >
                <SelectTrigger id="branchTypeId" aria-required="true" aria-invalid={Boolean(fieldErrors.branchTypeId)}>
                  <SelectValue placeholder="Selecciona un tipo" />
                </SelectTrigger>
                <SelectContent>
                  {branchTypes.map((type) => (
                    <SelectItem key={type.id} value={String(type.id)}>
                      {type.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {fieldErrors.branchTypeId && (
                <p className="text-xs text-destructive" role="alert">
                  {fieldErrors.branchTypeId}
                </p>
              )}
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Ubicación</CardTitle>
        </CardHeader>
        <CardContent>
          <BranchLocationFields
            values={location}
            onChange={(patch) => setLocation((current) => ({ ...current, ...patch }))}
            errors={fieldErrors}
            countries={countries}
            departments={departments}
            municipalities={municipalities}
            localities={localities}
          />
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Ubicación en el mapa</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          <NewBranchLocationPicker
            address={location.address}
            municipalityId={municipalityId}
            departmentId={departmentId}
            value={point}
            onChange={(next) => {
              setPoint(next)
              setLocationWarnings([])
            }}
            disabled={isSubmitting}
          />
          {locationWarnings.length > 0 && (
            <div role="alert" className="flex flex-col gap-2 rounded-lg border border-amber-500/60 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
              <p className="font-medium">Revise el punto antes de crear la sede:</p>
              <ul className="ml-4 list-disc">
                {locationWarnings.map((warning) => (
                  <li key={warning.code}>{warning.message}</li>
                ))}
              </ul>
              <div>
                <Button type="button" size="sm" disabled={isSubmitting} onClick={() => void submit(true)}>
                  Crear con este punto de todos modos
                </Button>
              </div>
            </div>
          )}
        </CardContent>
      </Card>

      {/* El select "Estado" y el checkbox "Sucursal activa" se retiraron de
          la CREACIÓN (pedido del usuario, 2026-08-14): una sede recién creada
          siempre nace activa. El backend lo fuerza en `store()`, y ambos se
          siguen editando desde el detalle de la sede. */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Información adicional</CardTitle>
        </CardHeader>
        <CardContent>
          <BranchAdditionalSections
            values={additional}
            onChange={(patch) => setAdditional((current) => ({ ...current, ...patch }))}
            errors={fieldErrors}
            showsLicenseFields={showsLicenseFields}
            showsCapacityFields={showsCapacityFields}
            openSections={openSections}
            onOpenSectionsChange={setOpenSections}
          />
        </CardContent>
      </Card>

      {catalogsError && (
        <p className="text-sm text-destructive" role="alert" aria-live="polite">
          No se pudieron cargar los catálogos de Tipo de Sucursal/Geografía: {catalogsError}
        </p>
      )}

      {formError && (
        <p className="text-sm text-destructive" role="alert" aria-live="polite">
          {formError}
        </p>
      )}

      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={() => router.push('/admin/branches')}>
          Cancelar
        </Button>
        <Button type="submit" disabled={isSubmitting}>
          {isSubmitting ? 'Creando…' : 'Crear Sucursal'}
        </Button>
      </div>
    </form>
  )
}
