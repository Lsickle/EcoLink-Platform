<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 026 (T003; data-model §2, research R1–R3, FR-002, FR-003):
 * áreas de un piso, en metros enteros.
 *
 *   - RECT: esquina superior izquierda (`x`, `y`), `length` = largo (eje X),
 *     `width` = ancho (eje Y) y `layout` = árbol de cortes (jsonb objeto).
 *   - ELLIPSE: centro (`x`, `y`) y radios; la elipse no sale del piso
 *     (`x >= radius_x`, `y >= radius_y`), como en el prototipo.
 *   - POLYGON: origen (`x`, `y`) y `points` (arreglo de [x, y] relativos).
 *
 * Que el árbol y el polígono sean coherentes lo valida `StorageGeometry`
 * (el servidor es la fuente de verdad); aquí solo la forma de las columnas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_areas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('storage_floor_id')->constrained('storage_floors')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('shape', 10);
            $table->integer('x');
            $table->integer('y');
            $table->integer('width')->nullable();
            $table->integer('length')->nullable();
            $table->integer('radius_x')->nullable();
            $table->integer('radius_y')->nullable();
            $table->jsonb('points')->nullable();
            $table->jsonb('layout')->nullable();
            $table->integer('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->timestampTz('deleted_at')->nullable();

            $table->index('storage_floor_id');
        });

        DB::statement("ALTER TABLE storage_areas ADD CONSTRAINT storage_areas_shape_check CHECK (shape IN ('RECT','POLYGON','ELLIPSE'))");
        DB::statement('ALTER TABLE storage_areas ADD CONSTRAINT storage_areas_name_check CHECK (char_length(btrim(name)) > 0)');
        DB::statement('ALTER TABLE storage_areas ADD CONSTRAINT storage_areas_position_check CHECK (x >= 0 AND y >= 0)');
        DB::statement('ALTER TABLE storage_areas ADD CONSTRAINT storage_areas_version_check CHECK (version >= 1)');
        DB::statement("ALTER TABLE storage_areas ADD CONSTRAINT storage_areas_rect_check CHECK (shape <> 'RECT' OR (
            width IS NOT NULL AND width >= 1 AND length IS NOT NULL AND length >= 1
            AND layout IS NOT NULL AND jsonb_typeof(layout) = 'object'
            AND radius_x IS NULL AND radius_y IS NULL AND points IS NULL))");
        DB::statement("ALTER TABLE storage_areas ADD CONSTRAINT storage_areas_ellipse_check CHECK (shape <> 'ELLIPSE' OR (
            radius_x IS NOT NULL AND radius_x >= 1 AND radius_y IS NOT NULL AND radius_y >= 1
            AND x >= radius_x AND y >= radius_y
            AND width IS NULL AND length IS NULL AND points IS NULL AND layout IS NULL))");
        DB::statement("ALTER TABLE storage_areas ADD CONSTRAINT storage_areas_polygon_check CHECK (shape <> 'POLYGON' OR (
            points IS NOT NULL AND jsonb_typeof(points) = 'array'
            AND width IS NULL AND length IS NULL AND radius_x IS NULL AND radius_y IS NULL AND layout IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_areas');
    }
};
