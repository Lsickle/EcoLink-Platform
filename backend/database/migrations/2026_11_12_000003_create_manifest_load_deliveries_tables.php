<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 013 (data-model "manifest_load_deliveries", T012; FR-016, FR-017,
 * RN-180, RN-MAN-021). Mismo patrón que la spec 010
 * (`plant_reception_schedule_notifications`): un envío (INITIAL | RESEND) y
 * sus destinatarios con el resultado (QUEUED | SENT | FAILED | NO_EMAIL).
 * `error` guarda solo un código genérico, nunca el mensaje de la excepción.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manifest_load_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('manifest_load_id')->constrained('manifest_loads')->restrictOnDelete();
            $table->string('kind', 20);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('requested_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['manifest_load_id', 'requested_at']);
        });

        Schema::create('manifest_load_delivery_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained('manifest_load_deliveries')->cascadeOnDelete();
            $table->string('email', 255)->nullable();
            $table->string('display_name', 200);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete();
            $table->string('source', 30);
            $table->string('status', 20)->default('QUEUED');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->string('error', 50)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement("ALTER TABLE manifest_load_deliveries ADD CONSTRAINT manifest_load_deliveries_kind_check CHECK (kind IN ('INITIAL','RESEND'))");
        DB::statement("ALTER TABLE manifest_load_delivery_recipients ADD CONSTRAINT manifest_load_delivery_recipients_status_check CHECK (status IN ('QUEUED','SENT','FAILED','NO_EMAIL'))");
        DB::statement("ALTER TABLE manifest_load_delivery_recipients ADD CONSTRAINT manifest_load_delivery_recipients_no_email_check CHECK (status <> 'NO_EMAIL' OR email IS NULL)");
        DB::statement(
            'CREATE UNIQUE INDEX manifest_load_delivery_recipients_email_unique '.
            'ON manifest_load_delivery_recipients (delivery_id, lower(email)) WHERE email IS NOT NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('manifest_load_delivery_recipients');
        Schema::dropIfExists('manifest_load_deliveries');
    }
};
