<?php

use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\CertificateDownload;
use App\Models\CertificateItem;
use App\Models\CertificateItemSource;
use App\Models\CertificateStatus;
use App\Models\CertificateVerification;
use App\Models\ThirdPartyCertificate;
use App\Models\WeightDistributionLine;
use Database\Seeders\CertificateStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Support\Facades\Crypt;

// Spec 021 (T006; data-model §1–§6, research R6 y R9): modelos y factories
// del certificado, sus residuos, fuentes, eventos de entrega, descargas,
// verificaciones y el certificado del tercero.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(CertificateStatusSeeder::class);
});

test('spec 021 R6: el borrador de la factory es DRAFT, vigente, sin número ni entrega, con las partes de la solicitud', function () {
    $certificate = Certificate::factory()->create()->fresh();

    expect($certificate->statusCode())->toBe(CertificateStatus::DRAFT)
        ->and($certificate->isIssued())->toBeFalse()
        ->and($certificate->isRevoked())->toBeFalse()
        ->and($certificate->isExpired())->toBeFalse()
        ->and($certificate->is_current)->toBeTrue()
        ->and($certificate->version)->toBe(1)
        ->and($certificate->version_number)->toBe(1)
        ->and($certificate->certificate_code)->toBeNull()
        ->and($certificate->delivery_status)->toBeNull()
        ->and($certificate->tenant_organization_id)->toBe($certificate->gestor_organization_id)
        ->and($certificate->generator_organization_id)->toBe($certificate->serviceRequest->organization_id)
        ->and($certificate->generator_branch_id)->toBe($certificate->serviceRequest->branch_id)
        ->and($certificate->uuid)->not->toBeNull();
});

test('spec 021 FR-009 FR-012: issued() emite con número, fechas a 5 años, PDF, firma, token y entrega AVAILABLE sin Subgestor', function () {
    $certificate = Certificate::factory()
        ->has(CertificateItem::factory()->count(2), 'items')
        ->issued()
        ->create()
        ->fresh();

    expect($certificate->statusCode())->toBe(CertificateStatus::ISSUED)
        ->and($certificate->isIssued())->toBeTrue()
        ->and($certificate->certificate_code)->toMatch('/^CER-\d{4}-\d{6}$/')
        ->and($certificate->expires_at->equalTo($certificate->issued_at->copy()->addYears(5)))->toBeTrue()
        ->and($certificate->retain_until->equalTo($certificate->issued_at->copy()->addYears(5)))->toBeTrue()
        ->and($certificate->pdfFile)->not->toBeNull()
        ->and($certificate->signedBy)->not->toBeNull()
        ->and($certificate->delivery_status)->toBe(Certificate::DELIVERY_AVAILABLE)
        ->and($certificate->made_available_at)->not->toBeNull()
        ->and($certificate->items)->toHaveCount(2)
        ->and(hash('sha256', $certificate->verificationToken()))->toBe($certificate->verification_token_hash)
        ->and(strlen($certificate->verificationToken()))->toBe(43);
});

test('spec 021 FR-013: pendingEnablement() deja el emitido por habilitar para el Subgestor', function () {
    $certificate = Certificate::factory()->pendingEnablement()->create()->fresh();

    expect($certificate->isIssued())->toBeTrue()
        ->and($certificate->subgestor_organization_id)->not->toBeNull()
        ->and($certificate->subgestorOrganization)->not->toBeNull()
        ->and($certificate->delivery_status)->toBe(Certificate::DELIVERY_PENDING_ENABLEMENT)
        ->and($certificate->made_available_at)->toBeNull();
});

test('spec 021 FR-014: available() con Subgestor queda habilitado', function () {
    $certificate = Certificate::factory()->pendingEnablement()->available()->create()->fresh();

    expect($certificate->delivery_status)->toBe(Certificate::DELIVERY_AVAILABLE)
        ->and($certificate->subgestor_organization_id)->not->toBeNull()
        ->and($certificate->made_available_at)->not->toBeNull()
        ->and($certificate->madeAvailableBy)->not->toBeNull();
});

test('spec 021 FR-020: revoked() queda REVOKED, no vigente, con quién, cuándo y por qué; la nueva versión lo enlaza', function () {
    $revoked = Certificate::factory()->revoked()->create()->fresh();
    $next = Certificate::factory()->create([
        'service_request_id' => $revoked->service_request_id,
        'gestor_organization_id' => $revoked->gestor_organization_id,
        'replaces_certificate_id' => $revoked->id,
        'version_number' => 2,
    ]);

    expect($revoked->statusCode())->toBe(CertificateStatus::REVOKED)
        ->and($revoked->isRevoked())->toBeTrue()
        ->and($revoked->isIssued())->toBeTrue()
        ->and($revoked->is_current)->toBeFalse()
        ->and($revoked->revokedBy)->not->toBeNull()
        ->and($revoked->revocation_reason)->not->toBeEmpty()
        ->and($revoked->replacedBy?->id)->toBe($next->id)
        ->and($next->replaces?->id)->toBe($revoked->id);
});

