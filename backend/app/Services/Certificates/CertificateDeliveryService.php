<?php

namespace App\Services\Certificates;

use App\Events\CertificateAvailable;
use App\Events\CertificateCorrectionAnswered;
use App\Events\CertificateCorrectionRequested;
use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\User;
use App\Policies\CertificatePolicy;
use App\Services\SecurityEventLogger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 021 (T026; contracts §6; FR-012 a FR-016; research R6, R11;
 * Clarifications 23, 26, 28): entrega del certificado emitido por el
 * Subgestor (habilitar, retener, pedir corrección) y la respuesta del gestor
 * a una corrección. La entrega no es estado del motor (Clarification 7): se
 * escribe `delivery_status` (y `made_available_*` al habilitar), que el
 * trigger del emitido sí deja cambiar.
 *
 * En una transacción con el certificado bloqueado. Orden: borrador o
 * revocado → 422 `NOT_ISSUED`; estado de entrega que no admite la acción →
 * 422 `INVALID_DELIVERY_STATE`; `expected_version` distinta → 409
 * `CERTIFICATE_CHANGED`. Quién puede lo decide antes `CertificatePolicy`.
 *
 *   - habilitar: PENDING_ENABLEMENT o RETAINED → AVAILABLE;
 *   - retener: PENDING_ENABLEMENT → RETAINED (nota);
 *   - pedir corrección: PENDING_ENABLEMENT o RETAINED → CORRECTION_REQUESTED (nota);
 *   - responder corrección (gestor): CORRECTION_REQUESTED → PENDING_ENABLEMENT (nota).
 *
 * Cada acción deja su `certificate_delivery_events` (la nota vive solo ahí),
 * la auditoría SIN la nota (R11) y, después del commit, el evento por
 * permiso que corresponde (R11): habilitar → `CertificateAvailable` al
 * generador; pedir corrección → `CertificateCorrectionRequested` al gestor;
 * responder → `CertificateCorrectionAnswered` al Subgestor. Retener no avisa.
 */
class CertificateDeliveryService
{
    public const INVALID_DELIVERY_STATE = 'INVALID_DELIVERY_STATE';

    public const NOT_ISSUED = 'NOT_ISSUED';

    /** @param  array{ip?: string|null, user_agent?: string|null}  $context */
    public static function enable(Certificate $certificate, User $actor, int $expectedVersion, array $context = []): Certificate
    {
        return self::apply($certificate, $actor, $expectedVersion, CertificateDeliveryEvent::ENABLED, null, $context);
    }

    /** @param  array{ip?: string|null, user_agent?: string|null}  $context */
    public static function retain(Certificate $certificate, User $actor, int $expectedVersion, string $note, array $context = []): Certificate
    {
        return self::apply($certificate, $actor, $expectedVersion, CertificateDeliveryEvent::RETAINED, $note, $context);
    }

    /** @param  array{ip?: string|null, user_agent?: string|null}  $context */
    public static function requestCorrection(Certificate $certificate, User $actor, int $expectedVersion, string $note, array $context = []): Certificate
    {
        return self::apply($certificate, $actor, $expectedVersion, CertificateDeliveryEvent::CORRECTION_REQUESTED, $note, $context);
    }

    /** @param  array{ip?: string|null, user_agent?: string|null}  $context */
    public static function answerCorrection(Certificate $certificate, User $actor, int $expectedVersion, string $note, array $context = []): Certificate
    {
        return self::apply($certificate, $actor, $expectedVersion, CertificateDeliveryEvent::CORRECTION_ANSWERED, $note, $context);
    }

