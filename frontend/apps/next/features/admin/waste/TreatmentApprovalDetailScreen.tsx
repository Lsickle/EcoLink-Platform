'use client'

import { useEffect, useState } from 'react'
import { FlaskRound } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  ApiValidationError,
  approveTreatmentApprovalCommercial,
  approveTreatmentApprovalIntermediaryCommercial,
  approveTreatmentApprovalIntermediaryTechnical,
  approveTreatmentApprovalTechnical,
  cancelTreatmentApproval,
  cancelTreatmentApprovalIntermediary,
  fetchTreatmentApproval,
  negotiateTreatmentApproval,
  negotiateTreatmentApprovalIntermediary,
  quoteTreatmentApproval,
  quoteTreatmentApprovalIntermediary,
  rejectTreatmentApprovalCommercial,
  rejectTreatmentApprovalIntermediaryCommercial,
  rejectTreatmentApprovalIntermediaryTechnical,
  rejectTreatmentApprovalTechnical,
  updateTreatmentApproval,
  type AdminTreatmentApproval,
  type AdminTreatmentApprovalDetail,
  type TreatmentApprovalCommercialStatus,
  type TreatmentApprovalPendingTechnical,
  type UpdateTreatmentApprovalPayload,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'
import { HAZARD_RISK_LEVEL_LABELS, hazardRiskLevel } from 'app/features/admin/hazardRiskLevel'
import { HazardRiskLevelInfo } from '../HazardRiskLevelInfo'
import { useAuth, useRequireAuth } from 'app/provider/auth'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { CommercialStatusBadge, TERMINAL_COMMERCIAL_STATUSES, TechnicalStatusBadge } from './treatmentApprovalStatus'

const TEXTAREA_CLASS =
  'min-h-16 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:bg-input/50 disabled:opacity-50 dark:bg-input/30 dark:disabled:bg-input/80'

function errorMessage(error: unknown, key: string): string {
  if (error instanceof ApiValidationError) {
    return error.firstError(key) ?? error.message
  }
  return error instanceof Error ? error.message : 'Error inesperado.'
}

function isCommercialFinal(status: TreatmentApprovalCommercialStatus | null | undefined): boolean {
  return status != null && TERMINAL_COMMERCIAL_STATUSES.includes(status)
}

// Spec 008, FR-014: qué aprobación técnica falta, en el orden en que se dan.
function pendingTechnicalMessage(pending: TreatmentApprovalPendingTechnical[] | undefined): string | null {
  if (!pending || pending.length === 0) return null
  const gestor = pending.includes('GESTOR')
  const intermediary = pending.includes('INTERMEDIARY')
  if (gestor && intermediary) return 'Falta la aprobación técnica del Gestor y, después, la del Subgestor.'
  if (gestor) return 'Falta la aprobación técnica del Gestor.'
  return 'Falta la aprobación técnica del Subgestor.'
}

function InfoField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-1.5">
      <span className="text-sm font-medium">{label}</span>
      <div className="text-sm text-muted-foreground">{children}</div>
    </div>
  )
}

// Motivo obligatorio de un rechazo (técnico o comercial, del Gestor o del
// Subgestor). El backend responde 422 sin motivo en los cuatro casos.
function RejectReasonForm({
  id,
  label,
  confirmLabel,
  value,
  disabled,
  onChange,
  onConfirm,
  onCancel,
}: {
  id: string
  label: string
  confirmLabel: string
  value: string
  disabled: boolean
  onChange: (value: string) => void
  onConfirm: () => void
  onCancel: () => void
}) {
  return (
    <div className="flex flex-col gap-2 rounded-lg border border-border p-3 sm:flex-row sm:items-end">
      <div className="flex flex-1 flex-col gap-1.5">
        <Label htmlFor={id} required>
          {label}
        </Label>
        <Input id={id} aria-required="true" value={value} onChange={(event) => onChange(event.target.value)} />
      </div>
      <div className="flex gap-2">
        <Button size="sm" disabled={disabled || !value.trim()} onClick={onConfirm}>
          {confirmLabel}
        </Button>
        <Button variant="outline" size="sm" onClick={onCancel}>
          Cancelar
        </Button>
      </div>
    </div>
  )
}

