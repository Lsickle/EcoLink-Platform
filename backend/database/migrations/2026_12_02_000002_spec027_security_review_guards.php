<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 027, revisión de seguridad:
 *
 *   - B3: `branch_locations.storage_alert_yellow_at` y `storage_alert_red_at`,
 *     último aviso de cada nivel (no se repite el mismo espacio y nivel antes
 *     de 1 hora).
 *   - B4: las estancias exigen además que la sede del espacio sea de la
 *     organización del residuo; el libro (BEFORE INSERT) exige la organización
 *     del lote, espacios STORAGE de la sede que recibió el lote (el origen
 *     puede estar borrado: un regreso desde un espacio eliminado) y ningún
 *     tratamiento en entregas y mermas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_locations', function (Blueprint $table) {
            $table->timestampTz('storage_alert_yellow_at')->nullable();
            $table->timestampTz('storage_alert_red_at')->nullable();
        });

        DB::unprepared(self::placementsFunction(withBranchOrganization: true));
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION storage_movements_consistency() RETURNS trigger AS $$
            DECLARE
                v_branch bigint;
                v_organization bigint;
            BEGIN
                SELECT l.receiving_branch_id, l.gestor_organization_id INTO v_branch, v_organization FROM received_lots l WHERE l.id = NEW.received_lot_id;

                IF NEW.organization_id IS DISTINCT FROM v_organization THEN
                    RAISE EXCEPTION 'storage_movements: la organización del movimiento debe ser la del residuo (spec 027, revisión B4)';
                END IF;

                IF NEW.from_location_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM branch_locations s WHERE s.id = NEW.from_location_id AND s.location_type = 'STORAGE' AND s.branch_id = v_branch
                ) THEN
                    RAISE EXCEPTION 'storage_movements: el origen debe ser un espacio de almacenamiento de la sede que recibió el residuo (spec 027, revisión B4)';
                END IF;

                IF NEW.to_location_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM branch_locations s WHERE s.id = NEW.to_location_id AND s.location_type = 'STORAGE' AND s.branch_id = v_branch AND s.deleted_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'storage_movements: el destino debe ser un espacio de almacenamiento vigente de la sede que recibió el residuo (spec 027, revisión B4)';
                END IF;

                IF NEW.type IN ('DELIVERY', 'SHRINKAGE') AND NEW.waste_treatment_execution_id IS NOT NULL THEN
                    RAISE EXCEPTION 'storage_movements: una entrega o una merma no lleva tratamiento (spec 027, revisión B4)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER storage_movements_consistency BEFORE INSERT ON storage_movements
                FOR EACH ROW EXECUTE FUNCTION storage_movements_consistency();
        SQL);
    }

    public function down(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Spec 027: este rollback no se corre en producción.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS storage_movements_consistency ON storage_movements; DROP FUNCTION IF EXISTS storage_movements_consistency();');
        DB::unprepared(self::placementsFunction(withBranchOrganization: false));

        Schema::table('branch_locations', fn (Blueprint $table) => $table->dropColumn(['storage_alert_yellow_at', 'storage_alert_red_at']));
    }

    /** `storage_placements_consistency()` de la 000001, con (B4) o sin la organización de la sede. */
    private static function placementsFunction(bool $withBranchOrganization): string
    {
        $branchOrganization = $withBranchOrganization ? <<<'SQL'
                IF TG_OP = 'INSERT' AND NOT EXISTS (
                    SELECT 1 FROM branch_locations s JOIN branches b ON b.id = s.branch_id
                    WHERE s.id = NEW.branch_location_id AND b.organization_id = NEW.organization_id
                ) THEN
                    RAISE EXCEPTION 'storage_placements: la sede del espacio debe ser de la organización del residuo (spec 027, revisión B4)';
                END IF;

        SQL : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION storage_placements_consistency() RETURNS trigger AS \$\$
            DECLARE
                v_unit varchar;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'storage_placements: una estancia no se borra; queda en 0 como historia (spec 027, FR-014)';
                END IF;

                IF TG_OP = 'UPDATE' AND (
                    NEW.uuid IS DISTINCT FROM OLD.uuid
                    OR NEW.received_lot_id IS DISTINCT FROM OLD.received_lot_id
                    OR NEW.branch_location_id IS DISTINCT FROM OLD.branch_location_id
                    OR NEW.storage_area_id IS DISTINCT FROM OLD.storage_area_id
                    OR NEW.organization_id IS DISTINCT FROM OLD.organization_id
                ) THEN
                    RAISE EXCEPTION 'storage_placements: la estancia no cambia de residuo, espacio, área ni organización (spec 027, FR-008)';
                END IF;

        {$branchOrganization}
                IF TG_OP = 'INSERT' AND NOT EXISTS (
                    SELECT 1 FROM received_lots l
                    JOIN branch_locations s ON s.id = NEW.branch_location_id
                    WHERE l.id = NEW.received_lot_id
                      AND s.location_type = 'STORAGE'
                      AND s.deleted_at IS NULL
                      AND s.branch_id = l.receiving_branch_id
                      AND s.storage_area_id = NEW.storage_area_id
                      AND l.gestor_organization_id = NEW.organization_id
                ) THEN
                    RAISE EXCEPTION 'storage_placements: el espacio debe ser de almacenamiento de la sede que recibió el residuo, de la misma organización (spec 027, FR-001)';
                END IF;

                SELECT s.capacity_unit INTO v_unit FROM branch_locations s WHERE s.id = NEW.branch_location_id;

                IF (v_unit = 'L') <> (NEW.quantity_l IS NOT NULL) THEN
                    RAISE EXCEPTION 'storage_placements: los litros van solo, y siempre, en un espacio en litros (spec 027, FR-002)';
                END IF;

                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql;
        SQL;
    }
};
