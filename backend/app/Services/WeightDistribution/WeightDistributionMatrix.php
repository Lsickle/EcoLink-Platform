<?php

namespace App\Services\WeightDistribution;

use App\Models\UnloadReception;
use App\Models\WeightDistribution;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Spec 020 (research R5 y R6, Clarification 14, contracts §2): la matriz de
 * una distribución.
 *
 *   - Filas: (generador, sede), por nombre de organización y de sede.
 *   - Columnas: (grupo, residuo), por tratamiento, gestor y nombre de residuo.
 *   - Celdas `{group_id}:{waste_id}:{branch_id}` (`group_id` =
 *     `weight_distribution_groups.id`): habilitadas si existe al menos una
 *     línea con esa combinación; varias líneas del mismo residuo y sede en el
 *     grupo forman una sola celda (Clarification 14).
 *   - Por grupo: base, suma (de las celdas llenas) y diferencia (suma - base).
 *   - Huella de estructura (R6): SHA-256 de las llaves de celda ordenadas y
 *     las bases; no depende de las cantidades.
 *
 * Consultas acotadas: una para los grupos y una para las líneas, con sus
 * nombres por JOIN (sin N+1). Todas las cantidades en kg con 3 decimales
 * (bcmath).
 */
final class WeightDistributionMatrix
{
    /** @var list<array{id: int, treatment: array{id: int, name: string}, gestor: array{id: int, name: string}, base_kg: string, base_source: string, conciliation_id: ?int, conciliation_uuid: ?string}> */
    private array $groupRows;

    /** @var list<array{id: int, group_id: int, unload_reception_group_item_id: int, generator_id: int, generator_name: string, branch_id: int, branch_name: string, waste_id: int, waste_name: string, loaded_kg: ?string, suggested_kg: string, quantity_kg: ?string}> */
    private array $lineRows;

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $linesByCell = null;

    /**
     * @param  list<array<string, mixed>>  $groupRows
     * @param  list<array<string, mixed>>  $lineRows
     */
    private function __construct(array $groupRows, array $lineRows)
    {
        $this->groupRows = $groupRows;
        $this->lineRows = $lineRows;
    }

    /**
     * Research R6 (data-model, "Derivación de las líneas"): las líneas de los
     * grupos de una recepción con su generador, sede y residuo, por la cadena
     * group_item -> transport_schedule_items -> waste_service_request_items
     * -> waste_service_requests. Una consulta.
     *
     * @return Collection<int, array{unload_reception_group_item_id: int, unload_reception_group_id: int, generator_organization_id: int, generator_branch_id: int, waste_id: int, loaded_weight_kg: ?string}>
     */
    public static function deriveLines(UnloadReception $reception): Collection
    {
        return DB::table('unload_reception_group_items as gi')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->join('waste_service_requests as wsr', 'wsr.id', '=', 'wsri.service_request_id')
            ->where('g.unload_reception_id', $reception->id)
            ->orderBy('gi.unload_reception_group_id')
            ->orderBy('gi.id')
            ->get([
                'gi.id as unload_reception_group_item_id', 'gi.unload_reception_group_id', 'gi.loaded_weight_kg',
                'wsr.organization_id as generator_organization_id', 'wsr.branch_id as generator_branch_id', 'tsi.waste_id',
            ])
            ->map(fn (object $row) => [
                'unload_reception_group_item_id' => (int) $row->unload_reception_group_item_id,
                'unload_reception_group_id' => (int) $row->unload_reception_group_id,
                'generator_organization_id' => (int) $row->generator_organization_id,
                'generator_branch_id' => (int) $row->generator_branch_id,
                'waste_id' => (int) $row->waste_id,
                'loaded_weight_kg' => self::kgOrNull($row->loaded_weight_kg),
            ]);
    }

