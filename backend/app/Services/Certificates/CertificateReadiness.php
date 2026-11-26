<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Models\CertificateItemSource;
use App\Models\CertificateStatus;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Models\WeightDistribution;
use App\Services\SecurityEventLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Spec 021 (T015; research R2, R4, R6; FR-001 a FR-004): crea el borrador
 * del certificado de un par (solicitud de servicio, gestor) cuando está
 * listo (`CertificateDraftBuilder::build()`).
 *
 * Idempotente: bloquea la solicitud (`lockForUpdate`) y, si ya hay un
 * certificado vigente del par (borrador, emitido no revocado), lo devuelve;
 * el UNIQUE parcial `certificates_current_unique` es la última defensa (su
 * violación cuenta como "ya existe"). El borrador nace en DRAFT sin pasar por
 * el motor (estado inicial, R6). No toca la distribución, la recepción, la
 * conciliación ni el manifiesto (FR-004); solo lee las distribuciones
 * `FOR SHARE` (T042 H1, `CertificateDraftBuilder::confirmedLines()`).
 *
 * La dispara el job `PrepareCertificates` (después de confirmar una
 * distribución), el comando `certificates:backfill` y la revocación
 * (`CertificateService::revoke()`, en su misma transacción).
 *
 * Nueva versión (FR-021, RN-131/132): si el par ya tuvo un certificado
 * revocado que aún no tiene sucesor, el borrador nace enlazado a él
 * (`replaces_certificate_id`, `version_number + 1`) con las fechas de
 * tratamiento y el método de disposición del revocado precargados por
 * residuo; las cantidades y fuentes son las de la distribución vigente. Así
 * da igual si nace al revocar o después, cuando la solicitud vuelve a estar
 * lista (p. ej. tras anular y confirmar de nuevo la distribución).
 */
class CertificateReadiness
{
    private const CURRENT_UNIQUE_CONSTRAINT = 'certificates_current_unique';

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{certificate: ?Certificate, created: bool}
     */
    public function evaluate(int $serviceRequestId, int $gestorOrganizationId, ?User $trigger = null, array $context = []): array
    {
        try {
            return DB::transaction(fn () => $this->prepare($serviceRequestId, $gestorOrganizationId, $trigger, $context));
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getMessage(), self::CURRENT_UNIQUE_CONSTRAINT)) {
                throw $exception;
            }

