<?php

use App\Models\Branch;
use App\Models\File;
use App\Models\Organization;
use App\Models\Treatment;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use App\Models\WeightDistributionStatus;
use Database\Factories\CertificateSignatureFactory;
use Database\Factories\WeightDistributionFactory;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\WeightDistributionStatusSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Spec 021 (T003; data-model §0–§7; research R1, R6, R7, R9 y R13): tablas
// del certificado con sus CHECK, UNIQUE y triggers: el emitido es inmutable
// salvo entrega y revocación (FR-009, D-CER-05), un solo vigente por
// solicitud y gestor (FR-003), borrador borrable (R6), registros de solo
// inserción (FR-019, FR-025, FR-029), certificado del tercero sin DELETE
// (FR-027), serie CERTIFICATE (FR-008) y bloqueo de anular una distribución
// certificada (FR-022, ECO-441).

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function cer21Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function cer21StatusId(string $code): int
{
    return DB::table('certificate_statuses')->where('code', $code)->value('id')
        ?? DB::table('certificate_statuses')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_organization_id' => Organization::factory()->create()->id,
            'code' => $code,
            'name' => $code,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
}

/** @return array<string, mixed> */
function cer21CertificateRow(array $overrides = []): array
{
    $gestor = Organization::factory()->create();
    $request = WasteServiceRequest::factory()->create();

    return array_replace([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $gestor->id,
        'gestor_organization_id' => $gestor->id,
        'service_request_id' => $request->id,
        'generator_organization_id' => $request->organization_id,
        'generator_branch_id' => $request->branch_id,
        'certificate_status_id' => cer21StatusId('DRAFT'),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

/** @return array<string, mixed> columnas de la emisión (R7, R8, R9). */
function cer21IssuedColumns(array $overrides = []): array
{
    return array_replace([
        'certificate_status_id' => cer21StatusId('ISSUED'),
        'certificate_code' => 'CER-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'issued_at' => now(),
        'expires_at' => now()->addYears(5),
        'retain_until' => now()->addYears(5),
        'pdf_file_id' => File::factory()->create()->id,
        'pdf_sha256' => str_repeat('b', 64),
        'verification_token_hash' => hash('sha256', Str::random(43)),
        'verification_token_encrypted' => 'cifrado',
        'signed_by_user_id' => User::factory()->create()->id,
        'signer_name' => 'Firmante',
        'delivery_status' => 'AVAILABLE',
    ], $overrides);
}

function cer21Draft(array $overrides = []): int
{
    return DB::table('certificates')->insertGetId(cer21CertificateRow($overrides));
}

/** Borrador con un ítem que luego pasa a emitido por UPDATE (como la emisión real). */
function cer21Issued(array $overrides = []): int
{
    $id = cer21Draft();
    cer21Item($id);
    // Spec 029 (B5, N4): emitir exige las tres casillas firmadas.
    CertificateSignatureFactory::completeSlots($id);
    DB::table('certificates')->where('id', $id)->update(cer21IssuedColumns($overrides));

    return $id;
}

function cer21Item(int $certificateId, array $overrides = []): int
{
    return DB::table('certificate_items')->insertGetId(array_replace([
        'certificate_id' => $certificateId,
        'waste_id' => Waste::factory()->create()->id,
        'quantity_kg' => '10.000',
        'treatment_id' => Treatment::factory()->create()->id,
        'treatment_name_snapshot' => 'Incineración',
        'disposal_method' => 'Incineración controlada',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

/** @return array{line: int, request_item: int} */
function cer21Source(int $itemId, ?WeightDistributionLine $line = null): array
{
    $line ??= WeightDistributionLine::factory()->create();
    $requestItem = WasteServiceRequestItem::factory()->create();

    DB::table('certificate_item_sources')->insert([
        'certificate_item_id' => $itemId,
        'weight_distribution_line_id' => $line->id,
        'waste_service_request_item_id' => $requestItem->id,
        'quantity_kg' => '10.000',
    ]);

    return ['line' => $line->id, 'request_item' => $requestItem->id];
}

test('spec 021 data-model: las ocho tablas existen con sus columnas', function () {
    expect(Schema::hasColumns('certificate_statuses', ['id', 'uuid', 'tenant_organization_id', 'code', 'name', 'sort_order', 'is_initial', 'is_final', 'is_active']))->toBeTrue()
        ->and(Schema::hasColumns('certificates', [
            'id', 'uuid', 'tenant_organization_id', 'gestor_organization_id', 'service_request_id', 'generator_organization_id',
            'generator_branch_id', 'subgestor_organization_id', 'certificate_status_id', 'is_current', 'version_number',
            'replaces_certificate_id', 'certificate_code', 'issued_at', 'expires_at', 'retain_until', 'signed_by_user_id',
            'signer_name', 'signer_document_type', 'signer_document_number', 'signature_file_id', 'signature_sha256',
            'signed_content_hash', 'pdf_sha256', 'pdf_file_id', 'signed_ip', 'signed_user_agent', 'verification_token_hash',
            'verification_token_encrypted', 'delivery_status', 'made_available_at', 'made_available_by', 'revoked_at',
            'revoked_by_user_id', 'revocation_reason', 'version', 'created_at', 'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumn('certificates', 'waste_treatment_execution_id'))->toBeFalse()
        ->and(Schema::hasColumns('certificate_items', ['id', 'certificate_id', 'waste_id', 'quantity_kg', 'treatment_id', 'treatment_name_snapshot', 'disposal_method', 'first_received_on', 'treated_from', 'treated_until']))->toBeTrue()
        ->and(Schema::hasColumns('certificate_item_sources', ['certificate_item_id', 'weight_distribution_line_id', 'waste_service_request_item_id', 'quantity_kg']))->toBeTrue()
        ->and(Schema::hasColumns('certificate_delivery_events', ['id', 'certificate_id', 'event_type', 'note', 'user_id', 'organization_id', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumns('certificate_downloads', ['id', 'certificate_id', 'user_id', 'organization_id', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumns('certificate_verifications', ['id', 'certificate_id', 'result', 'created_at']))->toBeTrue()
        // RN-CER-028, Clarification 17: la verificación no guarda IP ni user agent.
        ->and(Schema::hasColumn('certificate_verifications', 'ip_address'))->toBeFalse()
        ->and(Schema::hasColumn('certificate_verifications', 'user_agent'))->toBeFalse()
        ->and(Schema::hasColumns('third_party_certificates', [
            'id', 'uuid', 'tenant_organization_id', 'service_request_id', 'external_gestor_organization_id',
            'generator_organization_id', 'generator_branch_id', 'file_id', 'external_certificate_number', 'external_issued_on',
            'external_gestor_name', 'is_current', 'replaces_id', 'replacement_reason', 'uploaded_by',
        ]))->toBeTrue();
});

test('spec 021 FR-009: un emitido exige número, fechas, PDF y token; un borrador no los tiene', function () {
    $issued = cer21IssuedColumns();

    // Spec 029 (FR-009): `expires_at` ya no es obligatorio en un emitido.
    expect(DB::table('certificates')->insertGetId(cer21CertificateRow([...$issued, 'expires_at' => null, 'certificate_code' => 'CER-2026-000099', 'verification_token_hash' => str_repeat('c', 64)])))->toBeInt();

    foreach (['certificate_code', 'retain_until', 'pdf_file_id', 'verification_token_hash'] as $column) {
        cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow([...$issued, $column => null])), 'certificates_issued_check');
    }

    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(['certificate_code' => 'CER-2026-000001'])), 'certificates_issued_check');

    expect(DB::table('certificates')->insertGetId(cer21CertificateRow($issued)))->toBeInt();
});

test('spec 021 R6: delivery_status nulo si y solo si no está emitido, y con valores cerrados', function () {
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(['delivery_status' => 'AVAILABLE'])), 'certificates_delivery_issued_check');
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns(['delivery_status' => null]))), 'certificates_delivery_issued_check');
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns(['delivery_status' => 'DELIVERED']))), 'certificates_delivery_status_check');

    foreach (['AVAILABLE', 'PENDING_ENABLEMENT', 'RETAINED', 'CORRECTION_REQUESTED'] as $status) {
        expect(DB::table('certificates')->insertGetId(cer21CertificateRow(cer21IssuedColumns(['delivery_status' => $status]))))->toBeInt();
    }
});

test('spec 021 FR-020 RN-133: la revocación va completa, con motivo de 1 a 2000 caracteres, solo sobre un emitido', function () {
    $revoker = User::factory()->create()->id;
    $revoked = ['revoked_at' => now(), 'revoked_by_user_id' => $revoker, 'revocation_reason' => 'Error en la fecha', 'is_current' => false];

    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns([...$revoked, 'revocation_reason' => null]))), 'certificates_revocation_check');
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns([...$revoked, 'revoked_by_user_id' => null]))), 'certificates_revocation_check');
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns([...$revoked, 'revocation_reason' => '   ']))), 'certificates_revocation_reason_check');
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns([...$revoked, 'revocation_reason' => str_repeat('a', 2001)]))), 'certificates_revocation_reason_check');
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow($revoked)), 'certificates_revoked_issued_check');
    // R6: is_current pasa a false solo al revocar.
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns(['is_current' => false]))), 'certificates_current_check');

    expect(DB::table('certificates')->insertGetId(cer21CertificateRow(cer21IssuedColumns([...$revoked, 'certificate_status_id' => cer21StatusId('REVOKED')]))))->toBeInt();
});

