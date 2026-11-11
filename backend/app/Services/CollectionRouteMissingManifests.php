<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * Spec 013 (RN-193, FR-014, research R4): el descargue tiene recolecciones
 * Recogidas sin su manifiesto firmado. Es un 422 normal (`errors.manifests`)
 * más `missing_manifests[]`, para que la web enlace cada manifiesto.
 */
class CollectionRouteMissingManifests extends ValidationException
{
    /**
     * @param  list<array<string, mixed>>  $missing
     */
    public static function for(array $missing, string $summary): self
    {
        $count = count($missing);
        $exception = self::withMessages(['manifests' => [$summary]]);
        $exception->missing = $missing;
        $exception->headline = $count === 1
            ? 'Falta el manifiesto firmado de 1 recolección de este descargue.'
            : "Falta el manifiesto firmado de {$count} recolecciones de este descargue.";

        return $exception;
    }

    /** @var list<array<string, mixed>> */
    public array $missing = [];

    public string $headline = '';
}
