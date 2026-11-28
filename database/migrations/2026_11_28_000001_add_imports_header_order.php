<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store the original CSV header column order on the import log so that
     * exports reproduce the same column sequence as the uploaded file.
     */
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->json('header_order')->nullable()->after('mime');
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->dropColumn('header_order');
        });
    }
};
