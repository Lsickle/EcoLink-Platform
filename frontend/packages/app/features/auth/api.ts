import type {
  AcceptInvitationFormValues,
  ChangePasswordFormValues,
  LoginFormValues,
  RequestInvitationFormValues,
  ResetPasswordFormValues,
} from './schemas'

// RN-181: Sanctum SPA (cookie de sesión). Todo request va con
// credentials: 'include' y el ciclo csrf-cookie -> X-XSRF-TOKEN que exige
// Sanctum (backend/config/cors.php, config/sanctum.php).
const API_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost'

export class ApiValidationError extends Error {
  constructor(
    message: string,
    public readonly errors: Record<string, string[]>
  ) {
    super(message)
    this.name = 'ApiValidationError'
  }

  firstError(field: string): string | undefined {
    return this.errors[field]?.[0]
  }
}

// Rate limiting de /api/login y /api/register (RateLimiter::for('login'/'register')
// en backend/app/Providers/AppServiceProvider.php). Laravel responde 429 con
// mensaje en inglés y el header Retry-After (segundos) -- este error lo
// traduce y expone el segundero para que la UI pueda mostrar una cuenta
// regresiva en vez de un texto estático.
const DEFAULT_RETRY_AFTER_SECONDS = 60

export class RateLimitError extends Error {
  constructor(public readonly retryAfterSeconds: number) {
    super(`Demasiados intentos. Intenta de nuevo en ${retryAfterSeconds} segundos.`)
    this.name = 'RateLimitError'
  }
}

function readCookie(name: string): string | null {
  const match = document.cookie
    .split('; ')
    .find((row) => row.startsWith(`${name}=`))
  return match ? decodeURIComponent(match.split('=').slice(1).join('=')) : null
}

async function ensureCsrfCookie(): Promise<void> {
  await fetch(`${API_URL}/sanctum/csrf-cookie`, { credentials: 'include' })
}

async function apiFetch<T>(path: string, options: RequestInit = {}): Promise<T> {
  await ensureCsrfCookie()
  const xsrfToken = readCookie('XSRF-TOKEN')

  const response = await fetch(`${API_URL}${path}`, {
    ...options,
    credentials: 'include',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {}),
      ...options.headers,
    },
  })

  const body = await response.json().catch(() => null)

  if (response.status === 422 && body?.errors) {
    throw new ApiValidationError(body.message ?? 'Error de validación.', body.errors)
  }

  if (response.status === 429) {
    const retryAfterHeader = response.headers.get('Retry-After')
    const retryAfterSeconds = retryAfterHeader ? Number.parseInt(retryAfterHeader, 10) : NaN
    throw new RateLimitError(Number.isFinite(retryAfterSeconds) ? retryAfterSeconds : DEFAULT_RETRY_AFTER_SECONDS)
  }

  if (!response.ok) {
    throw new Error(body?.message ?? `Error inesperado (${response.status}).`)
  }

  return body as T
}

// GET /api/user (AuthController::me) carga la relación `person` -- login y
// register solo devuelven los campos planos de `users` (ver
// AuthController::login/register, `$user->only([...])`), así que `person`
// solo llega poblado después de me().
export type AuthPerson = {
  first_name: string
  middle_name: string | null
  last_name: string
  second_last_name: string | null
  full_name: string
  /**
   * Spec 029 (Clarification 15): el documento de quien firma el certificado
   * sale de su persona; `me()` carga la persona completa. Opcionales por si no llegan.
   */
  document_type?: string | null
  document_number?: string | null
}

