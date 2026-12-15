<?php

namespace Tests\Feature;

use App\Models\PptTemplate;
use App\Models\User;
use App\Services\SystemSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiExamExtractionTest extends TestCase
{
    use RefreshDatabase;

    public function test_step_3_supporting_exams_renders_ai_only_without_manual_textareas(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();
        $template = PptTemplate::query()->firstOrFail();

        $this->actingAs($doctorUser)
            ->get(route('doctor.soap.create', ['template_id' => $template->id]))
            ->assertOk()
            ->assertSee('Baca Foto Penunjang dengan AI', false)
            ->assertSee('name="lab_blood_image"', false)
            ->assertSee('name="lab_urine_image"', false)
            ->assertSee('name="ekg_image"', false)
            ->assertSee('name="cxr_image"', false)
            ->assertDontSee('<textarea name="lab_blood"', false)
            ->assertDontSee('<textarea name="lab_urine"', false)
            ->assertDontSee('<textarea name="ekg_findings"', false)
            ->assertDontSee('<textarea name="cxr_findings"', false)
            ->assertDontSee('<textarea name="morning_report_structured[lab_chemistry_summary]"', false)
            ->assertDontSee('<input type="text" name="supporting_examination"', false);
    }

    public function test_extract_exams_endpoint_reads_all_four_exam_images_via_ai(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ocr_provider', 'gemini_vision');
        $settings->set('ocr_api_key', 'AIzaSyTestOcrKey');
        $settings->set('ocr_model', 'gemini-3.5-flash-lite');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'lab_blood' => ['Hematokrit 34.3 (L)', 'Trombosit 478 (H)'],
                                'lab_chemistry_summary' => "- GDA >600 (H)\n- Kalium 2.7 (L)",
                                'lab_blood_impression' => 'Hiperglikemia berat disertai hipokalemia.',
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'lab_urine' => "- Leukosit 8576.2 (H)\n- Glukosa 4+",
                                'lab_urine_impression' => 'Leukosituria dan glukosuria mengarah pada ISK.',
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'ekg_findings' => '- HR 99x/menit, irama sinus, axis normal',
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'cxr_findings' => '- Airway di tengah, cor & pulmo normal',
                            ]),
                        ]]],
                    ]],
                ], 200),
        ]);

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $response = $this->actingAs($doctorUser)
            ->post(route('doctor.soap.extract-exams'), [
                'lab_blood_image' => UploadedFile::fake()->image('lab_darah.png', 800, 1000),
                'lab_urine_image' => UploadedFile::fake()->image('lab_urine.png', 800, 1000),
                'ekg_image' => UploadedFile::fake()->image('ekg.png', 800, 600),
                'cxr_image' => UploadedFile::fake()->image('cxr.png', 800, 800),
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('fields.lab_blood', "Hematokrit 34.3 (L)\nTrombosit 478 (H)")
            ->assertJsonPath('fields.lab_chemistry_summary', "- GDA >600 (H)\n- Kalium 2.7 (L)")
            ->assertJsonPath('fields.lab_blood_impression', 'Hiperglikemia berat disertai hipokalemia.')
            ->assertJsonPath('fields.lab_urine', "- Leukosit 8576.2 (H)\n- Glukosa 4+")
            ->assertJsonPath('fields.lab_urine_impression', 'Leukosituria dan glukosuria mengarah pada ISK.')
            ->assertJsonPath('fields.ekg_findings', '- HR 99x/menit, irama sinus, axis normal')
            ->assertJsonPath('fields.cxr_findings', '- Airway di tengah, cor & pulmo normal');

        $supportingExam = (string) $response->json('fields.supporting_examination');
        $this->assertStringContainsString('Lab Darah: Hiperglikemia berat disertai hipokalemia.', $supportingExam);
        $this->assertStringContainsString('Urinalisa: Leukosituria dan glukosuria mengarah pada ISK.', $supportingExam);
    }

    public function test_extract_exams_endpoint_rejects_request_without_any_exam_image_with_422(): void
    {
        $this->seed();

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $this->actingAs($doctorUser)
            ->postJson(route('doctor.soap.extract-exams'), [])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_extract_exams_endpoint_returns_422_when_ai_ocr_cannot_extract_anything(): void
    {
        $this->seed();

        $settings = app(SystemSettingService::class);
        $settings->set('ocr_provider', 'gemini_vision');
        $settings->set('ocr_api_key', '');
        $settings->set('ai_api_key', '');

        $doctorUser = User::query()->where('email', 'dr.andi@rs-demo.local')->firstOrFail();

        $this->actingAs($doctorUser)
            ->post(route('doctor.soap.extract-exams'), [
                'lab_blood_image' => UploadedFile::fake()->image('lab_darah.png', 800, 1000),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }
}
