<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StorePatientRequest;
use App\Http\Requests\Admin\UpdatePatientRequest;
use App\Models\Patient;
use App\Services\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PatientController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->input('search', ''));
        $gender = (string) $request->input('gender', '');

        $patients = Patient::query()
            ->withCount('soapRecords')
            ->when($search !== '', fn ($q) => $q->where(function ($sub) use ($search) {
                $sub->where('full_name', 'like', "%{$search}%")
                    ->orWhere('medical_record_number', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            }))
            ->when($gender !== '', fn ($q) => $q->where('gender', $gender))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('admin.patients.index', compact('patients', 'search', 'gender'));
    }

    public function create(): View
    {
        return view('admin.patients.create');
    }

    public function store(StorePatientRequest $request, ActivityLogService $activityLog): RedirectResponse
    {
        $v = $request->validated();
        $v['created_by'] = auth()->id();

        $patient = Patient::query()->create($v);
        $activityLog->log('patient.created', "Menambahkan pasien {$patient->full_name} ({$patient->medical_record_number}).", $patient);

        return redirect()->route('admin.patients.index')->with('success', 'Data pasien berhasil ditambahkan.');
    }

    public function show(Patient $patient): View
    {
        $patient->load([
            'soapRecords' => fn ($q) => $q->with(['doctor.user', 'latestPptExport'])->latest('exam_date'),
        ]);

        return view('admin.patients.show', compact('patient'));
    }

    public function edit(Patient $patient): View
    {
        return view('admin.patients.edit', compact('patient'));
    }

    public function update(UpdatePatientRequest $request, Patient $patient, ActivityLogService $activityLog): RedirectResponse
    {
        $patient->update($request->validated());
        $activityLog->log('patient.updated', "Memperbarui data pasien {$patient->full_name} ({$patient->medical_record_number}).", $patient);

        return redirect()->route('admin.patients.index')->with('success', 'Data pasien berhasil diperbarui.');
    }

    public function destroy(Patient $patient, ActivityLogService $activityLog): RedirectResponse
    {
        $name = $patient->full_name;
        $soapCount = $patient->soapRecords()->count();

        DB::transaction(function () use ($patient): void {
            $patient->soapRecords()->delete();
            $patient->delete();
        });

        $activityLog->log(
            'patient.deleted',
            $soapCount > 0
                ? "Menghapus data pasien {$name} beserta {$soapCount} catatan SOAP terkait."
                : "Menghapus data pasien {$name}.",
            $patient
        );

        return redirect()
            ->route('admin.patients.index')
            ->with('success', $soapCount > 0
                ? "Data pasien {$name} beserta {$soapCount} catatan SOAP berhasil dihapus."
                : 'Data pasien berhasil dihapus.');
    }
}
