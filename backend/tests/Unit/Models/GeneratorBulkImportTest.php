<?php

use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\Organization;
use App\Models\User;

// Spec 001 (data-model, research R1, R7, T004): modelo de la carga masiva en
// segundo plano y su resultado por grupo.

test('spec 001 T004 la carga se rutea por uuid y castea contadores, parse_errors y fechas', function () {
    $import = GeneratorBulkImport::factory()->create(['parse_errors' => [['row' => 3, 'message' => 'NIT inválido']]]);

    expect($import->getRouteKeyName())->toBe('uuid')
        ->and($import->uuid)->toBeString()->not->toBeEmpty()
        ->and($import->fresh()->parse_errors)->toBe([['row' => 3, 'message' => 'NIT inválido']])
        ->and($import->fresh()->next_group_index)->toBe(0)
        ->and($import->status)->toBe(GeneratorBulkImport::STATUS_QUEUED);
});

test('spec 001 T004 relaciones items, creator y actingOrganization', function () {
    $organization = Organization::factory()->create();
    $creator = User::factory()->create(['tenant_organization_id' => $organization->id]);
    $import = GeneratorBulkImport::factory()->create(['created_by' => $creator->id, 'acting_organization_id' => $organization->id]);
    GeneratorBulkImportItem::factory()->for($import, 'bulkImport')->create(['group_index' => 1, 'first_row' => 4]);
    GeneratorBulkImportItem::factory()->for($import, 'bulkImport')->create(['group_index' => 0, 'first_row' => 2]);

    expect($import->creator->is($creator))->toBeTrue()
        ->and($import->actingOrganization->is($organization))->toBeTrue()
        ->and($import->items()->pluck('group_index')->all())->toBe([0, 1])
        ->and($import->items->first()->bulkImport->is($import))->toBeTrue();
});

test('spec 001 T004 FR-009 scope recent trae solo los últimos 30 días', function () {
    $recent = GeneratorBulkImport::factory()->create(['created_at' => now()->subDays(29)]);
    GeneratorBulkImport::factory()->create(['created_at' => now()->subDays(31)]);

    expect(GeneratorBulkImport::query()->recent()->pluck('id')->all())->toBe([$recent->id]);
});

test('spec 001 T004 estados de la factory', function (string $state, string $status) {
    $import = GeneratorBulkImport::factory()->{$state}()->create();

    expect($import->status)->toBe($status);

    if ($status === GeneratorBulkImport::STATUS_COMPLETED) {
        expect($import->finished_at)->not->toBeNull();
    }

    if ($status === GeneratorBulkImport::STATUS_FAILED) {
        expect($import->failure_reason)->not->toBeNull();
    }
})->with([
    ['queued', 'QUEUED'],
    ['processing', 'PROCESSING'],
    ['completed', 'COMPLETED'],
    ['failed', 'FAILED'],
]);

test('spec 001 T004 el ítem solo tiene created_at y estados por outcome', function () {
    $created = GeneratorBulkImportItem::factory()->created()->create();
    $linked = GeneratorBulkImportItem::factory()->linkedExisting()->create();
    $error = GeneratorBulkImportItem::factory()->error()->create();

    expect($created->outcome)->toBe(GeneratorBulkImportItem::OUTCOME_CREATED)
        ->and($created->organization_id)->not->toBeNull()
        ->and($created->invited_user_id)->not->toBeNull()
        ->and($linked->outcome)->toBe(GeneratorBulkImportItem::OUTCOME_LINKED_EXISTING)
        ->and($linked->organization_id)->toBeNull()
        ->and($error->outcome)->toBe(GeneratorBulkImportItem::OUTCOME_ERROR)
        ->and($error->error_message)->not->toBeNull()
        ->and($created->created_at)->not->toBeNull();
});
