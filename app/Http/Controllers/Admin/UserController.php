<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Doctor;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->input('search', ''));
        $roleFilter = (string) $request->input('role_id', '');
        $statusFilter = (string) $request->input('status', '');
        $sort = in_array($request->input('sort'), ['name', 'email', 'created_at', 'last_login_at'], true)
            ? $request->input('sort')
            : 'created_at';
        $direction = $request->input('direction') === 'asc' ? 'asc' : 'desc';

        $users = User::query()
            ->with(['role', 'doctor'])
            ->when($search !== '', fn ($q) => $q->where(function ($sub) use ($search) {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            }))
            ->when($roleFilter !== '', fn ($q) => $q->where('role_id', $roleFilter))
            ->when($statusFilter !== '', fn ($q) => $q->where('is_active', $statusFilter === 'active'))
            ->orderBy($sort, $direction)
            ->paginate(10)
            ->withQueryString();

        $roles = Role::query()->orderBy('display_name')->get();

        return view('admin.users.index', compact('users', 'roles', 'search', 'roleFilter', 'statusFilter', 'sort', 'direction'));
    }

    public function create(): View
    {
        $roles = Role::query()->orderBy('display_name')->get();

        return view('admin.users.create', compact('roles'));
    }

    public function store(StoreUserRequest $request, ActivityLogService $activityLog): RedirectResponse
    {
        $validated = $request->validated();

        $user = DB::transaction(function () use ($validated, $request): User {
            $user = User::query()->create([
                'role_id' => $validated['role_id'],
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'is_active' => $request->boolean('is_active', true),
                'password' => Hash::make($validated['password']),
            ]);

            $role = Role::query()->find($validated['role_id']);
            if ($role && $role->name === Role::DOKTER) {
                Doctor::query()->create([
                    'user_id' => $user->id,
                    'specialization' => $validated['specialization'] ?: 'Dokter Umum',
                    'department' => $validated['department'] ?: 'Poliklinik Umum',
                    'title_prefix' => $validated['title_prefix'] ?: 'dr.',
                    'title_suffix' => $validated['title_suffix'] ?: null,
                    'phone' => $validated['phone'] ?? null,
                    'is_active' => $user->is_active,
                ]);
            }

            return $user;
        });

        $activityLog->log('user.created', "Menambahkan pengguna baru: {$user->name} ({$user->email}).", $user);

        return redirect()->route('admin.users.index')->with('success', 'Pengguna berhasil ditambahkan.');
    }

    public function edit(User $user): View
    {
        $user->load(['role', 'doctor']);
        $roles = Role::query()->orderBy('display_name')->get();

        return view('admin.users.edit', compact('user', 'roles'));
    }

    public function update(UpdateUserRequest $request, User $user, ActivityLogService $activityLog): RedirectResponse
    {
        $validated = $request->validated();
        $isActive = $request->boolean('is_active');

        if ((int) $user->id === (int) auth()->id() && ! $isActive) {
            return back()->withErrors(['is_active' => 'Anda tidak dapat menonaktifkan akun Anda sendiri.']);
        }

        DB::transaction(function () use ($user, $validated, $isActive): void {
            $user->update([
                'role_id' => $validated['role_id'],
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'is_active' => $isActive,
            ]);

            $role = Role::query()->find($validated['role_id']);
            if ($role && $role->name === Role::DOKTER && ! $user->doctor) {
                Doctor::query()->create([
                    'user_id' => $user->id,
                    'specialization' => 'Dokter Umum',
                    'department' => 'Poliklinik Umum',
                    'title_prefix' => 'dr.',
                    'phone' => $user->phone,
                    'is_active' => $isActive,
                ]);
            } elseif ($user->doctor) {
                $user->doctor->update(['is_active' => $isActive]);
            }
        });

        $activityLog->log('user.updated', "Memperbarui data pengguna {$user->name}.", $user);

        return redirect()->route('admin.users.index')->with('success', 'Data pengguna berhasil diperbarui.');
    }

    public function toggleStatus(User $user, ActivityLogService $activityLog): RedirectResponse
    {
        if ((int) $user->id === (int) auth()->id()) {
            return back()->with('error', 'Anda tidak dapat menonaktifkan akun Anda sendiri.');
        }

        $newState = ! $user->is_active;
        $user->update(['is_active' => $newState]);
        if ($user->doctor) {
            $user->doctor->update(['is_active' => $newState]);
        }

        $statusLabel = $newState ? 'diaktifkan' : 'dinonaktifkan';
        $activityLog->log('user.status_toggled', "Akun {$user->name} {$statusLabel}.", $user);

        return back()->with('success', "Akun {$user->name} berhasil {$statusLabel}.");
    }

    public function resetPassword(Request $request, User $user, ActivityLogService $activityLog): RedirectResponse
    {
        $request->validate([
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user->update([
            'password' => Hash::make($request->input('new_password')),
        ]);

        $activityLog->log('user.password_reset', "Melakukan reset kata sandi untuk {$user->name}.", $user);

        return back()->with('success', "Kata sandi untuk {$user->name} berhasil direset.");
    }

    public function destroy(User $user, ActivityLogService $activityLog): RedirectResponse
    {
        if ((int) $user->id === (int) auth()->id()) {
            return back()->with('error', 'Anda tidak dapat menghapus akun yang sedang digunakan.');
        }

        $name = $user->name;
        $user->delete();
        $activityLog->log('user.deleted', "Menghapus pengguna {$name}.", $user);

        return redirect()->route('admin.users.index')->with('success', "Pengguna {$name} berhasil dihapus.");
    }
}