test('spec 021 FR-008 R9: certificate_code y verification_token_hash son únicos', function () {
    $first = cer21IssuedColumns();
    DB::table('certificates')->insert(cer21CertificateRow($first));

    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns(['certificate_code' => $first['certificate_code']]))), 'certificates_certificate_code_unique');
    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow(cer21IssuedColumns(['verification_token_hash' => $first['verification_token_hash']]))), 'certificates_verification_token_hash_unique');
});

test('spec 021 FR-003: un solo certificado vigente por solicitud y gestor; el revocado no cuenta', function () {
    $row = cer21CertificateRow();
    $pair = ['service_request_id' => $row['service_request_id'], 'gestor_organization_id' => $row['gestor_organization_id'], 'tenant_organization_id' => $row['tenant_organization_id']];
    $revokedId = DB::table('certificates')->insertGetId(cer21CertificateRow([...$pair, ...cer21IssuedColumns([
        'certificate_status_id' => cer21StatusId('REVOKED'),
        'is_current' => false,
        'revoked_at' => now(),
        'revoked_by_user_id' => User::factory()->create()->id,
        'revocation_reason' => 'Corrección',
    ])]));

    $currentId = DB::table('certificates')->insertGetId(cer21CertificateRow([...$pair, 'replaces_certificate_id' => $revokedId, 'version_number' => 2]));

    cer21Fails(fn () => DB::table('certificates')->insert(cer21CertificateRow($pair)), 'certificates_current_unique');

    // Otro gestor de la misma solicitud sí tiene su propio vigente (Clarification 5).
    expect($currentId)->toBeInt()
        ->and(DB::table('certificates')->insertGetId(cer21CertificateRow(['service_request_id' => $row['service_request_id']])))->toBeInt();
});

