<?php

use App\Jobs\ResendLoggedMail;
use App\Models\File;
use App\Models\MailNotification;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Policies\MailHistoryPolicy;
use App\Services\MailHistory\MailHistoryRecorder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

// Spec 024 (T014; contracts §4; FR-009–FR-011, CU-058.7, RN-NOT-159–164;
// research R4): reenvío de un aviso de negocio al mismo destinatario y con el
// mismo contenido, como un envío nuevo enlazado al original.

const MH24_RESEND = '/api/admin/mail-history';

beforeEach(function () {
    nt23Seed();
    $this->staff = nt23Staff();
    RateLimiter::clear('mail-history-resend:'.$this->staff->id);
});

afterEach(function () {
    config(['mail.default' => 'array']);
    Mail::forgetMailers();
});

function mh24ResendUrl(MailNotification $mail): string
{
    return MH24_RESEND.'/'.$mail->uuid.'/resend';
}

/** @return list<SentMessage> */
function mh24ResendSent(): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()->all();
}

test('spec 024 FR-009: el reenvío crea una entrada hija con su propia evidencia y el original no cambia', function () {
    $user = User::factory()->create(['email' => 'destino@cliente.test']);
    $original = MailNotification::factory()->failed()->create([
        'recipient_user_id' => $user->id,
        'recipient_email' => 'destino@cliente.test',
        'subject' => 'Conciliación de peso acordada — CNC-2026-000001',
        'html_body' => '<html><body><p>Contenido HTML</p></body></html>',
        'text_body' => 'Contenido de texto',
    ]);
    $before = $original->fresh()->toArray();

    $response = $this->actingAs($this->staff)->postJson(mh24ResendUrl($original))->assertStatus(202);

    $child = MailNotification::query()->where('uuid', $response->json('data.uuid'))->sole();

    expect($child->parent_notification_id)->toBe($original->id)
        ->and($child->triggered_by_user_id)->toBe($this->staff->id)
        ->and($child->category)->toBe('BUSINESS')
        ->and($child->mail_type)->toBe($original->mail_type)
        ->and($child->subject)->toBe($original->subject)
        ->and($child->html_body)->toBe($original->html_body)
        ->and($child->text_body)->toBe($original->text_body)
        ->and($child->recipient_email)->toBe('destino@cliente.test')
        ->and($child->status)->toBe('SENT')
        ->and($child->deliveries()->orderBy('id')->pluck('event_type')->all())->toBe(['QUEUED', 'ATTEMPT', 'ACCEPTED'])
        ->and($original->fresh()->toArray())->toBe($before);

    $sent = collect(mh24ResendSent())->last()->getOriginalMessage();
    expect($sent->getSubject())->toBe($original->subject)
        ->and($sent->getHtmlBody())->toBe($original->html_body)
        ->and($sent->getTextBody())->toBe($original->text_body)
        ->and($sent->getTo()[0]->getAddress())->toBe('destino@cliente.test')
        ->and(Str::isUuid($sent->getHeaders()->get('X-EcoLink-Mail-Id')->getBodyAsString()))->toBeTrue();

    $log = SecurityLog::query()->where('event_type', 'MAIL_RESENT')->sole();
    expect($log->user_id)->toBe($this->staff->id)
        ->and($log->metadata['original_uuid'])->toBe($original->uuid)
        ->and($log->metadata['resend_uuid'])->toBe($child->uuid);
});

test('spec 024 FR-009: un correo de cuenta y seguridad no se reenvía', function () {
    $account = MailNotification::factory()->account()->create();

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($account))->assertUnprocessable()
        ->assertJsonPath('code', 'NOT_RESENDABLE')
        ->assertJsonStructure(['message', 'code', 'errors' => ['mail']]);

    expect(MailNotification::query()->count())->toBe(1);
});

test('spec 024 FR-010: un destinatario desactivado no recibe el reenvío', function () {
    $user = User::factory()->create(['is_active' => false]);
    $mail = MailNotification::factory()->create(['recipient_user_id' => $user->id, 'recipient_email' => $user->email]);

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()->assertJsonPath('code', 'RECIPIENT_UNAVAILABLE');
});

