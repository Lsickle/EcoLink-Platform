<?php

use App\Models\Organization;

// Spec 017 (T034, hallazgos #5 y #7 de la revisión T033): `status` validado
// como texto corto en organizations y service-requests (un arreglo daba 500 o
// se colaba al filtro), y tope de `per_page` en treatment-approvals.

beforeEach(function () {
    scrSeedCatalogs();
    $this->staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));
    $this->gestorUser = scrUser(scrOrganization('GESTOR')->id);
});

test('spec 017 T034 #5: organizations?status[]=x y un status de más de 30 caracteres dan 422', function () {
    $this->actingAs($this->staff)->getJson('/api/admin/organizations?status[]=PRO')->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->actingAs($this->staff)->getJson('/api/admin/organizations?status='.str_repeat('A', 31))->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->actingAs($this->staff)->getJson('/api/admin/organizations?status=PRO')->assertOk();
});

test('spec 017 T034 #5: service-requests?status[]=x y un status de más de 30 caracteres dan 422', function () {
    $this->actingAs($this->gestorUser)->getJson('/api/admin/service-requests?status[]=DRAFT')->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->actingAs($this->gestorUser)->getJson('/api/admin/service-requests?status='.str_repeat('A', 31))->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->actingAs($this->gestorUser)->getJson('/api/admin/service-requests?status=in_progress')->assertOk();
});

test('spec 017 T034 #7: treatment-approvals acepta per_page hasta 100; más, o menos de 1, da 422', function () {
    $this->actingAs($this->gestorUser)->getJson('/api/admin/treatment-approvals?per_page=100')->assertOk();
    $this->actingAs($this->gestorUser)->getJson('/api/admin/treatment-approvals?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    $this->actingAs($this->gestorUser)->getJson('/api/admin/treatment-approvals?per_page=0')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});
