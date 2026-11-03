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
  createOrganization,
  fetchBusinessRoles,
  fetchCountries,
  fetchOrganizationStatuses,
  type AdminBusinessRole,
  type AdminCountry,
  type AdminOrganizationStatusOption,
} from 'app/features/admin/api'
import { GESTOR_OPERATING_MODE_LABEL, gestorOperatingModeHint } from 'app/features/admin/gestorOperatingMode'
import { TAX_ID_TYPES } from 'app/features/admin/organizationCatalogs'
import { createOrganizationSchema } from 'app/features/admin/schemas'
import { useRequireAuth } from 'app/provider/auth'
import {
  isoDate,
  OrganizationAdditionalSections,
  sectionsWithErrors,
  type OrganizationAdditionalErrors,
  type OrganizationAdditionalValues,
  type OrganizationSection,
} from './OrganizationAdditionalSections'
import { OrganizationQuickSelect } from './OrganizationQuickSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

type FieldErrors = OrganizationAdditionalErrors &
  Partial<Record<'legalName' | 'taxId' | 'taxIdType' | 'email' | 'businessRoleIds', string>>

function oneYearFromToday(): string {
  const date = new Date()
  date.setFullYear(date.getFullYear() + 1)
  return isoDate(date)
}

// Formulario de creación (POST /api/admin/organizations), simplificado
// (decisión del usuario, 2026-11-02): a la vista solo lo que el usuario TIENE
// que decidir -- "Tipo de Organización" (RN-003) y "Datos básicos" (razón
// social, identificación, correo). Todo lo demás va en "Información adicional":
// un acordeón de secciones compartido con el detalle
// (OrganizationAdditionalSections.tsx), todas cerradas al entrar, cada una con
// el resumen de lo que va a guardar -- los valores por defecto (estado,
// fechas comerciales, configuración regional) no se guardan a ciegas. Sin
// campo de logo (diferido, sin infraestructura de archivos aún). Pantalla
// EXCLUSIVA de platform staff, mismo gate que OrganizationsListScreen.tsx.
export function CreateOrganizationForm() {
  const router = useRouter()
  const { isAuthorized } = useRequireAuth(undefined, { requirePlatformStaff: true })

  const [countries, setCountries] = useState<AdminCountry[]>([])
  const [businessRoles, setBusinessRoles] = useState<AdminBusinessRole[]>([])
  const [organizationStatuses, setOrganizationStatuses] = useState<AdminOrganizationStatusOption[]>([])
  const [catalogsLoading, setCatalogsLoading] = useState(true)
  const [catalogsError, setCatalogsError] = useState<string | null>(null)

  // Datos básicos
  const [legalName, setLegalName] = useState('')
  const [taxId, setTaxId] = useState('')
  const [taxIdType, setTaxIdType] = useState<string>(TAX_ID_TYPES[0])
  const [email, setEmail] = useState('')

  // Información adicional. Valores por defecto (decisión del usuario,
  // 2026-11-02): cliente desde hoy, contrato por un año, Bogotá/COP. El estado
  // (ACTIVA) y el país (Colombia) se fijan cuando cargan sus catálogos.
  const [additional, setAdditional] = useState<OrganizationAdditionalValues>(() => ({
    tradeName: '',
    companySize: '',
    employeeCount: '',
    phone: '',
    billingEmail: '',
    supportEmail: '',
    website: '',
    customerSince: isoDate(new Date()),
    contractExpirationDate: oneYearFromToday(),
    riskLevel: null,
    organizationStatusId: null,
    economicActivityCode: '',
    economicActivityName: '',
    environmentalAuthority: '',
    environmentalRegistration: '',
    countryCode: '',
    timezone: 'America/Bogota',
    currencyCode: 'COP',
    storageQuotaGb: '',
    customFieldsEnabled: true,
    observations: '',
  }))
  const [parentOrganizationId, setParentOrganizationId] = useState<number | null>(null)
  const [parentOrganizationLabel, setParentOrganizationLabel] = useState<string | null>(null)
  const [openSections, setOpenSections] = useState<OrganizationSection[]>([])

  // Tipo de organización
  const [businessRoleIds, setBusinessRoleIds] = useState<number[]>([])
  // Arranca en `true` -- el Gestor que opera aquí es la vía normal, "de
  // referencia" es la excepción. Ver `gestorOperatingMode.ts`.
  const [gestorOperatesInPlatform, setGestorOperatesInPlatform] = useState(true)

  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)

  function updateAdditional(patch: Partial<OrganizationAdditionalValues>) {
    setAdditional((current) => ({ ...current, ...patch }))
  }

  useEffect(() => {
    if (!isAuthorized) return
    fetchCountries({ perPage: 300, status: 'active' })
      .then((result) => {
        setCountries(result.data)
        // Punto 3 del lote de correcciones -- Colombia por defecto,
        // buscada explícitamente por `iso_code === 'CO'` (no el primero
        // del array, que dependía del orden devuelto por el backend).
        // Fallback al primero del catálogo si Colombia no viniera en la
        // respuesta, para no romper el formulario.
        setAdditional((current) => ({
          ...current,
          countryCode:
            current.countryCode ||
            result.data.find((c) => c.iso_code === 'CO')?.iso_code ||
            result.data[0]?.iso_code ||
            '',
        }))
      })
      .catch(() => setCountries([]))
  }, [isAuthorized])

  // Catálogos "Tipo de Organización" (business_roles) y "Estado"
  // (organization_statuses). Solo `active_only=1` aquí: un formulario de
  // CREACIÓN no tiene ningún motivo para ofrecer un estado/tipo ya
  // desactivado como opción nueva (a diferencia de OrganizationDetailScreen.
  // tsx, que sí necesita poder seguir mostrando un valor ya asignado aunque
  // se haya desactivado después). A diferencia del catálogo de países
  // (best-effort, un fallo no bloquea nada), `organization_status_id` es
  // `required` en el backend -- un fallo aquí SÍ debe impedir el envío
  // (ver catalogsError/deshabilitado del botón "Crear Organización" abajo).
  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    setCatalogsLoading(true)
    Promise.all([fetchBusinessRoles({ activeOnly: true }), fetchOrganizationStatuses({ activeOnly: true })])
      .then(([businessRolesResult, statusesResult]) => {
        if (cancelled) return
        setBusinessRoles(businessRolesResult.data)
        setOrganizationStatuses(statusesResult.data)
        // ACTIVA por defecto (decisión del usuario, 2026-11-02) -- no el
        // estado `is_initial` del catálogo (PROSPECTO).
        setAdditional((current) => ({
          ...current,
          organizationStatusId:
            current.organizationStatusId ??
            statusesResult.data.find((status) => status.code === 'ACT')?.id ??
            statusesResult.data[0]?.id ??
            null,
        }))
        setCatalogsError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setCatalogsError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setCatalogsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  function toggleBusinessRole(roleId: number) {
    setBusinessRoleIds((current) => (current.includes(roleId) ? current.filter((id) => id !== roleId) : [...current, roleId]))
  }

  // La marca operativo/referencia solo significa algo para quien trata
  // residuos, así que el interruptor solo aparece si hay un tipo marcado con
  // esa capacidad -- se resuelve por el flag, no por el código del rol, igual
  // que en el backend.
  const treatsWaste = businessRoles.some((role) => role.can_treat_waste && businessRoleIds.includes(role.id))

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    setFormError(null)

    const parsed = createOrganizationSchema.safeParse({
      legalName,
      tradeName: additional.tradeName,
      taxId,
      taxIdType,
      companySize: additional.companySize,
      employeeCount: additional.employeeCount ? Number(additional.employeeCount) : undefined,
      parentOrganizationId: parentOrganizationId ?? undefined,
      customerSince: additional.customerSince,
      economicActivityCode: additional.economicActivityCode,
      economicActivityName: additional.economicActivityName,
      email,
      billingEmail: additional.billingEmail,
      supportEmail: additional.supportEmail,
      phone: additional.phone,
      website: additional.website,
      environmentalAuthority: additional.environmentalAuthority,
      environmentalRegistration: additional.environmentalRegistration,
      riskLevel: additional.riskLevel ?? undefined,
      contractExpirationDate: additional.contractExpirationDate,
      // `?? 0` -- fuerza el mensaje amigable "Selecciona un estado." de
      // `createOrganizationSchema` en vez de un error de tipo genérico si el
      // catálogo todavía no cargó o falló (el botón de envío ya lo evita).
      organizationStatusId: additional.organizationStatusId ?? 0,
      timezone: additional.timezone,
      countryCode: additional.countryCode,
      currencyCode: additional.currencyCode,
      storageQuotaGb: additional.storageQuotaGb ? Number(additional.storageQuotaGb) : undefined,
      customFieldsEnabled: additional.customFieldsEnabled,
      observations: additional.observations,
      businessRoleIds,
      gestorOperatesInPlatform,
    })

    if (!parsed.success) {
      const errors: FieldErrors = {}
      for (const issue of parsed.error.issues) {
        const key = issue.path[0] as keyof FieldErrors
        errors[key] ??= issue.message
      }
      setFieldErrors(errors)
      // Una sección con errores se abre para mostrarlos, sin cerrar las que
      // el usuario ya tenía abiertas.
      const withErrors = sectionsWithErrors(errors)
      if (withErrors.length > 0) {
        setOpenSections((current) => [...current, ...withErrors.filter((section) => !current.includes(section))])
      }
      return
    }

    setFieldErrors({})
    setIsSubmitting(true)
    try {
      const { organization: created } = await createOrganization({
        legal_name: parsed.data.legalName,
        trade_name: parsed.data.tradeName || undefined,
        tax_id: parsed.data.taxId,
        tax_id_type: parsed.data.taxIdType,
        company_size: parsed.data.companySize || undefined,
        employee_count: parsed.data.employeeCount,
        parent_organization_id: parsed.data.parentOrganizationId,
        customer_since: parsed.data.customerSince || undefined,
        economic_activity_code: parsed.data.economicActivityCode || undefined,
        economic_activity_name: parsed.data.economicActivityName || undefined,
        email: parsed.data.email || undefined,
        billing_email: parsed.data.billingEmail || undefined,
        support_email: parsed.data.supportEmail || undefined,
        phone: parsed.data.phone || undefined,
        website: parsed.data.website || undefined,
        environmental_authority: parsed.data.environmentalAuthority || undefined,
        environmental_registration: parsed.data.environmentalRegistration || undefined,
        risk_level: parsed.data.riskLevel,
        contract_expiration_date: parsed.data.contractExpirationDate || undefined,
        organization_status_id: parsed.data.organizationStatusId,
        timezone: parsed.data.timezone,
        country_code: parsed.data.countryCode,
        currency_code: parsed.data.currencyCode,
        storage_quota_gb: parsed.data.storageQuotaGb,
        custom_fields_enabled: parsed.data.customFieldsEnabled,
        observations: parsed.data.observations || undefined,
        business_role_ids: parsed.data.businessRoleIds,
        // Solo se manda si algún tipo marcado trata residuos: para el resto la
        // marca no significa nada y el backend la ignoraría igual, pero así el
        // payload tampoco insinúa una decisión que nadie tomó.
        gestor_operates_in_platform: treatsWaste ? parsed.data.gestorOperatesInPlatform : undefined,
      })
      router.push(`/admin/organizations/${created.id}`)
    } catch (error) {
      if (error instanceof ApiValidationError) {
        setFormError(error.firstError('tax_id') ?? error.firstError('legal_name') ?? error.message)
      } else {
        setFormError(error instanceof Error ? error.message : 'Error inesperado.')
      }
    } finally {
      setIsSubmitting(false)
    }
  }

  if (!isAuthorized) {
    return <EcoLinkSpinner />
  }

  return (
    <form onSubmit={handleSubmit} className="flex w-full max-w-3xl flex-col gap-4" noValidate>
      <Card>
        <CardHeader>
          {/* RN-003: al menos un tipo es obligatorio. Es un grupo de casillas,
              sin <Label> propio que marcar: el `*` va en el título, oculto a
              lectores de pantalla (el grupo no admite `aria-required`; el
              error de validación es lo que se anuncia). */}
          <CardTitle className="text-base">
            <span>Tipo de Organización</span>
            <span aria-hidden="true" data-testid="business-roles-required-mark" className="ml-0.5 text-destructive">
              *
            </span>
          </CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          <div className="grid grid-cols-1 gap-2 sm:grid-cols-3" role="group" aria-label="Tipo de Organización">
            {catalogsLoading && businessRoles.length === 0 && <EcoLinkSpinner />}
            {businessRoles.map((role) => (
              <div key={role.id} className="flex items-center gap-2">
                <Checkbox
                  id={`business-role-${role.id}`}
                  checked={businessRoleIds.includes(role.id)}
                  onCheckedChange={() => toggleBusinessRole(role.id)}
                />
                <Label htmlFor={`business-role-${role.id}`} className="font-normal">
                  {role.name}
                </Label>
              </div>
            ))}
          </div>

          {/* Decidir la marca AQUÍ y no solo en el detalle (2026-08-18):
              antes todo Gestor nacía operativo por el DEFAULT de la columna,
              y marcarlo "de referencia" exigía un segundo paso que, al
              olvidarse, fallaba en silencio -- no aparecía en el selector de
              asignación delegada, y encima se le podían pedir evaluaciones
              que nadie iba a atender. */}
          {treatsWaste && (
            <div className="flex flex-col gap-2 rounded-lg border border-border p-3">
              <div className="flex items-center gap-2">
                <Checkbox
                  id="gestorOperatesInPlatform"
                  checked={gestorOperatesInPlatform}
                  onCheckedChange={(checked) => setGestorOperatesInPlatform(checked === true)}
                />
                <Label htmlFor="gestorOperatesInPlatform" className="font-normal">
                  {GESTOR_OPERATING_MODE_LABEL}
                </Label>
              </div>
              <p className="text-xs text-muted-foreground">{gestorOperatingModeHint(gestorOperatesInPlatform)}</p>
            </div>
          )}
          {fieldErrors.businessRoleIds && (
            <p className="text-xs text-destructive" role="alert">
              {fieldErrors.businessRoleIds}
            </p>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Datos básicos</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="legalName" required>Razón Social</Label>
            <Input
              id="legalName"
              aria-required="true"
              value={legalName}
              onChange={(event) => setLegalName(event.target.value)}
              aria-invalid={Boolean(fieldErrors.legalName)}
            />
            {fieldErrors.legalName && (
              <p className="text-xs text-destructive" role="alert">
                {fieldErrors.legalName}
              </p>
            )}
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-[1fr_auto]">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="taxId" required>NIT / Identificación Tributaria</Label>
              <Input
                id="taxId"
                aria-required="true"
                value={taxId}
                onChange={(event) => setTaxId(event.target.value)}
                aria-invalid={Boolean(fieldErrors.taxId)}
              />
              {fieldErrors.taxId && (
                <p className="text-xs text-destructive" role="alert">
                  {fieldErrors.taxId}
                </p>
              )}
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="taxIdType" required>Tipo de Identificación</Label>
              <Select
                items={TAX_ID_TYPES.map((v) => ({ value: v, label: v }))}
                value={taxIdType}
                onValueChange={(v) => setTaxIdType(v as string)}
              >
                <SelectTrigger id="taxIdType" aria-required="true" className="w-full sm:w-40">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {TAX_ID_TYPES.map((option) => (
                    <SelectItem key={option} value={option}>
                      {option}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <p className="text-xs text-muted-foreground">No se puede modificar después.</p>
            </div>
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="email" required>Correo Electrónico</Label>
              <Input
                id="email"
                aria-required="true"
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
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Información adicional</CardTitle>
        </CardHeader>
        <CardContent>
          <OrganizationAdditionalSections
            values={additional}
            onChange={updateAdditional}
            errors={fieldErrors}
            countries={countries}
            organizationStatuses={organizationStatuses}
            statusesLoading={catalogsLoading}
            openSections={openSections}
            onOpenSectionsChange={setOpenSections}
            parentOrganizationField={
              // Punto 2 del lote de correcciones -- OrganizationQuickSelect
              // (carga completa al montar, filtra en memoria) en vez de
              // OrganizationSearchSelect (debounce + red por tecla).
              <OrganizationQuickSelect
                label="Organización Matriz"
                htmlId="parentOrganization"
                selectedId={parentOrganizationId}
                selectedLabel={parentOrganizationLabel}
                onSelect={(result) => {
                  setParentOrganizationId(result.id)
                  setParentOrganizationLabel(`${result.legal_name} (${result.tax_id})`)
                }}
                onClear={() => {
                  setParentOrganizationId(null)
                  setParentOrganizationLabel(null)
                }}
              />
            }
          />
        </CardContent>
      </Card>

      {catalogsError && (
        <p className="text-sm text-destructive" role="alert" aria-live="polite">
          No se pudieron cargar los catálogos de Tipo de Organización/Estado: {catalogsError}
        </p>
      )}

      {formError && (
        <p className="text-sm text-destructive" role="alert" aria-live="polite">
          {formError}
        </p>
      )}

      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={() => router.push('/admin/organizations')}>
          Cancelar
        </Button>
        <Button type="submit" disabled={isSubmitting || catalogsLoading || additional.organizationStatusId === null}>
          {isSubmitting ? 'Creando…' : 'Crear Organización'}
        </Button>
      </div>
    </form>
  )
}