// Acciones comerciales, iguales para el Gestor y para el Subgestor (spec 008,
// FR-008/FR-009): cada uno con sus propias rutas. El precio es opcional para
// aprobar.
function CommercialActions({
  status,
  disabled,
  isRejecting,
  onQuote,
  onNegotiate,
  onApprove,
  onStartReject,
  onCancel,
}: {
  status: TreatmentApprovalCommercialStatus
  disabled: boolean
  isRejecting: boolean
  onQuote: () => void
  onNegotiate: () => void
  onApprove: () => void
  onStartReject: () => void
  onCancel: () => void
}) {
  const isFinal = isCommercialFinal(status)
  return (
    <div className="flex flex-wrap items-center gap-2">
      {status === 'DRAFT' && (
        <Button size="sm" variant="outline" disabled={disabled} onClick={onQuote}>
          Cotizar
        </Button>
      )}
      {!isFinal && status !== 'NEGOTIATING' && (
        <Button size="sm" variant="outline" disabled={disabled} onClick={onNegotiate}>
          Negociar
        </Button>
      )}
      {!isFinal && (
        <Button size="sm" disabled={disabled} onClick={onApprove}>
          Aprobar Comercial
        </Button>
      )}
      {!isFinal && !isRejecting && (
        <Button variant="outline" size="sm" disabled={disabled} onClick={onStartReject}>
          Rechazar Comercial
        </Button>
      )}
      {status !== 'CANCELLED' && (
        <Button variant="outline" size="sm" disabled={disabled} onClick={onCancel}>
          Cancelar
        </Button>
      )}
    </div>
  )
}

// Campos que devuelven `update()`/las transiciones (`fresh()`, SIN las
// relaciones eager-cargadas). Se mezclan solo estos escalares, y solo si
// vienen en la respuesta, para no pisar `organization`/`waste`/
// `branch_treatment` ya cargados.
const MERGEABLE_FIELDS = [
  'version',
  'commercial_status',
  'technical_status',
  'unit_price',
  'currency',
  'billing_unit',
  'minimum_quantity',
  'maximum_quantity',
  'requires_lab_analysis',
  'requires_sds',
  'requires_special_transport',
  'requires_special_ppe',
  'restrictions',
  'commercial_notes',
  'technical_notes',
  'technical_approved_at',
  'commercial_approved_at',
  'valid_from',
  'valid_until',
  'detailed_notes',
  'is_active',
  'metadata',
  'updated_at',
  'intermediary_technical_status',
  'intermediary_technical_notes',
  'intermediary_technical_approved_at',
  'intermediary_commercial_status',
  'intermediary_commercial_approved_at',
  'intermediary_unit_price',
  'intermediary_currency',
  'intermediary_billing_unit',
  'intermediary_commercial_notes',
] as const satisfies readonly (keyof AdminTreatmentApproval & keyof AdminTreatmentApprovalDetail)[]

function mergeScalarFields(
  current: AdminTreatmentApprovalDetail,
  updated: Partial<AdminTreatmentApproval>
): AdminTreatmentApprovalDetail {
  const merged: Record<string, unknown> = { ...current }
  for (const field of MERGEABLE_FIELDS) {
    if (field in updated) merged[field] = updated[field]
  }
  return merged as AdminTreatmentApprovalDetail
}

type RejectTarget = 'technical' | 'intermediaryTechnical' | 'commercial' | 'intermediaryCommercial'

