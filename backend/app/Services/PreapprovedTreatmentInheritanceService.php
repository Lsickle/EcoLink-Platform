<?php

namespace App\Services;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Notifications\WasteIntermediaryTechnicalPendingNotification;
use Illuminate\Support\Facades\DB;

/**
 * Herencia del tratamiento de un residuo preaprobado (spec 004, research D3).
 *
 * Extraído del cuerpo de `WasteTreatmentApprovalController::usePreapprovedMatch()`
 * (Fase 3, commit 014a1b8, 2026-08-18; confirmado de nuevo por el usuario el
 * 2026-11-04): la evaluación nueva del residuo HEREDA la aprobación técnica
 * del Gestor -- `technical_status=APPROVED` con `technical_approved_by/_at`
 * del ORIGEN, no del actor --, el eje comercial queda en borrador y el
 * residuo se marca `is_preapproved` + `preapproved_by_organization_id`.
 * Spec 008 (T013): pasa a APROBADO -- se retiró el paso final que antes lo
 * dejaba en CLASIFICADO (FR-011 de la spec 004).
 *
 * Lo invocan:
 * - `WasteController::submit()`, dentro de su transacción y DESPUÉS de todas
 *   las validaciones de la declaración, cuando el residuo tiene origen
 *   (FR-011, FR-017b). Cierra el defecto 2 de research.md: antes la herencia
 *   ocurría en Borrador y se saltaba esas validaciones.
 * - `usePreapprovedMatch()`, solo con el residuo ya fuera de Borrador (caso
 *   del detalle, DEC/REV), igual que antes.
 */
class PreapprovedTreatmentInheritanceService
{
    use LogsSecurityEvents;

    /** FR-001/FR-004: el origen ya no es visible para el Generador dueño. */
    public const REASON_NOT_VISIBLE = 'NOT_VISIBLE';

    /** FR-017b: en SUGGESTION, el residuo ya no comparte corriente Y/A ni código UN con el preaprobado. */
    public const REASON_NO_CLASSIFICATION_MATCH = 'NO_CLASSIFICATION_MATCH';

    /** FR-012: ya hay una evaluación activa del mismo tratamiento de sede. */
    public const REASON_DUPLICATE_APPROVAL = 'DUPLICATE_APPROVAL';

    /**
     * Hallazgo M1 (especialista-seguridad, 2026-11-04): en TEMPLATE, la
     * clasificación del residuo ya no es idéntica a la del preaprobado
     * ACTUAL (el Gestor la cambió después de que se eligiera).
     */
    public const REASON_SOURCE_CHANGED = 'SOURCE_CHANGED';

    /** Avisos para el usuario (`preapproved_warning` de `submit`, FR-013). */
    public const WARNINGS = [
        self::REASON_NOT_VISIBLE => 'El tratamiento preaprobado ya no está disponible. El residuo se declaró sin la solicitud automática.',
        self::REASON_NO_CLASSIFICATION_MATCH => 'El residuo ya no comparte corrientes Y/A ni códigos UN con el preaprobado. Se declaró sin heredar su tratamiento.',
        self::REASON_DUPLICATE_APPROVAL => 'El residuo ya tiene una solicitud de evaluación para ese tratamiento preaprobado. No se creó otra.',
        self::REASON_SOURCE_CHANGED => 'El residuo preaprobado cambió después de elegirlo. El residuo se declaró sin heredar su tratamiento; vuelve a elegirlo si quieres la clasificación actualizada.',
    ];

    public function __construct(
        private PreapprovedVisibilityService $visibility,
        private WasteEvaluationStatusService $evaluationStatus,
    ) {}

    /**
     * Motivo por el que `$waste` NO puede heredar de `$source` (una de las
     * constantes `REASON_*`), o `null` si puede. La coincidencia por
     * corriente/UN solo se exige en modo `SUGGESTION`. En `TEMPLATE` se
     * exige que la clasificación siga siendo IDÉNTICA a la del preaprobado
     * actual (hallazgo M1): la aprobación técnica que se hereda es sobre esa
     * clasificación.
     */
    public function canInherit(Waste $waste, WasteTreatmentApproval $source, ?string $mode = null): ?string
    {
        $mode ??= $waste->preapproved_source_mode;

        if ($source->waste_id === $waste->id || ! $this->visibility->isApprovalVisibleForWaste($waste, $source)) {
            return self::REASON_NOT_VISIBLE;
        }

        if ($mode === Waste::PREAPPROVED_SOURCE_TEMPLATE) {
            if (! $this->hasSameClassification($waste, $source->waste)) {
                return self::REASON_SOURCE_CHANGED;
            }
        } elseif (! $this->sharesClassification($waste, $source->waste)) {
            return self::REASON_NO_CLASSIFICATION_MATCH;
        }

        if ($this->evaluationStatus->hasActiveApprovalFor($waste->id, $source->branch_treatment_id)) {
            return self::REASON_DUPLICATE_APPROVAL;
        }

        return null;
    }

