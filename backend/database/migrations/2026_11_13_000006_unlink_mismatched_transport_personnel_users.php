<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 014 (US6, revisión de seguridad US6 M1, aclaración 29): una cuenta por
 * persona. Antes de T064 se podía ligar a una ficha la cuenta de OTRA persona
 * (solo era un aviso). Esta migración de datos desliga esos vínculos
 * heredados: `transport_personnel.user_id = NULL` donde la cuenta no tiene
 * persona o su persona no es la de la ficha (incluye fichas borradas).
 * Idempotente: una segunda corrida no encuentra filas que cambiar.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(self::UNLINK_SQL);
    }

    public function down(): void
    {
        // No se revierte: volver a ligar cuentas de otra persona reabriría M1.
    }

    public const UNLINK_SQL = <<<'SQL'
        UPDATE transport_personnel tp
        SET user_id = NULL, updated_at = now()
        FROM users u
        WHERE u.id = tp.user_id
          AND (u.person_id IS NULL OR u.person_id <> tp.person_id)
        SQL;
};
