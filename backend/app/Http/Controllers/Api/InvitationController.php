<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\PasswordHistory;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Mecanismo de invitación de usuarios (reemplaza el registro público de
 * AuthController::register(), eliminado -- CU-006.1 modificado): un usuario
 * nace `PENDING_ACTIVATION` (creado por un admin vía
 * UserManagementController::store(), o -- en la próxima tarea, fuera de
 * alcance aquí -- vía una solicitud de invitación aprobada) y activa su
 * propia cuenta aquí, fijando su contraseña real. Antes de esto, el
 * `password_hash` del usuario es un placeholder aleatorio inutilizable.
 *
 * `accept()` es público (sin `auth:sanctum`) -- mismo criterio que
 * PasswordRecoveryController: mensajes de error siempre genéricos, sin
 * revelar si el token "existió" vs "expiró" vs "ya fue usado" (evita
 * enumeración). Rate limiting dedicado `invitation-accept` (ver
 * AppServiceProvider::configureRateLimiting()).
 */
class InvitationController extends Controller
{
    use LogsSecurityEvents;

    private const GENERIC_ERROR_MESSAGE = 'Enlace de invitación inválido o expirado.';

    public function accept(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
        ]);

        $invitationRow = UserInvitation::findValidByPlainToken($data['token']);

        $user = $invitationRow ? User::query()->with('status')->find($invitationRow->user_id) : null;

        // Spec 001 FR-025 (research R10.3, A1): solo se acepta si el usuario
        // sigue pendiente de activación -- un usuario desactivado (o activado
        // por otra vía) no se reactiva con un enlace viejo. Mismo mensaje
        // genérico que el resto de los rechazos.
        if (! $invitationRow || ! $user || $user->status?->code !== 'PENDING_ACTIVATION') {
            $this->rejectAcceptance($request);
        }

        $accepted = DB::transaction(function () use ($data, $invitationRow, &$user): bool {
            // Spec 001 FR-025 (revisión de seguridad H1/H3): el usuario se
            // bloquea ANTES de tocar la invitación (orden fijo usuario →
            // invitación, igual que `UserManagementController::deactivate()`
            // y `GeneratorBulkImportInvitedEmailController`) y su estado se
            // vuelve a leer bajo el bloqueo: si una desactivación concurrente
            // lo sacó de PENDING_ACTIVATION, no se activa.
            $user = User::query()->with('status')->whereKey($invitationRow->user_id)->lockForUpdate()->first();

            if ($user === null || $user->status?->code !== 'PENDING_ACTIVATION') {
                return false;
            }

            // Spec 001 FR-025 (R10.3): uso único también ante dos peticiones
            // simultáneas con el mismo token. El UPDATE condicional sobre
            // `accepted_at IS NULL` es el que decide; si no afecta una fila,
            // otra petición ya la aceptó y no se toca al usuario.
            // Revisión de seguridad H2: además filtra por la huella de la fila
            // encontrada (o por `token_hash` en las viejas sin huella); un
            // reenvío concurrente las reemplaza y el token viejo ya no activa.
            $marked = DB::table('user_invitations')
                ->where('id', $invitationRow->id)
                ->whereNull('accepted_at')
                ->when(
                    $invitationRow->token_lookup !== null,
                    fn ($query) => $query->where('token_lookup', $invitationRow->token_lookup),
                    fn ($query) => $query->whereNull('token_lookup')->where('token_hash', $invitationRow->token_hash),
                )
                ->update(['accepted_at' => now(), 'updated_at' => now()]);

            if ($marked !== 1) {
                return false;
            }

            $activeStatus = UserStatus::query()->where('code', 'ACTIVE')->firstOrFail();

            $user->forceFill([
                'password_hash' => $data['password'],
                'user_status_id' => $activeStatus->id,
            ])->save();

            PasswordHistory::query()->create([
                'user_id' => $user->id,
                'password_hash' => $user->password_hash,
            ]);

            return true;
        });

        if (! $accepted) {
            $this->rejectAcceptance($request);
        }

        $this->logSecurityEvent($request, 'INVITATION_ACCEPTED', 'SUCCESS', "Invitación aceptada, cuenta '{$user->username}' activada.", $user);

        // Sin login automático -- mismo criterio que el register() eliminado,
        // el usuario inicia sesión por separado con su contraseña nueva.
        return response()->json(['message' => 'Cuenta activada correctamente. Ya puedes iniciar sesión.']);
    }

    /**
     * Rechazo genérico (sin revelar si el token no existe, venció, ya se usó
     * o el usuario ya no está pendiente), con su evento de auditoría.
     */
    private function rejectAcceptance(Request $request): never
    {
        $this->logSecurityEvent($request, 'INVITATION_ACCEPT_FAILED', 'FAILURE', 'Token de invitación inválido, expirado o ya utilizado.');

        throw ValidationException::withMessages(['token' => [self::GENERIC_ERROR_MESSAGE]]);
    }
}