            return ['certificate' => self::current($serviceRequestId, $gestorOrganizationId), 'created' => false];
        }
    }

    /**
     * Los pares de la distribución (R2), cada uno evaluado aparte.
     *
     * @return list<array{certificate: ?Certificate, created: bool}>
     */
    public function evaluateDistribution(WeightDistribution $distribution, ?User $trigger = null): array
    {
        return array_map(
            fn (array $pair) => $this->evaluate($pair['service_request_id'], $pair['gestor_organization_id'], $trigger),
            CertificateDraftBuilder::pairsForDistribution($distribution),
        );
    }

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{certificate: ?Certificate, created: bool}
     */
    private function prepare(int $serviceRequestId, int $gestorOrganizationId, ?User $trigger, array $context): array
    {
        $request = WasteServiceRequest::query()->whereKey($serviceRequestId)->lockForUpdate()->first();

        if ($request === null) {
            return ['certificate' => null, 'created' => false];
        }

        $existing = self::current($serviceRequestId, $gestorOrganizationId);

        if ($existing !== null) {
            return ['certificate' => $existing, 'created' => false];
        }

        $draft = CertificateDraftBuilder::build($request, $gestorOrganizationId);

        if ($draft === null) {
            return ['certificate' => null, 'created' => false];
        }

        $replaces = self::revokedWithoutSuccessor($serviceRequestId, $gestorOrganizationId);
        $certificate = $this->insert($request, $gestorOrganizationId, $draft, $replaces);

        SecurityEventLogger::log($context, 'CERTIFICATE_DRAFT_CREATED', 'SUCCESS', 'Borrador de certificado preparado.', $trigger, [
            'certificate_id' => $certificate->id,
            'service_request_id' => $request->id,
            'gestor_organization_id' => $gestorOrganizationId,
            'subgestor_organization_id' => $certificate->subgestor_organization_id,
            'item_count' => count($draft['items']),
            'replaces_certificate_id' => $replaces?->id,
        ]);

        if ($replaces !== null) {
            SecurityEventLogger::log($context, 'CERTIFICATE_NEW_VERSION', 'SUCCESS', 'Nueva versión del certificado revocado en borrador.', $trigger, [
                'certificate_id' => $certificate->id,
                'replaces_certificate_id' => $replaces->id,
                'version_number' => $certificate->version_number,
                'service_request_id' => $request->id,
                'gestor_organization_id' => $gestorOrganizationId,
            ]);
        }

        return ['certificate' => $certificate->fresh(), 'created' => true];
    }

    /**
     * @param  array{subgestor_organization_id: ?int, items: list<array<string, mixed>>}  $draft
     */
    private function insert(WasteServiceRequest $request, int $gestorOrganizationId, array $draft, ?Certificate $replaces): Certificate
    {
        $certificate = new Certificate([
            'tenant_organization_id' => $gestorOrganizationId,
            'gestor_organization_id' => $gestorOrganizationId,
            'service_request_id' => $request->id,
            'generator_organization_id' => $request->organization_id,
            'generator_branch_id' => $request->branch_id,
            'subgestor_organization_id' => $draft['subgestor_organization_id'],
            'replaces_certificate_id' => $replaces?->id,
            'version_number' => $replaces === null ? 1 : $replaces->version_number + 1,
        ]);
        $certificate->forceFill(['certificate_status_id' => CertificateStatus::idFor(CertificateStatus::DRAFT)])->save();

        $previous = $replaces === null ? collect() : $replaces->items()->get()->keyBy('waste_id');
        $sources = [];

        foreach ($draft['items'] as $item) {
            /** @var CertificateItem|null $preloaded */
            $preloaded = $previous->get($item['waste_id']);

            $created = CertificateItem::query()->create([
                'certificate_id' => $certificate->id,
                'waste_id' => $item['waste_id'],
                'quantity_kg' => $item['quantity_kg'],
                'treatment_id' => $item['treatment_id'],
                'treatment_name_snapshot' => $item['treatment_name_snapshot'],
                'disposal_method' => $preloaded?->disposal_method ?? $item['disposal_method'],
                'first_received_on' => $item['first_received_on'],
                'treated_from' => $preloaded?->treated_from?->toDateString(),
                'treated_until' => $preloaded?->treated_until?->toDateString(),
            ]);

            foreach ($item['sources'] as $source) {
                $sources[] = ['certificate_item_id' => $created->id, ...$source];
            }
        }

        foreach (array_chunk($sources, 500) as $chunk) {
            CertificateItemSource::query()->insert($chunk);
        }

        return $certificate;
    }

    /** FR-021: la última versión revocada del par sin sucesor, a la que reemplaza el nuevo borrador. */
    private static function revokedWithoutSuccessor(int $serviceRequestId, int $gestorOrganizationId): ?Certificate
    {
        return Certificate::query()
            ->where('service_request_id', $serviceRequestId)
            ->where('gestor_organization_id', $gestorOrganizationId)
            ->whereNotNull('revoked_at')
            ->whereDoesntHave('replacedBy')
            ->orderByDesc('version_number')->orderByDesc('id')
            ->first();
    }

    private static function current(int $serviceRequestId, int $gestorOrganizationId): ?Certificate
    {
        return Certificate::query()->current()
            ->where('service_request_id', $serviceRequestId)
            ->where('gestor_organization_id', $gestorOrganizationId)
            ->first();
    }
}
