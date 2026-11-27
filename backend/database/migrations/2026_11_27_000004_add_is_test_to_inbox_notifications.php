<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 023 (data-model §5, research R7, FR-007): marca la notificación de
 * prueba que el administrador crea en su propia bandeja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_notifications', function (Blueprint $table) {
            $table->boolean('is_test')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('inbox_notifications', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });
    }
};
