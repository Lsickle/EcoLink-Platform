<?php

namespace App\Notifications\Inbox;

use App\Models\Waste;
use DateTimeInterface;

/**
 * Spec 022 (data-model §3, FR-002, FR-003): piezas comunes de `toInbox()`.
 */
final class InboxKeys
{
    /**
     * Clave de los avisos sin versión natural del elemento (marcados con † en
     * data-model §3): contenido + segundo del envío. Fija para los reintentos
     * del job (la clave viaja armada) y para dos despachos iguales en el mismo
     * segundo.
     *
     * @param  array<mixed>  $details
     */
    public static function content(string $code, string|int $entity, array $details, int $occurredAt): string
    {
        return "{$code}:{$entity}:".sha1((string) json_encode($details)).":{$occurredAt}";
    }

    public static function timestamp(?DateTimeInterface $moment): int
    {
        return $moment?->getTimestamp() ?? 0;
    }

    /**
     * FR-002 (Clarification 16): el residuo por su nombre y, si lo tiene, su
     * código: "Aceite usado (RES-0001)".
     */
    public static function waste(?Waste $waste): string
    {
        return self::wasteLabel($waste?->name, $waste?->code);
    }

    public static function wasteLabel(?string $name, ?string $code): string
    {
        $name = trim((string) $name);
        $code = trim((string) $code);

        return match (true) {
            $name !== '' && $code !== '' => "{$name} ({$code})",
            $name !== '' => $name,
            $code !== '' => $code,
            default => 'sin nombre',
        };
    }

    /** Clarification 16: nombre del tratamiento, si se conoce. */
    public static function treatment(?string $name): string
    {
        return filled($name) ? trim($name) : 'sin nombre';
    }
}
