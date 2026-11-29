'use client'

import { useEffect, useRef, useState } from 'react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { Building2 } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button, buttonVariants } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import {
  ApiValidationError,
  activateBranch,
  deactivateBranch,
  fetchBranch,
  fetchBranchActivity,
  fetchBranchContacts,
  fetchBranchTreatments,
  fetchBranchTypes,
  fetchBranchUsers,
  fetchCountries,
  fetchDepartments,
  fetchLocalities,
  fetchMunicipalities,
  updateBranch,
  type AdminBranchDetail,
  type AdminBranchTreatment,
  type AdminBranchType,
  type AdminCountry,
  type AdminDepartment,
  type AdminLocality,
  type AdminMunicipality,
  type AdminOrganizationContact,
  type AdminUser,
  type RoleActivityEvent,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { useRequireAuth } from 'app/provider/auth'
import {
  hasStorageAreas,
  showsEnvironmentalLicenseFields,
  showsOperationalCapacityFields,
} from 'app/features/admin/branchFieldVisibility'
import {
  BranchAdditionalSections,
  BranchLocationFields,
  branchLocationErrors,
  type BranchAdditionalValues,
  type BranchLocationErrors,
  type BranchLocationValues,
  type BranchSection,
} from './BranchFormSections'
import { BranchLocationsPanel } from './BranchLocationsPanel'
import { BranchGeolocationPanel } from './branch-geolocation/BranchGeolocationPanel'
import { BranchWastesPanel } from './BranchWastesPanel'
import { OrganizationContactsPanel } from './OrganizationContactsPanel'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'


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

function MetricTile({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex flex-col gap-1 rounded-lg border border-border p-3">
      <span className="text-xs text-muted-foreground">{label}</span>
      <span className="text-lg font-semibold">{value}</span>
    </div>
  )
}

