<?php

namespace Database\Factories;

use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Patient>
 */
class PatientFactory extends Factory
{
    public function definition(): array
    {
        $gender = fake()->randomElement(['L', 'P']);
        $dob = fake()->dateTimeBetween('-75 years', '-18 years');

        return [
            'medical_record_number' => 'RM-' . fake()->unique()->numerify('######'),
            'full_name' => fake()->name($gender === 'L' ? 'male' : 'female') . ' (Fiktif)',
            'gender' => $gender,
            'date_of_birth' => $dob->format('Y-m-d'),
            'age' => now()->diffInYears($dob),
            'phone' => '0815' . fake()->numerify('########'),
            'address' => fake()->address(),
            'blood_type' => fake()->randomElement(['A', 'B', 'AB', 'O']),
            'allergies_note' => fake()->randomElement(['Tidak ada alergi tercatat', 'Alergi Penisilin', 'Alergi Sulfa']),
        ];
    }
}
