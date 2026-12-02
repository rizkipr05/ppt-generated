<?php

namespace Database\Seeders;

use App\Models\PptTemplate;
use App\Models\User;
use App\Services\DefaultPptTemplateBuilder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class PptTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@rs-demo.local')->first();
        $hospitalName = (string) config('ai_soap.hospital.name', 'RSUD Harapan Medika');
        $builder = app(DefaultPptTemplateBuilder::class);

        $completeRel = 'ppt_templates/contoh-lengkap-morning-report-15.pptx';
        $completeMeta = $builder->buildTemplateComplete15(Storage::disk('local')->path($completeRel), $hospitalName);

        PptTemplate::query()->updateOrCreate(
            ['file_path' => $completeRel],
            [
                'name' => 'Template 1 — Contoh Lengkap Morning Report (15 Slide)',
                'description' => 'Template 15 slide lengkap: Identitas, Subjektif, Objektif TTV & 4 Regio, Lab Darah, Urinalisa, EKG IGD, CXR IGD, Tabel Masalah, Tabel Assessment & Planning (Dx Utama, Sekunder, Komplikasi), dan Penutup.',
                'hospital_name' => $hospitalName,
                'file_name' => 'contoh-lengkap-morning-report-15.pptx',
                'file_size' => $completeMeta['file_size'],
                'slide_count' => $completeMeta['slide_count'],
                'detected_placeholders' => $completeMeta['detected_placeholders'],
                'is_active' => true,
                'is_default' => true,
                'uploaded_by' => $admin?->id,
            ]
        );

        $standardRel = 'ppt_templates/template-morning-report-2-standar-12.pptx';
        $standardMeta = $builder->buildTemplateStandard12(Storage::disk('local')->path($standardRel), $hospitalName);

        PptTemplate::query()->updateOrCreate(
            ['file_path' => $standardRel],
            [
                'name' => 'Template 2 — Morning Report Standar (12 Slide)',
                'description' => 'Template 12 slide ringkas: Identitas, Subjektif, Objektif TTV & 4 Regio, Lab Darah, Urinalisa, Tabel Masalah, Tabel Assessment & Planning (Dx Utama & Dx Sekunder), dan Penutup.',
                'hospital_name' => $hospitalName,
                'file_name' => 'template-morning-report-2-standar-12.pptx',
                'file_size' => $standardMeta['file_size'],
                'slide_count' => $standardMeta['slide_count'],
                'detected_placeholders' => $standardMeta['detected_placeholders'],
                'is_active' => false,
                'is_default' => true,
                'uploaded_by' => $admin?->id,
            ]
        );
    }
}
