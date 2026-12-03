<?php

namespace Tests\Feature;

use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnamnesisIpdSoapTest extends TestCase
{
    use RefreshDatabase;

    public function test_parses_apple_notes_anamnesis_ipd_format_with_sacred_seven_and_checked_physical_exam(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $rawNotes = <<<'NOTES'
Anamnesis IPD 28/11
1. Nama: XXX
2. Usia: 52 tahun
3. No RM: XXXXXX
4. Alamat: Jl. Mawar 10
5. Agama: Islam
6. Pendidikan: SMP
7. Pekerjaan: cleaning service bagian lapangan
8. Keluhan Utama: sesak
○ onset: 1 minggu
○ lokasi: seluruh dada
○ kualitas: gabisa aktivitas
○ kuantitas: hanya sesak kalo buat tidur
○ kronologi: kontrol tanggal 21, ditawari hd tapi menolak dan dikasih obat
seumur hidup tapi pulang dan badan tambah bengkak
○ faktor (-) waktu duduk lebih enak
○ faktor (+) kalo tiduran
○ gejala lainnya kaki gabisa ditekuk, sesak kalo mau tidur, scrotum bengkak,
diare terus coklat sehari lebih dr 10 kali
9. Riwayat penyakit dahulu: diabet obat puskes metformin, darah tinggi gaada
hanya ada waktu rs
10. Riwayat RMS: 2 minggu kemarin opname
11. Riwayat peny keluarga: ibu diabet saja
12. Riwayat pengobatan: metformin
13. Riwayat alergi: disangkal
14. Riwayat sosial: rokok sehari 3 batang, ga alkohol
15. Pemeriksaan fisik
- Keadaan umum: lemah
- GCS: 456
- TTV
  1. TD: 155/90
  2. HR: 96
  3. RR: 28
  4. T: 36.7
  5. SpO2: 93
- Ekstremitas
○ Turgor kulit normal
○ Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
✓ Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (+/+)
scrotum bengkak
NOTES;

        $response = $this->actingAs($doctorUser)
            ->postJson(route('doctor.soap.parse-notes'), [
                'raw_notes' => $rawNotes,
            ]);

        $response->assertOk()->assertJsonPath('ok', true);

        $fields = $response->json('fields');
        $this->assertSame('', $fields['patient_name']);
        $this->assertSame('', $fields['medical_record_number']);
        $this->assertSame('52', $fields['age']);
        $this->assertSame('Islam', $fields['religion']);
        $this->assertSame('SMP', $fields['education_level']);
        $this->assertSame('cleaning service bagian lapangan', $fields['occupation']);
        $this->assertSame('Penyakit Dalam', $fields['department']);
        $this->assertSame('sesak', $fields['chief_complaint']);
        $this->assertSame('1 minggu', $fields['complaint_onset']);
        $this->assertSame('seluruh dada', $fields['complaint_location']);
        $this->assertSame('gabisa aktivitas', $fields['complaint_quality']);
        $this->assertSame('hanya sesak kalo buat tidur', $fields['complaint_quantity']);
        $this->assertStringContainsString('ditawari hd tapi menolak', $fields['complaint_chronology']);
        $this->assertStringContainsString('badan tambah bengkak', $fields['complaint_chronology']);
        $this->assertSame('waktu duduk lebih enak', $fields['relieving_factors']);
        $this->assertSame('kalo tiduran', $fields['aggravating_factors']);
        $this->assertStringContainsString('scrotum bengkak', $fields['associated_symptoms']);
        $this->assertStringContainsString('diare terus coklat', $fields['associated_symptoms']);
        $this->assertSame('2 minggu kemarin opname', $fields['hospitalization_history']);
        $this->assertSame('155/90', $fields['blood_pressure']);
        $this->assertSame('96', $fields['heart_rate']);
        $this->assertSame('28', $fields['respiratory_rate']);
        $this->assertSame('36.7', $fields['temperature']);
        $this->assertSame('93', $fields['oxygen_saturation']);
        $this->assertStringContainsString('Edema (+/+)', $fields['exam_extremities']);
        $this->assertStringContainsString('scrotum bengkak', $fields['exam_extremities']);
        $this->assertStringNotContainsString('Turgor kulit normal', $fields['exam_extremities']);
    }

    public function test_stores_anamnesis_ipd_soap_record_with_sacred_seven_and_checklist(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $checklist = [
            'aicd' => ['a' => true, 'i' => false, 'c' => false, 'd' => true],
            'headNeck' => ['Peningkatan JVP'],
            'thorax' => ['Cor : S1/S2 tunggal, murmur (-), gallop (-)'],
            'abdomen' => ['I: Distended (-)'],
            'extremities' => ['Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (+/+)'],
            'extremitiesExtra' => 'scrotum bengkak',
        ];

        $response = $this->actingAs($doctorUser)->post(route('doctor.soap.store'), [
            'patient_mode' => 'new',
            'new_patient_name' => 'Tn. Rahmat Hidayat (Fiktif)',
            'new_patient_mrn' => 'RM-IPD-0091',
            'new_patient_gender' => 'L',
            'new_patient_age' => 52,
            'new_patient_address' => 'Jl. Kenanga 12',
            'new_patient_religion' => 'Islam',
            'new_patient_education' => 'SMP',
            'new_patient_occupation' => 'cleaning service bagian lapangan',
            'exam_date' => '2026-11-28',
            'department' => 'Penyakit Dalam',
            'preferred_ppt_template_id' => $template->id,
            'input_method' => 'manual',
            'action' => 'process_ai',
            'anamnesis_type' => 'Autoanamnesis',
            'chief_complaint' => 'sesak',
            'complaint_onset' => '1 minggu',
            'complaint_location' => 'seluruh dada',
            'complaint_quality' => 'gabisa aktivitas',
            'complaint_quantity' => 'hanya sesak kalo buat tidur',
            'complaint_chronology' => 'ditawari HD tapi menolak dan badan tambah bengkak',
            'relieving_factors' => 'waktu duduk lebih enak',
            'aggravating_factors' => 'kalo tiduran',
            'associated_symptoms' => 'scrotum bengkak, oliguria',
            'past_medical_history' => 'DM dengan metformin',
            'hospitalization_history' => '2 minggu kemarin opname',
            'family_history' => 'ibu diabet saja',
            'medication_history' => 'metformin',
            'allergy_history' => 'disangkal',
            'social_history' => 'minuman manis kemasan',
            'general_condition' => 'Tampak sakit sedang',
            'gcs' => '456',
            'blood_pressure' => '155/90',
            'heart_rate' => '96',
            'respiratory_rate' => '28',
            'temperature' => '36.7',
            'oxygen_saturation' => '93',
            'exam_head_neck' => 'A/I/C/D: +/-/-/+, Peningkatan JVP (+)',
            'exam_thorax' => 'Cor : S1/S2 tunggal, murmur (-), gallop (-)',
            'exam_abdomen' => 'I: Distended (-)',
            'exam_extremities' => "Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (+/+)\nscrotum bengkak",
            'physical_exam_checklist' => json_encode($checklist),
            'diagnosis' => 'CKD Stage V + Overload Cairan',
            'therapy' => 'O2 nasal kanul, restriksi cairan, Furosemid IV',
        ]);

        $soap = SoapRecord::query()->with(['patient', 'detail'])->latest('id')->firstOrFail();
        $response->assertRedirect(route('doctor.soap.review', $soap));

        $this->assertSame('Islam', $soap->patient->religion);
        $this->assertSame('SMP', $soap->patient->education_level);
        $this->assertSame('cleaning service bagian lapangan', $soap->patient->occupation);
        $this->assertSame('1 minggu', $soap->detail->complaint_onset);
        $this->assertSame('2 minggu kemarin opname', $soap->detail->hospitalization_history);
        $this->assertStringContainsString('Onset: 1 minggu', (string) $soap->detail->history_of_present_illness);
        $this->assertStringContainsString('scrotum bengkak', (string) $soap->detail->physical_examination);
        $this->assertIsArray($soap->detail->physical_exam_checklist);
        $this->assertSame('scrotum bengkak', $soap->detail->physical_exam_checklist['extremitiesExtra']);

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.review', $soap))
            ->assertOk()
            ->assertSee('Riwayat RMS/MRS:')
            ->assertSee('2 minggu kemarin opname');

        // 1-klik Setujui & Buat PPTX sekaligus
        $this->actingAs($doctorUser)
            ->post(route('doctor.soap.review.approve', $soap), [
                'ai_generated_narrative' => (string) $soap->ai_generated_narrative,
                'ppt_template_id' => $template->id,
                'and_generate_ppt' => '1',
            ])
            ->assertRedirect(route('doctor.soap.review', $soap));

        $soap->refresh();
        $this->assertSame(SoapRecord::STATUS_PPT_GENERATED, $soap->status);
        $this->assertNotNull($soap->latestPptExport);
    }
}
