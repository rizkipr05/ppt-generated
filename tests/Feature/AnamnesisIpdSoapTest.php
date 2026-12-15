<?php

namespace Tests\Feature;

use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\User;
use App\Services\PptGeneratorService;
use App\Services\SystemSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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

    public function test_stores_complete_morning_report_structured_fields_and_preserves_them_in_ppt_placeholders(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $response = $this->actingAs($doctorUser)->post(route('doctor.soap.store'), [
            'patient_mode' => 'new',
            'new_patient_name' => 'Ny. Contoh Lengkap (Fiktif)',
            'new_patient_mrn' => 'RM-MR-015',
            'new_patient_gender' => 'P',
            'new_patient_age' => '54',
            'new_patient_occupation' => 'Penjual Nasi (Warung)',
            'exam_date' => '2026-11-23',
            'department' => 'IGD dan Safir',
            'preferred_ppt_template_id' => $template->id,
            'input_method' => 'manual',
            'action' => 'process_ai',
            'anamnesis_type' => 'Autoanamnesis',
            'chief_complaint' => 'Lemas seluruh badan',
            'lab_blood' => '- Hematokrit 34.3 (L)',
            'lab_urine' => '- Bakteri 51674.6 (H)',
            'temporary_problem_list' => "1. Hiperglikemia berat\n2. Hipokalemia",
            'permanent_problem_list' => "DM hiperglikemi\n- GDS > 600",
            'diagnosis' => 'DM hiperglikemi',
            'diagnostic_plan' => '- GDA serial',
            'therapy' => '- IV NaCl 0,9% 500ml',
            'monitoring_plan' => '- TD, Nadi, Nafas',
            'education' => '- Edukasi kontrol diabetes',
            'morning_report_structured' => [
                'lab_chemistry_summary' => '- GDA >600 (H)',
                'lab_blood_impression' => 'Hiperglikemia berat dan hipokalemia.',
                'lab_urine_impression' => 'Mengarah pada dugaan ISK.',
                'dx_secondary_1' => [
                    'name' => 'ISK',
                    'pdx' => '- Kultur urin',
                    'ptx' => '- IV Levofloxacin 1x750mg',
                    'pmx' => '- Status hidrasi',
                    'education' => '- Menjaga hygiene',
                ],
                'dx_secondary_2' => [
                    'name' => 'Hipokalemi',
                    'pdx' => '- EKG serial',
                    'ptx' => '- IV RL 1000cc/24 jam + KCl 25 mEq',
                    'pmx' => '- Evaluasi koreksi kalium',
                    'education' => '- Kepatuhan pengobatan',
                ],
                'dx_secondary_3' => [
                    'name' => 'Hiponatremi',
                    'pdx' => '- SE serial',
                    'ptx' => '- Kapsul garam 6 gram/hari',
                    'pmx' => '- Kesadaran dan gejala neurologis',
                    'education' => '- Kepatuhan pengobatan',
                ],
                'dx_complication' => [
                    'name' => 'Tinea',
                    'pdx' => '- Pemeriksaan KOH 10-20%',
                    'ptx' => '- Ketoconazole 2% cream',
                    'pmx' => '- Keluhan pasien',
                    'education' => '- Menjaga area kulit tetap kering',
                ],
            ],
        ]);

        $soap = SoapRecord::query()->with(['patient', 'detail'])->latest('id')->firstOrFail();
        $response->assertRedirect(route('doctor.soap.review', $soap));

        $this->assertSame('ISK; Hipokalemi; Hiponatremi', $soap->detail->secondary_diagnoses);
        $this->assertSame('Tinea', $soap->detail->complication_diagnoses);

        $placeholders = app(PptGeneratorService::class)->buildPlaceholdersForSoap($soap);
        $this->assertSame("1. Hiperglikemia berat\n2. Hipokalemia", $placeholders['temporary_problem_list']);
        $this->assertSame("DM hiperglikemi\n- GDS > 600", $placeholders['permanent_problem_list']);
        $this->assertSame('- GDA >600 (H)', $placeholders['lab_chemistry_summary']);
        $this->assertSame('Hiperglikemia berat dan hipokalemia.', $placeholders['lab_blood_impression']);
        $this->assertSame('Mengarah pada dugaan ISK.', $placeholders['lab_urine_impression']);
        $this->assertSame('ISK', $placeholders['dx_secondary_1_name']);
        $this->assertSame('- IV Levofloxacin 1x750mg', $placeholders['dx_secondary_1_ptx']);
        $this->assertSame('Hipokalemi', $placeholders['dx_secondary_2_name']);
        $this->assertSame('Hiponatremi', $placeholders['dx_secondary_3_name']);
        $this->assertSame('Tinea', $placeholders['dx_complication_name']);
        $this->assertSame('- Ketoconazole 2% cream', $placeholders['dx_complication_ptx']);
    }

    public function test_upload_generate_extracts_soap_screenshots_and_lab_images_then_polishes_with_ai(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ocr_provider', 'gemini_vision');
        $settings->set('ocr_api_key', '');
        $settings->set('ocr_model', 'gemini-3.5-flash-lite');
        $settings->set('ai_provider', 'gemini');
        $settings->set('ai_api_key', 'AIzaSyTestAiKey');
        $settings->set('ai_model', 'gemini-3.5-flash-lite');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                // 1. SOAP screenshot OCR
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'patient_name' => 'Ny. Contoh (Fiktif)',
                            'gender' => 'P',
                            'age' => '54',
                            'chief_complaint' => 'lemas 3hr',
                            'history_of_present_illness' => 'os mengeluh lemas 3hr gabisa jalan, bak malam 3-4x',
                            'diagnosis' => 'DM hiperglikemi',
                        ])]]],
                    ]],
                ], 200)
                // 2. Lab Darah image OCR
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'lab_blood' => "- Hematokrit 34.3 (L)\n- Trombosit 478 (H)",
                            'lab_chemistry_summary' => "- GDA >600 (HH)\n- Kalium 2.7 (L)",
                            'lab_blood_impression' => 'Hiperglikemia berat disertai hipokalemia.',
                        ])]]],
                    ]],
                ], 200)
                // 3. Lab Urinalisa image OCR
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'lab_urine' => "- Leukosit 3+ / 8576.2 (H)\n- Bakteri 51674.6 (H)",
                            'lab_urine_impression' => 'Leukosituria dan bakteriuria mengarah pada dugaan ISK.',
                        ])]]],
                    ]],
                ], 200)
                // 4. AI SOAP polishing & structured Morning Report generation
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'subjective' => 'Pasien mengeluh lemas seluruh badan selama 3 hari hingga tidak dapat berjalan, disertai nokturia 3–4 kali per malam.',
                            'objective' => 'Didapatkan hiperglikemia berat (GDA >600 mg/dL), hipokalemia (2,7 mmol/L), serta leukosituria dan bakteriuria.',
                            'assessment' => 'DM hiperglikemi dengan dugaan ISK dan hipokalemia.',
                            'planning' => 'Rehidrasi NaCl 0,9%, koreksi kalium, dan evaluasi insulin.',
                            'morning_report_narrative' => 'Morning Report: Ny. Contoh (54 tahun) datang dengan keluhan lemas 3 hari.',
                            'missing_fields' => [],
                            'morning_report_structured' => [
                                'chief_complaint' => 'Lemas seluruh badan sejak 3 hari',
                                'hpi' => "● Pasien mengeluh lemas seluruh badan selama 3 hari hingga tidak dapat berjalan.\n● Pasien mengalami buang air kecil malam hari sebanyak 3–4 kali.",
                                'temporary_problem_list' => "1. Lemas seluruh badan sejak 3 hari\n2. Hiperglikemia berat (GDA >600)\n3. Hipokalemia (K 2,7)",
                                'permanent_problem_list' => "DM hiperglikemi\n- GDA >600\nHipokalemia\n- Kalium 2,7",
                            ],
                        ])]]],
                    ]],
                ], 200),
        ]);

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $response = $this->actingAs($doctorUser)->post(route('doctor.soap.upload-generate'), [
            'soap_documents' => [UploadedFile::fake()->image('soap_screen.png', 800, 1200)],
            'lab_blood_image' => UploadedFile::fake()->image('lab_darah.png', 800, 1000),
            'lab_urine_image' => UploadedFile::fake()->image('lab_urine.png', 800, 1000),
            'preferred_ppt_template_id' => $template->id,
        ]);

        $soap = SoapRecord::query()->with(['patient', 'detail'])->latest('id')->firstOrFail();
        $response->assertRedirect(route('doctor.soap.review', $soap));

        $this->assertStringContainsString('Hematokrit 34.3 (L)', (string) $soap->detail->lab_blood);
        $this->assertStringContainsString('Leukosit 3+', (string) $soap->detail->lab_urine);

        $placeholders = app(PptGeneratorService::class)->buildPlaceholdersForSoap($soap);
        $this->assertSame('lemas 3hr', $placeholders['chief_complaint']);
        $this->assertStringContainsString('tidak dapat berjalan', $placeholders['hpi']);
        $this->assertStringContainsString('GDA >600 (HH)', $placeholders['lab_chemistry_summary']);
        $this->assertSame('Hiperglikemia berat disertai hipokalemia.', $placeholders['lab_blood_impression']);
        $this->assertSame('Leukosituria dan bakteriuria mengarah pada dugaan ISK.', $placeholders['lab_urine_impression']);
        $this->assertStringContainsString('1. Lemas seluruh badan sejak 3 hari', $placeholders['temporary_problem_list']);
        $this->assertStringContainsString('Hiperglikemia berat', $placeholders['temporary_problem_list']);
        $this->assertStringContainsString('DM hiperglikemi', $placeholders['permanent_problem_list']);
    }

    public function test_retries_and_falls_back_to_gemini_2_5_flash_on_503_for_lab_blood_image(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ocr_provider', 'gemini_vision');
        $settings->set('ocr_api_key', '');
        $settings->set('ocr_model', 'gemini-3.5-flash-lite');
        $settings->set('ai_provider', 'gemini');
        $settings->set('ai_api_key', 'AIzaSyTestAiKey');
        $settings->set('ai_model', 'gemini-3.5-flash-lite');

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::sequence()
                // 1. SOAP OCR succeeds on primary model
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'patient_name' => 'Tn. Uji 503',
                            'gender' => 'L',
                            'age' => '45',
                            'chief_complaint' => 'Sesak',
                            'history_of_present_illness' => 'Sesak 2 bulan',
                            'exam_thorax' => 'Pulmo: Rhonki +/+, Wheezing +/+',
                            'exam_abdomen' => 'Distended (-), Bising Usus (+) normal',
                        ])]]],
                    ]],
                ], 200)
                // 2-3. Lab Darah OCR returns 503 twice on primary model (triggers fallback to gemini-2.5-flash)
                ->push(['error' => ['code' => 503, 'message' => 'High demand']], 503)
                ->push(['error' => ['code' => 503, 'message' => 'High demand']], 503)
                // 4. AI SOAP polishing succeeds on primary model
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'subjective' => 'Pasien mengeluh sesak sejak 2 bulan.',
                            'objective' => 'Didapatkan rhonki dan wheezing bilateral.',
                            'assessment' => 'Observasi dyspnea.',
                            'planning' => 'Oksigenasi dan evaluasi lab.',
                            'morning_report_narrative' => 'Morning Report: Tn. Uji 503.',
                            'missing_fields' => [],
                            'morning_report_structured' => [
                                'hpi' => 'Pasien mengeluh sesak napas sejak 2 bulan yang lalu.',
                            ],
                        ])]]],
                    ]],
                ], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'lab_blood' => ['Hematokrit 32.1 (L)', 'Neutrofil 43.9 (L)'],
                        'lab_chemistry_summary' => ['pH 6.71 (L)', 'Glukosa Darah Acak 435 (H)'],
                        'lab_blood_impression' => 'Anemia mikrositik dan leukositosis. Pada analisa gas darah menunjukkan asidosis berat dan hiperglikemia.',
                    ])]]],
                ]],
            ], 200),
        ]);

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $response = $this->actingAs($doctorUser)->post(route('doctor.soap.upload-generate'), [
            'soap_documents' => [UploadedFile::fake()->image('soap_screen.png', 800, 1200)],
            'lab_blood_image' => UploadedFile::fake()->image('lab_darah.png', 800, 1000),
            'preferred_ppt_template_id' => $template->id,
        ]);

        $soap = SoapRecord::query()->with(['patient', 'detail', 'attachments'])->latest('id')->firstOrFail();
        $response->assertRedirect(route('doctor.soap.review', $soap));

        $labAttachment = $soap->attachments->firstWhere('attachment_type', 'lab_blood_image');
        $this->assertNotNull($labAttachment);
        $this->assertSame('completed', $labAttachment->ocr_status);
        $this->assertStringContainsString('Hematokrit 32.1 (L)', (string) $soap->detail->lab_blood);
        $this->assertStringContainsString('Neutrofil 43.9 (L)', (string) $soap->detail->lab_blood);

        $placeholders = app(PptGeneratorService::class)->buildPlaceholdersForSoap($soap);
        $this->assertStringContainsString('Hematokrit 32.1 (L)', $placeholders['lab_blood_summary']);
        $this->assertStringContainsString('Glukosa Darah Acak 435 (H)', $placeholders['lab_chemistry_summary']);
        $this->assertSame('Anemia mikrositik dan leukositosis. Pada analisa gas darah menunjukkan asidosis berat dan hiperglikemia.', $placeholders['lab_blood_impression']);
        $this->assertStringContainsString('Thorax → Rhonki +/+, Wheezing +/+', $placeholders['problem_id_objective_1']);
        $this->assertStringNotContainsString('Abdomen →', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('Lab darah: Anemia mikrositik dan leukositosis.', $placeholders['problem_id_objective_1']);
        $this->assertStringContainsString('Lab darah (lanjutan):', $placeholders['problem_id_objective_2']);
        $this->assertStringContainsString('Pada analisa gas darah menunjukkan asidosis berat dan hiperglikemia.', $placeholders['problem_id_objective_2']);
        $this->assertSame('', $placeholders['temporary_problem_list_2']);
        $this->assertSame('', $placeholders['permanent_problem_list_2']);
    }

    public function test_allows_custom_ppt_filename_before_generating_ppt_on_review_page(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        // 1. Create SOAP page does not show PPT filename field; it lives on Review right before generation
        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.create', ['template_id' => $template->id]))
            ->assertOk()
            ->assertDontSee('name="preferred_ppt_filename"', false);

        $response = $this->actingAs($doctorUser)->post(route('doctor.soap.store'), [
            'patient_mode' => 'new',
            'new_patient_name' => 'Tn. Budi Santoso (Fiktif)',
            'new_patient_mrn' => 'RM-CUSTOM-NAME-01',
            'new_patient_gender' => 'L',
            'new_patient_age' => 45,
            'exam_date' => '2026-12-09',
            'department' => 'IGD',
            'preferred_ppt_template_id' => $template->id,
            'input_method' => 'manual',
            'action' => 'process_ai',
            'chief_complaint' => 'Sesak napas sejak 2 hari',
            'diagnosis' => 'Pneumonia Komunitas',
            'therapy' => 'IV Levofloxacin 1x750mg',
        ]);

        $soap = SoapRecord::query()->with(['patient', 'detail'])->latest('id')->firstOrFail();
        $response->assertRedirect(route('doctor.soap.review', $soap));
        $this->assertNull($soap->preferred_ppt_filename);

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.review', $soap))
            ->assertOk()
            ->assertSee('name="ppt_file_name"', false);

        // 2. 1-click approve & generate PPTX sets custom filename & downloads cleanly
        $this->actingAs($doctorUser)
            ->post(route('doctor.soap.review.approve', $soap), [
                'ai_generated_narrative' => (string) $soap->ai_generated_narrative,
                'ppt_template_id' => $template->id,
                'ppt_file_name' => 'Morning Report Tn. Budi/IGD.pptx',
                'and_generate_ppt' => '1',
            ])
            ->assertRedirect(route('doctor.soap.review', $soap));

        $soap->refresh();
        $this->assertSame('Morning Report Tn. Budi IGD', $soap->preferred_ppt_filename);

        $firstExport = $soap->pptExports()->latest('id')->firstOrFail();
        $this->assertSame('Morning Report Tn. Budi IGD.pptx', $firstExport->file_name);
        $this->assertTrue(Storage::disk('local')->exists($firstExport->file_path));

        $downloadRes = $this->actingAs($doctorUser)
            ->get(route('files.ppt-exports.download', $firstExport));
        $downloadRes->assertOk();
        $this->assertStringContainsString(
            'Morning Report Tn. Budi IGD.pptx',
            (string) $downloadRes->headers->get('Content-Disposition')
        );

        // 3. Regenerate with a new custom filename via generate-ppt without overwriting first export
        $this->actingAs($doctorUser)
            ->post(route('doctor.soap.generate-ppt', $soap), [
                'ppt_template_id' => $template->id,
                'ppt_file_name' => 'Revisi Presentasi Paru',
            ])
            ->assertRedirect(route('doctor.soap.review', $soap));

        $soap->refresh();
        $secondExport = $soap->pptExports()->latest('id')->firstOrFail();
        $this->assertSame('Revisi Presentasi Paru', $soap->preferred_ppt_filename);
        $this->assertSame('Revisi Presentasi Paru.pptx', $secondExport->file_name);
        $this->assertNotSame($firstExport->file_path, $secondExport->file_path);
        $this->assertTrue(Storage::disk('local')->exists($firstExport->file_path));
        $this->assertTrue(Storage::disk('local')->exists($secondExport->file_path));

        // 4. Clearing ppt_file_name falls back to default MorningReport-{soap_code}-...pptx
        $this->actingAs($doctorUser)
            ->post(route('doctor.soap.generate-ppt', $soap), [
                'ppt_template_id' => $template->id,
                'ppt_file_name' => '',
            ])
            ->assertRedirect(route('doctor.soap.review', $soap));

        $soap->refresh();
        $thirdExport = $soap->pptExports()->latest('id')->firstOrFail();
        $this->assertNull($soap->preferred_ppt_filename);
        $this->assertStringStartsWith('MorningReport-'.$soap->soap_code.'-', $thirdExport->file_name);
        $this->assertStringEndsWith('.pptx', $thirdExport->file_name);
    }
}