// RBAC (revisión de seguridad del lote admin/*): permisos efectivos del
// usuario -- unión plana de códigos (ej. "users.read") de todos sus roles
// activos. Solo llega poblado por GET /api/user (AuthController::me), igual
// que `person` -- login/register no lo incluyen. Base del gating de
// autorización en el frontend (sidebar + useRequireAuth), ver
// provider/auth/index.tsx. El backend sigue siendo la autoridad real (403
// por endpoint) -- esto es solo defensa en profundidad en la UI.
// Hallazgo Alto (especialista-seguridad, 2026-07-14, revisión del mecanismo
// de invitación): `is_platform_staff` (AuthController::me(), vía
// User::isPlatformStaff()) -- true solo si el tenant del usuario es la
// organización PLATAFORMA (organizations.is_platform_tenant=true). Base del
// gating de InvitationRequestsListScreen (defensa en profundidad, el backend
// ya rechaza con 403 -- ver InvitationRequestController).
// `tenant_organization_id` (columna real de `users`, ver esquema-bd) --
// agregado para el lote "Evaluación del Gestor" (waste_treatment_approvals,
// TreatmentApprovalDetailScreen.tsx): el ÚNICO caso del proyecto donde el
// FRONTEND necesita conocer la organización del propio actor, para
// distinguir en un recurso de acceso CRUZADO (una fila visible para AMBOS
// lados de la relación, Gestor evaluador Y dueño del residuo) cuál de los
// dos es el actor actual -- en el resto del proyecto (acceso dual simple)
// el backend ya filtra todo server-side y el frontend nunca necesita este
// dato. Ya viaja en la respuesta real de `GET /api/user`
// (`AuthController::me()` hace `$user->toArray() + [...]`, que incluye
// todas las columnas del modelo) -- esto solo cierra el gap de tipado, no
// requiere cambio de backend.
// Roles del usuario (backend/app/Models/Role.php): `name` es el nombre
// legible en español ya seedeado (ej. "Administrador", ver RoleSeeder/
// BusinessRoleSeeder), distinto de `code` (mayúsculas, ej. "ADMINISTRADOR")
// que no se expone aquí por no hacer falta todavía. `pivot.is_active` viene
// de la tabla pivote `user_roles` (BelongsToMany::withPivot(['is_active',
// ...]), ver Role::users()) -- asignación activa/inactiva del rol a ESE
// usuario, distinto de `roles.is_active` (el rol en sí, no la asignación).
// Solo llega poblado por GET /api/user (AuthController::me() hace
// `$user->load('person','organization','roles')`), igual que `person`.
export type AuthRole = {
  id: number
  name: string
  priority_level: number
  pivot?: {
    is_active: boolean
  }
}

export type AuthUser = {
  id: number
  uuid: string
  username: string
  email: string
  tenant_organization_id?: number | null
  permissions?: string[]
  is_platform_staff?: boolean
  // Cambio de contraseña obligatorio en el primer login (confirmado por el
  // usuario, 2026-08-11) -- igual que `permissions`/`is_platform_staff`,
  // solo lo puebla GET /api/user (me()), NO POST /api/login. `useRequireAuth()`
  // redirige a /change-password mientras esté en true, sin importar la ruta.
  must_change_password?: boolean
  // Códigos de los roles de negocio ACTIVOS de la organización del
  // usuario (2026-08-14). Solo lo puebla GET /api/user (me()), igual
  // que `permissions`. Un actor de tenant no elige organización en los
  // formularios, así que sin esto no habría cómo saber qué campos
  // aplican -- ver `branchFieldVisibility.ts`. La relación es N:N: una
  // organización puede ser Generador Y Gestor a la vez.
  organization_business_roles?: string[]
  // Nombre legible del tipo de negocio PRIMARIO de la organización del
  // usuario (ej. "Generador"), para mostrar combinado con el rol en UI (ver
  // `roleLabel.ts`, `composeRoleOrganizationLabel`) -- distinto de
  // `organization_business_roles` (códigos, para lógica de formularios,
  // ej. `branchFieldVisibility.ts`), no lo reemplaza. `null` si el usuario
  // no tiene organización o su organización no tiene ningún tipo de negocio
  // activo (caso staff de plataforma EcoLink). Solo lo puebla GET /api/user
  // (me()), igual que `organization_business_roles`.
  organization_primary_business_role?: string | null
  // Spec 007 (contracts/api.md): CÓDIGO del rol principal (`GENERATOR`,
  // `GESTOR`, `SUBGESTOR`…), para ordenar las entradas de vínculos del menú
  // (FR-006). El nombre de arriba es editable; el código no.
  organization_primary_business_role_code?: string | null
  // Spec 011 (FR-016, R5): zona horaria de la organización del tenant (o la
  // zona por defecto si no tiene una); `null` para platform staff. El
  // asistente de Solicitud de Cargue la usa para "hoy" en la fecha deseada,
  // igual que el backend. Solo lo puebla GET /api/user (me()).
  organization_timezone?: string | null
  // Reorganización del sidebar en 7 grupos temáticos (2026-09-28) -- códigos
  // de los `sidebar_modules` HABILITADOS para la organización del usuario
  // (ej. ["ORGANIZACION","RESIDUOS","ADMINISTRACION"]), o `[]` si no tiene
  // organización o ninguno habilitado. Solo lo puebla GET /api/user (me()),
  // igual que `permissions`/`organization_business_roles`. Un grupo del
  // sidebar solo se muestra si el módulo está aquí Y el usuario tiene al
  // menos uno de los permisos de algún ítem del grupo (ver app-sidebar.tsx)
  // -- `is_platform_staff` bypasa ÚNICAMENTE este chequeo de módulo, no el
  // de permisos.
  organization_enabled_sidebar_modules?: string[]
  // Hallazgo A1 (spec 007): `me()` carga solo `organization:id,legal_name`.
  // Spec 017 (FR-001) lo usa para el saludo de Inicio; ya venía en la
  // respuesta, esto solo lo tipa.
  organization?: { id: number; legal_name: string } | null
  person?: AuthPerson
  roles?: AuthRole[]
}

