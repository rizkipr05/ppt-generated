<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        Role::query()->updateOrCreate(
            ['name' => Role::ADMIN],
            [
                'display_name' => 'Administrator Rumah Sakit',
                'description' => 'Mengelola pengguna, data dokter, pasien, template PPT, pengaturan AI/OCR, dan laporan sistem.',
            ]
        );

        Role::query()->updateOrCreate(
            ['name' => Role::DOKTER],
            [
                'display_name' => 'Dokter',
                'description' => 'Membuat SOAP, mengekstrak formulir OCR, mereview narasi AI, dan mengekspor PPT Morning Report.',
            ]
        );
    }
}
