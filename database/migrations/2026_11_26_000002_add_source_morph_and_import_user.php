<?php

use App\Models\ApiClient;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Diamonds can belong to either a User (CSV import) or an ApiClient
     * (API sync). Replace the single api_client_id FK with a Laravel morph
     * pair, and make the import's user explicit as `user_id`.
     *
     * The checks below keep the migration safe to re-run after a partial
     * MySQL failure (DDL is auto-committed by MySQL).
     */
    public function up(): void
    {
        // -- imports: uploaded_by -> user_id ---------------------------------
        if (! Schema::hasColumn('imports', 'user_id')) {
            $this->dropForeignKeyIfExists('imports', 'uploaded_by');

            Schema::table('imports', function (Blueprint $table) {
                $table->renameColumn('uploaded_by', 'user_id');
            });
        }

        if (! $this->foreignKeyExists('imports', 'user_id')) {
            Schema::table('imports', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->onDelete('set null');
            });
        }

        // -- diamonds: api_client_id -> morph source --------------------------
        if (! Schema::hasColumn('diamonds', 'source_type')) {
            Schema::table('diamonds', function (Blueprint $table) {
                $table->string('source_type', 191)->nullable()->after('id');
                $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
                $table->index(['source_type', 'source_id'], 'diamonds_source_type_source_id_index');
            });
        }

        if (Schema::hasColumn('diamonds', 'api_client_id')) {
            DB::table('diamonds')
                ->whereNotNull('api_client_id')
                ->update([
                    'source_type' => ApiClient::class,
                    'source_id' => DB::raw('api_client_id'),
                ]);

            $this->dropForeignKeyIfExists('diamonds', 'api_client_id');

            Schema::table('diamonds', function (Blueprint $table) {
                $table->dropColumn('api_client_id');
            });
        }
    }

    public function down(): void
    {
        // -- diamonds: morph -> api_client_id --------------------------------
        if (! Schema::hasColumn('diamonds', 'api_client_id')) {
            Schema::table('diamonds', function (Blueprint $table) {
                $table->foreignId('api_client_id')
                    ->nullable()
                    ->index()
                    ->after('origin')
                    ->constrained('api_clients')
                    ->nullOnDelete();
            });

            DB::table('diamonds')
                ->where('source_type', ApiClient::class)
                ->update(['api_client_id' => DB::raw('source_id')]);
        }

        if (Schema::hasColumn('diamonds', 'source_type')) {
            Schema::table('diamonds', function (Blueprint $table) {
                $table->dropIndex('diamonds_source_type_source_id_index');
                $table->dropColumn(['source_type', 'source_id']);
            });
        }

        // -- imports: user_id -> uploaded_by ----------------------------------
        if (! Schema::hasColumn('imports', 'uploaded_by')) {
            $this->dropForeignKeyIfExists('imports', 'user_id');

            Schema::table('imports', function (Blueprint $table) {
                $table->renameColumn('user_id', 'uploaded_by');
            });

            Schema::table('imports', function (Blueprint $table) {
                $table->foreign('uploaded_by')->references('id')->on('users')->onDelete('set null');
            });
        }
    }

    private function foreignKeyExists(string $table, string $column): bool
    {
        return DB::selectOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column]
        ) !== null;
    }

    private function dropForeignKeyIfExists(string $table, string $column): void
    {
        $constraint = DB::selectOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column]
        );

        if ($constraint) {
            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$constraint->CONSTRAINT_NAME}`");
        }
    }
};
