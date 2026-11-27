<?php

namespace App\Console\Commands;

use App\Services\MailHistory\MailHistoryRecorder;
use Illuminate\Console\Command;

/**
 * Spec 024 (research R1, FR-002): marca Fallido ("Sin confirmación del
 * servidor de correo") todo intento abierto de más de 15 minutos: el proceso
 * murió, se agotó el tiempo o el envío síncrono lanzó sin dejar evento.
 * Programado cada 15 minutos en `routes/console.php`.
 */
class CloseStaleMailAttempts extends Command
{
    protected $signature = 'notifications:close-stale-mail {--minutes=15 : Antigüedad mínima del intento abierto}';

    protected $description = 'Cierra como fallidos los intentos de correo sin confirmación del servidor de correo.';

    public function handle(MailHistoryRecorder $recorder): int
    {
        $closed = $recorder->closeStale(max(1, (int) $this->option('minutes')));

        $this->info("Intentos cerrados: {$closed}.");

        return self::SUCCESS;
    }
}
