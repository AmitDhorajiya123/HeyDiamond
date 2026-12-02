<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $users = DB::table('users')->whereNotIn('role', ['admin', 'super_admin'])->pluck('id');
        foreach ($users as $userId) {
            foreach (['inventory', 'transactions', 'imports'] as $permission) {
                DB::table('user_permissions')->updateOrInsert(
                    ['user_id' => $userId, 'permission' => $permission],
                    ['allowed' => true, 'created_at' => now(), 'updated_at' => now()]
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('user_permissions')->whereIn('permission', ['inventory', 'transactions', 'imports'])->delete();
    }
};
