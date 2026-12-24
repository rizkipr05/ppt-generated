<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Doctor\UpdateSoapReviewRequest;
use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\SoapRevision;
use App\Services\ActivityLogService;
use App\Services\AiSoapService;
use App\Services\DefaultPptTemplateBuilder;
use App\Services\OcrExtractionService;
use App\Services\PptGeneratorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

class SoapReviewController extends Controller
{
    public function show(SoapRecord $soapRecord, DefaultPptTemplateBuilder $templateBuilder): View
    {
        $this->authorize('review', $soapRecord);
        $soapRecord->load(['patient', 'doctor.user', 'detail', 'attachments', 'revisions.user', 'pptExports.template']);

        $templateBuilder->syncOfficialTemplates(auth()->id());

        $templates = PptTemplate::query()
            ->orderByDesc('is_active')
            ->latest()
            ->get();

        return view('doctor.soap.review', compact('soapRecord', 'templates'));
    }

    public function processAi(
        Request $request,
        SoapRecord $soapRecord,
        AiSoapService $aiService,
        OcrExtractionService $ocrService
    ): RedirectResponse {
        $this->authorize('review', $soapRecord);

        $isRegenerate = filled($soapRecord->ai_generated_narrative);
        $forceFallback = $request->boolean('force_fallback');

        try {
            if ($ocrService->extractPendingExamImagesForRecord($soapRecord, auth()->user())) {
                $soapRecord->refresh();
            }

            $aiService->processSoapRecord($soapRecord, auth()->user(), $isRegenerate, $forceFallback);

            return redirect()
                ->route('doctor.soap.review', $soapRecord)
                ->with('success', $forceFallback
                    ? 'Narasi Morning Report berhasil disusun cepat dengan mode lokal.'
                    : ($isRegenerate ? 'Narasi Morning Report berhasil disusun ulang oleh AI.' : 'SOAP berhasil diproses oleh AI.'));
        } catch (Throwable $e) {
            return redirect()
                ->route('doctor.soap.review', $soapRecord)
                ->with('error', 'Pemrosesan AI gagal: '.$e->getMessage());
        }
    }

    public function saveDraft(
        UpdateSoapReviewRequest $request,
        SoapRecord $soapRecord,
        PptGeneratorService $pptService,
        ActivityLogService $activityLog
    ): RedirectResponse {
        $this->authorize('review', $soapRecord);

        $v = $request->validated();

        DB::transaction(function () use ($request, $soapRecord, $pptService, $v): void {
            $soapRecord->detail->update([
                'ai_subjective' => $v['ai_subjective'] ?? $soapRecord->detail->ai_subjective,
                'ai_objective' => $v['ai_objective'] ?? $soapRecord->detail->ai_objective,
                'ai_assessment' => $v['ai_assessment'] ?? $soapRecord->detail->ai_assessment,
                'ai_planning' => $v['ai_planning'] ?? $soapRecord->detail->ai_planning,
            ]);

            $soapUpdate = [
                'ai_generated_narrative' => $v['ai_generated_narrative'],
                'status' => $soapRecord->status === SoapRecord::STATUS_APPROVED
                    ? SoapRecord::STATUS_APPROVED
                    : SoapRecord::STATUS_WAITING_REVIEW,
            ];
            if ($request->exists('ppt_file_name')) {
                $soapUpdate['preferred_ppt_filename'] = $pptService->normalizeCustomFileBaseName($v['ppt_file_name'] ?? null);
            }

            $soapRecord->update($soapUpdate);

            $nextVersion = ((int) $soapRecord->revisions()->max('version_number')) + 1;
            SoapRevision::query()->create([
                'soap_record_id' => $soapRecord->id,
                'user_id' => auth()->id(),
                'version_number' => $nextVersion,
                'action' => 'review_draft_saved',
                'original_snapshot' => $soapRecord->detail->originalSnapshot(),
                'ai_snapshot' => [
                    'subjective' => $soapRecord->detail->ai_subjective,
                    'objective' => $soapRecord->detail->ai_objective,
                    'assessment' => $soapRecord->detail->ai_assessment,
                    'planning' => $soapRecord->detail->ai_planning,
                    'morning_report_narrative' => $v['ai_generated_narrative'],
                ],
                'notes' => ($v['notes'] ?? null) ?: 'Dokter menyunting hasil narasi AI dan menyimpan sebagai draft review.',
            ]);
        });

        $activityLog->log('soap.review_saved', "Menyimpan suntingan review AI untuk SOAP {$soapRecord->soap_code}.", $soapRecord);

        return back()->with('success', 'Perubahan review AI berhasil disimpan sebagai draft.');
    }

