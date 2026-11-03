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
  type AdminBranchType,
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
import { OrganizationSearchSelect } from './OrganizationSearchSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

function SectionHeading({ children }: { children: React.ReactNode }) {
  return <h3 className="text-sm font-semibold text-foreground">{children}</h3>
}

// Punto 8 del lote de correcciones -- reordenamiento CLIENT-SIDE (no toca
// el orden alfabético que devuelve `DepartmentController::index()`, ese
// endpoint lo reutiliza también el catálogo de Departamentos): "BOGOTÁ D.C."
// primero, "CUNDINAMARCA" segundo, el resto en el orden ya devuelto por el
// backend (alfabético).
function sortDepartmentsBogotaFirst(departments: AdminDepartment[]): AdminDepartment[] {
  const priority = (name: string) => {
    if (name === 'BOGOTÁ D.C.') return 0
    if (name === 'CUNDINAMARCA') return 1
    return 2
  }
  return [...departments].sort((a, b) => priority(a.name) - priority(b.name))
}

type FieldErrors = Partial<
  Record<'name' | 'code' | 'branchTypeId' | 'email' | 'countryId' | 'departmentId' | 'municipalityId' | 'localityId' | 'address', string>
>

// Formulario de creación (POST /api/admin/branches) -- plan "CRUD de Sedes
// (Branches) + Contactos". El selector de Organización dueña SOLO se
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
  const [code, setCode] = useState('')
  const [name, setName] = useState('')

  // Sección 2 -- Ubicación
  const [countryId, setCountryId] = useState<number | null>(null)
  const [departmentId, setDepartmentId] = useState<number | null>(null)
  const [municipalityId, setMunicipalityId] = useState<number | null>(null)
  const [localityId, setLocalityId] = useState<number | null>(null)
  const [address, setAddress] = useState('')

  // Sección 3 -- Contacto
  const [phone, setPhone] = useState('')
  const [email, setEmail] = useState('')

  // Sección 4 -- Regulatorio
  const [environmentalLicense, setEnvironmentalLicense] = useState('')
  const [licenseExpirationDate, setLicenseExpirationDate] = useState('')
  // Punto 11 del lote de correcciones -- 3 campos independientes por
  // unidad (backend: `operational_capacity_kg`/`_liters`/`_m3`, las 3
  // `DECIMAL(12,2) NULL` -- ninguna obligatoria, ni mutuamente excluyentes).
  const [operationalCapacityKg, setOperationalCapacityKg] = useState('')
  const [operationalCapacityLiters, setOperationalCapacityLiters] = useState('')
  const [operationalCapacityM3, setOperationalCapacityM3] = useState('')

  // Sección 5 -- Estado + Observaciones
  const [observations, setObservations] = useState('')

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
        setCountryId((current) => current ?? countriesResult.data.find((country) => country.iso_code === 'CO')?.id ?? current)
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
    setFormError(null)

    const parsed = createBranchSchema.safeParse({
      organizationId: isPlatformStaff ? (organizationId ?? undefined) : undefined,
      branchTypeId: branchTypeId ?? 0,
      code,
      name,
      countryId: countryId ?? undefined,
      departmentId: departmentId ?? undefined,
      municipalityId: municipalityId ?? undefined,
      localityId: localityId ?? undefined,
      address,
      phone,
      email,
      environmentalLicense,
      licenseExpirationDate,
      operationalCapacityKg: operationalCapacityKg ? Number(operationalCapacityKg) : undefined,
      operationalCapacityLiters: operationalCapacityLiters ? Number(operationalCapacityLiters) : undefined,
      operationalCapacityM3: operationalCapacityM3 ? Number(operationalCapacityM3) : undefined,
      observations,
    })

    if (!parsed.success) {
      const errors: FieldErrors = {}
      for (const issue of parsed.error.issues) {
        const key = issue.path[0] as keyof FieldErrors
        errors[key] ??= issue.message
      }
      setFieldErrors(errors)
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
      })
      router.push(`/admin/branches/${created.id}`)
    } catch (error) {
      if (error instanceof ApiValidationError) {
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
    <Card className="w-full max-w-3xl">
      <CardHeader>
        <CardTitle className="text-xl">Crear Sucursal</CardTitle>
      </CardHeader>
      <CardContent>
        <form onSubmit={handleSubmit} className="flex flex-col gap-6" noValidate>
          <div className="flex flex-col gap-4">
            <SectionHeading>Identificación</SectionHeading>
            {isPlatformStaff && (
              <OrganizationSearchSelect
                label="Organización dueña"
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
                <Label htmlFor="name">Nombre</Label>
                <Input
                  id="name"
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
                  Código <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input
                  id="code"
                  value={code}
                  onChange={(event) => setCode(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.code)}
                />
                {fieldErrors.code && (
                  <p className="text-xs text-destructive" role="alert">
                    {fieldErrors.code}
                  </p>
                )}
              </div>
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="branchTypeId">Tipo de Sucursal</Label>
              <Select
                items={branchTypes.map((type) => ({ value: String(type.id), label: type.name }))}
                value={branchTypeId !== null ? String(branchTypeId) : null}
                onValueChange={(value) => setBranchTypeId(value !== null ? Number(value) : null)}
              >
                <SelectTrigger id="branchTypeId" aria-invalid={Boolean(fieldErrors.branchTypeId)}>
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

          <div className="flex flex-col gap-4">
            <SectionHeading>Ubicación</SectionHeading>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="countryId">País</Label>
                <Select
                  items={countries.map((c) => ({ value: String(c.id), label: c.name }))}
                  value={countryId !== null ? String(countryId) : null}
                  onValueChange={(value) => {
                    setCountryId(value !== null ? Number(value) : null)
                    setDepartmentId(null)
                    setMunicipalityId(null)
                    setLocalityId(null)
                  }}
                >
                  <SelectTrigger id="countryId" aria-invalid={Boolean(fieldErrors.countryId)}>
                    <SelectValue placeholder="Selecciona un país" />
                  </SelectTrigger>
                  <SelectContent>
                    {countries.map((country) => (
                      <SelectItem key={country.id} value={String(country.id)}>
                        {country.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {fieldErrors.countryId && (
                  <p className="text-xs text-destructive" role="alert">
                    {fieldErrors.countryId}
                  </p>
                )}
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="departmentId">Departamento</Label>
                <Select
                  items={sortDepartmentsBogotaFirst(departments).map((d) => ({ value: String(d.id), label: d.name }))}
                  value={departmentId !== null ? String(departmentId) : null}
                  disabled={!countryId}
                  onValueChange={(value) => {
                    setDepartmentId(value !== null ? Number(value) : null)
                    setMunicipalityId(null)
                    setLocalityId(null)
                  }}
                >
                  <SelectTrigger id="departmentId" aria-invalid={Boolean(fieldErrors.departmentId)}>
                    <SelectValue placeholder={countryId ? 'Selecciona un departamento' : 'Elige un país'} />
                  </SelectTrigger>
                  <SelectContent>
                    {sortDepartmentsBogotaFirst(departments).map((department) => (
                      <SelectItem key={department.id} value={String(department.id)}>
                        {department.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {fieldErrors.departmentId && (
                  <p className="text-xs text-destructive" role="alert">
                    {fieldErrors.departmentId}
                  </p>
                )}
              </div>
            </div>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="municipalityId">Municipio</Label>
                <Select
                  items={municipalities.map((m) => ({ value: String(m.id), label: m.name }))}
                  value={municipalityId !== null ? String(municipalityId) : null}
                  disabled={!departmentId}
                  onValueChange={(value) => {
                    setMunicipalityId(value !== null ? Number(value) : null)
                    setLocalityId(null)
                  }}
                >
                  <SelectTrigger id="municipalityId" aria-invalid={Boolean(fieldErrors.municipalityId)}>
                    <SelectValue placeholder={departmentId ? 'Selecciona un municipio' : 'Elige un departamento'} />
                  </SelectTrigger>
                  <SelectContent>
                    {municipalities.map((municipality) => (
                      <SelectItem key={municipality.id} value={String(municipality.id)}>
                        {municipality.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {fieldErrors.municipalityId && (
                  <p className="text-xs text-destructive" role="alert">
                    {fieldErrors.municipalityId}
                  </p>
                )}
              </div>
              {/* Punto 10 del lote de correcciones -- Localidad SOLO se
                  renderiza (visible Y obligatoria) cuando el municipio
                  elegido tiene localidades reales (`localities.length > 0`,
                  dato -- en la práctica solo Bogotá D.C. tiene filas en
                  `localities`, ver esquema-bd -- no comparación de string).
                  Con 0 localidades el bloque completo se oculta, en vez de
                  quedar `disabled` como antes. */}
              {localities.length > 0 && (
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="localityId">Localidad</Label>
                  <Select
                    items={localities.map((l) => ({ value: String(l.id), label: l.name }))}
                    value={localityId !== null ? String(localityId) : null}
                    onValueChange={(value) => setLocalityId(value !== null ? Number(value) : null)}
                  >
                    <SelectTrigger id="localityId" aria-invalid={Boolean(fieldErrors.localityId)}>
                      <SelectValue placeholder="Selecciona una localidad" />
                    </SelectTrigger>
                    <SelectContent>
                      {localities.map((locality) => (
                        <SelectItem key={locality.id} value={String(locality.id)}>
                          {locality.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  {fieldErrors.localityId && (
                    <p className="text-xs text-destructive" role="alert">
                      {fieldErrors.localityId}
                    </p>
                  )}
                </div>
              )}
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="address">Dirección</Label>
              <Input id="address" value={address} onChange={(event) => setAddress(event.target.value)} />
              {fieldErrors.address && (
                <p className="text-sm text-destructive" role="alert">
                  {fieldErrors.address}
                </p>
              )}
            </div>
          </div>

          <div className="flex flex-col gap-4">
            <SectionHeading>Contacto</SectionHeading>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="phone">
                  Teléfono <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input id="phone" value={phone} onChange={(event) => setPhone(event.target.value)} />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="email">
                  Correo <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input
                  id="email"
                  type="email"
                  value={email}
                  onChange={(event) => setEmail(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.email)}
                />
                {fieldErrors.email && (
                  <p className="text-xs text-destructive" role="alert">
                    {fieldErrors.email}
                  </p>
                )}
              </div>
            </div>
          </div>

          {/* Los campos regulatorios y de capacidad solo aplican según el rol de
              negocio de la organización dueña (confirmado por el usuario,
              2026-08-14) -- ver `branchFieldVisibility.ts`. El backend aplica
              la MISMA regla y descarta lo que no corresponda, así que mostrar
              un campo que no se va a guardar solo confundiría. */}
          {(showsLicenseFields || showsCapacityFields) && (
          <div className="flex flex-col gap-4">
            <SectionHeading>Regulatorio</SectionHeading>
            {showsLicenseFields && (
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="environmentalLicense">
                  Licencia Ambiental <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input
                  id="environmentalLicense"
                  value={environmentalLicense}
                  onChange={(event) => setEnvironmentalLicense(event.target.value)}
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="licenseExpirationDate">
                  Vencimiento de Licencia <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input
                  id="licenseExpirationDate"
                  type="date"
                  value={licenseExpirationDate}
                  onChange={(event) => setLicenseExpirationDate(event.target.value)}
                />
              </div>
            </div>
            )}
            {/* Punto 11 del lote de correcciones -- 3 campos independientes
                por unidad (backend: operational_capacity_kg/_liters/_m3),
                todos opcionales, sin relación entre sí (se pueden llenar 0,
                1, 2 o los 3). */}
            {showsCapacityFields && (
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="operationalCapacityKg">
                  Capacidad Operativa (KG) <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input
                  id="operationalCapacityKg"
                  type="number"
                  min={0}
                  value={operationalCapacityKg}
                  onChange={(event) => setOperationalCapacityKg(event.target.value)}
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="operationalCapacityLiters">
                  Capacidad Operativa (Litros) <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input
                  id="operationalCapacityLiters"
                  type="number"
                  min={0}
                  value={operationalCapacityLiters}
                  onChange={(event) => setOperationalCapacityLiters(event.target.value)}
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="operationalCapacityM3">
                  Capacidad Operativa (M³) <span className="text-muted-foreground">(opcional)</span>
                </Label>
                <Input
                  id="operationalCapacityM3"
                  type="number"
                  min={0}
                  value={operationalCapacityM3}
                  onChange={(event) => setOperationalCapacityM3(event.target.value)}
                />
              </div>
            </div>
            )}
          </div>
          )}

          {/* El select "Estado" y el checkbox "Sucursal activa" se retiraron de
              la CREACIÓN (pedido del usuario, 2026-08-14): confundían más de lo
              que aportaban -- una sede recién creada siempre nace activa. El
              backend ya fuerza `status='ACTIVE'` e `is_active=true` en
              `store()`, y ambos se siguen editando desde el detalle de la
              sede, donde sí tiene sentido suspenderla o desactivarla. */}
          <div className="flex flex-col gap-4">
            <SectionHeading>Observaciones</SectionHeading>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="observations">
                Observaciones <span className="text-muted-foreground">(opcional)</span>
              </Label>
              <textarea
                id="observations"
                className="min-h-20 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
                value={observations}
                onChange={(event) => setObservations(event.target.value)}
              />
            </div>
          </div>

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
      </CardContent>
    </Card>
  )
}
