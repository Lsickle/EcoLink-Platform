<?php

namespace Tests\Support;

use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

/**
 * Spec 027: escenario del inventario sobre `GroupedLotScenario` (spec 028).
 * En la planta `plant` del gestor B:
 *
 *   - `lot`: el agrupado de incineración (tope 1.500 kg, conciliación
 *     pendiente) o, con `$mode` PER_WASTE, el primero de sus tres lotes (A, B
 *     y C, mismo tope de grupo); `perWaste`: los lotes Por residuo del caso
 *     `direct` de la 021 (`w1Partial` 60 kg, `w2` 30 kg, `w1Remainder` 40 kg);
 *   - `floor` (Piso 1) con dos áreas de un espacio cada una: `spaceA` y
 *     `spaceB` (1.000 kg, umbrales 70/90); `floor2` (Piso 2) con `spaceL`
 *     (500 litros).
 */
final class StorageInventoryScenario
{
    public GroupedLotScenario $g;

    public CertificateScenario $c;

    public ReceivedLot $lot;

    /** @var array<string, ReceivedLot> */
    public array $perWaste;

    public StorageFloor $floor;

    public StorageFloor $floor2;

    public BranchLocation $spaceA;

    public BranchLocation $spaceB;

    public BranchLocation $spaceL;

    private function __construct() {}

    public static function make(TestCase $test, string $mode = ReceptionGroupHandling::MODE_GROUPED): self
    {
        $s = new self;
        $s->g = GroupedLotScenario::make($test, mode: $mode);
        $s->c = $s->g->c;
        $s->lot = $s->g->lot;
        $s->perWaste = $s->g->t->lots;

        $s->floor = StorageFloor::factory()->create(['branch_id' => $s->c->plant->id, 'name' => 'Piso 1', 'sort_order' => 1]);
        $s->floor2 = StorageFloor::factory()->create(['branch_id' => $s->c->plant->id, 'name' => 'Piso 2', 'sort_order' => 2]);
        $s->spaceA = self::space($s->floor, 'Bodega A', 'A1', '1000.000', BranchLocation::UNIT_KG);
        $s->spaceB = self::space($s->floor, 'Bodega B', 'B1', '1000.000', BranchLocation::UNIT_KG);
        $s->spaceL = self::space($s->floor2, 'Tanques', 'L1', '500.000', BranchLocation::UNIT_LITERS);

        return $s;
    }

    /** Un área RECT de un solo espacio con la capacidad y la unidad dadas. */
    public static function space(StorageFloor $floor, string $areaName, string $spaceName, string $capacity, string $unit): BranchLocation
    {
        $area = StorageArea::factory()->create(['storage_floor_id' => $floor->id, 'name' => $areaName]);
        $space = BranchLocation::factory()->storageSpace($area)->create();
        $space->forceFill(['name' => $spaceName, 'max_capacity' => $capacity, 'capacity_unit' => $unit])->save();

        return $space->fresh();
    }

    /**
     * Movimiento escrito directo en el libro (sin pasar por el servicio), para
     * probar cálculos sobre el libro.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function movement(ReceivedLot $lot, string $type, string $kg, array $attributes = []): void
    {
        StorageMovement::factory()->forLot($lot)->create(['type' => $type, 'quantity_kg' => $kg, ...$attributes]);
    }

    /** Estancia escrita directo (sin el servicio): stock para tests de lectura y de la 026. */
    public function stock(ReceivedLot $lot, BranchLocation $space, string $kg, ?string $liters = null): StoragePlacement
    {
        return StoragePlacement::factory()->in($lot, $space)->create(['quantity_kg' => $kg, 'quantity_l' => $liters]);
    }

    /** Código de la Solicitud de Cargue de un lote Por residuo. */
    public static function requestCodeOf(ReceivedLot $lot): string
    {
        return (string) DB::table('unload_reception_group_items as gi')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->join('waste_service_requests as wsr', 'wsr.id', '=', 'wsri.service_request_id')
            ->where('gi.id', $lot->unload_reception_group_item_id)
            ->value('wsr.request_code');
    }

    /** POST de ubicar por API. */
    public function place($test, $actor, ReceivedLot $lot, BranchLocation $space, string $kg, ?string $liters = null)
    {
        return $test->actingAs($actor)->postJson('/api/admin/storage-placements', array_filter([
            'lot_uuid' => $lot->uuid, 'space_id' => $space->id, 'quantity_kg' => $kg, 'quantity_l' => $liters,
        ], fn ($value) => $value !== null));
    }
}
