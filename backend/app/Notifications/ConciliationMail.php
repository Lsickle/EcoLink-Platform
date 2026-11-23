<?php

namespace App\Notifications;

/**
 * Spec 019 (research R8): filas y enlace comunes de los correos de la
 * conciliación. Los valores van sin escapar: `MailBlock::details()` los
 * escapa como HTML.
 */
final class ConciliationMail
{
    /**
     * @param  array{reference_number: string, route_code: string|null, treatment: string|null, gestor: string|null, quantity_kg: string, organization: string|null}  $details
     * @return array<string, string|null>
     */
    public static function rows(array $details, string $quantityLabel, string $organizationLabel): array
    {
        $group = implode(' · ', array_filter([$details['treatment'], $details['gestor']], fn (?string $value) => filled($value)));

        return [
            'Número' => $details['reference_number'],
            'Recorrido' => $details['route_code'],
            'Tratamiento · gestor' => $group === '' ? null : $group,
            $quantityLabel => self::formatKg($details['quantity_kg']),
            $organizationLabel => $details['organization'],
        ];
    }

    /**
     * Revisión de código (hallazgo 10): mismo formato que la web
     * (`formatKg` de `receptionFormat.ts`, `Intl.NumberFormat('es-CO')` con
     * 0 a 3 decimales): miles con ".", decimales con "," y sin ceros a la
     * derecha. "95,5 kg", "1.234,5 kg", "470 kg" (antes "95,500 kg", que un
     * lector colombiano puede leer como noventa y cinco mil).
     */
    public static function formatKg(string $quantityKg): string
    {
        return rtrim(rtrim(number_format((float) $quantityKg, 3, ',', '.'), '0'), ',').' kg';
    }

    /** Ruta web del detalle (R11). */
    public static function url(string $uuid): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/admin/conciliations/'.$uuid;
    }
}
