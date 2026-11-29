'use client'

import { useEffect, useId, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { ApiValidationError, ForbiddenError, NotFoundError } from 'app/lib/api-client'
import { receivedLotRejectionOf, updateReceptionGroupHandling } from 'app/features/admin/receivedLotsApi'
import {
  RECEPTION_GROUP_HANDLING_LABEL,
  type ReceptionGroupHandling,
  type ReceptionGroupHandlingMode,
} from 'app/features/admin/receivedLotsTypes'
import type { UnloadReceptionGroupBase } from 'app/features/admin/unloadReceptionTypes'
import { formatKg, groupCounts, groupTitle } from './receptionFormat'

/** data-model: `grouped_name` varchar(150). */
const NAME_MAX = 150
const NAME_REQUIRED_MESSAGE = 'Escriba el nombre del residuo agrupado.'
const CHANGED_MESSAGE = 'Otra persona cambió el manejo de este grupo mientras lo editaba. Se cargó la versión vigente; revise y vuelva a intentar.'
const NOT_ALLOWED_MESSAGE = 'Solo Operaciones o el Administrador del gestor receptor eligen cómo se maneja el grupo.'
const MODES: ReceptionGroupHandlingMode[] = ['GROUPED', 'PER_WASTE']
const MODE_ITEMS = MODES.map((mode) => ({ value: mode, label: RECEPTION_GROUP_HANDLING_LABEL[mode] }))

function errorText(error: unknown): string {
  if (error instanceof ForbiddenError) return error.message || NOT_ALLOWED_MESSAGE
  if (error instanceof NotFoundError) return 'El grupo recibido no existe o no tiene acceso a él.'
  const rejection = receivedLotRejectionOf(error)
  if (rejection) return rejection.message
  if (error instanceof ApiValidationError) return Object.values(error.errors)[0]?.[0] ?? error.message
  return error instanceof Error ? error.message : 'No se pudo guardar el manejo del grupo.'
}

function initialName(handling: ReceptionGroupHandling): string {
  return handling.grouped_name ?? handling.proposed_name ?? ''
}

/**
 * Spec 028 (T018, US1 escenarios 1–3, FR-001–FR-003, FR-016; contracts §1):
 * manejo de un grupo de un descargue cerrado en planta. Agrupado = un solo
 * residuo con nombre (precargado con `proposed_name`); Por residuo = cada
 * residuo con su nombre. `can_rename` permite renombrar el agrupado aunque
 * tenga movimiento. Con `can_change` false el modo queda en solo lectura:
 * con `locked_reason` (hay tratamiento, saldo cerrado o kilos certificados)
 * se muestra ese motivo; sin él, quién puede elegir. 409 `HANDLING_CHANGED`
 * y 422 `HANDLING_LOCKED` recargan la recepción; 422 `NAME_REQUIRED` queda
 * junto al nombre.
 *
 * Los lotes muestran descargada, conciliada, tratada y certificada (FR-020).
 */
export function ReceptionGroupHandlingPanel({
  group,
  onSaved,
  onReload,
}: {
  group: UnloadReceptionGroupBase & { handling?: ReceptionGroupHandling | null }
  onSaved: (groupId: number, handling: ReceptionGroupHandling) => void
  onReload: () => void
}) {
  const ids = useId()
  const handling = group.handling
  const [mode, setMode] = useState<ReceptionGroupHandlingMode>(handling?.mode ?? 'PER_WASTE')
  const [name, setName] = useState(handling ? initialName(handling) : '')
  const [nameError, setNameError] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)

  // Una versión nueva del servidor (guardado o recarga) reinicia el formulario.
  useEffect(() => {
    if (!handling) return
    setMode(handling.mode)
    setName(initialName(handling))
    setNameError(null)
  }, [handling])

  if (!handling) return null

  const current = handling
  const title = groupTitle(group)
  const canChange = current.can_change
  // Renombrar un agrupado se permite aunque tenga movimiento (FR-003 bloquea solo el modo).
  const canRename = Boolean(current.can_rename) && mode === 'GROUPED'
  const canSave = canChange || canRename
  const trimmedName = name.trim()
  const isDirty = mode !== current.mode || (mode === 'GROUPED' && trimmedName !== (current.grouped_name ?? '').trim())
  const nameId = `${ids}-name`
  const nameErrorId = `${ids}-name-error`

  async function save() {
    setError(null)
    setNotice(null)
    setNameError(null)
    if (mode === 'GROUPED' && trimmedName === '') {
      setNameError(NAME_REQUIRED_MESSAGE)
      return
    }
    setIsWorking(true)
    try {
      const saved = await updateReceptionGroupHandling(current.id, {
        expected_version: current.version,
        mode,
        ...(mode === 'GROUPED' ? { grouped_name: trimmedName } : {}),
      })
      onSaved(group.id, saved)
      setNotice('Manejo guardado.')
    } catch (caught) {
      const rejection = receivedLotRejectionOf(caught)
      if (rejection?.code === 'NAME_REQUIRED') {
        setNameError(rejection.message)
        if (trimmedName === '' && rejection.proposed_name) setName(rejection.proposed_name)
      } else if (rejection?.code === 'HANDLING_CHANGED') {
        setError(CHANGED_MESSAGE)
        onReload()
      } else if (rejection?.code === 'HANDLING_LOCKED') {
        setError(rejection.message)
        onReload()
      } else {
        setError(errorText(caught))
      }
    } finally {
      setIsWorking(false)
    }
  }

  return (
    <section aria-label={`Manejo de ${title}`} className="flex flex-col gap-3 rounded-lg border border-border p-3">
      <div className="flex flex-col gap-0.5">
        <span className="font-medium">{title}</span>
        <span className="text-xs text-muted-foreground">{`${groupCounts(group)} · recibido ${formatKg(group.received_weight_kg)}`}</span>
      </div>

      <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
        <div className="flex flex-col gap-1.5">
          <Label required>Manejo</Label>
          <Select
            items={MODE_ITEMS}
            value={mode}
            disabled={!canChange || isWorking}
            onValueChange={(value) => {
              if (value !== 'GROUPED' && value !== 'PER_WASTE') return
              setMode(value)
              setNotice(null)
              setError(null)
              // Clarification 1 / FR-002: el nombre propuesto, si no hay uno escrito.
              if (value === 'GROUPED' && name.trim() === '') setName(current.proposed_name ?? '')
            }}
          >
            <SelectTrigger aria-label={`Manejo · ${title}`} className="w-44">
              <SelectValue placeholder="Elegir manejo" />
            </SelectTrigger>
            <SelectContent>
              {MODE_ITEMS.map((item) => (
                <SelectItem key={item.value} value={item.value}>
                  {item.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <span className="text-xs text-muted-foreground">{`Sugerido: ${RECEPTION_GROUP_HANDLING_LABEL[current.suggested_mode]}`}</span>
        </div>

        {mode === 'GROUPED' && (
          <div className="flex min-w-0 flex-1 flex-col gap-1.5">
            <Label htmlFor={nameId} required>
              Nombre del agrupado
            </Label>
            <Input
              id={nameId}
              aria-required="true"
              aria-invalid={Boolean(nameError)}
              aria-describedby={nameError ? nameErrorId : undefined}
              maxLength={NAME_MAX}
              disabled={!(canChange || canRename) || isWorking}
              value={name}
              onChange={(event) => {
                setName(event.target.value)
                setNameError(null)
                setNotice(null)
              }}
            />
            {nameError && (
              <p id={nameErrorId} className="text-xs text-destructive">
                {nameError}
              </p>
            )}
          </div>
        )}

        {canSave && (
          <div className="flex sm:pt-6">
            <Button type="button" aria-label={`Guardar manejo · ${title}`} disabled={!isDirty || isWorking} onClick={() => void save()}>
              {isWorking ? 'Guardando…' : 'Guardar manejo'}
            </Button>
          </div>
        )}
      </div>

      {!canChange && (
        <p role="note" className="rounded-md border border-amber-500/60 bg-amber-500/10 p-2 text-sm">
          {current.locked_reason ?? NOT_ALLOWED_MESSAGE}
          {canRename && ' Todavía puede cambiar el nombre del agrupado.'}
        </p>
      )}
      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}
      {notice && (
        <p role="status" className="text-sm text-emerald-700 dark:text-emerald-400">
          {notice}
        </p>
      )}

      {current.lots.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-border">
          <Table aria-label={`Residuos recibidos · ${title}`}>
            <TableHeader>
              <TableRow>
                <TableHead>Residuo recibido</TableHead>
                <TableHead className="text-right">Descargada</TableHead>
                <TableHead className="text-right">Conciliada</TableHead>
                <TableHead className="text-right">Tratada</TableHead>
                <TableHead className="text-right">Certificada</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {current.lots.map((lot) => (
                <TableRow key={lot.uuid}>
                  <TableCell className="min-w-40 text-sm whitespace-normal">
                    <span className="flex flex-wrap items-center gap-2">
                      <span className="font-medium">{lot.name ?? 'Residuo sin nombre'}</span>
                      {lot.kind === 'GROUPED' && <Badge variant="secondary">Agrupado</Badge>}
                    </span>
                  </TableCell>
                  <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(lot.unloaded_kg)}</TableCell>
                  <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(lot.conciliated_kg)}</TableCell>
                  <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(lot.treated_kg)}</TableCell>
                  <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{formatKg(lot.certified_kg)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
    </section>
  )
}
