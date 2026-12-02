<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Models\PptExport;
use App\Models\SoapRecord;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $user = auth()->user();
        $doctor = $user->doctor;

        abort_unless($doctor !== null, 403, 'Profil dokter belum terhubung dengan akun ini.');

        $baseQuery = SoapRecord::query()->where('doctor_id', $doctor->id);

        $stats = [
            'total_soaps' => (clone $baseQuery)->count(),
            'total_ppts' => PptExport::query()
                ->whereHas('soapRecord', fn ($q) => $q->where('doctor_id', $doctor->id))
                ->where('status', 'completed')
                ->count(),
            'in_process' => (clone $baseQuery)->whereIn('status', [SoapRecord::STATUS_DRAFT, SoapRecord::STATUS_PROCESSING])->count(),
            'waiting_review' => (clone $baseQuery)->where('status', SoapRecord::STATUS_WAITING_REVIEW)->count(),
            'completed' => (clone $baseQuery)->whereIn('status', [SoapRecord::STATUS_APPROVED, SoapRecord::STATUS_PPT_GENERATED])->count(),
        ];

        $recentSoaps = (clone $baseQuery)
            ->with(['patient', 'latestPptExport'])
            ->latest()
            ->limit(8)
            ->get();

        return view('doctor.dashboard', compact('user', 'doctor', 'stats', 'recentSoaps'));
    }
}
