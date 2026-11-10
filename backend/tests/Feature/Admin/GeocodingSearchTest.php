<?php

use App\Models\Municipality;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\FakeGeocoder;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US1, contracts "POST /geocoding/search", FR-025, T050):
// sugerencia sin sede, para el formulario de crear sede.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->municipality = Municipality::factory()->create(['name' => 'Bogotá D.C.']);
});

test('US1: candidatos, centro del municipio y advertencias; al proveedor solo dirección, municipio y departamento', function () {
    $fake = app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.69, -74.08, 'Calle 80', null, GeocodeCandidate::PRECISION_MUNICIPALITY)]);

    $data = $this->actingAs($this->s->generatorAUser)->postJson('/api/admin/geocoding/search', [
        'address' => 'Cl 80 # 70-15', 'municipality_id' => $this->municipality->id, 'department_id' => $this->municipality->department_id,
        'name' => 'Clínica Norte Sede 1',
    ])->assertOk()->json('data');

    expect($data['candidates'][0])->toBe(['latitude' => 4.69, 'longitude' => -74.08, 'label' => 'Calle 80', 'precision' => 'MUNICIPALITY', 'approximate' => true])
        ->and($data)->toHaveKeys(['municipality_center', 'warnings']);

    $sent = collect($fake->queries)->map->toQueryString()->implode(' | ');
    expect($sent)->toContain('Cl 80 # 70-15, Bogotá D.C.')
        ->and($sent)->not->toContain('Clínica')
        ->and($sent)->not->toContain($this->s->generatorA->legal_name);
});

test('permisos y validación: sin branches.create/update 403; 422 sin address o municipio inexistente; 503 caído', function () {
    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/geocoding/search', ['address' => 'x', 'municipality_id' => $this->municipality->id])->assertForbidden();

    $this->actingAs($this->s->generatorAUser)->postJson('/api/admin/geocoding/search', ['municipality_id' => $this->municipality->id])
        ->assertStatus(422)->assertJsonValidationErrors('address');
    $this->actingAs($this->s->generatorAUser)->postJson('/api/admin/geocoding/search', ['address' => 'x', 'municipality_id' => 999999])
        ->assertStatus(422)->assertJsonValidationErrors('municipality_id');

    app(FakeGeocoder::class)->failWith('quota');
    $this->actingAs($this->s->generatorAUser)->postJson('/api/admin/geocoding/search', ['address' => 'Cl 81', 'municipality_id' => $this->municipality->id])
        ->assertStatus(503)->assertJsonPath('code', 'GEOCODER_QUOTA_EXCEEDED');
});

test('contracts: throttle geocoding-suggest', function () {
    foreach (range(1, 10) as $attempt) {
        $this->actingAs($this->s->generatorAUser)->postJson('/api/admin/geocoding/search', ['address' => "Cl {$attempt}", 'municipality_id' => $this->municipality->id])->assertOk();
    }

    $this->actingAs($this->s->generatorAUser)->postJson('/api/admin/geocoding/search', ['address' => 'Cl 99', 'municipality_id' => $this->municipality->id])->assertStatus(429);
});
