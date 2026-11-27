'use client'

import Link from 'next/link'
import { useCallback, useEffect, useId, useState } from 'react'
import { ArrowLeftIcon, InfoIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { useNotificationSummary } from '@/features/notifications/useNotificationSummary'
import {
  getNotificationEvent,
  notificationEventRejectionOf,
  previewNotificationEvent,
  sendNotificationEventTest,
  updateNotificationEvent,
} from 'app/features/admin/notificationEventsApi'
import {
  NOTIFICATION_CRITICALITY_LABEL,
  type NotificationCriticality,
  type NotificationEventDetail,
  type NotificationPreview,
  type NotificationText,
  type UpdateNotificationEventParams,
} from 'app/features/admin/notificationEventsTypes'
import { notificationCategoryLabel } from 'app/features/notifications/notificationsTypes'
import { ApiValidationError, ConflictError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import { useRequireAuth } from 'app/provider/auth'
import { RecipientRolesField } from './RecipientRolesField'
import { TemplateEditor, templateEditorErrors, type TemplateEditorErrors } from './TemplateEditor'
import { VersionHistory } from './VersionHistory'
import { EMAIL_UNCHANGED_NOTICE, NOTIFICATION_EVENTS_PATH } from './notificationEventFormat'

const NOT_FOUND_MESSAGE = 'Este aviso no existe.'
const CONFLICT_MESSAGE =
  'Otro administrador cambió este aviso mientras lo editabas. Se cargó la configuración vigente: revísala y vuelve a aplicar tus cambios.'
const CRITICAL_EXPLANATION =
  'Los avisos críticos no se pueden desactivar en la bandeja. Para desactivarlo, primero cámbialo a criticidad Normal.'

/** contracts §3: solo se guarda NORMAL o CRITICAL; un LOW/HIGH vigente se muestra pero no se puede volver a elegir. */
const EDITABLE_CRITICALITIES: NotificationCriticality[] = ['NORMAL', 'CRITICAL']

function criticalityItems(current: NotificationCriticality) {
  const values = EDITABLE_CRITICALITIES.includes(current) ? EDITABLE_CRITICALITIES : [current, ...EDITABLE_CRITICALITIES]
  return values.map((value) => ({ value, label: NOTIFICATION_CRITICALITY_LABEL[value] ?? value }))
}

/** FR-008: `template.invalid_variables` en texto legible (nombres y llaves mal formadas). */
function invalidVariablesText(invalid: string[]): string {
  const names = invalid.filter((name) => /^[a-z_]+$/.test(name))
  const parts = names.map((name) => `{${name}}`)
  if (names.length < invalid.length) parts.push('llaves mal formadas')
  return parts.join(', ')
}

type Draft = NotificationText & {
  is_active: boolean
  criticality: NotificationCriticality
  role_ids: number[]
}

function draftOf(detail: NotificationEventDetail): Draft {
  return {
    title: detail.template.title,
    body: detail.template.body,
    is_active: detail.is_active,
    criticality: detail.criticality,
    role_ids: detail.roles.map((role) => role.id),
  }
}

function sameIds(a: number[], b: number[]): boolean {
  const left = [...a].sort((x, y) => x - y)
  const right = [...b].sort((x, y) => x - y)
  return left.length === right.length && left.every((id, index) => id === right[index])
}

/** contracts §3: se envía solo lo que cambió, junto con `expected_version`. */
function changesOf(detail: NotificationEventDetail, draft: Draft): UpdateNotificationEventParams | null {
  const initial = draftOf(detail)
  const params: UpdateNotificationEventParams = { expected_version: detail.template.version }
  if (draft.title !== initial.title) params.title = draft.title
  if (draft.body !== initial.body) params.body = draft.body
  if (draft.is_active !== initial.is_active) params.is_active = draft.is_active
  if (draft.criticality !== initial.criticality && (draft.criticality === 'NORMAL' || draft.criticality === 'CRITICAL')) {
    params.criticality = draft.criticality
  }
  if (detail.recipient_mode === 'ORGANIZATION_PERMISSION' && !sameIds(draft.role_ids, initial.role_ids)) params.role_ids = draft.role_ids
  return Object.keys(params).length > 1 ? params : null
}

function fieldErrorsOf(error: ApiValidationError): TemplateEditorErrors {
  const errors: TemplateEditorErrors = {}
  const title = error.firstError('title')
  const body = error.firstError('body')
  if (title) errors.title = title
  if (body) errors.body = body
  return errors
}

function errorText(error: unknown, fallback: string): string {
  if (error instanceof RateLimitError) return error.message
  const rejection = notificationEventRejectionOf(error)
  if (rejection) {
    if (rejection.code === 'UNKNOWN_VARIABLE') {
      // contracts §3: `variables` trae solo nombres; las llaves sueltas o vacías llegan en `malformed`.
      const names = rejection.variables ?? []
      const parts: string[] = []
      if (names.length > 0) parts.push(`Variables que este aviso no ofrece: ${names.map((name) => `{${name}}`).join(', ')}.`)
      if (rejection.malformed) parts.push('Hay llaves sueltas, vacías o con un nombre mal escrito en el texto.')
      if (parts.length > 0) return parts.join(' ')
    }
    return rejection.message
  }
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : fallback
}

/**
 * Spec 023 (T011, US1 + US2, FR-002–FR-008, FR-015; T015/T018 integrados):
 * configuración de un aviso en la bandeja (`/admin/notification-events/{code}`),
 * solo staff con `notifications.templates.read` (escritura con `permissions.manage`).
 *   - Aviso visible: el correo no cambia con esta configuración (Clarification 14–16).
 *   - Texto: `TemplateEditor` (contador, variables, validación local);
 *     "Restablecer texto por defecto" rellena con `defaults` sin guardar;
 *     "Vista previa" (§4) y "Probar en mi bandeja" (§5, refresca la campana)
 *     usan el texto sin guardar.
 *   - Activación: interruptor deshabilitado si es crítico (FR-003); al marcar
 *     Crítico se fuerza activo.
 *   - Roles: `RecipientRolesField` (FR-010–FR-012).
 *   - Guardar (§3) manda solo lo que cambió con `expected_version`; 409
 *     `TEMPLATE_CHANGED` avisa y recarga; 422 con código o por campo.
 *   - Historial: `VersionHistory` (§6–§7).
 * Sin frame de Figma: mismo lenguaje que las pantallas de detalle de la spec 021/022.
 */
export function NotificationEventScreen({ code }: { code: string }) {
  const { isAuthorized } = useRequireAuth('notifications.templates.read', { requirePlatformStaff: true })
  const { refresh } = useNotificationSummary()
  const id = useId()
  const [detail, setDetail] = useState<NotificationEventDetail | null>(null)
  const [draft, setDraft] = useState<Draft | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [fieldErrors, setFieldErrors] = useState<TemplateEditorErrors>({})
  const [preview, setPreview] = useState<NotificationPreview | null>(null)
  const [busy, setBusy] = useState<'save' | 'preview' | 'test' | null>(null)

  const show = useCallback((next: NotificationEventDetail) => {
    setDetail(next)
    setDraft(draftOf(next))
    setFieldErrors({})
  }, [])

  const [reloadToken, setReloadToken] = useState(0)
  const reload = useCallback(() => setReloadToken((value) => value + 1), [])

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    getNotificationEvent(code)
      .then((next) => {
        if (cancelled) return
        show(next)
        setLoadError(null)
      })
      .catch((error) => {
        if (!cancelled) setLoadError(error instanceof NotFoundError ? NOT_FOUND_MESSAGE : errorText(error, 'No se pudo cargar el aviso.'))
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, code, show, reloadToken])

  if (!isAuthorized || (!detail && !loadError)) return <EcoLinkSpinner />
  if (!detail || !draft) {
    return (
      <div className="flex flex-col gap-3">
        <BackLink />
        <p className="text-sm text-destructive" role="alert">
          {loadError}
        </p>
      </div>
    )
  }

  const current = detail
  const currentDraft = draft
  const canManage = current.permissions.manage
  const localErrors = templateEditorErrors(
    currentDraft,
    current.variables.map((variable) => variable.name),
    current.limits
  )
  const hasTextErrors = Object.keys(localErrors).length > 0
  const changes = changesOf(current, currentDraft)
  const isCritical = currentDraft.criticality === 'CRITICAL'
  const invalidVariables = current.template.invalid_variables ?? []

  function updateDraft(patch: Partial<Draft>) {
    setDraft((previous) => (previous ? { ...previous, ...patch } : previous))
    setNotice(null)
    if ('title' in patch || 'body' in patch) {
      setPreview(null)
      setFieldErrors((previous) => {
        const next = { ...previous }
        if ('title' in patch) delete next.title
        if ('body' in patch) delete next.body
        return next
      })
    }
  }

  function changeCriticality(next: NotificationCriticality) {
    // FR-003: un crítico no puede quedar inactivo; al marcarlo se activa.
    updateDraft(next === 'CRITICAL' ? { criticality: next, is_active: true } : { criticality: next })
  }

  /**
   * 422 por campo (largo, vacío, reglas de texto: direcciones web, correos,
   * dominios, caracteres de control o no válidos; `RENDERED_TOO_LONG` de la
   * prueba) → junto al campo. `UNKNOWN_VARIABLE` y los demás códigos → aviso.
   */
  function showFailure(error: unknown, fallback: string) {
    const rejection = notificationEventRejectionOf(error)
    if (error instanceof ApiValidationError && rejection?.code !== 'UNKNOWN_VARIABLE') {
      const perField = fieldErrorsOf(error)
      if (Object.keys(perField).length > 0) {
        setFieldErrors(perField)
        return
      }
    }
    setActionError(errorText(error, fallback))
  }

  async function save() {
    if (!changes) return
    setBusy('save')
    setActionError(null)
    setNotice(null)
    try {
      const saved = await updateNotificationEvent(code, changes)
      show(saved)
      setNotice(`Cambios guardados (versión ${saved.template.version}). Las próximas notificaciones de este aviso en la bandeja usan esta configuración.`)
    } catch (error) {
      if (error instanceof ConflictError) {
        setActionError(CONFLICT_MESSAGE)
        reload()
      } else {
        showFailure(error, 'No se pudo guardar.')
      }
    } finally {
      setBusy(null)
    }
  }

  async function runPreview() {
    setBusy('preview')
    setActionError(null)
    try {
      setPreview(await previewNotificationEvent(code, { title: currentDraft.title, body: currentDraft.body }))
    } catch (error) {
      showFailure(error, 'No se pudo generar la vista previa.')
    } finally {
      setBusy(null)
    }
  }

  async function runTest() {
    setBusy('test')
    setActionError(null)
    setNotice(null)
    try {
      await sendNotificationEventTest(code, { title: currentDraft.title, body: currentDraft.body })
      setNotice('Se envió una notificación de prueba a tu bandeja, marcada como "Prueba". Nadie más la recibe.')
      void refresh()
    } catch (error) {
      showFailure(error, 'No se pudo enviar la notificación de prueba.')
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <BackLink />

      <div className="flex flex-col gap-2">
        <div className="flex flex-wrap items-center gap-2">
          <h1 className="text-xl font-semibold">{current.name}</h1>
          <Badge variant={current.is_active ? 'default' : 'secondary'}>{current.is_active ? 'Activo' : 'Inactivo'}</Badge>
          {current.criticality === 'CRITICAL' && <Badge variant="destructive">Crítico</Badge>}
        </div>
        <p className="flex flex-wrap gap-x-2 text-sm text-muted-foreground">
          <span>{notificationCategoryLabel(current.category)}</span>
          <span aria-hidden="true">·</span>
          <code className="text-xs">{current.code}</code>
          <span aria-hidden="true">·</span>
          <span>{`Versión ${current.template.version}`}</span>
        </p>
      </div>

      <div role="note" className="flex gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100">
        <InfoIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
        <p>{EMAIL_UNCHANGED_NOTICE}</p>
      </div>

      {invalidVariables.length > 0 && (
        <div role="alert" className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">
          {`Este texto usa variables que ya no existen (${invalidVariablesText(invalidVariables)}); la bandeja está usando el texto por defecto hasta que lo corrijas o lo restablezcas.`}
        </div>
      )}

      {actionError && (
        <p role="alert" className="text-sm text-destructive">
          {actionError}
        </p>
      )}
      {notice && (
        <p role="status" className="text-sm text-emerald-700 dark:text-emerald-400">
          {notice}
        </p>
      )}

      <Card>
        <CardHeader>
          <CardTitle>Texto en la bandeja</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-4">
          <TemplateEditor
            title={currentDraft.title}
            body={currentDraft.body}
            onChange={(text) => updateDraft(text)}
            variables={current.variables}
            limits={current.limits}
            disabled={!canManage}
            serverErrors={fieldErrors}
          />
          <div className="flex flex-wrap gap-2">
            {canManage && (
              <Button type="button" variant="ghost" onClick={() => updateDraft({ title: current.defaults.title, body: current.defaults.body })}>
                Restablecer texto por defecto
              </Button>
            )}
            <Button type="button" variant="outline" disabled={hasTextErrors || busy !== null} onClick={() => void runPreview()}>
              Vista previa
            </Button>
            {canManage && (
              <Button type="button" variant="outline" disabled={hasTextErrors || busy !== null} onClick={() => void runTest()}>
                Probar en mi bandeja
              </Button>
            )}
          </div>
          {preview && (
            <section aria-label="Vista previa en la campana" className="flex flex-col gap-1.5">
              <span className="text-xs font-medium text-muted-foreground">Vista previa con datos de ejemplo, tal como se verá en la campana</span>
              <div className="max-w-sm rounded-lg border bg-popover px-3 py-2.5 shadow-sm">
                <p className="text-sm font-semibold break-words">{preview.title}</p>
                <p className="text-xs break-words text-muted-foreground">{preview.body}</p>
                <p className="mt-0.5 text-xs text-muted-foreground">{`${notificationCategoryLabel(current.category)} · hace un momento`}</p>
              </div>
              <PreviewLength preview={preview} limits={current.limits} />
            </section>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Activación y criticidad</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-5">
          <div className="flex flex-col gap-1.5">
            <div className="flex items-center gap-3">
              <Switch
                id={`${id}-active`}
                aria-labelledby={`${id}-active-label`}
                aria-describedby={`${id}-active-help`}
                checked={currentDraft.is_active}
                disabled={!canManage || isCritical}
                onCheckedChange={(checked) => updateDraft({ is_active: checked })}
              />
              <Label id={`${id}-active-label`} htmlFor={`${id}-active`}>
                Activo en la bandeja
              </Label>
            </div>
            <p id={`${id}-active-help`} className="text-sm text-muted-foreground">
              {isCritical
                ? CRITICAL_EXPLANATION
                : 'Inactivo: el aviso deja de aparecer en la campana; el correo sigue saliendo como siempre y las notificaciones que ya están en las bandejas no se borran.'}
            </p>
          </div>
          <div className="flex w-full flex-col gap-1.5 sm:w-56">
            <Label>Criticidad</Label>
            <Select
              items={criticalityItems(current.criticality)}
              value={currentDraft.criticality}
              disabled={!canManage}
              onValueChange={(selected) => selected && changeCriticality(selected as NotificationCriticality)}
            >
              <SelectTrigger aria-label="Criticidad" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {criticalityItems(current.criticality).map((item) => (
                  <SelectItem key={item.value} value={item.value}>
                    {item.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <p className="text-xs text-muted-foreground">Un aviso crítico siempre está activo en la bandeja.</p>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Destinatarios en la bandeja</CardTitle>
        </CardHeader>
        <CardContent>
          <RecipientRolesField
            mode={current.recipient_mode}
            permissionCode={current.permission_code}
            permissionCodes={current.permission_codes}
            availableRoles={current.available_roles}
            selectedRoles={current.roles}
            value={currentDraft.role_ids}
            onChange={(roleIds) => updateDraft({ role_ids: roleIds })}
            disabled={!canManage}
          />
        </CardContent>
      </Card>

      {canManage && (
        <div className="flex flex-wrap items-center justify-end gap-2">
          {changes && <span className="text-sm text-muted-foreground">Hay cambios sin guardar.</span>}
          <Button type="button" variant="outline" disabled={!changes || busy !== null} onClick={() => show(current)}>
            Descartar cambios
          </Button>
          <Button type="button" disabled={!changes || hasTextErrors || busy !== null} onClick={() => void save()}>
            Guardar cambios
          </Button>
        </div>
      )}

      <Card>
        <CardContent>
          <VersionHistory
            code={code}
            currentVersion={current.template.version}
            canRestore={canManage}
            hasUnsavedChanges={changes !== null}
            onRestored={(restored) => {
              show(restored)
              setActionError(null)
              setNotice(`Texto restaurado: ahora la vigente es la versión ${restored.template.version} (la activación, la criticidad y los roles no cambiaron).`)
            }}
            onConflict={reload}
          />
        </CardContent>
      </Card>
    </div>
  )
}

/**
 * Revisión de seguridad B4 (contracts §4): la vista previa ya no se recorta.
 * Muestra el largo armado con los ejemplos frente al límite; `near_limit`
 * advierte que con datos reales más largos podría pasarse (y entonces la
 * bandeja usa el texto por defecto, FR-008); si ya lo pasa, aviso rojo.
 */
function PreviewLength({ preview, limits }: { preview: NotificationPreview; limits: { title: number; body: number } }) {
  const length = preview.length ?? { title: Array.from(preview.title).length, body: Array.from(preview.body).length }
  const over = (['title', 'body'] as const).filter((field) => length[field] > limits[field])
  return (
    <div className="flex flex-col gap-1.5">
      <p className="text-xs text-muted-foreground tabular-nums">
        {`Título armado: ${length.title} / ${limits.title} · Cuerpo armado: ${length.body} / ${limits.body}`}
      </p>
      {over.length > 0 ? (
        <p className="rounded-lg border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive">
          {`Con los datos de ejemplo ${over.map((field) => `el ${field === 'title' ? 'título' : 'cuerpo'} pasa el límite de ${limits[field]} caracteres`).join(' y ')}; la bandeja usaría el texto por defecto. Acórtalo antes de guardar.`}
        </p>
      ) : (
        preview.near_limit && (
          <p className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">
            Con datos reales más largos (por ejemplo, razones sociales) el texto podría pasar el límite; en ese caso la bandeja usará el texto por defecto.
          </p>
        )
      )}
    </div>
  )
}

function BackLink() {
  return (
    <Link
      href={NOTIFICATION_EVENTS_PATH}
      className="inline-flex items-center gap-1 self-start text-sm font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400"
    >
      <ArrowLeftIcon aria-hidden="true" className="size-4" />
      Volver a Notificaciones
    </Link>
  )
}
