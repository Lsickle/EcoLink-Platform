<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use RuntimeException;
use UnexpectedValueException;

/**
 * Cuentas de los socios de EcoLink (pedido del usuario, 2026-11-27): staff de
 * la organización plataforma con el mismo rol ADMINISTRADOR que la cuenta de
 * {@see PlatformAdminSeeder}, activas desde el inicio.
 *
 * Reutiliza `user:create-admin`, igual que PlatformAdminSeeder (Person + User +
 * PasswordHistory + UserRole + SecurityLog en una transacción).
 *
 * - La contraseña sale de `PLATFORM_PARTNERS_PASSWORD` (config
 *   `app.platform_partners_password`), nunca del código. Por decisión del
 *   usuario es fija y sin cambio obligatorio en el primer ingreso (advertido:
 *   el staging es público y estas cuentas administran todas las
 *   organizaciones).
 * - Solo corre en local, testing o staging, como PlatformAdminSeeder.
 * - Idempotente: una cuenta que ya existe no se toca (no se le reinicia la
 *   contraseña).
 */
class PlatformPartnersSeeder extends Seeder
{
    /**
     * @var list<array{email: string, first_name: string, last_name: string}>
     */
    public const PARTNERS = [
        ['email' => 'brayan.escobar@ecolink.com', 'first_name' => 'Brayan', 'last_name' => 'Escobar'],
        ['email' => 'fernanda.quintero@ecolink.com', 'first_name' => 'Fernanda', 'last_name' => 'Quintero'],
        ['email' => 'felipe.martinez@ecolink.com', 'first_name' => 'Felipe', 'last_name' => 'Martinez'],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing', 'staging'])) {
            throw new RuntimeException(
                'PlatformPartnersSeeder: solo puede correr en entornos local, testing o staging -- '
                .'entorno actual: '.app()->environment()
            );
        }

        $pending = array_filter(
            self::PARTNERS,
            fn (array $partner) => ! User::query()->whereRaw('LOWER(email) = ?', [Str::lower($partner['email'])])->exists(),
        );

        if ($pending === []) {
            return;
        }

        $password = config('app.platform_partners_password');

        if (empty($password)) {
            throw new UnexpectedValueException(
                'PlatformPartnersSeeder: falta la variable de entorno PLATFORM_PARTNERS_PASSWORD '
                .'(config `app.platform_partners_password`) para crear las cuentas de los socios de EcoLink.'
            );
        }

        foreach ($pending as $partner) {
            $exitCode = Artisan::call('user:create-admin', [
                'email' => $partner['email'],
                '--password' => $password,
                '--first-name' => $partner['first_name'],
                '--last-name' => $partner['last_name'],
                '--force' => true,
            ]);

            if ($exitCode !== 0) {
                throw new RuntimeException(
                    "PlatformPartnersSeeder: no se pudo crear la cuenta '{$partner['email']}'. "
                    .'Salida de `user:create-admin`: '.trim(Artisan::output())
                );
            }
        }
    }
}
