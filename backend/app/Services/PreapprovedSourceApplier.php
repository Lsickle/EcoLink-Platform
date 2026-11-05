<?php

namespace App\Services;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\File;
use App\Models\GenerationFrequency;
use App\Models\MeasurementUnit;
use App\Models\PhysicalState;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteTreatmentApproval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Aplica (o quita) un residuo preaprobado como origen de un Borrador del
 * Generador -- tarjeta "Residuo Preaprobado" (spec 004, US2/US3, research
 * D4/D6). La copia se hace en el SERVIDOR para que la clasificación sea
 * exactamente la del preaprobado (SC-004) y el cliente no pueda alterarla.
 *
 * No revalida visibilidad ni estado: eso lo hace
 * `WastePreapprovedSourceController` antes de llamar (404 indistinguible,
 * FR-005; solo en Borrador, D4). La herencia del tratamiento NO ocurre aquí:
 * ocurre al declarar (`WasteController::submit()`, research D3).
 */
class PreapprovedSourceApplier
{
    use LogsSecurityEvents;

    /**
     * Copia nombre, descripción, categoría, estado físico, unidad, frecuencia
     * (FR-007), la clasificación completa -- corrientes Y/A, códigos UN y
     * características de peligrosidad -- y la SDS (FR-010b); recalcula
     * `waste_danger` y fija el origen en modo TEMPLATE (FR-008). Reaplicar
     * reemplaza todo lo heredado (FR-015).
     */
    public function apply(Waste $waste, WasteTreatmentApproval $source, User $actor): Waste
    {
        $preapproved = $source->waste;

        DB::transaction(function () use ($waste, $source, $preapproved, $actor) {
            $waste->forceFill([
                'name' => $preapproved->name,
                'description' => $preapproved->description,
                // Edge case de la spec: un catálogo inactivo queda vacío y el
                // usuario lo completa, igual que en un residuo nuevo.
                'waste_category_id' => $this->activeCatalogId(WasteCategory::class, $preapproved->waste_category_id),
                'physical_state_id' => $this->activeCatalogId(PhysicalState::class, $preapproved->physical_state_id),
                'generation_frequency_id' => $this->activeCatalogId(GenerationFrequency::class, $preapproved->generation_frequency_id),
                // `measurement_unit_id` es NOT NULL: si la del preaprobado
                // está inactiva, se conserva la que ya tenía el Borrador.
                'measurement_unit_id' => $this->activeCatalogId(MeasurementUnit::class, $preapproved->measurement_unit_id) ?? $waste->measurement_unit_id,
                'preapproved_source_approval_id' => $source->id,
                'preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE,
                'updated_by' => $actor->id,
            ])->save();

            $this->copyClassification($waste, $preapproved, $actor);
            $this->copySds($waste, $preapproved, $actor);

            $this->logSecurityEvent(
                request(), 'WASTE_PREAPPROVED_SOURCE_SET', 'SUCCESS',
                "Residuo '{$waste->name}' armado desde el residuo preaprobado '{$preapproved->name}' (evaluación '{$source->id}').", $actor,
                [
                    'waste_id' => $waste->id,
                    'organization_id' => $waste->organization_id,
                    'mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE,
                    'source_approval_id' => $source->id,
                    'source_waste_id' => $preapproved->id,
                ],
            );
        });

        return $waste;
    }

