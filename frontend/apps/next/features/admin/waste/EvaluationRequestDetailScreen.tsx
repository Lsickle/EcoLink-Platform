'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { useRouter } from 'next/navigation'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import {
  ApiValidationError,
  assignEvaluationRequestTreatment,
  declineEvaluationRequest,
  downloadFile,
  fetchAvailableBranchTreatments,
  fetchEvaluationRequest,
  fetchSubgestorGestorRelationships,
  forwardEvaluationRequest,
  type AdminSubgestorGestorRelationship,
  type EvaluationRequestAbilities,
  type TreatmentCompatibility,
  type WasteEvaluationRequest,
  type WasteEvaluationRequestDetail,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { useRequireAuth } from 'app/provider/auth'
import { evaluationRequestStatusLabel, evaluationRequestStatusVariant } from './EvaluationRequestsPanel'
import { DelegatedTreatmentApprovalDialog } from './WasteDetailScreen'
import { COMPATIBILITY_RECOMMENDATION_HINT, CompatibilityBadge } from './CompatibilityBadge'

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

const RELATIONSHIPS_PAGE_SIZE = 100

async function fetchAllActiveSubgestorGestorRelationships(): Promise<AdminSubgestorGestorRelationship[]> {
  const all: AdminSubgestorGestorRelationship[] = []
  let page = 1
  let lastPage = 1
  do {
    const result = await fetchSubgestorGestorRelationships({ activeOnly: true, perPage: RELATIONSHIPS_PAGE_SIZE, page })
    all.push(...result.data)
    lastPage = result.last_page
    page += 1
  } while (page <= lastPage)
  return all
}

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-1">
      <span className="text-xs font-medium text-muted-foreground">{label}</span>
      <div className="text-sm">{children}</div>
    </div>
  )
}

type TreatmentOption = { value: string; label: string; compatibility?: TreatmentCompatibility }