test('spec 024 FR-010: una dirección inválida o de relleno no recibe el reenvío', function (string $email) {
    $mail = MailNotification::factory()->create(['recipient_user_id' => null, 'recipient_email' => $email]);

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()->assertJsonPath('code', 'RECIPIENT_UNAVAILABLE');
})->with(['no-es-correo', 'usuario@sin-correo.invalid']);

test('spec 024 FR-010: una dirección sin usuario pero válida sí recibe el reenvío', function () {
    $mail = MailNotification::factory()->create(['recipient_user_id' => null, 'recipient_email' => 'externo@transportes.test']);

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertStatus(202);

    expect(collect(mh24ResendSent())->last()->getOriginalMessage()->getTo()[0]->getAddress())->toBe('externo@transportes.test');
});

test('spec 024 FR-009: el manifiesto se reenvía con el PDF verificado por su huella', function () {
    Storage::fake('manifests');
    $bytes = '%PDF-1.4 manifiesto firmado';
    Storage::disk('manifests')->put('manifests/x/doc.pdf', $bytes);
    $file = File::factory()->create(['storage_provider' => 'manifests', 'storage_path' => 'manifests/x/doc.pdf', 'file_hash_sha256' => hash('sha256', $bytes), 'mime_type' => 'application/pdf']);
    $mail = MailNotification::factory()->create([
        'mail_type' => 'manifest_load.signed',
        'attachments' => [['name' => 'MAN-2026-000001.pdf', 'mime' => 'application/pdf', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'file_id' => $file->id]],
    ]);

    $detail = $this->actingAs($this->staff)->getJson(MH24_RESEND.'/'.$mail->uuid)->assertOk()->json('data');
    expect($detail['can_resend'])->toBeTrue()->and($detail['resend_blocked_reason'])->toBeNull();

    $uuid = $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertStatus(202)->json('data.uuid');

    $attachments = collect(mh24ResendSent())->last()->getOriginalMessage()->getAttachments();
    expect($attachments)->toHaveCount(1)
        ->and($attachments[0]->getBody())->toBe($bytes)
        ->and($attachments[0]->getFilename())->toBe('MAN-2026-000001.pdf')
        ->and(MailNotification::query()->where('uuid', $uuid)->sole()->attachments[0]['file_id'])->toBe($file->id);
});

test('spec 024 FR-009: si el PDF ya no coincide con su huella el reenvío se rechaza', function () {
    Storage::fake('manifests');
    Storage::disk('manifests')->put('manifests/x/doc.pdf', 'alterado');
    $file = File::factory()->create(['storage_provider' => 'manifests', 'storage_path' => 'manifests/x/doc.pdf', 'file_hash_sha256' => hash('sha256', 'original')]);
    $mail = MailNotification::factory()->create([
        'attachments' => [['name' => 'MAN.pdf', 'mime' => 'application/pdf', 'size' => 8, 'sha256' => hash('sha256', 'original'), 'file_id' => $file->id]],
    ]);

    // CR5: el detalle no descarga el archivo; solo revisa que exista y su huella guardada.
    expect($this->actingAs($this->staff)->getJson(MH24_RESEND.'/'.$mail->uuid)->json('data.resend_blocked_reason'))->toBeNull();

    // El reenvío real sí verifica los bytes.
    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()->assertJsonPath('code', 'ATTACHMENT_UNAVAILABLE');
});

test('spec 024 FR-009: un adjunto sin archivo guardado no se puede re-adjuntar', function () {
    $mail = MailNotification::factory()->create([
        'attachments' => [['name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 1, 'sha256' => str_repeat('b', 64), 'file_id' => null]],
    ]);

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()->assertJsonPath('code', 'ATTACHMENT_UNAVAILABLE');
});

test('spec 024 FR-009: un reenvío que falla deja su evidencia', function () {
    Mail::extend('mh24-resend-failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Connection refused');
        }

        public function __toString(): string
        {
            return 'mh24-resend-failing://';
        }
    });
    config(['mail.mailers.mh24-resend-failing' => ['transport' => 'mh24-resend-failing'], 'mail.default' => 'mh24-resend-failing']);
    Mail::forgetMailers();

    $mail = MailNotification::factory()->create();

    $uuid = $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertStatus(202)->json('data.uuid');

    $child = MailNotification::query()->where('uuid', $uuid)->sole();
    expect($child->status)->toBe('FAILED')
        ->and($child->last_error)->toContain('Connection refused')
        ->and($child->deliveries()->orderBy('id')->pluck('event_type')->all())->toBe(['QUEUED', 'ATTEMPT', 'FAILED']);
});

