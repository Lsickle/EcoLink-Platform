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
  importWastesBulk,
  type WasteBulkImportResult,
} from 'app/features/admin/api'
import { fetchAllPages } from 'app/features/admin/fetchAllPages'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { OrganizationSearchSelect } from './OrganizationSearchSelect'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

function errorMessage(error: unknown): string {
  if (error instanceof ApiValidationError) {
    return error.firstError('file') ?? error.message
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
  const [isImporting, setIsImporting] = useState(false)
  const [result, setResult] = useState<WasteBulkImportResult | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [isDownloadingTemplate, setIsDownloadingTemplate] = useState(false)

  // Organización destino, compartida por la descarga de la plantilla y la
  // carga: `undefined` = propio tenant.
  const actsOnBehalf = isPlatformStaff || declareFor === 'generator'
  const targetOrganizationId = actsOnBehalf ? (onBehalfOfId ?? undefined) : undefined
  const isTargetMissing = actsOnBehalf && !onBehalfOfId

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
      const importResult = await importWastesBulk(file, { onBehalfOfOrganizationId: targetOrganizationId })
      setResult(importResult)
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

      {result && (
        <div className="flex flex-col gap-3" role="status">
          <p className="text-sm">
            <strong>{result.created}</strong> residuo(s) creado(s) en Borrador
            {result.errors.length > 0 && (
              <>
                , <strong>{result.errors.length}</strong> fila(s) con error
              </>
            )}
            .
          </p>

          {result.wastes.length > 0 && (
            <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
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
                  {result.wastes.map((waste) => (
                    <TableRow key={waste.id}>
                      <TableCell>{waste.name}</TableCell>
                      <TableCell>{waste.code ?? '—'}</TableCell>
                      <TableCell>{waste.branch_name ?? 'Todas las sedes'}</TableCell>
                      <TableCell>{waste.waste_danger_name ?? waste.waste_danger ?? '—'}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}

          {result.errors.length > 0 && (
            <ul className="flex flex-col gap-1 text-sm text-destructive" role="alert">
              {result.errors.map((rowError, index) => (
                <li key={`${rowError.row}-${index}`}>
                  {rowErrorText(rowError.row, rowError.message)}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  )
}
