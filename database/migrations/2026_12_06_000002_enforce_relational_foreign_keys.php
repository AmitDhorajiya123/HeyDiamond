<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tables in this project were created on a MyISAM-default database. MyISAM
     * silently ignores foreign-key declarations, leaving the schema without
     * the relationships specified in the original migrations.
     */
    private const INNODB_TABLES = [
        'api_clients',
        'api_client_markups',
        'diamonds',
        'diamond_reservation_logs',
        'mst_category',
        'mst_subcategory',
        'users',
        'sessions',
        'permissions',
        'roles',
        'model_has_permissions',
        'model_has_roles',
        'role_has_permissions',
        'user_permissions',
        'oauth_clients',
        'oauth_auth_codes',
        'oauth_access_tokens',
        'oauth_device_codes',
        'oauth_refresh_tokens',
        'supplier_profiles',
    ];

    public function up(): void
    {
        foreach (self::INNODB_TABLES as $table) {
            if (Schema::hasTable($table)) {
                DB::statement("ALTER TABLE `{$table}` ENGINE=InnoDB");
            }
        }

        // Keep legacy rows while removing invalid references. NULL represents
        // an unknown/deleted parent and lets future writes be enforced safely.
        if (Schema::hasTable('mst_subcategory') && Schema::hasTable('mst_category')) {
            DB::statement('ALTER TABLE `mst_subcategory` MODIFY `category_id` INT UNSIGNED NULL');
            DB::statement('UPDATE `mst_subcategory` SET `category_id` = NULL WHERE `category_id` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `mst_category` WHERE `mst_category`.`category_id` = `mst_subcategory`.`category_id`)');
        }

        if (Schema::hasTable('supplier_profiles') && Schema::hasTable('users')) {
            DB::statement('ALTER TABLE `supplier_profiles` MODIFY `user_id` BIGINT UNSIGNED NULL');
            DB::statement('UPDATE `supplier_profiles` SET `user_id` = NULL WHERE `user_id` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `users` WHERE `users`.`id` = `supplier_profiles`.`user_id`)');
        }

        if (Schema::hasTable('oauth_access_tokens') && Schema::hasTable('users')) {
            DB::statement('UPDATE `oauth_access_tokens` SET `user_id` = NULL WHERE `user_id` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `users` WHERE `users`.`id` = `oauth_access_tokens`.`user_id`)');
        }

        $relationships = [
            ['api_client_markups', 'api_client_id', 'api_clients', 'id', 'cascade'],
            ['diamond_reservation_logs', 'diamond_id', 'diamonds', 'id', 'cascade'],
            ['diamond_reservation_logs', 'user_id', 'users', 'id', 'set null'],
            ['mst_subcategory', 'category_id', 'mst_category', 'category_id', 'set null'],
            ['model_has_permissions', 'permission_id', 'permissions', 'id', 'cascade'],
            ['model_has_roles', 'role_id', 'roles', 'id', 'cascade'],
            ['role_has_permissions', 'permission_id', 'permissions', 'id', 'cascade'],
            ['role_has_permissions', 'role_id', 'roles', 'id', 'cascade'],
            ['user_permissions', 'user_id', 'users', 'id', 'cascade'],
            ['supplier_profiles', 'user_id', 'users', 'id', 'set null'],
            ['sessions', 'user_id', 'users', 'id', 'set null'],
            ['oauth_auth_codes', 'user_id', 'users', 'id', 'cascade'],
            ['oauth_auth_codes', 'client_id', 'oauth_clients', 'id', 'cascade'],
            ['oauth_access_tokens', 'user_id', 'users', 'id', 'set null'],
            ['oauth_access_tokens', 'client_id', 'oauth_clients', 'id', 'cascade'],
            ['oauth_device_codes', 'user_id', 'users', 'id', 'set null'],
            ['oauth_device_codes', 'client_id', 'oauth_clients', 'id', 'cascade'],
            ['oauth_refresh_tokens', 'access_token_id', 'oauth_access_tokens', 'id', 'cascade'],
        ];

        foreach ($relationships as [$table, $column, $parent, $parentColumn, $onDelete]) {
            if (! Schema::hasTable($table) || ! Schema::hasTable($parent) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            if ($this->foreignKeyExists($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table, $column, $parent, $parentColumn, $onDelete) {
                $foreign = $blueprint->foreign($column, $table . '_' . $column . '_rel_fk')
                    ->references($parentColumn)
                    ->on($parent);

                if ($onDelete === 'set null') {
                    $foreign->nullOnDelete();
                } else {
                    $foreign->cascadeOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        // Keep InnoDB and nullable legacy-reference columns on rollback: the
        // migration may have nulled orphan references, which cannot be restored.
        foreach ([
            ['oauth_refresh_tokens', 'access_token_id'],
            ['oauth_device_codes', 'client_id'],
            ['oauth_device_codes', 'user_id'],
            ['oauth_access_tokens', 'client_id'],
            ['oauth_access_tokens', 'user_id'],
            ['oauth_auth_codes', 'client_id'],
            ['oauth_auth_codes', 'user_id'],
            ['sessions', 'user_id'],
            ['supplier_profiles', 'user_id'],
            ['user_permissions', 'user_id'],
            ['role_has_permissions', 'role_id'],
            ['role_has_permissions', 'permission_id'],
            ['model_has_roles', 'role_id'],
            ['model_has_permissions', 'permission_id'],
            ['mst_subcategory', 'category_id'],
            ['diamond_reservation_logs', 'user_id'],
            ['diamond_reservation_logs', 'diamond_id'],
            ['api_client_markups', 'api_client_id'],
        ] as [$table, $column]) {
            $this->dropForeignKeyIfExists($table, $column . '_rel_fk');
        }
    }

    private function foreignKeyExists(string $table, string $column): bool
    {
        return DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', $column)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->exists();
    }

    private function dropForeignKeyIfExists(string $table, string $constraintSuffix): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $constraint = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->select('CONSTRAINT_NAME')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $table . '_' . $constraintSuffix)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->value('CONSTRAINT_NAME');

        if ($constraint) {
            DB::statement('ALTER TABLE `' . str_replace('`', '``', $table) . '` DROP FOREIGN KEY `' . str_replace('`', '``', $constraint) . '`');
        }
    }
};
