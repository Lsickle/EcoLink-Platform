<?php

use App\Models\ManifestLoad;
use App\Models\ManifestStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US6, FR-021, FR-022, SC-006, research R6, P6, T064).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

test('FR-021: una firma a las 23:30 del 12-11-2026 en Bogotá (04:30 UTC del 13) da 2031-11-12', function () {
    $manifest = $this->m->collect($this->m->pickupA);
    $this->m->signAsRepresentative($manifest)->assertOk();

    Carbon::setTestNow('2026-11-13 04:30:00 UTC');
    $this->m->signAsDriver($manifest)->assertOk()->assertJsonPath('manifest_load.retention.until', '2031-11-12')
        ->assertJsonPath('manifest_load.retention.expired', false);
});

test('P6: un anulado sin firma completa conserva desde la anulación + 5 años', function () {
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $manifest = $this->m->collect($this->m->pickupA);
    Carbon::setTestNow('2026-12-01 15:00:00 UTC');
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version, 'reason' => 'Corrección', 'items' => $this->m->items($this->m->pickupA, [10]),
    ])->assertOk();

    expect($manifest->fresh()->retention_until->toDateString())->toBe('2031-12-01');
});

test('US6-2: vencida -> retention.expired true y el PDF sigue descargable', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));
    // El trigger protege retention_until de un firmado (RN-MAN-019): se viaja al futuro.
    $this->travelTo(now()->addYears(ManifestLoad::RETENTION_YEARS + 1));

    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$signed->id}")->assertOk()
        ->assertJsonPath('manifest_load.retention.expired', true);
    $this->actingAs($this->m->s->gestorUser)->get("/api/admin/manifest-loads/{$signed->id}/pdf")->assertOk();
});

test('FR-022: el personal de EcoLink lista los vencidos (incluidos los anulados), ordenados y con filtros; el resto -> 403', function () {
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $first = $this->m->signBoth($this->m->collect($this->m->pickupA)); // conservación hasta 2031-11-12
    $second = $this->m->collect($this->m->pickupB);
    $second->forceFill([
        'manifest_status_id' => ManifestStatus::query()->where('code', 'VOIDED')->value('id'),
        'is_active' => false, 'voided_at' => now(), 'void_reason' => 'x', 'retention_until' => '2030-03-01',
    ])->save();
    // Se viaja al futuro: los dos vencieron (sin reescribir la conservación de un firmado).
    Carbon::setTestNow('2033-01-01 12:00:00 UTC');

    $rows = $this->actingAs($this->m->s->staffUser())->getJson('/api/admin/manifest-loads/retention-expired')->assertOk()->json('data');
    expect(collect($rows)->pluck('id')->all())->toBe([$second->id, $first->id]);

    $byYear = $this->actingAs($this->m->s->staffUser())->getJson('/api/admin/manifest-loads/retention-expired?year=2031')->assertOk()->json('data');
    expect(collect($byYear)->pluck('id')->all())->toBe([$first->id]);

    $byOrganization = $this->actingAs($this->m->s->staffUser())->getJson('/api/admin/manifest-loads/retention-expired?organization_id='.$this->m->s->subgestor->id)->assertOk()->json('data');
    expect($byOrganization)->toBe([]);

    $this->actingAs($this->m->s->gestorUser)->getJson('/api/admin/manifest-loads/retention-expired')->assertForbidden();
    $this->actingAs($this->m->s->generatorAUser)->getJson('/api/admin/manifest-loads/retention-expired')->assertForbidden();
});

test('SC-006: no hay ruta de borrado y borrar uno con firmas lanza la excepción del trigger', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));

    expect(collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('DELETE', $route->methods(), true) && str_contains($route->uri(), 'manifest-loads')))->toBeEmpty();

    expect(fn () => DB::transaction(fn () => $signed->delete()))->toThrow(QueryException::class, 'RN-MAN-022');
    expect(fn () => DB::transaction(fn () => DB::table('manifest_loads')->where('id', $signed->id)->delete()))->toThrow(QueryException::class);
});

test('SC-006: ningún comando programado borra manifiestos ni sus archivos', function () {
    Artisan::call('schedule:list');

    expect(Artisan::output())->not->toContain('manifest');
});
