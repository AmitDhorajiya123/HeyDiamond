<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\User;
use App\Traits\EncryptedId;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(ClientRepository::class)->createPersonalAccessGrantClient('Feature test client', 'users');
        $this->seed(RolePermissionSeeder::class);
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'account_type' => $role,
            'status' => 'active',
        ], $attributes));

        $user->syncRoles([Role::findOrCreate($role, 'api')]);

        return $user;
    }

    public function test_login_issues_a_passport_token_and_logout_revokes_it(): void
    {
        $user = $this->userWithRole('admin', ['email' => 'admin@example.com']);

        $login = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $login->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', $user->email);

        $token = $login->json('data.access_token');
        $this->withToken($token)->postJson('/api/logout')->assertOk();

        // The guard caches the resolved user within a single test process, so
        // clear it before asserting that the revoked token is rejected.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_customers_cannot_access_administration_endpoints(): void
    {
        $customer = $this->userWithRole('user');
        Passport::actingAs($customer, ['*'], 'api');

        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/permissions/catalog')->assertForbidden();
        $this->getJson('/api/customer-markups')->assertForbidden();
        $this->postJson('/api/diamonds/sync')->assertForbidden();
        $this->postJson('/api/diamonds', [])->assertForbidden();
    }

    public function test_customers_can_use_inventory_but_not_preview_another_customer(): void
    {
        $customer = $this->userWithRole('user');
        Passport::actingAs($customer, ['*'], 'api');

        $this->postJson('/api/diamonds/search', [])->assertOk();

        $other = $this->userWithRole('user', ['email' => 'other@example.com']);

        $this->postJson('/api/diamonds/search', [
            'customer_encrypted_id' => EncryptedId::encryptIdStatic($other->id),
        ])->assertForbidden();
    }

    public function test_admins_can_manage_users_and_view_the_permission_catalog(): void
    {
        $admin = $this->userWithRole('admin');
        $customer = $this->userWithRole('user', ['email' => 'customer@example.com']);

        Passport::actingAs($admin, ['*'], 'api');

        $this->getJson('/api/users')
            ->assertOk()
            ->assertJsonPath('data.0.email', $customer->email);

        $this->getJson('/api/permissions/catalog')
            ->assertOk()
            ->assertJsonStructure(['data' => ['main_menu', 'administration']]);
    }

    public function test_regular_admins_cannot_create_or_promote_super_admins(): void
    {
        $admin = $this->userWithRole('admin');
        Passport::actingAs($admin, ['*'], 'api');

        $this->postJson('/api/users', [
            'name' => 'Another Super Admin',
            'email' => 'another-super@example.com',
            'password' => 'password',
            'role' => 'super_admin',
        ])->assertForbidden();

        $customer = $this->userWithRole('user', ['email' => 'promotable@example.com']);

        $this->putJson('/api/users/'.EncryptedId::encryptIdStatic($customer->id), [
            'role' => 'super_admin',
        ])->assertForbidden();
    }

    public function test_super_admins_can_create_another_super_admin(): void
    {
        $superAdmin = $this->userWithRole('super_admin');
        Passport::actingAs($superAdmin, ['*'], 'api');

        $this->postJson('/api/users', [
            'name' => 'Second Super Admin',
            'email' => 'second-super@example.com',
            'password' => 'password',
            'role' => 'super_admin',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'super_admin');
    }

    public function test_customer_api_client_list_hides_supplier_urls(): void
    {
        ApiClient::create([
            'name' => 'Supplier',
            'url' => 'https://supplier.test/feed?key=secret',
        ]);

        $customer = $this->userWithRole('user');
        Passport::actingAs($customer, ['*'], 'api');

        $this->getJson('/api/diamonds/api-clients')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Supplier')
            ->assertJsonMissingPath('data.0.url');

        $this->app['auth']->forgetGuards();
        Passport::actingAs($this->userWithRole('admin'), ['*'], 'api');

        $this->getJson('/api/diamonds/api-clients')
            ->assertOk()
            ->assertJsonPath('data.0.url', 'https://supplier.test/feed?key=secret');
    }

    public function test_legacy_sync_endpoint_requires_an_administrator(): void
    {
        $this->get('/fetch-diamonds')->assertRedirect(route('login'));

        $this->actingAs($this->userWithRole('user'))
            ->get('/fetch-diamonds')
            ->assertForbidden();
    }

    public function test_self_registration_creates_a_customer_account(): void
    {
        $this->postJson('/api/register', [
            'name' => 'New Customer',
            'email' => 'new-customer@example.com',
            'mobile_no' => '9999999999',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'user');

        $user = User::where('email', 'new-customer@example.com')->firstOrFail();

        $this->assertSame('user', $user->account_type);
        $this->assertTrue($user->hasRole('user'));
        $this->assertFalse($user->hasAnyRole(['admin', 'super_admin']));
        $this->assertTrue($user->hasPermissionTo('inventory.view'));
        $this->assertFalse($user->hasPermissionTo('users.view'));
    }

    public function test_inactive_admins_are_blocked_from_administration_endpoints(): void
    {
        $inactive = $this->userWithRole('admin', ['status' => 'inactive']);
        Passport::actingAs($inactive, ['*'], 'api');

        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/dashboard/counts')->assertForbidden();
    }

    public function test_role_permission_changes_are_enforced_for_every_account_with_that_role(): void
    {
        $superAdmin = $this->userWithRole('super_admin');
        $customer = $this->userWithRole('user');

        Passport::actingAs($superAdmin, ['*'], 'api');

        $this->putJson('/api/users/'.EncryptedId::encryptIdStatic($customer->id).'/permissions', [
            'permissions' => ['transactions'],
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        Passport::actingAs($customer, ['*'], 'api');

        // Inventory access was removed from the shared "user" role.
        $this->postJson('/api/diamonds/search', [])->assertForbidden();
        $this->getJson('/api/diamonds/transactions')->assertOk();
    }

    public function test_regular_admins_cannot_change_administrator_role_permissions(): void
    {
        $admin = $this->userWithRole('admin');
        $otherAdmin = $this->userWithRole('admin', ['email' => 'other-admin@example.com']);

        Passport::actingAs($admin, ['*'], 'api');

        $this->putJson('/api/users/'.EncryptedId::encryptIdStatic($otherAdmin->id).'/permissions', [
            'permissions' => ['inventory'],
        ])->assertForbidden();
    }

    public function test_admin_loses_user_management_when_the_users_tab_is_revoked(): void
    {
        $superAdmin = $this->userWithRole('super_admin');
        $admin = $this->userWithRole('admin');

        Passport::actingAs($superAdmin, ['*'], 'api');

        $this->putJson('/api/users/'.EncryptedId::encryptIdStatic($admin->id).'/permissions', [
            'permissions' => ['inventory'],
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        Passport::actingAs($admin, ['*'], 'api');

        $this->getJson('/api/users')->assertForbidden();
        $this->postJson('/api/diamonds/search', [])->assertOk();
    }
}
