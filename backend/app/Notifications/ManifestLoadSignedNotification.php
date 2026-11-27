<?php

namespace App\Notifications;

use App\Models\ManifestLoadDeliveryRecipient as Recipient;
use App\Models\Organization;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Contracts\DescribesMailHistory;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use App\Services\ManifestLoadIssuer;
use App\Services\ManifestLoadPdfRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Attachment;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Spec 013 (US3, FR-016, FR-017, research R5; RN-180, RN-MAN-021): correo con
 * el PDF firmado del manifiesto de cargue. Uno por destinatario, que viaja con
 * su fila de `manifest_load_delivery_recipients` (mismo patrón que
 * `ReceptionScheduleNotification`, spec 010):
 *   - al enviarse, `MarkManifestLoadRecipientSent` la marca SENT;
 *   - si la cola agota los reintentos, `failed()` la marca FAILED.
 *
 * Adjunto (R5.4): se lee del disco AL ENVIAR (no viaja serializado en la cola)
 * y se verifica contra `files.file_hash_sha256`; si no coincide, FAILED
 * `INTEGRITY_MISMATCH`, `report()` y no se envía.
 *
 * Contenido sacado de la instantánea congelada (la misma del PDF): fuera del
 * flujo directo no lleva la planta (P1, D9/D10). Lo que escribe otra
 * organización pasa por `MailBlock` (HTML escapado) o `escapeMarkdown`.
 */
class ManifestLoadSignedNotification extends Notification implements DescribesMailHistory, InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly Recipient $recipient) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->recipient->loadMissing(['delivery.manifestLoad.pdfFile', 'delivery.manifestLoad.carrierOrganization']);
        $manifest = $this->recipient->delivery->manifestLoad;
        $file = $manifest->pdfFile;
        $snapshot = $manifest->content_snapshot ?? [];
        $number = (string) $manifest->manifest_number;

        if ($file === null) {
            throw new \RuntimeException('El manifiesto no tiene PDF.');
        }

        // Cuarta ronda (M2): contra `pdf_sha256` (bajo el trigger) y la fila `files`.
        $bytes = ManifestLoadPdfRenderer::verifiedBytes($manifest);

        if ($bytes === null) {
            $this->markFailed(new \RuntimeException("Integridad del PDF del manifiesto {$manifest->id} no verificada."), Recipient::ERROR_INTEGRITY_MISMATCH);
            throw new ManifestLoadIntegrityMismatch("PDF alterado en el manifiesto {$manifest->id}.");
        }

        $timezone = ManifestLoadIssuer::carrierTimezone($manifest) ?: Organization::DEFAULT_TIMEZONE;
        $collectedAt = isset($snapshot['collected_at']) ? Carbon::parse($snapshot['collected_at'])->setTimezone($timezone)->format('d/m/Y H:i') : null;
        $plant = empty($snapshot['plant_masked']) && ! empty($snapshot['destination_plant'])
            ? trim(($snapshot['destination_plant']['name'] ?? '').' · '.($snapshot['destination_plant']['address'] ?? ''), ' ·')
            : null;

        return (new MailMessage)
            ->subject('Manifiesto de cargue firmado — '.$this->singleLine($number))
            ->greeting('Hola,')
            ->line('Se firmó el manifiesto de cargue de su recolección.')
            ->line(MailBlock::details([
                'Manifiesto' => $number,
                'Generador' => $snapshot['generator']['legal_name'] ?? null,
                'Sede' => $snapshot['branch']['name'] ?? null,
                'Fecha de la recolección' => $collectedAt === null ? null : "{$collectedAt} ({$timezone})",
                'Transportador' => $snapshot['carrier']['legal_name'] ?? null,
                'Placa' => $snapshot['vehicle']['plate_number'] ?? null,
                'Planta de destino' => $plant,
                'Huella del archivo' => mb_substr((string) $file->file_hash_sha256, 0, 16).'…',
            ], 'Detalle del manifiesto'))
            ->line(MailBlock::note('El PDF adjunto es el documento firmado. Consérvelo como soporte.'))
            ->action('Ver el manifiesto', rtrim((string) config('app.frontend_url'), '/')."/admin/manifest-loads/{$manifest->id}")
            ->attach(Attachment::fromData(fn () => $bytes, $this->safeFilename($number))->withMime('application/pdf'));
    }

    /** Laravel la llama al agotar los reintentos (US3-3). */
    public function failed(Throwable $exception): void
    {
        if ($exception instanceof ManifestLoadIntegrityMismatch) {
            return;
        }

        $this->markFailed($exception, $exception instanceof TransportExceptionInterface ? Recipient::ERROR_MAIL_TRANSPORT : Recipient::ERROR_UNKNOWN);
    }

    /**
     * En `error` queda solo un código genérico; el detalle de la excepción
     * (que puede traer el usuario SMTP o el correo) va solo a `report()`.
     */
    public function markFailed(Throwable $exception, string $code = Recipient::ERROR_UNKNOWN): void
    {
        report($exception);

        $this->recipient->forceFill([
            'status' => Recipient::STATUS_FAILED,
            'failed_at' => now(),
            'error' => $code,
        ])->save();
    }

    /** Lo llama `MarkManifestLoadRecipientSent` al enviarse el correo. */
    public function markSent(): void
    {
        $this->recipient->forceFill([
            'status' => Recipient::STATUS_SENT,
            'sent_at' => now(),
            'failed_at' => null,
            'error' => null,
        ])->save();
    }

    private function singleLine(string $text): string
    {
        return trim(preg_replace('/[\r\n\t]+/u', ' ', $text) ?? '');
    }

    private function safeFilename(string $number): string
    {
        return (preg_replace('/[^A-Za-z0-9._-]/', '_', $number) ?: 'manifiesto').'.pdf';
    }

    /**
     * Spec 022 (data-model §3, Clarification 14): una por manifiesto y
     * usuario; el reenvío no la repite.
     */
    public function toInbox(): InboxMessage
    {
        $this->recipient->loadMissing('delivery.manifestLoad.carrierOrganization:id,legal_name');
        $manifest = $this->recipient->delivery?->manifestLoad;

        return new InboxMessage(
            eventCode: 'manifest_load.signed',
            params: ['manifest_number' => $manifest?->manifest_number ?? '', 'carrier' => $manifest?->carrierOrganization?->legal_name ?? ''],
            entityType: 'MANIFEST_LOAD',
            entityUuid: $manifest?->uuid,
            href: $manifest === null ? null : '/admin/manifest-loads/'.$manifest->id,
            eventKey: 'manifest_load.signed:'.($manifest?->id ?? 'recipient-'.$this->recipient->id),
        );
    }

    /**
     * Spec 024 (FR-001): el encargado que firmó y los usuarios del Generador
     * son del Generador del manifiesto; un destinatario manual, desconocido.
     */
    public function mailHistoryOrganizationId(string $address): ?int
    {
        if (! in_array($this->recipient->source, [Recipient::SOURCE_SIGNER, Recipient::SOURCE_GENERATOR_LOGISTICA, Recipient::SOURCE_GENERATOR_ADMIN], true)) {
            return null;
        }

        $this->recipient->loadMissing('delivery.manifestLoad');

        return $this->recipient->delivery?->manifestLoad?->generatorOrganizationId();
    }

    /** Spec 024 (research R4): el PDF firmado, para re-adjuntarlo en un reenvío. */
    public function mailHistoryFileIds(): array
    {
        $this->recipient->loadMissing('delivery.manifestLoad');
        $fileId = $this->recipient->delivery?->manifestLoad?->pdf_file_id;

        return $fileId === null ? [] : [(int) $fileId];
    }
}