test('spec 024 FR-011: el reenvío tiene limitador de 10 por minuto, después de autorizar', function () {
    $mail = MailNotification::factory()->create();

    foreach (range(1, 10) as $i) {
        $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertStatus(202);
    }

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertTooManyRequests();

    // Quien no tiene acceso sigue recibiendo 404, nunca 429.
    $client = nt23ClientAdmin();
    RateLimiter::clear('mail-history-resend:'.$client->id);
    foreach (range(1, 12) as $i) {
        $this->actingAs($client)->postJson(mh24ResendUrl($mail))->assertNotFound();
    }
});

test('spec 024 FR-013: sin el permiso de reenviar, 404', function () {
    $staff = nt23Staff([]);
    $role = Role::factory()->create();
    $role->permissions()->attach(Permission::query()->where('code', MailHistoryPolicy::READ_PERMISSION)->value('id'), ['is_active' => true]);
    UserRole::query()->create(['user_id' => $staff->id, 'role_id' => $role->id, 'is_active' => true]);
    $mail = MailNotification::factory()->create();

    $this->actingAs($staff)->postJson(mh24ResendUrl($mail))->assertNotFound();
    $this->actingAs(nt23ClientAdmin())->postJson(mh24ResendUrl($mail))->assertNotFound();
    $this->actingAs($this->staff)->postJson(MH24_RESEND.'/'.Str::uuid().'/resend')->assertNotFound();

    expect(MailNotification::query()->count())->toBe(1);
});

test('spec 024 M1: si el usuario ya no pertenece a la organización del envío original, no se reenvía', function () {
    $original = Organization::factory()->create();
    $other = Organization::factory()->create();
    $user = User::factory()->create(['tenant_organization_id' => $other->id, 'organization_id' => $other->id]);
    $mail = MailNotification::factory()->create(['recipient_user_id' => $user->id, 'recipient_email' => $user->email, 'recipient_kind' => 'USER', 'organization_id' => $original->id]);

    $detail = $this->actingAs($this->staff)->getJson(MH24_RESEND.'/'.$mail->uuid)->assertOk()->json('data');
    expect($detail['resend_blocked_reason'])->toBe('RECIPIENT_UNAVAILABLE')
        ->and($detail['resend_blocked_message'])->toBe('El destinatario ya no pertenece a la organización del envío original.')
        ->and($detail['resend_address'])->toBeNull();

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()
        ->assertJsonPath('code', 'RECIPIENT_UNAVAILABLE')
        ->assertJsonPath('message', 'El destinatario ya no pertenece a la organización del envío original.');
});

test('spec 024 M1: el usuario de la misma organización recibe el reenvío en su correo vigente, que el detalle muestra', function () {
    $organization = Organization::factory()->create();
    $user = User::factory()->create(['tenant_organization_id' => $organization->id, 'email' => 'nuevo@cliente.test']);
    $mail = MailNotification::factory()->create(['recipient_user_id' => $user->id, 'recipient_email' => 'viejo@cliente.test', 'recipient_kind' => 'USER', 'organization_id' => $organization->id]);

    expect($this->actingAs($this->staff)->getJson(MH24_RESEND.'/'.$mail->uuid)->json('data.resend_address'))->toBe('nuevo@cliente.test');

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertStatus(202);
    expect(collect(mh24ResendSent())->last()->getOriginalMessage()->getTo()[0]->getAddress())->toBe('nuevo@cliente.test');
});

test('spec 024 M1: si el correo de la organización cambió, no se reenvía a la dirección vieja', function () {
    $organization = Organization::factory()->create(['email' => 'nuevo@acme.test']);
    $mail = MailNotification::factory()->create(['recipient_user_id' => null, 'recipient_email' => 'viejo@acme.test', 'recipient_kind' => 'ORGANIZATION_EMAIL', 'organization_id' => $organization->id]);

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()
        ->assertJsonPath('code', 'RECIPIENT_UNAVAILABLE')
        ->assertJsonPath('message', 'El destinatario ya no pertenece a la organización del envío original.');

    $same = MailNotification::factory()->create(['recipient_user_id' => null, 'recipient_email' => 'nuevo@acme.test', 'recipient_kind' => 'ORGANIZATION_EMAIL', 'organization_id' => $organization->id]);
    $this->actingAs($this->staff)->postJson(mh24ResendUrl($same))->assertStatus(202);
});

