<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 026 (T003; data-model §1, research R1, FR-001, D-TRT 2026-07-10):
 * pisos de almacenamiento de una sede. `version` es la concurrencia optimista
 * del piso (FR-010). El nombre es único por sede entre los no borrados, sin
 * distinguir mayúsculas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_floors', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name', 100);
            $table->integer('sort_order')->default(0);
            $table->integer('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->timestampTz('deleted_at')->nullable();

            $table->index(['branch_id', 'sort_order']);
        });

        DB::statement('ALTER TABLE storage_floors ADD CONSTRAINT storage_floors_name_check CHECK (char_length(btrim(name)) > 0)');
        DB::statement('ALTER TABLE storage_floors ADD CONSTRAINT storage_floors_version_check CHECK (version >= 1)');
        DB::statement('CREATE UNIQUE INDEX storage_floors_branch_name_unique ON storage_floors (branch_id, lower(name)) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_floors');
    }
};
