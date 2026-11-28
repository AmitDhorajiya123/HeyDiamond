<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{

    public function up(): void
    {
        if (! $this->indexExists('imports', 'imports_status_created_at_id_index')) {
            Schema::table('imports', function (Blueprint $table) {
                $table->index(['status', 'created_at', 'id'], 'imports_status_created_at_id_index');
            });
        }
    }

    public function down(): void
    {
        if ($this->indexExists('imports', 'imports_status_created_at_id_index')) {
            Schema::table('imports', function (Blueprint $table) {
                $table->dropIndex('imports_status_created_at_id_index');
            });
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        return collect(DB::select('SHOW INDEX FROM ' . $table))
            ->contains(fn ($row) => $row->Key_name === $index);
    }
};