    public static function for(WeightDistribution $distribution): self
    {
        $groups = DB::table('weight_distribution_groups as wdg')
            ->join('unload_reception_groups as g', 'g.id', '=', 'wdg.unload_reception_group_id')
            ->join('treatments as t', 't.id', '=', 'g.treatment_id')
            ->join('organizations as o', 'o.id', '=', 'g.gestor_organization_id')
            ->leftJoin('conciliations as c', 'c.id', '=', 'wdg.conciliation_id')
            ->where('wdg.weight_distribution_id', $distribution->id)
            ->orderBy('t.name')->orderBy('o.legal_name')->orderBy('wdg.id')
            ->get([
                'wdg.id', 'wdg.base_kg', 'wdg.base_source', 'wdg.conciliation_id', 'c.uuid as conciliation_uuid',
                't.id as treatment_id', 't.name as treatment_name', 'o.id as gestor_id', 'o.legal_name as gestor_name',
            ])
            ->map(fn (object $row) => [
                'id' => (int) $row->id,
                'treatment' => ['id' => (int) $row->treatment_id, 'name' => $row->treatment_name],
                'gestor' => ['id' => (int) $row->gestor_id, 'name' => $row->gestor_name],
                'base_kg' => self::kg($row->base_kg),
                'base_source' => $row->base_source,
                'conciliation_id' => $row->conciliation_id === null ? null : (int) $row->conciliation_id,
                'conciliation_uuid' => $row->conciliation_uuid,
            ])
            ->all();

        $lines = DB::table('weight_distribution_lines as l')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('organizations as o', 'o.id', '=', 'l.generator_organization_id')
            ->join('branches as b', 'b.id', '=', 'l.generator_branch_id')
            ->join('wastes as w', 'w.id', '=', 'l.waste_id')
            ->where('l.weight_distribution_id', $distribution->id)
            ->orderBy('l.id')
            ->get([
                'l.id', 'l.weight_distribution_group_id', 'l.unload_reception_group_item_id', 'l.suggested_kg', 'l.quantity_kg',
                'gi.loaded_weight_kg', 'o.id as generator_id', 'o.legal_name as generator_name', 'b.id as branch_id',
                'b.name as branch_name', 'w.id as waste_id', 'w.name as waste_name',
            ])
            ->map(fn (object $row) => [
                'id' => (int) $row->id,
                'group_id' => (int) $row->weight_distribution_group_id,
                'unload_reception_group_item_id' => (int) $row->unload_reception_group_item_id,
                'generator_id' => (int) $row->generator_id,
                'generator_name' => $row->generator_name,
                'branch_id' => (int) $row->branch_id,
                'branch_name' => $row->branch_name,
                'waste_id' => (int) $row->waste_id,
                'waste_name' => $row->waste_name,
                'loaded_kg' => self::kgOrNull($row->loaded_weight_kg),
                'suggested_kg' => self::kg($row->suggested_kg),
                'quantity_kg' => self::kgOrNull($row->quantity_kg),
            ])
            ->all();

        return new self($groups, $lines);
    }

    /**
     * FR-007: grupos en el orden de las columnas, con base, suma y diferencia.
     *
     * @return list<array{id: int, treatment: array{id: int, name: string}, gestor: array{id: int, name: string}, base_kg: string, base_source: string, conciliation_id: ?int, conciliation_uuid: ?string, sum_kg: string, difference_kg: string}>
     */
    public function groups(): array
    {
        $sums = [];

        foreach ($this->lineRows as $line) {
            $sums[$line['group_id']] = bcadd($sums[$line['group_id']] ?? '0', $line['quantity_kg'] ?? '0', 3);
        }

        return array_map(function (array $group) use ($sums) {
            $sum = $sums[$group['id']] ?? '0.000';

            return [...$group, 'sum_kg' => $sum, 'difference_kg' => bcsub($sum, $group['base_kg'], 3)];
        }, $this->groupRows);
    }

    /** @return list<array{key: string, group_id: int, waste: array{id: int, name: string}}> */
    public function columns(): array
    {
        $groupOrder = array_flip(array_column($this->groupRows, 'id'));
        $columns = [];

        foreach ($this->lineRows as $line) {
            $key = "{$line['group_id']}:{$line['waste_id']}";
            $columns[$key] ??= ['key' => $key, 'group_id' => $line['group_id'], 'waste' => ['id' => $line['waste_id'], 'name' => $line['waste_name']]];
        }

        usort($columns, fn (array $a, array $b) => ($groupOrder[$a['group_id']] ?? PHP_INT_MAX) <=> ($groupOrder[$b['group_id']] ?? PHP_INT_MAX)
            ?: strcmp((string) $a['waste']['name'], (string) $b['waste']['name'])
            ?: $a['waste']['id'] <=> $b['waste']['id']);

        return $columns;
    }