    /**
     * Quita el origen (FR-015, cambiar a "Residuo Nuevo"): limpia las dos
     * columnas. Los datos, la clasificación y la SDS heredados quedan como
     * están y la clasificación vuelve a ser editable, con una excepción
     * (/code-review de la spec 004, punto 1): la copia TEMPLATE es idéntica
     * (SC-004) aunque incluya corrientes o códigos UN PRIVADOS del tenant
     * Gestor. El residuo del Generador no podría volver a guardarlos -- los
     * sync los rechazan como "no accesibles" -- y el Borrador quedaría
     * atascado, así que esas filas se retiran aquí y se informan.
     *
     * @return array{waste_stream_ids: list<int>, un_code_ids: list<int>}
     */
    public function clear(Waste $waste, User $actor): array
    {
        $sourceApprovalId = $waste->preapproved_source_approval_id;
        $mode = $waste->preapproved_source_mode;
        $removed = ['waste_stream_ids' => [], 'un_code_ids' => []];

        if ($sourceApprovalId === null) {
            return $removed;
        }

        DB::transaction(function () use ($waste, $actor, &$removed) {
            $waste->forceFill([
                'preapproved_source_approval_id' => null,
                'preapproved_source_mode' => null,
                'updated_by' => $actor->id,
            ])->save();

            $removed = $this->removeCatalogsInaccessibleToOwner($waste);
        });

        $this->logSecurityEvent(
            request(), 'WASTE_PREAPPROVED_SOURCE_CLEARED', 'SUCCESS',
            "Residuo '{$waste->name}' ya no usa un residuo preaprobado como origen.", $actor,
            [
                'waste_id' => $waste->id,
                'organization_id' => $waste->organization_id,
                'mode' => $mode,
                'source_approval_id' => $sourceApprovalId,
                'removed_waste_stream_ids' => $removed['waste_stream_ids'],
                'removed_un_code_ids' => $removed['un_code_ids'],
            ],
        );

        return $removed;
    }

