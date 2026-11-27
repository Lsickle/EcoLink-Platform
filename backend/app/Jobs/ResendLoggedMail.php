<?php

namespace App\Jobs;

use App\Models\MailNotification;
use App\Notifications\Support\MailLogo;
use App\Services\MailHistory\MailHistoryRecorder;
use App\Services\MailHistory\MailResender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Message;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Spec 024 (research R4; FR-009): envía el reenvío pre-creado por
 * `MailResender`. El mensaje lleva en `$data` su `mail_key`, así
 * `MailHistoryRecorder` suma los intentos y la aceptación a esa misma entrada.
 * Un fallo deja la evidencia y se reintenta (3 intentos); el reenvío nunca
 * rompe la petición que lo pidió.
 */
class ResendLoggedMail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly int $mailNotificationId) {}

    public function handle(MailHistoryRecorder $recorder): void
    {
        $mail = MailNotification::query()->find($this->mailNotificationId);

        if ($mail === null || $mail->status === MailNotification::STATUS_SENT) {
            return;
        }

        // M1 y code review 4/5: se vuelve a validar al enviar (sin HTML, el
        // destinatario desactivado o en otra organización, adjunto ausente);
        // cualquier bloqueo deja la evidencia FAILED con su motivo.
        $result = MailResender::evaluate($mail, verifyBytes: false);

        if ($result['code'] !== null || $result['address'] !== $mail->recipient_email) {
            $recorder->failByKey($mail->mail_key, $result['message'] ?? MailResender::MESSAGE_RECIPIENT);

            return;
        }

        $attachments = [];

        // Una sola descarga por adjunto, verificada contra su huella.
        foreach ($mail->attachments ?? [] as $attachment) {
            $bytes = MailResender::attachmentBytes($attachment);

            if ($bytes === null) {
                $recorder->failByKey($mail->mail_key, MailResender::MESSAGE_ATTACHMENT);

                return;
            }

            $attachments[] = [$bytes, (string) $attachment['name'], (string) $attachment['mime']];
        }

        try {
            Mail::send(
                ['html' => new HtmlString($mail->html_body), 'text' => new HtmlString($mail->text_body)],
                [MailHistoryRecorder::RESEND_DATA_KEY => $mail->mail_key],
                function (Message $message) use ($mail, $attachments) {
                    $message->to($mail->recipient_email)->subject($mail->subject);
                    $this->reembedInlineImages($message, (string) $mail->html_body);

                    foreach ($attachments as [$bytes, $name, $mime]) {
                        $message->attachData($bytes, $name, ['mime' => $mime]);
                    }
                },
            );
        } catch (Throwable $exception) {
            report($exception);
            $recorder->failByKey($mail->mail_key, $exception);

            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);
            }
        }
    }

    /**
     * El HTML guardado referencia el logo en línea por `cid:` del envío
     * original; se vuelve a incrustar y se reemplaza la referencia.
     */
    private function reembedInlineImages(Message $message, string $html): void
    {
        if (! str_contains($html, 'cid:') || ! is_file(public_path(MailLogo::PUBLIC_PATH))) {
            return;
        }

        $cid = $message->embed(public_path(MailLogo::PUBLIC_PATH));
        $message->html(preg_replace('/cid:[^"\'\s>)]+/', $cid, $html) ?? $html);
    }
}