    public function approve(
        UpdateSoapReviewRequest $request,
        SoapRecord $soapRecord,
        PptGeneratorService $pptService,
        ActivityLogService $activityLog,
        OcrExtractionService $ocrService
    ): RedirectResponse {
        $this->authorize('approve', $soapRecord);

        $v = $request->validated();

        DB::transaction(function () use ($request, $soapRecord, $pptService, $v): void {
            $soapRecord->detail->update([
                'ai_subjective' => $v['ai_subjective'] ?? $soapRecord->detail->ai_subjective,
                'ai_objective' => $v['ai_objective'] ?? $soapRecord->detail->ai_objective,
                'ai_assessment' => $v['ai_assessment'] ?? $soapRecord->detail->ai_assessment,
                'ai_planning' => $v['ai_planning'] ?? $soapRecord->detail->ai_planning,
            ]);

            $updatePayload = [
                'ai_generated_narrative' => $v['ai_generated_narrative'],
                'approved_narrative' => $v['ai_generated_narrative'],
                'approved_at' => now(),
                'approved_by' => auth()->id(),
                'status' => SoapRecord::STATUS_APPROVED,
            ];
            if ($request->filled('ppt_template_id')) {
                $updatePayload['preferred_ppt_template_id'] = (int) $request->input('ppt_template_id');
            }
            if ($request->exists('ppt_file_name')) {
                $updatePayload['preferred_ppt_filename'] = $pptService->normalizeCustomFileBaseName($v['ppt_file_name'] ?? null);
            }

            $soapRecord->update($updatePayload);

            $nextVersion = ((int) $soapRecord->revisions()->max('version_number')) + 1;
            SoapRevision::query()->create([
                'soap_record_id' => $soapRecord->id,
                'user_id' => auth()->id(),
                'version_number' => $nextVersion,
                'action' => 'approved',
                'original_snapshot' => $soapRecord->detail->originalSnapshot(),
                'ai_snapshot' => [
                    'subjective' => $soapRecord->detail->ai_subjective,
                    'objective' => $soapRecord->detail->ai_objective,
                    'assessment' => $soapRecord->detail->ai_assessment,
                    'planning' => $soapRecord->detail->ai_planning,
                    'morning_report_narrative' => $v['ai_generated_narrative'],
                ],
                'notes' => ($v['notes'] ?? null) ?: 'Narasi Morning Report disetujui oleh dokter penanggung jawab.',
            ]);
        });

        $activityLog->log('soap.approved', "Menyetujui narasi Morning Report untuk SOAP {$soapRecord->soap_code}.", $soapRecord);

        if ($request->boolean('and_generate_ppt')) {
            $template = null;
            if ($request->filled('ppt_template_id')) {
                $template = PptTemplate::query()->find($request->input('ppt_template_id'));
            } elseif ($soapRecord->preferred_ppt_template_id) {
                $template = PptTemplate::query()->find($soapRecord->preferred_ppt_template_id);
            }

            try {
                $ocrService->extractPendingExamImagesForRecord($soapRecord, auth()->user());
                $export = $pptService->generateForSoapRecord($soapRecord->fresh(['patient', 'doctor.user', 'detail', 'attachments']), auth()->user(), $template);

                return redirect()
                    ->route('doctor.soap.review', $soapRecord)
                    ->with('success', "Disetujui & Presentasi {$export->file_name} ({$export->slide_count} slide) siap diunduh!");
            } catch (Throwable $e) {
                return redirect()
                    ->route('doctor.soap.review', $soapRecord)
                    ->with('error', 'Narasi berhasil disetujui, namun gagal membuat PPTX: '.$e->getMessage());
            }
        }

        return redirect()
            ->route('doctor.soap.review', $soapRecord)
            ->with('success', 'Hasil AI telah disetujui! Anda kini dapat menghasilkan presentasi PowerPoint (.pptx).');
    }

