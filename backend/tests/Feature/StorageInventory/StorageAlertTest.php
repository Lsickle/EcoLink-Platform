<?php

use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\StoragePlacement;
use App\Notifications\StorageSpaceLevelReachedNotification;
use App\Services\Storage\StorageInventoryService;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T015; research R6; US8; FR-021, SC-005): aviso en la campana al
// pasar un espacio a amarillo o a rojo; uno por cruce; a OPERACIONES y
// ADMINISTRADOR de la dueña; sin datos de generadores; después del commit.

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->place = fn (string $kg) => StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, $kg, null);
    $this->alerts = fn () => InboxNotification::query()->whereHas('event', fn ($query) => $query->where('code', StorageSpaceLevelReachedNotification::EVENT))->orderBy('id')->get();
});

test('spec 027 FR-021 US8-1 US8-2 US8-3: amarillo desde el 70 %, rojo desde el 90 %, sin repetir dentro del nivel', function () {
    ($this->place)('600.000');
    expect(($this->alerts)())->toHaveCount(0);

    ($this->place)('150.000');
    $yellow = ($this->alerts)();
    expect($yellow->pluck('user_id'))->toContain($this->ops->id)->toContain($this->s->c->gestorAdmin->id)
        ->and($yellow->pluck('user_id')->unique()->count())->toBe($yellow->count())
        ->and($yellow->first()->title)->toBe('Espacio de almacenamiento en amarillo')
        ->and($yellow->first()->body)->toContain('A1')->toContain('Bodega A')->toContain('Piso 1')->toContain('75.00')
        ->and($yellow->first()->href)->toBe("/admin/branches/{$this->s->c->plant->id}/storage-inventory")
        ->and($yellow->first()->entity_uuid)->toBe($this->s->spaceA->uuid)
        ->and($this->s->spaceA->fresh()->storage_alert_level)->toBe('YELLOW');

    ($this->place)('50.000');
    expect(($this->alerts)())->toHaveCount($yellow->count());

    ($this->place)('120.000');
    $all = ($this->alerts)();
    expect($all)->toHaveCount($yellow->count() * 2)
        ->and($all->last()->title)->toBe('Espacio de almacenamiento en rojo')
        ->and($all->last()->body)->toContain('92.00');

    ($this->place)('10.000');
    expect(($this->alerts)())->toHaveCount($all->count());
});

test('spec 027 FR-021 US8-4: si baja a verde y vuelve a cruzar (pasada 1 hora, revisión B3), se avisa otra vez', function () {
    $placement = ($this->place)('750.000');
    $first = ($this->alerts)()->count();
    expect($first)->toBeGreaterThan(0);
    StorageInventoryService::withdraw($this->ops, $placement, ['type' => 'SHRINKAGE', 'quantity_kg' => '700.000', 'reason' => 'Ajuste']);
    expect($this->s->spaceA->fresh()->storage_alert_level)->toBe('GREEN')
        ->and(($this->alerts)()->count())->toBe($first);

    // Revisión B3: pasada la hora de enfriamiento del mismo espacio y nivel.
    Carbon::setTestNow(now()->addMinutes(61));
    ($this->place)('700.000');
    expect(($this->alerts)()->count())->toBe($first * 2);
    Carbon::setTestNow();
});

test('spec 027 FR-021 US8-5: con el aviso desactivado por el staff no se avisa (pero se recuerda el nivel)', function () {
    NotificationEvent::query()->where('code', StorageSpaceLevelReachedNotification::EVENT)->update(['is_active' => false]);

    ($this->place)('800.000');

    expect(($this->alerts)())->toHaveCount(0)
        ->and($this->s->spaceA->fresh()->storage_alert_level)->toBe('YELLOW');
});

test('spec 027 FR-021: los destinatarios son de la dueña y con el permiso; el texto no trae datos de generadores', function () {
    ($this->place)('950.000');
    $alerts = ($this->alerts)();
    $recipients = DB::table('users')->whereIn('id', $alerts->pluck('user_id'))->pluck('tenant_organization_id')->unique()->all();

    expect($recipients)->toBe([$this->s->c->gestor->id])
        ->and($alerts->pluck('user_id'))->not->toContain($this->s->c->gestorTechnician->id)
        ->and($alerts->pluck('user_id'))->not->toContain($this->s->c->gestorLogistics->id);

    foreach ($alerts as $alert) {
        expect($alert->title.' '.$alert->body)->not->toContain('Generador')->not->toContain($this->s->c->subgestor->legal_name);
    }
});

test('spec 027 FR-021 R6: el aviso sale después del commit (si el movimiento se revierte, no hay aviso)', function () {
    try {
        DB::transaction(function () {
            ($this->place)('950.000');
            throw new RuntimeException('revertir');
        });
    } catch (RuntimeException) {
    }

    expect(($this->alerts)())->toHaveCount(0)
        ->and(StoragePlacement::query()->count())->toBe(0);
});

test('spec 027 FR-021: los traslados también mueven el nivel de origen y destino', function () {
    $placement = ($this->place)('600.000');
    StorageInventoryService::transfer($this->ops, $placement, $this->s->spaceB, '600.000', null, null);
    // Sin cruce todavía: NULL (verde, nunca avisado).
    expect($this->s->spaceB->fresh()->storage_alert_level)->toBeNull()
        ->and($this->s->spaceA->fresh()->storage_alert_level)->toBeNull();

    StorageInventoryService::transfer($this->ops, StoragePlacement::query()->where('branch_location_id', $this->s->spaceB->id)->sole(), $this->s->spaceA, '600.000', null, null);
    expect($this->s->spaceA->fresh()->storage_alert_level)->toBeNull();
    ($this->place)('150.000');
    expect($this->s->spaceA->fresh()->storage_alert_level)->toBe('YELLOW');
});
