'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useId, useState } from 'react'
import { DownloadIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import {
  Combobox,
  ComboboxContent,
  ComboboxEmpty,
  ComboboxIcon,
  ComboboxInput,
  ComboboxItem,
  ComboboxItemIndicator,
  ComboboxList,
  ComboboxTrigger,
} from '@/components/ui/combobox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { formatAbsoluteDateTime } from '@/features/notifications/notificationFormat'
import { exportMailHistory, listMailHistory, mailHistoryRejectionOf } from 'app/features/admin/mailHistoryApi'
import {
  MAIL_CATEGORY_LABEL,
  MAIL_STATUS_LABEL,
  type MailCategory,
  type MailHistoryFilters,
  type MailHistoryList,
  type MailStatus,
  type MailTypeOption,
} from 'app/features/admin/mailHistoryTypes'
import { NotFoundError } from 'app/lib/api-client'
import { useRequireAuth } from 'app/provider/auth'
import { MailStatusBadge } from './MailStatusBadge'
import { EXPORT_TOO_LARGE_MESSAGE, mailHistoryHref, mailHistoryListUrl } from './mailHistoryFormat'

const ALL = 'all'
const LINK_CLASS = 'font-medium text-blue-700 underline-offset-4 hover:underline dark:text-blue-400'
/** Espera tras la última tecla antes de aplicar destinatario o asunto. */
export const TEXT_FILTER_DEBOUNCE_MS = 400

type Option = { value: string; label: string }

const STATUS_ITEMS: Option[] = [
  { value: ALL, label: 'Todos' },
  ...(['SENT', 'FAILED', 'QUEUED'] as MailStatus[]).map((status) => ({ value: status, label: MAIL_STATUS_LABEL[status] })),
]

const CATEGORY_ITEMS: Option[] = [
  { value: ALL, label: 'Todas' },
  ...(['BUSINESS', 'ACCOUNT'] as MailCategory[]).map((category) => ({ value: category, label: MAIL_CATEGORY_LABEL[category] })),
]

const ALL_ORGANIZATIONS: Option = { value: ALL, label: 'Todas' }

function FilterSelect({ label, items, value, onChange }: { label: string; items: Option[]; value: string; onChange: (value: string) => void }) {
  return (
    <div className="flex min-w-0 flex-col gap-1.5">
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

function matchesQuery(item: Option, query: string): boolean {
  const needle = query.trim().toLowerCase()
  return needle === '' || item.label.toLowerCase().includes(needle)
}

/** Organizaciones con búsqueda (`meta.organizations`): pueden ser muchas, un Select plano no sirve. */
function OrganizationFilter({
  options,
  value,
  onChange,
}: {
  options: Option[]
  value: number | undefined
  onChange: (id: number | undefined) => void
}) {
  const items = [ALL_ORGANIZATIONS, ...options]
  const selected =
    value === undefined ? ALL_ORGANIZATIONS : (options.find((option) => option.value === String(value)) ?? { value: String(value), label: `Organización #${value}` })
  return (
    <div className="flex min-w-0 flex-col gap-1.5">
      <Label>Organización</Label>
      <Combobox
        items={items}
        value={selected}
        onValueChange={(next: Option | null) => onChange(!next || next.value === ALL ? undefined : Number(next.value))}
        isItemEqualToValue={(a: Option, b: Option) => a.value === b.value}
        itemToStringLabel={(item: Option) => item.label}
        filter={matchesQuery}
      >
        <ComboboxTrigger aria-label="Organización" className="h-8 w-full dark:bg-input/30">
          <span className="truncate">{selected.label}</span>
          <ComboboxIcon />
        </ComboboxTrigger>
        <ComboboxContent>
          <ComboboxInput placeholder="Buscar organización…" />
          <ComboboxEmpty>Ninguna organización coincide.</ComboboxEmpty>
          <ComboboxList>
            {(item: Option) => (
              <ComboboxItem key={item.value} value={item}>
                <span>{item.label}</span>
                <ComboboxItemIndicator />
              </ComboboxItem>
            )}
          </ComboboxList>
        </ComboboxContent>
      </Combobox>
    </div>
  )
}

function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}

function withoutEmpty(filters: MailHistoryFilters): MailHistoryFilters {
  const next = { ...filters }
  for (const key of Object.keys(next) as Array<keyof MailHistoryFilters>) {
    const value = next[key]
    if (value === undefined || (typeof value === 'string' && value.trim() === '')) delete next[key]
  }
  return next
}

/**
 * Spec 024 (T012, US1, FR-007, FR-013, FR-014, contracts §1; T019, US4,
 * FR-012, §5): "Historial de correos" (`/admin/mail-history`) del grupo
 * Administración, solo staff con `notifications.history.read`.
 *   - Filtros en la URL: estado, categoría, tipo (de `meta.mail_types`,
 *     acotado a la categoría elegida), organización (buscable, de
 *     `meta.organizations`), destinatario,
 *     rango de fechas y asunto. Cambiar un filtro vuelve a la página 1.
 *   - Tabla paginada (25 por página, más reciente primero): fecha, estado,
 *     tipo, destinatario, organización, asunto (enlace al detalle, con la
 *     marca "Reenvío") e intentos.
 *   - "Exportar CSV" solo con `meta.permissions.export`: descarga lo que
 *     muestran los filtros actuales (sin la página).
 * Sin frame de Figma: mismo lenguaje que "Notificaciones" (spec 023).
 */
export function MailHistoryListScreen({ initialFilters = {}, initialPage = 1 }: { initialFilters?: MailHistoryFilters; initialPage?: number } = {}) {
  const { isAuthorized } = useRequireAuth('notifications.history.read', { requirePlatformStaff: true })
  const router = useRouter()
  const ids = useId()
  const [filters, setFilters] = useState<MailHistoryFilters>(initialFilters)
  const [page, setPage] = useState(initialPage)
  const [recipientDraft, setRecipientDraft] = useState(initialFilters.recipient ?? '')
  const [subjectDraft, setSubjectDraft] = useState(initialFilters.q ?? '')
  const [result, setResult] = useState<{ key: string; list: MailHistoryList } | null>(null)
  const [knownTypes, setKnownTypes] = useState<MailTypeOption[]>([])
  const [organizations, setOrganizations] = useState<Option[]>([])
  const [error, setError] = useState<string | null>(null)
  const [exportError, setExportError] = useState<string | null>(null)
  const [isExporting, setIsExporting] = useState(false)
  const requestKey = JSON.stringify({ filters, page })

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    listMailHistory({ ...filters, page })
      .then((list) => {
        if (cancelled) return
        setResult({ key: requestKey, list })
        // Los tipos se acumulan: elegir uno no esconde los demás.
        setKnownTypes((previous) => {
          const missing = (list.meta?.mail_types ?? []).filter((type) => !previous.some((known) => known.key === type.key))
          return missing.length > 0 ? [...previous, ...missing] : previous
        })
        // Igual con las organizaciones (`meta.organizations`: solo las que tienen correos).
        setOrganizations((previous) => {
          const missing = (list.meta?.organizations ?? [])
            .filter((organization) => !previous.some((known) => known.value === String(organization.id)))
            .map((organization) => ({ value: String(organization.id), label: organization.name }))
          return missing.length > 0 ? [...previous, ...missing].sort((a, b) => a.label.localeCompare(b.label, 'es')) : previous
        })
        setError(null)
      })
      .catch((caught) => {
        if (cancelled) return
        setError(caught instanceof NotFoundError ? 'Esta página no existe.' : caught instanceof Error ? caught.message : 'No se pudo cargar el historial.')
      })
    return () => {
      cancelled = true
    }
    // `requestKey` resume `filters` y `page`.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, requestKey])

  function apply(nextFilters: MailHistoryFilters, nextPage = 1) {
    const clean = withoutEmpty(nextFilters)
    setFilters(clean)
    setPage(nextPage)
    router.replace(mailHistoryListUrl(clean, nextPage), { scroll: false })
  }

  function changeFilter(patch: Partial<MailHistoryFilters>) {
    apply({ ...filters, ...patch })
  }

  // Destinatario y asunto se aplican al dejar de escribir.
  useEffect(() => {
    const recipient = recipientDraft.trim()
    const subject = subjectDraft.trim()
    if (recipient === (filters.recipient ?? '') && subject === (filters.q ?? '')) return
    const timer = setTimeout(() => changeFilter({ recipient: recipient || undefined, q: subject || undefined }), TEXT_FILTER_DEBOUNCE_MS)
    return () => clearTimeout(timer)
    // Solo los borradores disparan la espera; `filters` se lee al vencer.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [recipientDraft, subjectDraft])

  if (!isAuthorized) return <EcoLinkSpinner />

  function changeCategory(value: string) {
    const category = value === ALL ? undefined : (value as MailCategory)
    const currentType = knownTypes.find((type) => type.key === filters.mail_type)
    const keepType = !category || !currentType || currentType.category === category
    changeFilter({ category, mail_type: keepType ? filters.mail_type : undefined })
  }

  function clearFilters() {
    setRecipientDraft('')
    setSubjectDraft('')
    apply({})
  }

  async function exportCsv() {
    setIsExporting(true)
    setExportError(null)
    try {
      const file = await exportMailHistory(filters)
      saveBlob(file.blob, file.filename)
    } catch (caught) {
      const rejection = mailHistoryRejectionOf(caught)
      setExportError(
        rejection?.code === 'EXPORT_TOO_LARGE'
          ? EXPORT_TOO_LARGE_MESSAGE
          : (rejection?.message ?? (caught instanceof Error ? caught.message : 'No se pudo exportar el historial.'))
      )
    } finally {
      setIsExporting(false)
    }
  }

  const current = result?.key === requestKey ? result.list : null
  const meta = current?.meta
  // contracts §1 `meta.permissions.export` (exige además `.read`); el permiso de la sesión no basta.
  const canExport = Boolean((current ?? result?.list)?.meta?.permissions?.export)
  const types =
    filters.mail_type && !knownTypes.some((type) => type.key === filters.mail_type)
      ? [...knownTypes, { key: filters.mail_type, label: filters.mail_type, category: filters.category ?? 'BUSINESS' }]
      : knownTypes
  const typeItems: Option[] = [
    { value: ALL, label: 'Todos' },
    ...types.filter((type) => !filters.category || type.category === filters.category || type.key === filters.mail_type).map((type) => ({ value: type.key, label: type.label })),
  ]
  const hasFilters = Object.keys(filters).length > 0 || recipientDraft.trim() !== '' || subjectDraft.trim() !== ''
  const recipientId = `${ids}-recipient`
  const subjectId = `${ids}-subject`
  const fromId = `${ids}-from`
  const toId = `${ids}-to`

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <Card>
        <CardContent>
          <div role="group" aria-label="Filtros" className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <FilterSelect label="Estado" items={STATUS_ITEMS} value={filters.status ?? ALL} onChange={(value) => changeFilter({ status: value === ALL ? undefined : (value as MailStatus) })} />
            <FilterSelect label="Categoría" items={CATEGORY_ITEMS} value={filters.category ?? ALL} onChange={changeCategory} />
            <FilterSelect label="Tipo de correo" items={typeItems} value={filters.mail_type ?? ALL} onChange={(value) => changeFilter({ mail_type: value === ALL ? undefined : value })} />
            <OrganizationFilter
              options={organizations}
              value={filters.organization_id}
              onChange={(organizationId) => changeFilter({ organization_id: organizationId })}
            />
            <div className="flex min-w-0 flex-col gap-1.5">
              <Label htmlFor={recipientId}>Destinatario</Label>
              <Input id={recipientId} type="search" placeholder="Correo o nombre" maxLength={255} value={recipientDraft} onChange={(event) => setRecipientDraft(event.target.value)} />
            </div>
            <div className="flex min-w-0 flex-col gap-1.5">
              <Label htmlFor={subjectId}>Asunto</Label>
              <Input id={subjectId} type="search" placeholder="Buscar en el asunto" maxLength={255} value={subjectDraft} onChange={(event) => setSubjectDraft(event.target.value)} />
            </div>
            <div className="flex min-w-0 flex-col gap-1.5">
              <Label htmlFor={fromId}>Desde</Label>
              <Input id={fromId} type="date" value={filters.from ?? ''} max={filters.to} onChange={(event) => changeFilter({ from: event.target.value || undefined })} />
            </div>
            <div className="flex min-w-0 flex-col gap-1.5">
              <Label htmlFor={toId}>Hasta</Label>
              <Input id={toId} type="date" value={filters.to ?? ''} min={filters.from} onChange={(event) => changeFilter({ to: event.target.value || undefined })} />
            </div>
          </div>
          {hasFilters && (
            <div className="mt-3 flex justify-end">
              <Button type="button" variant="ghost" onClick={clearFilters}>
                Limpiar filtros
              </Button>
            </div>
          )}
        </CardContent>
      </Card>

      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-muted-foreground">{meta ? (meta.total === 1 ? '1 correo' : `${meta.total.toLocaleString('es-CO')} correos`) : ' '}</p>
        {canExport && (
          <Button type="button" variant="outline" disabled={isExporting} onClick={() => void exportCsv()}>
            <DownloadIcon aria-hidden="true" />
            {isExporting ? 'Exportando…' : 'Exportar CSV'}
          </Button>
        )}
      </div>

      {exportError && (
        <p role="alert" className="text-sm text-destructive">
          {exportError}
        </p>
      )}

      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}

      {!current ? (
        error ? null : <EcoLinkSpinner />
      ) : current.data.length === 0 ? (
        <p className="text-sm text-muted-foreground">{Object.keys(filters).length > 0 ? 'Ningún correo coincide con los filtros.' : 'Todavía no hay correos en el historial.'}</p>
      ) : (
        <>
          <div className="overflow-x-auto rounded-lg border">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Fecha</TableHead>
                  <TableHead>Estado</TableHead>
                  <TableHead>Tipo</TableHead>
                  <TableHead>Destinatario</TableHead>
                  <TableHead>Organización</TableHead>
                  <TableHead>Asunto</TableHead>
                  <TableHead className="text-right">Intentos</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {current.data.map((row) => (
                  <TableRow key={row.uuid}>
                    <TableCell className="min-w-32 text-sm whitespace-normal">
                      <time dateTime={row.created_at}>{formatAbsoluteDateTime(row.created_at)}</time>
                    </TableCell>
                    <TableCell>
                      <MailStatusBadge status={row.status} />
                    </TableCell>
                    <TableCell className="min-w-44 text-sm whitespace-normal">
                      <span className="flex flex-col">
                        <span>{row.mail_type_label}</span>
                        <span className="text-xs text-muted-foreground">{MAIL_CATEGORY_LABEL[row.category] ?? row.category}</span>
                      </span>
                    </TableCell>
                    <TableCell className="text-sm">
                      <span className="flex flex-col">
                        {row.recipient_user && <span>{row.recipient_user.name}</span>}
                        <span className={row.recipient_user ? 'text-xs text-muted-foreground' : undefined}>{row.recipient_email}</span>
                      </span>
                    </TableCell>
                    <TableCell className="text-sm">{row.organization ? row.organization.name : <span className="text-muted-foreground">Sin organización</span>}</TableCell>
                    <TableCell className="min-w-56 whitespace-normal">
                      <span className="flex flex-wrap items-center gap-1.5">
                        <Link href={mailHistoryHref(row.uuid)} className={LINK_CLASS}>
                          {row.subject}
                        </Link>
                        {row.is_resend && <Badge variant="outline">Reenvío</Badge>}
                      </span>
                    </TableCell>
                    <TableCell className="text-right text-sm tabular-nums">{row.attempts}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>

          {meta && meta.last_page > 1 && (
            <nav aria-label="Paginación" className="flex items-center justify-end gap-3 text-sm">
              <Button type="button" variant="outline" size="sm" disabled={page <= 1} onClick={() => apply(filters, page - 1)}>
                Anterior
              </Button>
              <span>{`Página ${meta.current_page} de ${meta.last_page}`}</span>
              <Button type="button" variant="outline" size="sm" disabled={page >= meta.last_page} onClick={() => apply(filters, page + 1)}>
                Siguiente
              </Button>
            </nav>
          )}
        </>
      )}
    </div>
  )
}