    /** @return list<array{key: string, generator: array{id: int, name: string}, branch: array{id: int, name: string}}> */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->lineRows as $line) {
            $key = "{$line['generator_id']}:{$line['branch_id']}";
            $rows[$key] ??= [
                'key' => $key,
                'generator' => ['id' => $line['generator_id'], 'name' => $line['generator_name']],
                'branch' => ['id' => $line['branch_id'], 'name' => $line['branch_name']],
            ];
        }

        usort($rows, fn (array $a, array $b) => strcmp((string) $a['generator']['name'], (string) $b['generator']['name'])
            ?: $a['generator']['id'] <=> $b['generator']['id']
            ?: strcmp((string) $a['branch']['name'], (string) $b['branch']['name'])
            ?: $a['branch']['id'] <=> $b['branch']['id']);

        return $rows;
    }

    /**
     * Celdas habilitadas. `quantity_kg` es NULL si alguna de sus líneas está
     * vacía (borrador, FR-008); `loaded_kg`, NULL si ninguna tiene peso.
     *
     * @return array<string, array{quantity_kg: ?string, suggested_kg: string, loaded_kg: ?string, line_count: int}>
     */
    public function cells(): array
    {
        $cells = [];

        foreach ($this->linesByCell() as $key => $lines) {
            $quantity = '0.000';
            $suggested = '0.000';
            $loaded = null;

            foreach ($lines as $line) {
                $quantity = $quantity === null || $line['quantity_kg'] === null ? null : bcadd($quantity, $line['quantity_kg'], 3);
                $suggested = bcadd($suggested, $line['suggested_kg'], 3);
                $loaded = $line['loaded_kg'] === null ? $loaded : bcadd($loaded ?? '0', $line['loaded_kg'], 3);
            }

            $cells[$key] = ['quantity_kg' => $quantity, 'suggested_kg' => $suggested, 'loaded_kg' => $loaded, 'line_count' => count($lines)];
        }

        return $cells;
    }

    /**
     * Líneas de cada celda, en orden de id.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function linesByCell(): array
    {
        if ($this->linesByCell === null) {
            $this->linesByCell = [];

            foreach ($this->lineRows as $line) {
                $this->linesByCell[self::cellKey($line['group_id'], $line['waste_id'], $line['branch_id'])][] = $line;
            }
        }

        return $this->linesByCell;
    }

    /** Research R6: huella de esta estructura (llaves de celda y bases). */
    public function structureHash(): string
    {
        return self::hashFor(array_keys($this->linesByCell()), array_column($this->groupRows, 'base_kg', 'id'));
    }

    /**
     * Research R6: SHA-256 de las llaves de celda ordenadas y las bases por
     * grupo. No depende del orden de entrada ni de las cantidades.
     *
     * @param  list<string>  $cellKeys
     * @param  array<int, string>  $basesByGroupId
     */
    public static function hashFor(array $cellKeys, array $basesByGroupId): string
    {
        sort($cellKeys, SORT_STRING);
        ksort($basesByGroupId);

        return hash('sha256', json_encode([
            'cells' => array_values($cellKeys),
            'bases' => array_map(fn (string $base) => bcadd($base, '0', 3), $basesByGroupId),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Clarification 14, R5: reparte la cantidad de una celda entre sus líneas
     * en proporción a lo cargado (o en partes iguales si ninguna tiene peso),
     * al gramo, con `LargestRemainder`.
     *
     * @return array<int, string> id de línea => kg
     */
    public function splitCellAcrossLines(string $cellKey, string $quantityKg): array
    {
        $lines = $this->linesByCell()[$cellKey] ?? throw new InvalidArgumentException("La celda {$cellKey} no existe en esta distribución.");

        return LargestRemainder::split($quantityKg, array_column($lines, 'loaded_kg', 'id'));
    }

    public static function cellKey(int $groupId, int $wasteId, int $branchId): string
    {
        return "{$groupId}:{$wasteId}:{$branchId}";
    }

    private static function kg(string|int|float $value): string
    {
        return bcadd((string) $value, '0', 3);
    }

    private static function kgOrNull(string|int|float|null $value): ?string
    {
        return $value === null ? null : self::kg($value);
    }
}
