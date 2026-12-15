<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordValidationLocalizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_store_user_returns_indonesian_error_when_password_confirmation_does_not_match(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'admin@rs-demo.local')->firstOrFail();
        $dokterRole = Role::query()->where('name', Role::DOKTER)->firstOrFail();

        $response = $this->actingAs($admin)
            ->from(route('admin.users.create'))
            ->post(route('admin.users.store'), [
                'name' => 'Dr. Uji Validasi',
                'email' => 'uji.validasi@rs-demo.local',
                'role_id' => $dokterRole->id,
                'password' => 'Password123!',
                'password_confirmation' => 'Berbeda123!',
            ]);

        $response->assertRedirect(route('admin.users.create'));
        $response->assertSessionHasErrors([
            'password' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $followedResponse = $this->actingAs($admin)
            ->from(route('admin.users.create'))
            ->followingRedirects()
            ->post(route('admin.users.store'), [
                'name' => 'Dr. Uji Validasi',
                'email' => 'uji.validasi@rs-demo.local',
                'role_id' => $dokterRole->id,
                'password' => 'Password123!',
                'password_confirmation' => 'Berbeda123!',
            ]);

        $followedResponse->assertOk()
            ->assertSee('Validasi Input')
            ->assertSee('Konfirmasi kata sandi tidak cocok.')
            ->assertDontSee('The password field confirmation does not match.');
    }

    public function test_admin_store_user_creates_user_when_password_confirmation_matches(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'admin@rs-demo.local')->firstOrFail();
        $dokterRole = Role::query()->where('name', Role::DOKTER)->firstOrFail();

        $response = $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Dr. Uji Berhasil',
                'email' => 'uji.berhasil@rs-demo.local',
                'role_id' => $dokterRole->id,
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'title_prefix' => 'dr.',
                'title_suffix' => '',
                'specialization' => 'Penyakit Dalam',
                'department' => 'Penyakit Dalam',
                'is_active' => '1',
            ]);

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHasNoErrors();

        $createdUser = User::query()->where('email', 'uji.berhasil@rs-demo.local')->first();
        $this->assertNotNull($createdUser);
        $this->assertTrue(Hash::check('Password123!', $createdUser->password));
    }

    public function test_doctor_update_password_returns_indonesian_errors_for_mismatch_and_wrong_current_password(): void
    {
        $this->seed();

        $doctor = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $mismatchResponse = $this->actingAs($doctor)
            ->from(route('doctor.profile.edit'))
            ->put(route('doctor.profile.password'), [
                'current_password' => 'Dokter123!',
                'password' => 'PasswordBaru123!',
                'password_confirmation' => 'TidakCocok123!',
            ]);

        $mismatchResponse->assertRedirect(route('doctor.profile.edit'));
        $mismatchResponse->assertSessionHasErrors([
            'password' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $wrongCurrentResponse = $this->actingAs($doctor)
            ->from(route('doctor.profile.edit'))
            ->put(route('doctor.profile.password'), [
                'current_password' => 'SalahSaatIni123!',
                'password' => 'PasswordBaru123!',
                'password_confirmation' => 'PasswordBaru123!',
            ]);

        $wrongCurrentResponse->assertRedirect(route('doctor.profile.edit'));
        $wrongCurrentResponse->assertSessionHasErrors([
            'current_password' => 'Kata sandi saat ini tidak sesuai.',
        ]);

        $successResponse = $this->actingAs($doctor)
            ->from(route('doctor.profile.edit'))
            ->put(route('doctor.profile.password'), [
                'current_password' => 'Dokter123!',
                'password' => 'PasswordBaru123!',
                'password_confirmation' => 'PasswordBaru123!',
            ]);

        $successResponse->assertRedirect(route('doctor.profile.edit'));
        $successResponse->assertSessionHasNoErrors();
        $successResponse->assertSessionHas('success', 'Kata sandi berhasil diperbarui.');

        $doctor->refresh();
        $this->assertTrue(Hash::check('PasswordBaru123!', $doctor->password));
    }

    public function test_admin_reset_password_returns_indonesian_error_when_confirmation_does_not_match(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'admin@rs-demo.local')->firstOrFail();
        $doctor = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $response = $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.reset-password', $doctor), [
                'new_password' => 'ResetBaru123!',
                'new_password_confirmation' => 'TidakSama123!',
            ]);

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHasErrors([
            'new_password' => 'Konfirmasi kata sandi baru tidak cocok.',
        ]);
    }
}
