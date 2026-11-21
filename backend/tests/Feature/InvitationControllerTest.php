<?php

use App\Models\PasswordHistory;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Mecanismo de invitación de usuarios (reemplaza el registro público
// eliminado -- CU-006.1 modificado). InvitationController::accept() es
// público, sin auth:sanctum.

beforeEach(function () {
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    Notification::fake();
});

/**
 * @return array{0: User, 1: string}
 */
function createInvitedUser(): array
{
    $pending = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->firstOrFail();

    $user = User::factory()->create(['user_status_id' => $pending->id]);
    $token = UserInvitation::issueFor($user);

    return [$user, $token];
}

test('accept exitoso activa la cuenta, permite login con la nueva contraseña y marca accepted_at', function () {
    [$user, $token] = createInvitedUser();

    $this->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk();

    $user->refresh();
    expect($user->status->code)->toBe('ACTIVE')
        ->and(PasswordHistory::query()->where('user_id', $user->id)->exists())->toBeTrue();

    $row = DB::table('user_invitations')->where('user_id', $user->id)->first();
    expect($row->accepted_at)->not->toBeNull();

    // Sin login automático (mismo criterio que el register() eliminado) --
    // la contraseña nueva sí funciona en un login por separado. Se manda
    // `device_name` para tomar la rama de token Bearer (sin sesión) --
    // mismo motivo que el resto de la suite, ver AuthTest.
    $this->postJson('/api/login', [
        'login' => $user->username,
        'password' => 'NuevaClave123',
        'device_name' => 'test-device',
    ])->assertOk();

    expect(SecurityLog::query()->where('event_type', 'INVITATION_ACCEPTED')->exists())->toBeTrue();
});

test('accept con token expirado devuelve 422 genérico y no activa al usuario', function () {
    [$user, $token] = createInvitedUser();

    DB::table('user_invitations')->where('user_id', $user->id)->update(['expires_at' => now()->subDay()]);

    $this->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertUnprocessable()->assertJsonValidationErrors('token');

    expect($user->fresh()->status->code)->toBe('PENDING_ACTIVATION');
});

test('accept con una invitación ya aceptada devuelve 422 genérico (uso único)', function () {
    [$user, $token] = createInvitedUser();

    DB::table('user_invitations')->where('user_id', $user->id)->update(['accepted_at' => now()]);

    $this->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertUnprocessable()->assertJsonValidationErrors('token');
});

test('accept con token inexistente/inválido devuelve 422 genérico sin filtrar información', function () {
    createInvitedUser();

    $this->postJson('/api/invitations/accept', [
        'token' => 'este-token-no-existe-en-ninguna-parte',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertUnprocessable()->assertJsonValidationErrors('token');
});

test('accept rechaza si las contraseñas no coinciden', function () {
    [, $token] = createInvitedUser();

    $this->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'NuevaClave123',
        'password_confirmation' => 'OtraDistinta123',
    ])->assertUnprocessable()->assertJsonValidationErrors('password');
});

test('accept rechaza una contraseña que no cumple la política de complejidad', function () {
    [, $token] = createInvitedUser();

    $this->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'weak',
        'password_confirmation' => 'weak',
    ])->assertUnprocessable()->assertJsonValidationErrors('password');
});

// ---- Spec 001: búsqueda directa por huella y aceptación segura ----
// (research R5, R10.3, R10.5; FR-016, FR-017, FR-025; SC-004; T009)

const S001_GENERIC_INVITATION_ERROR = 'Enlace de invitación inválido o expirado.';

/**
 * Cuenta las llamadas a Hash::check sin cambiar el hasher real: decora la
 * instancia `hash` del contenedor y reenvía todo lo demás.
 */
function s001CountHashChecks(): object
{
    $counter = new class(app('hash')) implements Illuminate\Contracts\Hashing\Hasher
    {
        public int $checks = 0;

        public function __construct(private readonly object $inner) {}

        public function info($hashedValue): array
        {
            return $this->inner->info($hashedValue);
        }

        public function make(#[SensitiveParameter] $value, array $options = []): string
        {
            return $this->inner->make($value, $options);
        }

        public function check(#[SensitiveParameter] $value, $hashedValue, array $options = []): bool
        {
            $this->checks++;

            return $this->inner->check($value, $hashedValue, $options);
        }

        public function needsRehash($hashedValue, array $options = []): bool
        {
            return $this->inner->needsRehash($hashedValue, $options);
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->inner->{$method}(...$arguments);
        }
    };

    app()->instance('hash', $counter);
    Illuminate\Support\Facades\Hash::clearResolvedInstance('hash');

    return $counter;
}

/**
 * 2000 invitaciones pendientes y vigentes, emitidas con huella, en INSERTs
 * masivos (sin 2000 bcrypt). Si `$legacy`, sin huella (anteriores al cambio).
 */
function s001SeedPendingInvitations(int $count, bool $legacy = false): void
{
    $pending = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id');
    $hash = Illuminate\Support\Facades\Hash::make('otro-token-cualquiera');

    DB::statement(
        "INSERT INTO users (username, email, password_hash, user_status_id)
         SELECT 's001-bulk-'||g, 's001-bulk-'||g||'@example.test', ?, ? FROM generate_series(1, ?) g",
        [$hash, $pending, $count],
    );

    DB::statement(
        "INSERT INTO user_invitations (user_id, token_hash, token_lookup, expires_at)
         SELECT id, ?, ".($legacy ? 'NULL' : "encode(sha256(('s001-'||id)::bytea), 'hex')").", now() + interval '7 days'
         FROM users WHERE username LIKE 's001-bulk-%'",
        [$hash],
    );
}

function s001Accept(object $test, string $token): Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ]);
}

