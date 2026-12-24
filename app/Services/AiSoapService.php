<?php

namespace App\Services;

use App\Models\AiProcessingLog;
use App\Models\SoapRecord;
use App\Models\SoapRevision;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiSoapService
{
    public function __construct(
        protected SystemSettingService $settings,
        protected ActivityLogService $activityLog,
        protected AntigravityCliService $antigravity,
    ) {}

    public function processSoapRecord(SoapRecord $soapRecord, User $actor, bool $isRegenerate = false, bool $forceFallback = false): SoapRecord
    {
        $soapRecord->loadMissing(['patient', 'doctor.user', 'detail']);
        $detail = $soapRecord->detail;

        if (! $detail) {
            throw new \RuntimeException('Detail data klinis SOAP belum tersedia.');
        }

        $soapRecord->update([
            'status' => SoapRecord::STATUS_PROCESSING,
            'failure_reason' => null,
        ]);

        $payload = $this->buildClinicalPayload($soapRecord);
        $fallbackEnabled = (bool) $this->settings->get('ai_fallback_enabled', config('ai_soap.ai.fallback_enabled', true));
        $fallbackNotice = null;

        try {
            if ($forceFallback) {
                $result = $this->generateDeterministicFallback($payload);
            } else {
                try {
                    $result = $this->generateFromPayload($payload);
                } catch (Throwable $aiError) {
                    if (! $fallbackEnabled) {
                        throw $aiError;
                    }

                    $fallbackNotice = $aiError->getMessage();
                    $result = $this->generateDeterministicFallback($payload);
                    $result['provider'] = 'clinical-formatter-fallback (auto)';
                }
            }

            return DB::transaction(function () use ($soapRecord, $detail, $actor, $result, $payload, $isRegenerate, $fallbackNotice): SoapRecord {
                $mergedStructured = $this->mergeWithExistingStructured(
                    $detail->morning_report_structured_json,
                    $result['morning_report_structured'] ?? null
                );

                $detailUpdate = [
                    'ai_subjective' => $result['subjective'],
                    'ai_objective' => $result['objective'],
                    'ai_assessment' => $result['assessment'],
                    'ai_planning' => $result['planning'],
                    'missing_info_notes' => $result['missing_fields'],
                    'morning_report_structured_json' => $mergedStructured,
                ];

                $flatBackfill = $this->extractFlatAssessmentPlanning($mergedStructured ?? []);
                foreach ([
                    'temporary_problem_list',
                    'permanent_problem_list',
                    'diagnosis',
                    'diagnostic_plan',
                    'therapy',
                    'monitoring_plan',
                    'education',
                    'medication_plan',
                    'differential_diagnosis',
                    'secondary_diagnoses',
                    'complication_diagnoses',
                ] as $field) {
                    if (trim((string) $detail->{$field}) === '' && trim((string) ($flatBackfill[$field] ?? '')) !== '') {
                        $detailUpdate[$field] = $flatBackfill[$field];
                    }
                }

                $detail->update($detailUpdate);

                $soapRecord->update([
                    'status' => SoapRecord::STATUS_WAITING_REVIEW,
                    'ai_generated_narrative' => $result['morning_report_narrative'],
                    'ai_structured_json' => [
                        'subjective' => $result['subjective'],
                        'objective' => $result['objective'],
                        'assessment' => $result['assessment'],
                        'planning' => $result['planning'],
                        'missing_fields' => $result['missing_fields'],
                        'provider' => $result['provider'],
                        'model' => $result['model'],
                        'mode' => $result['status'],
                    ],
                    'failure_reason' => null,
                ]);

                $nextVersion = ((int) $soapRecord->revisions()->max('version_number')) + 1;
                SoapRevision::query()->create([
                    'soap_record_id' => $soapRecord->id,
                    'user_id' => $actor->id,
                    'version_number' => $nextVersion,
                    'action' => $isRegenerate ? 'ai_regenerated' : 'ai_generated',
                    'original_snapshot' => $detail->originalSnapshot(),
                    'ai_snapshot' => [
                        'subjective' => $result['subjective'],
                        'objective' => $result['objective'],
                        'assessment' => $result['assessment'],
                        'planning' => $result['planning'],
                        'morning_report_narrative' => $result['morning_report_narrative'],
                        'missing_fields' => $result['missing_fields'],
                    ],
                    'notes' => $result['status'] === 'fallback'
                        ? ($fallbackNotice
                            ? 'Layanan AI sedang sibuk/terkendala ('.$fallbackNotice.'). Narasi disusun otomatis menggunakan mode lokal agar tetap bisa langsung direview & dibuat PPTX.'
                            : 'Diproses menggunakan penyusun klinis fallback (mode lokal).')
                        : 'Narasi medis Morning Report disusun oleh AI ('.$result['provider'].' / '.$result['model'].').',
                ]);

                AiProcessingLog::query()->create([
                    'soap_record_id' => $soapRecord->id,
                    'user_id' => $actor->id,
                    'process_type' => $isRegenerate ? 'soap_regeneration' : 'soap_generation',
                    'provider' => $result['provider'],
                    'model' => $result['model'],
                    'endpoint' => $result['endpoint'],
                    'status' => $result['status'],
                    'request_payload' => $payload,
                    'response_payload' => [
                        'subjective' => $result['subjective'],
                        'objective' => $result['objective'],
                        'assessment' => $result['assessment'],
                        'planning' => $result['planning'],
                        'missing_fields' => $result['missing_fields'],
                    ],
                    'prompt_tokens' => $result['prompt_tokens'],
                    'completion_tokens' => $result['completion_tokens'],
                    'duration_ms' => $result['duration_ms'],
                ]);

                $this->activityLog->log(
                    $isRegenerate ? 'soap.ai_regenerated' : 'soap.ai_processed',
                    "Memproses SOAP {$soapRecord->soap_code} menjadi narasi Morning Report.",
                    $soapRecord,
                    ['mode' => $result['status'], 'provider' => $result['provider']],
                    $actor
                );

                return $soapRecord->fresh(['detail', 'patient', 'doctor.user', 'revisions']);
            });
        } catch (Throwable $e) {
            $soapRecord->update([
                'status' => SoapRecord::STATUS_FAILED,
                'failure_reason' => $e->getMessage(),
            ]);

            AiProcessingLog::query()->create([
                'soap_record_id' => $soapRecord->id,
                'user_id' => $actor->id,
                'process_type' => $isRegenerate ? 'soap_regeneration' : 'soap_generation',
                'provider' => (string) $this->settings->get('ai_provider', config('ai_soap.ai.provider', 'openai')),
                'model' => (string) $this->settings->get('ai_model', config('ai_soap.ai.model', 'gpt-4o-mini')),
                'endpoint' => (string) $this->settings->get('ai_endpoint', config('ai_soap.ai.endpoint', '')),
                'status' => 'failed',
                'request_payload' => $payload,
                'error_message' => $e->getMessage(),
            ]);

            $this->activityLog->log(
                'soap.ai_failed',
                "Pemrosesan AI untuk SOAP {$soapRecord->soap_code} gagal: {$e->getMessage()}",
                $soapRecord,
                [],
                $actor
            );

            throw $e;
        }
    }

    public function generateFromPayload(array $clinicalData, ?string $customPrompt = null, array $overrides = []): array
    {
        @set_time_limit(180);
        $startedAt = microtime(true);
        $systemPrompt = $customPrompt ?: (string) $this->settings->get('ai_system_prompt', config('ai_soap.ai.system_prompt'));
        if (! str_contains($systemPrompt, 'dx_primary')) {
            $systemPrompt .= "\n\nTAMBAHAN WAJIB: Sertakan objek \"morning_report_structured\" berisi: \"hpi\" (narasi Riwayat Penyakit Sekarang Slide 2 dalam bahasa medis Indonesia yang rapi dan profesional), \"temporary_problem_list\" (daftar masalah sementara bernomor 1. ..., 2. ... dari keluhan, TTV/PF abnormal, dan temuan lab yang tercatat), \"permanent_problem_list\" (tulis tiap judul masalah/diagnosis pada baris tanpa bullet lalu sub-poin pendukung singkat berawalan '- ' di bawahnya, misal: DM hiperglikemi\\n- Penurunan BB\\n- GDS > 600, dari fakta klinis & lab pasien tanpa mengarang data), \"dx_primary\" (objek {\"name\",\"pdx\",\"ptx\",\"pmx\",\"education\"} berbasis temuan Pasien, S, O, serta Lab/EKG/CXR), \"dx_secondary_1\", \"dx_secondary_2\", \"dx_secondary_3\", \"dx_complication\" (masing-masing objek {\"name\",\"pdx\",\"ptx\",\"pmx\",\"education\"} atau string kosong jika tidak ada temuan pendukung), \"differential_diagnosis\", dan \"medication_plan\".";
        }
        if (! str_contains($systemPrompt, 'polished_histories')) {
            $systemPrompt .= "\n\nTAMBAHAN RIWAYAT & LAB PEDIATRI: Jika ada data riwayat (past_medical_history, allergy_history, medication_history, family_history, hospitalization_history, social_history, atau morning_report_structured.pediatric seperti immunization_history, prenatal_history, natal_history, neonatal_history, feeding_asi, feeding_sufor, feeding_mpasi, feeding_family, dev_gross_motor, dev_fine_motor, dev_speech, dev_social), susun kembali kalimatnya agar baku dan profesional sesuai template di objek \"morning_report_structured.polished_histories\" tanpa mengubah angka atau mengarang fakta (kosongkan/lewati key yang tidak ada di input). Jika ada data lab_blood/lab_chemistry_summary atau lab_urine, sertakan pula penjelasan bernomor per parameter pada \"morning_report_structured.pediatric_lab_blood_numbered\", \"pediatric_lab_urine_1\", dan \"pediatric_lab_urine_2\".";
        }

        $userMessage = "Berikut data klinis pasien (gunakan HANYA fakta di bawah ini):\n"
            .json_encode($clinicalData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $completion = $this->invokeProviderCompletion($systemPrompt, $userMessage, $overrides);
        if ($completion === null) {
            $fallback = $this->generateDeterministicFallback($clinicalData);
            $fallback['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

            return $fallback;
        }

        $parsed = $this->parseAiResponse($completion['raw_content'], $clinicalData);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        return [
            'status' => 'success',
            'provider' => $completion['provider'],
            'model' => $completion['model'],
            'endpoint' => $completion['endpoint'],
            'subjective' => $parsed['subjective'],
            'objective' => $parsed['objective'],
            'assessment' => $parsed['assessment'],
            'planning' => $parsed['planning'],
            'morning_report_narrative' => $parsed['morning_report_narrative'],
            'missing_fields' => $parsed['missing_fields'],
            'morning_report_structured' => $parsed['morning_report_structured'],
            'raw_response' => $completion['raw_content'],
            'prompt_tokens' => $completion['prompt_tokens'],
            'completion_tokens' => $completion['completion_tokens'],
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * Parse & polish raw notes (including short free-form notes) into professional Indonesian medical fields
     * matching the Morning Report PPT template, combined with any AI-extracted exam image findings.
     *
     * @return array{mode: string, fields: array<string, string>}
     */
    public function parseAndPolishRawNotes(
        string $rawNotes,
        array $deterministicFields = [],
        array $extractedExamFields = []
    ): array {
        $baseFields = $deterministicFields;
        foreach ($extractedExamFields as $k => $v) {
            $clean = trim((string) $v);
            if ($clean !== '') {
                $baseFields[$k] = $clean;
            }
        }

        $fallbackEnabled = (bool) $this->settings->get('ai_fallback_enabled', config('ai_soap.ai.fallback_enabled', true));

        $systemPrompt = <<<'PROMPT'
Anda adalah asisten dokumentasi medis profesional untuk penyusunan Morning Report rumah sakit di Indonesia.
Tugas Anda: membaca catatan anamnesis/SOAP dalam format APAPUN (catatan bernomor, chat WhatsApp, Apple Notes, atau frasa singkat bebas seperti "nama rizki umur 19 keluhan mual riwayat maag") serta temuan foto pemeriksaan penunjang (jika ada), lalu mengubahnya menjadi field formulir SOAP yang rapi dengan kalimat medis Indonesia baku dan profesional sesuai template Morning Report PPT.

ATURAN WAJIB:
1. Jika input singkat/informal (mis. "keluhan mual", "riwayat maag", "alergi tidak ada", "gabisa jalan", "bak malam 3-4x"), rapikan menjadi kalimat medis profesional yang mengalir (mis. chief_complaint: "Mual", history_of_present_illness: "Pasien datang dengan keluhan utama mual...", past_medical_history: "Riwayat gastritis / maag", allergy_history: "Riwayat alergi obat dan makanan disangkal.").
2. JANGAN PERNAH mengarang angka tanda vital, hasil laboratorium, radiologi, atau penyakit yang tidak ada dalam catatan/temuan penunjang.
3. Jika nama pasien atau No. RM masih berupa placeholder "XXX" / "XXXXXX", biarkan kosong "".
4. Untuk pemeriksaan fisik regional, jika pemeriksaan pada regio tersebut tercatat dalam catatan, WAJIB susun mengikuti template standar Morning Report berikut (HANYA isi berdasarkan fakta catatan tanpa mengarang temuan):
   - `exam_head_neck`:
     - A/I/C/D : +/-/-/- (Anemis/Ikterus/Cyanosis/Dyspnea sesuai temuan)
     - Pembesaran kelenjar tiroid D/S: -/-
     - Deviasi trakea : -
     (tambahkan baris temuan lain jika tercatat, mis. Faring hiperemi (+), Mukosa bibir kering (+))
   - `exam_thorax`: wajib pisah `Cor:` dan `Pulmo:`, masing-masing berurutan I (Inspeksi), P (Palpasi), P (Perkusi), A (Auskultasi):
     Cor:
     - I : ...
     - P : ...
     - P : ...
     - A : ...
     Pulmo:
     - I : ...
     - P : ...
     - P : ...
     - A : ...
   - `exam_abdomen`: wajib berurutan I (Inspeksi), A (Auskultasi), P (Perkusi), P (Palpasi):
     - I : ...
     - A : ...
     - P : ...
     - P : ...
   - `exam_extremities`: pisahkan tiap baris (`- Turgor kulit ...`, `- Ekstremitas atas: ...`, `- Ekstremitas bawah: ...`).
5. Susun juga kolom Assessment & Planning (`temporary_problem_list`, `permanent_problem_list`, `diagnosis`, `diagnostic_plan`, `therapy`, `monitoring_plan`, `education`, `medication_plan`, `secondary_diagnoses`, `complication_diagnoses`, `differential_diagnosis`, serta `dx_secondary_1_name`..`dx_complication_education` jika ada) secara klinis yang masuk akal dan HANYA berdasar fakta catatan + hasil pemeriksaan penunjang yang ada.
6. Kembalikan HANYA JSON valid berisi key berikut (isi "" jika tidak relevan/tidak tercatat):
{
  "patient_name": "", "medical_record_number": "", "gender": "L atau P atau ''", "age": "", "dob": "YYYY-MM-DD atau ''",
  "address": "", "religion": "", "education_level": "", "occupation": "",
  "exam_date": "", "department": "", "anamnesis_type": "",
  "chief_complaint": "", "complaint_onset": "", "complaint_location": "",
  "complaint_quality": "", "complaint_quantity": "", "complaint_chronology": "",
  "aggravating_factors": "", "relieving_factors": "", "associated_symptoms": "",
  "history_of_present_illness": "", "past_medical_history": "", "hospitalization_history": "",
  "family_history": "", "medication_history": "", "allergy_history": "", "social_history": "",
  "general_condition": "", "gcs": "", "blood_pressure": "", "heart_rate": "",
  "temperature": "", "respiratory_rate": "", "oxygen_saturation": "",
  "physical_examination": "", "exam_head_neck": "", "exam_thorax": "", "exam_abdomen": "", "exam_extremities": "",
  "temporary_problem_list": "", "permanent_problem_list": "",
  "diagnosis": "", "diagnostic_plan": "", "therapy": "", "monitoring_plan": "", "education": "",
  "medication_plan": "", "secondary_diagnoses": "", "complication_diagnoses": "", "differential_diagnosis": "",
  "dx_secondary_1_name": "", "dx_secondary_1_pdx": "", "dx_secondary_1_ptx": "", "dx_secondary_1_pmx": "", "dx_secondary_1_education": "",
  "dx_secondary_2_name": "", "dx_secondary_2_pdx": "", "dx_secondary_2_ptx": "", "dx_secondary_2_pmx": "", "dx_secondary_2_education": "",
  "dx_secondary_3_name": "", "dx_secondary_3_pdx": "", "dx_secondary_3_ptx": "", "dx_secondary_3_pmx": "", "dx_secondary_3_education": "",
  "dx_complication_name": "", "dx_complication_pdx": "", "dx_complication_ptx": "", "dx_complication_pmx": "", "dx_complication_education": "",
  "pediatric": {
    "dob": "", "mother_name": "", "mother_age": "", "mother_education": "", "mother_occupation": "",
    "father_name": "", "father_age": "", "father_education": "", "father_occupation": "",
    "immunization_history": "", "prenatal_history": "", "natal_history": "", "neonatal_history": "",
    "feeding_asi": "", "feeding_sufor": "", "feeding_mpasi": "", "feeding_family": "",
    "dev_gross_motor": "", "dev_fine_motor": "", "dev_speech": "", "dev_social": "",
    "ward_name": "", "ward_general_condition": "", "ward_gcs": "", "ward_illness_severity": "",
    "ward_bp": "", "ward_temp": "", "ward_hr": "", "ward_rr": "", "ward_spo2": "",
    "weight_kg": "", "height_cm": "", "head_circumference_cm": "", "muac_cm": "",
    "ward_exam_head_neck": "", "ward_exam_thorax": "", "ward_exam_abdomen": "", "ward_exam_extremities": "",
    "ward_exam_genitalia": "", "patient_physical_exam_note": "", "problem_list": ""
  }
}
PROMPT;

        $userMessage = "Catatan Mentah:\n{$rawNotes}\n\n"
            ."Hasil Pra-Ekstraksi Deterministik:\n".json_encode($deterministicFields, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n\n"
            ."Hasil Pembacaan Foto Pemeriksaan Penunjang (jika ada):\n".json_encode($extractedExamFields, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        try {
            $completion = $this->invokeProviderCompletion($systemPrompt, $userMessage);
        } catch (Throwable $e) {
            if (! $fallbackEnabled) {
                throw $e;
            }

            return [
                'mode' => 'fallback',
                'fields' => $baseFields,
            ];
        }

        if ($completion === null) {
            return [
                'mode' => 'fallback',
                'fields' => $baseFields,
            ];
        }

        $cleaned = trim($completion['raw_content']);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $cleaned, $m)) {
            $cleaned = $m[1];
        }

        $decoded = json_decode($cleaned, true);
        if (! is_array($decoded)) {
            return [
                'mode' => 'fallback',
                'fields' => $baseFields,
            ];
        }

        $merged = $baseFields;
        foreach ($decoded as $key => $val) {
            if (! is_string($key)) {
                continue;
            }
            if ($key === 'pediatric' && is_array($val)) {
                $cleanPed = [];
                foreach ($val as $pKey => $pVal) {
                    $pFlat = $this->flattenAiText($pVal);
                    if ($pFlat !== '' && $pFlat !== '-' && ! str_starts_with($pFlat, '[Belum terisi')) {
                        $cleanPed[(string) $pKey] = $pFlat;
                    }
                }
                if ($cleanPed !== []) {
                    $merged['pediatric'] = array_merge(is_array($merged['pediatric'] ?? null) ? $merged['pediatric'] : [], $cleanPed);
                    if (! empty($baseFields['pediatric']['patient_physical_exam_note'])) {
                        $merged['pediatric']['patient_physical_exam_note'] = $baseFields['pediatric']['patient_physical_exam_note'];
                    }
                }

                continue;
            }
            $flat = $this->flattenAiText($val);
            if ($flat === '' || $flat === '-' || str_starts_with($flat, '[Belum terisi')) {
                continue;
            }
            if (in_array($key, ['patient_name', 'medical_record_number'], true) && preg_match('/^x+$/i', $flat)) {
                continue;
            }
            $merged[$key] = $flat;
        }

        foreach ($extractedExamFields as $k => $v) {
            $clean = trim((string) $v);
            if ($clean !== '') {
                $merged[$k] = $clean;
            }
        }

        return [
            'mode' => 'ai',
            'fields' => $merged,
        ];
    }

    /**
     * Invoke the configured LLM provider and return raw completion metadata, or null when unconfigured & fallback is enabled.
     *
     * @return array{raw_content: string, provider: string, model: string, endpoint: string, prompt_tokens: mixed, completion_tokens: mixed}|null
     */
    protected function invokeProviderCompletion(string $systemPrompt, string $userMessage, array $overrides = []): ?array
    {
        @set_time_limit(180);
        $provider = (string) ($overrides['provider'] ?? $this->settings->get('ai_provider', config('ai_soap.ai.provider', 'antigravity')));
        $model = (string) ($overrides['model'] ?? $this->settings->get('ai_model', config('ai_soap.ai.model', 'default')));
        $endpoint = (string) ($overrides['endpoint'] ?? $this->settings->get('ai_endpoint', config('ai_soap.ai.endpoint', 'https://api.openai.com/v1/chat/completions')));
        $apiKey = (string) ($overrides['api_key'] ?? $this->settings->resolveSecret('ai_api_key', 'ai_soap.ai.api_key'));
        $fallbackEnabled = (bool) $this->settings->get('ai_fallback_enabled', config('ai_soap.ai.fallback_enabled', true));
        $timeout = (int) config('ai_soap.ai.timeout', 120);

        $rawContent = '';
        $promptTokens = null;
        $completionTokens = null;

        if ($provider === 'antigravity') {
            if (! $this->antigravity->isAvailable()) {
                if (! $fallbackEnabled) {
                    throw new \RuntimeException('Antigravity CLI (agy) tidak ditemukan dan mode fallback dinonaktifkan.');
                }

                return null;
            }

            $fullPrompt = $systemPrompt."\n\n".$userMessage;
            $cliResult = $this->antigravity->prompt($fullPrompt, $model, null, $timeout);
            $rawContent = $cliResult['output'];
            $endpoint = 'antigravity-cli';
        } elseif ($apiKey === '') {
            if (! $fallbackEnabled) {
                throw new \RuntimeException('API Key AI belum dikonfigurasi dan mode fallback dinonaktifkan.');
            }

            return null;
        } elseif ($provider === 'gemini') {
            $geminiModel = $model !== '' && strtolower($model) !== 'default'
                ? $model
                : 'gemini-3.5-flash-lite';
            $hasCustomUrl = $endpoint !== '' && str_contains($endpoint, 'generativelanguage');
            $candidateModels = $hasCustomUrl
                ? [$geminiModel]
                : array_values(array_unique([$geminiModel, 'gemini-2.5-flash', 'gemini-2.5-flash-lite']));

            $response = null;
            foreach ($candidateModels as $modelIndex => $candidateModel) {
                $geminiUrl = $hasCustomUrl
                    ? $endpoint
                    : "https://generativelanguage.googleapis.com/v1beta/models/{$candidateModel}:generateContent";

                $model = $candidateModel;
                $cleanEndpoint = preg_replace('/([?&])key=[^&]+(&?)/', '$1', $geminiUrl) ?: $geminiUrl;
                $endpoint = rtrim($cleanEndpoint, '?&');

                $maxAttempts = $modelIndex === 0 ? 2 : 1;
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    $request = Http::timeout($timeout);
                    if (! str_contains($geminiUrl, 'key=')) {
                        $request = $request->withHeaders(['x-goog-api-key' => $apiKey]);
                    }

                    $response = $request->post($geminiUrl, [
                        'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                        'contents' => [['parts' => [['text' => $userMessage]]]],
                        'generationConfig' => [
                            'temperature' => 0.15,
                            'responseMimeType' => 'application/json',
                        ],
                    ]);

                    if ($response->successful()) {
                        break 2;
                    }

                    if (! in_array($response->status(), [429, 500, 503], true)) {
                        break;
                    }

                    if ($attempt < $maxAttempts) {
                        usleep(400000);
                    }
                }

                if ($response && ! in_array($response->status(), [404, 429, 500, 503], true)) {
                    break;
                }
            }

            if (! $response || ! $response->successful()) {
                throw new \RuntimeException($this->formatGeminiErrorMessage($response?->status() ?? 503, $response?->body() ?? ''));
            }

            $json = $response->json();
            $rawContent = (string) data_get($json, 'candidates.0.content.parts.0.text', '');
            $promptTokens = data_get($json, 'usageMetadata.promptTokenCount');
            $completionTokens = data_get($json, 'usageMetadata.candidatesTokenCount');
        } elseif ($provider === 'anthropic') {
            $anthropicUrl = $endpoint !== '' && str_contains($endpoint, 'anthropic')
                ? $endpoint
                : 'https://api.anthropic.com/v1/messages';

            $response = Http::timeout($timeout)
                ->withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => '2023-06-01',
                ])
                ->post($anthropicUrl, [
                    'model' => $model,
                    'max_tokens' => 2048,
                    'temperature' => 0.15,
                    'system' => $systemPrompt,
                    'messages' => [
                        ['role' => 'user', 'content' => $userMessage],
                    ],
                ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Anthropic API gagal (HTTP '.$response->status().'): '.$response->body());
            }

            $json = $response->json();
            $rawContent = (string) data_get($json, 'content.0.text', '');
            $promptTokens = data_get($json, 'usage.input_tokens');
            $completionTokens = data_get($json, 'usage.output_tokens');
        } else {
            // OpenAI & Custom OpenAI-Compatible Endpoint
            $targetUrl = $endpoint !== '' ? $endpoint : 'https://api.openai.com/v1/chat/completions';

            $response = Http::timeout($timeout)
                ->withToken($apiKey)
                ->post($targetUrl, [
                    'model' => $model,
                    'temperature' => 0.15,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userMessage],
                    ],
                ]);

            if (! $response->successful()) {
                throw new \RuntimeException('LLM API gagal (HTTP '.$response->status().'): '.$response->body());
            }

            $json = $response->json();
            $rawContent = (string) data_get($json, 'choices.0.message.content', '');
            $promptTokens = data_get($json, 'usage.prompt_tokens');
            $completionTokens = data_get($json, 'usage.completion_tokens');
        }

        return [
            'raw_content' => $rawContent,
            'provider' => $provider,
            'model' => $model,
            'endpoint' => $endpoint,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
        ];
    }

    public function generateAssessmentAndPlanning(array $clinicalData): array
    {
        $fallbackEnabled = (bool) $this->settings->get('ai_fallback_enabled', config('ai_soap.ai.fallback_enabled', true));

        try {
            $result = $this->generateFromPayload($clinicalData);
        } catch (Throwable $aiError) {
            if (! $fallbackEnabled) {
                throw $aiError;
            }

            $result = $this->generateDeterministicFallback($clinicalData);
            $result['provider'] = 'clinical-formatter-fallback (auto)';
        }

        $structured = is_array($result['morning_report_structured'] ?? null)
            ? $result['morning_report_structured']
            : [];

        $assessmentPlanning = $this->extractFlatAssessmentPlanning($structured);

        return [
            'status' => $result['status'] ?? 'fallback',
            'provider' => $result['provider'] ?? 'clinical-formatter-fallback',
            'model' => $result['model'] ?? 'deterministic-v1',
            'assessment_planning' => $assessmentPlanning,
        ];
    }

    /**
     * Extract normalized Step 4 Assessment & Planning values from morning_report_structured.
     *
     * @return array<string, mixed>
     */
    public function extractFlatAssessmentPlanning(array $structured): array
    {
        $emptyDx = ['name' => '', 'pdx' => '', 'ptx' => '', 'pmx' => '', 'education' => ''];
        $normalizeDxSlot = function (mixed $raw) use ($emptyDx): array {
            if (is_string($raw)) {
                $clean = trim($raw);

                return $clean !== '' && $clean !== '-' ? array_merge($emptyDx, ['name' => $clean]) : $emptyDx;
            }
            if (! is_array($raw)) {
                return $emptyDx;
            }
            $slot = $emptyDx;
            foreach (['name', 'pdx', 'ptx', 'pmx', 'education'] as $k) {
                $val = $this->flattenAiText($raw[$k] ?? '');
                $slot[$k] = ($val === '-' || str_starts_with($val, '[Belum terisi')) ? '' : $val;
            }

            return $slot;
        };

        $dxPrimary = $normalizeDxSlot($structured['dx_primary'] ?? null);
        $dxSec1 = $normalizeDxSlot($structured['dx_secondary_1'] ?? null);
        $dxSec2 = $normalizeDxSlot($structured['dx_secondary_2'] ?? null);
        $dxSec3 = $normalizeDxSlot($structured['dx_secondary_3'] ?? null);
        $dxComp = $normalizeDxSlot($structured['dx_complication'] ?? null);

        $secNames = array_values(array_filter([
            $dxSec1['name'],
            $dxSec2['name'],
            $dxSec3['name'],
        ], static fn (string $v): bool => $v !== ''));

        $cleanField = fn (string $key): string => $this->flattenAiText($structured[$key] ?? '');

        return [
            'temporary_problem_list' => $cleanField('temporary_problem_list'),
            'permanent_problem_list' => $cleanField('permanent_problem_list'),
            'diagnosis' => $dxPrimary['name'],
            'diagnostic_plan' => $dxPrimary['pdx'],
            'therapy' => $dxPrimary['ptx'],
            'monitoring_plan' => $dxPrimary['pmx'],
            'education' => $dxPrimary['education'],
            'medication_plan' => $cleanField('medication_plan'),
            'secondary_diagnoses' => implode('; ', $secNames),
            'complication_diagnoses' => $dxComp['name'],
            'differential_diagnosis' => $cleanField('differential_diagnosis'),
            'dx_primary' => $dxPrimary,
            'dx_secondary_1' => $dxSec1,
            'dx_secondary_2' => $dxSec2,
            'dx_secondary_3' => $dxSec3,
            'dx_complication' => $dxComp,
        ];
    }

    public function generateDeterministicFallback(array $data): array
    {
        $missing = [];
        $val = static function (array $source, string $key, string $label) use (&$missing): string {
            $value = trim((string) ($source[$key] ?? ''));
            if ($value === '') {
                $missing[] = $label;

                return '[Belum terisi / perlu konfirmasi klinis]';
            }

            return $value;
        };

        $patient = $data['patient'] ?? [];
        $s = $data['subjective'] ?? [];
        $o = $data['objective'] ?? [];
        $a = $data['assessment'] ?? [];
        $p = $data['planning'] ?? [];

        $sacredSevenParts = array_filter([
            filled($s['complaint_onset'] ?? null) ? 'Onset: '.trim((string) $s['complaint_onset']) : null,
            filled($s['complaint_location'] ?? null) ? 'Lokasi: '.trim((string) $s['complaint_location']) : null,
            filled($s['complaint_quality'] ?? null) ? 'Kualitas: '.trim((string) $s['complaint_quality']) : null,
            filled($s['complaint_quantity'] ?? null) ? 'Kuantitas: '.trim((string) $s['complaint_quantity']) : null,
            filled($s['complaint_chronology'] ?? null) ? 'Kronologi: '.trim((string) $s['complaint_chronology']) : null,
            filled($s['aggravating_factors'] ?? null) ? 'Faktor (+): '.trim((string) $s['aggravating_factors']) : null,
            filled($s['relieving_factors'] ?? null) ? 'Faktor (-): '.trim((string) $s['relieving_factors']) : null,
            filled($s['associated_symptoms'] ?? null) ? 'Gejala lainnya: '.trim((string) $s['associated_symptoms']) : null,
        ]);
        if (empty($s['history_of_present_illness'] ?? null) && $sacredSevenParts !== []) {
            $s['history_of_present_illness'] = implode('; ', $sacredSevenParts);
        }

        $regionalPfParts = array_filter([
            filled($o['exam_head_neck'] ?? null) ? 'Kepala/Leher: '.str_replace("\n", ', ', trim((string) $o['exam_head_neck'])) : null,
            filled($o['exam_thorax'] ?? null) ? 'Thorax: '.str_replace("\n", ', ', trim((string) $o['exam_thorax'])) : null,
            filled($o['exam_abdomen'] ?? null) ? 'Abdomen: '.str_replace("\n", ', ', trim((string) $o['exam_abdomen'])) : null,
            filled($o['exam_extremities'] ?? null) ? 'Ekstremitas: '.str_replace("\n", ', ', trim((string) $o['exam_extremities'])) : null,
        ]);
        if (empty($o['physical_examination'] ?? null) && $regionalPfParts !== []) {
            $o['physical_examination'] = implode(' | ', $regionalPfParts);
        }

        $subjectiveLines = [
            '• Keluhan Utama: '.$val($s, 'chief_complaint', 'Keluhan Utama (S)'),
            '• Riwayat Penyakit Sekarang: '.$val($s, 'history_of_present_illness', 'Riwayat Penyakit Sekarang (S)'),
            '• Riwayat Penyakit Dahulu: '.$val($s, 'past_medical_history', 'Riwayat Penyakit Dahulu (S)'),
        ];
        if (filled($s['hospitalization_history'] ?? null)) {
            $subjectiveLines[] = '• Riwayat MRS/RMS: '.trim((string) $s['hospitalization_history']);
        }
        if (filled($s['family_history'] ?? null)) {
            $subjectiveLines[] = '• Riwayat Penyakit Keluarga: '.trim((string) $s['family_history']);
        }
        $subjectiveLines[] = '• Riwayat Pengobatan: '.$val($s, 'medication_history', 'Riwayat Pengobatan (S)');
        $subjectiveLines[] = '• Riwayat Alergi: '.$val($s, 'allergy_history', 'Riwayat Alergi (S)');
        if (filled($s['social_history'] ?? null)) {
            $subjectiveLines[] = '• Riwayat Sosial: '.trim((string) $s['social_history']);
        }
        $subjectiveText = implode("\n", $subjectiveLines);

        $vitals = array_filter([
            filled($o['blood_pressure'] ?? null) ? 'TD '.trim((string) $o['blood_pressure']).' mmHg' : null,
            filled($o['heart_rate'] ?? null) ? 'Nadi '.trim((string) $o['heart_rate']).' x/menit' : null,
            filled($o['temperature'] ?? null) ? 'Suhu '.trim((string) $o['temperature']).' °C' : null,
            filled($o['respiratory_rate'] ?? null) ? 'RR '.trim((string) $o['respiratory_rate']).' x/menit' : null,
            filled($o['oxygen_saturation'] ?? null) ? 'SpO2 '.trim((string) $o['oxygen_saturation']).' %' : null,
        ]);

        if (empty($o['blood_pressure'] ?? null)) {
            $missing[] = 'Tekanan Darah (O)';
        }
        if (empty($o['heart_rate'] ?? null)) {
            $missing[] = 'Frekuensi Nadi (O)';
        }
        if (empty($o['temperature'] ?? null)) {
            $missing[] = 'Suhu Tubuh (O)';
        }
        if (empty($o['respiratory_rate'] ?? null)) {
            $missing[] = 'Respiratory Rate (O)';
        }
        if (empty($o['oxygen_saturation'] ?? null)) {
            $missing[] = 'Saturasi Oksigen / SpO2 (O)';
        }

        $vitalsLine = $vitals
            ? implode(', ', $vitals)
            : '[Tanda vital belum terisi / perlu konfirmasi klinis]';

        $objectiveText = implode("\n", [
            '• Tanda Vital: '.$vitalsLine,
            '• Pemeriksaan Fisik: '.$val($o, 'physical_examination', 'Pemeriksaan Fisik (O)'),
            '• Pemeriksaan Penunjang: '.$val($o, 'supporting_examination', 'Pemeriksaan Penunjang (O)'),
        ]);

        $assessmentText = implode("\n", [
            '• Diagnosis Kerja: '.$val($a, 'diagnosis', 'Diagnosis (A)'),
            '• Diagnosis Banding: '.$val($a, 'differential_diagnosis', 'Diagnosis Banding (A)'),
            '• Masalah Medis: '.$val($a, 'medical_problems', 'Masalah Medis (A)'),
        ]);

        $planningText = implode("\n", [
            '• Rencana Pemeriksaan: '.$val($p, 'diagnostic_plan', 'Rencana Pemeriksaan (P)'),
            '• Terapi & Tatalaksana: '.$val($p, 'therapy', 'Terapi (P)'),
            '• Pengobatan: '.$val($p, 'medication_plan', 'Pengobatan (P)'),
            '• Edukasi: '.$val($p, 'education', 'Edukasi (P)'),
            '• Rencana Tindak Lanjut: '.$val($p, 'follow_up_plan', 'Rencana Tindak Lanjut (P)'),
        ]);

        $patientName = $patient['full_name'] ?? 'Pasien';
        $mrn = $patient['medical_record_number'] ?? '-';
        $gender = $patient['gender_label'] ?? ($patient['gender'] ?? '-');
        $age = isset($patient['age']) && $patient['age'] !== '' ? $patient['age'].' tahun' : 'usia belum tercatat';
        $dept = $data['department'] ?? '-';
        $examDate = $data['exam_date'] ?? '-';
        $doctorName = $data['doctor_name'] ?? 'Dokter Penanggung Jawab';

        $complaint = trim((string) ($s['chief_complaint'] ?? ''));
        $hpi = trim((string) ($s['history_of_present_illness'] ?? ''));
        $diagnosis = trim((string) ($a['diagnosis'] ?? ''));
        $therapy = trim((string) ($p['therapy'] ?? ''));
        $meds = trim((string) ($p['medication_plan'] ?? ''));

        $narrativeParts = [
            "RINGKASAN KASUS MORNING REPORT — {$dept}",
            "Identitas: {$patientName} (No. RM: {$mrn}), {$gender}, {$age}. Tanggal pemeriksaan: {$examDate}. DPJP: {$doctorName}.",
            '',
            '1. ANAMNESIS (SUBJECTIVE)',
            $complaint !== ''
                ? "Pasien datang dengan keluhan utama: {$complaint}.".($hpi !== '' ? " {$hpi}" : '')
                : '[Keluhan utama belum terisi / perlu konfirmasi klinis].',
            '',
            '2. PEMERIKSAAN KLINIS (OBJECTIVE)',
            "Tanda vital tercatat: {$vitalsLine}.",
            'Pemeriksaan fisik: '.(($o['physical_examination'] ?? '') ?: '[Belum terisi / perlu konfirmasi klinis]').'.',
            'Pemeriksaan penunjang: '.(($o['supporting_examination'] ?? '') ?: '[Belum terisi / perlu konfirmasi klinis]').'.',
            '',
            '3. PENILAIAN KLINIS (ASSESSMENT)',
            'Diagnosis: '.($diagnosis !== '' ? $diagnosis : '[Belum terisi / perlu konfirmasi klinis]').'.',
            filled($a['differential_diagnosis'] ?? null) ? 'Diagnosis banding: '.$a['differential_diagnosis'].'.' : '',
            '',
            '4. RENCANA TATALAKSANA (PLANNING)',
            'Terapi: '.($therapy !== '' ? $therapy : '[Belum terisi / perlu konfirmasi klinis]').'.',
            $meds !== '' ? "Pengobatan: {$meds}." : '',
            filled($p['follow_up_plan'] ?? null) ? 'Tindak lanjut: '.$p['follow_up_plan'].'.' : '',
        ];

        $narrative = implode("\n", array_values(array_filter($narrativeParts, static fn ($line) => $line !== null && $line !== false)));

        return [
            'status' => 'fallback',
            'provider' => 'clinical-formatter-fallback',
            'model' => 'deterministic-v1',
            'endpoint' => null,
            'subjective' => $subjectiveText,
            'objective' => $objectiveText,
            'assessment' => $assessmentText,
            'planning' => $planningText,
            'morning_report_narrative' => trim($narrative),
            'missing_fields' => array_values(array_unique($missing)),
            'morning_report_structured' => $this->buildStructuredMorningReport($data, $vitalsLine),
            'raw_response' => null,
            'prompt_tokens' => null,
            'completion_tokens' => null,
            'duration_ms' => 0,
        ];
    }

    protected function buildStructuredMorningReport(array $data, string $vitalsLine): array
    {
        $s = $data['subjective'] ?? [];
        $o = $data['objective'] ?? [];
        $a = $data['assessment'] ?? [];
        $p = $data['planning'] ?? [];
        $mr = is_array($data['morning_report_structured'] ?? null) ? $data['morning_report_structured'] : [];

        $inferred = $this->inferClinicalAssessmentAndPlanning($data);

        $tempList = trim((string) ($a['temporary_problem_list'] ?? $a['medical_problems'] ?? ''));
        if ($tempList === '') {
            $tempItems = [];
            $pushTemp = static function (?string $text) use (&$tempItems): void {
                $clean = trim((string) $text);
                if ($clean !== '' && $clean !== '-') {
                    $tempItems[] = $clean;
                }
            };

            $pushTemp($s['chief_complaint'] ?? null);
            foreach (preg_split('/\r\n|\r|\n|;|,/', (string) ($s['associated_symptoms'] ?? '')) ?: [] as $sym) {
                $pushTemp($sym);
            }
            $pushTemp($mr['lab_chemistry_summary'] ?? null);
            $pushTemp($mr['lab_blood_impression'] ?? ($o['lab_blood'] ?? null));
            $pushTemp($mr['lab_urine_impression'] ?? ($o['lab_urine'] ?? null));
            if (filled($o['ekg_findings'] ?? null)) {
                $pushTemp('Temuan EKG: '.trim((string) $o['ekg_findings']));
            }
            if (filled($o['cxr_findings'] ?? null)) {
                $pushTemp('Temuan CXR: '.trim((string) $o['cxr_findings']));
            }

            $uniqueTemp = array_values(array_unique($tempItems));
            if ($uniqueTemp !== []) {
                $numbered = [];
                foreach (array_slice($uniqueTemp, 0, 10) as $idx => $item) {
                    $numbered[] = ($idx + 1).'. '.ucfirst($this->expandClinicalShorthand($item));
                }
                $tempList = implode("\n", $numbered);
            }
        }

        $permList = trim((string) ($a['permanent_problem_list'] ?? ''));
        if ($permList === '') {
            $dxLines = array_values(array_filter(array_map('trim', array_merge(
                [trim((string) ($a['diagnosis'] ?? ''))],
                preg_split('/\r\n|\r|\n|;/', (string) ($a['secondary_diagnoses'] ?? '')) ?: [],
                preg_split('/\r\n|\r|\n|;/', (string) ($a['complication_diagnoses'] ?? '')) ?: [],
            ))));
            if ($dxLines !== []) {
                $permList = implode("\n", array_unique($dxLines));
            } elseif ($inferred['permanent_problem_list'] !== '') {
                $permList = $inferred['permanent_problem_list'];
            } elseif (filled($s['past_medical_history'] ?? null)) {
                $pmhItems = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n|;|,/', (string) $s['past_medical_history']) ?: [])));
                $permList = implode("\n", array_map(fn (string $item): string => ucfirst($this->expandClinicalShorthand($item)), $pmhItems));
            }
        }

        $manualDx = trim((string) ($a['diagnosis'] ?? ''));
        $dxPrimary = $manualDx !== ''
            ? [
                'name' => $manualDx,
                'pdx' => trim((string) ($p['diagnostic_plan'] ?? '')) ?: ($inferred['dx_primary']['pdx'] ?? ''),
                'ptx' => trim((string) ($p['therapy'] ?? '')) ?: ($inferred['dx_primary']['ptx'] ?? ''),
                'pmx' => trim((string) ($p['monitoring_plan'] ?? '')) ?: ($inferred['dx_primary']['pmx'] ?? ''),
                'education' => trim((string) ($p['education'] ?? '')) ?: ($inferred['dx_primary']['education'] ?? ''),
            ]
            : $inferred['dx_primary'];

        $manualSec = array_values(array_filter(array_map(
            'trim',
            preg_split('/\r\n|\r|\n|;/', (string) ($a['secondary_diagnoses'] ?? '')) ?: []
        )));
        $manualComp = array_values(array_filter(array_map(
            'trim',
            preg_split('/\r\n|\r|\n|;/', (string) ($a['complication_diagnoses'] ?? '')) ?: []
        )));

        $dxSec1 = $inferred['dx_secondary_1'];
        if (($dxSec1['name'] ?? '') === '' && isset($manualSec[0])) {
            $dxSec1['name'] = $manualSec[0];
        }
        $dxSec2 = $inferred['dx_secondary_2'];
        if (($dxSec2['name'] ?? '') === '' && isset($manualSec[1])) {
            $dxSec2['name'] = $manualSec[1];
        }
        $dxSec3 = $inferred['dx_secondary_3'];
        if (($dxSec3['name'] ?? '') === '' && isset($manualSec[2])) {
            $dxSec3['name'] = $manualSec[2];
        }
        $dxComp = $inferred['dx_complication'];
        if (($dxComp['name'] ?? '') === '' && isset($manualComp[0])) {
            $dxComp['name'] = $manualComp[0];
        }

        $structured = [
            'hpi' => $this->expandClinicalShorthand($s['history_of_present_illness'] ?? ''),
            'temporary_problem_list' => $tempList,
            'permanent_problem_list' => $permList,
            'dx_primary' => $dxPrimary,
            'dx_secondary_1' => $dxSec1,
            'dx_secondary_2' => $dxSec2,
            'dx_secondary_3' => $dxSec3,
            'dx_complication' => $dxComp,
            'differential_diagnosis' => trim((string) ($a['differential_diagnosis'] ?? '')) ?: $inferred['differential_diagnosis'],
            'medication_plan' => trim((string) ($p['medication_plan'] ?? '')) ?: $inferred['medication_plan'],
        ];

        $polishedHistories = $this->buildPolishedHistories($data);
        if ($polishedHistories !== []) {
            $structured['polished_histories'] = $polishedHistories;
        }

        $ocrHelper = app(OcrExtractionService::class);
        $pedInput = is_array($mr['pediatric'] ?? null) ? $mr['pediatric'] : [];
        $bloodLines = trim(implode("\n", array_filter([
            trim((string) ($o['lab_blood'] ?? '')),
            trim((string) ($mr['lab_chemistry_summary'] ?? '')),
        ])));
        if ($bloodLines !== '' && trim((string) ($pedInput['lab_blood_impression_numbered'] ?? '')) === '') {
            $enrichedBlood = $ocrHelper->enrichNumberedLabExplanations('lab_blood', ['lab_blood' => $bloodLines]);
            if (! empty($enrichedBlood['lab_blood_impression_numbered'])) {
                $structured['pediatric_lab_blood_numbered'] = $enrichedBlood['lab_blood_impression_numbered'];
            }
        }
        $urineLines = trim((string) ($o['lab_urine'] ?? ''));
        if ($urineLines !== '' && trim((string) ($pedInput['lab_urine_impression_1'] ?? '')) === '' && trim((string) ($pedInput['lab_urine_impression_2'] ?? '')) === '') {
            $enrichedUrine = $ocrHelper->enrichNumberedLabExplanations('lab_urine', ['lab_urine' => $urineLines]);
            if (! empty($enrichedUrine['lab_urine_impression_1'])) {
                $structured['pediatric_lab_urine_1'] = $enrichedUrine['lab_urine_impression_1'];
            }
            if (! empty($enrichedUrine['lab_urine_impression_2'])) {
                $structured['pediatric_lab_urine_2'] = $enrichedUrine['lab_urine_impression_2'];
            }
        }

        return $structured;
    }

    /**
     * Infer clinically grounded Assessment & Planning slots strictly from recorded Steps 1–3 & Lab/Exam data.
     *
     * @return array<string, mixed>
     */
    protected function inferClinicalAssessmentAndPlanning(array $data): array
    {
        $s = $data['subjective'] ?? [];
        $o = $data['objective'] ?? [];
        $mr = is_array($data['morning_report_structured'] ?? null) ? $data['morning_report_structured'] : [];

        $emptyDx = ['name' => '', 'pdx' => '', 'ptx' => '', 'pmx' => '', 'education' => ''];

        $clinicalCorpus = mb_strtolower(implode("\n", array_filter([
            $s['chief_complaint'] ?? null,
            $s['associated_symptoms'] ?? null,
            $s['history_of_present_illness'] ?? null,
            $s['past_medical_history'] ?? null,
            $o['physical_examination'] ?? null,
            $o['exam_head_neck'] ?? null,
            $o['exam_thorax'] ?? null,
            $o['exam_abdomen'] ?? null,
            $o['exam_extremities'] ?? null,
            $o['supporting_examination'] ?? null,
            $o['lab_blood'] ?? null,
            $o['lab_urine'] ?? null,
            $o['ekg_findings'] ?? null,
            $o['cxr_findings'] ?? null,
            $mr['lab_chemistry_summary'] ?? null,
            $mr['lab_blood_impression'] ?? null,
            $mr['lab_urine_impression'] ?? null,
        ])));

        $candidates = [];
        $complication = $emptyDx;
        $permBlocks = [];

        if (preg_match('/(diare|bab\s+cair|gastroenteritis|\bgea\b|mencret)/i', $clinicalCorpus)) {
            $candidates[] = [
                'name' => 'Gastroenteritis Akut (GEA)',
                'pdx' => "- Darah lengkap, elektrolit serum\n- Feses lengkap bila perlu",
                'ptx' => "- Terapi rehidrasi sesuai derajat dehidrasi\n- Zinc 20 mg PO 1x1 selama 10 hari\n- Simtomatis sesuai keluhan (antipiretik/antiemetik)",
                'pmx' => '- Frekuensi BAB, muntah, tanda vital, dan tanda dehidrasi',
                'education' => '- Edukasi tanda bahaya dehidrasi, lanjutkan asupan cairan/ASI/MPASI, dan higienitas',
            ];
            $permBlocks[] = "Gastroenteritis Akut (GEA)\n- Keluhan BAB cair / diare akut tercatat";
        }

        if (preg_match('/(dehidrasi\s*berat|dehidrasi\s*ringan|dehidrasi\s*sedang|mata\s*(?:tampak\s*)?cekung|mata\s*cowong|turgor\s*kulit\s*(?:menurun|kembali)|crt\s*>\s*2|popok.*kering)/i', $clinicalCorpus)) {
            $isSevere = (bool) preg_match('/(dehidrasi\s*berat|crt\s*>\s*2|turgor.*>\s*2|lemas)/i', $clinicalCorpus);
            $dehidName = $isSevere ? 'Dehidrasi Berat' : 'Dehidrasi Ringan-Sedang';
            $complication = [
                'name' => $dehidName,
                'pdx' => '- Evaluasi derajat dehidrasi dan elektrolit serum',
                'ptx' => $isSevere
                    ? "- Rehidrasi intravena Ringer Laktat 100 mL/kgBB sesuai usia\n- Evaluasi ulang status hidrasi berkala"
                    : '- Rehidrasi cairan oral/parenteral sesuai status hidrasi',
                'pmx' => '- Tanda vital, CRT, turgor kulit, diuresis, dan keseimbangan cairan',
                'education' => '- Jelaskan tujuan rehidrasi dan tanda bahaya dehidrasi berulang',
            ];
            $permBlocks[] = "{$dehidName}\n- Tanda penurunan cairan tubuh tercatat";
        }

        if (preg_match('/(ekskoriasi|lecet.*oue|orifisium\s+uretra)/i', $clinicalCorpus) && ($complication['name'] ?? '') === '') {
            $complication = [
                'name' => 'Ekskoriasi OUE',
                'pdx' => '- Evaluasi lokal area perineum / OUE',
                'ptx' => '- Kompres NaCl 0,9% hangat dan salep pelindung kulit bila perlu',
                'pmx' => '- Perbaikan eritema dan tanda infeksi sekunder lokal',
                'education' => '- Ganti popok secara berkala dan jaga kebersihan area perineum',
            ];
            $permBlocks[] = "Ekskoriasi OUE\n- Temuan iritasi lokal sekitar OUE";
        }

        if (preg_match('/(hiperglikem|gda|gds|glukosa\s*4\+|glukosuria|polidips|poliuri|\bdm\b|diabetes)/i', $clinicalCorpus)) {
            $candidates[] = [
                'name' => 'DM Hiperglikemi',
                'pdx' => "- GDA serial\n- BGA / keton darah\n- Fungsi ginjal & elektrolit",
                'ptx' => "- Rehidrasi IV NaCl 0,9%\n- Evaluasi insulin sesuai protokol & status kalium",
                'pmx' => "- TTV, kesadaran, dan GDA berkala\n- Asupan cairan dan produksi urin",
                'education' => "- Kepatuhan pengobatan dan pengaturan nutrisi\n- Kontrol rutin kadar gula darah",
            ];
            $permBlocks[] = "DM Hiperglikemi\n- Temuan klinis/lab glukosa meningkat";
        }

        if (preg_match('/(leukosituria|bakteriuria|infeksi saluran kemih|\bisk\b|kencing keruh|bakteri\s+\d+|leukosit\s+\d{3,})/i', $clinicalCorpus)) {
            $candidates[] = [
                'name' => 'Infeksi Saluran Kemih (ISK)',
                'pdx' => "- Urinalisis lengkap\n- Kultur urin & uji kepekaan antibiotik",
                'ptx' => "- Antibiotik empiris sesuai indikasi klinis\n- Hidrasi adekuat",
                'pmx' => "- Keluhan berkemih & suhu tubuh\n- Evaluasi respon terapi dan urinalisis ulang",
                'education' => "- Menjaga kebersihan area urogenital\n- Anjuran asupan cairan cukup",
            ];
            $permBlocks[] = "Infeksi Saluran Kemih (ISK)\n- Temuan urinalisis/bakteriuria";
        }

        if (preg_match('/(hipokalem|kalium.*\(l\)|kalium\s*(darah)?\s*[:=]?\s*[12]\.\d|\bk\s*[:=]?\s*[12]\.\d)/i', $clinicalCorpus)) {
            $candidates[] = [
                'name' => 'Hipokalemia',
                'pdx' => "- Serum elektrolit serial\n- EKG untuk evaluasi gelombang T/QT",
                'ptx' => '- Koreksi kalium intravena/oral sesuai derajat & protokol klinis',
                'pmx' => '- TTV, irama jantung, dan kadar kalium ulang',
                'education' => '- Kepatuhan terapi koreksi elektrolit',
            ];
            $permBlocks[] = "Hipokalemia\n- Penurunan kadar kalium tercatat";
        }

        if (preg_match('/(hiponatrem|natrium.*\(l\)|natrium\s*(darah)?\s*[:=]?\s*1[0-2]\d|\bna\s*[:=]?\s*1[0-2]\d)/i', $clinicalCorpus)) {
            $candidates[] = [
                'name' => 'Hiponatremia',
                'pdx' => "- Serum elektrolit serial\n- Osmolalitas serum bila diperlukan",
                'ptx' => '- Koreksi natrium bertahap sesuai status volume & klinis',
                'pmx' => '- Status neurologis, hidrasi, dan kadar natrium berkala',
                'education' => '- Kepatuhan pembatasan/pengaturan cairan dan obat',
            ];
            $permBlocks[] = "Hiponatremia\n- Penurunan kadar natrium tercatat";
        }

        if (preg_match('/(pneumonia|infiltrat|ronki\s*\+|sesak|dyspnea)/i', $clinicalCorpus)) {
            $isPneumonia = (bool) preg_match('/(pneumonia|infiltrat|ronki)/i', $clinicalCorpus);
            $name = $isPneumonia ? 'Suspek Pneumonia / Gangguan Respirasi' : 'Observasi Dyspnea';
            $candidates[] = [
                'name' => $name,
                'pdx' => '- Darah lengkap, foto toraks evaluasi, dan analisis gas darah bila perlu',
                'ptx' => "- Oksigenasi sesuai target SpO2\n- Terapi definitif/suportif sesuai etiologi",
                'pmx' => '- Frekuensi napas, SpO2, dan usaha napas',
                'education' => '- Posisi setengah duduk dan tanda bahaya sesak memberat',
            ];
            $permBlocks[] = "{$name}\n- Temuan klinis/penunjang respirasi";
        }

        if (preg_match('/(anemia|hemoglobin.*\(l\)|hematokrit.*\(l\)|mikrosit)/i', $clinicalCorpus)) {
            $candidates[] = [
                'name' => 'Anemia / Penurunan Hematokrit',
                'pdx' => '- Darah lengkap, indeks eritrosit, apusan darah tepi / profil besi',
                'ptx' => '- Evaluasi etiologi & terapi suportif sesuai indikasi',
                'pmx' => '- TTV, tanda perdarahan, dan kadar Hb/Hematokrit ulang',
                'education' => '- Asupan nutrisi adekuat dan kepatuhan kontrol',
            ];
            $permBlocks[] = "Anemia / Penurunan Hematokrit\n- Penurunan parameter eritrosit tercatat";
        }

        if (preg_match('/(tinea|jamur\s*\d+|jamur)/i', $clinicalCorpus) && ($complication['name'] ?? '') === '') {
            $complication = [
                'name' => 'Tinea / Infeksi Jamur',
                'pdx' => "- Pemeriksaan KOH 10–20%\n- Kultur jamur bila diperlukan",
                'ptx' => '- Terapi antijamur topikal/sistemik sesuai evaluasi klinis',
                'pmx' => '- Evaluasi lesi kulit & keluhan gatal',
                'education' => '- Menjaga kebersihan dan area kulit tetap kering',
            ];
            $permBlocks[] = "Tinea / Infeksi Jamur\n- Temuan klinis/lab infeksi jamur";
        }

        $dxPrimary = $candidates[0] ?? null;
        if ($dxPrimary === null) {
            $chief = trim((string) ($s['chief_complaint'] ?? ''));
            $dxPrimary = [
                'name' => $chief !== '' ? 'Observasi Klinis: '.ucfirst($this->expandClinicalShorthand($chief)) : 'Observasi Klinis Pasien',
                'pdx' => '- Evaluasi laboratorium darah & penunjang sesuai temuan klinis',
                'ptx' => '- Terapi suportif dan simtomatis sesuai kondisi klinis pasien',
                'pmx' => '- Pemantauan tanda vital (TD, Nadi, RR, Suhu, SpO2) dan keluhan',
                'education' => '- Edukasi kondisi klinis, kepatuhan terapi, dan tanda bahaya',
            ];
            if ($chief !== '') {
                $permBlocks[] = $dxPrimary['name']."\n- Keluhan utama tercatat";
            }
        }

        $dxSec1 = $candidates[1] ?? $emptyDx;
        $dxSec2 = $candidates[2] ?? $emptyDx;
        $dxSec3 = $candidates[3] ?? $emptyDx;

        return [
            'permanent_problem_list' => implode("\n", $permBlocks),
            'dx_primary' => $dxPrimary,
            'dx_secondary_1' => $dxSec1,
            'dx_secondary_2' => $dxSec2,
            'dx_secondary_3' => $dxSec3,
            'dx_complication' => $complication,
            'differential_diagnosis' => '',
            'medication_plan' => '',
        ];
    }

    /**
     * Preserve non-empty doctor-entered structured Morning Report fields when AI/fallback runs.
     */
    protected function mergeWithExistingStructured(?array $existing, ?array $generated): ?array
    {
        if (! is_array($existing) || $existing === []) {
            return $generated;
        }
        if (! is_array($generated) || $generated === []) {
            return $existing;
        }

        $isBlank = fn ($val): bool => in_array($this->flattenAiText($val), ['', '-'], true);

        foreach ($existing as $key => $value) {
            if ($key === 'polished_histories') {
                continue;
            }
            if ($key === 'pediatric' && is_array($value)) {
                $mergedPed = array_replace_recursive(
                    is_array($generated['pediatric'] ?? null) ? $generated['pediatric'] : [],
                    $value
                );
                if (trim((string) ($mergedPed['lab_blood_impression_numbered'] ?? '')) === '' && ! empty($generated['pediatric_lab_blood_numbered'])) {
                    $mergedPed['lab_blood_impression_numbered'] = $generated['pediatric_lab_blood_numbered'];
                }
                if (trim((string) ($mergedPed['lab_urine_impression_1'] ?? '')) === '' && ! empty($generated['pediatric_lab_urine_1'])) {
                    $mergedPed['lab_urine_impression_1'] = $generated['pediatric_lab_urine_1'];
                }
                if (trim((string) ($mergedPed['lab_urine_impression_2'] ?? '')) === '' && ! empty($generated['pediatric_lab_urine_2'])) {
                    $mergedPed['lab_urine_impression_2'] = $generated['pediatric_lab_urine_2'];
                }
                $generated['pediatric'] = $mergedPed;

                continue;
            }
            if (is_array($value) && ! array_is_list($value)) {
                $genSub = is_array($generated[$key] ?? null) ? $generated[$key] : [];
                foreach ($value as $subKey => $subVal) {
                    if (! $isBlank($subVal)) {
                        $genSub[$subKey] = is_array($subVal) ? $this->flattenAiText($subVal) : $subVal;
                    }
                }
                $generated[$key] = $genSub;
            } elseif (! $isBlank($value)) {
                $generated[$key] = is_array($value) ? $this->flattenAiText($value) : $value;
            }
        }

        return $generated;
    }

    /**
     * Expand common Indonesian clinical shorthand into professional wording without altering numbers or facts.
     */
    protected function expandClinicalShorthand(?string $text): string
    {
        $value = trim((string) $text);
        if ($value === '') {
            return '-';
        }

        $replacements = [
            '/\bgabisa\b/i' => 'tidak dapat',
            '/\bgaada\b/i' => 'tidak ada',
            '/\bga\b/i' => 'tidak',
            '/\bgk\b/i' => 'tidak',
            '/\btdk\b/i' => 'tidak',
            '/\bkalo\b/i' => 'apabila',
            '/\bsampe\b/i' => 'sampai',
            '/\byg\b/i' => 'yang',
            '/\bdgn\b/i' => 'dengan',
            '/\bdg\b/i' => 'dengan',
            '/\bkrn\b/i' => 'karena',
            '/\butk\b/i' => 'untuk',
            '/\bsdh\b/i' => 'sudah',
            '/\bblm\b/i' => 'belum',
            '/\bos\b/i' => 'pasien',
            '/\b(\d+)\s*hr\b/i' => '$1 hari',
            '/\b(\d+)\s*bln\b/i' => '$1 bulan',
            '/\b(\d+)\s*thn\b/i' => '$1 tahun',
            '/\b(\d+)\s*mgg\b/i' => '$1 minggu',
            '/\bbb\b/i' => 'berat badan',
            '/\bbak\b/i' => 'buang air kecil (BAK)',
            '/\bbab\b/i' => 'buang air besar (BAB)',
        ];

        $expanded = preg_replace(array_keys($replacements), array_values($replacements), $value) ?? $value;

        return trim($expanded);
    }

    /**
     * Polish all non-empty patient history ("Riwayat") fields into formal Morning Report Indonesian sentences.
     *
     * @return array<string, string>
     */
    protected function buildPolishedHistories(array $data): array
    {
        $s = is_array($data['subjective'] ?? null) ? $data['subjective'] : [];
        $mr = is_array($data['morning_report_structured'] ?? null) ? $data['morning_report_structured'] : [];
        $ped = is_array($mr['pediatric'] ?? null) ? $mr['pediatric'] : [];

        $candidates = [
            'past_medical_history' => $s['past_medical_history'] ?? null,
            'allergy_history' => $s['allergy_history'] ?? null,
            'medication_history' => $s['medication_history'] ?? null,
            'family_history' => $s['family_history'] ?? null,
            'hospitalization_history' => $s['hospitalization_history'] ?? null,
            'social_history' => $s['social_history'] ?? null,
            'immunization_history' => $ped['immunization_history'] ?? null,
            'prenatal_history' => $ped['prenatal_history'] ?? null,
            'natal_history' => $ped['natal_history'] ?? null,
            'neonatal_history' => $ped['neonatal_history'] ?? null,
            'feeding_asi' => $ped['feeding_asi'] ?? null,
            'feeding_sufor' => $ped['feeding_sufor'] ?? null,
            'feeding_mpasi' => $ped['feeding_mpasi'] ?? null,
            'feeding_family' => $ped['feeding_family'] ?? null,
            'dev_gross_motor' => $ped['dev_gross_motor'] ?? null,
            'dev_fine_motor' => $ped['dev_fine_motor'] ?? null,
            'dev_speech' => $ped['dev_speech'] ?? null,
            'dev_social' => $ped['dev_social'] ?? null,
        ];

        $polished = [];
        foreach ($candidates as $field => $rawVal) {
            $clean = trim((string) $rawVal);
            if ($clean === '') {
                continue;
            }
            $polished[$field] = $this->polishHistoryField($field, $clean);
        }

        return $polished;
    }

    protected function polishHistoryField(string $field, string $raw): string
    {
        $negativeMap = [
            'past_medical_history' => 'Riwayat keluhan serupa sebelumnya disangkal.',
            'allergy_history' => 'Riwayat alergi makanan dan obat-obatan disangkal.',
            'medication_history' => 'Riwayat pengobatan sebelumnya disangkal.',
            'family_history' => 'Riwayat anggota keluarga dengan keluhan serupa dan penyakit kronis/infeksi menahun disangkal.',
            'hospitalization_history' => "Riwayat menjalani rawat inap (MRS) disangkal.\nRiwayat tindakan operasi sebelumnya disangkal.",
            'immunization_history' => 'Riwayat imunisasi disangkal / belum dilakukan.',
            'feeding_asi' => 'Pasien tidak mendapatkan ASI.',
            'feeding_sufor' => 'Pasien tidak mendapatkan susu formula.',
            'feeding_mpasi' => 'Pasien belum mendapatkan MPASI.',
            'feeding_family' => 'Pasien belum mendapatkan makanan keluarga.',
        ];

        $lines = array_values(array_filter(array_map(
            static fn (string $line): string => ltrim(trim($line), "-•●* \t"),
            preg_split('/\r\n|\r|\n/', $raw) ?: []
        )));

        if ($lines === []) {
            return $raw;
        }

        if (count($lines) === 1 && preg_match('/^(?:-|−|\(-\)|tidak\s*ada|disangkal|gaada|ga\s*ada|ga\s*pernah|gapernah|tidak\s*pernah|belum|blm|nihil|negatif|riwayat\s+(?:alergi|opname|mrs|operasi)\s*:\s*\(-\))$/iu', $lines[0])) {
            return $negativeMap[$field] ?? $lines[0];
        }

        $historyReplacements = [
            '/\briw\.?\b/i' => 'riwayat',
            '/\bkel\.?\b/i' => 'keluarga',
            '/\bpx\b/i' => 'pasien',
            '/\bsmrs\b/i' => 'SMRS',
            '/\bbbl\b/i' => 'berat badan lahir (BBL)',
            '/\bpbl\b/i' => 'panjang badan lahir (PBL)',
            '/\bsc\b/i' => 'sectio caesarea (SC)',
            '/\banc\b/i' => 'kontrol antenatal care (ANC)',
            '/\bsufor\b/i' => 'susu formula',
            '/\bmpasi\b/i' => 'MPASI',
            '/\bmrs\b/i' => 'rawat inap (MRS)',
            '/\bop\b/i' => 'operasi',
            '/\b(\d+)\s*x\s*\/\s*hr\b/i' => '$1 kali sehari',
            '/\b(\d+)\s*x\s*\/\s*hari\b/i' => '$1 kali sehari',
            '/\b(\d+)\s*x\b/i' => '$1 kali',
            '/\b(\d+)\s*gr\b/i' => '$1 gram',
            '/\b(\d+)\s*g\b/i' => '$1 gram',
        ];

        $outLines = [];
        foreach ($lines as $line) {
            $expanded = $this->expandClinicalShorthand($line);
            $expanded = preg_replace(array_keys($historyReplacements), array_values($historyReplacements), $expanded) ?? $expanded;
            $expanded = trim((string) preg_replace('/\s{2,}/', ' ', $expanded));
            if ($expanded === '') {
                continue;
            }
            if (preg_match('/^(?:-|−|\(-\)|tidak\s*ada|disangkal|gaada|ga\s*ada|ga\s*pernah|gapernah|tidak\s*pernah|nihil|negatif)$/iu', $expanded)) {
                $outLines[] = $negativeMap[$field] ?? $expanded;

                continue;
            }
            if (preg_match('/^(?:riwayat\s+)?(?:rawat\s+inap\s*\(mrs\)|mrs|opname)\s*(?::\s*)?\(-\)\s*[,;\/&\s]*(?:dan\s+)?(?:riwayat\s+)?(?:operasi|op)\s*(?::\s*)?\(-\)$/iu', $expanded)) {
                $outLines[] = 'Riwayat menjalani rawat inap (MRS) disangkal.';
                $outLines[] = 'Riwayat tindakan operasi sebelumnya disangkal.';

                continue;
            }
            if (preg_match('/^(?:riwayat\s+opname|opname|mrs)\s*:\s*\(-\)$/iu', $expanded)) {
                $outLines[] = 'Riwayat menjalani rawat inap (MRS) disangkal.';

                continue;
            }
            if (preg_match('/^(?:riwayat\s+operasi|operasi)\s*:\s*\(-\)$/iu', $expanded)) {
                $outLines[] = 'Riwayat tindakan operasi sebelumnya disangkal.';

                continue;
            }
            if (preg_match('/^(?:riwayat\s+alergi|alergi)\s*:\s*(?:\(-\)|disangkal|tidak\s+ada)$/iu', $expanded)) {
                $outLines[] = 'Riwayat alergi makanan dan obat-obatan disangkal.';

                continue;
            }

            $firstChar = mb_strtoupper(mb_substr($expanded, 0, 1));
            $expanded = $firstChar.mb_substr($expanded, 1);
            if (! preg_match('/[.!?):]$/', $expanded)) {
                $expanded .= '.';
            }
            $outLines[] = $expanded;
        }

        return $outLines !== [] ? implode("\n", $outLines) : $raw;
    }

    public function testConnection(array $overrides = []): array
    {
        $provider = (string) ($overrides['provider'] ?? $this->settings->get('ai_provider', config('ai_soap.ai.provider', 'antigravity')));
        $model = (string) ($overrides['model'] ?? $this->settings->get('ai_model', config('ai_soap.ai.model', 'default')));
        $apiKey = (string) ($overrides['api_key'] ?? $this->settings->resolveSecret('ai_api_key', 'ai_soap.ai.api_key'));

        if ($provider === 'antigravity') {
            if (! $this->antigravity->isAvailable()) {
                return [
                    'ok' => false,
                    'mode' => 'error',
                    'message' => 'Antigravity CLI (agy) tidak ditemukan pada PATH sistem.',
                ];
            }

            try {
                $res = $this->antigravity->prompt('Balas HANYA dengan JSON valid tanpa markdown: {"ok": true}', $model, null, 45);

                return [
                    'ok' => true,
                    'mode' => 'antigravity',
                    'message' => "Antigravity AI (agy) terhubung dan merespons dalam {$res['duration_ms']} ms.",
                ];
            } catch (Throwable $e) {
                return [
                    'ok' => false,
                    'mode' => 'error',
                    'message' => 'Antigravity AI gagal: '.$e->getMessage(),
                ];
            }
        }

        if ($apiKey === '') {
            return [
                'ok' => false,
                'mode' => 'fallback',
                'message' => 'API Key belum diisi. Sistem saat ini berjalan dengan mode penyusun klinis fallback agar aplikasi tetap dapat diuji.',
            ];
        }

        try {
            $startedAt = microtime(true);
            $testResult = $this->generateFromPayload([
                'exam_date' => now()->format('Y-m-d'),
                'department' => 'Penyakit Dalam',
                'doctor_name' => 'dr. Uji Koneksi',
                'patient' => [
                    'full_name' => 'Pasien Uji Koneksi',
                    'medical_record_number' => 'RM-TEST',
                    'gender_label' => 'Laki-laki',
                    'age' => 40,
                ],
                'subjective' => ['chief_complaint' => 'Demam 2 hari'],
                'objective' => ['blood_pressure' => '120/80', 'heart_rate' => '80', 'temperature' => '38.0'],
                'assessment' => ['diagnosis' => 'Observasi febris'],
                'planning' => ['therapy' => 'Rehidrasi oral dan antipiretik'],
            ], null, $overrides);

            $ms = (int) round((microtime(true) - $startedAt) * 1000);

            return [
                'ok' => true,
                'mode' => $testResult['status'],
                'message' => "Koneksi ke provider {$provider} ({$model}) berhasil dalam {$ms} ms.",
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'mode' => 'error',
                'message' => 'Koneksi gagal: '.$e->getMessage(),
            ];
        }
    }

    public function buildClinicalPayload(SoapRecord $soapRecord): array
    {
        $detail = $soapRecord->detail;
        $patient = $soapRecord->patient;
        $doctor = $soapRecord->doctor;

        return [
            'soap_code' => $soapRecord->soap_code,
            'exam_date' => $soapRecord->exam_date?->format('Y-m-d'),
            'department' => $soapRecord->department,
            'doctor_name' => $doctor?->full_name_with_title ?? $soapRecord->creator?->name,
            'patient' => [
                'full_name' => $patient?->full_name,
                'medical_record_number' => $patient?->medical_record_number,
                'gender' => $patient?->gender,
                'gender_label' => $patient?->gender_label,
                'age' => $patient?->computed_age,
                'address' => $patient?->address,
                'religion' => $patient?->religion,
                'education_level' => $patient?->education_level,
                'occupation' => $patient?->occupation,
            ],
            'subjective' => [
                'anamnesis_type' => $detail->anamnesis_type,
                'chief_complaint' => $detail->chief_complaint,
                'complaint_onset' => $detail->complaint_onset,
                'complaint_location' => $detail->complaint_location,
                'complaint_quality' => $detail->complaint_quality,
                'complaint_quantity' => $detail->complaint_quantity,
                'complaint_chronology' => $detail->complaint_chronology,
                'aggravating_factors' => $detail->aggravating_factors,
                'relieving_factors' => $detail->relieving_factors,
                'associated_symptoms' => $detail->associated_symptoms,
                'history_of_present_illness' => $detail->history_of_present_illness,
                'past_medical_history' => $detail->past_medical_history,
                'hospitalization_history' => $detail->hospitalization_history,
                'family_history' => $detail->family_history,
                'medication_history' => $detail->medication_history,
                'allergy_history' => $detail->allergy_history,
                'social_history' => $detail->social_history,
            ],
            'objective' => [
                'general_condition' => $detail->general_condition,
                'gcs' => $detail->gcs,
                'blood_pressure' => $detail->blood_pressure,
                'heart_rate' => $detail->heart_rate,
                'temperature' => $detail->temperature,
                'respiratory_rate' => $detail->respiratory_rate,
                'oxygen_saturation' => $detail->oxygen_saturation,
                'physical_examination' => $detail->physical_examination,
                'exam_head_neck' => $detail->exam_head_neck,
                'exam_thorax' => $detail->exam_thorax,
                'exam_abdomen' => $detail->exam_abdomen,
                'exam_extremities' => $detail->exam_extremities,
                'supporting_examination' => $detail->supporting_examination,
                'lab_blood' => $detail->lab_blood,
                'lab_urine' => $detail->lab_urine,
                'ekg_findings' => $detail->ekg_findings,
                'cxr_findings' => $detail->cxr_findings,
            ],
            'assessment' => [
                'diagnosis' => $detail->diagnosis,
                'secondary_diagnoses' => $detail->secondary_diagnoses,
                'complication_diagnoses' => $detail->complication_diagnoses,
                'differential_diagnosis' => $detail->differential_diagnosis,
                'medical_problems' => $detail->medical_problems,
                'temporary_problem_list' => $detail->temporary_problem_list,
                'permanent_problem_list' => $detail->permanent_problem_list,
            ],
            'planning' => [
                'diagnostic_plan' => $detail->diagnostic_plan,
                'therapy' => $detail->therapy,
                'medication_plan' => $detail->medication_plan,
                'monitoring_plan' => $detail->monitoring_plan,
                'education' => $detail->education,
                'follow_up_plan' => $detail->follow_up_plan,
            ],
            'morning_report_structured' => $detail->morning_report_structured_json ?? [],
        ];
    }

    protected function parseAiResponse(string $rawContent, array $clinicalData): array
    {
        $cleaned = trim($rawContent);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $cleaned, $m)) {
            $cleaned = $m[1];
        }

        $decoded = json_decode($cleaned, true);
        if (! is_array($decoded)) {
            $fallback = $this->generateDeterministicFallback($clinicalData);
            $fallback['morning_report_narrative'] = $rawContent !== '' ? $rawContent : $fallback['morning_report_narrative'];

            return $fallback;
        }

        $fallback = $this->generateDeterministicFallback($clinicalData);
        $decodedStructured = is_array($decoded['morning_report_structured'] ?? null)
            ? $this->normalizeAiStructured($decoded['morning_report_structured'])
            : [];

        $subjectiveText = $this->flattenAiText($decoded['subjective'] ?? null);
        $objectiveText = $this->flattenAiText($decoded['objective'] ?? null);
        $assessmentText = $this->flattenAiText($decoded['assessment'] ?? null);
        $planningText = $this->flattenAiText($decoded['planning'] ?? null);
        $narrativeText = $this->flattenAiText($decoded['morning_report_narrative'] ?? null);

        $mergedStructured = $fallback['morning_report_structured'];
        if ($decodedStructured !== []) {
            if (isset($decodedStructured['dx_primary'])) {
                unset(
                    $mergedStructured['dx_primary'],
                    $mergedStructured['dx_secondary_1'],
                    $mergedStructured['dx_secondary_2'],
                    $mergedStructured['dx_secondary_3'],
                    $mergedStructured['dx_complication'],
                    $mergedStructured['differential_diagnosis'],
                    $mergedStructured['medication_plan']
                );
            }
            $mergedStructured = array_replace_recursive($mergedStructured, $decodedStructured);
        }

        return [
            'subjective' => $subjectiveText !== '' ? $subjectiveText : $fallback['subjective'],
            'objective' => $objectiveText !== '' ? $objectiveText : $fallback['objective'],
            'assessment' => $assessmentText !== '' ? $assessmentText : $fallback['assessment'],
            'planning' => $planningText !== '' ? $planningText : $fallback['planning'],
            'morning_report_narrative' => $narrativeText !== '' ? $narrativeText : $fallback['morning_report_narrative'],
            'missing_fields' => is_array($decoded['missing_fields'] ?? null)
                ? array_values(array_filter(array_map(fn ($item): string => $this->flattenAiText($item), $decoded['missing_fields']), static fn (string $v): bool => $v !== ''))
                : $fallback['missing_fields'],
            'morning_report_structured' => $mergedStructured,
        ];
    }

    /**
     * Normalize AI-returned morning_report_structured so dx_* are always associative arrays
     * and placeholder markers like "[Belum terisi...]" do not overwrite deterministic fallbacks.
     */
    protected function normalizeAiStructured(array $structured): array
    {
        $isBlankMarker = function (mixed $val): bool {
            $t = $this->flattenAiText($val);

            return $t === '' || $t === '-' || str_starts_with($t, '[Belum terisi');
        };

        $dxKeys = ['dx_primary', 'dx_secondary_1', 'dx_secondary_2', 'dx_secondary_3', 'dx_complication'];
        foreach ($dxKeys as $dxKey) {
            if (! array_key_exists($dxKey, $structured)) {
                continue;
            }
            $val = $structured[$dxKey];
            if (! is_array($val) || array_is_list($val)) {
                $flat = $this->flattenAiText($val);
                if ($isBlankMarker($flat)) {
                    unset($structured[$dxKey]);
                } else {
                    $structured[$dxKey] = ['name' => $flat];
                }
            } else {
                foreach ($val as $subKey => $subVal) {
                    $flatSub = $this->flattenAiText($subVal);
                    if ($isBlankMarker($flatSub)) {
                        unset($val[$subKey]);
                    } else {
                        $val[$subKey] = $flatSub;
                    }
                }
                if ($val === []) {
                    unset($structured[$dxKey]);
                } else {
                    $structured[$dxKey] = $val;
                }
            }
        }

        foreach ($structured as $key => $value) {
            if (in_array($key, $dxKeys, true) || $key === 'pediatric') {
                continue;
            }
            if ($key === 'polished_histories' && is_array($value) && ! array_is_list($value)) {
                $cleanHist = [];
                foreach ($value as $hKey => $hVal) {
                    $hFlat = $this->flattenAiText($hVal);
                    if (! $isBlankMarker($hFlat)) {
                        $cleanHist[(string) $hKey] = $hFlat;
                    }
                }
                if ($cleanHist !== []) {
                    $structured['polished_histories'] = $cleanHist;
                } else {
                    unset($structured['polished_histories']);
                }

                continue;
            }
            $flatValue = $this->flattenAiText($value);
            if ($isBlankMarker($flatValue)) {
                unset($structured[$key]);
            } else {
                $structured[$key] = $flatValue;
            }
        }

        return $structured;
    }

    protected function flattenAiText(mixed $val): string
    {
        if ($val === null || is_bool($val)) {
            return '';
        }

        if (is_scalar($val)) {
            return trim((string) $val);
        }

        if (! is_array($val) || $val === []) {
            return '';
        }

        return implode("\n", $this->flattenAiLines($val));
    }

    /**
     * Flatten AI JSON arrays (string lists, titled objects, or associative maps) into clean text lines.
     *
     * @return list<string>
     */
    protected function flattenAiLines(array $items): array
    {
        $lines = [];
        $headingKeys = ['title', 'name', 'problem', 'diagnosis', 'header', 'heading', 'label', 'kategori', 'masalah'];
        $wrapperKeys = ['text', 'value', 'content', 'summary', 'description'];

        if (! array_is_list($items)) {
            $heading = '';
            $consumedKey = null;
            foreach ($headingKeys as $hKey) {
                if (isset($items[$hKey]) && is_scalar($items[$hKey]) && ! is_bool($items[$hKey])) {
                    $candidate = trim((string) $items[$hKey]);
                    if ($candidate !== '') {
                        $heading = $candidate;
                        $consumedKey = $hKey;
                        break;
                    }
                }
            }

            if ($heading !== '') {
                $lines[] = $heading;
                foreach ($items as $subKey => $subVal) {
                    if ($subKey === $consumedKey) {
                        continue;
                    }
                    $subLines = $subVal === null || is_bool($subVal)
                        ? []
                        : (is_array($subVal) ? $this->flattenAiLines($subVal) : array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $subVal) ?: [])));
                    foreach ($subLines as $subLine) {
                        $lines[] = preg_match('/^([-•*]|\d+\.)\s/', $subLine) ? $subLine : '- '.$subLine;
                    }
                }

                return $lines;
            }

            foreach ($items as $key => $subVal) {
                $subLines = $subVal === null || is_bool($subVal)
                    ? []
                    : (is_array($subVal) ? $this->flattenAiLines($subVal) : array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $subVal) ?: [])));
                if ($subLines === []) {
                    continue;
                }

                $keyStr = trim((string) $key);
                if (is_string($key) && $keyStr !== '' && ! ctype_digit($keyStr) && ! in_array(strtolower($keyStr), $wrapperKeys, true)) {
                    if (is_array($subVal)) {
                        $lines[] = $keyStr;
                        foreach ($subLines as $subLine) {
                            $lines[] = preg_match('/^([-•*]|\d+\.)\s/', $subLine) ? $subLine : '- '.$subLine;
                        }
                    } else {
                        $lines[] = $keyStr.': '.implode(' ', $subLines);
                    }
                } else {
                    foreach ($subLines as $subLine) {
                        $lines[] = $subLine;
                    }
                }
            }

            return $lines;
        }

        foreach ($items as $item) {
            if ($item === null || is_bool($item)) {
                continue;
            }
            if (is_array($item)) {
                foreach ($this->flattenAiLines($item) as $nestedLine) {
                    if ($nestedLine !== '') {
                        $lines[] = $nestedLine;
                    }
                }
            } else {
                $text = trim((string) $item);
                if ($text !== '') {
                    $lines[] = $text;
                }
            }
        }

        return $lines;
    }

    protected function formatGeminiErrorMessage(int $status, string $body): string
    {
        if ($status === 503) {
            return 'Server Google Gemini sedang sibuk sementara (HTTP 503). Silakan coba ulang beberapa saat lagi.';
        }

        if ($status === 429) {
            return 'Batas permintaan Google Gemini tercapai sementara (HTTP 429). Silakan coba ulang beberapa saat lagi.';
        }

        $decoded = json_decode($body, true);
        $apiMessage = is_array($decoded) ? trim((string) data_get($decoded, 'error.message', '')) : '';

        return $apiMessage !== ''
            ? "Gemini API gagal (HTTP {$status}): {$apiMessage}"
            : "Gemini API gagal (HTTP {$status}).";
    }
}
