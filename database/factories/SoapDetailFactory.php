<?php

namespace Database\Factories;

use App\Models\SoapDetail;
use App\Models\SoapRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SoapDetail>
 */
class SoapDetailFactory extends Factory
{
    public function definition(): array
    {
        return [
            'soap_record_id' => SoapRecord::factory(),
            'chief_complaint' => 'Sesak napas memberat sejak 2 hari sebelum masuk rumah sakit.',
            'history_of_present_illness' => 'Pasien mengeluh sesak napas disertai batuk berdahak kekuningan sejak 4 hari lalu dan demam subfebris.',
            'past_medical_history' => 'Riwayat hipertensi terkontrol 5 tahun.',
            'medication_history' => 'Amlodipine 1x5 mg.',
            'allergy_history' => 'Tidak ada riwayat alergi obat maupun makanan.',
            'blood_pressure' => '138/86',
            'heart_rate' => '94',
            'temperature' => '37.8',
            'respiratory_rate' => '24',
            'oxygen_saturation' => '94',
            'physical_examination' => 'Kesadaran compos mentis (GCS E4V5M6). Paru: ronki basah halus pada basal paru kanan.',
            'supporting_examination' => 'Hb 12,8 g/dL, Leukosit 13.400/uL, Foto toraks PA: infiltrat basal paru kanan.',
            'diagnosis' => 'Pneumonia Komunitas (CAP) ringan-sedang; Hipertensi Stage I terkontrol.',
            'differential_diagnosis' => 'Bronkitis akut, Efusi pleura minimal.',
            'medical_problems' => 'Infeksi saluran napas bawah akut dengan desaturasi ringan.',
            'diagnostic_plan' => 'Cek kultur sputum, evaluasi prokalsitonin dan AGD bila sesak memberat.',
            'therapy' => 'Oksigen nasal kanul 2-3 L/menit target SpO2 >= 95%, hidrasi adekuat.',
            'medication_plan' => 'Ceftriaxone IV 1x2 g, Azithromycin PO 1x500 mg, Paracetamol 3x500 mg KP demam.',
            'education' => 'Edukasi pasien dan keluarga mengenai kepatuhan antibiotik, posisi semifowler, dan tanda bahaya sesak.',
            'follow_up_plan' => 'Evaluasi tanda vital tiap 6 jam dan klinis respirasi dalam 48 jam.',
        ];
    }
}
