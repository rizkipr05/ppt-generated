<?php

namespace App\Services;

use App\Models\AiProcessingLog;
use App\Models\SoapRecord;
use App\Models\User;
use Carbon\Carbon;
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
        if ($ocrEndpoint === '' && ! in_array($ocrProvider, ['gemini_vision', 'gemini'], true)) {
            $ocrEndpoint = (string) $this->settings->get('ai_endpoint', config('ai_soap.ai.endpoint', ''));
        }
        if (in_array($ocrProvider, ['gemini_vision', 'gemini'], true) && ($ocrModel === '' || strtolower($ocrModel) === 'default')) {
            $ocrModel = 'gemini-3.5-flash-lite';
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
                'provider' => $ocrProvider.' (fallback)',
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

    /**
     * Ekstrak dan gabungkan hasil OCR dari beberapa foto formulir SOAP sekaligus.
     *
     * @param  array<int, array{absolutePath: string, mimeType: string, originalName: string}>  $files
     * @return array<string, mixed>
     */
    public function extractFromFiles(
        array $files,
        ?User $user = null,
        ?SoapRecord $soapRecord = null
    ): array {
        if (count($files) === 0) {
            throw new \InvalidArgumentException('Minimal satu foto SOAP harus diunggah.');
        }

        if (count($files) === 1) {
            $single = $files[0];

            return $this->extractFromFile(
                absolutePath: $single['absolutePath'],
                mimeType: $single['mimeType'],
                originalName: $single['originalName'],
                user: $user,
                soapRecord: $soapRecord,
            );
        }

        $scalarFields = [
            'patient_name', 'medical_record_number', 'gender', 'age',
            'address', 'religion', 'education_level', 'occupation',
            'exam_date', 'department', 'anamnesis_type',
            'general_condition', 'gcs', 'blood_pressure', 'heart_rate',
            'temperature', 'respiratory_rate', 'oxygen_saturation',
        ];

        $mergedFields = [];
        $rawTexts = [];
        $lastMode = 'fallback';
        $lastProvider = 'local';

        foreach ($files as $file) {
            $result = $this->extractFromFile(
                absolutePath: $file['absolutePath'],
                mimeType: $file['mimeType'],
                originalName: $file['originalName'],
                user: $user,
                soapRecord: $soapRecord,
            );

            $lastMode = $result['mode'] ?? $lastMode;
            $lastProvider = $result['provider'] ?? $lastProvider;

            $raw = trim((string) ($result['raw_text'] ?? ''));
            if ($raw !== '') {
                $rawTexts[] = "--- {$file['originalName']} ---\n{$raw}";
            }

            $fields = is_array($result['fields'] ?? null) ? $result['fields'] : [];
            foreach ($fields as $key => $value) {
                if (is_array($value)) {
                    $value = implode("\n", array_filter(array_map('strval', $value), fn (string $v): bool => trim($v) !== ''));
                }
                $trimmed = is_scalar($value) ? trim((string) $value) : '';
                if ($trimmed === '') {
                    if (! array_key_exists($key, $mergedFields)) {
                        $mergedFields[$key] = '';
                    }

                    continue;
                }

                $existing = trim((string) ($mergedFields[$key] ?? ''));
                if ($existing === '') {
                    $mergedFields[$key] = $trimmed;

                    continue;
                }

                if (in_array($key, $scalarFields, true)) {
                    continue;
                }

                if (mb_strtolower($existing) === mb_strtolower($trimmed) || str_contains(mb_strtolower($existing), mb_strtolower($trimmed))) {
                    continue;
                }

                $mergedFields[$key] = $existing."\n".$trimmed;
            }
        }

        return [
            'status' => 'success',
            'mode' => $lastMode,
            'provider' => $lastProvider,
            'raw_text' => implode("\n\n", $rawTexts),
            'fields' => $mergedFields,
            'message' => count($files).' foto SOAP berhasil diekstrak dan digabungkan. Harap periksa kembali sebelum disimpan.',
        ];
    }

    public function parseSoapText(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $normalized);

        $fields = [
            'patient_name' => '',
            'medical_record_number' => '',
            'gender' => '',
            'age' => '',
            'address' => '',
            'religion' => '',
            'education_level' => '',
            'occupation' => '',
            'exam_date' => '',
            'department' => '',
            'anamnesis_type' => '',
            'chief_complaint' => '',
            'complaint_onset' => '',
            'complaint_location' => '',
            'complaint_quality' => '',
            'complaint_quantity' => '',
            'complaint_chronology' => '',
            'aggravating_factors' => '',
            'relieving_factors' => '',
            'associated_symptoms' => '',
            'history_of_present_illness' => '',
            'past_medical_history' => '',
            'hospitalization_history' => '',
            'family_history' => '',
            'medication_history' => '',
            'allergy_history' => '',
            'social_history' => '',
            'general_condition' => '',
            'gcs' => '',
            'blood_pressure' => '',
            'heart_rate' => '',
            'temperature' => '',
            'respiratory_rate' => '',
            'oxygen_saturation' => '',
            'physical_examination' => '',
            'exam_head_neck' => '',
            'exam_thorax' => '',
            'exam_abdomen' => '',
            'exam_extremities' => '',
            'supporting_examination' => '',
            'lab_blood' => '',
            'lab_urine' => '',
            'ekg_findings' => '',
            'cxr_findings' => '',
            'diagnosis' => '',
            'secondary_diagnoses' => '',
            'complication_diagnoses' => '',
            'differential_diagnosis' => '',
            'medical_problems' => '',
            'diagnostic_plan' => '',
            'therapy' => '',
            'medication_plan' => '',
            'monitoring_plan' => '',
            'education' => '',
            'follow_up_plan' => '',
        ];

        $inPhysicalExam = false;
        $currentField = null;
        $currentRegion = null;
        $regionItems = [
            'exam_head_neck' => [],
            'exam_thorax' => [],
            'exam_abdomen' => [],
            'exam_extremities' => [],
        ];

        $colonLabelMap = [
            'patient_name' => 'Nama Pasien|Nama|Patient Name',
            'medical_record_number' => 'No\.?\s*RM|Nomor Rekam Medis|Rekam Medis|RM|MRN',
            'gender_raw' => 'Jenis Kelamin|Gender|Sex|JK',
            'age_raw' => 'Umur|Usia|Age',
            'address' => 'Alamat|Address',
            'religion' => 'Agama|Religion',
            'education_level' => 'Pendidikan(?:\s*Terakhir)?|Education',
            'occupation' => 'Pekerjaan|Occupation',
            'exam_date_raw' => 'Tanggal Pemeriksaan|Tanggal MRS|Tanggal|Exam Date',
            'department' => 'Ruangan|Unit Pelayanan|Unit|Poli|Departemen',
            'anamnesis_type' => 'Jenis Anamnesis',
            'chief_complaint' => 'Keluhan Utama|KU|Chief Complaint|S\s*\(Keluhan\)|Subjective',
            'complaint_onset' => 'Onset',
            'complaint_location' => 'Lokasi',
            'complaint_quality' => 'Kualitas',
            'complaint_quantity' => 'Kuantitas',
            'complaint_chronology' => 'Kronologi',
            'history_of_present_illness' => 'Riwayat Penyakit Sekarang|RPS|HPI',
            'past_medical_history' => 'Riwayat Penyakit Dahulu|Riwayat Peny\.?\s*Dahulu|RPD|PMH',
            'hospitalization_history' => 'Riwayat\s*(?:RMS|MRS)|Riwayat\s*Opname|Riwayat\s*Rawat\s*Inap',
            'family_history' => 'Riwayat\s*Peny(?:akit)?\.?\s*Keluarga|RPK',
            'medication_history' => 'Riwayat Pengobatan|RPO|Riwayat Obat',
            'allergy_history' => 'Riwayat Alergi|R\.?\s*Alergi|Alergi',
            'social_history' => 'Riwayat Sosial|R\.?\s*Sosial',
            'supporting_examination' => 'Pemeriksaan Penunjang|Penunjang|Radiologi',
            'lab_blood' => 'Lab Darah|Darah Lengkap|Kimia Darah',
            'lab_urine' => 'Lab Urine|Urinalisa',
            'ekg_findings' => 'Pemeriksaan EKG|EKG',
            'cxr_findings' => 'Pemeriksaan CXR|CXR|Foto Toraks',
            'diagnosis' => 'Dx Utama|Diagnosis Kerja|Diagnosis|Diagnosa|Assessment',
            'secondary_diagnoses' => 'Dx Sekunder|Diagnosis Sekunder',
            'complication_diagnoses' => 'Dx Komplikasi|Komplikasi',
            'differential_diagnosis' => 'Diagnosis Banding|DD',
            'medical_problems' => 'Masalah Medis|Problem Medis',
            'diagnostic_plan' => 'Rencana Pemeriksaan|Diagnosis \(Pdx\)|Pdx|Diagnostic Plan',
            'therapy' => 'Terapi \(Ptx\)|Terapi|Ptx|Tatalaksana|Therapy|Planning',
            'medication_plan' => 'Pengobatan|Terapi Obat|Resep',
            'monitoring_plan' => 'Monitoring \(Pmx\)|Monitoring|Pmx',
            'education' => 'Edukasi|Education',
            'follow_up_plan' => 'Rencana Tindak Lanjut|Follow Up|Kontrol',
        ];

        $genderRaw = '';
        $ageRaw = '';
        $examDateRaw = '';

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^Anamnesis\s+([A-Za-z\s]+?)(?:\s+(\d{1,2}[\/\-]\d{1,2}(?:[\/\-]\d{2,4})?))?$/iu', $trimmed, $hdrMatch)) {
                $deptHint = strtoupper(trim($hdrMatch[1]));
                if ($fields['department'] === '') {
                    $fields['department'] = $deptHint === 'IPD' ? 'Penyakit Dalam' : trim($hdrMatch[1]);
                }
                if ($examDateRaw === '' && ! empty($hdrMatch[2])) {
                    $examDateRaw = $hdrMatch[2];
                }

                continue;
            }

            $marker = 'none';
            $cleanLine = $trimmed;
            if (preg_match('/^(?:[✓✔☑✅]|\[\s*[xXvV]\s*\])\s*(.*)$/u', $cleanLine, $m)) {
                $marker = 'checked';
                $cleanLine = trim($m[1]);
            } elseif (preg_match('/^(?:[○◯⚪●]|\[\s*\])\s*(.*)$/u', $cleanLine, $m)) {
                $marker = 'unchecked';
                $cleanLine = trim($m[1]);
            } else {
                $cleanLine = preg_replace('/^(?:\d+[\.\)]\s*|[-•*]\s*)/u', '', $cleanLine) ?? $cleanLine;
                $cleanLine = trim($cleanLine);
            }

            if ($cleanLine === '') {
                continue;
            }

            if (preg_match('/^(?:Faktor\s*\(\-\)|Faktor\s*Memperingan|Memperingan)(?:\s*[:\-]\s*|\s+)(.*)$/iu', $cleanLine, $m)) {
                $inPhysicalExam = false;
                $currentField = 'relieving_factors';
                $fields['relieving_factors'] = trim($m[1]);

                continue;
            }
            if (preg_match('/^(?:Faktor\s*\(\-\)|Faktor\s*Memperingan)$/iu', $cleanLine)) {
                $inPhysicalExam = false;
                $currentField = null;

                continue;
            }

            if (preg_match('/^(?:Faktor\s*\(\+\)|Faktor\s*Memperberat|Memperberat)(?:\s*[:\-]\s*|\s+)(.*)$/iu', $cleanLine, $m)) {
                $inPhysicalExam = false;
                $currentField = 'aggravating_factors';
                $fields['aggravating_factors'] = trim($m[1]);

                continue;
            }
            if (preg_match('/^(?:Faktor\s*\(\+\)|Faktor\s*Memperberat)$/iu', $cleanLine)) {
                $inPhysicalExam = false;
                $currentField = null;

                continue;
            }

            if (preg_match('/^(?:Gejala\s*Lain(?:nya)?|Keluhan\s*Penyerta|Keluhan\s*Tambahan)(?:\s*[:\-]\s*|\s+)(.*)$/iu', $cleanLine, $m)) {
                $inPhysicalExam = false;
                $currentField = 'associated_symptoms';
                $fields['associated_symptoms'] = trim($m[1]);

                continue;
            }
            if (preg_match('/^(?:Gejala\s*Lain(?:nya)?|Keluhan\s*Penyerta)$/iu', $cleanLine)) {
                $inPhysicalExam = false;
                $currentField = null;

                continue;
            }

            if (preg_match('/^(?:Pemeriksaan\s*Fisik|PF|Physical\s*Exam|Objective)(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                $inPhysicalExam = true;
                $currentField = null;
                $currentRegion = null;
                $inlinePf = trim((string) ($m[1] ?? ''));
                if ($inlinePf !== '') {
                    $fields['physical_examination'] = $inlinePf;
                }

                continue;
            }

            $matchedTopLabel = false;
            foreach ($colonLabelMap as $targetKey => $labelRegex) {
                if (preg_match('/^(?:'.$labelRegex.')\s*[:\-]\s*(.*)$/iu', $cleanLine, $m)) {
                    $val = trim($m[1]);
                    $inPhysicalExam = false;
                    $currentRegion = null;

                    if ($targetKey === 'gender_raw') {
                        $genderRaw = $val;
                        $currentField = null;
                    } elseif ($targetKey === 'age_raw') {
                        $ageRaw = $val;
                        $currentField = null;
                    } elseif ($targetKey === 'exam_date_raw') {
                        $examDateRaw = $val;
                        $currentField = null;
                    } else {
                        $fields[$targetKey] = $val;
                        $currentField = $targetKey;
                    }
                    $matchedTopLabel = true;
                    break;
                }
            }
            if ($matchedTopLabel) {
                continue;
            }

            if (preg_match('/^(?:Keadaan\s*Umum)(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                $val = trim((string) ($m[1] ?? ''));
                if ($val !== '') {
                    $fields['general_condition'] = $val;
                }
                $currentField = null;

                continue;
            }
            if (preg_match('/^GCS(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                $val = trim((string) ($m[1] ?? ''));
                if ($val !== '') {
                    $fields['gcs'] = $val;
                }
                $currentField = null;

                continue;
            }
            if (preg_match('/^(?:TTV|Tanda\s*Vital)$/iu', $cleanLine)) {
                $inPhysicalExam = true;
                $currentField = null;
                $currentRegion = null;

                continue;
            }
            if (preg_match('/^(?:Tekanan\s*Darah|TD|BP)(?:\s*[:\-]\s*|\s+)([0-9]{2,3}\s*\/\s*[0-9]{2,3}.*)$/iu', $cleanLine, $m) || preg_match('/^(?:Tekanan\s*Darah|TD|BP)\s*[:\-]?\s*$/iu', $cleanLine)) {
                if (! empty($m[1])) {
                    $fields['blood_pressure'] = preg_replace('/\s+/', '', trim($m[1])) ?? trim($m[1]);
                }
                $currentField = null;

                continue;
            }
            if (preg_match('/^(?:Nadi|Denyut\s*Nadi|HR)(?:\s*[:\-]\s*|\s+)(.+)$/iu', $cleanLine, $m) || preg_match('/^(?:Nadi|Denyut\s*Nadi|HR)\s*[:\-]?\s*$/iu', $cleanLine)) {
                if (! empty($m[1])) {
                    $fields['heart_rate'] = preg_replace('/[^\d\.]/', '', $m[1]) ?? '';
                }
                $currentField = null;

                continue;
            }
            if (preg_match('/^(?:Respiratory\s*Rate|RR|Laju\s*Napas)(?:\s*[:\-]\s*|\s+)(.+)$/iu', $cleanLine, $m) || preg_match('/^(?:Respiratory\s*Rate|RR|Laju\s*Napas)\s*[:\-]?\s*$/iu', $cleanLine)) {
                if (! empty($m[1])) {
                    $fields['respiratory_rate'] = preg_replace('/[^\d\.]/', '', $m[1]) ?? '';
                }
                $currentField = null;

                continue;
            }
            if (preg_match('/^(?:Suhu\s*Tubuh|Suhu|Temp|T)(?:\s*[:\-]\s*|\s+)([0-9]{2}(?:[\.,][0-9]+)?.*)$/iu', $cleanLine, $m) || preg_match('/^(?:Suhu\s*Tubuh|Suhu|Temp|T)\s*[:\-]?\s*$/iu', $cleanLine)) {
                if (! empty($m[1])) {
                    $fields['temperature'] = str_replace(',', '.', preg_replace('/[^\d\.,]/', '', $m[1]) ?? '');
                }
                $currentField = null;

                continue;
            }
            if (preg_match('/^(?:Saturasi\s*Oksigen|SpO2|Sat\s*O2)(?:\s*[:\-]\s*|\s+)(.+)$/iu', $cleanLine, $m) || preg_match('/^(?:Saturasi\s*Oksigen|SpO2|Sat\s*O2)\s*[:\-]?\s*$/iu', $cleanLine)) {
                if (! empty($m[1])) {
                    $fields['oxygen_saturation'] = preg_replace('/[^\d\.]/', '', $m[1]) ?? '';
                }
                $currentField = null;

                continue;
            }

            if ($inPhysicalExam) {
                if (preg_match('/^(?:Kepala\s*\/\s*Leher|Kepala(?:\s*&\s*Leher)?)(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                    $currentRegion = 'exam_head_neck';
                    if (trim((string) ($m[1] ?? '')) !== '') {
                        $regionItems['exam_head_neck'][] = ['text' => trim($m[1]), 'marker' => 'none'];
                    }

                    continue;
                }
                if (preg_match('/^(?:Thorax|Toraks)(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                    $currentRegion = 'exam_thorax';
                    if (trim((string) ($m[1] ?? '')) !== '') {
                        $regionItems['exam_thorax'][] = ['text' => trim($m[1]), 'marker' => 'none'];
                    }

                    continue;
                }
                if (preg_match('/^(?:Pulmo|Paru)(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                    $currentRegion = 'exam_thorax';
                    if (trim((string) ($m[1] ?? '')) !== '') {
                        $regionItems['exam_thorax'][] = ['text' => 'Pulmo: '.trim($m[1]), 'marker' => 'none'];
                    }

                    continue;
                }
                if (preg_match('/^Abdomen(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                    $currentRegion = 'exam_abdomen';
                    if (trim((string) ($m[1] ?? '')) !== '') {
                        $regionItems['exam_abdomen'][] = ['text' => trim($m[1]), 'marker' => 'none'];
                    }

                    continue;
                }
                if (preg_match('/^Ekstremitas(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m) && ! preg_match('/^Ekstremitas\s+(?:atas|bawah)/iu', $cleanLine)) {
                    $currentRegion = 'exam_extremities';
                    if (trim((string) ($m[1] ?? '')) !== '') {
                        $regionItems['exam_extremities'][] = ['text' => trim($m[1]), 'marker' => 'none'];
                    }

                    continue;
                }

                if ($currentRegion !== null) {
                    if (preg_match('/^A\/I\/C\/D\s*:\s*$/iu', $cleanLine)) {
                        continue;
                    }
                    $regionItems[$currentRegion][] = [
                        'text' => $cleanLine,
                        'marker' => $marker,
                    ];
                }

                continue;
            }

            if ($currentField !== null && array_key_exists($currentField, $fields)) {
                $fields[$currentField] = $fields[$currentField] !== ''
                    ? $fields[$currentField].' '.$cleanLine
                    : $cleanLine;
            }
        }

        foreach ($regionItems as $regionKey => $items) {
            if ($fields[$regionKey] !== '' || $items === []) {
                continue;
            }
            $hasChecked = false;
            foreach ($items as $item) {
                if ($item['marker'] === 'checked') {
                    $hasChecked = true;
                    break;
                }
            }
            $selected = [];
            foreach ($items as $item) {
                if ($hasChecked) {
                    if ($item['marker'] === 'checked' || $item['marker'] === 'none') {
                        $selected[] = $item['text'];
                    }
                } else {
                    $selected[] = $item['text'];
                }
            }
            if ($selected !== []) {
                $fields[$regionKey] = implode("\n", $selected);
            }
        }

        $genderLower = strtolower($genderRaw);
        if (str_contains($genderLower, 'p') || str_contains($genderLower, 'wanita') || str_contains($genderLower, 'perempuan')) {
            $fields['gender'] = 'P';
        } elseif (str_contains($genderLower, 'l') || str_contains($genderLower, 'pria') || str_contains($genderLower, 'laki')) {
            $fields['gender'] = 'L';
        }

        $fields['age'] = preg_replace('/\D+/', '', $ageRaw) ?? '';
        if ($fields['patient_name'] !== '' && preg_match('/^x+$/i', $fields['patient_name'])) {
            $fields['patient_name'] = '';
        }
        if ($fields['medical_record_number'] !== '' && preg_match('/^x+$/i', $fields['medical_record_number'])) {
            $fields['medical_record_number'] = '';
        }
        $fields['exam_date'] = $this->normalizeDate($examDateRaw);

        if ($fields['history_of_present_illness'] === '') {
            $fields['history_of_present_illness'] = $this->composeHistoryOfPresentIllness($fields);
        }

        if ($fields['physical_examination'] === '') {
            $fields['physical_examination'] = $this->composeRegionalPhysicalExam($fields);
        }

        return $fields;
    }

    public function composeHistoryOfPresentIllness(array $fields): string
    {
        $parts = array_filter([
            filled($fields['complaint_onset'] ?? null) ? 'Onset: '.trim((string) $fields['complaint_onset']) : null,
            filled($fields['complaint_location'] ?? null) ? 'Lokasi: '.trim((string) $fields['complaint_location']) : null,
            filled($fields['complaint_quality'] ?? null) ? 'Kualitas: '.trim((string) $fields['complaint_quality']) : null,
            filled($fields['complaint_quantity'] ?? null) ? 'Kuantitas: '.trim((string) $fields['complaint_quantity']) : null,
            filled($fields['complaint_chronology'] ?? null) ? 'Kronologi: '.trim((string) $fields['complaint_chronology']) : null,
            filled($fields['aggravating_factors'] ?? null) ? 'Faktor memperberat (+): '.trim((string) $fields['aggravating_factors']) : null,
            filled($fields['relieving_factors'] ?? null) ? 'Faktor memperingan (-): '.trim((string) $fields['relieving_factors']) : null,
            filled($fields['associated_symptoms'] ?? null) ? 'Gejala penyerta lainnya: '.trim((string) $fields['associated_symptoms']) : null,
        ]);

        return implode("\n", $parts);
    }

    public function composeRegionalPhysicalExam(array $fields): string
    {
        $parts = array_filter([
            filled($fields['exam_head_neck'] ?? null) ? 'Kepala/Leher: '.str_replace("\n", '; ', trim((string) $fields['exam_head_neck'])) : null,
            filled($fields['exam_thorax'] ?? null) ? 'Thorax: '.str_replace("\n", '; ', trim((string) $fields['exam_thorax'])) : null,
            filled($fields['exam_abdomen'] ?? null) ? 'Abdomen: '.str_replace("\n", '; ', trim((string) $fields['exam_abdomen'])) : null,
            filled($fields['exam_extremities'] ?? null) ? 'Ekstremitas: '.str_replace("\n", '; ', trim((string) $fields['exam_extremities'])) : null,
        ]);

        return implode("\n", $parts);
    }

    protected function extractTextFromPdf(string $absolutePath): string
    {
        try {
            $parser = new PdfParser;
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
Ekstrak formulir SOAP atau catatan Anamnesis IPD medis dari dokumen/screenshot berikut dan kembalikan HANYA JSON valid tanpa teks tambahan dengan key berikut (isi "" jika tidak tercantum atau masih XXX, jangan mengarang; jika ada daftar checklist pemeriksaan fisik dengan tanda centang kuning/hijau ✓, utamakan item yang dicentang dan catatan tambahan di bawahnya):
{
  "patient_name": "", "medical_record_number": "", "gender": "L atau P", "age": "",
  "address": "", "religion": "", "education_level": "", "occupation": "",
  "exam_date": "YYYY-MM-DD", "department": "",
  "chief_complaint": "", "complaint_onset": "", "complaint_location": "",
  "complaint_quality": "", "complaint_quantity": "", "complaint_chronology": "",
  "aggravating_factors": "", "relieving_factors": "", "associated_symptoms": "",
  "history_of_present_illness": "", "past_medical_history": "", "hospitalization_history": "",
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
            $res = $this->antigravity->prompt($instruction."\n\nTeks dokumen PDF:\n".$pdfText, $model, null, $timeout);

            return [
                'raw_text' => $pdfText,
                'fields' => $this->decodeJsonFields($res['output']),
            ];
        }

        $res = $this->antigravity->prompt(
            $instruction."\n\nBaca file formulir medis di path: {$absolutePath}",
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
                throw new \RuntimeException('Custom OCR API error: HTTP '.$response->status());
            }

            $json = $response->json();
            $rawText = (string) ($json['text'] ?? $json['raw_text'] ?? '');
            $fields = is_array($json['fields'] ?? null) ? $json['fields'] : $this->parseSoapText($rawText);

            return [
                'raw_text' => $rawText,
                'fields' => $fields,
            ];
        }

        if (in_array($provider, ['gemini_vision', 'gemini'], true)) {
            $geminiModel = $model !== '' && strtolower($model) !== 'default'
                ? $model
                : 'gemini-3.5-flash-lite';

            $base64 = base64_encode((string) file_get_contents($absolutePath));
            $geminiUrl = $endpoint !== '' && str_contains($endpoint, 'generativelanguage')
                ? $endpoint
                : "https://generativelanguage.googleapis.com/v1beta/models/{$geminiModel}:generateContent";

            $parts = [['text' => $instruction]];
            if ($isPdf && $pdfText !== '') {
                $parts[] = ['text' => "Teks PDF formulir:\n".$pdfText];
            } else {
                $parts[] = [
                    'inlineData' => [
                        'mimeType' => $mimeType,
                        'data' => $base64,
                    ],
                ];
            }

            $request = Http::timeout($timeout);
            if (! str_contains($geminiUrl, 'key=')) {
                $request = $request->withHeaders(['x-goog-api-key' => $apiKey]);
            }

            $response = $request->post($geminiUrl, [
                'contents' => [['parts' => $parts]],
                'generationConfig' => [
                    'temperature' => 0.1,
                    'responseMimeType' => 'application/json',
                ],
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Gemini Vision API error: HTTP '.$response->status().' - '.$response->body());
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
                'content' => $instruction."\n\nTeks dokumen PDF:\n".$pdfText,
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
            throw new \RuntimeException('AI Vision OCR error: HTTP '.$response->status().' - '.$response->body());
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
            'raw_text' => "[Mode Simulasi Lokal untuk {$originalName} karena OCR/AI Vision API Key belum diisi]\n\n".$sampleText,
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
            if (empty($decoded['history_of_present_illness'] ?? null)) {
                $composedHpi = $this->composeHistoryOfPresentIllness($decoded);
                if ($composedHpi !== '') {
                    $decoded['history_of_present_illness'] = $composedHpi;
                }
            }
            if (empty($decoded['physical_examination'] ?? null)) {
                $composedPf = $this->composeRegionalPhysicalExam($decoded);
                if ($composedPf !== '') {
                    $decoded['physical_examination'] = $composedPf;
                }
            }

            return $decoded;
        }

        return $this->parseSoapText($content);
    }

    protected function normalizeDate(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})$/', trim($value), $dm)) {
            $day = str_pad($dm[1], 2, '0', STR_PAD_LEFT);
            $month = str_pad($dm[2], 2, '0', STR_PAD_LEFT);
            $year = now()->format('Y');

            return "{$year}-{$month}-{$day}";
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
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
