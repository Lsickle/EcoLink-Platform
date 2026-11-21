<?php

use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Spec 001 (research R5, R10.5, FR-016, FR-017, T008): huella HMAC del token
// de invitación con clave derivada, vigencia configurable y rotación de la
// clave de la app.

beforeEach(function () {
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
    Notification::fake();
});

function pendingInvitationUser(): User
{
    return User::factory()->create(['user_status_id' => UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id')]);
}

function invitationRowFor(User $user): object
{
    return DB::table('user_invitations')->where('user_id', $user->id)->first();
}

test('spec 001 R5 issueFor escribe token_lookup y token_hash, con TTL por defecto de 7 días', function () {
    $this->freezeSecond();
    $user = pendingInvitationUser();

    $token = UserInvitation::issueFor($user);
    $row = invitationRowFor($user);

    expect($row->token_lookup)->toBe(UserInvitation::lookupFor($token))
        ->and(strlen($row->token_lookup))->toBe(64)
        ->and(password_verify($token, $row->token_hash))->toBeTrue()
        ->and($row->token_hash)->not->toBe($token)
        ->and(now()->parse($row->expires_at)->equalTo(now()->addDays(7)))->toBeTrue();
});

test('spec 001 FR-011 issueFor con ttlDays: 30 vence a los 30 días', function () {
    $this->freezeSecond();
    $user = pendingInvitationUser();

    UserInvitation::issueFor($user, null, ttlDays: 30);

    expect(now()->parse(invitationRowFor($user)->expires_at)->equalTo(now()->addDays(30)))->toBeTrue();
});

test('spec 001 R10.5 reenvío: el token viejo deja de servir, el nuevo sirve y token_lookup cambia', function () {
    $user = pendingInvitationUser();

    $oldToken = UserInvitation::issueFor($user);
    $oldLookup = invitationRowFor($user)->token_lookup;

    $newToken = UserInvitation::issueFor($user);
    $newLookup = invitationRowFor($user)->token_lookup;

    expect($newLookup)->not->toBe($oldLookup)
        ->and($newLookup)->toBe(UserInvitation::lookupFor($newToken))
        ->and(UserInvitation::findValidByPlainToken($oldToken))->toBeNull()
        ->and(UserInvitation::findValidByPlainToken($newToken)?->user_id)->toBe($user->id)
        ->and(DB::table('user_invitations')->where('user_id', $user->id)->count())->toBe(1);
});

test('spec 001 R10.5 la huella usa la clave derivada ecolink:invitation-lookup:v1, no app.key directa', function () {
    $rawKey = random_bytes(32);
    config(['app.key' => 'base64:'.base64_encode($rawKey)]);
    $user = pendingInvitationUser();

    $token = UserInvitation::issueFor($user);
    $lookup = invitationRowFor($user)->token_lookup;

    $derivedKey = hash_hmac('sha256', 'ecolink:invitation-lookup:v1', $rawKey);

    expect($lookup)->toBe(hash_hmac('sha256', $token, $derivedKey))
        ->and($lookup)->not->toBe(hash_hmac('sha256', $token, $rawKey))
        ->and($lookup)->not->toBe(hash_hmac('sha256', $token, (string) config('app.key')))
        ->and($lookup)->not->toBe(hash('sha256', $token));
});

test('spec 001 R10.5 app.key con prefijo base64: se decodifica igual que Laravel', function () {
    $rawKey = random_bytes(32);

    expect(UserInvitation::lookupFor('token-x', 'base64:'.base64_encode($rawKey)))
        ->toBe(UserInvitation::lookupFor('token-x', $rawKey));
});

test('spec 001 R10.5 con APP_PREVIOUS_KEYS, una invitación emitida con la clave anterior se encuentra tras rotar app.key', function () {
    $oldKey = 'base64:'.base64_encode(random_bytes(32));
    $newKey = 'base64:'.base64_encode(random_bytes(32));
    config(['app.key' => $oldKey, 'app.previous_keys' => []]);
    $user = pendingInvitationUser();
    $token = UserInvitation::issueFor($user);

    config(['app.key' => $newKey, 'app.previous_keys' => []]);
    expect(UserInvitation::findValidByPlainToken($token))->toBeNull();

    config(['app.key' => $newKey, 'app.previous_keys' => [$oldKey]]);
    expect(UserInvitation::findValidByPlainToken($token)?->user_id)->toBe($user->id);
});

test('spec 001 FR-017 una invitación vieja sin huella y vigente se encuentra por el escaneo heredado', function () {
    $user = pendingInvitationUser();
    $token = UserInvitation::issueFor($user);
    DB::table('user_invitations')->where('user_id', $user->id)->update(['token_lookup' => null]);

    expect(UserInvitation::findValidByPlainToken($token)?->user_id)->toBe($user->id);
});

test('spec 001 R10.5 una huella encontrada pero vencida o ya aceptada no se acepta', function (array $change) {
    $user = pendingInvitationUser();
    $token = UserInvitation::issueFor($user);
    DB::table('user_invitations')->where('user_id', $user->id)->update($change);

    expect(UserInvitation::findValidByPlainToken($token))->toBeNull();
})->with([
    'vencida' => [['expires_at' => now()->subMinute()]],
    'aceptada' => [['accepted_at' => now()]],
]);
