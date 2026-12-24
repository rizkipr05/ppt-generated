<?php

namespace App\Services;

use App\Models\AiProcessingLog;
use App\Models\SoapRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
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
            'patient_name' => 'Nama Pasien|Nama Anak|Nama|Patient Name',
            'medical_record_number' => 'No\.?\s*RM|Nomor Rekam Medis|Rekam Medis|RM|MRN',
            'gender_raw' => 'Jenis Kelamin|Gender|Sex|JK',
            'age_raw' => 'Umur|Usia|Age',
            'dob_raw' => 'Tanggal\s*Lahir|Tgl\.?\s*Lahir|DOB',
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
            'past_medical_history' => 'RPD\s*\/\s*Alergi|Riwayat Penyakit Dahulu\s*\/\s*Alergi|Riwayat Penyakit Dahulu|Riwayat Peny\.?\s*Dahulu|RPD|PMH',
            'hospitalization_history' => 'Riwayat\s*(?:RMS|MRS)(?:\s*\/\s*Operasi)?|Riwayat\s*Opname|Riwayat\s*Rawat\s*Inap',
            'family_history' => 'Riwayat\s*Peny(?:akit)?\.?\s*Keluarga|RPK',
            'medication_history' => 'Riwayat Pengobatan|RPO|Riwayat Obat',
            'allergy_history' => 'Riwayat Alergi|R\.?\s*Alergi|Alergi',
            'social_history' => 'Riwayat\s*(?:Psiko)?sosial|R\.?\s*Sosial',
            'supporting_examination' => 'Pemeriksaan Penunjang|Penunjang|Radiologi',
            'lab_blood' => 'Lab Darah|Darah Lengkap|Kimia Darah',
            'lab_urine' => 'Lab Urine|Urinalisa',
            'ekg_findings' => 'Pemeriksaan EKG|EKG',
            'cxr_findings' => 'Pemeriksaan CXR|CXR|Foto Toraks',
            'diagnosis' => 'Dx Utama|Diagnosis Utama|Diagnosis Kerja|Diagnosis|Diagnosa|Assessment',
            'secondary_diagnoses' => 'Dx Penyerta(?:\s*\/\s*Sekunder)?|Diagnosis Penyerta|Dx Sekunder|Diagnosis Sekunder',
            'complication_diagnoses' => 'Dx Komplikasi|Diagnosis Komplikasi|Komplikasi',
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
        $dobRaw = '';
        $pediatric = [];
        $currentPedField = null;

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^Anamnesis\s+([A-Za-z\s]+?)(?:\s+(\d{1,2}[\/\-]\d{1,2}(?:[\/\-]\d{2,4})?))?$/iu', $trimmed, $hdrMatch)) {
                $deptHint = strtoupper(trim($hdrMatch[1]));
                if ($fields['department'] === '') {
                    $fields['department'] = $deptHint === 'IPD' ? 'Penyakit Dalam' : ($deptHint === 'PEDIATRI' ? 'IGD dan SERUNI' : trim($hdrMatch[1]));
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

            if (preg_match('/^(?:Pemeriksaan\s*Fisik\s*Ruangan(?:\s*\(([^)]+)\))?(?:\s*&\s*Antropometri)?)(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                $inPhysicalExam = false;
                $currentField = null;
                $currentPedField = null;
                $currentRegion = null;
                if (trim((string) ($m[1] ?? '')) !== '') {
                    $pediatric['ward_name'] = trim($m[1]);
                }

                continue;
            }

            if (preg_match('/^(?:Pemeriksaan\s*Fisik(?:\s*IGD)?|PF|Physical\s*Exam|Objective)(?:\s*[:\-]\s*(.*))?$/iu', $cleanLine, $m)) {
                $inPhysicalExam = true;
                $currentField = null;
                $currentRegion = null;
                $inlinePf = trim((string) ($m[1] ?? ''));
                if ($inlinePf !== '') {
                    $fields['physical_examination'] = $inlinePf;
                }

                continue;
            }

            if ($this->parsePediatricChatLine($cleanLine, $pediatric, $currentPedField, $inPhysicalExam, $currentField, $currentRegion)) {
                continue;
            }

            $matchedTopLabel = false;
            foreach ($colonLabelMap as $targetKey => $labelRegex) {
                if (preg_match('/^(?:'.$labelRegex.')\s*[:\-]\s*(.*)$/iu', $cleanLine, $m)) {
                    $val = trim($m[1]);
                    $inPhysicalExam = false;
                    $currentRegion = null;
                    $currentPedField = null;

                    if ($targetKey === 'gender_raw') {
                        $genderRaw = $val;
                        $currentField = null;
                    } elseif ($targetKey === 'age_raw') {
                        $ageRaw = $val;
                        $currentField = null;
                    } elseif ($targetKey === 'exam_date_raw') {
                        $examDateRaw = $val;
                        $currentField = null;
                    } elseif ($targetKey === 'dob_raw') {
                        $dobRaw = $val;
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

            if ($currentPedField !== null) {
                $pediatric[$currentPedField] = trim(($pediatric[$currentPedField] ?? '') !== ''
                    ? $pediatric[$currentPedField]."\n".$cleanLine
                    : $cleanLine);

                continue;
            }

            if ($currentField !== null && array_key_exists($currentField, $fields)) {
                $sep = in_array($currentField, ['history_of_present_illness', 'past_medical_history', 'hospitalization_history', 'family_history', 'social_history'], true)
                    ? "\n"
                    : ' ';
                $fields[$currentField] = $fields[$currentField] !== ''
                    ? $fields[$currentField].$sep.$cleanLine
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
        $normalizedDob = $this->normalizeDate($dobRaw);
        if ($normalizedDob !== '') {
            $fields['dob'] = $normalizedDob;
            $pediatric['dob'] = $normalizedDob;
        }

        $matchedSpans = [];
        $usedFreeformChief = $this->extractInlineFreeformFields($normalized, $fields, $matchedSpans, $pediatric);

        if ($fields['chief_complaint'] === '' && $fields['history_of_present_illness'] === '') {
            $this->extractUnlabeledFreeformComplaint($normalized, $fields, $colonLabelMap, $matchedSpans);
        }

        if ($fields['history_of_present_illness'] === '') {
            $composed = $this->composeHistoryOfPresentIllness($fields);
            if ($composed !== '') {
                $fields['history_of_present_illness'] = $composed;
            } elseif ($usedFreeformChief && $fields['chief_complaint'] !== '') {
                $ccLower = mb_strtolower(trim($fields['chief_complaint']));
                $hpiSentence = "Pasien datang dengan keluhan utama {$ccLower}";
                if ($fields['complaint_onset'] !== '') {
                    $hpiSentence .= ' sejak '.trim($fields['complaint_onset']);
                }
                $hpiSentence .= '.';
                if ($fields['complaint_chronology'] !== '') {
                    $hpiSentence .= ' '.ucfirst(trim($fields['complaint_chronology']));
                }
                $fields['history_of_present_illness'] = $hpiSentence;
            }
        }

        if ($fields['physical_examination'] === '') {
            $fields['physical_examination'] = $this->composeRegionalPhysicalExam($fields);
        }

        if ($pediatric !== []) {
            $fields['pediatric'] = $pediatric;
        }

        return $fields;
    }

    protected function parsePediatricChatLine(
        string $cleanLine,
        array &$pediatric,
        ?string &$currentPedField,
        bool &$inPhysicalExam,
        ?string &$currentField,
        ?string &$currentRegion
    ): bool {
        if (preg_match('/^(Ibu|Ayah)\s*:\s*(.+)$/iu', $cleanLine, $m)) {
            $prefix = strtolower($m[1]) === 'ibu' ? 'mother' : 'father';
            $segments = array_map('trim', explode('|', $m[2]));
            if (! empty($segments[0]) && ! str_contains($segments[0], ':')) {
                $pediatric["{$prefix}_name"] = $segments[0];
            }
            foreach ($segments as $seg) {
                if (preg_match('/^(?:Usia|Umur)\s*:\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric["{$prefix}_age"] = trim($sm[1]);
                } elseif (preg_match('/^Pendidikan\s*:\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric["{$prefix}_education"] = trim($sm[1]);
                } elseif (preg_match('/^Pekerjaan\s*:\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric["{$prefix}_occupation"] = trim($sm[1]);
                }
            }
            $inPhysicalExam = false;
            $currentField = null;
            $currentPedField = null;
            $currentRegion = null;

            return true;
        }

        if (preg_match('/^(?:BB|Berat\s*Badan)\s*[:\-]/iu', $cleanLine) && str_contains($cleanLine, '|')) {
            foreach (array_map('trim', explode('|', $cleanLine)) as $seg) {
                if (preg_match('/^(?:BB|Berat\s*Badan)\s*[:\-]\s*([\d\.,]+)/iu', $seg, $sm)) {
                    $pediatric['weight_kg'] = str_replace(',', '.', $sm[1]);
                } elseif (preg_match('/^(?:PB|TB|Panjang\s*Badan|Tinggi\s*Badan)\s*[:\-]\s*([\d\.,]+)/iu', $seg, $sm)) {
                    $pediatric['height_cm'] = str_replace(',', '.', $sm[1]);
                } elseif (preg_match('/^(?:LK|Lingkar\s*Kepala)\s*[:\-]\s*([\d\.,]+)/iu', $seg, $sm)) {
                    $pediatric['head_circumference_cm'] = str_replace(',', '.', $sm[1]);
                } elseif (preg_match('/^LILA\s*[:\-]\s*([\d\.,]+)/iu', $seg, $sm)) {
                    $pediatric['muac_cm'] = str_replace(',', '.', $sm[1]);
                }
            }
            $inPhysicalExam = false;
            $currentField = null;
            $currentPedField = null;
            $currentRegion = null;

            return true;
        }

        if (str_contains($cleanLine, '|') && preg_match('/(?:TD|Suhu|HR|RR|SpO2)\s+Ruangan\s*:/iu', $cleanLine)) {
            foreach (array_map('trim', explode('|', $cleanLine)) as $seg) {
                if (preg_match('/^TD\s+Ruangan\s*[:\-]\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric['ward_bp'] = trim($sm[1]);
                } elseif (preg_match('/^Suhu\s+Ruangan\s*[:\-]\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric['ward_temp'] = trim($sm[1]);
                } elseif (preg_match('/^(?:HR|Nadi)\s+Ruangan\s*[:\-]\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric['ward_hr'] = trim($sm[1]);
                } elseif (preg_match('/^RR\s+Ruangan\s*[:\-]\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric['ward_rr'] = trim($sm[1]);
                } elseif (preg_match('/^SpO2\s+Ruangan\s*[:\-]\s*(.+)$/iu', $seg, $sm)) {
                    $pediatric['ward_spo2'] = trim($sm[1]);
                }
            }
            $inPhysicalExam = false;
            $currentField = null;
            $currentPedField = null;

            return true;
        }

        if (preg_match('/^(?:Riwayat\s*Pemberian\s*Makan|Riwayat\s*Tumbuh\s*Kembang|Assessment)\s*[:\-]?\s*$/iu', $cleanLine)) {
            $inPhysicalExam = false;
            $currentField = null;
            $currentPedField = null;
            $currentRegion = null;

            return true;
        }

        $pedMap = [
            'immunization_history' => 'Riwayat\s*Imunisasi',
            'prenatal_history' => 'Riwayat\s*Prenatal',
            'natal_history' => 'Riwayat\s*Natal',
            'neonatal_history' => 'Riwayat\s*Neonatal',
            'feeding_asi' => 'ASI',
            'feeding_sufor' => 'Susu\s*Formula(?:\s*\(SUFOR\))?|SUFOR',
            'feeding_mpasi' => 'MPASI',
            'feeding_family' => 'Makanan\s*Keluarga',
            'dev_gross_motor' => 'Motorik\s*Kasar',
            'dev_fine_motor' => 'Motorik\s*Halus',
            'dev_speech' => 'Kemampuan\s*Berbicara|Bicara',
            'dev_social' => 'Kemampuan\s*Sosial|Sosial',
            'ward_name' => 'Ruangan\s*Bangsal',
            'ward_general_condition' => 'KU\s*Ruangan|Keadaan\s*Umum\s*Ruangan',
            'ward_gcs' => 'GCS\s*Ruangan|pGCS',
            'ward_illness_severity' => 'Keadaan\s*Sakit',
            'ward_bp' => 'TD\s*Ruangan',
            'ward_temp' => 'Suhu\s*Ruangan',
            'ward_hr' => '(?:HR|Nadi)\s*Ruangan',
            'ward_rr' => 'RR\s*Ruangan',
            'ward_spo2' => 'SpO2\s*Ruangan',
            'weight_kg' => 'BB(?:\s*\(kg\))?',
            'height_cm' => 'PB|TB',
            'head_circumference_cm' => 'LK',
            'muac_cm' => 'LILA',
            'ward_exam_head_neck' => 'Kepala\s*\/\s*Leher\s*Ruangan',
            'ward_exam_thorax' => 'Thorax\s*Ruangan',
            'ward_exam_abdomen' => 'Abdomen\s*Ruangan',
            'ward_exam_extremities' => 'Ekstremitas\s*Ruangan',
            'ward_exam_genitalia' => 'Genitalia(?:\s*Ringkas)?',
            'patient_physical_exam_note' => 'Pemeriksaan\s*Fisik\s*Pasien',
            'problem_list' => 'Problem\s*List|Daftar\s*Masalah',
        ];

        foreach ($pedMap as $pedKey => $regex) {
            if (preg_match('/^(?:'.$regex.')\s*[:\-]\s*(.*)$/iu', $cleanLine, $m)) {
                $val = trim($m[1]);
                if (in_array($pedKey, ['weight_kg', 'height_cm', 'head_circumference_cm', 'muac_cm'], true)) {
                    $val = str_replace(',', '.', preg_replace('/[^\d\.,]/', '', $val) ?? '');
                }
                $pediatric[$pedKey] = $val;
                $inPhysicalExam = false;
                $currentField = null;
                $currentRegion = null;
                $currentPedField = $pedKey;

                return true;
            }
        }

        return false;
    }

    /**
     * Extract fields from casual / single-line / colon-less notes (e.g. "nama rizki umur 19 keluhan mual riwayat maag").
     * Only fills fields that are still empty after structured line-by-line parsing.
     *
     * @param  array<string, string>  $fields
     * @param  array<int, string>  $matchedSpans
     */
    protected function extractInlineFreeformFields(string $text, array &$fields, array &$matchedSpans = [], array &$pediatric = []): bool
    {
        $flat = trim((string) (preg_replace('/\s+/u', ' ', $text) ?? $text));

        if (empty($fields['dob']) && preg_match('/\b(?:tgl\.?\s*lahir|tanggal\s*lahir|lahir|dob)\s*[:\-]?\s*(\d{4}-\d{2}-\d{2}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\b/iu', $flat, $m)) {
            $normDob = $this->normalizeDate($m[1]);
            if ($normDob !== '') {
                $fields['dob'] = $normDob;
                $pediatric['dob'] = $normDob;
                $matchedSpans[] = $m[0];
            }
        }
        if (empty($pediatric['weight_kg']) && preg_match('/\bbb\s*[:\-]?\s*(\d+(?:[\.,]\d+)?)\s*kg\b/iu', $flat, $m)) {
            $pediatric['weight_kg'] = str_replace(',', '.', $m[1]);
            $matchedSpans[] = $m[0];
        }
        if (empty($pediatric['height_cm']) && preg_match('/\b(?:pb|tb)\s*[:\-]?\s*(\d+(?:[\.,]\d+)?)\s*cm\b/iu', $flat, $m)) {
            $pediatric['height_cm'] = str_replace(',', '.', $m[1]);
            $matchedSpans[] = $m[0];
        }
        if ($flat === '') {
            return false;
        }

        $boundary = '(?=\s+(?:\d+[\.\)]\s*)?(?:nama(?:\s+pasien)?|umur|usia|no\.?\s*rm|rm|jenis\s+kelamin|jk|alamat|agama|pendidikan|pekerjaan|keluhan(?:\s+utama)?|ku|onset|kronologi|riwayat(?:\s+penyakit\s+dahulu|\s+mrs|\s+rms|\s+opname|\s+rawat\s+inap|\s+(?:penyakit\s+)?keluarga|\s+(?:pengobatan|obat)|\s+alergi|\s+sosial)?|rpd|rpk|rpo|alergi|tekanan\s+darah|td|nadi|hr|suhu|temp|rr|spo2)\b(?:\s*[:\-]|\s+)|$)';

        $specs = [
            'patient_name' => 'nama(?:\s+pasien)?',
            'age' => 'umur|usia',
            'medical_record_number' => 'no\.?\s*rm|rm',
            'gender' => 'jenis\s+kelamin|jk',
            'address' => 'alamat',
            'religion' => 'agama',
            'education_level' => 'pendidikan',
            'occupation' => 'pekerjaan',
            'chief_complaint' => 'keluhan(?:\s+utama)?|ku',
            'complaint_onset' => 'onset',
            'complaint_chronology' => 'kronologi',
            'hospitalization_history' => 'riwayat\s+(?:mrs|rms|opname|rawat\s+inap)',
            'family_history' => 'riwayat\s+(?:penyakit\s+)?keluarga|rpk',
            'medication_history' => 'riwayat\s+(?:pengobatan|obat)|rpo',
            'allergy_history' => 'riwayat\s+alergi|alergi',
            'social_history' => 'riwayat\s+sosial',
            'past_medical_history' => 'riwayat\s+penyakit\s+dahulu|rpd|riwayat(?!\s+(?:penyakit\s+keluarga|keluarga|pengobatan|obat|alergi|sosial|mrs|rms|opname|rawat\s+inap)\b)',
            'blood_pressure' => 'tekanan\s+darah|td',
            'heart_rate' => 'nadi|hr',
            'temperature' => 'suhu|temp',
            'respiratory_rate' => 'rr',
            'oxygen_saturation' => 'spo2',
        ];

        $usedFreeformChief = false;

        foreach ($specs as $fieldKey => $labelPattern) {
            if (($fields[$fieldKey] ?? '') !== '') {
                continue;
            }

            $regex = '/(?:^|\s)(?:'.$labelPattern.')(?:\s*[:\-]\s*|\s+)(.+?)'.$boundary.'/iu';
            if (! preg_match($regex, $flat, $m)) {
                continue;
            }

            $matchedSpan = trim($m[0]);
            if ($matchedSpan !== '') {
                $matchedSpans[] = $matchedSpan;
            }

            $val = trim($m[1], " \t\n\r\0\x0B,.;:-");
            if ($val === '' || preg_match('/^(?:x+|\.{2,})$/i', $val)) {
                continue;
            }

            if ($fieldKey === 'patient_name') {
                $fields['patient_name'] = mb_convert_case($val, MB_CASE_TITLE, 'UTF-8');
            } elseif ($fieldKey === 'age') {
                $fields['age'] = preg_replace('/\D+/', '', $val) ?? '';
            } elseif ($fieldKey === 'gender') {
                $gLower = strtolower($val);
                if (str_starts_with($gLower, 'p') || str_contains($gLower, 'wanita') || str_contains($gLower, 'perempuan')) {
                    $fields['gender'] = 'P';
                } elseif (str_starts_with($gLower, 'l') || str_contains($gLower, 'pria') || str_contains($gLower, 'laki')) {
                    $fields['gender'] = 'L';
                }
            } elseif ($fieldKey === 'chief_complaint') {
                $fields['chief_complaint'] = ucfirst($val);
                $usedFreeformChief = true;
            } elseif ($fieldKey === 'allergy_history') {
                $fields['allergy_history'] = preg_match('/^(?:tidak\s*ada|tdk\s*ada|ga\s*ada|gaada|tidak|tdk|disangkal|-)$/i', $val)
                    ? 'Riwayat alergi obat dan makanan disangkal.'
                    : ucfirst($val);
            } elseif ($fieldKey === 'past_medical_history') {
                if (preg_match('/^(?:tidak\s*ada|tdk\s*ada|ga\s*ada|gaada|tidak|tdk|disangkal|-)$/i', $val)) {
                    $fields['past_medical_history'] = 'Riwayat penyakit dahulu disangkal.';
                } else {
                    $fields['past_medical_history'] = str_starts_with(mb_strtolower($val), 'riwayat')
                        ? ucfirst($val)
                        : 'Riwayat '.$val;
                }
            } elseif ($fieldKey === 'temperature') {
                $fields['temperature'] = str_replace(',', '.', preg_replace('/[^\d\.,]/', '', $val) ?? '');
            } elseif (in_array($fieldKey, ['heart_rate', 'respiratory_rate', 'oxygen_saturation'], true)) {
                $fields[$fieldKey] = preg_replace('/[^\d\.]/', '', $val) ?? '';
            } else {
                $fields[$fieldKey] = $val;
            }
        }

        if ($fields['age'] === '' && preg_match('/\b(\d{1,3})\s*(?:tahun|thn|th)\b/iu', $flat, $ageMatch)) {
            $ageVal = (int) $ageMatch[1];
            if ($ageVal >= 1 && $ageVal <= 120) {
                $fields['age'] = (string) $ageVal;
            }
        }

        return $usedFreeformChief;
    }

    /**
     * Fallback for completely unlabeled short free-form messages (e.g. "mual muntah sejak pagi, nyeri ulu hati, riwayat maag").
     *
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $colonLabelMap
     * @param  array<int, string>  $matchedSpans
     */
    protected function extractUnlabeledFreeformComplaint(
        string $normalizedText,
        array &$fields,
        array $colonLabelMap,
        array $matchedSpans
    ): void {
        $allColonPatterns = implode('|', array_values($colonLabelMap));
        $remainingLines = [];

        foreach (explode("\n", $normalizedText) as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^Anamnesis\s+[A-Za-z\s]+(?:\s+\d{1,2}[\/\-]\d{1,2}(?:[\/\-]\d{2,4})?)?$/iu', $line)) {
                continue;
            }
            if (preg_match('/^(?:[✓✔☑✅○◯⚪●]|\[\s*[xXvV ]?\s*\]|\d+[\.\)]\s*|[-•*]\s*)*(?:'.$allColonPatterns.')\s*[:\-]/iu', $line)) {
                continue;
            }
            $remainingLines[] = $line;
        }

        $remainder = trim((string) (preg_replace('/\s+/u', ' ', implode(' ', $remainingLines)) ?? ''));
        foreach ($matchedSpans as $span) {
            if ($span !== '') {
                $remainder = str_ireplace($span, ' ', $remainder);
            }
        }

        $remainder = trim((string) (preg_replace('/\s+/u', ' ', $remainder) ?? ''));
        $remainder = trim((string) (preg_replace('/(?:\s*,\s*){2,}/u', ', ', $remainder) ?? $remainder));
        $remainder = trim($remainder, " \t\n\r\0\x0B,.;:-");

        if ($remainder === '' || preg_match('/^(?:x+|[\d\s\.,\-\/]+)$/i', $remainder)) {
            return;
        }

        $chiefText = preg_replace(
            '/^pasien\s+(?:datang\s+(?:dengan\s+)?)?(?:mengeluh(?:kan)?\s+)?(?:keluhan(?:\s+utama)?\s+)?/iu',
            '',
            $remainder
        ) ?? $remainder;
        $chiefText = trim($chiefText, " \t\n\r\0\x0B,.;:-");

        if ($chiefText === '') {
            $chiefText = $remainder;
        }

        if (mb_strlen($chiefText) > 100) {
            $sentences = preg_split('/[.!?\n]/u', $chiefText);
            $firstSentence = trim((string) ($sentences[0] ?? ''));
            if ($firstSentence !== '' && mb_strlen($firstSentence) <= 100) {
                $chiefText = $firstSentence;
            } else {
                $truncated = mb_substr($chiefText, 0, 100);
                $lastSpace = mb_strrpos($truncated, ' ');
                $chiefText = $lastSpace !== false && $lastSpace > 40
                    ? mb_substr($truncated, 0, $lastSpace)
                    : $truncated;
            }
        }

        $fields['chief_complaint'] = ucfirst(trim($chiefText, " \t\n\r\0\x0B,.;:-"));

        $lowerRemainder = mb_strtolower($remainder);
        if (str_starts_with($lowerRemainder, 'pasien ')) {
            $hpi = ucfirst($remainder);
        } else {
            $hpi = 'Pasien datang dengan keluhan '.lcfirst($remainder);
        }

        $fields['history_of_present_illness'] = rtrim($hpi, " \t\n\r\0\x0B.;").'.';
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

    /**
     * Extract structured clinical findings from a single examination image (lab_blood, lab_urine, ekg, cxr).
     *
     * @return array<string, string>
     */
    public function extractExaminationImage(
        string $examType,
        string $absolutePath,
        string $mimeType,
        string $originalName,
        ?User $user = null
    ): array {
        if (! is_file($absolutePath)) {
            return [];
        }

        $instruction = $this->examImageInstruction($examType);
        if ($instruction === '') {
            return [];
        }

        $provider = (string) $this->settings->get('ocr_provider', config('ai_soap.ocr.provider', 'antigravity'));
        $model = (string) $this->settings->get('ocr_model', config('ai_soap.ocr.model', 'default'));
        $endpoint = (string) $this->settings->get('ocr_endpoint', config('ai_soap.ocr.endpoint', ''));
        $apiKey = (string) $this->settings->resolveSecret('ocr_api_key', 'ai_soap.ocr.api_key');

        if ($apiKey === '') {
            $apiKey = (string) $this->settings->resolveSecret('ai_api_key', 'ai_soap.ai.api_key');
        }
        if ($endpoint === '' && ! in_array($provider, ['gemini_vision', 'gemini'], true)) {
            $endpoint = (string) $this->settings->get('ai_endpoint', config('ai_soap.ai.endpoint', ''));
        }
        if (in_array($provider, ['gemini_vision', 'gemini'], true) && ($model === '' || strtolower($model) === 'default')) {
            $model = 'gemini-3.5-flash-lite';
        }

        try {
            if ($provider === 'antigravity') {
                if (! $this->antigravity->isAvailable()) {
                    return [];
                }

                $res = $this->extractViaAntigravity($model, $absolutePath, false, '', $instruction);
                $fields = is_array($res['fields'] ?? null) ? $res['fields'] : [];

                return $this->enrichNumberedLabExplanations($examType, $fields);
            }

            if ($apiKey === '') {
                return [];
            }

            $res = $this->extractViaProvider($provider, $model, $endpoint, $apiKey, $absolutePath, $mimeType, false, '', $instruction);
            $fields = is_array($res['fields'] ?? null) ? $res['fields'] : [];

            return $this->enrichNumberedLabExplanations($examType, $fields);
        } catch (Throwable $e) {
            Log::warning('Examination image OCR extraction skipped', [
                'exam_type' => $examType,
                'file' => $originalName,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Extract any pending examination images attached to a SoapRecord and populate blank detail/structured fields.
     */
    public function extractPendingExamImagesForRecord(SoapRecord $soap, ?User $user = null): bool
    {
        $slotMap = [
            'lab_blood_image' => 'lab_blood',
            'lab_urine_image' => 'lab_urine',
            'ekg_image' => 'ekg',
            'cxr_image' => 'cxr',
        ];

        $attachments = $soap->attachments()
            ->whereIn('attachment_type', array_keys($slotMap))
            ->where('ocr_status', 'not_applicable')
            ->get();

        if ($attachments->isEmpty()) {
            return false;
        }

        $detail = $soap->detail;
        if (! $detail) {
            return false;
        }

        $detailUpdates = [];
        $structured = is_array($detail->morning_report_structured_json) ? $detail->morning_report_structured_json : [];
        $structuredChanged = false;
        $anyExtracted = false;

        foreach ($attachments as $attachment) {
            $examType = $slotMap[$attachment->attachment_type] ?? null;
            if (! $examType) {
                continue;
            }

            $absPath = Storage::disk('local')->path($attachment->stored_path);
            $extracted = $this->extractExaminationImage(
                $examType,
                $absPath,
                $attachment->mime_type ?: 'image/png',
                $attachment->original_name,
                $user
            );

            if ($extracted === []) {
                continue;
            }

            $anyExtracted = true;
            $attachment->update(['ocr_status' => 'completed']);

            foreach (['lab_blood', 'lab_urine', 'ekg_findings', 'cxr_findings'] as $detailKey) {
                $rawVal = $extracted[$detailKey] ?? '';
                if (is_array($rawVal)) {
                    $rawVal = implode("\n", array_filter(array_map('strval', $rawVal)));
                }
                $val = trim((string) $rawVal);
                if ($val !== '' && trim((string) ($detail->{$detailKey} ?? '')) === '') {
                    $detailUpdates[$detailKey] = $val;
                }
            }

            foreach (['lab_chemistry_summary', 'lab_blood_impression', 'lab_urine_impression'] as $structKey) {
                $rawVal = $extracted[$structKey] ?? '';
                if (is_array($rawVal)) {
                    $rawVal = implode("\n", array_filter(array_map('strval', $rawVal)));
                }
                $val = trim((string) $rawVal);
                $existingVal = trim((string) ($structured[$structKey] ?? ''));
                if ($val !== '' && ($existingVal === '' || $existingVal === '-' || str_starts_with($existingVal, '[Belum terisi'))) {
                    $structured[$structKey] = $val;
                    $structuredChanged = true;
                }
            }

            foreach (['lab_blood_impression_numbered', 'lab_urine_impression_1', 'lab_urine_impression_2'] as $pedLabKey) {
                $rawVal = $extracted[$pedLabKey] ?? '';
                if (is_array($rawVal)) {
                    $rawVal = implode("\n", array_filter(array_map('strval', $rawVal)));
                }
                $val = trim((string) $rawVal);
                $pedArr = is_array($structured['pediatric'] ?? null) ? $structured['pediatric'] : [];
                $existingPedVal = trim((string) ($pedArr[$pedLabKey] ?? ''));
                if ($val !== '' && ($existingPedVal === '' || $existingPedVal === '-')) {
                    $pedArr[$pedLabKey] = $val;
                    $structured['pediatric'] = $pedArr;
                    $structuredChanged = true;
                }
            }
        }

        if ($structuredChanged) {
            $detailUpdates['morning_report_structured_json'] = $structured;
        }

        if ($detailUpdates !== []) {
            $detail->update($detailUpdates);
        }

        return $anyExtracted;
    }

    protected function soapOcrInstruction(): string
    {
        return <<<'PROMPT'
Ekstrak formulir SOAP atau catatan Anamnesis IPD medis dari dokumen/screenshot berikut dan kembalikan HANYA JSON valid tanpa teks tambahan dengan key berikut (isi "" jika tidak tercantum atau masih XXX, jangan mengarang; jika ada daftar checklist pemeriksaan fisik dengan tanda centang kuning/hijau ✓, utamakan item yang dicentang dan catatan tambahan di bawahnya; rapikan pemeriksaan fisik regional sesuai format standar: `exam_head_neck` memakai `A/I/C/D`, `Pembesaran kelenjar tiroid D/S`, `Deviasi trakea`; `exam_thorax` memakai `Cor:` (I, P, P, A) dan `Pulmo:` (I, P, P, A); `exam_abdomen` memakai urutan I, A, P, P; `exam_extremities` memisahkan Turgor kulit, Ekstremitas atas, dan Ekstremitas bawah; rapikan singkatan seperlunya tanpa mengubah angka atau fakta klinis):
{
  "patient_name": "", "medical_record_number": "", "gender": "L atau P", "age": "",
  "address": "", "religion": "", "education_level": "", "occupation": "",
  "exam_date": "YYYY-MM-DD", "department": "",
  "anamnesis_type": "Autoanamnesis atau Alloanamnesis",
  "chief_complaint": "", "complaint_onset": "", "complaint_location": "",
  "complaint_quality": "", "complaint_quantity": "", "complaint_chronology": "",
  "aggravating_factors": "", "relieving_factors": "", "associated_symptoms": "",
  "history_of_present_illness": "", "past_medical_history": "", "hospitalization_history": "",
  "family_history": "", "medication_history": "", "allergy_history": "", "social_history": "",
  "general_condition": "", "gcs": "", "blood_pressure": "", "heart_rate": "",
  "temperature": "", "respiratory_rate": "", "oxygen_saturation": "",
  "physical_examination": "", "exam_head_neck": "", "exam_thorax": "", "exam_abdomen": "",
  "exam_extremities": "", "supporting_examination": "",
  "lab_blood": "", "lab_chemistry_summary": "", "lab_blood_impression": "",
  "lab_urine": "", "lab_urine_impression": "",
  "ekg_findings": "", "cxr_findings": "",
  "diagnosis": "", "secondary_diagnoses": "", "complication_diagnoses": "",
  "differential_diagnosis": "", "medical_problems": "",
  "temporary_problem_list": "", "permanent_problem_list": "",
  "diagnostic_plan": "", "therapy": "", "medication_plan": "", "monitoring_plan": "",
  "education": "", "follow_up_plan": ""
}
PROMPT;
    }

    protected function examImageInstruction(string $examType): string
    {
        return match ($examType) {
            'lab_blood' => <<<'PROMPT'
Baca gambar hasil pemeriksaan Laboratorium Darah berikut (tabel PARAM | NORMAL | HASIL | KET, di mana hasil tinggi ditandai warna merah / H / HH dan hasil rendah ditandai warna biru / L / LL).
Ekstrak HANYA parameter yang tidak normal (merah = H/HH, biru = L/LL) ke format ringkas baris per parameter seperti:
Hematokrit 32.1 (L)
Neutrofil 43.9 (L)

Pisahkan ke dalam:
- "lab_blood": daftar parameter abnormal bagian [HEMATOLOGI] / Darah Lengkap (satu parameter per baris, tanpa bullet berlebih)
- "lab_chemistry_summary": daftar parameter abnormal bagian [KIMIA DARAH] termasuk BGA/GDA/Elektrolit (satu parameter per baris, misalnya: Glukosa Darah Acak 435 (H))
- "lab_blood_impression": kesan klinis singkat tanpa mengarang angka; jika terdapat temuan [HEMATOLOGI] sekaligus [KIMIA DARAH] (misalnya BGA/elektrolit/GDA), pisahkan menjadi 2 kalimat jelas (kalimat 1 untuk kesan Hematologi, kalimat 2 untuk kesan Kimia Darah).
- "lab_blood_impression_numbered": daftar bernomor penjelasan klinis dari MASING-MASING parameter abnormal (hematologi dan kimia darah) sesuai format template:
1. [Nama Parameter] [Nilai + Satuan] — [tinggi/rendah]: [penjelasan klinis singkat].
Contoh:
1. Eosinofil 0,2% — rendah: Eosinopenia relatif yang dapat terjadi pada respons stres akut atau infeksi bakteri.
2. Glukosa darah 151 mg/dL — tinggi: Hiperglikemia.
Kembalikan HANYA JSON valid:
{
  "lab_blood": "...",
  "lab_chemistry_summary": "...",
  "lab_blood_impression": "...",
  "lab_blood_impression_numbered": "..."
}
PROMPT,
            'lab_urine' => <<<'PROMPT'
Baca gambar hasil pemeriksaan Laboratorium Urinalisa berikut. Ekstrak parameter abnormal/penting beserta nilai dan flag (L/H/*) serta susun penjelasan klinis dari MASING-MASING parameter abnormal dengan bahasa medis Indonesia yang profesional tanpa mengarang angka.
- "lab_urine": daftar poin Urinalisa penting/abnormal
- "lab_urine_impression": kesan klinis singkat hasil urinalisa
- "lab_urine_impression_1": daftar bernomor penjelasan masing-masing temuan makroskopik & kimia urine (misal Warna, Berat jenis, pH, Protein, Glukosa, Keton, Nitrit, Leukosit esterase, Eritrosit/Darah, Kreatinin urine) dengan format:
1. [Nama Parameter] [Nilai] — [tinggi/rendah/positif/abnormal]: [penjelasan klinis singkat].
- "lab_urine_impression_2": daftar bernomor penjelasan masing-masing temuan mikroskopik / sedimen urine (misal Leukosit sedimen, Eritrosit sedimen, Epitel, Silinder, Kristal, Bakteri, Jamur, Lendir) dengan format bernomor mulai dari 1. (kosongkan "" jika tidak ada bagian sedimen/mikroskopik terpisah).
Kembalikan HANYA JSON valid:
{
  "lab_urine": "Daftar poin Urinalisa penting/abnormal (contoh: - Leukosit 3+ / 8576.2 (H)\\n- Glukosa 4+\\n- Bakteri 51674.6 (H))",
  "lab_urine_impression": "Kesan klinis singkat hasil urinalisa",
  "lab_urine_impression_1": "...",
  "lab_urine_impression_2": "..."
}
PROMPT,
            'ekg' => <<<'PROMPT'
Baca gambar EKG berikut dan susun interpretasi EKG yang sistematis dalam bahasa medis Indonesia profesional tanpa mengarang temuan yang tidak tampak. Kembalikan HANYA JSON valid:
{
  "ekg_findings": "Poin interpretasi EKG (Heart Rate, Rhythm, Axis, Gelombang P, Interval PR, Durasi QRS, QTc, Gelombang Q, ST-T)"
}
PROMPT,
            'cxr' => <<<'PROMPT'
Baca gambar Foto Toraks (CXR) berikut dan susun interpretasi sistematis dalam bahasa medis Indonesia profesional tanpa mengarang temuan yang tidak tampak. Kembalikan HANYA JSON valid:
{
  "cxr_findings": "Poin interpretasi CXR (Airway, Bone, Cor, Diaphragm, Pulmo, Edge of Lung, dan Kesan)"
}
PROMPT,
            default => '',
        };
    }

    protected function extractViaAntigravity(
        string $model,
        string $absolutePath,
        bool $isPdf,
        string $pdfText,
        ?string $customInstruction = null
    ): array {
        $instruction = $customInstruction ?: $this->soapOcrInstruction();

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
        string $pdfText,
        ?string $customInstruction = null
    ): array {
        $instruction = $customInstruction ?: $this->soapOcrInstruction();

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
            $hasCustomUrl = $endpoint !== '' && str_contains($endpoint, 'generativelanguage');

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

            $candidateModels = $hasCustomUrl
                ? [$geminiModel]
                : array_values(array_unique([$geminiModel, 'gemini-2.5-flash', 'gemini-2.5-flash-lite']));

            $response = null;
            foreach ($candidateModels as $modelIndex => $candidateModel) {
                $geminiUrl = $hasCustomUrl
                    ? $endpoint
                    : "https://generativelanguage.googleapis.com/v1beta/models/{$candidateModel}:generateContent";

                $maxAttempts = $modelIndex === 0 ? 2 : 1;
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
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

                    if ($response->successful()) {
                        break 2;
                    }

                    if (! in_array($response->status(), [429, 500, 503], true)) {
                        break;
                    }

                    if ($attempt < $maxAttempts) {
                        usleep(600000);
                    }
                }

                if ($response && ! in_array($response->status(), [404, 429, 500, 503], true)) {
                    break;
                }
            }

            if (! $response || ! $response->successful()) {
                throw new \RuntimeException('Gemini Vision API error: HTTP '.($response?->status() ?? 0).' - '.($response?->body() ?? 'No response'));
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
            foreach ($decoded as $k => $v) {
                if (is_array($v)) {
                    $decoded[$k] = implode("\n", array_filter(array_map(
                        static fn ($item): string => is_scalar($item) ? trim((string) $item) : '',
                        $v
                    )));
                }
            }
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

    /**
     * Ensure per-parameter numbered explanations exist for lab_blood and lab_urine extractions.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function enrichNumberedLabExplanations(string $examType, array $fields): array
    {
        if ($examType === 'lab_blood') {
            if (trim((string) ($fields['lab_blood_impression_numbered'] ?? '')) === '') {
                $combined = trim(implode("\n", array_filter([
                    trim((string) ($fields['lab_blood'] ?? '')),
                    trim((string) ($fields['lab_chemistry_summary'] ?? '')),
                ])));
                if ($combined !== '') {
                    $fields['lab_blood_impression_numbered'] = $this->formatNumberedLabLines($combined);
                }
            }
        } elseif ($examType === 'lab_urine') {
            $u1 = trim((string) ($fields['lab_urine_impression_1'] ?? ''));
            $u2 = trim((string) ($fields['lab_urine_impression_2'] ?? ''));
            if ($u1 === '' && $u2 === '') {
                $rawUrine = trim((string) ($fields['lab_urine'] ?? ''));
                if ($rawUrine !== '') {
                    $parts = $this->splitUrineParametersIntoParts($rawUrine);
                    if ($parts['part1'] !== '') {
                        $fields['lab_urine_impression_1'] = $this->formatNumberedLabLines($parts['part1']);
                    }
                    if ($parts['part2'] !== '') {
                        $fields['lab_urine_impression_2'] = $this->formatNumberedLabLines($parts['part2']);
                    }
                }
            }
        }

        return $fields;
    }

    public function formatNumberedLabLines(string $rawLines): string
    {
        $lines = array_values(array_filter(array_map(
            static fn (string $line): string => ltrim(trim($line), "-•●* \t"),
            preg_split('/\r\n|\r|\n/', $rawLines) ?: []
        )));

        $formatted = [];
        foreach ($lines as $idx => $line) {
            $clean = preg_replace('/^\d+\.\s*/', '', $line) ?? $line;
            if ($clean === '') {
                continue;
            }
            $formatted[] = ($idx + 1).'. '.$this->describeLabLineClinically($clean);
        }

        return implode("\n", $formatted);
    }

    /**
     * @return array{part1: string, part2: string}
     */
    protected function splitUrineParametersIntoParts(string $rawUrine): array
    {
        $lines = array_values(array_filter(array_map(
            static fn (string $line): string => ltrim(trim($line), "-•●* \t"),
            preg_split('/\r\n|\r|\n/', $rawUrine) ?: []
        )));

        $sedimentRegex = '/(?:sedimen|silinder|cast|hialin|patologis|bakteri|jamur|yeast|kristal|epitel|lendir|mucus)/i';
        $part1 = [];
        $part2 = [];
        foreach ($lines as $line) {
            if (preg_match($sedimentRegex, $line)) {
                $part2[] = $line;
            } else {
                $part1[] = $line;
            }
        }

        if ($part1 !== [] && $part2 !== []) {
            return [
                'part1' => implode("\n", $part1),
                'part2' => implode("\n", $part2),
            ];
        }

        if (count($lines) <= 4) {
            return ['part1' => implode("\n", $lines), 'part2' => ''];
        }

        if ($part2 === [] && count($lines) > 5) {
            $half = (int) ceil(count($lines) / 2);
            $part1 = array_slice($lines, 0, $half);
            $part2 = array_slice($lines, $half);
        } elseif ($part1 === [] && $part2 !== []) {
            $half = (int) ceil(count($part2) / 2);
            $part1 = array_slice($part2, 0, $half);
            $part2 = array_slice($part2, $half);
        }

        return [
            'part1' => implode("\n", $part1),
            'part2' => implode("\n", $part2),
        ];
    }

    protected function describeLabLineClinically(string $line): string
    {
        if (str_contains($line, '—')) {
            return $line;
        }

        $lower = mb_strtolower($line);
        $isHigh = (bool) preg_match('/\((?:h|hh)\)|\btinggi\b|\bmeningkat\b/i', $lower);
        $isLow = (bool) preg_match('/\((?:l|ll)\)|\brendah\b|\bmenurun\b/i', $lower);
        $isPos = (bool) preg_match('/\(\+\)|\+[1-4]|[1-4]\+|\bpositif\b/i', $lower);

        $cleanLabel = trim((string) preg_replace('/\s*\((?:h|hh|l|ll)\)\s*/i', ' ', $line));
        $status = $isHigh ? 'tinggi' : ($isLow ? 'rendah' : ($isPos ? 'positif' : 'abnormal'));

        $meaningMap = [
            'hemoglobin' => [$isLow ? 'Penurunan kadar hemoglobin (anemia).' : 'Peningkatan hemoglobin (hemokonsentrasi/polisitemia).'],
            'hematokrit' => [$isLow ? 'Penurunan hematokrit.' : 'Peningkatan hematokrit (hemokonsentrasi/dehidrasi).'],
            'leukosit sedimen' => ['Leukosituria (indikasi infeksi/inflamasi saluran kemih).'],
            'leukosit esterase' => ['Positif leukosit esterase (dugaan infeksi saluran kemih).'],
            'leukosit' => [$isLow ? 'Leukopenia.' : 'Leukositosis (respons infeksi atau inflamasi).'],
            'trombosit' => [$isLow ? 'Trombositopenia.' : 'Trombositosis.'],
            'eosinofil' => [$isLow ? 'Eosinopenia relatif.' : 'Eosinofilia.'],
            'neutrofil' => [$isLow ? 'Neutropenia relatif.' : 'Neutrofilia relatif.'],
            'limfosit' => [$isLow ? 'Limfopenia relatif.' : 'Limfositosis relatif.'],
            'monosit' => [$isLow ? 'Monositopenia.' : 'Monositosis.'],
            'mcv' => [$isLow ? 'Mikrositik.' : 'Makrositik.'],
            'mch' => [$isLow ? 'Hipokromik.' : 'Hiperkromik.'],
            'rdw' => ['Anisositosis (variasi ukuran eritrosit meningkat).'],
            'glukosa' => [$isHigh ? 'Hiperglikemia.' : ($isPos ? 'Glukosuria.' : 'Hipoglikemia.')],
            'gda' => [$isHigh ? 'Hiperglikemia.' : 'Hipoglikemia.'],
            'gds' => [$isHigh ? 'Hiperglikemia.' : 'Hipoglikemia.'],
            'natrium' => [$isHigh ? 'Hipernatremia.' : 'Hiponatremia.'],
            'kalium' => [$isHigh ? 'Hiperkalemia.' : 'Hipokalemia.'],
            'albumin' => [$isLow ? 'Hipoalbuminemia.' : 'Peningkatan albumin.'],
            'kreatinin' => [$isHigh ? 'Peningkatan kreatinin.' : 'Penurunan kreatinin.'],
            'ureum' => ['Peningkatan ureum (azotemia/dehidrasi).'],
            'berat jenis' => [$isHigh ? 'Urine pekat (dapat menunjukkan dehidrasi).' : 'Urine encer.'],
            'protein' => ['Proteinuria.'],
            'keton' => ['Ketonuria (defisiensi asupan/katabolisme atau ketoasidosis).'],
            'nitrit' => ['Bakteriuria bermakna (dugaan infeksi saluran kemih).'],
            'eritrosit' => ['Hematuria.'],
            'silinder' => ['Silindruria.'],
            'bakteri' => ['Bakteriuria (dugaan infeksi saluran kemih).'],
            'jamur' => ['Kandiduria / temuan jamur dalam urine.'],
            'warna' => ['Perubahan warna/kejernihan urine (dugaan urine pekat atau infeksi).'],
        ];

        $meaning = '';
        foreach ($meaningMap as $keyword => [$desc]) {
            if (str_contains($lower, $keyword)) {
                $meaning = $desc;
                break;
            }
        }

        return $meaning !== ''
            ? "{$cleanLabel} — {$status}: {$meaning}"
            : "{$cleanLabel} — {$status}.";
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
