<?php

namespace Database\Seeders;

use App\Services\SystemSettingService;
use Illuminate\Database\Seeder;

class SystemSettingSeeder extends Seeder
{
    public function run(): void
    {
        $service = app(SystemSettingService::class);

        $defaults = [
            ['group' => 'hospital', 'key' => 'hospital_name', 'value' => config('ai_soap.hospital.name'), 'type' => 'string', 'label' => 'Nama Rumah Sakit'],
            ['group' => 'hospital', 'key' => 'hospital_report_title', 'value' => config('ai_soap.hospital.report_title'), 'type' => 'string', 'label' => 'Judul Default Morning Report'],
            ['group' => 'hospital', 'key' => 'hospital_default_department', 'value' => config('ai_soap.hospital.department_default'), 'type' => 'string', 'label' => 'Departemen Default'],
            ['group' => 'hospital', 'key' => 'hospital_address', 'value' => config('ai_soap.hospital.address'), 'type' => 'string', 'label' => 'Alamat Rumah Sakit'],
            ['group' => 'ai', 'key' => 'ai_provider', 'value' => config('ai_soap.ai.provider'), 'type' => 'string', 'label' => 'Provider AI'],
            ['group' => 'ai', 'key' => 'ai_model', 'value' => config('ai_soap.ai.model'), 'type' => 'string', 'label' => 'Model AI'],
            ['group' => 'ai', 'key' => 'ai_endpoint', 'value' => config('ai_soap.ai.endpoint'), 'type' => 'string', 'label' => 'API Endpoint AI'],
            ['group' => 'ai', 'key' => 'ai_system_prompt', 'value' => config('ai_soap.ai.system_prompt'), 'type' => 'string', 'label' => 'System Prompt AI'],
            ['group' => 'ai', 'key' => 'ai_fallback_enabled', 'value' => config('ai_soap.ai.fallback_enabled') ? '1' : '0', 'type' => 'boolean', 'label' => 'Aktifkan Mode Fallback Lokal'],
            ['group' => 'ocr', 'key' => 'ocr_provider', 'value' => config('ai_soap.ocr.provider'), 'type' => 'string', 'label' => 'Provider OCR'],
            ['group' => 'ocr', 'key' => 'ocr_model', 'value' => config('ai_soap.ocr.model'), 'type' => 'string', 'label' => 'Model OCR'],
            ['group' => 'ocr', 'key' => 'ocr_endpoint', 'value' => config('ai_soap.ocr.endpoint'), 'type' => 'string', 'label' => 'API Endpoint OCR'],
            ['group' => 'uploads', 'key' => 'soap_max_upload_mb', 'value' => (string) config('ai_soap.uploads.max_upload_mb'), 'type' => 'integer', 'label' => 'Batas Ukuran Upload (MB)'],
        ];

        foreach ($defaults as $item) {
            $service->set($item['key'], $item['value'], [
                'group' => $item['group'],
                'type' => $item['type'],
                'label' => $item['label'],
            ]);
        }
    }
}
