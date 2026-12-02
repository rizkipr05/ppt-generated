<?php

namespace Database\Seeders;

use App\Models\Doctor;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserAndDoctorSeeder extends Seeder
{
    public function run(): void
    {
        $adminRole = Role::query()->where('name', Role::ADMIN)->firstOrFail();
        $dokterRole = Role::query()->where('name', Role::DOKTER)->firstOrFail();

        User::query()->updateOrCreate(
            ['email' => 'admin@rs-demo.local'],
            [
                'role_id' => $adminRole->id,
                'name' => 'Administrator Sistem',
                'phone' => '081100001001',
                'is_active' => true,
                'email_verified_at' => now(),
                'password' => Hash::make('Admin123!'),
            ]
        );

        $doctors = [
            [
                'email' => 'dr.andi@rs-demo.local',
                'name' => 'Andi Pratama',
                'phone' => '081200002001',
                'nip' => '198405122011011004',
                'str_number' => 'STR-311140219840512',
                'sip_number' => 'SIP-440/1021/DINKES',
                'specialization' => 'Penyakit Dalam',
                'department' => 'Penyakit Dalam',
                'title_prefix' => 'dr.',
                'title_suffix' => 'Sp.PD',
            ],
            [
                'email' => 'dr.rina@rs-demo.local',
                'name' => 'Rina Kusuma',
                'phone' => '081200002002',
                'nip' => '198709212014022003',
                'str_number' => 'STR-312140219870921',
                'sip_number' => 'SIP-440/1098/DINKES',
                'specialization' => 'Jantung dan Pembuluh Darah',
                'department' => 'Kardiologi',
                'title_prefix' => 'dr.',
                'title_suffix' => 'Sp.JP',
            ],
        ];

        foreach ($doctors as $doc) {
            $user = User::query()->updateOrCreate(
                ['email' => $doc['email']],
                [
                    'role_id' => $dokterRole->id,
                    'name' => $doc['name'],
                    'phone' => $doc['phone'],
                    'is_active' => true,
                    'email_verified_at' => now(),
                    'password' => Hash::make('Dokter123!'),
                ]
            );

            Doctor::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'nip' => $doc['nip'],
                    'str_number' => $doc['str_number'],
                    'sip_number' => $doc['sip_number'],
                    'specialization' => $doc['specialization'],
                    'department' => $doc['department'],
                    'title_prefix' => $doc['title_prefix'],
                    'title_suffix' => $doc['title_suffix'],
                    'phone' => $doc['phone'],
                    'is_active' => true,
                ]
            );
        }
    }
}