    /**
     * Estados de entrega desde los que se puede cada acción, y el destino.
     *
     * @return array{from: list<string>, to: string}
     */
    private static function rule(string $eventType): array
    {
        return match ($eventType) {
            CertificateDeliveryEvent::ENABLED => ['from' => [Certificate::DELIVERY_PENDING_ENABLEMENT, Certificate::DELIVERY_RETAINED], 'to' => Certificate::DELIVERY_AVAILABLE],
            CertificateDeliveryEvent::RETAINED => ['from' => [Certificate::DELIVERY_PENDING_ENABLEMENT], 'to' => Certificate::DELIVERY_RETAINED],
            CertificateDeliveryEvent::CORRECTION_REQUESTED => ['from' => [Certificate::DELIVERY_PENDING_ENABLEMENT, Certificate::DELIVERY_RETAINED], 'to' => Certificate::DELIVERY_CORRECTION_REQUESTED],
            CertificateDeliveryEvent::CORRECTION_ANSWERED => ['from' => [Certificate::DELIVERY_CORRECTION_REQUESTED], 'to' => Certificate::DELIVERY_PENDING_ENABLEMENT],
        };
    }

    /**
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private static function apply(Certificate $certificate, User $actor, int $expectedVersion, string $eventType, ?string $note, array $context): Certificate
    {
        return DB::transaction(function () use ($certificate, $actor, $expectedVersion, $eventType, $note, $context) {
            $locked = Certificate::query()->whereKey($certificate->id)->lockForUpdate()->firstOrFail();
            $rule = self::rule($eventType);

            if (! $locked->isIssued() || $locked->isRevoked()) {
                throw CodedUnprocessable::because(self::NOT_ISSUED, 'certificate', 'Solo se entrega un certificado emitido y vigente.');
            }

            if (! $locked->hasSubgestor() || ! in_array($locked->delivery_status, $rule['from'], true)) {
                throw CodedUnprocessable::because(self::INVALID_DELIVERY_STATE, 'delivery_status', 'El estado de entrega del certificado no permite esta acción.');
            }

            if ($expectedVersion !== $locked->version) {
                throw CodedConflict::because(CertificateService::CERTIFICATE_CHANGED, 'expected_version', 'El certificado cambió mientras lo consultaba. Recárguelo e intente de nuevo.');
            }

            $attributes = ['delivery_status' => $rule['to'], 'version' => $locked->version + 1];

            if ($eventType === CertificateDeliveryEvent::ENABLED) {
                $attributes['made_available_at'] = now();
                $attributes['made_available_by'] = $actor->id;
            }

            $locked->forceFill($attributes)->save();

            $deliveryEvent = CertificateDeliveryEvent::query()->create([
                'certificate_id' => $locked->id,
                'event_type' => $eventType,
                'note' => $note === null ? null : trim($note),
                'user_id' => $actor->id,
                'organization_id' => $actor->tenant_organization_id,
            ]);

            SecurityEventLogger::log($context, "CERTIFICATE_{$eventType}", 'SUCCESS', self::description($eventType), $actor, [
                'certificate_id' => $locked->id,
                'delivery_status' => $rule['to'],
                'version' => $locked->version,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            self::announce($locked, $eventType, $deliveryEvent->id);

            return $locked->fresh();
        });
    }

    private static function description(string $eventType): string
    {
        return match ($eventType) {
            CertificateDeliveryEvent::ENABLED => 'Certificado habilitado para el generador.',
            CertificateDeliveryEvent::RETAINED => 'Certificado retenido por el Subgestor.',
            CertificateDeliveryEvent::CORRECTION_REQUESTED => 'Corrección del certificado pedida al gestor.',
            CertificateDeliveryEvent::CORRECTION_ANSWERED => 'Corrección del certificado respondida por el gestor.',
        };
    }

    /** R11: evento por permiso después del commit; un fallo se reporta sin revertir. */
    private static function announce(Certificate $certificate, string $eventType, int $deliveryEventId): void
    {
        try {
            match ($eventType) {
                CertificateDeliveryEvent::ENABLED => CertificateAvailable::dispatch($certificate->id, $certificate->generator_organization_id, CertificatePolicy::READ_PERMISSION),
                CertificateDeliveryEvent::CORRECTION_REQUESTED => CertificateCorrectionRequested::dispatch($certificate->id, $certificate->gestor_organization_id, CertificatePolicy::MANAGE_PERMISSION, $deliveryEventId),
                CertificateDeliveryEvent::CORRECTION_ANSWERED => CertificateCorrectionAnswered::dispatch($certificate->id, (int) $certificate->subgestor_organization_id, CertificatePolicy::MANAGE_PERMISSION, $deliveryEventId),
                default => null,
            };
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
