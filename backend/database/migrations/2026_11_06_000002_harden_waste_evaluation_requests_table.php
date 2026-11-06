<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 006, T029b (revisión de seguridad). Migración nueva en vez de editar
// `2026_11_06_000001`: esa ya está aplicada en la base local y así no hace
// falta revertirla.
//
// M1 (decisión del usuario, 2026-11-05): la solicitud DIRECTA del Generador y
// la REENVIADA por un Subgestor al mismo Gestor son canales distintos. El
// UNIQUE parcial se parte en dos:
//   - raíces: una sola activa por (residuo, destinatario);
//   - hijas: una sola activa por (solicitud padre, destinatario). Se usa el
//     padre y no el residuo para que dos Subgestores distintos puedan
//     reenviar el mismo residuo al mismo Gestor.
//
// B6: `waste_id` y `parent_request_id` pasan a RESTRICT (una solicitud no
// desaparece en cascada: es trazabilidad), y CHECK sobre `status` y
// `recipient_role`.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS waste_evaluation_requests_active_recipient_unique');
        DB::statement(
            "CREATE UNIQUE INDEX waste_evaluation_requests_active_root_unique ON waste_evaluation_requests (waste_id, recipient_organization_id) WHERE parent_request_id IS NULL AND status IN ('PENDING', 'FORWARDED')"
        );
        DB::statement(
            "CREATE UNIQUE INDEX waste_evaluation_requests_active_child_unique ON waste_evaluation_requests (parent_request_id, recipient_organization_id) WHERE parent_request_id IS NOT NULL AND status IN ('PENDING', 'FORWARDED')"
        );

        Schema::table('waste_evaluation_requests', function (Blueprint $table) {
            $table->dropForeign(['waste_id']);
            $table->dropForeign(['parent_request_id']);
            $table->foreign('waste_id')->references('id')->on('wastes')->restrictOnDelete();
            $table->foreign('parent_request_id')->references('id')->on('waste_evaluation_requests')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE waste_evaluation_requests ADD CONSTRAINT waste_evaluation_requests_status_check CHECK (status IN ('PENDING', 'FORWARDED', 'ASSIGNED', 'DECLINED'))");
        DB::statement("ALTER TABLE waste_evaluation_requests ADD CONSTRAINT waste_evaluation_requests_recipient_role_check CHECK (recipient_role IN ('GESTOR', 'SUBGESTOR'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE waste_evaluation_requests DROP CONSTRAINT IF EXISTS waste_evaluation_requests_status_check');
        DB::statement('ALTER TABLE waste_evaluation_requests DROP CONSTRAINT IF EXISTS waste_evaluation_requests_recipient_role_check');

        Schema::table('waste_evaluation_requests', function (Blueprint $table) {
            $table->dropForeign(['waste_id']);
            $table->dropForeign(['parent_request_id']);
            $table->foreign('waste_id')->references('id')->on('wastes')->cascadeOnDelete();
            $table->foreign('parent_request_id')->references('id')->on('waste_evaluation_requests')->cascadeOnDelete();
        });

        DB::statement('DROP INDEX IF EXISTS waste_evaluation_requests_active_child_unique');
        DB::statement('DROP INDEX IF EXISTS waste_evaluation_requests_active_root_unique');
        DB::statement(
            "CREATE UNIQUE INDEX waste_evaluation_requests_active_recipient_unique ON waste_evaluation_requests (waste_id, recipient_organization_id) WHERE status IN ('PENDING', 'FORWARDED')"
        );
    }
};
