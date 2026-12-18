<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Security\AuditLogger;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Sub-admins, roles and the permission catalogue (RBAC). */
class StaffController extends Controller
{
    public function index(Request $request)
    {
        $q = User::where('type', User::SUB_ADMIN)->with('role:id,name')->orderByDesc('id');
        if ($request->filled('q')) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$request->q}%")->orWhere('email', 'like', "%{$request->q}%"));
        }
        return $this->paged($q, $request);
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|unique:users,email',
            'mobile' => 'required|digits:10|unique:users,mobile',
            'role_id' => ['required', Rule::exists('roles', 'id')->where('scope', 'admin')],
        ]);
        $password = Str::password(14);
        $user = new User($data + ['type' => User::SUB_ADMIN, 'user_code' => User::nextUserCode(), 'status' => 'active', 'kyc_status' => 'approved']);
        $user->password = $password;
        $user->save();
        $audit->log('staff.created', $user, null, $data);
        return $this->ok(['user' => $user, 'temporary_password' => $password], 'Sub-admin created', 201);
    }

    public function update(Request $request, User $staff, AuditLogger $audit)
    {
        abort_unless($staff->type === User::SUB_ADMIN, 404);
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'role_id' => ['sometimes', Rule::exists('roles', 'id')->where('scope', 'admin')],
            'status' => 'sometimes|in:active,inactive,suspended,blocked',
            'reason' => 'required_with:status|string',
        ]);
        $before = $staff->only(['name', 'role_id', 'status']);
        if (isset($data['status'])) {
            $audit->changeUserField($staff, 'status', $data['status'], $data['reason']);
        }
        $staff->fill(collect($data)->only(['name', 'role_id'])->all())->save();
        if (isset($data['role_id']) && $data['role_id'] !== $before['role_id']) {
            $staff->tokens()->delete(); // force re-login so new permissions apply everywhere
        }
        $audit->log('staff.updated', $staff, $before, $data);
        return $this->ok($staff->load('role'));
    }

    // ---- Roles --------------------------------------------------------------------------

    public function roles()
    {
        return $this->ok(Role::withCount('users')->with('permissions:id,key')->orderBy('name')->get());
    }

    public function permissions()
    {
        return $this->ok(Permission::orderBy('group')->orderBy('label')->get()->groupBy('group'));
    }

    public function saveRole(Request $request, AuditLogger $audit, ?Role $role = null)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('roles')->ignore($role?->id)],
            'description' => 'nullable|string|max:255',
            'permissions' => 'array',
            'permissions.*' => 'string|exists:permissions,key',
        ]);
        if ($role?->slug === 'super-admin') {
            throw ApiError::make('PROTECTED_ROLE', 'The Super Admin role cannot be edited.', 403);
        }
        $role ??= new Role(['scope' => 'admin', 'slug' => Str::slug($data['name'])]);
        $before = $role->exists ? $role->permissions()->pluck('key')->all() : null;
        $role->fill(['name' => $data['name'], 'description' => $data['description'] ?? null])->save();
        $role->permissions()->sync(Permission::whereIn('key', $data['permissions'] ?? [])->pluck('id'));
        $audit->log('role.saved', $role, ['permissions' => $before], ['permissions' => $data['permissions'] ?? []]);
        return $this->ok($role->load('permissions:id,key'));
    }
}
