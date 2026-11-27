<?php

use App\Models\MailNotification;
use App\Models\ManifestLoad;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\ConciliationAgreedNotification;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Contracts\MasksMailHistory;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\UserInvitationNotification;
use App\Services\MailHistory\MailHistoryRecorder;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\ManifestLoadScenario;

// Spec 024 (T007; FR-001–FR-005, RN-NOT-128/130/152–155/157, RN-180;
// research R1–R3): captura global de todos los correos con los eventos del
// framework. Mailer `array` real y cola `sync` (Notification::fake() no
// dispara los eventos de correo).

beforeEach(function () {
    test()->seed(NotificationEventSeeder::class);
});

afterEach(fn () => mh24UseArrayMailer());

/** @return array{uuid: string, reference_number: string, route_code: string|null, treatment: string|null, gestor: string|null, quantity_kg: string, organization: string|null} */
function mh24ConciliationDetails(): array
{
    return [
        'uuid' => (string) Str::uuid(),
        'reference_number' => 'CNC-2026-000123',
        'route_code' => 'REC-2026-0001',
        'treatment' => 'Incineración',
        'gestor' => 'Gestor Uno SAS',
        'quantity_kg' => '1250.000',
        'organization' => 'Transportes Uno SAS',
    ];
}

/** Un transporte que siempre falla, como un servidor SMTP caído. */
function mh24UseFailingMailer(string $message = 'Connection could not be established with host "smtp.example.com:587": Connection refused'): void
{
    Mail::extend('mh24-failing', fn () => new class($message) extends AbstractTransport
    {
        public function __construct(private readonly string $failure)
        {
            parent::__construct();
        }

        protected function doSend(SentMessage $message): void
        {
            throw new TransportException($this->failure);
        }

        public function __toString(): string
        {
            return 'mh24-failing://';
        }
    });

    config(['mail.mailers.mh24-failing' => ['transport' => 'mh24-failing'], 'mail.default' => 'mh24-failing']);
    Mail::forgetMailers();
}

function mh24UseArrayMailer(): void
{
    config(['mail.default' => 'array']);
    Mail::forgetMailers();
}

/** @return list<SentMessage> */
function mh24SentMessages(): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()->all();
}

/** @return list<string> */
function mh24Timeline(MailNotification $mail): array
{
    return $mail->deliveries()->orderBy('id')->pluck('event_type')->all();
}

/**
 * Aviso de negocio de prueba que puede fallar ANTES de armar el correo (como
 * el manifiesto con el PDF alterado).
 */
class Mh24FlakyBusinessNotification extends Notification implements InboxNotification
{
    public static bool $explode = true;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if (self::$explode) {
            throw new RuntimeException('El PDF del manifiesto no pasó la verificación.');
        }

        return (new MailMessage)->subject('Aviso que se recuperó')->line('Contenido');
    }

    public function toInbox(): InboxMessage
    {
        return new InboxMessage(eventCode: 'conciliation.agreed', params: ['reference_number' => 'X'], entityType: 'CONCILIATION', entityUuid: null, href: null, eventKey: 'mh24:'.Str::uuid());
    }
}

/** Correo de cuenta que NO declara sus secretos (M2): no se guarda el cuerpo. */
class Mh24UndeclaredAccountNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Tu acceso: https://app.example.com/x?token=abc123')->line('Tu clave temporal es Zq9-SECRETO');
    }
}

/** Correo de cuenta cuyo envío falla con el secreto en el mensaje de error (B3). */
class Mh24SecretFailureNotification extends Notification implements MasksMailHistory
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        throw new RuntimeException('No se pudo armar el correo con el token TOKEN-SECRETO-XYZ');
    }

    public function mailSecrets(): array
    {
        return ['TOKEN-SECRETO-XYZ'];
    }
}

