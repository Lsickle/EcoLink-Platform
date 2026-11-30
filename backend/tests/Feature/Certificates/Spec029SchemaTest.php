<?php

use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Services\Certificates\CertificateReadiness;
use Database\Factories\CertificateFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CertificateScenario;

// Spec 029 (T002; FR-001, FR-003, FR-009): firmas por casilla y vigencia opcional.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    $this->draft = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
    $this->row = fn (array $over = []) => [
        'uuid' => (string) Str::uuid(), 'certificate_id' => $this->draft->id, 'slot' => 'OPERATIONS', 'user_id' => $this->s->gestorAdmin->id,
        'signer_name' => 'Ana', 'signer_document_type' => 'CC', 'signer_document_number' => '1', 'signature_sha256' => str_repeat('a', 64),
        'signed_content_hash' => str_repeat('b', 64), 'signed_at' => now(), 'created_at' => now(), 'updated_at' => now(), ...$over,
    ];
});

test('spec 029 FR-003: certificate_signatures con una firma por casilla y casillas cerradas', function () {
    expect(Schema::hasColumns('certificate_signatures', [
        'id', 'uuid', 'certificate_id', 'slot', 'user_id', 'signer_name', 'signer_document_type', 'signer_document_number',
        'signature_file_id', 'signature_sha256', 'signed_content_hash', 'signed_ip', 'signed_user_agent', 'signed_at',
    ]))->toBeTrue();

    DB::table('certificate_signatures')->insert(($this->row)());

    expect(fn () => DB::transaction(fn () => DB::table('certificate_signatures')->insert(($this->row)())))->toThrow(QueryException::class, 'certificate_signatures_certificate_slot_unique')
        ->and(fn () => DB::transaction(fn () => DB::table('certificate_signatures')->insert(($this->row)(['slot' => 'TECHNICAL']))))->toThrow(QueryException::class, 'certificate_signatures_slot_check');
});

test('spec 029 FR-004: las firmas de un borrador se borran con él; las de un emitido no cambian ni se borran', function () {
    DB::table('certificate_signatures')->insert(($this->row)());
    $signature = CertificateSignature::query()->sole();

    $issued = Certificate::factory()->create();
    DB::table('certificate_signatures')->insert(($this->row)(['certificate_id' => $issued->id]));
    Closure::bind(fn (Certificate $certificate) => static::issue($certificate), null, CertificateFactory::class)($issued);
    // La factory completa las otras dos casillas para emitir (B5, N4).
    $frozen = CertificateSignature::query()->where('certificate_id', $issued->id)->where('slot', 'OPERATIONS')->sole();

    expect(fn () => DB::transaction(fn () => DB::table('certificate_signatures')->insert(($this->row)(['certificate_id' => $issued->id, 'slot' => 'LOGISTICS']))))->toThrow(QueryException::class, 'emitido');

    expect(fn () => DB::transaction(fn () => DB::table('certificate_signatures')->where('id', $frozen->id)->delete()))->toThrow(QueryException::class, 'emitido')
        ->and(fn () => DB::transaction(fn () => DB::table('certificate_signatures')->where('id', $frozen->id)->update(['signer_name' => 'X'])))->toThrow(QueryException::class, 'emitido');

    $this->draft->delete();
    expect(CertificateSignature::query()->whereKey($signature->id)->exists())->toBeFalse();
});

test('spec 029 FR-009: un emitido nuevo no necesita fecha de vencimiento (sí la retención)', function () {
    $definition = DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'certificates_issued_check'")->def;

    expect($definition)->not->toContain('expires_at IS NOT NULL')
        ->and($definition)->toContain('retain_until');
});
