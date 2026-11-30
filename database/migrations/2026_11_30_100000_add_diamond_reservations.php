<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('diamonds', function (Blueprint $table) {
            $table->string('lock_status', 20)->nullable()->after('status');
            $table->foreignId('locked_by_user_id')->nullable()->after('lock_status')->constrained('users')->nullOnDelete();
            $table->timestamp('locked_at')->nullable()->after('locked_by_user_id');
            $table->timestamp('lock_expires_at')->nullable()->after('locked_at');
            $table->index(['lock_status', 'lock_expires_at'], 'diamonds_active_lock_index');
        });

        Schema::create('diamond_reservation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('diamond_id')->constrained('diamonds')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            $table->string('status', 20)->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('unlocked_at')->nullable();
            $table->string('unlock_reason', 30)->nullable();
            $table->timestamps();
            $table->index(['diamond_id', 'created_at']);
            $table->index(['action', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diamond_reservation_logs');

        Schema::table('diamonds', function (Blueprint $table) {
            $table->dropIndex('diamonds_active_lock_index');
            $table->dropConstrainedForeignId('locked_by_user_id');
            $table->dropColumn(['lock_status', 'locked_at', 'lock_expires_at']);
        });
    }
};
