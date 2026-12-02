<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AiProcessingLog;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PptExport;
use App\Models\SoapRecord;
use App\Models\User;
use App\Services\SystemSettingService;
use Carbon\CarbonPeriod;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(SystemSettingService $settings): View
    {
        $stats = [
            'total_users' => User::query()->count(),
            'active_doctors' => Doctor::query()->where('is_active', true)->count(),
            'total_patients' => Patient::query()->count(),
            'total_soaps' => SoapRecord::query()->count(),
            'total_ppt_exports' => PptExport::query()->where('status', 'completed')->count(),
            'waiting_review_soaps' => SoapRecord::query()->where('status', SoapRecord::STATUS_WAITING_REVIEW)->count(),
        ];

        // Grafik aktivitas pembuatan SOAP 14 hari terakhir
        $startDay = now()->subDays(13)->startOfDay();
        $soapCountsByDay = SoapRecord::query()
            ->where('created_at', '>=', $startDay)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $dailyLabels = [];
        $dailyTotals = [];
        foreach (CarbonPeriod::create($startDay, now()->startOfDay()) as $date) {
            $key = $date->format('Y-m-d');
            $dailyLabels[] = $date->translatedFormat('d M');
            $dailyTotals[] = (int) ($soapCountsByDay[$key] ?? 0);
        }

        // Grafik penggunaan sistem (SOAP dibuat vs PPT diekspor 6 bulan terakhir)
        $monthlyLabels = [];
        $monthlySoaps = [];
        $monthlyPpts = [];
        for ($i = 5; $i >= 0; $i--) {
            $monthStart = now()->subMonths($i)->startOfMonth();
            $monthEnd = now()->subMonths($i)->endOfMonth();
            $monthlyLabels[] = $monthStart->translatedFormat('M Y');
            $monthlySoaps[] = SoapRecord::query()->whereBetween('created_at', [$monthStart, $monthEnd])->count();
            $monthlyPpts[] = PptExport::query()->whereBetween('created_at', [$monthStart, $monthEnd])->count();
        }

        $recentActivities = ActivityLog::query()
            ->with('user')
            ->latest()
            ->limit(10)
            ->get();

        $aiKeyStatus = $settings->getMaskedSecret('ai_api_key', 'ai_soap.ai.api_key');
        $ocrKeyStatus = $settings->getMaskedSecret('ocr_api_key', 'ai_soap.ocr.api_key');
        $agyAvailable = app(\App\Services\AntigravityCliService::class)->isAvailable();
        $aiProvider = (string) $settings->get('ai_provider', 'antigravity');
        $ocrProvider = (string) $settings->get('ocr_provider', 'antigravity');

        $integrationStatus = [
            'ai_provider' => $aiProvider,
            'ai_model' => $settings->get('ai_model', 'default'),
            'ai_has_key' => $aiProvider === 'antigravity' ? $agyAvailable : $aiKeyStatus['has_value'],
            'ocr_provider' => $ocrProvider,
            'ocr_has_key' => $ocrProvider === 'antigravity' ? $agyAvailable : ($ocrKeyStatus['has_value'] || $aiKeyStatus['has_value']),
            'fallback_enabled' => (bool) $settings->get('ai_fallback_enabled', true),
            'last_ai_log' => AiProcessingLog::query()->latest()->first(),
        ];

        return view('admin.dashboard', compact(
            'stats',
            'dailyLabels',
            'dailyTotals',
            'monthlyLabels',
            'monthlySoaps',
            'monthlyPpts',
            'recentActivities',
            'integrationStatus'
        ));
    }
}
