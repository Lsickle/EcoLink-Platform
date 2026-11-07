<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Spec 010 (code-review 2, FR-020): concurrencia optimista con
// `expected_updated_at`. `updated_at` se creó como `timestamptz(0)` (la
// precisión por defecto de Laravel): dos cambios en el mismo segundo tenían el
// mismo valor y el 409 no los distinguía. Pasa a microsegundos; el modelo
// `PlantReceptionSchedule` los guarda (`$dateFormat`) y `present()` los
// expone en ISO (`…T10:00:00.123456Z`). Los valores existentes no cambian.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE plant_reception_schedules ALTER COLUMN updated_at TYPE timestamp(6) with time zone');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE plant_reception_schedules ALTER COLUMN updated_at TYPE timestamp(0) with time zone');
    }
};
