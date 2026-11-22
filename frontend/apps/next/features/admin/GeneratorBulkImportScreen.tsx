'use client'

import { useEffect, useState, type FormEvent } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  ApiValidationError,
  correctGeneratorBulkImportInvitedEmail,
  downloadGeneratorBulkImportTemplate,
  fetchGeneratorBulkImport,
  fetchGeneratorBulkImports,
  importGeneratorsBulk,
} from 'app/features/admin/api'
import type { GeneratorBulkImport, GeneratorBulkImportItem } from 'app/features/admin/types'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from './OrganizationSearchSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { BulkImportProgress, BulkImportStatusBadge, RecentBulkImports, formatBulkImportDateTime } from './bulk-import/BulkImportParts'
import { isFinalBulkImportStatus as isFinal, useBulkImportPolling } from './bulk-import/useBulkImportPolling'

function errorMessage(error: unknown): string {
  if (error instanceof ApiValidationError) {
    return error.firstError('file') ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

// Spec 018 research R7: el sondeo, el historial y las piezas visuales
// comunes viven en ./bulk-import, compartidos con la carga de Residuos.

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

type BulkImportFieldDoc = {
  column: string
  required: boolean
  format: string
  notes?: string
}

// Tabla de referencia de las 13 columnas de la plantilla, en el MISMO orden que
// `GeneratorBulkImportTemplate::COLUMNS` (backend). Desde 2026-11-02 la
// plantilla la arma el backend (.xlsx con listas desplegables), así que esta
// tabla ya solo documenta. Verificado contra el backend real
// (REQUIRED_COLUMNS, assertValidTaxIdType(), resolveLocation()).
const BULK_IMPORT_FIELDS: BulkImportFieldDoc[] = [
  {
    column: 'identificacion',
    required: true,
    format: 'Texto, máx. 30 caracteres',
    notes: 'Junto con tipo_identificacion identifica al Generador; si el par ya existe, esta fila solo vincula -- no se editan sus datos.',
  },
  { column: 'tipo_identificacion', required: true, format: 'NIT, CC o CE' },
  { column: 'razon_social', required: true, format: 'Texto, máx. 255 caracteres', notes: 'Razón social; se ignora si el NIT ya existe.' },
  { column: 'nombre_comercial', required: false, format: 'Texto, máx. 255 caracteres', notes: 'Nombre comercial.' },
  {
    column: 'correo_organizacion',
    required: true,
    format: 'Correo electrónico',
    notes: 'Obligatorio SOLO cuando el NIT es de un Generador nuevo; si el NIT ya existe en el sistema, esta columna se ignora.',
  },
  { column: 'telefono_organizacion', required: false, format: 'Texto, máx. 30 caracteres' },
  {
    column: 'nombre_usuario',
    required: false,
    format: 'Texto, máx. 100 caracteres, único',
    notes: 'Solo se lee de la primera fila de cada NIT nuevo; si se omite, se genera automáticamente.',
  },
  { column: 'nombre_sede', required: true, format: 'Texto, máx. 255 caracteres', notes: 'Nombre de la sede -- una fila = una sede.' },
  { column: 'codigo_sede', required: false, format: 'Texto, único por organización' },
  // Ubicación obligatoria por sede (decisión del usuario, 2026-11-02).
  { column: 'departamento', required: true, format: 'Lista desplegable de la plantilla' },
  {
    column: 'municipio',
    required: true,
    format: 'Lista desplegable de la plantilla',
    notes: 'Elige primero el departamento: la lista solo muestra sus municipios.',
  },
  {
    column: 'localidad',
    required: false,
    format: 'Lista desplegable de la plantilla',
    notes: 'Solo en Bogotá D.C., donde es obligatoria.',
  },
  { column: 'direccion_sede', required: true, format: 'Texto libre', notes: 'Ej: Cra 1 #2-3.' },
]

/**
 * Carga Masiva de Generadores (Excel .xlsx desde 2026-11-02, antes CSV) por Subgestor/Gestor -- autoservicio
 * confirmado por el usuario, 2026-08-11. Un archivo, una fila = una sede;
 * varias filas con el mismo NIT = varias sedes del mismo Generador. Si el
 * NIT ya existe como organización Generador, NO se tocan sus datos/sedes --
 * solo se crea/reactiva el vínculo (deduplicación confirmada por el
 * usuario, ver `GeneratorBulkImportService`).
 *
 * Sin frame de Figma -- diseño PROPUESTO. Gate manual (no `useRequireAuth`
 * con un solo permiso) porque el acceso es un OR entre dos permisos
 * distintos según el business_role de la organización actora
 * (`generator_subgestor_relationships.create` para Subgestor,
 * `generator_gestor_relationships.create` para Gestor) -- mismo criterio ya
 * usado puntualmente en `WasteDetailScreen.tsx` para gates de botón, aquí
 * aplicado al nivel de pantalla completa.
 */
export function GeneratorBulkImportScreen() {
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth()
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const permissions = user?.permissions ?? []

  const canActAsSubgestor = permissions.includes('generator_subgestor_relationships.create')
  const canActAsGestor = permissions.includes('generator_gestor_relationships.create')
  const canImport = isPlatformStaff || canActAsSubgestor || canActAsGestor

  const [onBehalfOfId, setOnBehalfOfId] = useState<number | null>(null)
  const [onBehalfOfLabel, setOnBehalfOfLabel] = useState<string | null>(null)
  const [linkAs, setLinkAs] = useState<'gestor' | 'subgestor' | ''>('')
  const [file, setFile] = useState<File | null>(null)
  const [isImporting, setIsImporting] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [isDownloadingTemplate, setIsDownloadingTemplate] = useState(false)

  // FR-023: fila cuyo correo se está corrigiendo.
  const [correcting, setCorrecting] = useState<GeneratorBulkImportItem | null>(null)
  const [correctionNotice, setCorrectionNotice] = useState<string | null>(null)

  // Solo se exige elegir "actuar como" explícitamente cuando el actor NO es
  // platform staff y tiene AMBAS capacidades (caso raro) -- ver mismo
  // criterio en GeneratorBulkImportController.
  const needsExplicitLinkAs = !isPlatformStaff && canActAsSubgestor && canActAsGestor

  // Staff: el historial se filtra por la organización elegida en "En nombre
  // de"; sin elegir, el backend devuelve todas.
  const historyOrganizationId = isPlatformStaff ? (onBehalfOfId ?? undefined) : undefined

  // FR-009 / FR-020: carga mostrada, sondeo cada 3 s e historial (spec 018 R7).
  const {
    current,
    currentError,
    isOpening,
    showUploaded,
    open,
    updateCurrent,
    history,
    isHistoryLoading,
    historyError,
    hasMoreHistory,
    loadMoreHistory,
  } = useBulkImportPolling<GeneratorBulkImport>({
    fetchList: fetchGeneratorBulkImports,
    fetchOne: fetchGeneratorBulkImport,
    enabled: isAuthorized && canImport,
    historyOrganizationId,
    errorMessage,
  })

  async function handleOpen(uuid: string) {
    if (await open(uuid)) setCorrectionNotice(null)
  }

  function handleCorrected(updated: GeneratorBulkImportItem) {
    updateCurrent((previous) => ({
      ...previous,
      items: previous.items?.map((row) => (row.row === updated.row ? updated : row)) ?? previous.items,
    }))
    setCorrecting(null)
    setCorrectionNotice(
      updated.invited_email ? `Se envió una nueva invitación a ${updated.invited_email}, con vigencia de 30 días.` : null
    )
  }

  async function handleDownloadTemplate() {
    setIsDownloadingTemplate(true)
    setError(null)
    try {
      await downloadGeneratorBulkImportTemplate()
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setIsDownloadingTemplate(false)
    }
  }

  async function handleImport() {
    if (!file) return
    if (isPlatformStaff && !onBehalfOfId) {
      setError('Selecciona en nombre de qué organización se ejecuta la carga.')
      return
    }
    if (needsExplicitLinkAs && !linkAs) {
      setError('Indica si esta carga vincula como Gestor o como Subgestor.')
      return
    }
    setIsImporting(true)
    setError(null)
    try {
      // Spec 001: 202 con la carga en cola; el resultado llega por sondeo.
      const queued = await importGeneratorsBulk(file, {
        onBehalfOfOrganizationId: isPlatformStaff ? (onBehalfOfId ?? undefined) : undefined,
        linkAs: linkAs || undefined,
      })
      setCorrectionNotice(null)
      showUploaded(queued)
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setIsImporting(false)
    }
  }

  if (!isAuthorized) {
    return (
      <EcoLinkSpinner />
    )
  }

  if (!canImport) {
    return (
      <p className="text-sm text-muted-foreground" role="status">
        No tiene permiso para realizar carga masiva de Generadores.
      </p>
    )
  }

  return (
    <div className="flex flex-col gap-4">
      <p className="text-sm text-muted-foreground">
        Descarga la plantilla Excel, llénala con tus Generadores clientes y sus sedes, y súbela. Si un NIT ya existe en el sistema, no se
        modifican sus datos -- solo se crea el vínculo contigo. La carga se procesa en segundo plano: puedes seguir
        trabajando y ver el resultado en Cargas recientes. El administrador de cada Generador nuevo recibe una
        invitación en el correo de la organización para activar su cuenta.
      </p>

      <div className="flex flex-col gap-3 rounded-xl border border-border p-4">
        {isPlatformStaff && (
          <OrganizationSearchSelect
            label="En nombre de"
            required
            htmlId="generatorBulkImport-onBehalfOf"
            selectedId={onBehalfOfId}
            selectedLabel={onBehalfOfLabel}
            onSelect={(org) => {
              setOnBehalfOfId(org.id)
              setOnBehalfOfLabel(org.legal_name)
            }}
            onClear={() => {
              setOnBehalfOfId(null)
              setOnBehalfOfLabel(null)
            }}
          />
        )}

        {needsExplicitLinkAs && (
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="generatorBulkImport-linkAs" required>Vincular como</Label>
            <select
              id="generatorBulkImport-linkAs"
              aria-required="true"
              className="h-9 rounded-lg border border-input bg-transparent px-2.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
              value={linkAs}
              onChange={(event) => setLinkAs(event.target.value as 'gestor' | 'subgestor' | '')}
            >
              <option value="">Selecciona…</option>
              <option value="subgestor">Subgestor</option>
              <option value="gestor">Gestor</option>
            </select>
          </div>
        )}

        <div className="flex flex-col gap-1.5">
          <div className="flex items-center justify-between gap-2">
            <Label htmlFor="generatorBulkImport-file" required>Archivo Excel</Label>
            <Button type="button" variant="outline" size="sm" disabled={isDownloadingTemplate} onClick={handleDownloadTemplate}>
              Descargar plantilla Excel
            </Button>
          </div>
          <Input
            id="generatorBulkImport-file"
            aria-required="true"
            type="file"
            accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            onChange={(event) => setFile(event.target.files?.[0] ?? null)}
          />
          <p className="text-xs text-muted-foreground">
            Solo la plantilla Excel (.xlsx), máximo 5MB. Una fila = una sede; repite el NIT para declarar varias
            sedes del mismo Generador. Departamento, municipio y localidad se eligen de listas en la plantilla.
            Formato de cada columna abajo.
          </p>
        </div>

        <div className="overflow-x-auto rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Columna</TableHead>
                <TableHead>Obligatoria</TableHead>
                <TableHead>Formato / valores válidos</TableHead>
                <TableHead>Nota</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {BULK_IMPORT_FIELDS.map((field) => (
                <TableRow key={field.column}>
                  <TableCell className="font-mono text-xs">{field.column}</TableCell>
                  <TableCell>{field.required ? 'Sí' : 'No'}</TableCell>
                  <TableCell>{field.format}</TableCell>
                  <TableCell className="text-muted-foreground">{field.notes ?? '—'}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>

        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}

        <div>
          <Button disabled={!file || isImporting} onClick={handleImport}>
            {isImporting ? 'Cargando…' : 'Cargar Generadores'}
          </Button>
        </div>
      </div>

      {isOpening && <EcoLinkSpinner />}

      {currentError && (
        <p className="text-sm text-destructive" role="alert">
          {currentError}
        </p>
      )}

      {current && !isFinal(current.status) && <BulkImportProgress bulkImport={current} />}

      {current && isFinal(current.status) && (
        <BulkImportResult
          bulkImport={current}
          notice={correctionNotice}
          onCorrectEmail={(row) => {
            setCorrectionNotice(null)
            setCorrecting(row)
          }}
        />
      )}

      <RecentBulkImports
        idPrefix="generatorBulkImport"
        organizationHeader="En nombre de"
        rows={history}
        isLoading={isHistoryLoading}
        error={historyError}
        currentUuid={current?.uuid ?? null}
        hasMore={hasMoreHistory}
        totals={(row) => `${row.created} nuevos · ${row.linked_existing} vinculados · ${row.error_count} con error`}
        onLoadMore={loadMoreHistory}
        onOpen={(uuid) => void handleOpen(uuid)}
      />

      {current && (
        <CorrectInvitedEmailDialog
          bulkImportUuid={current.uuid}
          item={correcting}
          onOpenChange={(open) => !open && setCorrecting(null)}
          onSaved={handleCorrected}
        />
      )}
    </div>
  )
}

function invitationLabel(item: GeneratorBulkImportItem): string | null {
  if (item.invitation_status === 'ACCEPTED') return 'Aceptada'
  if (item.invitation_status === 'PENDING') return 'Pendiente'
  if (item.invitation_status === 'INACTIVE') return 'Cuenta inactiva'
  return null
}

// FR-006 y FR-021: lo mismo que antes (creados, vinculados, errores por fila y
// detalle), sin contraseñas: cada administrador nuevo fue invitado por correo.
function BulkImportResult({
  bulkImport,
  notice,
  onCorrectEmail,
}: {
  bulkImport: GeneratorBulkImport
  notice: string | null
  onCorrectEmail: (item: GeneratorBulkImportItem) => void
}) {
  // Los ítems ERROR ya vienen en `errors`.
  const items = (bulkImport.items ?? []).filter((row) => row.outcome !== 'ERROR')
  const errors = bulkImport.errors ?? []
  const hasInvitations = items.some((row) => row.outcome === 'CREATED')
  const isFailed = bulkImport.status === 'FAILED'

  return (
    <section aria-label="Resultado de la carga" className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="text-sm font-medium">{bulkImport.original_filename}</h2>
        <BulkImportStatusBadge status={bulkImport.status} />
        <span className="text-xs text-muted-foreground">{formatBulkImportDateTime(bulkImport.created_at)}</span>
      </div>

      {isFailed && (
        <div className="flex flex-col gap-1 rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm" role="alert">
          {bulkImport.failure_reason && <p className="font-medium text-destructive">{bulkImport.failure_reason}</p>}
          {bulkImport.failed_at_row !== null && <p>Se detuvo en la fila {bulkImport.failed_at_row}.</p>}
          <p className="text-muted-foreground">
            Lo procesado hasta ese punto se conserva. Puedes subir de nuevo el archivo: los Generadores ya creados se
            vincularán como existentes, sin duplicarse.
          </p>
        </div>
      )}

      <p className="text-sm" role="status">
        <strong>{bulkImport.created}</strong> Generador(es) nuevo(s), <strong>{bulkImport.linked_existing}</strong>{' '}
        vinculado(s) a organizaciones ya existentes
        {bulkImport.error_count > 0 && (
          <>
            , <strong>{bulkImport.error_count}</strong> fila(s) con error
          </>
        )}
        .
      </p>

      {hasInvitations && (
        <p className="text-sm text-muted-foreground">
          Cada administrador nuevo recibió una invitación por correo para activar su cuenta, con vigencia de 30 días.
          Si un correo quedó mal en el archivo, puedes corregirlo mientras la invitación siga pendiente.
        </p>
      )}

      {notice && (
        <p className="text-sm text-primary" role="status">
          {notice}
        </p>
      )}

      {items.length > 0 && (
        <div className="overflow-x-auto rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Fila</TableHead>
                <TableHead>Generador</TableHead>
                <TableHead>NIT</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Sedes</TableHead>
                <TableHead>Usuario</TableHead>
                <TableHead>Invitación</TableHead>
                <TableHead>
                  <span className="sr-only">Acciones</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {items.map((row) => {
                const status = invitationLabel(row)
                return (
                  <TableRow key={`${row.row}-${row.tax_id}`}>
                    <TableCell>{row.row}</TableCell>
                    <TableCell>{row.legal_name}</TableCell>
                    <TableCell>{row.tax_id}</TableCell>
                    <TableCell>{row.outcome === 'LINKED_EXISTING' ? 'Vinculado (ya existía)' : 'Nuevo'}</TableCell>
                    <TableCell>{row.branches_created}</TableCell>
                    <TableCell>{row.invited_username ?? '—'}</TableCell>
                    <TableCell>
                      {row.invited_email ? (
                        <div className="flex flex-wrap items-center gap-2">
                          <span>Invitado a {row.invited_email}</span>
                          {status && <Badge variant={row.invitation_status === 'ACCEPTED' ? 'default' : 'secondary'}>{status}</Badge>}
                        </div>
                      ) : (
                        '—'
                      )}
                    </TableCell>
                    <TableCell className="text-right">
                      {row.can_correct_email && (
                        <Button
                          type="button"
                          variant="link"
                          size="sm"
                          aria-label={`Corregir correo de ${row.legal_name}`}
                          onClick={() => onCorrectEmail(row)}
                        >
                          Corregir correo
                        </Button>
                      )}
                    </TableCell>
                  </TableRow>
                )
              })}
            </TableBody>
          </Table>
        </div>
      )}

      {errors.length > 0 && (
        <ul className="flex flex-col gap-1 text-sm text-destructive" role="alert">
          {errors.map((rowError, index) => (
            <li key={`${rowError.row}-${index}`}>
              Fila {rowError.row}: {rowError.message}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

// FR-023 (aclaración 4): corregir el correo de un administrador pendiente; la
// invitación anterior se anula y se envía una nueva de 30 días.
function CorrectInvitedEmailDialog({
  bulkImportUuid,
  item,
  onOpenChange,
  onSaved,
}: {
  bulkImportUuid: string
  item: GeneratorBulkImportItem | null
  onOpenChange: (open: boolean) => void
  onSaved: (item: GeneratorBulkImportItem) => void
}) {
  const [email, setEmail] = useState('')
  const [formError, setFormError] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)

  useEffect(() => {
    setEmail('')
    setFormError(null)
  }, [item])

  async function handleSubmit(event: FormEvent) {
    event.preventDefault()
    if (!item) return
    const value = email.trim()
    if (!value) {
      setFormError('Escribe el correo del administrador.')
      return
    }
    if (!EMAIL_PATTERN.test(value)) {
      setFormError('Escribe un correo válido.')
      return
    }
    setIsSubmitting(true)
    setFormError(null)
    try {
      onSaved(await correctGeneratorBulkImportInvitedEmail(bulkImportUuid, item.row, value))
    } catch (err) {
      setFormError(err instanceof ApiValidationError ? (err.firstError('email') ?? err.message) : errorMessage(err))
    } finally {
      setIsSubmitting(false)
    }
  }

  return (
    <Dialog open={item !== null} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Corregir correo del administrador</DialogTitle>
          <DialogDescription>
            {item?.legal_name} (fila {item?.row}). La invitación enviada a {item?.invited_email ?? '—'} se anula y se
            envía una nueva al correo corregido, con vigencia de 30 días.
          </DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} className="flex flex-col gap-3" noValidate>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="generatorBulkImport-invitedEmail" required>
              Nuevo correo del administrador
            </Label>
            <Input
              id="generatorBulkImport-invitedEmail"
              type="email"
              autoComplete="off"
              aria-required="true"
              aria-invalid={formError ? true : undefined}
              value={email}
              onChange={(event) => setEmail(event.target.value)}
            />
          </div>
          {formError && (
            <p className="text-sm text-destructive" role="alert">
              {formError}
            </p>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
              Cancelar
            </Button>
            <Button type="submit" disabled={isSubmitting}>
              {isSubmitting ? 'Guardando…' : 'Guardar y reenviar'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