function s001AssertGenericError(Illuminate\Testing\TestResponse $response): void
{
    $response->assertUnprocessable()->assertExactJson([
        'message' => S001_GENERIC_INVITATION_ERROR,
        'errors' => ['token' => [S001_GENERIC_INVITATION_ERROR]],
    ]);
}

test('spec 001 SC-004 con 2000 pendientes, aceptar una válida hace a lo sumo un Hash::check', function () {
    s001SeedPendingInvitations(2000);
    [$user, $token] = createInvitedUser();
    $counter = s001CountHashChecks();

    s001Accept($this, $token)->assertOk();

    expect($counter->checks)->toBeLessThanOrEqual(1)
        ->and($user->fresh()->status->code)->toBe('ACTIVE');
});

test('spec 001 SC-004 con 2000 pendientes, un token falso no hace ningún Hash::check', function () {
    s001SeedPendingInvitations(2000);
    createInvitedUser();
    $counter = s001CountHashChecks();

    s001AssertGenericError(s001Accept($this, 'token-falso-que-no-existe-en-ninguna-parte'));

    expect($counter->checks)->toBe(0);
});

test('spec 001 R10.5 un token falso con una huella existente que no coincide no hace el escaneo de las viejas', function () {
    $fakeToken = 'token-falso-con-huella-existente';

    // Fila con la huella del token falso pero el hash de otro token.
    [$collision] = createInvitedUser();
    DB::table('user_invitations')->where('user_id', $collision->id)->update(['token_lookup' => UserInvitation::lookupFor($fakeToken)]);

    // Fila vieja (sin huella) cuyo hash SÍ coincide: solo el escaneo la encontraría.
    [$legacy] = createInvitedUser();
    DB::table('user_invitations')->where('user_id', $legacy->id)->update([
        'token_lookup' => null,
        'token_hash' => Illuminate\Support\Facades\Hash::make($fakeToken),
    ]);

    $counter = s001CountHashChecks();

    s001AssertGenericError(s001Accept($this, $fakeToken));

    expect($counter->checks)->toBe(1)
        ->and($legacy->fresh()->status->code)->toBe('PENDING_ACTIVATION')
        ->and($collision->fresh()->status->code)->toBe('PENDING_ACTIVATION');
});

test('spec 001 FR-017 una invitación vigente con token_lookup NULL se acepta por el escaneo heredado', function () {
    s001SeedPendingInvitations(3, legacy: true);
    [$user, $token] = createInvitedUser();
    DB::table('user_invitations')->where('user_id', $user->id)->update(['token_lookup' => null]);

    s001Accept($this, $token)->assertOk();

    expect($user->fresh()->status->code)->toBe('ACTIVE');
});

test('spec 001 FR-025 un usuario INACTIVE con invitación vigente recibe el error genérico y sigue INACTIVE', function () {
    $inactive = UserStatus::query()->firstOrCreate(['code' => 'INACTIVE'], ['name' => 'Inactivo', 'is_system' => true, 'is_active' => true]);
    [$user, $token] = createInvitedUser();
    $user->forceFill(['user_status_id' => $inactive->id, 'is_active' => false])->save();

    s001AssertGenericError(s001Accept($this, $token));

    expect($user->fresh()->status->code)->toBe('INACTIVE')
        ->and(DB::table('user_invitations')->where('user_id', $user->id)->value('accepted_at'))->toBeNull()
        ->and(PasswordHistory::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'INVITATION_ACCEPT_FAILED')->exists())->toBeTrue();
});

test('spec 001 FR-025 aceptar dos veces el mismo token: la segunda recibe el error genérico', function () {
    [, $token] = createInvitedUser();

    s001Accept($this, $token)->assertOk();
    s001AssertGenericError(s001Accept($this, $token));
});

test('spec 001 FR-025 si otra petición acepta la invitación entre la búsqueda y el UPDATE, el UPDATE condicional no activa la cuenta', function () {
    [$user, $token] = createInvitedUser();

    // Simula la carrera: justo después de localizar la invitación (cuando el
    // controller carga al usuario), otra petición ya la marcó como aceptada.
    User::retrieved(function (User $retrieved) use ($user) {
        if ($retrieved->id === $user->id) {
            DB::table('user_invitations')->where('user_id', $user->id)->whereNull('accepted_at')->update(['accepted_at' => now()]);
        }
    });

    s001AssertGenericError(s001Accept($this, $token));

    expect($user->fresh()->status->code)->toBe('PENDING_ACTIVATION')
        ->and(PasswordHistory::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'INVITATION_ACCEPTED')->exists())->toBeFalse();
});

