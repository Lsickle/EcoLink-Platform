<?php

namespace App\Http\Resources;

use App\Models\MeasurementUnit;
use App\Models\TreatmentExecutionStatus;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WasteTreatmentOutput;
use App\Models\WorkflowLog;
use App\Policies\WasteTreatmentExecutionPolicy;
use App\Services\Certificates\CertificateDraftBuilder;
use App\Services\Treatments\TreatmentBalance;
use App\Services\Treatments\TreatmentPendingQuery;
use App\Services\Treatments\TreatmentWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Spec 025 (T010; contracts §4, acuerdos con la web): detalle de un
 * tratamiento para el gestor dueño.
 *
 *   - `status` `{code, name}`; `treatment` con `method` (el del catálogo,
 *     para precargar) y `requires_evidence`; `responsible {name}`.
 *   - `inputs[]`: residuo distribuido con generador, solicitud, residuo,
 *     `received_at`, `distributed_kg`, `balance_kg` = saldo disponible para
 *     ESTE tratamiento (descontado lo comprometido por otros) y `quantity_kg`.
 *   - `outputs[]` con `measurement_unit_id`; `evidences[]`; `history[]`
 *     `{to_status, to_status_name, at, user {name}, comment}` del motor.
 *   - `measurement_units` (OPERACIONES y TECNICO_AMBIENTAL no tienen
 *     `measurement_units.read`).
 *   - `permissions` `{manage, finalize, cancel}` del actor.
 *
 * @property WasteTreatmentExecution $resource
 */
class TreatmentExecutionResource extends JsonResource
{
    public const RELATIONS = [
        'status', 'branch:id,name', 'treatment', 'responsible:id,username,person_id', 'responsible.person:id,full_name',
        'inputs', 'outputs.measurementUnit', 'evidences',
    ];

    public static function loadFor(WasteTreatmentExecution $execution): WasteTreatmentExecution
    {
        return $execution->load(self::RELATIONS);
    }

    public function toArray(Request $request): array
    {
        $execution = $this->resource;
        $actor = $request->user();
        $lineIds = $execution->inputs->pluck('weight_distribution_line_id')->map(fn ($id) => (int) $id)->all();
        $lines = TreatmentPendingQuery::contextForPresentation($lineIds);
        $balances = TreatmentBalance::forLines($lineIds, excludeExecutionId: $execution->isEditable() ? $execution->id : null);
        $statuses = TreatmentExecutionStatus::query()->pluck('name', 'code');

        return [
            'uuid' => $execution->uuid,
            'code' => $execution->code,
            'status' => ['code' => $execution->status?->code, 'name' => $execution->status?->name],
            'branch' => ['id' => $execution->branch_id, 'name' => $execution->branch?->name],
            'treatment' => [
                'id' => $execution->treatment_id,
                'name' => $execution->treatment?->name,
                'method' => $execution->treatment === null ? null : CertificateDraftBuilder::disposalMethodFor($execution->treatment),
                'requires_evidence' => (bool) $execution->treatment?->requires_evidence,
            ],
            'requires_evidence' => (bool) $execution->treatment?->requires_evidence,
            'started_on' => $execution->started_on?->toDateString(),
            'finished_on' => $execution->finished_on?->toDateString(),
            'method_applied' => $execution->method_applied,
            'observations' => $execution->observations,
            'responsible' => ['name' => self::userName($execution->responsible)],
            'cancellation_reason' => $execution->cancellation_reason,
            'finalized_at' => $execution->finalized_at?->toIso8601ZuluString(),
            'cancelled_at' => $execution->cancelled_at?->toIso8601ZuluString(),
            'version' => $execution->version,
            'total_kg' => $execution->inputs->reduce(fn (string $carry, WasteTreatmentExecutionInput $input) => bcadd($carry, (string) $input->quantity_kg, 3), '0.000'),
            'inputs' => $execution->inputs->sortBy('id')->values()->map(function (WasteTreatmentExecutionInput $input) use ($lines, $balances) {
                $lineId = (int) $input->weight_distribution_line_id;

                return [
                    'line_id' => $lineId,
                    ...self::lineFields($lines[$lineId] ?? null),
                    'distributed_kg' => $balances[$lineId]['distributed_kg'] ?? null,
                    'balance_kg' => $balances[$lineId]['available_kg'] ?? null,
                    'quantity_kg' => TreatmentBalance::kg($input->quantity_kg),
                ];
            })->all(),
            'outputs' => $execution->outputs->sortBy('id')->values()->map(fn (WasteTreatmentOutput $output) => [
                'id' => $output->id,
                'kind' => $output->kind,
                'description' => $output->description,
                'quantity' => TreatmentBalance::kg($output->quantity),
                'measurement_unit_id' => $output->measurement_unit_id,
                'measurement_unit' => $output->measurementUnit === null ? null : self::unit($output->measurementUnit),
                'destination' => $output->destination,
            ])->all(),
            'evidences' => $execution->evidences->sortBy('id')->values()->map(fn ($file) => [
                'uuid' => $file->uuid,
                'name' => $file->original_filename,
                'size' => (int) $file->file_size_bytes,
                'mime_type' => $file->mime_type,
                'uploaded_at' => Carbon::parse($file->pivot->created_at ?? $file->uploaded_at)->toIso8601ZuluString(),
            ])->all(),
            'history' => self::history($execution, $statuses->all()),
            'measurement_units' => MeasurementUnit::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name'])->map(fn (MeasurementUnit $unit) => self::unit($unit))->all(),
            'permissions' => self::permissions($execution, $actor),
        ];
    }