    /** ≥1 corriente Y/A o código UN en común (mismo criterio que `preapprovedMatches()`). */
    public function sharesClassification(Waste $waste, Waste $preapprovedWaste): bool
    {
        return $preapprovedWaste->wasteStreams()->whereIn('waste_streams.id', $waste->wasteStreams()->pluck('waste_streams.id'))->exists()
            || $preapprovedWaste->unCodes()->whereIn('un_codes.id', $waste->unCodes()->pluck('un_codes.id'))->exists();
    }

    /** Mismos conjuntos de corrientes Y/A, códigos UN y características de peligrosidad (hallazgo M1). */
    public function hasSameClassification(Waste $waste, Waste $preapprovedWaste): bool
    {
        $ids = fn (Waste $subject) => [
            $subject->wasteStreams()->pluck('waste_streams.id')->sort()->values()->all(),
            $subject->unCodes()->pluck('un_codes.id')->sort()->values()->all(),
            $subject->hazardCharacteristics()->pluck('hazard_characteristics.id')->sort()->values()->all(),
        ];

        return $ids($waste) === $ids($preapprovedWaste);
    }

    /**
     * Crea la evaluación heredada y deja el residuo APROBADO (spec 008). No revalida:
     * quien llama debe haber pasado `canInherit()` (o sus equivalentes).
     */
    public function inherit(
        Waste $waste,
        WasteTreatmentApproval $source,
        User $actor,
        string $eventType = 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_INHERITED',
    ): WasteTreatmentApproval {
        // Decisión del usuario 2026-11-06 (spec 008, A3): si el Generador
        // alcanza al Gestor del preaprobado SOLO a través de un Subgestor, la
        // herencia forma una CADENA: la técnica del Subgestor nace PENDING (el
        // residuo queda Clasificado) y su comercial DRAFT (hook del modelo).
        $intermediaryId = $this->visibility->intermediarySubgestorIdFor($waste->organization_id, $source->organization_id);

        $approval = WasteTreatmentApproval::query()->create([
            'organization_id' => $source->organization_id,
            'waste_id' => $waste->id,
            'branch_treatment_id' => $source->branch_treatment_id,
            'forwarded_by_organization_id' => $intermediaryId,
            'unit_price' => $source->unit_price,
            'currency' => $source->currency,
            'billing_unit' => $source->billing_unit,
            'minimum_quantity' => $source->minimum_quantity,
            'maximum_quantity' => $source->maximum_quantity,
            'requires_lab_analysis' => $source->requires_lab_analysis,
            'requires_sds' => $source->requires_sds,
            'requires_special_transport' => $source->requires_special_transport,
            'requires_special_ppe' => $source->requires_special_ppe,
            'restrictions' => $source->restrictions,
            'technical_notes' => $source->technical_notes,
            'is_active' => true,
            'metadata' => ['preapproved_match_source_id' => $source->id],
        ]);

        // `technical_status` es un atributo virtual fuera del $fillable: va
        // aparte, en un forceFill(). La decisión técnica es del GESTOR que
        // aprobó el preaprobado, no del actor que declara.
        $approval->forceFill([
            'technical_status' => 'APPROVED',
            'technical_approved_at' => $source->technical_approved_at,
            'technical_approved_by' => $source->technical_approved_by,
        ])->save();

        $waste->forceFill([
            'is_preapproved' => true,
            'preapproved_by_organization_id' => $source->organization_id,
        ])->save();

        // Spec 008 (T013, edge case de herencia): misma regla que cualquier
        // cambio técnico. La herencia crea siempre una evaluación DIRECTA (sin
        // intermediario) con la técnica aprobada, así que deja el residuo
        // APROBADO. No toca BR/SUS/APR.
        $approval->setRelation('waste', $waste);
        $this->evaluationStatus->syncAfterTechnicalChange(request(), $actor, $approval);

        // A3: en una cadena, el Subgestor recibe el mismo aviso que cuando el
        // Gestor aprueba lo técnico (R8), después de confirmar la transacción.
        if ($intermediaryId !== null) {
            DB::afterCommit(fn () => OrganizationNotifier::notify(
                $intermediaryId,
                'treatment_approvals.evaluate',
                new WasteIntermediaryTechnicalPendingNotification(
                    $waste,
                    $approval->organization()->value('legal_name') ?? 'El Gestor',
                    $approval->branchTreatment?->treatment?->name,
                    $approval,
                ),
            ));
        }

        $this->logSecurityEvent(
            request(), $eventType, 'SUCCESS',
            "Tratamiento preaprobado heredado por el residuo '{$waste->name}' (fuente: evaluación '{$source->id}').", $actor,
            [
                'waste_treatment_approval_id' => $approval->id,
                'source_waste_treatment_approval_id' => $source->id,
                'source_waste_id' => $source->waste_id,
                'waste_id' => $waste->id,
                'organization_id' => $source->organization_id,
                // Hallazgo B5: organización dueña del residuo (la de arriba es la del Gestor).
                'waste_organization_id' => $waste->organization_id,
                'mode' => $waste->preapproved_source_mode,
            ],
        );

        return $approval;
    }
}
