<?php

namespace App\Http\Controllers;

use App\Models\PptExport;
use App\Models\PptTemplate;
use App\Models\SoapAttachment;
use App\Models\SoapRecord;
use App\Models\SoapRevision;
use App\Services\ActivityLogService;
use App\Services\DefaultPptTemplateBuilder;
use App\Services\PptGeneratorService;
use App\Services\SystemSettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileController extends Controller
{
    public function previewAttachment(SoapAttachment $attachment): BinaryFileResponse
    {
        $this->authorize('view', $attachment);

        abort_unless(Storage::disk('local')->exists($attachment->stored_path), 404, 'File lampiran tidak ditemukan.');

        return response()->file(Storage::disk('local')->path($attachment->stored_path), [
            'Content-Type' => $attachment->mime_type,
        ]);
    }

    public function downloadAttachment(SoapAttachment $attachment): StreamedResponse
    {
        $this->authorize('view', $attachment);

        abort_unless(Storage::disk('local')->exists($attachment->stored_path), 404, 'File lampiran tidak ditemukan.');

        return Storage::disk('local')->download($attachment->stored_path, $attachment->original_name);
    }

    public function previewPptExport(PptExport $pptExport, PptGeneratorService $pptService): View
    {
        $this->authorize('download', $pptExport);

        abort_unless(Storage::disk('local')->exists($pptExport->file_path), 404, 'File presentasi PPTX tidak ditemukan.');

        $pptExport->load(['soapRecord.patient', 'template']);
        $preview = $pptService->extractPreviewSlides(Storage::disk('local')->path($pptExport->file_path));

        return view('ppt.preview', compact('pptExport', 'preview'));
    }

    public function downloadPptExport(PptExport $pptExport, ActivityLogService $activityLog): StreamedResponse
    {
        $this->authorize('download', $pptExport);

        abort_unless(Storage::disk('local')->exists($pptExport->file_path), 404, 'File presentasi PPTX tidak ditemukan.');

        $pptExport->increment('download_count');
        $pptExport->update(['last_downloaded_at' => now()]);

        $activityLog->log(
            'ppt.downloaded',
            "Mengunduh presentasi {$pptExport->file_name}.",
            $pptExport
        );

        return Storage::disk('local')->download($pptExport->file_path, $pptExport->file_name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ]);
    }

    public function destroyPptExport(PptExport $pptExport, ActivityLogService $activityLog): RedirectResponse
    {
        $this->authorize('delete', $pptExport);

        $pptExport->loadMissing('soapRecord.detail');

        $exportId = $pptExport->id;
        $fileName = $pptExport->file_name;
        $filePath = $pptExport->file_path;
        $soapRecord = $pptExport->soapRecord;

        DB::transaction(function () use ($pptExport, $soapRecord, $fileName): void {
            $pptExport->delete();

            if ($soapRecord !== null) {
                if (! $soapRecord->pptExports()->exists() && $soapRecord->status === SoapRecord::STATUS_PPT_GENERATED) {
                    $soapRecord->update([
                        'status' => ($soapRecord->approved_at || $soapRecord->approved_narrative)
                            ? SoapRecord::STATUS_APPROVED
                            : SoapRecord::STATUS_WAITING_REVIEW,
                    ]);
                }

                $nextVersion = ((int) $soapRecord->revisions()->max('version_number')) + 1;
                SoapRevision::query()->create([
                    'soap_record_id' => $soapRecord->id,
                    'user_id' => auth()->id(),
                    'version_number' => $nextVersion,
                    'action' => 'ppt_deleted',
                    'original_snapshot' => $soapRecord->detail?->originalSnapshot(),
                    'ai_snapshot' => $soapRecord->ai_structured_json,
                    'notes' => "File PPTX {$fileName} dihapus.",
                ]);
            }
        });

        if (filled($filePath) && ! PptExport::query()->where('file_path', $filePath)->exists() && Storage::disk('local')->exists($filePath)) {
            Storage::disk('local')->delete($filePath);
        }

        $activityLog->log(
            'ppt.deleted',
            "Menghapus file presentasi {$fileName}".($soapRecord ? " dari SOAP {$soapRecord->soap_code}." : '.'),
            $soapRecord,
            ['file_name' => $fileName]
        );

        if (str_contains((string) url()->previous(), "/files/ppt-exports/{$exportId}/preview") && $soapRecord !== null) {
            return redirect()
                ->route(auth()->user()->isAdmin() ? 'admin.soap-records.show' : 'doctor.soap.review', $soapRecord)
                ->with('success', "File presentasi {$fileName} berhasil dihapus.");
        }

        return back()->with('success', "File presentasi {$fileName} berhasil dihapus.");
    }

    public function previewPptTemplate(Request $request, PptTemplate $pptTemplate, PptGeneratorService $pptService): View
    {
        abort_unless(auth()->check(), 403);
        abort_unless(Storage::disk('local')->exists($pptTemplate->file_path), 404, 'File template PPTX tidak ditemukan.');

        $rawMode = $request->boolean('raw');
        $preview = $pptService->previewTemplateWithSampleData($pptTemplate, $rawMode);

        return view('ppt.preview', [
            'pptExport' => null,
            'pptTemplate' => $pptTemplate,
            'preview' => $preview,
            'rawMode' => $rawMode,
        ]);
    }

    public function downloadPptTemplate(PptTemplate $pptTemplate): StreamedResponse
    {
        abort_unless(auth()->check(), 403);
        abort_unless(Storage::disk('local')->exists($pptTemplate->file_path), 404, 'File template PPTX tidak ditemukan.');

        return Storage::disk('local')->download($pptTemplate->file_path, $pptTemplate->file_name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ]);
    }

    public function downloadSampleTemplate(
        Request $request,
        DefaultPptTemplateBuilder $builder,
        SystemSettingService $settings
    ): BinaryFileResponse {
        abort_unless(auth()->check(), 403);

        $variant = match ($request->input('variant')) {
            DefaultPptTemplateBuilder::VARIANT_STANDARD_12 => DefaultPptTemplateBuilder::VARIANT_STANDARD_12,
            DefaultPptTemplateBuilder::VARIANT_PEDIATRIC_24 => DefaultPptTemplateBuilder::VARIANT_PEDIATRIC_24,
            default => DefaultPptTemplateBuilder::VARIANT_COMPLETE_15,
        };

        $hospitalName = (string) $settings->get('hospital_name', config('ai_soap.hospital.name'));
        $tempPath = storage_path('app/private/temp_sample_template_'.$variant.'_'.auth()->id().'.pptx');
        $builder->build($tempPath, $hospitalName, null, $variant);

        $downloadName = match ($variant) {
            DefaultPptTemplateBuilder::VARIANT_STANDARD_12 => 'template-morning-report-2-standar-12-slide.pptx',
            DefaultPptTemplateBuilder::VARIANT_PEDIATRIC_24 => 'morning-report-pediatri-24-slide.pptx',
            default => 'contoh-lengkap-morning-report-15-slide.pptx',
        };

        return response()->download($tempPath, $downloadName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ])->deleteFileAfterSend(true);
    }

    public function hospitalLogo(SystemSettingService $settings): BinaryFileResponse
    {
        abort_unless(auth()->check(), 403);
        $path = $settings->get('hospital_logo_path');

        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path));
    }
}
