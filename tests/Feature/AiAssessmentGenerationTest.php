<?php

namespace Tests\Feature;

use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\User;
use App\Services\SystemSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAssessmentGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_assessment_endpoint_derives_diagnosis_and_therapy_from_previous_steps_and_lab_results(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ai_provider', 'gemini');
        $settings->set('ai_api_key', 'AIzaSyTestAiKey');
        $settings->set('ai_model', 'gemini-3.5-flash-lite');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'subjective' => 'Pasien mengeluh lemas seluruh badan 3 hari disertai sering haus.',
                            'objective' => 'GDA >600 mg/dL, Kalium 2.7 mmol/L, leukosituria.',
                            'assessment' => 'DM Hiperglikemi dengan ISK dan Hipokalemia.',
                            'planning' => 'Rehidrasi NaCl 0,9%, koreksi kalium, antibiotik empiris.',
                            'morning_report_narrative' => 'Ringkasan Morning Report tersusun oleh AI.',
                            'missing_fields' => [],
                            'morning_report_structured' => [
                                'hpi' => 'Pasien mengeluh lemas seluruh badan sejak 3 hari.',
                                'temporary_problem_list' => "1. Hiperglikemia berat (GDA >600)\n2. Hipokalemia (K 2,7)\n3. Leukosituria",
                                'permanent_problem_list' => "DM Hiperglikemi\n- GDA >600\nISK\n- Leukosituria",
                                'dx_primary' => [
                                    'name' => 'DM Hiperglikemi',
                                    'pdx' => "- GDA serial\n- BGA",
                                    'ptx' => "- IV NaCl 0,9% 500ml\n- Insulin setelah koreksi K",
                                    'pmx' => '- TTV dan GDA berkala',
                                    'education' => '- Kepatuhan pengobatan diabetes',
                                ],
                                'dx_secondary_1' => [
                                    'name' => 'ISK',
                                    'pdx' => '- Kultur urin',
                                    'ptx' => '- IV Levofloxacin 1x750mg',
                                    'pmx' => '- Keluhan berkemih',
                                    'education' => '- Hygiene urogenital',
                                ],
                                'dx_complication' => [
                                    'name' => 'Tinea corporis',
                                    'pdx' => '- KOH 10%',
                                    'ptx' => '- Ketoconazole 2% cream',
                                    'pmx' => '- Evaluasi lesi kulit',
                                    'education' => '- Menjaga kulit tetap kering',
                                ],
                                'differential_diagnosis' => 'Ketoasidosis diabetikum',
                                'medication_plan' => 'KSR 3x1 tab PO',
                            ],
                        ]),
                    ]]],
                ]],
            ], 200),
        ]);

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $response = $this->actingAs($doctorUser)
            ->postJson(route('doctor.soap.generate-assessment'), [
                'patient_mode' => 'new',
                'new_patient_name' => 'Ny. Contoh Uji',
                'new_patient_mrn' => 'RM-9901',
                'new_patient_gender' => 'P',
                'new_patient_age' => 54,
                'exam_date' => now()->format('Y-m-d'),
                'department' => 'Penyakit Dalam',
                'chief_complaint' => 'Lemas seluruh badan sejak 3 hari',
                'blood_pressure' => '110/75',
                'heart_rate' => '112',
                'temperature' => '37.2',
                'lab_blood' => '- Hematokrit 34.3 (L)',
                'lab_urine' => '- Leukosit 8576.2 (H), Bakteri 51674.6 (H)',
                'ekg_findings' => '- Sinus takikardia HR 112x/menit',
                'cxr_findings' => '- Cor dan pulmo dalam batas normal',
                'morning_report_structured' => [
                    'lab_chemistry_summary' => '- GDA >600 (H), Kalium 2.7 (L)',
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('mode', 'success')
            ->assertJsonPath('assessment_planning.diagnosis', 'DM Hiperglikemi')
            ->assertJsonPath('assessment_planning.therapy', "- IV NaCl 0,9% 500ml\n- Insulin setelah koreksi K")
            ->assertJsonPath('assessment_planning.secondary_diagnoses', 'ISK')
            ->assertJsonPath('assessment_planning.complication_diagnoses', 'Tinea corporis')
            ->assertJsonPath('assessment_planning.differential_diagnosis', 'Ketoasidosis diabetikum')
            ->assertJsonPath('assessment_planning.medication_plan', 'KSR 3x1 tab PO')
            ->assertJsonPath('assessment_planning.dx_primary.name', 'DM Hiperglikemi')
            ->assertJsonPath('assessment_planning.dx_secondary_1.name', 'ISK')
            ->assertJsonPath('assessment_planning.dx_complication.name', 'Tinea corporis');
    }

    public function test_generate_assessment_endpoint_extracts_uploaded_lab_image_and_generates_ap(): void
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
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'lab_blood' => '- Hematokrit 33.1 (L)',
                                'lab_chemistry_summary' => '- GDA 640 mg/dL (H)',
                                'lab_blood_impression' => 'Hiperglikemia berat.',
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'subjective' => 'Lemas 2 hari.',
                                'objective' => 'GDA 640 mg/dL.',
                                'assessment' => 'DM Hiperglikemi.',
                                'planning' => 'Rehidrasi NaCl 0,9%.',
                                'morning_report_narrative' => 'Ringkasan kasus DM Hiperglikemi.',
                                'missing_fields' => [],
                                'morning_report_structured' => [
                                    'temporary_problem_list' => '1. Hiperglikemia berat (GDA 640 mg/dL)',
                                    'permanent_problem_list' => "DM Hiperglikemi\n- GDA 640 mg/dL",
                                    'dx_primary' => [
                                        'name' => 'DM Hiperglikemi',
                                        'pdx' => '- GDA serial',
                                        'ptx' => '- IV NaCl 0,9%',
                                        'pmx' => '- TTV & GDA',
                                        'education' => '- Kontrol gula darah',
                                    ],
                                ],
                            ]),
                        ]]],
                    ]],
                ], 200),
        ]);

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $response = $this->actingAs($doctorUser)
            ->post(route('doctor.soap.generate-assessment'), [
                'patient_mode' => 'new',
                'new_patient_name' => 'Pasien Lab Gambar',
                'chief_complaint' => 'Lemas sejak 2 hari',
                'lab_blood_image' => UploadedFile::fake()->image('lab_darah.png', 800, 1000),
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('extracted_exam_fields.lab_blood', '- Hematokrit 33.1 (L)')
            ->assertJsonPath('extracted_exam_fields.lab_chemistry_summary', '- GDA 640 mg/dL (H)')
            ->assertJsonPath('assessment_planning.diagnosis', 'DM Hiperglikemi');
    }

    public function test_generate_assessment_rejects_empty_clinical_input_with_422(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $this->actingAs($doctorUser)
            ->postJson(route('doctor.soap.generate-assessment'), [
                'patient_mode' => 'new',
                'new_patient_name' => 'Pasien Kosong',
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_storing_soap_without_step_4_inputs_auto_generates_diagnosis_and_therapy_and_renders_ai_only_step_4(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ai_provider', 'gemini');
        $settings->set('ai_api_key', 'AIzaSyTestAiKey');
        $settings->set('ai_model', 'gemini-3.5-flash-lite');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'subjective' => 'Pasien mengeluh lemas dan sering haus.',
                            'objective' => 'GDA >600 mg/dL, Leukosit urin meningkat.',
                            'assessment' => 'DM Hiperglikemi + ISK.',
                            'planning' => 'IV NaCl 0,9%, evaluasi insulin, antibiotik.',
                            'morning_report_narrative' => 'Laporan Morning Report otomatis AI.',
                            'missing_fields' => [],
                            'morning_report_structured' => [
                                'hpi' => 'Pasien mengeluh lemas sejak 3 hari disertai sering haus.',
                                'temporary_problem_list' => "1. Hiperglikemia berat\n2. Leukosituria",
                                'permanent_problem_list' => "DM Hiperglikemi\n- GDA >600\nISK\n- Leukosituria",
                                'dx_primary' => [
                                    'name' => 'DM Hiperglikemi',
                                    'pdx' => '- GDA serial',
                                    'ptx' => '- IV NaCl 0,9% 500ml',
                                    'pmx' => '- TTV & GDA serial',
                                    'education' => '- Kepatuhan diet & obat',
                                ],
                                'dx_secondary_1' => [
                                    'name' => 'ISK',
                                    'pdx' => '- Kultur urin',
                                    'ptx' => '- IV Levofloxacin 1x750mg',
                                    'pmx' => '- Urinalisis ulang',
                                    'education' => '- Cukup minum air putih',
                                ],
                                'dx_complication' => [
                                    'name' => 'Tinea corporis',
                                    'pdx' => '- KOH 10%',
                                    'ptx' => '- Ketoconazole 2% cream',
                                    'pmx' => '- Lesi kulit',
                                    'education' => '- Jaga kebersihan kulit',
                                ],
                            ],
                        ]),
                    ]]],
                ]],
            ], 200),
        ]);

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.create', ['template_id' => $template->id]))
            ->assertOk()
            ->assertSee('Generate Diagnosis & Terapi (AI)', false)
            ->assertDontSee('<textarea name="temporary_problem_list"', false)
            ->assertDontSee('<input type="text" name="diagnosis"', false);

        $response = $this->actingAs($doctorUser)
            ->post(route('doctor.soap.store'), [
                'patient_mode' => 'new',
                'new_patient_name' => 'Pasien Step 4 AI',
                'new_patient_mrn' => 'RM-STEP4-AI',
                'new_patient_gender' => 'P',
                'new_patient_age' => 52,
                'exam_date' => now()->format('Y-m-d'),
                'department' => 'Penyakit Dalam',
                'preferred_ppt_template_id' => $template->id,
                'input_method' => 'manual',
                'action' => 'process_ai',
                'chief_complaint' => 'Lemas dan sering haus 3 hari',
                'blood_pressure' => '110/70',
                'heart_rate' => '100',
                'lab_blood' => '- GDA >600 mg/dL (H)',
                'lab_urine' => '- Leukosit 3+ / Bakteri (+)',
            ]);

        $soap = SoapRecord::query()->with('detail')->latest('id')->firstOrFail();
        $response->assertRedirect(route('doctor.soap.review', $soap));

        $this->assertSame('DM Hiperglikemi', $soap->detail->diagnosis);
        $this->assertSame('- GDA serial', $soap->detail->diagnostic_plan);
        $this->assertSame('- IV NaCl 0,9% 500ml', $soap->detail->therapy);
        $this->assertSame('- TTV & GDA serial', $soap->detail->monitoring_plan);
        $this->assertSame('- Kepatuhan diet & obat', $soap->detail->education);
        $this->assertSame('ISK', $soap->detail->secondary_diagnoses);
        $this->assertSame('Tinea corporis', $soap->detail->complication_diagnoses);
        $this->assertSame('DM Hiperglikemi', data_get($soap->detail->morning_report_structured_json, 'dx_primary.name'));
        $this->assertSame('ISK', data_get($soap->detail->morning_report_structured_json, 'dx_secondary_1.name'));
    }
}