// Plan "CRUD de Sedes (Branches) + Contactos" -- mismo layout de 2 columnas
// que OrganizationDetailScreen.tsx. Sin variantes por tipo de organización
// dueña (una sola vista genérica, decisión ya confirmada en el plan). Header
// con badges Estado (3 colores)/Tipo de Sede + Editar/Activar-Inactivar.
// Card "Información General" con geografía completa en cascada
// (País->Departamento->Municipio->Localidad). Tabs Usuarios/Contactos/
// Actividad con carga perezosa (mismo patrón que OrganizationDetailScreen.tsx
// -- `xLoaded` se lee pero deliberadamente se omite de las dependencias del
// efecto).
export function BranchDetailScreen({ branchId }: { branchId: number | string }) {
  const router = useRouter()
  const { isAuthorized, user } = useRequireAuth('branches.read')
  // Tab "Muelles" (`branch_locations`, Fase 4 "Cita de Recepción en Planta")
  // -- gateado por su propio permiso, mismo criterio que el resto de
  // tabs/pestañas de este proyecto que agregan un dominio hermano (ver
  // AppSidebar) en vez de asumir que quien administra Sedes también
  // administra Muelles.
  const canManageBranchLocations = Boolean(user?.permissions?.includes('branch_locations.read'))
  const canReadBranchTreatments = Boolean(user?.permissions?.includes('branch_treatments.read'))
  // Spec 005 (decisión 2026-11-05, T028 B3): la pestaña Residuos exige también
  // `wastes.read`, la misma regla que aplica el backend.
  const canReadBranchWastes = Boolean(user?.permissions?.includes('wastes.read'))
  const canCreateBranchTreatments = Boolean(user?.permissions?.includes('branch_treatments.create'))
  // Spec 026 (FR-013): diseño de áreas de almacenamiento, página aparte.
  const canReadStorageAreas = Boolean(user?.permissions?.includes('storage_areas.read'))
  const [branch, setBranch] = useState<AdminBranchDetail | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const infoCardRef = useRef<HTMLDivElement | null>(null)

  const [branchTypes, setBranchTypes] = useState<AdminBranchType[]>([])
  const [countries, setCountries] = useState<AdminCountry[]>([])
  const [departments, setDepartments] = useState<AdminDepartment[]>([])
  const [municipalities, setMunicipalities] = useState<AdminMunicipality[]>([])
  const [localities, setLocalities] = useState<AdminLocality[]>([])

  // Formulario de edición, en las mismas secciones que la creación
  // (BranchFormSections.tsx, decisión del usuario, 2026-11-02).
  const [branchTypeId, setBranchTypeId] = useState<number | null>(null)
  const [name, setName] = useState('')
  const [location, setLocation] = useState<BranchLocationValues>({
    countryId: null,
    departmentId: null,
    municipalityId: null,
    localityId: null,
    address: '',
  })
  const { countryId, departmentId, municipalityId } = location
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
  const [isActiveField, setIsActiveField] = useState(true)
  const [isPrimaryField, setIsPrimaryField] = useState(false)

  const [saveError, setSaveError] = useState<string | null>(null)
  const [fieldErrors, setFieldErrors] = useState<BranchLocationErrors>({})
  const [saveMessage, setSaveMessage] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  const [isTogglingActive, setIsTogglingActive] = useState(false)
  const [toggleError, setToggleError] = useState<string | null>(null)

  const [activeTab, setActiveTab] = useState<
    'usuarios' | 'contactos' | 'ubicacion' | 'muelles' | 'tratamientos' | 'residuos' | 'auditoria'
  >('usuarios')
  // Spec 012b (FR-004, US1-4): al cambiar la dirección el backend devuelve la
  // ubicación a "Por confirmar"; se remonta el panel para recargarla.
  const [geolocationKey, setGeolocationKey] = useState(0)

  // Tratamientos de ESTA sede (2026-08-18). Antes solo existía el listado
  // global del sidebar: para registrar un tratamiento había que salir de la
  // sede y volver a buscar organización y sede a mano. Es el paso que más
  // fácil se olvidaba al dar de alta un Gestor de referencia, y sin él no hay
  // nada que asignarle a un residuo.
  const [branchTreatments, setBranchTreatments] = useState<AdminBranchTreatment[]>([])
  const [branchTreatmentsLoading, setBranchTreatmentsLoading] = useState(false)
  const [branchTreatmentsLoaded, setBranchTreatmentsLoaded] = useState(false)
  const [branchTreatmentsError, setBranchTreatmentsError] = useState<string | null>(null)

  const [users, setUsers] = useState<AdminUser[]>([])
  const [usersLoaded, setUsersLoaded] = useState(false)
  const [usersLoading, setUsersLoading] = useState(false)
  const [usersError, setUsersError] = useState<string | null>(null)

  const [contacts, setContacts] = useState<AdminOrganizationContact[]>([])
  const [contactsLoaded, setContactsLoaded] = useState(false)
  const [contactsLoading, setContactsLoading] = useState(false)
  const [contactsError, setContactsError] = useState<string | null>(null)

  const [activityEvents, setActivityEvents] = useState<RoleActivityEvent[]>([])
  const [activityLoaded, setActivityLoaded] = useState(false)
  const [activityLoading, setActivityLoading] = useState(false)
  const [activityError, setActivityError] = useState<string | null>(null)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    Promise.all([
      fetchBranch(branchId),
      fetchBranchTypes({ perPage: 100, status: 'active' }),
      fetchCountries({ perPage: 300, status: 'active' }),
    ])
      .then(([branchResult, branchTypesResult, countriesResult]) => {
        if (cancelled) return
        const b = branchResult.branch
        setBranch(b)
        setBranchTypes(branchTypesResult.data)
        setCountries(countriesResult.data)
        setBranchTypeId(b.branch_type_id)
        setName(b.name)
        setLocation({
          countryId: b.country_id,
          departmentId: b.department_id,
          municipalityId: b.municipality_id,
          localityId: b.locality_id,
          address: b.address ?? '',
        })
        setAdditional({
          code: b.code ?? '',
          phone: b.phone ?? '',
          email: b.email ?? '',
          environmentalLicense: b.environmental_license ?? '',
          // `type="date"` exige AAAA-MM-DD; el backend puede devolver la hora.
          licenseExpirationDate: b.license_expiration_date?.slice(0, 10) ?? '',
          operationalCapacityKg: b.operational_capacity_kg != null ? String(b.operational_capacity_kg) : '',
          operationalCapacityLiters: b.operational_capacity_liters != null ? String(b.operational_capacity_liters) : '',
          operationalCapacityM3: b.operational_capacity_m3 != null ? String(b.operational_capacity_m3) : '',
          observations: b.observations ?? '',
        })
        setIsActiveField(b.is_active)
        setIsPrimaryField(b.is_primary)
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
  }, [isAuthorized, branchId])

  // Cascada geográfica -- mismo patrón que LocalitiesListScreen.tsx: cada
  // nivel se recarga cuando el nivel padre cambia. Los selects RESETEAN los
  // hijos de forma imperativa en su propio onValueChange (no vía este
  // efecto) para no perder la hidratación inicial.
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

  useEffect(() => {
    if (activeTab !== 'usuarios' || usersLoaded || !isAuthorized) return
    let cancelled = false
    setUsersLoading(true)
    fetchBranchUsers(branchId, { perPage: 15 })
      .then((result) => {
        if (cancelled) return
        setUsers(result.data)
        setUsersLoaded(true)
        setUsersError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setUsersError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setUsersLoading(false)
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [activeTab, isAuthorized, branchId])

  function loadContacts() {
    let cancelled = false
    setContactsLoading(true)
    fetchBranchContacts(branchId, { perPage: 15 })
      .then((result) => {
        if (cancelled) return
        setContacts(result.data)
        setContactsLoaded(true)
        setContactsError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setContactsError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setContactsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }

  useEffect(() => {
    if (activeTab !== 'contactos' || contactsLoaded || !isAuthorized) return
    return loadContacts()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [activeTab, isAuthorized, branchId])

  useEffect(() => {
    if (activeTab !== 'tratamientos' || branchTreatmentsLoaded || !isAuthorized) return
    let cancelled = false
    setBranchTreatmentsLoading(true)
    fetchBranchTreatments({ branchId, perPage: 15 })
      .then((result) => {
        if (cancelled) return
        setBranchTreatments(result.data)
        setBranchTreatmentsLoaded(true)
        setBranchTreatmentsError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setBranchTreatmentsError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setBranchTreatmentsLoading(false)
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [activeTab, isAuthorized, branchId])

  useEffect(() => {
    if (activeTab !== 'auditoria' || activityLoaded || !isAuthorized) return
    let cancelled = false
    setActivityLoading(true)
    fetchBranchActivity(branchId, { perPage: 15 })
      .then((result) => {
        if (cancelled) return
        setActivityEvents(result.data)
        setActivityLoaded(true)
        setActivityError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setActivityError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setActivityLoading(false)
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [activeTab, isAuthorized, branchId])

  async function handleSave(event: React.FormEvent) {
    event.preventDefault()
    if (!branch || branchTypeId === null) return
    setSaveError(null)
    setSaveMessage(null)

    // Se valida aquí y no solo en el backend para señalar cada campo: el 422
    // del servidor llega como un único mensaje en este formulario.
    const errors = branchLocationErrors(location, localities)
    setFieldErrors(errors)
    if (Object.keys(errors).length > 0) return

    setIsSaving(true)
    try {
      const { branch: updated, location_reset: locationReset } = await updateBranch(branch.id, {
        branch_type_id: branchTypeId,
        code: additional.code || undefined,
        name,
        // `null` explícito, no `undefined`: el backend conserva el valor
        // guardado de todo campo ausente del payload, y una localidad vieja
        // chocaría con el municipio nuevo (ver `BranchController::update()`).
        country_id: location.countryId,
        department_id: location.departmentId,
        municipality_id: location.municipalityId,
        locality_id: location.localityId,
        address: location.address || undefined,
        phone: additional.phone || undefined,
        email: additional.email || undefined,
        environmental_license: additional.environmentalLicense || undefined,
        license_expiration_date: additional.licenseExpirationDate || undefined,
        operational_capacity_kg: additional.operationalCapacityKg ? Number(additional.operationalCapacityKg) : undefined,
        operational_capacity_liters: additional.operationalCapacityLiters
          ? Number(additional.operationalCapacityLiters)
          : undefined,
        operational_capacity_m3: additional.operationalCapacityM3 ? Number(additional.operationalCapacityM3) : undefined,
        observations: additional.observations || undefined,
        is_active: isActiveField,
        // Solo se envía al MARCARLA: la principal no se desmarca (se marca
        // otra), así que nunca viaja `false`.
        ...(isPrimaryField && !branch.is_primary ? { is_primary: true as const } : {}),
      })
      // updateBranch() devuelve organization/branch_type recargados pero NO
      // geografía/created_by/updated_by/users_count (ver docblock de
      // AdminBranch en types.ts) -- se preservan los ya cargados de show().
      setBranch((current) =>
        current
          ? {
              ...current,
              ...updated,
              organization: updated.organization ?? current.organization,
              branch_type: updated.branch_type !== undefined ? updated.branch_type : current.branch_type,
              country: current.country,
              department: current.department,
              municipality: current.municipality,
              locality: current.locality,
              created_by: current.created_by,
              updated_by: current.updated_by,
              users_count: current.users_count,
            }
          : current
      )
      // Inactivar la principal la pasa a otra sede (backend): se refleja aquí.
      setIsPrimaryField(updated.is_primary)
      if (locationReset) {
        setGeolocationKey((value) => value + 1)
        setSaveMessage('Cambios guardados. La dirección cambió: la ubicación de la sede vuelve a "Por confirmar".')
      } else {
        setSaveMessage('Cambios guardados.')
      }
    } catch (error) {
      setSaveError(errorMessage(error, 'name'))
    } finally {
      setIsSaving(false)
    }
  }

  async function handleToggleActive() {
    if (!branch) return
    setToggleError(null)
    setIsTogglingActive(true)
    try {
      const { branch: updated } = branch.is_active ? await deactivateBranch(branch.id) : await activateBranch(branch.id)
      setBranch((current) =>
        current
          ? { ...current, is_active: updated.is_active, status: updated.status, is_primary: updated.is_primary }
          : current
      )
      setIsActiveField(updated.is_active)
      setIsPrimaryField(updated.is_primary)
    } catch (error) {
      setToggleError(errorMessage(error, 'branch'))
    } finally {
      setIsTogglingActive(false)
    }
  }

  if (!isAuthorized || isLoading) {
    return (
      <EcoLinkSpinner />
    )
  }

  if (loadError || !branch) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError ?? 'No se encontró la sucursal.'}
      </p>
    )
  }

  return (
    <div className="flex flex-col gap-4">
      <Card className="overflow-hidden py-0">
        <CardHeader className="flex flex-col gap-3 pt-4 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex items-start gap-3">
            <div className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
              {branch.name.charAt(0).toUpperCase() || <Building2 className="size-5" aria-hidden="true" />}
            </div>
            <div>
              <div className="flex flex-wrap items-center gap-2">
                <CardTitle className="text-xl">{branch.name}</CardTitle>
                {branch.branch_type && <Badge variant="outline">{branch.branch_type.name}</Badge>}
              </div>
              <p className="text-sm text-muted-foreground">
                {branch.code ?? '—'} · {branch.organization.legal_name}
              </p>
            </div>
          </div>
          <div className="flex items-center gap-2">
            {/* Sigue a `is_active`, no a `status`: es el único control
                visible de la sede (decisión del usuario, 2026-11-02). */}
            <Badge variant={branch.is_active ? 'default' : 'secondary'}>{branch.is_active ? 'Activa' : 'Inactiva'}</Badge>
            {canReadStorageAreas && hasStorageAreas(branch.organization.business_role_codes) && (
              <>
                <Link href={`/admin/branches/${branch.id}/storage`} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                  Áreas de almacenamiento
                </Link>
                {/* Spec 027 (T018): inventario de la sede (ubicar, trasladar y sacar residuos). */}
                <Link href={`/admin/branches/${branch.id}/storage-inventory`} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                  Inventario
                </Link>
              </>
            )}
            <Button
              variant="outline"
              size="sm"
              onClick={() => infoCardRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
            >
              Editar
            </Button>
            <Button variant="outline" size="sm" disabled={isTogglingActive} onClick={handleToggleActive}>
              {branch.is_active ? 'Inactivar' : 'Activar'}
            </Button>
          </div>
        </CardHeader>
        <CardContent className="pb-4">
          {toggleError && (
            <p className="text-sm text-destructive" role="alert">
              {toggleError}
            </p>
          )}
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-[1fr_360px]">
        <div className="flex flex-col gap-4">
          <form onSubmit={handleSave} className="flex flex-col gap-4" noValidate>
            <Card ref={infoCardRef}>
              <CardHeader>
                <CardTitle className="text-base">Datos básicos</CardTitle>
              </CardHeader>
              <CardContent className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="name" required>
                    Nombre
                  </Label>
                  <Input id="name" aria-required="true" value={name} onChange={(event) => setName(event.target.value)} />
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="branchTypeId" required>Tipo de Sucursal</Label>
                  <Select
                    items={branchTypes.map((type) => ({ value: String(type.id), label: type.name }))}
                    value={branchTypeId !== null ? String(branchTypeId) : null}
                    onValueChange={(value) => setBranchTypeId(value !== null ? Number(value) : null)}
                  >
                    <SelectTrigger id="branchTypeId" aria-required="true">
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
                </div>

                <InfoField label="Organización">{branch.organization.legal_name}</InfoField>
                <InfoField label="Fecha de Creación">
                  {formatDate(branch.created_at)} · {branch.created_by?.username ?? '—'}
                </InfoField>

                {/* Sin select de "Estado": `status` lo deriva el backend de
                    `is_active` (decisión del usuario, 2026-11-02, UX-12
                    abierto) -- la columna queda reservada para una regla
                    futura, ver `BranchController::update()`. */}
                <div className="flex items-center gap-2">
                  <Checkbox
                    id="isActiveField"
                    checked={isActiveField}
                    onCheckedChange={(checked) => setIsActiveField(checked === true)}
                  />
                  <Label htmlFor="isActiveField" className="font-normal">
                    Sucursal activa
                  </Label>
                </div>

                {/* Sucursal principal (decisión del usuario, 2026-11-02): de
                    ella sale la Ciudad Principal de la organización. La
                    principal no se desmarca (se marca otra) y una sede
                    inactiva no puede serlo -- ver `BranchPrimaryService`. */}
                <div className="flex flex-col gap-1">
                  <div className="flex items-center gap-2">
                    <Checkbox
                      id="isPrimaryField"
                      checked={isPrimaryField}
                      disabled={branch.is_primary || !isActiveField}
                      onCheckedChange={(checked) => setIsPrimaryField(checked === true)}
                    />
                    <Label htmlFor="isPrimaryField" className="font-normal">
                      Sucursal principal
                    </Label>
                  </div>
                  {branch.is_primary ? (
                    <p className="text-xs text-muted-foreground">
                      Es la sucursal principal de la organización. Para cambiarla, marca otra sucursal como principal.
                    </p>
                  ) : (
                    !isActiveField && (
                      <p className="text-xs text-muted-foreground">Una sucursal inactiva no puede ser la principal.</p>
                    )
                  )}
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
                <CardTitle className="text-base">Información adicional</CardTitle>
              </CardHeader>
              <CardContent>
                <BranchAdditionalSections
                  values={additional}
                  onChange={(patch) => setAdditional((current) => ({ ...current, ...patch }))}
                  // Misma regla que la creación según los tipos de la
                  // organización dueña. Sin el dato (respuesta vieja), se
                  // muestran: el backend descarta igual lo que no aplique.
                  showsLicenseFields={
                    branch.organization.business_role_codes === undefined ||
                    showsEnvironmentalLicenseFields(branch.organization.business_role_codes)
                  }
                  showsCapacityFields={
                    branch.organization.business_role_codes === undefined ||
                    showsOperationalCapacityFields(branch.organization.business_role_codes)
                  }
                  openSections={openSections}
                  onOpenSectionsChange={setOpenSections}
                />
              </CardContent>
            </Card>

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
            <div className="flex justify-end">
              <Button type="submit" disabled={isSaving}>
                {isSaving ? 'Guardando…' : 'Guardar cambios'}
              </Button>
            </div>
          </form>

          <Card>
            <CardContent>
              <Tabs value={activeTab} onValueChange={(value) => setActiveTab(value as typeof activeTab)}>
                <TabsList>
                  <TabsTrigger value="usuarios">Usuarios</TabsTrigger>
                  <TabsTrigger value="contactos">Contactos</TabsTrigger>
                  {/* Spec 012b (US1): coordenada de la sede. No confundir con Muelles. */}
                  <TabsTrigger value="ubicacion">Ubicación en el mapa</TabsTrigger>
                  {canManageBranchLocations && <TabsTrigger value="muelles">Muelles</TabsTrigger>}
                  {canReadBranchTreatments && <TabsTrigger value="tratamientos">Tratamientos</TabsTrigger>}
                  {/* Spec 005: residuos de la organización con su estado en esta sede. */}
                  {canReadBranchWastes && <TabsTrigger value="residuos">Residuos</TabsTrigger>}
                  <TabsTrigger value="auditoria">Actividad</TabsTrigger>
                </TabsList>

                <TabsContent value="usuarios" className="flex flex-col gap-3 pt-4">
                  {usersError && (
                    <p className="text-sm text-destructive" role="alert">
                      {usersError}
                    </p>
                  )}
                  {usersLoading && !usersLoaded ? (
                    <EcoLinkSpinner />
                  ) : (
                    <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
                      <Table>
                        <TableHeader>
                          <TableRow>
                            <TableHead>Nombre</TableHead>
                            <TableHead>Correo</TableHead>
                            <TableHead>Estado</TableHead>
                          </TableRow>
                        </TableHeader>
                        <TableBody>
                          {users.length === 0 && (
                            <TableRow>
                              <TableCell colSpan={3} className="text-center text-muted-foreground">
                                Esta sucursal no tiene usuarios registrados.
                              </TableCell>
                            </TableRow>
                          )}
                          {users.map((user) => (
                            <TableRow key={user.id}>
                              <TableCell>{user.person?.full_name ?? user.username}</TableCell>
                              <TableCell className="text-muted-foreground">{user.email}</TableCell>
                              <TableCell>
                                <Badge variant={user.status.code === 'ACTIVE' ? 'default' : 'secondary'}>
                                  {user.status.name}
                                </Badge>
                              </TableCell>
                            </TableRow>
                          ))}
                        </TableBody>
                      </Table>
                    </div>
                  )}
                </TabsContent>

                <TabsContent value="contactos" className="pt-4">
                  <OrganizationContactsPanel
                    organizationId={branch.organization.id}
                    contacts={contacts}
                    isLoading={contactsLoading && !contactsLoaded}
                    loadError={contactsError}
                    branches={[]}
                    lockedBranchId={branch.id}
                    onChanged={loadContacts}
                  />
                </TabsContent>

                <TabsContent value="ubicacion" className="pt-4">
                  {activeTab === 'ubicacion' && <BranchGeolocationPanel key={geolocationKey} branchId={branch.id} />}
                </TabsContent>

                {canManageBranchLocations && (
                  <TabsContent value="muelles" className="pt-4">
                    <BranchLocationsPanel branchId={branch.id} />
                  </TabsContent>
                )}

                {canReadBranchTreatments && (
                  <TabsContent value="tratamientos" className="flex flex-col gap-3 pt-4">
                    {branchTreatmentsError && (
                      <p className="text-sm text-destructive" role="alert">
                        {branchTreatmentsError}
                      </p>
                    )}
                    {canCreateBranchTreatments && (
                      <div className="flex justify-end">
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          // Lleva organización Y sede preseleccionadas: sin
                          // ellas el formulario obliga a volver a buscarlas a
                          // mano, que es justo lo que hacía que este paso se
                          // olvidara.
                          onClick={() =>
                            router.push(
                              `/admin/branch-treatments/new?organizationId=${branch.organization.id}&branchId=${branch.id}`
                            )
                          }
                        >
                          + Nuevo Tratamiento
                        </Button>
                      </div>
                    )}
                    {branchTreatmentsLoading && !branchTreatmentsLoaded ? (
                      <EcoLinkSpinner />
                    ) : (
                      <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
                        <Table>
                          <TableHeader>
                            <TableRow>
                              <TableHead>Código</TableHead>
                              <TableHead>Nombre operativo</TableHead>
                              <TableHead>Tratamiento</TableHead>
                              <TableHead>Estado</TableHead>
                            </TableRow>
                          </TableHeader>
                          <TableBody>
                            {branchTreatments.length === 0 && (
                              <TableRow>
                                <TableCell colSpan={4} className="text-center text-muted-foreground">
                                  Esta sucursal no tiene tratamientos registrados.
                                </TableCell>
                              </TableRow>
                            )}
                            {branchTreatments.map((branchTreatment) => (
                              <TableRow key={branchTreatment.id}>
                                <TableCell>{branchTreatment.internal_code ?? '—'}</TableCell>
                                <TableCell>{branchTreatment.operational_name ?? '—'}</TableCell>
                                <TableCell>{branchTreatment.treatment?.name ?? '—'}</TableCell>
                                <TableCell className="text-muted-foreground">
                                  {branchTreatment.is_active ? 'Activo' : 'Inactivo'}
                                </TableCell>
                              </TableRow>
                            ))}
                          </TableBody>
                        </Table>
                      </div>
                    )}
                  </TabsContent>
                )}

                {canReadBranchWastes && (
                  <TabsContent value="residuos" className="pt-4">
                    <BranchWastesPanel branchId={branch.id} />
                  </TabsContent>
                )}

                <TabsContent value="auditoria" className="flex flex-col gap-3 pt-4">
                  {activityError && (
                    <p className="text-sm text-destructive" role="alert">
                      {activityError}
                    </p>
                  )}
                  {activityLoading && activityEvents.length === 0 && !activityLoaded ? (
                    <EcoLinkSpinner />
                  ) : activityEvents.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Sin actividad registrada.</p>
                  ) : (
                    <ol className="flex flex-col gap-4 border-l border-border pl-4">
                      {activityEvents.map((event, index) => (
                        <li key={`${event.created_at}-${index}`} className="relative">
                          <span className="absolute -left-[21px] top-1 size-2.5 rounded-full bg-primary" aria-hidden="true" />
                          <p className="text-sm">{event.description}</p>
                          <p className="text-xs text-muted-foreground">
                            {formatDate(event.created_at)}
                            {event.actor ? ` · ${event.actor.username}` : ''}
                          </p>
                        </li>
                      ))}
                    </ol>
                  )}
                </TabsContent>
              </Tabs>
            </CardContent>
          </Card>
        </div>

        <div className="flex flex-col gap-4">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Resumen</CardTitle>
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-3">
              <MetricTile label="Usuarios" value={String(branch.users_count)} />
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  )
}
