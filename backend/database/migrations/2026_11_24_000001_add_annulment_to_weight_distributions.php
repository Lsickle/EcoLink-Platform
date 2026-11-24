<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 020 (US5, T055; data-model §6, research R13, FR-004, FR-010, FR-025,
 * Clarification 21): anulación de una distribución confirmada.
 *
 *   - Columnas `annulled_at`, `annulled_by_user_id`, `annulment_reason`
 *     (1–2000) y `replaced_by_distribution_id` (la que se preparó después).
 *     Las tres primeras van todas o ninguna, solo sobre una confirmada.
 *   - FR-004: el UNIQUE de `unload_reception_id` pasa a parcial sobre las
 *     vigentes (`annulled_at IS NULL`); los de grupos y líneas pasan a ser
 *     por distribución, porque la nueva vuelve a usar los mismos grupos y
 *     líneas de la spec 015.
 *   - `weight_distributions_frozen` (FR-010): un borrador no puede quedar
 *     anulado, enlazado ni en estado ANNULLED (T058 A1, revisión de
 *     seguridad), aunque el mismo UPDATE fije `confirmed_at`; una confirmada
 *     solo admite (a)
 *     el UPDATE que la anula, una vez, cambiando únicamente el estado (a
 *     ANNULLED), `annulled_*`, `annulment_reason`, `version` y `updated_at`;
 *     y (b) después, fijar una sola vez `replaced_by_distribution_id` (una del
 *     mismo descargue). Las líneas y grupos siguen congelados
 *     (`weight_distribution_lines_frozen` mira `confirmed_at`, que la anulada
 *     conserva).
 *   - Rollback: restaura los UNIQUE y el trigger anteriores; falla si ya hay
 *     anuladas (dejaría dos distribuciones por descargue).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE weight_distributions
            ADD COLUMN annulled_at timestamptz NULL,
            ADD COLUMN annulled_by_user_id bigint NULL REFERENCES users(id) ON DELETE RESTRICT,
            ADD COLUMN annulment_reason text NULL,
            ADD COLUMN replaced_by_distribution_id bigint NULL REFERENCES weight_distributions(id) ON DELETE RESTRICT');

        DB::statement('ALTER TABLE weight_distributions ADD CONSTRAINT weight_distributions_annulment_check CHECK (
            (annulled_at IS NULL AND annulled_by_user_id IS NULL AND annulment_reason IS NULL)
            OR (annulled_at IS NOT NULL AND annulled_by_user_id IS NOT NULL AND annulment_reason IS NOT NULL))');
        DB::statement('ALTER TABLE weight_distributions ADD CONSTRAINT weight_distributions_annulment_reason_check CHECK (
            annulment_reason IS NULL OR (char_length(btrim(annulment_reason)) > 0 AND char_length(annulment_reason) <= 2000))');
        DB::statement('ALTER TABLE weight_distributions ADD CONSTRAINT weight_distributions_annulled_confirmed_check CHECK (
            annulled_at IS NULL OR confirmed_at IS NOT NULL)');
        DB::statement('ALTER TABLE weight_distributions ADD CONSTRAINT weight_distributions_replaced_by_check CHECK (
            replaced_by_distribution_id IS NULL OR (annulled_at IS NOT NULL AND replaced_by_distribution_id <> id))');

        DB::statement('ALTER TABLE weight_distributions DROP CONSTRAINT weight_distributions_unload_reception_id_unique');
        DB::statement('CREATE UNIQUE INDEX weight_distributions_current_reception_unique ON weight_distributions (unload_reception_id) WHERE annulled_at IS NULL');
        DB::statement('CREATE INDEX weight_distributions_unload_reception_id_index ON weight_distributions (unload_reception_id)');
        DB::statement('CREATE INDEX weight_distributions_replaced_by_distribution_id_index ON weight_distributions (replaced_by_distribution_id)');

        DB::statement('ALTER TABLE weight_distribution_groups DROP CONSTRAINT weight_distribution_groups_unload_reception_group_id_unique');
        DB::statement('ALTER TABLE weight_distribution_groups ADD CONSTRAINT weight_distribution_groups_distribution_group_unique UNIQUE (weight_distribution_id, unload_reception_group_id)');
        DB::statement('CREATE INDEX weight_distribution_groups_unload_reception_group_id_index ON weight_distribution_groups (unload_reception_group_id)');

        DB::statement('ALTER TABLE weight_distribution_lines DROP CONSTRAINT weight_distribution_lines_unload_reception_group_item_id_unique');
        DB::statement('ALTER TABLE weight_distribution_lines ADD CONSTRAINT weight_distribution_lines_distribution_item_unique UNIQUE (weight_distribution_id, unload_reception_group_item_id)');
        DB::statement('CREATE INDEX weight_distribution_lines_unload_reception_group_item_id_index ON weight_distribution_lines (unload_reception_group_item_id)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION weight_distributions_immutable() RETURNS trigger AS $$
            DECLARE
                annulment_columns text[] := ARRAY['weight_distribution_status_id', 'annulled_at', 'annulled_by_user_id', 'annulment_reason', 'version', 'updated_at'];
                replacement_columns text[] := ARRAY['replaced_by_distribution_id', 'updated_at'];
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'weight_distributions: una distribución de pesos no se borra (spec 020, FR-010)';
                END IF;

                -- T058 A1: un borrador (aún no confirmado) no se anula ni se enlaza,
                -- ni siquiera fijando `confirmed_at` en el mismo UPDATE.
                IF OLD.confirmed_at IS NULL THEN
                    IF NEW.annulled_at IS NOT NULL
                        OR NEW.replaced_by_distribution_id IS NOT NULL
                        OR (SELECT code FROM weight_distribution_statuses WHERE id = NEW.weight_distribution_status_id) = 'ANNULLED' THEN
                        RAISE EXCEPTION 'weight_distributions: un borrador no se anula ni se enlaza (spec 020, FR-025)';
                    END IF;

                    RETURN NEW;
                END IF;

                -- (a) FR-025: confirmada -> anulada, una sola vez y sin tocar nada más.
                IF OLD.annulled_at IS NULL
                    AND NEW.annulled_at IS NOT NULL
                    AND NEW.replaced_by_distribution_id IS NULL
                    AND (SELECT code FROM weight_distribution_statuses WHERE id = NEW.weight_distribution_status_id) = 'ANNULLED'
                    AND (to_jsonb(NEW) - annulment_columns) = (to_jsonb(OLD) - annulment_columns) THEN
                    RETURN NEW;
                END IF;

                -- (b) FR-025: la anulada enlaza, una sola vez, la que se preparó después para el mismo descargue.
                IF OLD.annulled_at IS NOT NULL
                    AND OLD.replaced_by_distribution_id IS NULL
                    AND NEW.replaced_by_distribution_id IS NOT NULL
                    AND (to_jsonb(NEW) - replacement_columns) = (to_jsonb(OLD) - replacement_columns)
                    AND EXISTS (
                        SELECT 1 FROM weight_distributions r
                        WHERE r.id = NEW.replaced_by_distribution_id AND r.unload_reception_id = OLD.unload_reception_id
                    ) THEN
                    RETURN NEW;
                END IF;

                IF OLD.annulled_at IS NOT NULL THEN
                    RAISE EXCEPTION 'weight_distributions: una distribución anulada no cambia (spec 020, FR-025)';
                END IF;

                RAISE EXCEPTION 'weight_distributions: una distribución confirmada no cambia (spec 020, FR-010)';
            END;
            $$ LANGUAGE plpgsql;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM weight_distributions WHERE annulled_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'weight_distributions: hay distribuciones anuladas; el rollback dejaría dos por descargue (spec 020, FR-004)';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION weight_distributions_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'weight_distributions: una distribución de pesos no se borra (spec 020, FR-010)';
                END IF;

                IF OLD.confirmed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'weight_distributions: una distribución confirmada no cambia (spec 020, FR-010)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('DROP INDEX weight_distribution_lines_unload_reception_group_item_id_index');
        DB::statement('ALTER TABLE weight_distribution_lines DROP CONSTRAINT weight_distribution_lines_distribution_item_unique');
        DB::statement('ALTER TABLE weight_distribution_lines ADD CONSTRAINT weight_distribution_lines_unload_reception_group_item_id_unique UNIQUE (unload_reception_group_item_id)');

        DB::statement('DROP INDEX weight_distribution_groups_unload_reception_group_id_index');
        DB::statement('ALTER TABLE weight_distribution_groups DROP CONSTRAINT weight_distribution_groups_distribution_group_unique');
        DB::statement('ALTER TABLE weight_distribution_groups ADD CONSTRAINT weight_distribution_groups_unload_reception_group_id_unique UNIQUE (unload_reception_group_id)');

        DB::statement('DROP INDEX weight_distributions_replaced_by_distribution_id_index');
        DB::statement('DROP INDEX weight_distributions_unload_reception_id_index');
        DB::statement('DROP INDEX weight_distributions_current_reception_unique');
        DB::statement('ALTER TABLE weight_distributions ADD CONSTRAINT weight_distributions_unload_reception_id_unique UNIQUE (unload_reception_id)');

        DB::statement('ALTER TABLE weight_distributions
            DROP CONSTRAINT weight_distributions_replaced_by_check,
            DROP CONSTRAINT weight_distributions_annulled_confirmed_check,
            DROP CONSTRAINT weight_distributions_annulment_reason_check,
            DROP CONSTRAINT weight_distributions_annulment_check,
            DROP COLUMN replaced_by_distribution_id,
            DROP COLUMN annulment_reason,
            DROP COLUMN annulled_by_user_id,
            DROP COLUMN annulled_at');
    }
};
