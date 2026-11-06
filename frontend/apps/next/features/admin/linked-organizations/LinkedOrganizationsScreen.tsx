'use client'

import { useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import {
  AlertDialog,
  AlertDialogContent,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  ApiValidationError,
  listLinkedOrganizations,
  revokeGeneratorGestorRelationship,
  revokeGeneratorSubgestorRelationship,
  revokeSubgestorGestorRelationship,
  type LinkedOrganizationCounterparty,
  type LinkedOrganizationLinkType,
  type LinkedOrganizationRow,
  type LinkedOrganizationSource,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { CreateGeneratorGestorRelationshipDialog } from '../GeneratorGestorRelationshipsListScreen'
import { CreateGeneratorSubgestorRelationshipDialog } from '../GeneratorSubgestorRelationshipsListScreen'
import { CreateSubgestorGestorRelationshipDialog } from '../SubgestorGestorRelationshipsListScreen'

const PER_PAGE = 15

// FR-013: por qué aparece cada organización en la lista. Los dos textos
// "Usted es su Generador cliente" se repiten a propósito: viven en
// perspectivas distintas (Gestores / Subgestores), nunca en la misma lista.
export const LINK_TYPE_LABELS: Record<LinkedOrganizationLinkType, string> = {
  GENERATOR_OF_GESTOR: 'Usted es su Generador cliente',
  SUBGESTOR_OF_GESTOR: 'Usted es su Subgestor',
  CLIENT_AS_GESTOR: 'Su Generador cliente (como Gestor)',
  CLIENT_AS_SUBGESTOR: 'Su Generador cliente (como Subgestor)',
  GENERATOR_OF_SUBGESTOR: 'Usted es su Generador cliente',
  SUBGESTOR_FOR_GESTOR: 'Trabaja con usted (usted es su Gestor)',
}

// Registrar y revocar usan los endpoints de cada tipo de vínculo, según
// `source` (research R2, FR-016).
const REVOKE_BY_SOURCE: Record<LinkedOrganizationSource, (id: number) => Promise<unknown>> = {
  generator_gestor: revokeGeneratorGestorRelationship,
  generator_subgestor: revokeGeneratorSubgestorRelationship,
  subgestor_gestor: revokeSubgestorGestorRelationship,
}

type RegisterAs = 'gestor' | 'subgestor'

// Filas donde la contraparte es Generador cliente de la organización: llevan
// "Ver detalles" al detalle acotado, como hoy en las listas Generador↔Gestor y
// Generador↔Subgestor (rama no-staff).
const CLIENT_LINK_TYPES: LinkedOrganizationLinkType[] = ['CLIENT_AS_GESTOR', 'CLIENT_AS_SUBGESTOR']

function errorMessage(error: unknown): string {
  if (error instanceof ApiValidationError) {
    return error.firstError('relationship') ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

/**
 * Spec 007 (research R5): vínculos comerciales de la organización del usuario
 * desde una perspectiva -- Gestores, Generadores o Subgestores. El servidor
 * une las fuentes que aplican según los roles organizacionales activos y los
 * permisos `.read` (research R3) y calcula `can_revoke`; esta pantalla solo
 * decide qué botones de REGISTRO ofrecer (research R6, FR-016/FR-018).
 *
 * Solo para organizaciones no-EcoLink: el endpoint responde 403 al staff
 * (research R7), que usa las tres listas completas.
 */
export function LinkedOrganizationsScreen({ counterparty }: { counterparty: LinkedOrganizationCounterparty }) {
  const { user } = useAuth()
  const router = useRouter()
  // Sin permiso fijo: la entrada del menú exige CUALQUIERA de los `.read` de
  // sus fuentes, y el servidor devuelve solo las fuentes permitidas.
  const { isAuthorized } = useRequireAuth()
  const permissions = user?.permissions ?? []
  const businessRoles = user?.organization_business_roles ?? []

  const [rows, setRows] = useState<LinkedOrganizationRow[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [activeOnly, setActiveOnly] = useState(false)

  const [createOpen, setCreateOpen] = useState(false)
  const [registerAs, setRegisterAs] = useState<RegisterAs | ''>('')

  const [pendingRevoke, setPendingRevoke] = useState<LinkedOrganizationRow | null>(null)
  const [isRevoking, setIsRevoking] = useState(false)
  const [revokeError, setRevokeError] = useState<string | null>(null)

  function reload() {
    setIsLoading(true)
    return listLinkedOrganizations({ counterparty, active_only: activeOnly, page, per_page: PER_PAGE })
      .then((result) => {
        setRows(result.data)
        setLastPage(result.last_page)
        setTotal(result.total)
        setLoadError(null)
      })
      .catch((error) => setLoadError(errorMessage(error)))
      .finally(() => setIsLoading(false))
  }

  useEffect(() => {
    if (!isAuthorized) return
    reload()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isAuthorized, counterparty, activeOnly, page])

  async function handleConfirmRevoke() {
    if (!pendingRevoke) return
    setIsRevoking(true)
    setRevokeError(null)
    try {
      await REVOKE_BY_SOURCE[pendingRevoke.source](pendingRevoke.relationship_id)
      setPendingRevoke(null)
      reload()
    } catch (error) {
      setRevokeError(errorMessage(error))
      setPendingRevoke(null)
    } finally {
      setIsRevoking(false)
    }
  }

  function handleCreated() {
    setCreateOpen(false)
    reload()
  }

  if (!isAuthorized) {
    return <EcoLinkSpinner />
  }

  // Research R6 / FR-016: el proveedor registra; el rol organizacional y el
  // permiso `.create` del tipo de vínculo deben coincidir.
  const can = (role: string, permission: string) => businessRoles.includes(role) && permissions.includes(permission)
  const canRegisterAsGestor = counterparty === 'generadores' && can('GESTOR', 'generator_gestor_relationships.create')
  const canRegisterAsSubgestor =
    counterparty === 'generadores' && can('SUBGESTOR', 'generator_subgestor_relationships.create')
  const canLinkGestor = counterparty === 'gestores' && can('SUBGESTOR', 'subgestor_gestor_relationships.create')
  // FR-018: con los dos roles (y los dos permisos) se elige con cuál registrar.
  const needsRegisterAs = canRegisterAsGestor && canRegisterAsSubgestor
  const effectiveRegisterAs: RegisterAs | '' = needsRegisterAs
    ? registerAs
    : canRegisterAsGestor
      ? 'gestor'
      : canRegisterAsSubgestor
        ? 'subgestor'
        : ''

  const dialogProps = { open: createOpen, onOpenChange: setCreateOpen, isPlatformStaff: false, onCreated: handleCreated }

  const rangeStart = total === 0 ? 0 : (page - 1) * PER_PAGE + 1
  const rangeEnd = Math.min(page * PER_PAGE, total)

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div className="flex items-center gap-2">
          <Checkbox
            id="linkedOrganizations-activeOnly"
            checked={activeOnly}
            onCheckedChange={(checked) => {
              setActiveOnly(checked === true)
              setPage(1)
            }}
          />
          <Label htmlFor="linkedOrganizations-activeOnly" className="font-normal">
            Solo vigentes
          </Label>
        </div>

        <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
          {needsRegisterAs && (
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="linkedOrganizations-registerAs" required>
                Registrar como
              </Label>
              {/* Select nativo, mismo patrón que "Vincular como" en
                  GeneratorBulkImportScreen. */}
              <select
                id="linkedOrganizations-registerAs"
                aria-required="true"
                className="h-9 rounded-lg border border-input bg-transparent px-2.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
                value={registerAs}
                onChange={(event) => {
                  setCreateOpen(false)
                  setRegisterAs(event.target.value as RegisterAs | '')
                }}
              >
                <option value="">Selecciona…</option>
                <option value="gestor">Gestor</option>
                <option value="subgestor">Subgestor</option>
              </select>
            </div>
          )}
          {needsRegisterAs && effectiveRegisterAs === '' && <Button disabled>+ Registrar Generador Cliente</Button>}
          {effectiveRegisterAs === 'gestor' && <CreateGeneratorGestorRelationshipDialog {...dialogProps} />}
          {effectiveRegisterAs === 'subgestor' && <CreateGeneratorSubgestorRelationshipDialog {...dialogProps} />}
          {canLinkGestor && <CreateSubgestorGestorRelationshipDialog {...dialogProps} />}
        </div>
      </div>

      {loadError && (
        <p className="text-sm text-destructive" role="alert">
          {loadError}
        </p>
      )}
      {revokeError && (
        <p className="text-sm text-destructive" role="alert">
          {revokeError}
        </p>
      )}

      {isLoading ? (
        <EcoLinkSpinner />
      ) : (
        !loadError && (
          <div className="overflow-hidden rounded-xl ring-1 ring-foreground/10">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Organización</TableHead>
                  <TableHead>Tipo de vínculo</TableHead>
                  <TableHead>Fecha de Registro</TableHead>
                  <TableHead>Estado</TableHead>
                  <TableHead className="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {rows.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={5} className="text-center text-muted-foreground">
                      No hay organizaciones vinculadas todavía.
                    </TableCell>
                  </TableRow>
                )}
                {rows.map((row) => (
                  <TableRow key={`${row.source}-${row.relationship_id}`}>
                    <TableCell>
                      <span className="flex items-center gap-2">
                        {row.counterparty.legal_name}
                        {/* FR-014: Gestor de referencia, no opera en la plataforma. */}
                        {row.counterparty.is_reference_gestor && <Badge variant="outline">Externo</Badge>}
                      </span>
                    </TableCell>
                    <TableCell className="text-muted-foreground">{LINK_TYPE_LABELS[row.link_type] ?? row.link_type}</TableCell>
                    <TableCell className="text-muted-foreground">{formatDate(row.created_at)}</TableCell>
                    <TableCell>
                      <Badge variant={row.is_active ? 'default' : 'secondary'}>{row.is_active ? 'Vigente' : 'Revocado'}</Badge>
                    </TableCell>
                    <TableCell className="flex justify-end gap-2">
                      {counterparty === 'generadores' && row.is_active && CLIENT_LINK_TYPES.includes(row.link_type) && (
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => router.push(`/admin/generators/${row.counterparty.id}`)}
                        >
                          Ver detalles
                        </Button>
                      )}
                      {/* FR-017: solo el proveedor con `.revoke` (lo calcula el servidor). */}
                      {row.can_revoke && row.is_active && (
                        <Button variant="outline" size="sm" onClick={() => setPendingRevoke(row)}>
                          Revocar
                        </Button>
                      )}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )
      )}

      <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
        <span className="text-sm text-muted-foreground">
          Mostrando {rangeStart}–{rangeEnd} de {total} vínculos
        </span>
        <div className="flex items-center gap-2">
          <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((current) => current - 1)}>
            Anterior
          </Button>
          <span className="text-sm text-muted-foreground">
            Página {page} de {lastPage}
          </span>
          <Button variant="outline" size="sm" disabled={page >= lastPage} onClick={() => setPage((current) => current + 1)}>
            Siguiente
          </Button>
        </div>
      </div>

      <AlertDialog open={pendingRevoke !== null} onOpenChange={(open) => !open && setPendingRevoke(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Revocar vínculo</AlertDialogTitle>
          </AlertDialogHeader>
          <p className="text-sm text-muted-foreground">
            ¿Seguro que quieres revocar el vínculo con {pendingRevoke?.counterparty.legal_name}? Lo ya registrado bajo
            este vínculo conserva su trazabilidad; solo se bloquean operaciones nuevas a partir de la revocación.
          </p>
          <AlertDialogFooter>
            <Button variant="outline" disabled={isRevoking} onClick={() => setPendingRevoke(null)}>
              Cancelar
            </Button>
            <Button variant="destructive" disabled={isRevoking} onClick={handleConfirmRevoke}>
              {isRevoking ? 'Revocando…' : 'Confirmar revocación'}
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  )
}