test('spec 021 R6: un borrador se edita y se borra con sus ítems y fuentes', function () {
    $id = cer21Draft();
    $item = cer21Item($id);
    cer21Source($item);

    DB::table('certificates')->where('id', $id)->update(['version' => 2]);
    DB::table('certificate_items')->where('id', $item)->update(['treated_from' => '2026-11-20', 'treated_until' => '2026-11-21', 'disposal_method' => 'Otro']);

    expect(DB::table('certificates')->where('id', $id)->delete())->toBe(1)
        ->and(DB::table('certificate_items')->where('certificate_id', $id)->exists())->toBeFalse()
        ->and(DB::table('certificate_item_sources')->where('certificate_item_id', $item)->exists())->toBeFalse();
});

test('spec 021 FR-009 D-CER-05: un emitido no cambia salvo entrega y revocación, y no se borra', function () {
    $id = cer21Issued(['delivery_status' => 'PENDING_ENABLEMENT']);

    foreach ([
        ['certificate_code' => 'CER-2026-999999'],
        ['issued_at' => now()->subDay()],
        ['pdf_sha256' => str_repeat('c', 64)],
        ['signer_name' => 'Otro'],
        ['subgestor_organization_id' => Organization::factory()->create()->id],
        ['certificate_status_id' => cer21StatusId('DRAFT')],
    ] as $change) {
        cer21Fails(fn () => DB::table('certificates')->where('id', $id)->update($change), 'certificates: un certificado emitido no cambia');
    }

    // FR-014: habilitar, retener y pedir corrección cambian solo la entrega.
    DB::table('certificates')->where('id', $id)->update(['delivery_status' => 'RETAINED', 'version' => 2, 'updated_at' => now()]);
    DB::table('certificates')->where('id', $id)->update([
        'delivery_status' => 'AVAILABLE', 'made_available_at' => now(), 'made_available_by' => User::factory()->create()->id, 'version' => 3,
    ]);

    // FR-020: revocar.
    DB::table('certificates')->where('id', $id)->update([
        'certificate_status_id' => cer21StatusId('REVOKED'),
        'is_current' => false,
        'revoked_at' => now(),
        'revoked_by_user_id' => User::factory()->create()->id,
        'revocation_reason' => 'Fecha de tratamiento errada',
        'version' => 4,
    ]);

    // Revocado: ni vuelve a vigente ni se revoca otra vez.
    cer21Fails(fn () => DB::table('certificates')->where('id', $id)->update(['is_current' => true, 'revoked_at' => null, 'revoked_by_user_id' => null, 'revocation_reason' => null]), 'certificates: un certificado emitido no cambia');
    cer21Fails(fn () => DB::table('certificates')->where('id', $id)->update(['revocation_reason' => 'Otro motivo']), 'certificates: un certificado emitido no cambia');

    cer21Fails(fn () => DB::table('certificates')->where('id', $id)->delete(), 'certificates: un certificado emitido no se borra');

    expect(DB::table('certificates')->where('id', $id)->value('certificate_code'))->not->toBeNull();
});

