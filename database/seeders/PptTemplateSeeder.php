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

        app(DefaultPptTemplateBuilder::class)->syncOfficialTemplates($admin?->id, forceRebuild: true);

        $legacyRel = 'ppt_templates/template-morning-report-2-standar-12.pptx';
        PptTemplate::query()->where('file_path', $legacyRel)->delete();
        Storage::disk('local')->delete($legacyRel);
    }
}
