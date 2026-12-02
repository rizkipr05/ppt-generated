<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SoapRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SoapRecord>
 */
class SoapRecordFactory extends Factory
{
    public function definition(): array
    {
        $doctor = Doctor::factory()->create();

        return [
            'soap_code' => 'SOAP-' . now()->format('Ymd') . '-' . fake()->unique()->numerify('####'),
            'doctor_id' => $doctor->id,
            'patient_id' => Patient::factory(),
            'created_by' => $doctor->user_id,
            'exam_date' => fake()->dateTimeBetween('-14 days', 'now')->format('Y-m-d'),
            'department' => $doctor->department,
            'input_method' => SoapRecord::INPUT_MANUAL,
            'status' => SoapRecord::STATUS_DRAFT,
        ];
    }
}
