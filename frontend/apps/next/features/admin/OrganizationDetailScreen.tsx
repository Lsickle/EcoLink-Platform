'use client'

import { useEffect, useMemo, useRef, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Building2, Star } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { cn } from '@/lib/utils'
import {
  ApiValidationError,
  activateOrganization,
  assignBusinessRoleToOrganization,
  deactivateOrganization,
  fetchBusinessRoles,
  fetchCountries,
  fetchOrganization,
  fetchOrganizationActivity,
  fetchOrganizationBranches,
  fetchOrganizationContacts,
  fetchOrganizationStatuses,
  fetchOrganizationUsers,
  revokeBusinessRoleFromOrganization,
  setOrganizationGestorOperatingMode,
  setBranchPrimary,
  setPrimaryBusinessRoleForOrganization,
  updateOrganization,
  type AdminBusinessRole,
  type AdminCountry,
  type AdminOrganizationContact,
  type AdminOrganizationDetail,
  type AdminOrganizationStatusOption,
  type AdminUser,
  type OrganizationBranch,
  type RiskLevel,
  type RoleActivityEvent,
} from 'app/features/admin/api'
import { UnloadToleranceField } from './UnloadToleranceField'
import { GESTOR_OPERATING_MODE_LABEL, gestorOperatingModeHint } from 'app/features/admin/gestorOperatingMode'
import {
  RISK_LEVEL_BAR_CLASSES,
  RISK_LEVEL_CLASSES,
  RISK_LEVEL_LABELS,
  normalizeOptionalRiskLevel,
} from 'app/features/admin/riskLevel'
import { formatDate } from 'app/features/admin/formatDate'
import { formatTaxId } from 'app/features/admin/taxId'
import { useRequireAuth } from 'app/provider/auth'
import { OrganizationContactsPanel } from './OrganizationContactsPanel'
import {
  OrganizationAdditionalSections,
  type OrganizationAdditionalValues,
  type OrganizationSection,
} from './OrganizationAdditionalSections'
import { OrganizationSearchSelect } from './OrganizationSearchSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

const RISK_LEVEL_ORDER: RiskLevel[] = ['bajo', 'medio', 'alto', 'critico']

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function statusBadgeStyle(colorHex: string | null): React.CSSProperties {
  if (!colorHex) return {}
  return { backgroundColor: `${colorHex}26`, color: colorHex }
}

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-1.5">
      <span className="text-sm font-medium">{label}</span>
      <div className="text-sm text-muted-foreground">{children}</div>
    </div>
  )
}

function MetricTile({ label, value, className }: { label: string; value: string; className?: string }) {
  return (
    <div className={cn('flex flex-col gap-1 rounded-lg border border-border p-3', className)}>
      <span className="text-xs text-muted-foreground">{label}</span>
      <span className="text-lg font-semibold">{value}</span>
    </div>
  )
}

// Checklist de alta de un Gestor DE REFERENCIA (2026-08-18).
//
// Un Gestor de referencia no tiene usuarios aquí: todo su registro lo hace
// EcoLink, y son cuatro pasos repartidos en pantallas distintas. Cuando alguno
// faltaba, nada lo decía -- el alta a medias solo se descubría del OTRO lado,
// cuando un Subgestor abría el selector de asignación delegada y salía vacío.
//
// Solo aparece mientras falte algo, y solo para Gestores de referencia: a un
// Gestor operativo estos tres requisitos no le aplican (sus propios usuarios
// registran sus sedes y tratamientos).
function ReferenceGestorSetupChecklist({
  organization,
  onNavigate,
}: {
  organization: AdminOrganizationDetail
  onNavigate: (href: string) => void
}) {
  if (organization.gestor_operates_in_platform !== false) return null

  const steps = [
    {
      done: organization.branches_count > 0,
      label: 'Sede registrada',
      hint: 'Un tratamiento siempre cuelga de una sede.',
      action: `/admin/branches/new?organizationId=${organization.id}`,
      cta: 'Registrar sede',
    },
    {
      done: organization.branch_treatments_count > 0,
      label: 'Tratamiento registrado',
      hint: 'Sin tratamiento no hay qué asignarle a un residuo.',
      action: `/admin/branch-treatments/new?organizationId=${organization.id}`,
      cta: 'Registrar tratamiento',
    },
    {
      done: organization.linked_subgestores_count > 0,
      label: 'Subgestor vinculado',
      hint: 'Es quien registra aquí las evaluaciones que este Gestor resuelve en su plataforma.',
      action: '/admin/subgestor-gestor-relationships',
      cta: 'Vincular Subgestor',
    },
  ]

  const pending = steps.filter((step) => !step.done)
  if (pending.length === 0) return null

  return (
    <Card>
      <CardHeader>
        <CardTitle className="text-base">Faltan pasos para poder usar este Gestor</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-3">
        <p className="text-xs text-muted-foreground">
          No tiene usuarios en EcoLink, así que su registro lo completa el staff de la plataforma. Hasta que estos pasos
          estén, ningún Subgestor podrá registrarle una asignación delegada.
        </p>
        <ul className="flex flex-col gap-2">
          {steps.map((step) => (
            <li key={step.label} className="flex flex-wrap items-center gap-2 rounded-lg border border-border p-3">
              <span aria-hidden="true" className={step.done ? 'text-emerald-600' : 'text-muted-foreground'}>
                {step.done ? '✓' : '○'}
              </span>
              <span className="flex flex-col">
                <span className="text-sm font-medium">
                  {step.label}
                  {/* El estado va en el texto, no solo en el ícono: un lector de
                      pantalla no anuncia el `aria-hidden` de arriba. */}
                  <span className="sr-only">{step.done ? ' (completado)' : ' (pendiente)'}</span>
                </span>
                <span className="text-xs text-muted-foreground">{step.hint}</span>
              </span>
              {!step.done && (
                <Button type="button" variant="outline" size="sm" className="ml-auto" onClick={() => onNavigate(step.action)}>
                  {step.cta}
                </Button>
              )}
            </li>
          ))}
        </ul>
      </CardContent>
    </Card>
  )
}

