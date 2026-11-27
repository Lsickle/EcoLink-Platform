<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T015; contracts §10; FR-011, FR-012; research R4; RN-128,
 * RN-TRT-039): lo tratado de cada residuo del certificado, a partir de las
 * líneas de distribución que suma (`certificate_item_sources`).
 *
 *   - `treated_from` = la primera fecha de inicio y `treated_until` = la
 *     última fecha de fin de los tratamientos FINALIZADOS de esas líneas;
 *   - `methods` = los métodos aplicados distintos, en orden de finalización;
 *   - `executions` = esos tratamientos (`uuid`, `code`);
 *   - `balance_kg` = Σ saldo de las líneas; el residuo está tratado
 *     (`is_treated`) con saldo 0 (lo tratado más lo cerrado iguala lo
 *     distribuido, Clarification 6).
 *
 * Dos consultas para todo el certificado (fuentes con saldo y tratamientos).
 */
final class CertificateTreatmentSummary
{
    /** Separador de los métodos unidos en `certificate_items.disposal_method`. */
    public const METHOD_SEPARATOR = ' · ';

    /**
     * @return array<int, array{treated_from: ?string, treated_until: ?string, methods: list<string>, executions: list<array{uuid: string, code: string}>, balance_kg: string, is_treated: bool}>
     */
    public static function forCertificate(Certificate $certificate): array
    {
        $sources = DB::table('certificate_item_sources as s')
            ->join('certificate_items as i', 'i.id', '=', 's.certificate_item_id')
            ->where('i.certificate_id', $certificate->id)
            ->get(['s.certificate_item_id', 's.weight_distribution_line_id']);

        $lineIds = $sources->pluck('weight_distribution_line_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $balances = TreatmentBalance::forLines($lineIds);

        $executions = $lineIds === [] ? collect() : DB::table('waste_treatment_execution_inputs as wi')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'wi.waste_treatment_execution_id')
            ->whereIn('wi.weight_distribution_line_id', $lineIds)
            ->whereNotNull('e.finalized_at')
            ->orderBy('e.finalized_at')->orderBy('e.id')
            ->get(['wi.weight_distribution_line_id', 'e.id', 'e.uuid', 'e.code', 'e.started_on', 'e.finished_on', 'e.method_applied'])
            ->groupBy('weight_distribution_line_id');

        $summary = [];

        foreach ($certificate->items()->pluck('id') as $itemId) {
            $summary[(int) $itemId] = ['from' => [], 'until' => [], 'methods' => [], 'executions' => [], 'balance_kg' => '0.000'];
        }

        foreach ($sources as $source) {
            $itemId = (int) $source->certificate_item_id;
            $lineId = (int) $source->weight_distribution_line_id;
            $summary[$itemId]['balance_kg'] = bcadd($summary[$itemId]['balance_kg'], $balances[$lineId]['balance_kg'] ?? '0.000', 3);

            foreach ($executions->get($lineId, collect()) as $execution) {
                $summary[$itemId]['from'][] = (string) $execution->started_on;
                $summary[$itemId]['until'][] = (string) $execution->finished_on;
                $method = trim((string) $execution->method_applied);

                if ($method !== '' && ! in_array($method, $summary[$itemId]['methods'], true)) {
                    $summary[$itemId]['methods'][] = $method;
                }

                $summary[$itemId]['executions'][(int) $execution->id] = ['uuid' => (string) $execution->uuid, 'code' => (string) $execution->code];
            }
        }

        return array_map(fn (array $item) => [
            'treated_from' => $item['from'] === [] ? null : min($item['from']),
            'treated_until' => $item['until'] === [] ? null : max($item['until']),
            'methods' => $item['methods'],
            'executions' => array_values($item['executions']),
            'balance_kg' => $item['balance_kg'],
            'is_treated' => bccomp($item['balance_kg'], '0', 3) !== 1,
        ], $summary);
    }

    /** FR-012: métodos unidos para el certificado (500 caracteres como máximo). */
    public static function joinedMethods(array $methods): ?string
    {
        $joined = implode(self::METHOD_SEPARATOR, $methods);

        return $joined === '' ? null : mb_substr($joined, 0, 500);
    }
}
