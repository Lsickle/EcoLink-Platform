<?php

namespace App\Services\MailHistory;

use App\Exceptions\CodedUnprocessable;
use App\Jobs\ResendLoggedMail;
use App\Models\File;
use App\Models\MailNotification;
use App\Models\MailNotificationDelivery;
use App\Models\Organization;
use App\Models\User;
use App\Services\PdfDocumentRenderer;
use App\Services\SecurityEventLogger;
use App\Services\UserProvisioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Spec 024 (research R4; FR-009–FR-011, CU-058.7, RN-NOT-159–164): reenvío de
 * un aviso de negocio al mismo destinatario y con el mismo contenido (asunto,
 * HTML, texto y adjuntos re-leídos de `files` con su huella verificada). Es un
 * envío NUEVO: una entrada hija (`parent_notification_id`,
 * `triggered_by_user_id`) con su propia evidencia; el original no cambia. Se
 * envía por la cola (`ResendLoggedMail`) y queda auditado (`MAIL_RESENT`).
 *
 * Rechazos (422 con código): `NOT_RESENDABLE` (cuenta y seguridad, o sin HTML
 * guardado), `RECIPIENT_UNAVAILABLE` (usuario desactivado, borrado o sin
 * correo válido; una dirección sin usuario basta con que sea válida) y
 * `ATTACHMENT_UNAVAILABLE` (adjunto sin archivo o con la huella distinta).
 */
final class MailResender
{
    public const NOT_RESENDABLE = 'NOT_RESENDABLE';

    public const RECIPIENT_UNAVAILABLE = 'RECIPIENT_UNAVAILABLE';

    public const ATTACHMENT_UNAVAILABLE = 'ATTACHMENT_UNAVAILABLE';

    public const MESSAGE_ACCOUNT = 'Solo se reenvían los avisos de negocio. Los correos de cuenta y seguridad se piden de nuevo por su flujo normal.';

    public const MESSAGE_NOT_BUILT = 'El correo no llegó a armarse; no hay contenido para reenviar.';

    public const MESSAGE_HTML_EXPIRED = 'Solo se pueden reenviar correos de los últimos 90 días.';

    public const MESSAGE_TRUNCATED = 'El correo quedó recortado en el historial y no se puede reenviar igual.';

    public const MESSAGE_RECIPIENT = 'El destinatario ya no tiene un correo válido o su usuario está desactivado.';

    public const MESSAGE_ORGANIZATION = 'El destinatario ya no pertenece a la organización del envío original.';

    public const MESSAGE_ATTACHMENT = 'Un adjunto ya no está disponible o no coincide con su huella; no se puede reenviar igual.';

    /**
     * Code review 5: una sola pasada que devuelve el bloqueo y la dirección
     * efectiva. Con `$verifyBytes = false` (detalle y antes de descargar en el
     * job) los adjuntos solo se revisan por la fila de `files`, su huella
     * guardada y que el archivo exista en el disco, sin descargarlo.
     *
     * @return array{code: string|null, message: string|null, address: string|null}
     */
    public static function evaluate(MailNotification $mail, bool $verifyBytes = true): array
    {
        $blocked = fn (string $code, string $message, ?string $address = null) => ['code' => $code, 'message' => $message, 'address' => $address];

        if (! $mail->isBusiness()) {
            return $blocked(self::NOT_RESENDABLE, self::MESSAGE_ACCOUNT);
        }

        // Code review 7: falló antes de armarse; nunca tuvo contenido.
        if ($mail->subject === '' && $mail->text_body === '') {
            return $blocked(self::NOT_RESENDABLE, self::MESSAGE_NOT_BUILT);
        }

        // M3: el HTML se depura a los 90 días.
        if ($mail->html_body === null) {
            return $blocked(self::NOT_RESENDABLE, self::MESSAGE_HTML_EXPIRED);
        }

        // B8: un cuerpo recortado no es "el mismo contenido".
        if (str_ends_with((string) $mail->html_body, MailHistoryRecorder::TRUNCATION_MARK) || str_ends_with((string) $mail->text_body, MailHistoryRecorder::TRUNCATION_MARK)) {
            return $blocked(self::NOT_RESENDABLE, self::MESSAGE_TRUNCATED);
        }

        $recipient = self::recipient($mail);

        if ($recipient['address'] === null) {
            return $blocked(self::RECIPIENT_UNAVAILABLE, $recipient['message']);
        }

        foreach ($mail->attachments ?? [] as $attachment) {
            $available = $verifyBytes ? self::attachmentBytes($attachment) !== null : self::attachmentLooksAvailable($attachment);

            if (! $available) {
                return $blocked(self::ATTACHMENT_UNAVAILABLE, self::MESSAGE_ATTACHMENT, $recipient['address']);
            }
        }

        return ['code' => null, 'message' => null, 'address' => $recipient['address']];
    }

