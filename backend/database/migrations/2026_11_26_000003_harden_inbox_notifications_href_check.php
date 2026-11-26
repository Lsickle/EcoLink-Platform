<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 022 (T022 H5, research R5): el CHECK de `href` rechaza además la
 * barra invertida (los navegadores la tratan como `/`: `/\evil.test` sería
 * `//evil.test`) y los caracteres de control. Mismo criterio que
 * `InboxMessage::isSafeHref()`; PostgreSQL no admite el byte 0 en texto.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE inbox_notifications DROP CONSTRAINT inbox_notifications_href_check');
        DB::statement("ALTER TABLE inbox_notifications ADD CONSTRAINT inbox_notifications_href_check CHECK (href IS NULL OR (href LIKE '/%' AND href NOT LIKE '//%' AND href !~ '[\\\\\\x01-\\x1f\\x7f]'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE inbox_notifications DROP CONSTRAINT inbox_notifications_href_check');
        DB::statement("ALTER TABLE inbox_notifications ADD CONSTRAINT inbox_notifications_href_check CHECK (href IS NULL OR (href LIKE '/%' AND href NOT LIKE '//%'))");
    }
};