test('spec 024 FR-001: un aviso de negocio a dos usuarios deja una entrada BUSINESS por destinatario, enviada', function () {
    $organization = Organization::factory()->create();
    $users = User::factory()->count(2)->create(['tenant_organization_id' => $organization->id]);

    NotificationFacade::send($users, new ConciliationAgreedNotification(mh24ConciliationDetails()));

    $entries = MailNotification::query()->orderBy('id')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('recipient_user_id')->all())->toBe($users->pluck('id')->all())
        ->and($entries->pluck('recipient_email')->all())->toBe($users->pluck('email')->all());

    foreach ($entries as $entry) {
        expect($entry->category)->toBe('BUSINESS')
            ->and($entry->channel)->toBe('EMAIL')
            ->and($entry->mail_type)->toBe('conciliation.agreed')
            ->and($entry->notification_event_id)->toBe(NotificationEvent::query()->where('code', 'conciliation.agreed')->value('id'))
            ->and($entry->organization_id)->toBe($organization->id)
            ->and($entry->subject)->toBe('Conciliación de peso acordada — CNC-2026-000123')
            ->and($entry->html_body)->toContain('CNC-2026-000123')
            ->and($entry->html_body)->toContain('<html')
            ->and($entry->text_body)->toContain('CNC-2026-000123')
            ->and($entry->status)->toBe('SENT')
            ->and($entry->attempts)->toBe(1)
            ->and($entry->sent_at)->not->toBeNull()
            ->and(mh24Timeline($entry))->toBe(['QUEUED', 'ATTEMPT', 'ACCEPTED'])
            ->and($entry->deliveries()->where('event_type', 'ACCEPTED')->value('external_message_id'))->not->toBeEmpty();
    }
});

test('spec 024 FR-002 (CR8): la cabecera X-EcoLink-Mail-Id es un id aleatorio por mensaje, no la clave derivada de la dirección', function () {
    $user = User::factory()->create();

    $user->notify(new ConciliationAgreedNotification(mh24ConciliationDetails()));

    $header = collect(mh24SentMessages())->last()->getOriginalMessage()->getHeaders()->get('X-EcoLink-Mail-Id')?->getBodyAsString();
    $entry = MailNotification::query()->sole();

    expect(Str::isUuid((string) $header))->toBeTrue()
        ->and($header)->not->toBe($entry->mail_key)
        ->and(str_contains($entry->mail_key, (string) $header))->toBeFalse()
        ->and($entry->status)->toBe('SENT');
});

test('spec 024 FR-001: una ruta anónima guarda la dirección y la organización que tiene ese correo', function () {
    $organization = Organization::factory()->create(['email' => 'contacto@acme.test']);

    NotificationFacade::route('mail', 'Contacto@Acme.test')->notify(new ConciliationAgreedNotification(mh24ConciliationDetails()));

    $entry = MailNotification::query()->sole();

    expect($entry->recipient_user_id)->toBeNull()
        ->and($entry->recipient_email)->toBe('contacto@acme.test')
        ->and($entry->organization_id)->toBe($organization->id)
        ->and($entry->status)->toBe('SENT');
});

test('spec 024 FR-001: una dirección sin usuario ni organización conocida se guarda igual', function () {
    NotificationFacade::route('mail', 'externo@transportes.test')->notify(new ConciliationAgreedNotification(mh24ConciliationDetails()));

    $entry = MailNotification::query()->sole();

    expect($entry->recipient_email)->toBe('externo@transportes.test')
        ->and($entry->organization_id)->toBeNull();
});

test('spec 024 FR-003: la recuperación de contraseña es ACCOUNT, sin HTML y sin el código en ninguna columna', function () {
    $user = User::factory()->create();

    $user->notify(new PasswordRecoveryCodeNotification('483920', 15));

    $entry = MailNotification::query()->sole();
    $stored = json_encode(DB::table('notifications')->where('id', $entry->id)->first()).json_encode(DB::table('notification_deliveries')->where('notification_id', $entry->id)->get());

    expect($entry->category)->toBe('ACCOUNT')
        ->and($entry->mail_type)->toBe('account.password_recovery_code')
        ->and($entry->html_body)->toBeNull()
        ->and($entry->text_body)->toContain('••••')
        ->and($entry->status)->toBe('SENT')
        ->and($stored)->not->toContain('483920');

    // El usuario sí recibe el código.
    expect(collect(mh24SentMessages())->last()->toString())->toContain('483920');
});

test('spec 024 FR-003: la invitación no guarda el token del enlace', function () {
    $user = User::factory()->create();
    $token = Str::random(48);

    $user->notify(new UserInvitationNotification($token, Carbon::now()->addDays(7)));

    $row = json_encode(DB::table('notifications')->first());

    expect($row)->not->toContain($token)
        ->and(MailNotification::query()->sole()->mail_type)->toBe('account.user_invitation');
});