test('spec 021 FR-009: los ítems y fuentes de un emitido no se agregan, cambian ni borran', function () {
    $draft = cer21Draft();
    $item = cer21Item($draft);
    $source = cer21Source($item);
    // T042 H1: solo se emite con las fuentes en una distribución confirmada.
    WeightDistribution::query()->findOrFail(WeightDistributionLine::query()->findOrFail($source['line'])->weight_distribution_id)->forceFill([
        'weight_distribution_status_id' => WeightDistributionFactory::statusId(WeightDistributionStatus::CONFIRMED),
        'confirmed_at' => now(),
    ])->save();
    CertificateSignatureFactory::completeSlots($draft);
    DB::table('certificates')->where('id', $draft)->update(cer21IssuedColumns());

    cer21Fails(fn () => DB::table('certificate_items')->where('id', $item)->update(['quantity_kg' => '11.000']), 'certificate_items: el certificado está emitido');
    cer21Fails(fn () => DB::table('certificate_items')->where('id', $item)->delete(), 'certificate_items: el certificado está emitido');
    cer21Fails(fn () => cer21Item($draft), 'certificate_items: el certificado está emitido');
    cer21Fails(fn () => DB::table('certificate_item_sources')->where('certificate_item_id', $item)->update(['quantity_kg' => '1.000']), 'certificate_item_sources: el certificado está emitido');
    cer21Fails(fn () => DB::table('certificate_item_sources')->where('certificate_item_id', $item)->delete(), 'certificate_item_sources: el certificado está emitido');
    cer21Fails(fn () => cer21Source($item), 'certificate_item_sources: el certificado está emitido');

    expect(DB::table('certificate_item_sources')->where('weight_distribution_line_id', $source['line'])->count())->toBe(1);
});

