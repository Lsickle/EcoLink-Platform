'use client'

import { useId, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  downloadWeightDistributionTemplate,
  importWeightDistribution,
  weightDistributionImportRejectionOf,
} from 'app/features/admin/weightDistributionApi'
import type { WeightDistributionDetail, WeightDistributionImportError } from 'app/features/admin/weightDistributionTypes'

// contracts §6: `INVALID_FILE` si no es xlsx o pesa más de 2 MB. Se valida
// también aquí para no subir un archivo que el servidor va a rechazar.
export const TEMPLATE_MAX_BYTES = 2 * 1024 * 1024
const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
const TEMPLATE_ACCEPT = `.xlsx,${XLSX_MIME}`

const NEW_TEMPLATE_MESSAGE: Record<string, string> = {
  TEMPLATE_OUTDATED:
    'La plantilla quedó desactualizada: la estructura o la base del descargue cambió después de descargarla. Descargue una plantilla nueva y vuelva a llenarla.',
  TEMPLATE_OTHER_DISTRIBUTION:
    'La plantilla es de otro descargue. Descargue una plantilla nueva desde esta distribución y vuelva a llenarla.',
}

/** Validación previa (el servidor revalida tipo, tamaño y contenido). */
export function templateFileError(file: File): string | null {
  if (!/\.xlsx$/i.test(file.name)) return `«${file.name}» no es un archivo de Excel (.xlsx).`
  if (file.size > TEMPLATE_MAX_BYTES) return `«${file.name}» supera el tamaño máximo de 2 MB.`
  return null
}

/** Blob -> `<a download>` sintético (mismo patrón que `downloadFile()` de `api.ts`). */
function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}

function columnText(error: WeightDistributionImportError): string {
  if (error.column && error.header) return `${error.column} — ${error.header}`
  return error.column ?? error.header ?? '—'
}

type Rejection = { message: string; errors: WeightDistributionImportError[]; errorCount: number | null }

type TemplateImportPanelProps = {
  uuid: string
  /** Hay celdas editadas en pantalla sin guardar: la carga las reemplaza. */
  hasUnsavedChanges: boolean
  /** §6 200: la distribución con el borrador reemplazado (FR-015). */
  onImported: (distribution: WeightDistributionDetail) => void
  /** 422 `CONFIRMED_IMMUTABLE`: la pantalla recarga en solo lectura. */
  onConfirmedElsewhere: () => void
}

/**
 * Spec 020 (T035, US2 escenarios 1–6, FR-013–FR-015, contracts §5–§6):
 * descargar la plantilla pre-llenada y cargarla llena. Si se acepta, sus
 * valores reemplazan por completo el borrador (no se confirma nada); si no,
 * el borrador no cambia y se listan los errores con fila, columna y motivo.
 * Ante `TEMPLATE_OUTDATED` / `TEMPLATE_OTHER_DISTRIBUTION`, pide descargar
 * una plantilla nueva. Solo se monta con `permissions.manage` en un borrador
 * del Subgestor (FR-018).
 */
