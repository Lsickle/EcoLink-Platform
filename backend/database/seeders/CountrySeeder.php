<?php

namespace Database\Seeders;

use App\Models\Country;
use Illuminate\Database\Seeder;

/**
 * Catálogo Maestro "Países" (ISO 3166-1 alpha-2) -- 246 filas reales desde
 * `database/seeders/data_countries.json` (Batch 1/3 de Catálogos Maestros,
 * 2026-07-15). Reemplaza el subconjunto de prueba anterior (un único país
 * "Colombia", sembrado por el extinto `GeographySeeder`). Catálogo de
 * referencia global, no exclusivo de Colombia (D-P01) -- se siembran todos.
 *
 * Solo Colombia nace ACTIVA (decisión del usuario, 2026-11-02): el alcance
 * actual de la aplicación es solo Colombia y una lista de 246 países en cada
 * selector estorbaba. `is_active` se fija SOLO al crear la fila: re-sembrar
 * no pisa un país que un admin haya activado o inactivado a mano.
 */
class CountrySeeder extends Seeder
{
    private const ACTIVE_ISO_CODES = ['CO'];

    public function run(): void
    {
        $rows = json_decode(file_get_contents(database_path('seeders/data_countries.json')), true);

        foreach ($rows as $row) {
            $country = Country::query()->firstOrNew(['iso_code' => $row['iso_code']]);
            $country->name = $row['name'];

            if (! $country->exists) {
                $country->is_active = in_array($row['iso_code'], self::ACTIVE_ISO_CODES, true);
            }

            $country->save();
        }
    }
}
