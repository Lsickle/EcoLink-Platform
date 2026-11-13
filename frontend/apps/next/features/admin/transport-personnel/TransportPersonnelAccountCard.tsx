'use client'

import { useEffect, useState } from 'react'
import Link from 'next/link'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader } from '@/components/ui/card'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import {
  ApiValidationError,
  fetchUsers,
  inviteTransportPersonnelUser,
  linkTransportPersonnelUser,
  unlinkTransportPersonnelUser,
  type AdminTransportPersonnelDetail,
  type AdminUser,
} from 'app/features/admin/api'
import { fetchAllPages } from 'app/features/admin/fetchAllPages'
import { userStatusBadgeClasses } from 'app/features/admin/userStatus'

/** Código del rol (backend `TransportPersonnelUserLink::ROLE_CODE`). */
export const CONDUCTOR_AUXILIAR_ROLE = 'CONDUCTOR_AUXILIAR'

function userLabel(user: {
  username: string
  name?: string | null
  person?: { full_name?: string | null } | null
}): string {
  const name = user.name ?? user.person?.full_name ?? null
  return name ? `${name} (${user.username})` : user.username
}

function errorMessage(error: unknown): string {
  if (error instanceof ApiValidationError)
    return (
      error.firstError('user_id') ??
      error.firstError('transport_personnel') ??
      error.message
    )
  return error instanceof Error ? error.message : 'Error inesperado.'
}

/**
 * Estado de la cuenta ligada (spec 014, aclaración 30): solo una cuenta ACTIVA
 * permite confirmar o poner en ruta un recorrido; la invitación pendiente no basta.
 */
const ACCOUNT_STATUS_LABELS: Record<string, string> = {
  ACTIVE: 'Activa',
  PENDING_ACTIVATION: 'Pendiente de activar',
  // Resto de códigos de `UserStatusSeeder` (en femenino: "la cuenta").
  LOCKED: 'Bloqueada',
  SUSPENDED: 'Suspendida',
  INACTIVE: 'Inactiva',
}

function AccountStatusBadge({ code }: { code: string }) {
  return (
    <span
      className={`inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ${userStatusBadgeClasses(code)}`}
    >
      {ACCOUNT_STATUS_LABELS[code] ?? code}
    </span>
  )
}

/**
 * Spec 014 (US3, FR-022a, aclaración 12, contracts §4): el ADMINISTRADOR del
 * transportador liga a la ficha una cuenta de su organización con el rol
 * Conductor/Auxiliar (un usuario, una ficha) o la desliga. Las reglas (otra
 * organización, sin el rol, ya ligada, ficha inactiva) las valida el
 * servidor con 422. Solo se muestra a quien puede editar la ficha.
 */
