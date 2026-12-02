<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Doctor\UpdateProfileRequest;
use App\Services\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(): View
    {
        $user = auth()->user();
        $doctor = $user->doctor;

        return view('doctor.profile.edit', compact('user', 'doctor'));
    }

    public function update(UpdateProfileRequest $request, ActivityLogService $activityLog): RedirectResponse
    {
        $user = auth()->user();
        $doctor = $user->doctor;
        $v = $request->validated();

        DB::transaction(function () use ($user, $doctor, $v): void {
            $user->update([
                'name' => $v['name'],
                'email' => $v['email'],
                'phone' => $v['phone'] ?? null,
            ]);

            $doctor?->update([
                'nip' => $v['nip'] ?? null,
                'str_number' => $v['str_number'] ?? null,
                'sip_number' => $v['sip_number'] ?? null,
                'specialization' => $v['specialization'],
                'department' => $v['department'],
                'title_prefix' => $v['title_prefix'] ?? null,
                'title_suffix' => $v['title_suffix'] ?? null,
                'phone' => $v['phone'] ?? null,
            ]);
        });

        $activityLog->log('doctor.profile_updated', 'Dokter memperbarui profil akun.', $user);

        return back()->with('success', 'Profil dokter berhasil diperbarui.');
    }

    public function updatePassword(Request $request, ActivityLogService $activityLog): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = auth()->user();
        $user->update([
            'password' => Hash::make($request->input('password')),
        ]);

        $activityLog->log('doctor.password_updated', 'Dokter memperbarui kata sandi akun.', $user);

        return back()->with('success', 'Kata sandi berhasil diperbarui.');
    }
}