// "Evaluación del Gestor" (waste_treatment_approvals) -- detalle.
//
// Spec 008 (2026-11-06):
// - Solo lo técnico decide el Aprobado. Se eliminó "Aprobar Residuo"
//   (FR-006): la técnica del Gestor deja el residuo Aprobado en una evaluación
//   directa; con Subgestor lo deja Clasificado y la del Subgestor lo aprueba
//   (FR-001..FR-003).
// - Lo comercial del Gestor y del Subgestor es independiente y no cambia el
//   residuo (FR-008..FR-010).
// - Las acciones y los términos editables se deciden SOLO con los `can_*`
//   que calcula el backend (research R4), más el estado del eje (un eje en
//   estado final no se edita: el backend responde 422). La UI no recalcula
//   quién es contraparte de quién.
// - El Generador recibe todo enmascarado (research R6): técnica combinada,
//   con "En evaluación del Subgestor", y la comercial de su contraparte.
export function TreatmentApprovalDetailScreen({ treatmentApprovalId }: { treatmentApprovalId: number | string }) {
  const { user } = useAuth()
  const { isAuthorized } = useRequireAuth('treatment_approvals.read')

  const [detail, setDetail] = useState<AdminTreatmentApprovalDetail | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [unitPrice, setUnitPrice] = useState('')
  const [currency, setCurrency] = useState('COP')
  const [billingUnit, setBillingUnit] = useState('KG')
  const [minimumQuantity, setMinimumQuantity] = useState('')
  const [maximumQuantity, setMaximumQuantity] = useState('')
  const [requiresLabAnalysis, setRequiresLabAnalysis] = useState(false)
  const [requiresSds, setRequiresSds] = useState(false)
  const [requiresSpecialTransport, setRequiresSpecialTransport] = useState(false)
  const [requiresSpecialPpe, setRequiresSpecialPpe] = useState(false)
  const [restrictions, setRestrictions] = useState('')
  const [commercialNotes, setCommercialNotes] = useState('')
  const [technicalNotes, setTechnicalNotes] = useState('')
  const [validFrom, setValidFrom] = useState('')
  const [validUntil, setValidUntil] = useState('')
  const [detailedNotes, setDetailedNotes] = useState('')
  const [intermediaryUnitPrice, setIntermediaryUnitPrice] = useState('')
  const [intermediaryCurrency, setIntermediaryCurrency] = useState('COP')
  const [intermediaryBillingUnit, setIntermediaryBillingUnit] = useState('KG')
  const [intermediaryCommercialNotes, setIntermediaryCommercialNotes] = useState('')

  const [saveError, setSaveError] = useState<string | null>(null)
  const [saveMessage, setSaveMessage] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)

  const [transitionError, setTransitionError] = useState<string | null>(null)
  const [isTransitioning, setIsTransitioning] = useState(false)

  const [rejecting, setRejecting] = useState<RejectTarget | null>(null)
  const [rejectReason, setRejectReason] = useState('')

  useEffect(() => {
    if (!isAuthorized) return
    let cancelled = false
    fetchTreatmentApproval(treatmentApprovalId)
      .then((result) => {
        if (cancelled) return
        const ta = result.treatment_approval
        setDetail(ta)
        setUnitPrice(ta.unit_price ?? '')
        // En una cadena el Generador recibe los del Subgestor, que pueden
        // venir en null (spec 008, R6).
        setCurrency(ta.currency ?? '')
        setBillingUnit(ta.billing_unit ?? '')
        setMinimumQuantity(ta.minimum_quantity ?? '')
        setMaximumQuantity(ta.maximum_quantity ?? '')
        setRequiresLabAnalysis(ta.requires_lab_analysis)
        setRequiresSds(ta.requires_sds)
        setRequiresSpecialTransport(ta.requires_special_transport)
        setRequiresSpecialPpe(ta.requires_special_ppe)
        setRestrictions(ta.restrictions ?? '')
        setCommercialNotes(ta.commercial_notes ?? '')
        setTechnicalNotes(ta.technical_notes ?? '')
        setValidFrom(ta.valid_from ?? '')
        setValidUntil(ta.valid_until ?? '')
        setDetailedNotes(ta.detailed_notes ?? '')
        setIntermediaryUnitPrice(ta.intermediary_unit_price ?? '')
        setIntermediaryCurrency(ta.intermediary_currency ?? 'COP')
        setIntermediaryBillingUnit(ta.intermediary_billing_unit ?? 'KG')
        setIntermediaryCommercialNotes(ta.intermediary_commercial_notes ?? '')
        setLoadError(null)
      })
      .catch((error) => {
        if (cancelled) return
        setLoadError(error instanceof Error ? error.message : 'Error inesperado.')
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [isAuthorized, treatmentApprovalId])

  // Grupos de términos editables (research R4): cada uno con su capacidad y
  // bloqueado cuando su eje está en un estado final.
  const canEditTechnicalTerms = Boolean(detail?.can_evaluate_technical) && detail?.technical_status === 'PENDING'
  const canEditCommercialTerms = Boolean(detail?.can_evaluate_commercial) && !isCommercialFinal(detail?.commercial_status)
  const hasIntermediaryCommercial = detail?.intermediary_commercial_status != null
  const canEditIntermediaryTerms =
    Boolean(detail?.can_evaluate_intermediary_commercial) &&
    hasIntermediaryCommercial &&
    !isCommercialFinal(detail?.intermediary_commercial_status)
  const canSaveTerms = canEditTechnicalTerms || canEditCommercialTerms || canEditIntermediaryTerms

  async function handleSave(event: React.FormEvent) {
    event.preventDefault()
    if (!detail) return
    setSaveError(null)
    setSaveMessage(null)
    setIsSaving(true)
    // Un pedido con campos de varios grupos exige TODAS las autorizaciones
    // (contracts/api.md): solo se envían los grupos que el actor puede editar.
    const payload: UpdateTreatmentApprovalPayload = {}
    if (canEditTechnicalTerms) {
      Object.assign(payload, {
        requires_lab_analysis: requiresLabAnalysis,
        requires_sds: requiresSds,
        requires_special_transport: requiresSpecialTransport,
        requires_special_ppe: requiresSpecialPpe,
        restrictions: restrictions || undefined,
        technical_notes: technicalNotes || undefined,
        detailed_notes: detailedNotes || undefined,
      })
    }
    if (canEditCommercialTerms) {
      Object.assign(payload, {
        unit_price: unitPrice ? Number(unitPrice) : undefined,
        currency,
        billing_unit: billingUnit,
        minimum_quantity: minimumQuantity ? Number(minimumQuantity) : undefined,
        maximum_quantity: maximumQuantity ? Number(maximumQuantity) : undefined,
        commercial_notes: commercialNotes || undefined,
        valid_from: validFrom || undefined,
        valid_until: validUntil || undefined,
      })
    }
    if (canEditIntermediaryTerms) {
      Object.assign(payload, {
        intermediary_unit_price: intermediaryUnitPrice ? Number(intermediaryUnitPrice) : undefined,
        intermediary_currency: intermediaryCurrency,
        intermediary_billing_unit: intermediaryBillingUnit,
        intermediary_commercial_notes: intermediaryCommercialNotes || undefined,
      })
    }
    try {
      const { treatment_approval: updated } = await updateTreatmentApproval(detail.id, payload)
      setDetail((current) => (current ? mergeScalarFields(current, updated) : current))
      setSaveMessage('Cambios guardados.')
    } catch (error) {
      setSaveError(errorMessage(error, canEditIntermediaryTerms && !canEditCommercialTerms ? 'intermediary_unit_price' : 'unit_price'))
    } finally {
      setIsSaving(false)
    }
  }

  // Tras cualquier transición se recarga la evaluación completa: la respuesta
  // de la transición no trae el residuo, ni las capacidades (`can_*`), ni
  // `pending_technical`, que cambian con ella (p. ej. tras la técnica del
  // Gestor se habilita la del Subgestor y el residuo pasa a CLS o APR). El
  // formulario de términos vive en su propio estado, así que no se pisa lo
  // que el usuario tenga a medio escribir.
  async function refreshDetail() {
    try {
      const { treatment_approval: fresh } = await fetchTreatmentApproval(treatmentApprovalId)
      setDetail(fresh)
    } catch {
      // Si el refresco falla, la pantalla conserva lo ya mezclado: la
      // transición quedó guardada en el backend de todos modos.
    }
  }

  async function runTransition(
    action: (id: number) => Promise<{ treatment_approval: Partial<AdminTreatmentApproval> }>,
    errorKey: string
  ): Promise<boolean> {
    if (!detail) return false
    setTransitionError(null)
    setIsTransitioning(true)
    try {
      const { treatment_approval: updated } = await action(detail.id)
      setDetail((current) => (current ? mergeScalarFields(current, updated) : current))
      await refreshDetail()
      return true
    } catch (error) {
      setTransitionError(errorMessage(error, errorKey))
      return false
    } finally {
      setIsTransitioning(false)
    }
  }

  function startReject(target: RejectTarget) {
    setRejecting(target)
    setRejectReason('')
  }

  async function confirmReject() {
    const reason = rejectReason
    let ok = false
    if (rejecting === 'technical') {
      ok = await runTransition((id) => rejectTreatmentApprovalTechnical(id, { technical_notes: reason }), 'technical_notes')
    } else if (rejecting === 'intermediaryTechnical') {
      ok = await runTransition((id) => rejectTreatmentApprovalIntermediaryTechnical(id, { notes: reason }), 'notes')
    } else if (rejecting === 'commercial') {
      ok = await runTransition(
        (id) => rejectTreatmentApprovalCommercial(id, { commercial_notes: reason }),
        'commercial_status'
      )
    } else if (rejecting === 'intermediaryCommercial') {
      ok = await runTransition((id) => rejectTreatmentApprovalIntermediaryCommercial(id, { notes: reason }), 'notes')
    }
    if (ok) {
      setRejecting(null)
      setRejectReason('')
    }
  }

  function rejectForm(target: RejectTarget, id: string, label: string, confirmLabel: string) {
    if (rejecting !== target) return null
    return (
      <RejectReasonForm
        id={id}
        label={label}
        confirmLabel={confirmLabel}
        value={rejectReason}
        disabled={isTransitioning}
        onChange={setRejectReason}
        onConfirm={confirmReject}
        onCancel={() => setRejecting(null)}
      />
    )
  }

  if (!isAuthorized || isLoading) {
    return <EcoLinkSpinner />
  }

  if (loadError || !detail) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError ?? 'No se encontró la evaluación de tratamiento.'}
      </p>
    )
  }

  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const isEvaluatingGestor = isPlatformStaff || detail.organization_id === user?.tenant_organization_id
  // A2 (spec 006, FR-013): enmascarada para el Generador con intermediario.
  const treatmentName = detail.treatment?.name ?? detail.branch_treatment?.treatment.name ?? '—'
  const isWasteOwnerSide = isPlatformStaff || detail.waste.organization_id === user?.tenant_organization_id

  // Solo el Subgestor y EcoLink reciben los `intermediary_*` (contracts/api.md).
  const intermediaryTechnicalStatus = detail.intermediary_technical_status ?? null
  const intermediaryCommercialStatus = detail.intermediary_commercial_status ?? null
  const hasIntermediarySections = intermediaryTechnicalStatus != null || intermediaryCommercialStatus != null
  const pendingMessage = pendingTechnicalMessage(detail.pending_technical)

  const canEvaluateTechnical = Boolean(detail.can_evaluate_technical) && detail.technical_status === 'PENDING'
  const canEvaluateIntermediaryTechnical =
    Boolean(detail.can_evaluate_intermediary_technical) && intermediaryTechnicalStatus === 'PENDING'

  return (
    <div className="flex flex-col gap-4">
      <Card className="overflow-hidden py-0">
        <CardHeader className="flex flex-col gap-3 pt-4 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex items-start gap-3">
            <div className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
              <FlaskRound className="size-5" aria-hidden="true" />
            </div>
            <div>
              <CardTitle className="text-xl">{treatmentName}</CardTitle>
              <p className="text-sm text-muted-foreground">
                {detail.organization.legal_name}
                {/* A2: la sede del Gestor oculto no se muestra (ni siquiera "—"). */}
                {detail.branch_treatment ? ` · ${detail.branch_treatment.branch.name}` : ''}
              </p>
            </div>
          </div>
          {!isEvaluatingGestor && isWasteOwnerSide && <Badge variant="outline">Solo lectura -- dueño del residuo</Badge>}
        </CardHeader>
        <CardContent className="flex flex-col gap-4 pb-4">
          {detail.waste.status === 'APR' && (
            <p className="rounded-lg bg-emerald-500/10 p-3 text-sm">
              Residuo <span className="font-semibold">Aprobado</span>: ya puede usarse en Solicitudes de Servicio.
            </p>
          )}

          {pendingMessage && (
            <p className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm" role="status">
              {pendingMessage}
            </p>
          )}

          <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
            {/* ---- Eje técnico: el único que decide el Aprobado ---- */}
            <section aria-labelledby="technical-heading" className="flex flex-col gap-3 rounded-lg border border-border p-3">
              <h3 id="technical-heading" className="text-sm font-semibold">
                Evaluación técnica
              </h3>
              <div className="flex flex-wrap items-center gap-2 text-sm">
                {hasIntermediarySections && <span className="text-muted-foreground">Gestor</span>}
                <TechnicalStatusBadge status={detail.technical_status} stage={detail.technical_stage} />
              </div>
              {canEvaluateTechnical && rejecting !== 'technical' && (
                <div className="flex flex-wrap items-center gap-2">
                  <Button
                    size="sm"
                    disabled={isTransitioning}
                    onClick={() => runTransition((id) => approveTreatmentApprovalTechnical(id, {}), 'technical_status')}
                  >
                    Aprobar Técnico
                  </Button>
                  <Button variant="outline" size="sm" disabled={isTransitioning} onClick={() => startReject('technical')}>
                    Rechazar Técnico
                  </Button>
                </div>
              )}
              {rejectForm('technical', 'technicalRejectReason', 'Motivo del rechazo técnico', 'Confirmar Rechazo Técnico')}

              {intermediaryTechnicalStatus != null && (
                <section
                  aria-labelledby="intermediary-technical-heading"
                  className="flex flex-col gap-2 border-t border-border pt-3"
                >
                  <h4 id="intermediary-technical-heading" className="text-sm font-medium">
                    Aprobación técnica del Subgestor
                  </h4>
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    <TechnicalStatusBadge status={intermediaryTechnicalStatus} />
                  </div>
                  {intermediaryTechnicalStatus === 'REJECTED' && detail.intermediary_technical_notes && (
                    <p className="text-xs text-muted-foreground">Motivo: {detail.intermediary_technical_notes}</p>
                  )}
                  {canEvaluateIntermediaryTechnical && rejecting !== 'intermediaryTechnical' && (
                    <div className="flex flex-wrap items-center gap-2">
                      <Button
                        size="sm"
                        disabled={isTransitioning}
                        onClick={() =>
                          runTransition((id) => approveTreatmentApprovalIntermediaryTechnical(id), 'technical_status')
                        }
                      >
                        Aprobar Técnico
                      </Button>
                      <Button
                        variant="outline"
                        size="sm"
                        disabled={isTransitioning}
                        onClick={() => startReject('intermediaryTechnical')}
                      >
                        Rechazar Técnico
                      </Button>
                    </div>
                  )}
                  {rejectForm(
                    'intermediaryTechnical',
                    'intermediaryTechnicalRejectReason',
                    'Motivo del rechazo técnico del Subgestor',
                    'Confirmar Rechazo Técnico'
                  )}
                </section>
              )}
            </section>

            {/* ---- Eje comercial: opcional, no cambia el residuo (FR-010) ---- */}
            <section aria-labelledby="commercial-heading" className="flex flex-col gap-3 rounded-lg border border-border p-3">
              <h3 id="commercial-heading" className="text-sm font-semibold">
                Evaluación comercial
              </h3>
              <div className="flex flex-wrap items-center gap-2 text-sm">
                {hasIntermediarySections && <span className="text-muted-foreground">Gestor</span>}
                <CommercialStatusBadge status={detail.commercial_status} />
              </div>
              {detail.can_evaluate_commercial && (
                <CommercialActions
                  status={detail.commercial_status}
                  disabled={isTransitioning}
                  isRejecting={rejecting === 'commercial'}
                  onQuote={() => runTransition((id) => quoteTreatmentApproval(id), 'commercial_status')}
                  onNegotiate={() => runTransition((id) => negotiateTreatmentApproval(id), 'commercial_status')}
                  onApprove={() => runTransition((id) => approveTreatmentApprovalCommercial(id), 'commercial_status')}
                  onStartReject={() => startReject('commercial')}
                  onCancel={() => runTransition((id) => cancelTreatmentApproval(id), 'commercial_status')}
                />
              )}
              {rejectForm('commercial', 'commercialRejectReason', 'Motivo del rechazo comercial', 'Confirmar Rechazo Comercial')}

              {intermediaryCommercialStatus != null && (
                <section
                  aria-labelledby="intermediary-commercial-heading"
                  className="flex flex-col gap-2 border-t border-border pt-3"
                >
                  <h4 id="intermediary-commercial-heading" className="text-sm font-medium">
                    Evaluación comercial del Subgestor
                  </h4>
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    <CommercialStatusBadge status={intermediaryCommercialStatus} />
                    <span className="text-muted-foreground">
                      {detail.intermediary_unit_price != null
                        ? `${detail.intermediary_unit_price} ${detail.intermediary_currency ?? ''}/${detail.intermediary_billing_unit ?? ''}`
                        : 'Sin precio registrado'}
                    </span>
                  </div>
                  {detail.can_evaluate_intermediary_commercial && (
                    <CommercialActions
                      status={intermediaryCommercialStatus}
                      disabled={isTransitioning}
                      isRejecting={rejecting === 'intermediaryCommercial'}
                      onQuote={() => runTransition((id) => quoteTreatmentApprovalIntermediary(id), 'commercial_status')}
                      onNegotiate={() =>
                        runTransition((id) => negotiateTreatmentApprovalIntermediary(id), 'commercial_status')
                      }
                      onApprove={() =>
                        runTransition((id) => approveTreatmentApprovalIntermediaryCommercial(id), 'commercial_status')
                      }
                      onStartReject={() => startReject('intermediaryCommercial')}
                      onCancel={() => runTransition((id) => cancelTreatmentApprovalIntermediary(id), 'commercial_status')}
                    />
                  )}
                  {rejectForm(
                    'intermediaryCommercial',
                    'intermediaryCommercialRejectReason',
                    'Motivo del rechazo comercial del Subgestor',
                    'Confirmar Rechazo Comercial'
                  )}
                </section>
              )}
            </section>
          </div>

          {transitionError && (
            <p className="text-sm text-destructive" role="alert">
              {transitionError}
            </p>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-col gap-4">
          <div className="flex flex-col gap-2 border-b border-border pb-4">
            <h3 className="text-sm font-semibold">Residuo Referenciado (solo lectura)</h3>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <InfoField label="Nombre">{detail.waste.name}</InfoField>
              <InfoField label="Código">{detail.waste.code ?? '—'}</InfoField>
              {/* Cadena Generador -> Subgestor -> Gestor (2026-08-09): `detail.waste.organization`
                  viene `null` (no ausente) para el Gestor evaluador cuando la ruta fue
                  INDIRECTA -- se muestra "Remitido por" con el Subgestor en su lugar, la
                  identidad del Generador NO se expone en esta pantalla (sigue intacta en BD). */}
              <InfoField label={detail.waste.organization ? 'Organización Generadora' : 'Remitido por'}>
                {detail.waste.organization?.legal_name ?? detail.forwarded_by_organization?.legal_name ?? '—'}
              </InfoField>
              {detail.branch_treatment && (
                <InfoField label="Sede del Tratamiento">{detail.branch_treatment.branch.name}</InfoField>
              )}
            </div>

            <div className="flex flex-col gap-2">
              <span className="text-sm font-medium">Corrientes y Códigos UN Asignados</span>
              <div className="flex flex-wrap gap-2">
                {detail.waste.waste_stream_assignments.length === 0 && detail.waste.waste_un_codes.length === 0 && (
                  <span className="text-sm text-muted-foreground">Sin corrientes ni códigos UN asignados.</span>
                )}
                {detail.waste.waste_stream_assignments.map((assignment) => (
                  <Badge key={`stream-${assignment.id}`} variant="outline">
                    {assignment.waste_stream.code} · {assignment.waste_stream.name}
                  </Badge>
                ))}
                {detail.waste.waste_un_codes.map((assignment) => (
                  <Badge key={`un-${assignment.id}`} variant="outline">
                    {assignment.un_code.code} · {assignment.un_code.name}
                  </Badge>
                ))}
              </div>
            </div>

            <div className="flex flex-col gap-2">
              <span className="flex items-center gap-1.5 text-sm font-medium">
                Características de Peligrosidad
                <HazardRiskLevelInfo />
              </span>
              <div className="flex flex-wrap gap-2">
                {detail.waste.waste_hazard_characteristics.length === 0 && (
                  <span className="text-sm text-muted-foreground">Sin características asignadas.</span>
                )}
                {detail.waste.waste_hazard_characteristics.map((assignment) => (
                  <Badge key={assignment.id} variant="outline">
                    {assignment.hazard_characteristic.name} ·{' '}
                    {HAZARD_RISK_LEVEL_LABELS[hazardRiskLevel(assignment.hazard_characteristic.risk_level)]}
                  </Badge>
                ))}
              </div>
            </div>
          </div>

          <form onSubmit={handleSave} className="flex flex-col gap-6">
            {/* Términos técnicos: `evaluateTechnical`, bloqueados con la técnica en estado final. */}
            <fieldset className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <legend className="mb-2 text-sm font-semibold">Términos técnicos</legend>
              <div className="flex flex-col gap-2 sm:col-span-2">
                <div className="flex items-center gap-2">
                  <Checkbox
                    id="requiresLabAnalysis"
                    disabled={!canEditTechnicalTerms}
                    checked={requiresLabAnalysis}
                    onCheckedChange={(checked) => setRequiresLabAnalysis(checked === true)}
                  />
                  <Label htmlFor="requiresLabAnalysis" className="font-normal">
                    Requiere análisis de laboratorio
                  </Label>
                </div>
                <div className="flex items-center gap-2">
                  <Checkbox
                    id="requiresSdsTreatmentApproval"
                    disabled={!canEditTechnicalTerms}
                    checked={requiresSds}
                    onCheckedChange={(checked) => setRequiresSds(checked === true)}
                  />
                  <Label htmlFor="requiresSdsTreatmentApproval" className="font-normal">
                    Requiere ficha de seguridad (SDS)
                  </Label>
                </div>
                {/* Las dos siguientes se movieron aquí desde el Paso 2 del wizard
                    de declaración (2026-08-13): son exigencias de ESTE
                    tratamiento, definidas por el Gestor al evaluar, no algo que
                    declare el Generador. */}
                <div className="flex items-center gap-2">
                  <Checkbox
                    id="requiresSpecialTransportTreatmentApproval"
                    disabled={!canEditTechnicalTerms}
                    checked={requiresSpecialTransport}
                    onCheckedChange={(checked) => setRequiresSpecialTransport(checked === true)}
                  />
                  <Label htmlFor="requiresSpecialTransportTreatmentApproval" className="font-normal">
                    Requiere transporte especial RESPEL
                  </Label>
                </div>
                <div className="flex items-center gap-2">
                  <Checkbox
                    id="requiresSpecialPpeTreatmentApproval"
                    disabled={!canEditTechnicalTerms}
                    checked={requiresSpecialPpe}
                    onCheckedChange={(checked) => setRequiresSpecialPpe(checked === true)}
                  />
                  <Label htmlFor="requiresSpecialPpeTreatmentApproval" className="font-normal">
                    Requiere EPP especial
                  </Label>
                </div>
              </div>
              <div className="flex flex-col gap-1.5 sm:col-span-2">
                <Label htmlFor="restrictions">Restricciones</Label>
                <textarea
                  id="restrictions"
                  disabled={!canEditTechnicalTerms}
                  className={TEXTAREA_CLASS}
                  value={restrictions}
                  onChange={(event) => setRestrictions(event.target.value)}
                />
              </div>
              <div className="flex flex-col gap-1.5 sm:col-span-2">
                <Label htmlFor="technicalNotes">Notas Técnicas</Label>
                <textarea
                  id="technicalNotes"
                  disabled={!canEditTechnicalTerms}
                  className={TEXTAREA_CLASS}
                  value={technicalNotes}
                  onChange={(event) => setTechnicalNotes(event.target.value)}
                />
              </div>
              <div className="flex flex-col gap-1.5 sm:col-span-2">
                <Label htmlFor="detailedNotes">Descripción Detallada</Label>
                <textarea
                  id="detailedNotes"
                  disabled={!canEditTechnicalTerms}
                  className={TEXTAREA_CLASS}
                  value={detailedNotes}
                  onChange={(event) => setDetailedNotes(event.target.value)}
                />
              </div>
            </fieldset>

            {/* Términos comerciales del Gestor: `evaluateCommercial`. Para el
                Generador con Subgestor llegan los del Subgestor (research R6). */}
            <fieldset className="grid grid-cols-1 gap-4 border-t border-border pt-4 sm:grid-cols-2">
              <legend className="mb-2 text-sm font-semibold">
                {hasIntermediaryCommercial ? 'Términos comerciales del Gestor' : 'Términos comerciales'}
              </legend>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="unitPrice">Precio Unitario</Label>
                <Input
                  id="unitPrice"
                  type="number"
                  min={0}
                  disabled={!canEditCommercialTerms}
                  value={unitPrice}
                  onChange={(event) => setUnitPrice(event.target.value)}
                />
              </div>
              <div className="grid grid-cols-2 gap-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="currency">Moneda</Label>
                  <Input
                    id="currency"
                    disabled={!canEditCommercialTerms}
                    value={currency}
                    onChange={(event) => setCurrency(event.target.value)}
                  />
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="billingUnit">Unidad de Facturación</Label>
                  <Input
                    id="billingUnit"
                    disabled={!canEditCommercialTerms}
                    value={billingUnit}
                    onChange={(event) => setBillingUnit(event.target.value)}
                  />
                </div>
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="minimumQuantity">Cantidad Mínima</Label>
                <Input
                  id="minimumQuantity"
                  type="number"
                  min={0}
                  disabled={!canEditCommercialTerms}
                  value={minimumQuantity}
                  onChange={(event) => setMinimumQuantity(event.target.value)}
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="maximumQuantity">Cantidad Máxima</Label>
                <Input
                  id="maximumQuantity"
                  type="number"
                  min={0}
                  disabled={!canEditCommercialTerms}
                  value={maximumQuantity}
                  onChange={(event) => setMaximumQuantity(event.target.value)}
                />
              </div>
              <div className="grid grid-cols-2 gap-2">
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="validFrom">Vigente Desde</Label>
                  <Input
                    id="validFrom"
                    type="date"
                    disabled={!canEditCommercialTerms}
                    value={validFrom}
                    onChange={(event) => setValidFrom(event.target.value)}
                  />
                </div>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="validUntil">Vigente Hasta</Label>
                  <Input
                    id="validUntil"
                    type="date"
                    disabled={!canEditCommercialTerms}
                    value={validUntil}
                    onChange={(event) => setValidUntil(event.target.value)}
                  />
                </div>
              </div>
              <div className="flex flex-col gap-1.5 sm:col-span-2">
                <Label htmlFor="commercialNotes">Notas Comerciales</Label>
                <textarea
                  id="commercialNotes"
                  disabled={!canEditCommercialTerms}
                  className={TEXTAREA_CLASS}
                  value={commercialNotes}
                  onChange={(event) => setCommercialNotes(event.target.value)}
                />
              </div>
            </fieldset>

            {/* Términos comerciales del Subgestor frente al Generador:
                `evaluateIntermediaryCommercial`. Solo llegan al Subgestor y a EcoLink. */}
            {hasIntermediaryCommercial && (
              <fieldset className="grid grid-cols-1 gap-4 border-t border-border pt-4 sm:grid-cols-2">
                <legend className="mb-2 text-sm font-semibold">Términos comerciales del Subgestor</legend>
                <div className="flex flex-col gap-1.5">
                  <Label htmlFor="intermediaryUnitPrice">Precio Unitario del Subgestor</Label>
                  <Input
                    id="intermediaryUnitPrice"
                    type="number"
                    min={0}
                    disabled={!canEditIntermediaryTerms}
                    value={intermediaryUnitPrice}
                    onChange={(event) => setIntermediaryUnitPrice(event.target.value)}
                  />
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="intermediaryCurrency">Moneda del Subgestor</Label>
                    <Input
                      id="intermediaryCurrency"
                      disabled={!canEditIntermediaryTerms}
                      value={intermediaryCurrency}
                      onChange={(event) => setIntermediaryCurrency(event.target.value)}
                    />
                  </div>
                  <div className="flex flex-col gap-1.5">
                    <Label htmlFor="intermediaryBillingUnit">Unidad de Facturación del Subgestor</Label>
                    <Input
                      id="intermediaryBillingUnit"
                      disabled={!canEditIntermediaryTerms}
                      value={intermediaryBillingUnit}
                      onChange={(event) => setIntermediaryBillingUnit(event.target.value)}
                    />
                  </div>
                </div>
                <div className="flex flex-col gap-1.5 sm:col-span-2">
                  <Label htmlFor="intermediaryCommercialNotes">Notas Comerciales del Subgestor</Label>
                  <textarea
                    id="intermediaryCommercialNotes"
                    disabled={!canEditIntermediaryTerms}
                    className={TEXTAREA_CLASS}
                    value={intermediaryCommercialNotes}
                    onChange={(event) => setIntermediaryCommercialNotes(event.target.value)}
                  />
                </div>
              </fieldset>
            )}

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <InfoField label="Fecha de Creación">{formatDate(detail.created_at)}</InfoField>
              <InfoField label="Última Actualización">{formatDate(detail.updated_at)}</InfoField>
            </div>

            {saveError && (
              <p className="text-sm text-destructive" role="alert">
                {saveError}
              </p>
            )}
            {saveMessage && (
              <p className="text-sm text-muted-foreground" role="status">
                {saveMessage}
              </p>
            )}

            {canSaveTerms && (
              <div className="flex justify-end">
                <Button type="submit" disabled={isSaving}>
                  {isSaving ? 'Guardando…' : 'Guardar cambios'}
                </Button>
              </div>
            )}
          </form>
        </CardContent>
      </Card>
    </div>
  )
}
