<?php

namespace Database\Factories;

use App\Models\MailNotification;
use App\Models\MailNotificationDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Spec 024: entrada del historial de correos. Por defecto, un aviso de negocio
 * en cola, sin intentos.
 *
 * @extends Factory<MailNotification>
 */
class MailNotificationFactory extends Factory
{
    protected $model = MailNotification::class;

    public function definition(): array
    {
        $reference = 'CNC-2026-'.str_pad((string) fake()->unique()->numberBetween(1, 999999), 6, '0', STR_PAD_LEFT);

        return [
            'mail_key' => 'factory:'.Str::uuid(),
            'channel' => MailNotification::CHANNEL_EMAIL,
            'mail_type' => 'conciliation.agreed',
            'category' => MailNotification::CATEGORY_BUSINESS,
            'notification_event_id' => null,
            'recipient_user_id' => null,
            'recipient_email' => fake()->unique()->safeEmail(),
            'organization_id' => null,
            'subject' => "Conciliación de peso acordada — {$reference}",
            'text_body' => "Se aceptó la propuesta y la conciliación de peso {$reference} quedó acordada.",
            'html_body' => "<html><body><p>Se aceptó la propuesta y la conciliación de peso {$reference} quedó acordada.</p></body></html>",
            'attachments' => [],
            'status' => MailNotification::STATUS_QUEUED,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /** Correo de cuenta y seguridad: solo texto enmascarado. */
    public function account(): static
    {
        return $this->state(fn () => [
            'mail_type' => 'account.password_recovery_code',
            'category' => MailNotification::CATEGORY_ACCOUNT,
            'subject' => 'Código de verificación para recuperar tu contraseña',
            'text_body' => 'Ingresa este código de verificación: ••••',
            'html_body' => null,
        ]);
    }

    /** Con un intento abierto (sin confirmación del servidor de correo). */
    public function attempting(): static
    {
        return $this->state(fn () => ['status' => MailNotification::STATUS_QUEUED, 'attempts' => 1])
            ->afterCreating(fn (MailNotification $mail) => MailNotificationDelivery::query()->create([
                'notification_id' => $mail->id, 'event_type' => MailNotificationDelivery::TYPE_ATTEMPT, 'attempt' => 1, 'occurred_at' => $mail->updated_at,
            ]));
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => MailNotification::STATUS_FAILED,
            'attempts' => 1,
            'failed_at' => now(),
            'last_error' => 'Connection could not be established with host "smtp.example.com:587"',
        ]);
    }
}