test('spec 024 FR-001: el manifiesto firmado guarda los metadatos del adjunto y el file_id del PDF', function () {
    Storage::fake('manifests');
    $m = ManifestLoadScenario::make($this);
    $signed = $m->signBoth($m->collect($m->pickupA));

    $entries = MailNotification::query()->where('mail_type', 'manifest_load.signed')->get();

    expect($entries)->not->toBeEmpty();

    $signed = ManifestLoad::query()->with('pdfFile')->findOrFail($signed->id);

    foreach ($entries as $entry) {
        expect($entry->attachments)->toHaveCount(1)
            ->and($entry->attachments[0]['name'])->toBe("{$signed->manifest_number}.pdf")
            ->and($entry->attachments[0]['mime'])->toBe('application/pdf')
            ->and($entry->attachments[0]['size'])->toBe((int) $signed->pdfFile->file_size_bytes)
            ->and($entry->attachments[0]['sha256'])->toBe($signed->pdf_sha256)
            ->and($entry->attachments[0]['file_id'])->toBe($signed->pdf_file_id)
            ->and($entry->status)->toBe('SENT');
    }
});

test('spec 024 FR-002: un fallo del servidor de correo deja el intento y el estado Fallido con el motivo', function () {
    $user = User::factory()->create();
    mh24UseFailingMailer();

    expect(fn () => $user->notify(new ConciliationAgreedNotification(mh24ConciliationDetails())))->toThrow(TransportException::class);

    $entry = MailNotification::query()->sole();

    expect($entry->status)->toBe('FAILED')
        ->and($entry->attempts)->toBe(1)
        ->and($entry->failed_at)->not->toBeNull()
        ->and($entry->last_error)->toContain('Connection refused')
        ->and(mh24Timeline($entry))->toBe(['QUEUED', 'ATTEMPT', 'FAILED'])
        ->and($entry->deliveries()->where('event_type', 'FAILED')->value('error_message'))->toContain('Connection refused');
});

test('spec 024 FR-002: el motivo no guarda el usuario SMTP', function () {
    $user = User::factory()->create();
    mh24UseFailingMailer('Failed to authenticate on SMTP server with username "smtp-user@ecolink.co" using the following authenticators: "LOGIN".');

    rescue(fn () => $user->notify(new ConciliationAgreedNotification(mh24ConciliationDetails())), report: false);

    expect(MailNotification::query()->sole()->last_error)->toContain('Failed to authenticate')
        ->not->toContain('smtp-user@ecolink.co');
});

test('spec 024 FR-002: el reintento de la cola suma un intento sobre la misma entrada', function () {
    $user = User::factory()->create();
    $notification = new ConciliationAgreedNotification(mh24ConciliationDetails());
    $notification->id = (string) Str::uuid();
    $job = new SendQueuedNotifications(collect([$user]), $notification, ['mail']);

    mh24UseFailingMailer();
    expect(fn () => $job->handle(app(ChannelManager::class)))->toThrow(TransportException::class);

    mh24UseArrayMailer();
    $job->handle(app(ChannelManager::class));

    $entry = MailNotification::query()->sole();

    expect($entry->status)->toBe('SENT')
        ->and($entry->attempts)->toBe(2)
        ->and($entry->last_error)->toContain('Connection refused')
        ->and(mh24Timeline($entry))->toBe(['QUEUED', 'ATTEMPT', 'FAILED', 'ATTEMPT', 'ACCEPTED'])
        ->and($entry->deliveries()->where('event_type', 'ATTEMPT')->pluck('attempt')->all())->toBe([1, 2]);
});

test('spec 024 FR-002: un correo que falla antes de armarse queda Fallido con el motivo y se completa al reintentar', function () {
    $user = User::factory()->create();
    $notification = new Mh24FlakyBusinessNotification;
    $notification->id = (string) Str::uuid();
    $job = new SendQueuedNotifications(collect([$user]), $notification, ['mail']);

    Mh24FlakyBusinessNotification::$explode = true;
    expect(fn () => $job->handle(app(ChannelManager::class)))->toThrow(RuntimeException::class);

    $entry = MailNotification::query()->sole();
    expect($entry->status)->toBe('FAILED')
        ->and($entry->recipient_email)->toBe($user->email)
        ->and($entry->last_error)->toContain('no pasó la verificación')
        ->and(mh24Timeline($entry))->toBe(['QUEUED', 'ATTEMPT', 'FAILED']);

    Mh24FlakyBusinessNotification::$explode = false;
    $job->handle(app(ChannelManager::class));

    $entry->refresh();
    expect($entry->status)->toBe('SENT')
        ->and($entry->subject)->toBe('Aviso que se recuperó')
        ->and($entry->attempts)->toBe(2);
});

