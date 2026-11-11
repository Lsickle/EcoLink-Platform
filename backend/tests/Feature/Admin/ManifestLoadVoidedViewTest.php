<?php

use App\Models\ManifestLoad;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US4-4, FR-013, T058): un anulado se consulta con su PDF y el
// enlace a su reemplazo.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->old = $this->m->signBoth($this->m->collect($this->m->pickupA, [120]));
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version, 'reason' => 'Corrección de báscula', 'confirm_void' => true,
        'items' => $this->m->items($this->m->pickupA, [115]),
    ])->assertOk();
    $this->new = $this->m->manifestFor($this->m->pickupA);
});

test('US4-4: el anulado trae VOIDED, void, replaced_by y el PDF disponible; el nuevo trae replaces', function () {
    $old = $this->actingAs($this->m->s->generatorAUser)->getJson("/api/admin/manifest-loads/{$this->old->id}")->assertOk();

    $old->assertJsonPath('manifest_load.status.code', 'VOIDED')
        ->assertJsonPath('manifest_load.void.reason', 'Corrección de báscula')
        ->assertJsonPath('manifest_load.void.voided_by.id', $this->m->s->gestorUser->id)
        ->assertJsonPath('manifest_load.replaced_by.id', $this->new->id)
        ->assertJsonPath('manifest_load.replaced_by.manifest_number', $this->new->manifest_number)
        ->assertJsonPath('manifest_load.replaced_by.status.code', 'GENERATED')
        ->assertJsonPath('manifest_load.document.pdf_available', true)
        ->assertJsonPath('manifest_load.permissions.can_download', true);

    $this->actingAs($this->m->s->generatorAUser)->getJson("/api/admin/manifest-loads/{$this->new->id}")->assertOk()
        ->assertJsonPath('manifest_load.replaces.id', $this->old->id)
        ->assertJsonPath('manifest_load.void', null);

    $this->actingAs($this->m->s->generatorAUser)->get("/api/admin/manifest-loads/{$this->old->id}/pdf")->assertOk();
});

test('US4-4: el listado filtra por status = VOIDED', function () {
    $rows = $this->actingAs($this->m->s->gestorUser)->getJson('/api/admin/manifest-loads?status=VOIDED')->assertOk()->json('data');

    expect(collect($rows)->pluck('id')->all())->toBe([$this->old->id])
        ->and($rows[0]['is_voided'])->toBeTrue()
        ->and($rows[0]['replaced_by']['id'])->toBe($this->new->id);

    expect(ManifestLoad::query()->count())->toBe(2);
});
