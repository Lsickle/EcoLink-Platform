<?php

use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;

// Spec 015 (data-model §1–5, T004): modelos, factories y relaciones de la
// recepción por punto y de las firmas del manifiesto de descargue. Las
// columnas sensibles (estados, pesos registrados, firmas, marcas) solo las
// escriben los servicios con forceFill.

test('T004: la factory crea una recepción OPEN de una parada UNLOAD con sus relaciones', function () {
    $reception = UnloadReception::factory()->create();

    expect($reception->status)->toBe(UnloadReception::STATUS_OPEN)
        ->and($reception->mode)->toBe(UnloadReception::MODE_PLATFORM)
        ->and($reception->version)->toBe(1)
        ->and($reception->stop->stop_type)->toBe(TransportRouteStop::TYPE_UNLOAD)
        ->and($reception->route->id)->toBe($reception->stop->transport_route_id)
        ->and($reception->unloadRequest)->not->toBeNull()
        ->and($reception->receivingBranch->organization_id)->toBe($reception->receiving_organization_id)
        ->and($reception->stop->unloadReception->is($reception))->toBeTrue();
});

test('T004: grupos e ítems trazables a los residuos (FR-017)', function () {
    $group = UnloadReceptionGroup::factory()->create();
    $item = UnloadReceptionGroupItem::factory()->create(['unload_reception_group_id' => $group->id]);

    expect($group->reception->groups->pluck('id')->all())->toBe([$group->id])
        ->and($group->items->pluck('id')->all())->toBe([$item->id])
        ->and($group->treatment)->not->toBeNull()
        ->and($group->gestorOrganization)->not->toBeNull()
        ->and($item->scheduleItem)->toBeInstanceOf(TransportScheduleItem::class)
        ->and($group->loaded_weight_kg)->toBe('100.000');
});

test('T004: ManifestUnload::reception() y ::signatures()', function () {
    $manifest = ManifestUnload::factory()->create();
    $reception = UnloadReception::factory()->create();
    $reception->forceFill(['manifest_unload_id' => $manifest->id])->save();

    $receiver = ManifestUnloadSignature::factory()->create(['manifest_unload_id' => $manifest->id]);
    $carrier = ManifestUnloadSignature::factory()->carrier()->create(['manifest_unload_id' => $manifest->id]);

    $manifest->refresh();

    expect($manifest->reception->is($reception))->toBeTrue()
        ->and($reception->manifestUnload->is($manifest))->toBeTrue()
        ->and($manifest->signatures->pluck('signer_role')->sort()->values()->all())->toBe(['CARRIER', 'RECEIVER'])
        ->and($receiver->manifestUnload->is($manifest))->toBeTrue()
        ->and($carrier->signer_capacity)->toBe(ManifestUnloadSignature::CAPACITY_CONDUCTOR);
});

test('T004: las columnas sensibles quedan fuera de $fillable', function () {
    $reception = new UnloadReception;
    foreach (['status', 'mode', 'declared_by', 'declared_at', 'weighed_by', 'weighed_at', 'closed_at', 'requires_conciliation', 'manifest_unload_id', 'version'] as $column) {
        expect($reception->isFillable($column))->toBeFalse("UnloadReception::{$column}");
    }

    $group = new UnloadReceptionGroup;
    foreach (['declared_unload_kg', 'partial_reason', 'remaining_kg', 'received_weight_kg', 'discrepancy_kg', 'discrepancy_percentage', 'tolerance_percent', 'tolerance_source_organization_id', 'requires_conciliation', 'pending_unload'] as $column) {
        expect($group->isFillable($column))->toBeFalse("UnloadReceptionGroup::{$column}");
    }

    expect((new UnloadReceptionGroupItem)->isFillable('unloaded_weight_kg'))->toBeFalse()
        ->and((new ManifestUnloadSignature)->isFillable('signer_role'))->toBeFalse();

    $manifest = new ManifestUnload;
    foreach (['transport_route_stop_id', 'content_snapshot', 'content_hash', 'document_hash', 'pdf_sha256', 'template_version', 'signed_at', 'retention_until', 'version'] as $column) {
        expect($manifest->isFillable($column))->toBeFalse("ManifestUnload::{$column}");
    }
});

test('T004: casts de la recepción y del manifiesto', function () {
    $manifest = ManifestUnload::factory()->create();
    $manifest->forceFill(['content_snapshot' => ['groups' => [['id' => 1]]], 'signed_at' => now(), 'retention_until' => now()->addYears(5)])->save();

    $fresh = $manifest->fresh();

    expect($fresh->content_snapshot)->toBe(['groups' => [['id' => 1]]])
        ->and($fresh->signed_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and(UnloadReception::factory()->create()->requires_conciliation)->toBeFalse();
});