    /**
     * Campos comunes de una línea (pendientes y entradas).
     *
     * @return array<string, mixed>
     */
    public static function lineFields(?object $line): array
    {
        return [
            'generator' => $line === null ? null : ['id' => (int) $line->generator_id, 'name' => $line->generator_name],
            'service_request' => $line === null ? null : ['id' => (int) $line->service_request_id, 'uuid' => $line->service_request_uuid, 'code' => $line->service_request_code],
            'waste' => $line === null ? null : ['id' => (int) $line->waste_id, 'name' => $line->waste_name, 'code' => $line->waste_code],
            'received_at' => $line?->weighed_at === null ? null : Carbon::parse($line->weighed_at)->toIso8601ZuluString(),
        ];
    }

    /** @return array{id: int, name: string, symbol: string} */
    private static function unit(MeasurementUnit $unit): array
    {
        return ['id' => $unit->id, 'name' => $unit->name, 'symbol' => $unit->code];
    }

    private static function userName(?User $user): ?string
    {
        return $user === null ? null : ($user->person?->full_name ?? $user->username);
    }

    /**
     * @param  array<string, string>  $statuses
     * @return list<array<string, mixed>>
     */
    private static function history(WasteTreatmentExecution $execution, array $statuses): array
    {
        return WorkflowLog::query()
            ->where('process_type', TreatmentWorkflowService::PROCESS_TYPE)
            ->where('process_id', $execution->id)
            ->with(['user:id,username,person_id', 'user.person:id,full_name'])
            ->orderBy('occurred_at')->orderBy('id')
            ->get()
            ->map(fn (WorkflowLog $log) => [
                'to_status' => $log->new_status,
                'to_status_name' => $statuses[$log->new_status] ?? $log->new_status,
                'at' => $log->occurred_at?->toIso8601ZuluString(),
                'user' => $log->user === null ? null : ['name' => self::userName($log->user)],
                'comment' => $log->metadata['comment'] ?? null,
            ])
            ->all();
    }

    /** @return array{manage: bool, finalize: bool, cancel: bool} */
    private static function permissions(WasteTreatmentExecution $execution, ?User $actor): array
    {
        $manage = $actor !== null && $execution->isEditable()
            && WasteTreatmentExecutionPolicy::isOwner($actor, $execution->organization_id)
            && $actor->hasPermission(WasteTreatmentExecutionPolicy::MANAGE_PERMISSION);
        $from = $execution->status?->code ?? TreatmentExecutionStatus::PENDING;

        return [
            'manage' => $manage,
            'finalize' => $manage && $from === TreatmentExecutionStatus::IN_PROGRESS
                && TreatmentWorkflowService::actorMayTransition($actor, $from, TreatmentExecutionStatus::FINALIZED),
            'cancel' => $manage && TreatmentWorkflowService::actorMayTransition($actor, $from, TreatmentExecutionStatus::CANCELLED),
        ];
    }
}