// CU "CRUD de Organizaciones vs. Figma" -- pantalla de detalle, EXCLUSIVA de
// platform staff (mismo gate que OrganizationsListScreen.tsx). Header con
// badges reales de Estado/Tipo(s) + Activar/Inactivar, card "Información
// General" SIEMPRE editable inline (mismo criterio ya documentado en
// RoleDetailScreen.tsx/UserDetailScreen.tsx: no existe un "modo edición"
// separado en este proyecto -- el botón "Editar" del header hace scroll
// hacia el formulario en vez de togglear un modo que no existe en ningún
// otro lado del código), sección "Tipos de Organización" con checkboxes
// assign/revoke, sidebar "Resumen" (Sedes/Contactos/Usuarios reales +
// barra de Nivel de Riesgo), Tabs Sedes/Contactos/Usuarios/Actividad con
// carga perezosa (mismo patrón de guarda de carrera ya documentado en
// RoleDetailScreen.tsx -- `xLoaded` se lee pero deliberadamente se omite
// de las dependencias del efecto, ver comentario ahí).
export function OrganizationDetailScreen({ organizationId }: { organizationId: number | string }) {
  const router = useRouter()
  // `user` se toma de aquí (useRequireAuth ya envuelve useAuth() y expone el
  // mismo `AuthUser`) en vez de importar useAuth() aparte -- esta pantalla
  // ya está gateada por completo a `is_platform_staff` (ver
  // `requirePlatformStaff: true` abajo), así que el chequeo en el botón de
  // abajo es en la práctica siempre verdadero; se deja explícito de todos
  // modos por si ese gate cambiara en el futuro.
  const { isAuthorized, user } = useRequireAuth(undefined, { requirePlatformStaff: true })
  const [organization, setOrganization] = useState<AdminOrganizationDetail | null>(null)
  const [countries, setCountries] = useState<AdminCountry[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const infoCardRef = useRef<HTMLDivElement | null>(null)

  // Formulario de edición (sección "Información General")
  const [legalName, setLegalName] = useState('')
  const [email, setEmail] = useState('')
  // Secciones de "Información adicional", compartidas con el formulario de
  // creación (OrganizationAdditionalSections.tsx, decisión del usuario,
  // 2026-11-02). Se hidratan desde la organización al cargar.
  const [additional, setAdditional] = useState<OrganizationAdditionalValues>({
    tradeName: '',
    companySize: '',
    employeeCount: '',
    phone: '',
    billingEmail: '',
    supportEmail: '',
    website: '',
    customerSince: '',
    contractExpirationDate: '',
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
  })
  const [openSections, setOpenSections] = useState<OrganizationSection[]>([])
  // Sobreescrito SIEMPRE por `org.organization_status_id` en cuanto
  // fetchOrganization() resuelve (ver efecto de carga abajo) -- el `0`
  // inicial nunca se renderiza (la pantalla muestra "Cargando…" hasta
  // entonces), a diferencia de CreateOrganizationForm.tsx (sin una
  // organización ya cargada de la cual tomar el default).
  const [organizationStatuses, setOrganizationStatuses] = useState<AdminOrganizationStatusOption[]>([])
  const [businessRoles, setBusinessRoles] = useState<AdminBusinessRole[]>([])
  const [businessRolesError, setBusinessRolesError] = useState<string | null>(null)
  const [isActiveField, setIsActiveField] = useState(true)
  const [parentOrganizationId, setParentOrganizationId] = useState<number | null>(null)
  const [parentOrganizationLabel, setParentOrganizationLabel] = useState<string | null>(null)

  const [saveError, setSaveError] = useState<string | null>(null)
  const [saveMessage, setSaveMessage] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  const [isTogglingActive, setIsTogglingActive] = useState(false)
  const [toggleError, setToggleError] = useState<string | null>(null)

  const [businessRoleError, setBusinessRoleError] = useState<string | null>(null)
  const [isSavingOperatingMode, setIsSavingOperatingMode] = useState(false)
  const [busyBusinessRoleId, setBusyBusinessRoleId] = useState<number | null>(null)
  // Tipo de Organización Primario (2026-09-28) -- estado propio, separado de
  // `busyBusinessRoleId`/`businessRoleError` (assign/revoke) porque son dos
  // acciones distintas que pueden estar en curso sobre filas distintas al
  // mismo tiempo.
  const [primaryBusinessRoleError, setPrimaryBusinessRoleError] = useState<string | null>(null)
  const [busyPrimaryBusinessRoleId, setBusyPrimaryBusinessRoleId] = useState<number | null>(null)

  const [activeTab, setActiveTab] = useState<'sedes' | 'contactos' | 'usuarios' | 'auditoria'>('sedes')

  const [branches, setBranches] = useState<OrganizationBranch[]>([])
  const [branchesLoaded, setBranchesLoaded] = useState(false)
  const [branchesLoading, setBranchesLoading] = useState(false)
  const [branchesError, setBranchesError] = useState<string | null>(null)
  const [busyPrimaryBranchId, setBusyPrimaryBranchId] = useState<number | null>(null)

  const [contacts, setContacts] = useState<AdminOrganizationContact[]>([])
  const [contactsLoaded, setContactsLoaded] = useState(false)
  const [contactsLoading, setContactsLoading] = useState(false)
  const [contactsError, setContactsError] = useState<string | null>(null)
  // Sedes de ESTA organización, para poblar el selector "Sede" del panel de
  // Contactos y resolver el nombre en su columna "Sede" -- carga aparte de
  // `branches` (tab Sedes, paginado a 15) para no depender de que ese tab ya
  // se haya abierto: perPage alto porque el propósito aquí es una lista
  // completa para un <Select>, no una tabla paginada.
  const [contactBranchOptions, setContactBranchOptions] = useState<OrganizationBranch[]>([])

  const [users, setUsers] = useState<AdminUser[]>([])
  const [usersLoaded, setUsersLoaded] = useState(false)
  const [usersLoading, setUsersLoading] = useState(false)
  const [usersError, setUsersError] = useState<string | null>(null)

  const [activityEvents, setActivityEvents] = useState<RoleActivityEvent[]>([])
  const [activityLoaded, setActivityLoaded] = useState(false)
  const [activityLoading, setActivityLoading] = useState(false)
  const [activityError, setActivityError] = useState<string | null>(null)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    // `fetchOrganizationStatuses()` SIN `activeOnly` -- a diferencia del
    // filtro de OrganizationsListScreen.tsx, aquí el Select "Estado" debe
    // seguir mostrando el estado YA ASIGNADO a esta organización aunque ese
    // estado se haya desactivado después (si se filtrara solo activos, el
    // valor actual podría quedar fuera de las opciones del Select).
    Promise.all([
      fetchOrganization(organizationId),
      fetchCountries({ perPage: 300, status: 'active' }),
      fetchOrganizationStatuses(),
    ])
      .then(([orgResult, countriesResult, statusesResult]) => {
        if (cancelled) return
        const org = orgResult.organization
        setOrganization(org)
        setCountries(countriesResult.data)
        setOrganizationStatuses(statusesResult.data)
        setLegalName(org.legal_name)
        setEmail(org.email ?? '')
        setAdditional({
          tradeName: org.trade_name ?? '',
          companySize: org.company_size ?? '',
          employeeCount: org.employee_count != null ? String(org.employee_count) : '',
          phone: org.phone ?? '',
          billingEmail: org.billing_email ?? '',
          supportEmail: org.support_email ?? '',
          website: org.website ?? '',
          // `type="date"` exige AAAA-MM-DD; el backend puede devolver la fecha
          // con hora.
          customerSince: org.customer_since?.slice(0, 10) ?? '',
          contractExpirationDate: org.contract_expiration_date?.slice(0, 10) ?? '',
          riskLevel: normalizeOptionalRiskLevel(org.risk_level),
          organizationStatusId: org.organization_status_id,
          economicActivityCode: org.economic_activity_code ?? '',
          economicActivityName: org.economic_activity_name ?? '',
          environmentalAuthority: org.environmental_authority ?? '',
          environmentalRegistration: org.environmental_registration ?? '',
          countryCode: org.country_code,
          timezone: org.timezone,
          currencyCode: org.currency_code,
          storageQuotaGb: org.storage_quota_gb != null ? String(org.storage_quota_gb) : '',
          customFieldsEnabled: org.custom_fields_enabled,
          observations: org.observations ?? '',
        })
        setIsActiveField(org.is_active)
        setParentOrganizationId(org.parent_organization_id)
        setParentOrganizationLabel(org.parent_organization_id ? `Organización #${org.parent_organization_id}` : null)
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
  }, [isAuthorized, organizationId])

  // Catálogo "Tipos de Organización" (business_roles) -- cierra el gap que
  // antes resolvía BUSINESS_ROLES_FALLBACK (ver organizationCatalogs.ts). A
  // diferencia de organization-statuses (bloqueante para el Select "Estado"
  // del form), este catálogo solo alimenta la sección de checkboxes de más
  // abajo -- un fallo aquí no debe bloquear el resto de la pantalla (mismo
  // criterio que fetchDepartments()/fetchBusinessRoles() en
  // OrganizationsListScreen.tsx), pero SÍ se muestra el error para que el
  // usuario sepa por qué la lista de checkboxes está vacía.
  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    // Sin `activeOnly` por el mismo motivo que organization-statuses arriba
    // -- un business_role ya asignado (aunque se haya desactivado después)
    // debe seguir apareciendo marcado en la lista.
    fetchBusinessRoles()
      .then((result) => {
        if (cancelled) return
        setBusinessRoles(result.data)
      })
      .catch((error) => {
        if (cancelled) return
        setBusinessRolesError(error instanceof Error ? error.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized])

  useEffect(() => {
    if (activeTab !== 'sedes' || branchesLoaded || !isAuthorized) return
    let cancelled = false
    setBranchesLoading(true)
    fetchOrganizationBranches(organizationId, { perPage: 15 })
      .then((result) => {
        if (cancelled) return
        setBranches(result.data)
        setBranchesLoaded(true)
        setBranchesError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setBranchesError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setBranchesLoading(false)
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- ver comentario del docblock (mismo patrón que RoleDetailScreen.tsx)
  }, [activeTab, isAuthorized, organizationId])

  function loadContacts() {
    let cancelled = false
    setContactsLoading(true)
    Promise.all([
      fetchOrganizationContacts(organizationId, { perPage: 15 }),
      fetchOrganizationBranches(organizationId, { perPage: 100 }),
    ])
      .then(([contactsResult, branchesResult]) => {
        if (cancelled) return
        setContacts(contactsResult.data)
        setContactBranchOptions(branchesResult.data)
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
  }, [activeTab, isAuthorized, organizationId])

  useEffect(() => {
    if (activeTab !== 'usuarios' || usersLoaded || !isAuthorized) return
    let cancelled = false
    setUsersLoading(true)
    fetchOrganizationUsers(organizationId, { perPage: 15 })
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
  }, [activeTab, isAuthorized, organizationId])

  useEffect(() => {
    if (activeTab !== 'auditoria' || activityLoaded || !isAuthorized) return
    let cancelled = false
    setActivityLoading(true)
    fetchOrganizationActivity(organizationId, { perPage: 15 })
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
  }, [activeTab, isAuthorized, organizationId])

  const assignedBusinessRoleNames = useMemo(() => new Set(organization?.type ?? []), [organization])
  // Spec 015 (contracts §3): la tolerancia aplica al rol que trata residuos y
  // al rol SUBGESTOR (`UnloadTolerance::roleAccepts()`), solo si están asignados.
  const treatingBusinessRole = businessRoles.find((role) => role.can_treat_waste && assignedBusinessRoleNames.has(role.name)) ?? null
  const subgestorBusinessRole = businessRoles.find((role) => role.code === 'SUBGESTOR' && assignedBusinessRoleNames.has(role.name)) ?? null

  async function handleSave(event: React.FormEvent) {
    event.preventDefault()
    if (!organization) return
    setSaveError(null)
    setSaveMessage(null)
    setIsSaving(true)
    try {
      // Un campo opcional vacío viaja como `null` para BORRARLO: con
      // `undefined` JSON lo omitía y el backend conservaba el valor anterior.
      const { organization: updated } = await updateOrganization(organization.id, {
        legal_name: legalName,
        trade_name: additional.tradeName || null,
        email: email || null,
        phone: additional.phone || null,
        website: additional.website || null,
        billing_email: additional.billingEmail || null,
        support_email: additional.supportEmail || null,
        company_size: additional.companySize || null,
        employee_count: additional.employeeCount ? Number(additional.employeeCount) : null,
        economic_activity_code: additional.economicActivityCode || null,
        economic_activity_name: additional.economicActivityName || null,
        environmental_authority: additional.environmentalAuthority || null,
        environmental_registration: additional.environmentalRegistration || null,
        risk_level: additional.riskLevel,
        customer_since: additional.customerSince || null,
        contract_expiration_date: additional.contractExpirationDate || null,
        organization_status_id: additional.organizationStatusId ?? organization.organization_status_id,
        timezone: additional.timezone,
        country_code: additional.countryCode,
        currency_code: additional.currencyCode,
        storage_quota_gb: additional.storageQuotaGb ? Number(additional.storageQuotaGb) : null,
        is_active: isActiveField,
        custom_fields_enabled: additional.customFieldsEnabled,
        observations: additional.observations || null,
        parent_organization_id: parentOrganizationId,
      })
      // `updateOrganization()` devuelve el shape base de AdminOrganization
      // (created_by como FK entera cruda -- ver docblock de
      // AdminOrganizationDetail.created_by en types.ts), NUNCA el
      // {id, username} que ya tenemos en pantalla desde fetchOrganization()
      // -- se preserva explícitamente el created_by ya cargado para no
      // perder ese dato en la UI.
      setOrganization((current) => (current ? { ...current, ...updated, created_by: current.created_by } : current))
      setSaveMessage('Cambios guardados.')
    } catch (error) {
      setSaveError(errorMessage(error, 'legal_name'))
    } finally {
      setIsSaving(false)
    }
  }

  async function handleToggleActive() {
    if (!organization) return
    setToggleError(null)
    setIsTogglingActive(true)
    try {
      const { organization: updated } = organization.is_active
        ? await deactivateOrganization(organization.id)
        : await activateOrganization(organization.id)
      // Mismo criterio que handleSave: activate()/deactivate() devuelven
      // created_by como FK entera cruda -- se preserva el {id, username}
      // ya cargado.
      setOrganization((current) => (current ? { ...current, ...updated, created_by: current.created_by } : current))
      setIsActiveField(updated.is_active)
    } catch (error) {
      setToggleError(errorMessage(error, 'organization'))
    } finally {
      setIsTogglingActive(false)
    }
  }

  async function handleToggleBusinessRole(role: AdminBusinessRole) {
    if (!organization) return
    setBusinessRoleError(null)
    setBusyBusinessRoleId(role.id)
    const isAssigned = assignedBusinessRoleNames.has(role.name)
    const wasPrimary = organization.primary_business_role_id === role.id
    try {
      if (isAssigned) {
        await revokeBusinessRoleFromOrganization(organization.id, role.id)
        setOrganization((current) =>
          current ? { ...current, type: current.type.filter((name) => name !== role.name) } : current
        )
        // Si el tipo revocado era el primario, el backend promueve
        // automáticamente otro tipo activo a primario -- se refresca desde
        // el servidor porque el frontend no puede adivinar cuál (criterio de
        // promoción vive en el backend, ver contrato del lote).
        if (wasPrimary) {
          const { organization: refreshed } = await fetchOrganization(organization.id)
          setOrganization((current) =>
            current ? { ...current, primary_business_role_id: refreshed.primary_business_role_id } : current
          )
        }
      } else {
        await assignBusinessRoleToOrganization(organization.id, role.id)
        setOrganization((current) => (current ? { ...current, type: [...current.type, role.name] } : current))
      }
    } catch (error) {
      setBusinessRoleError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setBusyBusinessRoleId(null)
    }
  }

  // Tipo de Organización Primario (2026-09-28) -- solo se ofrece para un tipo
  // YA activo que no sea el actual primario (ver render de "Tipos de
  // Organización" más abajo, que ya filtra eso antes de mostrar el botón).
  // Optimistic update simple: a diferencia del revoke de arriba, aquí SÍ
  // sabemos con certeza el nuevo valor tras un 200 (fue justo el que
  // pedimos), no hace falta refetch.
  // Sucursal principal (decisión del usuario, 2026-11-02): mueve la marca en
  // la tabla (el backend desmarca la anterior en la misma operación) y
  // recarga la ficha, porque la Ciudad Principal sale de esa sucursal.
  async function handleSetPrimaryBranch(branchId: number) {
    setBranchesError(null)
    setBusyPrimaryBranchId(branchId)
    try {
      await setBranchPrimary(branchId)
      setBranches((current) => current.map((branch) => ({ ...branch, is_primary: branch.id === branchId })))
      const { organization: refreshed } = await fetchOrganization(organizationId)
      setOrganization(refreshed)
    } catch (error) {
      setBranchesError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setBusyPrimaryBranchId(null)
    }
  }

  async function handleSetPrimaryBusinessRole(role: AdminBusinessRole) {
    if (!organization) return
    setPrimaryBusinessRoleError(null)
    setBusyPrimaryBusinessRoleId(role.id)
    try {
      await setPrimaryBusinessRoleForOrganization(organization.id, role.id)
      setOrganization((current) => (current ? { ...current, primary_business_role_id: role.id } : current))
    } catch (error) {
      setPrimaryBusinessRoleError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setBusyPrimaryBusinessRoleId(null)
    }
  }

  // Fase 2 (2026-08-15): marca si el Gestor OPERA dentro de EcoLink o es DE
  // REFERENCIA. Se aplica sobre el rol de negocio que trata residuos -- por eso
  // se busca `can_treat_waste` en vez de asumir un codigo concreto.
  async function handleToggleOperatingMode(nextOperatesInPlatform: boolean) {
    if (!organization) return
    const treatingRole = businessRoles.find(
      (role) => role.can_treat_waste && assignedBusinessRoleNames.has(role.name)
    )
    if (!treatingRole) return

    setBusinessRoleError(null)
    setIsSavingOperatingMode(true)
    try {
      await setOrganizationGestorOperatingMode(organization.id, treatingRole.id, nextOperatesInPlatform)
      setOrganization((current) =>
        current ? { ...current, gestor_operates_in_platform: nextOperatesInPlatform } : current
      )
    } catch (error) {
      setBusinessRoleError(error instanceof Error ? error.message : 'Error inesperado.')
    } finally {
      setIsSavingOperatingMode(false)
    }
  }

  if (!isAuthorized || isLoading) {
    return (
      <EcoLinkSpinner />
    )
  }

  if (loadError || !organization) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError ?? 'No se encontró la organización.'}
      </p>
    )
  }

  // Opcional (2026-11-02): `null` = sin especificar, sin color ni nivel.
  const currentRiskLevel = normalizeOptionalRiskLevel(organization.risk_level)
  const primaryBranch = organization.primary_branch
  const cityLabel = primaryBranch?.municipality
    ? `${primaryBranch.municipality.name}${primaryBranch.department ? `, ${primaryBranch.department.name}` : ''}`
    : '—'

  return (
    <div className="flex flex-col gap-4">
      <Card className="overflow-hidden py-0">
        <div className={cn('h-1.5 w-full', currentRiskLevel ? RISK_LEVEL_CLASSES[currentRiskLevel].split(' ')[0] : 'bg-muted')} />
        <CardHeader className="flex flex-col gap-3 pt-4 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex items-start gap-3">
            <div className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
              {organization.legal_name.charAt(0).toUpperCase() || <Building2 className="size-5" aria-hidden="true" />}
            </div>
            <div>
              <div className="flex flex-wrap items-center gap-2">
                <CardTitle className="text-xl">{organization.legal_name}</CardTitle>
                {organization.type.map((typeName) => (
                  <Badge key={typeName} variant="outline">
                    {typeName}
                  </Badge>
                ))}
              </div>
              <p className="text-sm text-muted-foreground">{formatTaxId(organization.tax_id_type, organization.tax_id)}</p>
            </div>
          </div>
          <div className="flex items-center gap-2">
            <Badge style={statusBadgeStyle(organization.status.color_hex)}>{organization.status.name}</Badge>
            <Button
              variant="outline"
              size="sm"
              onClick={() => infoCardRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
            >
              Editar
            </Button>
            {user?.is_platform_staff && (
              <Button
                variant="outline"
                size="sm"
                onClick={() => router.push(`/admin/organizations/${organization.id}/sidebar-modules`)}
              >
                Gestionar módulos habilitados
              </Button>
            )}
            <Button variant="outline" size="sm" disabled={isTogglingActive} onClick={handleToggleActive}>
              {organization.is_active ? 'Inactivar' : 'Activar'}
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
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Tipos de Organización</CardTitle>
            </CardHeader>
            <CardContent className="flex flex-col gap-2">
              {businessRoleError && (
                <p className="text-sm text-destructive" role="alert">
                  {businessRoleError}
                </p>
              )}
              {businessRolesError && (
                <p className="text-sm text-destructive" role="alert">
                  {businessRolesError}
                </p>
              )}
              {primaryBusinessRoleError && (
                <p className="text-sm text-destructive" role="alert">
                  {primaryBusinessRoleError}
                </p>
              )}
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                {businessRoles.map((role) => {
                  const isAssigned = assignedBusinessRoleNames.has(role.name)
                  const isCurrentPrimary = isAssigned && organization.primary_business_role_id === role.id
                  // Solo tiene sentido "elegir" un primario cuando hay 2+
                  // tipos activos entre los cuales elegir -- con uno solo el
                  // backend ya lo garantiza como primario (ver types.ts).
                  const showPrimaryControl = isAssigned && organization.type.length > 1
                  return (
                    <div key={role.id} className="flex items-center gap-2">
                      <Checkbox
                        id={`org-business-role-${role.id}`}
                        checked={isAssigned}
                        disabled={busyBusinessRoleId === role.id}
                        onCheckedChange={() => handleToggleBusinessRole(role)}
                      />
                      <Label htmlFor={`org-business-role-${role.id}`} className="font-normal">
                        {role.name}
                      </Label>
                      {showPrimaryControl &&
                        (isCurrentPrimary ? (
                          <span className="inline-flex items-center gap-1 text-xs font-medium text-amber-600">
                            <Star className="size-3.5 fill-current" aria-hidden="true" />
                            Principal
                          </span>
                        ) : (
                          <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="h-auto px-1.5 py-0.5 text-xs text-muted-foreground hover:text-foreground"
                            disabled={busyPrimaryBusinessRoleId === role.id}
                            onClick={() => handleSetPrimaryBusinessRole(role)}
                          >
                            <Star className="size-3.5" aria-hidden="true" />
                            Marcar como principal
                          </Button>
                        ))}
                    </div>
                  )
                })}
              </div>

              {/* Fase 2: solo aparece si la organizacion trata residuos --
                  `null` significa que la marca no le aplica. */}
              {organization.gestor_operates_in_platform !== null && (
                <div className="mt-2 flex flex-col gap-2 rounded-lg border border-border p-3">
                  <div className="flex items-center gap-2">
                    <Checkbox
                      id="org-gestor-operates-in-platform"
                      checked={organization.gestor_operates_in_platform}
                      disabled={isSavingOperatingMode}
                      onCheckedChange={(checked) => handleToggleOperatingMode(checked === true)}
                    />
                    <Label htmlFor="org-gestor-operates-in-platform" className="font-normal">
                      {GESTOR_OPERATING_MODE_LABEL}
                    </Label>
                  </div>
                  <p className="text-xs text-muted-foreground">
                    {gestorOperatingModeHint(organization.gestor_operates_in_platform)}
                  </p>
                  {/* Spec 015 (T034, US5): tolerancia del rol que trata residuos, junto al modo. */}
                  {treatingBusinessRole && (
                    <UnloadToleranceField
                      organizationId={organization.id}
                      businessRoleId={treatingBusinessRole.id}
                      roleLabel="Gestor"
                      value={organization.gestor_unload_tolerance_percent}
                      onSaved={(value) =>
                        setOrganization((current) => (current ? { ...current, gestor_unload_tolerance_percent: value } : current))
                      }
                    />
                  )}
                </div>
              )}

              {/* Spec 015 (T014a, aclaración 10): tolerancia cuando recibe el Subgestor. */}
              {subgestorBusinessRole && (
                <div className="mt-2 rounded-lg border border-border p-3">
                  <UnloadToleranceField
                    organizationId={organization.id}
                    businessRoleId={subgestorBusinessRole.id}
                    roleLabel="Subgestor"
                    value={organization.subgestor_unload_tolerance_percent}
                    onSaved={(value) =>
                      setOrganization((current) => (current ? { ...current, subgestor_unload_tolerance_percent: value } : current))
                    }
                  />
                </div>
              )}
            </CardContent>
          </Card>

          <form onSubmit={handleSave} className="flex flex-col gap-4" noValidate>
            <Card ref={infoCardRef}>
              <CardHeader>
                <CardTitle className="text-base">Datos básicos</CardTitle>
              </CardHeader>
              <CardContent className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="legalName" required>
                    Razón Social
                  </Label>
                  <Input id="legalName" aria-required="true" value={legalName} onChange={(event) => setLegalName(event.target.value)} />
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="email">Correo Electrónico</Label>
                  <Input id="email" type="email" value={email} onChange={(event) => setEmail(event.target.value)} />
                </div>

                <InfoField label="NIT / Identificación">
                  {formatTaxId(organization.tax_id_type, organization.tax_id)} ({organization.tax_id_type})
                </InfoField>
                <InfoField label="Ciudad Principal (sucursal principal)">{cityLabel}</InfoField>
                <InfoField label="País (sucursal principal)">
                  {primaryBranch?.department?.name
                    ? (countries.find((c) => c.iso_code === additional.countryCode)?.name ?? additional.countryCode)
                    : '—'}
                </InfoField>
                <InfoField label="Fecha de Creación">
                  {formatDate(organization.created_at)} · {organization.created_by?.username ?? '—'}
                </InfoField>
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle className="text-base">Información adicional</CardTitle>
              </CardHeader>
              <CardContent>
                <OrganizationAdditionalSections
                  values={additional}
                  onChange={(patch) => setAdditional((current) => ({ ...current, ...patch }))}
                  countries={countries}
                  organizationStatuses={organizationStatuses}
                  openSections={openSections}
                  onOpenSectionsChange={setOpenSections}
                  parentOrganizationField={
                    <OrganizationSearchSelect
                      label="Organización Matriz"
                      htmlId="parentOrganization"
                      excludeId={organization.id}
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
                  // Solo al editar: al crear, una organización siempre nace activa.
                  otherFields={
                    <div className="flex items-center gap-2">
                      <Checkbox
                        id="isActiveField"
                        checked={isActiveField}
                        onCheckedChange={(checked) => setIsActiveField(checked === true)}
                      />
                      <Label htmlFor="isActiveField" className="font-normal">
                        Organización activa
                      </Label>
                    </div>
                  }
                  otherSummary={isActiveField ? 'Organización activa' : 'Organización inactiva'}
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

          <ReferenceGestorSetupChecklist organization={organization} onNavigate={(href) => router.push(href)} />

          <Card>
            <CardContent>
              <Tabs value={activeTab} onValueChange={(value) => setActiveTab(value as typeof activeTab)}>
                <TabsList>
                  <TabsTrigger value="sedes">Sucursales</TabsTrigger>
                  <TabsTrigger value="contactos">Contactos</TabsTrigger>
                  <TabsTrigger value="usuarios">Usuarios</TabsTrigger>
                  <TabsTrigger value="auditoria">Actividad</TabsTrigger>
                </TabsList>

                <TabsContent value="sedes" className="flex flex-col gap-3 pt-4">
                  <div className="flex justify-end">
                    <Button
                      size="sm"
                      onClick={() => router.push(`/admin/branches/new?organizationId=${organization.id}`)}
                    >
                      + Crear Sucursal
                    </Button>
                  </div>
                  {branchesError && (
                    <p className="text-sm text-destructive" role="alert">
                      {branchesError}
                    </p>
                  )}
                  {branchesLoading && !branchesLoaded ? (
                    <EcoLinkSpinner />
                  ) : (
                    <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
                      <Table>
                        <TableHeader>
                          <TableRow>
                            <TableHead>Nombre</TableHead>
                            <TableHead>Tipo de Sucursal</TableHead>
                            <TableHead>Dirección</TableHead>
                            <TableHead>Estado</TableHead>
                            <TableHead>Principal</TableHead>
                          </TableRow>
                        </TableHeader>
                        <TableBody>
                          {branches.length === 0 && (
                            <TableRow>
                              <TableCell colSpan={5} className="text-center text-muted-foreground">
                                Esta organización no tiene sucursales registradas.
                              </TableCell>
                            </TableRow>
                          )}
                          {branches.map((branch) => (
                            <TableRow
                              key={branch.id}
                              className="cursor-pointer"
                              onClick={() => router.push(`/admin/branches/${branch.id}`)}
                            >
                              <TableCell>
                                <button
                                  type="button"
                                  className="text-left hover:underline"
                                  onClick={(event) => {
                                    event.stopPropagation()
                                    router.push(`/admin/branches/${branch.id}`)
                                  }}
                                >
                                  {branch.name}
                                </button>
                              </TableCell>
                              <TableCell className="text-muted-foreground">{branch.branch_type?.name ?? '—'}</TableCell>
                              <TableCell className="text-muted-foreground">{branch.address ?? '—'}</TableCell>
                              <TableCell>
                                <Badge variant={branch.is_active ? 'default' : 'secondary'}>
                                  {branch.is_active ? 'Activa' : 'Inactiva'}
                                </Badge>
                              </TableCell>
                              {/* Mismo control de estrella que "Tipos de
                                  Organización". Una sede inactiva no puede
                                  ser la principal: no se le ofrece. */}
                              <TableCell onClick={(event) => event.stopPropagation()}>
                                {branch.is_primary ? (
                                  <span className="inline-flex items-center gap-1 text-xs font-medium text-amber-600">
                                    <Star className="size-3.5 fill-current" aria-hidden="true" />
                                    Principal
                                  </span>
                                ) : (
                                  branch.is_active && (
                                    <Button
                                      type="button"
                                      variant="ghost"
                                      size="sm"
                                      className="h-auto px-1.5 py-0.5 text-xs text-muted-foreground hover:text-foreground"
                                      disabled={busyPrimaryBranchId !== null}
                                      onClick={() => handleSetPrimaryBranch(branch.id)}
                                    >
                                      <Star className="size-3.5" aria-hidden="true" />
                                      Marcar como principal
                                    </Button>
                                  )
                                )}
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
                    organizationId={organization.id}
                    contacts={contacts}
                    isLoading={contactsLoading && !contactsLoaded}
                    loadError={contactsError}
                    branches={contactBranchOptions.map((branch) => ({ id: branch.id, name: branch.name }))}
                    onChanged={loadContacts}
                  />
                </TabsContent>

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
                                Esta organización no tiene usuarios registrados.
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
            <CardContent className="grid grid-cols-2 gap-3">
              <MetricTile label="Sucursales" value={String(organization.branches_count)} />
              <MetricTile label="Contactos" value={String(organization.contacts_count)} />
              <MetricTile className="col-span-2" label="Usuarios" value={String(organization.users_count)} />
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle className="text-base">Nivel de Riesgo</CardTitle>
            </CardHeader>
            <CardContent className="flex flex-col gap-3">
              <div className="flex gap-1">
                {RISK_LEVEL_ORDER.map((level) => (
                  <div
                    key={level}
                    className={cn(
                      'h-2 flex-1 rounded-full bg-muted',
                      level === currentRiskLevel && RISK_LEVEL_BAR_CLASSES[level]
                    )}
                  />
                ))}
              </div>
              <div className="flex items-center justify-between text-sm">
                <span className="text-muted-foreground">Riesgo actual</span>
                {currentRiskLevel ? (
                  <Badge className={RISK_LEVEL_CLASSES[currentRiskLevel]}>{RISK_LEVEL_LABELS[currentRiskLevel]}</Badge>
                ) : (
                  <Badge variant="outline">Sin especificar</Badge>
                )}
              </div>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  )
}
