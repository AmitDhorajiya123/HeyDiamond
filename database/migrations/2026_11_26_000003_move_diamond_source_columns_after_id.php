<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keep the polymorphic owner columns next to the primary key so the
     * diamonds table is easy to read in DB clients. Column order has no
     * runtime effect; this is purely presentational.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('diamonds', 'source_type')) {
            return;
        }

        DB::statement(
            'ALTER TABLE diamonds MODIFY COLUMN source_type VARCHAR(191) COLLATE utf8mb4_unicode_ci NULL AFTER id'
        );
        DB::statement(
            'ALTER TABLE diamonds MODIFY COLUMN source_id BIGINT UNSIGNED NULL AFTER source_type'
        );
    }

    public function down(): void
    {
        if (! Schema::hasColumn('diamonds', 'source_type')) {
            return;
        }

        DB::statement(
            'ALTER TABLE diamonds MODIFY COLUMN source_type VARCHAR(191) COLLATE utf8mb4_unicode_ci NULL AFTER origin'
        );
        DB::statement(
            'ALTER TABLE diamonds MODIFY COLUMN source_id BIGINT UNSIGNED NULL AFTER source_type'
        );
    }
};
