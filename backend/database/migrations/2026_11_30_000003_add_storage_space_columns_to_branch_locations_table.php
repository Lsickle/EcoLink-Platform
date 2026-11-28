<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 026 (T003; data-model §3, research R1, FR-004, D-TRT 2026-07-10):
 * un espacio de almacenamiento es una fila de `branch_locations` con
 * `location_type = STORAGE` (canon: "reutiliza esta tabla"). Las filas
 * existentes son muelles y quedan `DOCK` por el DEFAULT; un muelle no lleva
 * datos de espacio.
 *
 * La huella (`coordinate_x/y`, `canvas_width/height`) es la celda de una RECT,
 * en metros y relativa a la esquina del área; NULL en elipses y polígonos.
 */
return new class extends Migration
{
    private const STORAGE_COLUMNS = [
        'storage_area_id', 'height_m', 'max_capacity', 'capacity_unit', 'warn_pct', 'crit_pct',
        'coordinate_x', 'coordinate_y', 'canvas_width', 'canvas_height',
    ];

    public function up(): void
    {
        Schema::table('branch_locations', function (Blueprint $table) {
            $table->string('location_type', 20)->default('DOCK');
            $table->foreignId('storage_area_id')->nullable()->constrained('storage_areas')->restrictOnDelete();
            $table->integer('height_m')->nullable();
            $table->decimal('max_capacity', 14, 3)->nullable();
            $table->string('capacity_unit', 2)->nullable();
            $table->smallInteger('warn_pct')->nullable();
            $table->smallInteger('crit_pct')->nullable();
            $table->integer('coordinate_x')->nullable();
            $table->integer('coordinate_y')->nullable();
            $table->integer('canvas_width')->nullable();
            $table->integer('canvas_height')->nullable();
        });

        DB::statement("ALTER TABLE branch_locations ADD CONSTRAINT branch_locations_location_type_check CHECK (location_type IN ('DOCK','STORAGE'))");
        DB::statement("ALTER TABLE branch_locations ADD CONSTRAINT branch_locations_capacity_unit_check CHECK (capacity_unit IS NULL OR capacity_unit IN ('KG','L'))");
        DB::statement("ALTER TABLE branch_locations ADD CONSTRAINT branch_locations_dock_check CHECK (location_type <> 'DOCK' OR (".
            implode(' AND ', array_map(fn (string $column) => "{$column} IS NULL", self::STORAGE_COLUMNS)).'))');
        DB::statement("ALTER TABLE branch_locations ADD CONSTRAINT branch_locations_storage_check CHECK (location_type <> 'STORAGE' OR (
            storage_area_id IS NOT NULL AND height_m IS NOT NULL AND height_m >= 1
            AND max_capacity IS NOT NULL AND max_capacity > 0 AND capacity_unit IS NOT NULL
            AND warn_pct IS NOT NULL AND crit_pct IS NOT NULL AND warn_pct >= 1 AND warn_pct < crit_pct AND crit_pct <= 100))");
        DB::statement('ALTER TABLE branch_locations ADD CONSTRAINT branch_locations_footprint_check CHECK (
            (coordinate_x IS NULL OR coordinate_x >= 0) AND (coordinate_y IS NULL OR coordinate_y >= 0)
            AND (canvas_width IS NULL OR canvas_width >= 1) AND (canvas_height IS NULL OR canvas_height >= 1))');
        DB::statement("CREATE INDEX branch_locations_storage_area_index ON branch_locations (storage_area_id) WHERE location_type = 'STORAGE'");
    }

    /**
     * Revisión de seguridad 026 (R7(d)) y /code-review 3: el rollback borra
     * los espacios, así que se niega si alguno tiene estancias en
     * `waste_storage_placements` (spec 027). Consulta la tabla directamente,
     * sin resolver `StorageSpaceUsage`: si la tabla no existe, no hay stock.
     * La spec 027 debe mantener esta guarda acorde a su modelo.
     */
    public function down(): void
    {
        if (Schema::hasTable('waste_storage_placements')) {
            $stocked = DB::table('waste_storage_placements')
                ->whereIn('branch_location_id', DB::table('branch_locations')->select('id')->where('location_type', 'STORAGE'))
                ->when(Schema::hasColumn('waste_storage_placements', 'placement_status'), fn ($query) => $query->where('placement_status', 'STORED'))
                ->when(Schema::hasColumn('waste_storage_placements', 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
                ->exists();

            if ($stocked) {
                throw new RuntimeException('No se puede revertir: hay espacios de almacenamiento con residuos almacenados.');
            }
        }

        DB::statement('DROP INDEX IF EXISTS branch_locations_storage_area_index');

        foreach (['footprint', 'storage', 'dock', 'capacity_unit', 'location_type'] as $check) {
            DB::statement("ALTER TABLE branch_locations DROP CONSTRAINT IF EXISTS branch_locations_{$check}_check");
        }

        // Los espacios no sobreviven al rollback: sin estas columnas serían muelles.
        DB::table('branch_locations')->where('location_type', 'STORAGE')->delete();

        Schema::table('branch_locations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('storage_area_id');
            $table->dropColumn(['location_type', 'height_m', 'max_capacity', 'capacity_unit', 'warn_pct', 'crit_pct', 'coordinate_x', 'coordinate_y', 'canvas_width', 'canvas_height']);
        });
    }
};
