<?php

namespace App\Services;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadDelivery;
use App\Models\ManifestLoadDeliveryRecipient as Recipient;
use App\Models\ManifestLoadSignature;
use App\Models\User;
use App\Notifications\ManifestLoadSignedNotification;
use App\Services\Notifications\InboxNotifier;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Spec 013 (US3, FR-016, FR-017, research R5; RN-180, RN-MAN-021): envío
 * del PDF firmado y su registro.
 *
 * Destinatarios (`recipientsFor()`, R5.2, P8):
 *   - el encargado que firmó: `people.email` si es contacto registrado (o la
 *     persona del usuario en la firma remota) y tiene correo; si no, una fila
 *     NO_EMAIL con su nombre;
 *   - los usuarios ACTIVOS de la organización Generadora con LOGÍSTICA o
 *     ADMINISTRADOR;
 *   - sin repetidos (en minúsculas) ni correos de relleno (`sin-correo.invalid`).
 *
 * Mismo patrón que la spec 010: el envío y sus destinatarios se registran en
 * la transacción del llamador; los correos van en cola y se despachan con
 * `DB::afterCommit` (si la transacción se revierte, no sale ninguno).
 */
final class ManifestLoadDeliveryService
{
    private const ROLE_LOGISTICS = 'LOGÍSTICA';

    private const ROLE_ADMIN = 'ADMINISTRADOR';

    /**
     * @return list<array{email: string|null, display_name: string, user_id: int|null, person_id: int|null, source: string}>
     */
    public static function recipientsFor(ManifestLoad $manifest): array
    {
        $recipients = [];
        $noEmail = [];

        $add = function (?string $email, string $name, ?int $userId, ?int $personId, string $source) use (&$recipients): bool {
            $email = trim((string) $email);

            if ($email === '' || ! str_contains($email, '@') || str_ends_with(mb_strtolower($email), '@'.UserProvisioningService::PLACEHOLDER_EMAIL_DOMAIN)) {
                return false;
            }

            $recipients[mb_strtolower($email)] ??= ['email' => $email, 'display_name' => $name, 'user_id' => $userId, 'person_id' => $personId, 'source' => $source];

            return true;
        };

        $signature = $manifest->signatures()->where('signer_role', ManifestLoadSignature::ROLE_REPRESENTATIVE)->with('person')->first();

        if ($signature !== null) {
            $person = $signature->person;
            $label = "{$signature->signer_name} (encargado)";
            $sent = $person !== null && $person->is_active && $person->deleted_at === null
                && $add($person->email, $label, null, $person->id, Recipient::SOURCE_SIGNER);

            if (! $sent) {
                $noEmail[] = ['email' => null, 'display_name' => $label, 'user_id' => null, 'person_id' => $person?->id, 'source' => Recipient::SOURCE_SIGNER];
            }
        }

        $generatorId = $manifest->generatorOrganizationId();

        if ($generatorId !== null) {
            foreach ([self::ROLE_LOGISTICS => Recipient::SOURCE_GENERATOR_LOGISTICA, self::ROLE_ADMIN => Recipient::SOURCE_GENERATOR_ADMIN] as $role => $source) {
                User::activeUsersInOrganizationWithRoles($generatorId, [$role])
                    ->reject(fn (User $user) => UserProvisioningService::hasPlaceholderEmail($user))
                    ->each(fn (User $user) => $add($user->email, ManifestLoadCanonical::userName($user) ?? $user->email, $user->id, $user->person_id, $source));
            }
        }

        return [...array_values($recipients), ...$noEmail];
    }

    /** US3 (R5.3): envío INITIAL al quedar firmado; los correos, después del commit. */
    public static function queueInitial(ManifestLoad $manifest): ManifestLoadDelivery
    {
        return self::createDelivery($manifest, ManifestLoadDelivery::KIND_INITIAL, null, self::recipientsFor($manifest));
    }

    /**
     * FR-017 (R5.6, P7): reenvío manual. Sin `$recipient`, a los destinatarios
     * actuales recalculados; con él, solo a esa dirección.
     */
    public static function resend(ManifestLoad $manifest, User $actor, ?Recipient $recipient = null): ManifestLoadDelivery
    {
        $recipients = $recipient === null
            ? self::recipientsFor($manifest)
            : [['email' => $recipient->email, 'display_name' => $recipient->display_name, 'user_id' => $recipient->user_id, 'person_id' => $recipient->person_id, 'source' => $recipient->source]];

        return DB::transaction(fn () => self::createDelivery($manifest, ManifestLoadDelivery::KIND_RESEND, $actor, $recipients));
    }

    /**
     * @param  list<array{email: string|null, display_name: string, user_id: int|null, person_id: int|null, source: string}>  $recipients
     */
    private static function createDelivery(ManifestLoad $manifest, string $kind, ?User $actor, array $recipients): ManifestLoadDelivery
    {
        $delivery = ManifestLoadDelivery::query()->create([
            'tenant_organization_id' => $manifest->tenant_organization_id,
            'manifest_load_id' => $manifest->id,
            'kind' => $kind,
            'requested_by' => $actor?->id,
            'requested_at' => now(),
        ]);

        foreach ($recipients as $recipient) {
            $delivery->recipients()->create([
                ...$recipient,
                'status' => $recipient['email'] === null ? Recipient::STATUS_NO_EMAIL : Recipient::STATUS_QUEUED,
            ]);
        }

        DB::afterCommit(fn () => self::dispatch($delivery));

        return $delivery;
    }

    /** Un correo en cola por destinatario con correo (R5.3). */
    public static function dispatch(ManifestLoadDelivery $delivery): void
    {
        // Spec 022 (T022 H1, Clarification 19): la bandeja solo para usuarios de
        // las organizaciones que participan en el manifiesto.
        // Se resuelve una sola vez para todos los destinatarios del envío.
        $participantIds = null;
        $participants = function () use (&$participantIds, $delivery): array {
            return $participantIds ??= ManifestLoad::query()->find($delivery->manifest_load_id)?->participatingOrganizationIds() ?? [];
        };

        foreach ($delivery->recipients()->where('status', Recipient::STATUS_QUEUED)->get() as $recipient) {
            $mail = new ManifestLoadSignedNotification($recipient);

            // Spec 022 (Clarifications 14 y 19): a la cuenta del destinatario si
            // ya es usuario; si solo hay dirección, a los usuarios activos con
            // ella de las organizaciones participantes.
            if ($recipient->user_id !== null) {
                InboxNotifier::deliver($mail, [(int) $recipient->user_id], expectedOrganizationIds: $participants);
            } else {
                InboxNotifier::deliverToEmails([$recipient->email], $mail, expectedOrganizationIds: $participants);
            }

            try {
                Notification::send((new AnonymousNotifiable)->route('mail', $recipient->email), $mail);
            } catch (Throwable $exception) {
                $mail->markFailed($exception, Recipient::ERROR_QUEUE_UNAVAILABLE);
            }
        }
    }
}
