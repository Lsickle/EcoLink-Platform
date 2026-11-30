<?php

use App\Models\BusinessRole;
use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Models\OrganizationBusinessRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CertificateScenario;

// Spec 021 (T024; contracts §1 y §1b; FR-017, FR-018): bandeja de
// certificados por perspectiva, con conteos, filtros y opciones de filtro.

beforeEach(function () {
    Notification::fake();
    $this->s = CertificateScenario::make($this);
    // Gestor B: borrador (direct, G1), emitido disponible (twoGestors, G1), por habilitar (chain, G2, Subgestor S).
    $this->draft = $this->s->certificate($this->s->direct);
    CertificateItem::factory()->create(['certificate_id' => $this->draft->id, 'waste_id' => $this->s->direct['wastes'][1]->id, 'quantity_kg' => '100.000']);
    $this->available = $this->s->certificate($this->s->twoGestors, ['issued']);
    $this->pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);
});

function cer21Inbox($test, $actor, array $query = [])
{
    return $test->actingAs($actor)->getJson('/api/admin/certificates?'.http_build_query($query));
}

function cer21Uuids($response): array
{
    return collect($response->json('data'))->pluck('uuid')->sort()->values()->all();
}

test('spec 021 contracts §1: el gestor tiene drafts, issued, correction y revoked; sin tab, la primera', function () {
    $response = cer21Inbox($this, $this->s->gestorAdmin)->assertOk();

    expect($response->json('meta.perspective'))->toBe('GESTOR')
        ->and(array_keys($response->json('meta.counts')))->toBe(['drafts', 'issued', 'correction', 'revoked'])
        ->and($response->json('meta.counts'))->toBe(['drafts' => 1, 'issued' => 2, 'correction' => 0, 'revoked' => 0])
        ->and(cer21Uuids($response))->toBe([$this->draft->uuid]);

    expect(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'issued'])))->toEqualCanonicalizing([$this->available->uuid, $this->pending->uuid]);

    $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    expect(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'correction'])))->toBe([$this->pending->uuid])
        ->and(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'issued'])->json('meta.counts.correction'))->toBe(1);
});

test('spec 021 contracts §1: forma de la fila', function () {
    $row = collect(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'issued'])->json('data'))->firstWhere('uuid', $this->pending->uuid);
    $request = $this->s->chain['request'];

    expect(array_keys($row))->toEqualCanonicalizing([
        // Spec 029: sin `is_expired` ni `expires_at`; con `signed_slots`.
        'uuid', 'certificate_code', 'status', 'delivery_status', 'version_number', 'service_request', 'generator', 'branch',
        'gestor', 'subgestor', 'waste_count', 'total_kg', 'issued_at', 'signed_slots', 'perspective',
    ])
        ->and($row['service_request'])->toBe(['id' => $request->id, 'uuid' => $request->uuid, 'code' => $request->request_code])
        ->and($row['status'])->toBe(['code' => 'ISSUED', 'name' => 'Emitido'])
        ->and($row['delivery_status'])->toBe('PENDING_ENABLEMENT')
        ->and($row['subgestor'])->toBe(['id' => $this->s->subgestor->id, 'name' => $this->s->subgestor->legal_name])
        ->and($row['perspective'])->toBe('GESTOR')
        ->and($row['waste_count'])->toBe(0)
        ->and($row['total_kg'])->toBe('0.000');

    $draftRow = cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'drafts'])->json('data.0');
    expect($draftRow['waste_count'])->toBe(1)->and($draftRow['total_kg'])->toBe('100.000');
});

test('spec 021 contracts §1: el Subgestor tiene to_enable, retained y enabled', function () {
    $response = cer21Inbox($this, $this->s->subgestorLogistics)->assertOk();

    expect($response->json('meta.perspective'))->toBe('SUBGESTOR')
        ->and($response->json('meta.counts'))->toBe(['to_enable' => 1, 'retained' => 0, 'enabled' => 0, 'correction' => 0, 'revoked' => 0])
        ->and(cer21Uuids($response))->toBe([$this->pending->uuid])
        ->and($response->json('data.0.perspective'))->toBe('SUBGESTOR');
});