// Detalle de una solicitud de evaluación (spec 006, US2: FR-006, FR-007). El
// destinatario revisa los datos técnicos del residuo (los expone el propio
// endpoint, research R8: un Gestor de un reenvío puede no tener relación con
// el Generador) y, si es el Gestor destinatario con
// `treatment_approvals.evaluate`, asigna un tratamiento ACTIVO de una sede
// propia. Asignar crea la evaluación; desde ahí sigue el flujo existente.
//
// Etapa 2 (T020, T025): el Subgestor destinatario reenvía a un Gestor vinculado
// que opera en EcoLink (FR-010) o registra la evaluación externa (delegada,
// FR-011); cualquier destinatario puede declinar con motivo (FR-014). Todas
// las acciones dependen de `abilities`, que calcula el backend.
export function EvaluationRequestDetailScreen({ evaluationRequestId }: { evaluationRequestId: number | string }) {
  const router = useRouter()
  const { isAuthorized } = useRequireAuth()

  const [request, setRequest] = useState<WasteEvaluationRequestDetail | null>(null)
  const [abilities, setAbilities] = useState<EvaluationRequestAbilities | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [treatmentOptions, setTreatmentOptions] = useState<TreatmentOption[]>([])
  const [treatmentsLoaded, setTreatmentsLoaded] = useState(false)
  const [selectedTreatmentId, setSelectedTreatmentId] = useState<string | null>(null)
  const [isAssigning, setIsAssigning] = useState(false)
  const [assignError, setAssignError] = useState<string | null>(null)
  const [assignMessage, setAssignMessage] = useState<string | null>(null)

  const [gestorOptions, setGestorOptions] = useState<TreatmentOption[]>([])
  const [gestorsLoaded, setGestorsLoaded] = useState(false)
  const [selectedGestorId, setSelectedGestorId] = useState<string | null>(null)
  const [isForwarding, setIsForwarding] = useState(false)
  const [forwardError, setForwardError] = useState<string | null>(null)

  const [isDelegatedDialogOpen, setIsDelegatedDialogOpen] = useState(false)

  const [isDeclining, setIsDeclining] = useState(false)
  const [declineReason, setDeclineReason] = useState('')
  const [isSubmittingDecline, setIsSubmittingDecline] = useState(false)
  const [declineError, setDeclineError] = useState<string | null>(null)

  // Carga del detalle con número de petición: solo la respuesta de la ÚLTIMA
  // petición se aplica, así una recarga vieja que llega tarde no pisa el
  // estado (prueba en navegador, 2026-11-06).
  const loadSeqRef = useRef(0)
  const loadRequest = useCallback(() => {
    const seq = ++loadSeqRef.current
    fetchEvaluationRequest(evaluationRequestId)
      .then((result) => {
        if (seq !== loadSeqRef.current) return
        setRequest(result.evaluation_request)
        setAbilities(result.abilities)
        setLoadError(null)
      })
      .catch((error) => {
        if (seq === loadSeqRef.current) setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (seq === loadSeqRef.current) setIsLoading(false)
      })
  }, [evaluationRequestId])

  useEffect(() => {
    if (!isAuthorized) return
    loadRequest()
    return () => {
      loadSeqRef.current += 1
    }
  }, [isAuthorized, loadRequest])

  // Tras una acción que cambia el estado: se aplica de inmediato la solicitud
  // que devuelve el POST (conservando los datos técnicos del residuo, que el
  // POST no trae), se ocultan las acciones hasta conocer las `abilities`
  // reales y se vuelve a pedir el detalle. Antes solo se recargaba, y la
  // pantalla podía quedar en "Pendiente" con los controles visibles.
  function applyActionResult(updated?: WasteEvaluationRequest) {
    if (updated) {
      setRequest((current) => (current ? { ...current, ...updated, waste: current.waste } : current))
    }
    setAbilities(null)
    loadRequest()
  }

  // Quién asigna lo decide el backend (`abilities.can_assign`, contracts/api.md
  // 2026-11-05): el cliente no deduce permisos ni organización.
  const canAssign = abilities?.can_assign === true

  // Tratamientos PROPIOS y activos del Gestor con la compatibilidad como
  // recomendación (spec 006, FR-019): `available?own_only=1` con el residuo.
  // Un tratamiento `mismatch` se puede elegir y asignar sin bloqueo.
  useEffect(() => {
    if (!canAssign || treatmentsLoaded || !request) return
    let cancelled = false
    fetchAvailableBranchTreatments({
      ownOnly: true,
      wasteId: request.waste_id,
      wasteStreamIds: (request.waste.waste_stream_assignments ?? []).map((assignment) => assignment.waste_stream_id),
      unCodeIds: (request.waste.waste_un_codes ?? []).map((assignment) => assignment.un_code_id),
    })
      .then((result) => {
        if (cancelled) return
        setTreatmentOptions(
          result.branch_treatments.map((branchTreatment) => ({
            value: String(branchTreatment.id),
            label: `${branchTreatment.treatment_name} · ${branchTreatment.branch_name}`,
            compatibility: branchTreatment.compatibility,
          }))
        )
        setTreatmentsLoaded(true)
      })
      .catch((error) => {
        if (!cancelled) setAssignError(error instanceof Error ? error.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [canAssign, treatmentsLoaded])

  const canForward = abilities?.can_forward === true
  const canRegisterDelegated = abilities?.can_register_delegated === true
  const canDecline = abilities?.can_decline === true

  // Gestores vinculados ACTIVOS del Subgestor que operan en EcoLink (FR-010).
  // Los Gestores de referencia (sin usuarios en la plataforma) solo admiten la
  // evaluación externa: el listado de relaciones envía `is_reference_gestor` y
  // se excluyen. Se recorren TODAS las páginas (de a 100) para no dejar fuera
  // Gestores vinculados (revisión de código, spec 006).
  useEffect(() => {
    if (!canForward || gestorsLoaded) return
    let cancelled = false
    fetchAllActiveSubgestorGestorRelationships()
      .then((relationships) => {
        if (cancelled) return
        const seen = new Set<number>()
        const options: TreatmentOption[] = []
        for (const relationship of relationships) {
          const gestor = relationship.gestor_organization
          if (!relationship.is_active || !gestor || gestor.is_reference_gestor === true || seen.has(gestor.id)) continue
          seen.add(gestor.id)
          options.push({ value: String(gestor.id), label: gestor.legal_name })
        }
        setGestorOptions(options)
        setGestorsLoaded(true)
      })
      .catch((error) => {
        if (!cancelled) setForwardError(error instanceof Error ? error.message : 'Error inesperado.')
      })
    return () => {
      cancelled = true
    }
  }, [canForward, gestorsLoaded])

  async function handleForward() {
    if (!selectedGestorId) return
    setIsForwarding(true)
    setForwardError(null)
    setAssignMessage(null)
    try {
      const result = await forwardEvaluationRequest(evaluationRequestId, Number(selectedGestorId))
      setAssignMessage('Solicitud reenviada. El Gestor elegido asignará el tratamiento.')
      setSelectedGestorId(null)
      applyActionResult(result?.evaluation_request)
    } catch (error) {
      setForwardError(errorMessage(error, 'gestor_organization_id'))
    } finally {
      setIsForwarding(false)
    }
  }

  async function handleDecline() {
    if (!declineReason.trim()) return
    setIsSubmittingDecline(true)
    setDeclineError(null)
    setAssignMessage(null)
    try {
      const result = await declineEvaluationRequest(evaluationRequestId, declineReason.trim())
      setAssignMessage('Solicitud declinada. Se avisó a quien la pidió.')
      setIsDeclining(false)
      setDeclineReason('')
      applyActionResult(result?.evaluation_request)
    } catch (error) {
      setDeclineError(errorMessage(error, 'reason'))
    } finally {
      setIsSubmittingDecline(false)
    }
  }

  async function handleAssign() {
    if (!selectedTreatmentId) return
    setIsAssigning(true)
    setAssignError(null)
    setAssignMessage(null)
    try {
      const result = await assignEvaluationRequestTreatment(evaluationRequestId, Number(selectedTreatmentId))
      setAssignMessage('Listo: la evaluación quedó creada y sigue el flujo de aprobación técnica y final.')
      setSelectedTreatmentId(null)
      applyActionResult(result?.evaluation_request)
    } catch (error) {
      setAssignError(errorMessage(error, 'branch_treatment_id'))
    } finally {
      setIsAssigning(false)
    }
  }

  if (!isAuthorized || isLoading) {
    return <EcoLinkSpinner />
  }

  if (loadError || !request) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError ?? 'No se encontró la solicitud.'}
      </p>
    )
  }

  const waste = request.waste
  // B2: sin datos técnicos (p. ej. una solicitud DECLINED) solo se muestran la
  // cabecera, el estado y el motivo.
  const hasTechnicalData = Array.isArray(waste.waste_stream_assignments)
  const streams = (waste.waste_stream_assignments ?? []).map((assignment) => assignment.waste_stream)
  const unCodes = (waste.waste_un_codes ?? []).map((assignment) => assignment.un_code)
  const hazards = (waste.waste_hazard_characteristics ?? []).map((assignment) => assignment.hazard_characteristic)

  return (
    <div className="flex flex-col gap-4">
      <Card>
        <CardHeader>
          <div className="flex flex-wrap items-center gap-2">
            <CardTitle className="text-xl">{waste.name}</CardTitle>
            <Badge variant={evaluationRequestStatusVariant(request.status)}>{evaluationRequestStatusLabel(request)}</Badge>
          </div>
          <p className="text-sm text-muted-foreground">
            {waste.code ?? '—'}
            {request.requested_by_organization ? ` · Solicitada por ${request.requested_by_organization.legal_name}` : ''}
            {` · ${formatDate(request.created_at)}`}
          </p>
        </CardHeader>
        {hasTechnicalData && (
          <CardContent className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <InfoField label="Descripción">{waste.description || '—'}</InfoField>
            <InfoField label="Categoría">{waste.waste_category?.name ?? '—'}</InfoField>
            <InfoField label="Estado físico">{waste.physical_state?.name ?? '—'}</InfoField>
            <InfoField label="Cantidad estimada">
              {waste.quantity != null ? `${waste.quantity} ${waste.measurement_unit?.code ?? ''}`.trim() : '—'}
            </InfoField>
            <InfoField label="Frecuencia de generación">{waste.generation_frequency?.name ?? '—'}</InfoField>
            <InfoField label="Corrientes Y/A">
              {streams.length > 0 ? streams.map((stream) => `${stream.code} · ${stream.name}`).join(', ') : '—'}
            </InfoField>
            <InfoField label="Códigos UN">
              {unCodes.length > 0 ? unCodes.map((unCode) => `${unCode.code} · ${unCode.name}`).join(', ') : '—'}
            </InfoField>
            <InfoField label="Características de peligrosidad">
              {hazards.length > 0 ? (
                <span className="flex flex-wrap gap-1.5">
                  {hazards.map((hazard) => (
                    <Badge key={hazard.id} variant="outline">
                      {hazard.name}
                    </Badge>
                  ))}
                </span>
              ) : (
                '—'
              )}
            </InfoField>
            <InfoField label="Archivos">
              {waste.files && waste.files.length > 0 ? (
                <ul className="flex flex-col gap-1">
                  {waste.files.map((file) => (
                    <li key={file.id} className="flex items-center gap-2">
                      <span>{file.original_filename}</span>
                      <Button
                        type="button"
                        variant="link"
                        size="sm"
                        className="h-auto p-0"
                        onClick={() => downloadFile(file.id, file.original_filename).catch(() => {})}
                      >
                        Descargar
                      </Button>
                    </li>
                  ))}
                </ul>
              ) : (
                '—'
              )}
            </InfoField>
          </CardContent>
        )}
      </Card>

      {request.status === 'DECLINED' && request.decline_reason && (
        <p className="rounded-lg border border-border bg-muted/40 p-2.5 text-sm">
          Motivo para declinar: {request.decline_reason}
        </p>
      )}

      {assignMessage && (
        <p className="text-sm text-emerald-700 dark:text-emerald-400" role="status">
          {assignMessage}
        </p>
      )}

      {canDecline && (
        <div className="flex flex-col gap-2">
          {!isDeclining ? (
            <div>
              <Button type="button" variant="outline" onClick={() => setIsDeclining(true)}>
                Declinar
              </Button>
            </div>
          ) : (
            <div className="flex flex-col gap-2 rounded-lg border border-border p-3 sm:flex-row sm:items-end">
              <div className="flex flex-1 flex-col gap-1.5">
                <Label htmlFor="declineReason" required>
                  Motivo
                </Label>
                <Input
                  id="declineReason"
                  aria-required="true"
                  maxLength={1000}
                  value={declineReason}
                  onChange={(event) => setDeclineReason(event.target.value)}
                  placeholder="Por qué no puede atender esta solicitud"
                />
              </div>
              <div className="flex gap-2">
                <Button type="button" disabled={!declineReason.trim() || isSubmittingDecline} onClick={handleDecline}>
                  {isSubmittingDecline ? 'Declinando…' : 'Confirmar'}
                </Button>
                <Button type="button" variant="outline" onClick={() => setIsDeclining(false)}>
                  Cancelar
                </Button>
              </div>
            </div>
          )}
          {declineError && (
            <p className="text-sm text-destructive" role="alert">
              {declineError}
            </p>
          )}
        </div>
      )}

      {(canForward || canRegisterDelegated) && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Atender como Subgestor</CardTitle>
            <p className="text-sm text-muted-foreground">
              Reenvíe la solicitud a un Gestor vinculado que opera en EcoLink, o registre la evaluación de un Gestor
              externo que la resolvió en su propia plataforma.
            </p>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            {canForward && (
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="forwardGestor" required>
                  Gestor destinatario
                </Label>
                {gestorsLoaded && gestorOptions.length === 0 ? (
                  <p className="text-sm text-muted-foreground">
                    No tiene Gestores vinculados que operen en EcoLink. Registre la evaluación externa.
                  </p>
                ) : (
                  <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <Select
                      items={gestorOptions}
                      value={selectedGestorId}
                      onValueChange={(value) => setSelectedGestorId(value !== null ? String(value) : null)}
                    >
                      <SelectTrigger id="forwardGestor" aria-required="true" className="w-full sm:max-w-md">
                        <SelectValue placeholder="Selecciona un Gestor" />
                      </SelectTrigger>
                      <SelectContent>
                        {gestorOptions.map((option) => (
                          <SelectItem key={option.value} value={option.value}>
                            {option.label}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                    <Button type="button" disabled={!selectedGestorId || isForwarding} onClick={handleForward}>
                      {isForwarding ? 'Reenviando…' : 'Reenviar'}
                    </Button>
                  </div>
                )}
                {forwardError && (
                  <p className="text-sm text-destructive" role="alert">
                    {forwardError}
                  </p>
                )}
              </div>
            )}
            {canRegisterDelegated && (
              <div>
                <Button type="button" variant="outline" onClick={() => setIsDelegatedDialogOpen(true)}>
                  Registrar evaluación externa
                </Button>
                <DelegatedTreatmentApprovalDialog
                  open={isDelegatedDialogOpen}
                  onOpenChange={setIsDelegatedDialogOpen}
                  wasteId={request.waste_id}
                  wasteStreamIds={(waste.waste_stream_assignments ?? []).map((assignment) => assignment.waste_stream_id)}
                  unCodeIds={(waste.waste_un_codes ?? []).map((assignment) => assignment.un_code_id)}
                  evaluationRequestId={request.id}
                  onCreated={() => {
                    setAssignMessage('Evaluación externa registrada. La solicitud quedó atendida.')
                    applyActionResult()
                  }}
                />
              </div>
            )}
          </CardContent>
        </Card>
      )}

      {request.waste_treatment_approval_id != null && (
        <div>
          <Button
            type="button"
            variant="outline"
            onClick={() => router.push(`/admin/treatment-approvals/${request.waste_treatment_approval_id}`)}
          >
            Ver evaluación
          </Button>
        </div>
      )}

      {canAssign && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Asignar tratamiento</CardTitle>
            <p className="text-sm text-muted-foreground">
              Elija el tratamiento de una de sus sedes con el que evaluará este residuo.
            </p>
            <p className="text-xs text-muted-foreground">{COMPATIBILITY_RECOMMENDATION_HINT}</p>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="evaluationRequestTreatment" required>
                Tratamiento de sede
              </Label>
              {treatmentsLoaded && treatmentOptions.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                  No tiene tratamientos de sede activos. Registre uno en Tratamientos de Sede para poder asignarlo.
                </p>
              ) : (
                <Select
                  items={treatmentOptions}
                  value={selectedTreatmentId}
                  onValueChange={(value) => setSelectedTreatmentId(value !== null ? String(value) : null)}
                >
                  <SelectTrigger id="evaluationRequestTreatment" aria-required="true" className="w-full sm:max-w-md">
                    <SelectValue placeholder="Selecciona un tratamiento" />
                  </SelectTrigger>
                  <SelectContent>
                    {treatmentOptions.map((option) => (
                      <SelectItem key={option.value} value={option.value}>
                        <span className="flex flex-wrap items-center gap-1.5">
                          {option.label}
                          <CompatibilityBadge compatibility={option.compatibility} />
                        </span>
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              )}
            </div>
            {assignError && (
              <p className="text-sm text-destructive" role="alert">
                {assignError}
              </p>
            )}
            <div>
              <Button type="button" disabled={!selectedTreatmentId || isAssigning} onClick={handleAssign}>
                {isAssigning ? 'Asignando…' : 'Asignar tratamiento'}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  )
}
