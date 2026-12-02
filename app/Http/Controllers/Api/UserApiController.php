<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreUserRequest;
use App\Http\Requests\Api\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\EncryptedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class UserApiController extends Controller
{
    use EncryptedId;

    /**
     * Roles that may only be managed by a Super Admin.
     */
    private const PRIVILEGED_ROLES = ['admin', 'super_admin'];

    public static function permissionDefinitions(): array
    {
        return config('access.catalog', []);
    }

    private function ensureAdmin(Request $request): void
    {
        $user = $request->user();
        $isActive = $user && (! $user->status || strtolower($user->status) === 'active');

        abort_unless($isActive && $user->hasAnyRole(['admin', 'super_admin']), 403, 'Administrator access required.');
    }

    private function actorIsSuperAdmin(Request $request): bool
    {
        return (bool) $request->user()?->hasRole('super_admin');
    }

    /**
     * Regular admins may only manage non-privileged accounts.
     */
    private function ensureCanManage(Request $request, User $target): void
    {
        if ($this->actorIsSuperAdmin($request)) {
            return;
        }

        abort_if(
            in_array(strtolower((string) $target->account_type), self::PRIVILEGED_ROLES, true)
                || $target->hasAnyRole(self::PRIVILEGED_ROLES),
            403,
            'Only a Super Admin can manage administrator accounts.'
        );
    }

    private function ensureRoleAssignable(Request $request, ?string $role): void
    {
        if ($role === null) {
            return;
        }

        abort_if(
            in_array(strtolower($role), self::PRIVILEGED_ROLES, true) && ! $this->actorIsSuperAdmin($request),
            403,
            'Only a Super Admin can assign administrator roles.'
        );
    }

    private function roleFor(string $name): Role
    {
        return Role::findOrCreate($name ?: 'user', 'api');
    }

    public function permissionCatalog(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json(['success' => true, 'data' => self::permissionDefinitions()]);
    }

    public function getPermissions(Request $request, string $encrypted_id): JsonResponse
    {
        $this->ensureAdmin($request);
        $user = $this->findByEncryptedId(User::class, $encrypted_id);
        abort_unless($user, 404, 'User not found.');

        $role = Role::query()
            ->where('name', $user->account_type)
            ->where('guard_name', 'api')
            ->first();

        $permissionNames = $role
            ? $role->permissions->pluck('name')->map(fn ($name) => str_replace('.view', '', $name))->values()
            : collect();

        return response()->json(['success' => true, 'data' => $permissionNames]);
    }

    public function updatePermissions(Request $request, string $encrypted_id): JsonResponse
    {
        $this->ensureAdmin($request);
        $user = $this->findByEncryptedId(User::class, $encrypted_id);
        abort_unless($user, 404, 'User not found.');

        if ($user->hasRole('super_admin')) {
            return response()->json([
                'success' => true,
                'message' => 'Super Admin always has all permissions.',
                'data' => $this->permissionKeys(),
            ]);
        }

        if (! $this->actorIsSuperAdmin($request)
            && in_array(strtolower((string) $user->account_type), self::PRIVILEGED_ROLES, true)) {
            abort(403, 'Only a Super Admin can change administrator permissions.');
        }

        $role = Role::query()
            ->where('name', $user->account_type)
            ->where('guard_name', 'api')
            ->first();

        abort_unless($role, 422, 'The account role is not configured.');

        $keys = $this->permissionKeys();
        $permissions = collect($request->input('permissions', []))
            ->filter(fn ($key) => $keys->contains($key))
            ->unique()
            ->values();

        DB::transaction(function () use ($role, $permissions) {
            $role->syncPermissions($permissions->map(fn ($key) => $key.'.view')->all());
        });

        return response()->json([
            'success' => true,
            'message' => 'Permissions updated successfully.',
            'data' => $permissions,
        ]);
    }

    private function permissionKeys(): Collection
    {
        return collect(self::permissionDefinitions())->flatten(1)->pluck('key')->values();
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->ensureAdmin($request);

        $query = User::query()->with(['roles.permissions', 'permissions']);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile_no', 'like', "%{$search}%");
            });
        }

        if ($role = $request->input('role')) {
            $query->where('account_type', $role);
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        $perPage = (int) $request->input('per_page', 15);
        $perPage = ($perPage > 0 && $perPage <= 100) ? $perPage : 15;

        $users = $query->latest('id')->paginate($perPage);

        $users->getCollection()->transform(function ($user) {
            $user->encrypted_id = $this->encryptId($user->id);

            return $user;
        });

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validated();
        $roleName = $data['role'] ?? 'user';
        $this->ensureRoleAssignable($request, $roleName);

        $data['account_type'] = $roleName;
        unset($data['role']);

        $user = User::create($data);
        $user->syncRoles([$this->roleFor($user->account_type)]);
        $user->encrypted_id = $this->encryptId($user->id);

        return (new UserResource($user->load(['roles.permissions', 'permissions'])))
            ->additional([
                'success' => true,
                'message' => 'User created successfully.',
            ])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, string $encrypted_id): JsonResponse
    {
        $this->ensureAdmin($request);

        $user = $this->findByEncryptedId(User::class, $encrypted_id);

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found.',
            ], 404);
        }

        $user->encrypted_id = $this->encryptId($user->id);

        return (new UserResource($user->load(['roles.permissions', 'permissions'])))
            ->additional([
                'success' => true,
                'message' => 'User retrieved successfully.',
            ])
            ->response();
    }

    public function update(UpdateUserRequest $request, string $encrypted_id): JsonResponse
    {
        $this->ensureAdmin($request);

        $user = $this->findByEncryptedId(User::class, $encrypted_id);

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found.',
            ], 404);
        }

        $this->ensureCanManage($request, $user);

        $data = $request->validated();

        if (array_key_exists('role', $data)) {
            $this->ensureRoleAssignable($request, $data['role']);
            $data['account_type'] = $data['role'] ?: 'user';
            unset($data['role']);
        }

        if (empty($data['password'])) {
            unset($data['password']);
        }

        $user->update($data);

        if (isset($data['account_type'])) {
            $user->syncRoles([$this->roleFor($data['account_type'])]);
        }

        $user->encrypted_id = $this->encryptId($user->id);

        return (new UserResource($user->load(['roles.permissions', 'permissions'])))
            ->additional([
                'success' => true,
                'message' => 'User updated successfully.',
            ])
            ->response();
    }

    public function destroy(Request $request, string $encrypted_id): JsonResponse
    {
        $this->ensureAdmin($request);

        $user = $this->findByEncryptedId(User::class, $encrypted_id);

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found.',
            ], 404);
        }

        $this->ensureCanManage($request, $user);

        abort_if($request->user()->id === $user->id, 422, 'You cannot delete your own account.');

        if ($user->hasRole('super_admin') && User::role('super_admin')->count() <= 1) {
            abort(422, 'At least one Super Admin account must remain.');
        }

        $user->delete();

        return response()->json([
            'success' => true,
            'message' => 'User deleted successfully.',
        ], 200);
    }
}