    /**
     * Sin descargar: la fila existe, su huella guardada coincide y el archivo
     * está en el disco.
     *
     * @param  array<string, mixed>  $attachment
     */
    public static function attachmentLooksAvailable(array $attachment): bool
    {
        $fileId = $attachment['file_id'] ?? null;
        $sha256 = $attachment['sha256'] ?? null;

        if (! is_int($fileId) || ! is_string($sha256)) {
            return false;
        }

        $file = File::query()->find($fileId, ['id', 'storage_provider', 'storage_path', 'file_hash_sha256']);

        return $file !== null
            && hash_equals((string) $file->file_hash_sha256, $sha256)
            && (bool) rescue(fn () => Storage::disk($file->storage_provider)->exists($file->storage_path), false, false);
    }

    /**
     * FR-010 y revisión de seguridad M1: el correo vigente del usuario, si sigue
     * activo y en la organización del envío original; el correo vigente de la
     * organización, si se envió a él; si no, la dirección guardada.
     *
     * @return array{address: string|null, message: string}
     */
    private static function recipient(MailNotification $mail): array
    {
        $unavailable = ['address' => null, 'message' => self::MESSAGE_RECIPIENT];
        $otherOrganization = ['address' => null, 'message' => self::MESSAGE_ORGANIZATION];

        if ($mail->recipient_user_id !== null) {
            $user = User::withTrashed()->find($mail->recipient_user_id);

            if ($user === null || $user->trashed() || ! $user->is_active || UserProvisioningService::hasPlaceholderEmail($user)) {
                return $unavailable;
            }

            $userOrganizations = array_values(array_filter([$user->tenant_organization_id, $user->organization_id], fn ($id) => $id !== null));
            $sameOrganization = $mail->organization_id === null
                ? $userOrganizations === []
                : in_array($mail->organization_id, $userOrganizations, true);

            if (! $sameOrganization) {
                return $otherOrganization;
            }

            $address = (string) $user->email;
        } elseif ($mail->recipient_kind === MailHistoryRecorder::RECIPIENT_USER) {
            // El usuario destinatario se borró.
            return $unavailable;
        } elseif ($mail->recipient_kind === MailHistoryRecorder::RECIPIENT_ORGANIZATION_EMAIL) {
            $organization = $mail->organization_id === null ? null : Organization::query()->find($mail->organization_id);

            if ($organization === null || Str::lower(trim((string) $organization->email)) !== Str::lower(trim((string) $mail->recipient_email))) {
                return $otherOrganization;
            }

            $address = (string) $organization->email;
        } else {
            $address = (string) $mail->recipient_email;
        }

        $address = Str::lower(trim($address));

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with($address, '@'.UserProvisioningService::PLACEHOLDER_EMAIL_DOMAIN)
            ? ['address' => $address, 'message' => '']
            : $unavailable;
    }

    /**
     * Bytes del adjunto desde `files`, solo si coinciden con la huella guardada.
     *
     * @param  array<string, mixed>  $attachment
     */
    public static function attachmentBytes(array $attachment): ?string
    {
        $fileId = $attachment['file_id'] ?? null;
        $sha256 = $attachment['sha256'] ?? null;

        if (! is_int($fileId) || ! is_string($sha256)) {
            return null;
        }

        return rescue(fn () => PdfDocumentRenderer::verifiedBytes(File::query()->find($fileId), $sha256), null, false);
    }

    /**
     * @param  array{ip: string|null, user_agent: string|null}  $context
     */
    public static function resend(MailNotification $original, User $actor, array $context): MailNotification
    {
        $result = self::evaluate($original);

        if ($result['code'] !== null) {
            throw CodedUnprocessable::because($result['code'], 'mail', (string) $result['message']);
        }

        $address = (string) $result['address'];

        return DB::transaction(function () use ($original, $actor, $context, $address) {
            $resend = MailNotification::query()->forceCreate([
                'mail_key' => 'resend:'.Str::uuid(),
                'channel' => MailNotification::CHANNEL_EMAIL,
                'mail_type' => $original->mail_type,
                'category' => $original->category,
                'notification_event_id' => $original->notification_event_id,
                'recipient_user_id' => $original->recipient_user_id,
                'recipient_email' => $address,
                'recipient_kind' => $original->recipient_kind,
                'organization_id' => $original->organization_id,
                'subject' => $original->subject,
                'text_body' => $original->text_body,
                'html_body' => $original->html_body,
                'attachments' => $original->attachments ?? [],
                'status' => MailNotification::STATUS_QUEUED,
                'attempts' => 0,
                'parent_notification_id' => $original->id,
                'triggered_by_user_id' => $actor->id,
            ]);

            MailNotificationDelivery::query()->create([
                'notification_id' => $resend->id,
                'event_type' => MailNotificationDelivery::TYPE_QUEUED,
                'attempt' => 0,
                'occurred_at' => now(),
            ]);

            SecurityEventLogger::log($context, 'MAIL_RESENT', 'SUCCESS', 'Reenvío de un correo desde el historial', $actor, [
                'original_uuid' => $original->uuid,
                'resend_uuid' => $resend->uuid,
                'mail_type' => $original->mail_type,
            ]);

            ResendLoggedMail::dispatch($resend->id)->afterCommit();

            return $resend;
        });
    }
}
