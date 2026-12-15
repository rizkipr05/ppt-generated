<?php

namespace Database\Seeders;

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SoapAttachment;
use App\Models\SoapDetail;
use App\Models\SoapRecord;
use App\Models\SoapRevision;
use App\Services\AiSoapService;
use App\Services\PptGeneratorService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class PatientAndSoapSeeder extends Seeder
{
    public function run(): void
    {
        $drAndi = Doctor::query()->whereHas('user', fn ($q) => $q->where('email', 'dr.andi@rs-demo.local'))->first();
        $drRina = Doctor::query()->whereHas('user', fn ($q) => $q->where('email', 'dr.rina@rs-demo.local'))->first();

        if (! $drAndi || ! $drRina) {
            return;
        }

        $patientsData = [
            ['mrn' => 'RM-2026-0001', 'name' => 'Ny. Contoh Fiktif A', 'gender' => 'P', 'age' => 54, 'occupation' => 'Penjual Nasi (Warung)', 'blood' => 'O', 'allergy' => 'Disangkal'],
            ['mrn' => 'RM-2026-0002', 'name' => 'Tn. Ahmad Fauzi (Fiktif)', 'gender' => 'L', 'age' => 58, 'occupation' => 'Wiraswasta', 'blood' => 'A', 'allergy' => 'Alergi Penisilin'],
            ['mrn' => 'RM-2026-0003', 'name' => 'Tn. Hendra Wijaya (Fiktif)', 'gender' => 'L', 'age' => 63, 'occupation' => 'Pensiunan', 'blood' => 'B', 'allergy' => 'Tidak ada alergi tercatat'],
            ['mrn' => 'RM-2026-0004', 'name' => 'Ny. Dewi Lestari (Fiktif)', 'gender' => 'P', 'age' => 34, 'occupation' => 'Pegawai Swasta', 'blood' => 'AB', 'allergy' => 'Alergi Sulfa'],
            ['mrn' => 'RM-2026-0005', 'name' => 'Tn. Bambang Sutrisno (Fiktif)', 'gender' => 'L', 'age' => 51, 'occupation' => 'Karyawan', 'blood' => 'O', 'allergy' => 'Tidak ada alergi tercatat'],
        ];

        $patients = [];
        foreach ($patientsData as $p) {
            $patients[] = Patient::query()->updateOrCreate(
                ['medical_record_number' => $p['mrn']],
                [
                    'full_name' => $p['name'],
                    'gender' => $p['gender'],
                    'date_of_birth' => now()->subYears($p['age'])->format('Y-m-d'),
                    'age' => $p['age'],
                    'phone' => '08130000'.rand(1000, 9999),
                    'address' => 'Jl. Contoh Fiktif No. '.rand(10, 99).', Kota Medika',
                    'occupation' => $p['occupation'],
                    'blood_type' => $p['blood'],
                    'allergies_note' => $p['allergy'],
                    'created_by' => $drAndi->user_id,
                ]
            );
        }

        $cases = [
            [
                'code' => 'SOAP-2026-0001',
                'doctor' => $drAndi,
                'patient' => $patients[0],
                'days_ago' => 2,
                'department' => 'IGD dan Safir',
                'target_status' => SoapRecord::STATUS_PPT_GENERATED,
                'attach_sample_images' => true,
                'detail' => [
                    'anamnesis_type' => 'Autoanamnesis',
                    'chief_complaint' => 'Lemas seluruh badan',
                    'history_of_present_illness' => "• Pasien mengeluh lemas seluruh badan selama 3 hari yang semakin parah dan mengganggu aktivitas harian.\n• Pasien mengeluhkan gemetar, pusing, sesak, mual muntah selama 2 hari, serta sering BAK terutama malam hari (3-4 kali).",
                    'past_medical_history' => "• HT (-)\n• DM (+) tidak kontrol rutin sejak 1 bulan terakhir",
                    'family_history' => '• Ibu riwayat penyakit jantung',
                    'medication_history' => '• Pasien lupa nama obat sebelumnya',
                    'allergy_history' => 'Disangkal',
                    'social_history' => 'Merokok (-), alkohol (-), tinggal bersama suami dan anak.',
                    'general_condition' => 'Lemah',
                    'gcs' => '456',
                    'blood_pressure' => '105/79',
                    'heart_rate' => '119',
                    'temperature' => '37.0',
                    'respiratory_rate' => '22',
                    'oxygen_saturation' => '98',
                    'exam_head_neck' => "•   A/I/C/D : -/-/-/+\n•   Pembesaran kelenjar tiroid D/S: -/-\n•   Deviasi trakea : -",
                    'exam_thorax' => "•   Cor\n    ○   I : Abnormalitas dinding dada (-), ictus cordis tidak nampak\n    ○   P : Ictus cordis tidak teraba\n    ○   P : Pembesaran batas jantung (-)\n    ○   A : S1/S2 tunggal, murmur (-), gallop (-)\n•   Pulmo\n    ○   I : Gerak dinding dada simetris, retraksi intercostal (-)\n    ○   P : Fremitus raba sama D/S, gerak nafas dada sama\n    ○   P : Sonor (+/+)\n    ○   A : Vesikuler (+/+), Rhonchi (-/-), Wheezing (-/-)",
                    'exam_abdomen' => "•   I : Distended (-), simetris (+), scar (-)\n•   A : Bising usus (+) normal\n•   P : Undulasi (-), shifting dullness (-)\n•   P : Redup (-), massa (-), hepatomegaly (-), splenomegaly (-), nyeri tekan epigastrium (-)",
                    'exam_extremities' => "•   Turgor kulit normal\n•   Ekstremitas atas: Akral hangat kering merah, CRT <2 detik, edema (-/-)\n•   Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)",
                    'physical_examination' => 'Keadaan umum lemah, GCS 456, terdapat gambaran lesi kulit tinea pada area paha.',
                    'lab_blood' => "Darah Lengkap: Hematokrit 34.3 (L), Trombosit 478 (H), MCV 74.7 (L)\nKimia Darah: GDA >600 mg/dL (HH), Kalium 2.7 mmol/L (L), Natrium 120 mmol/L (L)",
                    'lab_urine' => 'Glukosa 4+, Protein 1+, Leukosit 3+, Bakteriuria (+), Jamur (+)',
                    'ekg_findings' => "• HR: 99 kali/menit\n• Rhythm: Irama sinus\n• Axis: -16° (deviasi aksis kiri ringan)\n• PR 180 ms, QRS 94 ms, QTc 454 ms",
                    'cxr_findings' => "• Airway: Trachea di tengah\n• Cor: Ukuran dan bentuk normal\n• Pulmo: Tidak tampak infiltrat, sinus phrenicocostalis tajam\n• Kesan: Normal tak tampak kelainan",
                    'supporting_examination' => 'Hiperglikemia berat (>600 mg/dL), hiponatremia (120 mmol/L), hipokalemia (2.7 mmol/L), dugaan ISK.',
                    'diagnosis' => 'DM Hiperglikemia',
                    'secondary_diagnoses' => "Infeksi Saluran Kemih (ISK)\nHipokalemia\nHiponatremia",
                    'complication_diagnoses' => 'Tinea corporis',
                    'differential_diagnosis' => 'Ketoasidosis Diabetikum (DKA), HHS',
                    'medical_problems' => '1. Hiperglikemia berat (GDA >600 mg/dL) | 2. Hipokalemia (2.7) | 3. Hiponatremia (120) | 4. Dugaan ISK',
                    'temporary_problem_list' => "1. Hiperglikemia berat (GDA >600 mg/dL)\n2. Hipokalemia (K 2,7 mmol/L)\n3. Hiponatremia (Na 120 mmol/L)\n4. Mual dan muntah\n5. Poliuria dan polidipsia",
                    'permanent_problem_list' => "DM Hiperglikemi\nISK\nHiponatremi\nHipokalemia\nTinea",
                    'diagnostic_plan' => "• GDA serial\n• BGA & Keton darah\n• Osmolalitas serum\n• Kultur urin & Urinalisis ulang",
                    'therapy' => "• IV NaCl 0,9% 500 mL\n• Koreksi kalium sebelum pemberian insulin drip\n• IV Levofloxacin 1x750 mg",
                    'medication_plan' => "• IV RL 1000cc/24 jam + KCl 25 mEq\n• KSR 3x1 tab\n• Kapsul garam 6 gram/hari\n• Ketoconazole 2% cream",
                    'monitoring_plan' => "• TD, Nadi, Napas, Status mental\n• Asupan cairan dan urin tiap 1-4 jam\n• Evaluasi respon koreksi kalium & natrium",
                    'education' => "• Edukasi kepatuhan obat dan nutrisi DM\n• Menjaga hygiene genitalia eksterna dan area kulit tetap kering",
                    'follow_up_plan' => 'Evaluasi GDA & elektrolit serial di ruang rawat inap Safir.',
                ],
            ],
            [
                'code' => 'SOAP-2026-0002',
                'doctor' => $drAndi,
                'patient' => $patients[1],
                'days_ago' => 1,
                'department' => 'Penyakit Dalam',
                'target_status' => SoapRecord::STATUS_WAITING_REVIEW,
                'attach_sample_images' => false,
                'detail' => [
                    'anamnesis_type' => 'Autoanamnesis',
                    'chief_complaint' => 'Demam tinggi mendadak sejak 4 hari disertai nyeri sendi dan mual.',
                    'history_of_present_illness' => 'Demam terus-menerus, nyeri retroorbital, bintik kemerahan pada lengan sejak kemarin.',
                    'past_medical_history' => 'Tidak ada riwayat penyakit kronis.',
                    'family_history' => 'Tidak ada.',
                    'medication_history' => 'Paracetamol 500 mg bila demam.',
                    'allergy_history' => 'Alergi Penisilin (ruam kulit).',
                    'social_history' => 'Merokok (-).',
                    'general_condition' => 'Tampak sakit sedang',
                    'gcs' => '456',
                    'blood_pressure' => '108/70',
                    'heart_rate' => '102',
                    'temperature' => '38.7',
                    'respiratory_rate' => '20',
                    'oxygen_saturation' => '98',
                    'exam_head_neck' => 'A/I/C/D: -/-/-/-',
                    'exam_thorax' => 'Cor/Pulmo dalam batas normal',
                    'exam_abdomen' => 'Nyeri tekan epigastrium ringan',
                    'exam_extremities' => 'Uji torniquet (+), akral hangat',
                    'physical_examination' => 'Compos mentis, uji torniquet (+), nyeri tekan epigastrium ringan.',
                    'lab_blood' => 'Trombosit 78.000/uL, Hematokrit 44%, NS1 Dengue Positif.',
                    'supporting_examination' => 'Trombositopenia dengan tanda hemokonsentrasi awal.',
                    'diagnosis' => 'Demam Berdarah Dengue (DBD) Grade I',
                    'secondary_diagnoses' => 'Dispepsia akut',
                    'differential_diagnosis' => 'Demam Tifoid, Chikungunya',
                    'medical_problems' => 'Trombositopenia dengan tanda hemokonsentrasi awal.',
                    'diagnostic_plan' => 'Serial darah lengkap (Hb, Ht, Trombosit) tiap 12 jam.',
                    'therapy' => 'Resusitasi cairan kristaloid RL sesuai berat badan (3 mL/kgBB/jam).',
                    'medication_plan' => 'Paracetamol 3x500 mg KP, Omeprazole IV 1x40 mg.',
                    'monitoring_plan' => 'Monitor balans cairan dan diuresis tiap 6 jam.',
                    'education' => 'Minum air cukup, pantau tanda perdarahan (mimisan/gusi berdarah).',
                    'follow_up_plan' => 'Monitor klinis & trombosit tiap 12 jam.',
                ],
            ],
            [
                'code' => 'SOAP-2026-0003',
                'doctor' => $drRina,
                'patient' => $patients[4],
                'days_ago' => 1,
                'department' => 'Kardiologi / ICCU',
                'target_status' => SoapRecord::STATUS_APPROVED,
                'attach_sample_images' => false,
                'detail' => [
                    'anamnesis_type' => 'Autoanamnesis',
                    'chief_complaint' => 'Nyeri dada kiri menjalar ke lengan kiri sejak 3 jam SMRS.',
                    'history_of_present_illness' => 'Nyeri seperti tertindih beban berat berlangsung > 20 menit disertai keringat dingin.',
                    'past_medical_history' => 'Hipertensi dan dislipidemia tidak rutin kontrol.',
                    'medication_history' => 'Tidak konsumsi obat rutin.',
                    'allergy_history' => 'Tidak ada alergi tercatat.',
                    'general_condition' => 'Tampak kesakitan',
                    'gcs' => '456',
                    'blood_pressure' => '156/94',
                    'heart_rate' => '96',
                    'temperature' => '36.8',
                    'respiratory_rate' => '22',
                    'oxygen_saturation' => '96',
                    'physical_examination' => 'S1-S2 reguler, tidak ada murmur/gallop, paru vesikuler tanpa ronki.',
                    'ekg_findings' => 'Depresi segmen ST pada sadapan V3-V6',
                    'supporting_examination' => 'Troponin I meningkat 1,4 ng/mL.',
                    'diagnosis' => 'Sindrom Koroner Akut (NSTEMI)',
                    'secondary_diagnoses' => 'Hipertensi Stage II',
                    'differential_diagnosis' => 'Unstable Angina Pectoris, Diseksi aorta',
                    'medical_problems' => 'Iskemia miokard akut non-ST elevasi.',
                    'diagnostic_plan' => 'Serial EKG dan Troponin, rencana angiografi koroner.',
                    'therapy' => 'Monitor ICCU kontinu, tirah baring total.',
                    'medication_plan' => 'Aspirin 320 mg loading lalu 1x80 mg, Clopidogrel 300 mg loading lalu 1x75 mg, Atorvastatin 1x40 mg.',
                    'monitoring_plan' => 'Evaluasi nyeri dada dan hemodinamik tiap jam di ICCU.',
                    'education' => 'Penjelasan kondisi jantung koroner dan pentingnya kepatuhan dual antiplatelet.',
                    'follow_up_plan' => 'Evaluasi berkala di ICCU.',
                ],
            ],
        ];

        $aiService = app(AiSoapService::class);
        $pptService = app(PptGeneratorService::class);

        foreach ($cases as $item) {
            $doctor = $item['doctor'];
            $soap = SoapRecord::query()->updateOrCreate(
                ['soap_code' => $item['code']],
                [
                    'doctor_id' => $doctor->id,
                    'patient_id' => $item['patient']->id,
                    'created_by' => $doctor->user_id,
                    'exam_date' => now()->subDays($item['days_ago'])->format('Y-m-d'),
                    'department' => $item['department'],
                    'input_method' => SoapRecord::INPUT_MANUAL,
                    'status' => SoapRecord::STATUS_DRAFT,
                ]
            );

            SoapDetail::query()->updateOrCreate(
                ['soap_record_id' => $soap->id],
                $item['detail']
            );

            if (! empty($item['attach_sample_images']) && $soap->attachments()->count() === 0 && function_exists('imagecreatetruecolor')) {
                $this->createSampleSlotImages($soap);
            }

            if ($soap->revisions()->count() === 0) {
                SoapRevision::query()->create([
                    'soap_record_id' => $soap->id,
                    'user_id' => $doctor->user_id,
                    'version_number' => 1,
                    'action' => 'created',
                    'original_snapshot' => $soap->detail->originalSnapshot(),
                    'notes' => 'Draft awal dibuat.',
                ]);
            }

            if ($item['target_status'] !== SoapRecord::STATUS_DRAFT && ! $soap->ai_generated_narrative) {
                $soap = $aiService->processSoapRecord($soap, $doctor->user, false, true);
            }

            if (in_array($item['target_status'], [SoapRecord::STATUS_APPROVED, SoapRecord::STATUS_PPT_GENERATED], true) && ! $soap->approved_at) {
                $soap->update([
                    'status' => SoapRecord::STATUS_APPROVED,
                    'approved_narrative' => $soap->ai_generated_narrative,
                    'approved_at' => now(),
                    'approved_by' => $doctor->user_id,
                ]);
            }

            if ($item['target_status'] === SoapRecord::STATUS_PPT_GENERATED && $soap->pptExports()->count() === 0) {
                $pptService->generateForSoapRecord($soap, $doctor->user);
            }
        }
    }

    protected function createSampleSlotImages(SoapRecord $soap): void
    {
        $slots = [
            'ekg_image' => ['name' => 'sample_ekg_igd.png', 'label' => 'SAMPLE EKG IGD (FIKTIF)'],
            'cxr_image' => ['name' => 'sample_cxr_igd.png', 'label' => 'SAMPLE CXR IGD (FIKTIF)'],
        ];

        foreach ($slots as $slotType => $info) {
            $relPath = "soap_attachments/{$soap->id}/{$info['name']}";
            $absPath = Storage::disk('local')->path($relPath);
            $dir = dirname($absPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            $img = imagecreatetruecolor(640, 440);
            $bg = imagecolorallocate($img, 245, 247, 250);
            $border = imagecolorallocate($img, 148, 163, 184);
            $textColor = imagecolorallocate($img, 30, 41, 59);
            imagefill($img, 0, 0, $bg);
            imagerectangle($img, 4, 4, 635, 435, $border);
            imagestring($img, 5, 190, 200, $info['label'], $textColor);
            imagepng($img, $absPath);
            imagedestroy($img);

            SoapAttachment::query()->create([
                'soap_record_id' => $soap->id,
                'uploaded_by' => $soap->created_by,
                'original_name' => $info['name'],
                'stored_path' => $relPath,
                'mime_type' => 'image/png',
                'file_size' => filesize($absPath) ?: 0,
                'attachment_type' => $slotType,
                'ocr_status' => 'not_applicable',
                'include_in_ppt' => true,
            ]);
        }
    }
}
