<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Report No is now the primary CSV identity (Stock No is the fallback).
     *
     * - Keep reportNo next to stockNo in the diamonds table.
     * - Shorten it to an indexable string and make it unique so re-imports
     *   update the existing stone instead of creating a duplicate.
     * - Mirror the same column order on staged import_items rows.
     */
    public function up(): void
    {
        if (Schema::hasTable('diamonds') && Schema::hasColumn('diamonds', 'reportNo')) {
            // Empty strings would collide in a unique index; store them as NULL.
            DB::table('diamonds')->where('reportNo', '')->update(['reportNo' => null]);

            DB::statement('ALTER TABLE `diamonds` MODIFY COLUMN `reportNo` VARCHAR(191) NULL AFTER `stockNo`');

            if (! $this->indexExists('diamonds', 'diamonds_reportno_unique')
                && ! $this->indexExists('diamonds', 'diamonds_report_no_index')) {
                $hasDuplicates = DB::table('diamonds')
                    ->select('reportNo')
                    ->whereNotNull('reportNo')
                    ->groupBy('reportNo')
                    ->havingRaw('COUNT(*) > 1')
                    ->exists();

                Schema::table('diamonds', function (Blueprint $table) use ($hasDuplicates) {
                    if ($hasDuplicates) {
                        $table->index('reportNo', 'diamonds_report_no_index');
                    } else {
                        $table->unique('reportNo', 'diamonds_reportno_unique');
                    }
                });
            }
        }

        if (Schema::hasTable('import_items') && Schema::hasColumn('import_items', 'report_no')) {
            DB::statement('ALTER TABLE `import_items` MODIFY COLUMN `report_no` VARCHAR(191) NULL AFTER `stock_no`');

            if (! $this->indexExists('import_items', 'import_items_report_no_index')) {
                Schema::table('import_items', function (Blueprint $table) {
                    $table->index('report_no', 'import_items_report_no_index');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('import_items') && $this->indexExists('import_items', 'import_items_report_no_index')) {
            Schema::table('import_items', function (Blueprint $table) {
                $table->dropIndex('import_items_report_no_index');
            });
        }

        if (Schema::hasTable('diamonds')) {
            if ($this->indexExists('diamonds', 'diamonds_reportno_unique')) {
                Schema::table('diamonds', function (Blueprint $table) {
                    $table->dropUnique('diamonds_reportno_unique');
                });
            }

            if ($this->indexExists('diamonds', 'diamonds_report_no_index')) {
                Schema::table('diamonds', function (Blueprint $table) {
                    $table->dropIndex('diamonds_report_no_index');
                });
            }

            // Restore the original wide text column, keeping the new order.
            DB::statement('ALTER TABLE `diamonds` MODIFY COLUMN `reportNo` TEXT NULL AFTER `stockNo`');
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::selectOne(
            'SELECT 1 AS found FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $index]
        ) !== null;
    }
};
