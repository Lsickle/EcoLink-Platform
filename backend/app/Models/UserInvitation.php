<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Notifications\UserInvitationNotification;
use Database\Factories\UserInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Mecanismo de invitación de usuarios (reemplaza el registro público de
// AuthController::register(), eliminado -- CU-006.1 modificado). Fila de
// estado TRANSITORIO gestionada por upsert() (ver issueFor()), no un
// catálogo -- sin SoftDeletes a propósito.
#[Fillable(['user_id', 'token_hash', 'invited_by', 'expires_at', 'accepted_at', 'resend_count'])]
class UserInvitation extends Model
{
    /** @use HasFactory<UserInvitationFactory> */
    use HasFactory, HasUuid;

    public const INVITATION_TTL_DAYS = 7;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * Spec 001 (research R10.5): etiqueta de la clave derivada para la huella
     * del token. Versionada para poder rotar el esquema sin ambigüedad.
     */
    private const LOOKUP_KEY_LABEL = 'ecolink:invitation-lookup:v1';

    /**
     * Punto único de reutilización para "emitir una invitación" -- usado por
     * UserManagementController::store() (invitación inicial al crear un
     * usuario) y UserManagementController::resendInvitation() (reenvío,
     * mismo método, la fila se reutiliza vía upsert). La SIGUIENTE tarea
     * (solicitudes de invitación, `invitation_requests`) debe invocar este
     * MISMO método al aprobar una solicitud -- ver firma abajo, no duplicar
     * esta lógica ahí.
     *
     * Firma estable: `UserInvitation::issueFor(User $user, ?User $invitedBy = null, int $ttlDays = 7): string`
     * Devuelve el token en TEXTO PLANO (para que el llamador pueda usarlo
     * de inmediato si hace falta, p. ej. en tests) -- NUNCA se persiste así,
     * solo viaja por la notificación (ver UserInvitationNotification).
     *
     * Spec 001 (research R5, FR-011): `$ttlDays` es opcional y va al final
     * (compatibilidad con los llamadores existentes, que siguen en 7 días);
     * la carga masiva de Generadores pasa 30. Además de `token_hash` (bcrypt)
     * se guarda `token_lookup` (HMAC con clave derivada, ver lookupFor()), y
     * el upsert lo actualiza: tras un reenvío la huella vieja deja de existir
     * (R10.5).
     *
     * Spec 001 (research R10.10, FR-022): `$mailContext` (opcional, al final)
     * lo pasa solo la carga masiva de Generadores
     * (`{generator_legal_name, generator_tax_id, registered_by}`) y va tal cual
     * a la notificación, que agrega las líneas de contexto.
     *
     * `upsert()` (no `updateOrInsert()` -- mismo hallazgo de seguridad ya
     * corregido en PasswordRecoveryController::forgot(), no atómico) sobre
     * la UNIQUE(user_id): un reenvío reutiliza la MISMA fila en vez de
     * acumular filas por invitación. `uuid`/`resend_count`/`created_at` se
     * excluyen deliberadamente de las columnas a actualizar en conflicto --
     * de lo contrario cada reenvío resetearía `resend_count` a 0, que el
     * llamador (resendInvitation()) incrementa aparte tras esta llamada.
     *
     * @param  array{generator_legal_name: string, generator_tax_id: string, registered_by: string}|null  $mailContext
     */
    public static function issueFor(User $user, ?User $invitedBy = null, int $ttlDays = self::INVITATION_TTL_DAYS, ?array $mailContext = null): string
    {
        $token = Str::random(40);
        $expiresAt = now()->addDays($ttlDays);

        DB::table('user_invitations')->upsert(
            [[
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'token_hash' => Hash::make($token),
                'token_lookup' => self::lookupFor($token),
                'invited_by' => $invitedBy?->id,
                'expires_at' => $expiresAt,
                'accepted_at' => null,
                'resend_count' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['user_id'],
            ['token_hash', 'token_lookup', 'invited_by', 'expires_at', 'accepted_at', 'updated_at'],
        );

        $user->notify(new UserInvitationNotification($token, $expiresAt, $mailContext));

        return $token;
    }

    /**
     * Spec 001 (research R5, R10.5, FR-016): huella determinista del token
     * para localizar su fila sin comparar con bcrypt contra todas las
     * pendientes. HMAC-SHA256 con una clave DERIVADA de la de la app, nunca
     * `app.key` directa:
     *
     *     hash_hmac('sha256', $token, hash_hmac('sha256', 'ecolink:invitation-lookup:v1', <clave>))
     *
     * `<clave>` es la clave de la app decodificada igual que lo hace Laravel
     * (EncryptionServiceProvider::parseKey()): si trae el prefijo `base64:`
     * se usan los bytes decodificados; si no, el valor tal cual. Así la misma
     * clave da la misma huella venga como venga escrita en el entorno.
     *
     * @param  string|null  $key  clave en el formato de `config('app.key')`; por defecto, la actual
     */
    public static function lookupFor(string $token, ?string $key = null): string
    {
        $rawKey = self::decodeAppKey($key ?? (string) config('app.key'));

        return hash_hmac('sha256', $token, hash_hmac('sha256', self::LOOKUP_KEY_LABEL, $rawKey));
    }

    /**
     * Spec 001 (research R5, R10.5, FR-016, FR-017): localiza la invitación
     * vigente (no vencida, no aceptada) que corresponde al token en texto
     * plano.
     *
     * 1. Busca por `token_lookup` con la clave actual y luego con cada una de
     *    `config('app.previous_keys')` (APP_PREVIOUS_KEYS), para que rotar la
     *    clave de la app no invalide las invitaciones vigentes. Si encuentra
     *    una fila, ESA es la respuesta: se confirma con `Hash::check` (y debe
     *    estar vigente) o se rechaza, sin caer al paso 2 -- una huella que
     *    existe pero no coincide nunca dispara el escaneo.
     * 2. Fallback heredado (FR-017): solo si ninguna huella existe, compara
     *    con bcrypt contra las vigentes con `token_lookup IS NULL` (emitidas
     *    antes del cambio). Ese universo no crece y se vacía al vencer.
     *
     * RETIRO DEL FALLBACK (paso 2): despliegue de la spec 001 + 7 días (TTL
     * máximo de las invitaciones heredadas). Después, borrar el paso 2 y
     * dejar `token_lookup` NOT NULL (issue de Linear, T040).
     */
    public static function findValidByPlainToken(string $token): ?object
    {
        foreach (self::lookupKeys() as $key) {
            $lookup = self::lookupFor($token, $key);
            $row = DB::table('user_invitations')->where('token_lookup', $lookup)->first();

            if ($row !== null) {
                $isValid = $row->accepted_at === null
                    && Carbon::parse($row->expires_at)->isFuture()
                    && hash_equals($row->token_lookup, $lookup)
                    && Hash::check($token, $row->token_hash);

                return $isValid ? $row : null;
            }
        }

        return DB::table('user_invitations')
            ->whereNull('token_lookup')
            ->whereNull('accepted_at')
            ->where('expires_at', '>', Carbon::now())
            ->get()
            ->first(fn (object $row): bool => Hash::check($token, $row->token_hash));
    }

    /**
     * Spec 001 FR-025 (research R10.3): anula la invitación pendiente del
     * usuario (al desactivarlo o cambiarle el correo). Se borra la fila, que
     * es transitoria; una invitación ya aceptada no se toca.
     */
    public static function deletePendingFor(User $user): void
    {
        DB::table('user_invitations')->where('user_id', $user->id)->whereNull('accepted_at')->delete();
    }

    /**
     * Clave actual primero, luego las anteriores (sin repetir ni vacías).
     *
     * @return list<string>
     */
    private static function lookupKeys(): array
    {
        return array_values(array_unique(array_filter(
            [(string) config('app.key'), ...(array) config('app.previous_keys', [])],
            fn (mixed $key): bool => is_string($key) && $key !== '',
        )));
    }

    private static function decodeAppKey(string $key): string
    {
        return Str::startsWith($key, 'base64:') ? base64_decode(Str::after($key, 'base64:')) : $key;
    }
}