test('spec 024 FR-002: el comando cierra como Fallido el intento sin confirmación de más de 15 minutos', function () {
    $stale = MailNotification::factory()->attempting()->create();
    $stale->forceFill(['updated_at' => now()->subMinutes(20)])->saveQuietly();
    $recent = MailNotification::factory()->attempting()->create();
    $waiting = MailNotification::factory()->create(['status' => 'QUEUED', 'attempts' => 0]);
    $waiting->forceFill(['updated_at' => now()->subMinutes(30)])->saveQuietly();

    $this->artisan('notifications:close-stale-mail')->assertSuccessful();

    expect($stale->fresh()->status)->toBe('FAILED')
        ->and($stale->fresh()->last_error)->toBe('Sin confirmación del servidor de correo')
        ->and($stale->deliveries()->latest('id')->value('event_type'))->toBe('FAILED')
        ->and($recent->fresh()->status)->toBe('QUEUED')
        ->and($waiting->fresh()->status)->toBe('QUEUED');
});

test('spec 024 FR-002: el cierre de intentos corre cada 15 minutos', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'notifications:close-stale-mail'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/15 * * * *');
});

test('spec 024 FR-005: un error al registrar no impide el envío ni la transacción del negocio', function () {
    $user = User::factory()->create();
    Log::spy();

    DB::transaction(function () use ($user) {
        // El registro falla de verdad (la tabla "no existe" para esta transacción).
        DB::statement('ALTER TABLE notifications RENAME TO notifications_off');

        $user->notifyNow(new ConciliationAgreedNotification(mh24ConciliationDetails()));

        // La transacción del negocio sigue viva (savepoint propio del registro).
        expect(DB::table('users')->where('id', $user->id)->exists())->toBeTrue();

        DB::statement('ALTER TABLE notifications_off RENAME TO notifications');
    });

    expect(mh24SentMessages())->toHaveCount(1)
        ->and(MailNotification::query()->count())->toBe(0);

    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'MAIL_HISTORY_WRITE_FAILED')->atLeast()->once();
});

test('spec 024 FR-004: el contenido registrado no se puede modificar desde la aplicación', function () {
    $user = User::factory()->create();
    $user->notify(new ConciliationAgreedNotification(mh24ConciliationDetails()));
    $entry = MailNotification::query()->sole();

    expect(fn () => $entry->forceFill(['subject' => 'Cambiado'])->save())->toThrow(QueryException::class);
});

test('spec 024 M2: un correo de cuenta que no declara sus secretos guarda solo el asunto enmascarado y metadatos', function () {
    $user = User::factory()->create();

    $user->notify(new Mh24UndeclaredAccountNotification);

    $entry = MailNotification::query()->sole();

    expect($entry->category)->toBe('ACCOUNT')
        ->and($entry->mail_type)->toBe('other')
        ->and($entry->text_body)->toBe('Cuerpo no guardado: este tipo de correo no declara sus datos sensibles.')
        ->and($entry->html_body)->toBeNull()
        ->and($entry->subject)->not->toContain('abc123')
        ->and(json_encode(DB::table('notifications')->first()))->not->toContain('Zq9-SECRETO')
        ->and($entry->status)->toBe('SENT');
});

test('spec 024 B3: el motivo del fallo no guarda los secretos de la notificación', function () {
    $user = User::factory()->create();

    rescue(fn () => $user->notifyNow(new Mh24SecretFailureNotification), report: false);

    $entry = MailNotification::query()->sole();
    expect($entry->status)->toBe('FAILED')
        ->and($entry->last_error)->toContain('No se pudo armar el correo')
        ->not->toContain('TOKEN-SECRETO-XYZ')
        ->and($entry->deliveries()->where('event_type', 'FAILED')->value('error_message'))->not->toContain('TOKEN-SECRETO-XYZ');
});

