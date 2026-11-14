<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 015 (T029, hallazgo T3 de la revisión de seguridad; patrón de las
 * migraciones de inmutabilidad `2026_11_12_000004`/`000006`). Aditiva:
 *
 *   - `unload_receptions`: con la recepción CLOSED la fila no cambia (pesos,
 *     conciliación, estado, firmas de quién y cuándo); solo se toca
 *     `updated_at`. Fuera de OPEN no se borra.
 *   - `unload_reception_groups`: con la recepción CLOSED se congelan los pesos
 *     (`loaded_weight_kg`, `declared_unload_kg`, `received_weight_kg`,
 *     `remaining_kg`), `discrepancy_*`, `tolerance_*` y
 *     `requires_conciliation` -- toda la fila menos `pending_unload` (que
 *     marca el auto-finalizar, aclaración 7) y `updated_at`. Fuera de OPEN
 *     no se borra (en OPEN se recalculan).
 *   - `unload_reception_group_items` (trazabilidad, FR-017): solo cambia o se
 *     borra con la recepción OPEN (el reparto estimado se escribe al declarar,
 *     antes de pasar a DECLARED).
 *
 * Un borrado en cascada desde una recepción OPEN (que el trigger de la
 * recepción ya permitió) no encuentra la fila padre y pasa.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION unload_receptions_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'OPEN' THEN
                        RAISE EXCEPTION 'unload_receptions: una recepción declarada no se borra (spec 015, T029)';
                    END IF;

                    RETURN OLD;
                END IF;

                IF OLD.status = 'CLOSED' AND (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
                    RAISE EXCEPTION 'unload_receptions: una recepción cerrada no cambia (spec 015, T029)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER unload_receptions_immutable
                BEFORE UPDATE OR DELETE ON unload_receptions
                FOR EACH ROW EXECUTE FUNCTION unload_receptions_immutable();

            CREATE OR REPLACE FUNCTION unload_reception_groups_immutable() RETURNS trigger AS $$
            DECLARE
                parent_status varchar;
            BEGIN
                SELECT status INTO parent_status FROM unload_receptions WHERE id = OLD.unload_reception_id;

                IF TG_OP = 'DELETE' THEN
                    IF parent_status IS NOT NULL AND parent_status <> 'OPEN' THEN
                        RAISE EXCEPTION 'unload_reception_groups: los grupos de una recepción declarada no se borran (spec 015, T029)';
                    END IF;

                    RETURN OLD;
                END IF;

                IF parent_status = 'CLOSED'
                    AND (to_jsonb(NEW) - 'pending_unload' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'pending_unload' - 'updated_at') THEN
                    RAISE EXCEPTION 'unload_reception_groups: los pesos de una recepción cerrada no cambian (spec 015, T029)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER unload_reception_groups_immutable
                BEFORE UPDATE OR DELETE ON unload_reception_groups
                FOR EACH ROW EXECUTE FUNCTION unload_reception_groups_immutable();

            CREATE OR REPLACE FUNCTION unload_reception_group_items_immutable() RETURNS trigger AS $$
            DECLARE
                parent_status varchar;
            BEGIN
                SELECT r.status INTO parent_status
                FROM unload_reception_groups g
                JOIN unload_receptions r ON r.id = g.unload_reception_id
                WHERE g.id = OLD.unload_reception_group_id;

                IF parent_status IS NOT NULL AND parent_status <> 'OPEN' THEN
                    RAISE EXCEPTION 'unload_reception_group_items: la trazabilidad de una recepción declarada no cambia (spec 015, T029)';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER unload_reception_group_items_immutable
                BEFORE UPDATE OR DELETE ON unload_reception_group_items
                FOR EACH ROW EXECUTE FUNCTION unload_reception_group_items_immutable();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS unload_reception_group_items_immutable ON unload_reception_group_items;
            DROP FUNCTION IF EXISTS unload_reception_group_items_immutable();
            DROP TRIGGER IF EXISTS unload_reception_groups_immutable ON unload_reception_groups;
            DROP FUNCTION IF EXISTS unload_reception_groups_immutable();
            DROP TRIGGER IF EXISTS unload_receptions_immutable ON unload_receptions;
            DROP FUNCTION IF EXISTS unload_receptions_immutable();
        SQL);
    }
};
