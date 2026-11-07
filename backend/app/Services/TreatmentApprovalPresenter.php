<?php

namespace App\Services;

use App\Models\RespelStatus;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Spec 008 (FR-012..FR-014, research R6/R7, contracts/api.md): qué recibe
 * cada organización de una evaluación de tratamiento y del resumen de
 * evaluación de un residuo.
 *
 * - Generador (dueño del residuo): un solo estado técnico, la comercial de su
 *   contraparte y nada del Gestor de una cadena
 *   (`CommercialCounterpartyService::maskApprovalForGenerator()`).
 * - Subgestor (intermediario): las dos técnicas, las dos comerciales y sus
 *   capacidades (`can_*`), además de `pending_technical`.
 * - Gestor: su técnica y su comercial, sin los campos `intermediary_*`.
 * - EcoLink: todo.
 *
 * Solo proyecta la respuesta; la base no cambia.
 */
class TreatmentApprovalPresenter
{
    public const PERSPECTIVE_STAFF = 'STAFF';

    public const PERSPECTIVE_GESTOR = 'GESTOR';

    public const PERSPECTIVE_INTERMEDIARY = 'INTERMEDIARY';

    public const PERSPECTIVE_GENERATOR = 'GENERATOR';

    private const TERMINAL_COMMERCIAL_STATUSES = ['APPROVED', 'REJECTED', 'CANCELLED'];

    private const FROZEN_WASTE_STATUSES = [Waste::STATUS_DRAFT, Waste::STATUS_SUSPENDED];

    /** Campos `intermediary_*` que el Gestor y el Generador no reciben (contracts/api.md). */
    public const INTERMEDIARY_FIELDS = [
        'intermediary_technical_status_id', 'intermediary_technical_status',
        'intermediary_technical_approved_at', 'intermediary_technical_approved_by', 'intermediary_technical_notes',
        'intermediary_commercial_status_id', 'intermediary_commercial_status',
        'intermediary_commercial_approved_at', 'intermediary_commercial_approved_by',
        'intermediary_unit_price', 'intermediary_currency', 'intermediary_billing_unit', 'intermediary_commercial_notes',
        'intermediaryTechnicalApprovedBy', 'intermediaryCommercialApprovedBy',
    ];

    /** Columnas que necesita `wasteEvaluationSummary()` al precargar. */
    public const SUMMARY_COLUMNS = [
        'id', 'waste_id', 'organization_id', 'is_active', 'technical_status_id', 'commercial_status_id',
        'intermediary_technical_status_id', 'intermediary_commercial_status_id',
        'forwarded_by_organization_id', 'delegated_by_organization_id',
    ];

    /** @var array<int, string>|null id => código de `respel_statuses`, una consulta por instancia */
    private ?array $statusCodes = null;

    public function perspectiveFor(WasteTreatmentApproval $approval, User $actor): string
    {
        if ($actor->isPlatformStaff()) {
            return self::PERSPECTIVE_STAFF;
        }

        $organizationId = $actor->tenant_organization_id;

        if ($organizationId !== null && $approval->organization_id === $organizationId) {
            return self::PERSPECTIVE_GESTOR;
        }

        if ($organizationId !== null && $approval->intermediaryOrganizationId() === $organizationId) {
            return self::PERSPECTIVE_INTERMEDIARY;
        }

        // El dueño del residuo, o cualquier otro lado de solo lectura: la
        // proyección más restrictiva.
        return self::PERSPECTIVE_GENERATOR;
    }

    /**
     * Decisión del usuario 2026-11-06: perspectiva expuesta en el índice de
     * evaluaciones (`viewer_perspective`) para que el frontend sepa qué
     * columnas mostrar: STAFF | GESTOR | INTERMEDIARY | OWNER.
     */
    public function viewerPerspective(WasteTreatmentApproval $approval, User $actor): string
    {
        $perspective = $this->perspectiveFor($approval, $actor);

        return $perspective === self::PERSPECTIVE_GENERATOR ? 'OWNER' : $perspective;
    }