test('spec 024 B4: el log de un fallo al registrar no lleva el mensaje de la excepción', function () {
    $user = User::factory()->create();
    Log::spy();

    DB::transaction(function () use ($user) {
        DB::statement('ALTER TABLE notifications RENAME TO notifications_off');
        $user->notifyNow(new ConciliationAgreedNotification(mh24ConciliationDetails()));
        DB::statement('ALTER TABLE notifications_off RENAME TO notifications');
    });

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => $message === 'MAIL_HISTORY_WRITE_FAILED'
        && ! array_key_exists('message', $context)
        && ($context['sqlstate'] ?? null) === '42P01'
        && ($context['exception'] ?? null) === QueryException::class)->atLeast()->once();
});

test('spec 024 M1: guarda cómo se resolvió el destinatario (usuario, correo de organización o dirección)', function () {
    $user = User::factory()->create();
    Organization::factory()->create(['email' => 'contacto@acme.test']);

    $user->notify(new ConciliationAgreedNotification(mh24ConciliationDetails()));
    NotificationFacade::route('mail', 'contacto@acme.test')->notify(new ConciliationAgreedNotification(mh24ConciliationDetails()));
    NotificationFacade::route('mail', 'externo@transportes.test')->notify(new ConciliationAgreedNotification(mh24ConciliationDetails()));

    expect(MailNotification::query()->orderBy('id')->pluck('recipient_kind')->all())->toBe(['USER', 'ORGANIZATION_EMAIL', 'ADDRESS']);
});

test('spec 024 CR1: un motivo de 800 caracteres se recorta a 500 y el FAILED queda', function () {
    $user = User::factory()->create();
    mh24UseFailingMailer(str_repeat('x', 800));

    rescue(fn () => $user->notify(new ConciliationAgreedNotification(mh24ConciliationDetails())), report: false);

    $entry = MailNotification::query()->sole();
    expect($entry->status)->toBe('FAILED')
        ->and(mb_strlen($entry->last_error))->toBeLessThanOrEqual(500)
        ->and(mb_strlen($entry->deliveries()->where('event_type', 'FAILED')->value('error_message')))->toBeLessThanOrEqual(500);

    $queued = MailNotification::factory()->attempting()->create();
    app(MailHistoryRecorder::class)->failByKey($queued->mail_key, new RuntimeException(str_repeat('ñ', 800)));

    expect($queued->fresh()->status)->toBe('FAILED')
        ->and(mb_strlen($queued->fresh()->last_error))->toBeLessThanOrEqual(500);
});

test('spec 024 CR2: cada reintento que falla antes de armarse suma su intento y su fallo', function () {
    $user = User::factory()->create();
    $notification = new Mh24FlakyBusinessNotification;
    $notification->id = (string) Str::uuid();
    $job = new SendQueuedNotifications(collect([$user]), $notification, ['mail']);
    Mh24FlakyBusinessNotification::$explode = true;

    foreach (range(1, 3) as $i) {
        rescue(fn () => $job->handle(app(ChannelManager::class)), report: false);
    }

    $entry = MailNotification::query()->sole();
    expect($entry->attempts)->toBe(3)
        ->and($entry->status)->toBe('FAILED')
        ->and(mh24Timeline($entry))->toBe(['QUEUED', 'ATTEMPT', 'FAILED', 'ATTEMPT', 'FAILED', 'ATTEMPT', 'FAILED']);

    Mh24FlakyBusinessNotification::$explode = false;
});

test('spec 024 CR4: un envío que nunca salió de la cola se cierra a los 60 minutos', function () {
    $old = MailNotification::factory()->create(['status' => 'QUEUED', 'attempts' => 0]);
    $old->forceFill(['updated_at' => now()->subMinutes(61)])->saveQuietly();

    $this->artisan('notifications:close-stale-mail')->assertSuccessful();

    expect($old->fresh()->status)->toBe('FAILED')
        ->and($old->fresh()->last_error)->toBe('El envío no salió de la cola en 60 minutos')
        ->and($old->fresh()->attempts)->toBe(0);
});

test('spec 024 CR6: la entrada guarda el id del envío en una columna indexada', function () {
    $user = User::factory()->create();
    $notification = new ConciliationAgreedNotification(mh24ConciliationDetails());

    $user->notify($notification);

    $entry = MailNotification::query()->sole();
    expect($entry->notification_send_id)->not->toBeNull()
        ->and(str_starts_with($entry->mail_key, $entry->notification_send_id.':'))->toBeTrue()
        ->and(DB::table('pg_indexes')->where('tablename', 'notifications')->where('indexdef', 'like', '%(notification_send_id)%')->exists())->toBeTrue();
});