test('spec 021 contracts §1: el generador tiene available y revoked; la matriz ve las de su hija en solo lectura', function () {
    $response = cer21Inbox($this, $this->s->generatorAdmin)->assertOk();

    expect($response->json('meta.perspective'))->toBe('GENERATOR')
        ->and($response->json('meta.counts'))->toBe(['available' => 1, 'revoked' => 0, 'third_party' => 0])
        ->and(cer21Uuids($response))->toBe([$this->available->uuid]);

    $parent = cer21Inbox($this, $this->s->parentAdmin)->assertOk();

    expect($parent->json('meta.perspective'))->toBe('PARENT')
        ->and(cer21Uuids($parent))->toBe([$this->available->uuid])
        ->and($parent->json('data.0.perspective'))->toBe('PARENT');

    // G2 no ve el que su Subgestor no ha habilitado.
    expect(cer21Uuids(cer21Inbox($this, $this->s->generator2Admin)))->toBe([]);
});

test('spec 021 contracts §1: el staff tiene drafts, issued y revoked con todo', function () {
    $response = cer21Inbox($this, $this->s->staff, ['tab' => 'issued'])->assertOk();

    expect($response->json('meta.perspective'))->toBe('STAFF')
        ->and(array_keys($response->json('meta.counts')))->toBe(['drafts', 'issued', 'revoked'])
        ->and(cer21Uuids($response))->toEqualCanonicalizing([$this->available->uuid, $this->pending->uuid]);
});

test('spec 021 contracts §1: el revocado va a revoked para el gestor y el generador', function () {
    $revoked = $this->s->certificate($this->s->zeroKgCase(), ['revoked']);

    expect(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'revoked'])))->toBe([$revoked->uuid])
        ->and(cer21Uuids(cer21Inbox($this, $this->s->generatorAdmin, ['tab' => 'revoked'])))->toBe([$revoked->uuid])
        ->and(cer21Uuids(cer21Inbox($this, $this->s->generatorAdmin, ['tab' => 'available'])))->toBe([$this->available->uuid]);
});

test('spec 021 contracts §1: pestaña desconocida → 422; válida de otra perspectiva → vacía', function () {
    cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['tab']);

    $response = cer21Inbox($this, $this->s->generatorAdmin, ['tab' => 'drafts'])->assertOk();
    expect($response->json('data'))->toBe([])->and($response->json('meta.total'))->toBe(0);

    expect(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'to_enable'])->json('data'))->toBe([]);
});

test('spec 021 contracts §1: el transportador sin rol Subgestor y la ajena no ven nada; third_party reconocida y vacía', function () {
    $carrier = cer21Inbox($this, $this->s->carrierAdmin)->assertOk();

    expect($carrier->json('meta.perspective'))->toBe('TRANSPORTER')
        ->and($carrier->json('meta.counts'))->toBe(['third_party' => 0])
        ->and($carrier->json('data'))->toBe([]);

    foreach (['drafts', 'issued', 'available', 'third_party'] as $tab) {
        expect(cer21Inbox($this, $this->s->strangerAdmin, ['tab' => $tab])->assertOk()->json('data'))->toBe([], $tab);
    }
});

