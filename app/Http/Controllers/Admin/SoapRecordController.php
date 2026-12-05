<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\SoapRecord;
use App\Services\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SoapRecordController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->input('search', ''));
        $status = (string) $request->input('status', '');
        $doctorId = (string) $request->input('doctor_id', '');
        $dateFrom = (string) $request->input('date_from', '');
        $dateTo = (string) $request->input('date_to', '');

        $soapRecords = SoapRecord::query()
            ->with(['patient', 'doctor.user', 'latestPptExport'])
            ->when($search !== '', fn ($q) => $q->where(function ($sub) use ($search) {
                $sub->where('soap_code', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhereHas('patient', fn ($p) => $p->where('full_name', 'like', "%{$search}%")->orWhere('medical_record_number', 'like', "%{$search}%"))
                    ->orWhereHas('doctor.user', fn ($u) => $u->where('name', 'like', "%{$search}%"));
            }))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($doctorId !== '', fn ($q) => $q->where('doctor_id', $doctorId))
            ->when($dateFrom !== '', fn ($q) => $q->whereDate('exam_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->whereDate('exam_date', '<=', $dateTo))
            ->latest()
            ->paginate(12)
            ->withQueryString();

        $doctors = Doctor::query()->with('user')->orderBy('id')->get();
        $statuses = SoapRecord::statusOptions();

        return view('admin.soap-records.index', compact(
            'soapRecords',
            'doctors',
            'statuses',
            'search',
            'status',
            'doctorId',
            'dateFrom',
            'dateTo'
        ));
    }

    public function show(SoapRecord $soapRecord): View
    {
        $soapRecord->load(['patient', 'doctor.user', 'detail', 'attachments', 'revisions.user', 'pptExports.template', 'aiLogs']);

        return view('admin.soap-records.show', compact('soapRecord'));
    }

    public function destroy(SoapRecord $soapRecord, ActivityLogService $activityLog): RedirectResponse
    {
        $this->authorize('delete', $soapRecord);

        $code = $soapRecord->soap_code;
        $soapRecord->delete();

        $activityLog->log('soap.deleted', "Admin menghapus catatan SOAP {$code}.");

        return redirect()->route('admin.soap-records.index')->with('success', "Catatan SOAP {$code} berhasil dihapus.");
    }
}