// CU-006.1 modificado (mecanismo de invitación, reemplaza el register()
// eliminado): solicitud pública sin contraseña, encolada PENDING para
// revisión de un administrador. RN-181: el backend SIEMPRE responde el
// mismo mensaje genérico de éxito (anti-enumeración) -- la UI no debe
// intentar inferir nada más allá de ese mensaje.
export async function requestInvitation(values: RequestInvitationFormValues): Promise<{ message: string }> {
  return apiFetch('/api/invitation-requests', {
    method: 'POST',
    body: JSON.stringify({
      document_type: values.documentType,
      document_number: values.documentNumber,
      first_name: values.firstName,
      last_name: values.lastName,
      email: values.email,
      phone: values.phone || undefined,
    }),
  })
}

// InvitationController::accept() -- público (sin auth:sanctum), fija la
// contraseña real y activa la cuenta (PENDING_ACTIVATION -> ACTIVE). Sin
// login automático: el caller redirige a /login por separado.
export async function acceptInvitation(values: AcceptInvitationFormValues): Promise<{ message: string }> {
  return apiFetch('/api/invitations/accept', {
    method: 'POST',
    body: JSON.stringify({
      token: values.token,
      password: values.password,
      password_confirmation: values.passwordConfirmation,
    }),
  })
}

export async function login(values: LoginFormValues): Promise<{ user: AuthUser }> {
  return apiFetch('/api/login', {
    method: 'POST',
    body: JSON.stringify({ login: values.login, password: values.password }),
  })
}

export async function logout(): Promise<void> {
  await apiFetch('/api/logout', { method: 'POST' })
}

export async function me(): Promise<{ user: AuthUser }> {
  return apiFetch('/api/user', { method: 'GET' })
}

export async function changePassword(values: ChangePasswordFormValues): Promise<{ message: string }> {
  return apiFetch('/api/password', {
    method: 'PUT',
    body: JSON.stringify({
      current_password: values.currentPassword,
      password: values.newPassword,
      password_confirmation: values.newPasswordConfirmation,
    }),
  })
}

// CU-009 (PasswordRecoveryController, backend/app/Http/Controllers/Api/
// PasswordRecoveryController.php): recuperación de contraseña por
// autoservicio, 3 endpoints públicos compartiendo el rate limiter
// `password-recovery` (mismo tratamiento de 429 que login/register, ver
// RateLimitError arriba).

// RN-181: forgot() SIEMPRE responde 200 con el mismo mensaje genérico,
// exista o no la cuenta -- la UI no debe intentar inferir nada del
// resultado más allá de ese mensaje (anti-enumeración).
export async function requestPasswordRecoveryCode(email: string): Promise<{ message: string }> {
  return apiFetch('/api/password/forgot', {
    method: 'POST',
    body: JSON.stringify({ email }),
  })
}

// CU-009.2: no consume el código de forma definitiva -- el backend lo
// revalida de nuevo en reset() (ver PasswordRecoveryController::reset(),
// no confía en un estado "ya verificado" del cliente).
export async function verifyPasswordRecoveryCode(email: string, code: string): Promise<{ verified: boolean }> {
  return apiFetch('/api/password/verify-code', {
    method: 'POST',
    body: JSON.stringify({ email, code }),
  })
}

export async function resetPassword(values: ResetPasswordFormValues): Promise<{ message: string }> {
  return apiFetch('/api/password/reset', {
    method: 'POST',
    body: JSON.stringify({
      email: values.email,
      code: values.code,
      password: values.password,
      password_confirmation: values.passwordConfirmation,
    }),
  })
}