test('spec 024 M1: el job vuelve a validar el destinatario; si se desactivó, no envía y deja la evidencia', function () {
    Queue::fake();
    $user = User::factory()->create();
    $mail = MailNotification::factory()->create(['recipient_user_id' => $user->id, 'recipient_email' => $user->email, 'recipient_kind' => 'USER']);

    $uuid = $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertStatus(202)->json('data.uuid');
    $child = MailNotification::query()->where('uuid', $uuid)->sole();

    $user->forceFill(['is_active' => false])->save();
    (new ResendLoggedMail($child->id))->handle(app(MailHistoryRecorder::class));

    $child->refresh();
    expect(mh24ResendSent())->toBe([])
        ->and($child->status)->toBe('FAILED')
        ->and($child->last_error)->toContain('El destinatario ya no tiene un correo válido')
        ->and($child->deliveries()->orderBy('id')->pluck('event_type')->all())->toBe(['QUEUED', 'ATTEMPT', 'FAILED']);
});

test('spec 024 M3: sin HTML guardado (más de 90 días) no se reenvía', function () {
    $mail = MailNotification::factory()->create(['html_body' => null, 'created_at' => now()->subDays(100)]);

    expect($this->actingAs($this->staff)->getJson(MH24_RESEND.'/'.$mail->uuid)->json('data.resend_blocked_message'))->toBe('Solo se pueden reenviar correos de los últimos 90 días.');

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()
        ->assertJsonPath('code', 'NOT_RESENDABLE')
        ->assertJsonPath('message', 'Solo se pueden reenviar correos de los últimos 90 días.');
});

test('spec 024 B8: un correo cuyo cuerpo quedó recortado no se reenvía', function () {
    $mail = MailNotification::factory()->create(['html_body' => '<p>parte</p>'.MailHistoryRecorder::TRUNCATION_MARK]);

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()->assertJsonPath('code', 'NOT_RESENDABLE');
});

test('spec 024 CR5: en el detalle, un adjunto sin archivo en el disco o con otra huella guardada no se puede reenviar', function () {
    Storage::fake('manifests');
    $missing = File::factory()->create(['storage_provider' => 'manifests', 'storage_path' => 'manifests/x/no-existe.pdf', 'file_hash_sha256' => hash('sha256', 'a')]);
    Storage::disk('manifests')->put('manifests/x/b.pdf', 'b');
    $otherHash = File::factory()->create(['storage_provider' => 'manifests', 'storage_path' => 'manifests/x/b.pdf', 'file_hash_sha256' => hash('sha256', 'b')]);

    foreach ([[$missing, hash('sha256', 'a')], [$otherHash, hash('sha256', 'distinto')]] as [$file, $sha]) {
        $mail = MailNotification::factory()->create(['attachments' => [['name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 1, 'sha256' => $sha, 'file_id' => $file->id]]]);

        expect($this->actingAs($this->staff)->getJson(MH24_RESEND.'/'.$mail->uuid)->json('data.resend_blocked_reason'))->toBe('ATTACHMENT_UNAVAILABLE');
    }
});

test('spec 024 CR4: el job sin HTML que reenviar deja el reenvío Fallido con el motivo', function () {
    $mail = MailNotification::factory()->create(['html_body' => null, 'status' => 'QUEUED', 'attempts' => 0]);

    (new ResendLoggedMail($mail->id))->handle(app(MailHistoryRecorder::class));

    expect($mail->fresh()->status)->toBe('FAILED')
        ->and($mail->fresh()->last_error)->toBe('Solo se pueden reenviar correos de los últimos 90 días.')
        ->and(mh24ResendSent())->toBe([]);
});

test('spec 024 CR7: un aviso que falló antes de armarse no se reenvía, con su motivo propio', function () {
    $mail = MailNotification::factory()->failed()->create(['subject' => '', 'text_body' => '', 'html_body' => null]);

    $this->actingAs($this->staff)->postJson(mh24ResendUrl($mail))->assertUnprocessable()
        ->assertJsonPath('code', 'NOT_RESENDABLE')
        ->assertJsonPath('message', 'El correo no llegó a armarse; no hay contenido para reenviar.');
});
