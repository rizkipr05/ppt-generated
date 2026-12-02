<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSystemSettingsRequest;
use App\Services\ActivityLogService;
use App\Services\SystemSettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class SystemSettingController extends Controller
{
    public function index(SystemSettingService $settings): View
    {
        $hospital = [
            'hospital_name' => $settings->get('hospital_name', config('ai_soap.hospital.name')),
            'hospital_report_title' => $settings->get('hospital_report_title', config('ai_soap.hospital.report_title')),
            'hospital_default_department' => $settings->get('hospital_default_department', config('ai_soap.hospital.department_default')),
            'hospital_address' => $settings->get('hospital_address', config('ai_soap.hospital.address')),
            'hospital_logo_path' => $settings->get('hospital_logo_path'),
        ];

        return view('admin.system-settings.index', compact('hospital'));
    }

    public function update(
        UpdateSystemSettingsRequest $request,
        SystemSettingService $settings,
        ActivityLogService $activityLog
    ): RedirectResponse {
        $v = $request->validated();

        $settings->set('hospital_name', $v['hospital_name'], ['group' => 'hospital', 'label' => 'Nama Rumah Sakit']);
        $settings->set('hospital_report_title', $v['hospital_report_title'], ['group' => 'hospital', 'label' => 'Judul Morning Report']);
        $settings->set('hospital_default_department', $v['hospital_default_department'], ['group' => 'hospital', 'label' => 'Departemen Default']);
        $settings->set('hospital_address', $v['hospital_address'] ?? '', ['group' => 'hospital', 'label' => 'Alamat Rumah Sakit']);

        if ($request->hasFile('hospital_logo')) {
            $oldPath = $settings->get('hospital_logo_path');
            if ($oldPath && Storage::disk('local')->exists($oldPath)) {
                Storage::disk('local')->delete($oldPath);
            }
            $storedLogo = $request->file('hospital_logo')->store('hospital_branding', 'local');
            $settings->set('hospital_logo_path', $storedLogo, ['group' => 'hospital', 'label' => 'Logo Rumah Sakit']);
        }

        $activityLog->log('settings.system_updated', 'Memperbarui profil rumah sakit dan pengaturan sistem.');

        return redirect()->route('admin.system-settings.index')->with('success', 'Pengaturan sistem berhasil disimpan.');
    }
}
