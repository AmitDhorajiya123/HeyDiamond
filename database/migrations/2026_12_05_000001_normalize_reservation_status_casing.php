<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Normalize the portal reservation statuses in the primary status column. */
    public function up(): void
    {
        if (! Schema::hasTable('diamonds')
            || ! Schema::hasColumn('diamonds', 'status')
            || ! Schema::hasColumn('diamonds', 'lock_status')
            || ! Schema::hasColumn('diamonds', 'lock_expires_at')) {
            return;
        }

        DB::table('diamonds')
            ->whereRaw('LOWER(TRIM(status)) IN (?, ?, ?, ?)', ['available', 'memo', 'hold', 'confirm'])
            ->update(['status' => DB::raw('LOWER(TRIM(status))')]);

        DB::table('diamonds')
            ->whereNotNull('lock_status')
            ->whereRaw('LOWER(TRIM(lock_status)) IN (?, ?, ?)', ['memo', 'hold', 'confirm'])
            ->update(['lock_status' => DB::raw('LOWER(TRIM(lock_status))')]);

        DB::table('diamonds')
            ->whereRaw('LOWER(TRIM(lock_status)) IN (?, ?, ?)', ['memo', 'hold', 'confirm'])
            ->where(function ($query) {
                $query->whereNull('lock_expires_at')
                    ->orWhere('lock_expires_at', '>', now());
            })
            ->update(['status' => DB::raw('LOWER(TRIM(lock_status))')]);
    }

    public function down(): void
    {
        // Status casing is normalized data and is not reverted.
    }
};