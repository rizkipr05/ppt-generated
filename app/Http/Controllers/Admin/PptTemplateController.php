<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StorePptTemplateRequest;
use App\Http\Requests\Admin\UpdatePptTemplateRequest;
use App\Models\PptTemplate;
use App\Services\ActivityLogService;
use App\Services\DefaultPptTemplateBuilder;
use App\Services\PptGeneratorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class PptTemplateController extends Controller
{
    public function index(): View
    {
        $templates = PptTemplate::query()
            ->with('uploader')
            ->withCount('exports')
            ->orderByDesc('is_active')
            ->latest()
            ->get();

        $supportedPlaceholders = DefaultPptTemplateBuilder::PLACEHOLDERS;

        return view('admin.ppt-templates.index', compact('templates', 'supportedPlaceholders'));
    }

    public function store(
        StorePptTemplateRequest $request,
        PptGeneratorService $pptService,
        ActivityLogService $activityLog
    ): RedirectResponse {
        $file = $request->file('template_file');
        $safeFileName = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) . '-' . now()->format('YmdHis') . '.pptx';
        $storedPath = $file->storeAs('ppt_templates', $safeFileName, 'local');

        try {
            $meta = $pptService->inspectTemplate(Storage::disk('local')->path($storedPath));
        } catch (Throwable $e) {
            Storage::disk('local')->delete($storedPath);

            return back()->withInput()->withErrors(['template_file' => 'Template PPTX tidak valid: ' . $e->getMessage()]);
        }

        $activateNow = $request->boolean('activate_now');

        $template = DB::transaction(function () use ($request, $file, $storedPath, $meta, $activateNow): PptTemplate {
            if ($activateNow) {
                PptTemplate::query()->update(['is_active' => false]);
            }

            return PptTemplate::query()->create([
                'name' => $request->input('name'),
                'hospital_name' => $request->input('hospital_name'),
                'description' => $request->input('description'),
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $storedPath,
                'file_size' => $meta['file_size'],
                'slide_count' => $meta['slide_count'],
                'detected_placeholders' => $meta['detected_placeholders'],
                'is_active' => $activateNow,
                'is_default' => false,
                'uploaded_by' => auth()->id(),
            ]);
        });

        $activityLog->log('ppt_template.uploaded', "Mengunggah template PPTX baru: {$template->name}.", $template);

        return redirect()->route('admin.ppt-templates.index')->with('success', 'Template PowerPoint berhasil diunggah dan dianalisis.');
    }

    public function edit(PptTemplate $pptTemplate): View
    {
        return view('admin.ppt-templates.edit', compact('pptTemplate'));
    }

    public function update(
        UpdatePptTemplateRequest $request,
        PptTemplate $pptTemplate,
        PptGeneratorService $pptService,
        ActivityLogService $activityLog
    ): RedirectResponse {
        $data = [
            'name' => $request->input('name'),
            'hospital_name' => $request->input('hospital_name'),
            'description' => $request->input('description'),
        ];

        if ($request->hasFile('template_file')) {
            $file = $request->file('template_file');
            $safeFileName = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) . '-' . now()->format('YmdHis') . '.pptx';
            $storedPath = $file->storeAs('ppt_templates', $safeFileName, 'local');

            try {
                $meta = $pptService->inspectTemplate(Storage::disk('local')->path($storedPath));
            } catch (Throwable $e) {
                Storage::disk('local')->delete($storedPath);

                return back()->withInput()->withErrors(['template_file' => 'Template PPTX tidak valid: ' . $e->getMessage()]);
            }

            if ($pptTemplate->file_path && Storage::disk('local')->exists($pptTemplate->file_path)) {
                Storage::disk('local')->delete($pptTemplate->file_path);
            }

            $data['file_name'] = $file->getClientOriginalName();
            $data['file_path'] = $storedPath;
            $data['file_size'] = $meta['file_size'];
            $data['slide_count'] = $meta['slide_count'];
            $data['detected_placeholders'] = $meta['detected_placeholders'];
        }

        $pptTemplate->update($data);
        $activityLog->log('ppt_template.updated', "Memperbarui template PPTX {$pptTemplate->name}.", $pptTemplate);

        return redirect()->route('admin.ppt-templates.index')->with('success', 'Informasi template PowerPoint berhasil diperbarui.');
    }

    public function activate(PptTemplate $pptTemplate, ActivityLogService $activityLog): RedirectResponse
    {
        DB::transaction(function () use ($pptTemplate): void {
            PptTemplate::query()->update(['is_active' => false]);
            $pptTemplate->update(['is_active' => true]);
        });

        $activityLog->log('ppt_template.activated', "Mengaktifkan template PPTX: {$pptTemplate->name}.", $pptTemplate);

        return back()->with('success', "Template \"{$pptTemplate->name}\" kini aktif digunakan untuk ekspor Morning Report.");
    }

    public function destroy(PptTemplate $pptTemplate, ActivityLogService $activityLog): RedirectResponse
    {
        if ($pptTemplate->is_active) {
            return back()->with('error', 'Template yang sedang aktif tidak dapat dihapus. Aktifkan template lain terlebih dahulu.');
        }

        if ($pptTemplate->exports()->exists()) {
            return back()->with('error', 'Template ini sudah pernah digunakan dalam riwayat ekspor PPTX.');
        }

        $name = $pptTemplate->name;
        if ($pptTemplate->file_path && Storage::disk('local')->exists($pptTemplate->file_path)) {
            Storage::disk('local')->delete($pptTemplate->file_path);
        }
        $pptTemplate->delete();

        $activityLog->log('ppt_template.deleted', "Menghapus template PPTX {$name}.");

        return back()->with('success', "Template \"{$name}\" berhasil dihapus.");
    }
}
