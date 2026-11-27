'use client'

import { useEffect, useState } from 'react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  listNotificationEventVersions,
  notificationEventRejectionOf,
  restoreNotificationEventVersion,
} from 'app/features/admin/notificationEventsApi'
import {
  NOTIFICATION_CRITICALITY_LABEL,
  NOTIFICATION_VERSION_REASON_LABEL,
  type NotificationEventDetail,
  type NotificationTemplateVersion,
} from 'app/features/admin/notificationEventsTypes'
import { ApiValidationError, ConflictError } from 'app/lib/api-client'
import { formatAbsoluteDateTime } from '@/features/notifications/notificationFormat'

export const VERSION_CONFLICT_MESSAGE =
  'Otro administrador cambió este aviso mientras tanto. Se cargó la configuración vigente; revisa el historial antes de restaurar.'

const activeLabel = (value: boolean) => (value ? 'Activo' : 'Inactivo')

const rolesLabel = (roles: NotificationTemplateVersion['roles']) => (roles.length === 0 ? 'todos los del permiso' : roles.map((role) => role.name).join(', '))

/**
 * Spec 023 FR-013 / US4 escenario 1: qué cambió (texto, activación,
 * criticidad, roles) según `changed_fields` del servidor (contracts §6); los
 * valores anteriores salen de la versión previa, si está cargada.
 */
export function versionChanges(current: NotificationTemplateVersion, previous: NotificationTemplateVersion | undefined): string[] {
  const changes: string[] = []
  if (current.reason === 'RESTORE' && current.restored_from_version !== null) changes.push(`Restaurada desde la versión ${current.restored_from_version}`)
  const fields = current.changed_fields ?? []
  if (fields.length === 0) {
    if (!previous) changes.push(current.reason === 'MIGRATION' ? 'Texto inicial del sistema' : 'Primera versión registrada')
    else if (changes.length === 0) changes.push('Sin cambios')
    return changes
  }
  const transition = (before: string | undefined, after: string) => (before === undefined ? after : `${before} → ${after}`)
  if (fields.includes('title')) changes.push('Título')
  if (fields.includes('body')) changes.push('Cuerpo')
  if (fields.includes('is_active')) {
    changes.push(`Activación: ${transition(previous ? activeLabel(previous.is_active) : undefined, activeLabel(current.is_active))}`)
  }
  if (fields.includes('criticality')) {
    const label = (value: NotificationTemplateVersion['criticality']) => NOTIFICATION_CRITICALITY_LABEL[value] ?? value
    changes.push(`Criticidad: ${transition(previous ? label(previous.criticality) : undefined, label(current.criticality))}`)
  }
  if (fields.includes('role_ids')) changes.push(`Roles: ${rolesLabel(current.roles)}`)
  return changes
}

type VersionHistoryProps = {
  code: string
  /** Versión vigente (`template.version`): se usa como `expected_version` y recarga la lista al cambiar. */
  currentVersion: number
  canRestore: boolean
  /** Hay ediciones sin guardar en la pantalla (restaurar las reemplaza). */
  hasUnsavedChanges?: boolean
  onRestored: (detail: NotificationEventDetail) => void
  /** 409: el padre recarga el detalle. */
  onConflict: () => void
}

/**
 * Spec 023 (T018, US4, FR-013–FR-015, contracts §6–§7): historial de
 * versiones del aviso, más reciente primero, con fecha, usuario, motivo
 * (Migración/Edición/Restauración) y qué cambió (`changed_fields`).
 * "Restaurar" copia SOLO el título y el cuerpo (decisión del usuario,
 * 2026-11-26): la activación, la criticidad y los roles actuales se
 * mantienen. Pide confirmación y manda `expected_version`; crea una versión
 * nueva y nunca borra ninguna. 409 cierra, avisa y pide al padre recargar;
 * 422 (`UNKNOWN_VARIABLE` o reglas de texto, p. ej. una dirección web) deja
 * el diálogo abierto con el mensaje del servidor.
 */
