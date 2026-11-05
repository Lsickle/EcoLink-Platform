'use client'

import { useState } from 'react'

// Mismas reglas que el backend para la categoría SDS (`FileController`:
// `CATEGORY_EXTENSIONS['SDS'] = ['pdf']`, `MAX_FILE_SIZE_KB = 10240`) y que la
// zona de la ficha del asistente (`accept="application/pdf"`).
const SDS_MAX_BYTES = 10 * 1024 * 1024
export const SDS_INVALID_FILE_MESSAGE = 'La ficha de seguridad debe ser un PDF de máximo 10 MB.'

export function isValidSdsFile(file: File): boolean {
  const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')
  return isPdf && file.size <= SDS_MAX_BYTES
}

// Spec 004, T035/T036 (FR-016b): ficha de seguridad OPCIONAL del residuo
// preaprobado, compartida por el formulario de creación (archivo pendiente,
// se sube al crear) y el detalle/edición (acción inmediata contra el
// servidor). Solo presenta y valida tipo/tamaño; quien la usa decide qué
// hacer con el archivo.
export function PreapprovedSdsField({
  fileName,
  canManage = true,
  isBusy = false,
  helpText,
  error,
  onSelectFile,
  onRemove,
  onDownload,
}: {
  fileName: string | null
  canManage?: boolean
  isBusy?: boolean
  helpText?: string
  error?: string | null
  onSelectFile: (file: File) => void
  onRemove?: () => void
  onDownload?: () => void
}) {
  const [validationError, setValidationError] = useState<string | null>(null)

  function handleFiles(fileList: FileList | null) {
    const file = fileList?.[0]
    if (!file) return
    if (!isValidSdsFile(file)) {
      setValidationError(SDS_INVALID_FILE_MESSAGE)
      return
    }
    setValidationError(null)
    onSelectFile(file)
  }

  const shownError = validationError ?? error ?? null

  return (
    <div className="flex flex-col gap-2">
      <span className="text-sm font-semibold text-foreground">Ficha de Seguridad (SDS)</span>
      <p className="text-xs text-muted-foreground">
        {helpText ?? 'Formato PDF · Máx. 10 MB. Los residuos que se declaren desde este preaprobado la heredan.'}
      </p>
      {fileName ? (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-300 bg-emerald-50 p-2 text-sm dark:bg-emerald-950/20">
          <span className="min-w-0 truncate">{fileName}</span>
          <div className="flex shrink-0 items-center gap-3">
            {onDownload && (
              <button type="button" className="text-xs font-medium text-primary hover:underline" onClick={onDownload}>
                Descargar
              </button>
            )}
            {canManage && (
              <>
                <label className="cursor-pointer text-xs font-medium text-primary hover:underline">
                  Reemplazar
                  <input
                    type="file"
                    accept="application/pdf"
                    className="sr-only"
                    aria-label="Reemplazar Ficha de Seguridad"
                    disabled={isBusy}
                    onChange={(event) => {
                      handleFiles(event.target.files)
                      event.target.value = ''
                    }}
                  />
                </label>
                {onRemove && (
                  <button
                    type="button"
                    className="text-xs font-medium text-destructive hover:underline"
                    aria-label="Quitar Ficha de Seguridad"
                    disabled={isBusy}
                    onClick={onRemove}
                  >
                    Quitar
                  </button>
                )}
              </>
            )}
          </div>
        </div>
      ) : canManage ? (
        <label
          className="cursor-pointer rounded-lg border border-dashed border-border p-3 text-center text-sm text-primary hover:border-primary/50"
          onDragOver={(event) => event.preventDefault()}
          onDragEnter={(event) => event.preventDefault()}
          onDrop={(event) => {
            event.preventDefault()
            event.stopPropagation()
            handleFiles(event.dataTransfer.files)
          }}
        >
          📎 Adjuntar Ficha de Seguridad (PDF)
          <input
            type="file"
            accept="application/pdf"
            className="sr-only"
            aria-label="Adjuntar Ficha de Seguridad"
            disabled={isBusy}
            onChange={(event) => {
              handleFiles(event.target.files)
              event.target.value = ''
            }}
          />
        </label>
      ) : (
        <p className="text-sm text-muted-foreground">Sin ficha de seguridad.</p>
      )}
      {shownError && (
        <p className="text-xs text-destructive" role="alert">
          {shownError}
        </p>
      )}
    </div>
  )
}
