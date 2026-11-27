'use client'

import { useId } from 'react'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import type { NotificationRecipientMode, NotificationRole } from 'app/features/admin/notificationEventsTypes'

type RecipientRolesFieldProps = {
  mode: NotificationRecipientMode
  permissionCode: string | null
  /** Revisión I2: todos los permisos con que puede salir el aviso (el principal primero). */
  permissionCodes?: string[]
  availableRoles: NotificationRole[]
  /**
   * Roles elegidos que trae el detalle (§2 `roles`, con `is_available`). Los que
   * ya no están disponibles se muestran marcados con "Inactivo" para poder quitarlos.
   */
  selectedRoles?: NotificationRole[]
  /** Ids de los roles elegidos. */
  value: number[]
  onChange: (roleIds: number[]) => void
  disabled?: boolean
}

/**
 * Spec 023 (T015, US3, FR-010–FR-012; Clarifications 5, 13 y 16): roles que
 * ven el aviso en la bandeja.
 *   - `ORGANIZATION_PERMISSION`: casillas con los `available_roles` (siempre
 *     visibles, sin desplegable, para que se vea de una vez qué se puede
 *     elegir) y la explicación de la regla: rol **y** permiso; si nadie
 *     cumple, todos los del permiso; el correo no cambia.
 *   - `FIXED`: los destinatarios son fijos (persona concreta, por dirección o
 *     rol de planta) y no se ofrecen roles (el backend responde 422
 *     `RECIPIENTS_FIXED`).
 */
export function RecipientRolesField({ mode, permissionCode, permissionCodes, availableRoles, selectedRoles = [], value, onChange, disabled = false }: RecipientRolesFieldProps) {
  const id = useId()
  const helpId = `${id}-help`

  if (mode === 'FIXED') {
    return (
      <div className="flex flex-col gap-1.5">
        <span className="text-sm font-medium">Destinatarios en la bandeja</span>
        <p className="text-sm text-muted-foreground">
          Este aviso tiene destinatarios fijos (una persona concreta o los que define el propio proceso), así que no se pueden elegir roles. El correo
          tampoco cambia.
        </p>
      </div>
    )
  }

  const codes = permissionCodes && permissionCodes.length > 0 ? permissionCodes : permissionCode ? [permissionCode] : []

  // Revisión de código 023: un rol elegido que ya no está disponible (inactivo o
  // fuera de `available_roles`) se ve marcado con "Inactivo"; se puede quitar
  // pero, una vez quitado, no se puede volver a elegir.
  const availableIds = new Set(availableRoles.map((role) => role.id))
  const unavailable = selectedRoles.filter((role) => role.is_available === false || !availableIds.has(role.id))
  const unavailableIds = new Set(unavailable.map((role) => role.id))
  const options = availableRoles.filter((role) => !unavailableIds.has(role.id))
  const visibleIds = new Set([...options.map((role) => role.id), ...unavailable.map((role) => role.id)])

  function toggle(roleId: number, checked: boolean) {
    // El valor enviado nunca incluye un rol que no esté a la vista.
    const visible = value.filter((current) => visibleIds.has(current))
    if (checked) {
      if (unavailableIds.has(roleId) && !value.includes(roleId)) return
      onChange(visible.includes(roleId) ? visible : [...visible, roleId])
    } else onChange(visible.filter((current) => current !== roleId))
  }

  const chosen = value.filter((current) => visibleIds.has(current)).length

  function roleCheckbox(role: NotificationRole, inactive: boolean) {
    const checkboxId = `${id}-role-${role.id}`
    const checked = value.includes(role.id)
    return (
      <div key={role.id} className="flex items-center gap-2">
        <Checkbox
          id={checkboxId}
          checked={checked}
          disabled={disabled || (inactive && !checked)}
          onCheckedChange={(next) => toggle(role.id, next === true)}
        />
        <Label htmlFor={checkboxId} className="font-normal">
          {role.name}
        </Label>
        {inactive && (
          <Badge variant="outline" className="text-muted-foreground">
            Inactivo
          </Badge>
        )}
      </div>
    )
  }

  return (
    <fieldset className="flex flex-col gap-2" aria-describedby={helpId}>
      <legend className="text-sm font-medium">Roles que lo ven en la bandeja</legend>
      <p id={helpId} className="text-sm text-muted-foreground">
        Si eliges roles, en la campana lo ven solo quienes además tienen el permiso{' '}
        {codes.length === 0 ? (
          <code className="rounded bg-muted px-1 text-xs">—</code>
        ) : (
          codes.map((code, index) => (
            <span key={code}>
              {index > 0 && ' o '}
              <code className="rounded bg-muted px-1 text-xs">{code}</code>
            </span>
          ))
        )}
        {codes.length > 1 && ', según el caso'}.
        Si nadie de la organización cumple, lo ven todos los usuarios con el permiso, para que el aviso nunca se pierda. El correo no cambia: sigue llegando a
        sus destinatarios de siempre.
      </p>
      {options.length === 0 && unavailable.length === 0 ? (
        <p className="text-sm text-muted-foreground">No hay roles disponibles para elegir.</p>
      ) : (
        <div className="flex flex-wrap gap-x-5 gap-y-2">
          {options.map((role) => roleCheckbox(role, false))}
          {unavailable.map((role) => roleCheckbox(role, true))}
        </div>
      )}
      {unavailable.length > 0 && (
        <p className="text-xs text-muted-foreground">Los roles inactivos ya no se pueden elegir; si quitas uno, no podrás volver a marcarlo.</p>
      )}
      <p className="text-xs text-muted-foreground">
        {chosen === 0 ? 'Sin roles elegidos, lo ven todos los usuarios con el permiso.' : `${chosen} ${chosen === 1 ? 'rol elegido' : 'roles elegidos'}.`}
      </p>
    </fieldset>
  )
}