export function VersionHistory({ code, currentVersion, canRestore, hasUnsavedChanges = false, onRestored, onConflict }: VersionHistoryProps) {
  const [versions, setVersions] = useState<NotificationTemplateVersion[] | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [confirming, setConfirming] = useState<NotificationTemplateVersion | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const [dialogError, setDialogError] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    listNotificationEventVersions(code)
      .then((list) => {
        if (cancelled) return
        setVersions(list)
        setLoadError(null)
      })
      .catch((error) => {
        if (!cancelled) setLoadError(error instanceof Error ? error.message : 'No se pudo cargar el historial.')
      })
    return () => {
      cancelled = true
    }
    // La versión vigente cambia al guardar o restaurar: se vuelve a pedir la lista.
  }, [code, currentVersion])

  async function restore(target: NotificationTemplateVersion) {
    setIsWorking(true)
    setActionError(null)
    setDialogError(null)
    try {
      const detail = await restoreNotificationEventVersion(code, target.version, { expected_version: currentVersion })
      setConfirming(null)
      onRestored(detail)
    } catch (error) {
      if (error instanceof ConflictError) {
        setConfirming(null)
        setActionError(VERSION_CONFLICT_MESSAGE)
        onConflict()
      } else {
        // 422 (variable que ya no existe o reglas de texto, p. ej. una dirección
        // web en una versión anterior): el mensaje queda dentro del diálogo.
        const rejection = notificationEventRejectionOf(error)
        setDialogError(
          rejection?.message ??
            (error instanceof ApiValidationError ? (Object.values(error.errors)[0]?.[0] ?? error.message) : error instanceof Error ? error.message : 'No se pudo restaurar la versión.')
        )
      }
    } finally {
      setIsWorking(false)
    }
  }

  return (
    <section aria-labelledby="notification-event-history" className="flex flex-col gap-3">
      <h2 id="notification-event-history" className="text-base font-semibold">
        Historial de versiones
      </h2>

      {actionError && (
        <p role="alert" className="text-sm text-destructive">
          {actionError}
        </p>
      )}

      {loadError ? (
        <p role="alert" className="text-sm text-destructive">
          {loadError}
        </p>
      ) : !versions ? (
        <EcoLinkSpinner />
      ) : versions.length === 0 ? (
        <p className="text-sm text-muted-foreground">Este aviso todavía no tiene versiones.</p>
      ) : (
        <div className="overflow-x-auto rounded-lg border">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Versión</TableHead>
                <TableHead>Fecha</TableHead>
                <TableHead>Usuario</TableHead>
                <TableHead>Motivo</TableHead>
                <TableHead>Qué cambió</TableHead>
                <TableHead>
                  <span className="sr-only">Acciones</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {versions.map((entry, index) => {
                const isCurrent = entry.version === currentVersion
                return (
                  <TableRow key={entry.version}>
                    <TableCell className="font-medium tabular-nums">{`v${entry.version}`}</TableCell>
                    <TableCell className="whitespace-nowrap">
                      <time dateTime={entry.created_at}>{formatAbsoluteDateTime(entry.created_at)}</time>
                    </TableCell>
                    <TableCell>{entry.created_by?.name ?? 'Sistema'}</TableCell>
                    <TableCell>
                      <div className="flex flex-wrap gap-1">
                        <Badge variant="outline">{NOTIFICATION_VERSION_REASON_LABEL[entry.reason] ?? entry.reason}</Badge>
                        {isCurrent && <Badge>Vigente</Badge>}
                      </div>
                    </TableCell>
                    <TableCell className="min-w-56 whitespace-normal">
                      <ul className="flex flex-col gap-0.5 text-sm">
                        {versionChanges(entry, versions[index + 1]).map((change) => (
                          <li key={change}>{change}</li>
                        ))}
                      </ul>
                      <details className="mt-1 text-xs text-muted-foreground">
                        <summary className="cursor-pointer text-blue-700 dark:text-blue-400">Ver texto</summary>
                        <p className="mt-1 font-medium text-foreground">{entry.title}</p>
                        <p className="break-words">{entry.body}</p>
                      </details>
                    </TableCell>
                    <TableCell className="text-right">
                      {canRestore && !isCurrent && (
                        <Button
                          type="button"
                          variant="outline"
                          size="xs"
                          aria-label={`Restaurar la versión ${entry.version}`}
                          disabled={isWorking}
                          onClick={() => {
                            setActionError(null)
                            setDialogError(null)
                            setConfirming(entry)
                          }}
                        >
                          Restaurar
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

      <AlertDialog open={confirming !== null} onOpenChange={(next) => !next && !isWorking && setConfirming(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{`¿Restaurar la versión ${confirming?.version ?? ''}?`}</AlertDialogTitle>
            <AlertDialogDescription>
              {`Se restaurará el título y el cuerpo de la versión ${confirming?.version ?? ''}; la activación, la criticidad y los roles actuales no cambian.`}{' '}
              Se crea una versión nueva que pasa a ser la vigente; ninguna versión se borra. El correo no cambia.
              {hasUnsavedChanges && ' Los cambios sin guardar de esta pantalla se perderán.'}
            </AlertDialogDescription>
          </AlertDialogHeader>
          {dialogError && (
            <p role="alert" className="text-sm text-destructive">
              {dialogError}
            </p>
          )}
          <AlertDialogFooter>
            <AlertDialogCancel disabled={isWorking}>Cancelar</AlertDialogCancel>
            <AlertDialogAction disabled={isWorking} onClick={() => confirming && void restore(confirming)}>
              Restaurar
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </section>
  )
}
