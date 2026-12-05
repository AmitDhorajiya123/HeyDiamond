<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Existing active reservations must be reflected by the primary diamond status.
     */
    public function up(): void
    {
        if (! Schema::hasTable('diamonds')
            || ! Schema::hasColumn('diamonds', 'status')
            || ! Schema::hasColumn('diamonds', 'lock_status')
            || ! Schema::hasColumn('diamonds', 'lock_expires_at')) {
            return;
        }

        DB::table('diamonds')
            ->whereIn('lock_status', ['memo', 'hold', 'confirm'])
            ->where(function ($query) {
                $query->whereNull('lock_expires_at')
                    ->orWhere('lock_expires_at', '>', now());
            })
            ->update([
                'status' => DB::raw("CASE LOWER(lock_status) WHEN 'memo' THEN 'Memo' WHEN 'hold' THEN 'Hold' WHEN 'confirm' THEN 'Confirm' END"),
            ]);
    }

    public function down(): void
    {
        // The pre-reservation status cannot be reconstructed reliably.
    }
};