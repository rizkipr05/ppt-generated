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
use App\Services\OcrExtractionService;
use App\Services\SystemSettingService;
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

    public function create(Request $request, SystemSettingService $settings): View
    {
        $doctor = auth()->user()->doctor;
        abort_unless($doctor !== null, 403, 'Profil dokter belum tersedia.');

        $patients = Patient::query()->orderBy('full_name')->get();
        $templates = PptTemplate::query()->orderByDesc('is_active')->orderByDesc('slide_count')->get();
        $selectedTemplateId = $request->integer('template_id') ?: (int) old('preferred_ppt_template_id');
        $selectedTemplate = $selectedTemplateId ? $templates->firstWhere('id', $selectedTemplateId) : null;
        $maxUploadMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));
        $requestedMethod = (string) $request->input('method', 'manual');
        $initialMethod = in_array($requestedMethod, ['manual', 'notes', 'ocr'], true) ? $requestedMethod : 'manual';

        return view('doctor.soap.create', compact('doctor', 'patients', 'templates', 'selectedTemplateId', 'selectedTemplate', 'maxUploadMb', 'initialMethod'));
    }

    public function parseNotes(Request $request, OcrExtractionService $ocrService): JsonResponse
    {
        $v = $request->validate([
            'raw_notes' => ['required', 'string', 'max:30000'],
        ]);

        $fields = $ocrService->parseSoapText($v['raw_notes']);

        return response()->json([
            'ok' => true,
            'fields' => $fields,
            'message' => 'Catatan Anamnesis IPD berhasil dipetakan ke formulir SOAP. Silakan periksa atau langsung proses dengan AI.',
        ]);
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
                'fields' => $result['fields'],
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
        $soapRecord->load(['patient', 'doctor.user', 'detail', 'attachments', 'revisions.user', 'pptExports']);

        return view('doctor.soap.show', compact('soapRecord'));
    }

    public function edit(SoapRecord $soapRecord, SystemSettingService $settings): View
    {
        $this->authorize('update', $soapRecord);
        $soapRecord->load(['patient', 'detail', 'attachments']);

        $doctor = auth()->user()->doctor;
        $patients = Patient::query()->orderBy('full_name')->get();
        $templates = PptTemplate::query()->orderByDesc('is_active')->orderByDesc('slide_count')->get();
        $selectedTemplateId = $soapRecord->preferred_ppt_template_id ?? ($templates->firstWhere('is_active', true)?->id ?? $templates->first()?->id);
        $selectedTemplate = $selectedTemplateId ? $templates->firstWhere('id', $selectedTemplateId) : null;
        $maxUploadMb = (int) $settings->get('soap_max_upload_mb', config('ai_soap.uploads.max_upload_mb', 10));

        return view('doctor.soap.edit', compact('soapRecord', 'doctor', 'patients', 'templates', 'selectedTemplateId', 'selectedTemplate', 'maxUploadMb'));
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

            $soapRecord->detail->update($this->prepareDetailPayload($request, $ocrService));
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
        foreach (['lab_blood_image', 'lab_urine_image', 'ekg_image', 'cxr_image'] as $slotField) {
            if ($request->hasFile($slotField)) {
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

    protected function prepareDetailPayload(StoreSoapRequest $request, OcrExtractionService $ocrService): array
    {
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

        return $payload;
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