export function TransportPersonnelAccountCard({
  driver,
  onChange,
}: {
  driver: AdminTransportPersonnelDetail
  onChange: (updated: AdminTransportPersonnelDetail) => void
}) {
  const linked = driver.user ?? null
  const [users, setUsers] = useState<AdminUser[] | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [userId, setUserId] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  // T064 (aclaración 29): el 422 de `user_id` (p. ej. `PERSON_MISMATCH`) va en el campo.
  const [userFieldError, setUserFieldError] = useState<string | null>(null)
  const [inviteOpen, setInviteOpen] = useState(false)
  const [message, setMessage] = useState<string | null>(null)
  const [confirmUnlink, setConfirmUnlink] = useState(false)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    if (linked) return
    let cancelled = false
    fetchAllPages((page) =>
      fetchUsers({ role: CONDUCTOR_AUXILIAR_ROLE, page, perPage: 100 }),
    )
      .then((loaded) => {
        // El personal de EcoLink ve usuarios de todas las organizaciones: solo los de la ficha.
        // T072 (aclaración 29, una cuenta por persona): solo la cuenta de la persona de la ficha.
        if (!cancelled)
          setUsers(
            loaded.filter(
              (user) =>
                user.tenant_organization_id === driver.organization_id &&
                user.person_id === driver.person_id,
            ),
          )
      })
      .catch((caught) => {
        if (!cancelled)
          setLoadError(
            caught instanceof Error
              ? caught.message
              : 'No se pudieron cargar los usuarios.',
          )
      })
    return () => {
      cancelled = true
    }
  }, [linked, driver.organization_id, driver.person_id])

  // T071/T072: el estado viene en la ficha (`withLinkedUser`), sin consultar `GET /users/{id}`.
  const statusCode = linked?.status ?? null
  // `is_operational` es la regla del servidor (aclaraciones 30 y 36); si faltara, solo ACTIVE cuenta.
  const isOperational = linked
    ? (linked.is_operational ?? statusCode === 'ACTIVE')
    : false
  const personName = driver.person?.full_name ?? 'La persona de la ficha'
  const items = (users ?? []).map((user) => ({
    value: String(user.id),
    label: userLabel(user),
  }))

  async function link() {
    setError(null)
    setUserFieldError(null)
    setMessage(null)
    if (!userId) {
      setError('Elija el usuario.')
      return
    }
    setIsSaving(true)
    try {
      const { transport_personnel: updated } = await linkTransportPersonnelUser(
        driver.id,
        Number(userId),
      )
      onChange(updated)
      setUserId(null)
      setMessage(
        'Cuenta ligada. Ya puede ver y ejecutar los recorridos donde esta ficha es conductor o auxiliar.',
      )
    } catch (caught) {
      const fieldError =
        caught instanceof ApiValidationError
          ? caught.firstError('user_id')
          : undefined
      if (fieldError) setUserFieldError(fieldError)
      else setError(errorMessage(caught))
    } finally {
      setIsSaving(false)
    }
  }

  async function unlink() {
    setError(null)
    setMessage(null)
    setIsSaving(true)
    try {
      const { transport_personnel: updated } =
        await unlinkTransportPersonnelUser(driver.id)
      setConfirmUnlink(false)
      setUsers(null)
      onChange(updated)
      setMessage(
        'Cuenta desligada. El usuario ya no ve los recorridos de esta ficha.',
      )
    } catch (caught) {
      setConfirmUnlink(false)
      setError(errorMessage(caught))
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <section aria-labelledby="transportPersonnelAccountHeading">
      <Card>
        <CardHeader>
          <h2
            id="transportPersonnelAccountHeading"
            className="text-base font-semibold"
          >
            Cuenta de usuario
          </h2>
        </CardHeader>
        <CardContent className="flex flex-col gap-3">
          <p className="text-xs text-muted-foreground">
            Con una cuenta Conductor/Auxiliar ligada, esta persona ve solo los
            recorridos donde la ficha es conductor o auxiliar y registra
            llegadas, salidas, resultados y firmas del manifiesto.
          </p>
          {linked ? (
            <>
              <div className="flex flex-wrap items-center gap-3">
                <span className="text-sm">
                  Cuenta ligada:{' '}
                  <span className="font-medium">{userLabel(linked)}</span>
                </span>
                {statusCode && <AccountStatusBadge code={statusCode} />}
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  disabled={isSaving}
                  onClick={() => setConfirmUnlink(true)}
                >
                  Desligar cuenta
                </Button>
              </div>
              {!isOperational && (
                <p className="text-sm text-amber-700 dark:text-amber-400">
                  Mientras la cuenta no esté activa, no podrá confirmar ni poner
                  en ruta los recorridos donde esta ficha es conductor o
                  auxiliar.
                </p>
              )}
            </>
          ) : (
            <>
              {!driver.is_active && (
                <p className="text-sm text-amber-700 dark:text-amber-400">
                  La ficha está inactiva: actívela antes de ligar una cuenta.
                </p>
              )}
              {loadError && (
                <p className="text-sm text-destructive" role="alert">
                  {loadError}
                </p>
              )}
              {users !== null && users.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                  {personName} no tiene una cuenta con el rol
                  Conductor/Auxiliar. Créela con "Crear cuenta" o, si ya tiene
                  una cuenta en EcoLink, asígnele el rol desde{' '}
                  <Link
                    href="/admin/users"
                    className="text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
                  >
                    Usuarios
                  </Link>
                  .
                </p>
              ) : (
                <div className="flex flex-wrap items-end gap-2">
                  <div className="flex min-w-64 flex-col gap-1.5">
                    <Label htmlFor="transportPersonnelUser" required>
                      Usuario con el rol Conductor/Auxiliar
                    </Label>
                    <Select
                      items={items}
                      value={userId}
                      onValueChange={(value) => {
                        setUserId((value as string) ?? null)
                        setUserFieldError(null)
                      }}
                    >
                      <SelectTrigger
                        id="transportPersonnelUser"
                        aria-label="Usuario"
                        aria-invalid={userFieldError ? true : undefined}
                        aria-describedby={
                          userFieldError
                            ? 'transportPersonnelUserError'
                            : undefined
                        }
                        className="w-full"
                      >
                        <SelectValue
                          placeholder={
                            users === null && !loadError
                              ? 'Cargando…'
                              : 'Elija un usuario'
                          }
                        />
                      </SelectTrigger>
                      <SelectContent>
                        {items.map((item) => (
                          <SelectItem key={item.value} value={item.value}>
                            {item.label}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <Button
                    type="button"
                    disabled={isSaving}
                    onClick={() => void link()}
                  >
                    {isSaving ? 'Ligando…' : 'Ligar cuenta'}
                  </Button>
                </div>
              )}
              {userFieldError && (
                <p
                  id="transportPersonnelUserError"
                  className="text-sm text-destructive"
                  role="alert"
                >
                  {userFieldError}
                </p>
              )}
              <div className="flex flex-wrap items-center gap-3 border-t pt-3">
                <p className="text-sm text-muted-foreground">
                  ¿Esta persona aún no tiene cuenta?
                </p>
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  disabled={isSaving || !driver.is_active}
                  onClick={() => setInviteOpen(true)}
                >
                  Crear cuenta
                </Button>
              </div>
            </>
          )}
          {error && (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          )}
          {message && (
            <p className="text-sm text-muted-foreground" role="status">
              {message}
            </p>
          )}
        </CardContent>
      </Card>

      <InviteAccountDialog
        driver={driver}
        open={inviteOpen}
        onOpenChange={setInviteOpen}
        onInvited={(updated, email) => {
          setInviteOpen(false)
          setError(null)
          setUserFieldError(null)
          // La cuenta nace PENDING_ACTIVATION; si la respuesta no trae el estado, se asume ese.
          onChange(
            updated.user && !updated.user.status
              ? {
                  ...updated,
                  user: {
                    ...updated.user,
                    status: 'PENDING_ACTIVATION',
                    is_operational: false,
                  },
                }
              : updated,
          )
          setMessage(
            `Se envió la invitación a ${email}. La cuenta quedará activa cuando la persona la active desde el correo.`,
          )
        }}
      />

      <Dialog
        open={confirmUnlink}
        onOpenChange={(open) => !isSaving && setConfirmUnlink(open)}
      >
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Desligar cuenta</DialogTitle>
            <DialogDescription>
              {linked
                ? `${userLabel(linked)} dejará de ver y ejecutar los recorridos de esta ficha.`
                : ''}{' '}
              La cuenta y su rol no se borran.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={isSaving}
              onClick={() => setConfirmUnlink(false)}
            >
              Volver
            </Button>
            <Button
              type="button"
              variant="destructive"
              disabled={isSaving}
              onClick={() => void unlink()}
            >
              Sí, desligar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </section>
  )
}

/**
 * Spec 014 (US6, T065, aclaración 29, contracts §4): "Crear cuenta desde la
 * ficha". Invita a la MISMA persona de la ficha (no crea otra) con el rol
 * Conductor/Auxiliar y la deja ligada. El correo es el de la persona; solo se
 * pide si no tiene. El usuario es opcional (el servidor lo genera del correo).
 */
function InviteAccountDialog({
  driver,
  open,
  onOpenChange,
  onInvited,
}: {
  driver: AdminTransportPersonnelDetail
  open: boolean
  onOpenChange: (open: boolean) => void
  onInvited: (updated: AdminTransportPersonnelDetail, email: string) => void
}) {
  const personEmail = driver.person?.email ?? null
  const [username, setUsername] = useState('')
  const [email, setEmail] = useState('')
  const [fieldErrors, setFieldErrors] = useState<{
    username?: string
    email?: string
  }>({})
  const [error, setError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  useEffect(() => {
    if (!open) return
    setUsername('')
    setEmail('')
    setFieldErrors({})
    setError(null)
  }, [open])

  async function submit() {
    setError(null)
    setFieldErrors({})
    const trimmedEmail = email.trim()
    if (!personEmail && !trimmedEmail) {
      setFieldErrors({
        email: 'Escriba el correo al que se enviará la invitación.',
      })
      return
    }
    const payload: { username?: string; email?: string } = {}
    if (username.trim()) payload.username = username.trim()
    if (!personEmail) payload.email = trimmedEmail
    setIsSaving(true)
    try {
      const { transport_personnel: updated } =
        await inviteTransportPersonnelUser(driver.id, payload)
      onInvited(updated, personEmail ?? trimmedEmail)
    } catch (caught) {
      if (caught instanceof ApiValidationError) {
        const next = {
          username: caught.firstError('username'),
          email: caught.firstError('email'),
        }
        if (next.username || next.email) setFieldErrors(next)
        else
          setError(caught.firstError('transport_personnel') ?? caught.message)
      } else {
        setError(caught instanceof Error ? caught.message : 'Error inesperado.')
      }
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => !isSaving && onOpenChange(next)}
    >
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Crear cuenta</DialogTitle>
          <DialogDescription>
            Se invita a {driver.person?.full_name ?? 'la persona de la ficha'}{' '}
            con el rol Conductor/Auxiliar y la cuenta queda ligada a esta ficha.
            La persona la activa desde el correo de invitación.
          </DialogDescription>
        </DialogHeader>
        <form
          className="flex flex-col gap-4"
          noValidate
          onSubmit={(event) => {
            event.preventDefault()
            void submit()
          }}
        >
          {personEmail ? (
            <p className="text-sm">
              La invitación se enviará a{' '}
              <span className="font-medium">{personEmail}</span>, el correo
              registrado de la persona.
            </p>
          ) : (
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="inviteAccountEmail" required>
                Correo
              </Label>
              <Input
                id="inviteAccountEmail"
                type="email"
                autoComplete="off"
                required
                aria-required
                value={email}
                aria-invalid={fieldErrors.email ? true : undefined}
                aria-describedby={
                  fieldErrors.email
                    ? 'inviteAccountEmailError'
                    : 'inviteAccountEmailHint'
                }
                onChange={(event) => setEmail(event.target.value)}
              />
              {fieldErrors.email ? (
                <p
                  id="inviteAccountEmailError"
                  className="text-sm text-destructive"
                >
                  {fieldErrors.email}
                </p>
              ) : (
                <p
                  id="inviteAccountEmailHint"
                  className="text-xs text-muted-foreground"
                >
                  La persona no tiene correo registrado: también quedará en sus
                  datos.
                </p>
              )}
            </div>
          )}
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="inviteAccountUsername">Nombre de usuario</Label>
            <Input
              id="inviteAccountUsername"
              autoComplete="off"
              maxLength={100}
              value={username}
              aria-invalid={fieldErrors.username ? true : undefined}
              aria-describedby={
                fieldErrors.username
                  ? 'inviteAccountUsernameError'
                  : 'inviteAccountUsernameHint'
              }
              onChange={(event) => setUsername(event.target.value)}
            />
            {fieldErrors.username ? (
              <p
                id="inviteAccountUsernameError"
                className="text-sm text-destructive"
              >
                {fieldErrors.username}
              </p>
            ) : (
              <p
                id="inviteAccountUsernameHint"
                className="text-xs text-muted-foreground"
              >
                Si lo deja vacío, se genera a partir del correo.
              </p>
            )}
          </div>
          {error && (
            <p className="text-sm text-destructive" role="alert">
              {error}
            </p>
          )}
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={isSaving}
              onClick={() => onOpenChange(false)}
            >
              Cancelar
            </Button>
            <Button type="submit" disabled={isSaving}>
              {isSaving ? 'Enviando…' : 'Enviar invitación'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