test('spec 021 FR-018: filtros por generador, sede, solicitud (id y código), residuo y fechas', function () {
    $issuedTab = fn (array $filters) => cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'issued', ...$filters]));
    $draftsTab = fn (array $filters) => cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'drafts', ...$filters]));

    expect($issuedTab(['generator_id' => $this->s->generator2->id]))->toBe([$this->pending->uuid])
        ->and($issuedTab(['branch_id' => $this->s->branch->id]))->toBe([$this->available->uuid])
        ->and($issuedTab(['service_request_id' => $this->s->chain['request']->id]))->toBe([$this->pending->uuid])
        ->and($issuedTab(['service_request_code' => $this->s->twoGestors['request']->request_code]))->toBe([$this->available->uuid])
        ->and($draftsTab(['waste_id' => $this->s->direct['wastes'][1]->id]))->toBe([$this->draft->uuid])
        ->and($draftsTab(['waste_id' => $this->s->chain['wastes'][1]->id]))->toBe([])
        ->and($issuedTab(['waste_id' => $this->s->direct['wastes'][1]->id]))->toBe([]);

    $today = Carbon::now('America/Bogota')->toDateString();
    $tomorrow = Carbon::now('America/Bogota')->addDay()->toDateString();

    expect($issuedTab(['from' => $today, 'to' => $today]))->toHaveCount(2)
        ->and($issuedTab(['from' => $tomorrow]))->toBe([])
        ->and(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'drafts', 'from' => $tomorrow])))->toBe([])
        ->and(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'drafts', 'to' => $today])))->toBe([$this->draft->uuid]);

    cer21Inbox($this, $this->s->gestorAdmin, ['from' => 'ayer'])->assertUnprocessable()->assertJsonValidationErrors(['from']);
});

test('spec 021 contracts §1: paginación ≤ 50', function () {
    cer21Inbox($this, $this->s->gestorAdmin, ['per_page' => 51])->assertUnprocessable();
    cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'issued', 'per_page' => 1])->assertOk()
        ->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2);
});

test('spec 021 contracts §1: sin certificates.read → 403', function () {
    cer21Inbox($this, $this->s->gestorDriver)->assertForbidden();
});

test('spec 021 contracts §1: consultas acotadas (no crecen con las filas)', function () {
    cer21Inbox($this, $this->s->staff, ['tab' => 'issued'])->assertOk();
    DB::enableQueryLog();
    cer21Inbox($this, $this->s->staff, ['tab' => 'issued'])->assertOk();
    $few = count(DB::getQueryLog());

    $this->s->certificate($this->s->chainCase(), ['pendingEnablement']);
    $this->s->certificate($this->s->zeroKgCase(), ['issued']);
    DB::flushQueryLog();
    cer21Inbox($this, $this->s->staff, ['tab' => 'issued'])->assertOk();
    $more = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($more)->toBe($few);
});

test('spec 021 contracts §1b: opciones de filtro solo de lo visible', function () {
    $generator = $this->actingAs($this->s->generatorAdmin)->getJson('/api/admin/certificates/filters')->assertOk();

    expect($generator->json('data.generators'))->toBe([['id' => $this->s->generator->id, 'name' => $this->s->generator->legal_name]])
        ->and($generator->json('data.branches'))->toBe([['id' => $this->s->branch->id, 'name' => $this->s->branch->name, 'generator_id' => $this->s->generator->id]])
        ->and($generator->json('data.wastes'))->toBe([]);

    $gestor = $this->actingAs($this->s->gestorAdmin)->getJson('/api/admin/certificates/filters')->assertOk();

    expect(collect($gestor->json('data.generators'))->pluck('id')->sort()->values()->all())->toBe(collect([$this->s->generator->id, $this->s->generator2->id])->sort()->values()->all())
        ->and($gestor->json('data.wastes'))->toBe([['id' => $this->s->direct['wastes'][1]->id, 'name' => $this->s->direct['wastes'][1]->name]]);

    expect($this->actingAs($this->s->strangerAdmin)->getJson('/api/admin/certificates/filters')->assertOk()->json('data'))
        ->toBe(['generators' => [], 'branches' => [], 'wastes' => []]);
    $this->actingAs($this->s->gestorDriver)->getJson('/api/admin/certificates/filters')->assertForbidden();
});