    /**
     * Agrega `can_*` y `pending_technical`, u oculta lo que no le toca al actor.
     */
    public function present(WasteTreatmentApproval $approval, User $actor): void
    {
        $perspective = $this->perspectiveFor($approval, $actor);

        if ($perspective === self::PERSPECTIVE_GENERATOR) {
            (new CommercialCounterpartyService)->maskApprovalForGenerator($approval);

            return;
        }

        $approval->setAttribute('pending_technical', $this->pendingTechnical($approval));

        foreach ($this->capabilities($approval, $actor) as $key => $value) {
            $approval->setAttribute($key, $value);
        }

        // T031 (A1): los campos del Subgestor están ocultos por defecto en el
        // modelo; solo el Subgestor y EcoLink los ven.
        if ($perspective !== self::PERSPECTIVE_GESTOR) {
            $approval->makeVisible(self::INTERMEDIARY_FIELDS);
        }
    }

    /**
     * Solo la visibilidad de campos, sin `can_*` (p. ej. los ítems de una
     * solicitud de servicio): máscara para el Generador y campos
     * `intermediary_*` solo para el Subgestor y EcoLink (T031 A1).
     */
    public function presentFields(WasteTreatmentApproval $approval, User $actor): void
    {
        $perspective = $this->perspectiveFor($approval, $actor);

        if ($perspective === self::PERSPECTIVE_GENERATOR) {
            (new CommercialCounterpartyService)->maskApprovalForGenerator($approval);
        } elseif ($perspective !== self::PERSPECTIVE_GESTOR) {
            $approval->makeVisible(self::INTERMEDIARY_FIELDS);
        }
    }

    /**
     * Spec 008 (T018/T025, pedido del hilo principal): cada `can_*` refleja
     * TODO lo que el backend exige para la acción y para editar los términos
     * del grupo -- política (permiso + organización) y estado.
     *
     * Nota: `cancel` (del Gestor o del Subgestor) también se admite desde
     * APPROVED/REJECTED; `can_evaluate_*commercial` es falso en esos estados
     * porque los términos y el resto de acciones ya no se pueden ejecutar.
     *
     * @return array{can_evaluate_technical: bool, can_evaluate_intermediary_technical: bool, can_evaluate_commercial: bool, can_evaluate_intermediary_commercial: bool}
     */
    public function capabilities(WasteTreatmentApproval $approval, User $actor): array
    {
        $gate = Gate::forUser($actor);
        $wasteOpen = ! in_array($approval->waste?->status, self::FROZEN_WASTE_STATUSES, true);

        // Decisión 2026-11-06 (T031 B2): sin vínculo activo, la cadena se
        // congela para el Gestor y el Subgestor; EcoLink queda exento.
        $links = new CommercialCounterpartyService;
        $gestorLinked = $actor->isPlatformStaff() || $links->chainLinksActive($approval, CommercialCounterpartyService::SIDE_GESTOR);
        $intermediaryLinked = $actor->isPlatformStaff() || $links->chainLinksActive($approval, CommercialCounterpartyService::SIDE_INTERMEDIARY);

        return [
            // T031 (M2): un residuo en BR/SUS no admite acciones de nadie.
            'can_evaluate_technical' => $wasteOpen && $gestorLinked
                && $approval->technical_status === 'PENDING'
                && $gate->allows('evaluateTechnical', $approval),
            'can_evaluate_intermediary_technical' => $wasteOpen && $intermediaryLinked
                && $gate->allows('evaluateIntermediaryTechnical', $approval),
            'can_evaluate_commercial' => $wasteOpen && $gestorLinked
                && ! in_array($approval->commercial_status, self::TERMINAL_COMMERCIAL_STATUSES, true)
                && $gate->allows('evaluateCommercial', $approval),
            'can_evaluate_intermediary_commercial' => $wasteOpen && $intermediaryLinked
                && $approval->hasIntermediary()
                && ! in_array($approval->intermediary_commercial_status, self::TERMINAL_COMMERCIAL_STATUSES, true)
                && $gate->allows('evaluateIntermediaryCommercial', $approval),
        ];
    }

    /**
     * Spec 008 (FR-014): qué aprobación técnica falta -- `GESTOR` y/o
     * `INTERMEDIARY`. Vacía si ya se resolvieron o alguna se rechazó.
     *
     * @return list<string>
     */
    public function pendingTechnical(WasteTreatmentApproval $approval): array
    {
        if ($approval->isTechnicallyRejected()) {
            return [];
        }

        $pending = [];

        if ($approval->technical_status === 'PENDING') {
            $pending[] = 'GESTOR';
        }

        if ($approval->intermediary_technical_status === 'PENDING') {
            $pending[] = 'INTERMEDIARY';
        }

        return $pending;
    }

