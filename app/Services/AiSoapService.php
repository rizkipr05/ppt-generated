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
                $detail->update([
                    'ai_subjective' => $result['subjective'],
                    'ai_objective' => $result['objective'],
                    'ai_assessment' => $result['assessment'],
                    'ai_planning' => $result['planning'],
                    'missing_info_notes' => $result['missing_fields'],
                    'morning_report_structured_json' => $result['morning_report_structured'] ?? null,
                ]);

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
        $provider = (string) ($overrides['provider'] ?? $this->settings->get('ai_provider', config('ai_soap.ai.provider', 'antigravity')));
        $model = (string) ($overrides['model'] ?? $this->settings->get('ai_model', config('ai_soap.ai.model', 'default')));
        $endpoint = (string) ($overrides['endpoint'] ?? $this->settings->get('ai_endpoint', config('ai_soap.ai.endpoint', 'https://api.openai.com/v1/chat/completions')));
        $apiKey = (string) ($overrides['api_key'] ?? $this->settings->resolveSecret('ai_api_key', 'ai_soap.ai.api_key'));
        $systemPrompt = $customPrompt ?: (string) $this->settings->get('ai_system_prompt', config('ai_soap.ai.system_prompt'));
        $fallbackEnabled = (bool) $this->settings->get('ai_fallback_enabled', config('ai_soap.ai.fallback_enabled', true));
        $timeout = (int) config('ai_soap.ai.timeout', 120);

        $userMessage = "Berikut data klinis pasien (gunakan HANYA fakta di bawah ini):\n"
            .json_encode($clinicalData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $rawContent = '';
        $promptTokens = null;
        $completionTokens = null;

        if ($provider === 'antigravity') {
            if (! $this->antigravity->isAvailable()) {
                if (! $fallbackEnabled) {
                    throw new \RuntimeException('Antigravity CLI (agy) tidak ditemukan dan mode fallback dinonaktifkan.');
                }
                $fallback = $this->generateDeterministicFallback($clinicalData);
                $fallback['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

                return $fallback;
            }

            $fullPrompt = $systemPrompt."\n\n".$userMessage;
            $cliResult = $this->antigravity->prompt($fullPrompt, $model, null, $timeout);
            $rawContent = $cliResult['output'];
            $endpoint = 'antigravity-cli';
        } elseif ($apiKey === '') {
            if (! $fallbackEnabled) {
                throw new \RuntimeException('API Key AI belum dikonfigurasi dan mode fallback dinonaktifkan.');
            }

            $fallback = $this->generateDeterministicFallback($clinicalData);
            $fallback['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

            return $fallback;
        } elseif ($provider === 'gemini') {
            $geminiModel = $model !== '' && strtolower($model) !== 'default'
                ? $model
                : 'gemini-3.5-flash-lite';
            $model = $geminiModel;

            $geminiUrl = $endpoint !== '' && str_contains($endpoint, 'generativelanguage')
                ? $endpoint
                : "https://generativelanguage.googleapis.com/v1beta/models/{$geminiModel}:generateContent";

            $endpoint = preg_replace('/([?&])key=[^&]+(&?)/', '$1', $geminiUrl) ?: $geminiUrl;
            $endpoint = rtrim($endpoint, '?&');

            $request = Http::timeout($timeout);
            if (! str_contains($geminiUrl, 'key=')) {
                $request = $request->withHeaders(['x-goog-api-key' => $apiKey]);
            }

            $response = null;
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $response = $request->post($geminiUrl, [
                    'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => [['parts' => [['text' => $userMessage]]]],
                    'generationConfig' => [
                        'temperature' => 0.15,
                        'responseMimeType' => 'application/json',
                    ],
                ]);

                if ($response->successful() || ! in_array($response->status(), [429, 503], true) || $attempt === 2) {
                    break;
                }

                usleep(400000);
            }

            if (! $response->successful()) {
                throw new \RuntimeException($this->formatGeminiErrorMessage($response->status(), $response->body()));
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

        $parsed = $this->parseAiResponse($rawContent, $clinicalData);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        return [
            'status' => 'success',
            'provider' => $provider,
            'model' => $model,
            'endpoint' => $endpoint,
            'subjective' => $parsed['subjective'],
            'objective' => $parsed['objective'],
            'assessment' => $parsed['assessment'],
            'planning' => $parsed['planning'],
            'morning_report_narrative' => $parsed['morning_report_narrative'],
            'missing_fields' => $parsed['missing_fields'],
            'morning_report_structured' => $parsed['morning_report_structured'],
            'raw_response' => $rawContent,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'duration_ms' => $durationMs,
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

        $secList = array_values(array_filter(array_map(
            'trim',
            preg_split('/\r\n|\r|\n|;/', (string) ($a['secondary_diagnoses'] ?? '')) ?: []
        )));
        $compList = array_values(array_filter(array_map(
            'trim',
            preg_split('/\r\n|\r|\n|;/', (string) ($a['complication_diagnoses'] ?? '')) ?: []
        )));

        $pdx = trim((string) ($p['diagnostic_plan'] ?? '')) ?: '-';
        $ptx = trim(implode("\n", array_filter([
            $p['therapy'] ?? '',
            $p['medication_plan'] ?? '',
        ]))) ?: '-';
        $pmx = trim((string) ($p['monitoring_plan'] ?? $p['follow_up_plan'] ?? '')) ?: '-';
        $edu = trim((string) ($p['education'] ?? '')) ?: '-';

        return [
            'lab_blood_summary' => trim((string) ($o['lab_blood'] ?? '')) ?: '-',
            'lab_chemistry_summary' => '-',
            'lab_blood_impression' => trim((string) ($o['supporting_examination'] ?? '')) ?: '-',
            'lab_urine_summary' => trim((string) ($o['lab_urine'] ?? '')) ?: '-',
            'lab_urine_impression' => '-',
            'ekg_findings' => trim((string) ($o['ekg_findings'] ?? '')) ?: '-',
            'cxr_findings' => trim((string) ($o['cxr_findings'] ?? '')) ?: '-',
            'problem_id_subjective_1' => 'KU: '.(($s['chief_complaint'] ?? '') ?: '-')."\nRPS:\n".(($s['history_of_present_illness'] ?? '') ?: '-'),
            'problem_id_objective_1' => 'KU: '.(($o['general_condition'] ?? '') ?: '-')."\nGCS: ".(($o['gcs'] ?? '') ?: '-')."\nTTV: {$vitalsLine}",
            'temporary_problem_list' => trim((string) ($a['temporary_problem_list'] ?? $a['medical_problems'] ?? '')) ?: '-',
            'permanent_problem_list' => trim((string) ($a['permanent_problem_list'] ?? $a['diagnosis'] ?? '')) ?: '-',
            'problem_id_subjective_2' => 'RPD: '.(($s['past_medical_history'] ?? '') ?: '-')
                .(filled($s['hospitalization_history'] ?? null) ? "\nRiwayat MRS: ".trim((string) $s['hospitalization_history']) : '')
                ."\nRPK: ".(($s['family_history'] ?? '') ?: '-')
                ."\nRPO: ".(($s['medication_history'] ?? '') ?: '-')
                ."\nR. Alergi: ".(($s['allergy_history'] ?? '') ?: '-')
                ."\nR. Sosial: ".(($s['social_history'] ?? '') ?: '-'),
            'problem_id_objective_2' => 'Lab Darah: '.($o['lab_blood'] ?? '-')
                ."\nLab Urine: ".($o['lab_urine'] ?? '-')
                ."\nCXR: ".($o['cxr_findings'] ?? '-'),
            'temporary_problem_list_2' => '',
            'permanent_problem_list_2' => '',
            'dx_primary' => [
                'name' => trim((string) ($a['diagnosis'] ?? '')) ?: '-',
                'pdx' => $pdx,
                'ptx' => $ptx,
                'pmx' => $pmx,
                'education' => $edu,
            ],
            'dx_secondary_1' => [
                'name' => $secList[0] ?? '-',
                'pdx' => isset($secList[0]) ? $pdx : '-',
                'ptx' => isset($secList[0]) ? $ptx : '-',
                'pmx' => isset($secList[0]) ? $pmx : '-',
                'education' => isset($secList[0]) ? $edu : '-',
            ],
            'dx_secondary_2' => [
                'name' => $secList[1] ?? '-',
                'pdx' => '-',
                'ptx' => '-',
                'pmx' => '-',
                'education' => '-',
            ],
            'dx_secondary_3' => [
                'name' => $secList[2] ?? '-',
                'pdx' => '-',
                'ptx' => '-',
                'pmx' => '-',
                'education' => '-',
            ],
            'dx_complication' => [
                'name' => $compList[0] ?? '-',
                'pdx' => isset($compList[0]) ? $pdx : '-',
                'ptx' => isset($compList[0]) ? $ptx : '-',
                'pmx' => isset($compList[0]) ? $pmx : '-',
                'education' => isset($compList[0]) ? $edu : '-',
            ],
        ];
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

        return [
            'subjective' => (string) ($decoded['subjective'] ?? $fallback['subjective']),
            'objective' => (string) ($decoded['objective'] ?? $fallback['objective']),
            'assessment' => (string) ($decoded['assessment'] ?? $fallback['assessment']),
            'planning' => (string) ($decoded['planning'] ?? $fallback['planning']),
            'morning_report_narrative' => (string) ($decoded['morning_report_narrative'] ?? $fallback['morning_report_narrative']),
            'missing_fields' => is_array($decoded['missing_fields'] ?? null)
                ? array_values(array_map('strval', $decoded['missing_fields']))
                : $fallback['missing_fields'],
            'morning_report_structured' => is_array($decoded['morning_report_structured'] ?? null)
                ? array_replace_recursive($fallback['morning_report_structured'], $decoded['morning_report_structured'])
                : $fallback['morning_report_structured'],
        ];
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