    public function cancel(SoapRecord $soapRecord, ActivityLogService $activityLog): RedirectResponse
    {
        $this->authorize('cancel', $soapRecord);

        $soapRecord->update([
            'status' => SoapRecord::STATUS_DRAFT,
            'failure_reason' => null,
        ]);

        $nextVersion = ((int) $soapRecord->revisions()->max('version_number')) + 1;
        SoapRevision::query()->create([
            'soap_record_id' => $soapRecord->id,
            'user_id' => auth()->id(),
            'version_number' => $nextVersion,
            'action' => 'cancelled_to_draft',
            'original_snapshot' => $soapRecord->detail?->originalSnapshot(),
            'notes' => 'Proses review AI dibatalkan dan dikembalikan ke status Draft.',
        ]);

        $activityLog->log('soap.cancelled', "Membatalkan proses review AI untuk SOAP {$soapRecord->soap_code}.", $soapRecord);

        return redirect()
            ->route('doctor.soap.edit', $soapRecord)
            ->with('success', 'Proses AI dibatalkan. SOAP dikembalikan ke status Draft.');
    }

    public function generatePpt(
        Request $request,
        SoapRecord $soapRecord,
        PptGeneratorService $pptService,
        OcrExtractionService $ocrService
    ): RedirectResponse {
        $this->authorize('exportPpt', $soapRecord);

        if (! in_array($soapRecord->status, [SoapRecord::STATUS_APPROVED, SoapRecord::STATUS_PPT_GENERATED], true)) {
            return back()->with('error', 'Harap setujui (Approve) hasil review AI terlebih dahulu sebelum mengekspor PowerPoint.');
        }

        $validated = $request->validate([
            'ppt_template_id' => ['nullable', 'exists:ppt_templates,id'],
            'ppt_file_name' => ['nullable', 'string', 'max:150'],
        ]);

        $template = null;
        if (! empty($validated['ppt_template_id'])) {
            $template = PptTemplate::query()->find($validated['ppt_template_id']);
            if ($template) {
                $soapRecord->update(['preferred_ppt_template_id' => $template->id]);
            }
        } elseif ($soapRecord->preferred_ppt_template_id) {
            $template = PptTemplate::query()->find($soapRecord->preferred_ppt_template_id);
        }

        if ($request->exists('ppt_file_name')) {
            $soapRecord->update([
                'preferred_ppt_filename' => $pptService->normalizeCustomFileBaseName($validated['ppt_file_name'] ?? null),
            ]);
            $soapRecord->refresh();
        }

        try {
            if ($ocrService->extractPendingExamImagesForRecord($soapRecord, auth()->user())) {
                $soapRecord->refresh();
            }

            $export = $pptService->generateForSoapRecord($soapRecord, auth()->user(), $template);

            return redirect()
                ->route('doctor.soap.review', $soapRecord)
                ->with('success', "Presentasi {$export->file_name} ({$export->slide_count} slide) berhasil dibuat dan siap diunduh.");
        } catch (Throwable $e) {
            return back()->with('error', 'Gagal membuat file PowerPoint: '.$e->getMessage());
        }
    }
}
