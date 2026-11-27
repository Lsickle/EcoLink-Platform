'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useState } from 'react'
import { InfoIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { formatAbsoluteDateTime } from '@/features/notifications/notificationFormat'
import { listNotificationEvents } from 'app/features/admin/notificationEventsApi'
import {
  NOTIFICATION_CRITICALITY_LABEL,
  type ListNotificationEventsParams,
  type NotificationCriticality,
  type NotificationEventList,
  type NotificationEventRow,
} from 'app/features/admin/notificationEventsTypes'
import { NOTIFICATION_CATEGORY_LABEL, notificationCategoryLabel } from 'app/features/notifications/notificationsTypes'
import { NotFoundError } from 'app/lib/api-client'
import { useRequireAuth } from 'app/provider/auth'
import { EMAIL_UNCHANGED_NOTICE, notificationEventHref, notificationEventsListUrl } from './notificationEventFormat'

const ALL = 'all'
const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'
const CATEGORY_ORDER = Object.keys(NOTIFICATION_CATEGORY_LABEL)

type Option = { value: string; label: string }

const STATUS_ITEMS: Option[] = [
  { value: ALL, label: 'Todos' },
  { value: '1', label: 'Activos' },
  { value: '0', label: 'Inactivos' },
]

const CRITICALITY_ITEMS: Option[] = [
  { value: ALL, label: 'Todas' },
  { value: 'CRITICAL', label: NOTIFICATION_CRITICALITY_LABEL.CRITICAL },
  { value: 'NORMAL', label: NOTIFICATION_CRITICALITY_LABEL.NORMAL },
]

function FilterSelect({ label, items, value, onChange }: { label: string; items: Option[]; value: string; onChange: (value: string) => void }) {
  return (
    <div className="flex w-full min-w-44 flex-col gap-1.5 sm:w-52">
      <Label>{label}</Label>
      <Select items={items} value={value} onValueChange={(selected) => onChange(selected ? String(selected) : ALL)}>
        <SelectTrigger aria-label={label} className="w-full">
          <SelectValue placeholder={items[0]?.label} />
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
  )
}

function recipientsText(row: NotificationEventRow): string {
  if (row.recipient_mode === 'FIXED') return 'Fijos'
  const names = (row.roles ?? []).map((role) => role.name)
  if (names.length > 0) return names.join(', ')
  if (row.role_count === 0) return 'Todos los del permiso'
  return row.role_count === 1 ? '1 rol' : `${row.role_count} roles`
}

/** Módulos en el orden de la spec 022; los que el cliente no conozca, al final. */
function groupRows(rows: NotificationEventRow[]): Array<{ category: string; rows: NotificationEventRow[] }> {
  const groups = new Map<string, NotificationEventRow[]>()
  for (const row of rows) groups.set(row.category, [...(groups.get(row.category) ?? []), row])
  const rank = (category: string) => {
    const index = CATEGORY_ORDER.indexOf(category)
    return index === -1 ? CATEGORY_ORDER.length : index
  }
  return Array.from(groups.entries()).sort(([a], [b]) => rank(a) - rank(b)).map(([category, entries]) => ({ category, rows: entries }))
}

/**
 * Spec 023 (T021, US5, FR-001, FR-016, FR-017, contracts §1): lista
 * "Notificaciones" (`/admin/notification-events`) del grupo Administración,
 * solo staff con `notifications.templates.read`.
 *   - Avisos agrupados por módulo (etiquetas en español de la spec 022), cada
 *     grupo con su conteo y una tabla: aviso (enlace a la configuración),
 *     estado en la bandeja, criticidad, destinatarios en la bandeja y último cambio.
 *   - Filtros módulo / estado / criticidad en la URL (`?category=&active=1|0&criticality=`),
 *     aplicados por el servidor; las opciones de módulo salen de `meta.categories`.
 *   - Aviso visible: el correo no cambia con esta configuración.
 * Sin frame de Figma: mismo lenguaje que la bandeja de certificados (spec 021).
 */
export function NotificationEventsListScreen({ initialFilters = {} }: { initialFilters?: ListNotificationEventsParams } = {}) {
  const { isAuthorized } = useRequireAuth('notifications.templates.read', { requirePlatformStaff: true })
  const router = useRouter()
  const [filters, setFilters] = useState<ListNotificationEventsParams>(initialFilters)
  const [result, setResult] = useState<{ key: string; list: NotificationEventList } | null>(null)
  const [knownCategories, setKnownCategories] = useState<string[]>([])
  const [error, setError] = useState<string | null>(null)
  const requestKey = JSON.stringify(filters)

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    listNotificationEvents(filters)
      .then((list) => {
        if (cancelled) return
        setResult({ key: requestKey, list })
        // Las opciones de módulo se acumulan: elegir uno no esconde los demás.
        setKnownCategories((previous) => {
          const missing = (list.meta?.categories ?? []).filter((category) => !previous.includes(category))
          return missing.length > 0 ? [...previous, ...missing] : previous
        })
        setError(null)
      })
      .catch((caught) => {
        if (cancelled) return
        setError(caught instanceof NotFoundError ? 'Esta página no existe.' : caught instanceof Error ? caught.message : 'No se pudieron cargar los avisos.')
      })
    return () => {
      cancelled = true
    }
    // `requestKey` resume `filters`.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, requestKey])

  if (!isAuthorized) return <EcoLinkSpinner />

  function applyFilters(next: ListNotificationEventsParams) {
    setFilters(next)
    router.replace(notificationEventsListUrl(next), { scroll: false })
  }

  function changeFilter(patch: Partial<ListNotificationEventsParams>) {
    const next: ListNotificationEventsParams = { ...filters, ...patch }
    for (const key of Object.keys(next) as Array<keyof ListNotificationEventsParams>) {
      if (next[key] === undefined) delete next[key]
    }
    applyFilters(next)
  }

  const current = result?.key === requestKey ? result.list : null
  const categories = filters.category && !knownCategories.includes(filters.category) ? [...knownCategories, filters.category] : knownCategories
  const categoryItems: Option[] = [{ value: ALL, label: 'Todos' }, ...categories.map((category) => ({ value: category, label: notificationCategoryLabel(category) }))]
  const hasFilters = Object.keys(filters).length > 0
  const groups = current ? groupRows(current.data) : []

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <div role="note" className="flex gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100">
        <InfoIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
        <p>{EMAIL_UNCHANGED_NOTICE}</p>
      </div>

      <Card>
        <CardContent>
          <div role="group" aria-label="Filtros" className="flex flex-wrap items-end gap-3">
            <FilterSelect
              label="Módulo"
              items={categoryItems}
              value={filters.category ?? ALL}
              onChange={(value) => changeFilter({ category: value === ALL ? undefined : value })}
            />
            <FilterSelect
              label="Estado"
              items={STATUS_ITEMS}
              value={filters.active === undefined ? ALL : filters.active ? '1' : '0'}
              onChange={(value) => changeFilter({ active: value === ALL ? undefined : value === '1' })}
            />
            <FilterSelect
              label="Criticidad"
              items={CRITICALITY_ITEMS}
              value={filters.criticality ?? ALL}
              onChange={(value) => changeFilter({ criticality: value === ALL ? undefined : (value as NotificationCriticality) })}
            />
            {hasFilters && (
              <Button type="button" variant="ghost" onClick={() => applyFilters({})}>
                Limpiar filtros
              </Button>
            )}
          </div>
        </CardContent>
      </Card>

      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}

      {!current ? (
        error ? null : <EcoLinkSpinner />
      ) : groups.length === 0 ? (
        <p className="text-sm text-muted-foreground">{hasFilters ? 'Ningún aviso coincide con los filtros.' : 'No hay avisos para administrar.'}</p>
      ) : (
        groups.map((group) => {
          const headingId = `notification-events-${group.category}`
          return (
            <section key={group.category} aria-labelledby={headingId} className="flex flex-col gap-2">
              <div className="flex items-center gap-2">
                <h2 id={headingId} className="text-base font-semibold">
                  {notificationCategoryLabel(group.category)}
                </h2>
                <Badge variant="secondary" aria-label={`${group.rows.length} avisos`}>
                  {group.rows.length}
                </Badge>
              </div>
              <div className="overflow-x-auto rounded-lg border">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Aviso</TableHead>
                      <TableHead>Estado en la bandeja</TableHead>
                      <TableHead>Criticidad</TableHead>
                      <TableHead>Destinatarios en la bandeja</TableHead>
                      <TableHead>Último cambio</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {group.rows.map((row) => (
                      <TableRow key={row.code}>
                        <TableCell className="min-w-56 whitespace-normal">
                          <Link href={notificationEventHref(row.code)} className={LINK_CLASS}>
                            {row.name}
                          </Link>
                        </TableCell>
                        <TableCell>
                          <Badge variant={row.is_active ? 'default' : 'secondary'}>{row.is_active ? 'Activo' : 'Inactivo'}</Badge>
                        </TableCell>
                        <TableCell>
                          {row.criticality === 'CRITICAL' ? (
                            <Badge variant="destructive">{NOTIFICATION_CRITICALITY_LABEL.CRITICAL}</Badge>
                          ) : (
                            <span className="text-sm text-muted-foreground">{NOTIFICATION_CRITICALITY_LABEL[row.criticality] ?? row.criticality}</span>
                          )}
                        </TableCell>
                        <TableCell className="text-sm">{recipientsText(row)}</TableCell>
                        <TableCell className="text-sm whitespace-nowrap">
                          {row.updated_at ? (
                            <span className="flex flex-col">
                              <time dateTime={row.updated_at}>{formatAbsoluteDateTime(row.updated_at)}</time>
                              <span className="text-xs text-muted-foreground">{row.updated_by?.name ?? 'Sistema'}</span>
                            </span>
                          ) : (
                            <span className="text-muted-foreground">Sin cambios</span>
                          )}
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            </section>
          )
        })
      )}
    </div>
  )
}
