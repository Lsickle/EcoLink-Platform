<?php

namespace Database\Factories;

use App\Models\Certificate;
use App\Models\CertificateStatus;
use App\Models\File;
use App\Models\Organization;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Crypt;

/**
 * Spec 021 (T006): certificado en DRAFT de una solicitud de servicio, con el
 * generador y la sede de la solicitud y un gestor emisor (= tenant).
 *
 * Estados: `draft()` (por defecto), `issued()`, `pendingEnablement()` (con
 * Subgestor, por habilitar), `available()` (habilitado/disponible) y
 * `revoked()`. Los de emisión se aplican en `afterCreating` con un UPDATE
 * sobre el borrador ya insertado, como la emisión real: así
 * `->has(CertificateItem::factory(), 'items')` inserta los residuos antes de
 * que el trigger `certificate_items_frozen` congele el certificado. Se
 * pueden encadenar (`pendingEnablement()->available()`, `issued()->revoked()`):
 * cada paso emite solo si aún es borrador. No aplican con `make()`.
 *
 * El estado del catálogo se busca por código; si no está sembrado
 * (`CertificateStatusSeeder`), se crea uno.
 *
 * @extends Factory<Certificate>
 */
class CertificateFactory extends Factory
{
    protected $model = Certificate::class;

    public function definition(): array
    {
        return [
            'service_request_id' => WasteServiceRequest::factory(),
            'generator_organization_id' => fn (array $attributes) => self::request($attributes)->organization_id,
            'generator_branch_id' => fn (array $attributes) => self::request($attributes)->branch_id,
            'gestor_organization_id' => Organization::factory(),
            'tenant_organization_id' => fn (array $attributes) => $attributes['gestor_organization_id'],
            'subgestor_organization_id' => null,
            'certificate_status_id' => fn () => self::statusId(CertificateStatus::DRAFT),
            'version_number' => 1,
        ];
    }

    public function draft(): static
    {
        return $this->state(['certificate_status_id' => fn () => self::statusId(CertificateStatus::DRAFT)]);
    }

    /** FR-009, FR-012: emitido; sin Subgestor queda AVAILABLE, con Subgestor PENDING_ENABLEMENT. */
    public function issued(): static
    {
        return $this->afterCreating(fn (Certificate $certificate) => self::issue($certificate));
    }

    /** FR-013: con Subgestor, emitido y por habilitar. */
    public function pendingEnablement(): static
    {
        return $this
            ->state(['subgestor_organization_id' => Organization::factory()])
            ->afterCreating(function (Certificate $certificate) {
                self::issue($certificate);
                $certificate->forceFill(['delivery_status' => Certificate::DELIVERY_PENDING_ENABLEMENT, 'made_available_at' => null, 'made_available_by' => null])->save();
            });
    }

    /** FR-012, FR-014: disponible para el generador (habilitado por el Subgestor si lo hay). */
    public function available(): static
    {
        return $this->afterCreating(function (Certificate $certificate) {
            self::issue($certificate);
            $certificate->forceFill([
                'delivery_status' => Certificate::DELIVERY_AVAILABLE,
                'made_available_at' => $certificate->made_available_at ?? now(),
                'made_available_by' => $certificate->made_available_by ?? User::factory()->create([
                    'tenant_organization_id' => $certificate->subgestor_organization_id ?? $certificate->gestor_organization_id,
                ])->id,
            ])->save();
        });
    }

    /** FR-020: revocado (no vigente), con quién, cuándo y por qué. */
    public function revoked(): static
    {
        return $this->afterCreating(function (Certificate $certificate) {
            self::issue($certificate);
            $certificate->forceFill([
                'certificate_status_id' => self::statusId(CertificateStatus::REVOKED),
                'is_current' => false,
                'revoked_at' => now(),
                'revoked_by_user_id' => User::factory()->create(['tenant_organization_id' => $certificate->gestor_organization_id])->id,
                'revocation_reason' => 'Fecha de tratamiento errada.',
            ])->save();
        });
    }

    public static function statusId(string $code): int
    {
        return CertificateStatus::query()->where('code', $code)->orderBy('id')->value('id')
            ?? CertificateStatus::factory()->create([
                'code' => $code,
                'tenant_organization_id' => Organization::query()->where('is_platform_tenant', true)->value('id') ?? Organization::factory(),
                'is_initial' => $code === CertificateStatus::DRAFT,
                'is_final' => $code === CertificateStatus::REVOKED,
            ])->id;
    }

    /** Emisión por UPDATE sobre el borrador (no hace nada si ya está emitido), con las tres casillas firmadas (spec 029, B5). */
    private static function issue(Certificate $certificate): void
    {
        if ($certificate->isIssued()) {
            return;
        }

        $issuedAt = now();
        $signer = User::factory()->create(['tenant_organization_id' => $certificate->gestor_organization_id]);

        // Spec 029 (B5, N4): el trigger exige las tres casillas firmadas para emitir
        // (se completan las que falten, con un solo trazo de relleno).
        CertificateSignatureFactory::completeSlots($certificate->id, $signer->id);

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $available = $certificate->subgestor_organization_id === null;

        $certificate->forceFill([
            'certificate_status_id' => self::statusId(CertificateStatus::ISSUED),
            'certificate_code' => sprintf('CER-%d-%06d', $issuedAt->year, fake()->unique()->numberBetween(1, 999999)),
            'issued_at' => $issuedAt,
            // Spec 029 (FR-009): sin vigencia; retención mínima.
            'expires_at' => null,
            'retain_until' => $issuedAt->copy()->addYears(Certificate::RETENTION_YEARS),
            'signed_by_user_id' => $signer->id,
            'signer_name' => $signer->name ?? 'Responsable técnico',
            'signer_document_type' => 'CC',
            'signer_document_number' => (string) fake()->numberBetween(10000000, 99999999),
            'signature_file_id' => File::factory()->create(['tenant_organization_id' => $certificate->gestor_organization_id])->id,
            'signature_sha256' => hash('sha256', fake()->uuid()),
            'signed_content_hash' => hash('sha256', fake()->uuid()),
            'pdf_file_id' => File::factory()->create(['tenant_organization_id' => $certificate->gestor_organization_id])->id,
            'pdf_sha256' => hash('sha256', fake()->uuid()),
            'verification_token_hash' => hash('sha256', $token),
            'verification_token_encrypted' => Crypt::encryptString($token),
            'delivery_status' => $available ? Certificate::DELIVERY_AVAILABLE : Certificate::DELIVERY_PENDING_ENABLEMENT,
            'made_available_at' => $available ? $issuedAt : null,
            'made_available_by' => $available ? $signer->id : null,
        ])->save();
    }

    private static function request(array $attributes): WasteServiceRequest
    {
        return WasteServiceRequest::query()->findOrFail($attributes['service_request_id']);
    }
}