    /**
     * Spec 008 (R6): el estado técnico que ve el Generador, combinado.
     *
     * @return array{technical_status: string|null, technical_stage: string|null}
     */
    public function combinedTechnical(?string $gestorTechnical, ?string $intermediaryTechnical): array
    {
        if ($gestorTechnical === 'REJECTED' || $intermediaryTechnical === 'REJECTED') {
            return ['technical_status' => 'REJECTED', 'technical_stage' => null];
        }

        if ($intermediaryTechnical === null) {
            return ['technical_status' => $gestorTechnical, 'technical_stage' => null];
        }

        if ($gestorTechnical === 'APPROVED') {
            return $intermediaryTechnical === 'APPROVED'
                ? ['technical_status' => 'APPROVED', 'technical_stage' => null]
                : ['technical_status' => 'PENDING', 'technical_stage' => 'INTERMEDIARY'];
        }

        return ['technical_status' => 'PENDING', 'technical_stage' => null];
    }

    /**
     * Spec 008 (R7, T028): `evaluation_summary` del residuo, tomado de la
     * evaluación VIGENTE más avanzada (técnicamente completa, luego técnica
     * del Gestor aprobada, luego pendiente, luego rechazada) y calculado para
     * el actor:
     * - dueño del residuo y EcoLink: técnica combinada y comercial de la
     *   contraparte (R6);
     * - un Gestor o Subgestor que ve el residuo: solo sus evaluaciones, con su
     *   técnica y su comercial.
     *
     * Usa `$waste->treatmentApprovals` ya cargada (sin consultas por fila;
     * los códigos de estado se resuelven con un solo mapa por instancia).
     *
     * @return array{technical_status: string|null, technical_stage: string|null, commercial_status: string|null}|null
     */
    public function wasteEvaluationSummary(Waste $waste, User $actor): ?array
    {
        $isOwnerView = $actor->isPlatformStaff() || $waste->organization_id === $actor->tenant_organization_id;

        $candidates = $waste->treatmentApprovals
            ->filter(fn (WasteTreatmentApproval $approval) => $approval->is_active)
            ->filter(fn (WasteTreatmentApproval $approval) => $isOwnerView
                || $approval->organization_id === $actor->tenant_organization_id
                || $approval->intermediaryOrganizationId() === $actor->tenant_organization_id);

        $best = $candidates
            ->sortByDesc(fn (WasteTreatmentApproval $approval) => [$this->rank($approval), $approval->id])
            ->first();

        if ($best === null) {
            return null;
        }

        $gestorTechnical = $this->shortCode($best->technical_status_id);
        $intermediaryTechnical = $this->shortCode($best->intermediary_technical_status_id);

        if (! $isOwnerView && $best->organization_id === $actor->tenant_organization_id) {
            return [
                'technical_status' => $gestorTechnical,
                'technical_stage' => null,
                'commercial_status' => $this->shortCode($best->commercial_status_id),
            ];
        }

        return [
            ...$this->combinedTechnical($gestorTechnical, $intermediaryTechnical),
            'commercial_status' => $this->shortCode($best->hasIntermediary() ? $best->intermediary_commercial_status_id : $best->commercial_status_id),
        ];
    }

    private function rank(WasteTreatmentApproval $approval): int
    {
        $gestorTechnical = $this->shortCode($approval->technical_status_id);
        $intermediaryTechnical = $this->shortCode($approval->intermediary_technical_status_id);

        return match (true) {
            $gestorTechnical === 'REJECTED' || $intermediaryTechnical === 'REJECTED' => 0,
            $gestorTechnical === 'APPROVED' && in_array($intermediaryTechnical, [null, 'APPROVED'], true) => 3,
            $gestorTechnical === 'APPROVED' => 2,
            default => 1,
        };
    }

    private function shortCode(?int $statusId): ?string
    {
        if ($statusId === null) {
            return null;
        }

        $this->statusCodes ??= RespelStatus::query()->pluck('code', 'id')->all();
        $code = $this->statusCodes[$statusId] ?? null;

        return $code === null ? null : Str::after(Str::after($code, 'TECH_'), 'COM_');
    }
}
