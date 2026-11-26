<?php

namespace App\Console\Commands;

use App\Models\UnloadReception;
use App\Models\User;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 021 (T015; research R2, R14): prepara los borradores de certificado
 * que faltan, de los pares (solicitud, gestor) con alguna distribución
 * confirmada no anulada en una recepción PLATFORM y sin certificado vigente
 * (confirmadas antes del despliegue, o cuyo job `PrepareCertificates`
 * falló). Se corre al desplegar, después de los seeders.
 *
 *   - `--actor=<user id>` es obligatorio: queda en la auditoría
 *     `CERTIFICATE_DRAFT_CREATED`.
 *   - `CertificateReadiness::evaluate()` es idempotente: correrlo de nuevo no
 *     crea ni toca nada.
 *   - Un fallo en un par se reporta y no detiene el resto.
 */
class BackfillCertificates extends Command
{
    protected $signature = 'certificates:backfill {--actor= : id del usuario que queda como disparador}';

    protected $description = 'Prepara los borradores de certificado que faltan de las distribuciones confirmadas.';

    public function handle(CertificateReadiness $readiness): int
    {
        $actorId = (string) $this->option('actor');
        $actor = ctype_digit($actorId) ? User::query()->find((int) $actorId) : null;

        if ($actor === null) {
            $this->error('Indique con --actor el id de un usuario existente.');

            return self::FAILURE;
        }

        $counts = ['created' => 0, 'not_ready' => 0, 'failed' => 0];

        DB::table('weight_distribution_lines as l')
            ->join('weight_distributions as d', 'd.id', '=', 'l.weight_distribution_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at')
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->whereNotNull('g.gestor_organization_id')
            ->whereNotExists(fn ($current) => $current->select(DB::raw(1))
                ->from('certificates as c')
                ->whereColumn('c.service_request_id', 'wsri.service_request_id')
                ->whereColumn('c.gestor_organization_id', 'g.gestor_organization_id')
                ->where('c.is_current', true))
            ->distinct()
            ->orderBy('wsri.service_request_id')->orderBy('g.gestor_organization_id')
            ->get(['wsri.service_request_id', 'g.gestor_organization_id'])
            ->each(function (object $pair) use ($readiness, $actor, &$counts) {
                try {
                    $result = $readiness->evaluate((int) $pair->service_request_id, (int) $pair->gestor_organization_id, $actor);
                    $counts[$result['created'] ? 'created' : 'not_ready']++;
                } catch (Throwable $exception) {
                    report($exception);
                    $counts['failed']++;
                }
            });

        $this->info("Borradores creados: {$counts['created']}");
        $this->info("Pares todavía sin listar o en 0 kg: {$counts['not_ready']}");
        $this->info("Fallidos: {$counts['failed']}");

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
