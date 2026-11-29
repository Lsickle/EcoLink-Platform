<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T015; contracts §10; FR-011, FR-012; RN-128, RN-TRT-039)
 * reescrito por la spec 028 (T011; contracts §3; FR-010, FR-012; research
 * R4): lo tratado de cada residuo del certificado, por lote recibido.
 *
 *   - Borrador: vista previa de la asignación cronológica contra lo
 *     disponible hoy ({@see CertificateLotAvailability::plan()}): por lote
 *     `{lot_uuid, kind, name, needed_kg, available_kg, missing_kg}`, `ready`,
 *     y las fechas, métodos y tratamientos que tomaría.
 *   - Emitido (o revocado): lo comprometido al emitir
 *     (`certificate_lot_commitments`); las fechas y el método son los del
 *     ítem (congelados). `legacy_kg`: lo respaldado con origen heredado
 *     (emitido antes de Tratamientos, Clarification 19).
 *
 * `balance_kg` (lo que falta) e `is_treated` (= `ready`) se conservan por el
 * contrato de la spec 025.
 */
final class CertificateTreatmentSummary
{
    /** Separador de los métodos unidos en `certificate_items.disposal_method`. */
    public const METHOD_SEPARATOR = ' · ';

    /**
     * @return array<int, array{lots: list<array<string, mixed>>, ready: bool, treated_from: ?string, treated_until: ?string, methods: list<string>, executions: list<array{uuid: string, code: string}>, balance_kg: string, is_treated: bool}>
     */
    public static function forCertificate(Certificate $certificate): array
    {
        return $certificate->isDraft() ? self::forDraft($certificate) : self::forIssued($certificate);
    }

    /** FR-012: métodos unidos para el certificado (500 caracteres como máximo). */
    public static function joinedMethods(array $methods): ?string
    {
        $joined = implode(self::METHOD_SEPARATOR, $methods);

        return $joined === '' ? null : mb_substr($joined, 0, 500);
    }

    /** @return array<int, array<string, mixed>> */
    private static function forDraft(Certificate $certificate): array
    {
        $plan = CertificateLotAvailability::plan([$certificate->id])[$certificate->id];

        return array_map(fn (array $item) => [
            'lots' => $item['lots'],
            'ready' => $item['ready'],
            'treated_from' => $item['treated_from'],
            'treated_until' => $item['treated_until'],
            'methods' => $item['methods'],
            'executions' => $item['executions'],
            'balance_kg' => $item['missing_kg'],
            'is_treated' => $item['ready'],
        ], $plan['items']);
    }

    /** @return array<int, array<string, mixed>> */
    private static function forIssued(Certificate $certificate): array
    {
        $items = $certificate->items()->get(['id', 'treated_from', 'treated_until', 'disposal_method'])->keyBy('id');
        $commitments = DB::table('certificate_lot_commitments as k')
            ->join('received_lots as l', 'l.id', '=', 'k.received_lot_id')
            ->join('reception_group_handlings as h', 'h.id', '=', 'l.reception_group_handling_id')
            ->leftJoin('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->leftJoin('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->leftJoin('wastes as w', 'w.id', '=', 'tsi.waste_id')
            ->leftJoin('waste_treatment_executions as e', 'e.id', '=', 'k.waste_treatment_execution_id')
            ->where('k.certificate_id', $certificate->id)
            ->orderBy('k.id')
            ->get(['k.certificate_item_id', 'k.quantity_kg', 'k.is_legacy', 'l.uuid', 'l.kind', 'h.grouped_name', 'w.name as waste_name', 'e.id as execution_id', 'e.uuid as execution_uuid', 'e.code as execution_code']);

        $summary = [];

        foreach ($items as $itemId => $item) {
            $own = $commitments->where('certificate_item_id', $itemId);
            $lots = [];

            foreach ($own->groupBy('uuid') as $uuid => $rows) {
                $first = $rows->first();
                $kg = $rows->reduce(fn (string $carry, object $row) => bcadd($carry, (string) $row->quantity_kg, 3), '0.000');
                $legacy = $rows->filter(fn (object $row) => (bool) $row->is_legacy)->reduce(fn (string $carry, object $row) => bcadd($carry, (string) $row->quantity_kg, 3), '0.000');
                $lots[] = [
                    'lot_uuid' => (string) $uuid, 'kind' => $first->kind,
                    'name' => $first->kind === 'GROUPED' ? $first->grouped_name : $first->waste_name,
                    'needed_kg' => $kg, 'available_kg' => null, 'missing_kg' => '0.000',
                    // Clarification 19: kilos de un certificado emitido antes de Tratamientos.
                    'legacy_kg' => $legacy,
                ];
            }

            $methods = trim((string) $item->disposal_method) === '' ? [] : explode(self::METHOD_SEPARATOR, (string) $item->disposal_method);

            $summary[(int) $itemId] = [
                'lots' => $lots,
                'ready' => true,
                'treated_from' => $item->treated_from?->toDateString(),
                'treated_until' => $item->treated_until?->toDateString(),
                'methods' => $methods,
                'executions' => $own->whereNotNull('execution_id')->unique('execution_id')
                    ->map(fn (object $row) => ['uuid' => (string) $row->execution_uuid, 'code' => (string) $row->execution_code])->values()->all(),
                'balance_kg' => '0.000',
                'is_treated' => true,
            ];
        }

        return $summary;
    }
}
