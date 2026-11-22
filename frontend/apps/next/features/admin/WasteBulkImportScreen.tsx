'use client'

import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  ApiValidationError,
  downloadWasteBulkImportTemplate,
  fetchGeneratorGestorRelationships,
  fetchGeneratorSubgestorRelationships,
  fetchWasteBulkImport,
  fetchWasteBulkImports,
  importWastesBulk,
} from 'app/features/admin/api'
import type { WasteBulkImport } from 'app/features/admin/types'
import { fetchAllPages } from 'app/features/admin/fetchAllPages'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from './OrganizationSearchSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { BulkImportProgress, BulkImportStatusBadge, RecentBulkImports, formatBulkImportDateTime } from './bulk-import/BulkImportParts'
import { isFinalBulkImportStatus, useBulkImportPolling } from './bulk-import/useBulkImportPolling'

// Spec 018 (contracts/api.md): el 422 global puede venir en `file`, en
// `on_behalf_of_organization_id` (organización destino inactiva o staff sin
// elegirla) o en `organization` (tenant propio inactivo).
function errorMessage(error: unknown): string {
  if (error instanceof ApiValidationError) {
    return (
      error.firstError('file') ??
      error.firstError('on_behalf_of_organization_id') ??
      error.firstError('organization') ??
      error.message
    )
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

// Algunos mensajes del backend ya traen "Fila N:" (contracts/api.md); no
// repetir el prefijo en ese caso.
function rowErrorText(row: number, message: string): string {
  return message.startsWith(`Fila ${row}:`) ? message : `Fila ${row}: ${message}`
}

type LinkedGenerator = { id: number; legal_name: string }

/**
 * Carga Masiva de Residuos (Excel .xlsx desde specs/003, antes CSV) -- pedido
 * explícito del usuario, 2026-08-11. Autoservicio para cualquier organización (Generador/
 * Subgestor/Gestor declarando sus propios residuos, sin restricción de
 * business_role -- mismo criterio que el formulario manual) o, para un
 * Subgestor/Gestor, a nombre de un Generador con relación comercial ACTIVA
 * (mismo mecanismo cross-tenant ya usado para la visibilidad de
 * organización/usuario -- `User::hasActiveGeneratorRelationshipWith()`).
 *
 * El selector "Declarar para" se puebla con
 * `fetchGeneratorSubgestorRelationships`/`fetchGeneratorGestorRelationships`
 * (`activeOnly: true`, ya existentes) en vez de un buscador genérico de
 * organizaciones -- así la UI nunca sugiere un Generador con el que el
 * actor no tiene relación. Platform staff sigue usando
 * `OrganizationSearchSelect` (capability `can_generate_waste`), igual que
 * `GeneratorBulkImportScreen.tsx`.
 *
 * Plantilla (specs/003 US4, FR-019): la arma el backend para la organización
 * elegida (sus sedes activas + listas de los catálogos vigentes), así que ya
 * no hay tabla de columnas/códigos ni CSV generado en cliente. La descarga
 * usa la MISMA organización que la carga y queda deshabilitada mientras
 * falte elegirla (staff sin "En nombre de", o "Generador vinculado" sin
 * Generador).
 *
 * Ficha de seguridad y fotos: un Excel no transporta archivos -- se suben
 * después desde el residuo. Desde 2026-08-13 la carga ya no marca la ficha
 * como obligatoria por traer peligrosidad: eso lo decide el Gestor al
 * evaluar (ver WasteBulkImportService).
 *
 * Spec 018 (FR-014/FR-015, research R7): la carga va en cola. Al subir se
 * muestra "En cola" y luego "Procesando N de M filas", con sondeo cada 3 s
 * (pestaña visible) hasta el resultado; "Cargas recientes" lista los últimos
 * 30 días. El sondeo y el historial salen de `useBulkImportPolling`,
 * compartido con GeneratorBulkImportScreen.
 */
export function WasteBulkImportScreen() {
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth()
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const permissions = user?.permissions ?? []
  const canImport = permissions.includes('wastes.create')

  const [linkedGenerators, setLinkedGenerators] = useState<LinkedGenerator[]>([])
  const [linkedGeneratorsLoaded, setLinkedGeneratorsLoaded] = useState(false)

  const [declareFor, setDeclareFor] = useState<'self' | 'generator'>('self')
  const [onBehalfOfId, setOnBehalfOfId] = useState<number | null>(null)
  const [onBehalfOfLabel, setOnBehalfOfLabel] = useState<string | null>(null)
  const [file, setFile] = useState<File | null>(null)
  // Revisión de código spec 018: tras encolar se limpia el archivo (key nueva
  // del input). Sin deduplicación entre cargas, un segundo clic con el mismo
  // archivo crearía todos los residuos dos veces.
  const [fileInputKey, setFileInputKey] = useState(0)
  const [isImporting, setIsImporting] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [isDownloadingTemplate, setIsDownloadingTemplate] = useState(false)

  // Organización destino, compartida por la descarga de la plantilla y la
  // carga: `undefined` = propio tenant.
  const actsOnBehalf = isPlatformStaff || declareFor === 'generator'
  const targetOrganizationId = actsOnBehalf ? (onBehalfOfId ?? undefined) : undefined
  const isTargetMissing = actsOnBehalf && !onBehalfOfId

  // Staff: el historial se filtra por la organización elegida en "En nombre
  // de"; sin elegir, el backend devuelve todas. El resto ve lo que permite
  // WasteBulkImportPolicy::view (las suyas y las de su organización).
  const historyOrganizationId = isPlatformStaff ? (onBehalfOfId ?? undefined) : undefined

  const {
    current,
    currentError,
    isOpening,
    showUploaded,
    open,
    history,
    isHistoryLoading,
    historyError,
    hasMoreHistory,
    loadMoreHistory,
  } = useBulkImportPolling<WasteBulkImport>({
    fetchList: fetchWasteBulkImports,
    fetchOne: fetchWasteBulkImport,
    enabled: isAuthorized && canImport,
    historyOrganizationId,
    errorMessage,
  })

  useEffect(() => {
    if (!isAuthorized || isPlatformStaff) return
    let cancelled = false
    // ECO-419: TODAS las páginas de los dos tipos de vínculo. Con una sola
    // página de 100, un Gestor/Subgestor con más clientes no veía al resto en
    // el selector "Generador" y no tenía cómo cargarles residuos.
    Promise.all([
      fetchAllPages((page) => fetchGeneratorSubgestorRelationships({ activeOnly: true, page, perPage: 100 })),
      fetchAllPages((page) => fetchGeneratorGestorRelationships({ activeOnly: true, page, perPage: 100 })),
    ])
      .then(([subgestorRelationships, gestorRelationships]) => {
        if (cancelled) return
        const byId = new Map<number, LinkedGenerator>()
        for (const relationship of [...subgestorRelationships, ...gestorRelationships]) {
          if (relationship.generator_organization) byId.set(relationship.generator_organization.id, relationship.generator_organization)
        }
        setLinkedGenerators(Array.from(byId.values()))
      })
      .finally(() => {
        if (!cancelled) setLinkedGeneratorsLoaded(true)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, isPlatformStaff])

  async function handleDownloadTemplate() {
    if (isTargetMissing) return
    setIsDownloadingTemplate(true)
    setError(null)
    try {
      await downloadWasteBulkImportTemplate({ onBehalfOfOrganizationId: targetOrganizationId })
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
    if (!isPlatformStaff && declareFor === 'generator' && !onBehalfOfId) {
      setError('Selecciona el Generador para el que vas a declarar residuos.')
      return
    }
    setIsImporting(true)
    setError(null)
    try {
      // Spec 018: 202 con la carga en cola; el resultado llega por sondeo.
      const queued = await importWastesBulk(file, { onBehalfOfOrganizationId: targetOrganizationId })
      showUploaded(queued)
      setFile(null)
      setFileInputKey((key) => key + 1)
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
        No tiene permiso para realizar carga masiva de Residuos.
      </p>
    )
  }

  return (
    <div className="flex flex-col gap-4">
      <p className="text-sm text-muted-foreground">
        Elige para qué organización declaras, descarga su plantilla Excel, llénala y súbela. La plantilla trae las
        sedes de esa organización y las listas de categoría, unidad, frecuencia y estado físico, y explica cada
        columna. Cada residuo queda en Borrador, con los datos que pide la declaración; las fotos y la ficha de
        seguridad se suben después desde el residuo.
      </p>
      {/* Spec 005 (FR-017/FR-018/FR-019): sede opcional por fila. */}
      <p className="text-sm text-muted-foreground">
        La sede es opcional: vacía, el residuo aplica en todas las sedes; con sede, solo en esa sede (queda excluido
        de las demás sedes activas, y puede ajustarse después desde la pestaña Residuos de cada sede).
      </p>

      <div className="flex flex-col gap-3 rounded-xl border border-border p-4">
        {isPlatformStaff && (
          <OrganizationSearchSelect
            label="En nombre de"
            required
            htmlId="wasteBulkImport-onBehalfOf"
            capability="can_generate_waste"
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

        {!isPlatformStaff && linkedGeneratorsLoaded && linkedGenerators.length > 0 && (
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="wasteBulkImport-declareFor">Declarar para</Label>
            <select
              id="wasteBulkImport-declareFor"
              className="h-9 rounded-lg border border-input bg-transparent px-2.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
              value={declareFor}
              onChange={(event) => {
                const value = event.target.value as 'self' | 'generator'
                setDeclareFor(value)
                if (value === 'self') {
                  setOnBehalfOfId(null)
                  setOnBehalfOfLabel(null)
                }
              }}
            >
              <option value="self">Mis propios residuos</option>
              <option value="generator">A nombre de un Generador vinculado</option>
            </select>
          </div>
        )}

        {!isPlatformStaff && declareFor === 'generator' && (
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="wasteBulkImport-generator" required>Generador</Label>
            <select
              id="wasteBulkImport-generator"
              aria-required="true"
              className="h-9 rounded-lg border border-input bg-transparent px-2.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
              value={onBehalfOfId ?? ''}
              onChange={(event) => {
                const id = Number(event.target.value)
                setOnBehalfOfId(id || null)
                setOnBehalfOfLabel(linkedGenerators.find((org) => org.id === id)?.legal_name ?? null)
              }}
            >
              <option value="">Selecciona…</option>
              {linkedGenerators.map((org) => (
                <option key={org.id} value={org.id}>
                  {org.legal_name}
                </option>
              ))}
            </select>
          </div>
        )}

        <div className="flex flex-col gap-1.5">
          <div className="flex items-center justify-between gap-2">
            <Label htmlFor="wasteBulkImport-file" required>Archivo Excel</Label>
            <Button
              type="button"
              variant="outline"
              size="sm"
              disabled={isTargetMissing || isDownloadingTemplate}
              onClick={handleDownloadTemplate}
            >
              Descargar plantilla Excel
            </Button>
          </div>
          <Input
            key={fileInputKey}
            id="wasteBulkImport-file"
            aria-required="true"
            type="file"
            accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            onChange={(event) => setFile(event.target.files?.[0] ?? null)}
          />
          <p className="text-xs text-muted-foreground">
            {isTargetMissing
              ? 'Elige primero la organización para descargar su plantilla.'
              : 'Solo la plantilla Excel (.xlsx), máximo 5MB y hasta 1000 filas. Una fila = un residuo.'}
          </p>
        </div>

        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}

        <div>
          <Button disabled={!file || isImporting} onClick={handleImport}>
            {isImporting ? 'Cargando…' : 'Cargar Residuos'}
          </Button>
        </div>
      </div>

      {isOpening && <EcoLinkSpinner />}

      {currentError && (
        <p className="text-sm text-destructive" role="alert">
          {currentError}
        </p>
      )}

      {current && !isFinalBulkImportStatus(current.status) && <BulkImportProgress bulkImport={current} />}

      {current && isFinalBulkImportStatus(current.status) && <WasteBulkImportResultView bulkImport={current} />}

      <RecentBulkImports
        idPrefix="wasteBulkImport"
        organizationHeader="Organización"
        rows={history}
        isLoading={isHistoryLoading}
        error={historyError}
        currentUuid={current?.uuid ?? null}
        hasMore={hasMoreHistory}
        totals={(row) => `${row.created} creados · ${row.error_count} con error`}
        onLoadMore={loadMoreHistory}
        onOpen={(uuid) => void open(uuid)}
      />
    </div>
  )
}

// Resultado de una carga terminada o fallida: mismas columnas que el
// resultado síncrono anterior (nombre, código, sede o "Todas las sedes" y
// peligrosidad) y errores por fila.
function WasteBulkImportResultView({ bulkImport }: { bulkImport: WasteBulkImport }) {
  const items = bulkImport.items ?? []
  const errors = bulkImport.errors ?? []
  const isFailed = bulkImport.status === 'FAILED'

  return (
    <section aria-label="Resultado de la carga" className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="text-sm font-medium">{bulkImport.original_filename}</h2>
        <BulkImportStatusBadge status={bulkImport.status} />
        <span className="text-xs text-muted-foreground">{formatBulkImportDateTime(bulkImport.created_at)}</span>
      </div>

      {/* FR-005 / US2: lo creado se conserva. A diferencia de Generadores, no
          hay deduplicación entre cargas (spec 018, Assumptions): subir otra
          vez el archivo completo repite los residuos ya creados. */}
      {isFailed && (
        <div className="flex flex-col gap-1 rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm" role="alert">
          {bulkImport.failure_reason && <p className="font-medium text-destructive">{bulkImport.failure_reason}</p>}
          {bulkImport.failed_at_row !== null && <p>Se detuvo en la fila {bulkImport.failed_at_row}.</p>}
          <p className="text-muted-foreground">
            Los residuos creados hasta ese punto se conservan en Borrador. Si vuelves a subir el archivo completo, esas
            filas se crearán otra vez: quita del archivo las que ya aparecen abajo.
          </p>
        </div>
      )}

      <p className="text-sm" role="status">
        <strong>{bulkImport.created}</strong> residuo(s) creado(s) en Borrador
        {bulkImport.error_count > 0 && (
          <>
            , <strong>{bulkImport.error_count}</strong> fila(s) con error
          </>
        )}
        .
      </p>

      {items.length > 0 && (
        <div className="overflow-x-auto rounded-xl ring-1 ring-foreground/10">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Residuo</TableHead>
                <TableHead>Código</TableHead>
                <TableHead>Sede</TableHead>
                <TableHead>Peligrosidad</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {items.map((waste) => (
                <TableRow key={waste.row}>
                  <TableCell>{waste.name}</TableCell>
                  <TableCell>{waste.code ?? '—'}</TableCell>
                  <TableCell>{waste.branch_name ?? 'Todas las sedes'}</TableCell>
                  <TableCell>{waste.waste_danger_name ?? '—'}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      {errors.length > 0 && (
        <ul className="flex flex-col gap-1 text-sm text-destructive" role="alert">
          {errors.map((rowError, index) => (
            <li key={`${rowError.row}-${index}`}>{rowErrorText(rowError.row, rowError.message)}</li>
          ))}
        </ul>
      )}
    </section>
  )
}
