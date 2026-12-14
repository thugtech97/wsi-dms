<?php

namespace App\Http\Controllers;

use App\Models\Folder;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\Permission\Models\Role;

/**
 * User Management. A Super Admin manages every account and the roles. An
 * Office Admin manages the accounts of their own office only: they never see
 * other offices' accounts, cannot move anyone out of their office, and cannot
 * hand out, or touch anyone holding, the Super Admin role.
 */
class UserController extends Controller
{
    private const MESSAGES = [
        'folder_id.required_if' => 'An Office Admin needs an office: pick the office they administer.',
        'role.in'               => 'You cannot give that role.',
    ];

    public function index()
    {
        $me = auth()->user();
        abort_unless($me->isAdmin(), 403);

        $userIds = $me->administeredUserIds();

        $users = User::with(['roles', 'office'])
            ->withCount('documents')
            ->when($userIds !== null, fn ($q) => $q->whereKey($userIds))
            ->latest()
            ->get()
            ->map(fn ($u) => [
                'id'             => $u->id,
                'name'           => $u->name,
                'email'          => $u->email,
                'role'           => $u->roles->first()?->name ?? 'user',
                'folder_id'      => $u->folder_id,
                'office'         => $u->office?->name,
                'documents_count'=> $u->documents_count,
                'created_at'     => SystemSetting::formatDate($u->created_at),
            ]);

        return Inertia::render('Users/Index', [
            'users'   => $users,
            'roles'   => $this->assignableRoles()->loadCount('users')->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'users_count' => $r->users_count]),
            'offices' => Folder::orderBy('name')
                ->when(! $me->isSuperAdmin(), fn ($q) => $q->whereKey($me->folder_id))
                ->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $this->forceOwnOffice($request);
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            ...$this->roleRules(),
        ], self::MESSAGES);

        $user = User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'folder_id' => $request->folder_id ?: null,
            'password' => Hash::make($request->password),
        ]);

        $user->assignRole($request->role);

        return redirect()->route('users.index');
    }

    public function updateRole(Request $request, User $user)
    {
        $this->authorizeAccount($user);

        // The quick role dropdown leaves the office as it is.
        $request->merge(['folder_id' => $user->folder_id]);
        $request->validate($this->roleRules(), self::MESSAGES);
        $this->ensureNotOwnRole($user, $request->role);

        $user->syncRoles([$request->role]);

        return redirect()->route('users.index');
    }

    public function update(Request $request, User $user)
    {
        $this->authorizeAccount($user);

        $this->forceOwnOffice($request);
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|max:255|unique:users,email,' . $user->id,
            'password' => 'nullable|string|min:8|confirmed',
            ...$this->roleRules(),
        ], self::MESSAGES);
        $this->ensureNotOwnRole($user, $request->role);

        $user->update([
            'name'  => $request->name,
            'email' => $request->email,
            'folder_id' => $request->folder_id ?: null,
            ...($request->filled('password') ? ['password' => Hash::make($request->password)] : []),
        ]);

        $user->syncRoles([$request->role]);

        return redirect()->route('users.index');
    }

    public function destroy(User $user)
    {
        $this->authorizeAccount($user);
        abort_if($user->id === auth()->id(), 422, 'Cannot delete your own account here.');
        $user->delete();

        return redirect()->route('users.index');
    }

    public function storeRole(Request $request)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403);
        $request->validate(['name' => 'required|string|max:50|unique:roles,name|alpha_dash']);
        Role::create(['name' => $request->name, 'guard_name' => 'web']);

        return redirect()->route('users.index');
    }

    public function destroyRole(Role $role)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403);
        abort_if(in_array($role->name, User::CORE_ROLES, true), 422, 'Cannot delete core roles.');
        $role->delete();

        return redirect()->route('users.index');
    }

    /** A Super Admin may change any account; an Office Admin only non-Super Admins of their office. */
    private function authorizeAccount(User $user): void
    {
        $me = auth()->user();
        abort_unless($me->isAdmin(), 403);

        if (! $me->isSuperAdmin()) {
            abort_unless(in_array($user->id, $me->administeredUserIds(), true) && ! $user->isSuperAdmin(), 403);
        }
    }

    /** An Office Admin's accounts always stay in their own office, whatever the form sent. */
    private function forceOwnOffice(Request $request): void
    {
        $me = auth()->user();

        if (! $me->isSuperAdmin()) {
            $request->merge(['folder_id' => $me->folder_id]);
        }
    }

    /** The role, and the office an Office Admin cannot be without. */
    private function roleRules(): array
    {
        return [
            'role'      => ['required', Rule::in($this->assignableRoles()->pluck('name')->all())],
            'folder_id' => ['nullable', 'required_if:role,' . User::OFFICE_ADMIN, 'exists:folders,id'],
        ];
    }

    /** Every role for a Super Admin; everything but Super Admin for an Office Admin. */
    private function assignableRoles()
    {
        return Role::orderBy('name')
            ->when(! auth()->user()->isSuperAdmin(), fn ($q) => $q->where('name', '!=', User::SUPER_ADMIN))
            ->get(['id', 'name']);
    }

    /** Nobody changes their own role, so no admin can lock themselves out. */
    private function ensureNotOwnRole(User $user, string $role): void
    {
        if ($user->id === auth()->id() && ! $user->hasRole($role)) {
            throw ValidationException::withMessages(['role' => 'You cannot change your own role.']);
        }
    }
}
