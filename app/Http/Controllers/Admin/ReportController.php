<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiProcessingLog;
use App\Models\Doctor;
use App\Models\PptExport;
use App\Models\SoapRecord;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $dateFrom = (string) $request->input('date_from', now()->subDays(30)->format('Y-m-d'));
        $dateTo = (string) $request->input('date_to', now()->format('Y-m-d'));

        $baseQuery = SoapRecord::query()
            ->whereDate('exam_date', '>=', $dateFrom)
            ->whereDate('exam_date', '<=', $dateTo);

        $summary = [
            'total_soap' => (clone $baseQuery)->count(),
            'approved_or_ppt' => (clone $baseQuery)->whereIn('status', [SoapRecord::STATUS_APPROVED, SoapRecord::STATUS_PPT_GENERATED])->count(),
            'waiting_review' => (clone $baseQuery)->where('status', SoapRecord::STATUS_WAITING_REVIEW)->count(),
            'failed' => (clone $baseQuery)->where('status', SoapRecord::STATUS_FAILED)->count(),
            'total_ppt' => PptExport::query()->whereDate('created_at', '>=', $dateFrom)->whereDate('created_at', '<=', $dateTo)->count(),
            'ai_success' => AiProcessingLog::query()->whereDate('created_at', '>=', $dateFrom)->whereDate('created_at', '<=', $dateTo)->where('status', 'success')->count(),
            'ai_fallback' => AiProcessingLog::query()->whereDate('created_at', '>=', $dateFrom)->whereDate('created_at', '<=', $dateTo)->where('status', 'fallback')->count(),
            'ai_failed' => AiProcessingLog::query()->whereDate('created_at', '>=', $dateFrom)->whereDate('created_at', '<=', $dateTo)->where('status', 'failed')->count(),
        ];

        $byStatus = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        $byDepartment = (clone $baseQuery)
            ->selectRaw('department, COUNT(*) as total')
            ->groupBy('department')
            ->orderByDesc('total')
            ->get();

        $doctorStats = Doctor::query()
            ->with('user')
            ->withCount(['soapRecords as period_soap_count' => fn ($q) => $q->whereDate('exam_date', '>=', $dateFrom)->whereDate('exam_date', '<=', $dateTo)])
            ->orderByDesc('period_soap_count')
            ->get();

        return view('admin.reports.index', compact(
            'dateFrom',
            'dateTo',
            'summary',
            'byStatus',
            'byDepartment',
            'doctorStats'
        ));
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $dateFrom = (string) $request->input('date_from', now()->subDays(30)->format('Y-m-d'));
        $dateTo = (string) $request->input('date_to', now()->format('Y-m-d'));

        $records = SoapRecord::query()
            ->with(['patient', 'doctor.user', 'latestPptExport'])
            ->whereDate('exam_date', '>=', $dateFrom)
            ->whereDate('exam_date', '<=', $dateTo)
            ->orderBy('exam_date')
            ->get();

        $filename = "laporan-soap-{$dateFrom}-sd-{$dateTo}.csv";

        return response()->streamDownload(function () use ($records): void {
            $handle = fopen('php://output', 'wb');
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($handle, [
                'Kode SOAP',
                'Tanggal Periksa',
                'No. Rekam Medis',
                'Nama Pasien',
                'Departemen',
                'Dokter',
                'Metode Input',
                'Status',
                'File PPTX Terakhir',
            ]);

            foreach ($records as $row) {
                fputcsv($handle, [
                    $row->soap_code,
                    $row->exam_date?->format('Y-m-d'),
                    $row->patient?->medical_record_number,
                    $row->patient?->full_name,
                    $row->department,
                    $row->doctor?->full_name_with_title,
                    strtoupper($row->input_method),
                    $row->status_label,
                    $row->latestPptExport?->file_name ?? '-',
                ]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
