<?php

namespace Tests\Unit;

use App\Services\AiSoapService;
use App\Services\AntigravityCliService;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class AiSoapServiceTest extends TestCase
{
    public function test_deterministic_fallback_preserves_vital_signs_and_flags_missing_fields(): void
    {
        /** @var AiSoapService $service */
        $service = app(AiSoapService::class);

        $result = $service->generateDeterministicFallback([
            'exam_date' => '2026-12-02',
            'department' => 'Penyakit Dalam',
            'doctor_name' => 'dr. Andi Pratama, Sp.PD',
            'patient' => [
                'full_name' => 'Ahmad Fauzi (Fiktif)',
                'medical_record_number' => 'RM-2026-0001',
                'gender_label' => 'Laki-laki',
                'age' => 58,
            ],
            'subjective' => [
                'chief_complaint' => 'Demam 3 hari disertai batuk',
                'history_of_present_illness' => '',
            ],
            'objective' => [
                'blood_pressure' => '135/85',
                'heart_rate' => '92',
                'temperature' => '38.4',
                'respiratory_rate' => '22',
                'oxygen_saturation' => '96',
                'physical_examination' => 'Ronki basah halus basal kanan',
                'supporting_examination' => '',
            ],
            'assessment' => [
                'diagnosis' => 'Suspek Pneumonia Komunitas',
            ],
            'planning' => [
                'therapy' => 'IVFD NaCl 0.9% 20 tpm',
            ],
        ]);

        $this->assertSame('fallback', $result['status']);
        $this->assertStringContainsString('135/85 mmHg', $result['objective']);
        $this->assertStringContainsString('38.4 °C', $result['objective']);
        $this->assertStringContainsString('Suspek Pneumonia Komunitas', $result['assessment']);
        $this->assertStringContainsString('[Belum terisi / perlu konfirmasi klinis]', $result['subjective']);
        $this->assertContains('Riwayat Penyakit Sekarang (S)', $result['missing_fields']);
        $this->assertContains('Pemeriksaan Penunjang (O)', $result['missing_fields']);
    }

    public function test_openai_integration_parses_structured_json_response(): void
    {
        config()->set('ai_soap.ai.provider', 'openai');
        config()->set('ai_soap.ai.api_key', 'sk-test-1234567890');
        config()->set('ai_soap.ai.endpoint', 'https://api.openai.com/v1/chat/completions');
        config()->set('ai_soap.ai.model', 'gpt-4o-mini');

        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'subjective' => 'Keluhan utama: Sesak napas sejak 2 hari.',
                            'objective' => 'TD 120/80 mmHg, Nadi 88 x/mnt.',
                            'assessment' => 'Asma bronkial eksaserbasi ringan.',
                            'planning' => 'Nebulisasi salbutamol.',
                            'morning_report_narrative' => 'Laporan Morning Report: Pasien datang dengan sesak napas.',
                            'missing_fields' => [],
                        ]),
                    ],
                ]],
                'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 80],
            ], 200),
        ]);

        /** @var AiSoapService $service */
        $service = app(AiSoapService::class);
        $result = $service->generateFromPayload([
            'department' => 'Paru',
            'patient' => ['full_name' => 'Pasien Fiktif'],
            'subjective' => ['chief_complaint' => 'Sesak napas'],
            'objective' => ['blood_pressure' => '120/80'],
            'assessment' => ['diagnosis' => 'Asma bronkial'],
            'planning' => ['therapy' => 'Nebulisasi'],
        ]);

        $this->assertSame('success', $result['status']);
        $this->assertSame('openai', $result['provider']);
        $this->assertSame('Laporan Morning Report: Pasien datang dengan sesak napas.', $result['morning_report_narrative']);
        $this->assertSame(120, $result['prompt_tokens']);
    }

    public function test_throws_clear_exception_when_ai_api_returns_error(): void
    {
        config()->set('ai_soap.ai.provider', 'openai');
        config()->set('ai_soap.ai.api_key', 'sk-invalid');
        config()->set('ai_soap.ai.endpoint', 'https://api.openai.com/v1/chat/completions');

        Http::fake([
            'api.openai.com/*' => Http::response(['error' => ['message' => 'Invalid API Key']], 401),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('LLM API gagal (HTTP 401)');

        /** @var AiSoapService $service */
        $service = app(AiSoapService::class);
        $service->generateFromPayload([
            'subjective' => ['chief_complaint' => 'Demam'],
        ]);
    }

    public function test_antigravity_provider_parses_cli_json_response(): void
    {
        config()->set('ai_soap.ai.provider', 'antigravity');
        config()->set('ai_soap.ai.model', 'default');

        $mockCli = Mockery::mock(AntigravityCliService::class);
        $mockCli->shouldReceive('isAvailable')->once()->andReturn(true);
        $mockCli->shouldReceive('prompt')->once()->andReturn([
            'output' => json_encode([
                'subjective' => 'Keluhan utama: Nyeri kepala.',
                'objective' => 'TD 130/80 mmHg.',
                'assessment' => 'Cephalgia.',
                'planning' => 'Analgetik oral.',
                'morning_report_narrative' => 'Morning Report Antigravity: Nyeri kepala terstruktur.',
                'missing_fields' => [],
            ]),
            'duration_ms' => 1200,
            'binary' => 'agy.exe',
        ]);
        $this->app->instance(AntigravityCliService::class, $mockCli);

        /** @var AiSoapService $service */
        $service = app(AiSoapService::class);
        $result = $service->generateFromPayload([
            'department' => 'Neurologi',
            'patient' => ['full_name' => 'Pasien Fiktif'],
            'subjective' => ['chief_complaint' => 'Nyeri kepala'],
            'objective' => ['blood_pressure' => '130/80'],
            'assessment' => ['diagnosis' => 'Cephalgia'],
            'planning' => ['therapy' => 'Analgetik'],
        ]);

        $this->assertSame('success', $result['status']);
        $this->assertSame('antigravity', $result['provider']);
        $this->assertSame('Morning Report Antigravity: Nyeri kepala terstruktur.', $result['morning_report_narrative']);
    }

    public function test_gemini_integration_parses_structured_json_response(): void
    {
        config()->set('ai_soap.ai.provider', 'gemini');
        config()->set('ai_soap.ai.api_key', 'AIzaSyTestGeminiKey12345');
        config()->set('ai_soap.ai.endpoint', 'https://api.openai.com/v1/chat/completions');
        config()->set('ai_soap.ai.model', 'default');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'subjective' => 'Keluhan utama: Nyeri dada kiri sejak 3 jam.',
                                'objective' => 'TD 140/90 mmHg, Nadi 96 x/mnt, SpO2 98%.',
                                'assessment' => 'Angina pektoris stabil.',
                                'planning' => 'EKG serial, ISDN 5 mg SL bila nyeri.',
                                'morning_report_narrative' => 'Laporan Morning Report Gemini: Pasien nyeri dada kiri.',
                                'missing_fields' => [],
                            ]),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 150,
                    'candidatesTokenCount' => 95,
                ],
            ], 200),
        ]);

        /** @var AiSoapService $service */
        $service = app(AiSoapService::class);
        $result = $service->generateFromPayload([
            'department' => 'Jantung',
            'patient' => ['full_name' => 'Pasien Fiktif'],
            'subjective' => ['chief_complaint' => 'Nyeri dada kiri'],
            'objective' => ['blood_pressure' => '140/90'],
            'assessment' => ['diagnosis' => 'Angina pektoris'],
            'planning' => ['therapy' => 'ISDN 5 mg'],
        ]);

        $this->assertSame('success', $result['status']);
        $this->assertSame('gemini', $result['provider']);
        $this->assertSame('gemini-3.5-flash-lite', $result['model']);
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent', $result['endpoint']);
        $this->assertSame('Laporan Morning Report Gemini: Pasien nyeri dada kiri.', $result['morning_report_narrative']);
        $this->assertSame(150, $result['prompt_tokens']);
        $this->assertSame(95, $result['completion_tokens']);

        Http::assertSent(function ($request) {
            return $request->hasHeader('x-goog-api-key', 'AIzaSyTestGeminiKey12345')
                && str_contains($request->url(), 'models/gemini-3.5-flash-lite:generateContent');
        });
    }

    public function test_expands_clinical_shorthand_into_professional_structured_morning_report(): void
    {
        /** @var AiSoapService $service */
        $service = app(AiSoapService::class);

        $result = $service->generateDeterministicFallback([
            'department' => 'IGD dan Safir',
            'patient' => ['full_name' => 'Ny. Contoh (Fiktif)', 'age' => 54],
            'subjective' => [
                'chief_complaint' => 'lemas seluruh badan 3hr',
                'history_of_present_illness' => 'os mengeluh lemas 3hr makin parah, gabisa jalan, bak malam 3-4x, bb turun 87 menjadi 53 dlm 6bln.',
                'past_medical_history' => 'gaada ht, dm tdk kontrol',
                'social_history' => 'tdk merokok, tinggal dgn anak dan suami',
            ],
            'objective' => [
                'blood_pressure' => '105/79',
                'heart_rate' => '119',
                'respiratory_rate' => '22',
                'temperature' => '37.0',
                'oxygen_saturation' => '98',
            ],
            'assessment' => ['diagnosis' => 'DM hiperglikemi'],
            'planning' => ['therapy' => 'IV NaCl 0,9% 500ml'],
        ]);

        $structured = $result['morning_report_structured'];
        $this->assertStringContainsString('tidak dapat', $structured['hpi']);
        $this->assertStringContainsString('buang air kecil (BAK)', $structured['hpi']);
        $this->assertStringContainsString('berat badan', $structured['hpi']);
        $this->assertStringContainsString('6 bulan', $structured['hpi']);
        $this->assertStringContainsString('1. Lemas seluruh badan 3 hari', $structured['temporary_problem_list']);
        $this->assertStringContainsString('DM hiperglikemi', $structured['permanent_problem_list']);
        $this->assertArrayNotHasKey('pmh', $structured);
        $this->assertArrayNotHasKey('social_history', $structured);
    }

    public function test_normalizes_gemini_array_structured_fields_to_clean_strings(): void
    {
        config()->set('ai_soap.ai.provider', 'gemini');
        config()->set('ai_soap.ai.api_key', 'AIzaSyTestGeminiKey12345');
        config()->set('ai_soap.ai.endpoint', 'https://api.openai.com/v1/chat/completions');
        config()->set('ai_soap.ai.model', 'gemini-3.5-flash-lite');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'subjective' => ['Keluhan utama sesak napas'],
                                'objective' => 'TD 130/80 mmHg',
                                'assessment' => 'Pneumonia',
                                'planning' => 'Antibiotik empiris',
                                'morning_report_narrative' => 'Narasi ringkas pasien pneumonia.',
                                'missing_fields' => [],
                                'morning_report_structured' => [
                                    'hpi' => ['Sesak napas sejak 2 hari.', 'Batuk berdahak kuning.'],
                                    'temporary_problem_list' => ['1. Sesak napas', '2. Batuk berdahak'],
                                    'permanent_problem_list' => [
                                        ['title' => 'Pneumonia Komunitas', 'points' => ['Demam', 'Rhonki +/+']],
                                    ],
                                ],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        /** @var AiSoapService $service */
        $service = app(AiSoapService::class);
        $result = $service->generateFromPayload([
            'department' => 'IGD',
            'patient' => ['full_name' => 'Pasien Uji'],
            'subjective' => ['chief_complaint' => 'Sesak napas'],
            'objective' => ['blood_pressure' => '130/80'],
            'assessment' => ['diagnosis' => 'Pneumonia'],
            'planning' => ['therapy' => 'Antibiotik'],
        ]);

        $this->assertSame('Keluhan utama sesak napas', $result['subjective']);
        $this->assertSame("Sesak napas sejak 2 hari.\nBatuk berdahak kuning.", $result['morning_report_structured']['hpi']);
        $this->assertSame("1. Sesak napas\n2. Batuk berdahak", $result['morning_report_structured']['temporary_problem_list']);
        $this->assertSame("Pneumonia Komunitas\n- Demam\n- Rhonki +/+", $result['morning_report_structured']['permanent_problem_list']);
    }
}
