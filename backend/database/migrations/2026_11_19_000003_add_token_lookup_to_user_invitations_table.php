<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 001 (data-model, research R5 y R10.5, FR-016, T003): huella HMAC del
 * token de invitación para localizarla con una sola fila, sin comparar con
 * bcrypt contra todas las pendientes. NULL en las invitaciones emitidas antes
 * del cambio (FR-017): se retira el fallback y pasa a NOT NULL 7 días después
 * del despliegue (T040).
 *
 * Gap de esquema declarado (research R9): `user_invitations` no está en
 * `esquema-bd`; se agrega en T039.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_invitations', function (Blueprint $table) {
            $table->char('token_lookup', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('user_invitations', function (Blueprint $table) {
            $table->dropUnique(['token_lookup']);
            $table->dropColumn('token_lookup');
        });
    }
};
