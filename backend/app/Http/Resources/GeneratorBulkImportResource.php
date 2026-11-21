<?php

namespace App\Http\Resources;

use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 001 (contrato, recurso `GeneratorBulkImport`; FR-004, FR-006, FR-009,
 * FR-012, research R7): una carga masiva de Generadores.
 *
 * - Solo el `uuid`, nunca el `id` (R7).
 * - `errors` = `parse_errors` más los ítems ERROR, ordenados por fila (el
 *   formato de la carga síncrona).
 * - `items` es `null` mientras la carga no termine (el avance se lee de los
 *   contadores) y no se incluye en el listado.
 * - Sin contraseñas (FR-012, SC-003).
 *
 * @mixin GeneratorBulkImport
 */
class GeneratorBulkImportResource extends JsonResource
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
            'link_as' => $this->link_as,
            'original_filename' => $this->original_filename,
            'file_available' => $this->stored_path !== null,
            'total_rows' => $this->total_rows,
            'processed_rows' => $this->processed_rows,
            'created' => $this->created_count,
            'linked_existing' => $this->linked_existing_count,
            'error_count' => $this->error_count,
            'failed_at_row' => $this->failed_at_row,
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'started_at' => $this->started_at?->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
            // El listado no trae errores ni ítems (con 20 cargas de 1000 filas
            // sería pesado); usa `error_count`. El detalle trae ambos.
            'errors' => $this->when(! $this->isIndex($request), fn () => $this->errorsByRow()),
            'items' => $this->when(
                ! $this->isIndex($request),
                fn () => $this->isFinal() && $this->relationLoaded('resultItems')
                    ? GeneratorBulkImportItemResource::collection($this->resultItems->each(fn (GeneratorBulkImportItem $item) => $item->setRelation('bulkImport', $this->resource)))->resolve($request)
                    : null,
            ),
        ];
    }

    private function isIndex(Request $request): bool
    {
        return $request->routeIs('admin.generators.bulk-imports.index');
    }

    /**
     * @return list<array{row: int, message: string}>
     */
    private function errorsByRow(): array
    {
        $itemErrors = $this->relationLoaded('errorItems')
            ? $this->errorItems->map(fn (GeneratorBulkImportItem $item) => ['row' => $item->first_row, 'message' => (string) $item->error_message])->all()
            : [];

        return collect($this->parse_errors ?? [])
            ->map(fn (array $error) => ['row' => (int) $error['row'], 'message' => (string) $error['message']])
            ->concat($itemErrors)
            ->sortBy('row')
            ->values()
            ->all();
    }
}