test('spec 021 FR-019: vencido es calculado (expires_at en el pasado), no un estado', function () {
    $certificate = Certificate::factory()->issued()->create();

    expect($certificate->isExpired())->toBeFalse();

    $this->travel(5)->years();
    $this->travel(1)->days();

    expect($certificate->fresh()->isExpired())->toBeTrue()
        ->and($certificate->fresh()->statusCode())->toBe(CertificateStatus::ISSUED);
});

test('spec 021 R9: el token y su hash no se serializan', function () {
    $array = Certificate::factory()->issued()->create()->fresh()->toArray();

    expect($array)->not->toHaveKey('verification_token_hash')
        ->and($array)->not->toHaveKey('verification_token_encrypted');
});

test('spec 021 data-model: estado, número, firma, token, entrega y revocación quedan fuera de $fillable', function () {
    $fillable = (new Certificate)->getFillable();

    foreach ([
        'certificate_status_id', 'is_current', 'certificate_code', 'issued_at', 'expires_at', 'retain_until',
        'signed_by_user_id', 'signer_name', 'signature_file_id', 'pdf_file_id', 'pdf_sha256', 'verification_token_hash',
        'verification_token_encrypted', 'delivery_status', 'made_available_at', 'made_available_by', 'revoked_at',
        'revoked_by_user_id', 'revocation_reason', 'version',
    ] as $column) {
        expect($fillable)->not->toContain($column);
    }

    expect($fillable)->toContain('service_request_id', 'gestor_organization_id', 'generator_organization_id', 'subgestor_organization_id');
});

test('spec 021 R1 R13: ítem, fuentes, eventos, descargas y verificaciones con sus relaciones', function () {
    $certificate = Certificate::factory()->create();
    $item = CertificateItem::factory()->create(['certificate_id' => $certificate->id, 'quantity_kg' => '12.500']);
    $line = WeightDistributionLine::factory()->create();
    $source = CertificateItemSource::factory()->create(['certificate_item_id' => $item->id, 'weight_distribution_line_id' => $line->id]);

    $issued = Certificate::factory()->pendingEnablement()->create();
    $event = CertificateDeliveryEvent::factory()->create(['certificate_id' => $issued->id, 'event_type' => CertificateDeliveryEvent::RETAINED, 'note' => 'Cartera']);
    $download = CertificateDownload::factory()->create(['certificate_id' => $issued->id]);
    $verification = CertificateVerification::factory()->create(['certificate_id' => $issued->id, 'result' => CertificateVerification::RESULT_VALID]);

    expect($item->fresh()->quantity_kg)->toBe('12.500')
        ->and($item->certificate->id)->toBe($certificate->id)
        ->and($item->waste)->not->toBeNull()
        ->and($item->treatment)->not->toBeNull()
        ->and($item->sources()->count())->toBe(1)
        ->and($source->item->id)->toBe($item->id)
        ->and($source->line->id)->toBe($line->id)
        ->and($source->requestItem)->not->toBeNull()
        ->and($issued->deliveryEvents()->count())->toBe(1)
        ->and($event->created_at)->not->toBeNull()
        ->and($event->user)->not->toBeNull()
        ->and($download->certificate->id)->toBe($issued->id)
        ->and($verification->certificate->id)->toBe($issued->id)
        ->and($issued->downloads()->count())->toBe(1)
        ->and($issued->verifications()->count())->toBe(1);
});

test('spec 021 FR-026 FR-027: certificado del tercero con su versión anterior', function () {
    $first = ThirdPartyCertificate::factory()->create();
    $first->forceFill(['is_current' => false])->save();
    $second = ThirdPartyCertificate::factory()->replacing($first, 'El gestor corrigió el número')->create();

    expect($second->fresh()->is_current)->toBeTrue()
        ->and($second->replaces->id)->toBe($first->id)
        ->and($second->service_request_id)->toBe($first->service_request_id)
        ->and($second->external_gestor_organization_id)->toBe($first->external_gestor_organization_id)
        ->and($second->file)->not->toBeNull()
        ->and($second->uploadedBy)->not->toBeNull()
        ->and($second->external_issued_on->toDateString())->toBe($first->external_issued_on->toDateString());
});

test('spec 021 R9: el mensaje 404 del certificado es único', function () {
    expect(Certificate::NOT_FOUND_MESSAGE)->toBe('No se encontró el certificado.');
});

test('spec 021 FR-009: Crypt descifra el token guardado', function () {
    $certificate = Certificate::factory()->issued()->create()->fresh();

    expect(Crypt::decryptString($certificate->verification_token_encrypted))->toBe($certificate->verificationToken());
});