test('spec 021 contracts §1: el Subgestor también tiene correction y revoked; todo lo que ve cae en alguna pestaña', function () {
    $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    $revoked = $this->s->certificate($this->s->chainCase(), ['revoked']);

    $response = cer21Inbox($this, $this->s->subgestorAdmin, ['tab' => 'correction'])->assertOk();

    expect($response->json('meta.counts'))->toBe(['to_enable' => 0, 'retained' => 0, 'enabled' => 0, 'correction' => 1, 'revoked' => 1])
        ->and(cer21Uuids($response))->toBe([$this->pending->uuid])
        ->and(cer21Uuids(cer21Inbox($this, $this->s->subgestorAdmin, ['tab' => 'revoked'])))->toBe([$revoked->uuid]);

    $visible = Certificate::query()->visibleTo($this->s->subgestorAdmin)->pluck('uuid')->sort()->values()->all();
    $inTabs = collect(['to_enable', 'retained', 'enabled', 'correction', 'revoked'])
        ->flatMap(fn (string $tab) => cer21Uuids(cer21Inbox($this, $this->s->subgestorAdmin, ['tab' => $tab])))
        ->sort()->values()->all();
    expect($inTabs)->toBe($visible);
});

test('spec 021 contracts §1: una organización gestor y Subgestor ve la unión de las pestañas; homónimas suman ambos conjuntos', function () {
    // B también Subgestor de un certificado emitido por gestor2.
    OrganizationBusinessRole::query()->create([
        'organization_id' => $this->s->gestor->id,
        'business_role_id' => BusinessRole::query()->where('code', 'SUBGESTOR')->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
    $asSubgestor = $this->s->certificate($this->s->chainCase(), ['pendingEnablement'], [
        'gestor_organization_id' => $this->s->gestor2->id,
        'tenant_organization_id' => $this->s->gestor2->id,
        'subgestor_organization_id' => $this->s->gestor->id,
    ]);
    $revokedAsSubgestor = $this->s->certificate($this->s->chainCase(), ['pendingEnablement', 'revoked'], [
        'gestor_organization_id' => $this->s->gestor2->id,
        'tenant_organization_id' => $this->s->gestor2->id,
        'subgestor_organization_id' => $this->s->gestor->id,
    ]);
    $revokedAsGestor = $this->s->certificate($this->s->zeroKgCase(), ['revoked']);

    $response = cer21Inbox($this, $this->s->gestorAdmin)->assertOk();

    expect($response->json('meta.perspective'))->toBe('GESTOR')
        ->and($response->json('meta.perspectives'))->toBe(['GESTOR', 'SUBGESTOR'])
        ->and(array_keys($response->json('meta.counts')))->toBe(['drafts', 'issued', 'correction', 'revoked', 'to_enable', 'retained', 'enabled'])
        ->and($response->json('meta.counts.to_enable'))->toBe(1)
        ->and($response->json('meta.counts.revoked'))->toBe(2)
        ->and(cer21Uuids($response))->toBe([$this->draft->uuid]);

    expect(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'to_enable'])))->toBe([$asSubgestor->uuid])
        ->and(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'revoked'])))->toEqualCanonicalizing([$revokedAsSubgestor->uuid, $revokedAsGestor->uuid])
        // `issued` es del gestor: no incluye lo que B ve como Subgestor.
        ->and(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'issued'])))->toEqualCanonicalizing([$this->available->uuid, $this->pending->uuid]);

    $asSubgestor->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    expect(cer21Uuids(cer21Inbox($this, $this->s->gestorAdmin, ['tab' => 'correction'])))->toBe([$asSubgestor->uuid]);
});

test('spec 021 contracts §1: meta.perspectives con una sola perspectiva y para el staff', function () {
    expect(cer21Inbox($this, $this->s->subgestorAdmin)->json('meta.perspectives'))->toBe(['SUBGESTOR'])
        ->and(cer21Inbox($this, $this->s->staff)->json('meta.perspectives'))->toBe(['STAFF'])
        ->and(cer21Inbox($this, $this->s->generatorAdmin)->json('meta.perspectives'))->toBe(['GENERATOR'])
        ->and(cer21Inbox($this, $this->s->carrierAdmin)->json('meta.perspectives'))->toBe(['TRANSPORTER']);
});
