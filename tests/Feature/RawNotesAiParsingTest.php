<?php

namespace Tests\Feature;

use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\User;
use App\Services\SystemSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RawNotesAiParsingTest extends TestCase
{
    use RefreshDatabase;

    public function test_notes_tab_renders_four_exam_photo_upload_slots(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.create', ['template_id' => $template->id]))
            ->assertOk()
            ->assertSee('x-ref="notesLabBlood"', false)
            ->assertSee('x-ref="notesLabUrine"', false)
            ->assertSee('x-ref="notesEkg"', false)
            ->assertSee('x-ref="notesCxr"', false)
            ->assertSee('1. Lab Darah Lengkap &amp; Kimia Darah', false)
            ->assertSee('2. Lab Urinalisa', false)
            ->assertSee('3. Pemeriksaan EKG IGD', false)
            ->assertSee('4. Pemeriksaan CXR IGD', false)
            ->assertDontSee("setTab('ocr')", false)
            ->assertDontSee('Upload Foto Catatan SOAP', false);
    }

    public function test_manual_and_notes_tabs_render_distinct_example_presets(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.create', ['template_id' => $template->id]))
            ->assertOk()
            ->assertSee('Contoh Input Manual:', false)
            ->assertSee("fillManualPreset('manualDmComplete')", false)
            ->assertSee("fillManualPreset('manualPneumonia')", false)
            ->assertSee("fillManualPreset('manualAcs')", false)
            ->assertSee('Contoh Tempel Catatan HP:', false)
            ->assertSee("loadNotesSample('notesShort')", false)
            ->assertSee("loadNotesSample('notesConsciousness')", false)
            ->assertSee("loadNotesSample('notesEdema')", false)
            ->assertSee("loadNotesSample('notesHemoptysis')", false)
            ->assertDontSee('fillPresetCase(', false)
            ->assertDontSee('loadSampleCaseText(', false);
    }

    public function test_parse_notes_extracts_short_freeform_notes_without_ai_key(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ai_provider', 'gemini');
        $settings->set('ai_api_key', '');

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $response = $this->actingAs($doctorUser)
            ->postJson(route('doctor.soap.parse-notes'), [
                'raw_notes' => 'nama rizki umur 19 keluhan mual riwayat maag alergi tidak ada',
            ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('mode', 'fallback')
            ->assertJsonPath('fields.patient_name', 'Rizki')
            ->assertJsonPath('fields.age', '19')
            ->assertJsonPath('fields.chief_complaint', 'Mual');

        $fields = $response->json('fields');
        $this->assertStringContainsStringIgnoringCase('maag', (string) ($fields['past_medical_history'] ?? ''));
        $this->assertStringContainsStringIgnoringCase('disangkal', (string) ($fields['allergy_history'] ?? ''));
        $this->assertStringContainsString('Pasien datang dengan keluhan utama mual', (string) ($fields['history_of_present_illness'] ?? ''));
    }

    public function test_parse_notes_polishes_short_notes_via_ai_and_extracts_uploaded_lab_photo(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ocr_provider', 'gemini_vision');
        $settings->set('ocr_api_key', 'AIzaSyTestOcrKey');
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
                                'lab_blood' => '- Hematokrit 35.0 (L)',
                                'lab_chemistry_summary' => '- Elektrolit dalam batas normal',
                                'lab_blood_impression' => 'Penurunan hematokrit ringan.',
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'patient_name' => 'Rizki',
                                'age' => '19',
                                'chief_complaint' => 'Mual',
                                'history_of_present_illness' => 'Pasien datang dengan keluhan utama mual yang dirasakan mengganggu asupan oral.',
                                'past_medical_history' => 'Riwayat gastritis / maag.',
                                'allergy_history' => 'Riwayat alergi obat dan makanan disangkal.',
                                'temporary_problem_list' => "1. Mual\n2. Penurunan hematokrit ringan",
                                'permanent_problem_list' => "Observasi Dispepsia / Gastritis\n- Keluhan mual\n- Riwayat maag",
                                'diagnosis' => 'Suspek Gastritis / Dispepsia',
                                'diagnostic_plan' => '- Evaluasi darah lengkap serial',
                                'therapy' => "- IVFD cairan kristaloid bila asupan oral kurang\n- Antiemetik & PPI sesuai indikasi klinis",
                                'monitoring_plan' => '- Keluhan mual muntah, asupan oral, dan TTV',
                                'education' => '- Edukasi pola makan teratur porsi kecil namun sering',
                            ]),
                        ]]],
                    ]],
                ], 200),
        ]);

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $response = $this->actingAs($doctorUser)
            ->post(route('doctor.soap.parse-notes'), [
                'raw_notes' => 'nama rizki umur 19 keluhan mual riwayat maag',
                'lab_blood_image' => UploadedFile::fake()->image('lab_darah.png', 800, 1000),
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('mode', 'ai')
            ->assertJsonPath('extracted_exam_fields.lab_blood', '- Hematokrit 35.0 (L)')
            ->assertJsonPath('fields.patient_name', 'Rizki')
            ->assertJsonPath('fields.age', '19')
            ->assertJsonPath('fields.chief_complaint', 'Mual')
            ->assertJsonPath('fields.history_of_present_illness', 'Pasien datang dengan keluhan utama mual yang dirasakan mengganggu asupan oral.')
            ->assertJsonPath('fields.diagnosis', 'Suspek Gastritis / Dispepsia')
            ->assertJsonPath('fields.therapy', "- IVFD cairan kristaloid bila asupan oral kurang\n- Antiemetik & PPI sesuai indikasi klinis");
    }

    public function test_parse_notes_handles_unlabeled_freeform_short_message_without_ai_key(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ai_provider', 'gemini');
        $settings->set('ai_api_key', '');

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $response = $this->actingAs($doctorUser)
            ->postJson(route('doctor.soap.parse-notes'), [
                'raw_notes' => 'mual muntah sejak pagi, nyeri ulu hati, riwayat maag',
            ]);

        $response->assertOk()
            ->assertJsonPath('ok', true);

        $fields = $response->json('fields');
        $this->assertNotEmpty($fields['chief_complaint'] ?? null);
        $this->assertStringContainsStringIgnoringCase('mual muntah', (string) ($fields['chief_complaint'] ?? ''));
        $this->assertStringContainsString('Pasien datang dengan keluhan', (string) ($fields['history_of_present_illness'] ?? ''));
        $this->assertStringContainsStringIgnoringCase('maag', (string) ($fields['past_medical_history'] ?? ''));
    }

    public function test_short_freeform_message_generates_soap_and_pptx_end_to_end(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ai_provider', 'gemini');
        $settings->set('ai_api_key', '');

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $parseResponse = $this->actingAs($doctorUser)
            ->postJson(route('doctor.soap.parse-notes'), [
                'raw_notes' => 'pasien datang mual muntah sejak pagi, lemas, riwayat maag',
            ]);

        $parseResponse->assertOk()->assertJsonPath('ok', true);
        $fields = $parseResponse->json('fields');

        $storePayload = array_merge($fields, [
            'patient_mode' => 'new',
            'new_patient_name' => $fields['patient_name'] ?: 'Pasien Anamnesis IPD',
            'new_patient_mrn' => $fields['medical_record_number'] ?: 'RM-AUTO-01',
            'new_patient_gender' => $fields['gender'] ?: 'L',
            'new_patient_age' => $fields['age'] ?: null,
            'exam_date' => now()->format('Y-m-d'),
            'department' => $fields['department'] ?: 'Penyakit Dalam',
            'preferred_ppt_template_id' => $template->id,
            'input_method' => 'manual',
            'action' => 'process_ai',
        ]);

        $storeResponse = $this->actingAs($doctorUser)
            ->post(route('doctor.soap.store'), $storePayload);

        $soap = SoapRecord::query()->with(['detail'])->latest('id')->firstOrFail();
        $storeResponse->assertRedirect(route('doctor.soap.review', $soap));

        $this->assertNotEmpty($soap->ai_generated_narrative);
        $this->assertNotEmpty($soap->detail?->chief_complaint);
        $this->assertNotEmpty($soap->detail?->history_of_present_illness);
        $this->assertNotEmpty($soap->detail?->diagnosis);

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
        Storage::disk('local')->assertExists($soap->latestPptExport->file_path);
    }
}
