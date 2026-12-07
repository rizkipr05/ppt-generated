<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAiSettingsRequest;
use App\Models\AiProcessingLog;
use App\Services\ActivityLogService;
use App\Services\AiSoapService;
use App\Services\AntigravityCliService;
use App\Services\SystemSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AiSettingController extends Controller
{
    public function index(SystemSettingService $settings, AntigravityCliService $antigravity): View
    {
        $config = [
            'ai_provider' => $settings->get('ai_provider', config('ai_soap.ai.provider', 'antigravity')),
            'ai_model' => $settings->get('ai_model', config('ai_soap.ai.model', 'default')),
            'ai_endpoint' => $settings->get('ai_endpoint', config('ai_soap.ai.endpoint', '')),
            'ai_system_prompt' => $settings->get('ai_system_prompt', config('ai_soap.ai.system_prompt')),
            'ai_fallback_enabled' => (bool) $settings->get('ai_fallback_enabled', true),
            'ocr_provider' => $settings->get('ocr_provider', config('ai_soap.ocr.provider', 'antigravity')),
            'ocr_model' => $settings->get('ocr_model', config('ai_soap.ocr.model', 'default')),
            'ocr_endpoint' => $settings->get('ocr_endpoint', config('ai_soap.ocr.endpoint', '')),
            'soap_max_upload_mb' => (int) $settings->get('soap_max_upload_mb', 10),
        ];

        $aiKeyInfo = $settings->getMaskedSecret('ai_api_key', 'ai_soap.ai.api_key');
        $ocrKeyInfo = $settings->getMaskedSecret('ocr_api_key', 'ai_soap.ocr.api_key');
        $antigravityAvailable = $antigravity->isAvailable();

        $logs = AiProcessingLog::query()
            ->with(['user', 'soapRecord'])
            ->latest()
            ->paginate(10);

        return view('admin.ai-settings.index', compact('config', 'aiKeyInfo', 'ocrKeyInfo', 'antigravityAvailable', 'logs'));
    }

    public function update(
        UpdateAiSettingsRequest $request,
        SystemSettingService $settings,
        ActivityLogService $activityLog
    ): RedirectResponse {
        $v = $request->validated();

        $settings->set('ai_provider', $v['ai_provider'], ['group' => 'ai', 'label' => 'Provider AI']);
        $settings->set('ai_model', $v['ai_model'], ['group' => 'ai', 'label' => 'Model AI']);
        $settings->set('ai_endpoint', $v['ai_endpoint'] ?? '', ['group' => 'ai', 'label' => 'Endpoint AI']);
        $settings->set('ai_system_prompt', $v['ai_system_prompt'], ['group' => 'ai', 'label' => 'System Prompt AI']);
        $settings->set('ai_fallback_enabled', $request->boolean('ai_fallback_enabled'), ['group' => 'ai', 'type' => 'boolean', 'label' => 'Mode Fallback Lokal']);

        if ($request->boolean('clear_ai_api_key')) {
            $settings->set('ai_api_key', '', ['group' => 'ai', 'is_encrypted' => false, 'label' => 'AI API Key']);
            $settings->set('ocr_api_key', '', ['group' => 'ocr', 'is_encrypted' => false, 'label' => 'OCR API Key']);
        } elseif (filled($v['ai_api_key'] ?? null)) {
            $settings->set('ai_api_key', trim((string) $v['ai_api_key']), ['group' => 'ai', 'is_encrypted' => true, 'label' => 'AI API Key']);
            $settings->set('ocr_api_key', '', ['group' => 'ocr', 'is_encrypted' => false, 'label' => 'OCR API Key']);
        }

        $settings->set('ocr_provider', $v['ocr_provider'], ['group' => 'ocr', 'label' => 'Provider OCR']);
        $settings->set('ocr_model', $v['ocr_model'], ['group' => 'ocr', 'label' => 'Model OCR']);
        $settings->set('ocr_endpoint', $v['ocr_endpoint'] ?? '', ['group' => 'ocr', 'label' => 'Endpoint OCR']);

        if ($request->boolean('clear_ocr_api_key')) {
            $settings->set('ocr_api_key', '', ['group' => 'ocr', 'is_encrypted' => false, 'label' => 'OCR API Key']);
        } elseif (filled($v['ocr_api_key'] ?? null)) {
            $settings->set('ocr_api_key', trim((string) $v['ocr_api_key']), ['group' => 'ocr', 'is_encrypted' => true, 'label' => 'OCR API Key']);
        }

        $settings->set('soap_max_upload_mb', (int) $v['soap_max_upload_mb'], ['group' => 'uploads', 'type' => 'integer', 'label' => 'Batas Upload (MB)']);

        $activityLog->log('settings.ai_updated', 'Memperbarui konfigurasi AI & OCR rumah sakit.');

        return redirect()->route('admin.ai-settings.index')->with('success', 'Pengaturan AI & OCR berhasil disimpan.');
    }

    public function testConnection(AiSoapService $aiService): JsonResponse
    {
        $overrides = array_filter([
            'provider' => request()->input('ai_provider'),
            'model' => request()->input('ai_model'),
            'endpoint' => request()->input('ai_endpoint'),
            'api_key' => request()->input('ai_api_key'),
        ], static fn ($value): bool => $value !== null && $value !== '');

        return response()->json($aiService->testConnection($overrides));
    }
}
