'use client'

import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { MANIFEST_SIGNER_DOCUMENT_TYPES } from 'app/features/admin/types'
import { SignaturePad } from '../manifest-loads/SignaturePad'

// Mismos tipos que la firma de los manifiestos (spec 013); el contrato §4 no
// fija un catálogo propio (ver flag del T020).
const DOCUMENT_TYPE_ITEMS = MANIFEST_SIGNER_DOCUMENT_TYPES.map((code) => ({ value: code, label: code }))
// data-model: signer_name varchar(200), signer_document_number varchar(50).
const NAME_MAX = 200
const DOCUMENT_MAX = 50

export type CertificateSignature = {
  signature: string
  signer_name: string
  signer_document_type: string
  signer_document_number: string
}

type FieldErrors = Partial<Record<'signer_name' | 'signer_document_type' | 'signer_document_number', string>>

/**
 * Spec 021 (T020, US1 escenario 5, FR-007, FR-009, Clarification 8): firma en
 * pantalla con el pad del MDE/manifiesto (spec 013), nombre, tipo y número de
 * documento obligatorios. Quien firma queda como responsable técnico
 * (RN-137). El nombre se precarga con la persona del usuario; el documento
 * no viene en `/api/user`, así que se escribe. El padre llama al API y pasa
 * `signatureError` (422 `INVALID_SIGNATURE`) y `error` (otros).
 */
export function CertificateSignDialog({
  open,
  isWorking,
  defaultSignerName,
  signatureError = null,
  error = null,
  fieldErrors: serverFieldErrors = {},
  onCancel,
  onSubmit,
}: {
  open: boolean
  isWorking: boolean
  defaultSignerName: string
  signatureError?: string | null
  error?: string | null
  fieldErrors?: FieldErrors
  onCancel: () => void
  onSubmit: (signature: CertificateSignature) => void
}) {
  const id = useId()
  const [name, setName] = useState(defaultSignerName)
  const [documentType, setDocumentType] = useState('')
  const [documentNumber, setDocumentNumber] = useState('')
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})

  // Cada apertura empieza con el nombre precargado.
  useEffect(() => {
    if (open) {
      setName(defaultSignerName)
      setFieldErrors({})
    }
  }, [open, defaultSignerName])

  const errors: FieldErrors = { ...serverFieldErrors, ...fieldErrors }

  function submit(signature: string) {
    const next: FieldErrors = {}
    if (name.trim() === '') next.signer_name = 'Escriba el nombre de quien firma.'
    if (documentType === '') next.signer_document_type = 'Indique el tipo de documento.'
    if (documentNumber.trim() === '') next.signer_document_number = 'Escriba el número de documento.'
    setFieldErrors(next)
    if (Object.keys(next).length > 0) return
    onSubmit({
      signature,
      signer_name: name.trim(),
      signer_document_type: documentType,
      signer_document_number: documentNumber.trim(),
    })
  }

  return (
    <Dialog open={open} onOpenChange={(next) => !next && !isWorking && onCancel()}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>Firmar y emitir el certificado</DialogTitle>
          <DialogDescription>
            Al firmar, el certificado queda emitido, con su número de la serie CER y su PDF, y no se podrá modificar. Quien firma queda como
            responsable técnico. Para corregirlo después habrá que revocarlo.
          </DialogDescription>
        </DialogHeader>

        <div className="grid gap-3 sm:grid-cols-3">
          <div className="flex flex-col gap-1.5 sm:col-span-3">
            <Label htmlFor={`${id}-name`} required>
              Nombre de quien firma
            </Label>
            <Input
              id={`${id}-name`}
              aria-required="true"
              aria-invalid={Boolean(errors.signer_name)}
              maxLength={NAME_MAX}
              autoComplete="off"
              value={name}
              disabled={isWorking}
              onChange={(event) => {
                setName(event.target.value)
                setFieldErrors((previous) => ({ ...previous, signer_name: undefined }))
              }}
            />
            {errors.signer_name && <p className="text-sm text-destructive">{errors.signer_name}</p>}
          </div>
          <div className="flex flex-col gap-1.5">
            <Label required>Tipo de documento</Label>
            <Select
              items={DOCUMENT_TYPE_ITEMS}
              value={documentType || null}
              onValueChange={(selected) => {
                setDocumentType((selected as string) ?? '')
                setFieldErrors((previous) => ({ ...previous, signer_document_type: undefined }))
              }}
            >
              <SelectTrigger
                aria-label="Tipo de documento"
                aria-required="true"
                aria-invalid={Boolean(errors.signer_document_type)}
                className="w-full"
                disabled={isWorking}
              >
                <SelectValue placeholder="Elija el tipo" />
              </SelectTrigger>
              <SelectContent>
                {DOCUMENT_TYPE_ITEMS.map((item) => (
                  <SelectItem key={item.value} value={item.value}>
                    {item.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {errors.signer_document_type && <p className="text-sm text-destructive">{errors.signer_document_type}</p>}
          </div>
          <div className="flex flex-col gap-1.5 sm:col-span-2">
            <Label htmlFor={`${id}-document`} required>
              Número de documento
            </Label>
            <Input
              id={`${id}-document`}
              aria-required="true"
              aria-invalid={Boolean(errors.signer_document_number)}
              maxLength={DOCUMENT_MAX}
              autoComplete="off"
              value={documentNumber}
              disabled={isWorking}
              onChange={(event) => {
                setDocumentNumber(event.target.value)
                setFieldErrors((previous) => ({ ...previous, signer_document_number: undefined }))
              }}
            />
            {errors.signer_document_number && <p className="text-sm text-destructive">{errors.signer_document_number}</p>}
          </div>
        </div>

        <SignaturePad
          roleLabel="responsable técnico"
          saveLabel="Firmar y emitir"
          isSaving={isWorking}
          error={signatureError}
          onSave={submit}
        />

        {error && (
          <p className="text-sm text-destructive" role="alert">
            {error}
          </p>
        )}

        <DialogFooter>
          <Button type="button" variant="outline" disabled={isWorking} onClick={onCancel}>
            Cancelar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
