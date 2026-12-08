<?php

namespace App\Services;

use App\Models\PptExport;
use App\Models\PptTemplate;
use App\Models\SoapRecord;
use App\Models\SoapRevision;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class PptGeneratorService
{
    protected const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    protected const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    protected const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    protected const NS_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    protected const NS_CT = 'http://schemas.openxmlformats.org/package/2006/content-types';

    public function __construct(
        protected DefaultPptTemplateBuilder $templateBuilder,
        protected SystemSettingService $settings,
        protected ActivityLogService $activityLog,
    ) {}

    public function inspectTemplate(string $pptxPath): array
    {
        $entries = $this->readZipEntries($pptxPath);

        if (! isset($entries['ppt/presentation.xml'])) {
            throw new \RuntimeException('Struktur PPTX tidak valid: ppt/presentation.xml tidak ditemukan.');
        }

        $slideFiles = $this->orderedSlidePaths($entries);
        $placeholders = [];

        foreach ($slideFiles as $slidePath) {
            if (! isset($entries[$slidePath])) {
                continue;
            }

            $dom = $this->loadXml($entries[$slidePath]);
            $xpath = $this->createXPath($dom);

            foreach ($xpath->query('//a:p') as $paragraph) {
                $text = $this->paragraphText($xpath, $paragraph);
                if (preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $matches)) {
                    foreach ($matches[1] as $key) {
                        $placeholders[] = $key;
                    }
                }
            }
        }

        return [
            'slide_count' => count($slideFiles),
            'file_size' => filesize($pptxPath) ?: 0,
            'detected_placeholders' => array_values(array_unique($placeholders)),
        ];
    }

    public function generateForSoapRecord(
        SoapRecord $soapRecord,
        User $actor,
        ?PptTemplate $template = null
    ): PptExport {
        $soapRecord->loadMissing(['patient', 'doctor.user', 'detail', 'attachments']);

        $template ??= PptTemplate::query()
            ->where('is_active', true)
            ->latest()
            ->first();

        if (! $template || ! Storage::disk('local')->exists($template->file_path)) {
            $template = $this->ensureDefaultTemplateExists($actor);
        }

        $templateAbsPath = Storage::disk('local')->path($template->file_path);
        $placeholders = $this->buildPlaceholdersForSoap($soapRecord);

        $slotTypes = ['lab_blood_image', 'lab_urine_image', 'ekg_image', 'cxr_image'];
        $imagePaths = [];

        foreach ($soapRecord->attachments as $attachment) {
            if ($attachment->include_in_ppt && $attachment->isImage() && Storage::disk('local')->exists($attachment->stored_path)) {
                $imagePaths[] = [
                    'path' => Storage::disk('local')->path($attachment->stored_path),
                    'caption' => $attachment->original_name,
                    'slot' => in_array($attachment->attachment_type, $slotTypes, true) ? $attachment->attachment_type : null,
                ];
            }
        }

        $safeMrn = Str::slug((string) ($soapRecord->patient?->medical_record_number ?? 'pasien'));
        $fileName = sprintf(
            'MorningReport-%s-%s-%s.pptx',
            $soapRecord->soap_code,
            $safeMrn,
            now()->format('YmdHis')
        );
        $relativeExportPath = 'ppt_exports/'.$fileName;
        $absoluteExportPath = Storage::disk('local')->path($relativeExportPath);

        $result = $this->generateFromData($templateAbsPath, $absoluteExportPath, $placeholders, $imagePaths);

        return DB::transaction(function () use ($soapRecord, $template, $actor, $fileName, $relativeExportPath, $result): PptExport {
            $export = PptExport::query()->create([
                'soap_record_id' => $soapRecord->id,
                'ppt_template_id' => $template->id,
                'generated_by' => $actor->id,
                'file_name' => $fileName,
                'file_path' => $relativeExportPath,
                'file_size' => $result['file_size'],
                'slide_count' => $result['slide_count'],
                'status' => 'completed',
            ]);

            $soapRecord->update([
                'status' => SoapRecord::STATUS_PPT_GENERATED,
            ]);

            $nextVersion = ((int) $soapRecord->revisions()->max('version_number')) + 1;
            SoapRevision::query()->create([
                'soap_record_id' => $soapRecord->id,
                'user_id' => $actor->id,
                'version_number' => $nextVersion,
                'action' => 'ppt_generated',
                'original_snapshot' => $soapRecord->detail?->originalSnapshot(),
                'ai_snapshot' => $soapRecord->ai_structured_json,
                'notes' => "Export PPTX selesai ({$fileName}, {$result['slide_count']} slide) menggunakan template {$template->name}.",
            ]);

            $this->activityLog->log(
                'ppt.generated',
                "Berhasil mengekspor presentasi PPTX {$fileName} untuk SOAP {$soapRecord->soap_code}.",
                $export,
                ['template' => $template->name, 'slides' => $result['slide_count']],
                $actor
            );

            return $export;
        });
    }

    public function generateFromData(
        string $templatePath,
        string $outputPath,
        array $placeholders,
        array $imagePaths = []
    ): array {
        if (! is_file($templatePath)) {
            throw new \RuntimeException("Template PPTX sumber tidak ditemukan: {$templatePath}");
        }

        $entries = $this->readZipEntries($templatePath);
        $inspection = $this->inspectTemplate($templatePath);
        $hasPlaceholders = count($inspection['detected_placeholders']) > 0;

        $slotImages = [];
        $extraImages = [];
        foreach ($imagePaths as $img) {
            if (! is_file($img['path'] ?? '')) {
                continue;
            }
            if (! empty($img['slot'])) {
                $slotImages[$img['slot']] = $img;
            } else {
                $extraImages[] = $img;
            }
        }

        if ($hasPlaceholders) {
            $this->applyModeAPlaceholders($entries, $placeholders);
            $availableSlots = $this->discoverImageSlotKeys($entries);

            $remainingExtra = [];
            foreach ($extraImages as $img) {
                $freeSlot = null;
                foreach ($availableSlots as $candidateSlot) {
                    if (! isset($slotImages[$candidateSlot])) {
                        $freeSlot = $candidateSlot;
                        break;
                    }
                }

                if ($freeSlot !== null) {
                    $slotImages[$freeSlot] = $img;
                } else {
                    $remainingExtra[] = $img;
                }
            }
            $extraImages = $remainingExtra;

            if ($slotImages !== []) {
                $unmatchedSlotImages = $this->embedSlotImages($entries, $slotImages);
                if ($unmatchedSlotImages !== []) {
                    $extraImages = array_merge($unmatchedSlotImages, $extraImages);
                }
            }
        } else {
            $this->applyModeBHospitalShell($entries, $placeholders);
            if ($slotImages !== []) {
                $extraImages = array_merge(array_values($slotImages), $extraImages);
            }
        }

        if ($extraImages !== []) {
            $this->appendClinicalImagesSlide($entries, $extraImages);
        }

        $finalSlides = $this->orderedSlidePaths($entries);
        $slideCount = count($finalSlides);
        $this->updateAppPropsSlideCount($entries, $slideCount);

        $this->writeZipEntries($outputPath, $entries);

        return [
            'slide_count' => $slideCount,
            'file_size' => filesize($outputPath) ?: 0,
            'mode' => $hasPlaceholders ? 'placeholder_template' : 'hospital_shell_preserved',
        ];
    }

    public function buildPlaceholdersForSoap(SoapRecord $soapRecord): array
    {
        $detail = $soapRecord->detail;
        $patient = $soapRecord->patient;
        $doctor = $soapRecord->doctor;
        $mr = $detail?->morning_report_structured_json ?? [];

        $hospitalName = (string) $this->settings->get('hospital_name', config('ai_soap.hospital.name', 'RSUD Harapan Medika'));
        $reportTitle = (string) $this->settings->get('hospital_report_title', config('ai_soap.hospital.report_title', 'MORNING REPORT KLINIS'));

        $orDash = static fn (?string $val): string => filled($val) ? trim((string) $val) : '-';

        $dxPrimary = $mr['dx_primary'] ?? [];
        $dxSec1 = $mr['dx_secondary_1'] ?? [];
        $dxSec2 = $mr['dx_secondary_2'] ?? [];
        $dxSec3 = $mr['dx_secondary_3'] ?? [];
        $dxComp = $mr['dx_complication'] ?? [];

        $secondaryLines = array_values(array_filter(array_map(
            'trim',
            preg_split('/\r\n|\r|\n|;/', (string) ($detail?->secondary_diagnoses ?? '')) ?: []
        )));
        $compLines = array_values(array_filter(array_map(
            'trim',
            preg_split('/\r\n|\r|\n|;/', (string) ($detail?->complication_diagnoses ?? '')) ?: []
        )));

        $defaultPdx = $orDash($detail?->diagnostic_plan);
        $defaultPtx = $orDash(trim(($detail?->therapy ?? '')."\n".($detail?->medication_plan ?? '')));
        $defaultPmx = $orDash($detail?->monitoring_plan ?: $detail?->follow_up_plan);
        $defaultEdu = $orDash($detail?->education);

        return [
            'hospital_name' => $hospitalName,
            'report_title' => $reportTitle,
            'soap_code' => $soapRecord->soap_code,
            'department' => $orDash($soapRecord->department),
            'doctor_name' => $orDash($doctor?->full_name_with_title ?? $soapRecord->creator?->name),
            'exam_date' => $soapRecord->exam_date?->translatedFormat('d F Y') ?? now()->format('d-m-Y'),
            'exam_date_short' => $soapRecord->exam_date?->format('d/m/Y') ?? now()->format('d/m/Y'),
            'patient_name' => $orDash($patient?->full_name),
            'mrn' => $orDash($patient?->medical_record_number),
            'gender' => $orDash($patient?->gender_label),
            'age' => $patient?->computed_age !== null ? $patient->computed_age.' tahun' : '-',
            'patient_address' => $orDash($patient?->address),
            'patient_religion' => $orDash($patient?->religion),
            'patient_education' => $orDash($patient?->education_level),
            'patient_occupation' => $orDash($patient?->occupation),

            'anamnesis_type' => $orDash($detail?->anamnesis_type ?: 'Autoanamnesis'),
            'subjective_summary' => $orDash($detail?->ai_subjective ?: $detail?->chief_complaint),
            'chief_complaint' => $orDash($detail?->chief_complaint),
            'complaint_onset' => $orDash($detail?->complaint_onset),
            'complaint_location' => $orDash($detail?->complaint_location),
            'complaint_quality' => $orDash($detail?->complaint_quality),
            'complaint_quantity' => $orDash($detail?->complaint_quantity),
            'complaint_chronology' => $orDash($detail?->complaint_chronology),
            'aggravating_factors' => $orDash($detail?->aggravating_factors),
            'relieving_factors' => $orDash($detail?->relieving_factors),
            'associated_symptoms' => $orDash($detail?->associated_symptoms),
            'hpi' => $orDash($detail?->history_of_present_illness),
            'pmh' => $orDash(trim(implode("\n", array_filter([
                $detail?->past_medical_history,
                filled($detail?->hospitalization_history) ? 'Riwayat MRS: '.$detail->hospitalization_history : null,
            ])))),
            'hospitalization_history' => $orDash($detail?->hospitalization_history),
            'family_history' => $orDash($detail?->family_history),
            'medications' => $orDash($detail?->medication_history),
            'allergies' => $orDash($detail?->allergy_history),
            'social_history' => $orDash($detail?->social_history),

            'general_condition' => $orDash($detail?->general_condition),
            'gcs' => $orDash($detail?->gcs),
            'bp' => $orDash($detail?->blood_pressure),
            'hr' => $orDash($detail?->heart_rate),
            'rr' => $orDash($detail?->respiratory_rate),
            'spo2' => $orDash($detail?->oxygen_saturation),
            'temp' => $orDash($detail?->temperature),
            'vital_signs' => $detail ? $detail->vitalSignsSummary() : '-',
            'physical_exam' => $orDash($detail?->physical_examination ?: $detail?->ai_objective),
            'exam_head_neck' => $orDash($detail?->exam_head_neck ?: $detail?->physical_examination),
            'exam_thorax' => $orDash($detail?->exam_thorax),
            'exam_abdomen' => $orDash($detail?->exam_abdomen),
            'exam_extremities' => $orDash($detail?->exam_extremities),

            'supporting_exam' => $orDash($detail?->supporting_examination),
            'lab_blood_table' => $orDash($detail?->lab_blood ?: 'Lampiran tabel hasil Darah Lengkap & Kimia Darah belum diunggah.'),
            'lab_blood_summary' => $orDash($mr['lab_blood_summary'] ?? $detail?->lab_blood),
            'lab_chemistry_summary' => $orDash($mr['lab_chemistry_summary'] ?? '-'),
            'lab_blood_impression' => $orDash($mr['lab_blood_impression'] ?? $detail?->supporting_examination),
            'lab_urine_table' => $orDash($detail?->lab_urine ?: 'Lampiran tabel hasil Urinalisa belum diunggah.'),
            'lab_urine_summary' => $orDash($mr['lab_urine_summary'] ?? $detail?->lab_urine),
            'lab_urine_impression' => $orDash($mr['lab_urine_impression'] ?? '-'),
            'ekg_image_note' => $orDash($detail?->ekg_findings ? 'Gambar EKG IGD (lihat catatan interpretasi di sebelah kanan)' : 'Gambar EKG belum diunggah.'),
            'ekg_findings' => $orDash($mr['ekg_findings'] ?? $detail?->ekg_findings),
            'cxr_image_note' => $orDash($detail?->cxr_findings ? 'Foto Thorax / CXR IGD (lihat interpretasi di sebelah kanan)' : 'Foto CXR belum diunggah.'),
            'cxr_findings' => $orDash($mr['cxr_findings'] ?? $detail?->cxr_findings),

            'problem_id_subjective_1' => $orDash($mr['problem_id_subjective_1'] ?? ("KU: {$orDash($detail?->chief_complaint)}\nRPS: {$orDash($detail?->history_of_present_illness)}")),
            'problem_id_objective_1' => $orDash($mr['problem_id_objective_1'] ?? ("KU: {$orDash($detail?->general_condition)}\nGCS: {$orDash($detail?->gcs)}\n{$detail?->vitalSignsSummary()}")),
            'temporary_problem_list' => $orDash($mr['temporary_problem_list'] ?? $detail?->temporary_problem_list ?? $detail?->medical_problems),
            'permanent_problem_list' => $orDash($mr['permanent_problem_list'] ?? $detail?->permanent_problem_list ?? $detail?->diagnosis),
            'problem_id_subjective_2' => $orDash($mr['problem_id_subjective_2'] ?? ("RPD: {$orDash($detail?->past_medical_history)}\nRPK: {$orDash($detail?->family_history)}\nRPO: {$orDash($detail?->medication_history)}\nAlergi: {$orDash($detail?->allergy_history)}")),
            'problem_id_objective_2' => $orDash($mr['problem_id_objective_2'] ?? ("Lab Urine: {$orDash($detail?->lab_urine)}\nCXR: {$orDash($detail?->cxr_findings)}")),
            'temporary_problem_list_2' => $orDash($mr['temporary_problem_list_2'] ?? ''),
            'permanent_problem_list_2' => $orDash($mr['permanent_problem_list_2'] ?? ''),

            'diagnosis' => $orDash($detail?->diagnosis ?: $detail?->ai_assessment),
            'differential_diagnosis' => $orDash($detail?->differential_diagnosis),
            'medical_problems' => $orDash($detail?->medical_problems),
            'diagnostic_plan' => $defaultPdx,
            'therapy' => $orDash($detail?->therapy ?: $detail?->ai_planning),
            'medication_plan' => $orDash($detail?->medication_plan),
            'education' => $defaultEdu,
            'follow_up' => $orDash($detail?->follow_up_plan),
            'morning_report_narrative' => $orDash($soapRecord->approved_narrative ?: $soapRecord->ai_generated_narrative),

            'dx_primary_name' => $orDash($dxPrimary['name'] ?? $detail?->diagnosis),
            'dx_primary_pdx' => $orDash($dxPrimary['pdx'] ?? $defaultPdx),
            'dx_primary_ptx' => $orDash($dxPrimary['ptx'] ?? $defaultPtx),
            'dx_primary_pmx' => $orDash($dxPrimary['pmx'] ?? $defaultPmx),
            'dx_primary_edu' => $orDash($dxPrimary['education'] ?? $defaultEdu),

            'dx_secondary_1_name' => $orDash($dxSec1['name'] ?? ($secondaryLines[0] ?? '-')),
            'dx_secondary_1_pdx' => $orDash($dxSec1['pdx'] ?? '-'),
            'dx_secondary_1_ptx' => $orDash($dxSec1['ptx'] ?? '-'),
            'dx_secondary_1_pmx' => $orDash($dxSec1['pmx'] ?? '-'),
            'dx_secondary_1_edu' => $orDash($dxSec1['education'] ?? '-'),

            'dx_secondary_2_name' => $orDash($dxSec2['name'] ?? ($secondaryLines[1] ?? '-')),
            'dx_secondary_2_pdx' => $orDash($dxSec2['pdx'] ?? '-'),
            'dx_secondary_2_ptx' => $orDash($dxSec2['ptx'] ?? '-'),
            'dx_secondary_2_pmx' => $orDash($dxSec2['pmx'] ?? '-'),
            'dx_secondary_2_edu' => $orDash($dxSec2['education'] ?? '-'),

            'dx_secondary_3_name' => $orDash($dxSec3['name'] ?? ($secondaryLines[2] ?? '-')),
            'dx_secondary_3_pdx' => $orDash($dxSec3['pdx'] ?? '-'),
            'dx_secondary_3_ptx' => $orDash($dxSec3['ptx'] ?? '-'),
            'dx_secondary_3_pmx' => $orDash($dxSec3['pmx'] ?? '-'),
            'dx_secondary_3_edu' => $orDash($dxSec3['education'] ?? '-'),

            'dx_complication_name' => $orDash($dxComp['name'] ?? ($compLines[0] ?? '-')),
            'dx_complication_pdx' => $orDash($dxComp['pdx'] ?? '-'),
            'dx_complication_ptx' => $orDash($dxComp['ptx'] ?? '-'),
            'dx_complication_pmx' => $orDash($dxComp['pmx'] ?? '-'),
            'dx_complication_edu' => $orDash($dxComp['education'] ?? '-'),
        ];
    }

    protected function readZipEntries(string $pptxPath): array
    {
        if (! is_file($pptxPath)) {
            throw new \RuntimeException('File template PPTX tidak ditemukan.');
        }

        $zip = new ZipArchive;
        if ($zip->open($pptxPath) !== true) {
            throw new \RuntimeException('File bukan arsip PPTX (ZIP) yang valid.');
        }

        $entries = [];
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && ! str_ends_with($name, '/')) {
                    $content = $zip->getFromIndex($i);
                    if (is_string($content)) {
                        $entries[$name] = $content;
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return $entries;
    }

    protected function writeZipEntries(string $outputPath, array $entries): void
    {
        $outDir = dirname($outputPath);
        if (! is_dir($outDir)) {
            mkdir($outDir, 0755, true);
        }

        $zip = new ZipArchive;
        if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Gagal menulis arsip PPTX ke {$outputPath}");
        }

        try {
            foreach ($entries as $name => $content) {
                $zip->addFromString($name, $content);
            }
        } finally {
            $zip->close();
        }
    }

    protected function ensureDefaultTemplateExists(User $actor): PptTemplate
    {
        $relativePath = 'ppt_templates/template-morning-report-lengkap.pptx';
        $absolutePath = Storage::disk('local')->path($relativePath);
        $hospitalName = (string) $this->settings->get('hospital_name', config('ai_soap.hospital.name', 'RSUD Harapan Medika'));

        $meta = $this->templateBuilder->buildTemplateComplete15($absolutePath, $hospitalName);

        return PptTemplate::query()->create([
            'name' => 'Contoh Lengkap Morning Report (15 Slide)',
            'description' => 'Template lengkap 15 slide termasuk EKG IGD, CXR IGD, tabel Masalah & Assessment/Planning dengan Dx Komplikasi.',
            'hospital_name' => $hospitalName,
            'file_name' => 'template-morning-report-lengkap.pptx',
            'file_path' => $relativePath,
            'file_size' => $meta['file_size'],
            'slide_count' => $meta['slide_count'],
            'detected_placeholders' => $meta['detected_placeholders'],
            'is_active' => true,
            'is_default' => true,
            'uploaded_by' => $actor->id,
        ]);
    }

    protected function applyModeAPlaceholders(array &$entries, array $placeholders): void
    {
        $originalSlides = $this->orderedSlidePaths($entries);
        $overflowCandidates = ['morning_report_narrative'];
        $newSlideInsertions = [];

        foreach ($originalSlides as $slidePath) {
            $xml = $entries[$slidePath] ?? null;
            if (! is_string($xml)) {
                continue;
            }

            $overflowKey = null;
            foreach ($overflowCandidates as $candidate) {
                if (
                    str_contains($xml, '{{'.$candidate.'}}')
                    && isset($placeholders[$candidate])
                    && $this->needsOverflowSplit((string) $placeholders[$candidate])
                ) {
                    $overflowKey = $candidate;
                    break;
                }
            }

            if ($overflowKey !== null) {
                $chunks = $this->splitTextIntoSlideChunks((string) $placeholders[$overflowKey], 820, 13);
                $firstPlaceholders = array_merge($placeholders, [$overflowKey => $chunks[0]]);
                $entries[$slidePath] = $this->replacePlaceholdersInSlideXml($xml, $firstPlaceholders);

                $relsPath = $this->slideRelsPath($slidePath);
                $relsXml = $entries[$relsPath] ?? null;

                for ($c = 1; $c < count($chunks); $c++) {
                    $contPlaceholders = array_merge($placeholders, [$overflowKey => $chunks[$c]]);
                    $contXml = $this->replacePlaceholdersInSlideXml($xml, $contPlaceholders, " (Lanjutan {$c})");
                    $newSlideInsertions[] = [
                        'after' => $slidePath,
                        'xml' => $contXml,
                        'rels' => is_string($relsXml) ? $relsXml : null,
                    ];
                }
            } else {
                $entries[$slidePath] = $this->replacePlaceholdersInSlideXml($xml, $placeholders);
            }
        }

        foreach ($newSlideInsertions as $insertion) {
            $this->registerClonedSlide($entries, $insertion['xml'], $insertion['rels'], $insertion['after']);
        }
    }

    /**
     * @return array<int, string>
     */
    protected function discoverImageSlotKeys(array $entries): array
    {
        $slots = [];

        foreach ($this->orderedSlidePaths($entries) as $slidePath) {
            $xml = $entries[$slidePath] ?? null;
            if (! is_string($xml)) {
                continue;
            }

            $dom = $this->loadXml($xml);
            $xpath = $this->createXPath($dom);

            foreach ($xpath->query('//p:cSld/p:spTree/p:sp/p:nvSpPr/p:cNvPr') as $cNvPr) {
                if (! $cNvPr instanceof DOMElement) {
                    continue;
                }
                $name = $cNvPr->getAttribute('name');
                if (str_starts_with($name, 'ImageSlot_')) {
                    $slotKey = substr($name, strlen('ImageSlot_'));
                    if ($slotKey !== '' && ! in_array($slotKey, $slots, true)) {
                        $slots[] = $slotKey;
                    }
                }
            }
        }

        return $slots;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function embedSlotImages(array &$entries, array $slotImages): array
    {
        $matchedSlots = [];

        foreach ($this->orderedSlidePaths($entries) as $slidePath) {
            $xml = $entries[$slidePath] ?? null;
            if (! is_string($xml)) {
                continue;
            }

            $dom = $this->loadXml($xml);
            $xpath = $this->createXPath($dom);
            $spTree = $xpath->query('//p:cSld/p:spTree')->item(0);
            if (! $spTree instanceof DOMElement) {
                continue;
            }

            $modified = false;
            $relsPath = $this->slideRelsPath($slidePath);
            $relsXml = $entries[$relsPath] ?? $this->minimalSlideLayoutRels($entries);
            $relsDom = $this->loadXml($relsXml);
            $nextRIdNum = $this->nextRelationshipNumber($relsDom);
            $nextShapeId = $this->nextShapeId($xpath);

            foreach ($slotImages as $slotKey => $imgInfo) {
                $targetShape = null;
                foreach ($xpath->query('//p:cSld/p:spTree/p:sp') as $sp) {
                    $cNvPr = $xpath->query('./p:nvSpPr/p:cNvPr', $sp)->item(0);
                    if ($cNvPr instanceof DOMElement && $cNvPr->getAttribute('name') === 'ImageSlot_'.$slotKey) {
                        $targetShape = $sp;
                        break;
                    }
                }

                if (! $targetShape instanceof DOMElement) {
                    continue;
                }

                $off = $xpath->query('./p:spPr/a:xfrm/a:off', $targetShape)->item(0);
                $extNode = $xpath->query('./p:spPr/a:xfrm/a:ext', $targetShape)->item(0);
                $boxX = $off instanceof DOMElement ? (int) $off->getAttribute('x') : 548640;
                $boxY = $off instanceof DOMElement ? (int) $off->getAttribute('y') : 1220000;
                $boxW = $extNode instanceof DOMElement ? (int) $extNode->getAttribute('cx') : 6450000;
                $boxH = $extNode instanceof DOMElement ? (int) $extNode->getAttribute('cy') : 4800000;

                $ext = strtolower(pathinfo($imgInfo['path'], PATHINFO_EXTENSION) ?: 'png');
                $mediaName = 'soap_attachment_'.uniqid().'.'.$ext;
                $entries['ppt/media/'.$mediaName] = (string) file_get_contents($imgInfo['path']);
                $this->ensureContentTypeExtension($entries, $ext);

                $rId = 'rId'.$nextRIdNum++;
                $relEl = $relsDom->createElementNS(self::NS_REL, 'Relationship');
                $relEl->setAttribute('Id', $rId);
                $relEl->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image');
                $relEl->setAttribute('Target', '../media/'.$mediaName);
                $relsDom->documentElement->appendChild($relEl);

                [$wPx, $hPx] = @getimagesize($imgInfo['path']) ?: [800, 600];
                $ratio = ($hPx > 0) ? ($wPx / $hPx) : 1.33;
                $targetW = $boxW;
                $targetH = (int) round($targetW / $ratio);
                if ($targetH > $boxH) {
                    $targetH = $boxH;
                    $targetW = (int) round($targetH * $ratio);
                }
                $x = $boxX + (int) round(($boxW - $targetW) / 2);
                $y = $boxY + (int) round(($boxH - $targetH) / 2);

                $this->appendPictureElement($dom, $spTree, $nextShapeId++, $rId, $x, $y, $targetW, $targetH, (string) ($imgInfo['caption'] ?? $slotKey));
                $targetShape->parentNode?->removeChild($targetShape);
                $matchedSlots[$slotKey] = true;
                $modified = true;
            }

            if ($modified) {
                $entries[$slidePath] = $dom->saveXML();
                $entries[$relsPath] = $relsDom->saveXML();
            }
        }

        $unmatched = [];
        foreach ($slotImages as $slotKey => $imgInfo) {
            if (! isset($matchedSlots[$slotKey])) {
                $unmatched[] = $imgInfo;
            }
        }

        return $unmatched;
    }

    protected function applyModeBHospitalShell(array &$entries, array $placeholders): void
    {
        $existingSlides = $this->orderedSlidePaths($entries);
        $baseSlidePath = $existingSlides[1] ?? $existingSlides[0] ?? null;

        if (! $baseSlidePath || ! isset($entries[$baseSlidePath])) {
            throw new \RuntimeException('Template PPTX tidak memiliki slide dasar.');
        }

        $baseXml = $entries[$baseSlidePath];
        $baseRelsStr = $entries[$this->slideRelsPath($baseSlidePath)] ?? $this->minimalSlideLayoutRels($entries);
        $cleanBaseXml = $this->stripTextShapesFromSlide($baseXml);

        $slidesData = [
            [
                'title' => ($placeholders['hospital_name'] ?? 'RUMAH SAKIT').' — '.($placeholders['report_title'] ?? 'MORNING REPORT'),
                'body' => implode("\n", [
                    'Departemen / Unit: '.($placeholders['department'] ?? '-'),
                    'Pasien: '.($placeholders['patient_name'] ?? '-').' (No. RM: '.($placeholders['mrn'] ?? '-').')',
                    'Dokter Penanggung Jawab: '.($placeholders['doctor_name'] ?? '-'),
                    'Tanggal Pemeriksaan: '.($placeholders['exam_date'] ?? '-'),
                ]),
            ],
            [
                'title' => 'Identitas Pasien',
                'body' => implode("\n", [
                    'Nama: '.($placeholders['patient_name'] ?? '-'),
                    'Usia: '.($placeholders['age'] ?? '-'),
                    'Alamat: '.($placeholders['patient_address'] ?? '-'),
                    'Pekerjaan: '.($placeholders['patient_occupation'] ?? '-'),
                    'RM: '.($placeholders['mrn'] ?? '-'),
                    'Tanggal MRS: '.($placeholders['exam_date'] ?? '-'),
                    'Ruangan: '.($placeholders['department'] ?? '-'),
                ]),
            ],
            [
                'title' => 'Subjektif - Anamnesis',
                'body' => implode("\n", [
                    'Keluhan Utama: '.($placeholders['chief_complaint'] ?? '-'),
                    'Riwayat Penyakit Sekarang: '.($placeholders['hpi'] ?? '-'),
                    'Riwayat Penyakit Dahulu: '.($placeholders['pmh'] ?? '-'),
                    'Riwayat Pengobatan: '.($placeholders['medications'] ?? '-'),
                    'Riwayat Alergi: '.($placeholders['allergies'] ?? '-'),
                ]),
            ],
            [
                'title' => 'Objektif - Pemeriksaan Fisik & TTV',
                'body' => 'Keadaan Umum: '.($placeholders['general_condition'] ?? '-').' | GCS: '.($placeholders['gcs'] ?? '-')
                    ."\nTanda Vital:\n".($placeholders['vital_signs'] ?? '-')
                    ."\n\nPemeriksaan Fisik:\n".($placeholders['physical_exam'] ?? '-'),
            ],
            [
                'title' => 'Pemeriksaan Penunjang',
                'body' => implode("\n\n", array_filter([
                    'Lab Darah: '.($placeholders['lab_blood_summary'] ?? '-'),
                    'Urinalisa: '.($placeholders['lab_urine_summary'] ?? '-'),
                    'EKG: '.($placeholders['ekg_findings'] ?? '-'),
                    'CXR: '.($placeholders['cxr_findings'] ?? '-'),
                ])),
            ],
            [
                'title' => 'Assessment / Diagnosis',
                'body' => implode("\n\n", [
                    'Diagnosis Utama: '.($placeholders['dx_primary_name'] ?? '-'),
                    'Diagnosis Sekunder: '.($placeholders['dx_secondary_1_name'] ?? '-'),
                    'Diagnosis Komplikasi: '.($placeholders['dx_complication_name'] ?? '-'),
                ]),
            ],
            [
                'title' => 'Planning / Tatalaksana',
                'body' => implode("\n", [
                    'Diagnosis (Pdx): '.($placeholders['diagnostic_plan'] ?? '-'),
                    'Terapi (Ptx): '.($placeholders['therapy'] ?? '-'),
                    'Monitoring (Pmx): '.($placeholders['dx_primary_pmx'] ?? '-'),
                    'Edukasi: '.($placeholders['education'] ?? '-'),
                ]),
            ],
            [
                'title' => 'Narasi Medis Morning Report',
                'body' => $placeholders['morning_report_narrative'] ?? '-',
            ],
        ];

        $expandedSlides = [];
        foreach ($slidesData as $item) {
            $chunks = $this->splitTextIntoSlideChunks($item['body'], 850, 14);
            foreach ($chunks as $idx => $chunk) {
                $expandedSlides[] = [
                    'title' => $idx === 0 ? $item['title'] : $item['title']." (Lanjutan {$idx})",
                    'body' => $chunk,
                ];
            }
        }

        $this->resetSlidesInPresentation($entries, $existingSlides);

        foreach ($expandedSlides as $idx => $slideInfo) {
            $xml = $this->injectTitleAndBodyShapes($cleanBaseXml, $slideInfo['title'], $slideInfo['body']);
            $this->registerClonedSlide($entries, $xml, $baseRelsStr, null, $idx === 0 ? 1 : null);
        }
    }

    protected function appendClinicalImagesSlide(array &$entries, array $imagePaths): void
    {
        $validImages = array_values(array_filter($imagePaths, static fn ($img) => is_file($img['path'] ?? '')));
        if ($validImages === []) {
            return;
        }

        $existingSlides = $this->orderedSlidePaths($entries);
        $lastSlidePath = end($existingSlides);
        $baseXml = $lastSlidePath ? ($entries[$lastSlidePath] ?? null) : null;

        if (! is_string($baseXml)) {
            return;
        }

        $cleanXml = $this->stripTextShapesFromSlide($baseXml);
        $relsXml = $entries[$this->slideRelsPath($lastSlidePath)] ?? $this->minimalSlideLayoutRels($entries);

        $chunks = array_chunk($validImages, 2);

        foreach ($chunks as $pageIdx => $group) {
            $dom = $this->loadXml($cleanXml);
            $xpath = $this->createXPath($dom);
            $spTree = $xpath->query('//p:cSld/p:spTree')->item(0);
            if (! $spTree instanceof DOMElement) {
                continue;
            }

            $relsDom = $this->loadXml($relsXml);
            $relsRoot = $relsDom->documentElement;
            $nextRIdNum = $this->nextRelationshipNumber($relsDom);
            $nextShapeId = $this->nextShapeId($xpath);

            $title = 'LAMPIRAN GAMBAR KLINIS'.($pageIdx > 0 ? ' (Lanjutan '.$pageIdx.')' : '');
            $this->appendTitleShape($dom, $spTree, $nextShapeId++, $title);

            $count = count($group);
            $slotWidth = $count === 1 ? 8200000 : 5100000;
            $slotHeight = 4200000;
            $startX = $count === 1 ? 1996000 : 650000;
            $gap = 680000;

            foreach ($group as $i => $imgInfo) {
                $ext = strtolower(pathinfo($imgInfo['path'], PATHINFO_EXTENSION) ?: 'png');
                $mediaName = 'soap_attachment_'.uniqid().'.'.$ext;
                $entries['ppt/media/'.$mediaName] = (string) file_get_contents($imgInfo['path']);
                $this->ensureContentTypeExtension($entries, $ext);

                $rId = 'rId'.$nextRIdNum++;
                $relEl = $relsDom->createElementNS(self::NS_REL, 'Relationship');
                $relEl->setAttribute('Id', $rId);
                $relEl->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image');
                $relEl->setAttribute('Target', '../media/'.$mediaName);
                $relsRoot->appendChild($relEl);

                [$wPx, $hPx] = @getimagesize($imgInfo['path']) ?: [800, 600];
                $ratio = ($hPx > 0) ? ($wPx / $hPx) : 1.33;
                $targetW = $slotWidth;
                $targetH = (int) round($targetW / $ratio);
                if ($targetH > $slotHeight) {
                    $targetH = $slotHeight;
                    $targetW = (int) round($targetH * $ratio);
                }

                $x = $startX + ($i * ($slotWidth + $gap)) + (int) round(($slotWidth - $targetW) / 2);
                $y = 1400000 + (int) round(($slotHeight - $targetH) / 2);

                $this->appendPictureElement($dom, $spTree, $nextShapeId++, $rId, $x, $y, $targetW, $targetH, (string) ($imgInfo['caption'] ?? 'Lampiran Klinis'));
            }

            $this->registerClonedSlide($entries, $dom->saveXML(), $relsDom->saveXML());
        }
    }

    protected function replacePlaceholdersInSlideXml(string $xml, array $placeholders, string $titleSuffix = ''): string
    {
        $dom = $this->loadXml($xml);
        $xpath = $this->createXPath($dom);

        if ($titleSuffix !== '') {
            foreach ($xpath->query('//p:sp') as $sp) {
                $cNvPr = $xpath->query('./p:nvSpPr/p:cNvPr', $sp)->item(0);
                if ($cNvPr instanceof DOMElement && str_contains(strtolower($cNvPr->getAttribute('name')), 'title')) {
                    foreach ($xpath->query('.//a:t', $sp) as $tNode) {
                        $tNode->nodeValue = $tNode->nodeValue.$titleSuffix;
                        break;
                    }
                }
            }
        }

        $paragraphsToExpand = [];
        foreach ($xpath->query('//a:p') as $paragraph) {
            if (! $paragraph instanceof DOMElement) {
                continue;
            }
            $text = $this->paragraphText($xpath, $paragraph);
            if (! preg_match('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text)) {
                continue;
            }

            $replaced = preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
                static fn ($m) => array_key_exists($m[1], $placeholders) ? (string) $placeholders[$m[1]] : $m[0],
                $text
            );

            $paragraphsToExpand[] = ['node' => $paragraph, 'text' => (string) $replaced];
        }

        foreach ($paragraphsToExpand as $item) {
            /** @var DOMElement $p */
            $p = $item['node'];
            $parentTxBody = $p->parentNode;
            if (! $parentTxBody) {
                continue;
            }

            $pPr = $xpath->query('./a:pPr', $p)->item(0);
            $firstRPr = $xpath->query('./a:r/a:rPr', $p)->item(0);
            $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $item['text']));

            if ($parentTxBody instanceof DOMElement && $parentTxBody->namespaceURI === self::NS_P) {
                $this->ensureBodyAutofit($dom, $xpath, $parentTxBody);
            }

            foreach ($lines as $idx => $lineText) {
                if ($idx === 0) {
                    $this->rebuildParagraphContent($dom, $p, $pPr, $firstRPr, $lineText);
                } else {
                    $newP = $dom->createElementNS(self::NS_A, 'a:p');
                    if ($pPr) {
                        $newP->appendChild($pPr->cloneNode(true));
                    }
                    $this->appendRunToParagraph($dom, $newP, $firstRPr, $lineText);
                    $parentTxBody->insertBefore($newP, $p->nextSibling);
                    $p = $newP;
                }
            }
        }

        return $dom->saveXML();
    }

    protected function rebuildParagraphContent(
        DOMDocument $dom,
        DOMElement $p,
        ?\DOMNode $pPr,
        ?\DOMNode $rPr,
        string $text
    ): void {
        while ($p->firstChild) {
            $p->removeChild($p->firstChild);
        }
        if ($pPr) {
            $p->appendChild($pPr->cloneNode(true));
        }
        $this->appendRunToParagraph($dom, $p, $rPr, $text);
    }

    protected function appendRunToParagraph(
        DOMDocument $dom,
        DOMElement $p,
        ?\DOMNode $rPr,
        string $text
    ): void {
        $r = $dom->createElementNS(self::NS_A, 'a:r');
        if ($rPr) {
            $r->appendChild($rPr->cloneNode(true));
        }
        $t = $dom->createElementNS(self::NS_A, 'a:t');
        $t->setAttribute('xml:space', 'preserve');
        $t->appendChild($dom->createTextNode($text));
        $r->appendChild($t);
        $p->appendChild($r);
    }

    protected function ensureBodyAutofit(DOMDocument $dom, DOMXPath $xpath, DOMElement $txBody): void
    {
        $bodyPr = $xpath->query('./a:bodyPr', $txBody)->item(0);
        if (! $bodyPr instanceof DOMElement) {
            return;
        }

        foreach (['./a:noAutofit', './a:spAutoFit'] as $query) {
            foreach ($xpath->query($query, $bodyPr) as $old) {
                $bodyPr->removeChild($old);
            }
        }

        if ($xpath->query('./a:normAutofit', $bodyPr)->length === 0) {
            $autofit = $dom->createElementNS(self::NS_A, 'a:normAutofit');
            $autofit->setAttribute('fontScale', '85000');
            $autofit->setAttribute('lnSpcReduction', '10000');
            $bodyPr->appendChild($autofit);
        }
    }

    protected function paragraphText(DOMXPath $xpath, DOMElement $paragraph): string
    {
        $text = '';
        foreach ($xpath->query('.//a:t', $paragraph) as $t) {
            $text .= $t->nodeValue;
        }

        return $text;
    }

    protected function needsOverflowSplit(string $text): bool
    {
        $lines = substr_count($text, "\n") + 1;

        return mb_strlen($text) > 850 || $lines > 14;
    }

    protected function splitTextIntoSlideChunks(string $text, int $maxChars = 820, int $maxLines = 13): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($normalized === '') {
            return ['-'];
        }

        $lines = explode("\n", $normalized);
        $chunks = [];
        $current = [];
        $currentChars = 0;

        foreach ($lines as $line) {
            $wrappedLines = mb_strlen($line) > 130 ? explode("\n", wordwrap($line, 115, "\n", true)) : [$line];

            foreach ($wrappedLines as $wLine) {
                $lineLen = mb_strlen($wLine) + 1;
                if (count($current) >= $maxLines || ($currentChars + $lineLen > $maxChars && count($current) > 0)) {
                    $chunks[] = implode("\n", $current);
                    $current = [];
                    $currentChars = 0;
                }
                $current[] = $wLine;
                $currentChars += $lineLen;
            }
        }

        if (count($current) > 0) {
            $chunks[] = implode("\n", $current);
        }

        return $chunks ?: ['-'];
    }

    protected function orderedSlidePaths(array $entries): array
    {
        $presXml = $entries['ppt/presentation.xml'] ?? null;
        $relsXml = $entries['ppt/_rels/presentation.xml.rels'] ?? null;

        if (! is_string($presXml) || ! is_string($relsXml)) {
            return [];
        }

        $relsDom = $this->loadXml($relsXml);
        $relMap = [];
        foreach ($relsDom->getElementsByTagName('Relationship') as $rel) {
            if ($rel instanceof DOMElement) {
                $relMap[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }
        }

        $presDom = $this->loadXml($presXml);
        $xpath = $this->createXPath($presDom);
        $paths = [];

        foreach ($xpath->query('//p:sldIdLst/p:sldId') as $sldId) {
            if (! $sldId instanceof DOMElement) {
                continue;
            }
            $rId = $sldId->getAttributeNS(self::NS_R, 'id');
            if ($rId !== '' && isset($relMap[$rId])) {
                $target = ltrim($relMap[$rId], '/');
                if (! str_starts_with($target, 'ppt/')) {
                    $target = 'ppt/'.$target;
                }
                $paths[] = $target;
            }
        }

        return $paths;
    }

    protected function registerClonedSlide(
        array &$entries,
        string $slideXml,
        ?string $relsXml = null,
        ?string $insertAfterSlidePath = null,
        ?int $forceNumber = null
    ): string {
        $nextNum = $forceNumber ?? $this->nextAvailableSlideNumber($entries);
        $newSlidePath = "ppt/slides/slide{$nextNum}.xml";
        $entries[$newSlidePath] = $slideXml;

        $newRelsPath = $this->slideRelsPath($newSlidePath);
        $entries[$newRelsPath] = $relsXml ?: $this->minimalSlideLayoutRels($entries);

        $presRelsDom = $this->loadXml($entries['ppt/_rels/presentation.xml.rels']);
        $nextRId = 'rId'.$this->nextRelationshipNumber($presRelsDom);
        $relEl = $presRelsDom->createElementNS(self::NS_REL, 'Relationship');
        $relEl->setAttribute('Id', $nextRId);
        $relEl->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide');
        $relEl->setAttribute('Target', "slides/slide{$nextNum}.xml");
        $presRelsDom->documentElement->appendChild($relEl);
        $entries['ppt/_rels/presentation.xml.rels'] = $presRelsDom->saveXML();

        $presDom = $this->loadXml($entries['ppt/presentation.xml']);
        $presXpath = $this->createXPath($presDom);
        $sldIdLst = $presXpath->query('//p:sldIdLst')->item(0);
        if (! $sldIdLst instanceof DOMElement) {
            $sldIdLst = $presDom->createElementNS(self::NS_P, 'p:sldIdLst');
            $presDom->documentElement->appendChild($sldIdLst);
        }

        $maxSldId = 255;
        foreach ($presXpath->query('//p:sldIdLst/p:sldId') as $node) {
            if ($node instanceof DOMElement) {
                $maxSldId = max($maxSldId, (int) $node->getAttribute('id'));
            }
        }

        $newSldId = $presDom->createElementNS(self::NS_P, 'p:sldId');
        $newSldId->setAttribute('id', (string) ($maxSldId + 1));
        $newSldId->setAttributeNS(self::NS_R, 'r:id', $nextRId);

        $inserted = false;
        if ($insertAfterSlidePath !== null) {
            $targetRel = str_replace('ppt/', '', $insertAfterSlidePath);
            $afterRId = null;
            foreach ($presRelsDom->getElementsByTagName('Relationship') as $rel) {
                if ($rel instanceof DOMElement && ltrim($rel->getAttribute('Target'), '/') === $targetRel) {
                    $afterRId = $rel->getAttribute('Id');
                    break;
                }
            }
            if ($afterRId !== null) {
                foreach ($presXpath->query('./p:sldId', $sldIdLst) as $existingNode) {
                    if ($existingNode instanceof DOMElement && $existingNode->getAttributeNS(self::NS_R, 'id') === $afterRId) {
                        $sldIdLst->insertBefore($newSldId, $existingNode->nextSibling);
                        $inserted = true;
                        break;
                    }
                }
            }
        }

        if (! $inserted) {
            $sldIdLst->appendChild($newSldId);
        }
        $entries['ppt/presentation.xml'] = $presDom->saveXML();

        $ctDom = $this->loadXml($entries['[Content_Types].xml']);
        $partName = "/ppt/slides/slide{$nextNum}.xml";
        $exists = false;
        foreach ($ctDom->getElementsByTagName('Override') as $ov) {
            if ($ov instanceof DOMElement && $ov->getAttribute('PartName') === $partName) {
                $exists = true;
                break;
            }
        }
        if (! $exists) {
            $ov = $ctDom->createElementNS(self::NS_CT, 'Override');
            $ov->setAttribute('PartName', $partName);
            $ov->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml');
            $ctDom->documentElement->appendChild($ov);
            $entries['[Content_Types].xml'] = $ctDom->saveXML();
        }

        return $newSlidePath;
    }

    protected function resetSlidesInPresentation(array &$entries, array $oldSlidePaths): void
    {
        foreach ($oldSlidePaths as $path) {
            unset($entries[$path], $entries[$this->slideRelsPath($path)]);
        }

        $presDom = $this->loadXml($entries['ppt/presentation.xml']);
        $presXpath = $this->createXPath($presDom);
        $sldIdLst = $presXpath->query('//p:sldIdLst')->item(0);
        if ($sldIdLst instanceof DOMElement) {
            while ($sldIdLst->firstChild) {
                $sldIdLst->removeChild($sldIdLst->firstChild);
            }
            $entries['ppt/presentation.xml'] = $presDom->saveXML();
        }

        $relsDom = $this->loadXml($entries['ppt/_rels/presentation.xml.rels']);
        $toRemove = [];
        foreach ($relsDom->getElementsByTagName('Relationship') as $rel) {
            if ($rel instanceof DOMElement && str_ends_with($rel->getAttribute('Type'), '/slide')) {
                $toRemove[] = $rel;
            }
        }
        foreach ($toRemove as $node) {
            $node->parentNode?->removeChild($node);
        }
        $entries['ppt/_rels/presentation.xml.rels'] = $relsDom->saveXML();

        $ctDom = $this->loadXml($entries['[Content_Types].xml']);
        $ctRemove = [];
        foreach ($ctDom->getElementsByTagName('Override') as $ov) {
            if ($ov instanceof DOMElement && str_contains($ov->getAttribute('ContentType'), 'presentationml.slide+xml')) {
                $ctRemove[] = $ov;
            }
        }
        foreach ($ctRemove as $node) {
            $node->parentNode?->removeChild($node);
        }
        $entries['[Content_Types].xml'] = $ctDom->saveXML();
    }

    protected function stripTextShapesFromSlide(string $slideXml): string
    {
        $dom = $this->loadXml($slideXml);
        $xpath = $this->createXPath($dom);

        $toRemove = [];
        foreach ($xpath->query('//p:cSld/p:spTree/p:sp') as $sp) {
            if ($xpath->query('.//p:txBody//a:t', $sp)->length > 0) {
                $toRemove[] = $sp;
            }
        }
        foreach ($toRemove as $node) {
            $node->parentNode?->removeChild($node);
        }

        $gfRemove = [];
        foreach ($xpath->query('//p:cSld/p:spTree/p:graphicFrame') as $gf) {
            $gfRemove[] = $gf;
        }
        foreach ($gfRemove as $node) {
            $node->parentNode?->removeChild($node);
        }

        return $dom->saveXML();
    }

    protected function injectTitleAndBodyShapes(string $cleanSlideXml, string $title, string $body): string
    {
        $dom = $this->loadXml($cleanSlideXml);
        $xpath = $this->createXPath($dom);
        $spTree = $xpath->query('//p:cSld/p:spTree')->item(0);

        if (! $spTree instanceof DOMElement) {
            return $cleanSlideXml;
        }

        $nextId = $this->nextShapeId($xpath);
        $this->appendTitleShape($dom, $spTree, $nextId++, $title);
        $this->appendBodyCardShape($dom, $spTree, $nextId, $body);

        return $dom->saveXML();
    }

    protected function appendTitleShape(DOMDocument $dom, DOMElement $spTree, int $id, string $title): void
    {
        $sp = $dom->createElementNS(self::NS_P, 'p:sp');
        $sp->appendChild($this->createNvSpPr($dom, $id, 'GeneratedTitle', true));

        $spPr = $dom->createElementNS(self::NS_P, 'p:spPr');
        $spPr->appendChild($this->createXfrm($dom, 548640, 420000, 11100000, 620000));
        $prst = $dom->createElementNS(self::NS_A, 'a:prstGeom');
        $prst->setAttribute('prst', 'rect');
        $prst->appendChild($dom->createElementNS(self::NS_A, 'a:avLst'));
        $spPr->appendChild($prst);
        $spPr->appendChild($dom->createElementNS(self::NS_A, 'a:noFill'));
        $sp->appendChild($spPr);

        $txBody = $dom->createElementNS(self::NS_P, 'p:txBody');
        $bodyPr = $dom->createElementNS(self::NS_A, 'a:bodyPr');
        $bodyPr->setAttribute('wrap', 'square');
        $bodyPr->setAttribute('anchor', 'ctr');
        $bodyPr->appendChild($dom->createElementNS(self::NS_A, 'a:normAutofit'));
        $txBody->appendChild($bodyPr);
        $txBody->appendChild($dom->createElementNS(self::NS_A, 'a:lstStyle'));

        $p = $dom->createElementNS(self::NS_A, 'a:p');
        $r = $dom->createElementNS(self::NS_A, 'a:r');
        $rPr = $dom->createElementNS(self::NS_A, 'a:rPr');
        $rPr->setAttribute('lang', 'id-ID');
        $rPr->setAttribute('sz', '2400');
        $rPr->setAttribute('b', '1');
        $fill = $dom->createElementNS(self::NS_A, 'a:solidFill');
        $clr = $dom->createElementNS(self::NS_A, 'a:schemeClr');
        $clr->setAttribute('val', 'tx1');
        $fill->appendChild($clr);
        $rPr->appendChild($fill);
        $latin = $dom->createElementNS(self::NS_A, 'a:latin');
        $latin->setAttribute('typeface', '+mj-lt');
        $rPr->appendChild($latin);
        $r->appendChild($rPr);

        $t = $dom->createElementNS(self::NS_A, 'a:t');
        $t->appendChild($dom->createTextNode($title));
        $r->appendChild($t);
        $p->appendChild($r);
        $txBody->appendChild($p);

        $sp->appendChild($txBody);
        $spTree->appendChild($sp);
    }

    protected function appendBodyCardShape(DOMDocument $dom, DOMElement $spTree, int $id, string $body): void
    {
        $sp = $dom->createElementNS(self::NS_P, 'p:sp');
        $sp->appendChild($this->createNvSpPr($dom, $id, 'GeneratedBody', false));

        $spPr = $dom->createElementNS(self::NS_P, 'p:spPr');
        $spPr->appendChild($this->createXfrm($dom, 548640, 1180000, 11092000, 5120000));
        $prst = $dom->createElementNS(self::NS_A, 'a:prstGeom');
        $prst->setAttribute('prst', 'rect');
        $prst->appendChild($dom->createElementNS(self::NS_A, 'a:avLst'));
        $spPr->appendChild($prst);
        $spPr->appendChild($dom->createElementNS(self::NS_A, 'a:noFill'));
        $sp->appendChild($spPr);

        $txBody = $dom->createElementNS(self::NS_P, 'p:txBody');
        $bodyPr = $dom->createElementNS(self::NS_A, 'a:bodyPr');
        $bodyPr->setAttribute('wrap', 'square');
        $autofit = $dom->createElementNS(self::NS_A, 'a:normAutofit');
        $autofit->setAttribute('fontScale', '85000');
        $autofit->setAttribute('lnSpcReduction', '10000');
        $bodyPr->appendChild($autofit);
        $txBody->appendChild($bodyPr);
        $txBody->appendChild($dom->createElementNS(self::NS_A, 'a:lstStyle'));

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $body));
        foreach ($lines as $line) {
            $p = $dom->createElementNS(self::NS_A, 'a:p');
            $r = $dom->createElementNS(self::NS_A, 'a:r');
            $rPr = $dom->createElementNS(self::NS_A, 'a:rPr');
            $rPr->setAttribute('lang', 'id-ID');
            $rPr->setAttribute('sz', '1500');
            $tFill = $dom->createElementNS(self::NS_A, 'a:solidFill');
            $tClr = $dom->createElementNS(self::NS_A, 'a:schemeClr');
            $tClr->setAttribute('val', 'tx1');
            $tFill->appendChild($tClr);
            $rPr->appendChild($tFill);
            $latin = $dom->createElementNS(self::NS_A, 'a:latin');
            $latin->setAttribute('typeface', '+mn-lt');
            $rPr->appendChild($latin);
            $r->appendChild($rPr);

            $t = $dom->createElementNS(self::NS_A, 'a:t');
            $t->setAttribute('xml:space', 'preserve');
            $t->appendChild($dom->createTextNode($line));
            $r->appendChild($t);
            $p->appendChild($r);
            $txBody->appendChild($p);
        }

        $sp->appendChild($txBody);
        $spTree->appendChild($sp);
    }

    protected function appendPictureElement(
        DOMDocument $dom,
        DOMElement $spTree,
        int $id,
        string $rId,
        int $x,
        int $y,
        int $cx,
        int $cy,
        string $name
    ): void {
        $pic = $dom->createElementNS(self::NS_P, 'p:pic');

        $nvPicPr = $dom->createElementNS(self::NS_P, 'p:nvPicPr');
        $cNvPr = $dom->createElementNS(self::NS_P, 'p:cNvPr');
        $cNvPr->setAttribute('id', (string) $id);
        $cNvPr->setAttribute('name', $name);
        $nvPicPr->appendChild($cNvPr);

        $cNvPicPr = $dom->createElementNS(self::NS_P, 'p:cNvPicPr');
        $locks = $dom->createElementNS(self::NS_A, 'a:picLocks');
        $locks->setAttribute('noChangeAspect', '1');
        $cNvPicPr->appendChild($locks);
        $nvPicPr->appendChild($cNvPicPr);
        $nvPicPr->appendChild($dom->createElementNS(self::NS_P, 'p:nvPr'));
        $pic->appendChild($nvPicPr);

        $blipFill = $dom->createElementNS(self::NS_P, 'p:blipFill');
        $blip = $dom->createElementNS(self::NS_A, 'a:blip');
        $blip->setAttributeNS(self::NS_R, 'r:embed', $rId);
        $blipFill->appendChild($blip);
        $stretch = $dom->createElementNS(self::NS_A, 'a:stretch');
        $stretch->appendChild($dom->createElementNS(self::NS_A, 'a:fillRect'));
        $blipFill->appendChild($stretch);
        $pic->appendChild($blipFill);

        $spPr = $dom->createElementNS(self::NS_P, 'p:spPr');
        $spPr->appendChild($this->createXfrm($dom, $x, $y, $cx, $cy));
        $prst = $dom->createElementNS(self::NS_A, 'a:prstGeom');
        $prst->setAttribute('prst', 'rect');
        $prst->appendChild($dom->createElementNS(self::NS_A, 'a:avLst'));
        $spPr->appendChild($prst);
        $pic->appendChild($spPr);

        $spTree->appendChild($pic);
    }

    protected function createNvSpPr(DOMDocument $dom, int $id, string $name, bool $isTxBox): DOMElement
    {
        $nvSpPr = $dom->createElementNS(self::NS_P, 'p:nvSpPr');
        $cNvPr = $dom->createElementNS(self::NS_P, 'p:cNvPr');
        $cNvPr->setAttribute('id', (string) $id);
        $cNvPr->setAttribute('name', $name);
        $nvSpPr->appendChild($cNvPr);

        $cNvSpPr = $dom->createElementNS(self::NS_P, 'p:cNvSpPr');
        if ($isTxBox) {
            $cNvSpPr->setAttribute('txBox', '1');
        }
        $nvSpPr->appendChild($cNvSpPr);
        $nvSpPr->appendChild($dom->createElementNS(self::NS_P, 'p:nvPr'));

        return $nvSpPr;
    }

    protected function createXfrm(DOMDocument $dom, int $x, int $y, int $cx, int $cy): DOMElement
    {
        $xfrm = $dom->createElementNS(self::NS_A, 'a:xfrm');
        $off = $dom->createElementNS(self::NS_A, 'a:off');
        $off->setAttribute('x', (string) $x);
        $off->setAttribute('y', (string) $y);
        $ext = $dom->createElementNS(self::NS_A, 'a:ext');
        $ext->setAttribute('cx', (string) $cx);
        $ext->setAttribute('cy', (string) $cy);
        $xfrm->appendChild($off);
        $xfrm->appendChild($ext);

        return $xfrm;
    }

    protected function ensureContentTypeExtension(array &$entries, string $ext): void
    {
        $mimeMap = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
        ];
        if (! isset($mimeMap[$ext])) {
            return;
        }

        $ctDom = $this->loadXml($entries['[Content_Types].xml']);
        foreach ($ctDom->getElementsByTagName('Default') as $def) {
            if ($def instanceof DOMElement && strtolower($def->getAttribute('Extension')) === $ext) {
                return;
            }
        }

        $el = $ctDom->createElementNS(self::NS_CT, 'Default');
        $el->setAttribute('Extension', $ext);
        $el->setAttribute('ContentType', $mimeMap[$ext]);
        $ctDom->documentElement->appendChild($el);
        $entries['[Content_Types].xml'] = $ctDom->saveXML();
    }

    protected function updateAppPropsSlideCount(array &$entries, int $slideCount): void
    {
        $appXml = $entries['docProps/app.xml'] ?? null;
        if (! is_string($appXml)) {
            return;
        }

        $dom = $this->loadXml($appXml);
        $slidesNodes = $dom->getElementsByTagName('Slides');
        if ($slidesNodes->length > 0) {
            $slidesNodes->item(0)->nodeValue = (string) $slideCount;
            $entries['docProps/app.xml'] = $dom->saveXML();
        }
    }

    protected function minimalSlideLayoutRels(array $entries): string
    {
        $target = '../slideLayouts/slideLayout1.xml';
        if (! isset($entries['ppt/slideLayouts/slideLayout1.xml'])) {
            foreach (array_keys($entries) as $name) {
                if (preg_match('#^ppt/slideLayouts/slideLayout\d+\.xml$#', $name)) {
                    $target = '../slideLayouts/'.basename($name);
                    break;
                }
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="'.$target.'"/>'
            .'</Relationships>';
    }

    protected function slideRelsPath(string $slidePath): string
    {
        return dirname($slidePath).'/_rels/'.basename($slidePath).'.rels';
    }

    protected function nextAvailableSlideNumber(array $entries): int
    {
        $max = 0;
        foreach (array_keys($entries) as $name) {
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $max + 1;
    }

    protected function nextRelationshipNumber(DOMDocument $relsDom): int
    {
        $max = 0;
        foreach ($relsDom->getElementsByTagName('Relationship') as $rel) {
            if ($rel instanceof DOMElement && preg_match('/^rId(\d+)$/', $rel->getAttribute('Id'), $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $max + 1;
    }

    protected function nextShapeId(DOMXPath $xpath): int
    {
        $max = 1;
        foreach ($xpath->query('//@id') as $attr) {
            if (is_numeric($attr->nodeValue)) {
                $max = max($max, (int) $attr->nodeValue);
            }
        }

        return $max + 1;
    }

    protected function loadXml(string $xml): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = true;
        $dom->formatOutput = false;
        if (! @$dom->loadXML($xml)) {
            throw new \RuntimeException('XML OOXML tidak valid saat memproses PPTX.');
        }

        return $dom;
    }

    public function extractPreviewSlides(string $pptxPath): array
    {
        $entries = $this->readZipEntries($pptxPath);
        $presXml = $entries['ppt/presentation.xml'] ?? null;
        if (! is_string($presXml)) {
            throw new \RuntimeException('Struktur PPTX tidak valid.');
        }

        $presDom = $this->loadXml($presXml);
        $presXpath = $this->createXPath($presDom);
        $sldSz = $presXpath->query('//p:sldSz')->item(0);
        $canvasW = ($sldSz instanceof DOMElement && (int) $sldSz->getAttribute('cx') > 0)
            ? (int) $sldSz->getAttribute('cx')
            : 12192000;
        $canvasH = ($sldSz instanceof DOMElement && (int) $sldSz->getAttribute('cy') > 0)
            ? (int) $sldSz->getAttribute('cy')
            : 6858000;

        $slides = [];
        foreach ($this->orderedSlidePaths($entries) as $index => $slidePath) {
            $xml = $entries[$slidePath] ?? null;
            if (! is_string($xml)) {
                continue;
            }

            $dom = $this->loadXml($xml);
            $xpath = $this->createXPath($dom);
            $mediaMap = $this->slideImageDataUriMap($entries, $slidePath);

            $bgNode = $xpath->query('//p:cSld/p:bg//a:srgbClr')->item(0);
            $slideBg = $bgNode instanceof DOMElement ? ('#'.$bgNode->getAttribute('val')) : '#FFFFFF';

            $elements = [];
            $label = null;

            foreach ($xpath->query('//p:cSld/p:spTree/*') as $node) {
                if (! $node instanceof DOMElement) {
                    continue;
                }

                if ($node->localName === 'sp') {
                    $item = $this->parsePreviewShape($xpath, $node, $canvasW, $canvasH);
                    if ($item !== null) {
                        $elements[] = $item;
                        if ($label === null && ! empty($item['paragraphs'])) {
                            $firstText = trim((string) ($item['paragraphs'][0]['text'] ?? ''));
                            if ($firstText !== '') {
                                $label = Str::limit($firstText, 42);
                            }
                        }
                    }
                } elseif ($node->localName === 'graphicFrame') {
                    $item = $this->parsePreviewTable($xpath, $node, $canvasW, $canvasH);
                    if ($item !== null) {
                        $elements[] = $item;
                        if ($label === null && ! empty($item['rows'][0][0]['lines'][0]['text'])) {
                            $label = Str::limit(trim($item['rows'][0][0]['lines'][0]['text']), 42);
                        }
                    }
                } elseif ($node->localName === 'pic') {
                    $item = $this->parsePreviewPicture($xpath, $node, $canvasW, $canvasH, $mediaMap);
                    if ($item !== null) {
                        $elements[] = $item;
                    }
                }
            }

            $slides[] = [
                'number' => $index + 1,
                'label' => $label ?: ('Slide '.($index + 1)),
                'bg' => $slideBg,
                'elements' => $elements,
            ];
        }

        return [
            'width' => $canvasW,
            'height' => $canvasH,
            'slides' => $slides,
        ];
    }

    protected function slideImageDataUriMap(array $entries, string $slidePath): array
    {
        $relsXml = $entries[$this->slideRelsPath($slidePath)] ?? null;
        if (! is_string($relsXml)) {
            return [];
        }

        $dom = $this->loadXml($relsXml);
        $map = [];
        foreach ($dom->getElementsByTagName('Relationship') as $rel) {
            if (! $rel instanceof DOMElement) {
                continue;
            }
            if (! str_ends_with($rel->getAttribute('Type'), '/image')) {
                continue;
            }

            $target = $rel->getAttribute('Target');
            $resolved = str_starts_with($target, '../')
                ? 'ppt/'.ltrim(substr($target, 3), '/')
                : ltrim($target, '/');

            if (! isset($entries[$resolved])) {
                continue;
            }

            $ext = strtolower(pathinfo($resolved, PATHINFO_EXTENSION) ?: 'png');
            $mime = $ext === 'jpg' ? 'image/jpeg' : ('image/'.$ext);
            $map[$rel->getAttribute('Id')] = 'data:'.$mime.';base64,'.base64_encode($entries[$resolved]);
        }

        return $map;
    }

    protected function parsePreviewShape(DOMXPath $xpath, DOMElement $sp, int $canvasW, int $canvasH): ?array
    {
        $off = $xpath->query('./p:spPr/a:xfrm/a:off', $sp)->item(0);
        $ext = $xpath->query('./p:spPr/a:xfrm/a:ext', $sp)->item(0);
        if (! $off instanceof DOMElement || ! $ext instanceof DOMElement) {
            return null;
        }

        $x = (int) $off->getAttribute('x');
        $y = (int) $off->getAttribute('y');
        $w = (int) $ext->getAttribute('cx');
        $h = (int) $ext->getAttribute('cy');

        $bgNode = $xpath->query('./p:spPr/a:solidFill/a:srgbClr', $sp)->item(0);
        $bg = $bgNode instanceof DOMElement ? ('#'.$bgNode->getAttribute('val')) : null;

        $lnNode = $xpath->query('./p:spPr/a:ln/a:solidFill/a:srgbClr', $sp)->item(0);
        $border = $lnNode instanceof DOMElement ? ('#'.$lnNode->getAttribute('val')) : null;

        $paragraphs = $this->extractPreviewParagraphs($xpath, $sp);
        if ($paragraphs === [] && $bg === null && $border === null) {
            return null;
        }

        return [
            'type' => 'shape',
            'left' => round(($x / $canvasW) * 100, 2),
            'top' => round(($y / $canvasH) * 100, 2),
            'width' => round(($w / $canvasW) * 100, 2),
            'height' => round(($h / $canvasH) * 100, 2),
            'bg' => $bg,
            'border' => $border,
            'paragraphs' => $paragraphs,
        ];
    }

    protected function parsePreviewTable(DOMXPath $xpath, DOMElement $gf, int $canvasW, int $canvasH): ?array
    {
        $tbl = $xpath->query('.//a:tbl', $gf)->item(0);
        if (! $tbl instanceof DOMElement) {
            return null;
        }

        $off = $xpath->query('./p:xfrm/a:off', $gf)->item(0);
        $ext = $xpath->query('./p:xfrm/a:ext', $gf)->item(0);
        $x = $off instanceof DOMElement ? (int) $off->getAttribute('x') : 220000;
        $y = $off instanceof DOMElement ? (int) $off->getAttribute('y') : 220000;
        $w = $ext instanceof DOMElement ? (int) $ext->getAttribute('cx') : 11750000;
        $h = $ext instanceof DOMElement ? (int) $ext->getAttribute('cy') : 5800000;

        $colWidths = [];
        foreach ($xpath->query('./a:tblGrid/a:gridCol', $tbl) as $col) {
            if ($col instanceof DOMElement) {
                $colWidths[] = max(1, (int) $col->getAttribute('w'));
            }
        }
        $totalColW = array_sum($colWidths) ?: 1;
        $colPercents = array_map(static fn ($cw) => round(($cw / $totalColW) * 100, 2), $colWidths);

        $rows = [];
        foreach ($xpath->query('./a:tr', $tbl) as $tr) {
            if (! $tr instanceof DOMElement) {
                continue;
            }
            $rowCells = [];
            foreach ($xpath->query('./a:tc', $tr) as $tc) {
                if (! $tc instanceof DOMElement) {
                    continue;
                }
                if ($tc->getAttribute('hMerge') === '1' || $tc->getAttribute('vMerge') === '1') {
                    continue;
                }

                $fillNode = $xpath->query('./a:tcPr/a:solidFill/a:srgbClr', $tc)->item(0);
                $cellBg = $fillNode instanceof DOMElement ? ('#'.$fillNode->getAttribute('val')) : '#FFFFFF';

                $rowCells[] = [
                    'colspan' => max(1, (int) ($tc->getAttribute('gridSpan') ?: 1)),
                    'rowspan' => max(1, (int) ($tc->getAttribute('rowSpan') ?: 1)),
                    'bg' => $cellBg,
                    'lines' => $this->extractPreviewParagraphs($xpath, $tc),
                ];
            }
            $rows[] = $rowCells;
        }

        return [
            'type' => 'table',
            'left' => round(($x / $canvasW) * 100, 2),
            'top' => round(($y / $canvasH) * 100, 2),
            'width' => round(($w / $canvasW) * 100, 2),
            'height' => round(($h / $canvasH) * 100, 2),
            'cols' => $colPercents,
            'rows' => $rows,
        ];
    }

    protected function parsePreviewPicture(DOMXPath $xpath, DOMElement $pic, int $canvasW, int $canvasH, array $mediaMap): ?array
    {
        $blip = $xpath->query('.//a:blip', $pic)->item(0);
        if (! $blip instanceof DOMElement) {
            return null;
        }

        $rId = $blip->getAttributeNS(self::NS_R, 'embed');
        if ($rId === '' || ! isset($mediaMap[$rId])) {
            return null;
        }

        $off = $xpath->query('./p:spPr/a:xfrm/a:off', $pic)->item(0);
        $ext = $xpath->query('./p:spPr/a:xfrm/a:ext', $pic)->item(0);
        if (! $off instanceof DOMElement || ! $ext instanceof DOMElement) {
            return null;
        }

        $cNvPr = $xpath->query('./p:nvPicPr/p:cNvPr', $pic)->item(0);
        $alt = $cNvPr instanceof DOMElement ? $cNvPr->getAttribute('name') : 'Gambar Klinis';

        return [
            'type' => 'image',
            'left' => round((((int) $off->getAttribute('x')) / $canvasW) * 100, 2),
            'top' => round((((int) $off->getAttribute('y')) / $canvasH) * 100, 2),
            'width' => round((((int) $ext->getAttribute('cx')) / $canvasW) * 100, 2),
            'height' => round((((int) $ext->getAttribute('cy')) / $canvasH) * 100, 2),
            'data_uri' => $mediaMap[$rId],
            'alt' => $alt,
        ];
    }

    protected function extractPreviewParagraphs(DOMXPath $xpath, DOMElement $container): array
    {
        $list = [];
        foreach ($xpath->query('.//a:p', $container) as $p) {
            if (! $p instanceof DOMElement) {
                continue;
            }
            $text = $this->paragraphText($xpath, $p);
            $pPr = $xpath->query('./a:pPr', $p)->item(0);
            $rPr = $xpath->query('./a:r/a:rPr', $p)->item(0);
            $clrNode = $xpath->query('./a:r/a:rPr/a:solidFill/a:srgbClr', $p)->item(0);

            $szRaw = $rPr instanceof DOMElement ? (int) $rPr->getAttribute('sz') : 1400;

            $list[] = [
                'text' => $text,
                'bold' => $rPr instanceof DOMElement && $rPr->getAttribute('b') === '1',
                'italic' => $rPr instanceof DOMElement && $rPr->getAttribute('i') === '1',
                'align' => $pPr instanceof DOMElement ? ($pPr->getAttribute('algn') ?: 'l') : 'l',
                'size_pt' => $szRaw > 0 ? round($szRaw / 100, 1) : 14,
                'color' => $clrNode instanceof DOMElement ? ('#'.$clrNode->getAttribute('val')) : '#000000',
            ];
        }

        return $list;
    }

    public function buildSamplePlaceholders(): array
    {
        $hospitalName = (string) $this->settings->get('hospital_name', config('ai_soap.hospital.name', 'RSUD Harapan Medika'));

        return [
            'hospital_name' => $hospitalName,
            'report_title' => 'MORNING REPORT',
            'soap_code' => 'SOAP-CONTOH',
            'department' => 'IGD dan Safir',
            'doctor_name' => 'dr. Andi Pratama, Sp.PD',
            'exam_date' => '23 November 2026',
            'exam_date_short' => '23/11/2026',
            'patient_name' => 'Ny. Contoh Fiktif',
            'mrn' => 'RM-XXXXXX',
            'gender' => 'Perempuan',
            'age' => '54 tahun',
            'patient_address' => 'Jl. Kesehatan Raya No. 100',
            'patient_occupation' => 'Penjual Nasi (Warung)',
            'anamnesis_type' => 'Autoanamnesis',
            'subjective_summary' => 'Lemas seluruh badan selama 3 hari disertai mual, muntah, dan sering BAK malam hari.',
            'chief_complaint' => 'Lemas seluruh badan',
            'hpi' => "• Pasien mengeluh lemas seluruh badan selama 3 hari yang semakin parah dan mengganggu aktivitas keseharian.\n• Pasien mengeluhkan gemetar, pusing, sesak, mual muntah selama 2 hari, serta sering BAK terutama malam hari (3-4 kali).",
            'pmh' => "• HT (-)\n• DM (+) tidak kontrol rutin sejak 1 bulan terakhir",
            'family_history' => '• Ibu riwayat penyakit jantung',
            'medications' => '• Pasien lupa nama obat sebelumnya',
            'allergies' => 'Disangkal',
            'social_history' => 'Merokok (-), alkohol (-), tinggal bersama suami dan anak.',
            'general_condition' => 'Lemah',
            'gcs' => '456',
            'bp' => '105/79',
            'hr' => '119',
            'rr' => '22',
            'spo2' => '98',
            'temp' => '37.0',
            'vital_signs' => 'TD: 105/79 mmHg | Nadi: 119 x/mnt | Suhu: 37.0 °C | RR: 22 x/mnt | SpO2: 98 %',
            'physical_exam' => 'Keadaan umum lemah, GCS 456, terdapat lesi kulit tinea pada paha.',
            'exam_head_neck' => "• A/I/C/D : -/-/-/+\n• Pembesaran kelenjar tiroid D/S: -/-\n• Deviasi trakea : -",
            'exam_thorax' => "• Cor: S1/S2 tunggal, murmur (-), gallop (-)\n• Pulmo: Vesikuler +/+, Rhonchi -/-, Wheezing -/-",
            'exam_abdomen' => "• I: Distended (-), simetris (+)\n• A: Bising usus (+) normal\n• P/P: Redup (-), hepatosplenomegali (-), nyeri tekan epigastrium (-)",
            'exam_extremities' => "• Turgor kulit normal\n• Ekstremitas atas & bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)",
            'supporting_exam' => 'Hiperglikemia berat (>600 mg/dL), hiponatremia (120 mmol/L), hipokalemia (2.7 mmol/L).',
            'lab_blood_table' => "HEMATOLOGI & KIMIA DARAH (Contoh)\n• Hemoglobin: 12.7 g/dL\n• Hematokrit: 34.3 % (L)\n• Leukosit: 9.58 10^3/uL\n• Trombosit: 478 10^3/uL (H)\n• MCV: 74.7 fL (L)\n• Glukosa Darah Cito: >600 mg/dL (HH)\n• Natrium Darah: 120 mmol/L (L)\n• Kalium Darah: 2.7 mmol/L (LL)",
            'lab_blood_summary' => "• Hematokrit 34.3 (L)\n• Jumlah trombosit 478 (H)\n• MCV 74.7 (L)",
            'lab_chemistry_summary' => "• GDA >600 (HH)\n• Kalium Darah 2.7 (L)\n• Natrium Darah 120 (L)",
            'lab_blood_impression' => 'Mikrositosis tanpa anemia, hiperglikemia berat (>600 mg/dL), hiponatremia, dan hipokalemia.',
            'lab_urine_table' => "URINALISA LENGKAP (Contoh)\n• Warna: Kuning Keruh\n• Leukosit: 3+ | Nitrit: Negatif\n• Protein: 1+ | Glukosa: 4+\n• Eritrosit: 2+ | Albumin: 150 (H)\n• Sedimen Leukosit: 8576.2 /uL (H)\n• Bakteri: 51674.6 /uL (H)\n• Jamur: 142.1 /uL (H)",
            'lab_urine_summary' => "• Albumin 150 (H)\n• Leukosit 8576.2 (H)\n• Bakteri 51674.6 (H)\n• Jamur 142.1 (H)",
            'lab_urine_impression' => 'Leukosituria dan bakteriuria mengarah pada dugaan ISK disertai glukosuria (4+) dan proteinuria (1+).',
            'ekg_image_note' => 'Slot Gambar EKG IGD',
            'ekg_findings' => "• Heart Rate: 99 kali/menit\n• Rhythm: Irama sinus\n• Axis: -16° (deviasi aksis kiri ringan)\n• Interval PR: 180 ms (normal)\n• Durasi QRS: 94 ms (normal)\n• Interval QT/QTc: 386/454 ms\n• ST-T: Tidak tampak elevasi segmen ST yang jelas.",
            'cxr_image_note' => 'Slot Gambar CXR IGD',
            'cxr_findings' => "• Airway: Trachea kesan di tengah\n• Bone: Tulang tampak baik\n• Cor: Ukuran dan bentuk normal\n• Diaphragm: Hemidiafragma kanan kiri baik\n• Pulmo: Tak tampak infiltrat\n• Kesan: Normal tak tampak kelainan",
            'problem_id_subjective_1' => "KU: Lemas seluruh badan\nRPS:\n• Lemas 3 hari semakin parah\n• Gemetar, sesak, mual muntah\n• Kencing keruh & sering BAK malam hari",
            'problem_id_objective_1' => "KU: Lemah | GCS: 456\nTTV: TD 105/79, Nadi 119x/m, RR 22x/m, SpO2 98%, Suhu 37°C\nLab darah: Hiperglikemia berat (>600), Na 120, K 2.7",
            'temporary_problem_list' => "1. Hiperglikemia berat (GDA >600 mg/dL)\n2. Hipokalemia (K 2,7 mmol/L)\n3. Hiponatremia (Na 120 mmol/L)\n4. Mual dan muntah\n5. Poliuria dan nokturia",
            'permanent_problem_list' => "DM Hiperglikemi\nISK\nHiponatremi\nHipokalemia\nTinea",
            'problem_id_subjective_2' => "RPD: DM tidak kontrol\nRPK: Ibu penyakit jantung\nRPO: Pasien lupa\nR. Alergi: Disangkal\nR. Sosial: Tinggal dengan suami & anak",
            'problem_id_objective_2' => "Lab Urine: Leukosituria & bakteriuria mengarah pada dugaan ISK, glukosuria (4+), proteinuria (1+).\nCXR: Normal",
            'temporary_problem_list_2' => '',
            'permanent_problem_list_2' => '',
            'diagnosis' => 'DM Hiperglikemi',
            'dx_primary_name' => 'DM Hiperglikemi',
            'dx_primary_pdx' => "• GDA serial\n• BGA\n• DL Keton\n• Osmolalitas serum\n• Fungsi ginjal",
            'dx_primary_ptx' => "• IV NaCl 0,9% 500 ml\n• Pemberian insulin setelah perbaikan kalium",
            'dx_primary_pmx' => "• TD, Nadi, Napas\n• Status mental\n• Asupan cairan & urin tiap 1-4 jam",
            'dx_primary_edu' => "• Edukasi kepatuhan obat dan nutrisi\n• Edukasi kontrol diabetes",
            'dx_secondary_1_name' => 'ISK',
            'dx_secondary_1_pdx' => "• Kultur urin\n• Urinalisis\n• DL",
            'dx_secondary_1_ptx' => '• IV Levofloxacin 1x750 mg',
            'dx_secondary_1_pmx' => "• Status hidrasi pasien\n• Urinalisis",
            'dx_secondary_1_edu' => "• Menjaga hygiene genitalia eksterna\n• Konsumsi air cukup",
            'dx_secondary_2_name' => 'Hipokalemia',
            'dx_secondary_2_pdx' => "• EKG serial\n• SE serial",
            'dx_secondary_2_ptx' => "• IV RL 1000cc/24 jam + KCl 25 mEq\n• KSR 3x1 tab",
            'dx_secondary_2_pmx' => "• TTV & status hidrasi\n• Evaluasi respon koreksi kalium",
            'dx_secondary_2_edu' => '• Kepatuhan pengobatan',
            'dx_secondary_3_name' => 'Hiponatremia',
            'dx_secondary_3_pdx' => '• SE serial',
            'dx_secondary_3_ptx' => '• Kapsul garam 6 gram/hari',
            'dx_secondary_3_pmx' => "• Status hidrasi\n• Kesadaran & gejala neurologis",
            'dx_secondary_3_edu' => '• Kepatuhan pengobatan',
            'dx_complication_name' => 'Tinea corporis',
            'dx_complication_pdx' => "• Pemeriksaan KOH 10-20%\n• Kultur Jamur",
            'dx_complication_ptx' => "• Konsultasi dermatologi\n• Ketoconazole 2% cream",
            'dx_complication_pmx' => '• Keluhan pasien',
            'dx_complication_edu' => "• Hygiene pasien\n• Menjaga area kulit tetap kering",
            'morning_report_narrative' => 'Ringkasan contoh Morning Report lengkap sesuai standar presentasi rumah sakit.',
        ];
    }

    public function previewTemplateWithSampleData(PptTemplate $template, bool $rawMode = false): array
    {
        $templateAbsPath = Storage::disk('local')->path($template->file_path);
        if (! is_file($templateAbsPath)) {
            throw new \RuntimeException('File template PPTX tidak ditemukan.');
        }

        if ($rawMode) {
            return $this->extractPreviewSlides($templateAbsPath);
        }

        $tempDir = storage_path('app/private/temp_preview_'.uniqid());
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $tempPptx = $tempDir.'/sample_preview.pptx';
        $sampleImages = [];

        if (function_exists('imagecreatetruecolor')) {
            foreach ([
                'ekg_image' => 'CONTOH GAMBAR EKG IGD',
                'cxr_image' => 'CONTOH GAMBAR CXR IGD',
            ] as $slot => $label) {
                $imgPath = $tempDir.'/'.$slot.'.png';
                $img = imagecreatetruecolor(640, 440);
                $bg = imagecolorallocate($img, 241, 245, 249);
                $border = imagecolorallocate($img, 148, 163, 184);
                $txt = imagecolorallocate($img, 30, 41, 59);
                imagefill($img, 0, 0, $bg);
                imagerectangle($img, 4, 4, 635, 435, $border);
                imagestring($img, 5, 200, 205, $label, $txt);
                imagepng($img, $imgPath);
                imagedestroy($img);
                $sampleImages[] = ['path' => $imgPath, 'caption' => $label, 'slot' => $slot];
            }
        }

        try {
            $this->generateFromData($templateAbsPath, $tempPptx, $this->buildSamplePlaceholders(), $sampleImages);

            return $this->extractPreviewSlides($tempPptx);
        } finally {
            $files = glob($tempDir.'/*');
            if (is_array($files)) {
                foreach ($files as $f) {
                    @unlink($f);
                }
            }
            @rmdir($tempDir);
        }
    }

    protected function createXPath(DOMDocument $dom): DOMXPath
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('a', self::NS_A);
        $xpath->registerNamespace('r', self::NS_R);
        $xpath->registerNamespace('p', self::NS_P);

        return $xpath;
    }
}
