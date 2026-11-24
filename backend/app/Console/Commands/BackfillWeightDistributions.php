<?php

namespace App\Console\Commands;

use App\Models\UnloadReception;
use App\Models\User;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Console\Command;
use Throwable;

/**
 * Spec 020 (US3, T026; research R12, FR-024): prepara las distribuciones de
 * pesos que faltan en las recepciones CLOSED (cerradas antes del despliegue,
 * o cuyo job `PrepareWeightDistribution` falló). Se corre al desplegar,
 * después de los seeders.
 *
 *   - `--actor=<user id>` es obligatorio: queda como el usuario que disparó
 *     la preparación (`created_by_trigger_user_id`, `WorkflowLog` de la
 *     automática y auditoría).
 *   - Por lotes (`chunkById`), solo las recepciones CLOSED sin distribución;
 *     `WeightDistributionReadiness::evaluate()` es idempotente, así que
 *     correrlo de nuevo no crea ni toca nada.
 *   - Un fallo en una recepción se reporta y no detiene el resto.
 *   - T048: las que ya tenían distribución se cuentan aparte ("ya existentes").
 */
class BackfillWeightDistributions extends Command
{
    private const CHUNK_SIZE = 100;

    protected $signature = 'weight-distributions:backfill {--actor= : id del usuario que queda como disparador}';

    protected $description = 'Prepara las distribuciones de pesos que faltan en los descargues cerrados.';

    public function handle(WeightDistributionReadiness $readiness): int
    {
        $actorId = (string) $this->option('actor');
        $actor = ctype_digit($actorId) ? User::query()->find((int) $actorId) : null;

        if ($actor === null) {
            $this->error('Indique con --actor el id de un usuario existente.');

            return self::FAILURE;
        }

        $counts = ['created' => 0, 'existing' => 0, 'not_ready' => 0, 'failed' => 0];

        UnloadReception::query()
            ->where('status', UnloadReception::STATUS_CLOSED)
            ->whereDoesntHave('weightDistribution')
            ->chunkById(self::CHUNK_SIZE, function ($receptions) use ($readiness, $actor, &$counts) {
                foreach ($receptions as $reception) {
                    try {
                        $result = $readiness->evaluate($reception, $actor);
                        $counts[self::outcome($result)]++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $counts['failed']++;
                    }
                }
            });

        $this->info("Distribuciones creadas: {$counts['created']}");
        $this->info("Ya existentes: {$counts['existing']}");
        $this->info("Descargues todavía sin base: {$counts['not_ready']}");
        $this->info("Fallidos: {$counts['failed']}");

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * T048: `created=false` con distribución = ya existía (p. ej. la creó el
     * job entre la consulta y la evaluación); sin distribución = sin base.
     *
     * @param  array{distribution: mixed, created: bool}  $result
     */
    private static function outcome(array $result): string
    {
        return match (true) {
            $result['created'] => 'created',
            $result['distribution'] !== null => 'existing',
            default => 'not_ready',
        };
    }
}
