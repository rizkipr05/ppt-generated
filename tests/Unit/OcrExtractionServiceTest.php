<?php

namespace Tests\Unit;

use App\Services\OcrExtractionService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OcrExtractionServiceTest extends TestCase
{
    public function test_parses_indonesian_soap_labels_accurately(): void
    {
        /** @var OcrExtractionService $ocr */
        $ocr = app(OcrExtractionService::class);

        $sample = <<<'TEXT'
Nama Pasien: Siti Aminah (Fiktif)
No RM: RM-2026-0002
Jenis Kelamin: Perempuan
Umur: 46 tahun
Ruangan: Penyakit Dalam
Keluhan Utama: Demam tinggi 4 hari
Tekanan Darah: 110/70
Nadi: 100
Suhu: 38.6
RR: 20
SpO2: 98
Pemeriksaan Fisik: Uji torniquet positif
Diagnosis: Demam Berdarah Dengue Grade I
Terapi: Resusitasi cairan RL 3 mL/kgBB/jam
TEXT;

        $fields = $ocr->parseSoapText($sample);

        $this->assertSame('Siti Aminah (Fiktif)', $fields['patient_name']);
        $this->assertSame('RM-2026-0002', $fields['medical_record_number']);
        $this->assertSame('P', $fields['gender']);
        $this->assertSame('46', $fields['age']);
        $this->assertSame('110/70', $fields['blood_pressure']);
        $this->assertSame('38.6', $fields['temperature']);
        $this->assertSame('Demam Berdarah Dengue Grade I', $fields['diagnosis']);
    }

    public function test_vision_ocr_extracts_fields_from_image_via_api(): void
    {
        config()->set('ai_soap.ocr.provider', 'ai_vision');
        config()->set('ai_soap.ocr.api_key', 'sk-vision-test');
        config()->set('ai_soap.ocr.endpoint', 'https://api.openai.com/v1/chat/completions');

        $tmpImage = tempnam(sys_get_temp_dir(), 'soap_').'.png';
        $img = imagecreatetruecolor(64, 64);
        imagepng($img, $tmpImage);
        imagedestroy($img);

        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'patient_name' => 'Dewi Lestari (Fiktif)',
                            'medical_record_number' => 'RM-2026-0004',
                            'chief_complaint' => 'Nyeri kepala hebat',
                            'blood_pressure' => '140/90',
                            'diagnosis' => 'Hipertensi Urgensi',
                        ]),
                    ],
                ]],
            ], 200),
        ]);

        try {
            /** @var OcrExtractionService $ocr */
            $ocr = app(OcrExtractionService::class);
            $result = $ocr->extractFromFile($tmpImage, 'image/png', 'soap_scan.png');

            $this->assertSame('success', $result['status']);
            $this->assertSame('api', $result['mode']);
            $this->assertSame('Dewi Lestari (Fiktif)', $result['fields']['patient_name']);
            $this->assertSame('Hipertensi Urgensi', $result['fields']['diagnosis']);
        } finally {
            @unlink($tmpImage);
        }
    }

    public function test_gemini_vision_ocr_extracts_fields_from_image_via_api(): void
    {
        config()->set('ai_soap.ocr.provider', 'gemini_vision');
        config()->set('ai_soap.ocr.api_key', 'AIzaSyTestGeminiVisionKey');
        config()->set('ai_soap.ocr.endpoint', '');
        config()->set('ai_soap.ocr.model', 'default');

        $tmpImage = tempnam(sys_get_temp_dir(), 'soap_gemini_').'.png';
        $img = imagecreatetruecolor(64, 64);
        imagepng($img, $tmpImage);
        imagedestroy($img);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'patient_name' => 'Budi Santoso (Fiktif)',
                                'medical_record_number' => 'RM-2026-0009',
                                'chief_complaint' => 'Batuk berdahak 5 hari',
                                'blood_pressure' => '125/80',
                                'diagnosis' => 'Bronkitis Akut',
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        try {
            /** @var OcrExtractionService $ocr */
            $ocr = app(OcrExtractionService::class);
            $result = $ocr->extractFromFile($tmpImage, 'image/png', 'soap_gemini.png');

            $this->assertSame('success', $result['status']);
            $this->assertSame('api', $result['mode']);
            $this->assertSame('gemini_vision', $result['provider']);
            $this->assertSame('Budi Santoso (Fiktif)', $result['fields']['patient_name']);
            $this->assertSame('Bronkitis Akut', $result['fields']['diagnosis']);

            Http::assertSent(function ($request) {
                return $request->hasHeader('x-goog-api-key', 'AIzaSyTestGeminiVisionKey')
                    && str_contains($request->url(), 'models/gemini-3.5-flash-lite:generateContent');
            });
        } finally {
            @unlink($tmpImage);
        }
    }
}