    /**
     * Mismo criterio que `WasteStream::isAccessibleBy()`/`UnCode::isAccessibleBy()`
     * (global, o privado del mismo tenant), evaluado sobre la organización
     * dueña del residuo. Las características de peligrosidad son 100 %
     * globales, así que no se tocan (ni `waste_danger`).
     *
     * @return array{waste_stream_ids: list<int>, un_code_ids: list<int>}
     */
    private function removeCatalogsInaccessibleToOwner(Waste $waste): array
    {
        $foreign = fn ($query, string $table) => $query
            ->whereNotNull("{$table}.tenant_organization_id")
            ->where("{$table}.tenant_organization_id", '!=', $waste->organization_id);

        $streamIds = $foreign($waste->wasteStreams(), 'waste_streams')->pluck('waste_streams.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $unCodeIds = $foreign($waste->unCodes(), 'un_codes')->pluck('un_codes.id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($streamIds !== []) {
            $waste->wasteStreams()->detach($streamIds);
        }

        if ($unCodeIds !== []) {
            $waste->unCodes()->detach($unCodeIds);
        }

        return ['waste_stream_ids' => $streamIds, 'un_code_ids' => $unCodeIds];
    }

    /**
     * Reemplazo completo de las tres pivotes, con la misma forma de fila que
     * `WasteController::sync*()`. La clasificación se copia tal cual, aunque
     * algún catálogo esté inactivo (edge case de la spec: "la clasificación
     * heredada no cambia"; SC-004). `waste_danger` se recalcula con
     * `Waste::recalculateWasteDanger()`, igual que al sincronizar.
     */
    private function copyClassification(Waste $waste, Waste $preapproved, User $actor): void
    {
        $waste->replaceWasteStreams($preapproved->wasteStreams()->pluck('waste_streams.id'), $actor->id);
        $waste->replaceUnCodes($preapproved->unCodes()->pluck('un_codes.id'), $actor->id);
        $waste->replaceHazardCharacteristics($preapproved->hazardCharacteristics()->pluck('hazard_characteristics.id'), $actor->id);
    }

    /**
     * FR-010b / research D6: copia física e independiente de la SDS activa
     * del preaprobado -- archivo propio bajo `files/waste/{destino}/SDS/` y
     * fila `files` nueva con el mismo hash y metadatos; reemplaza la SDS
     * anterior del residuo (`File::supersedePreviousSds()`). La copia lleva
     * `metadata.copied_from_file_id` para poder reconocerla como heredada.
     *
     * Sin SDS en el preaprobado no se agrega ninguna; si el residuo tenía
     * una COPIA heredada de un preaprobado anterior, se retira (FR-015:
     * reaplicar reemplaza lo heredado). Una SDS subida por el usuario se
     * conserva.
     */
    private function copySds(Waste $waste, Waste $preapproved, User $actor): void
    {
        $original = $preapproved->activeSdsFile();

        if ($original === null) {
            $this->retireInheritedSds($waste, $actor);

            return;
        }

        // Hallazgo M3: reaplicar el mismo preaprobado no vuelve a copiar el PDF.
        $current = $waste->activeSdsFile();

        if ($current !== null && ($current->metadata['copied_from_file_id'] ?? null) === $original->id) {
            return;
        }

        $disk = $original->storage_provider;
        $storedFilename = Str::uuid()->toString().'.'.$original->file_extension;
        $storagePath = "files/waste/{$waste->id}/SDS/{$storedFilename}";

        Storage::disk($disk)->copy($original->storage_path, $storagePath);

        // Hallazgo B3: si la transacción revierte por cualquier motivo
        // posterior a la copia, el archivo físico no queda huérfano.
        DB::afterRollBack(fn () => Storage::disk($disk)->delete($storagePath));

        $copy = File::query()->create([
            'tenant_organization_id' => $waste->tenant_organization_id,
            'entity_type' => 'WASTE',
            'entity_id' => $waste->id,
            'file_category' => 'SDS',
            'original_filename' => $original->original_filename,
            'stored_filename' => $storedFilename,
            'file_extension' => $original->file_extension,
            'mime_type' => $original->mime_type,
            'file_size_bytes' => $original->file_size_bytes,
            'file_hash_sha256' => $original->file_hash_sha256,
            'storage_provider' => $disk,
            'storage_path' => $storagePath,
            'visibility_level' => $original->visibility_level,
            'description' => null,
            'uploaded_by_user_id' => $actor->id,
            'uploaded_at' => now(),
            'is_active' => true,
            'metadata' => ['copied_from_file_id' => $original->id],
        ]);

        // Hallazgo B5: la SDS reemplazada (heredada o propia) queda auditada.
        $copy->supersedePreviousSds()->each(fn (File $previous) => $this->logSecurityEvent(
            request(), 'FILE_DELETED', 'SUCCESS',
            "Ficha de seguridad '{$previous->original_filename}' reemplazada en WASTE#{$waste->id} por la del residuo preaprobado '{$preapproved->name}'.", $actor,
            ['file_id' => $previous->id, 'entity_type' => 'WASTE', 'entity_id' => $waste->id, 'file_category' => 'SDS', 'replaced_by_file_id' => $copy->id],
        ));

        $this->logSecurityEvent(
            request(), 'FILE_UPLOADED', 'SUCCESS',
            "Ficha de seguridad '{$copy->original_filename}' copiada del residuo preaprobado '{$preapproved->name}' a WASTE#{$waste->id}.", $actor,
            [
                'file_id' => $copy->id,
                'entity_type' => 'WASTE',
                'entity_id' => $waste->id,
                'file_category' => 'SDS',
                'copied_from_file_id' => $original->id,
            ],
        );
    }

    private function retireInheritedSds(Waste $waste, User $actor): void
    {
        $inherited = $waste->activeSdsFile();

        if ($inherited === null || ! isset($inherited->metadata['copied_from_file_id'])) {
            return;
        }

        $inherited->forceFill(['is_active' => false])->save();
        $inherited->delete();

        $this->logSecurityEvent(
            request(), 'FILE_DELETED', 'SUCCESS',
            "Ficha de seguridad heredada '{$inherited->original_filename}' retirada de WASTE#{$waste->id} al cambiar de residuo preaprobado.", $actor,
            ['file_id' => $inherited->id, 'entity_type' => 'WASTE', 'entity_id' => $waste->id, 'file_category' => 'SDS'],
        );
    }

    /**
     * El id si el catálogo existe, está activo y no fue eliminado; `null`
     * en otro caso.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function activeCatalogId(string $modelClass, ?int $id): ?int
    {
        if ($id === null) {
            return null;
        }

        return $modelClass::query()->whereKey($id)->where('is_active', true)->exists() ? $id : null;
    }
}
