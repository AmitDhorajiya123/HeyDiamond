<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CSV import pipeline:
     *   imports        – one log row per uploaded file
     *   import_items   – raw spreadsheet rows stored verbatim under that import
     *
     * api_clients is switched to InnoDB so the optional client FK is real.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `api_clients` ENGINE=InnoDB');
        }

        Schema::create('imports', function (Blueprint $table) {
            $table->engine = 'InnoDB';

            $table->id();
            $table->unsignedBigInteger('api_client_id')->nullable();
            $table->string('original_filename');
            $table->string('stored_path');
            $table->string('file_type', 10)->default('csv');
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('status', 20)->default('uploaded');
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('processed_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->foreign('api_client_id')->references('id')->on('api_clients')->onDelete('set null');
            $table->foreign('uploaded_by')->references('id')->on('users')->onDelete('set null');
            $table->index('status');
        });

        Schema::create('import_items', function (Blueprint $table) {
            $table->engine = 'InnoDB';

            $table->id();
            $table->unsignedBigInteger('import_id');
            $table->unsignedInteger('row_number');
            $table->json('raw_data');
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('diamond_id')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->foreign('import_id')->references('id')->on('imports')->onDelete('cascade');
            $table->foreign('diamond_id')->references('id')->on('diamonds')->onDelete('set null');
            $table->unique(['import_id', 'row_number']);
            $table->index(['import_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_items');
        Schema::dropIfExists('imports');

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `api_clients` ENGINE=MyISAM');
        }
    }
};
