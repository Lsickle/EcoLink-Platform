<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportSchedule;
use App\Models\User;

/**
 * Spec 014 (US6, T066, aclaraciones 29 y 30): cuentas personales de la
 * tripulación de un recorrido.
 *
 *   - Una ficha "tiene cuenta para operar" si su `user_id` apunta a un
 *     usuario no borrado, activo (`is_active` y estado ACTIVE; una invitación
 *     pendiente no cuenta), con el rol CONDUCTOR_AUXILIAR vigente, de la
 *     organización de la ficha y de la MISMA persona (aclaración 29).
 *   - `assertReady()`: confirmar y poner en ruta responden 422
 *     `CREW_ACCOUNT_REQUIRED` con `missing_crew` (quién falta) si el
 *     conductor o el auxiliar (si lo hay) no la tiene.
 *   - `capacityOf()`: en qué calidad está asignada una ficha al recorrido
 *     (CONDUCTOR o AUXILIAR), para la firma en sitio (T067).
 *
 * T070 (aclaración 34): las mismas reglas valen para la programación suelta
 * (`transport_schedules` sin recorrido, flujo de la 013), que también tiene
 * `transport_personnel_id` y `assistant_personnel_id`: confirmarla exige las
 * cuentas y su conductor o auxiliar firma en sitio en su calidad.
 */
final class CollectionRouteCrew
{
    public const CREW_ACCOUNT_REQUIRED = 'CREW_ACCOUNT_REQUIRED';

    public const CAPACITY_DRIVER = 'CONDUCTOR';

    public const CAPACITY_ASSISTANT = 'AUXILIAR';

    public const CAPACITIES = [self::CAPACITY_DRIVER, self::CAPACITY_ASSISTANT];

    public static function accountReady(TransportPersonnel $personnel): bool
    {
        if ($personnel->user_id === null) {
            return false;
        }

        $user = User::query()->with('status:id,code')->find($personnel->user_id);

        return $user !== null
            && $user->is_active
            && $user->status?->code === 'ACTIVE'
            && $user->person_id !== null
            && (int) $user->person_id === (int) $personnel->person_id
            && (int) $user->tenant_organization_id === (int) $personnel->organization_id
            && $user->hasRole(TransportPersonnelUserLink::ROLE_CODE);
    }

    /**
     * @return list<array{role: string, transport_personnel_id: int, name: string|null}>
     */
    public static function missingAccounts(TransportRoute|TransportSchedule $route): array
    {
        $missing = [];

        foreach ([self::CAPACITY_DRIVER => $route->transport_personnel_id, self::CAPACITY_ASSISTANT => $route->assistant_personnel_id] as $capacity => $personnelId) {
            if ($personnelId === null) {
                continue;
            }

            $personnel = TransportPersonnel::withTrashed()->with('person:id,full_name')->find($personnelId);

            if ($personnel !== null && ! self::accountReady($personnel)) {
                $missing[] = ['role' => $capacity, 'transport_personnel_id' => $personnel->id, 'name' => $personnel->person?->full_name];
            }
        }

        return $missing;
    }

    /**
     * Spec 016 (T006): contexto del mensaje; `code` y `missing_crew` no cambian.
     */
    public const CONTEXT_CONFIRM = 'confirm';

    public const CONTEXT_REASSIGN = 'reassign';

    /**
     * @param  self::CONTEXT_*  $context  `reassign`: al reasignar (spec 016) el mensaje no habla de confirmar ni poner en ruta.
     *
     * @throws CodedUnprocessable 422 `CREW_ACCOUNT_REQUIRED`
     */
    public static function assertReady(TransportRoute|TransportSchedule $route, string $context = self::CONTEXT_CONFIRM): void
    {
        $missing = self::missingAccounts($route);

        if ($missing === []) {
            return;
        }

        $who = implode(' y ', array_map(fn (array $member) => ($member['role'] === self::CAPACITY_DRIVER ? 'el conductor' : 'el auxiliar').($member['name'] ? " ({$member['name']})" : ''), $missing));

        throw CodedUnprocessable::because(
            self::CREW_ACCOUNT_REQUIRED,
            'crew',
            match (true) {
                $context === self::CONTEXT_REASSIGN => "La tripulación asignada necesita cuenta activa de EcoLink: {$who} no la tiene ligada a su ficha. Créela desde la ficha de personal o elija a otra persona.",
                $route instanceof TransportSchedule => "No se puede confirmar la programación: {$who} no tiene una cuenta activa de EcoLink ligada a su ficha. Créela desde la ficha de personal.",
                default => "No se puede confirmar ni poner en ruta: {$who} no tiene una cuenta activa de EcoLink ligada a su ficha. Créela desde la ficha de personal.",
            },
            ['missing_crew' => $missing],
        );
    }

    /**
     * T067: calidad en que la ficha está asignada al recorrido (o, T070, a la
     * programación suelta), o null.
     */
    public static function capacityOf(TransportRoute|TransportSchedule $route, TransportPersonnel $personnel): ?string
    {
        return match ((int) $personnel->id) {
            (int) $route->transport_personnel_id => self::CAPACITY_DRIVER,
            (int) $route->assistant_personnel_id => self::CAPACITY_ASSISTANT,
            default => null,
        };
    }
}
