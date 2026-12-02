<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Doctor>
 */
class DoctorFactory extends Factory
{
    public function definition(): array
    {
        $departments = ['Penyakit Dalam', 'Bedah Umum', 'Kardiologi', 'Pulmonologi', 'Neurologi', 'Anak'];
        $dept = fake()->randomElement($departments);

        return [
            'user_id' => User::factory()->doctor(),
            'nip' => fake()->unique()->numerify('198#######20######'),
            'str_number' => 'STR-' . fake()->numerify('########'),
            'sip_number' => 'SIP-' . fake()->numerify('######') . '/RS',
            'specialization' => 'Spesialis ' . $dept,
            'department' => $dept,
            'title_prefix' => 'dr.',
            'title_suffix' => 'Sp.PD',
            'phone' => '0813' . fake()->numerify('########'),
            'is_active' => true,
        ];
    }
}
