<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Doctor\StoreSoapRequest;
use App\Models\Patient;
use App\Models\PptTemplate;
use App\Models\SoapAttachment;
use App\Models\SoapDetail;
use App\Models\SoapRecord;
use App\Models\SoapRevision;
use App\Services\ActivityLogService;
use App\Services\AiSoapService;
use App\Services\DefaultPptTemplateBuilder;
use App\Services\OcrExtractionService;
use App\Services\SystemSettingService;
use App\Services\WhoGrowthChartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class SoapController extends Controller
{
    public function index(Request $request): View
    {
        $doctor = auth()->user()->doctor;
        abort_unless($doctor !== null, 403, 'Profil dokter belum tersedia.');

        $search = trim((string) $request->input('search', ''));
        $status = (string) $request->input('status', '');
        $dateFrom = (string) $request->input('date_from', '');
        $dateTo = (string) $request->input('date_to', '');

        $soapRecords = SoapRecord::query()
            ->where('doctor_id', $doctor->id)
            ->with(['patient', 'latestPptExport'])
            ->when($search !== '', fn ($q) => $q->where(function ($sub) use ($search) {
                $sub->where('soap_code', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhereHas('patient', fn ($p) => $p->where('full_name', 'like', "%{$search}%")->orWhere('medical_record_number', 'like', "%{$search}%"));
            }))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($dateFrom !== '', fn ($q) => $q->whereDate('exam_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->whereDate('exam_date', '<=', $dateTo))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $statuses = SoapRecord::statusOptions();

        return view('doctor.soap.index', compact(
            'soapRecords',
            'statuses',
            'search',
            'status',
            'dateFrom',
            'dateTo'
        ));
    }

    public function create(
        Request $request,
        SystemSettingService $settings,
        WhoGrowthChartService $whoService,
        DefaultPptTemplateBuilder $templateBuilder
    ): View {
        $doctor = auth()->user()->doctor;
        abort_unless($doctor !== null, 403, 'Profil dokter belum tersedia.');

        $templateBuilder->syncOfficialTemplates(auth()->id());
        $patients = Patient::query()->orderBy('full_name')->get();
        $templates = PptTemplate::query()->orderByDesc('is_active')->orderByDesc('slide_count')->get();
        $selectedTemplateId = $request->integer('template_id') ?: (int) old('preferred_ppt_template_id');
        $selectedTemplate = $selectedTemplateId ? $templates->firstWhere('id', $selectedTemplateId) : null;
        $maxUploadMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $requestedMethod = (string) $request->input('method', 'manual');
        $initialMethod = in_array($requestedMethod, ['manual', 'notes'], true) ? $requestedMethod : 'manual';
        $whoCompactLmsJson = $whoService->getCompactLmsJson();

        return view('doctor.soap.create', compact('doctor', 'patients', 'templates', 'selectedTemplateId', 'selectedTemplate', 'maxUploadMb', 'initialMethod', 'whoCompactLmsJson'));
    }

    public function parseNotes(
        Request $request,
        OcrExtractionService $ocrService,
        AiSoapService $aiService,
        SystemSettingService $settings
    ): JsonResponse {
        $maxMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $maxKb = $maxMb * 1024;

        $v = $request->validate([
            'raw_notes' => ['required', 'string', 'max:30000'],
            'lab_blood_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'lab_urine_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'ekg_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'cxr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
        ]);

        $deterministicFields = $ocrService->parseSoapText($v['raw_notes']);
        $extractedExamFields = $this->extractUploadedExamFields($request, $ocrService);

        if ($extractedExamFields !== []) {
            $summary = $this->composeSupportingExamSummary($extractedExamFields);
            if ($summary !== '') {
                $extractedExamFields['supporting_examination'] = $summary;
            }
            foreach ($extractedExamFields as $k => $val) {
                $deterministicFields[$k] = $val;
            }
        }

        try {
            $parsed = $aiService->parseAndPolishRawNotes($v['raw_notes'], $deterministicFields, $extractedExamFields);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => 'Gagal memproses catatan dengan AI: '.$e->getMessage(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'mode' => $parsed['mode'],
            'fields' => $parsed['fields'],
            'extracted_exam_fields' => $extractedExamFields,
            'message' => $parsed['mode'] === 'ai'
                ? 'Catatan berhasil dirapikan AI menjadi narasi profesional sesuai template PPT.'
                : 'Catatan berhasil dipetakan ke formulir SOAP. Silakan periksa atau langsung proses dengan AI.',
        ]);
    }

    public function generateAssessment(
        Request $request,
        AiSoapService $aiService,
        OcrExtractionService $ocrService,
        SystemSettingService $settings
    ): JsonResponse {
        $doctor = auth()->user()->doctor;
        abort_unless($doctor !== null, 403, 'Profil dokter belum tersedia.');

        $maxMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $maxKb = $maxMb * 1024;

        $request->validate([
            'lab_blood_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'lab_urine_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'ekg_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'cxr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
        ]);

        $payload = $request->only($this->detailFields());
        $structuredInput = is_array($request->input('morning_report_structured'))
            ? $request->input('morning_report_structured')
            : [];

        $extractedExamFields = [];
        $examSlotMap = [
            'lab_blood_image' => 'lab_blood',
            'lab_urine_image' => 'lab_urine',
            'ekg_image' => 'ekg',
            'cxr_image' => 'cxr',
        ];
        foreach ($examSlotMap as $inputName => $examType) {
            if (! $request->hasFile($inputName)) {
                continue;
            }
            $examFile = $request->file($inputName);
            $examExtracted = $ocrService->extractExaminationImage(
                $examType,
                $examFile->getRealPath(),
                $examFile->getMimeType() ?: 'image/png',
                $examFile->getClientOriginalName(),
                auth()->user()
            );

            foreach ($examExtracted as $k => $v) {
                $cleanVal = $this->flattenExamValue($v);
                if ($cleanVal === '') {
                    continue;
                }
                if (in_array($k, ['lab_chemistry_summary', 'lab_blood_impression', 'lab_urine_impression'], true)) {
                    if (trim((string) ($structuredInput[$k] ?? '')) === '') {
                        $structuredInput[$k] = $cleanVal;
                        $extractedExamFields[$k] = $cleanVal;
                    }
                } elseif (in_array($k, ['lab_blood_impression_numbered', 'lab_urine_impression_1', 'lab_urine_impression_2'], true)) {
                    $pedInput = is_array($structuredInput['pediatric'] ?? null) ? $structuredInput['pediatric'] : [];
                    if (trim((string) ($pedInput[$k] ?? '')) === '') {
                        $pedInput[$k] = $cleanVal;
                        $structuredInput['pediatric'] = $pedInput;
                        $extractedExamFields[$k] = $cleanVal;
                    }
                } elseif (trim((string) ($payload[$k] ?? '')) === '') {
                    $payload[$k] = $cleanVal;
                    $extractedExamFields[$k] = $cleanVal;
                }
            }
        }

        $composedHpi = $ocrService->composeHistoryOfPresentIllness($payload);
        $manualHpi = trim((string) ($payload['history_of_present_illness'] ?? ''));
        if ($manualHpi === '' && $composedHpi !== '') {
            $payload['history_of_present_illness'] = $composedHpi;
        } elseif ($manualHpi !== '' && $composedHpi !== '' && ! str_contains($manualHpi, 'Onset:') && ! str_contains($manualHpi, 'Kronologi:')) {
            $payload['history_of_present_illness'] = $composedHpi."\nCatatan RPS: ".$manualHpi;
        }

        $composedPf = $ocrService->composeRegionalPhysicalExam($payload);
        if (trim((string) ($payload['physical_examination'] ?? '')) === '' && $composedPf !== '') {
            $payload['physical_examination'] = $composedPf;
        }

        $hasAnyClinicalInput = collect([
            $payload['chief_complaint'] ?? null,
            $payload['history_of_present_illness'] ?? null,
            $payload['blood_pressure'] ?? null,
            $payload['heart_rate'] ?? null,
            $payload['temperature'] ?? null,
            $payload['respiratory_rate'] ?? null,
            $payload['oxygen_saturation'] ?? null,
            $payload['physical_examination'] ?? null,
            $payload['exam_head_neck'] ?? null,
            $payload['exam_thorax'] ?? null,
            $payload['exam_abdomen'] ?? null,
            $payload['exam_extremities'] ?? null,
            $payload['lab_blood'] ?? null,
            $payload['lab_urine'] ?? null,
            $payload['ekg_findings'] ?? null,
            $payload['cxr_findings'] ?? null,
            $payload['supporting_examination'] ?? null,
            $structuredInput['lab_chemistry_summary'] ?? null,
            $structuredInput['lab_blood_impression'] ?? null,
            $structuredInput['lab_urine_impression'] ?? null,
        ])->contains(fn ($v): bool => trim((string) $v) !== '');

        if (! $hasAnyClinicalInput) {
            return response()->json([
                'ok' => false,
                'message' => 'Isi minimal keluhan utama, pemeriksaan fisik, atau hasil pemeriksaan lab/penunjang pada langkah sebelumnya terlebih dahulu.',
            ], 422);
        }

        $patientData = [
            'full_name' => trim((string) $request->input('new_patient_name', '')),
            'medical_record_number' => trim((string) $request->input('new_patient_mrn', '')),
            'gender' => $request->input('new_patient_gender'),
            'gender_label' => match ($request->input('new_patient_gender')) {
                'L' => 'Laki-laki',
                'P' => 'Perempuan',
                default => null,
            },
            'age' => $request->input('new_patient_age'),
        ];
        if ($request->input('patient_mode') === 'existing' && $request->filled('patient_id')) {
            $existingPatient = Patient::query()->find($request->input('patient_id'));
            if ($existingPatient) {
                $patientData = [
                    'full_name' => $existingPatient->full_name,
                    'medical_record_number' => $existingPatient->medical_record_number,
                    'gender' => $existingPatient->gender,
                    'gender_label' => $existingPatient->gender_label,
                    'age' => $existingPatient->computed_age,
                ];
            }
        }

        $clinicalPayload = [
            'exam_date' => $request->input('exam_date') ?: now()->format('Y-m-d'),
            'department' => $request->input('department') ?: $doctor->department,
            'doctor_name' => $doctor->full_name_with_title,
            'patient' => $patientData,
            'subjective' => [
                'anamnesis_type' => $payload['anamnesis_type'] ?? null,
                'chief_complaint' => $payload['chief_complaint'] ?? null,
                'complaint_onset' => $payload['complaint_onset'] ?? null,
                'complaint_location' => $payload['complaint_location'] ?? null,
                'complaint_quality' => $payload['complaint_quality'] ?? null,
                'complaint_quantity' => $payload['complaint_quantity'] ?? null,
                'complaint_chronology' => $payload['complaint_chronology'] ?? null,
                'aggravating_factors' => $payload['aggravating_factors'] ?? null,
                'relieving_factors' => $payload['relieving_factors'] ?? null,
                'associated_symptoms' => $payload['associated_symptoms'] ?? null,
                'history_of_present_illness' => $payload['history_of_present_illness'] ?? null,
                'past_medical_history' => $payload['past_medical_history'] ?? null,
                'hospitalization_history' => $payload['hospitalization_history'] ?? null,
                'family_history' => $payload['family_history'] ?? null,
                'medication_history' => $payload['medication_history'] ?? null,
                'allergy_history' => $payload['allergy_history'] ?? null,
                'social_history' => $payload['social_history'] ?? null,
            ],
            'objective' => [
                'general_condition' => $payload['general_condition'] ?? null,
                'gcs' => $payload['gcs'] ?? null,
                'blood_pressure' => $payload['blood_pressure'] ?? null,
                'heart_rate' => $payload['heart_rate'] ?? null,
                'temperature' => $payload['temperature'] ?? null,
                'respiratory_rate' => $payload['respiratory_rate'] ?? null,
                'oxygen_saturation' => $payload['oxygen_saturation'] ?? null,
                'physical_examination' => $payload['physical_examination'] ?? null,
                'exam_head_neck' => $payload['exam_head_neck'] ?? null,
                'exam_thorax' => $payload['exam_thorax'] ?? null,
                'exam_abdomen' => $payload['exam_abdomen'] ?? null,
                'exam_extremities' => $payload['exam_extremities'] ?? null,
                'supporting_examination' => $payload['supporting_examination'] ?? null,
                'lab_blood' => $payload['lab_blood'] ?? null,
                'lab_urine' => $payload['lab_urine'] ?? null,
                'ekg_findings' => $payload['ekg_findings'] ?? null,
                'cxr_findings' => $payload['cxr_findings'] ?? null,
            ],
            'assessment' => [],
            'planning' => [],
            'morning_report_structured' => array_filter([
                'lab_chemistry_summary' => $structuredInput['lab_chemistry_summary'] ?? null,
                'lab_blood_impression' => $structuredInput['lab_blood_impression'] ?? null,
                'lab_urine_impression' => $structuredInput['lab_urine_impression'] ?? null,
                'pediatric' => is_array($structuredInput['pediatric'] ?? null) ? $structuredInput['pediatric'] : null,
            ], static fn ($v): bool => is_array($v) ? $v !== [] : trim((string) $v) !== ''),
        ];

        try {
            $generated = $aiService->generateAssessmentAndPlanning($clinicalPayload);

            return response()->json([
                'ok' => true,
                'mode' => $generated['status'],
                'provider' => $generated['provider'],
                'model' => $generated['model'],
                'message' => $generated['status'] === 'success'
                    ? 'Diagnosis & Terapi berhasil disusun oleh AI berdasarkan data pasien, anamnesis, pemeriksaan fisik, dan hasil lab.'
                    : 'Diagnosis & Terapi disusun menggunakan mode lokal berdasarkan data klinis dan hasil lab yang tercatat.',
                'assessment_planning' => $generated['assessment_planning'],
                'extracted_exam_fields' => $extractedExamFields,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => 'Gagal menyusun Diagnosis & Terapi dengan AI: '.$e->getMessage(),
            ], 422);
        }
    }

    public function extractExams(
        Request $request,
        OcrExtractionService $ocrService,
        SystemSettingService $settings
    ): JsonResponse {
        $doctor = auth()->user()->doctor;
        abort_unless($doctor !== null, 403, 'Profil dokter belum tersedia.');

        $maxMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $maxKb = $maxMb * 1024;

        $request->validate([
            'lab_blood_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'lab_urine_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'ekg_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'cxr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
        ]);

        $examSlotMap = [
            'lab_blood_image' => 'lab_blood',
            'lab_urine_image' => 'lab_urine',
            'ekg_image' => 'ekg',
            'cxr_image' => 'cxr',
        ];

        $uploadedSlots = array_filter($examSlotMap, fn (string $examType, string $inputName): bool => $request->hasFile($inputName), ARRAY_FILTER_USE_BOTH);
        if ($uploadedSlots === []) {
            return response()->json([
                'ok' => false,
                'message' => 'Unggah minimal satu foto hasil pemeriksaan (Lab Darah, Urinalisa, EKG, atau CXR) terlebih dahulu.',
            ], 422);
        }

        $extractedSlots = [];
        $fields = $this->extractUploadedExamFields($request, $ocrService, $extractedSlots);

        if ($fields === []) {
            return response()->json([
                'ok' => false,
                'message' => 'AI belum dapat membaca foto pemeriksaan. Pastikan API Key AI/OCR aktif di Pengaturan AI & OCR dan foto terbaca jelas.',
            ], 422);
        }

        $summary = $this->composeSupportingExamSummary($fields);
        if ($summary !== '') {
            $fields['supporting_examination'] = $summary;
        }

        return response()->json([
            'ok' => true,
            'fields' => $fields,
            'extracted_slots' => $extractedSlots,
            'message' => 'Hasil pemeriksaan penunjang berhasil dibaca otomatis oleh AI.',
        ]);
    }

    /**
     * @param  list<string>  $extractedSlots
     * @return array<string, string>
     */
    protected function extractUploadedExamFields(
        Request $request,
        OcrExtractionService $ocrService,
        array &$extractedSlots = []
    ): array {
        $examSlotMap = [
            'lab_blood_image' => 'lab_blood',
            'lab_urine_image' => 'lab_urine',
            'ekg_image' => 'ekg',
            'cxr_image' => 'cxr',
        ];

        $fields = [];
        foreach ($examSlotMap as $inputName => $examType) {
            if (! $request->hasFile($inputName)) {
                continue;
            }
            $examFile = $request->file($inputName);
            $examExtracted = $ocrService->extractExaminationImage(
                $examType,
                $examFile->getRealPath(),
                $examFile->getMimeType() ?: 'image/png',
                $examFile->getClientOriginalName(),
                auth()->user()
            );

            $slotHasValue = false;
            foreach ($examExtracted as $k => $v) {
                $cleanVal = $this->flattenExamValue($v);
                if ($cleanVal !== '' && in_array($k, [
                    'lab_blood',
                    'lab_chemistry_summary',
                    'lab_blood_impression',
                    'lab_blood_impression_numbered',
                    'lab_urine',
                    'lab_urine_impression',
                    'lab_urine_impression_1',
                    'lab_urine_impression_2',
                    'ekg_findings',
                    'cxr_findings',
                ], true)) {
                    $fields[$k] = $cleanVal;
                    $slotHasValue = true;
                }
            }
            if ($slotHasValue) {
                $extractedSlots[] = $examType;
            }
        }

        return $fields;
    }

    protected function composeSupportingExamSummary(array $fields): string
    {
        $summaryParts = array_values(array_filter([
            filled($fields['lab_blood_impression'] ?? null) ? 'Lab Darah: '.$fields['lab_blood_impression'] : null,
            filled($fields['lab_urine_impression'] ?? null) ? 'Urinalisa: '.$fields['lab_urine_impression'] : null,
            filled($fields['ekg_findings'] ?? null) ? 'EKG: '.Str::of($fields['ekg_findings'])->replace(["\r\n", "\r", "\n"], '; ')->limit(160) : null,
            filled($fields['cxr_findings'] ?? null) ? 'CXR: '.Str::of($fields['cxr_findings'])->replace(["\r\n", "\r", "\n"], '; ')->limit(160) : null,
        ]));

        return implode(' | ', $summaryParts);
    }

    protected function flattenExamValue(mixed $value): string
    {
        if (is_array($value)) {
            return trim(implode("\n", array_filter(array_map(
                static fn ($item): string => is_scalar($item) ? trim((string) $item) : '',
                $value
            ))));
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function extractOcr(
        Request $request,
        OcrExtractionService $ocrService,
        SystemSettingService $settings
    ): JsonResponse {
        $maxMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $maxKb = $maxMb * 1024;

        $request->validate([
            'soap_documents' => ['required', 'array', 'min:1', 'max:10'],
            'soap_documents.*' => ['required', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'lab_blood_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'lab_urine_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'ekg_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'cxr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
        ], [
            'soap_documents.required' => 'Pilih minimal satu foto formulir SOAP.',
            'soap_documents.*.mimes' => 'Hanya file foto JPG, JPEG, atau PNG yang diperbolehkan (PDF tidak didukung).',
        ]);

        $files = $request->file('soap_documents', []);
        $tempDir = 'soap_temp/'.auth()->id();
        $storedFiles = [];

        foreach ($files as $file) {
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $storedName = now()->format('YmdHis').'_'.Str::random(8).'.'.$ext;
            $storedPath = $file->storeAs($tempDir, $storedName, 'local');
            $storedFiles[] = [
                'file' => $file,
                'temp_path' => $storedPath,
                'absolutePath' => Storage::disk('local')->path($storedPath),
                'mimeType' => $file->getMimeType() ?: 'image/jpeg',
                'originalName' => $file->getClientOriginalName(),
                'fileSize' => $file->getSize() ?: 0,
            ];
        }

        try {
            $result = $ocrService->extractFromFiles(
                files: array_map(fn (array $item): array => [
                    'absolutePath' => $item['absolutePath'],
                    'mimeType' => $item['mimeType'],
                    'originalName' => $item['originalName'],
                ], $storedFiles),
                user: auth()->user(),
            );

            $fields = is_array($result['fields'] ?? null) ? $result['fields'] : [];

            $examSlotMap = [
                'lab_blood_image' => 'lab_blood',
                'lab_urine_image' => 'lab_urine',
                'ekg_image' => 'ekg',
                'cxr_image' => 'cxr',
            ];
            foreach ($examSlotMap as $inputName => $examType) {
                if ($request->hasFile($inputName)) {
                    $examFile = $request->file($inputName);
                    $examExtracted = $ocrService->extractExaminationImage(
                        $examType,
                        $examFile->getRealPath(),
                        $examFile->getMimeType() ?: 'image/png',
                        $examFile->getClientOriginalName(),
                        auth()->user()
                    );
                    foreach ($examExtracted as $k => $v) {
                        $cleanVal = $this->flattenExamValue($v);
                        if ($cleanVal !== '' && trim((string) ($fields[$k] ?? '')) === '') {
                            $fields[$k] = $cleanVal;
                        }
                    }
                }
            }

            $attachments = array_map(fn (array $item): array => [
                'temp_path' => $item['temp_path'],
                'original_name' => $item['originalName'],
                'mime_type' => $item['mimeType'],
                'file_size' => $item['fileSize'],
            ], $storedFiles);

            return response()->json([
                'ok' => true,
                'mode' => $result['mode'],
                'provider' => $result['provider'],
                'message' => $result['message'],
                'raw_text' => $result['raw_text'],
                'fields' => $fields,
                'attachments' => $attachments,
            ]);
        } catch (Throwable $e) {
            foreach ($storedFiles as $item) {
                Storage::disk('local')->delete($item['temp_path']);
            }

            return response()->json([
                'ok' => false,
                'message' => 'Gagal mengekstrak foto SOAP: '.$e->getMessage(),
            ], 422);
        }
    }

    public function storeFromOcr(
        Request $request,
        OcrExtractionService $ocrService,
        AiSoapService $aiService,
        SystemSettingService $settings,
        ActivityLogService $activityLog
    ): RedirectResponse {
        @set_time_limit(240);

        $doctor = auth()->user()->doctor;
        abort_unless($doctor !== null, 403, 'Profil dokter belum tersedia.');

        $maxMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $maxKb = $maxMb * 1024;

        $request->validate([
            'soap_documents' => ['required', 'array', 'min:1', 'max:10'],
            'soap_documents.*' => ['required', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'preferred_ppt_template_id' => ['nullable', 'exists:ppt_templates,id'],
            'lab_blood_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'lab_urine_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'ekg_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'cxr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
            'clinical_images' => ['nullable', 'array', 'max:10'],
            'clinical_images.*' => ['file', 'mimes:jpg,jpeg,png', "max:{$maxKb}"],
        ], [
            'soap_documents.required' => 'Pilih minimal satu foto formulir SOAP.',
            'soap_documents.*.mimes' => 'Hanya file foto JPG, JPEG, atau PNG yang diperbolehkan (PDF tidak didukung).',
        ]);

        $files = $request->file('soap_documents', []);
        $tempDir = 'soap_temp/'.auth()->id();
        $storedFiles = [];

        foreach ($files as $file) {
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $storedName = now()->format('YmdHis').'_'.Str::random(8).'.'.$ext;
            $storedPath = $file->storeAs($tempDir, $storedName, 'local');
            $storedFiles[] = [
                'file' => $file,
                'temp_path' => $storedPath,
                'absolutePath' => Storage::disk('local')->path($storedPath),
                'mimeType' => $file->getMimeType() ?: 'image/jpeg',
                'originalName' => $file->getClientOriginalName(),
                'fileSize' => $file->getSize() ?: 0,
            ];
        }

        try {
            $result = $ocrService->extractFromFiles(
                files: array_map(fn (array $item): array => [
                    'absolutePath' => $item['absolutePath'],
                    'mimeType' => $item['mimeType'],
                    'originalName' => $item['originalName'],
                ], $storedFiles),
                user: auth()->user(),
            );
        } catch (Throwable $e) {
            foreach ($storedFiles as $item) {
                Storage::disk('local')->delete($item['temp_path']);
            }

            return redirect()
                ->back()
                ->with('error', 'Gagal mengekstrak foto SOAP: '.$e->getMessage());
        }

        $fields = is_array($result['fields'] ?? null) ? $result['fields'] : [];

        $mrn = trim((string) ($fields['medical_record_number'] ?? ''));
        if ($mrn === '') {
            $mrn = 'RM-OCR-'.now()->format('YmdHis');
        }

        $patientName = trim((string) ($fields['patient_name'] ?? ''));
        if ($patientName === '') {
            $patientName = 'Pasien Formulir SOAP ('.now()->format('d/m H:i').')';
        }

        $rawGender = strtoupper(trim((string) ($fields['gender'] ?? 'L')));
        $gender = in_array($rawGender, ['P', 'PEREMPUAN', 'WANITA', 'F', 'FEMALE'], true) ? 'P' : 'L';

        $age = null;
        if (isset($fields['age']) && preg_match('/\d+/', (string) $fields['age'], $ageMatch)) {
            $parsedAge = (int) $ageMatch[0];
            if ($parsedAge >= 0 && $parsedAge <= 130) {
                $age = $parsedAge;
            }
        }

        $examDate = now()->format('Y-m-d');
        if (! empty($fields['exam_date'])) {
            try {
                $examDate = Carbon::parse((string) $fields['exam_date'])->format('Y-m-d');
            } catch (Throwable) {
                $examDate = now()->format('Y-m-d');
            }
        }

        $department = trim((string) ($fields['department'] ?? ''));
        if ($department === '') {
            $department = $doctor->department ?: 'Rawat Inap';
        }

        $soapRecord = DB::transaction(function () use (
            $request,
            $doctor,
            $ocrService,
            $storedFiles,
            $result,
            $fields,
            $mrn,
            $patientName,
            $gender,
            $age,
            $examDate,
            $department
        ): SoapRecord {
            $patientPayload = [
                'full_name' => Str::limit($patientName, 150, ''),
                'gender' => $gender,
                'created_by' => auth()->id(),
            ];
            if ($age !== null) {
                $patientPayload['age'] = $age;
            }
            if (! empty($fields['address'])) {
                $patientPayload['address'] = Str::limit(trim((string) $fields['address']), 500, '');
            }
            if (! empty($fields['religion'])) {
                $patientPayload['religion'] = Str::limit(trim((string) $fields['religion']), 60, '');
            }
            if (! empty($fields['education_level'])) {
                $patientPayload['education_level'] = Str::limit(trim((string) $fields['education_level']), 80, '');
            }
            if (! empty($fields['occupation'])) {
                $patientPayload['occupation'] = Str::limit(trim((string) $fields['occupation']), 120, '');
            }

            $patient = Patient::withTrashed()->updateOrCreate(
                ['medical_record_number' => Str::limit($mrn, 50, '')],
                $patientPayload
            );
            if ($patient->trashed()) {
                $patient->restore();
            }

            $soap = SoapRecord::query()->create([
                'soap_code' => $this->generateSoapCode(),
                'doctor_id' => $doctor->id,
                'patient_id' => $patient->id,
                'created_by' => auth()->id(),
                'exam_date' => $examDate,
                'department' => Str::limit($department, 120, ''),
                'preferred_ppt_template_id' => $request->input('preferred_ppt_template_id'),
                'input_method' => SoapRecord::INPUT_OCR,
                'status' => SoapRecord::STATUS_DRAFT,
            ]);

            $detailPayload = ['soap_record_id' => $soap->id];
            foreach ($this->detailFields() as $fieldKey) {
                if (! array_key_exists($fieldKey, $fields) || $fields[$fieldKey] === null) {
                    continue;
                }
                $value = $fields[$fieldKey];
                if (is_array($value)) {
                    $value = implode("\n", array_filter(array_map('strval', $value), fn (string $v): bool => trim($v) !== ''));
                }
                if (is_scalar($value)) {
                    $trimmed = trim((string) $value);
                    if ($trimmed !== '') {
                        $detailPayload[$fieldKey] = $trimmed;
                    }
                }
            }

            $composedHpi = $ocrService->composeHistoryOfPresentIllness($detailPayload);
            if (trim((string) ($detailPayload['history_of_present_illness'] ?? '')) === '' && $composedHpi !== '') {
                $detailPayload['history_of_present_illness'] = $composedHpi;
            }

            $composedPf = $ocrService->composeRegionalPhysicalExam($detailPayload);
            if (trim((string) ($detailPayload['physical_examination'] ?? '')) === '' && $composedPf !== '') {
                $detailPayload['physical_examination'] = $composedPf;
            }

            $structuredFromOcr = [];
            foreach (['lab_chemistry_summary', 'lab_blood_impression', 'lab_urine_impression'] as $sKey) {
                $sVal = trim((string) ($fields[$sKey] ?? ''));
                if ($sVal !== '') {
                    $structuredFromOcr[$sKey] = $sVal;
                }
            }
            if ($structuredFromOcr !== []) {
                $detailPayload['morning_report_structured_json'] = $structuredFromOcr;
            }

            $detail = SoapDetail::query()->create($detailPayload);

            foreach ($storedFiles as $index => $item) {
                $destPath = 'soap_attachments/'.$soap->id.'/'.basename($item['temp_path']);
                Storage::disk('local')->move($item['temp_path'], $destPath);

                SoapAttachment::query()->create([
                    'soap_record_id' => $soap->id,
                    'uploaded_by' => auth()->id(),
                    'original_name' => $item['originalName'],
                    'stored_path' => $destPath,
                    'mime_type' => $item['mimeType'],
                    'file_size' => $item['fileSize'] ?: Storage::disk('local')->size($destPath),
                    'attachment_type' => 'soap_form',
                    'ocr_status' => 'completed',
                    'ocr_raw_text' => $index === 0 ? ($result['raw_text'] ?? null) : null,
                    'include_in_ppt' => false,
                ]);
            }

            $this->attachExaminationImages($request, $soap);

            SoapRevision::query()->create([
                'soap_record_id' => $soap->id,
                'user_id' => auth()->id(),
                'version_number' => 1,
                'action' => 'created',
                'original_snapshot' => $detail->originalSnapshot(),
                'notes' => 'SOAP dibuat otomatis dari upload '.count($storedFiles).' foto formulir OCR.',
            ]);

            return $soap;
        });

        $activityLog->log('soap.created', "Membuat SOAP baru {$soapRecord->soap_code} dari upload formulir.", $soapRecord);

        $this->extractAndFillExamImages($soapRecord, $ocrService);

        try {
            $aiService->processSoapRecord($soapRecord, auth()->user());

            return redirect()
                ->route('doctor.soap.review', $soapRecord)
                ->with('success', 'Formulir SOAP berhasil diekstrak dan narasi Morning Report telah disusun oleh AI. Silakan periksa dan setujui.');
        } catch (Throwable $e) {
            return redirect()
                ->route('doctor.soap.review', $soapRecord)
                ->with('error', 'Formulir SOAP berhasil diekstrak dan disimpan, namun pemrosesan AI gagal: '.$e->getMessage());
        }
    }

    public function store(
        StoreSoapRequest $request,
        AiSoapService $aiService,
        OcrExtractionService $ocrService,
        ActivityLogService $activityLog
    ): RedirectResponse {
        $doctor = auth()->user()->doctor;
        abort_unless($doctor !== null, 403);

        $soapRecord = DB::transaction(function () use ($request, $doctor, $ocrService): SoapRecord {
            $patient = $this->resolvePatient($request);

            $soap = SoapRecord::query()->create([
                'soap_code' => $this->generateSoapCode(),
                'doctor_id' => $doctor->id,
                'patient_id' => $patient->id,
                'created_by' => auth()->id(),
                'exam_date' => $request->input('exam_date'),
                'department' => $request->input('department'),
                'preferred_ppt_template_id' => $request->input('preferred_ppt_template_id'),
                'input_method' => $request->input('input_method', SoapRecord::INPUT_MANUAL),
                'status' => SoapRecord::STATUS_DRAFT,
            ]);

            $detail = SoapDetail::query()->create(array_merge(
                ['soap_record_id' => $soap->id],
                $this->prepareDetailPayload($request, $ocrService)
            ));

            $this->attachUploadedFiles($request, $soap);

            SoapRevision::query()->create([
                'soap_record_id' => $soap->id,
                'user_id' => auth()->id(),
                'version_number' => 1,
                'action' => 'created',
                'original_snapshot' => $detail->originalSnapshot(),
                'notes' => $soap->input_method === SoapRecord::INPUT_OCR
                    ? 'Draft SOAP dibuat dari hasil ekstraksi formulir OCR (diverifikasi dokter).'
                    : 'Draft SOAP dibuat melalui input manual.',
            ]);

            return $soap;
        });

        $activityLog->log('soap.created', "Membuat SOAP baru {$soapRecord->soap_code}.", $soapRecord);

        $this->extractAndFillExamImages($soapRecord, $ocrService);

        if ($request->input('action') === 'process_ai') {
            try {
                $aiService->processSoapRecord($soapRecord, auth()->user());

                return redirect()
                    ->route('doctor.soap.review', $soapRecord)
                    ->with('success', 'SOAP berhasil diolah oleh AI. Silakan review dan setujui narasi Morning Report.');
            } catch (Throwable $e) {
                return redirect()
                    ->route('doctor.soap.review', $soapRecord)
                    ->with('error', 'Draft SOAP tersimpan, namun pemrosesan AI gagal: '.$e->getMessage());
            }
        }

        return redirect()
            ->route('doctor.soap.edit', $soapRecord)
            ->with('success', 'SOAP berhasil disimpan sebagai draft.');
    }

    public function show(SoapRecord $soapRecord): View
    {
        $this->authorize('view', $soapRecord);
        $soapRecord->load(['patient', 'doctor.user', 'detail', 'attachments', 'revisions.user', 'pptExports.template']);

        return view('doctor.soap.show', compact('soapRecord'));
    }

    public function edit(
        SoapRecord $soapRecord,
        SystemSettingService $settings,
        WhoGrowthChartService $whoService,
        DefaultPptTemplateBuilder $templateBuilder
    ): View {
        $this->authorize('update', $soapRecord);
        $soapRecord->load(['patient', 'detail', 'attachments']);

        $templateBuilder->syncOfficialTemplates(auth()->id());
        $doctor = auth()->user()->doctor;
        $patients = Patient::query()->orderBy('full_name')->get();
        $templates = PptTemplate::query()->orderByDesc('is_active')->orderByDesc('slide_count')->get();
        $selectedTemplateId = $soapRecord->preferred_ppt_template_id ?? ($templates->firstWhere('is_active', true)?->id ?? $templates->first()?->id);
        $selectedTemplate = $selectedTemplateId ? $templates->firstWhere('id', $selectedTemplateId) : null;
        $maxUploadMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $whoCompactLmsJson = $whoService->getCompactLmsJson();

        return view('doctor.soap.edit', compact('soapRecord', 'doctor', 'patients', 'templates', 'selectedTemplateId', 'selectedTemplate', 'maxUploadMb', 'whoCompactLmsJson'));
    }

    public function update(
        StoreSoapRequest $request,
        SoapRecord $soapRecord,
        AiSoapService $aiService,
        OcrExtractionService $ocrService,
        ActivityLogService $activityLog
    ): RedirectResponse {
        $this->authorize('update', $soapRecord);

        if (! $soapRecord->isEditableByDoctor()) {
            return back()->with('error', 'SOAP yang sudah disetujui tidak dapat diubah melalui form input.');
        }

        DB::transaction(function () use ($request, $soapRecord, $ocrService): void {
            $patient = $this->resolvePatient($request);

            $soapRecord->update([
                'patient_id' => $patient->id,
                'exam_date' => $request->input('exam_date'),
                'department' => $request->input('department'),
                'preferred_ppt_template_id' => $request->input('preferred_ppt_template_id', $soapRecord->preferred_ppt_template_id),
                'input_method' => $request->input('input_method', $soapRecord->input_method),
            ]);

            $soapRecord->detail->update($this->prepareDetailPayload(
                $request,
                $ocrService,
                $soapRecord->detail?->morning_report_structured_json
            ));
            $this->attachUploadedFiles($request, $soapRecord);

            $nextVersion = ((int) $soapRecord->revisions()->max('version_number')) + 1;
            SoapRevision::query()->create([
                'soap_record_id' => $soapRecord->id,
                'user_id' => auth()->id(),
                'version_number' => $nextVersion,
                'action' => 'edited',
                'original_snapshot' => $soapRecord->detail->originalSnapshot(),
                'notes' => 'Data klinis SOAP diperbarui oleh dokter.',
            ]);
        });

        $activityLog->log('soap.updated', "Memperbarui draft SOAP {$soapRecord->soap_code}.", $soapRecord);

        $this->extractAndFillExamImages($soapRecord, $ocrService);

        if ($request->input('action') === 'process_ai') {
            try {
                $aiService->processSoapRecord($soapRecord, auth()->user());

                return redirect()
                    ->route('doctor.soap.review', $soapRecord)
                    ->with('success', 'SOAP berhasil diolah ulang oleh AI.');
            } catch (Throwable $e) {
                return redirect()
                    ->route('doctor.soap.review', $soapRecord)
                    ->with('error', 'Pemrosesan AI gagal: '.$e->getMessage());
            }
        }

        return redirect()->route('doctor.soap.edit', $soapRecord)->with('success', 'Perubahan SOAP berhasil disimpan.');
    }

    public function destroy(SoapRecord $soapRecord, ActivityLogService $activityLog): RedirectResponse
    {
        $this->authorize('delete', $soapRecord);

        $code = $soapRecord->soap_code;
        $soapRecord->delete();
        $activityLog->log('soap.deleted', "Menghapus draft SOAP {$code}.");

        return redirect()->route('doctor.soap.index')->with('success', "SOAP {$code} berhasil dihapus.");
    }

    protected function resolvePatient(StoreSoapRequest $request): Patient
    {
        if ($request->input('patient_mode') === 'new') {
            $mrn = trim((string) $request->input('new_patient_mrn'));

            $patient = Patient::withTrashed()->updateOrCreate(
                ['medical_record_number' => $mrn],
                [
                    'full_name' => trim((string) $request->input('new_patient_name')),
                    'gender' => $request->input('new_patient_gender'),
                    'date_of_birth' => $request->input('new_patient_dob'),
                    'age' => $request->input('new_patient_age'),
                    'address' => $request->input('new_patient_address'),
                    'religion' => $request->input('new_patient_religion'),
                    'education_level' => $request->input('new_patient_education'),
                    'occupation' => $request->input('new_patient_occupation'),
                    'created_by' => auth()->id(),
                ]
            );
            if ($patient->trashed()) {
                $patient->restore();
            }

            return $patient;
        }

        return Patient::query()->findOrFail($request->input('patient_id'));
    }

    protected function attachUploadedFiles(StoreSoapRequest $request, SoapRecord $soap): void
    {
        $ocrAttachmentsRaw = (string) $request->input('ocr_attachments_json', '');
        $ocrAttachments = [];
        if ($ocrAttachmentsRaw !== '') {
            $decoded = json_decode($ocrAttachmentsRaw, true);
            if (is_array($decoded)) {
                $ocrAttachments = $decoded;
            }
        }

        if (count($ocrAttachments) > 0) {
            foreach ($ocrAttachments as $index => $item) {
                $tempPath = (string) ($item['temp_path'] ?? '');
                if ($tempPath === '' || ! str_starts_with($tempPath, 'soap_temp/'.auth()->id().'/') || ! Storage::disk('local')->exists($tempPath)) {
                    continue;
                }

                $destPath = 'soap_attachments/'.$soap->id.'/'.basename($tempPath);
                Storage::disk('local')->move($tempPath, $destPath);

                SoapAttachment::query()->create([
                    'soap_record_id' => $soap->id,
                    'uploaded_by' => auth()->id(),
                    'original_name' => (string) ($item['original_name'] ?? basename($destPath)),
                    'stored_path' => $destPath,
                    'mime_type' => (string) ($item['mime_type'] ?? 'image/jpeg'),
                    'file_size' => (int) ($item['file_size'] ?? Storage::disk('local')->size($destPath)),
                    'attachment_type' => 'soap_form',
                    'ocr_status' => 'completed',
                    'ocr_raw_text' => $index === 0 ? $request->input('ocr_raw_text') : null,
                    'include_in_ppt' => false,
                ]);
            }
        } else {
            $tempPath = (string) $request->input('ocr_temp_path', '');
            if ($tempPath !== '' && str_starts_with($tempPath, 'soap_temp/'.auth()->id().'/') && Storage::disk('local')->exists($tempPath)) {
                $destPath = 'soap_attachments/'.$soap->id.'/'.basename($tempPath);
                Storage::disk('local')->move($tempPath, $destPath);

                SoapAttachment::query()->create([
                    'soap_record_id' => $soap->id,
                    'uploaded_by' => auth()->id(),
                    'original_name' => (string) ($request->input('ocr_original_name') ?: basename($destPath)),
                    'stored_path' => $destPath,
                    'mime_type' => (string) ($request->input('ocr_mime_type') ?: 'image/jpeg'),
                    'file_size' => (int) ($request->input('ocr_file_size') ?: Storage::disk('local')->size($destPath)),
                    'attachment_type' => 'soap_form',
                    'ocr_status' => 'completed',
                    'ocr_raw_text' => $request->input('ocr_raw_text'),
                    'include_in_ppt' => false,
                ]);
            }
        }

        $this->attachExaminationImages($request, $soap);
    }

    protected function attachExaminationImages(Request $request, SoapRecord $soap): void
    {
        if ($request->boolean('remove_physical_exam_image') && ! $request->hasFile('physical_exam_image')) {
            $soap->attachments()
                ->where('attachment_type', 'physical_exam_image')
                ->get()
                ->each(function (SoapAttachment $att): void {
                    Storage::disk('local')->delete($att->stored_path);
                    $att->delete();
                });
        }

        foreach (['lab_blood_image', 'lab_urine_image', 'ekg_image', 'cxr_image', 'physical_exam_image'] as $slotField) {
            if ($request->hasFile($slotField)) {
                if ($slotField === 'physical_exam_image') {
                    $soap->attachments()
                        ->where('attachment_type', 'physical_exam_image')
                        ->get()
                        ->each(function (SoapAttachment $att): void {
                            Storage::disk('local')->delete($att->stored_path);
                            $att->delete();
                        });
                }
                $image = $request->file($slotField);
                $path = $image->store('soap_attachments/'.$soap->id, 'local');
                SoapAttachment::query()->create([
                    'soap_record_id' => $soap->id,
                    'uploaded_by' => auth()->id(),
                    'original_name' => $image->getClientOriginalName(),
                    'stored_path' => $path,
                    'mime_type' => $image->getMimeType() ?: 'image/png',
                    'file_size' => $image->getSize() ?: 0,
                    'attachment_type' => $slotField,
                    'ocr_status' => 'not_applicable',
                    'include_in_ppt' => true,
                ]);
            }
        }

        if ($request->hasFile('clinical_images')) {
            foreach ($request->file('clinical_images') as $image) {
                $path = $image->store('soap_attachments/'.$soap->id, 'local');
                SoapAttachment::query()->create([
                    'soap_record_id' => $soap->id,
                    'uploaded_by' => auth()->id(),
                    'original_name' => $image->getClientOriginalName(),
                    'stored_path' => $path,
                    'mime_type' => $image->getMimeType() ?: 'image/png',
                    'file_size' => $image->getSize() ?: 0,
                    'attachment_type' => 'clinical_image',
                    'ocr_status' => 'not_applicable',
                    'include_in_ppt' => true,
                ]);
            }
        }
    }

    protected function extractAndFillExamImages(SoapRecord $soap, OcrExtractionService $ocrService): void
    {
        if ($ocrService->extractPendingExamImagesForRecord($soap, auth()->user())) {
            $soap->refresh();
        }
    }

    protected function prepareDetailPayload(
        StoreSoapRequest $request,
        OcrExtractionService $ocrService,
        ?array $existingStructured = null
    ): array {
        $payload = $request->only($this->detailFields());

        $rawChecklist = $request->input('physical_exam_checklist');
        if (is_string($rawChecklist) && trim($rawChecklist) !== '') {
            $decodedChecklist = json_decode($rawChecklist, true);
            $payload['physical_exam_checklist'] = is_array($decodedChecklist) ? $decodedChecklist : null;
        } else {
            $payload['physical_exam_checklist'] = null;
        }

        $composedHpi = $ocrService->composeHistoryOfPresentIllness($payload);
        $manualHpi = trim((string) ($payload['history_of_present_illness'] ?? ''));
        if ($manualHpi === '' && $composedHpi !== '') {
            $payload['history_of_present_illness'] = $composedHpi;
        } elseif ($manualHpi !== '' && $composedHpi !== '' && ! str_contains($manualHpi, 'Onset:') && ! str_contains($manualHpi, 'Kronologi:')) {
            $payload['history_of_present_illness'] = $composedHpi."\nCatatan RPS: ".$manualHpi;
        }

        $composedPf = $ocrService->composeRegionalPhysicalExam($payload);
        $manualPf = trim((string) ($payload['physical_examination'] ?? ''));
        if ($manualPf === '' && $composedPf !== '') {
            $payload['physical_examination'] = $composedPf;
        }

        $structuredInput = $request->input('morning_report_structured');
        if (is_array($structuredInput)) {
            $merged = $this->mergeMorningReportStructuredInput($existingStructured ?? [], $structuredInput, $payload);
            $payload['morning_report_structured_json'] = $merged;

            // Keep flat secondary/complication diagnoses in sync when per-diagnosis inputs are used
            $secNames = array_values(array_filter([
                trim((string) ($merged['dx_secondary_1']['name'] ?? '')),
                trim((string) ($merged['dx_secondary_2']['name'] ?? '')),
                trim((string) ($merged['dx_secondary_3']['name'] ?? '')),
            ], static fn (string $v): bool => $v !== '' && $v !== '-'));

            if ($secNames !== [] && trim((string) ($payload['secondary_diagnoses'] ?? '')) === '') {
                $payload['secondary_diagnoses'] = implode('; ', $secNames);
            }

            $compName = trim((string) ($merged['dx_complication']['name'] ?? ''));
            if ($compName !== '' && $compName !== '-' && trim((string) ($payload['complication_diagnoses'] ?? '')) === '') {
                $payload['complication_diagnoses'] = $compName;
            }
        }

        return $payload;
    }

    /**
     * Merge form-submitted structured Morning Report fields into existing JSON.
     */
    protected function mergeMorningReportStructuredInput(array $existing, array $input, array $payload): array
    {
        $cleanStr = static fn ($val): string => trim((string) ($val ?? ''));

        foreach (['lab_chemistry_summary', 'lab_blood_impression', 'lab_urine_impression'] as $key) {
            if (array_key_exists($key, $input)) {
                $val = $cleanStr($input[$key]);
                if ($val !== '') {
                    $existing[$key] = $val;
                } else {
                    unset($existing[$key]);
                }
            }
        }

        $dxPrimaryInput = is_array($input['dx_primary'] ?? null) ? $input['dx_primary'] : [];
        if ($dxPrimaryInput !== [] || filled($payload['diagnosis'] ?? null)) {
            $existing['dx_primary'] = [
                'name' => $cleanStr($dxPrimaryInput['name'] ?? ($payload['diagnosis'] ?? ($existing['dx_primary']['name'] ?? ''))),
                'pdx' => $cleanStr($dxPrimaryInput['pdx'] ?? ($payload['diagnostic_plan'] ?? ($existing['dx_primary']['pdx'] ?? ''))),
                'ptx' => $cleanStr($dxPrimaryInput['ptx'] ?? ($payload['therapy'] ?? ($existing['dx_primary']['ptx'] ?? ''))),
                'pmx' => $cleanStr($dxPrimaryInput['pmx'] ?? ($payload['monitoring_plan'] ?? ($existing['dx_primary']['pmx'] ?? ''))),
                'education' => $cleanStr($dxPrimaryInput['education'] ?? ($payload['education'] ?? ($existing['dx_primary']['education'] ?? ''))),
            ];
        }

        foreach (['dx_secondary_1', 'dx_secondary_2', 'dx_secondary_3', 'dx_complication'] as $dxKey) {
            if (! is_array($input[$dxKey] ?? null)) {
                continue;
            }
            $row = $input[$dxKey];
            $cleanedRow = [
                'name' => $cleanStr($row['name'] ?? ''),
                'pdx' => $cleanStr($row['pdx'] ?? ''),
                'ptx' => $cleanStr($row['ptx'] ?? ''),
                'pmx' => $cleanStr($row['pmx'] ?? ''),
                'education' => $cleanStr($row['education'] ?? ''),
            ];
            if (array_filter($cleanedRow, static fn (string $v): bool => $v !== '') !== []) {
                $existing[$dxKey] = $cleanedRow;
            } else {
                unset($existing[$dxKey]);
            }
        }

        if (is_array($input['pediatric'] ?? null)) {
            $pedInput = $input['pediatric'];
            $cleanedPed = [];
            foreach ($pedInput as $pKey => $pVal) {
                if ($pKey === 'plans' && is_array($pVal)) {
                    $cleanedPlans = [];
                    foreach ($pVal as $planRow) {
                        if (! is_array($planRow)) {
                            continue;
                        }
                        $cleanedPlanRow = [
                            'no' => $cleanStr($planRow['no'] ?? ''),
                            'problem' => $cleanStr($planRow['problem'] ?? ''),
                            'diagnostic' => $cleanStr($planRow['diagnostic'] ?? ''),
                            'therapy' => $cleanStr($planRow['therapy'] ?? ''),
                            'monitoring' => $cleanStr($planRow['monitoring'] ?? ''),
                            'education' => $cleanStr($planRow['education'] ?? ''),
                        ];
                        if (array_filter($cleanedPlanRow, static fn (string $v): bool => $v !== '') !== []) {
                            $cleanedPlans[] = $cleanedPlanRow;
                        }
                    }
                    $cleanedPed['plans'] = $cleanedPlans;
                } elseif (is_scalar($pVal) || $pVal === null) {
                    $cleanedStr = $cleanStr($pVal);
                    if ($cleanedStr !== '') {
                        $cleanedPed[$pKey] = $cleanedStr;
                    }
                }
            }
            if ($cleanedPed !== []) {
                $existing['pediatric'] = $cleanedPed;
            } else {
                unset($existing['pediatric']);
            }
        }

        return $existing;
    }

    protected function detailFields(): array
    {
        return [
            'anamnesis_type',
            'chief_complaint',
            'complaint_onset',
            'complaint_location',
            'complaint_quality',
            'complaint_quantity',
            'complaint_chronology',
            'aggravating_factors',
            'relieving_factors',
            'associated_symptoms',
            'history_of_present_illness',
            'past_medical_history',
            'hospitalization_history',
            'family_history',
            'medication_history',
            'allergy_history',
            'social_history',
            'general_condition',
            'gcs',
            'blood_pressure',
            'heart_rate',
            'temperature',
            'respiratory_rate',
            'oxygen_saturation',
            'physical_examination',
            'exam_head_neck',
            'exam_thorax',
            'exam_abdomen',
            'exam_extremities',
            'supporting_examination',
            'lab_blood',
            'lab_urine',
            'ekg_findings',
            'cxr_findings',
            'diagnosis',
            'secondary_diagnoses',
            'complication_diagnoses',
            'differential_diagnosis',
            'medical_problems',
            'temporary_problem_list',
            'permanent_problem_list',
            'diagnostic_plan',
            'therapy',
            'medication_plan',
            'monitoring_plan',
            'education',
            'follow_up_plan',
        ];
    }

    protected function generateSoapCode(): string
    {
        return 'SOAP-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
    }
}