test('spec 021 Clarification 25 FR-006: cantidad mayor que 0, desde <= hasta y un residuo por certificado', function () {
    $draft = cer21Draft();
    $waste = Waste::factory()->create()->id;

    cer21Fails(fn () => cer21Item($draft, ['quantity_kg' => '0.000']), 'certificate_items_quantity_kg_check');
    cer21Fails(fn () => cer21Item($draft, ['treated_from' => '2026-11-22', 'treated_until' => '2026-11-21']), 'certificate_items_treated_range_check');

    cer21Item($draft, ['waste_id' => $waste, 'treated_from' => '2026-11-21', 'treated_until' => '2026-11-21']);

    cer21Fails(fn () => cer21Item($draft, ['waste_id' => $waste]), 'certificate_items_certificate_id_waste_id_unique');
});

test('spec 021 FR-014 FR-019 FR-025: eventos de entrega, descargas y verificaciones son de solo inserción', function () {
    $id = cer21Issued();
    $user = User::factory()->create();
    $organization = Organization::factory()->create()->id;

    $event = DB::table('certificate_delivery_events')->insertGetId([
        'certificate_id' => $id, 'event_type' => 'RETAINED', 'note' => 'Cartera pendiente', 'user_id' => $user->id, 'organization_id' => $organization,
    ]);
    DB::table('certificate_delivery_events')->insert(['certificate_id' => $id, 'event_type' => 'ENABLED', 'note' => null, 'user_id' => $user->id, 'organization_id' => $organization]);
    $download = DB::table('certificate_downloads')->insertGetId(['certificate_id' => $id, 'user_id' => $user->id, 'organization_id' => $organization]);
    $verification = DB::table('certificate_verifications')->insertGetId(['certificate_id' => $id, 'result' => 'VALID']);
    DB::table('certificate_verifications')->insert(['certificate_id' => null, 'result' => 'NOT_FOUND']);

    // Nota obligatoria salvo ENABLED, 1–2000; tipos y resultados cerrados.
    foreach (['RETAINED', 'CORRECTION_REQUESTED', 'CORRECTION_ANSWERED'] as $type) {
        cer21Fails(fn () => DB::table('certificate_delivery_events')->insert(['certificate_id' => $id, 'event_type' => $type, 'note' => ' ', 'user_id' => $user->id, 'organization_id' => $organization]), 'certificate_delivery_events_note_check');
    }
    cer21Fails(fn () => DB::table('certificate_delivery_events')->insert(['certificate_id' => $id, 'event_type' => 'RETAINED', 'note' => str_repeat('a', 2001), 'user_id' => $user->id, 'organization_id' => $organization]), 'certificate_delivery_events_note_check');
    cer21Fails(fn () => DB::table('certificate_delivery_events')->insert(['certificate_id' => $id, 'event_type' => 'DELIVERED', 'note' => 'x', 'user_id' => $user->id, 'organization_id' => $organization]), 'certificate_delivery_events_event_type_check');
    cer21Fails(fn () => DB::table('certificate_verifications')->insert(['certificate_id' => $id, 'result' => 'OK']), 'certificate_verifications_result_check');

    cer21Fails(fn () => DB::table('certificate_delivery_events')->where('id', $event)->update(['note' => 'Otra']), 'solo inserción');
    cer21Fails(fn () => DB::table('certificate_delivery_events')->where('id', $event)->delete(), 'solo inserción');
    cer21Fails(fn () => DB::table('certificate_downloads')->where('id', $download)->update(['user_id' => User::factory()->create()->id]), 'solo inserción');
    cer21Fails(fn () => DB::table('certificate_downloads')->where('id', $download)->delete(), 'solo inserción');
    cer21Fails(fn () => DB::table('certificate_verifications')->where('id', $verification)->update(['result' => 'REVOKED']), 'solo inserción');
    cer21Fails(fn () => DB::table('certificate_verifications')->where('id', $verification)->delete(), 'solo inserción');

    expect(DB::table('certificate_delivery_events')->count())->toBe(2)
        ->and(DB::table('certificate_downloads')->count())->toBe(1)
        ->and(DB::table('certificate_verifications')->count())->toBe(2);
});

