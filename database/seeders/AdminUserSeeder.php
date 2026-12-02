<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class AdminUserSeeder extends Seeder
{
    /**
     * Seed the default admin user (idempotent - safe to re-run).
     */
    public function run(): void
    {
        Role::findOrCreate('admin', 'api');

        $user = User::firstOrCreate(
            ['email' => 'admin@heydiamond.com'],
            [
                'name' => 'Admin',
                'mobile_no' => null,
                'password' => Hash::make('Admin@123'),
                'account_type' => 'admin',
                'status' => 'active',
            ]
        );

        $user->syncRoles(['admin']);
    }
}