export function TemplateImportPanel({ uuid, hasUnsavedChanges, onImported, onConfirmedElsewhere }: TemplateImportPanelProps) {
  const inputId = useId()
  const inputRef = useRef<HTMLInputElement>(null)
  const [file, setFile] = useState<File | null>(null)
  const [fileError, setFileError] = useState<string | null>(null)
  const [isDownloading, setIsDownloading] = useState(false)
  const [isUploading, setIsUploading] = useState(false)
  const [message, setMessage] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [rejection, setRejection] = useState<Rejection | null>(null)

  function resetResult() {
    setMessage(null)
    setError(null)
    setRejection(null)
  }

  async function download() {
    resetResult()
    setIsDownloading(true)
    try {
      const template = await downloadWeightDistributionTemplate(uuid)
      saveBlob(template.blob, template.filename)
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'No se pudo descargar la plantilla.')
    } finally {
      setIsDownloading(false)
    }
  }

  function choose(next: File | null) {
    resetResult()
    if (!next) {
      setFile(null)
      setFileError(null)
      return
    }
    const invalid = templateFileError(next)
    setFileError(invalid)
    setFile(invalid ? null : next)
  }

  async function upload() {
    if (!file) return
    resetResult()
    setIsUploading(true)
    try {
      const result = await importWeightDistribution(uuid, file)
      onImported(result.distribution)
      setMessage('Plantilla cargada: la matriz muestra sus valores. Revise el cuadre de cada grupo y confirme cuando todo cuadre.')
      setFile(null)
      if (inputRef.current) inputRef.current.value = ''
    } catch (caught) {
      const rejected = weightDistributionImportRejectionOf(caught)
      if (rejected?.code === 'CONFIRMED_IMMUTABLE') {
        onConfirmedElsewhere()
        return
      }
      if (rejected?.code === 'IMPORT_REJECTED') {
        setRejection({ message: rejected.message, errors: rejected.errors, errorCount: rejected.import?.error_count ?? null })
        return
      }
      if (rejected && NEW_TEMPLATE_MESSAGE[rejected.code]) {
        setError(NEW_TEMPLATE_MESSAGE[rejected.code]!)
        return
      }
      setError(rejected?.message ?? (caught instanceof Error ? caught.message : 'No se pudo cargar la plantilla.'))
    } finally {
      setIsUploading(false)
    }
  }

  const errorCount = rejection ? (rejection.errorCount ?? rejection.errors.length) : 0
  const isWorking = isDownloading || isUploading

  return (
    <section aria-label="Plantilla de Excel" className="flex flex-col gap-3">
      <p className="text-sm text-muted-foreground">
        Descargue la plantilla con la sugerencia (o el borrador guardado), llénela en Excel y cárguela. Si es válida, reemplaza por completo el
        borrador; nada queda confirmado hasta que usted confirme.
      </p>

      {hasUnsavedChanges && (
        <p className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm" role="note">
          Hay cambios sin guardar: cargar una plantilla los reemplaza.
        </p>
      )}

      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
        <Button type="button" variant="outline" disabled={isWorking} onClick={() => void download()}>
          Descargar plantilla
        </Button>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor={inputId}>Archivo de la plantilla (.xlsx)</Label>
          <Input
            ref={inputRef}
            id={inputId}
            type="file"
            accept={TEMPLATE_ACCEPT}
            className="w-full sm:w-72"
            disabled={isUploading}
            onChange={(event) => choose(event.target.files?.[0] ?? null)}
          />
        </div>
        <Button type="button" disabled={!file || isWorking} onClick={() => void upload()}>
          {isUploading ? 'Cargando…' : 'Cargar plantilla'}
        </Button>
      </div>

      {fileError && (
        <p className="text-sm text-destructive" role="alert">
          {fileError}
        </p>
      )}

      {error && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      {message && (
        <p className="rounded-md border border-emerald-600/50 bg-emerald-600/10 p-2 text-sm" role="status">
          {message}
        </p>
      )}

      {rejection && (
        <div className="flex flex-col gap-2">
          <p className="text-sm text-destructive" role="alert">
            {`Se rechazó la plantilla con ${errorCount} ${errorCount === 1 ? 'error' : 'errores'}. El borrador no cambió.`}
          </p>
          {rejection.errors.length < errorCount && (
            <p className="text-xs text-muted-foreground">{`Se muestran ${rejection.errors.length} de ${errorCount} errores.`}</p>
          )}
          {rejection.errors.length > 0 && (
            <div className="max-h-80 overflow-auto rounded-lg border border-border">
              <Table aria-label="Errores de la plantilla">
                <TableHeader>
                  <TableRow>
                    <TableHead className="w-16">Fila</TableHead>
                    <TableHead>Columna</TableHead>
                    <TableHead>Motivo</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {rejection.errors.map((item, index) => (
                    <TableRow key={`${item.row}-${item.column}-${item.code}-${index}`}>
                      <TableCell className="tabular-nums">{item.row ?? '—'}</TableCell>
                      <TableCell className="whitespace-normal">{columnText(item)}</TableCell>
                      <TableCell className="whitespace-normal">{item.message}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}
        </div>
      )}
    </section>
  )
}
