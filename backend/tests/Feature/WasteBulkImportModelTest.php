<?php

use App\Models\WasteBulkImport;
use App\Models\WasteBulkImportItem;

// Spec 018 (T003, data-model): modelos y factories de la carga masiva de
// Residuos. Prefijo `wbim`.

test('spec 018 T003 el estado, el cursor y los contadores no son asignables en masa', function () {
    $fillable = (new WasteBulkImport)->getFillable();

    expect($fillable)->toContain('uploader_organization_id', 'acting_organization_id', 'created_by', 'stored_path', 'request_ip')
        ->not->toContain('status', 'next_row_index', 'processed_rows', 'created_count', 'error_count', 'parse_errors',
            'total_rows', 'total_valid_rows', 'failure_reason', 'failed_at_row', 'started_at', 'finished_at', 'file_purged_at');
});

test('spec 018 T003 las factories cubren los cuatro estados y los dos resultados de ítem', function (string $state, string $status, bool $final) {
    $import = WasteBulkImport::factory()->{$state}()->create();

    expect($import->fresh()->status)->toBe($status)
        ->and($import->isFinal())->toBe($final)
        ->and($import->creator->tenant_organization_id)->toBe($import->uploader_organization_id)
        ->and($import->actingOrganization->id)->toBe($import->acting_organization_id);
})->with([
    ['queued', 'QUEUED', false],
    ['processing', 'PROCESSING', false],
    ['completed', 'COMPLETED', true],
    ['failed', 'FAILED', true],
]);

test('spec 018 T003 items, resultItems y errorItems se ordenan y filtran por resultado', function () {
    $import = WasteBulkImport::factory()->completed()->create();
    $second = WasteBulkImportItem::factory()->created()->create(['waste_bulk_import_id' => $import->id, 'row_index' => 1, 'excel_row' => 3]);
    $error = WasteBulkImportItem::factory()->error()->create(['waste_bulk_import_id' => $import->id, 'row_index' => 2, 'excel_row' => 4]);
    $first = WasteBulkImportItem::factory()->created()->create(['waste_bulk_import_id' => $import->id, 'row_index' => 0, 'excel_row' => 2]);

    expect($import->items->pluck('id')->all())->toBe([$first->id, $second->id, $error->id])
        ->and($import->resultItems->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($import->errorItems->pluck('id')->all())->toBe([$error->id])
        ->and($first->waste)->not->toBeNull()
        ->and(WasteBulkImport::NOT_FOUND_MESSAGE)->toBe('No se encontró la carga masiva.');
});

test('spec 018 T003 scopeRecent deja fuera las cargas de más de 30 días', function () {
    $old = WasteBulkImport::factory()->create(['created_at' => now()->subDays(31)]);
    $recent = WasteBulkImport::factory()->create(['created_at' => now()->subDays(29)]);

    expect(WasteBulkImport::query()->recent()->pluck('id')->all())->toBe([$recent->id])
        ->not->toContain($old->id);
});