test('spec 021 FR-026 FR-027: certificado del tercero, uno vigente por solicitud y gestor externo, reemplazo con motivo y sin DELETE', function () {
    $carrier = Organization::factory()->create();
    $external = Organization::factory()->create();
    $request = WasteServiceRequest::factory()->create();
    $row = fn (array $overrides = []) => array_replace([
        'uuid' => (string) Str::uuid(),
        'tenant_organization_id' => $carrier->id,
        'service_request_id' => $request->id,
        'external_gestor_organization_id' => $external->id,
        'generator_organization_id' => $request->organization_id,
        'generator_branch_id' => $request->branch_id,
        'file_id' => File::factory()->create()->id,
        'external_certificate_number' => 'EXT-1',
        'external_issued_on' => '2026-11-20',
        'external_gestor_name' => 'Gestor externo SAS',
        'uploaded_by' => User::factory()->create()->id,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);

    $first = DB::table('third_party_certificates')->insertGetId($row());

    cer21Fails(fn () => DB::table('third_party_certificates')->insert($row()), 'third_party_certificates_current_unique');
    cer21Fails(fn () => DB::table('third_party_certificates')->insert($row(['is_current' => false, 'replaces_id' => $first])), 'third_party_certificates_replacement_check');
    cer21Fails(fn () => DB::table('third_party_certificates')->insert($row(['is_current' => false, 'replacement_reason' => 'Sin anterior'])), 'third_party_certificates_replacement_check');

    // Reemplazo: el anterior deja de ser vigente (único cambio permitido) y el nuevo lo enlaza.
    DB::table('third_party_certificates')->where('id', $first)->update(['is_current' => false, 'updated_at' => now()]);
    $second = DB::table('third_party_certificates')->insertGetId($row(['replaces_id' => $first, 'replacement_reason' => 'El gestor corrigió el número']));

    cer21Fails(fn () => DB::table('third_party_certificates')->where('id', $first)->update(['is_current' => true]), 'third_party_certificates: solo deja de ser vigente');
    cer21Fails(fn () => DB::table('third_party_certificates')->where('id', $second)->update(['external_certificate_number' => 'EXT-2']), 'third_party_certificates: solo deja de ser vigente');
    cer21Fails(fn () => DB::table('third_party_certificates')->where('id', $second)->delete(), 'third_party_certificates: no se borra');

    expect(DB::table('third_party_certificates')->where('is_current', true)->value('id'))->toBe($second);
});

test('spec 021 FR-008 R7: document_sequences admite la serie CERTIFICATE', function () {
    $platform = Organization::factory()->create();

    DB::table('document_sequences')->insert(['organization_id' => $platform->id, 'sequence_code' => 'CERTIFICATE', 'year' => 2026, 'last_value' => 1]);

    cer21Fails(fn () => DB::table('document_sequences')->insert(['organization_id' => $platform->id, 'sequence_code' => 'OTHER', 'year' => 2026, 'last_value' => 1]), 'document_sequences_code_check');

    foreach (['MANIFEST_LOAD', 'MANIFEST_UNLOAD', 'CONCILIATION'] as $code) {
        DB::table('document_sequences')->insert(['organization_id' => $platform->id, 'sequence_code' => $code, 'year' => 2026, 'last_value' => 1]);
    }

    expect(DB::table('document_sequences')->where('organization_id', $platform->id)->count())->toBe(4);
});

/** Distribución confirmada con una línea; devuelve la distribución y la línea. */
function cer21ConfirmedDistribution(): array
{
    $distribution = WeightDistribution::factory()->confirmed()->create();
    $group = WeightDistributionGroup::factory()->create([
        'weight_distribution_id' => $distribution->id,
        'unload_reception_group_id' => fn () => UnloadReceptionGroup::factory()->create(['unload_reception_id' => $distribution->unload_reception_id])->id,
    ]);
    $line = WeightDistributionLine::factory()->create(['weight_distribution_group_id' => $group->id]);

    return [$distribution, $line];
}

function cer21Annul(WeightDistribution $distribution): void
{
    DB::table('weight_distributions')->where('id', $distribution->id)->update([
        'weight_distribution_status_id' => WeightDistributionStatus::idFor(WeightDistributionStatus::ANNULLED),
        'annulled_at' => now(),
        'annulled_by_user_id' => User::factory()->create()->id,
        'annulment_reason' => 'Error de reparto',
        'version' => $distribution->version + 1,
        'updated_at' => now(),
    ]);
}

describe('spec 021 FR-022 ECO-441 R13: trigger weight_distributions_not_certified', function () {
    beforeEach(function () {
        $this->seed(OrganizationStatusSeeder::class);
        $this->seed(PlatformOrganizationSeeder::class);
        $this->seed(WeightDistributionStatusSeeder::class);
    });

    test('spec 021 FR-022: no se anula una distribución que respalda un certificado emitido vigente', function () {
        [$distribution, $line] = cer21ConfirmedDistribution();
        $certificate = cer21Draft();
        cer21Source(cer21Item($certificate), $line);
        CertificateSignatureFactory::completeSlots($certificate);
        DB::table('certificates')->where('id', $certificate)->update(cer21IssuedColumns());

        cer21Fails(fn () => cer21Annul($distribution), 'weight_distributions: la distribución respalda un certificado emitido vigente');

        expect(DB::table('weight_distributions')->where('id', $distribution->id)->value('annulled_at'))->toBeNull();
    });

    test('spec 021 FR-022: con solo un borrador, o con el certificado revocado, la anulación pasa', function (bool $issuedThenRevoked) {
        [$distribution, $line] = cer21ConfirmedDistribution();
        $certificate = cer21Draft();
        cer21Source(cer21Item($certificate), $line);

        if ($issuedThenRevoked) {
            CertificateSignatureFactory::completeSlots($certificate);
            DB::table('certificates')->where('id', $certificate)->update(cer21IssuedColumns());
            DB::table('certificates')->where('id', $certificate)->update([
                'certificate_status_id' => cer21StatusId('REVOKED'),
                'is_current' => false,
                'revoked_at' => now(),
                'revoked_by_user_id' => User::factory()->create()->id,
                'revocation_reason' => 'Corrección',
            ]);
        }

        cer21Annul($distribution);

        expect(DB::table('weight_distributions')->where('id', $distribution->id)->value('annulled_at'))->not->toBeNull();
    })->with(['borrador' => false, 'revocado' => true]);

    test('spec 021 FR-022: una distribución sin certificado se anula como en la spec 020', function () {
        [$distribution] = cer21ConfirmedDistribution();

        cer21Annul($distribution);

        expect(DB::table('weight_distributions')->where('id', $distribution->id)->value('annulled_at'))->not->toBeNull();
    });
});

test('spec 021 data-model: las FK principales protegen la historia (sin borrado en cascada desde la solicitud)', function () {
    $id = cer21Issued();
    $requestId = DB::table('certificates')->where('id', $id)->value('service_request_id');

    cer21Fails(fn () => DB::table('waste_service_requests')->where('id', $requestId)->delete());

    expect(Branch::query()->count())->toBeGreaterThan(0);
});