test('spec 001 FR-025 el mensaje y el código no cambian: token falso, vencido y ya aceptado responden igual', function (string $case) {
    [$user, $token] = createInvitedUser();

    match ($case) {
        'falso' => $token = 'no-existe',
        'vencido' => DB::table('user_invitations')->where('user_id', $user->id)->update(['expires_at' => now()->subDay()]),
        'aceptado' => DB::table('user_invitations')->where('user_id', $user->id)->update(['accepted_at' => now()]),
    };

    s001AssertGenericError(s001Accept($this, $token));
})->with(['falso', 'vencido', 'aceptado']);

// ---- Spec 001 FR-025 (research R10.3, T041, revisión de seguridad H1/H2/H3):
// carreras de la aceptación ----

/**
 * Registra las consultas SQL en orden (solo el texto, en minúsculas).
 *
 * @return ArrayObject<int, string>
 */
function s001RecordQueries(): ArrayObject
{
    $queries = new ArrayObject;
    DB::listen(fn (Illuminate\Database\Events\QueryExecuted $query) => $queries->append(strtolower($query->sql)));

    return $queries;
}

/** Posición de la primera consulta que cumple `$matches`, o -1. */
function s001FirstQueryIndex(ArrayObject $queries, Closure $matches): int
{
    foreach ($queries as $index => $sql) {
        if ($matches($sql)) {
            return $index;
        }
    }

    return -1;
}

test('spec 001 FR-025 H1 si el usuario dejó de estar pendiente entre la búsqueda y la transacción, se rechaza y sigue en su estado', function () {
    $inactive = UserStatus::query()->firstOrCreate(['code' => 'INACTIVE'], ['name' => 'Inactivo', 'is_system' => true, 'is_active' => true]);
    [$user, $token] = createInvitedUser();

    // Simula la carrera: justo después de que el controller carga al usuario
    // (todavía pendiente), una desactivación concurrente lo deja INACTIVE.
    $fired = false;
    User::retrieved(function (User $retrieved) use ($user, $inactive, &$fired) {
        if (! $fired && $retrieved->id === $user->id) {
            $fired = true;
            DB::table('users')->where('id', $user->id)->update(['user_status_id' => $inactive->id, 'is_active' => false]);
        }
    });

    s001AssertGenericError(s001Accept($this, $token));

    expect($user->fresh()->status->code)->toBe('INACTIVE')
        ->and(DB::table('user_invitations')->where('user_id', $user->id)->value('accepted_at'))->toBeNull()
        ->and(PasswordHistory::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'INVITATION_ACCEPTED')->exists())->toBeFalse();
});

test('spec 001 FR-025 H2 aceptar con el token viejo después de un reenvío concurrente falla y el token nuevo sigue sirviendo', function (bool $legacy) {
    [$user, $token] = createInvitedUser();

    if ($legacy) {
        DB::table('user_invitations')->where('user_id', $user->id)->update(['token_lookup' => null]);
    }

    // Simula la carrera: la invitación ya se encontró con el token viejo y,
    // antes del UPDATE condicional, un reenvío reemplaza token_hash y
    // token_lookup en la MISMA fila (accepted_at sigue NULL).
    $newToken = null;
    User::retrieved(function (User $retrieved) use ($user, &$newToken) {
        if ($newToken === null && $retrieved->id === $user->id) {
            $newToken = UserInvitation::issueFor($retrieved);
        }
    });

    s001AssertGenericError(s001Accept($this, $token));

    expect($user->fresh()->status->code)->toBe('PENDING_ACTIVATION')
        ->and(DB::table('user_invitations')->where('user_id', $user->id)->value('accepted_at'))->toBeNull()
        ->and(PasswordHistory::query()->where('user_id', $user->id)->exists())->toBeFalse();

    s001Accept($this, $newToken)->assertOk();
    expect($user->fresh()->status->code)->toBe('ACTIVE');
})->with(['con huella' => false, 'invitación vieja sin huella' => true]);

test('spec 001 FR-025 H3 la aceptación bloquea al usuario antes de marcar la invitación (orden usuario → invitación)', function () {
    [, $token] = createInvitedUser();
    $queries = s001RecordQueries();

    s001Accept($this, $token)->assertOk();

    $userLock = s001FirstQueryIndex($queries, fn (string $sql) => str_contains($sql, 'from "users"') && str_contains($sql, 'for update'));
    $invitationUpdate = s001FirstQueryIndex($queries, fn (string $sql) => str_starts_with($sql, 'update "user_invitations"'));

    expect($userLock)->toBeGreaterThanOrEqual(0)
        ->and($invitationUpdate)->toBeGreaterThan($userLock);
});
