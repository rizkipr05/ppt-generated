<?php

namespace App\Services;

use App\Models\AiProcessingLog;
use App\Models\SoapRecord;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;

class OcrExtractionService
{
    public function __construct(
        protected SystemSettingService $settings,
        protected AntigravityCliService $antigravity,
    ) {}

    public function extractFromFile(
        string $absolutePath,
        string $mimeType,
        string $originalName,
        ?User $user = null,
        ?SoapRecord $soapRecord = null
    ): array {
        @set_time_limit(180);
        $startedAt = microtime(true);
        $ocrProvider = (string) $this->settings->get('ocr_provider', config('ai_soap.ocr.provider', 'antigravity'));
        $ocrModel = (string) $this->settings->get('ocr_model', config('ai_soap.ocr.model', 'default'));
        $ocrEndpoint = (string) $this->settings->get('ocr_endpoint', config('ai_soap.ocr.endpoint', ''));
        $apiKey = $this->settings->resolveSecret('ocr_api_key', 'ai_soap.ocr.api_key');

        if ($apiKey === '') {
            $apiKey = $this->settings->resolveSecret('ai_api_key', 'ai_soap.ai.api_key');
        }
        if ($ocrEndpoint === '') {
            $ocrEndpoint = (string) $this->settings->get('ai_endpoint', config('ai_soap.ai.endpoint', ''));
        }

        $fallbackEnabled = (bool) $this->settings->get('ai_fallback_enabled', config('ai_soap.ai.fallback_enabled', true));
        $isPdf = $mimeType === 'application/pdf' || str_ends_with(strtolower($originalName), '.pdf');

        try {
            $pdfText = $isPdf ? $this->extractTextFromPdf($absolutePath) : '';

            if ($ocrProvider === 'antigravity' && $this->antigravity->isAvailable()) {
                $result = $this->extractViaAntigravity(
                    model: $ocrModel,
                    absolutePath: $absolutePath,
                    isPdf: $isPdf,
                    pdfText: $pdfText,
                );

                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->recordLog([
                    'soap_record_id' => $soapRecord?->id,
                    'user_id' => $user?->id,
                    'process_type' => 'ocr_extraction',
                    'provider' => 'antigravity',
                    'model' => $ocrModel,
                    'endpoint' => 'antigravity-cli',
                    'status' => 'success',
                    'request_payload' => ['file' => $originalName, 'mime_type' => $mimeType],
                    'response_payload' => $result['fields'],
                    'duration_ms' => $durationMs,
                ]);

                return [
                    'status' => 'success',
                    'mode' => 'antigravity',
                    'provider' => 'antigravity',
                    'raw_text' => $result['raw_text'],
                    'fields' => $result['fields'],
                    'message' => 'Data formulir SOAP berhasil diekstrak oleh Antigravity AI. Harap periksa kembali setiap kolom sebelum disimpan.',
                ];
            }

            if ($apiKey !== '') {
                $result = $this->extractViaProvider(
                    provider: $ocrProvider,
                    model: $ocrModel,
                    endpoint: $ocrEndpoint,
                    apiKey: $apiKey,
                    absolutePath: $absolutePath,
                    mimeType: $mimeType,
                    isPdf: $isPdf,
                    pdfText: $pdfText,
                );

                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->recordLog([
                    'soap_record_id' => $soapRecord?->id,
                    'user_id' => $user?->id,
                    'process_type' => 'ocr_extraction',
                    'provider' => $ocrProvider,
                    'model' => $ocrModel,
                    'endpoint' => $ocrEndpoint,
                    'status' => 'success',
                    'request_payload' => ['file' => $originalName, 'mime_type' => $mimeType],
                    'response_payload' => $result['fields'],
                    'prompt_tokens' => $result['prompt_tokens'] ?? null,
                    'completion_tokens' => $result['completion_tokens'] ?? null,
                    'duration_ms' => $durationMs,
                ]);

                return [
                    'status' => 'success',
                    'mode' => 'api',
                    'provider' => $ocrProvider,
                    'raw_text' => $result['raw_text'],
                    'fields' => $result['fields'],
                    'message' => 'Data formulir SOAP berhasil diekstrak oleh AI Vision / OCR. Harap periksa kembali setiap kolom sebelum disimpan.',
                ];
            }

            if (! $fallbackEnabled) {
                throw new \RuntimeException('API Key OCR / AI Vision belum dikonfigurasi dan mode fallback dinonaktifkan.');
            }

            $fallback = $this->extractFallback($isPdf, $pdfText, $originalName);
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            $this->recordLog([
                'soap_record_id' => $soapRecord?->id,
                'user_id' => $user?->id,
                'process_type' => 'ocr_extraction',
                'provider' => $ocrProvider . ' (fallback)',
                'model' => 'local-parser',
                'endpoint' => null,
                'status' => 'fallback',
                'request_payload' => ['file' => $originalName, 'mime_type' => $mimeType],
                'response_payload' => $fallback['fields'],
                'duration_ms' => $durationMs,
            ]);

            return $fallback;
        } catch (Throwable $e) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->recordLog([
                'soap_record_id' => $soapRecord?->id,
                'user_id' => $user?->id,
                'process_type' => 'ocr_extraction',
                'provider' => $ocrProvider,
                'model' => $ocrModel,
                'endpoint' => $ocrEndpoint,
                'status' => 'failed',
                'request_payload' => ['file' => $originalName, 'mime_type' => $mimeType],
                'error_message' => $e->getMessage(),
                'duration_ms' => $durationMs,
            ]);

            throw $e;
        }
    }

    public function parseSoapText(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        $extract = static function (array $labels) use ($normalized): string {
            $pattern = '/^(?:' . implode('|', $labels) . ')\s*[:\-]\s*(.+)$/im';
            if (preg_match($pattern, $normalized, $matches)) {
                return trim($matches[1]);
            }

            return '';
        };

        $genderRaw = strtolower($extract(['Jenis Kelamin', 'Gender', 'Sex', 'JK']));
        $gender = '';
        if (str_contains($genderRaw, 'p') || str_contains($genderRaw, 'wanita') || str_contains($genderRaw, 'perempuan')) {
            $gender = 'P';
        } elseif (str_contains($genderRaw, 'l') || str_contains($genderRaw, 'pria') || str_contains($genderRaw, 'laki')) {
            $gender = 'L';
        }

        return [
            'patient_name' => $extract(['Nama Pasien', 'Nama', 'Patient Name']),
            'medical_record_number' => $extract(['No\.?\s*RM', 'Nomor Rekam Medis', 'Rekam Medis', 'RM', 'MRN']),
            'gender' => $gender,
            'age' => preg_replace('/\D+/', '', $extract(['Umur', 'Usia', 'Age'])),
            'address' => $extract(['Alamat', 'Address']),
            'occupation' => $extract(['Pekerjaan', 'Occupation']),
            'exam_date' => $this->normalizeDate($extract(['Tanggal Pemeriksaan', 'Tanggal MRS', 'Tanggal', 'Exam Date'])),
            'department' => $extract(['Ruangan', 'Unit Pelayanan', 'Unit', 'Poli', 'Departemen']),
            'chief_complaint' => $extract(['Keluhan Utama', 'KU', 'Chief Complaint', 'S\s*\(Keluhan\)', 'Subjective']),
            'history_of_present_illness' => $extract(['Riwayat Penyakit Sekarang', 'RPS', 'HPI']),
            'past_medical_history' => $extract(['Riwayat Penyakit Dahulu', 'RPD', 'PMH']),
            'family_history' => $extract(['Riwayat Penyakit Keluarga', 'RPK']),
            'medication_history' => $extract(['Riwayat Pengobatan', 'RPO', 'Riwayat Obat']),
            'allergy_history' => $extract(['Riwayat Alergi', 'R\.?\s*Alergi', 'Alergi']),
            'social_history' => $extract(['Riwayat Sosial', 'R\.?\s*Sosial']),
            'general_condition' => $extract(['Keadaan Umum']),
            'gcs' => $extract(['GCS']),
            'blood_pressure' => $extract(['Tekanan Darah', 'TD', 'BP']),
            'heart_rate' => preg_replace('/[^\d\.]/', '', $extract(['Nadi', 'Denyut Nadi', 'HR'])),
            'temperature' => preg_replace('/[^\d\.,]/', '', $extract(['Suhu Tubuh', 'Suhu', 'Temp'])),
            'respiratory_rate' => preg_replace('/[^\d\.]/', '', $extract(['Respiratory Rate', 'RR', 'Laju Napas'])),
            'oxygen_saturation' => preg_replace('/[^\d\.]/', '', $extract(['Saturasi Oksigen', 'SpO2', 'Sat O2'])),
            'physical_examination' => $extract(['Pemeriksaan Fisik', 'PF', 'Physical Exam', 'Objective']),
            'exam_head_neck' => $extract(['Kepala\s*\/\s*Leher', 'Kepala']),
            'exam_thorax' => $extract(['Thorax', 'Cor', 'Pulmo']),
            'exam_abdomen' => $extract(['Abdomen']),
            'exam_extremities' => $extract(['Ekstremitas']),
            'supporting_examination' => $extract(['Pemeriksaan Penunjang', 'Penunjang', 'Lab', 'Radiologi']),
            'lab_blood' => $extract(['Lab Darah', 'Darah Lengkap', 'Kimia Darah']),
            'lab_urine' => $extract(['Lab Urine', 'Urinalisa']),
            'ekg_findings' => $extract(['Pemeriksaan EKG', 'EKG']),
            'cxr_findings' => $extract(['Pemeriksaan CXR', 'CXR', 'Foto Toraks']),
            'diagnosis' => $extract(['Dx Utama', 'Diagnosis Kerja', 'Diagnosis', 'Diagnosa', 'Assessment']),
            'secondary_diagnoses' => $extract(['Dx Sekunder', 'Diagnosis Sekunder']),
            'complication_diagnoses' => $extract(['Dx Komplikasi', 'Komplikasi']),
            'differential_diagnosis' => $extract(['Diagnosis Banding', 'DD']),
            'medical_problems' => $extract(['Masalah Medis', 'Problem Medis']),
            'diagnostic_plan' => $extract(['Rencana Pemeriksaan', 'Diagnosis \(Pdx\)', 'Pdx', 'Diagnostic Plan']),
            'therapy' => $extract(['Terapi \(Ptx\)', 'Terapi', 'Ptx', 'Tatalaksana', 'Therapy', 'Planning']),
            'medication_plan' => $extract(['Pengobatan', 'Terapi Obat', 'Resep']),
            'monitoring_plan' => $extract(['Monitoring \(Pmx\)', 'Monitoring', 'Pmx']),
            'education' => $extract(['Edukasi', 'Education']),
            'follow_up_plan' => $extract(['Rencana Tindak Lanjut', 'Follow Up', 'Kontrol']),
        ];
    }

    protected function extractTextFromPdf(string $absolutePath): string
    {
        try {
            $parser = new PdfParser();
            $pdf = $parser->parseFile($absolutePath);

            return trim($pdf->getText());
        } catch (Throwable) {
            return '';
        }
    }

    protected function extractViaAntigravity(
        string $model,
        string $absolutePath,
        bool $isPdf,
        string $pdfText
    ): array {
        $instruction = <<<'PROMPT'
Ekstrak formulir SOAP medis dari dokumen berikut dan kembalikan HANYA JSON valid tanpa teks tambahan dengan key berikut (isi "" jika tidak tercantum, jangan mengarang):
{
  "patient_name": "", "medical_record_number": "", "gender": "L atau P", "age": "",
  "address": "", "occupation": "", "exam_date": "YYYY-MM-DD", "department": "",
  "chief_complaint": "", "history_of_present_illness": "", "past_medical_history": "",
  "family_history": "", "medication_history": "", "allergy_history": "", "social_history": "",
  "general_condition": "", "gcs": "", "blood_pressure": "", "heart_rate": "",
  "temperature": "", "respiratory_rate": "", "oxygen_saturation": "",
  "physical_examination": "", "exam_head_neck": "", "exam_thorax": "", "exam_abdomen": "",
  "exam_extremities": "", "supporting_examination": "", "lab_blood": "", "lab_urine": "",
  "ekg_findings": "", "cxr_findings": "", "diagnosis": "", "secondary_diagnoses": "",
  "complication_diagnoses": "", "differential_diagnosis": "", "medical_problems": "",
  "diagnostic_plan": "", "therapy": "", "medication_plan": "", "monitoring_plan": "",
  "education": "", "follow_up_plan": ""
}
PROMPT;

        $timeout = (int) config('ai_soap.ocr.timeout', 120);

        if ($isPdf && $pdfText !== '') {
            $res = $this->antigravity->prompt($instruction . "\n\nTeks dokumen PDF:\n" . $pdfText, $model, null, $timeout);

            return [
                'raw_text' => $pdfText,
                'fields' => $this->decodeJsonFields($res['output']),
            ];
        }

        $res = $this->antigravity->prompt(
            $instruction . "\n\nBaca file formulir medis di path: {$absolutePath}",
            $model,
            dirname($absolutePath),
            $timeout
        );

        return [
            'raw_text' => $res['output'],
            'fields' => $this->decodeJsonFields($res['output']),
        ];
    }

    protected function extractViaProvider(
        string $provider,
        string $model,
        string $endpoint,
        string $apiKey,
        string $absolutePath,
        string $mimeType,
        bool $isPdf,
        string $pdfText
    ): array {
        $instruction = <<<'PROMPT'
Ekstrak formulir SOAP medis dari dokumen berikut dan kembalikan HANYA JSON valid dengan key persis berikut (isi string kosong "" jika tidak tertulis pada dokumen, jangan mengarang data):
{
  "patient_name": "",
  "medical_record_number": "",
  "gender": "L atau P",
  "age": "",
  "exam_date": "YYYY-MM-DD jika ada",
  "department": "",
  "chief_complaint": "",
  "history_of_present_illness": "",
  "past_medical_history": "",
  "medication_history": "",
  "allergy_history": "",
  "blood_pressure": "",
  "heart_rate": "",
  "temperature": "",
  "respiratory_rate": "",
  "oxygen_saturation": "",
  "physical_examination": "",
  "supporting_examination": "",
  "diagnosis": "",
  "differential_diagnosis": "",
  "medical_problems": "",
  "diagnostic_plan": "",
  "therapy": "",
  "medication_plan": "",
  "education": "",
  "follow_up_plan": ""
}
PROMPT;

        $timeout = (int) config('ai_soap.ocr.timeout', 60);

        if ($provider === 'custom_ocr' && $endpoint !== '') {
            $response = Http::timeout($timeout)
                ->withToken($apiKey)
                ->attach('file', fopen($absolutePath, 'rb'), basename($absolutePath))
                ->post($endpoint);

            if (! $response->successful()) {
                throw new \RuntimeException('Custom OCR API error: HTTP ' . $response->status());
            }

            $json = $response->json();
            $rawText = (string) ($json['text'] ?? $json['raw_text'] ?? '');
            $fields = is_array($json['fields'] ?? null) ? $json['fields'] : $this->parseSoapText($rawText);

            return [
                'raw_text' => $rawText,
                'fields' => $fields,
            ];
        }

        if ($provider === 'gemini_vision') {
            $base64 = base64_encode((string) file_get_contents($absolutePath));
            $geminiUrl = $endpoint !== '' && str_contains($endpoint, 'generativelanguage')
                ? $endpoint
                : "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

            $parts = [['text' => $instruction]];
            if ($isPdf && $pdfText !== '') {
                $parts[] = ['text' => "Teks PDF formulir:\n" . $pdfText];
            } else {
                $parts[] = [
                    'inlineData' => [
                        'mimeType' => $mimeType,
                        'data' => $base64,
                    ],
                ];
            }

            $response = Http::timeout($timeout)->post($geminiUrl, [
                'contents' => [['parts' => $parts]],
                'generationConfig' => ['temperature' => 0.1],
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Gemini Vision API error: HTTP ' . $response->status() . ' - ' . $response->body());
            }

            $content = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');

            return [
                'raw_text' => $pdfText !== '' ? $pdfText : $content,
                'fields' => $this->decodeJsonFields($content),
            ];
        }

        // Default: OpenAI / OpenAI-compatible Vision API
        $targetEndpoint = $endpoint !== '' ? $endpoint : 'https://api.openai.com/v1/chat/completions';
        $messages = [];

        if ($isPdf && $pdfText !== '') {
            $messages[] = [
                'role' => 'user',
                'content' => $instruction . "\n\nTeks dokumen PDF:\n" . $pdfText,
            ];
        } else {
            if ($isPdf) {
                throw new \RuntimeException('PDF hasil scan tanpa layer teks memerlukan Gemini Vision atau konversi ke gambar JPG/PNG untuk OpenAI Vision.');
            }
            $base64 = base64_encode((string) file_get_contents($absolutePath));
            $messages[] = [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $instruction],
                    ['type' => 'image_url', 'image_url' => ['url' => "data:{$mimeType};base64,{$base64}"]],
                ],
            ];
        }

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->post($targetEndpoint, [
                'model' => $model,
                'temperature' => 0.1,
                'response_format' => ['type' => 'json_object'],
                'messages' => $messages,
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('AI Vision OCR error: HTTP ' . $response->status() . ' - ' . $response->body());
        }

        $payload = $response->json();
        $content = (string) data_get($payload, 'choices.0.message.content', '');

        return [
            'raw_text' => $pdfText !== '' ? $pdfText : $content,
            'fields' => $this->decodeJsonFields($content),
            'prompt_tokens' => data_get($payload, 'usage.prompt_tokens'),
            'completion_tokens' => data_get($payload, 'usage.completion_tokens'),
        ];
    }

    protected function extractFallback(bool $isPdf, string $pdfText, string $originalName): array
    {
        if ($isPdf && $pdfText !== '') {
            $parsed = $this->parseSoapText($pdfText);

            return [
                'status' => 'fallback',
                'mode' => 'fallback',
                'provider' => 'pdf-local-parser',
                'raw_text' => $pdfText,
                'fields' => $parsed,
                'message' => 'Teks PDF berhasil dibaca secara lokal (mode fallback tanpa API Key OCR). Mohon verifikasi dan lengkapi kolom sebelum menyimpan.',
            ];
        }

        $sampleText = implode("\n", [
            'Nama Pasien: Budi Santoso (Contoh Ekstraksi Simulasi)',
            'No RM: RM-009911',
            'Jenis Kelamin: L',
            'Umur: 52',
            'Ruangan: IGD / Penyakit Dalam',
            'Keluhan Utama: Nyeri ulu hati disertai mual sejak 1 hari SMRS.',
            'Riwayat Penyakit Sekarang: Nyeri terasa perih, membaik sementara setelah makan, disertai kembung.',
            'Riwayat Penyakit Dahulu: Dispepsia berulang sejak 2 tahun lalu.',
            'Riwayat Alergi: Tidak ada alergi obat diketahui.',
            'Tekanan Darah: 125/80',
            'Nadi: 84',
            'Suhu: 36.7',
            'RR: 20',
            'SpO2: 98',
            'Pemeriksaan Fisik: Compos mentis, nyeri tekan epigastrium (+), bising usus normal.',
            'Diagnosis: Sindrom Dispepsia Akut.',
            'Terapi: IVFD RL 20 tpm, Omeprazole IV 1x40 mg.',
            'Edukasi: Hindari makanan pedas/asam dan evaluasi keluhan.',
        ]);

        return [
            'status' => 'fallback',
            'mode' => 'fallback',
            'provider' => 'simulation-fallback',
            'raw_text' => "[Mode Simulasi Lokal untuk {$originalName} karena OCR/AI Vision API Key belum diisi]\n\n" . $sampleText,
            'fields' => $this->parseSoapText($sampleText),
            'message' => 'OCR API Key belum dikonfigurasi. Sistem menampilkan contoh hasil ekstraksi simulasi agar alur review dokter tetap dapat diuji. Harap sunting sesuai formulir asli.',
        ];
    }

    protected function decodeJsonFields(string $content): array
    {
        $cleaned = trim($content);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $cleaned, $m)) {
            $cleaned = $m[1];
        }

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        return $this->parseSoapText($content);
    }

    protected function normalizeDate(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return \Carbon\Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable) {
            return '';
        }
    }

    protected function recordLog(array $data): void
    {
        try {
            AiProcessingLog::query()->create($data);
        } catch (Throwable) {
            // Abaikan saat DB belum tersedia di unit test
        }
    }
}
