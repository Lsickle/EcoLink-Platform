<?php

namespace App\Http\Resources;

use App\Models\WasteBulkImport;
use App\Models\WasteBulkImportItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 018 (contrato, recurso `WasteBulkImport`; FR-004, FR-006, FR-011,
 * research R7): una carga masiva de Residuos. Mismo criterio que
 * `GeneratorBulkImportResource` (spec 001):
 *
 * - solo el `uuid`, nunca el `id`;
 * - `errors` = `parse_errors` más los ítems ERROR, ordenados por fila (el
 *   formato de la carga síncrona);
 * - `items` (solo CREATED) es `null` mientras la carga no termine, y ni
 *   `items` ni `errors` van en el listado.
 *
 * @mixin WasteBulkImport
 */
class WasteBulkImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'status' => $this->status,
            'acting_organization' => $this->whenLoaded('actingOrganization', fn () => [
                'id' => $this->actingOrganization->id,
                'legal_name' => $this->actingOrganization->legal_name,
            ]),
            'original_filename' => $this->original_filename,
            'file_available' => $this->stored_path !== null,
            'total_rows' => $this->total_rows,
            'processed_rows' => $this->processed_rows,
            'created' => $this->created_count,
            'error_count' => $this->error_count,
            'failed_at_row' => $this->failed_at_row,
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'started_at' => $this->started_at?->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
            'errors' => $this->when(! $this->isIndex($request), fn () => $this->errorsByRow()),
            'items' => $this->when(
                ! $this->isIndex($request),
                fn () => $this->isFinal() && $this->relationLoaded('resultItems')
                    ? WasteBulkImportItemResource::collection($this->resultItems)->resolve($request)
                    : null,
            ),
        ];
    }

    private function isIndex(Request $request): bool
    {
        return $request->routeIs('admin.wastes.bulk-imports.index');
    }

    /**
     * @return list<array{row: int, message: string}>
     */
    private function errorsByRow(): array
    {
        $itemErrors = $this->relationLoaded('errorItems')
            ? $this->errorItems->map(fn (WasteBulkImportItem $item) => ['row' => $item->excel_row, 'message' => (string) $item->error_message])->all()
            : [];

        return collect($this->parse_errors ?? [])
            ->map(fn (array $error) => ['row' => (int) $error['row'], 'message' => (string) $error['message']])
            ->concat($itemErrors)
            ->sortBy('row')
            ->values()
            ->all();
    }
}
