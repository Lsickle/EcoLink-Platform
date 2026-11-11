<?php

use App\Models\ManifestLoad;
use App\Models\ManifestStatus;
use App\Models\TransportStatus;
use App\Services\ManifestLoadIssuer;
use App\Services\TransportScheduleWorkflowService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (FR-012, RN-MAN-022, RN-196, research R2.6, T056): cancelar una
// recolección con manifiesto lo anula y lo conserva.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

function cancelSchedule($test, ManifestLoad $manifest): void
{
    $schedule = $manifest->transportSchedule()->firstOrFail();
    // Programación del flujo viejo: se fuerza un estado desde el que el workflow cancela.
    $schedule->forceFill(['transport_status_id' => TransportStatus::query()->where('code', 'CONF')->value('id')])->save();
    TransportScheduleWorkflowService::transition($schedule->fresh(), $test->m->s->gestorUser, 'CANC', authorizeActor: false);
}

test('FR-012: GENERATED, PARTIALLY_SIGNED o SIGNED -> VOIDED con "Recolección cancelada", y conserva el PDF', function (string $state) {
    $manifest = $this->m->collect($this->m->pickupA);

    if ($state !== 'GENERATED') {
        $this->m->signAsRepresentative($manifest)->assertOk();
    }

    if ($state === 'SIGNED') {
        $this->m->signAsDriver($manifest)->assertOk();
    }

    $pdf = $manifest->fresh()->pdf_file_id;
    cancelSchedule($this, $manifest->fresh());

    $voided = $manifest->fresh();
    expect($voided->statusCode())->toBe('VOIDED')
        ->and($voided->void_reason)->toBe('Recolección cancelada')
        ->and($voided->is_active)->toBeFalse()
        ->and($voided->pdf_file_id)->toBe($pdf);
})->with(['GENERATED', 'PARTIALLY_SIGNED', 'SIGNED']);

test('FR-012: sin manifiesto no cambia nada; uno ya CANCELLED no se toca', function () {
    $manifest = $this->m->collect($this->m->pickupA);
    $manifest->forceFill(['manifest_status_id' => ManifestStatus::query()->where('code', 'CANCELLED')->value('id'), 'is_active' => false])->save();

    cancelSchedule($this, $manifest->fresh());

    expect($manifest->fresh()->statusCode())->toBe('CANCELLED')
        ->and($manifest->fresh()->voided_at)->toBeNull();
});

test('FR-012: un manifiesto en DRAFT también pasa a VOIDED al cancelar; la conservación cuenta desde la anulación', function () {
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $schedule = $this->m->pickupA->transportSchedule()->firstOrFail();
    $draft = DB::transaction(fn () => ManifestLoadIssuer::createDraft($schedule));

    cancelSchedule($this, $draft->fresh());

    $voided = $draft->fresh();
    expect($voided->statusCode())->toBe('VOIDED')
        ->and($voided->is_active)->toBeFalse()
        ->and($voided->void_reason)->toBe('Recolección cancelada')
        ->and($voided->retention_until->toDateString())->toBe('2031-11-12');

    Carbon::setTestNow();
});
