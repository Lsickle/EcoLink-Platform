<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Spec 024 (research R6; FR-006, RN-NOT-156, Clarification 9; revisión de
 * seguridad M3 y B5): depuración diaria del historial de correos, por lotes.
 *
 *   - Anula `html_body` de las entradas de más de 90 días (el HTML solo sirve
 *     para ver y reenviar el correo tal como salió; el texto, los metadatos y
 *     la evidencia se conservan).
 *   - Borra las entradas de más de 12 meses con su evidencia
 *     (`notification_deliveries`, en cascada). Cada fila vence a sus 12 meses:
 *     un reenvío más reciente queda sin enlace al original (SET NULL).
 *
 * Es la única vía: los triggers solo lo permiten con `ecolink.mail_prune = on`
 * (que este comando pone en cada transacción) y solo sobre filas con esa
 * antigüedad.
 */
class PruneMailHistory extends Command
{
    public const RETENTION_MONTHS = 12;

    public const HTML_RETENTION_DAYS = 90;

    protected $signature = 'notifications:prune-mail-history {--chunk=1000 : Filas por lote}';

    protected $description = 'Borra el HTML del historial de correos de más de 90 días y las entradas de más de 12 meses con su evidencia.';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));

        $cleared = $this->inBatches(<<<'SQL'
            UPDATE notifications SET html_body = NULL WHERE id IN (
                SELECT id FROM notifications
                WHERE html_body IS NOT NULL AND created_at < now() - make_interval(days => ?)
                ORDER BY id LIMIT ?
            )
        SQL, [self::HTML_RETENTION_DAYS, $chunk], update: true);

        $deleted = $this->inBatches(<<<'SQL'
            DELETE FROM notifications WHERE id IN (
                SELECT id FROM notifications
                WHERE created_at < now() - make_interval(months => ?)
                ORDER BY id LIMIT ?
            )
        SQL, [self::RETENTION_MONTHS, $chunk]);

        $this->info("HTML depurado: {$cleared}. Correos depurados: {$deleted}.");

        return self::SUCCESS;
    }

    /**
     * @param  list<int>  $bindings
     */
    private function inBatches(string $sql, array $bindings, bool $update = false): int
    {
        $total = 0;

        do {
            $batch = DB::transaction(function () use ($sql, $bindings, $update) {
                DB::select("SELECT set_config('ecolink.mail_prune', 'on', true)");

                return $update ? DB::update($sql, $bindings) : DB::delete($sql, $bindings);
            });

            $total += $batch;
        } while ($batch > 0);

        return $total;
    }
}
